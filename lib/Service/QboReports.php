<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Service;

use OCA\CrewLedger\AppInfo\Application;
use OCP\IAppConfig;

/**
 * Reports that use QuickBooks (08, 0.7.0): invoiced and paid added to job profit, the company
 * month (QBO profit and loss next to CrewLedger hours) and the sales rep's commission basis.
 */
class QboReports {
	public function __construct(
		private QboService $qbo,
		private QboClient $client,
		private ReportService $reports,
		private IAppConfig $config,
	) {
	}

	/** Is any company connected? (The reports only show QuickBooks columns when one is.) */
	public function any(?int $cid = null): bool {
		foreach ($this->client->conns() as $c) {
			if ($cid === null || (int)$c['company_id'] === $cid) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Add invoiced, paid and open balance from QuickBooks to job-profit rows and totals. The profit
	 * figures don't change: they still use the sold value.
	 *
	 * @param array<string, mixed> $r a job-profit report
	 * @return array<string, mixed>
	 */
	public function addToProfit(array $r): array {
		if (!$this->any()) {
			return $r + ['qbo' => false];
		}
		$f = $this->qbo->jobFigures();
		$linked = 0;
		foreach ($r['rows'] as &$row) {
			$x = $f[(int)$row['jobId']] ?? null;
			$row['qboInvoiced'] = $x['invoiced'] ?? null;
			$row['qboPaid'] = $x['paid'] ?? null;
			$row['qboBalance'] = $x['balance'] ?? null;
			$row['qboCosts'] = $x['costs'] ?? null;
			$linked += $x === null ? 0 : 1;
		}
		unset($row);
		foreach ($r['totals'] as &$t) {
			$rs = array_filter($r['rows'], fn ($x) => $t['label'] === $x['company'] || !in_array($t['label'], array_column($r['rows'], 'company'), true));
			foreach (['qboInvoiced', 'qboPaid', 'qboBalance', 'qboCosts'] as $k) {
				$t[$k] = round(array_sum(array_map(fn ($x) => (float)($x[$k] ?? 0), $rs)), 2);
			}
		}
		unset($t);
		if ($linked < count($r['rows'])) {
			$r['notes'][] = (count($r['rows']) - $linked) . ' of these jobs aren’t linked to QuickBooks, so they show no invoiced or paid (QuickBooks tab › Jobs).';
		}
		return $r + ['qbo' => true];
	}

	/**
	 * One company, month by month: QuickBooks profit and loss, and CrewLedger hours. Overhead is
	 * QBO's expenses (below gross profit) plus other expenses; break-even is overhead ÷ hours on the
	 * company's jobs: what each job hour must bring in above its direct costs to cover overhead.
	 *
	 * @return array<string, mixed>
	 */
	public function companyMonth(int $cid, string $from, string $to): array {
		$notes = [];
		if ($this->client->conn($cid) === null) {
			return ['rows' => [], 'totals' => null, 'notes' => ['This company isn’t connected to QuickBooks (QuickBooks tab).'], 'withLabor' => true];
		}
		$jobs = $this->reports->jobMap();
		$people = $this->reports->personMap();
		$hours = [];
		foreach ($this->reports->entries($from, $to) as $e) {
			$j = $jobs[$e['job']] ?? null;
			$p = $people[$e['person']] ?? null;
			if ($j === null) {
				continue;
			}
			$m = substr($e['date'], 0, 7);
			$hours[$m] ??= ['jobHours' => 0.0, 'paid' => 0.0, 'worked' => 0.0, 'ownJobHours' => 0.0];
			$onOurJob = (int)$j->getCompanyId() === $cid && in_array($j->getKind(), ['job', 'standing'], true);
			if ($onOurJob) {
				$hours[$m]['jobHours'] += $e['hours'];
			}
			if ($p !== null && (int)$p->getCompanyId() === $cid) {
				$off = $this->reports->isTimeOff($j);
				$unpaid = mb_strtoupper((string)$j->getNumber()) === 'UNP';
				if (!$unpaid) {
					$hours[$m]['paid'] += $e['hours'];
				}
				if (!$off) {
					$hours[$m]['worked'] += $e['hours'];
					if (in_array($j->getKind(), ['job', 'standing'], true)) {
						$hours[$m]['ownJobHours'] += $e['hours'];
					}
				}
			}
		}
		$rows = [];
		$start = new \DateTimeImmutable(substr($from, 0, 7) . '-01');
		$end = new \DateTimeImmutable($to);
		$sum = ['income' => 0.0, 'cogs' => 0.0, 'gross' => 0.0, 'overhead' => 0.0, 'net' => 0.0, 'jobHours' => 0.0, 'paid' => 0.0, 'worked' => 0.0, 'ownJobHours' => 0.0];
		for ($d = $start; $d <= $end; $d = $d->modify('+1 month')) {
			$m = $d->format('Y-m');
			$mFrom = max($from, $d->format('Y-m-01'));
			$mTo = min($to, $d->format('Y-m-t'));
			$pl = $this->qbo->profitAndLoss($cid, $mFrom, $mTo);
			if (!$pl['ok']) {
				return ['rows' => [], 'totals' => null, 'notes' => ['QuickBooks didn’t answer: ' . $pl['message']], 'withLabor' => true];
			}
			$h = $hours[$m] ?? ['jobHours' => 0.0, 'paid' => 0.0, 'worked' => 0.0, 'ownJobHours' => 0.0];
			$row = ['month' => $m, 'from' => $mFrom, 'to' => $mTo, 'income' => $pl['income'] + $pl['otherIncome'], 'cogs' => $pl['cogs'], 'gross' => $pl['gross'] + $pl['otherIncome'],
				'overhead' => $pl['expenses'] + $pl['otherExpenses'], 'net' => $pl['net']] + $h;
			$rows[] = self::finishMonth($row);
			foreach ($sum as $k => $_) {
				$sum[$k] += $row[$k];
			}
		}
		$totals = self::finishMonth(['month' => 'Total', 'from' => $from, 'to' => $to] + $sum);
		$notes[] = 'Income, cost of goods sold, overhead (expenses and other expenses) and net come from the QuickBooks profit and loss (accrual). Hours come from CrewLedger, approved and not yet approved.';
		$notes[] = 'Job hours = hours on this company’s jobs and standing jobs, by anyone. Paid hours = hours paid to this company’s people, PTO and holiday included. Utilization = their job hours ÷ their worked hours.';
		$notes[] = 'Break-even = overhead ÷ job hours: what each job hour has to bring in above materials, labor and other job costs to cover overhead.';
		$notes[] = 'Amounts billed between the companies are not taken out here; they show as income in one company and cost in the other.';
		return ['rows' => $rows, 'totals' => $totals, 'notes' => $notes, 'withLabor' => true, 'withCost' => true];
	}

	/** @param array<string, mixed> $r @return array<string, mixed> */
	private static function finishMonth(array $r): array {
		foreach (['income', 'cogs', 'gross', 'overhead', 'net'] as $k) {
			$r[$k] = round((float)$r[$k], 2);
		}
		foreach (['jobHours', 'paid', 'worked', 'ownJobHours'] as $k) {
			$r[$k] = round((float)$r[$k], 2);
		}
		$r['utilization'] = $r['worked'] > 0 ? round($r['ownJobHours'] / $r['worked'], 4) : null;
		$r['breakEven'] = $r['jobHours'] > 0 ? round($r['overhead'] / $r['jobHours'], 2) : null;
		$r['grossPerHour'] = $r['jobHours'] > 0 ? round($r['gross'] / $r['jobHours'], 2) : null;
		return $r;
	}

	public function commissionPct(int $cid): ?float {
		$v = $this->config->getValueString(Application::APP_ID, 'qbo_commission_' . $cid, '');
		return is_numeric($v) ? (float)$v : null;
	}

	/** @return array{errors: list<string>} */
	public function saveCommissionPct(int $cid, string $pct): array {
		$pct = trim(str_replace('%', '', $pct));
		if ($pct !== '' && (!is_numeric($pct) || (float)$pct < 0 || (float)$pct > 100)) {
			return ['errors' => ['The commission is a percent from 0 to 100, or empty.']];
		}
		$this->config->setValueString(Application::APP_ID, 'qbo_commission_' . $cid, $pct);
		return ['errors' => []];
	}

	/**
	 * The sales rep's commission basis: customer payments dated in the range on the invoices of the
	 * rep's jobs (and sales receipts), per job. With a commission % set for the company, the amount.
	 *
	 * @return array<string, mixed>
	 */
	public function commission(int $cid, string $from, string $to): array {
		$co = $this->reports->companyMap()[$cid];
		if ($this->client->conn($cid) === null) {
			return ['rows' => [], 'totals' => null, 'rep' => SignoffService::repName($co), 'pct' => null, 'notes' => ['This company isn’t connected to QuickBooks (QuickBooks tab).'], 'withLabor' => true];
		}
		$pct = $this->commissionPct($cid);
		$figs = $this->qbo->jobFigures([$cid], $from, $to);
		$links = $this->qbo->links($cid, 'job');
		$rows = [];
		$notLinked = 0;
		foreach ($this->reports->jobMap() as $id => $j) {
			if (!SignoffService::isRepJob($j, $co)) {
				continue;
			}
			if (!isset($links[(string)$id])) {
				$notLinked++;
				continue;
			}
			$f = $figs[$id] ?? null;
			if ($f === null || abs($f['paid']) < 0.005) {
				continue;
			}
			$rows[] = ['jobId' => $id, 'number' => $j->getNumber(), 'customer' => $j->getCustomer(), 'description' => $j->getDescription(), 'status' => $j->getStatus(),
				'sold' => $j->getSoldValue() === null ? null : (float)$j->getSoldValue(), 'invoiced' => $f['invoiced'], 'paid' => $f['paid'], 'balance' => $f['balance'],
				'commission' => $pct === null ? null : round($f['paid'] * $pct / 100, 2)];
		}
		usort($rows, fn ($a, $b) => strcmp((string)$a['number'], (string)$b['number']));
		$paid = round(array_sum(array_column($rows, 'paid')), 2);
		$notes = ['Paid = customer payments dated in the range applied to the job’s invoices in QuickBooks, plus sales receipts on the job. Jobs with nothing paid in the range aren’t listed.'];
		if ($pct === null) {
			$notes[] = 'No commission percent is set for this company, so only the basis is shown (set it above the report).';
		}
		if ($notLinked > 0) {
			$notes[] = $notLinked . ' of the sales rep’s jobs aren’t linked to QuickBooks, so their payments aren’t counted (QuickBooks tab › Jobs).';
		}
		return ['rows' => $rows, 'rep' => SignoffService::repName($co), 'pct' => $pct,
			'totals' => ['paid' => $paid, 'invoiced' => round(array_sum(array_column($rows, 'invoiced')), 2), 'commission' => $pct === null ? null : round($paid * $pct / 100, 2), 'jobs' => count($rows)],
			'notes' => $notes, 'withLabor' => true, 'withWages' => true];
	}
}
