<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Service\EntryService;
use OCA\CrewLedger\Service\PurchasingService;
use OCA\CrewLedger\Service\SetupService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\Response;
use OCP\Files\File;
use OCP\IRequest;

/**
 * Purchasing papers by link (0.4.7): a PO's PDF and a quote request (office), and a delivery's
 * packing slip (office, or whoever received it).
 */
class PurchasingFileController extends Controller {
	public function __construct(
		IRequest $request,
		private SetupService $setup,
		private PurchasingService $purchasing,
		private EntryService $entries,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private static function send(?File $f, bool $download = false): Response {
		if ($f === null) {
			return new DataDisplayResponse('The file isn’t where it was saved any more.', Http::STATUS_NOT_FOUND);
		}
		$r = new DataDisplayResponse($f->getContent(), Http::STATUS_OK, ['Content-Type' => $f->getMimeType()]);
		$r->addHeader('Content-Disposition', ($download ? 'attachment' : 'inline') . '; filename="' . rawurlencode($f->getName()) . '"');
		$r->addHeader('X-Content-Type-Options', 'nosniff');
		return $r;
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/po/{id}/pdf')]
	public function poPdf(int $id, int $n = -1): Response {
		if (!$this->setup->canManage($this->userId)) {
			return new DataDisplayResponse('Office only.', Http::STATUS_FORBIDDEN);
		}
		$po = $this->purchasing->getPo($id);
		return $po === null ? new DataDisplayResponse('Not found', Http::STATUS_NOT_FOUND) : self::send($this->purchasing->pdfFile($po, $n));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/rfq/{id}')]
	public function rfq(int $id): Response {
		if (!$this->setup->canManage($this->userId)) {
			return new DataDisplayResponse('Office only.', Http::STATUS_FORBIDDEN);
		}
		$r = $this->purchasing->getRfq($id);
		return $r === null ? new DataDisplayResponse('Not found', Http::STATUS_NOT_FOUND) : self::send($this->purchasing->fileById((int)$r->getFileId()), true);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/delivery/{id}/{n}')]
	public function slip(int $id, int $n): Response {
		$d = $this->purchasing->getDelivery($id);
		if ($d === null || $this->userId === null) {
			return new DataDisplayResponse('Not found', Http::STATUS_NOT_FOUND);
		}
		$p = $this->entries->personForUser($this->userId);
		$mine = $d->getCreatedBy() === $this->userId || ($p !== null && $d->getPersonId() === $p->getId());
		if (!$mine && !$this->setup->canManage($this->userId)) {
			return new DataDisplayResponse('Not found', Http::STATUS_NOT_FOUND);
		}
		$files = json_decode((string)$d->getFiles(), true);
		$f = is_array($files) ? ($files[$n] ?? null) : null;
		return $f === null ? new DataDisplayResponse('Not found', Http::STATUS_NOT_FOUND) : self::send($this->purchasing->fileById((int)$f['id']));
	}
}
