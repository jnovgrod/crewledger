<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Controller;

use OCA\CrewLedger\AppInfo\Application;
use OCA\CrewLedger\Service\SetupService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\Util;

class PageController extends Controller {
	public function __construct(
		IRequest $request,
		private SetupService $setup,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(): TemplateResponse {
		Util::addScript(Application::APP_ID, 'crewledger-common');
		Util::addScript(Application::APP_ID, 'crewledger-spell');
		Util::addScript(Application::APP_ID, 'crewledger-main');
		Util::addStyle(Application::APP_ID, 'main');
		return new TemplateResponse(Application::APP_ID, 'main');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/office')]
	public function office(): TemplateResponse {
		if (!$this->setup->canOpenOffice($this->userId)) {
			return new TemplateResponse(Application::APP_ID, 'denied');
		}
		Util::addScript(Application::APP_ID, 'crewledger-common');
		Util::addScript(Application::APP_ID, 'crewledger-spell');
		Util::addScript(Application::APP_ID, 'crewledger-office');
		Util::addStyle(Application::APP_ID, 'office');
		return new TemplateResponse(Application::APP_ID, 'office');
	}
}
