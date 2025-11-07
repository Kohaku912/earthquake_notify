<?php
namespace OCA\EarthquakeNotify\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\ForbiddenException;
use OCP\IRequest;
use OCP\IConfig;
use OCP\IUserSession;
use OCP\IGroupManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class AdminController extends Controller {
    private $config;
    private $userSession;
    private $groupManager;
    private $userManager;
    private $logger;
    private const APPID = 'earthquake_notify';

    public function __construct($appName, IRequest $request, IConfig $config, IUserSession $userSession, IGroupManager $groupManager, IUserManager $userManager, LoggerInterface $logger) {
        parent::__construct($appName, $request);
        $this->config = $config;
        $this->userSession = $userSession;
        $this->groupManager = $groupManager;
        $this->userManager = $userManager;
        $this->logger = $logger;
    }

    private function requireAdmin() {
        $user = $this->userSession->getUser();
        if (!$user || !$this->groupManager->isAdmin($user->getUID())) {
            throw new ForbiddenException();
        }
    }

    /**
     * Save settings (regions/statuses/bot and excludes)
     *
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function saveSettings() {
        $this->requireAdmin();

        $body = file_get_contents('php://input');
        $data = json_decode($body, true);
        if (!is_array($data)) {
            return new JSONResponse(['error' => 'invalid body'], 400);
        }

        $regions = $data['regions'] ?? [];
        $statuses = $data['statuses'] ?? [];
        $botUser = isset($data['bot_user']) ? $data['bot_user'] : null;
        $botAppPass = array_key_exists('bot_app_password', $data) ? $data['bot_app_password'] : null;
        $excludeUsers = $data['exclude_users'] ?? [];
        $excludeGroups = $data['exclude_groups'] ?? [];
        $listMode = isset($data['list_mode']) ? $data['list_mode'] : 'blacklist';

        // validation: ensure arrays of strings
        if (!is_array($regions) || !is_array($statuses)) {
            return new JSONResponse(['error' => 'invalid types'], 400);
        }

        $regionsClean = [];
        foreach ($regions as $r) {
            if (!is_string($r)) continue;
            $v = trim($r);
            if ($v === '') continue;
            $regionsClean[] = $v;
        }

        $statusesClean = [];
        foreach ($statuses as $s) {
            if (!is_string($s)) continue;
            $v = trim($s);
            if ($v === '') continue;
            $statusesClean[] = $v;
        }

        // exclude lists normalization
        $normalizeList = function($list) {
            $out = [];
            if (is_array($list)) {
                foreach ($list as $v) {
                    if (is_string($v) && $v !== '') $out[] = $v;
                }
            } elseif (is_string($list)) {
                foreach (array_map('trim', explode(',', $list)) as $v) {
                    if ($v !== '') $out[] = $v;
                }
            }
            return array_values(array_unique($out));
        };

        $excludeUsersClean = $normalizeList($excludeUsers);
        $excludeGroupsClean = $normalizeList($excludeGroups);

        // bot user validation (optional)
        if ($botUser !== null && !is_string($botUser)) {
            return new JSONResponse(['error' => 'invalid bot_user'], 400);
        }
        if ($botAppPass !== null && !is_string($botAppPass)) {
            return new JSONResponse(['error' => 'invalid bot_app_password'], 400);
        }

        try {
            $this->config->setAppValue(self::APPID, 'regions', json_encode(array_values($regionsClean)));
            $this->config->setAppValue(self::APPID, 'statuses', json_encode(array_values($statusesClean)));

            if ($botUser !== null) {
                $this->config->setAppValue(self::APPID, 'bot_user', (string)$botUser);
            }
            if ($botAppPass !== null && $botAppPass !== '') {
                $this->config->setAppValue(self::APPID, 'bot_app_password', (string)$botAppPass);
            }

            // persist exclude lists
            $this->config->setAppValue(self::APPID, 'exclude_users', json_encode($excludeUsersClean));
            $this->config->setAppValue(self::APPID, 'exclude_groups', json_encode($excludeGroupsClean));
            $this->config->setAppValue(self::APPID, 'list_mode', $listMode);

            $this->logger->info('earthquake_notify admin: settings saved');
        } catch (\Throwable $e) {
            $this->logger->error('earthquake_notify admin: failed to save settings: ' . $e->getMessage());
            return new JSONResponse(['error' => 'save failed'], 500);
        }

        return new JSONResponse(['ok' => true]);
    }

    /**
     * Get saved admin settings (regions, statuses, excludes)
     *
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function getSettings() {
        $this->requireAdmin();

        $regionsJson = (string)$this->config->getAppValue(self::APPID, 'regions', '[]');
        $statusesJson = (string)$this->config->getAppValue(self::APPID, 'statuses', '[]');
        $botUser = (string)$this->config->getAppValue(self::APPID, 'bot_user', '');
        // do NOT return password; only indicate set flag if desired
        $botPass = (string)$this->config->getAppValue(self::APPID, 'bot_app_password', '');
        $excludeUsersJson = (string)$this->config->getAppValue(self::APPID, 'exclude_users', '[]');
        $excludeGroupsJson = (string)$this->config->getAppValue(self::APPID, 'exclude_groups', '[]');
        $listMode = $this->config->getAppValue(self::APPID, 'list_mode', 'blacklist');

        $regions = json_decode($regionsJson, true);
        if (!is_array($regions)) $regions = [];

        $statuses = json_decode($statusesJson, true);
        if (!is_array($statuses)) $statuses = [];

        $excludeUsers = json_decode($excludeUsersJson, true);
        if (!is_array($excludeUsers)) $excludeUsers = [];

        $excludeGroups = json_decode($excludeGroupsJson, true);
        if (!is_array($excludeGroups)) $excludeGroups = [];

        return new JSONResponse([
            'regions' => array_values($regions),
            'statuses' => array_values($statuses),
            'bot_user' => $botUser,
            'bot_app_password' => $botPass,
            'exclude_users' => array_values($excludeUsers),
            'exclude_groups' => array_values($excludeGroups),
            'list_mode' => $listMode
        ]);
    }

    /**
     * Simple user search for admin UI (GET)
     * returns JSON: { users: [ { uid, displayName }, ... ] }
     *
     * @NoCSRFRequired
     */
    public function userSearch() {
        $this->requireAdmin();
        $q = (string)$this->request->getParam('q', '');
        $q = trim($q);
        if ($q === '') {
            return new JSONResponse(['users' => []]);
        }
        $limit = 50;
        try {
            // IUserManager::search(query, limit, offset)
            $users = $this->userManager->search($q, $limit, 0);
            $out = [];
            foreach ($users as $u) {
                $uid = $u->getUID();
                $displayName = method_exists($u, 'getDisplayName') ? $u->getDisplayName() : $uid;
                $out[] = ['uid' => $uid, 'displayName' => $displayName];
            }
            return new JSONResponse(['users' => $out]);
        } catch (\Throwable $e) {
            $this->logger->warning('userSearch failed: ' . $e->getMessage());
            return new JSONResponse(['users' => []], 500);
        }
    }

    /**
     * Bulk get user info by comma-separated uids: ?uids=uid1,uid2
     * returns JSON: { users: [ { uid, displayName }, ... ] }
     *
     * @NoCSRFRequired
     */
    public function userBulk() {
        $this->requireAdmin();
        $uidsParam = (string)$this->request->getParam('uids', '');
        if ($uidsParam === '') {
            return new JSONResponse(['users' => []]);
        }
        $uids = array_filter(array_map('trim', explode(',', $uidsParam)));
        $out = [];
        foreach ($uids as $uid) {
            try {
                $u = $this->userManager->get($uid);
                if ($u !== null) {
                    $out[] = ['uid' => $uid, 'displayName' => method_exists($u, 'getDisplayName') ? $u->getDisplayName() : $uid];
                } else {
                    $out[] = ['uid' => $uid, 'displayName' => $uid];
                }
            } catch (\Throwable $e) {
                $out[] = ['uid' => $uid, 'displayName' => $uid];
            }
        }
        return new JSONResponse(['users' => $out]);
    }

    /**
     * Group search for admin UI (GET)
     * returns JSON: { groups: [ 'group1', 'group2' ] }
     *
     * @NoCSRFRequired
     */
    public function groupSearch() {
        $this->requireAdmin();
        $q = (string)$this->request->getParam('q', '');
        $q = trim($q);
        if ($q === '') {
            return new JSONResponse(['groups' => []]);
        }
        $limit = 50;
        try {
            // IGroupManager::search(query, limit, offset) - adjust if method name differs in your version
            if (method_exists($this->groupManager, 'search')) {
                $groups = $this->groupManager->search($q, $limit, 0);
                $out = [];
                foreach ($groups as $g) {
                    // $g may be a Group object or string depending on API
                    if (is_string($g)) $out[] = $g;
                    elseif (is_object($g) && property_exists($g, 'getGID')) {
                        $out[] = $g->getGID();
                    } elseif (is_object($g) && method_exists($g, 'getGID')) {
                        $out[] = $g->getGID();
                    }
                }
                return new JSONResponse(['groups' => array_values(array_unique($out))]);
            } else {
                // Fallback: get all groups then filter (may be expensive)
                $all = $this->groupManager->getAllGroups(); // if available
                $out = [];
                foreach ($all as $g) {
                    $gid = is_string($g) ? $g : (method_exists($g, 'getGID') ? $g->getGID() : '');
                    if ($gid !== '' && mb_stripos($gid, $q) !== false) $out[] = $gid;
                }
                return new JSONResponse(['groups' => array_values(array_unique($out))]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('groupSearch failed: ' . $e->getMessage());
            return new JSONResponse(['groups' => []], 500);
        }
    }
}
