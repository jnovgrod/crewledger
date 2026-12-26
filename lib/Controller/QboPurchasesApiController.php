<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Export\OdsWriter;
use OCA\CrewLedger\Service\PayRateService;
use OCA\CrewLedger\Service\QboClient;
use OCA\CrewLedger\Service\QboPurchases;
use OCA\CrewLedger\Service\ReportSheets;
use OCA\CrewLedger\Service\SetupService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * Supplier invoices to QuickBooks bills, card receipts to charges, and the month-end view (0.8.1).
 * The office sends and matches; the accounts and the automatic setting are for people who see pay
 * rates, like the other QuickBooks settings.
 */
class QboPurchasesApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private SetupService $setup,
		private PayRateService $rates,
		private QboClient $client,
		private QboPurchases $purchases,
		private ReportSheets $sheets,
		private \OCA\CrewLedger\Db\CompanyMapper $companies,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function office(): bool {
		return $this->setup->canOffice($this->userId);
	}

	private static function denied(string $m = 'Office only.'): DataResponse {
		return new DataResponse(['message' => $m], Http::STATUS_FORBIDDEN);
	}

	private static function reply(array $r): DataResponse {
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	private static function month(?string $m): string {
		return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)$m) ? (string)$m : date('Y-m');
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-qbo-month')]
	public function monthEnd(int $companyId, ?string $month = null): DataResponse {
		if (!$this->office()) {
			return self::denied();
		}
		if ($this->client->conn($companyId) === null) {
			return self::reply(['errors' => ['This company isn’t connected to QuickBooks.']]);
		}
		return new DataResponse($this->purchases->month($companyId, self::month($month)));
	}

	/** @param array<string, mixed> $settings */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-purchase-settings')]
	public function settings(int $companyId, array $settings = []): DataResponse {
		if (!$this->office() || !$this->rates->canSee($this->userId)) {
			return self::denied('Only people who see pay rates can change QuickBooks settings.');
		}
		return self::reply(['errors' => $this->purchases->saveSettings($companyId, $settings, (string)$this->userId)]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-qbo-receipt')]
	public function receipt(int $id): DataResponse {
		return $this->office() ? new DataResponse($this->purchases->forReceipt($id)) : self::denied();
	}

	/** What to do with one receipt: send, again, anyway, update, attach, link (to charge $qboId), unlink. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-receipt')]
	public function act(int $id, string $action, ?string $qboId = null): DataResponse {
		if (!$this->office()) {
			return self::denied();
		}
		@set_time_limit(0);
		$uid = (string)$this->userId;
		return self::reply(match ($action) {
			'send' => $this->purchases->sendBill($id, $uid),
			'anyway' => $this->purchases->sendBill($id, $uid, true),
			'again' => $this->purchases->sendBill($id, $uid, false, true),
			'update' => $this->purchases->updateBill($id, $uid),
			'attach' => $this->purchases->attachAgain($id, $uid),
			'link' => $this->purchases->applyCharge($id, (string)$qboId, $uid),
			'unlink' => $this->purchases->unlink($id, $uid),
			default => ['errors' => ['Unknown action.']],
		});
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-send-bills')]
	public function sendReady(int $companyId): DataResponse {
		if (!$this->office()) {
			return self::denied();
		}
		@set_time_limit(0);
		return new DataResponse(['errors' => []] + $this->purchases->sendReady($companyId, (string)$this->userId));
	}

	/** The month-end view as a spreadsheet, in the reports folder. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-qbo-month-save')]
	public function save(int $companyId, ?string $month = null): DataResponse {
		if (!$this->office()) {
			return self::denied();
		}
		$month = self::month($month);
		$code = (string)$this->companies->getById($companyId)?->getCode();
		$d = $this->purchases->month($companyId, $month);
		$b = fn (array $r) => array_map(fn ($v) => ['v' => $v, 'b' => true], $r);
		$w = new OdsWriter();
		$w->addSheet('Charges, no receipt', array_merge([$b(["{$code} card charges with no receipt, {$month}"]), [], $b(['Date', 'Card account', 'Payee', 'Amount', 'Category', 'Job in QuickBooks'])],
			array_map(fn ($x) => [$x['date'], $x['account'], $x['party'], $x['total'], implode(', ', $x['categories']), implode(', ', $x['jobs'])], $d['chargesNoReceipt'])), ['2.5cm', '4cm', '5cm', '2.5cm', '5cm', '6cm']);
		$w->addSheet('Receipts, no charge', array_merge([$b(["{$code} card receipts with no charge, {$month}"]), [], $b(['Date', 'Card', 'Vendor', 'Amount', 'Job', 'Who', 'Why'])],
			array_map(fn ($x) => [$x['docDate'], $x['card'], $x['vendor'], $x['amount'] === null ? null : (float)$x['amount'], $x['jobLabel'], $x['personName'], self::WHY[$x['why']] ?? ''], $d['receiptsNoCharge'])), ['2.5cm', '3.5cm', '5cm', '2.5cm', '6cm', '4cm', '8cm']);
		$w->addSheet('Invoices not sent', array_merge([$b(["{$code} supplier invoices not in QuickBooks"]), [], $b(['Date', 'Supplier', 'Invoice #', 'Amount', 'Due', 'Job', 'What is missing'])],
			array_map(fn ($x) => [$x['docDate'], $x['vendor'], $x['invoiceNumber'], $x['amount'] === null ? null : (float)$x['amount'], $x['dueDate'], $x['jobLabel'], implode(' ', $x['errors'])], $d['bills'])), ['2.5cm', '5cm', '3cm', '2.5cm', '2.5cm', '6cm', '10cm']);
		try {
			$r = $this->sheets->save((string)$this->userId, 'reports', "{$code} QuickBooks receipts {$month}.ods", $w->toString());
		} catch (\Throwable $e) {
			return self::reply(['errors' => ['Couldn’t save the file: ' . $e->getMessage()]]);
		}
		return new DataResponse(['errors' => []] + $r);
	}

	private const WHY = ['amount' => 'The receipt has no amount', 'card' => 'The card has no QuickBooks account picked', 'none' => 'No charge fits (maybe still in For review)',
		'one' => 'One charge fits', 'several' => 'More than one fits: pick one', 'otherjob' => 'The charge has another job on it'];
}
