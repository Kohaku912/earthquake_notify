<?php
namespace OCA\EarthquakeNotify\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http;
use OCP\IRequest;

class WarningsController extends Controller {
    private $cacheFile;
    protected $appName = 'earthquake_notify';

    public function __construct(string $appName, IRequest $request) {
        parent::__construct($appName, $request);

        if (class_exists('\OC') && isset(\OC::$server) && method_exists(\OC::$server, 'getAppDataPath')) {
            try {
                $dir = \OC::$server->getAppDataPath($appName);
                $this->cacheFile = rtrim($dir, DIRECTORY_SEPARATOR) . '/jma_warnings_cache.json';
            } catch (\Throwable $e) {
                $this->cacheFile = __DIR__ . '/../../data/jma_warnings_cache.json';
            }
        } else {
            $this->cacheFile = __DIR__ . '/../../data/jma_warnings_cache.json';
        }
    }

    /**
     * GET /api/getYahooWarnings
     * Scrape Yahoo 警報トップ → 都道府県/エリア別の警報種別を集約して返す
     *
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function getYahooWarnings() {
        $cacheTtl = 60; // 秒。必要に応じて長めに
        $cachePath = dirname($this->cacheFile) . '/yahoo_warn_cache.json';
        if (file_exists($cachePath) && (time() - filemtime($cachePath) < $cacheTtl)) {
            $j = @file_get_contents($cachePath);
            if ($j !== false) {
                $d = json_decode($j, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    return new DataResponse($d);
                }
            }
        }

        $url = 'https://typhoon.yahoo.co.jp/weather/jp/warn/';
        $html = $this->fetchUrl($url, 10);
        if ($html === false) {
            return new DataResponse(['error' => 'failed_fetch_yahoo'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }

        $htmlForLoad = mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8');
        libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        if (@$doc->loadHTML($htmlForLoad) === false) {
            libxml_clear_errors();
            return new DataResponse(['error' => 'failed_parse_html'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
        libxml_clear_errors();
        $xpath = new \DOMXPath($doc);

        $dlNodes = $xpath->query("//ul[contains(@class,'warnArea_list')]//dl");
        $results = [];
        $base = 'https://typhoon.yahoo.co.jp';

        foreach ($dlNodes as $dl) {
            $dt = $xpath->query(".//dt", $dl);
            $region = $dt && $dt->length ? trim($dt->item(0)->textContent) : '';

            $liNodes = $xpath->query(".//dd//li", $dl);
            if ($liNodes === null) continue;

            foreach ($liNodes as $li) {
                $aNodeList = $xpath->query(".//a", $li);
                if (!$aNodeList || $aNodeList->length === 0) continue;
                $a = $aNodeList->item(0);

                $areaNode = $xpath->query(".//span[contains(@class,'warnArea_list_name')]", $a);
                $areaName = $areaNode && $areaNode->length ? trim($areaNode->item(0)->textContent) : '';

                $href = $a->getAttribute('href') ?? '';
                if ($href !== '' && strpos($href, 'http') !== 0) {
                    $href = rtrim($base, '/') . '/' . ltrim($href, '/');
                }

                // status node on overview (may be "発表なし" or "注意報" etc.)
                $statusNode = $xpath->query(".//span[contains(@class,'ico')]", $a);
                $statusText = '';
                $statusClass = '';
                if ($statusNode && $statusNode->length) {
                    $statusNodeItem = $statusNode->item(0);
                    $statusText = trim(preg_replace('/\s+/', ' ', $statusNodeItem->textContent));
                    $statusClass = $statusNodeItem->getAttribute('class');
                }
                $statusTextNorm = trim(preg_replace('/\s+/u', ' ', $statusText));

                $hasAnnouncement = true;
                if ($statusTextNorm === '' || mb_stripos($statusTextNorm, '発表なし') !== false) {
                    $hasAnnouncement = false;
                }

                // default display: if no announcement -> '発表なし'
                $displayText = $hasAnnouncement ? '' : '発表なし';

                // If there is an announcement, fetch the area's detail page and aggregate types (prefecture/area level)
                $aggregatedTypes = [];
                if ($hasAnnouncement && $href !== '') {
                    $detailHtml = $this->fetchUrl($href, 8);
                    if ($detailHtml !== false) {
                        $detailHtmlForLoad = mb_convert_encoding($detailHtml, 'HTML-ENTITIES', 'UTF-8');
                        $dDoc = new \DOMDocument();
                        libxml_use_internal_errors(true);
                        if (@$dDoc->loadHTML($detailHtmlForLoad) !== false) {
                            $dXpath = new \DOMXPath($dDoc);
                            // find rows under tbody, but we only need types — we will aggregate unique warning_type strings
                            $trNodes = $dXpath->query("//tbody//tr");
                            if ($trNodes !== null) {
                                foreach ($trNodes as $tr) {
                                    // status cell (class contains warnArea_table_column-04)
                                    $statusCell = $dXpath->query(".//*[contains(@class,'warnArea_table_column-04')]", $tr);
                                    if ($statusCell && $statusCell->length) {
                                        $statusCellNode = $statusCell->item(0);
                                        // find first span whose class contains 'ico' inside
                                        $ico = (new \DOMXPath($dDoc))->query(".//span[contains(@class,'ico')]", $statusCellNode);
                                        if ($ico && $ico->length) {
                                            $icoNode = $ico->item(0);
                                            // collect display parts (text and small)
                                            $textParts = [];
                                            foreach ($icoNode->childNodes as $child) {
                                                if ($child->nodeType === XML_TEXT_NODE) {
                                                    $t = trim($child->textContent);
                                                    if ($t !== '') $textParts[] = $t;
                                                } else {
                                                    $t = trim($child->textContent);
                                                    if ($t !== '') $textParts[] = $t;
                                                }
                                            }
                                            // combine and normalize
                                            $warningType = trim(preg_replace('/\s+/', ' ', implode(' ', $textParts)));
                                            // 正規化: 全角スペースなどを詰めるが、'発表なし' は明示的に除外する
                                            $warningTypeNorm = trim(str_replace("\u{3000}", ' ', $warningType));
                                            // Skip if it basically says '発表なし' (case-insensitive, allow surrounding whitespace)
                                            if ($warningTypeNorm !== '' && mb_stripos($warningTypeNorm, '発表なし') === false) {
                                                // さらに余分な空白を取り除いた表示用文字列（例: "雷 注意報" -> "雷注意報" は好みで）
                                                $warningTypeKey = trim(preg_replace('/\s+/', ' ', $warningTypeNorm));
                                                $aggregatedTypes[$warningTypeKey] = true;
                                            }
                                        }
                                        else {
                                            // fallback: raw text inside status cell
                                            $raw = trim($statusCellNode->textContent);
                                            if ($raw !== '' && mb_stripos($raw, '発表なし') === false) {
                                                // normalize whitespace and use as type
                                                $rt = trim(preg_replace('/\s+/', ' ', $raw));
                                                $aggregatedTypes[$rt] = true;
                                            }
                                        }
                                    }
                                }
                            }
                        }
                        libxml_clear_errors();
                    }
                }

                if (!empty($aggregatedTypes)) {
                    // join unique types, prefer concise Japanese labels e.g. "雷注意報"
                    $displayText = implode(', ', array_keys($aggregatedTypes));
                } elseif ($hasAnnouncement && $displayText === '') {
                    // hasAnnouncement but nothing parsed — fallback to overview text (if useful)
                    $displayText = $statusTextNorm ?: '発表あり';
                }

                // Build result — we do NOT include a link column in returned data for UI simplicity
                $results[] = [
                    'region' => $region,
                    'area' => $areaName,
                    'has_warning' => $hasAnnouncement,
                    'display' => $displayText,
                    // keep raw fields for debugging if desired (optional)
                    'status_text_raw' => $statusTextNorm,
                ];
            }
        }

        $out = ['fetched_at' => date(DATE_ATOM), 'source' => 'yahoo', 'url' => $url, 'warnings' => $results];
        $dir = dirname($cachePath);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            error_log('yahoo_warn: failed to create cache dir: ' . $dir);
        } else {
            @file_put_contents($cachePath, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }

        return new DataResponse($out);
    }

    /**
     * fetchUrl with adjustable timeout
     */
    private function fetchUrl(string $url, int $timeoutSeconds = 10) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSeconds);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Nextcloud-jma-warnings/1.0 (+https://your.domain/)');
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $res = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($res === false) {
            error_log('jma_warnings fetch error: ' . $err . ' url:' . $url);
            return false;
        }
        if ($httpCode >= 400) {
            error_log('jma_warnings fetch http code: ' . $httpCode . ' url:' . $url);
            return false;
        }
        return $res;
    }
}
