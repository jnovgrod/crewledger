<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Service\PayRateService;
use OCA\CrewLedger\Service\ReportService;
use OCA\CrewLedger\Service\MoreReports;
use OCA\CrewLedger\Service\QboReports;
use OCA\CrewLedger\Service\ReportSheets;
use OCA\CrewLedger\Service\SetupService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;

/**
 * Office › Reports (0.5.0, spec 08). The office (approvers and admins) sees hours, materials, POs
 * and spend; labor cost, profit, wages and workers' comp only people ticked "Sees pay rates".
 */
class ReportApiController extends OCSController {
	/** report => [needs pay rates, folder, file title] */
	private const REPORTS = [
		'profit' => [false, null, 'Job profit'],
		'labor' => [true, 'payroll', 'Labor cost by job and person'],
		'utilization' => [false, 'reports', 'Overhead and utilization'],
		'comp' => [true, 'payroll', 'Workers comp by class'],
		'purchasing' => [false, 'reports', 'Open POs and spend by supplier'],
		// 0.6.0. Folder null = payroll reports when the report holds pay or labor cost, else reports.
		'winrate' => [false, 'reports', 'Quote win rate'],
		'pipeline' => [false, 'reports', 'Quote pipeline'],
		'overtime' => [false, null, 'Overtime'],
		'locality' => [false, null, 'Hours by state and locality'],
		'cross' => [false, null, 'Cross-company'],
		'pto' => [false, 'reports', 'PTO'],
		// 0.7.0, from QuickBooks. One company at a time.
		'month' => [true, 'payroll', 'Company month'],
		'commission' => [true, 'payroll', 'Sales rep commission'],
		// 0.8.8. Visual dashboard, no export.
		'dashboard' => [false, null, 'Job dashboard'],
	];

	/** 0.7.1: the reports office staff may run (no one's time, no pay). Job profit shows them no labor. */
	public const STAFF = ['profit', 'winrate', 'pipeline', 'purchasing', 'dashboard'];

	public function __construct(
		IRequest $request,
		private SetupService $setup,
		private PayRateService $rates,
		private ReportService $reports,
		private ReportSheets $sheets,
		private MoreReports $more,
		private QboReports $qboReports,
		private ITimeFactory $time,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function denied(string $msg = 'Only approvers can see reports.'): DataResponse {
		return new DataResponse(['message' => $msg], Http::STATUS_FORBIDDEN);
	}

	/** @return array{0: ?int, 1: string, 2: string, 3: ?string} company id (null = all combined), from, to, error */
	private function args(string $company, string $from, string $to): array {
		$today = $this->time->getDateTime()->format('Y-m-d');
		$re = '/^\d{4}-\d{2}-\d{2}$/';
		$from = preg_match($re, $from) ? $from : substr($today, 0, 4) . '-01-01';
		$to = preg_match($re, $to) ? $to : $today;
		$cid = $company === '' || $company === 'all' ? null : (int)$company;
		if ($cid !== null && !isset($this->reports->companyMap()[$cid])) {
			return [null, $from, $to, 'Unknown company.'];
		}
		if ($from > $to) {
			return [$cid, $from, $to, 'The start date is after the end date.'];
		}
		if ((new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > 3700) {
			return [$cid, $from, $to, 'Pick a range of ten years or less.'];
		}
		return [$cid, $from, $to, null];
	}

	/** What the Reports tab needs to start: companies, folders, who sees what. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-reports')]
	public function meta(int $year = 0): DataResponse {
		if (!$this->setup->canOffice($this->userId)) {
			return $this->denied();
		}
		$year = $year > 2000 ? $year : (int)$this->time->getDateTime()->format('Y');
		$seer = $this->rates->canSee($this->userId);
		$cos = array_values(array_map(fn ($c) => ['id' => (int)$c->getId(), 'code' => $c->getCode(), 'name' => $c->getName()], $this->reports->companyMap()));
		$periods = [];
		foreach ($cos as $c) {
			$periods[$c['id']] = $this->reports->compPeriods($c['id'], $year)['periods'];
		}
		$periods['all'] = $this->reports->compPeriods(null, $year)['periods'];
		return new DataResponse([
			'companies' => $cos,
			'seesRates' => $seer,
			'folders' => $this->sheets->folders(),
			'combinedName' => $this->reports->combinedName(),
			'qbo' => $this->qboReports->any(),
			'commissionPct' => $seer ? array_column(array_map(fn ($c) => [$c['id'], $this->qboReports->commissionPct($c['id'])], $cos), 1, 0) : [],
			'periods' => $periods,
			'year' => $year,
			'staffOnly' => !$this->setup->canManage($this->userId),
			'staffReports' => self::STAFF,
		]);
	}

	/** One report's figures for the screen. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-report')]
	public function report(string $report, string $company = '', string $from = '', string $to = '', string $which = 'closed'): DataResponse {
		$r = $this->build($report, $company, $from, $to, $which);
		return $r instanceof DataResponse ? $r : new DataResponse($r);
	}

	/** @return array<string, mixed>|DataResponse */
	private function build(string $report, string $company, string $from, string $to, string $which): array|DataResponse {
		if (!$this->setup->canOffice($this->userId)) {
			return $this->denied();
		}
		if (!$this->setup->canManage($this->userId) && !in_array($report, self::STAFF, true)) {
			return $this->denied('Office staff see the quote, PO and job profit reports; this one shows people’s time.');
		}
		if (!isset(self::REPORTS[$report])) {
			return new DataResponse(['message' => 'Unknown report.'], Http::STATUS_NOT_FOUND);
		}
		$seer = $this->rates->canSee($this->userId) && $this->setup->canManage($this->userId);
		if (self::REPORTS[$report][0] && !$seer) {
			return $this->denied('Only people ticked “Sees pay rates” can see this report: it shows wages or labor cost.');
		}
		[$cid, $from, $to, $err] = $this->args($company, $from, $to);
		if ($err !== null) {
			return new DataResponse(['message' => $err], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$which = $which === 'open' ? 'open' : 'closed';
		if (in_array($report, ['month', 'commission'], true) && $cid === null) {
			return new DataResponse(['message' => 'Pick one company: this report reads that company’s QuickBooks.'], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$data = match ($report) {
			'profit' => $this->qboReports->addToProfit($this->reports->jobProfit($cid, $from, $to, $which, $seer)),
			'month' => $this->qboReports->companyMonth((int)$cid, $from, $to),
			'commission' => $this->qboReports->commission((int)$cid, $from, $to),
			'labor' => $this->reports->laborByJob($cid, $from, $to),
			'utilization' => $this->reports->utilization($cid, $from, $to),
			'comp' => $this->reports->workersComp($cid, $from, $to),
			'purchasing' => $this->reports->purchasing($cid, $from, $to),
			'winrate' => $this->more->quoteWinRate($cid, $from, $to, (string)$this->userId),
			'pipeline' => $this->more->quotePipeline($cid, (string)$this->userId),
			'overtime' => $this->more->overtime($cid, $from, $to, $seer),
			'locality' => $this->more->locality($cid, $from, $to, $seer),
			'cross' => $this->more->crossCompany($from, $to, $seer),
			'pto' => $this->more->pto($cid, (int)substr($to, 0, 4)),
			'dashboard' => $this->reports->jobProfit($cid, $from, $to, $which, $seer),
		};
		if ($report === 'cross') {
			$cid = null; // always both ways
		}
		return $data + ['report' => $report, 'companyId' => $cid, 'from' => $from, 'to' => $to, 'which' => $which, 'withLabor' => $data['withLabor'] ?? $seer];
	}

	/** Save a report as .ods in the reports or payroll reports folder. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-report-export')]
	public function export(string $report, string $company = '', string $from = '', string $to = '', string $which = 'closed'): DataResponse {
		if ($report === 'dashboard') {
			return new DataResponse(['message' => 'The job dashboard is a visual report and cannot be saved as a file.'], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$r = $this->build($report, $company, $from, $to, $which);
		if ($r instanceof DataResponse) {
			return $r;
		}
		$co = $r['companyId'] === null ? ReportSheets::namePart($this->reports->combinedName()) : ReportSheets::namePart((string)$this->reports->companyMap()[$r['companyId']]->getCode());
		$title = self::REPORTS[$report][2];
		$folder = self::REPORTS[$report][1];
		if ($report === 'profit') {
			$title .= $r['which'] === 'open' ? ' (open jobs to date)' : ' (jobs closed)';
			// Labor $ per job can show roughly what one worker costs: payroll reports folder.
			$folder = $r['withLabor'] ? 'payroll' : 'reports';
		}
		if ($folder === null) {
			// Pay or labor cost on it (only for people who see pay rates) → payroll reports folder.
			$folder = !empty($r['withCost']) || !empty($r['withWages']) ? 'payroll' : 'reports';
		}
		$range = match (true) {
			$report === 'profit' && $r['which'] === 'open' => 'to ' . $r['to'],
			$report === 'pipeline' => 'on ' . $r['today'],
			$report === 'pto' => (string)$r['year'],
			default => $r['from'] . ' to ' . $r['to'],
		};
		$heading = ($r['companyId'] === null ? $this->reports->combinedName() . ' (combined)' : $this->reports->companyMap()[$r['companyId']]->getName()) . ' · ' . $title;
		$ods = match ($report) {
			'profit' => $this->sheets->profitSheet($r, $heading, $range),
			'labor' => $this->sheets->laborSheet($r, $heading, $range),
			'utilization' => $this->sheets->utilizationSheet($r, $heading, $range),
			'comp' => $this->sheets->compSheet($r, $heading, $range),
			'purchasing' => $this->sheets->purchasingSheet($r, $heading, $range),
			'winrate' => $this->sheets->winRateSheet($r, $heading, $range),
			'pipeline' => $this->sheets->pipelineSheet($r, $heading, $range),
			'overtime' => $this->sheets->overtimeSheet($r, $heading, $range),
			'locality' => $this->sheets->localitySheet($r, $heading, $range),
			'cross' => $this->sheets->crossSheet($r, $heading, $range),
			'pto' => $this->sheets->ptoSheet($r, $heading, $range),
			'month' => $this->sheets->monthSheet($r, $heading, $range),
			'commission' => $this->sheets->commissionSheet($r, $heading, $range),
		};
		try {
			$saved = $this->sheets->save((string)$this->userId, $folder, "$co $title $range", $ods->toString());
		} catch (\Throwable $e) {
			return new DataResponse(['message' => 'Couldn’t save the file: ' . $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse($saved + ['folder' => $folder]);
	}

	/** The sales rep commission percent for a company (empty = show the basis only). */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-report-commission')]
	public function commissionPct(int $companyId, string $pct = ''): DataResponse {
		if (!$this->setup->canPayroll($this->userId) || !$this->rates->canSee($this->userId)) {
			return $this->denied('Only people ticked “Sees pay rates” can set the commission.');
		}
		$r = $this->qboReports->saveCommissionPct($companyId, $pct);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/** Where a person's overtime premium for a week goes: a job (the hot job) or spread over the week. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-report-ot')]
	public function overtime(int $personId, string $week, ?int $jobId = null): DataResponse {
		if (!$this->setup->canPayroll($this->userId)) {
			return $this->denied();
		}
		$errors = $this->reports->setOtChoice($personId, $week, $jobId ?: null, (string)$this->userId);
		return new DataResponse(['errors' => $errors], $errors === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/** Where reports are saved, and what the companies together are called. The payroll reports folder can only be set by someone who sees pay rates. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-report-folders')]
	public function folders(?string $reports = null, ?string $payroll = null, ?string $combined = null): DataResponse {
		if (!$this->setup->canAdmin($this->userId)) {
			return $this->denied();
		}
		if ($payroll !== null && !$this->rates->canSee($this->userId)) {
			return $this->denied('Only people ticked “Sees pay rates” can set the payroll reports folder.');
		}
		if ($reports !== null) {
			$this->sheets->setFolder('reports', $reports);
		}
		if ($combined !== null) {
			$this->sheets->setCombinedName($combined);
		}
		if ($payroll !== null) {
			$this->sheets->setFolder('payroll', $payroll);
		}
		return new DataResponse(['folders' => $this->sheets->folders(), 'combinedName' => $this->reports->combinedName()]);
	}

	/** Type a job's sold value, hour budget and target margin (logged). */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-job-budget')]
	public function budget(int $jobId, ?string $soldValue = null, ?string $budgetHours = null, ?string $targetMargin = null, ?string $note = null): DataResponse {
		if (!$this->setup->canOffice($this->userId)) {
			return $this->denied();
		}
		$r = $this->reports->saveBudget($jobId, ['soldValue' => $soldValue, 'budgetHours' => $budgetHours, 'targetMargin' => $targetMargin, 'note' => $note], (string)$this->userId);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}
}
