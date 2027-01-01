<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Service\ApprovalService;
use OCA\CrewLedger\Service\EntryRules;
use OCA\CrewLedger\Service\SetupService;
use OCA\CrewLedger\Service\SignoffService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * Approvals and pay periods. Approvers and Nextcloud admins only.
 */
class ApprovalApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private ApprovalService $approvals,
		private SetupService $setup,
		private CompanyMapper $companies,
		private SignoffService $signoff,
		private ?string $userId,
		private \OCA\CrewLedger\Service\OfficeCorrectionService $corrections,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Timecard operations: approve, send back, office corrections. */
	private function guardTimecard(?int $companyId = null): DataResponse|Company|true {
		if (!$this->setup->canApproveTime($this->userId)) {
			return new DataResponse(['message' => 'Only timecard approvers can do this.'], Http::STATUS_FORBIDDEN);
		}
		if ($companyId === null) {
			return true;
		}
		/** @var ?Company $c */
		$c = $this->companies->getById($companyId);
		return $c ?? new DataResponse(['message' => 'Unknown company.'], Http::STATUS_NOT_FOUND);
	}

	/**
	 * Seeing the pay periods and a period's time: approvers and payroll (0.8.10).
	 * Payroll closes and reopens periods, so it needs the list and the sheets too;
	 * approving and sending back stay with approvers.
	 */
	private function guardPeriods(int $companyId): DataResponse|Company {
		if (!$this->setup->canApproveTime($this->userId) && !$this->setup->canPayroll($this->userId)) {
			return new DataResponse(['message' => 'Only timecard approvers and payroll can see this.'], Http::STATUS_FORBIDDEN);
		}
		/** @var ?Company $c */
		$c = $this->companies->getById($companyId);
		return $c ?? new DataResponse(['message' => 'Unknown company.'], Http::STATUS_NOT_FOUND);
	}

	/** Payroll operations: close/reopen periods, signoffs. */
	private function guardPayroll(?int $companyId = null): DataResponse|Company|true {
		if (!$this->setup->canPayroll($this->userId)) {
			return new DataResponse(['message' => 'Only payroll managers can do this.'], Http::STATUS_FORBIDDEN);
		}
		if ($companyId === null) {
			return true;
		}
		/** @var ?Company $c */
		$c = $this->companies->getById($companyId);
		return $c ?? new DataResponse(['message' => 'Unknown company.'], Http::STATUS_NOT_FOUND);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/periods/{companyId}')]
	public function periods(int $companyId): DataResponse {
		$c = $this->guardPeriods($companyId);
		return $c instanceof DataResponse ? $c : new DataResponse($this->approvals->periodList($c));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/approvals/{companyId}/{start}')]
	public function review(int $companyId, string $start): DataResponse {
		$c = $this->guardPeriods($companyId);
		if ($c instanceof DataResponse) {
			return $c;
		}
		if (!EntryRules::isPeriodStart($start, $c)) {
			return new DataResponse(['message' => 'That isn’t the first day of one of this company’s pay periods.'], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse($this->approvals->review($c, $start));
	}

	/** @param list<int> $ids */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/approvals/approve')]
	public function approve(array $ids, array $revisions = []): DataResponse {
		$g = $this->guardTimecard();
		return $g instanceof DataResponse ? $g : new DataResponse($this->approvals->approve(array_map('intval', $ids), (string)$this->userId, $revisions));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/approvals/send-back')]
	public function sendBack(int $id, string $note = '', ?int $revision = null): DataResponse {
		$g = $this->guardTimecard();
		if ($g instanceof DataResponse) {
			return $g;
		}
		$errors = $this->approvals->sendBack($id, $note, (string)$this->userId, $revision);
		return new DataResponse(['errors' => $errors], $errors ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_OK);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/approvals/unapprove')]
	public function unapprove(int $id, ?int $revision = null): DataResponse {
		$g = $this->guardTimecard();
		if ($g instanceof DataResponse) {
			return $g;
		}
		$errors = $this->approvals->unapprove($id, (string)$this->userId, $revision);
		return new DataResponse(['errors' => $errors], $errors ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_OK);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/approvals/reopen-job')]
	public function reopenJob(int $jobId): DataResponse {
		$g = $this->guardTimecard();
		return $g instanceof DataResponse ? $g : new DataResponse(['released' => $this->approvals->reopenJob($jobId, (string)$this->userId)]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/approvals/close')]
	public function close(int $companyId, string $start, bool $early = false): DataResponse {
		$c = $this->guardPayroll($companyId);
		if ($c instanceof DataResponse) {
			return $c;
		}
		$r = $this->approvals->close($c, $start, (string)$this->userId, $early);
		return new DataResponse($r, $r['errors'] ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_OK);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/approvals/reopen')]
	public function reopen(int $companyId, string $start, string $reason = ''): DataResponse {
		$c = $this->guardPayroll($companyId);
		if ($c instanceof DataResponse) {
			return $c;
		}
		$errors = $this->approvals->reopen($c, $start, $reason, (string)$this->userId);
		return new DataResponse(['errors' => $errors], $errors ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_OK);
	}

	/** The sales rep signed the sheet: mark it, with the scan if one was added (0.4.6). */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/approvals/signoff-signed')]
	public function signoffSigned(int $companyId, string $start, ?string $token = null, ?string $fileName = null): DataResponse {
		$c = $this->guardPayroll($companyId);
		if ($c instanceof DataResponse) {
			return $c;
		}
		@set_time_limit(0);
		$r = $this->signoff->markSigned($this->approvals->periodRow($c, $start), (string)$this->userId, $token, $fileName);
		return new DataResponse(['errors' => $r['errors']], $r['errors'] ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_OK);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/approvals/signoff-unsigned')]
	public function signoffUnsigned(int $companyId, string $start): DataResponse {
		$c = $this->guardPayroll($companyId);
		if ($c instanceof DataResponse) {
			return $c;
		}
		$errors = $this->signoff->unmark($this->approvals->periodRow($c, $start), (string)$this->userId);
		return new DataResponse(['errors' => $errors], $errors ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_OK);
	}

	// Office corrections (0.7.4): approvers add, change or remove anyone's hours with a reason.

	/** @param array<string, mixed> $entry workDate, jobId, hours, note, location, sitePlace, siteState, siteCounty, reason */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-hours')]
	public function officeAdd(int $personId, array $entry = []): DataResponse {
		$g = $this->guardTimecard();
		if ($g instanceof DataResponse) {
			return $g;
		}
		$r = $this->corrections->add($personId, (string)$this->userId, $entry);
		return new DataResponse($r, $r['errors'] ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_OK);
	}

	/** @param array<string, mixed> $entry as for officeAdd; missing keys keep what's there */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-hours/{id}')]
	public function officeChange(int $id, array $entry = []): DataResponse {
		$g = $this->guardTimecard();
		if ($g instanceof DataResponse) {
			return $g;
		}
		$r = $this->corrections->change($id, (string)$this->userId, $entry);
		return new DataResponse($r, $r['errors'] ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_OK);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-hours/{id}/remove')]
	public function officeRemove(int $id, string $reason = ''): DataResponse {
		$g = $this->guardTimecard();
		if ($g instanceof DataResponse) {
			return $g;
		}
		$e = $this->corrections->remove($id, (string)$this->userId, $reason);
		return new DataResponse(['errors' => $e], $e ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_OK);
	}
}
