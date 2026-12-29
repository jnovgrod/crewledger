<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Service\EntryRules;
use OCA\CrewLedger\Service\EntryService;
use OCA\CrewLedger\Service\FieldQuoteService;
use OCA\CrewLedger\Service\TimeOffService;
use OCA\CrewLedger\Service\PtoService;
use OCA\CrewLedger\Service\PickerService;
use OCA\CrewLedger\Service\SetupService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

class TimeApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private EntryService $entries,
		private PickerService $picker,
		private SetupService $setup,
		private FieldQuoteService $fieldQuotes,
		private TimeOffService $timeOff,
		private PtoService $pto,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function notSetUp(): DataResponse {
		return new DataResponse([
			'message' => 'Your account isn’t set up in CrewLedger yet. Ask the office to add you.',
			'canManage' => $this->setup->canManage($this->userId),
		], Http::STATUS_FORBIDDEN);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/me')]
	public function me(): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		$today = $this->entries->today();
		return new DataResponse([
			'person' => $person->jsonSerialize(),
			'company' => $this->entries->company($person->getCompanyId())?->jsonSerialize(),
			'shops' => $this->entries->shops(),
			'today' => $today,
			'timeOffUntil' => EntryRules::timeOffUntil($today),
			'weekStart' => EntryRules::weekStart($today),
			'canManage' => $this->setup->canManage($this->userId),
			'sentBack' => $this->entries->sentBackDates($person),
			'crewSentBack' => $person->getIsForeman() ? $this->entries->crewSentBackDates($person) : [],
		]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/jobs')]
	public function jobs(string $q = ''): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		return new DataResponse($this->picker->forPerson($person, $this->entries->today(), $q));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/entries')]
	public function list(string $from, string $to): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
			return new DataResponse(['message' => 'Bad date range.'], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse($this->entries->listForPerson($person, $from, $to));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/entries')]
	public function create(string $date, int $jobId, float $hours, string $note = '', string $location = 'shop', ?string $tag = null, ?int $shopCompanyId = null, ?string $sitePlace = null, ?string $siteState = null, ?string $siteCounty = null): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		$result = $this->entries->create($person, $this->userId, $date, $jobId, $hours, $note, $location, $tag, ['shopCompanyId' => $shopCompanyId, 'sitePlace' => $sitePlace, 'siteState' => $siteState, 'siteCounty' => $siteCounty]);
		if ($result['errors'] !== []) {
			return new DataResponse(['errors' => $result['errors']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse($result['entry']->jsonSerialize() + ['notes' => $this->pto->notesAfterSave($person, $result['entry'])], Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/entries/{id}')]
	public function update(int $id, string $date, int $jobId, float $hours, string $note = '', string $location = 'shop', ?string $tag = null, ?int $shopCompanyId = null, ?string $sitePlace = null, ?string $siteState = null, ?string $siteCounty = null, ?int $revision = null): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		$result = $this->entries->update($person, $id, $this->userId, $date, $jobId, $hours, $note, $location, $tag, ['shopCompanyId' => $shopCompanyId, 'sitePlace' => $sitePlace, 'siteState' => $siteState, 'siteCounty' => $siteCounty], $revision);
		if ($result['errors'] !== []) {
			return new DataResponse(['errors' => $result['errors']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse($result['entry']->jsonSerialize() + ['notes' => $this->pto->notesAfterSave($person, $result['entry'])]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/entries/{id}')]
	public function delete(int $id, ?int $revision = null): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		if (!$this->entries->delete($person, $id, $this->userId, $revision)) {
			return new DataResponse(['message' => 'That entry can’t be removed.'], Http::STATUS_FORBIDDEN);
		}
		return new DataResponse([]);
	}

	/** Quotes this person started from the phone, and the companies they may start them for. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/field-quotes')]
	public function fieldQuotes(): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		return new DataResponse($this->fieldQuotes->mine($person));
	}

	/**
	 * Start a quote from the phone: next number, quote folder and card in the office, a quote chat.
	 *
	 * @param array<string, mixed> $data companyId, customer, description, sitePlace, siteState, workType, notes
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/field-quotes')]
	public function startQuote(array $data): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		@set_time_limit(0);
		$r = $this->fieldQuotes->start($person, (string)$this->userId, $data);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_CREATED : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/**
	 * Photos for a quote started from the phone (each sent in pieces first): filed in the quote's
	 * Pictures folder and posted in its chat.
	 *
	 * @param list<string> $tokens
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/field-quote-photos')]
	public function quotePhotos(int $quoteId, array $tokens = [], string $caption = ''): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		@set_time_limit(0);
		$r = $this->fieldQuotes->addPhotos($person, (string)$this->userId, $quoteId, array_values(array_map('strval', $tokens)), $caption);
		return new DataResponse($r, $r['added'] > 0 ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/** Your time-off requests and who in your company is off coming up. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/timeoff')]
	public function timeOff(): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		$o = $this->timeOff->overview($person);
		// 0.8.1: hours entered from each request
		$toh = \OCP\Server::get(\OCA\CrewLedger\Service\TimeOffHours::class);
		$ids = array_map(fn ($r) => (int)$r['id'], $o['mine']);
		$s = $toh->summary($ids);
		[$hours, $days] = [$s['hours'], $s['days']];
		$o['mine'] = array_map(fn ($r) => $r + ['hours' => $hours[(int)$r['id']] ?? 0.0, 'daysIn' => $days[(int)$r['id']] ?? 0], $o['mine']);
		return new DataResponse($o);
	}

	/** Ask for time off: posted in the company's time-off chat. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/timeoff')]
	public function requestTimeOff(string $from, ?string $to = null, string $reason = ''): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		$r = $this->timeOff->request($person, (string)$this->userId, $from, $to, $reason);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_CREATED : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/timeoff-cancel')]
	public function cancelTimeOff(int $id, bool $removeHours = false): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		$errors = $this->timeOff->cancel($id, $person, (string)$this->userId, $this->setup->canApproveTime($this->userId));
		$hours = $errors === [] && $removeHours && $person !== null
			? \OCP\Server::get(\OCA\CrewLedger\Service\TimeOffHours::class)->remove($person, $id, (string)$this->userId) : null;
		return new DataResponse(['errors' => $errors, 'hours' => $hours], $errors === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/**
	 * Enter the hours for a time-off request, as PTO or LWOP (0.8.1).
	 *
	 * @param list<string> $dates
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/timeoff-hours')]
	public function timeOffHours(int $id, string $kind, float $hours, array $dates = []): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		$r = \OCP\Server::get(\OCA\CrewLedger\Service\TimeOffHours::class)->enter($person, (string)$this->userId, $id, $kind, $hours, $dates);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_CREATED : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/** Your PTO this year (and next, once it has hours): given, used, left; unpaid time off. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/pto')]
	public function pto(): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		return new DataResponse($this->pto->forPhone($person, $this->entries->today()));
	}

	/** Changes the office made to this person's hours (0.7.4): not seen yet, and the last 30 days. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/my-office-changes')]
	public function myOfficeChanges(): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		return new DataResponse(\OCP\Server::get(\OCA\CrewLedger\Service\OfficeCorrectionService::class)->forPerson($person));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/my-office-changes/{id}/seen')]
	public function officeChangeSeen(int $id): DataResponse {
		$person = $this->userId === null ? null : $this->entries->personForUser($this->userId);
		if ($person === null) {
			return $this->notSetUp();
		}
		return \OCP\Server::get(\OCA\CrewLedger\Service\OfficeCorrectionService::class)->seen($person, $id)
			? new DataResponse([])
			: new DataResponse(['message' => 'That isn’t yours.'], Http::STATUS_NOT_FOUND);
	}
}
