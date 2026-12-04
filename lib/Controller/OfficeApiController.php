<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Service\SetupService;
use OCA\CrewLedger\Service\TalkService;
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
		private TalkService $talk,
		private JobMapper $jobs,
		private CompanyMapper $companies,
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
		return new DataResponse($this->setup->all() + ['accounts' => $this->setup->accounts($this->userId), 'talk' => $this->talk->available()]);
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

	/**
	 * Create, link or unlink a job's Talk conversation.
	 *
	 * @param string $mode create, link or unlink
	 * @param string $token conversation token or link, for link
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-job-chat')]
	public function jobChat(int $jobId, string $mode = 'create', string $token = ''): DataResponse {
		if (!$this->setup->canManage($this->userId)) {
			return $this->denied();
		}
		/** @var ?Job $job */
		$job = $this->jobs->getById($jobId);
		if ($job === null) {
			return new DataResponse(['message' => 'Unknown job.'], Http::STATUS_NOT_FOUND);
		}
		$errors = [];
		if ($mode === 'unlink') {
			$job->setTalkToken(null);
			$job = $this->jobs->update($job);
		} elseif ($mode === 'link') {
			// Accept a full link like https://cloud/call/abc123 or just the token.
			if (preg_match('#/call/([a-z0-9]+)#i', $token, $m)) {
				$token = $m[1];
			}
			$errors = $this->talk->linkRoom($job, $token, (string)$this->userId);
		} else {
			$errors = $this->talk->ensureJobRoom($job, (string)$this->userId)['errors'];
		}
		if ($errors !== []) {
			return new DataResponse(['errors' => $errors], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new DataResponse($this->jobs->getById($jobId)?->jsonSerialize());
	}

	/**
	 * Find a job by company code and number and make sure it has a conversation. Used by the Teams import.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-job-chat-by-number')]
	public function jobChatByNumber(string $company, string $number): DataResponse {
		if (!$this->setup->canManage($this->userId)) {
			return $this->denied();
		}
		$c = $this->companies->findOneWhere(['code' => strtoupper(trim($company))]);
		$job = $c === null ? null : $this->jobs->findOneWhere(['company_id' => $c->getId(), 'number' => trim($number)]);
		if ($job === null) {
			return new DataResponse(['message' => 'No such job in CrewLedger.'], Http::STATUS_NOT_FOUND);
		}
		$r = $this->talk->ensureJobRoom($job, (string)$this->userId);
		if ($r['errors'] !== []) {
			return new DataResponse(['errors' => $r['errors']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$job = $r['job'];
		return new DataResponse($job->jsonSerialize() + [
			'crewFolder' => rtrim((string)$job->getFolderPath(), '/') . '/' . TalkService::crewFolderName($job),
		]);
	}

	/**
	 * Give every open job of a company its conversation.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-chat-sync')]
	public function chatSync(int $companyId): DataResponse {
		if (!$this->setup->canManage($this->userId)) {
			return $this->denied();
		}
		$made = 0;
		$errors = [];
		foreach ($this->jobs->findWhere(['company_id' => $companyId, 'status' => 'open'], 'number') as $job) {
			if ($job->getTalkToken() !== null || !in_array($job->getKind(), ['job', 'standing'], true)) {
				continue;
			}
			$r = $this->talk->ensureJobRoom($job, (string)$this->userId);
			if ($r['errors'] !== []) {
				$errors[] = $job->getNumber() . ': ' . implode(' ', $r['errors']);
			} else {
				$made++;
			}
		}
		return new DataResponse(['created' => $made, 'errors' => $errors]);
	}

	/**
	 * Make sure each company's crew group exists and matches the People list.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-crew-groups')]
	public function crewGroups(): DataResponse {
		if (!$this->setup->canManage($this->userId)) {
			return $this->denied();
		}
		$out = [];
		foreach ($this->companies->findWhere([]) as $c) {
			$g = $this->talk->syncCrewGroup($c);
			$out[$c->getCode()] = $g?->getGID();
		}
		return new DataResponse($out);
	}
}
