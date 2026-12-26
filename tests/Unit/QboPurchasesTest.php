<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Service\EntryRules;
use OCA\CrewLedger\Service\PtoService;
use OCA\CrewLedger\Service\QboPurchases;
use OCA\CrewLedger\Service\QboService;
use PHPUnit\Framework\TestCase;

class QboPurchasesTest extends TestCase {
	private function job(string $kind): Job {
		$j = new Job();
		$j->setKind($kind);
		$j->setNumber($kind === 'timeoff' ? 'VAC' : '100');
		$j->setStatus('open');
		$j->setCompanyId(1);
		return $j;
	}

	private function errors(string $kind, string $date): array {
		return EntryRules::validate($this->job($kind), $date, 8, 'x', 'shop', null, '2026-12-26', false, 1);
	}

	public function testOnlyTimeOffGoesInAhead(): void {
		$this->assertSame('2027-12-31', EntryRules::timeOffUntil('2026-12-26'));
		$this->assertSame([], $this->errors('timeoff', '2027-12-31'));
		$this->assertCount(1, $this->errors('timeoff', '2028-01-01'));
		$this->assertCount(1, $this->errors('job', '2026-12-27'));
		$this->assertCount(1, $this->errors('overhead', '2026-12-27'));
		$this->assertSame([], $this->errors('job', '2026-12-26'));
	}

	public function testUnpaidShowsAsLwop(): void {
		$this->assertSame('LWOP', PtoService::shown('UNP'));
		$this->assertSame('VAC', PtoService::shown('VAC'));
		$this->assertSame('', PtoService::shown(null));
	}

	public function testCardAccount(): void {
		$cards = ['4321 Shop card' => '80', '9753 Truck' => '81', 'x9753 spare' => '82'];
		$this->assertSame('80', QboPurchases::cardAccount($cards, '4321 Shop card'));
		$this->assertSame('80', QboPurchases::cardAccount($cards, 'card ending 4321'));
		$this->assertSame('81', QboPurchases::cardAccount($cards, '9753'));
		$this->assertSame(null, QboPurchases::cardAccount($cards, '9999'));
		$this->assertSame(null, QboPurchases::cardAccount(['1111 a' => '1', '1111 b' => '2'], '1111'));
		$this->assertSame(null, QboPurchases::cardAccount($cards, 'the blue one'));
	}

	public function testBillPaymentRows(): void {
		$r = QboService::txnRows('BillPayment', ['Id' => '9', 'TxnDate' => '2026-12-01', 'VendorRef' => ['value' => '20', 'name' => 'V'], 'Line' => [
			['Amount' => 10, 'LinkedTxn' => [['TxnId' => '5', 'TxnType' => 'Bill']]], ['Amount' => 2, 'LinkedTxn' => [['TxnId' => '6', 'TxnType' => 'VendorCredit']]]]]);
		$this->assertCount(1, $r);
		$this->assertSame('5', $r[0]['linked_id']);
	}

	public function testChargeRowsKeepTheCardAccount(): void {
		$r = QboService::txnRows('Purchase', ['Id' => '3', 'TxnDate' => '2026-12-01', 'Credit' => true, 'AccountRef' => ['value' => '80'], 'EntityRef' => ['value' => '7', 'name' => 'Store'],
			'Line' => [['Amount' => 5, 'DetailType' => 'AccountBasedExpenseLineDetail', 'AccountBasedExpenseLineDetail' => ['AccountRef' => ['value' => '72', 'name' => 'Supplies']]]]]);
		$this->assertSame('80', $r[0]['account_id']);
		$this->assertSame('Supplies', $r[0]['category']);
		$this->assertSame(-5.0, $r[0]['amount']);
	}
}
