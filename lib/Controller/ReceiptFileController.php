<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Service\EntryService;
use OCA\CrewLedger\Service\ReceiptService;
use OCA\CrewLedger\Service\SetupService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

/**
 * A receipt's photo or scan (for whoever added it, and the office; crew can't open the office folders
 * it's filed in), and the office's spreadsheet of the list.
 */
class ReceiptFileController extends Controller {
	public function __construct(
		IRequest $request,
		private ReceiptService $receipts,
		private EntryService $entries,
		private SetupService $setup,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/receipt/{id}/{n}')]
	public function file(int $id, int $n): Response {
		$r = $this->receipts->getReceipt($id);
		$uid = (string)$this->userId;
		$p = $this->userId === null ? null : $this->entries->personForUser($uid);
		if ($r === null || $this->userId === null || !$this->receipts->canSee($r, $p, $uid, $this->setup->canManage($uid))) {
			return new DataDisplayResponse('Not found', Http::STATUS_NOT_FOUND);
		}
		$f = $this->receipts->file($r, $n);
		if ($f === null) {
			return new DataDisplayResponse('The file is no longer where it was filed.', Http::STATUS_NOT_FOUND);
		}
		$resp = new DataDisplayResponse($f->getContent(), Http::STATUS_OK, ['Content-Type' => $f->getMimeType()]);
		$resp->addHeader('Content-Disposition', 'inline; filename="' . rawurlencode($f->getName()) . '"');
		$resp->cacheFor(300);
		return $resp;
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/receipts/export')]
	public function export(?int $companyId = null, ?string $month = null, ?int $jobId = null, ?string $status = null, ?string $paidHow = null, ?string $q = null): Response {
		if (!$this->setup->canManage($this->userId)) {
			return new DataDisplayResponse('Office only.', Http::STATUS_FORBIDDEN);
		}
		$rows = $this->receipts->list(compact('companyId', 'month', 'jobId', 'status', 'paidHow', 'q'));
		$title = 'Receipts ' . ($month ?: 'all');
		return new DataDownloadResponse($this->receipts->export($rows, $title), $title . '.ods', 'application/vnd.oasis.opendocument.spreadsheet');
	}
}
