<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Tests\Unit;

use OCA\CrewLedger\Db\Supplier;
use OCA\CrewLedger\Service\SupplierNames;
use PHPUnit\Framework\TestCase;

/** 0.8.11: which supplier a typed name means. Made-up names. */
class SupplierNamesTest extends TestCase {
	private static function s(int $id, string $name, array $other = []): Supplier {
		$s = new Supplier();
		$s->setId($id);
		$s->setName($name);
		$s->setAliases($other === [] ? null : (string)json_encode($other));
		return $s;
	}

	private static function id(string $typed, array $list): ?int {
		$s = SupplierNames::match($typed, $list);
		return $s === null ? null : (int)$s->getId();
	}

	public function testMatch(): void {
		$l = [self::s(1, 'Acme Trading, Inc.', ['ATC Supply']), self::s(2, 'Bolt House')];
		$this->assertSame(1, self::id('ACME trading', $l));
		$this->assertSame(1, self::id('atc supply', $l));
		$this->assertSame(2, self::id(' Bolt House LLC ', $l));
		$this->assertSame(null, self::id('Acme', $l));
		$this->assertSame(null, self::id('', $l));
		$this->assertSame(null, self::id('...', $l));
	}

	public function testNeverGuesses(): void {
		$l = [self::s(1, 'Acme Inc'), self::s(2, 'Acme LLC')];
		$this->assertSame(null, self::id('Acme', $l));
		$this->assertSame(2, self::id('acme llc', $l));
		// the name on the list comes before a learned one
		$this->assertSame(2, self::id('Bolt House', [self::s(1, 'Acme', ['Bolt House']), self::s(2, 'Bolt House')]));
	}

	public function testBrokenListOfNames(): void {
		$s = self::s(1, 'Acme');
		$s->setAliases('not json');
		$this->assertSame([], SupplierNames::others($s));
		$s->setAliases('["A", "", 5]');
		$this->assertSame(['A'], SupplierNames::others($s));
	}

	public function testSuggest(): void {
		$l = [self::s(1, 'Acme Trading'), self::s(2, 'Bolt House'), self::s(3, 'Steel Made Up'), self::s(4, 'Eastern Metal Works')];
		$ids = fn (string $t, ?int $first = null) => array_map(fn ($s) => (int)$s->getId(), SupplierNames::suggest($t, $l, $first));
		$this->assertSame([1], $ids('Acme Trading Co LLC'));
		$this->assertSame([2], $ids('Bolthouse'));
		$this->assertSame([2], $ids('Bolt Huose'));
		$this->assertSame([4], $ids('EMW'));
		$this->assertSame([], $ids('Steel Other'));
		$this->assertSame([], $ids('Corner Store'));
		$this->assertSame([3, 1], $ids('Acme', 3));
		$this->assertSame([], $ids(' ', 3));
	}
}
