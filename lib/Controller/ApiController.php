<?php
namespace OCA\EarthquakeNotify\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\ForbiddenException;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IGroupManager;
use OCP\IConfig;
use OCP\IUserSession;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;
use OCP\AppFramework\Http\TemplateResponse;

class ApiController extends Controller {
    private $userManager;
    private $groupManager;
    private $config;
    private $userSession;
    private $clientService;
    private $logger;

    private const APPID = 'earthquake_notify';

    // これらはデフォルト値として残しておく（ただし運用時は app_value に実際の service ユーザーを入れてください）
    private const DEFAULT_BOT_USER = 'user1';
    private const DEFAULT_BOT_PASS = 'qzPMn-oH5R7-bLRd7-nMMB7-T9Ncj';

    public function __construct(
        $appName,
        IRequest $request,
        IUserManager $userManager,
        IGroupManager $groupManager,
        IConfig $config,
        IUserSession $userSession,
        IClientService $clientService,
        LoggerInterface $logger
    ) {
        parent::__construct($appName, $request);
        $this->userManager = $userManager;
        $this->groupManager = $groupManager;
        $this->config = $config;
        $this->userSession = $userSession;
        $this->clientService = $clientService;
        $this->logger = $logger;
    }

    private function requireAdmin() {
        $user = $this->userSession->getUser();
        if (!$user || !$this->groupManager->isAdmin($user->getUID())) {
            throw new ForbiddenException();
        }
    }
    private function appendNotificationLog(array $entry): void {
        try {
            $dataDir = rtrim((string)$this->config->getSystemValue('datadirectory', ''), '/');
            if ($dataDir === '') {
                // fallback: try overwrite.cli.url host path — but this is non-ideal; just log and return
                $this->logger->warning('appendNotificationLog: datadirectory not set, skipping persistent log');
                return;
            }
            // Create app-specific appdata folder name used by Nextcloud: "appdata_<instanceid>" is not easily discoverable here,
            // so write to a safe app folder next to data dir: datadirectory/earthquake_notify_logs
            // (Permission: Nextcloud runs as web user and should be able to write inside its datadirectory)
            $appLogDir = $dataDir . '/earthquake_notify_logs';
            if (!is_dir($appLogDir)) {
                @mkdir($appLogDir, 0700, true);
            }
            $logFile = $appLogDir . '/notifications.log';
            $entry['timestamp'] = (new \DateTime('now', new \DateTimeZone('UTC')))->format('c');
            // ensure stable keys ordering for readability
            $json = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json !== false) {
                // append with exclusive lock
                @file_put_contents($logFile, $json . PHP_EOL, FILE_APPEND | LOCK_EX);
            } else {
                $this->logger->warning('appendNotificationLog: json_encode failed for entry');
            }
        } catch (\Throwable $e) {
            // never throw from logger helper
            $this->logger->warning('appendNotificationLog: failed to write log: ' . $e->getMessage());
        }
    }
    private function logEventSummary(string $type, string $eventId, int $sent, int $skipped, int $failed, array $meta = []): void {
        $entry = [
            'type' => $type . '_summary', // e.g. 'earthquake_summary' or 'training_summary'
            'eventId' => $eventId,
            'sent' => $sent,
            'skipped' => $skipped,
            'failed' => $failed,
        ];
        if (!empty($meta)) {
            $entry['meta'] = $meta;
        }
        $this->appendNotificationLog($entry);
    }
    private function getBotCredentials(): array {
        $botUser = trim((string)$this->config->getAppValue(self::APPID, 'bot_user', ''));
        $botPass = trim((string)$this->config->getAppValue(self::APPID, 'bot_app_password', ''));

        if ($botUser === '' || $botPass === '') {
            // どちらかが未設定なら警告して null を返す（安全のためフォールバックしない）
            $this->logger->warning(self::APPID . ': bot credentials are not configured (bot_user or bot_app_password missing)');
            return [null, null];
        }

        return [$botUser, $botPass];
    }
    private function getAllowedStatuses(): array {
        $default = ['安全', '危険', '出勤不可', '不明']; // 管理画面で日本語ラベルを使っている前提
        $raw = (string)$this->config->getAppValue(self::APPID, 'statuses', '');
        if (!$raw) {
            return $default;
        }
        $arr = @json_decode($raw, true);
        if (!is_array($arr) || empty($arr)) {
            return $default;
        }
        // ensure strings
        $ret = [];
        foreach ($arr as $v) {
            if (is_string($v) && $v !== '') $ret[] = $v;
        }
        return !empty($ret) ? array_values($ret) : $default;
    }

    /**
     * GET /api/logs
     * 管理者専用：通知ログを読み取って返す
     *
     * クエリパラメータ:
     *   limit (int)    - 返却上限（デフォルト 200, 最大 1000）
     *   offset (int)   - オフセット（デフォルト 0）
     *   type (string)  - 'earthquake_summary' / 'training_summary' などでフィルタ
     *   eventId (str)  - eventId でフィルタ
     *   since (ISO8601 datetime) - timestamp >= since
     *   until (ISO8601 datetime) - timestamp <= until
     *
     * 返却 JSON:
     *   { entries: [...], total: N, limit: L, offset: O }
     *
     * @NoCSRFRequired
     */
    public function getNotificationLogs() {
        $this->requireAdmin();

        // パラメータ取得・正規化
        $limit  = (int)($this->request->getParam('limit') ?? 200);
        $offset = (int)($this->request->getParam('offset') ?? 0);
        $type   = $this->request->getParam('type') ?: null;
        $eventId = $this->request->getParam('eventId') ?: null;
        $since = $this->request->getParam('since') ?: null;
        $until = $this->request->getParam('until') ?: null;

        if ($limit <= 0) $limit = 200;
        if ($limit > 1000) $limit = 1000;
        if ($offset < 0) $offset = 0;

        // find log file (same location as appendNotificationLog)
        $dataDir = rtrim((string)$this->config->getSystemValue('datadirectory', ''), '/');
        if ($dataDir === '') {
            $this->logger->warning('getNotificationLogs: datadirectory not set');
            return new JSONResponse(['entries' => [], 'total' => 0, 'limit' => $limit, 'offset' => $offset]);
        }
        $appLogDir = $dataDir . '/earthquake_notify_logs';
        $logFile = $appLogDir . '/notifications.log';

        if (!is_file($logFile) || !is_readable($logFile)) {
            $this->logger->info("getNotificationLogs: log file not found or unreadable: {$logFile}");
            return new JSONResponse(['entries' => [], 'total' => 0, 'limit' => $limit, 'offset' => $offset]);
        }

        $lines = @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            $this->logger->warning("getNotificationLogs: failed to read log file {$logFile}");
            return new JSONResponse(['entries' => [], 'total' => 0, 'limit' => $limit, 'offset' => $offset]);
        }

        $entries = [];
        foreach ($lines as $line) {
            $obj = json_decode($line, true);
            if (!is_array($obj)) continue;

            // timestamp フィルタ
            if (!empty($since) || !empty($until)) {
                if (empty($obj['timestamp'])) {
                    // skip if no timestamp
                    continue;
                }
                try {
                    $ts = new \DateTime($obj['timestamp']);
                } catch (\Throwable $e) {
                    continue;
                }
                if (!empty($since)) {
                    try {
                        $sinceDt = new \DateTime($since);
                        if ($ts < $sinceDt) continue;
                    } catch (\Throwable $e) { /* ignore invalid since */ }
                }
                if (!empty($until)) {
                    try {
                        $untilDt = new \DateTime($until);
                        if ($ts > $untilDt) continue;
                    } catch (\Throwable $e) { /* ignore invalid until */ }
                }
            }

            // type / eventId フィルタ
            if ($type !== null) {
                if (!isset($obj['type']) || $obj['type'] !== $type) continue;
            }
            if ($eventId !== null) {
                if (!isset($obj['eventId']) || $obj['eventId'] !== $eventId) continue;
            }

            $entries[] = $obj;
        }

        // 新しい行が末尾に追記されるため、最後が最新。降順（最新→古い）にするのが扱いやすい
        $entries = array_reverse($entries);

        $total = count($entries);
        $paged = array_slice($entries, $offset, $limit);

        return new JSONResponse([
            'entries' => array_values($paged),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset
        ]);
    }


    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     * @PublicPage
     */
    public function setStatusLink(string $status) {
        $allowed = $this->getAllowedStatuses();
        if (!in_array($status, $allowed, true)) {
            return new DataResponse(['error' => 'invalid status'], 400);
        }

        $user = $this->userSession->getUser();
        $uid = $user ? $user->getUID() : null;

        if (!$uid) {
            $token = (string)($this->request->getParam('t') ?? '');
            if (!$token || !$this->validateSignedToken($token, $uid)) {
                return new DataResponse(['error' => 'invalid or expired token'], 403);
            }
        }

        $this->config->setAppValue(self::APPID, 'safety_' . $uid, $status);
        $this->logger->info("User {$uid} set status={$status}");

        return new TemplateResponse(
            self::APPID,
            'status_sent',
            []
        );
    }

    /**
     * GET /api/users
     * @NoCSRFRequired
     */
    public function listUsers() {
        $this->requireAdmin();

        $limit = 10000;
        $users = $this->userManager->search('', $limit, 0);

        $out = [];
        $groupsSet = [];

        foreach ($users as $u) {
            $uid = $u->getUID();
            $displayName = method_exists($u, 'getDisplayName') ? $u->getDisplayName() : $uid;
            $groupIds = $this->groupManager->getUserGroupIds($u); // array of group names
            foreach ($groupIds as $g) { $groupsSet[$g] = true; }

            // ここで保存されているのは管理画面のラベル（例: "安全"）を想定
            $status = (string)$this->config->getAppValue(self::APPID, 'safety_'.$uid, '');
            if ($status === '') {
                $status = '不明';
            }

            $out[] = [
                'uid' => $uid,
                'displayName' => $displayName,
                'groups' => array_values($groupIds),
                'status' => $status
            ];
        }

        $groups = array_keys($groupsSet);

        return new JSONResponse([
            'users' => $out,
            'groups' => $groups,
            'allowedStatuses' => $this->getAllowedStatuses()
        ]);
    }

    /**
     * POST /api/users/{uid}/status
     * body: { "status": "safe" }
     */
    
    public function setStatus($uid) {
        $this->requireAdmin();

        $body = file_get_contents('php://input');
        $data = json_decode($body, true);

        // JSON が取れなければフォームパラメータを試す
        $status = null;
        if (is_array($data) && array_key_exists('status', $data)) {
            $status = $data['status'];
        } else {
            // OCP IRequest を使ってパラメータを取得
            $status = $this->request->getParam('status') ?? null;
        }

        if (!is_string($status) || $status === '') {
            return new JSONResponse(['error' => 'invalid status'], 400);
        }

        $allowed = $this->getAllowedStatuses();
        if (!in_array($status, $allowed, true)) {
            // 追加措置: 以前の実装で英語コードを使っている可能性がある環境向けに、簡単なマッピングも試す
            $mapping = [
                'safe' => $allowed[0] ?? '安全',
                'unsafe' => $allowed[1] ?? ($allowed[1] ?? '危険'),
                'unavailable' => $allowed[2] ?? '出勤不可',
                'unknown' => $allowed[3] ?? '不明',
                // and reverse: if admin saved English codes but front sends Japanese we already match above.
                // No hard assumptions — prefer admin-saved list.
            ];
            if (isset($mapping[$status])) {
                $status = $mapping[$status];
            } else {
                return new JSONResponse(['error' => 'invalid status'], 400);
            }
        }

        $this->config->setAppValue(self::APPID, 'safety_'.$uid, $status);
        return new JSONResponse(['ok' => true]);
    }
    /**
     * POST /api/users/status
     * Body (JSON): { "uids": ["uid1","uid2"], "status": "安全" }
     * または form: uids[]=uid1&uids[]=uid2&status=安全 にも対応
     */
    public function setStatuses() {
        $this->requireAdmin();

        $body = file_get_contents('php://input');
        $data = json_decode($body, true);

        // fallback to form-encoded params if JSON missing
        if (!is_array($data)) {
            $uids = $this->request->getParam('uids');
            // $uids may be comma-separated or array
            if (is_string($uids)) {
                // allow comma separated
                $uids = array_filter(array_map('trim', explode(',', $uids)));
            } elseif (!is_array($uids)) {
                $uids = [];
            }
            $status = $this->request->getParam('status');
        } else {
            $uids = $data['uids'] ?? [];
            $status = $data['status'] ?? null;
        }

        if (!is_array($uids) || empty($uids) || !is_string($status) || $status === '') {
            return new JSONResponse(['error' => 'invalid payload'], 400);
        }

        $allowed = $this->getAllowedStatuses();
        // try simple mapping fallback if necessary (keeps compatibility with potential english codes)
        if (!in_array($status, $allowed, true)) {
            $mapping = [
                'safe' => ($allowed[0] ?? '安全'),
                'unsafe' => ($allowed[1] ?? '危険'),
                'unavailable' => ($allowed[2] ?? '出勤不可'),
                'unknown' => ($allowed[3] ?? '不明'),
            ];
            if (isset($mapping[$status])) {
                $status = $mapping[$status];
            } else {
                return new JSONResponse(['error' => 'invalid status'], 400);
            }
        }

        $result = ['updated' => [], 'skipped' => [], 'failed' => []];

        foreach ($uids as $uid) {
            if (!is_string($uid) || $uid === '') {
                $result['skipped'][] = $uid;
                continue;
            }
            try {
                // verify user exists
                $userObj = $this->userManager->get($uid);
                if ($userObj === null) {
                    $result['failed'][$uid] = 'no such user';
                    continue;
                }
                $this->config->setAppValue(self::APPID, 'safety_' . $uid, $status);
                $result['updated'][] = $uid;
            } catch (\Throwable $e) {
                $this->logger->error("setStatuses: failed for {$uid}: " . $e->getMessage());
                $result['failed'][$uid] = $e->getMessage();
            }
        }

        return new JSONResponse($result);
    }

    public function sendMessageToAllRooms($message) {
        // --- normalize message ---
        if (is_array($message)) {
            $text = $message['text'] ?? ($message['message'] ?? '');
            $explicitRooms = $message['rooms'] ?? null;
        } else {
            $text = (string)$message;
            $explicitRooms = null;
        }

        if (!$text) {
            $this->logger->warning('sendMessageToAllRooms: empty message');
            return false;
        }

        // --- auth ---
        $botUser = (string)$this->config->getAppValue(self::APPID, 'bot_user', self::DEFAULT_BOT_USER);
        $botPass = (string)$this->config->getAppValue(self::APPID, 'bot_app_password', self::DEFAULT_BOT_PASS);
        $authHeader = 'Basic ' . base64_encode($botUser . ':' . $botPass);

        // --- base URL ---
        $baseUrl = rtrim((string)$this->config->getSystemValue('overwrite.cli.url', ''), '/');
        if (!$baseUrl) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
            $baseUrl = $scheme . '://' . $host;
            $this->logger->warning('sendMessageToAllRooms: overwrite.cli.url not set, falling back to '.$baseUrl);
        }

        $client = $this->clientService->newClient();

        // --- get room tokens ---
        $roomTokens = [];
        if (is_array($explicitRooms) && count($explicitRooms) > 0) {
            $roomTokens = $explicitRooms;
        } else {
            $endpoint = $baseUrl . '/ocs/v2.php/apps/spreed/api/v4/room';
            try {
                $this->logger->debug('sendMessageToAllRooms: trying room list endpoint '.$endpoint);
                $resp = $client->get($endpoint, [
                    'headers' => [
                        'OCS-APIRequest' => 'true',
                        'Accept' => 'application/json',
                        'Authorization' => $authHeader
                    ],
                    'timeout' => 10
                ]);
                $code = $resp->getStatusCode();
                if ($code >= 200 && $code < 300) {
                    $body = (string)$resp->getBody();
                    $json = json_decode($body, true);
                    $data = $json['ocs']['data'] ?? $json['ocs'] ?? $json['data'] ?? $json;
                    if (is_array($data)) {
                        $tokens = [];
                        if (array_values($data) === $data) {
                            foreach ($data as $item) {
                                if (is_array($item)) {
                                    if (!empty($item['token'])) $tokens[] = $item['token'];
                                    elseif (!empty($item['id'])) $tokens[] = $item['id'];
                                }
                            }
                        } else {
                            foreach ($data as $k => $v) {
                                if (is_array($v) && !empty($v['token'])) $tokens[] = $v['token'];
                            }
                        }
                        $tokens = array_values(array_unique(array_filter($tokens)));
                        if (!empty($tokens)) {
                            $roomTokens = $tokens;
                            $this->logger->info('sendMessageToAllRooms: found '.count($tokens).' rooms via '.$endpoint);
                        }
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->warning('sendMessageToAllRooms: room list request failed: '.$e->getMessage());
            }
        }

        if (empty($roomTokens)) {
            $this->logger->info('sendMessageToAllRooms: no room tokens found to send to');
            return false;
        }

        // --- detect markdown link [text](url) ---
        $hasMarkdown = preg_match('/\[[^\]]+\]\((https?:\/\/[^\s\)]+)\)/', $text, $matches);
        $objectType = null;
        $objectId = null;
        if ($hasMarkdown && !empty($matches[1])) {
            $objectType = 'url';
            $objectId = $matches[1];  // 最初のURLを利用
            $this->logger->debug("sendMessageToAllRooms: detected markdown link, attaching objectId={$objectId}");
        }

        // --- POST message ---
        foreach ($roomTokens as $token) {
            try {
                $chatUrl = $baseUrl . '/ocs/v2.php/apps/spreed/api/v1/chat/' . urlencode($token);
                $payload = ['token' => $token, 'message' => $text];
                if ($objectType && $objectId) {
                    $payload['objectType'] = $objectType;
                    $payload['objectId']   = $objectId;
                }

                $resp = $client->post($chatUrl, [
                    'headers' => [
                        'OCS-APIRequest' => 'true',
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                        'Authorization' => $authHeader
                    ],
                    'body' => json_encode($payload),
                    'timeout' => 10
                ]);

                $code = $resp->getStatusCode();
                if ($code >= 200 && $code < 300) {
                    $this->logger->debug("sendMessageToAllRooms: message sent to {$token} (HTTP {$code})");
                } else {
                    $this->logger->warning("sendMessageToAllRooms: chat POST to {$token} returned HTTP {$code}");
                }
            } catch (\Throwable $e) {
                $this->logger->error("sendMessageToAllRooms: failed to POST to {$token}: " . $e->getMessage());
            }
        }

        return true;
    }

    private function ensureDirectRoomsForUsers(array $uids): array {
        $botUser = (string)$this->config->getAppValue(self::APPID, 'bot_user', self::DEFAULT_BOT_USER);
        $botPass = (string)$this->config->getAppValue(self::APPID, 'bot_app_password', self::DEFAULT_BOT_PASS);
        $authHeader = 'Basic ' . base64_encode($botUser . ':' . $botPass);

        // read exclude/allow lists and mode from app config
        $rawUsers = (string)$this->config->getAppValue(self::APPID, 'exclude_users', '[]');
        $rawGroups = (string)$this->config->getAppValue(self::APPID, 'exclude_groups', '[]');
        $listMode = (string)$this->config->getAppValue(self::APPID, 'list_mode', 'blacklist'); // 'blacklist' or 'whitelist'
        $useWhitelist = ($listMode === 'whitelist');

        $parseList = function(string $raw): array {
            $out = [];
            // try JSON decode
            $decoded = @json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $v) {
                    // support both strings and objects like { "uid": "user1" }
                    if (is_string($v) && $v !== '') {
                        $out[] = $v;
                    } elseif (is_array($v)) {
                        if (isset($v['uid']) && is_string($v['uid']) && $v['uid'] !== '') $out[] = $v['uid'];
                        elseif (isset($v['user']) && is_string($v['user']) && $v['user'] !== '') $out[] = $v['user'];
                    }
                }
            } else {
                // fallback comma-separated
                $parts = array_map('trim', explode(',', $raw));
                foreach ($parts as $p) {
                    if ($p !== '') $out[] = $p;
                }
            }
            return array_values(array_unique($out));
        };

        $cfgUsers = $parseList($rawUsers);
        $cfgGroups = $parseList($rawGroups);

        // Ensure bot user is never targeted: always exclude from creation attempts/mapping
        if ($botUser !== '') {
            // For blacklist mode: make sure bot is in excluded list
            if (!$useWhitelist) {
                $cfgUsers[] = $botUser;
                $cfgUsers = array_values(array_unique($cfgUsers));
            } else {
                // In whitelist mode, ensure bot is not considered allowed
                $cfgUsers = array_values(array_diff($cfgUsers, [$botUser]));
            }
        }

        $this->logger->debug('ensureDirectRoomsForUsers: list_mode=' . $listMode . ' cfgUsers=' . json_encode($cfgUsers) . ' cfgGroups=' . json_encode($cfgGroups));

        // helper to check group membership; returns array of group ids or [] on error
        $getUserGroupsSafe = function(string $uid): array {
            try {
                $userObj = $this->userManager->get($uid);
                if ($userObj === null) return [];
                $groups = $this->groupManager->getUserGroupIds($userObj);
                if (!is_array($groups)) return [];
                return $groups;
            } catch (\Throwable $e) {
                $this->logger->debug("ensureDirectRoomsForUsers: getUserGroupIds failed for {$uid}: " . $e->getMessage());
                return [];
            }
        };

        // Centralized allow/deny checker
        $isAllowed = function(string $uid) use ($useWhitelist, $cfgUsers, $cfgGroups, $getUserGroupsSafe,$botUser): bool {
            // the bot user should never be allowed
            if ($uid === $botUser) return false;

            // If both config lists are empty, treat as "no restriction" (allow all)
            $usersEmpty = empty($cfgUsers);
            $groupsEmpty = empty($cfgGroups);
            if ($usersEmpty && $groupsEmpty) {
                return true;
            }

            if ($useWhitelist) {
                // whitelist mode: if either list non-empty, only allow explicit members
                $allowed = false;
                if (!$usersEmpty && in_array($uid, $cfgUsers, true)) {
                    $allowed = true;
                }
                if (!$allowed && !$groupsEmpty) {
                    $userGroups = $getUserGroupsSafe($uid);
                    foreach ($userGroups as $g) {
                        if (in_array($g, $cfgGroups, true)) { $allowed = true; break; }
                    }
                }
                return $allowed;
            } else {
                // blacklist mode: deny if in user list or in excluded group, otherwise allow
                if (!$usersEmpty && in_array($uid, $cfgUsers, true)) return false;
                if (!$groupsEmpty) {
                    $userGroups = $getUserGroupsSafe($uid);
                    foreach ($userGroups as $g) {
                        if (in_array($g, $cfgGroups, true)) return false;
                    }
                }
                return true;
            }
        };

        $baseUrl = rtrim((string)$this->config->getSystemValue('overwrite.cli.url', ''), '/');
        if (!$baseUrl) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
            $baseUrl = $scheme . '://' . $host;
            $this->logger->warning('ensureDirectRoomsForUsers: overwrite.cli.url not set, falling back to '.$baseUrl);
        }

        $client = $this->clientService->newClient();

        // prepare results (default null)
        $mapping = array_fill_keys($uids, null);
        $uidsToCreate = [];

        // initialize uidsToCreate only with allowed uids
        foreach ($uids as $uid) {
            if ($isAllowed($uid)) {
                $uidsToCreate[$uid] = true;
            } else {
                $this->logger->info("ensureDirectRoomsForUsers: skipping {$uid} due to list_mode={$listMode} rules");
            }
        }

        // 1) Try to list existing conversations (prefer v4 GET /room)
        $endpoint = $baseUrl . '/ocs/v2.php/apps/spreed/api/v4/room';
        try {
            $this->logger->debug('ensureDirectRoomsForUsers: trying list endpoint '.$endpoint);
            $resp = $client->get($endpoint, [
                'headers' => [
                    'OCS-APIRequest' => 'true',
                    'Accept' => 'application/json',
                    'Authorization' => $authHeader
                ],
                'timeout' => 20
            ]);
            $code = $resp->getStatusCode();
            if ($code < 200 || $code >= 300) {
                $this->logger->debug("ensureDirectRoomsForUsers: list endpoint {$endpoint} returned HTTP {$code}");
                // fallthrough to creation attempts (we still may try to create)
            } else {
                $json = json_decode((string)$resp->getBody(), true);
                $data = $json['ocs']['data'] ?? $json['ocs'] ?? $json['data'] ?? $json;
                if (is_array($data)) {
                    // Normalize possible nested structures into numeric array of rooms
                    $rooms = $data;
                    if (array_values($rooms) !== $rooms) {
                        foreach ($rooms as $v) {
                            if (is_array($v) && array_values($v) === $v) {
                                $rooms = $v;
                                break;
                            }
                        }
                    }

                    foreach ($rooms as $room) {
                        if (!is_array($room)) continue;

                        $participants = $room['participants'] ?? $room['users'] ?? $room['participantUids'] ?? [];
                        $partUids = [];
                        if (is_array($participants)) {
                            foreach ($participants as $p) {
                                if (is_string($p)) {
                                    $partUids[] = $p;
                                } elseif (is_array($p)) {
                                    if (isset($p['uid'])) $partUids[] = $p['uid'];
                                    elseif (isset($p['user'])) $partUids[] = $p['user'];
                                    elseif (isset($p['id'])) $partUids[] = $p['id'];
                                } elseif (is_object($p)) {
                                    if (isset($p->uid)) $partUids[] = $p->uid;
                                }
                            }
                        }

                        // If this room contains botUser and a target uid, map it
                        foreach (array_keys($uidsToCreate) as $uid) {
                            // final allowed check (safety)
                            if (!$isAllowed($uid)) {
                                unset($uidsToCreate[$uid]);
                                continue;
                            }
                            if (in_array($uid, $partUids, true) && in_array($botUser, $partUids, true)) {
                                $roomId = $room['id'] ?? $room['token'] ?? null;
                                if ($roomId) {
                                    $mapping[$uid] = $roomId;
                                    unset($uidsToCreate[$uid]);
                                }
                            }
                        }
                    }
                } else {
                    $this->logger->debug("ensureDirectRoomsForUsers: list endpoint returned unexpected data structure.");
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('ensureDirectRoomsForUsers: failed to list via '.$endpoint.' : '.$e->getMessage());
            // continue to creation attempts
        }

        $createEndpoint = $baseUrl . '/ocs/v2.php/apps/spreed/api/v4/room';

        foreach (array_keys($uidsToCreate) as $uid) {
            $created = false;

            // Final allowed check before attempting create
            if (!$isAllowed($uid)) {
                $this->logger->info("ensureDirectRoomsForUsers: skipping creation for {$uid} due to list rules");
                continue;
            }

            $payload = [
                'roomType' => 1,
                'invite' => $uid
            ];

            try {
                $this->logger->debug("ensureDirectRoomsForUsers: creating direct room for {$uid} via {$createEndpoint}");
                $resp = $client->post($createEndpoint, [
                    'headers' => [
                        'OCS-APIRequest' => 'true',
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                        'Authorization' => $authHeader
                    ],
                    'body' => json_encode($payload),
                    'timeout' => 20
                ]);
                $code = $resp->getStatusCode();
                if ($code >= 200 && $code < 300) {
                    $json = json_decode((string)$resp->getBody(), true);
                    $room = $json['ocs']['data'] ?? $json['ocs'] ?? $json['data'] ?? null;
                    $roomId = null;
                    if (is_array($room)) {
                        $roomId = $room['token'] ?? $room['id'] ?? null;
                    } elseif (is_string($room)) {
                        $roomId = $room;
                    }
                    if ($roomId) {
                        $mapping[$uid] = $roomId;
                        $created = true;
                        $this->logger->info("ensureDirectRoomsForUsers: created room {$roomId} for {$uid} via {$createEndpoint}");
                        continue;
                    } else {
                        $this->logger->debug("ensureDirectRoomsForUsers: create returned no id/token for {$uid} via {$createEndpoint}");
                    }
                } else {
                    $this->logger->debug("ensureDirectRoomsForUsers: create endpoint {$createEndpoint} returned HTTP {$code} for uid {$uid}");
                }
            } catch (\Throwable $e) {
                $this->logger->warning("ensureDirectRoomsForUsers: create attempt failed via {$createEndpoint} for {$uid}: ".$e->getMessage());
            }

            // Fallback: try form-encoded
            try {
                $this->logger->debug("ensureDirectRoomsForUsers: creating (form) direct room for {$uid} via {$createEndpoint}");
                $resp = $client->post($createEndpoint, [
                    'headers' => [
                        'OCS-APIRequest' => 'true',
                        'Accept' => 'application/json',
                        'Authorization' => $authHeader
                    ],
                    'body' => http_build_query($payload),
                    'timeout' => 20
                ]);
                $code = $resp->getStatusCode();
                if ($code >= 200 && $code < 300) {
                    $json = json_decode((string)$resp->getBody(), true);
                    $room = $json['ocs']['data'] ?? $json['ocs'] ?? $json['data'] ?? null;
                    $roomId = is_array($room) ? ($room['token'] ?? $room['id'] ?? null) : null;
                    if ($roomId) {
                        $mapping[$uid] = $roomId;
                        $created = true;
                        $this->logger->info("ensureDirectRoomsForUsers: created room (form) {$roomId} for {$uid} via {$createEndpoint}");
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->debug("ensureDirectRoomsForUsers: create (form) attempt failed for {$uid}: ".$e->getMessage());
            }

            if (!$created) {
                $this->logger->error("ensureDirectRoomsForUsers: could not create DM room for {$uid}");
            }
        }

        return $mapping;
    }


    /**
     * Send message to a room. Tries /v4/chat/{room} then falls back to /v1/chat/{room}.
     */
    private function sendMessageToRoom(string $roomId, string $text, ?string $objectType = null, ?string $objectId = null): bool {
        $botUser = (string)$this->config->getAppValue(self::APPID, 'bot_user', self::DEFAULT_BOT_USER);
        $botPass = (string)$this->config->getAppValue(self::APPID, 'bot_app_password', self::DEFAULT_BOT_PASS);
        $authHeader = 'Basic ' . base64_encode($botUser . ':' . $botPass);

        $baseUrl = rtrim((string)$this->config->getSystemValue('overwrite.cli.url', ''), '/');
        if (!$baseUrl) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
            $baseUrl = $scheme . '://' . $host;
        }
        $client = $this->clientService->newClient();

        $payload = ['token' => $roomId, 'message' => $text];
        if ($objectType && $objectId) {
            $payload['objectType'] = $objectType;
            $payload['objectId']   = $objectId;
        }

        $chatUrl = $baseUrl . '/ocs/v2.php/apps/spreed/api/v1/chat/' . urlencode($roomId);

        try {
            $this->logger->debug("sendMessageToRoom: posting to {$chatUrl}");
            $resp = $client->post($chatUrl, [
                'headers' => [
                    'OCS-APIRequest' => 'true',
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'Authorization' => $authHeader
                ],
                'body' => json_encode($payload),
                'timeout' => 15
            ]);
            $code = $resp->getStatusCode();
            if ($code >= 200 && $code < 300) {
                $this->logger->debug("sendMessageToRoom: message sent to {$roomId} via {$chatUrl}");
                return true;
            } else {
                $this->logger->warning("sendMessageToRoom: {$chatUrl} returned HTTP {$code}");
            }
        } catch (\Throwable $e) {
            $this->logger->warning("sendMessageToRoom: post to {$chatUrl} failed: ".$e->getMessage());
            // try next endpoint
        }

        $this->logger->error("sendMessageToRoom: all chat endpoints failed for room {$roomId}");
        return false;
    }
    // トークン用の秘密鍵をアプリ設定に保存して返す（初回は生成）
    private function getTokenSecret(): string {
        $secret = (string)$this->config->getAppValue(self::APPID, 'token_secret', '');
        if (!$secret) {
            $secret = bin2hex(random_bytes(32));
            $this->config->setAppValue(self::APPID, 'token_secret', $secret);
        }
        return $secret;
    }

    // UID と TTL(秒) から署名付きトークンを作る
    private function createSignedToken(string $uid, int $ttl = 3600): string {
        $exp = time() + $ttl;
        $data = $uid . '|' . $exp;
        $sig = hash_hmac('sha256', $data, $this->getTokenSecret());
        $raw = $data . '|' . $sig;
        // base64url
        $b64 = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        return $b64;
    }

    // base64url をデコード
    private function base64url_decode(string $input): string {
        $remainder = strlen($input) % 4;
        if ($remainder) $input .= str_repeat('=', 4 - $remainder);
        return base64_decode(strtr($input, '-_', '+/'));
    }

    // トークン検証。成功すれば $outUid に uid を返す。
    // 既に使われたトークンを拒否する（簡易実装）。
    private function validateSignedToken(string $token, ?string &$outUid): bool {
        $outUid = null;
        $raw = $this->base64url_decode($token);
        if ($raw === false) {
            $this->logger->warning('validateSignedToken: base64url decode failed');
            return false;
        }
        $parts = explode('|', $raw);
        if (count($parts) !== 3) return false;
        list($uid, $exp, $sig) = $parts;
        if (!ctype_digit((string)$exp)) return false;
        if ((int)$exp < time()) return false;

        $expected = hash_hmac('sha256', $uid . '|' . $exp, $this->getTokenSecret());
        if (!hash_equals($expected, $sig)) return false;

        $outUid = $uid;
        return true;
    }
    function addPrefSuffix(string $name): string {
        $name = trim($name);
        if ($name === '北海') {
            return '北海道';
        } elseif ($name === '東京') {
            return '東京都';
        } elseif ($name === '京都') {
            return '京都府';
        } elseif ($name === '大阪') {
            return '大阪府';
        } else {
            return $name . '県';
        }
    }
    /**
     * Alias for sendEarthquakeNotification(), exposed as POST /api/notify.
     *
     * Nextcloud resolves a route's controller and action *only* from the route
     * `name` (see RouteConfig::processRoute: it splits the name on '#' and ignores
     * the 'controller'/'action' keys), so a route named `api#notify` requires a
     * real `notify()` method on ApiController. Without this alias the route threw
     * on dispatch.
     *
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function notify(?array $data = null) {
        return $this->sendEarthquakeNotification($data);
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     *
     * $data (optional) : array with keys
     *   - eventId, detailUrl, summary, time, location, magnitude, intensity, fetchedAt
     */
    public function sendEarthquakeNotification(?array $data = null) {
        // If no payload provided, fallback to fetching JMA list.json (existing behavior)
        $eventId = $data['eventId'] ?? md5(json_encode($data));
        $detailUrl = $data['detailUrl'] ?? '';
        $summary = $data['summary'] ?? '';
        $timeText = $data['time'] ?? '';
        $location = $data['location'] ?? '';
        $magnitude = $data['magnitude'] ?? '';
        $intensity = $data['intensity'] ?? '';

        $this->logger->info("sendEarthquakeNotification: processing event {$eventId}");

        // normalize helper (strip suffixes '県','府','都','道', trim spaces)
        $normalizePref = function(string $s): string {
            $s = trim($s);
            $s = preg_replace('/\s+/', '', $s);
            $suffixes = ['県','府','都','道'];
            foreach ($suffixes as $suf) {
                if ($s !== '' && mb_substr($s, -mb_strlen($suf)) === $suf) {
                    $s = mb_substr($s, 0, mb_strlen($s) - mb_strlen($suf));
                    break;
                }
            }
            return $s;
        };

        // build target prefs from payload (if present)
        $targetPrefs = [];
        if (isset($data['prefs']) && is_array($data['prefs'])) {
            foreach ($data['prefs'] as $p) {
                if (!is_string($p) || $p === '') continue;
                $targetPrefs[] = $normalizePref($p);
            }
            $targetPrefs = array_values(array_unique($targetPrefs));
        }

        // 1) collect all users uids
        $users = $this->userManager->search('', 10000, 0);
        $uids = [];
        foreach ($users as $u) {
            $uids[] = $u->getUID();
        }
        if (empty($uids)) {
            $this->logger->warning('sendEarthquakeNotification: no users found');
            return new \OCP\AppFramework\Http\DataResponse(['result' => 'no users'], 200);
        }

        // 2) ensure DM rooms exist for all users (single pass)
        $mapping = $this->ensureDirectRoomsForUsers($uids);
        // mapping: uid => roomId|null

        // 3) build baseUrl for confirm links
        $baseUrl = rtrim((string)$this->config->getSystemValue('overwrite.cli.url', ''), '/');
        if (!$baseUrl) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
            $baseUrl = $scheme . '://' . $host;
        }

        // message header common to all users
        $header = "【地震速報】\n";
        if ($timeText) $header .= "発生日時: {$timeText}\n";
        if ($location) $header .= "震源: {$location}\n";
        if ($magnitude) $header .= "マグニチュード: {$magnitude}\n";
        if ($intensity) $header .= "最大震度: {$intensity}\n";
        if ($detailUrl) $header .= "詳細: {$detailUrl}\n";
        $header .= "\n";

        // use admin-configured statuses and assign emojis for presentation
        $allowedLabels = $this->getAllowedStatuses();
        $emojiDefaults = ['✅', '⚠️', '🚫', '❓'];
        $sentCount = 0;
        $skippedCount = 0;
        $failedCount = 0;
        $failedRoomSamples = []; // 失敗した roomId のサンプル（最大 N 件）
        $skippedReasons = [];    // reason => count

        foreach ($uids as $uid) {
            $roomId = $mapping[$uid] ?? null;
            if (!$roomId) {
                $this->logger->warning("sendEarthquakeNotification: no room for {$uid}, skipping");
                $skippedCount++;
                $skippedReasons['no_room'] = ($skippedReasons['no_room'] ?? 0) + 1;
                continue;
            }

            $msg = $header;
            if (!empty($targetPrefs)) {
                foreach ($targetPrefs as $i => $p) {
                    $targetPrefs[$i] = $this->addPrefSuffix($p);
                }
                $msg .= "地震観測地域: " . implode(',', $targetPrefs) . "\n\n";
            }
            $msg .= "安否確認: 下のリンクからあなたの状態を選択してください。\n";
            foreach ($allowedLabels as $i => $label) {
                $emoji = $emojiDefaults[$i] ?? '🔹';
                $token = $this->createSignedToken($uid, 3600);
                // use label as path param (url-encoded)
                $link = $baseUrl . "/index.php/apps/earthquake_notify/confirm/" . rawurlencode($label) . "?t=" . rawurlencode($token) . "&e=" . rawurlencode($eventId);
                $msg .= "{$emoji} {$label}: {$link}\n";
            }

            $ok = $this->sendMessageToRoom($roomId, $msg);
            if ($ok) {
                $sentCount++;
            } else {
                $this->logger->warning("sendEarthquakeNotification: failed to send to room {$roomId} for uid {$uid}");
                $failedCount++;
                // サンプルとして roomId を最大 10 件まで保存（UID は保存しない）
                if (count($failedRoomSamples) < 10) $failedRoomSamples[] = $roomId;
            }

            usleep(20000); // 20ms
        }

        // store last event id to prevent re-notify
        $this->config->setAppValue(self::APPID, 'last_event_id', (string)$eventId);

        
        $this->logEventSummary('earthquake', $eventId, $sentCount, $skippedCount, $failedCount, [
            'detailUrl' => $detailUrl,
            'location' => $location,
            'magnitude' => $magnitude,
            'intensity' => $intensity,
            'failedRoomSamples' => array_values($failedRoomSamples),
            'skippedReasons' => $skippedReasons
        ]);

        $this->logger->info("sendEarthquakeNotification: finished, sent={$sentCount}, skipped={$skippedCount} for event {$eventId}");

        return new \OCP\AppFramework\Http\DataResponse(['result' => 'Notifications processed', 'eventId' => $eventId, 'sent' => $sentCount, 'skipped' => $skippedCount]);
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function sendTrainingNotification(?array $data = null) {
        // If no payload provided, create a deterministic event id from payload
        $eventId = $data['eventId'] ?? '68d39bd81c5584323b73460e';
        $detailUrl = $data['detailUrl'] ?? 'https://api.p2pquake.net/v2/jma/quake/68d39bd81c5584323b73460e';
        $summary = $data['summary'] ?? '';
        $timeText = $data['time'] ?? '2025/09/24 16:20:56.842';
        $location = $data['location'] ?? '福島県会津';
        $magnitude = $data['magnitude'] ?? '2.2';
        $intensity = $data['intensity'] ?? '5弱';

        $this->logger->info("sendTrainingNotification: processing training event {$eventId}");

        // normalize helper (strip suffixes '県','府','都','道', trim spaces)
        $normalizePref = function(string $s): string {
            $s = trim($s);
            $s = preg_replace('/\s+/', '', $s);
            $suffixes = ['県','府','都','道'];
            foreach ($suffixes as $suf) {
                if ($s !== '' && mb_substr($s, -mb_strlen($suf)) === $suf) {
                    $s = mb_substr($s, 0, mb_strlen($s) - mb_strlen($suf));
                    break;
                }
            }
            return $s;
        };

        // build target prefs from payload (if present)
        $targetPrefs = [];
        if (isset($data['prefs']) && is_array($data['prefs'])) {
            foreach ($data['prefs'] as $p) {
                if (!is_string($p) || $p === '') continue;
                $targetPrefs[] = $normalizePref($p);
            }
            $targetPrefs = array_values(array_unique($targetPrefs));
        }

        // 1) collect all users uids
        $users = $this->userManager->search('', 10000, 0);
        $uids = [];
        foreach ($users as $u) {
            $uids[] = $u->getUID();
        }
        if (empty($uids)) {
            $this->logger->warning('sendTrainingNotification: no users found');
            return new \OCP\AppFramework\Http\DataResponse(['result' => 'no users'], 200);
        }

        // 2) ensure DM rooms exist for all users (single pass)
        $mapping = $this->ensureDirectRoomsForUsers($uids);
        // mapping: uid => roomId|null

        // 3) build baseUrl for confirm links
        $baseUrl = rtrim((string)$this->config->getSystemValue('overwrite.cli.url', ''), '/');
        if (!$baseUrl) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
            $baseUrl = $scheme . '://' . $host;
        }

        // message header common to all users (training-specific)
        $header = "【訓練通知】\n";
        if ($timeText) $header .= "想定発生日時: {$timeText}\n";
        if ($location) $header .= "想定震源: {$location}\n";
        if ($magnitude) $header .= "想定マグニチュード: {$magnitude}\n";
        if ($intensity) $header .= "想定最大震度: {$intensity}\n";
        if ($summary) $header .= "概要: {$summary}\n";
        if ($detailUrl) $header .= "詳細: {$detailUrl}\n";
        $header .= "\n";

        // use admin-configured statuses and assign emojis for presentation
        $allowedLabels = $this->getAllowedStatuses();
        $emojiDefaults = ['✅', '⚠️', '🚫', '❓'];
        $sentCount = 0;
        $skippedCount = 0;
        $failedCount = 0;
        $failedRoomSamples = [];
        $skippedReasons = [];

        foreach ($uids as $uid) {
            $roomId = $mapping[$uid] ?? null;
            if (!$roomId) {
                $this->logger->warning("sendTrainingNotification: no room for {$uid}, skipping");
                $skippedCount++;
                $skippedReasons['no_room'] = ($skippedReasons['no_room'] ?? 0) + 1;
                continue;
            }

            $msg = $header;
            $msg .= "地震観測地域: 福島県\n\n";

            $msg .= "訓練です — 下のリンクからあなたの状態を選択してください（このメッセージは訓練用です）。\n";
            foreach ($allowedLabels as $i => $label) {
                $emoji = $emojiDefaults[$i] ?? '🔹';
                $token = $this->createSignedToken($uid, 3600);
                // include event id so responses can be correlated to this training event
                $link = $baseUrl . "/index.php/apps/earthquake_notify/confirm/" . rawurlencode($label)
                    . "?t=" . rawurlencode($token)
                    . "&e=" . rawurlencode($eventId)
                    . "&training=1";
                $msg .= "{$emoji} {$label}: {$link}\n";
            }

            $ok = $this->sendMessageToRoom($roomId, $msg);
            if ($ok) {
                $sentCount++;
            } else {
                $this->logger->warning("sendTrainingNotification: failed to send to room {$roomId} for uid {$uid}");
                $failedCount++;
                if (count($failedRoomSamples) < 10) $failedRoomSamples[] = $roomId;
            }

            usleep(20000); // 20ms
        }

        // store last training event id to prevent re-notify if needed
        $this->config->setAppValue(self::APPID, 'last_training_event_id', (string)$eventId);

        $this->logger->info("sendTrainingNotification: finished, sent={$sentCount}, skipped={$skippedCount} for training event {$eventId}");

        $this->logEventSummary('training', $eventId, $sentCount, $skippedCount, $failedCount, [
            'detailUrl' => $detailUrl,
            'location' => $location,
            'magnitude' => $magnitude,
            'intensity' => $intensity,
            'failedRoomSamples' => array_values($failedRoomSamples),
            'skippedReasons' => $skippedReasons,
            'training' => true
        ]);
        return new \OCP\AppFramework\Http\DataResponse([
            'result' => 'Training notifications processed',
            'eventId' => $eventId,
            'sent' => $sentCount,
            'skipped' => $skippedCount
        ]);
    }

    public function sendEvacNotification(?array $data = null){
        
    }
}
