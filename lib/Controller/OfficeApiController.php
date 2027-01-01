<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Service\DeckService;
use OCA\CrewLedger\Service\ExportService;
use OCA\CrewLedger\Service\PeopleMerge;
use OCA\CrewLedger\Service\PayRateService;
use OCA\CrewLedger\Service\PtoService;
use OCA\CrewLedger\Service\SetupCounters;
use OCA\CrewLedger\Service\JobNumbers;
use OCA\CrewLedger\Service\QuoteService;
use OCA\CrewLedger\Service\SetupService;
use OCA\CrewLedger\Service\TalkService;
use OCA\CrewLedger\Service\WonService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * Office API. Approvers and Nextcloud admins for everything; people with the quote follow-up
 * setting for their own company's quotes only (follow-up, Won, Lost).
 */
class OfficeApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private SetupService $setup,
		private TalkService $talk,
		private QuoteService $quotes,
		private JobMapper $jobs,
		private CompanyMapper $companies,
		private WonService $won,
		private JobNumbers $numbers,
		private DeckService $deck,
		private ExportService $export,
		private PeopleMerge $merge,
		private SetupCounters $counters,
		private ITimeFactory $time,
		private PtoService $pto,
		private PayRateService $rates,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function denied(): DataResponse {
		return new DataResponse(['message' => 'Only the office can change setup.'], Http::STATUS_FORBIDDEN);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office/setup')]
	public function setup(): DataResponse {
		if (!$this->setup->canManage($this->userId)) {
			if ($this->setup->isOfficeStaff($this->userId)) {
				return new DataResponse($this->staffView());
			}
			$co = $this->setup->followUpCompany($this->userId);
			if ($co === null) {
				return $this->denied();
			}
			return new DataResponse($this->followUpView($co));
		}
		return new DataResponse($this->setup->all() + [
			'role' => 'office',
			'myRoles' => [
				'isTcApprover' => $this->setup->canApproveTime($this->userId),
				'isPayrollMgr' => $this->setup->canPayroll($this->userId),
				'isAdministrator' => $this->setup->canAdmin($this->userId),
			],
			'accounts' => $this->setup->accounts($this->userId),
			'talk' => $this->talk->available(),
			'deck' => $this->deck->available(),
			'quoteNext' => $this->quoteNext(),
			'jobNext' => $this->jobNext(),
			'seesRates' => $this->rates->canSee($this->userId),
			'ratesNobodyYet' => array_filter($this->rates->seers(), fn ($p) => (bool)$p->getActive()) === [],
		]);
	}

	/**
	 * What the follow-up role sees: their company's quotes and the jobs won from them;
	 * people's names only (for "quoted by"); no setup, pay or other companies' quotes.
	 *
	 * @return array<string, mixed>
	 */
	private function followUpView(int $companyId): array {
		$c = $this->companies->getById($companyId);
		$quotes = $this->jobs->findWhere(['company_id' => $companyId, 'kind' => 'quote'], 'number');
		$jobIds = array_filter(array_map(fn (Job $q) => $q->getWonJobId(), $quotes));
		$jobs = array_values(array_filter($this->jobs->findWhere(['company_id' => $companyId, 'kind' => 'job'], 'number'),
			fn (Job $j) => in_array($j->getId(), $jobIds, true)));
		$people = $this->setup->peopleNames();
		return [
			'role' => 'followup',
			'companies' => $c === null ? [] : [['id' => $c->getId(), 'code' => $c->getCode(), 'name' => $c->getName()]],
			'people' => $people,
			'jobs' => array_map(fn (Job $j) => $this->forFollowUp($j), array_merge($quotes, $jobs)),
		];
	}

	/** @return array<string, mixed> */
	private function forFollowUp(Job $j): array {
		$keep = ['id', 'companyId', 'number', 'kind', 'status', 'customer', 'description', 'sitePlace', 'siteState', 'salesRef', 'salesRep',
			'wonJobId', 'quoteId', 'folderPath', 'crewFolders', 'dueDate', 'estimatorId', 'workType', 'createdAt', 'followupDate',
			'followupNotes', 'wonSteps', 'wonAt', 'talkToken', 'soldValue', 'customerPo', 'quoteContact', 'quoteContactPhone'];
		return array_intersect_key($j->jsonSerialize(), array_flip($keep));
	}

	/**
	 * What office staff see (0.7.1): companies, jobs and quotes; people by name only (for pickers);
	 * no people's settings, pay or time.
	 *
	 * @return array<string, mixed>
	 */
	private function staffView(): array {
		$all = $this->setup->all();
		$keep = ['id', 'displayName', 'firstName', 'lastName', 'companyId', 'active', 'isForeman', 'role'];
		$all['people'] = array_map(fn ($p) => array_intersect_key($p, array_flip($keep)), $all['people']);
		return $all + [
			'role' => 'staff',
			'accounts' => [],
			'talk' => $this->talk->available(),
			'deck' => $this->deck->available(),
			'quoteNext' => $this->quoteNext(),
			'jobNext' => $this->jobNext(),
			'seesRates' => false,
			'ratesNobodyYet' => false,
		];
	}

	/** Approver/admin/office staff, or the follow-up role for this job's company. */
	private function canFollowUp(Job $j): bool {
		return $this->setup->canOffice($this->userId)
			|| ($this->setup->followUpCompany($this->userId) !== null && $this->setup->followUpCompany($this->userId) === $j->getCompanyId());
	}

	private function year(): int {
		return (int)$this->time->getDateTime()->format('Y');
	}

	/** @return array<int, array{job: string, salesPrefix: ?string}> company id => next job number */
	private function jobNext(): array {
		$out = [];
		foreach ($this->companies->findWhere([], 'code') as $c) {
			$out[$c->getId()] = [
				'job' => $this->numbers->peekNext($c, $this->year()),
				'salesPrefix' => trim((string)$c->getSalesRefPrefix()) ?: null,
			];
		}
		return $out;
	}

	/** @return array<int, string> company id => next quote number */
	private function quoteNext(): array {
		$out = [];
		foreach ($this->companies->findWhere([], 'code') as $c) {
			$out[$c->getId()] = $this->quotes->peekNext($c);
		}
		return $out;
	}

	/**
	 * @param string $kind company, person or job
	 * @param array<string, mixed> $data the fields to save; include id to update
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office/{kind}')]
	public function save(string $kind, array $data): DataResponse {
		if (!($kind === 'job' ? $this->setup->canOffice($this->userId) : $this->setup->canAdmin($this->userId))) {
			return $this->denied();
		}
		if ($kind === 'job' && ($data['status'] ?? null) === 'won') {
			$old = isset($data['id']) ? $this->jobs->getById((int)$data['id']) : null;
			if ($old === null || $old->getStatus() !== 'won') {
				return new DataResponse(['errors' => ['Use “Won” on the Quotes tab (or move the Deck card) so the job, folders and chat are made.']], Http::STATUS_UNPROCESSABLE_ENTITY);
			}
		}
		$r = $this->setup->save($kind, $data, (string)$this->userId);
		if ($r['errors'] !== []) {
			return new DataResponse(['errors' => $r['errors']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		if ($kind === 'job' && in_array($r['row']['kind'] ?? '', ['quote', 'job'], true) && ($r['row']['deckCardId'] ?? null)) {
			$j = $this->jobs->getById((int)$r['row']['id']);
			if ($j !== null) {
				$this->deck->ensureCard($j, (string)$this->userId);
			}
		}
		// Notes from the save (a corrected site updating hours, the closing week, Deck) go back with the row.
		return new DataResponse($r['row'] + ['saveNotes' => array_values($r['notes'] ?? [])]);
	}

	/**
	 * @param array<string, mixed> $file parsed setup file: companies, people, jobs
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-import')]
	public function import(array $file, bool $overwrite = false): DataResponse {
		if (!$this->setup->canAdmin($this->userId)) {
			return $this->denied();
		}
		$r = $this->setup->import($file, (string)$this->userId, $overwrite);
		$r['notes'] = array_merge($r['notes'] ?? [], $this->counters->apply($file));
		if ($this->pto->ensureUnpaidCodes() > 0) {
			$r['notes'][] = 'Added the unpaid time-off code UNP (shown as LWOP) next to VAC.';
		}
		return new DataResponse($r);
	}

	/**
	 * Two people on the list who are one person: everything of fromId moves to intoId, then fromId goes.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-people-merge')]
	public function mergePeople(int $fromId, int $intoId): DataResponse {
		if (!$this->setup->canAdmin($this->userId)) {
			return $this->denied();
		}
		$r = $this->merge->merge($fromId, $intoId, (string)$this->userId);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/**
	 * Everything CrewLedger keeps, for the office's own backup (approvers and admins only).
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-export')]
	public function export(): DataResponse {
		if (!$this->setup->canAdmin($this->userId)) {
			return $this->denied();
		}
		return new DataResponse($this->export->all($this->rates->canSee($this->userId)));
	}

	/**
	 * Create, link or unlink a job's Talk conversation.
	 *
	 * @param string $mode create, link or unlink
	 * @param string $token conversation token or link, for link
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-job-chat')]
	public function jobChat(int $jobId, string $mode = 'create', string $token = ''): DataResponse {
		if (!$this->setup->canOffice($this->userId)) {
			return $this->denied();
		}
		/** @var ?Job $job */
		$job = $this->jobs->getById($jobId);
		if ($job === null) {
			return new DataResponse(['message' => 'Unknown job.'], Http::STATUS_NOT_FOUND);
		}
		$errors = [];
		if ($mode === 'unlink') {
			$job->setTalkToken(null);
			$job = $this->jobs->update($job);
		} elseif ($mode === 'link') {
			// Accept a full link like https://cloud/call/abc123 or just the token.
			if (preg_match('#/call/([a-z0-9]+)#i', $token, $m)) {
				$token = $m[1];
			}
			$errors = $this->talk->linkRoom($job, $token, (string)$this->userId);
		} else {
			$errors = $this->talk->ensureJobRoom($job, (string)$this->userId)['errors'];
		}
		if ($errors !== []) {
			return new DataResponse(['errors' => $errors], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse($this->jobs->getById($jobId)?->jsonSerialize());
	}

	/**
	 * Find a job by company code and number and make sure it has a conversation. Used by the Teams import.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-job-chat-by-number')]
	public function jobChatByNumber(string $company, string $number): DataResponse {
		if (!$this->setup->canOffice($this->userId)) {
			return $this->denied();
		}
		$c = $this->companies->findOneWhere(['code' => strtoupper(trim($company))]);
		$job = $c === null ? null : ($this->jobs->findOneWhere(['company_id' => $c->getId(), 'number' => trim($number)])
			?? $this->jobs->findOneWhere(['company_id' => $c->getId(), 'number' => strtoupper(trim($number))]));
		if ($job === null) {
			return new DataResponse(['message' => 'No such job in CrewLedger.'], Http::STATUS_NOT_FOUND);
		}
		$r = $this->talk->ensureJobRoom($job, (string)$this->userId);
		if ($r['errors'] !== []) {
			return new DataResponse(['errors' => $r['errors']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$job = $r['job'];
		return new DataResponse($job->jsonSerialize() + [
			'crewFolder' => explode("\n", (string)$job->getCrewFolders())[0] ?: null,
		]);
	}

	/**
	 * Give every open job of a company its conversation.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-chat-sync')]
	public function chatSync(int $companyId): DataResponse {
		if (!$this->setup->canAdmin($this->userId)) {
			return $this->denied();
		}
		$made = 0;
		$errors = [];
		foreach ($this->jobs->findWhere(['company_id' => $companyId, 'status' => 'open'], 'number') as $job) {
			if ($job->getTalkToken() !== null || !in_array($job->getKind(), ['job', 'standing'], true)) {
				continue;
			}
			$r = $this->talk->ensureJobRoom($job, (string)$this->userId);
			if ($r['errors'] !== []) {
				$errors[] = $job->getNumber() . ': ' . implode(' ', $r['errors']);
			} else {
				$made++;
			}
		}
		return new DataResponse(['created' => $made, 'errors' => $errors]);
	}

	/**
	 * Make sure each company's crew group exists and matches the People list.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-crew-groups')]
	public function crewGroups(): DataResponse {
		if (!$this->setup->canAdmin($this->userId)) {
			return $this->denied();
		}
		$out = [];
		foreach ($this->companies->findWhere([]) as $c) {
			$g = $this->talk->syncCrewGroup($c);
			$out[$c->getCode()] = $g?->getGID();
		}
		return new DataResponse($out);
	}

	/**
	 * Add a quote: next number, quote folder in Estimating, copy of the estimate template.
	 *
	 * @param array<string, mixed> $data companyId and customer required
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-quote')]
	public function addQuote(array $data): DataResponse {
		if (!$this->setup->canOffice($this->userId)) {
			return $this->denied();
		}
		$r = $this->quotes->create($data, (string)$this->userId);
		if ($r['errors'] !== []) {
			return new DataResponse(['errors' => $r['errors']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$notes = $r['notes'];
		$row = $r['row'];
		$q = $this->jobs->getById((int)$row['id']);
		if ($q !== null && $this->deck->available()) {
			$notes = array_merge($notes, $this->deck->ensureCard($q, (string)$this->userId));
			$row = ($this->jobs->getById((int)$row['id']) ?? $q)->jsonSerialize();
		}
		return new DataResponse(['row' => $row, 'notes' => $notes, 'quoteNext' => $this->quoteNext()]);
	}

	/**
	 * Make (or find again) a quote's folder and estimate, e.g. after setting the quotes folder.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-quote-folder')]
	public function quoteFolder(int $jobId): DataResponse {
		if (!$this->setup->canOffice($this->userId)) {
			return $this->denied();
		}
		/** @var ?Job $job */
		$job = $this->jobs->getById($jobId);
		if ($job === null || $job->getKind() !== 'quote') {
			return new DataResponse(['message' => 'Unknown quote.'], Http::STATUS_NOT_FOUND);
		}
		$r = $this->quotes->ensureFolder($job, (string)$this->userId);
		if ($r['errors'] !== []) {
			return new DataResponse(['errors' => $r['errors']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse(['row' => $r['job']?->jsonSerialize(), 'notes' => $r['notes']]);
	}

	/**
	 * Set where this year's quote numbers continue from.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-quote-counter')]
	public function quoteCounter(int $companyId, int $next): DataResponse {
		if (!$this->setup->canAdmin($this->userId)) {
			return $this->denied();
		}
		$c = $this->companies->getById($companyId);
		if ($c === null) {
			return new DataResponse(['message' => 'Unknown company.'], Http::STATUS_NOT_FOUND);
		}
		$errors = $this->quotes->setNext($c, $next);
		if ($errors !== []) {
			return new DataResponse(['errors' => $errors], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse(['quoteNext' => $this->quoteNext()]);
	}

	private function quoteFor(int $jobId): ?Job {
		$j = $this->jobs->getById($jobId);
		return $j !== null && $j->getKind() === 'quote' ? $j : null;
	}

	/**
	 * Save a quote's follow-up date and notes. Approvers and the follow-up role.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-quote-followup')]
	public function followUp(int $jobId, ?string $followupDate = null, ?string $followupNotes = null): DataResponse {
		$q = $this->quoteFor($jobId);
		if ($q === null) {
			return new DataResponse(['message' => 'Unknown quote.'], Http::STATUS_NOT_FOUND);
		}
		if (!$this->canFollowUp($q)) {
			return $this->denied();
		}
		$r = $this->setup->save('job', ['id' => $jobId, 'followupDate' => $followupDate === '' ? null : $followupDate, 'followupNotes' => $followupNotes], (string)$this->userId);
		if ($r['errors'] !== []) {
			return new DataResponse(['errors' => $r['errors']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse(['row' => $this->forFollowUp($this->jobs->getById($jobId))]);
	}

	/**
	 * Won: make the job, then do the folder, estimate, crew folder, chat and card steps.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-quote-won')]
	public function markWon(int $jobId, ?string $salesNumber = null, ?string $customerPo = null): DataResponse {
		$q = $this->quoteFor($jobId);
		if ($q === null) {
			return new DataResponse(['message' => 'Unknown quote.'], Http::STATUS_NOT_FOUND);
		}
		if (!$this->canFollowUp($q)) {
			return $this->denied();
		}
		$r = $this->won->markWon($q, (string)$this->userId, 'quotes tab', $salesNumber, $customerPo);
		if ($r['job'] === null) {
			return new DataResponse(['errors' => $r['errors']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		@set_time_limit(0);
		$f = $this->won->finish($r['job'], (string)$this->userId);
		return new DataResponse([
			'quote' => $this->forFollowUp($this->jobs->getById($jobId)),
			'job' => $this->forFollowUp($f['job']),
			'steps' => $f['steps'],
		]);
	}

	/**
	 * Add a job by hand: next number from the counter (or a typed / sales rep's number), then its
	 * office folder, crew folder, chat and Deck card, as for a won quote.
	 *
	 * @param array<string, mixed> $data
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-new-job')]
	public function newJob(array $data): DataResponse {
		if (!$this->setup->canOffice($this->userId)) {
			return $this->denied();
		}
		$r = $this->won->newJob($data, (string)$this->userId);
		if ($r['job'] === null) {
			return new DataResponse(['errors' => $r['errors']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		@set_time_limit(0);
		$f = $this->won->finish($r['job'], (string)$this->userId);
		return new DataResponse(['job' => $f['job']->jsonSerialize(), 'steps' => $f['steps'], 'jobNext' => $this->jobNext()]);
	}

	/**
	 * Retry the Won steps that didn't work (e.g. after fixing a folder setting).
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-job-finish')]
	public function finishWon(int $jobId): DataResponse {
		$job = $this->jobs->getById($jobId);
		if ($job === null || $job->getKind() !== 'job' || (!$job->getQuoteId() && ($this->won->steps($job)['via'] ?? '') !== 'new job')) {
			return new DataResponse(['message' => 'Unknown won job.'], Http::STATUS_NOT_FOUND);
		}
		if (!$this->canFollowUp($job)) {
			return $this->denied();
		}
		@set_time_limit(0);
		$f = $this->won->finish($job, (string)$this->userId);
		return new DataResponse(['job' => $this->forFollowUp($f['job']), 'steps' => $f['steps']]);
	}

	/** Make (or fix) a quote's chat: the office and estimator in it, the quote's Pictures folder shared in. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-quote-chat')]
	public function quoteChat(int $jobId): DataResponse {
		$q = $this->quoteFor($jobId);
		if ($q === null) {
			return new DataResponse(['message' => 'Unknown quote.'], Http::STATUS_NOT_FOUND);
		}
		if (!$this->setup->canOffice($this->userId)) {
			return $this->denied();
		}
		$r = $this->talk->ensureQuoteRoom($q, (string)$this->userId, (string)$this->userId);
		if ($r['quote'] === null) {
			return new DataResponse(['errors' => $r['errors']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse(['row' => $r['quote']->jsonSerialize(), 'notes' => $r['errors']]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-quote-lost')]
	public function markLost(int $jobId): DataResponse {
		$q = $this->quoteFor($jobId);
		if ($q === null) {
			return new DataResponse(['message' => 'Unknown quote.'], Http::STATUS_NOT_FOUND);
		}
		if (!$this->canFollowUp($q)) {
			return $this->denied();
		}
		$err = $this->won->markLost($q, (string)$this->userId, 'quotes tab');
		if ($err !== null) {
			return new DataResponse(['errors' => [$err]], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$q = $this->jobs->getById($jobId);
		$notes = $this->deck->ensureCard($q, (string)$this->userId);
		return new DataResponse(['row' => $this->forFollowUp($q), 'notes' => $notes]);
	}

	/**
	 * Set where a company's job numbers continue from. (Sales rep job numbers are typed in at Won.)
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-job-counter')]
	public function jobCounter(int $companyId, int $next): DataResponse {
		if (!$this->setup->canAdmin($this->userId)) {
			return $this->denied();
		}
		$c = $this->companies->getById($companyId);
		if ($c === null) {
			return new DataResponse(['message' => 'Unknown company.'], Http::STATUS_NOT_FOUND);
		}
		$errors = $this->numbers->setNext($c, $next, $this->year());
		if ($errors !== []) {
			return new DataResponse(['errors' => $errors], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse(['jobNext' => $this->jobNext()]);
	}

	/**
	 * Give every open quote of a company a Deck card (e.g. quotes added before Deck was set up).
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-deck-cards')]
	public function deckCards(int $companyId): DataResponse {
		if (!$this->setup->canOffice($this->userId)) {
			return $this->denied();
		}
		$made = 0;
		$notes = [];
		foreach ($this->jobs->findWhere(['company_id' => $companyId, 'kind' => 'quote', 'status' => 'open'], 'number') as $q) {
			$had = $q->getDeckCardId();
			$n = $this->deck->ensureCard($q, (string)$this->userId);
			if ($n !== []) {
				$notes = array_merge($notes, [$q->getNumber() . ': ' . implode(' ', $n)]);
			} elseif (!$had) {
				$made++;
			}
		}
		return new DataResponse(['created' => $made, 'notes' => array_values(array_unique($notes))]);
	}

	/**
	 * Site hours that don't match their job's site, and jobs whose state isn't a US state (0.7.2).
	 * Any of the three office roles (0.8.10; 0.8.7 had left it to administrators,
	 * but it sits on Approve time, where approvers and payroll see it).
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-site-hours')]
	public function siteHours(): DataResponse {
		if (!$this->setup->canManage($this->userId)) {
			return $this->denied();
		}
		return new DataResponse($this->setup->siteMismatches());
	}

	/** @param list<int> $jobIds */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-site-hours/fix')]
	public function fixSiteHours(array $jobIds = []): DataResponse {
		if (!$this->setup->canManage($this->userId)) {
			return $this->denied();
		}
		$r = $this->setup->fixSiteHours(array_values(array_filter($jobIds, 'is_numeric')), (string)$this->userId);
		return new DataResponse($r + $this->setup->siteMismatches());
	}
}
