<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use Psr\Log\LoggerInterface;

/**
 * A job's two halves in Files:
 * - office side: the won quote's folder, moved to "<jobs folder>/<year won>/8699 Customer description (L26-0412)";
 * - crew side: "<crew folder>/8699 Customer description", shared into the job's Talk chat.
 *
 * Folder locations are company settings, so no company's folder names live in the code.
 * Paths are kept relative to the acting person's Files; team folders sit at the same path for everyone in them.
 */
class JobFolders {
	public function __construct(
		private IRootFolder $root,
		private LoggerInterface $logger,
	) {
	}

	// --- names ---------------------------------------------------------------------

	/** Office-side name: "8699 Customer description (L26-0412)". */
	public static function officeName(Job $job, ?Job $quote): string {
		$name = self::crewName($job);
		if ($quote !== null && $quote->getNumber()) {
			$name .= ' (' . QuoteService::cleanName((string)$quote->getNumber()) . ')';
		}
		return $name;
	}

	/** Crew-side name: "8699 Customer description". */
	public static function crewName(Job $job): string {
		$parts = array_filter([
			QuoteService::cleanName((string)$job->getNumber()),
			QuoteService::cleanName((string)$job->getCustomer()),
			QuoteService::cleanName((string)$job->getDescription()),
		], fn ($p) => $p !== '');
		$name = trim(mb_substr(implode(' ', $parts), 0, 140), ' .-');
		return $name !== '' ? $name : 'job';
	}

	/**
	 * "fab: Welding; mach: Shop Files" → ['fab' => 'Welding', 'mach' => 'Shop Files'];
	 * "Shop Files" → ['*' => 'Shop Files']. Null if a value isn't a safe path.
	 *
	 * @return array<string, string>|null
	 */
	public static function parseMap(string $s): ?array {
		$out = [];
		foreach (preg_split('/[;\n]+/', $s) ?: [] as $item) {
			$item = trim($item);
			if ($item === '') {
				continue;
			}
			$key = '*';
			if (preg_match('/^(fab|mach|mix|field|\*)\s*:\s*(.+)$/i', $item, $m)) {
				$key = strtolower($m[1]);
				$item = trim($m[2]);
			}
			$item = trim($item, '/ ');
			if ($item === '' || !QuoteService::safePath($item)) {
				return null;
			}
			$out[$key] = $item;
		}
		return $out;
	}

	/**
	 * Which entry of a company map applies to a type of work. "Fab and machining" goes with
	 * machining (its own "mix" entry if set, else mach, else fab); anything without its own entry
	 * takes "*" or else the first.
	 *
	 * @param array<string, string> $map
	 * @return list<string>
	 */
	public static function pick(array $map, ?string $workType): array {
		if ($map === []) {
			return [];
		}
		$want = $workType === 'mix' ? ['mix', 'mach', 'fab'] : [$workType ?? ''];
		$out = [];
		foreach ($want as $k) {
			if (isset($map[$k])) {
				$out[] = $map[$k];
				break;
			}
		}
		if ($out === []) {
			$out[] = $map['*'] ?? reset($map);
		}
		return array_values(array_unique($out));
	}

	// --- crew side -----------------------------------------------------------------

	/**
	 * Make (or find) the job's crew-side folders. Returns their paths, or errors.
	 *
	 * @return array{paths: list<string>, errors: list<string>}
	 */
	public function ensureCrewFolders(Company $c, Job $job, string $uid): array {
		$home = $this->root->getUserFolder($uid);
		$existing = array_values(array_filter(explode("\n", (string)$job->getCrewFolders())));
		$ok = [];
		foreach ($existing as $p) {
			try {
				if ($home->get($p) instanceof Folder) {
					$ok[] = $p;
				}
			} catch (\Throwable) {
				// moved or deleted: made again below
			}
		}
		if ($ok !== [] && count($ok) === count($existing)) {
			return ['paths' => $ok, 'errors' => []];
		}
		$bases = self::pick(self::parseMap((string)$c->getCrewFolders()) ?? [], $job->getWorkType());
		if ($bases === []) {
			return ['paths' => [], 'errors' => ['No crew folder made: set “Crew folders” for ' . $c->getCode() . ' on the Companies tab.']];
		}
		$paths = [];
		$errors = [];
		foreach ($bases as $base) {
			try {
				$f = $this->mkdirs($home, array_merge(explode('/', $base), [self::crewName($job)]), $base);
				$paths[] = $home->getRelativePath($f->getPath());
			} catch (\Throwable $e) {
				$errors[] = 'Crew folder in “' . $base . '” not made: ' . $e->getMessage();
			}
		}
		return ['paths' => $paths, 'errors' => $errors];
	}

	// --- office side: moving the quote folder --------------------------------------

	/**
	 * Move the won quote's folder into "<jobs folder>/<year>/<office name>" and leave a note where it was.
	 *
	 * Safe to run again after a failure. The move is checked against a list of every file taken before
	 * it starts. If the move fails part way, anything already copied to the new place is put in the
	 * trash and the quote folder is left as it was, so the next try starts clean. If everything arrived
	 * but the old folder couldn't be removed (e.g. read-only access to Estimating), the job uses the
	 * new folder and the step reports that the old one is still there.
	 *
	 * @return array{path: ?string, errors: list<string>, notes: list<string>}
	 */
	/**
	 * The office folder of a job added by hand: `<Jobs folder>/<year>/<number> Customer description`.
	 * An existing folder of that name is used, not replaced.
	 *
	 * @return array{path: ?string, errors: list<string>, notes: list<string>}
	 */
	public function ensureOfficeFolder(Company $c, Job $job, int $year, string $uid): array {
		$home = $this->root->getUserFolder($uid);
		if ($job->getFolderPath()) {
			try {
				if ($home->get($job->getFolderPath()) instanceof Folder) {
					return ['path' => $job->getFolderPath(), 'errors' => [], 'notes' => []];
				}
			} catch (\Throwable) {
			}
		}
		$base = trim((string)$c->getJobsFolder(), '/ ');
		if ($base === '' || !QuoteService::safePath($base)) {
			return ['path' => null, 'errors' => ['No office folder: set “Jobs folder” for ' . $c->getCode() . ' on the Companies tab (e.g. “Data/Jobs”; the year is added).'], 'notes' => []];
		}
		$name = self::officeName($job, null);
		try {
			$parent = $this->mkdirs($home, array_merge(explode('/', $base), [(string)$year]), $base);
			if ($parent->nodeExists($name)) {
				$f = $parent->get($name);
				if (!$f instanceof Folder) {
					return ['path' => null, 'errors' => ["“{$base}/{$year}/{$name}” is a file, not a folder."], 'notes' => []];
				}
				return ['path' => $home->getRelativePath($f->getPath()), 'errors' => [], 'notes' => ['That folder was already there; it’s linked as is.']];
			}
			$f = $parent->newFolder($name);
			return ['path' => $home->getRelativePath($f->getPath()), 'errors' => [], 'notes' => []];
		} catch (\Throwable $e) {
			return ['path' => null, 'errors' => ['No office folder: ' . $e->getMessage()], 'notes' => []];
		}
	}

	public function moveQuoteFolder(Company $c, Job $quote, Job $job, int $year, string $uid): array {
		$home = $this->root->getUserFolder($uid);
		$base = trim((string)$c->getJobsFolder(), '/ ');
		if ($base === '' || !QuoteService::safePath($base)) {
			return ['path' => null, 'errors' => ['Folder not moved: set “Jobs folder” for ' . $c->getCode() . ' on the Companies tab (e.g. “Data/Jobs”; the year is added).'], 'notes' => []];
		}
		$name = self::officeName($job, $quote);
		$targetRel = $base . '/' . $year . '/' . $name;

		// Already done (e.g. a retry after the note couldn't be written).
		if ($job->getFolderPath()) {
			try {
				if ($home->get($job->getFolderPath()) instanceof Folder) {
					return ['path' => $job->getFolderPath(), 'errors' => [], 'notes' => []];
				}
			} catch (\Throwable) {
			}
		}

		$source = null;
		if ($quote->getFolderPath()) {
			try {
				$n = $home->get($quote->getFolderPath());
				$source = $n instanceof Folder ? $n : null;
			} catch (\Throwable) {
				$source = null;
			}
		}
		try {
			$parent = $this->mkdirs($home, array_merge(explode('/', $base), [(string)$year]), $base);
		} catch (\Throwable $e) {
			return ['path' => null, 'errors' => ['Folder not moved: ' . $e->getMessage()], 'notes' => []];
		}

		if ($parent->nodeExists($name)) {
			$existing = $parent->get($name);
			if ($source === null && $existing instanceof Folder) {
				// An earlier try got the files here but the quote folder is gone: use what's here.
				$this->rescan($existing);
				return ['path' => $home->getRelativePath($existing->getPath()), 'errors' => [],
					'notes' => ['Used the folder already at “' . $targetRel . '” (the quote folder is no longer in Estimating). Check its files.']];
			}
			return ['path' => null, 'errors' => ["Folder not moved: “{$targetRel}” already exists. Rename or remove it, then retry."], 'notes' => []];
		}

		if ($source === null) {
			// No quote folder: make an empty job folder so the job still has its office side.
			try {
				$f = $parent->nodeExists($name) ? $parent->get($name) : $parent->newFolder($name);
				if (!$f instanceof Folder) {
					throw new \RuntimeException("“{$name}” exists but isn’t a folder.");
				}
				$msg = $quote->getFolderPath()
					? 'The quote folder “' . $quote->getFolderPath() . '” wasn’t found, so an empty job folder was made instead. Move any quote files in by hand.'
					: 'The quote had no folder, so an empty job folder was made.';
				return ['path' => $home->getRelativePath($f->getPath()), 'errors' => [], 'notes' => [$msg]];
			} catch (\Throwable $e) {
				return ['path' => null, 'errors' => ['Job folder not made: ' . $e->getMessage()], 'notes' => []];
			}
		}

		if (!$source->isDeletable()) {
			$top = explode('/', trim($home->getRelativePath($source->getPath()), '/'))[0];
			return ['path' => null, 'errors' => ["Folder not moved: you can’t remove folders in “{$top}”, so the quote folder can’t leave Estimating. Nothing was changed. Someone with delete rights there can press “Retry steps”, or an admin can give your group delete rights on “{$top}”."], 'notes' => []];
		}

		$sourceRel = $home->getRelativePath($source->getPath());
		$sourceParent = $source->getParent();
		$before = self::manifest($source);
		$moveError = null;
		try {
			$source->move($parent->getPath() . '/' . $name);
		} catch (\Throwable $e) {
			$moveError = $e;
		}

		// Look at what actually happened rather than trusting the exception (or its absence).
		$target = null;
		try {
			$t = $parent->get($name);
			$target = $t instanceof Folder ? $t : null;
		} catch (\Throwable) {
		}
		$complete = $target !== null && self::sameFiles($before, self::manifest($target));
		if (!$complete && $target !== null) {
			// Files' index can lag what's on disk (external or object storage): look again before judging.
			$this->rescan($target);
			$complete = self::sameFiles($before, self::manifest($target));
		}
		$left = null;
		try {
			$l = $home->get($sourceRel);
			$left = $l instanceof Folder ? $l : null;
		} catch (\Throwable) {
		}

		$why = null;
		if (!$complete) {
			// Part way: put the partial copy in the trash so the quote folder is the only copy.
			$cleanup = '';
			if ($target !== null && $left !== null) {
				try {
					$target->delete();
				} catch (\Throwable $e) {
					$cleanup = ' The partial copy at “' . $targetRel . '” couldn’t be removed: delete it before retrying.';
				}
			} elseif ($target !== null && $left === null) {
				// Shouldn't happen (Files deletes only after a full copy); keep everything and say so.
				$cleanup = ' The quote folder is no longer in Estimating and “' . $targetRel . '” doesn’t match the list of files taken before the move: check it (and the Estimating trash) before pressing Retry, which will use it as the job folder.';
				$why = 'files missing after the move';
			}
			$why ??= $moveError?->getMessage() ?: 'not every file arrived';
			$this->logger->error('CrewLedger could not move quote folder ' . $sourceRel . ' to ' . $targetRel, ['exception' => $moveError]);
			$state = $left !== null ? ' The quote folder is unchanged in Estimating.' : '';
			return ['path' => null, 'errors' => ['Folder not moved (' . $why . ').' . $state . $cleanup], 'notes' => []];
		}

		$notes = [];
		if ($left !== null) {
			$notes[] = 'All files copied to “' . $targetRel . '”, but the old folder “' . $sourceRel . '” couldn’t be removed (no permission to delete there?). Remove it by hand.';
		}
		$noteErr = $this->writeNote($sourceParent, $quote, $job, $targetRel);
		if ($noteErr !== null) {
			$notes[] = $noteErr;
		}
		return ['path' => $home->getRelativePath($target->getPath()), 'errors' => [], 'notes' => $notes];
	}

	private function rescan(Folder $f): void {
		try {
			$f->getStorage()->getScanner()->scan($f->getInternalPath(), true);
		} catch (\Throwable $e) {
			$this->logger->info('CrewLedger could not rescan ' . $f->getPath(), ['exception' => $e]);
		}
	}

	/** The pointer left in Estimating: "L26-0412 Customer - description - won, job 8699.md". */
	private function writeNote(Folder $where, Job $quote, Job $job, string $targetRel): ?string {
		$name = QuoteService::folderName($quote) . ' - won, job ' . QuoteService::cleanName((string)$job->getNumber()) . '.md';
		try {
			if ($where->nodeExists($name)) {
				return null;
			}
			$where->newFile($name, "# {$quote->getNumber()} was won\n\n"
				. "Now job **{$job->getNumber()}**. The quote folder moved to:\n\n"
				. "`{$targetRel}`\n");
			return null;
		} catch (\Throwable $e) {
			return 'The note pointing to the job couldn’t be left in Estimating: ' . $e->getMessage();
		}
	}

	/**
	 * Every file under a folder with its size, for checking a move.
	 *
	 * @return array<string, int> relative path => size (folders end in /)
	 */
	public static function manifest(Folder $f, string $prefix = ''): array {
		$out = [];
		foreach ($f->getDirectoryListing() as $n) {
			$rel = $prefix . $n->getName();
			if ($n instanceof Folder) {
				$out[$rel . '/'] = 0;
				$out += self::manifest($n, $rel . '/');
			} elseif ($n instanceof File) {
				$out[$rel] = (int)$n->getSize();
			}
		}
		return $out;
	}

	/**
	 * @param array<string, int> $a
	 * @param array<string, int> $b
	 */
	public static function sameFiles(array $a, array $b): bool {
		ksort($a);
		ksort($b);
		return $a === $b;
	}

	/**
	 * Walk or make the folders. The first one must already exist: it's a team folder, and making a
	 * private look-alike would hide files from everyone else.
	 *
	 * @param list<string> $parts
	 */
	private function mkdirs(Folder $folder, array $parts, string $base): Folder {
		$first = true;
		foreach ($parts as $part) {
			$part = trim($part);
			if ($part === '' || $part === '.' || $part === '..') {
				continue;
			}
			if ($first && !$folder->nodeExists($part)) {
				throw new \RuntimeException("you don’t have a folder called “{$part}” (from “{$base}”). Check the name, or ask for access to it.");
			}
			$first = false;
			/** @var Node $next */
			$next = $folder->nodeExists($part) ? $folder->get($part) : $folder->newFolder($part);
			if (!$next instanceof Folder) {
				throw new \RuntimeException("“{$part}” exists but isn’t a folder.");
			}
			$folder = $next;
		}
		return $folder;
	}
}
