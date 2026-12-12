<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Db\PersonMapper;
use OCA\CrewLedger\Service\BenefitService;
use OCA\CrewLedger\Service\LaborCostService;
use OCA\CrewLedger\Service\PayRateService;
use OCA\CrewLedger\Service\SetupService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;

/**
 * Office › Labor cost (0.4.9): each worker's yearly and hourly cost (wages, fringe, payroll taxes,
 * workers' comp, other company costs) and the company set-up behind it. Only people who see pay rates.
 */
class LaborApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private SetupService $setup,
		private PayRateService $rates,
		private BenefitService $benefits,
		private LaborCostService $labor,
		private PersonMapper $people,
		private CompanyMapper $companies,
		private ITimeFactory $time,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function denied(): ?DataResponse {
		return $this->rates->canSee($this->userId) ? null
			: new DataResponse(['message' => 'Only people ticked “Sees pay rates” can see labor costs.'], Http::STATUS_FORBIDDEN);
	}

	private function day(string $date): string {
		return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : $this->time->getDateTime()->format('Y-m-d');
	}

	/** Everyone on payroll with their cost per hour on a date, and the companies. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-labor')]
	public function overview(string $date = ''): DataResponse {
		if ($d = $this->denied()) {
			return $d;
		}
		$date = $this->day($date);
		$companies = [];
		foreach ($this->companies->findWhere([], 'code') as $c) {
			$companies[(int)$c->getId()] = $c;
		}
		$rows = [];
		foreach ($this->people->findWhere([], 'display_name') as $p) {
			if (!$p->getActive() || !$p->getOnPayroll()) {
				continue;
			}
			$r = $this->benefits->forPerson($p, $date);
			$ins = $this->labor->insuranceFor((int)$p->getId(), $date);
			$rows[] = [
				'personId' => (int)$p->getId(),
				'name' => $p->getDisplayName(),
				'companyId' => (int)$p->getCompanyId(),
				'company' => $companies[(int)$p->getCompanyId()]?->getCode(),
				'hasPay' => $r['hasPay'],
				'payPerHour' => $r['payPerHour'],
				'compShop' => $p->getCompShop(),
				'compField' => $p->getCompField(),
				'plans' => array_map(fn ($l) => $l['label'], $ins['lines']),
				'fringePerHour' => $r['fringePerHour'],
				'taxPerHour' => $r['taxPerHour'],
				'compPerHour' => $r['compPerHour'],
				'costPerHour' => $r['costPerHour'],
				'jobCostPerHour' => $r['jobCostPerHour'],
				'burdenPct' => $r['burdenPct'],
				'notes' => count($r['notes']),
			];
		}
		return new DataResponse([
			'date' => $date,
			'people' => $rows,
			'companies' => array_values(array_map(fn ($c) => ['id' => (int)$c->getId(), 'code' => $c->getCode(), 'name' => $c->getName(), 'state' => $c->getShopState()], $companies)),
		]);
	}

	/** One worker: the breakdown, their benefit lines, plan entries and comp settings, and what their company offers. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-labor-person')]
	public function person(int $personId, string $date = ''): DataResponse {
		if ($d = $this->denied()) {
			return $d;
		}
		$p = $this->people->getById($personId);
		if ($p === null) {
			return new DataResponse(['message' => 'Unknown person.'], Http::STATUS_NOT_FOUND);
		}
		$date = $this->day($date);
		$setup = $this->labor->companySetup((int)$p->getCompanyId(), $date);
		return new DataResponse([
			'date' => $date,
			'person' => ['id' => (int)$p->getId(), 'name' => $p->getDisplayName(), 'companyId' => (int)$p->getCompanyId(), 'compShop' => $p->getCompShop(), 'compField' => $p->getCompField(), 'siteShare' => $p->getSiteShare(), 'expectedHours' => $p->getExpectedHours()],
			'calc' => $this->benefits->forPerson($p, $date, true),
			'lines' => $this->benefits->linesFor('person', $personId),
			'enrollments' => $this->labor->enrollmentsOf($personId),
			'classes' => array_values(array_unique(array_map(fn ($c) => ['code' => $c['code'], 'description' => $c['description']], array_filter($setup['classes'], fn ($c) => $c['current'])), SORT_REGULAR)),
			'plans' => array_map(fn ($pl) => ['id' => $pl['id'], 'kind' => $pl['kind'], 'name' => $pl['name'], 'active' => $pl['active']], $setup['plans']),
			'tiers' => LaborCostService::TIERS,
			'planKinds' => LaborCostService::PLAN_KINDS,
			'kinds' => BenefitService::PERSON_KINDS,
			'methods' => BenefitService::METHODS,
		]);
	}

	/** A company's comp classes, plans, tax figures, other costs and hours. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/office-labor-company')]
	public function company(int $companyId, string $date = ''): DataResponse {
		if ($d = $this->denied()) {
			return $d;
		}
		if ($this->companies->getById($companyId) === null) {
			return new DataResponse(['message' => 'Unknown company.'], Http::STATUS_NOT_FOUND);
		}
		$date = $this->day($date);
		return new DataResponse($this->labor->companySetup($companyId, $date) + [
			'date' => $date,
			'costLines' => $this->benefits->linesFor('company', $companyId),
			'spreadHours' => $this->benefits->spreadHours($companyId, $date),
			'methods' => BenefitService::METHODS,
			'taxLabels' => LaborCostService::TAX_LABELS,
		]);
	}

	/** @param array<string, mixed> $data */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-labor-save')]
	public function save(string $what, array $data): DataResponse {
		if ($d = $this->denied()) {
			return $d;
		}
		$r = $this->labor->save($what, $data, (string)$this->userId);
		return new DataResponse($r, $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-labor-remove')]
	public function remove(string $what, int $id): DataResponse {
		if ($d = $this->denied()) {
			return $d;
		}
		$errors = $this->labor->remove($what, $id, (string)$this->userId);
		return new DataResponse(['errors' => $errors], $errors === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}

	/** A worker's comp classes, share of hours on site and expected hours worked. */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/office-labor-person-settings')]
	public function personSettings(int $personId, ?string $compShop = null, ?string $compField = null, ?string $siteShare = null, ?string $expectedHours = null): DataResponse {
		if ($d = $this->denied()) {
			return $d;
		}
		$r = $this->setup->save('person', ['id' => $personId, 'compShop' => $compShop, 'compField' => $compField, 'siteShare' => $siteShare, 'expectedHours' => $expectedHours], (string)$this->userId);
		return new DataResponse(['errors' => $r['errors']], $r['errors'] === [] ? Http::STATUS_OK : Http::STATUS_UNPROCESSABLE_ENTITY);
	}
}
