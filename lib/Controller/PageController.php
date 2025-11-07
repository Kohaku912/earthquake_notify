<?php
namespace OCA\EarthquakeNotify\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Http\ForbiddenException;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\IGroupManager;

class PageController extends Controller {
    private $userSession;
    private $groupManager;

    public function __construct($appName, IRequest $request, IUserSession $userSession, IGroupManager $groupManager) {
        parent::__construct($appName, $request);
        $this->userSession = $userSession;
        $this->groupManager = $groupManager;
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function adminDashboard() {
        $user = $this->userSession->getUser();
        if (!$user || !$this->groupManager->isAdmin($user->getUID())) {
            return new TemplateResponse('earthquake_notify', 'user_dashboard');
        }
        return new TemplateResponse('earthquake_notify', 'admin_dashboard');
    }

}
