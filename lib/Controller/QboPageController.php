<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\Audit;
use OCA\CrewLedger\Db\AuditMapper;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Service\PayRateService;
use OCA\CrewLedger\Service\QboClient;
use OCA\CrewLedger\Service\QboService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;

/**
 * The QuickBooks sign-in pages (07, 0.7.0): start the sign-in for a company, Intuit's return
 * address (the Redirect URI pasted into the Intuit app), and the page Intuit opens after someone
 * disconnects CrewLedger from inside QuickBooks (the Disconnect URL).
 *
 * Only people who see pay rates connect or disconnect. The sign-in's "state" ties Intuit's answer to
 * the person and company that started it, in this browser session, for 15 minutes.
 */
class QboPageController extends Controller {
	private const STATE = 'crewledger_qbo_state';

	public function __construct(
		IRequest $request,
		private QboClient $client,
		private QboService $qbo,
		private PayRateService $rates,
		private CompanyMapper $companies,
		private AuditMapper $audit,
		private ISession $session,
		private ISecureRandom $random,
		private IURLGenerator $urls,
		private ITimeFactory $time,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function page(string $title, string $message): TemplateResponse {
		return new TemplateResponse(Application::APP_ID, 'qbo_done', [
			'title' => $title, 'message' => $message, 'back' => $this->urls->linkToRoute(Application::APP_ID . '.page.office'),
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/qbo/connect/{companyId}')]
	public function connect(int $companyId): Response {
		if (!$this->rates->canSee($this->userId)) {
			return $this->page('Not allowed', 'Only people who see pay rates can connect QuickBooks.');
		}
		try {
			$this->companies->getById($companyId);
		} catch (\Throwable) {
			return $this->page('Company not found', 'That company isn’t in CrewLedger.');
		}
		if (!$this->client->hasKeys()) {
			return $this->page('Keys missing', 'Save the Intuit app’s client ID and secret on the QuickBooks tab first.');
		}
		$state = $this->random->generate(32, ISecureRandom::CHAR_ALPHANUMERIC);
		$this->session->set(self::STATE, json_encode(['state' => $state, 'companyId' => $companyId, 'uid' => $this->userId, 'until' => $this->time->getTime() + 900]));
		return new RedirectResponse($this->client->signInUrl($state));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/qbo/callback')]
	public function callback(?string $code = null, ?string $state = null, ?string $realmId = null, ?string $error = null): Response {
		$saved = json_decode((string)$this->session->get(self::STATE), true) ?: [];
		$this->session->remove(self::STATE);
		if ($error !== null && $error !== '') {
			return $this->page('Not connected', 'QuickBooks wasn’t connected (' . $error . '). You can try again from the QuickBooks tab.');
		}
		if ($state === null || !hash_equals((string)($saved['state'] ?? ''), $state) || ($saved['uid'] ?? null) !== $this->userId
			|| (int)($saved['until'] ?? 0) < $this->time->getTime() || !$this->rates->canSee($this->userId)) {
			return $this->page('Not connected', 'This sign-in didn’t start here or took too long. Start again from the QuickBooks tab.');
		}
		if ($code === null || $code === '' || $realmId === null || !preg_match('/^[0-9]{1,32}$/', $realmId)) {
			return $this->page('Not connected', 'QuickBooks didn’t send back what was needed. Start again from the QuickBooks tab.');
		}
		$cid = (int)$saved['companyId'];
		$other = $this->client->companyForRealm($realmId);
		if ($other !== null && $other !== $cid) {
			$c = $this->companies->getById($other);
			return $this->page('Not connected', 'That QuickBooks company is already connected to ' . $c->getName() . '. Each company connects to its own QuickBooks file; sign in to the other file.');
		}
		// A different QuickBooks file than before (e.g. the sandbox, then the real one): the old file's
		// links and read data would point at the wrong records, so they're cleared (0.7.5).
		$prev = $this->client->fileOf($cid);
		$new = $this->client->fileKey($realmId);
		$r = $this->client->finishSignIn($cid, $code, $realmId, (string)$this->userId);
		$co = $this->companies->getById($cid);
		if (!$r['ok']) {
			return $this->page('Not connected', $r['message']);
		}
		$cleared = '';
		if ($prev !== null && $prev !== $new) {
			$n = $this->qbo->forgetFile($cid);
			$a = new Audit();
			$a->setEntity('qbo_connect');
			$a->setEntityId($cid);
			$a->setAction('new_file');
			$a->setUid($this->userId);
			$a->setData(json_encode(['from' => $prev, 'to' => $new] + $n) ?: null);
			$a->setCreatedAt($this->time->getTime());
			$this->audit->insert($a);
			$cleared = ' This is a different QuickBooks company than before, so the links and figures from the old one were cleared (' . $n['links'] . ' links).';
		}
		$this->client->rememberFile($cid, $new);
		$a = new Audit();
		$a->setEntity('qbo_connect');
		$a->setEntityId($cid);
		$a->setAction('connect');
		$a->setUid($this->userId);
		$a->setData(json_encode(['qbo' => $r['message']]) ?: null);
		$a->setCreatedAt($this->time->getTime());
		$this->audit->insert($a);
		$sync = $this->qbo->sync($cid, (string)$this->userId);
		return $this->page('Connected', $co->getName() . ' is connected to the QuickBooks company “' . $r['message'] . '”. '
			. ($sync['ok'] ? 'Its customers, vendors and transactions were read.' : 'Reading from it didn’t finish: ' . $sync['message'] . ' It will try again within the hour.')
			. $cleared
			. ' Check the names on the QuickBooks tab: if this is the wrong QuickBooks company, disconnect it there.');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/qbo/disconnected')]
	public function disconnected(?string $realmId = null): Response {
		return $this->page('QuickBooks disconnected', 'CrewLedger was disconnected from QuickBooks. What it already read is kept. To connect again, use the QuickBooks tab in the CrewLedger office.');
	}
}
