<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\JobMapper;
use OCA\CrewLedger\Service\PayRateService;
use OCA\CrewLedger\Service\QboClient;
use OCA\CrewLedger\Service\QboService;
use OCA\CrewLedger\Service\SetupService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use OCP\IURLGenerator;

/**
 * The QuickBooks tab (07, 0.7.0). The office (approvers and admins) sees the connections, reads
 * from QuickBooks, links names and sends jobs and suppliers. Saving the Intuit app's keys,
 * connecting, disconnecting and the per-company settings are for people who see pay rates.
 */
class QboApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private SetupService $setup,
		private PayRateService $rates,
		private QboClient $client,
		private QboService $qbo,
		private JobMapper $jobs,
		private AuditMapper $audit,
		private IURLGenerator $urls,
		private ITimeFactory $time,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function office(): bool {
		return $this->setup->canOffice($this->userId);
	}

	private function seer(): bool {
		return $this->office() && $this->rates->canSee($this->userId);
	}

	private static function denied(string $m = 'Office only.'): DataResponse {
		return new DataResponse(['message' => $m], Http::STATUS_FORBIDDEN);
	}

	/** @param array{errors: list<string>} $r */
	private static function reply(array $r): DataResponse {
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-qbo')]
	public function status(): DataResponse {
		if (!$this->office()) {
			return self::denied();
		}
		return new DataResponse([
			'canConnect' => $this->seer(),
			'clientId' => $this->seer() ? $this->client->clientId() : null,
			'hasKeys' => $this->client->hasKeys(), 'env' => $this->client->env(),
			'redirectUri' => $this->client->redirectUri(),
			'launchUrl' => $this->urls->linkToRouteAbsolute(Application::APP_ID . '.page.office'),
			'disconnectUrl' => $this->urls->linkToRouteAbsolute(Application::APP_ID . '.qboPage.disconnected'),
			// 0.7.5: opens the office straight on the QuickBooks tab (Intuit's Connect/Reconnect URL)
			'reconnectUrl' => $this->urls->linkToRouteAbsolute(Application::APP_ID . '.page.office') . '#quickbooks',
			'hostDomain' => (string)parse_url($this->urls->getAbsoluteURL('/'), PHP_URL_HOST),
			'connectUrl' => $this->urls->linkToRoute(Application::APP_ID . '.qboPage.connect', ['companyId' => 0]),
			'companies' => $this->qbo->status(),
		]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-keys')]
	public function keys(string $clientId = '', ?string $secret = null, string $env = 'production'): DataResponse {
		if (!$this->seer()) {
			return self::denied('Only people who see pay rates can change the QuickBooks keys.');
		}
		if (!preg_match('/^[A-Za-z0-9]{10,100}$/', trim($clientId))) {
			return self::reply(['errors' => ['The client ID is the long code from the Intuit app’s Keys and credentials page (letters and digits).']]);
		}
		if ($secret !== null && $secret !== '' && !preg_match('/^[A-Za-z0-9]{10,100}$/', trim($secret))) {
			return self::reply(['errors' => ['The client secret is letters and digits, from the same page.']]);
		}
		$this->client->saveKeys($clientId, $secret, $env);
		$this->log('qbo_keys', 0, 'update', ['clientId' => trim($clientId), 'secretChanged' => $secret !== null && $secret !== '', 'env' => $env]);
		return self::reply(['errors' => []]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-settings')]
	public function settings(int $companyId, ?string $readFrom = null, ?bool $autoJobs = null): DataResponse {
		if (!$this->seer()) {
			return self::denied('Only people who see pay rates can change QuickBooks settings.');
		}
		return self::reply($this->qbo->saveSettings($companyId, $readFrom, $autoJobs, (string)$this->userId));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-disconnect')]
	public function disconnect(int $companyId): DataResponse {
		if (!$this->seer()) {
			return self::denied('Only people who see pay rates can disconnect QuickBooks.');
		}
		$this->client->disconnect($companyId);
		$this->log('qbo_connect', $companyId, 'disconnect', []);
		return self::reply(['errors' => []]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-sync')]
	public function sync(int $companyId): DataResponse {
		if (!$this->office()) {
			return self::denied();
		}
		$r = $this->qbo->sync($companyId, (string)$this->userId);
		return new DataResponse($r + ['errors' => $r['ok'] ? [] : [$r['message']]], $r['ok'] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-qbo-matching')]
	public function matching(int $companyId): DataResponse {
		if (!$this->office()) {
			return self::denied();
		}
		return new DataResponse($this->qbo->matching($companyId));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-link')]
	public function link(int $companyId, string $kind, string $key, ?string $qboId = null): DataResponse {
		if (!$this->office()) {
			return self::denied();
		}
		return self::reply($this->qbo->link($companyId, $kind, $key, $qboId, (string)$this->userId));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-push-job')]
	public function pushJob(int $jobId): DataResponse {
		if (!$this->office()) {
			return self::denied();
		}
		try {
			$j = $this->jobs->getById($jobId);
		} catch (\Throwable) {
			return self::reply(['errors' => ['Job not found.']]);
		}
		// 0.8.0: the estimate goes with the job (when there's something to put on it)
		$r = $this->qbo->pushJob($j, (string)$this->userId);
		if ($r['errors'] === []) {
			$e = $this->qbo->estimateBody($j);
			$r['estimate'] = $e['errors'] === [] ? $this->qbo->pushEstimate($j, (string)$this->userId) : ['errors' => $e['errors'], 'skipped' => true];
		}
		return self::reply($r);
	}

	/** 0.8.0: send the job's estimate, or update it while it's still Pending in QuickBooks. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-push-estimate')]
	public function pushEstimate(int $jobId): DataResponse {
		if (!$this->office()) {
			return self::denied();
		}
		try {
			$j = $this->jobs->getById($jobId);
		} catch (\Throwable) {
			return self::reply(['errors' => ['Job not found.']]);
		}
		return self::reply($this->qbo->pushEstimate($j, (string)$this->userId));
	}

	/** @param array<string, string|null> $items type of work → QuickBooks item id */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-estimate-items')]
	public function estimateItems(int $companyId, array $items = []): DataResponse {
		if (!$this->seer()) {
			return self::denied('Only people who see pay rates can change QuickBooks settings.');
		}
		return self::reply(['errors' => $this->qbo->setEstimateItems($companyId, $items, (string)$this->userId)]);
	}

	/** Send every open job of a company that isn't in QuickBooks yet. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-push-jobs')]
	public function pushJobs(int $companyId): DataResponse {
		if (!$this->office()) {
			return self::denied();
		}
		$links = $this->qbo->links($companyId, 'job');
		$sent = [];
		$failed = [];
		foreach ($this->jobs->findWhere(['company_id' => $companyId, 'status' => 'open']) as $j) {
			if (!in_array($j->getKind(), ['job', 'standing'], true) || isset($links[(string)$j->getId()])) {
				continue;
			}
			$r = $this->qbo->pushJob($j, (string)$this->userId);
			if ($r['errors'] === []) {
				$sent[] = $r['name'];
			} else {
				$failed[] = $j->getNumber() . ': ' . $r['errors'][0];
			}
		}
		return new DataResponse(['errors' => [], 'sent' => $sent, 'failed' => $failed]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-push-vendor')]
	public function pushVendor(int $companyId, int $supplierId): DataResponse {
		if (!$this->office()) {
			return self::denied();
		}
		return self::reply($this->qbo->pushVendor($companyId, $supplierId, (string)$this->userId));
	}

	/** QuickBooks figures for the job panel. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-qbo-job')]
	public function job(int $jobId): DataResponse {
		if (!$this->office()) {
			return self::denied();
		}
		try {
			$j = $this->jobs->getById($jobId);
		} catch (\Throwable) {
			return new DataResponse(['message' => 'Job not found.'], Http::STATUS_NOT_FOUND);
		}
		$cid = (int)$j->getCompanyId();
		$conn = $this->client->conn($cid);
		$f = $this->qbo->jobFigures([$cid])[(int)$j->getId()] ?? null;
		$name = null;
		if ($f !== null) {
			foreach ($this->qbo->names($cid, 'customer') as $n) {
				if ((string)$n['qbo_id'] === $f['qboId']) {
					$name = $n['full_name'] ?: $n['name'];
				}
			}
		}
		return new DataResponse(['connected' => $conn !== null, 'lastSync' => isset($conn['last_sync']) ? (int)$conn['last_sync'] : null,
			'linked' => $f !== null, 'qboName' => $name, 'figures' => $f, 'sendAs' => QboService::jobName($j),
			// 0.8.0: its estimate (read live from QuickBooks), or what one would say
			'estimate' => $conn !== null ? $this->qbo->estimateOf($j) : null,
			'estimateReady' => $this->qbo->estimateBody($j)['errors']]);
	}

	private function log(string $entity, int $id, string $action, array $data): void {
		$a = new Audit();
		$a->setEntity($entity);
		$a->setEntityId($id);
		$a->setAction($action);
		$a->setUid($this->userId);
		$a->setData(json_encode($data) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
	}
}
