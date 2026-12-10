<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Service\PayRateService;
use OCA\CrewLedger\Service\PtoService;
use OCA\CrewLedger\Service\SetupService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;

/**
 * Office: PTO hours (approvers and admins) and pay rates (only people ticked "Sees pay rates";
 * approver or admin alone isn't enough). 0.4.6.
 */
class PtoRatesApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private SetupService $setup,
		private PtoService $pto,
		private PayRateService $rates,
		private ITimeFactory $time,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function today(): string {
		return $this->time->getDateTime()->format('Y-m-d');
	}

	private function office(): ?DataResponse {
		return $this->setup->canManage($this->userId) ? null : new DataResponse(['message' => 'Only the office can see PTO hours.'], Http::STATUS_FORBIDDEN);
	}

	private function ratesDenied(): DataResponse {
		return new DataResponse(['message' => 'Only people ticked “Sees pay rates” can see pay rates.'], Http::STATUS_FORBIDDEN);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-pto')]
	public function pto(int $year = 0): DataResponse {
		if ($d = $this->office()) {
			return $d;
		}
		$year = $year ?: (int)substr($this->today(), 0, 4);
		return new DataResponse($this->pto->overview($year, $this->today()));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-pto-person')]
	public function ptoPerson(int $personId, int $year): DataResponse {
		if ($d = $this->office()) {
			return $d;
		}
		$p = $this->setup->person($personId);
		if ($p === null) {
			return new DataResponse(['message' => 'No such person.'], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse($this->pto->balance($p, $year));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-pto-line')]
	public function addPto(int $personId, int $year, string $kind, ?string $hours = null, ?string $note = null): DataResponse {
		if ($d = $this->office()) {
			return $d;
		}
		$r = $this->pto->addLine($personId, $year, $kind, $hours, $note, (string)$this->userId);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_CREATED : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-pto-remove')]
	public function removePto(int $id): DataResponse {
		if ($d = $this->office()) {
			return $d;
		}
		$r = $this->pto->removeLine($id, (string)$this->userId);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/** Who sees rates (or whether this person may turn them on for themselves), and the rates if they see them. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-rates')]
	public function rates(): DataResponse {
		if (!$this->setup->canManage($this->userId)) {
			return $this->ratesDenied();
		}
		if (!$this->rates->canSee($this->userId)) {
			$nobody = array_filter($this->rates->seers(), fn ($p) => (bool)$p->getActive()) === [];
			$me = $this->setup->personForUid((string)$this->userId);
			return new DataResponse(['sees' => false, 'nobodyYet' => $nobody,
				'canStart' => $nobody && $me !== null && (bool)$me->getIsApprover(), 'myPersonId' => $me?->getId()]);
		}
		return new DataResponse(['sees' => true, 'yearHours' => PayRateService::YEAR_HOURS] + $this->rates->overview($this->today()));
	}

	/** @param array<string, mixed> $data */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-rate')]
	public function saveRate(array $data): DataResponse {
		if (!$this->rates->canSee($this->userId)) {
			return $this->ratesDenied();
		}
		$r = $this->rates->save($data, (string)$this->userId);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-rate-remove')]
	public function removeRate(int $id): DataResponse {
		if (!$this->rates->canSee($this->userId)) {
			return $this->ratesDenied();
		}
		$errors = $this->rates->remove($id, (string)$this->userId);
		return new DataResponse(['errors' => $errors], $errors === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-rates-access')]
	public function access(int $personId, bool $on): DataResponse {
		if (!$this->setup->canManage($this->userId)) {
			return $this->ratesDenied();
		}
		$errors = $this->rates->setAccess($personId, $on, (string)$this->userId);
		return new DataResponse(['errors' => $errors], $errors === [] ? Http::STATUS_OK : Http::STATUS_FORBIDDEN);
	}
}
