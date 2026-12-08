<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Company;
use OCA\CrewLedger\Db\Job;
use OCA\CrewLedger\Service\DeckService;
use OCA\CrewLedger\Service\JobNumbers;
use OCA\CrewLedger\Service\SetupService;
use OCA\CrewLedger\Service\WonService;
use PHPUnit\Framework\TestCase;

/** 0.4.1: setup-file job numbers, folder lists, Deck card links and archiving. All data made up. */
class DeckLinksTest extends TestCase {
	private function job(string $kind, string $status): Job {
		$j = new Job();
		$j->setKind($kind);
		$j->setStatus($status);
		return $j;
	}

	public function testExpandSingleNumbers(): void {
		$this->assertSame(['1234'], JobNumbers::expand('1234')['numbers']);
		$this->assertSame(['1234A'], JobNumbers::expand('1234a')['numbers']);
		$this->assertSame(['SP99-123'], JobNumbers::expand(' SP99-123 ')['numbers']);
		// Yearly numbers aren't ranges.
		$this->assertSame(['99-101'], JobNumbers::expand('99-101')['numbers']);
		$this->assertSame(['0007'], JobNumbers::expand('0007')['numbers']);
		$this->assertSame(['98-0XX'], JobNumbers::expand('98-0xx')['numbers']);
	}

	public function testExpandRangesAndLists(): void {
		$this->assertSame(['5100', '5101', '5102'], JobNumbers::expand('5100-5102')['numbers']);
		$this->assertSame(['5196', '5197', '5198'], JobNumbers::expand('5196-98')['numbers']);
		$this->assertSame(['5130A', '5131A', '5132A'], JobNumbers::expand('5130-5132A')['numbers']);
		$this->assertSame(['5176', '5174A'], JobNumbers::expand('5176 5174A')['numbers']);
		$this->assertSame(['5176', '5174A'], JobNumbers::expand('5176, 5174A')['numbers']);
		$this->assertSame(['0998', '0999', '1000'], JobNumbers::expand('0998-1000')['numbers']);
	}

	public function testExpandRefusesNonsense(): void {
		$this->assertNotNull(JobNumbers::expand('5102-5100')['error']);
		$this->assertNotNull(JobNumbers::expand('1200-9999')['error']);
		$this->assertNotNull(JobNumbers::expand('')['error']);
		$this->assertNotNull(JobNumbers::expand('12/34')['error']);
		$this->assertNotNull(JobNumbers::expand('../x')['error']);
		$this->assertCount(50, JobNumbers::expand('1000-1049')['numbers']);
	}

	public function testValidNumbers(): void {
		foreach (['1234', '1234A', 'SP99-123', '99-101', '990109-01-XF', '990413-01-XM-B', 'Q99015', 'AB99-201', 'VAC', '0010'] as $n) {
			$this->assertTrue(JobNumbers::validNumber($n), $n);
		}
		foreach (['', '12 34', 'a/b', '-12', '12:3', str_repeat('9', 33)] as $n) {
			$this->assertFalse(JobNumbers::validNumber($n), $n);
		}
	}

	public function testFolderListAndWorkType(): void {
		$this->assertSame(['Shop/1234 Acme', 'Weld/Acme'], SetupService::folderList("/Shop/1234 Acme/; Weld/Acme\n"));
		$this->assertSame(['A', 'B'], SetupService::folderList(['A', ' B ', 'A', '']));
		$this->assertSame([], SetupService::folderList(null));
		$this->assertSame('fab', SetupService::workType('Fabrication'));
		$this->assertSame('mach', SetupService::workType('mach'));
		$this->assertSame('mix', SetupService::workType('Fab and machining'));
		$this->assertSame('field', SetupService::workType('field'));
		$this->assertNull(SetupService::workType(''));
	}

	public function testKeepOldTitle(): void {
		$d = DeckService::keepOldTitle('', "SO 1234  Acme\nrails \$9K", '1234 · Acme · rails');
		$this->assertSame('Title before CrewLedger: SO 1234 Acme rails $9K', $d);
		// Loading again doesn't add it twice.
		$this->assertSame($d, DeckService::keepOldTitle($d, "SO 1234  Acme\nrails \$9K", '1234 · Acme · rails'));
		$this->assertSame("Notes\n\n---\nTitle before CrewLedger: Old", DeckService::keepOldTitle('Notes', 'Old', 'New'));
		$this->assertSame('Notes', DeckService::keepOldTitle('Notes', 'Same', 'Same'));
	}

	public function testWhichCardsAreArchived(): void {
		$this->assertTrue(DeckService::wantArchived($this->job('job', 'closed'), false));
		$this->assertFalse(DeckService::wantArchived($this->job('job', 'open'), true));
		$this->assertFalse(DeckService::wantArchived($this->job('quote', 'open'), true));
		$this->assertFalse(DeckService::wantArchived($this->job('quote', 'won'), true));
		// A lost quote's card is left as it is; the background job archives it after N days.
		$this->assertTrue(DeckService::wantArchived($this->job('quote', 'lost'), true));
		$this->assertFalse(DeckService::wantArchived($this->job('quote', 'lost'), false));
	}

	public function testLostCardDays(): void {
		$c = new Company();
		$this->assertSame(30, DeckService::lostCardDays($c));
		$c->setLostCardDays(0);
		$this->assertSame(0, DeckService::lostCardDays($c));
		$c->setLostCardDays(45);
		$this->assertSame(45, DeckService::lostCardDays($c));
	}

	public function testLostDates(): void {
		$q = $this->job('quote', 'lost');
		SetupService::lostDates($q, 'open', 1000);
		$this->assertSame(1000, $q->getLostAt());
		SetupService::lostDates($q, 'lost', 2000);
		$this->assertSame(1000, $q->getLostAt());
		$q->setWonSteps('{"lostArchived":1500,"cardIn":null}');
		$q->setStatus('open');
		SetupService::lostDates($q, 'lost', 3000);
		$this->assertNull($q->getLostAt());
		$this->assertSame('{"cardIn":null}', $q->getWonSteps());
		$this->assertNull(WonService::withoutLostArchived('{"lostArchived":1}'));
		$this->assertSame('x', WonService::withoutLostArchived('x'));
	}
}
