<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\CompanyMapper;

/**
 * Where a company’s quote counter starts, from the setup file (`quoteNext` on a company, e.g. 201 for
 * AB26-201). Only used while the counter hasn't started this year: once it has (a quote was added, or
 * the office set it on the Quotes tab), the file leaves it alone. Job counters need nothing: they
 * continue after the highest job number already in CrewLedger.
 */
class SetupCounters {
	public function __construct(
		private QuoteService $quotes,
		private CompanyMapper $companies,
	) {
	}

	/**
	 * @param array<string, mixed> $data the setup file
	 * @return list<string> notes
	 */
	public function apply(array $data): array {
		$notes = [];
		$year = $this->quotes->year();
		foreach ($data['companies'] ?? [] as $c) {
			$next = $c['quoteNext'] ?? null;
			if (!is_int($next) && !(is_string($next) && ctype_digit($next))) {
				continue;
			}
			$co = $this->companies->findOneWhere(['code' => strtoupper((string)($c['code'] ?? ''))]);
			if ($co === null) {
				continue;
			}
			if ($this->quotes->counterValue((int)$co->getId(), $year) !== null) {
				$notes[] = $co->getCode() . ': quote numbering had already started; next is still ' . $this->quotes->peekNext($co) . ' (change it on the Quotes tab if needed).';
				continue;
			}
			$errors = $this->quotes->setNext($co, (int)$next, $year);
			$notes[] = $errors === []
				? $co->getCode() . ': next quote number set to ' . $this->quotes->peekNext($co) . '.'
				: $co->getCode() . ': next quote number not set: ' . implode(' ', $errors);
		}
		return $notes;
	}
}
