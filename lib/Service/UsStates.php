<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

/**
 * US state codes for job sites and shops (0.7.2). Typing anything else let a county
 * abbreviation slip in as a state, which then went onto timesheets and payroll's By state tab.
 */
final class UsStates {
	/** Nearby states first, then the rest, as the pickers show them. */
	public const NAMES = [
		'VA' => 'Virginia', 'MD' => 'Maryland', 'WV' => 'West Virginia', 'PA' => 'Pennsylvania', 'DC' => 'District of Columbia',
		'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California', 'CO' => 'Colorado',
		'CT' => 'Connecticut', 'DE' => 'Delaware', 'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho',
		'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas', 'KY' => 'Kentucky', 'LA' => 'Louisiana',
		'ME' => 'Maine', 'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota', 'MS' => 'Mississippi',
		'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska', 'NV' => 'Nevada', 'NH' => 'New Hampshire',
		'NJ' => 'New Jersey', 'NM' => 'New Mexico', 'NY' => 'New York', 'NC' => 'North Carolina', 'ND' => 'North Dakota',
		'OH' => 'Ohio', 'OK' => 'Oklahoma', 'OR' => 'Oregon', 'RI' => 'Rhode Island', 'SC' => 'South Carolina',
		'SD' => 'South Dakota', 'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont',
		'WA' => 'Washington', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
	];

	public static function valid(?string $code): bool {
		return $code !== null && isset(self::NAMES[strtoupper(trim($code))]);
	}
}
