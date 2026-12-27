<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Job;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;

/**
 * Files in a job's (or quote's) own folders that could go to a supplier (0.8.3): drawings, models and
 * pictures, as the person sees them in their Files. Purchasing papers and receipts are left out.
 */
class JobDrawings {
	public const KINDS = ['pdf', 'dwg', 'dxf', 'step', 'stp', 'igs', 'iges', 'sat', 'x_t', 'sldprt', 'ipt', 'png', 'jpg', 'jpeg', 'tif', 'tiff', 'zip'];
	private const LEAVE = ['purchasing', 'receipts', 'teams'];
	private const MAX = 300;

	public function __construct(
		private IRootFolder $root,
	) {
	}

	/** A name that looks like a paper with our prices on it. */
	public static function pricey(string $name): bool {
		return (bool)preg_match('/quote|quotation|estimate|cost|pric(e|ing)|proposal|invoice|budget|purchase.?order|(^|[^a-z])po([^a-z]|$)|contract|payroll/i', $name);
	}

	/** @return list<array{id: int, name: string, folder: string, size: int, pricey: bool}> */
	public function list(Job $job, string $uid): array {
		$out = [];
		$home = $this->root->getUserFolder($uid);
		$paths = array_merge([(string)$job->getFolderPath()], preg_split('/\R/', (string)$job->getCrewFolders()) ?: []);
		foreach (array_unique(array_filter(array_map(fn ($p) => trim($p, '/ '), $paths))) as $path) {
			try {
				$top = $home->get($path);
				if ($top instanceof Folder) {
					$this->walk($top, basename($path), 0, $out);
				}
			} catch (\Throwable) {
				// not there, or not for this person
			}
		}
		$out = array_values($out);
		usort($out, fn ($a, $b) => [$a['pricey'], $a['folder'], $a['name']] <=> [$b['pricey'], $b['folder'], $b['name']]);
		return $out;
	}

	/** The file by id, only if it's one of those offered to this person for this job. */
	public function get(Job $job, string $uid, int $id): ?File {
		foreach ($this->list($job, $uid) as $f) {
			if ($f['id'] === $id) {
				foreach ($this->root->getUserFolder($uid)->getById($id) as $n) {
					if ($n instanceof File) {
						return $n;
					}
				}
			}
		}
		return null;
	}

	private function walk(Folder $f, string $where, int $depth, array &$out): void {
		foreach ($f->getDirectoryListing() as $n) {
			if (count($out) >= self::MAX) {
				return;
			}
			if ($n instanceof Folder) {
				if ($depth < 4 && !in_array(mb_strtolower($n->getName()), self::LEAVE, true)) {
					$this->walk($n, $where . '/' . $n->getName(), $depth + 1, $out);
				}
			} elseif ($n instanceof File && !str_starts_with($n->getName(), '.') && in_array(strtolower(pathinfo($n->getName(), PATHINFO_EXTENSION)), self::KINDS, true)) {
				$out[(int)$n->getId()] = ['id' => (int)$n->getId(), 'name' => $n->getName(), 'folder' => $where, 'size' => (int)$n->getSize(), 'pricey' => self::pricey($n->getName())];
			}
		}
	}
}
