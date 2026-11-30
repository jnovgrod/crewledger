<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\Person;
use OCA\CrewLedger\Service\CrewService;
use OCA\CrewLedger\Service\EntryService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * Foreman crew sheets.
 */
class CrewApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private CrewService $crew,
		private EntryService $entries,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function foreman(): Person|DataResponse {
		$p = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($p === null || !$p->getIsForeman()) {
			return new DataResponse(['message' => 'Crew sheets are for foremen.'], Http::STATUS_FORBIDDEN);
		}
		return $p;
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/crew/people')]
	public function people(): DataResponse {
		$f = $this->foreman();
		return $f instanceof DataResponse ? $f : new DataResponse($this->crew->crewPeople($f));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/crew/sheets')]
	public function sheets(string $date): DataResponse {
		$f = $this->foreman();
		if ($f instanceof DataResponse) {
			return $f;
		}
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
			return new DataResponse(['message' => 'Bad date.'], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse($this->crew->sheetsFor($f, $date));
	}

	/** @param array<string, mixed> $sheet */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/crew/sheets')]
	public function save(array $sheet): DataResponse {
		$f = $this->foreman();
		if ($f instanceof DataResponse) {
			return $f;
		}
		$r = $this->crew->save($f, (string)$this->userId, $sheet);
		if ($r['errors'] !== []) {
			return new DataResponse(['errors' => $r['errors']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse(['sheet' => $r['sheet'], 'warnings' => $r['warnings']]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/crew/sheets/{id}')]
	public function delete(int $id): DataResponse {
		$f = $this->foreman();
		if ($f instanceof DataResponse) {
			return $f;
		}
		$errors = $this->crew->delete($f, $id, (string)$this->userId);
		return new DataResponse(['errors' => $errors], $errors ? Http::STATUS_FORBIDDEN : Http::STATUS_OK);
	}
}
