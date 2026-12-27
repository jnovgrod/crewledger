<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Service\SetupService;
use OCA\CrewLedger\Service\SupplierMail;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/** Emailing purchase orders and quote requests to suppliers (06; 0.8.2). Office only. */
class SupplierMailApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private SetupService $setup,
		private SupplierMail $mail,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private static function reply(array $r): DataResponse {
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/** The message offered for a PO or quote request. POST: it makes the PDF when there's none up to date. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-supplier-mail/draft')]
	public function draft(string $kind, int $id, ?bool $useEdited = null): DataResponse {
		if (!$this->setup->canOffice($this->userId)) {
			return new DataResponse(['message' => 'Office only.'], Http::STATUS_FORBIDDEN);
		}
		return self::reply($this->mail->draft($kind, $id, (string)$this->userId, $useEdited));
	}

	/** @param array<string, mixed> $data */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-supplier-mail/send')]
	public function send(array $data): DataResponse {
		if (!$this->setup->canOffice($this->userId)) {
			return new DataResponse(['message' => 'Office only.'], Http::STATUS_FORBIDDEN);
		}
		return self::reply($this->mail->send($data, (string)$this->userId));
	}
}
