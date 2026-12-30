<?php
/**
 * PCC Incremental Collector & Feasibility Probe
 *
 * Fetches daily publish/unpublish lists and missing tender detail pages from
 * web.pcc.gov.tw, parses them standalone with upstream Parser.php + EntityData.php,
 * and accumulates results into:
 *   - data/lists/YYYY/YYYYMMDD.json.gz
 *   - data/tenders/YYYY/YYYYMMDD.jsonl.gz
 *   - data/manifest.json
 *
 * Usage:
 *   php scripts/probe.php [--date=YYYYMMDD] [--days=1] [--limit=50]
 *                         [--sleep-ms=2000] [--max-consecutive-stops=5]
 *                         [--max-minutes=25] [--data-dir=data]
 *                         [--out=probe-report.json] [--summary=probe-summary.md]
 */

require_once __DIR__ . '/probe_lib.php';

date_default_timezone_set('Asia/Taipei');
ini_set('memory_limit', '512M');

$options = getopt('', [
    'date::',
    'from::',
    'to::',
    'days::',
    'limit::',
    'sleep-ms::',
    'max-consecutive-stops::',
    'max-minutes::',
    'data-dir::',
    'source::',
    'refresh',
    'include-today::',
    'skip-lists',
    'out::',
    'summary::',
]);

$envOrNull = static function (string $name): ?string {
    $v = getenv($name);
    if ($v === false) {
        return null;
    }
    $v = trim($v);
    return $v === '' ? null : $v;
};

$rawDate = trim((string)($options['date'] ?? $envOrNull('PROBE_DATE') ?? ''));
$fromDate = trim((string)($options['from'] ?? $envOrNull('PROBE_FROM') ?? ''));
$toDate = trim((string)($options['to'] ?? $envOrNull('PROBE_TO') ?? ''));
$days = max(1, (int)($options['days'] ?? $envOrNull('PROBE_DAYS') ?? 4));
$includeTodayRaw = $options['include-today'] ?? $envOrNull('PROBE_INCLUDE_TODAY');
$includeToday = $includeTodayRaw === null
    ? true
    : !in_array(strtolower((string)$includeTodayRaw), ['0', 'false', 'no'], true);

if ($fromDate !== '' || $toDate !== '') {
    $resolvedFrom = $fromDate !== '' ? $fromDate : $toDate;
    $resolvedTo = $toDate !== '' ? $toDate : pcc_default_business_date();
    $targetDates = pcc_date_range($resolvedFrom, $resolvedTo);
} elseif ($rawDate !== '') {
    $targetDates = [$rawDate];
} else {
    $targetDates = pcc_recent_calendar_dates($days, null, $includeToday);
}

$limit = max(0, (int)($options['limit'] ?? $envOrNull('PROBE_LIMIT') ?? 50));
$sleepMs = max(500, (int)($options['sleep-ms'] ?? $envOrNull('PROBE_SLEEP_MS') ?? 2000));
$maxConsecutiveStops = max(1, (int)($options['max-consecutive-stops'] ?? $envOrNull('PROBE_MAX_STOPS') ?? 5));
$maxMinutes = max(1, (int)($options['max-minutes'] ?? $envOrNull('PROBE_MAX_MINUTES') ?? 25));
$dataDir = rtrim((string)($options['data-dir'] ?? $envOrNull('PCC_DATA_DIR') ?? 'data'), '/');
$outPath = (string)($options['out'] ?? 'probe-report.json');
$summaryPath = (string)($options['summary'] ?? 'probe-summary.md');

$proxyUrl = trim((string)($envOrNull('PCC_PROXY_URL') ?? ''));
$openfunToken = trim((string)($envOrNull('OPENFUN_API_TOKEN') ?? ''));
$sourceMode = strtolower(trim((string)($options['source'] ?? $envOrNull('PCC_SOURCE') ?? 'auto')));
if (!in_array($sourceMode, ['auto', 'direct', 'openfun'], true)) {
    throw new InvalidArgumentException("Invalid source mode: {$sourceMode}");
}
$useOpenFun = ($sourceMode === 'openfun') || ($sourceMode === 'auto' && $openfunToken !== '');
$refresh = array_key_exists('refresh', $options) || in_array(strtolower((string)($envOrNull('PCC_REFRESH') ?? '')), ['1', 'true', 'yes'], true);
$skipListsEnv = in_array(strtolower((string)($envOrNull('PCC_SKIP_LISTS') ?? '')), ['1', 'true', 'yes'], true);
$skipLists = array_key_exists('skip-lists', $options) || $skipListsEnv || ($useOpenFun && ($proxyUrl === '' || count($targetDates) > 14));
$userAgent = trim((string)($envOrNull('FETCH_USER_AGENT') ?? 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:132.0) Gecko/20100101 Firefox/132.0'));

/**
 * Perform a polite HTTP GET request using cURL (no curl_close for PHP 8.5+ compatibility).
 *
 * @return array{http_code: int, body: string, error: string, elapsed_ms: int, final_url: string}
 */
function pcc_http_get(string $url, string $userAgent, string $proxyUrl, ?string $referer = null, int $timeout = 30, array $extraHeaders = []): array
{
    $ch = curl_init($url);
    $headers = [
        'User-Agent: ' . $userAgent,
        'Accept: text/html,application/xhtml+xml,application/xml,application/json;q=0.9,*/*;q=0.8',
        'Accept-Language: zh-TW,zh;q=0.9,en-US;q=0.5,en;q=0.3',
    ];
    if ($referer !== null) {
        $headers[] = 'Referer: ' . $referer;
    }
    foreach ($extraHeaders as $h) {
        $headers[] = $h;
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_ENCODING => '',
    ]);

    if ($proxyUrl !== '') {
        curl_setopt($ch, CURLOPT_PROXY, $proxyUrl);
    }

    $start = microtime(true);
    $body = curl_exec($ch);
    $elapsedMs = (int)round((microtime(true) - $start) * 1000);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $finalUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $err = $body === false ? curl_error($ch) : '';

    return [
        'http_code' => $httpCode,
        'body' => is_string($body) ? $body : '',
        'error' => $err,
        'elapsed_ms' => $elapsedMs,
        'final_url' => $finalUrl,
    ];
}

/**
 * Fetch runner egress region metadata (country/org) without exposing full IP.
 *
 * @return array<string, mixed>
 */
function pcc_detect_egress(string $proxyUrl): array
{
    $res = pcc_http_get('https://ipinfo.io/json', 'pcc-actions-probe/1.0', $proxyUrl, null, 8);
    if ($res['http_code'] !== 200 || $res['body'] === '') {
        return ['available' => false, 'error' => $res['error'] ?: "HTTP {$res['http_code']}"];
    }
    $data = json_decode($res['body'], true);
    if (!is_array($data)) {
        return ['available' => false, 'error' => 'Invalid JSON'];
    }
    $maskedIp = null;
    if (!empty($data['ip']) && is_string($data['ip'])) {
        $parts = explode('.', $data['ip']);
        $maskedIp = count($parts) === 4 ? "{$parts[0]}.{$parts[1]}.x.x" : 'masked';
    }
    return [
        'available' => true,
        'ip_masked' => $maskedIp,
        'country' => $data['country'] ?? null,
        'region' => $data['region'] ?? null,
        'city' => $data['city'] ?? null,
        'org' => $data['org'] ?? null,
    ];
}

$runStartTs = time();
$deadlineTs = $runStartTs + ($maxMinutes * 60) - 45;
$startedAt = date('c');
$egress = pcc_detect_egress($proxyUrl);

fwrite(
    STDERR,
    sprintf(
        "[pcc] dates=%s, limit=%s, sleep_ms=%d, max_minutes=%d, proxy=%s, data_dir=%s\n",
        implode(',', $targetDates),
        $limit === 0 ? 'all' : (string)$limit,
        $sleepMs,
        $maxMinutes,
        $proxyUrl !== '' ? 'configured' : 'direct',
        $dataDir
    )
);
fwrite(STDERR, "[pcc] egress=" . json_encode($egress, JSON_UNESCAPED_UNICODE) . "\n");

$counts = [
    'attempted' => 0,
    'ok' => 0,
    'parse_ok' => 0,
    'parse_error' => 0,
    'captcha' => 0,
    'blocked' => 0,
    'empty_shell' => 0,
    'error_page' => 0,
    'server_error' => 0,
    'network_error' => 0,
    'empty' => 0,
    'truncated' => 0,
    'http_error' => 0,
    'newly_saved' => 0,
    'skipped_existing' => 0,
];

$bytesStats = [
    'html_raw_sum' => 0,
    'html_gz_sum' => 0,
    'full_json_raw_sum' => 0,
    'full_json_gz_sum' => 0,
    'summary_json_raw_sum' => 0,
    'latency_ms_sum' => 0,
];

$listResultsByDate = [];
$dateManifestUpdates = [];
$totalDayRecordsAllDates = 0;
$totalPendingAllDates = 0;
$consecutiveStops = 0;
$stoppedEarly = false;
$stopReason = null;
$sampleSummaries = [];
$parseErrors = [];
$detailLog = [];
$remainingBudget = $limit > 0 ? $limit : PHP_INT_MAX;
$referer = 'https://web.pcc.gov.tw/prkms/prms-viewDailyTenderListClient.do?root=tps';

// Phase 1: Fetch and save daily lists for target dates (skip live list fetches during bulk OpenFun backfill)
$dayStates = [];

foreach ($targetDates as $ymd) {
    $year = substr($ymd, 0, 4);
    $rocDate = pcc_roc_date_str($ymd);
    $listFile = "{$dataDir}/lists/{$year}/{$ymd}.json.gz";
    $tenderFile = "{$dataDir}/tenders/{$year}/{$ymd}.jsonl.gz";

    $listTargets = [
        'publish' => 'https://web.pcc.gov.tw/prkms/tender/common/noticeDate/readPublish?dateStr=' . urlencode($rocDate),
        'unpublish' => 'https://web.pcc.gov.tw/prkms/tender/common/noticeDate/readUnPublish?dateStr=' . urlencode($rocDate),
    ];

    $publishLinks = [];
    $unpublishLinks = [];
    $skippedUnpublish = [];
    $unknownUnpublish = [];
    $dayListResults = [];
    $listFetchHealthy = false;

    if (!$skipLists) {
        foreach ($listTargets as $key => $url) {
            fwrite(STDERR, "[pcc] {$ymd} fetching {$key} list: {$url}\n");
            $res = pcc_http_get($url, $userAgent, $proxyUrl, null, 45);
            $cls = pcc_classify_response($res['http_code'], $res['body'], $res['error'], false);
            $gzBytes = $res['body'] !== '' ? strlen(gzencode($res['body'])) : 0;

            $extractedCount = 0;
            if ($cls['status'] === 'ok') {
                $listFetchHealthy = true;
                if ($key === 'publish') {
                    $parsed = pcc_extract_publish_links($res['body']);
                    $publishLinks = $parsed['records'];
                    $extractedCount = count($publishLinks);
                } else {
                    $parsed = pcc_extract_unpublish_links($res['body']);
                    $unpublishLinks = $parsed['records'];
                    $extractedCount = count($unpublishLinks);
                    $skippedUnpublish = $parsed['skipped'];
                    $unknownUnpublish = $parsed['unknown'];
                }
            }

            $dayListResults[$key] = [
                'url' => $url,
                'http_code' => $res['http_code'],
                'status' => $cls['status'],
                'reason' => $cls['reason'],
                'elapsed_ms' => $res['elapsed_ms'],
                'raw_bytes' => strlen($res['body']),
                'gz_bytes' => $gzBytes,
                'record_count' => $extractedCount,
                'skipped_unpublish' => $skippedUnpublish,
                'unknown_unpublish_count' => count($unknownUnpublish),
            ];

            usleep(1000 * 1000);
        }
    } else {
        $dayListResults['publish'] = ['url' => $listTargets['publish'], 'http_code' => 0, 'status' => 'skipped', 'reason' => 'Bulk OpenFun mode', 'elapsed_ms' => 0, 'raw_bytes' => 0, 'gz_bytes' => 0, 'record_count' => 0];
        $dayListResults['unpublish'] = ['url' => $listTargets['unpublish'], 'http_code' => 0, 'status' => 'skipped', 'reason' => 'Bulk OpenFun mode', 'elapsed_ms' => 0, 'raw_bytes' => 0, 'gz_bytes' => 0, 'record_count' => 0];
    }

    if (!$listFetchHealthy) {
        $cachedList = pcc_load_json_gz($listFile);
        if (is_array($cachedList)) {
            $publishLinks = $cachedList['publish'] ?? [];
            $unpublishLinks = $cachedList['unpublish'] ?? [];
            $skippedUnpublish = $cachedList['skipped_unpublish'] ?? [];
            $unknownUnpublish = $cachedList['unknown_unpublish'] ?? [];
            if ($skipLists) {
                $dayListResults['publish']['record_count'] = count($publishLinks);
                $dayListResults['unpublish']['record_count'] = count($unpublishLinks);
            } else {
                fwrite(STDERR, "[pcc] {$ymd} using cached list snapshot ({$listFile})\n");
            }
        }
    } elseif (!empty($publishLinks) || !empty($unpublishLinks)) {
        pcc_save_list_snapshot_if_changed($listFile, [
            'date' => $ymd,
            'roc_date' => $rocDate,
            'publish' => $publishLinks,
            'unpublish' => $unpublishLinks,
            'skipped_unpublish' => $skippedUnpublish,
            'unknown_unpublish' => $unknownUnpublish,
        ]);
    }

    $listResultsByDate[$ymd] = $dayListResults;
    $dayTotal = count($publishLinks) + count($unpublishLinks);
    $totalDayRecordsAllDates += $dayTotal;

    $existingTenders = pcc_load_tenders_jsonl_gz($tenderFile);
    $counts['skipped_existing'] += count($existingTenders);

    $pendingAll = pcc_pick_pending_records($publishLinks, $unpublishLinks, $ymd, 0, $existingTenders);
    $totalPendingAllDates += count($pendingAll);

    if ($dayTotal > 0 || count($existingTenders) > 0) {
        $dateManifestUpdates[$ymd] = [
            'roc_date' => $rocDate,
            'list_publish_count' => count($publishLinks),
            'list_unpublish_count' => count($unpublishLinks),
            'list_total' => $dayTotal,
            'parsed_count' => count($existingTenders),
            'complete' => $dayTotal > 0 && count($existingTenders) >= $dayTotal,
            'list_file' => is_file($listFile) ? $listFile : null,
            'data_file' => is_file($tenderFile) ? $tenderFile : null,
        ];
    }

    $dayStates[$ymd] = [
        'ymd' => $ymd,
        'roc_date' => $rocDate,
        'list_file' => $listFile,
        'tender_file' => $tenderFile,
        'list_healthy' => $listFetchHealthy,
        'publish_links' => $publishLinks,
        'unpublish_links' => $unpublishLinks,
        'day_total' => $dayTotal,
        'existing_tenders' => $existingTenders,
        'pending_all' => $pendingAll,
    ];
}

// Phase 2: Enrich tender details, prioritizing dates with fewest parsed records first
$detailDateOrder = array_keys($dayStates);
usort($detailDateOrder, static function (string $a, string $b) use ($dayStates): int {
    $cmp = count($dayStates[$a]['existing_tenders']) <=> count($dayStates[$b]['existing_tenders']);
    return $cmp !== 0 ? $cmp : strcmp($b, $a);
});

$openfunColumnsQuery = '';
foreach (pcc_openfun_columns() as $col) {
    $openfunColumnsQuery .= '&' . rawurlencode('columns[]') . '=' . rawurlencode($col);
}
$openfunPublicQuery = '';
foreach (pcc_openfun_columns_public() as $col) {
    $openfunPublicQuery .= '&' . rawurlencode('columns[]') . '=' . rawurlencode($col);
}

$emptyDatesFile = "{$dataDir}/empty_dates.json";
$emptyDatesMap = [];
if (is_file($emptyDatesFile)) {
    $decodedEmpty = json_decode((string)file_get_contents($emptyDatesFile), true);
    if (is_array($decodedEmpty)) {
        $emptyDatesMap = $decodedEmpty;
    }
}
$emptyDatesDirty = false;

$isMultiDayRange = count($targetDates) > 10;
$holidayMap = [];
if ($useOpenFun && $isMultiDayRange && !$refresh) {
    $yearsNeeded = [];
    foreach ($targetDates as $d) {
        $yearsNeeded[substr($d, 0, 4)] = true;
    }
    foreach (array_keys($yearsNeeded) as $yr) {
        $holidayMap += pcc_load_taiwan_holidays($yr, $dataDir, true);
    }
    if (count($holidayMap) > 0) {
        fwrite(STDERR, "[pcc] Loaded " . count($holidayMap) . " Taiwan calendar holiday/weekend entries\n");
    }
}

foreach ($detailDateOrder as $ymd) {
    if ($stoppedEarly || (!$useOpenFun && $remainingBudget <= 0)) {
        break;
    }
    if (time() >= $deadlineTs) {
        $stoppedEarly = true;
        $stopReason = "Stopped gracefully before {$maxMinutes}-minute time budget";
        fwrite(STDERR, "[pcc] {$stopReason}\n");
        break;
    }

    $state = &$dayStates[$ymd];
    $dayTotal = $state['day_total'];
    $tenderFile = $state['tender_file'];
    $listFile = $state['list_file'];
    $existingTenders = $state['existing_tenders'];
    $pendingAll = $state['pending_all'];
    $dayNewlySaved = 0;
    $dayUpdated = false;

    $todayYmd = date('Ymd');
    $isToday = ($ymd === $todayYmd);
    $recentRefreshCutoff = date('Ymd', strtotime('-2 days'));
    $emptyCacheCutoff = date('Ymd', strtotime('-5 days'));
    $isRecentWindow = ($ymd >= $recentRefreshCutoff);
    $weekdayNum = (int)date('N', strtotime($ymd));
    $alreadyKnownEmpty = !$refresh && !$isRecentWindow && isset($emptyDatesMap[$ymd]);

    $shouldFetchOpenFun = $useOpenFun && !$alreadyKnownEmpty && (
        $refresh ||
        $isRecentWindow ||
        ($dayTotal > 0 ? count($pendingAll) > 0 : (!$state['list_healthy'] && count($existingTenders) === 0))
    );

    if ($shouldFetchOpenFun && $isMultiDayRange && !$refresh && ($weekdayNum >= 6 || isset($holidayMap[$ymd])) && count($existingTenders) === 0) {
        $emptyDatesMap[$ymd] = $holidayMap[$ymd] ?? 'weekend';
        $emptyDatesDirty = true;
        $shouldFetchOpenFun = false;
    }

    $openfunFetchedOk = false;

    if ($shouldFetchOpenFun) {
        $useTokenForCall = ($openfunToken !== '');
        $apiRes = ['http_code' => 0, 'body' => '', 'error' => '', 'elapsed_ms' => 0];
        $apiDecoded = null;

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $queryCols = $useTokenForCall ? $openfunColumnsQuery : $openfunPublicQuery;
            $apiUrl = 'https://pcc-api.openfun.app/api/listbydate?date=' . urlencode($ymd) . $queryCols;
            $apiHeaders = $useTokenForCall ? ['Authorization: Bearer ' . $openfunToken] : [];
            fwrite(STDERR, "[pcc] {$ymd} fetching OpenFun listbydate API" . ($useTokenForCall ? '' : ' [public-3col]') . ($attempt > 0 ? " (retry {$attempt})" : '') . "\n");
            $apiRes = pcc_http_get($apiUrl, $userAgent, '', null, 90, $apiHeaders);
            $counts['attempted']++;
            $bytesStats['latency_ms_sum'] += $apiRes['elapsed_ms'];

            if ($apiRes['http_code'] === 200 && $apiRes['body'] !== '') {
                $decoded = json_decode($apiRes['body'], true);
                if (is_array($decoded) && is_array($decoded['records'] ?? null)) {
                    $apiDecoded = $decoded;
                    break;
                }
            }

            if ($apiRes['http_code'] === 429) {
                // Transient rate limit: back off while preserving $openfunToken (never silently downgrade to 3-col!)
                $waitSec = 15 * ($attempt + 1);
                if (time() + $waitSec >= $deadlineTs) {
                    break;
                }
                fwrite(STDERR, "[pcc] {$ymd} OpenFun HTTP 429 rate-limited, keeping token and backing off {$waitSec}s...\n");
                sleep($waitSec);
                continue;
            }

            if (in_array($apiRes['http_code'], [401, 403], true)) {
                if ($useTokenForCall) {
                    fwrite(STDERR, "[pcc] {$ymd} token call got HTTP {$apiRes['http_code']} (auth rejected), switching to public 3-col OpenFun endpoint...\n");
                    $useTokenForCall = false;
                    $openfunToken = '';
                    usleep(800 * 1000);
                    continue;
                }
                $waitSec = 10 * ($attempt + 1);
                if (time() + $waitSec >= $deadlineTs) {
                    break;
                }
                fwrite(STDERR, "[pcc] {$ymd} OpenFun HTTP {$apiRes['http_code']}, backing off {$waitSec}s...\n");
                sleep($waitSec);
                continue;
            }
            break;
        }

        if (is_array($apiDecoded)) {
            $openfunFetchedOk = true;
            $counts['ok']++;
            $consecutiveStops = 0;
            $records = $apiDecoded['records'];
            if (count($records) > 0 && isset($emptyDatesMap[$ymd])) {
                unset($emptyDatesMap[$ymd]);
                $emptyDatesDirty = true;
            }
            if ($ymd < $emptyCacheCutoff && count($records) === 0 && count($existingTenders) === 0) {
                $emptyDatesMap[$ymd] = 'empty_api';
                $emptyDatesDirty = true;
            }
            $needsMultiEnrich = [];
            foreach ($records as $apiRec) {
                if (!is_array($apiRec) || empty($apiRec['filename'])) {
                    continue;
                }
                $summary = pcc_build_summary_from_api_record($apiRec);
                $k = $summary['filename'];
                $prev = $existingTenders[$k] ?? null;

                // Downgrade protection: never overwrite richer existing records with stripped 3-col public data
                if (!$useTokenForCall && is_array($prev)) {
                    $prevHasRich = ($prev['tender_method'] ?? null) !== null
                        || ($prev['deadline'] ?? null) !== null
                        || ($prev['bidder_count'] ?? null) !== null;
                    if (!$prevHasRich && is_array($prev['winners'] ?? null)) {
                        foreach ($prev['winners'] as $pw) {
                            if (($pw['amount'] ?? 0) > 0) {
                                $prevHasRich = true;
                                break;
                            }
                        }
                    }
                    if ($prevHasRich) {
                        $counts['parse_ok']++;
                        continue;
                    }
                }

                if ($prev === null) {
                    $dayNewlySaved++;
                    $counts['newly_saved']++;
                    $dayUpdated = true;
                } elseif ($prev !== $summary) {
                    $dayUpdated = true;
                }
                $existingTenders[$k] = $summary;
                $counts['parse_ok']++;
                $bytesStats['summary_json_raw_sum'] += strlen(json_encode($summary, JSON_UNESCAPED_UNICODE));
                if (count($sampleSummaries) < 8) {
                    $sampleSummaries[] = $summary;
                }

                // Queue multi-winner awards with missing per-winner amounts (e.g. >10 bidders or joint-bid co-bidders)
                if (
                    $useTokenForCall
                    && in_array((string)($summary['type'] ?? ''), ['決標公告', '更正決標公告'], true)
                    && is_array($summary['winners'] ?? null)
                    && count($summary['winners']) > 1
                    && ($summary['award_amount'] ?? 0) > 0
                    && !empty($summary['unit_id'])
                    && !empty($summary['job_number'])
                ) {
                    $missingAmt = false;
                    foreach ($summary['winners'] as $sw) {
                        if (($sw['amount'] ?? null) === null) {
                            $missingAmt = true;
                            break;
                        }
                    }
                    if ($missingAmt && count($needsMultiEnrich) < 15) {
                        $needsMultiEnrich[] = $k;
                    }
                }
            }

            // Targeted /api/tender enrichment for multi-winner awards hitting >10 bidder slots or (共同投標廠商)N keys
            foreach ($needsMultiEnrich as $enrichKey) {
                if (time() >= $deadlineTs) {
                    break;
                }
                $target = $existingTenders[$enrichKey] ?? null;
                if (!is_array($target)) {
                    continue;
                }
                $tUrl = 'https://pcc-api.openfun.app/api/tender?unit_id='
                    . rawurlencode((string)$target['unit_id'])
                    . '&job_number=' . rawurlencode((string)$target['job_number']);
                $tRes = pcc_http_get($tUrl, $userAgent, '', null, 25, []);
                if ($tRes['http_code'] === 200 && $tRes['body'] !== '') {
                    $tData = json_decode($tRes['body'], true);
                    foreach (($tData['records'] ?? []) as $tr) {
                        if (!is_array($tr)) {
                            continue;
                        }
                        if (pcc_record_key((string)($tr['filename'] ?? '')) === $enrichKey) {
                            $tr['unit_id'] = $tr['unit_id'] ?? $target['unit_id'];
                            $tr['unit_name'] = $tr['unit_name'] ?? $target['unit_name'];
                            $tr['dept_name'] = $tr['dept_name'] ?? $target['dept_name'];
                            $tr['job_number'] = $tr['job_number'] ?? $target['job_number'];
                            $tr['budget_amount'] = $tr['budget_amount'] ?? $target['budget_amount'];
                            $tr['award_amount'] = $tr['award_amount'] ?? $target['award_amount'];
                            $tr['source_url'] = $tr['source_url'] ?? $target['source_url'];
                            $enriched = pcc_build_summary_from_api_record($tr);
                            if ($enriched !== $target) {
                                $existingTenders[$enrichKey] = $enriched;
                                $dayUpdated = true;
                            }
                            break;
                        }
                    }
                }
                usleep(350 * 1000);
            }

            fwrite(STDERR, "[pcc] {$ymd} OpenFun API returned " . count($records) . " records (multi-enriched: " . count($needsMultiEnrich) . ", {$apiRes['elapsed_ms']}ms)\n");
            if (count($detailDateOrder) > 1) {
                usleep(max(2500, min(5000, $sleepMs)) * 1000);
            }
        } else {
            if ($apiRes['http_code'] === 429 || $apiRes['http_code'] === 403) {
                $counts['blocked']++;
                $consecutiveStops++;
            } else {
                $counts['http_error']++;
            }
            fwrite(STDERR, "[pcc] {$ymd} OpenFun API failed (HTTP {$apiRes['http_code']}): {$apiRes['error']}\n");
            if ($consecutiveStops >= 3) {
                $stoppedEarly = true;
                $stopReason = "Stopped early after {$consecutiveStops} consecutive OpenFun API blocks/429s";
                fwrite(STDERR, "[pcc] {$stopReason}\n");
            }
        }
    } elseif (!$useOpenFun && count($pendingAll) > 0) {
        $queue = $remainingBudget === PHP_INT_MAX
            ? $pendingAll
            : pcc_pick_pending_records($state['publish_links'], $state['unpublish_links'], $ymd, $remainingBudget, $existingTenders);

        foreach ($queue as $idx => $item) {
            if ($consecutiveStops >= $maxConsecutiveStops) {
                $stoppedEarly = true;
                $stopReason = "Stopped early after {$consecutiveStops} consecutive captcha/blocked responses";
                fwrite(STDERR, "[pcc] {$stopReason}\n");
                break;
            }
            if (time() >= $deadlineTs) {
                $stoppedEarly = true;
                $stopReason = "Stopped gracefully before {$maxMinutes}-minute time budget";
                fwrite(STDERR, "[pcc] {$stopReason}\n");
                break;
            }

            $counts['attempted']++;
            if ($remainingBudget !== PHP_INT_MAX) {
                $remainingBudget--;
            }

            $res = pcc_http_get($item['url'], $userAgent, $proxyUrl, $referer, 30);
            $cls = pcc_classify_response($res['http_code'], $res['body'], $res['error'], true);
            $status = $cls['status'];

            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $bytesStats['latency_ms_sum'] += $res['elapsed_ms'];

            if (in_array($status, ['captcha', 'blocked'], true)) {
                $consecutiveStops++;
            } else {
                $consecutiveStops = 0;
            }

            $entryLog = [
                'date' => $ymd,
                'index' => $idx + 1,
                'filename' => $item['filename'],
                'kind' => $item['kind'],
                'http_code' => $res['http_code'],
                'status' => $status,
                'reason' => $cls['reason'],
                'elapsed_ms' => $res['elapsed_ms'],
                'raw_bytes' => strlen($res['body']),
            ];

            if ($status === 'ok') {
                $rawBytes = strlen($res['body']);
                $gzBytes = strlen(gzencode($res['body']));
                $bytesStats['html_raw_sum'] += $rawBytes;
                $bytesStats['html_gz_sum'] += $gzBytes;

                try {
                    $parsed = Parser::parseHTML($res['body'], $item['url']);
                    $summary = pcc_build_summary_record($parsed, $ymd, $item['filename'], $item['url']);

                    $fullJson = json_encode($parsed, JSON_UNESCAPED_UNICODE);
                    $summaryJson = json_encode($summary, JSON_UNESCAPED_UNICODE);

                    $bytesStats['full_json_raw_sum'] += strlen($fullJson);
                    $bytesStats['full_json_gz_sum'] += strlen(gzencode($fullJson));
                    $bytesStats['summary_json_raw_sum'] += strlen($summaryJson);

                    $existingTenders[$summary['filename']] = $summary;
                    $dayNewlySaved++;
                    $counts['newly_saved']++;
                    $counts['parse_ok']++;

                    $entryLog['parse_status'] = 'ok';
                    $entryLog['type'] = $parsed->type ?? null;
                    $entryLog['summary_bytes'] = strlen($summaryJson);

                    if (count($sampleSummaries) < 8) {
                        $sampleSummaries[] = $summary;
                    }
                } catch (Throwable $e) {
                    $counts['parse_error']++;
                    $entryLog['parse_status'] = 'error';
                    $entryLog['parse_error'] = $e->getMessage();
                    if (count($parseErrors) < 10) {
                        $parseErrors[] = [
                            'date' => $ymd,
                            'filename' => $item['filename'],
                            'url' => $item['url'],
                            'error' => $e->getMessage(),
                        ];
                    }
                }
            }

            $detailLog[] = $entryLog;
            fwrite(
                STDERR,
                sprintf(
                    "[pcc] %s %d/%d %s (%s) -> %s (%s) %dms\n",
                    $ymd,
                    $idx + 1,
                    count($queue),
                    $item['filename'],
                    $item['kind'],
                    $status,
                    $cls['reason'],
                    $res['elapsed_ms']
                )
            );

            if ($idx + 1 < count($queue)) {
                usleep($sleepMs * 1000);
            }
        }
    }

    if ($dayNewlySaved > 0 || $dayUpdated) {
        pcc_save_tenders_jsonl_gz($tenderFile, $existingTenders);
        fwrite(STDERR, "[pcc] {$ymd} saved {$dayNewlySaved} new / updated records (total in file: " . count($existingTenders) . ") -> {$tenderFile}\n");
    }

    if ($dayTotal > 0 || count($existingTenders) > 0) {
        $isComplete = $dayTotal > 0
            ? count($existingTenders) >= $dayTotal
            : ($useOpenFun && !$isToday && ($openfunFetchedOk || count($existingTenders) > 0));
        $dateManifestUpdates[$ymd] = [
            'roc_date' => $state['roc_date'],
            'list_publish_count' => count($state['publish_links']),
            'list_unpublish_count' => count($state['unpublish_links']),
            'list_total' => $dayTotal,
            'parsed_count' => count($existingTenders),
            'complete' => $isComplete,
            'list_file' => is_file($listFile) ? $listFile : null,
            'data_file' => is_file($tenderFile) ? $tenderFile : null,
        ];
    }
}
unset($state);
if ($emptyDatesDirty) {
    ksort($emptyDatesMap);
    @mkdir(dirname($emptyDatesFile), 0777, true);
    file_put_contents($emptyDatesFile, json_encode($emptyDatesMap, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
}

$attempted = $counts['attempted'];
$okCount = $counts['ok'];
$parseOkCount = $counts['parse_ok'];
$successRate = $attempted > 0 ? round(($okCount / $attempted) * 100, 1) : 0.0;
$captchaRate = $attempted > 0 ? round(($counts['captcha'] / $attempted) * 100, 1) : 0.0;
$blockedRate = $attempted > 0 ? round(($counts['blocked'] / $attempted) * 100, 1) : 0.0;
$avgLatencyMs = $attempted > 0 ? (int)round($bytesStats['latency_ms_sum'] / $attempted) : 0;

$avgHtmlGz = $okCount > 0 ? (int)round($bytesStats['html_gz_sum'] / $okCount) : 0;
$avgFullJsonGz = $parseOkCount > 0 ? (int)round($bytesStats['full_json_gz_sum'] / $parseOkCount) : 0;
$avgSummaryRaw = $parseOkCount > 0 ? (int)round($bytesStats['summary_json_raw_sum'] / $parseOkCount) : 0;
$estBatchSummaryGzPerRecord = $avgSummaryRaw > 0 ? (int)round($avgSummaryRaw * 0.28) : 0;

$primaryYmd = $targetDates[0];
$primaryList = $listResultsByDate[$primaryYmd] ?? [];
$primaryDayCount = (int)($primaryList['publish']['record_count'] ?? 0) + (int)($primaryList['unpublish']['record_count'] ?? 0);

$projections = [
    'primary_date_records' => $primaryDayCount,
    'avg_html_gz_bytes' => $avgHtmlGz,
    'avg_full_json_gz_bytes' => $avgFullJsonGz,
    'avg_summary_json_raw_bytes' => $avgSummaryRaw,
    'est_daily_html_gz_mb' => round(($avgHtmlGz * $primaryDayCount) / (1024 * 1024), 2),
    'est_daily_full_json_gz_mb' => round(($avgFullJsonGz * $primaryDayCount) / (1024 * 1024), 2),
    'est_daily_summary_jsonl_gz_mb' => round(($estBatchSummaryGzPerRecord * $primaryDayCount) / (1024 * 1024), 2),
    'est_yearly_summary_jsonl_gz_mb' => round(($estBatchSummaryGzPerRecord * $primaryDayCount * 250) / (1024 * 1024), 1),
    'est_daily_crawl_minutes_single_thread' => round(($primaryDayCount * (($sleepMs + $avgLatencyMs) / 1000)) / 60, 1),
];

$anyListOk = false;
foreach ($listResultsByDate as $lr) {
    if (($lr['publish']['status'] ?? '') === 'ok' || ($lr['unpublish']['status'] ?? '') === 'ok') {
        $anyListOk = true;
        break;
    }
}

if ($useOpenFun) {
    $verdict = ($okCount > 0 && $counts['blocked'] === 0 && $counts['http_error'] === 0 && !$stoppedEarly)
        ? 'OPENFUN_API_COMPLETE'
        : ($attempted === 0 ? 'ALREADY_COMPLETE' : 'OPENFUN_API_PARTIAL');
    $verdictText = $verdict === 'OPENFUN_API_COMPLETE'
        ? '已透過 OpenFun PCC-API (`listbydate`) 完整同步目標日期標案摘要至 data/。'
        : ($verdict === 'ALREADY_COMPLETE'
            ? '目標日期的標案摘要已全部累積完成，無待補筆數。'
            : 'OpenFun PCC-API 同步部分成功或提前中止（已將進度存入 data/，重跑即可續補）。');
} elseif (!$anyListOk && !$skipLists) {
    $verdict = 'BLOCKED_AT_LIST';
    $verdictText = '列表頁即遭封鎖或無法存取：GitHub Actions 直連不可行，需改用台灣 Proxy、Self-hosted Runner，或改走 OpenFun PCC-API。';
} elseif (!$skipLists && $totalDayRecordsAllDates === 0) {
    $verdict = 'NO_RECORDS_FOR_DATE';
    $verdictText = '列表頁可存取，但目標日期查無標案（可能為台灣國定假日、週末或尚未公告）。';
} elseif ($attempted === 0 && $totalPendingAllDates === 0) {
    $verdict = 'ALREADY_COMPLETE';
    $verdictText = '目標日期的列表與標案摘要已全部累積完成，無待補筆數。';
} elseif ($successRate >= 85.0 && $counts['captcha'] === 0 && $counts['blocked'] === 0) {
    $verdict = 'DIRECT_VIABLE';
    $verdictText = '直連可行！列表與抽樣詳細頁皆無觸發封鎖或驗證碼，已成功將解析後摘要寫入 data/ 並可持續增量累積。';
} elseif ($successRate >= 50.0) {
    $verdict = 'PARTIAL_CHALLENGE';
    $verdictText = '部分成功（已將成功筆數存進 data/），但有觸發驗證碼或封鎖；若要每天補齊全日 4,000+ 筆，建議於 Secrets 設定 OPENFUN_API_TOKEN 或台灣 Proxy。';
} else {
    $verdict = 'BLOCKED_AT_DETAIL';
    $verdictText = '詳細頁大量遭封鎖或觸發驗證碼：建議於 Secrets 設定 OPENFUN_API_TOKEN（`listbydate` 一次補齊）或台灣 Proxy。';
}

$finishedAt = date('c');
$manifestResult = pcc_update_manifest("{$dataDir}/manifest.json", $dateManifestUpdates, [
    'finished_at' => $finishedAt,
    'verdict' => $verdict,
    'source_mode' => $useOpenFun ? 'openfun_api' : 'direct_web_pcc',
    'php_version' => PHP_VERSION,
    'proxy_mode' => $proxyUrl !== '' ? 'proxy' : 'direct',
    'egress_country' => $egress['country'] ?? null,
    'newly_saved' => $counts['newly_saved'],
]);

$report = [
    'started_at' => $startedAt,
    'finished_at' => $finishedAt,
    'php_version' => PHP_VERSION,
    'config' => [
        'target_dates' => $targetDates,
        'source_mode' => $useOpenFun ? 'openfun_api' : 'direct_web_pcc',
        'refresh' => $refresh,
        'skip_lists' => $skipLists,
        'sample_limit' => $limit,
        'sleep_ms' => $sleepMs,
        'max_consecutive_stops' => $maxConsecutiveStops,
        'max_minutes' => $maxMinutes,
        'data_dir' => $dataDir,
        'proxy_mode' => $proxyUrl !== '' ? 'proxy' : 'direct',
        'user_agent' => $userAgent,
    ],
    'egress' => $egress,
    'lists' => $listResultsByDate,
    'details' => [
        'counts' => $counts,
        'success_rate_pct' => $successRate,
        'captcha_rate_pct' => $captchaRate,
        'blocked_rate_pct' => $blockedRate,
        'avg_latency_ms' => $avgLatencyMs,
        'stopped_early' => $stoppedEarly,
        'stop_reason' => $stopReason,
        'parse_errors' => $parseErrors,
        'sample_summaries' => $sampleSummaries,
        'log' => count($detailLog) > 100 ? array_slice($detailLog, 0, 100) : $detailLog,
    ],
    'projections' => $projections,
    'manifest_summary' => [
        'written' => $manifestResult['written'],
        'total_dates' => $manifestResult['manifest']['total_dates'] ?? 0,
        'total_listed_records' => $manifestResult['manifest']['total_listed_records'] ?? 0,
        'total_parsed_records' => $manifestResult['manifest']['total_parsed_records'] ?? 0,
    ],
    'verdict' => [
        'code' => $verdict,
        'message' => $verdictText,
    ],
];

file_put_contents($outPath, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");

$egressLabel = ($egress['available'] ?? false)
    ? sprintf('%s / %s (%s)', $egress['country'] ?? '?', $egress['region'] ?? '?', $egress['org'] ?? '?')
    : '未知';

$datesLabel = count($targetDates) <= 5
    ? implode(', ', $targetDates)
    : ($targetDates[count($targetDates) - 1] . '..' . $targetDates[0] . ' (' . count($targetDates) . ' 天)');

$md = [];
$md[] = "# PCC GitHub Actions 資料累積與實測報告（{$datesLabel}）";
$md[] = '';
$md[] = "**結論：`{$verdict}`** — {$verdictText}";
$md[] = '';
$md[] = '## 執行環境';
$md[] = '- PHP 版本：`' . PHP_VERSION . '`';
$md[] = '- 來源模式：`' . ($useOpenFun ? 'OpenFun PCC-API (listbydate + columns[])' : 'Direct 直連 web.pcc.gov.tw') . '`';
$md[] = "- 目標區間：`{$datesLabel}`" . ($refresh ? '（`--refresh` 重整）' : '');
$md[] = '- 連線模式：`' . ($proxyUrl !== '' ? 'Proxy' : 'Direct 直連') . '`';
$md[] = "- Runner 出口：`{$egressLabel}`";
$md[] = '- 寫入上限：`' . ($limit === 0 ? '無上限（受時間預算保護）' : "{$limit} 筆") . "`，間隔 `{$sleepMs} ms`";
$md[] = '';
$md[] = '## 1. 每日列表與累積進度（顯示最近 20 個有資料日）';
$md[] = '| 日期 | 刊登狀態 / 筆數 | 不刊登狀態 / 筆數 | 列表合計 | `data/` 已累積 |';
$md[] = '|---|---|---|---:|---:|';
$shownRows = 0;
foreach ($listResultsByDate as $ymd => $lr) {
    $p = $lr['publish'];
    $u = $lr['unpublish'];
    $dm = $dateManifestUpdates[$ymd] ?? null;
    $parsedCount = $dm ? $dm['parsed_count'] : 0;
    if (count($targetDates) > 10 && $parsedCount === 0 && ($p['record_count'] + $u['record_count']) === 0) {
        continue;
    }
    if ($shownRows >= 20) {
        break;
    }
    $shownRows++;
    $md[] = sprintf(
        '| `%s` | `%s` / %d | `%s` / %d | %d | %d |',
        $ymd,
        $p['status'],
        $p['record_count'],
        $u['status'],
        $u['record_count'],
        ($p['record_count'] + $u['record_count']),
        $parsedCount
    );
}
$md[] = '';
$md[] = '## 2. 本次標案詳細頁抓取與解析';
$md[] = '| 指標 | 數值 |';
$md[] = '|---|---:|';
$md[] = "| 實際嘗試筆數 | {$attempted}（跳過已存 {$counts['skipped_existing']} 筆） |";
$md[] = "| 成功取得 HTML（`ok`） | {$okCount}（**{$successRate}%**） |";
$md[] = "| 新增寫入 `data/` 筆數 | **{$counts['newly_saved']}**（失敗 {$counts['parse_error']}） |";
$md[] = "| 觸發驗證碼（`captcha`） | {$counts['captcha']}（{$captchaRate}%） |";
$md[] = "| 遭封鎖（`blocked`） | {$counts['blocked']}（{$blockedRate}%） |";
$md[] = "| 空殼頁 / 錯誤頁 / 5xx | {$counts['empty_shell']} / {$counts['error_page']} / {$counts['server_error']} |";
$md[] = "| 平均回應耗時 | {$avgLatencyMs} ms |";
$md[] = '| 目前 `data/manifest.json` 累積總筆數 | ' . ($manifestResult['manifest']['total_parsed_records'] ?? 0) . ' 筆（跨 ' . ($manifestResult['manifest']['total_dates'] ?? 0) . ' 天） |';
if ($stoppedEarly) {
    $md[] = "| 提前中止 | 是（{$stopReason}） |";
}
$md[] = '';
$md[] = '## 3. 依實測大小推估（基準日 ' . number_format($primaryDayCount) . ' 筆）';
$md[] = '| 推估項目 | 數值 |';
$md[] = '|---|---:|';
$md[] = "| 單日原始 HTML（gzip） | ~{$projections['est_daily_html_gz_mb']} MB / 天 |";
$md[] = "| 單日完整 JSON（gzip） | ~{$projections['est_daily_full_json_gz_mb']} MB / 天 |";
$md[] = "| 單日精簡摘要 JSONL（gzip 預估） | ~{$projections['est_daily_summary_jsonl_gz_mb']} MB / 天 |";
$md[] = "| 每年精簡摘要（250 工作日） | ~{$projections['est_yearly_summary_jsonl_gz_mb']} MB / 年 |";
$md[] = "| 單線程完整抓完單日預估耗時 | ~{$projections['est_daily_crawl_minutes_single_thread']} 分鐘 |";

if (!empty($sampleSummaries)) {
    $md[] = '';
    $md[] = '## 4. 新增寫入 `data/` 抽樣驗證（前 ' . count($sampleSummaries) . ' 筆）';
    $md[] = '| 日期 | 類型 | 機關 | 標案名稱 | 預算金額 | 決標金額 | 得標廠商數 |';
    $md[] = '|---|---|---|---|---:|---:|---:|';
    foreach ($sampleSummaries as $s) {
        $title = str_replace('|', '｜', (string)($s['title'] ?? ''));
        if (mb_strlen($title) > 40) {
            $title = mb_substr($title, 0, 40) . '…';
        }
        $unit = str_replace('|', '｜', (string)($s['unit_name'] ?? ''));
        $budget = $s['budget_amount'] !== null ? number_format((int)$s['budget_amount']) : '-';
        $award = $s['award_amount'] !== null ? number_format((int)$s['award_amount']) : '-';
        $md[] = sprintf(
            '| `%s` | %s | %s | %s | %s | %s | %d |',
            $s['date'],
            $s['type'] ?? '-',
            $unit ?: '-',
            $title ?: '-',
            $budget,
            $award,
            count($s['winners'] ?? [])
        );
    }
}

$summaryText = implode("\n", $md) . "\n";
file_put_contents($summaryPath, $summaryText);

echo $summaryText;
