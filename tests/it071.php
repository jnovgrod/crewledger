<?php
// 0.8.8: office permissions (myRoles in setup), roles display, job dashboard report.
// Made-up data only. Tests granular role visibility and the dashboard report endpoint.
declare(strict_types=1);
$nc = $argv[1]; chdir($nc); require $nc . '/lib/base.php';
use OCA\CrewLedger\Controller\{OfficeApiController, ReportApiController};
use OCA\CrewLedger\Db\{CompanyMapper, Job, JobMapper, Person, PersonMapper};
use OCA\CrewLedger\Service\{ApprovalService, EntryService, OfficeCorrectionService, ReportService, SetupService, PayRateService};
use OCP\Server;
$fails = 0; $checks = 0;
function ok(bool $c, string $w): void { global $fails, $checks; $checks++; echo ($c ? '  ok   ' : '  FAIL ') . $w . "\n"; if (!$c) $fails++; }
$S = fn (string $c) => Server::get($c); $jm = $S(JobMapper::class); $cm = $S(CompanyMapper::class); $pm = $S(PersonMapper::class);
$setup = $S(SetupService::class); $rates = $S(PayRateService::class);
$run = (string)random_int(100, 999);

// --- bootstrap: one company, four people with different role combos ---
$co = ['code' => 'R' . $run, 'name' => 'Roles ' . $run, 'shopPlace' => 'Rolestown', 'shopState' => 'MD', 'payPeriodDays' => 14, 'payPeriodAnchor' => '2026-11-02'];
$r = $setup->import(['companies' => [$co]], 'office'); ok($r['errors'] === [], 'company loaded ' . json_encode($r['errors']));
$cid = (int)$cm->findOneWhere(['code' => 'R' . $run])->getId();

$mkPerson = function (string $name, ?string $uid, array $roles) use ($pm, $cid): Person {
	$p = new Person(); $p->setDisplayName($name); $p->setCompanyId($cid); $p->setActive(true); $p->setOnPayroll(true);
	$p->setEntryMode('self'); $p->setPayType('hourly'); $p->setFirstName($name); $p->setLastName('Test');
	if ($uid !== null) { $p->setUid($uid); }
	$p->setIsTcApprover(!empty($roles['tcApprover']));
	$p->setIsPayrollMgr(!empty($roles['payrollMgr']));
	$p->setIsAdministrator(!empty($roles['administrator']));
	$p->setOfficeStaff(!empty($roles['officeStaff']));
	// If uid already exists, update instead of insert
	if ($uid !== null) {
		$existing = $pm->findOneWhere(['uid' => $uid]);
		if ($existing !== null) {
			$existing->setIsTcApprover($p->getIsTcApprover());
			$existing->setIsPayrollMgr($p->getIsPayrollMgr());
			$existing->setIsAdministrator($p->getIsAdministrator());
			$existing->setOfficeStaff($p->getOfficeStaff());
			$existing->setActive(true);
			return $pm->update($existing);
		}
	}
	return $pm->insert($p);
};

// approverOnly: only isTcApprover
$approverOnly = $mkPerson('Approver ' . $run, 'approver' . $run, ['tcApprover' => true]);
// payrollOnly: only isPayrollMgr
$payrollOnly = $mkPerson('Payroll ' . $run, 'payroll' . $run, ['payrollMgr' => true]);
// adminOnly: only isAdministrator
$adminOnly = $mkPerson('Admin ' . $run, 'admin' . $run, ['administrator' => true]);
// allThree: all three manager roles
$allThree = $mkPerson('AllRoles ' . $run, 'allroles' . $run, ['tcApprover' => true, 'payrollMgr' => true, 'administrator' => true]);
// staffPerson: officeStaff only (no manager roles)
$staffPerson = $mkPerson('Staff ' . $run, 'staff' . $run, ['officeStaff' => true]);
// noPerson: a worker with no roles and no NC account (save-target only)
$noPerson = $mkPerson('Worker ' . $run, null, []);

echo "== Feature 1: myRoles in setup() response ==\n";

// Build controller for a given uid
$mkCtl = function (string $class, string $uid) {
	$a = [];
	foreach ((new ReflectionClass($class))->getConstructor()->getParameters() as $p) {
		$a[] = $p->getName() === 'userId' ? $uid : Server::get($p->getType()->getName());
	}
	return new $class(...$a);
};

// approverOnly: should get myRoles with isTcApprover=true, others false
$S(\OCP\IUserSession::class)->setUser($S(\OCP\IUserManager::class)->get('approver' . $run) ?? $S(\OCP\IUserManager::class)->get('office'));
$ctl = $mkCtl(OfficeApiController::class, 'approver' . $run);
$resp = $ctl->setup()->getData();
if (isset($resp['myRoles'])) {
	ok($resp['myRoles']['isTcApprover'] === true, 'approverOnly: isTcApprover = true');
	ok($resp['myRoles']['isPayrollMgr'] === false, 'approverOnly: isPayrollMgr = false');
	ok($resp['myRoles']['isAdministrator'] === false, 'approverOnly: isAdministrator = false');
	ok($resp['role'] === 'office', 'approverOnly: role = office');
} else {
	// If the user does not exist in Nextcloud, setup() might return denied; check that
	ok(false, 'approverOnly: myRoles missing from response (might need NC user)');
}

// payrollOnly: should get isPayrollMgr=true, others false
$ctl = $mkCtl(OfficeApiController::class, 'payroll' . $run);
$resp = $ctl->setup()->getData();
if (isset($resp['myRoles'])) {
	ok($resp['myRoles']['isTcApprover'] === false, 'payrollOnly: isTcApprover = false');
	ok($resp['myRoles']['isPayrollMgr'] === true, 'payrollOnly: isPayrollMgr = true');
	ok($resp['myRoles']['isAdministrator'] === false, 'payrollOnly: isAdministrator = false');
} else {
	ok(false, 'payrollOnly: myRoles missing');
}

// adminOnly: should get isAdministrator=true, others false
$ctl = $mkCtl(OfficeApiController::class, 'admin' . $run);
$resp = $ctl->setup()->getData();
if (isset($resp['myRoles'])) {
	ok($resp['myRoles']['isTcApprover'] === false, 'adminOnly: isTcApprover = false');
	ok($resp['myRoles']['isPayrollMgr'] === false, 'adminOnly: isPayrollMgr = false');
	ok($resp['myRoles']['isAdministrator'] === true, 'adminOnly: isAdministrator = true');
} else {
	ok(false, 'adminOnly: myRoles missing');
}

// allThree: all three true
$ctl = $mkCtl(OfficeApiController::class, 'allroles' . $run);
$resp = $ctl->setup()->getData();
if (isset($resp['myRoles'])) {
	ok($resp['myRoles']['isTcApprover'] === true && $resp['myRoles']['isPayrollMgr'] === true && $resp['myRoles']['isAdministrator'] === true,
		'allThree: all three roles true');
} else {
	ok(false, 'allThree: myRoles missing');
}

// staffPerson: should get role=staff, NO myRoles
$ctl = $mkCtl(OfficeApiController::class, 'staff' . $run);
$resp = $ctl->setup()->getData();
ok($resp['role'] === 'staff', 'staff: role = staff');
ok(!isset($resp['myRoles']), 'staff: no myRoles in response');
ok($resp['seesRates'] === false, 'staff: seesRates forced false');

// worker with no roles: should be denied (403)
$ctl = $mkCtl(OfficeApiController::class, 'worker' . $run);
$resp2 = $ctl->setup();
ok($resp2->getStatus() === 403 || (isset($resp2->getData()['message']) && str_contains($resp2->getData()['message'], 'office')), 'worker: setup denied');

echo "== Feature 1: server-side save guards ==\n";

// staffPerson can save a job (kind=job needs canOffice)
$jobData = ['company' => 'R' . $run, 'number' => '0001', 'kind' => 'job', 'status' => 'open', 'customer' => 'Guard Test', 'description' => 'Staff save test'];
$r = $setup->import(['jobs' => [$jobData]], 'office'); ok($r['errors'] === [], 'test job loaded');
$testJob = $jm->findOneWhere(['company_id' => $cid, 'number' => '0001']);

// staffPerson trying to save a person (kind=person needs canAdmin) should be denied
$ctl = $mkCtl(OfficeApiController::class, 'staff' . $run);
$resp = $ctl->save('person', ['id' => (int)$noPerson->getId(), 'displayName' => 'Changed']);
ok($resp->getStatus() === 403, 'staff: save person denied');

// staffPerson trying to save a job should succeed
$resp = $ctl->save('job', ['id' => (int)$testJob->getId(), 'description' => 'Updated by staff']);
ok($resp->getStatus() === 200, 'staff: save job allowed');

// adminOnly can save a person
$ctl = $mkCtl(OfficeApiController::class, 'admin' . $run);
$resp = $ctl->save('person', ['id' => (int)$noPerson->getId(), 'displayName' => 'Worker Renamed ' . $run]);
ok($resp->getStatus() === 200, 'admin: save person allowed');

// approverOnly (without isAdministrator) cannot save a person
$ctl = $mkCtl(OfficeApiController::class, 'approver' . $run);
$resp = $ctl->save('person', ['id' => (int)$noPerson->getId(), 'displayName' => 'Should Fail']);
ok($resp->getStatus() === 403, 'approver (not admin): save person denied');

echo "== Feature 2: role booleans on person records ==\n";

// The people array in setup() should have the role booleans that the JS column displays
$ctl = $mkCtl(OfficeApiController::class, 'allroles' . $run);
$resp = $ctl->setup()->getData();
$find = fn (int $id) => array_values(array_filter($resp['people'], fn ($p) => (int)$p['id'] === $id));
$ap = $find((int)$approverOnly->getId());
ok(count($ap) === 1 && $ap[0]['isTcApprover'] === true && $ap[0]['isPayrollMgr'] === false && $ap[0]['isAdministrator'] === false, 'people list: approverOnly roles correct');
$st = $find((int)$staffPerson->getId());
ok(count($st) === 1 && $st[0]['officeStaff'] === true && $st[0]['isTcApprover'] === false, 'people list: staff person roles correct');

// staffView strips people to name-only fields: role booleans should NOT be present
$ctl = $mkCtl(OfficeApiController::class, 'staff' . $run);
$resp = $ctl->setup()->getData();
$sp = array_values(array_filter($resp['people'], fn ($p) => (int)$p['id'] === (int)$approverOnly->getId()));
ok(count($sp) === 1 && !isset($sp[0]['isTcApprover']), 'staffView: people have no role booleans (name-only)');

echo "== Feature 4: dashboard report ==\n";

// Add a job with sold value and budget hours for the report
$jobData2 = ['company' => 'R' . $run, 'number' => '0002', 'kind' => 'job', 'status' => 'open', 'customer' => 'Dashboard Test',
	'description' => 'Dashboard visual', 'soldValue' => 50000.0, 'budgetHours' => 200.0];
$r = $setup->import(['jobs' => [$jobData2]], 'office'); ok($r['errors'] === [], 'dashboard test job loaded');

// dashboard is in STAFF constant
ok(in_array('dashboard', ReportApiController::STAFF, true), 'dashboard is in STAFF constant');

// dashboard is in REPORTS constant
$refl = new ReflectionClass(ReportApiController::class);
$reports = $refl->getConstant('REPORTS');
ok(isset($reports['dashboard']), 'dashboard is in REPORTS constant');
ok($reports['dashboard'][0] === false, 'dashboard does not require pay rates');
ok($reports['dashboard'][1] === null, 'dashboard folder is null (no export)');

// Run the dashboard report as a manager (seer)
$rctl = $mkCtl(ReportApiController::class, 'allroles' . $run);
$resp = $rctl->report('dashboard', (string)$cid, '2026-01-01', '2026-12-31', 'open');
$data = $resp->getData();
ok($resp->getStatus() === 200, 'dashboard report returns 200');
ok($data['report'] === 'dashboard', 'response includes report=dashboard');
ok(isset($data['rows']), 'dashboard data has rows');
// Find our test job in the rows
$found = array_filter($data['rows'], fn ($r) => $r['number'] === '0002');
ok(count($found) >= 1, 'dashboard rows include the test job 0002');
$row = array_values($found)[0];
ok(($row['sold'] ?? null) === 50000.0, 'dashboard row has sold=50000');
ok(($row['budgetHours'] ?? null) === 200.0, 'dashboard row has budgetHours=200');

// Run as staff (non-seer): should work (dashboard is in STAFF), but no labor cost
$rctl = $mkCtl(ReportApiController::class, 'staff' . $run);
$resp = $rctl->report('dashboard', (string)$cid, '2026-01-01', '2026-12-31', 'open');
$data = $resp->getData();
ok($resp->getStatus() === 200, 'staff: dashboard report returns 200');
ok($data['withLabor'] === false, 'staff: dashboard withLabor = false');

// Staff cannot run a non-STAFF report (e.g. labor)
$resp = $rctl->report('labor', (string)$cid, '2026-01-01', '2026-12-31');
ok($resp->getStatus() === 403, 'staff: labor report denied');

// Dashboard export should return 422
$resp = $rctl->export('dashboard', (string)$cid, '2026-01-01', '2026-12-31', 'open');
ok($resp->getStatus() === 422, 'dashboard export returns 422');
ok(str_contains($resp->getData()['message'] ?? '', 'visual'), 'dashboard export message mentions visual');

// Dashboard with which=open should not need dates (noDates in JS, but server still accepts them)
$resp2 = $mkCtl(ReportApiController::class, 'allroles' . $run)->report('dashboard', (string)$cid, '', '', 'open');
ok($resp2->getStatus() === 200, 'dashboard with empty dates still works');

echo "== Feature 1: canManage / canOffice / role method checks ==\n";

// canManage should be true for anyone with any of the three roles
ok($setup->canManage('approver' . $run) === true, 'canManage: approver = true');
ok($setup->canManage('payroll' . $run) === true, 'canManage: payroll = true');
ok($setup->canManage('admin' . $run) === true, 'canManage: admin = true');
ok($setup->canManage('staff' . $run) === false, 'canManage: staff = false');
ok($setup->canManage('worker' . $run) === false, 'canManage: worker = false');

// canOffice should be true for managers AND office staff
ok($setup->canOffice('approver' . $run) === true, 'canOffice: approver = true');
ok($setup->canOffice('staff' . $run) === true, 'canOffice: staff = true');
ok($setup->canOffice('worker' . $run) === false, 'canOffice: worker = false');

// Granular checks
ok($setup->canApproveTime('approver' . $run) === true, 'canApproveTime: approver = true');
ok($setup->canApproveTime('payroll' . $run) === false, 'canApproveTime: payroll = false');
ok($setup->canPayroll('payroll' . $run) === true, 'canPayroll: payroll = true');
ok($setup->canPayroll('approver' . $run) === false, 'canPayroll: approver = false');
ok($setup->canAdmin('admin' . $run) === true, 'canAdmin: admin = true');
ok($setup->canAdmin('approver' . $run) === false, 'canAdmin: approver = false');

echo $fails ? "{$fails} of {$checks} FAILED\n" : "All {$checks} checks passed\n"; exit($fails ? 1 : 0);
