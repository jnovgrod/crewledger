<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Export\SheetReader;
use OCA\CrewLedger\Service\EntryService;
use OCA\CrewLedger\Service\EstimateMaterials;
use OCA\CrewLedger\Service\PurchaseDocs;
use OCA\CrewLedger\Service\PurchasingService;
use OCA\CrewLedger\Service\ReceiptService;
use OCA\CrewLedger\Service\SetupService;
use OCA\CrewLedger\Service\SupplierService;
use OCA\CrewLedger\Service\SupplierTypes;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * Purchasing (06; 0.4.7). Suppliers, material lists, quote requests and POs are the office's
 * (approvers and admins). Receiving material against a PO is open to anyone set up in CrewLedger,
 * for their own company's POs, without prices.
 */
class PurchasingApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private SetupService $setup,
		private SupplierService $suppliers,
		private PurchasingService $purchasing,
		private ReceiptService $receipts,
		private EntryService $entries,
		private JobMapper $jobs,
		private CompanyMapper $companies,
		private EstimateMaterials $estimates,
		private SupplierTypes $types,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function office(): bool {
		return $this->setup->canOffice($this->userId);
	}

	private function denied(): DataResponse {
		return new DataResponse(['message' => 'Office only.'], Http::STATUS_FORBIDDEN);
	}

	/** @param array{errors: list<string>} $r */
	private static function reply(array $r, int $ok = Http::STATUS_OK): DataResponse {
		return new DataResponse($r, $r['errors'] === [] ? $ok : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	// --- suppliers -------------------------------------------------------------------------------

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-suppliers')]
	public function suppliers(): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		return new DataResponse(['suppliers' => $this->suppliers->list(), 'types' => $this->types->list()]);
	}

	/** @param array<string, mixed> $data */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-supplier')]
	public function saveSupplier(array $data): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		return self::reply($this->suppliers->save($data, (string)$this->userId));
	}

	/** Which supplier a typed vendor means, or may be another name for (0.8.11). */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-supplier-match')]
	public function matchSupplier(string $name, int $companyId, ?int $poId = null): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		$po = $poId ? $this->purchasing->getPo($poId) : null;
		return new DataResponse($this->suppliers->lookUp($name, $companyId, $po === null ? null : (int)$po->getSupplierId()));
	}

	/** "Same as …?" (0.8.11): remember $name for the supplier, or with a receipt the name typed on it, and tie that receipt. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-supplier-name')]
	public function learnName(int $supplierId, string $name = '', ?int $receiptId = null): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		return self::reply($receiptId ? $this->receipts->sameAs($receiptId, $supplierId, (string)$this->userId)
			: $this->suppliers->learnName($supplierId, $name, (string)$this->userId));
	}

	/** Take a learned name off a supplier (0.8.11). */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-supplier-name-remove')]
	public function forgetName(int $supplierId, string $name): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		return self::reply($this->suppliers->forgetName($supplierId, $name, (string)$this->userId));
	}

	/**
	 * Load suppliers from a spreadsheet (.csv, .ods, .xlsx) sent in pieces like a receipt photo.
	 *
	 * @param list<int> $companyIds
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-supplier-import')]
	public function importSuppliers(string $token, array $companyIds = [], bool $overwrite = false): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		$data = $this->receipts->takeUpload((string)$this->userId, $token);
		$rows = $data === null ? null : SheetReader::rows($data);
		if ($rows === null) {
			return new DataResponse(['added' => 0, 'filled' => 0, 'unchanged' => 0, 'notes' => [], 'errors' => ['That file couldn’t be read. Use a .csv, .ods or .xlsx spreadsheet.']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$r = $this->suppliers->import($rows, $companyIds, $overwrite, (string)$this->userId);
		return new DataResponse($r, $r['errors'] !== [] && $r['added'] + $r['filled'] === 0 ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_OK);
	}

	// --- a job's material list, quote requests and POs ---------------------------------------------

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-purchasing/{jobId}')]
	public function job(int $jobId): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		$j = $this->jobs->getById($jobId);
		if ($j === null) {
			return new DataResponse(['message' => 'Unknown job.'], Http::STATUS_NOT_FOUND);
		}
		$c = $this->companies->getById((int)$j->getCompanyId());
		$sups = array_values(array_filter($this->suppliers->list(true), fn ($s) => array_key_exists((string)$j->getCompanyId(), $s['buysFor'])));
		try {
			$estimate = $this->estimates->status($j, (string)$this->userId);
		} catch (\Throwable $e) {
			$estimate = ['state' => 'none', 'file' => null, 'changes' => [], 'skipped' => 0, 'canPick' => false, 'notes' => ['The estimate couldn’t be looked at: ' . $e->getMessage()]];
		}
		return new DataResponse($this->purchasing->forJob($jobId) + [
			'kind' => $j->getKind(),
			'estimate' => $estimate,
			'types' => $this->types->list(),
			'suppliers' => $sups,
			'shopAddress' => $c ? PurchaseDocs::shopAddress($c) : '',
			'siteAddress' => PurchaseDocs::siteAddress($j),
			'hasFolder' => (bool)$j->getFolderPath() || ($c !== null && ($c->getPurchasingFolder() || $c->getReceiptsFolder())),
		]);
	}

	// --- the list and the estimate (0.8.3) ----------------------------------------------------------

	/** @param list<string> $take the changes to bring in */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-estimate/apply')]
	public function estimateApply(int $jobId, string $etag, array $take = []): DataResponse {
		$j = $this->office() ? $this->jobs->getById($jobId) : null;
		return !$this->office() ? $this->denied() : ($j === null ? new DataResponse(['errors' => ['Unknown job.']], Http::STATUS_NOT_FOUND) : self::reply($this->estimates->apply($j, $etag, $take, (string)$this->userId)));
	}

	/** The spreadsheets to pick from; with fileId, pick that one. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-estimate/file')]
	public function estimateFile(int $jobId, ?int $fileId = null): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		$j = $this->jobs->getById($jobId);
		if ($j === null) {
			return new DataResponse(['errors' => ['Unknown job.']], Http::STATUS_NOT_FOUND);
		}
		return $fileId === null ? new DataResponse(['errors' => [], 'files' => $this->estimates->choices($j, (string)$this->userId)]) : self::reply(['errors' => $this->estimates->pick($j, $fileId, (string)$this->userId)]);
	}

	/** Offer the lines left out before again. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-estimate/again')]
	public function estimateAgain(int $jobId): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		$j = $this->jobs->getById($jobId);
		if ($j !== null) {
			$this->estimates->offerAgain($j);
		}
		return self::reply(['errors' => $j === null ? ['Unknown job.'] : []]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-material-seen')]
	public function materialSeen(int $id): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		$this->estimates->clearFlag($id, (string)$this->userId);
		return self::reply(['errors' => []]);
	}

	/** @param list<array{id?: ?string, name?: ?string}> $types the whole list as edited */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-supplier-types')]
	public function supplierTypes(array $types): DataResponse {
		return $this->office() ? self::reply($this->types->save($types)) : $this->denied();
	}

	/** @param array<string, mixed> $data */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-material')]
	public function saveMaterial(array $data): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		return self::reply($this->purchasing->saveMaterial($data, (string)$this->userId));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-material-remove')]
	public function removeMaterial(int $id): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		return self::reply(['errors' => $this->purchasing->removeMaterial($id, (string)$this->userId)]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-materials-paste')]
	public function pasteMaterials(int $jobId, string $text): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		$r = $this->purchasing->pasteMaterials($jobId, $text, (string)$this->userId);
		return new DataResponse($r, $r['added'] === 0 && $r['errors'] !== [] ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_OK);
	}

	/** @param array<string, mixed> $data */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-rfq')]
	public function rfq(array $data): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		$r = $this->purchasing->makeRfqs($data, (string)$this->userId);
		return new DataResponse($r, $r['rfqs'] === [] ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_CREATED);
	}

	// --- POs -------------------------------------------------------------------------------------

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-pos')]
	public function pos(?int $companyId = null, ?string $status = null, ?int $supplierId = null, ?int $jobId = null, ?string $q = null): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		return new DataResponse(['pos' => $this->purchasing->listPos(compact('companyId', 'status', 'supplierId', 'jobId', 'q'))]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-po/{id}')]
	public function po(int $id): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		$po = $this->purchasing->getPo($id);
		return $po === null ? new DataResponse(['message' => 'Unknown PO.'], Http::STATUS_NOT_FOUND) : new DataResponse(['po' => $this->purchasing->poRow($po)]);
	}

	/** @param array<string, mixed> $data */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-po')]
	public function savePo(array $data): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		return self::reply($this->purchasing->savePo($data, (string)$this->userId), empty($data['id']) ? Http::STATUS_CREATED : Http::STATUS_OK);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-po-status')]
	public function status(int $id, string $status): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		return self::reply($this->purchasing->setStatus($id, $status, (string)$this->userId));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-po-pdf')]
	public function pdf(int $id): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		return self::reply($this->purchasing->makePdf($id, (string)$this->userId));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-delivery-remove')]
	public function removeDelivery(int $id): DataResponse {
		if (!$this->office()) {
			return $this->denied();
		}
		return self::reply(['errors' => $this->purchasing->removeDelivery($id, (string)$this->userId)]);
	}

	// --- receiving (office and phone) ------------------------------------------------------------

	/** Open POs this person can receive against, with what's still to come. No prices. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/receiving')]
	public function receiving(): DataResponse {
		if ($this->userId === null) {
			return new DataResponse([], Http::STATUS_UNAUTHORIZED);
		}
		$p = $this->entries->personForUser($this->userId);
		$office = $this->office();
		if ($p === null && !$office) {
			return new DataResponse(['message' => 'You are not set up in CrewLedger yet. Ask the office.'], Http::STATUS_FORBIDDEN);
		}
		return new DataResponse(['pos' => $this->purchasing->openForPhone($p, $office), 'today' => $this->entries->today()]);
	}

	/** @param array<string, mixed> $data poId, receivedOn, lines: [{lineId, qty}], note, uploads */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/po-receive')]
	public function receive(array $data): DataResponse {
		if ($this->userId === null) {
			return new DataResponse([], Http::STATUS_UNAUTHORIZED);
		}
		$p = $this->entries->personForUser($this->userId);
		$office = $this->office();
		if ($p === null && !$office) {
			return new DataResponse(['errors' => ['You are not set up in CrewLedger yet. Ask the office.']], Http::STATUS_FORBIDDEN);
		}
		return self::reply($this->purchasing->receive($data, $p, $office, $this->userId));
	}
}
