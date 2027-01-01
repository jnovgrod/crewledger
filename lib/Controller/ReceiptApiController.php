<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\EntryMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Service\EntryService;
use OCA\CrewLedger\Service\JobName;
use OCA\CrewLedger\Service\PurchasingService;
use OCA\CrewLedger\Service\ReceiptService;
use OCA\CrewLedger\Service\SetupService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * Receipts and supplier invoices (06): the phone's Receipts tab and the office's.
 */
class ReceiptApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private ReceiptService $receipts,
		private EntryService $entries,
		private SetupService $setup,
		private JobMapper $jobs,
		private CompanyMapper $companies,
		private EntryMapper $entryMapper,
		private PurchasingService $purchasing,
		private ?string $userId,
		private \OCA\CrewLedger\Service\SupplierService $supplierService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function uid(): string {
		return (string)$this->userId;
	}

	private function office(): bool {
		return $this->setup->canOffice($this->userId);
	}

	/**
	 * Your receipts, and what you need to add one: jobs and overhead codes, each company's cards,
	 * and the job you're on today.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/receipts')]
	public function mine(): DataResponse {
		if ($this->userId === null) {
			return new DataResponse([], Http::STATUS_UNAUTHORIZED);
		}
		$p = $this->entries->personForUser($this->uid());
		$office = $this->office();
		if ($p === null && !$office) {
			return new DataResponse(['message' => 'You are not set up in CrewLedger yet. Ask the office.'], Http::STATUS_FORBIDDEN);
		}
		$cos = [];
		foreach ($this->companies->findWhere([], 'code') as $c) {
			$cos[] = ['id' => (int)$c->getId(), 'code' => $c->getCode(), 'cards' => ReceiptService::cards($c)];
		}
		$own = ($office || $p?->getMultiCompany()) ? null : $p?->getCompanyId();
		$codes = array_column($cos, 'code', 'id');
		$jobs = [];
		foreach ($this->jobs->findWhere(['status' => 'open'], 'number') as $j) {
			if (in_array($j->getKind(), ['job', 'standing', 'overhead'], true) && ($own === null || $j->getCompanyId() === $own)) {
				$jobs[] = self::option($j, $codes[(int)$j->getCompanyId()] ?? null);
			}
		}
		// Today's job on their time sheet comes first.
		$today = null;
		if ($p !== null) {
			$e = $this->entryMapper->findWhere(['person_id' => (int)$p->getId(), 'work_date' => $this->entries->today()], 'id');
			$last = end($e);
			$today = $last ? (int)$last->getJobId() : null;
		}
		return new DataResponse([
			'receipts' => $this->receipts->mine($p, $this->uid()),
			'jobs' => $jobs,
			'companies' => $cos,
			'kinds' => ReceiptService::KINDS,
			'paid' => ReceiptService::PAID,
			'todayJobId' => $today,
			// 0.4.7: open POs a receipt can point to (material ordered ahead, paid at pickup). No prices.
			'pos' => array_map(fn ($po) => ['id' => $po['id'], 'number' => $po['number'], 'jobId' => $po['jobId'], 'supplierName' => $po['supplierName']],
				$this->purchasing->openForPhone($p, $office)),
			'office' => $office,
			// 0.7.3: suppliers each company has terms with (names and terms only), for "Invoiced"
			'terms' => $this->supplierService->termsForPhone(),
			// 0.8.11: suppliers suggested as the vendor is typed (names only), for the companies they see jobs of
			'suppliers' => (object)$this->supplierService->namesForPhone($own),
		]);
	}

	/** @return array<string, mixed> */
	private static function option(Job $j, ?string $code): array {
		return ['id' => (int)$j->getId(), 'companyId' => $j->getCompanyId(), 'number' => $j->getNumber(), 'kind' => $j->getKind(),
			'label' => JobName::full($j, $code)];
	}

	/** One piece of a photo or scan being uploaded (pieces of up to 1 MB, base64). */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/receipt-part')]
	public function part(string $token, int $index, string $data): DataResponse {
		if ($this->userId === null) {
			return new DataResponse([], Http::STATUS_UNAUTHORIZED);
		}
		$errors = $this->receipts->part($this->uid(), $token, $index, $data);
		return new DataResponse(['errors' => $errors], $errors === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/** @param array<string, mixed> $data */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/receipts')]
	public function add(array $data): DataResponse {
		$p = $this->userId === null ? null : $this->entries->personForUser($this->uid());
		$office = $this->office();
		if ($p === null && !$office) {
			return new DataResponse(['errors' => ['You are not set up in CrewLedger yet. Ask the office.']], Http::STATUS_FORBIDDEN);
		}
		$r = $this->receipts->add($p, $this->uid(), $data, $office);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_CREATED : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/** @param array<string, mixed> $data */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/receipt-update')]
	public function update(int $id, array $data): DataResponse {
		$p = $this->userId === null ? null : $this->entries->personForUser($this->uid());
		$r = $this->receipts->update($id, $p, $this->uid(), $this->office(), $data);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/receipt-remove')]
	public function remove(int $id): DataResponse {
		$p = $this->userId === null ? null : $this->entries->personForUser($this->uid());
		$errors = $this->receipts->remove($id, $p, $this->uid(), $this->office());
		return new DataResponse(['errors' => $errors], $errors === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/** The office list: by company, month, job, status, how paid, search. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-receipts')]
	public function officeList(?int $companyId = null, ?string $month = null, ?int $jobId = null, ?string $status = null, ?string $paidHow = null, ?string $q = null): DataResponse {
		if (!$this->office()) {
			return new DataResponse(['message' => 'Office only.'], Http::STATUS_FORBIDDEN);
		}
		return new DataResponse(['receipts' => $this->receipts->list(compact('companyId', 'month', 'jobId', 'status', 'paidHow', 'q'))]);
	}

	/** Mark a supplier invoice paid, or a personal purchase paid back; date empty = not yet. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-receipt-settle')]
	public function settle(int $id, ?string $date = null): DataResponse {
		if (!$this->office()) {
			return new DataResponse(['message' => 'Office only.'], Http::STATUS_FORBIDDEN);
		}
		$r = $this->receipts->settle($id, $date === '' ? null : $date, $this->uid());
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}
}
