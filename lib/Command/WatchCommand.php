<?php

namespace OCA\EarthquakeNotify\Command;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use OCA\EarthquakeNotify\Controller\ApiController;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class WatchCommand extends Command {
    private $apiController;
    private $logger;
    private $config;
    private $timeFactory;

    public function __construct(
        ApiController $apiController,
        LoggerInterface $logger,
        IConfig $config,
        ITimeFactory $timeFactory
    ) {
        parent::__construct();
        $this->apiController = $apiController;
        $this->logger = $logger;
        $this->config = $config;
        $this->timeFactory = $timeFactory;
    }

    protected function configure() {
        $this->setName('earthquake:watch')
            ->setDescription('Fetch /history from P2PQuake and notify when an event affects configured prefectures and check Yahoo evacuation pages');
    }

    // 都道府県名 -> ID (normalized names without 県/都/府/道 suffix)
    private const PREF2ID = [
        '北海道' => 1, '青森' => 2, '岩手' => 3, '宮城' => 4, '秋田' => 5, '山形' => 6, '福島' => 7,
        '茨城' => 8, '栃木' => 9, '群馬' => 10, '埼玉' => 11, '千葉' => 12, '東京' => 13, '神奈川' => 14,
        '新潟' => 15, '富山' => 16, '石川' => 17, '福井' => 18, '山梨' => 19, '長野' => 20,
        '岐阜' => 21, '静岡' => 22, '愛知' => 23, '三重' => 24, '滋賀' => 25, '京都' => 26,
        '大阪' => 27, '兵庫' => 28, '奈良' => 29, '和歌山' => 30, '鳥取' => 31, '島根' => 32,
        '岡山' => 33, '広島' => 34, '山口' => 35, '徳島' => 36, '香川' => 37, '愛媛' => 38, '高知' => 39,
        '福岡' => 40, '佐賀' => 41, '長崎' => 42, '熊本' => 43, '大分' => 44, '宮崎' => 45, '鹿児島' => 46, '沖縄' => 47
    ];

    /**
     * Normalize prefecture string for comparison:
     *  - trim whitespace
     *  - remove trailing '県','府','都','道' for flexible matching
     */
    private function normalizePref(string $s): string {
        $s = trim($s);
        // remove full-width spaces and normalize
        $s = preg_replace('/\s+/', '', $s);
        // strip common Japanese prefecture suffixes
        $suffixes = ['県', '府', '都', '道'];
        foreach ($suffixes as $suf) {
            if (mb_substr($s, -mb_strlen($suf)) === $suf) {
                $s = mb_substr($s, 0, mb_strlen($s) - mb_strlen($suf));
                break;
            }
        }
        return $s;
    }

    /**
     * Fetch URL (Guzzle if available, otherwise file_get_contents fallback)
     * Returns string body or false on failure
     */
    private function fetchUrl(string $url, int $timeout = 10) {
        $userAgent = 'earthquake_notify/1.0 (+https://your.example)';
        // try Guzzle if available
        if (class_exists('\GuzzleHttp\Client')) {
            try {
                $client = new \GuzzleHttp\Client(['timeout' => $timeout, 'headers' => [
                    'User-Agent' => $userAgent,
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                ]]);
                $resp = $client->get($url);
                return (string)$resp->getBody();
            } catch (\Throwable $e) {
                $this->logger->warning("Guzzle failed to fetch {$url}: " . $e->getMessage());
                // fallthrough to file_get_contents
            }
        }

        // fallback
        try {
            $opts = [
                'http' => [
                    'method' => "GET",
                    'header' => "User-Agent: $userAgent\r\nAccept: text/html\r\n",
                    'timeout' => $timeout
                ]
            ];
            $context = stream_context_create($opts);
            $body = @file_get_contents($url, false, $context);
            if ($body === false) {
                $this->logger->warning("file_get_contents failed to fetch {$url}");
                return false;
            }
            return $body;
        } catch (\Throwable $e) {
            $this->logger->error("fetchUrl error for {$url}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Parse HTML and return inner HTML and text of the first element matching .msgEvac
     * Returns ['html' => '...', 'text' => '...'] or null if not found/parse error
     */
    private function getMsgEvacInnerHtml(string $html): ?array {
        if ($html === '') return null;

        // Suppress warnings from malformed HTML
        libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        // ensure proper encoding
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        if ($loaded === false) {
            libxml_clear_errors();
            return null;
        }
        $xpath = new \DOMXPath($doc);

        // find element with class 'msgEvac' (might be div.msgEvac or other tag)
        $nodes = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' msgEvac ')]");
        if ($nodes === false || $nodes->length === 0) {
            return null;
        }
        $node = $nodes->item(0);

        // build inner HTML
        $innerHtml = '';
        foreach ($node->childNodes as $child) {
            $innerHtml .= $doc->saveHTML($child);
        }
        $text = trim($node->textContent ?? '');

        libxml_clear_errors();
        return ['html' => trim($innerHtml), 'text' => $text];
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $output->writeln("Checking P2PQuake /history for configured prefectures...");

        $apiUrl = 'https://api.p2pquake.net/v2?limit=1';
        $userAgent = 'earthquake_notify/1.0 (+https://your.example)';

        $json = false;

        // try Guzzle first if available
        if (class_exists('\GuzzleHttp\Client')) {
            try {
                $client = new \GuzzleHttp\Client(['timeout' => 10, 'headers' => [
                    'User-Agent' => $userAgent,
                    'Accept' => 'application/json',
                ]]);
                $resp = $client->get($apiUrl);
                $body = (string)$resp->getBody();
                $json = @json_decode($body, true);
            } catch (\Throwable $e) {
                $this->logger->warning("Guzzle failed to fetch P2P /history: " . $e->getMessage());
                $json = false;
            }
        }

        if ($json === false) {
            // fallback to file_get_contents
            try {
                $opts = [
                    'http' => [
                        'method' => "GET",
                        'header' => "User-Agent: $userAgent\r\nAccept: application/json\r\n",
                        'timeout' => 10
                    ]
                ];
                $context = stream_context_create($opts);
                $body = @file_get_contents($apiUrl, false, $context);
                if ($body !== false) {
                    $json = @json_decode($body, true);
                } else {
                    $json = false;
                }
            } catch (\Throwable $e) {
                $json = false;
            }
        }

        if (!$json || !is_array($json) || count($json) === 0) {
            $this->logger->info("No data returned from P2P /history or parse error.");
            $output->writeln("No data returned from /history or parse error.");
        } else {
            // existing P2P processing (unchanged) - iterate history items (most recent first)
            // load configured regions (都道府県名が入っている想定)
            $regionsJson = (string)$this->config->getAppValue('earthquake_notify', 'regions', '[]');
            $regions = @json_decode($regionsJson, true);
            if (!is_array($regions)) {
                $regions = [];
            }

            // normalize configured region names
            $normalizedRegions = [];
            foreach ($regions as $r) {
                if (!is_string($r) || $r === '') continue;
                $normalizedRegions[] = $this->normalizePref($r);
            }
            // deduplicate
            $normalizedRegions = array_values(array_unique($normalizedRegions));

            // iterate history items
            $processedAny = false;
            foreach ($json as $item) {
                if (!is_array($item)) continue;

                // derive event id
                $eventId = null;
                if (isset($item['id']) && $item['id'] !== '') {
                    $eventId = (string)$item['id'];
                } elseif (isset($item['_id']) && is_array($item['_id']) && isset($item['_id']['$oid'])) {
                    $eventId = (string)$item['_id']['$oid'];
                } else {
                    $eventId = md5(json_encode($item));
                }

                // skip if already processed
                $lastId = (string)$this->config->getAppValue('earthquake_notify', 'last_event_id', '');
                if ($eventId === $lastId) {
                    $this->logger->debug("Skipping event {$eventId} (already processed).");
                    continue;
                }

                if (!isset($item['points']) || !is_array($item['points']) || count($item['points']) === 0) {
                    $this->logger->debug("Event {$eventId} has no points; skipping.");
                    continue;
                }

                // collect unique prefs from points
                $prefsInItem = [];
                foreach ($item['points'] as $pt) {
                    if (!is_array($pt)) continue;
                    if (isset($pt['pref']) && is_string($pt['pref']) && $pt['pref'] !== '') {
                        $prefsInItem[] = $this->normalizePref($pt['pref']);
                    }
                }
                $prefsInItem = array_values(array_unique($prefsInItem));

                // if no configured regions, assume we want all events (optional behavior)
                if (empty($normalizedRegions)) {
                    $matched = true;
                } else {
                    // check intersection
                    $matched = false;
                    foreach ($prefsInItem as $prefNorm) {
                        foreach ($normalizedRegions as $regNorm) {
                            if ($prefNorm === $regNorm) {
                                $matched = true;
                                break 2;
                            }
                        }
                    }
                }

                if (!$matched) {
                    $this->logger->info("Event {$eventId} skipped: prefs [" . implode(',', $prefsInItem) . "] do not match configured regions.");
                    continue;
                }

                // matched -> prepare payload
                $timeText = $item['time'] ?? ($item['earthquake']['time'] ?? '');
                $hypo = $item['earthquake']['hypocenter'] ?? [];
                $location = $hypo['name'] ?? '';
                $magnitude = $hypo['magnitude'] ?? ($item['earthquake']['magnitude'] ?? '');
                $maxScale = $item['earthquake']['maxScale'] ?? $item['earthquake']['max_scale'] ?? '';
                switch($maxScale) {
                    case '-1': $maxScale = '不明'; break;
                    case '10': $maxScale = '1'; break;
                    case '20': $maxScale = '2'; break;
                    case '30': $maxScale = '3'; break;
                    case '40': $maxScale = '4'; break;
                    case '45': $maxScale = '5弱'; break;
                    case '50': $maxScale = '5強'; break;
                    case '55': $maxScale = '6弱'; break;
                    case '60': $maxScale = '6強'; break;
                    case '70': $maxScale = '7'; break;
                    default: $maxScale = (string)$maxScale; break;
                }

                $detailUrl = null;
                if (isset($item['id'])) {
                    $detailUrl = "https://api.p2pquake.net/v2/jma/quake/" . urlencode($item['id']);
                }

                $summary = trim("発生日時: {$timeText} 地域: {$location} 規模: {$magnitude} 最大震度: {$maxScale}");
                $summary = preg_replace('/\s+/', ' ', $summary);

                $payload = [
                    'eventId' => $eventId,
                    'detailUrl' => $detailUrl,
                    'time' => $timeText,
                    'location' => $location,
                    'magnitude' => $magnitude,
                    'intensity' => $maxScale,
                    'summary' => $summary,
                    'fetchedAt' => date('c'),
                    'prefs' => $prefsInItem,    // normalized prefecture list
                    'raw' => $item,
                ];

                // send notification - NOTE: do NOT abort the whole command on failure; log and continue
                try {
                    $this->apiController->sendEarthquakeNotification($payload);
                    // mark as processed (store last_event_id) only on success
                    $this->config->setAppValue('earthquake_notify', 'last_event_id', $eventId);
                    $this->logger->info("New earthquake event processed (history): {$eventId}");
                    $output->writeln("New earthquake event processed: {$eventId}");
                    $processedAny = true;
                } catch (\Throwable $e) {
                    // Log error but do NOT return — we want to continue and still check evacuation pages
                    $this->logger->error("Failed to call ApiController->sendEarthquakeNotification for event {$eventId}: " . $e->getMessage());
                    $output->writeln("Failed to send earthquake notification for event {$eventId}, continuing to evacuation checks.");
                    // do not set last_event_id so we can retry next run (optional behavior)
                }

                // break after first matched/processed event (keeps previous behavior of handling only newest)
                break;
            }

            if (!$processedAny) {
                $output->writeln("No new history events matched configured regions.");
            }
        }

        // --------------------------------------------------------
        // Yahoo 避難情報チェック: configured regions ごとにページを取得し、
        // .msgEvac の中身が "<p>現在、避難情報はありません</p>" を含まない場合に通知する
        // 状態は last_evac_status に保存し、変化があった場合のみ通知
        // --------------------------------------------------------

        // load configured regions again (if not loaded above)
        $regionsJson = (string)$this->config->getAppValue('earthquake_notify', 'regions', '[]');
        $regions = @json_decode($regionsJson, true);
        if (!is_array($regions)) {
            $regions = [];
        }
        $normalizedRegions = [];
        foreach ($regions as $r) {
            if (!is_string($r) || $r === '') continue;
            $normalizedRegions[] = $this->normalizePref($r);
        }
        $normalizedRegions = array_values(array_unique($normalizedRegions));

        // load last evac map
        $lastEvacJson = (string)$this->config->getAppValue('earthquake_notify', 'last_evac_status', '{}');
        $lastEvac = @json_decode($lastEvacJson, true);
        if (!is_array($lastEvac)) $lastEvac = [];

        $changed = false;

        foreach ($normalizedRegions as $prefName) {
            // map name to ID
            $prefId = null;
            if (isset(self::PREF2ID[$prefName])) {
                $prefId = (int)self::PREF2ID[$prefName];
            } else {
                // try exact match with appended suffixes (just in case)
                $ok = false;
                foreach (['県','都','府','道'] as $suf) {
                    $tryName = $prefName . $suf;
                    if (isset(self::PREF2ID[$tryName])) {
                        $prefId = (int)self::PREF2ID[$tryName];
                        $ok = true; break;
                    }
                }
                if (!$ok) {
                    $this->logger->warning("Configured region '{$prefName}' not found in PREF2ID mapping; skipping evacuation check.");
                    continue;
                }
            }

            // build url: zero-padded 2-digit style like /evacuation/01/
            $url = sprintf('https://crisis.yahoo.co.jp/evacuation/%02d/', $prefId);

            $body = $this->fetchUrl($url, 10);
            if ($body === false) {
                $this->logger->warning("Failed to fetch Yahoo evacuation page for prefId {$prefId} ({$prefName})");
                continue;
            }

            $msg = $this->getMsgEvacInnerHtml($body);
            if ($msg === null) {
                $this->logger->debug("No .msgEvac found for prefId {$prefId} ({$prefName}).");
                // treat missing as no-info (do not notify), but still store empty marker
                $currentContent = '';
            } else {
                // check whether it contains the phrase "現在、避難情報はありません"
                $noInfoPhrase = '現在、避難情報はありません';
                $containsNoInfo = (mb_strpos($msg['text'], $noInfoPhrase) !== false);
                if ($containsNoInfo) {
                    // no info; store marker (empty)
                    $currentContent = '';
                } else {
                    // there is some evacuation info — use HTML content for content comparison and payload
                    $currentContent = trim($msg['html']);
                    if ($currentContent === '') {
                        // fallback to text if HTML empty
                        $currentContent = trim($msg['text']);
                    }
                }
            }

            $prev = isset($lastEvac[$prefId]) ? (string)$lastEvac[$prefId] : '';

            // if both prev and current are empty => no change
            if ($prev === $currentContent) {
                $this->logger->debug("No change in evacuation status for {$prefName}({$prefId}).");
                continue;
            }

            // if changed: if currentContent is non-empty => notify; if changed to empty maybe notify or not?
            // Here we only send notification when there is evacuation info present (currentContent != '')
            if ($currentContent !== '') {
                // prepare payload
                $payload = [
                    'prefId' => $prefId,
                    'prefName' => $prefName,
                    'url' => $url,
                    'content' => $currentContent,
                    'fetchedAt' => date('c'),
                ];

                try {
                    // prefer method name user requested
                    if (method_exists($this->apiController, 'sendEvacNotification')) {
                        $this->apiController->SendEvacNotification($payload);
                    } else {
                        $this->logger->warning("ApiController has no suitable SendEvacNotification/sendEvacNotification/sendEarthquakeNotification method.");
                    }
                    $this->logger->info("Evacuation notification sent for {$prefName}({$prefId}).");
                } catch (\Throwable $e) {
                    $this->logger->error("Failed to call ApiController for evacuation notification: " . $e->getMessage());
                    // continue loop — still update stored state to avoid repeated failures? We'll not update on failure so it will retry next run.
                    continue;
                }
            } else {
                // changed to empty (no info). If you want to notify "解除" you could send here as well.
                $this->logger->info("Evacuation info cleared for {$prefName}({$prefId}).");
            }

            // update stored state for this pref (even if empty or non-empty)
            $lastEvac[$prefId] = $currentContent;
            $changed = true;
        }

        // persist new state if changed
        if ($changed) {
            try {
                $this->config->setAppValue('earthquake_notify', 'last_evac_status', json_encode($lastEvac, JSON_UNESCAPED_UNICODE));
                $this->logger->info("Saved last_evac_status map.");
            } catch (\Throwable $e) {
                $this->logger->error("Failed to save last_evac_status: " . $e->getMessage());
            }
        }

        return Command::SUCCESS;
    }
}
