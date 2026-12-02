<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Service\SetupService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * Office setup API. Approvers and Nextcloud admins only.
 */
class OfficeApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private SetupService $setup,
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
			return $this->denied();
		}
		return new DataResponse($this->setup->all() + ['accounts' => $this->setup->accounts($this->userId)]);
	}

	/**
	 * @param string $kind company, person or job
	 * @param array<string, mixed> $data the fields to save; include id to update
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office/{kind}')]
	public function save(string $kind, array $data): DataResponse {
		if (!$this->setup->canManage($this->userId)) {
			return $this->denied();
		}
		$r = $this->setup->save($kind, $data, (string)$this->userId);
		if ($r['errors'] !== []) {
			return new DataResponse(['errors' => $r['errors']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse($r['row']);
	}

	/**
	 * @param array<string, mixed> $file parsed setup file: companies, people, jobs
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-import')]
	public function import(array $file): DataResponse {
		if (!$this->setup->canManage($this->userId)) {
			return $this->denied();
		}
		return new DataResponse($this->setup->import($file, (string)$this->userId));
	}
}
