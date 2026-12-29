<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Service\EntryRules;
use OCA\CrewLedger\Service\PayRateService;
use OCA\CrewLedger\Service\PwService;
use OCA\CrewLedger\Service\SetupService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * Prevailing-wage rates on a job (approvers and admins) and the pay check against them
 * (only people who see pay rates). 0.4.6.
 */
class PwApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private SetupService $setup,
		private PwService $pw,
		private PayRateService $rates,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function office(): ?DataResponse {
		return $this->setup->canOffice($this->userId) ? null : new DataResponse(['message' => 'Office only.'], Http::STATUS_FORBIDDEN);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-pw')]
	public function rates(int $jobId): DataResponse {
		if ($d = $this->office()) {
			return $d;
		}
		return new DataResponse(['rates' => $this->pw->rates($jobId), 'copyFrom' => $this->pw->jobsWithRates($jobId), 'seesRates' => $this->rates->canSee($this->userId)]);
	}

	/** @param array<string, mixed> $data */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-pw-rate')]
	public function save(array $data): DataResponse {
		if ($d = $this->office()) {
			return $d;
		}
		$r = $this->pw->save($data, (string)$this->userId);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-pw-rate-remove')]
	public function remove(int $id): DataResponse {
		if ($d = $this->office()) {
			return $d;
		}
		$r = $this->pw->remove($id, (string)$this->userId);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-pw-copy')]
	public function copy(int $fromJobId, int $toJobId): DataResponse {
		if ($d = $this->office()) {
			return $d;
		}
		$r = $this->pw->copyFrom($fromJobId, $toJobId, (string)$this->userId);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-pw-check')]
	public function check(int $jobId, string $from, string $to): DataResponse {
		if (!$this->setup->canPayroll($this->userId) || !$this->rates->canSee($this->userId)) {
			return new DataResponse(['message' => 'Only payroll managers who see pay rates can check pay against prevailing-wage rates.'], Http::STATUS_FORBIDDEN);
		}
		if (!EntryRules::isDate($from) || !EntryRules::isDate($to) || $from > $to) {
			return new DataResponse(['message' => 'Pick a date range.'], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse($this->pw->checkJob($jobId, $from, $to));
	}
}
