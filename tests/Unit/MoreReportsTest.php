<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Migration\Version000600Date20261213180000;
use OCA\CrewLedger\Service\MoreReports;
use PHPUnit\Framework\TestCase;

/** 0.6.0: quote dates and values, win rate, pipeline ages and where an hour was worked. */
class MoreReportsTest extends TestCase {
	public function testDateFromOldQuoteNumber(): void {
		$this->assertSame('2099-12-04', Version000600Date20261213180000::dateFromNumber('991204-01-XF'));
		$this->assertSame('2026-11-03', Version000600Date20261213180000::dateFromNumber(' 261103-02-NM-B'));
		$this->assertNull(Version000600Date20261213180000::dateFromNumber('261399-01-NF')); // no 13th month
		$this->assertNull(Version000600Date20261213180000::dateFromNumber('LT26-201'));
		$this->assertNull(Version000600Date20261213180000::dateFromNumber('Q99095'));
	}

	public function testQuoteDate(): void {
		$this->assertSame('2026-05-01', MoreReports::quoteDate('2026-05-01', '991204-01-XF', 1));
		$this->assertSame('2099-12-04', MoreReports::quoteDate('', '991204-01-XF', 1));
		$this->assertNull(MoreReports::quoteDate(null, 'LT26-201', null));
		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string)MoreReports::quoteDate(null, 'LT26-201', 1765000000));
	}

	public function testQuoteValue(): void {
		$this->assertSame([30000.0, 'job'], MoreReports::quoteValue('25000', 24000.0, 30000.0));
		$this->assertSame([25000.0, 'typed'], MoreReports::quoteValue('25000', 24000.0, null));
		$this->assertSame([24000.0, 'estimate'], MoreReports::quoteValue(null, 24000.0, 0.0));
		$this->assertSame([null, 'none'], MoreReports::quoteValue('0', null, null));
		$this->assertSame([null, 'none'], MoreReports::quoteValue('abc', -5.0, null));
	}

	public function testWinGroup(): void {
		$g = MoreReports::winGroup([
			['status' => 'won', 'value' => 30000.0],
			['status' => 'lost', 'value' => 20000.0],
			['status' => 'lost', 'value' => null],
			['status' => 'open', 'value' => 5000.0],
		]);
		$this->assertSame(4, $g['quotes']);
		$this->assertSame(1, $g['won']);
		$this->assertSame(2, $g['lost']);
		$this->assertSame(1, $g['open']);
		$this->assertSame(0.3333, $g['winRate']);
		$this->assertSame(0.6, $g['winRateValue']);
		$this->assertSame(1, $g['noValue']);
		$this->assertSame(5000.0, $g['openValue']);
		$none = MoreReports::winGroup([['status' => 'open', 'value' => null]]);
		$this->assertNull($none['winRate']);
		$this->assertNull($none['winRateValue']);
	}

	public function testAgeGroups(): void {
		$this->assertSame('0–30 days', MoreReports::ageGroup(0));
		$this->assertSame('0–30 days', MoreReports::ageGroup(30));
		$this->assertSame('31–60 days', MoreReports::ageGroup(31));
		$this->assertSame('61–90 days', MoreReports::ageGroup(90));
		$this->assertSame('Over 90 days', MoreReports::ageGroup(91));
	}

	public function testPlaceOfAnHour(): void {
		$job = new Job();
		$job->setSiteState('VA');
		$job->setSiteCounty('Some County');
		$job->setSitePlace('Sometown');
		$site = ['location' => 'site', 'state' => 'VA', 'place' => 'Sometown'];
		$this->assertSame(['VA', 'Some County'], MoreReports::placeOf($site, $job, 'MD', 'Shoptown'));
		$job->setSiteCounty(null);
		$this->assertSame(['VA', 'Sometown'], MoreReports::placeOf($site, $job, 'MD', 'Shoptown'));
		$this->assertSame(['MD', 'Shoptown (shop)'], MoreReports::placeOf(['location' => 'shop', 'state' => null, 'place' => null], $job, 'MD', 'Shoptown'));
		$this->assertSame(['WV', 'Othertown (shop)'], MoreReports::placeOf(['location' => 'shop', 'state' => 'WV', 'place' => 'Othertown'], $job, 'MD', 'Shoptown'));
	}
}
