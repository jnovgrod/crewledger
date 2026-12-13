<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Service\QboClient;
use OCA\CrewLedger\Service\QboService;
use PHPUnit\Framework\TestCase;

/** 0.7.0: QuickBooks name matching, job names, how transactions are counted, P&L totals and error text. */
class QboTest extends TestCase {
	public function testNamesMatchIgnoringCaseAndSuffixes(): void {
		$this->assertSame('made up steel', QboService::norm('Made-Up Steel, Inc.'));
		$this->assertSame('made up steel', QboService::norm('  made up   STEEL llc '));
		$this->assertSame('a and b fab', QboService::norm('A & B Fab Co.'));
		$this->assertSame('made up company', QboService::norm('Made-up Company Inc'), 'only one suffix is taken off');
		$this->assertSame('', QboService::norm(' , '));
	}

	public function testJobNumberMatch(): void {
		$this->assertTrue(QboService::nameIsJob('8866 Grating', '8866'));
		$this->assertTrue(QboService::nameIsJob('8866-Grating', '8866'));
		$this->assertTrue(QboService::nameIsJob('lt26-201 rails', 'LT26-201'));
		$this->assertTrue(QboService::nameIsJob('8866', '8866'));
		$this->assertFalse(QboService::nameIsJob('88661 Other', '8866'));
		$this->assertFalse(QboService::nameIsJob('Grating 8866', '8866'));
		$this->assertFalse(QboService::nameIsJob('8866 x', ''));
	}

	public function testJobName(): void {
		$j = new Job();
		$j->setNumber('8866');
		$j->setDescription('Grating: phase "2"');
		$this->assertSame('8866 Grating phase 2', QboService::jobName($j));
		$j->setDescription(str_repeat('x', 200));
		$this->assertSame(100, mb_strlen(QboService::jobName($j)));
		$j->setDescription(null);
		$this->assertSame('8866', QboService::jobName($j));
	}

	public function testTransactionRows(): void {
		$inv = QboService::txnRows('Invoice', ['Id' => '1', 'TxnDate' => '2026-02-01', 'DocNumber' => 'I-1', 'CustomerRef' => ['value' => '10', 'name' => 'X:8866'], 'TotalAmt' => 100, 'Balance' => 40]);
		$this->assertCount(1, $inv);
		$this->assertSame(100.0, $inv[0]['amount']);
		$this->assertSame(40.0, $inv[0]['balance']);
		$this->assertSame('10', $inv[0]['qbo_customer_id']);

		$this->assertSame(-25.0, QboService::txnRows('CreditMemo', ['Id' => '2', 'TotalAmt' => 25, 'CustomerRef' => ['value' => '10']])[0]['amount']);

		$pay = QboService::txnRows('Payment', ['Id' => '3', 'TotalAmt' => 70, 'CustomerRef' => ['value' => '1'], 'Line' => [
			['Amount' => 50, 'LinkedTxn' => [['TxnId' => '1', 'TxnType' => 'Invoice']]],
			['Amount' => 5, 'LinkedTxn' => [['TxnId' => '9', 'TxnType' => 'CreditMemo']]],
		]]);
		$this->assertCount(2, $pay);
		$this->assertSame(['Invoice', '1', 50.0], [$pay[0]['linked_type'], $pay[0]['linked_id'], $pay[0]['amount']]);
		$this->assertSame(20.0, $pay[1]['amount'], 'the part not applied to an invoice is kept apart');

		$bill = QboService::txnRows('Bill', ['Id' => '4', 'VendorRef' => ['value' => '20', 'name' => 'V'], 'Balance' => 15, 'Line' => [
			['Amount' => 12, 'AccountBasedExpenseLineDetail' => ['CustomerRef' => ['value' => '10']]],
			['Amount' => 3, 'AccountBasedExpenseLineDetail' => []],
			['Amount' => 15, 'DetailType' => 'SubTotalLineDetail'],
		]]);
		$this->assertCount(2, $bill);
		$this->assertSame('10', $bill[0]['qbo_customer_id']);
		$this->assertNull($bill[1]['qbo_customer_id']);
		$this->assertSame('V', $bill[0]['party']);

		$this->assertSame(-8.0, QboService::txnRows('Purchase', ['Id' => '5', 'Credit' => true, 'Line' => [['Amount' => 8, 'ItemBasedExpenseLineDetail' => ['CustomerRef' => ['value' => '10']]]]])[0]['amount']);
		$this->assertSame(8.0, QboService::txnRows('Purchase', ['Id' => '6', 'Line' => [['Amount' => 8, 'ItemBasedExpenseLineDetail' => []]]])[0]['amount']);
		$this->assertSame(-4.0, QboService::txnRows('VendorCredit', ['Id' => '7', 'Line' => [['Amount' => 4, 'AccountBasedExpenseLineDetail' => []]]])[0]['amount']);
		$this->assertSame([], QboService::txnRows('JournalEntry', ['Id' => '8']));
	}

	public function testProfitAndLossTotals(): void {
		$row = fn ($g, $v) => ['group' => $g, 'Summary' => ['ColData' => [['value' => $g], ['value' => $v]]]];
		$t = QboService::plTotals(['Rows' => ['Row' => [$row('Income', '1,500.50'), $row('COGS', '500'), $row('GrossProfit', '1000.50'), $row('Expenses', '200'), $row('NetIncome', '800.50')]]]);
		$this->assertSame(1500.5, $t['income']);
		$this->assertSame(1000.5, $t['gross']);
		$this->assertSame(800.5, $t['net']);
		$this->assertSame(0.0, $t['otherExpenses']);
		$t = QboService::plTotals(['Rows' => ['Row' => [$row('Income', '100'), $row('COGS', '40')]]]);
		$this->assertSame(60.0, $t['gross'], 'gross worked out when the report leaves it out');
	}

	public function testErrorText(): void {
		$this->assertSame('QuickBooks said: Duplicate Name Exists Error: The name supplied already exists.',
			QboClient::errorText(400, ['Fault' => ['Error' => [['Message' => 'Duplicate Name Exists Error', 'Detail' => 'The name supplied already exists.']]]]));
		$this->assertStringContainsString('busy', QboClient::errorText(429, []));
		$this->assertStringContainsString('admin', QboClient::errorText(403, []));
		$this->assertStringContainsString('its side', QboClient::errorText(503, []));
	}
}
