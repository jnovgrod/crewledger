<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\Security\ICrypto;

/**
 * Talks to Intuit (07, 0.7.0): the app's keys, the sign-in (OAuth 2.0) for each company's
 * QuickBooks Online file, keeping the sign-in fresh, and the API calls themselves.
 *
 * The app's client ID and secret are typed on the QuickBooks tab and kept in the server's app
 * config (the secret encrypted); sign-in tokens are kept encrypted in cl_qbo_conns. None of it is in
 * the code. Access tokens last an hour; the refresh token rolls forward 100 days each time it's used
 * (five years at most), so the hourly sync keeps a connection alive.
 */
class QboClient {
	public const SCOPE = 'com.intuit.quickbooks.accounting';
	public const MINOR = '75';
	private const AUTHORIZE = 'https://appcenter.intuit.com/connect/oauth2';
	private const TOKEN = 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer';
	private const REVOKE = 'https://developer.api.intuit.com/v2/oauth2/tokens/revoke';
	private const API = ['production' => 'https://quickbooks.api.intuit.com', 'sandbox' => 'https://sandbox-quickbooks.api.intuit.com'];

	public function __construct(
		private IClientService $http,
		private IAppConfig $config,
		private ICrypto $crypto,
		private IDBConnection $db,
		private IURLGenerator $urls,
		private ITimeFactory $time,
	) {
	}

	// ---- app keys ----------------------------------------------------------------------------

	public function clientId(): string {
		return $this->config->getValueString(Application::APP_ID, 'qbo_client_id', '');
	}

	private function clientSecret(): string {
		$enc = $this->config->getValueString(Application::APP_ID, 'qbo_client_secret', '');
		if ($enc === '') {
			return '';
		}
		try {
			return $this->crypto->decrypt($enc);
		} catch (\Throwable) {
			return '';
		}
	}

	public function env(): string {
		return $this->config->getValueString(Application::APP_ID, 'qbo_env', 'production') === 'sandbox' ? 'sandbox' : 'production';
	}

	public function hasKeys(): bool {
		return $this->clientId() !== '' && $this->clientSecret() !== '';
	}

	/** Save the app's keys. An empty secret keeps the one saved. */
	public function saveKeys(string $clientId, ?string $secret, string $env): void {
		$this->config->setValueString(Application::APP_ID, 'qbo_client_id', trim($clientId));
		if ($secret !== null && trim($secret) !== '') {
			$this->config->setValueString(Application::APP_ID, 'qbo_client_secret', $this->crypto->encrypt(trim($secret)));
		}
		$this->config->setValueString(Application::APP_ID, 'qbo_env', $env === 'sandbox' ? 'sandbox' : 'production');
	}

	/** The address Intuit sends people back to after they sign in (pasted into the Intuit app's Redirect URIs). */
	public function redirectUri(): string {
		return $this->urls->linkToRouteAbsolute(Application::APP_ID . '.qboPage.callback');
	}

	/** Test servers only: send every Intuit call to this address instead (app config, not settable from the screens). */
	private function testBase(): string {
		return rtrim($this->config->getValueString(Application::APP_ID, 'qbo_test_base', ''), '/');
	}

	private function authorizeUrl(): string {
		return $this->testBase() !== '' ? $this->testBase() . '/connect/oauth2' : self::AUTHORIZE;
	}

	private function tokenUrl(): string {
		return $this->testBase() !== '' ? $this->testBase() . '/oauth2/v1/tokens/bearer' : self::TOKEN;
	}

	private function revokeUrl(): string {
		return $this->testBase() !== '' ? $this->testBase() . '/v2/oauth2/tokens/revoke' : self::REVOKE;
	}

	private function apiBase(string $env): string {
		return $this->testBase() !== '' ? $this->testBase() : self::API[$env === 'sandbox' ? 'sandbox' : 'production'];
	}

	public function signInUrl(string $state): string {
		return $this->authorizeUrl() . '?' . http_build_query([
			'client_id' => $this->clientId(), 'response_type' => 'code', 'scope' => self::SCOPE,
			'redirect_uri' => $this->redirectUri(), 'state' => $state,
		]);
	}

	// ---- connections -------------------------------------------------------------------------

	/** @return array<string, mixed>|null */
	public function conn(int $companyId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('cl_qbo_conns')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId)));
		$r = $qb->executeQuery();
		$row = $r->fetch();
		$r->closeCursor();
		return $row ?: null;
	}

	/** @return list<array<string, mixed>> */
	public function conns(): array {
		$qb = $this->db->getQueryBuilder();
		$r = $qb->select('*')->from('cl_qbo_conns')->orderBy('company_id')->executeQuery();
		$rows = $r->fetchAll();
		$r->closeCursor();
		return $rows;
	}

	/** Which company a QBO file is already connected to, if any. */
	public function companyForRealm(string $realm): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('company_id')->from('cl_qbo_conns')->where($qb->expr()->eq('realm_id', $qb->createNamedParameter($realm)));
		$r = $qb->executeQuery();
		$v = $r->fetchOne();
		$r->closeCursor();
		return $v === false ? null : (int)$v;
	}

	/** @param array<string, mixed> $set */
	public function updateConn(int $companyId, array $set): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('cl_qbo_conns');
		foreach ($set as $k => $v) {
			$qb->set($k, $qb->createNamedParameter($v));
		}
		$qb->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId)))->executeStatement();
	}

	/**
	 * Swap the sign-in code for tokens and save the connection.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public function finishSignIn(int $companyId, string $code, string $realm, string $uid): array {
		$res = $this->tokenCall(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->redirectUri()]);
		if (!$res['ok']) {
			return ['ok' => false, 'message' => 'Intuit didn’t accept the sign-in: ' . $res['message']];
		}
		$t = $res['data'];
		$now = $this->time->getTime();
		$row = [
			'realm_id' => $realm, 'env' => $this->env(),
			'access_token' => $this->crypto->encrypt((string)$t['access_token']), 'access_expires' => $now + (int)($t['expires_in'] ?? 3600),
			'refresh_token' => $this->crypto->encrypt((string)$t['refresh_token']), 'refresh_expires' => $now + (int)($t['x_refresh_token_expires_in'] ?? 8640000),
			'refresh_hard_expires' => isset($t['x_refresh_token_hard_expires_in']) ? $now + (int)$t['x_refresh_token_hard_expires_in'] : null,
			'connected_by' => $uid, 'connected_at' => $now, 'last_error' => null, 'last_cdc' => null,
		];
		if ($this->conn($companyId) === null) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('cl_qbo_conns')->setValue('company_id', $qb->createNamedParameter($companyId));
			foreach ($row as $k => $v) {
				$qb->setValue($k, $qb->createNamedParameter($v));
			}
			$qb->executeStatement();
		} else {
			$this->updateConn($companyId, $row);
		}
		$info = $this->get($companyId, 'companyinfo/' . rawurlencode($realm));
		$name = $info['ok'] ? (string)($info['data']['CompanyInfo']['CompanyName'] ?? '') : '';
		$this->updateConn($companyId, ['qbo_name' => $name !== '' ? $name : null]);
		return ['ok' => true, 'message' => $name !== '' ? $name : 'Connected'];
	}

	/**
	 * Which QuickBooks file (environment and company id) this company's links and read data were made
	 * with (0.7.5). Remembered after a disconnect, so connecting a different file can clear them.
	 */
	public function fileOf(int $companyId): ?string {
		$v = $this->config->getValueString(Application::APP_ID, 'qbo_file_' . $companyId, '');
		if ($v !== '') {
			return $v;
		}
		$c = $this->conn($companyId);
		return $c === null ? null : ($c['env'] ?? 'production') . ':' . $c['realm_id'];
	}

	public function fileKey(string $realm): string {
		return $this->env() . ':' . $realm;
	}

	public function rememberFile(int $companyId, string $key): void {
		$this->config->setValueString(Application::APP_ID, 'qbo_file_' . $companyId, $key);
	}

	/** Forget a connection: tell Intuit to cancel the sign-in, then remove the tokens. */
	public function disconnect(int $companyId): void {
		$c = $this->conn($companyId);
		if ($c === null) {
			return;
		}
		$token = $this->plain($c['refresh_token'] ?? null);
		if ($token !== '' && $this->hasKeys()) {
			try {
				$this->http->newClient()->post($this->revokeUrl(), $this->opts([
					'headers' => ['Authorization' => 'Basic ' . base64_encode($this->clientId() . ':' . $this->clientSecret()), 'Accept' => 'application/json', 'Content-Type' => 'application/json'],
					'body' => json_encode(['token' => $token]),
				]));
			} catch (\Throwable) {
				// The tokens are removed here either way.
			}
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('cl_qbo_conns')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId)))->executeStatement();
	}

	private function plain(?string $enc): string {
		if ($enc === null || $enc === '') {
			return '';
		}
		try {
			return $this->crypto->decrypt($enc);
		} catch (\Throwable) {
			return '';
		}
	}

	/** @param array<string, mixed> $o */
	private function opts(array $o): array {
		$o['timeout'] = 60;
		$o['http_errors'] = false;
		if ($this->testBase() !== '') {
			$o['nextcloud'] = ['allow_local_address' => true];
		}
		return $o;
	}

	/**
	 * @param array<string, string> $form
	 * @return array{ok: bool, data: array<string, mixed>, message: string}
	 */
	private function tokenCall(array $form): array {
		if (!$this->hasKeys()) {
			return ['ok' => false, 'data' => [], 'message' => 'the app’s client ID and secret aren’t saved yet'];
		}
		try {
			$resp = $this->http->newClient()->post($this->tokenUrl(), $this->opts([
				'headers' => ['Authorization' => 'Basic ' . base64_encode($this->clientId() . ':' . $this->clientSecret()), 'Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'],
				'body' => http_build_query($form),
			]));
		} catch (\Throwable $e) {
			return ['ok' => false, 'data' => [], 'message' => 'couldn’t reach Intuit (' . $e->getMessage() . ')'];
		}
		$data = json_decode((string)$resp->getBody(), true) ?: [];
		if ($resp->getStatusCode() !== 200 || !isset($data['access_token'], $data['refresh_token'])) {
			return ['ok' => false, 'data' => $data, 'message' => (string)($data['error_description'] ?? $data['error'] ?? ('status ' . $resp->getStatusCode()))];
		}
		return ['ok' => true, 'data' => $data, 'message' => ''];
	}

	/**
	 * A fresh access token for a company, refreshing it when it's (nearly) out. The new refresh
	 * token Intuit sends back is saved straight away (the old one stops working).
	 *
	 * @return array{ok: bool, token: string, message: string}
	 */
	public function accessToken(int $companyId, bool $force = false): array {
		$c = $this->conn($companyId);
		if ($c === null) {
			return ['ok' => false, 'token' => '', 'message' => 'Not connected to QuickBooks.'];
		}
		$now = $this->time->getTime();
		if (!$force && (int)$c['access_expires'] > $now + 300) {
			return ['ok' => true, 'token' => $this->plain($c['access_token']), 'message' => ''];
		}
		$refresh = $this->plain($c['refresh_token']);
		if ($refresh === '' || (int)$c['refresh_expires'] <= $now) {
			return ['ok' => false, 'token' => '', 'message' => 'The QuickBooks sign-in has run out. Connect again on the QuickBooks tab.'];
		}
		$res = $this->tokenCall(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
		if (!$res['ok']) {
			$msg = 'QuickBooks sign-in couldn’t be renewed (' . $res['message'] . '). Connect again on the QuickBooks tab.';
			$this->updateConn($companyId, ['last_error' => $msg]);
			return ['ok' => false, 'token' => '', 'message' => $msg];
		}
		$t = $res['data'];
		$this->updateConn($companyId, [
			'access_token' => $this->crypto->encrypt((string)$t['access_token']), 'access_expires' => $now + (int)($t['expires_in'] ?? 3600),
			'refresh_token' => $this->crypto->encrypt((string)$t['refresh_token']), 'refresh_expires' => $now + (int)($t['x_refresh_token_expires_in'] ?? 8640000),
		] + (isset($t['x_refresh_token_hard_expires_in']) ? ['refresh_hard_expires' => $now + (int)$t['x_refresh_token_hard_expires_in']] : []));
		return ['ok' => true, 'token' => (string)$t['access_token'], 'message' => ''];
	}

	// ---- API calls ---------------------------------------------------------------------------

	/**
	 * @param array<string, string> $params
	 * @return array{ok: bool, status: int, data: array<string, mixed>, message: string, tid: string}
	 */
	public function get(int $companyId, string $path, array $params = []): array {
		return $this->call($companyId, 'GET', $path, $params, null);
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array{ok: bool, status: int, data: array<string, mixed>, message: string, tid: string}
	 */
	public function post(int $companyId, string $path, array $body, ?string $requestId = null): array {
		// Intuit answers a repeated requestid with the first answer, so a retry can't add a second record.
		return $this->call($companyId, 'POST', $path, $requestId === null ? [] : ['requestid' => $requestId], $body);
	}

	/**
	 * Attach a file to a QuickBooks record (0.8.1).
	 *
	 * @return array{ok: bool, status: int, data: array<string, mixed>, message: string, tid: string}
	 */
	public function upload(int $companyId, string $entity, string $qboId, string $name, string $mime, string $data): array {
		$name = trim((string)preg_replace('/[^\p{L}\p{N} ._#-]+/u', '_', $name)) ?: 'receipt';
		$meta = json_encode(['AttachableRef' => [['EntityRef' => ['type' => $entity, 'value' => $qboId]]], 'FileName' => $name, 'ContentType' => $mime], JSON_UNESCAPED_UNICODE);
		$b = 'crewledger' . bin2hex(random_bytes(12));
		$raw = "--{$b}\r\nContent-Disposition: form-data; name=\"file_metadata_01\"; filename=\"attachment.json\"\r\nContent-Type: application/json; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n{$meta}\r\n"
			. "--{$b}\r\nContent-Disposition: form-data; name=\"file_content_01\"; filename=\"{$name}\"\r\nContent-Type: {$mime}\r\nContent-Transfer-Encoding: binary\r\n\r\n{$data}\r\n--{$b}--\r\n";
		$r = $this->call($companyId, 'POST', 'upload', [], null, ['multipart/form-data; boundary=' . $b, $raw]);
		// Intuit can answer 200 with a fault inside
		$fault = $r['data']['AttachableResponse'][0]['Fault'] ?? null;
		if ($r['ok'] && ($fault !== null || !isset($r['data']['AttachableResponse'][0]['Attachable']['Id']))) {
			return ['ok' => false, 'message' => self::errorText(400, ['Fault' => $fault ?? []])] + $r;
		}
		return $r;
	}

	/**
	 * One API call; an expired access token is renewed once and the call repeated.
	 *
	 * @param array<string, string> $params
	 * @param array<string, mixed>|null $body
	 * @param array{0: string, 1: string}|null $raw content type and body, for file uploads
	 * @return array{ok: bool, status: int, data: array<string, mixed>, message: string, tid: string}
	 */
	private function call(int $companyId, string $method, string $path, array $params, ?array $body, ?array $raw = null): array {
		$c = $this->conn($companyId);
		if ($c === null) {
			return ['ok' => false, 'status' => 0, 'data' => [], 'message' => 'Not connected to QuickBooks.', 'tid' => ''];
		}
		$url = $this->apiBase((string)$c['env']) . '/v3/company/' . rawurlencode((string)$c['realm_id']) . '/' . $path;
		$params['minorversion'] = self::MINOR;
		$url .= '?' . http_build_query($params);
		for ($try = 0; $try < 2; $try++) {
			$tok = $this->accessToken($companyId, $try > 0);
			if (!$tok['ok']) {
				return ['ok' => false, 'status' => 401, 'data' => [], 'message' => $tok['message'], 'tid' => ''];
			}
			$o = ['headers' => ['Authorization' => 'Bearer ' . $tok['token'], 'Accept' => 'application/json']];
			if ($body !== null) {
				$o['headers']['Content-Type'] = 'application/json';
				$o['body'] = json_encode($body);
			} elseif ($raw !== null) {
				[$o['headers']['Content-Type'], $o['body']] = $raw;
			}
			try {
				$client = $this->http->newClient();
				$resp = $method === 'GET' ? $client->get($url, $this->opts($o)) : $client->post($url, $this->opts($o));
			} catch (\Throwable $e) {
				return ['ok' => false, 'status' => 0, 'data' => [], 'message' => 'Couldn’t reach QuickBooks (' . $e->getMessage() . ').', 'tid' => ''];
			}
			$status = $resp->getStatusCode();
			$tid = (string)$resp->getHeader('intuit_tid');
			if ($status === 401 && $try === 0) {
				continue;
			}
			$data = json_decode((string)$resp->getBody(), true) ?: [];
			if ($status >= 200 && $status < 300) {
				return ['ok' => true, 'status' => $status, 'data' => $data, 'message' => '', 'tid' => $tid];
			}
			return ['ok' => false, 'status' => $status, 'data' => $data, 'message' => self::errorText($status, $data) . ($tid !== '' ? " (Intuit reference $tid)" : ''), 'tid' => $tid];
		}
		return ['ok' => false, 'status' => 401, 'data' => [], 'message' => 'QuickBooks refused the sign-in. Connect again on the QuickBooks tab.', 'tid' => ''];
	}

	/** @param array<string, mixed> $data */
	public static function errorText(int $status, array $data): string {
		$e = $data['Fault']['Error'][0] ?? $data['fault']['error'][0] ?? null;
		if (is_array($e)) {
			$m = trim(($e['Message'] ?? $e['message'] ?? '') . ': ' . ($e['Detail'] ?? $e['detail'] ?? ''), ': ');
			if ($m !== '') {
				return 'QuickBooks said: ' . $m;
			}
		}
		return match (true) {
			$status === 429 => 'QuickBooks is busy (too many requests); it will try again next hour.',
			$status === 403 => 'QuickBooks refused: the person who connected may not be an admin of that QuickBooks company.',
			$status >= 500 => 'QuickBooks had a problem on its side (status ' . $status . '); it will try again next hour.',
			default => 'QuickBooks answered with status ' . $status . '.',
		};
	}

	/**
	 * Every row of a query, page by page (QBO returns at most 1000 at a time).
	 *
	 * @return array{ok: bool, rows: list<array<string, mixed>>, message: string}
	 */
	public function queryAll(int $companyId, string $entity, string $where = ''): array {
		$rows = [];
		for ($start = 1; ; $start += 1000) {
			$q = "select * from $entity" . ($where !== '' ? " where $where" : '') . " STARTPOSITION $start MAXRESULTS 1000";
			$r = $this->get($companyId, 'query', ['query' => $q]);
			if (!$r['ok']) {
				return ['ok' => false, 'rows' => $rows, 'message' => $r['message']];
			}
			$page = $r['data']['QueryResponse'][$entity] ?? [];
			foreach ($page as $row) {
				$rows[] = $row;
			}
			if (count($page) < 1000) {
				return ['ok' => true, 'rows' => $rows, 'message' => ''];
			}
		}
	}
}
