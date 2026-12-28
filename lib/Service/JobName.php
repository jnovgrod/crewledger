<?php
/**
 * SPDX-FileCopyrightText: 2026 Jordan Novgrod
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\Db\Job;

/**
 * What a job or code is, in words, so two of them can be told apart in any list (0.8.4):
 * a job is "Customer · description" (its part number when it has no description), an overhead code
 * carries its company ("AB Shop"), and time off is as described. jobWhat() in crewledger-common.js
 * says the same on the screens.
 */
class JobName {
	public static function what(?Job $j, ?string $companyCode = null): string {
		if ($j === null) {
			return '';
		}
		$desc = trim((string)$j->getDescription());
		if ($j->getKind() === 'overhead') {
			$code = trim((string)$companyCode);
			return $code === '' || stripos($desc . ' ', $code . ' ') === 0 ? $desc : trim($code . ' ' . $desc);
		}
		if ($j->getKind() === 'timeoff') {
			return $desc;
		}
		return implode(' · ', array_filter([trim((string)$j->getCustomer()), $desc !== '' ? $desc : trim((string)$j->getPartNumber())], fn ($x) => $x !== ''));
	}

	/** With its number in front: "5100 Customer · description", "010 AB Office". */
	public static function full(?Job $j, ?string $companyCode = null): string {
		return $j === null ? '' : trim(PtoService::shown((string)$j->getNumber()) . ' ' . self::what($j, $companyCode));
	}
}
