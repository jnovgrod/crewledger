<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Db\CompanyMapper;
use OCA\CrewLedger\Service\ApprovalService;
use OCA\CrewLedger\Service\EntryRules;
use OCA\CrewLedger\Service\SetupService;
use OCA\CrewLedger\Service\SignoffService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\Response;
use OCP\Files\IRootFolder;
use OCP\IRequest;

/**
 * The sales rep sign-off sheet as a PDF (0.4.6): the one saved at close (or its signed scan), or,
 * before the period closes, a preview made now. Approvers and admins only.
 */
class SignoffFileController extends Controller {
	public function __construct(
		IRequest $request,
		private SetupService $setup,
		private CompanyMapper $companies,
		private ApprovalService $approvals,
		private SignoffService $signoff,
		private IRootFolder $root,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/signoff/{companyId}/{start}')]
	public function sheet(int $companyId, string $start, int $scan = 0): Response {
		if (!$this->setup->canPayroll($this->userId)) {
			return new DataDisplayResponse('Only payroll managers can view signoff sheets.', Http::STATUS_FORBIDDEN);
		}
		$c = $this->companies->getById($companyId);
		if ($c === null || !EntryRules::isPeriodStart($start, $c)) {
			return new DataDisplayResponse('Not found', Http::STATUS_NOT_FOUND);
		}
		$p = $this->approvals->periodRow($c, $start);
		$saved = $scan ? $p?->getSignoffScanPath() : $p?->getSignoffPath();
		if ($p !== null && $p->getStatus() === 'closed' && $saved) {
			try {
				$f = $this->root->get($saved);
				$r = new DataDisplayResponse($f->getContent(), Http::STATUS_OK, ['Content-Type' => $f->getMimeType()]);
				$r->addHeader('Content-Disposition', 'inline; filename="' . rawurlencode($f->getName()) . '"');
				return $r;
			} catch (\Throwable) {
				return new DataDisplayResponse('The file isn’t where it was saved any more.', Http::STATUS_NOT_FOUND);
			}
		}
		$end = (new \DateTimeImmutable($start))->modify('+' . (EntryRules::companyDays($c) - 1) . ' days')->format('Y-m-d');
		$rows = $this->signoff->rows($c, $start, $end);
		if ($rows === []) {
			return new DataDisplayResponse('No hours on the sales rep’s jobs in this period.', Http::STATUS_NOT_FOUND);
		}
		$r = new DataDisplayResponse($this->signoff->pdf($c, $start, $end, $rows), Http::STATUS_OK, ['Content-Type' => 'application/pdf']);
		$r->addHeader('Content-Disposition', 'inline; filename="sign-off preview ' . $start . '.pdf"');
		return $r;
	}
}
