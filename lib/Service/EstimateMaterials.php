<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\EstLink;
use OCA\CrewLedger\Db\EstLinkMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Db\Material;
use OCA\CrewLedger\Db\MaterialMapper;
use OCA\CrewLedger\Export\EstimateReader;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;

/**
 * Keeps a job's (or quote's) material list in step with its estimate .ods (0.8.3). The .ods is the
 * master and is only read. When it has changed, the office sees what's new, different or gone and
 * presses Update; nothing moves before that. A line that's on a PO is never changed: it's flagged.
 *
 * Each line from the estimate keeps what the estimate said when it was last read (est_data), so a
 * change made here (a clearer wording, a rounded quantity) stays until the estimate changes that
 * same thing.
 */
class EstimateMaterials {
	/** What's compared, and what the office calls it. */
	private const FIELDS = ['text' => 'item', 'item' => 'wording', 'shape' => 'shape', 'size' => 'size', 'grade' => 'grade', 'length' => 'length', 'qty' => 'quantity', 'unit' => 'unit',
		'weight' => 'weight', 'parts' => 'part count', 'note' => 'note', 'type' => 'supplier type'];

	public function __construct(
		private IRootFolder $root,
		private WonService $won,
		private PurchasingService $purchasing,
		private SupplierTypes $types,
		private MaterialMapper $materials,
		private EstLinkMapper $links,
		private JobMapper $jobs,
		private AuditMapper $audit,
		private ITimeFactory $time,
	) {
	}

	private function link(Job $job): EstLink {
		$l = $this->links->findOneWhere(['job_id' => (int)$job->getId()]);
		if ($l === null) {
			$l = new EstLink();
			$l->setJobId((int)$job->getId());
		}
		return $l;
	}

	private function keep(EstLink $l): void {
		$l->getId() ? $this->links->update($l) : $this->links->insert($l);
	}

	/** @return list<File> the spreadsheets in the job's folder (and one level down), as the person sees them */
	private function sheets(Job $job, string $uid): array {
		$out = [];
		try {
			$top = $this->root->getUserFolder($uid)->get(trim((string)$job->getFolderPath(), '/'));
		} catch (\Throwable) {
			return [];
		}
		if (!$top instanceof Folder || trim((string)$job->getFolderPath(), '/ ') === '') {
			return [];
		}
		$look = function (Folder $f, int $depth) use (&$look, &$out): void {
			foreach ($f->getDirectoryListing() as $n) {
				if ($n instanceof File && str_ends_with(mb_strtolower($n->getName()), '.ods') && !str_starts_with($n->getName(), '.')) {
					$out[] = $n;
				} elseif ($n instanceof Folder && $depth < 1) {
					$look($n, $depth + 1);
				}
			}
		};
		$look($top, 0);
		return array_slice($out, 0, 30);
	}

	private function mine(int $fileId, string $uid): ?File {
		foreach ($this->root->getUserFolder($uid)->getById($fileId) as $n) {
			if ($n instanceof File) {
				return $n;
			}
		}
		return null;
	}

	/** The estimate: the one picked by hand, else the one named so, else the only spreadsheet with lines to buy. */
	private function file(Job $job, EstLink $link, string $uid): ?File {
		if ($link->getFileId() && ($link->getPicked() || $link->getReadAt())) {
			$f = $this->mine((int)$link->getFileId(), $uid);
			if ($f !== null) {
				return $f;
			}
		}
		$quote = $job->getQuoteId() ? $this->jobs->getById((int)$job->getQuoteId()) : null;
		$named = $this->won->findEstimate($job, $job->getKind() === 'quote' ? $job : $quote, $uid);
		if ($named !== null) {
			return $named;
		}
		$fit = array_values(array_filter($this->sheets($job, $uid), fn (File $f) => (EstimateReader::read($f->getContent())['lines'] ?? []) !== []));
		return count($fit) === 1 ? $fit[0] : null;
	}

	/** @return array<string, mixed> the estimate's line as it's kept on a material line */
	private function data(array $l): array {
		$d = [];
		foreach (array_keys(self::FIELDS) as $f) {
			$d[$f] = $f === 'type' ? $this->types->find($l['typeText'] ?? null) : ($l[$f] ?? null);
		}
		return $d;
	}

	private static function current(Material $m, string $f, array $was): mixed {
		$v = match ($f) {
			'text' => $was['text'] ?? null,
			'qty' => $m->getQty() === null ? null : EstimateReader::num((float)$m->getQty()),
			'weight' => $m->getWeight() === null || $m->getWeight() === '' ? null : EstimateReader::num((float)$m->getWeight()),
			default => $m->{'get' . ucfirst($f)}(),
		};
		return $v === '' ? null : $v;
	}

	/**
	 * What the estimate has against the list.
	 *
	 * @param list<array<string, mixed>> $lines
	 * @param array<int, list<string>> $onPo material id => PO numbers
	 * @param array<string, string> $skipped
	 * @return list<array<string, mixed>>
	 */
	private function diff(Job $job, array $lines, array $onPo, array $skipped): array {
		$have = [];
		foreach ($this->materials->findWhere(['job_id' => (int)$job->getId()], 'id') as $m) {
			if ($m->getEstSrc() !== null) {
				$have[(int)$m->getId()] = [$m, json_decode((string)$m->getEstData(), true) ?: []];
			}
		}
		$pairs = [];
		$left = $lines;
		// The same line first, then the closest wording among what's left.
		foreach ($left as $i => $l) {
			foreach ($have as $id => [$m, $was]) {
				if (($was['key'] ?? null) === $l['key']) {
					$pairs[$id] = $l;
					unset($left[$i], $have[$id]);
					break;
				}
			}
		}
		foreach ($left as $i => $l) {
			$best = null;
			$top = 72.0;
			foreach ($have as $id => [$m, $was]) {
				if ($m->getEstSrc() !== $l['src']) {
					continue;
				}
				similar_text(EstimateReader::norm((string)($was['text'] ?? '')), EstimateReader::norm($l['text']), $pc);
				if ($pc > $top) {
					[$best, $top] = [$id, $pc];
				}
			}
			if ($best !== null) {
				$pairs[$best] = $l;
				unset($left[$i], $have[$best]);
			}
		}
		$out = [];
		foreach ($pairs as $id => $l) {
			$m = $this->materials->getById($id);
			$was = json_decode((string)$m->getEstData(), true) ?: [];
			$new = $this->data($l);
			$fields = [];
			foreach (self::FIELDS as $f => $label) {
				$a = $was[$f] ?? null;
				$b = $new[$f];
				if ((string)$a === (string)$b || ($f === 'type' && $b === null) || ($f === 'item' && (string)($was['text'] ?? '') !== $new['text'])) {
					continue;
				}
				$now = self::current($m, $f, $was);
				$show = fn ($v) => $f === 'type' ? ($this->types->all()[(string)$v] ?? '') : (string)$v;
				$here = (string)$now !== (string)$a && (string)$now !== (string)$b ? $show($now) : null;
				if ($f === 'text') {
					$here = (string)$m->getItem() !== (string)($was['item'] ?? '') ? (string)$m->getItem() : null;
				}
				$fields[] = ['field' => $label, 'from' => $show($a), 'to' => $show($b), 'here' => $here];
			}
			if ($fields !== []) {
				$out[] = ['id' => 'chg:' . $id, 'kind' => 'changed', 'what' => $l['text'], 'fields' => $fields, 'onPo' => $onPo[$id] ?? [], 'materialId' => $id, 'line' => $l, 'data' => $new];
			}
		}
		foreach ($have as $id => [$m, $was]) {
			$out[] = ['id' => 'gone:' . $id, 'kind' => 'gone', 'what' => (string)($was['text'] ?? PurchasingService::describe($m)), 'fields' => [], 'onPo' => $onPo[$id] ?? [], 'materialId' => $id];
		}
		foreach ($left as $l) {
			if (($skipped[$l['key']] ?? null) !== self::mark($l)) {
				$out[] = ['id' => 'new:' . sha1($l['key']), 'kind' => 'new', 'what' => (string)($l['item'] ?? $l['text']), 'qty' => $l['qty'] . ' ' . $l['unit'], 'info' => $l['info'], 'cat' => $l['cat'], 'fields' => [], 'onPo' => [],
					'type' => $this->types->find($l['typeText'] ?? null) ?? $this->types->guess($l['text'] . ' ' . ($l['grade'] ?? ''), $l['cat']), 'line' => $l, 'data' => $this->data($l)];
			}
		}
		return $out;
	}

	private static function mark(array $l): string {
		return sha1((string)json_encode([$l['text'], $l['qty'], $l['unit']]));
	}

	/** @return array<int, list<string>> */
	private function onPo(Job $job): array {
		$out = [];
		foreach ($this->purchasing->materials((int)$job->getId()) as $m) {
			if ($m['orderedOn'] !== []) {
				$out[(int)$m['id']] = $m['orderedOn'];
			}
		}
		return $out;
	}

	/**
	 * How the list stands against the estimate.
	 * state: none (no estimate found), empty (nothing to buy in it), new (never read), changed, current.
	 *
	 * @return array<string, mixed>
	 */
	public function status(Job $job, string $uid): array {
		$link = $this->link($job);
		$none = ['state' => 'none', 'file' => null, 'changes' => [], 'notes' => [], 'skipped' => 0, 'readAt' => $link->getReadAt(), 'canPick' => false];
		if (!in_array($job->getKind(), ['job', 'standing', 'quote'], true)) {
			return $none;
		}
		$file = $this->file($job, $link, $uid);
		if ($file === null) {
			$n = count($this->sheets($job, $uid));
			return ['canPick' => $n > 0, 'notes' => $link->getReadAt() ? ['The estimate this list came from isn’t where it was, or you can’t open it. The list stays as it is.'] : []] + $none;
		}
		$skipped = json_decode((string)$link->getSkipped(), true) ?: [];
		// The file's contents, compared whole: Nextcloud's etag can stay the same over two quick saves.
		$data = $file->getContent();
		$stamp = sha1($data);
		$base = ['file' => ['id' => (int)$file->getId(), 'name' => $file->getName(), 'path' => $this->root->getUserFolder($uid)->getRelativePath($file->getPath()), 'savedAt' => $file->getMTime()],
			'etag' => $stamp, 'skipped' => count($skipped), 'canPick' => true] + $none;
		$same = $link->getReadAt() !== null && (int)$link->getFileId() === (int)$file->getId();
		if ($same && $link->getEtag() === $stamp) {
			return ['state' => 'current'] + $base;
		}
		$r = EstimateReader::read($data);
		if ($r === null) {
			return ['state' => 'none', 'notes' => ['“' . $file->getName() . '” couldn’t be read. Is it an .ods file?']] + $base;
		}
		if ($r['lines'] === [] && !$same) {
			return ['state' => 'empty', 'notes' => ['“' . $file->getName() . '” has no lines to buy yet (Material or Outside lines with a quantity).']] + $base;
		}
		foreach (array_unique(array_filter(array_column($r['lines'], 'typeText'))) as $t) {
			if ($this->types->find($t) === null) {
				$r['notes'][] = '“' . $t . '” isn’t one of the supplier types (Purchasing › Suppliers).';
			}
		}
		$changes = $this->diff($job, $r['lines'], $this->onPo($job), $skipped);
		if ($changes === [] && $same) {
			// Saved again, or moved with its folder, with nothing to buy changed.
			$link->setEtag($stamp);
			$this->keep($link);
			return ['state' => 'current'] + $base;
		}
		return ['state' => $link->getReadAt() === null ? 'new' : 'changed', 'units' => $r['units'], 'unitsFound' => $r['unitsFound'], 'notes' => $r['notes'],
			'changes' => array_map(fn ($c) => array_diff_key($c, ['line' => 1, 'data' => 1]), $changes)] + $base;
	}

	/**
	 * Bring the ticked changes into the list. Those left unticked stay as they are here and aren't
	 * offered again until the estimate changes them again.
	 *
	 * @param list<string> $take change ids
	 * @return array{errors: list<string>, added?: int, changed?: int, removed?: int, flagged?: int}
	 */
	public function apply(Job $job, string $etag, array $take, string $uid): array {
		$link = $this->link($job);
		$file = $this->file($job, $link, $uid);
		if ($file === null) {
			return ['errors' => ['The estimate isn’t where it was.']];
		}
		$data = $file->getContent();
		$stamp = sha1($data);
		if ($stamp !== $etag) {
			return ['errors' => ['The estimate was saved again since you opened this. Look at the changes again.']];
		}
		$r = EstimateReader::read($data);
		if ($r === null) {
			return ['errors' => ['The estimate couldn’t be read.']];
		}
		$take = array_flip(array_filter($take, 'is_string'));
		$skipped = json_decode((string)$link->getSkipped(), true) ?: [];
		$now = $this->time->getTime();
		$n = ['added' => 0, 'changed' => 0, 'removed' => 0, 'flagged' => 0];
		$sort = 0;
		foreach ($this->materials->findWhere(['job_id' => (int)$job->getId()]) as $m) {
			$sort = max($sort, (int)$m->getSort());
		}
		$onPo = $this->onPo($job);
		foreach ($this->diff($job, $r['lines'], $onPo, $skipped) as $c) {
			$yes = isset($take[$c['id']]);
			if ($c['kind'] === 'new') {
				$l = $c['line'];
				if (!$yes) {
					$skipped[$l['key']] = self::mark($l);
					continue;
				}
				unset($skipped[$l['key']]);
				$m = new Material();
				$m->setJobId((int)$job->getId());
				$m->setSort(++$sort);
				$this->fill($m, $c['data'], array_keys(self::FIELDS));
				$m->setType($c['type']);
				$m->setEstSrc($l['src']);
				$m->setCreatedBy($uid);
				$m->setCreatedAt($now);
				$this->stamp($m, $c, $now);
				$this->materials->insert($m);
				$n['added']++;
				continue;
			}
			$m = $this->materials->getById($c['materialId']);
			$po = $onPo[$c['materialId']] ?? [];
			$on = 'On PO ' . implode(', ', $po) . '.';
			if ($c['kind'] === 'gone') {
				if ($yes && $po === []) {
					$this->log('material', (int)$m->getId(), 'remove', $uid, ['estimate' => $file->getName(), 'material' => $m->jsonSerialize()]);
					$this->materials->delete($m);
					$n['removed']++;
					continue;
				}
				// Kept: from now on a line of its own, like one typed here.
				$m->setEstSrc(null);
				$m->setEstData(null);
				if ($po !== []) {
					$m->setEstFlag('No longer in the estimate. ' . $on);
					$n['flagged']++;
				}
				$m->setUpdatedAt($now);
				$this->materials->update($m);
				continue;
			}
			$was = json_decode((string)$m->getEstData(), true) ?: [];
			if ($po !== []) {
				$m->setEstFlag('The estimate changed: ' . implode(', ', array_map(fn ($f) => $f['field'] . ' ' . ($f['from'] !== '' ? $f['from'] : 'empty') . ' → ' . ($f['to'] !== '' ? $f['to'] : 'empty'), $c['fields'])) . '. ' . $on);
				$n['flagged']++;
			} elseif ($yes) {
				$before = $m->jsonSerialize();
				$this->fill($m, $c['data'], array_filter(array_keys(self::FIELDS), fn ($f) => (string)($was[$f] ?? '') !== (string)$c['data'][$f] && !($f === 'type' && $c['data'][$f] === null)));
				$m->setEstFlag(null);
				$this->log('material', (int)$m->getId(), 'estimate', $uid, ['before' => $before, 'file' => $file->getName()]);
				$n['changed']++;
			}
			$this->stamp($m, $c, $now);
			$this->materials->update($m);
		}
		$link->setFileId((int)$file->getId());
		$link->setEtag($stamp);
		$link->setSkipped($skipped === [] ? null : (string)json_encode($skipped));
		$link->setReadBy($uid);
		$link->setReadAt($now);
		$this->keep($link);
		$this->log('job', (int)$job->getId(), 'estimate_materials', $uid, ['file' => $file->getName()] + $n);
		return ['errors' => []] + $n;
	}

	/** @param array<int, string> $fields */
	private function fill(Material $m, array $data, array $fields): void {
		foreach ($fields as $f) {
			if ($f !== 'text') {
				$m->{'set' . ucfirst($f)}($data[$f]);
			}
		}
	}

	private function stamp(Material $m, array $c, int $now): void {
		$m->setEstData((string)json_encode(['key' => $c['line']['key']] + $c['data'], JSON_UNESCAPED_UNICODE));
		$m->setEstInfo($c['line']['info']);
		$m->setUpdatedAt($now);
	}

	/** @return list<array{id: int, name: string, path: string, lines: int}> the spreadsheets to pick from */
	public function choices(Job $job, string $uid): array {
		$home = $this->root->getUserFolder($uid);
		return array_map(fn (File $f) => ['id' => (int)$f->getId(), 'name' => $f->getName(), 'path' => (string)$home->getRelativePath($f->getPath()), 'lines' => count(EstimateReader::read($f->getContent())['lines'] ?? [])], $this->sheets($job, $uid));
	}

	/** @return list<string> errors */
	public function pick(Job $job, int $fileId, string $uid): array {
		foreach ($this->sheets($job, $uid) as $f) {
			if ((int)$f->getId() === $fileId) {
				$l = $this->link($job);
				$l->setFileId($fileId);
				$l->setPicked(true);
				$l->setEtag(null);
				$this->keep($l);
				$this->log('job', (int)$job->getId(), 'estimate_file', $uid, ['file' => $f->getName()]);
				return [];
			}
		}
		return ['That file isn’t in the job’s folder.'];
	}

	/** Offer the lines left out before again. */
	public function offerAgain(Job $job): void {
		$l = $this->link($job);
		$l->setSkipped(null);
		$l->setEtag(null);
		$this->keep($l);
	}

	public function clearFlag(int $materialId, string $uid): void {
		$m = $this->materials->getById($materialId);
		if ($m !== null && $m->getEstFlag() !== null) {
			$this->log('material', $materialId, 'estimate_seen', $uid, ['flag' => $m->getEstFlag()]);
			$m->setEstFlag(null);
			$this->materials->update($m);
		}
	}

	private function log(string $entity, int $id, string $action, string $uid, array $data): void {
		$a = new Audit();
		$a->setEntity($entity);
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($uid);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
