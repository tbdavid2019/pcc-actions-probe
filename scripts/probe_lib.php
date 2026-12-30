<?php
/**
 * Helper library for PCC GitHub Actions data collection & feasibility probing.
 *
 * Strictly polite & measurement-only:
 * - Never attempts to solve or bypass CAPTCHAs or WAF blocks.
 * - Replaces interactive readline() in upstream parse_list_np() with safe logging.
 * - Persists accumulated records into data/ (daily .jsonl.gz + manifest.json)
 *   for incremental resume across GitHub Actions runs.
 */

require_once __DIR__ . '/../upstream/PixStub.php';
require_once __DIR__ . '/../upstream/Parser.php';
require_once __DIR__ . '/../upstream/Entity.php';
require_once __DIR__ . '/../upstream/EntityData.php';

/**
 * Resolve default target date: most recent weekday strictly before today (Asia/Taipei).
 */
function pcc_default_business_date(?int $nowTs = null): string
{
    return pcc_recent_business_dates(1, $nowTs)[0];
}

/**
 * Return the most recent $days calendar days (Asia/Taipei), newest first.
 * When $includeToday is true, starts from today; otherwise strictly before today.
 *
 * @return string[]
 */
function pcc_recent_calendar_dates(int $days = 1, ?int $nowTs = null, bool $includeToday = false): array
{
    $days = max(1, $days);
    $tz = new DateTimeZone('Asia/Taipei');
    $dt = (new DateTimeImmutable('@' . ($nowTs ?? time())))->setTimezone($tz);
    $dates = [];
    if ($includeToday) {
        $dates[] = $dt->format('Ymd');
    }
    while (count($dates) < $days) {
        $dt = $dt->modify('-1 day');
        $dates[] = $dt->format('Ymd');
    }
    return $dates;
}

/**
 * Return the most recent $days weekdays strictly before today (Asia/Taipei), newest first.
 *
 * @return string[]
 */
function pcc_recent_business_dates(int $days = 1, ?int $nowTs = null): array
{
    $days = max(1, $days);
    $tz = new DateTimeZone('Asia/Taipei');
    $dt = (new DateTimeImmutable('@' . ($nowTs ?? time())))->setTimezone($tz);
    $dates = [];
    while (count($dates) < $days) {
        $dt = $dt->modify('-1 day');
        if (!in_array((int)$dt->format('N'), [6, 7], true)) {
            $dates[] = $dt->format('Ymd');
        }
    }
    return $dates;
}

/**
 * Convert YYYYMMDD to ROC date string expected by web.pcc.gov.tw (e.g. 115年12月23日).
 */
function pcc_roc_date_str(string $ymd): string
{
    if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/', $ymd, $m)) {
        throw new InvalidArgumentException("Invalid YYYYMMDD date: {$ymd}");
    }
    $rocYear = ((int)$m[1]) - 1911;
    return sprintf('%03d年%02d月%02d日', $rocYear, (int)$m[2], (int)$m[3]);
}

/**
 * Normalize filename key (strip trailing .xml, matching Entity::filename column).
 */
function pcc_record_key(string $filename): string
{
    return str_replace('.xml', '', $filename);
}

/**
 * Extract publish-list links from readPublish HTML.
 *
 * @return array{records: string[], skipped: int}
 */
function pcc_extract_publish_links(string $html): array
{
    if ($html === '') {
        return ['records' => [], 'skipped' => 0];
    }
    $records = Parser::parse_list($html);
    return ['records' => array_values($records), 'skipped' => 0];
}

/**
 * Non-interactive equivalent of Parser::parse_list_np() that never calls readline().
 *
 * @return array{records: string[], skipped: array<string, int>, unknown: string[]}
 */
function pcc_extract_unpublish_links(string $html): array
{
    if ($html === '') {
        return ['records' => [], 'skipped' => [], 'unknown' => []];
    }

    $doc = new DOMDocument();
    @$doc->loadHTML($html);

    $records = [];
    $skipped = [];
    $unknown = [];

    foreach ($doc->getElementsByTagName('a') as $aDom) {
        if (strpos($aDom->getAttribute('class'), 'tenderLinkUnPublish') === false) {
            continue;
        }
        $href = trim($aDom->getAttribute('href'));
        if (preg_match('#unPublish\.(tender|award|nonAward|tpRead)\.(.*)#', $href)) {
            $records[] = $href;
        } elseif (preg_match('#unPublish\.(gpa|aspam|arpam|tpAppeal)\.(.*)#', $href, $m)) {
            $cat = $m[1];
            $skipped[$cat] = ($skipped[$cat] ?? 0) + 1;
        } elseif (preg_match('#/opas/(aspam|arpam)/public/readOne(?:Aspam|Arpam)DetailNew#', $href, $m)) {
            $cat = 'opas_' . $m[1];
            $skipped[$cat] = ($skipped[$cat] ?? 0) + 1;
        } else {
            $unknown[] = $href;
        }
    }

    return [
        'records' => $records,
        'skipped' => $skipped,
        'unknown' => $unknown,
    ];
}

/**
 * Convert a raw list href into [filename, key, url, kind].
 *
 * @return array{filename: string, key: string, url: string, kind: string}
 */
function pcc_resolve_record(string $href, string $ymd): array
{
    $filename = Entity::getFilename($href);
    $url = Entity::updateUrl('', $ymd, $filename);

    if (str_ends_with($filename, '.xml')) {
        $kind = 'publish';
    } elseif (str_starts_with($filename, 'aaa-')) {
        $kind = 'unpublish_award';
    } elseif (str_starts_with($filename, 'ttd-')) {
        $kind = 'unpublish_tender';
    } elseif (str_starts_with($filename, 'anaa-')) {
        $kind = 'unpublish_non_award';
    } elseif (str_starts_with($filename, 'idpr-')) {
        $kind = 'unpublish_tp_read';
    } else {
        $kind = 'other';
    }

    return [
        'filename' => $filename,
        'key' => pcc_record_key($filename),
        'url' => $url,
        'kind' => $kind,
    ];
}

/**
 * Detect empty-shell HTML pages (matching upstream crawl-entry.php heuristic).
 */
function pcc_is_empty_shell(string $content): bool
{
    if (!preg_match_all('#>\s*(機關代碼|標案案號)\s*</td>\s*<td[^>]*>(.*?)</td>#su', $content, $matches)) {
        return false;
    }
    foreach ($matches[2] as $value) {
        if (trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '') {
            return true;
        }
    }
    return false;
}

/**
 * Classify an HTTP response from web.pcc.gov.tw without solving or bypassing blocks.
 *
 * @return array{status: string, reason: string}
 */
function pcc_classify_response(int $httpCode, string $body, string $curlError, bool $isDetail): array
{
    if ($curlError !== '') {
        return ['status' => 'network_error', 'reason' => $curlError];
    }
    if ($body === '') {
        return ['status' => 'empty', 'reason' => "HTTP {$httpCode} empty body"];
    }
    if (
        strpos($body, '為預防惡意程式針對本系統進行大量') !== false ||
        strpos($body, '/tps/validate/check') !== false
    ) {
        return ['status' => 'captcha', 'reason' => 'PCC poker captcha challenge detected'];
    }
    if (
        strpos($body, 'Web Page Blocked') !== false ||
        $httpCode === 403 ||
        $httpCode === 429
    ) {
        return ['status' => 'blocked', 'reason' => "WAF/Rate block (HTTP {$httpCode})"];
    }
    if (
        $httpCode >= 500 ||
        strpos($body, '500 Internal Server Error') !== false ||
        strpos($body, 'Internal Server Error') !== false ||
        strpos($body, 'Service Unavailable') !== false ||
        strpos($body, '502 Proxy Error') !== false
    ) {
        return ['status' => 'server_error', 'reason' => "Upstream server error (HTTP {$httpCode})"];
    }
    if (strpos($body, '</html>') === false && strpos($body, '</HTML>') === false) {
        return ['status' => 'truncated', 'reason' => 'Missing closing </html> tag'];
    }
    if ($isDetail) {
        $errorMarkers = [
            '政府電子採購網_失敗訊息畫面' => 'PCC failure screen',
            '您尚未登入或已被登出本系統' => 'Session/login error screen',
            '尚無資料' => 'No data marker',
            '錯誤訊息' => 'Error message screen',
        ];
        foreach ($errorMarkers as $needle => $label) {
            if (strpos($body, $needle) !== false) {
                return ['status' => 'error_page', 'reason' => $label];
            }
        }
        if (preg_match('#<div class="title_1">\s+公告\s+</div>#u', $body)) {
            return ['status' => 'error_page', 'reason' => 'Generic title_1=公告 error page'];
        }
        if (pcc_is_empty_shell($body)) {
            return ['status' => 'empty_shell', 'reason' => 'Empty 機關代碼/標案案號 shell page'];
        }
    }
    if ($httpCode < 200 || $httpCode >= 400) {
        return ['status' => 'http_error', 'reason' => "Unexpected HTTP {$httpCode}"];
    }

    return ['status' => 'ok', 'reason' => "HTTP {$httpCode}"];
}

/**
 * Pick a balanced queue across publish and unpublish records, skipping already-saved keys.
 *
 * @param string[] $publishLinks
 * @param string[] $unpublishLinks
 * @param array<string, mixed> $existingKeys
 * @return array<int, array{filename: string, key: string, url: string, kind: string}>
 */
function pcc_pick_pending_records(
    array $publishLinks,
    array $unpublishLinks,
    string $ymd,
    int $limit,
    array $existingKeys = []
): array {
    $pubResolved = [];
    foreach ($publishLinks as $href) {
        $item = pcc_resolve_record($href, $ymd);
        if (!isset($existingKeys[$item['key']])) {
            $pubResolved[] = $item;
        }
    }

    $unpubResolved = [];
    foreach ($unpublishLinks as $href) {
        $item = pcc_resolve_record($href, $ymd);
        if (!isset($existingKeys[$item['key']])) {
            $unpubResolved[] = $item;
        }
    }

    if ($limit <= 0) {
        return array_merge($pubResolved, $unpubResolved);
    }

    $half = (int)ceil($limit / 2);
    $pubTake = array_slice($pubResolved, 0, $half);
    $unpubTake = array_slice($unpubResolved, 0, $limit - count($pubTake));

    $sample = array_merge($pubTake, $unpubTake);
    if (count($sample) < $limit && count($pubResolved) > count($pubTake)) {
        $extra = array_slice($pubResolved, count($pubTake), $limit - count($sample));
        $sample = array_merge($sample, $extra);
    }
    if (count($sample) < $limit && count($unpubResolved) > count($unpubTake)) {
        $extra = array_slice($unpubResolved, count($unpubTake), $limit - count($sample));
        $sample = array_merge($sample, $extra);
    }

    return $sample;
}

/**
 * Generate YYYYMMDD dates from $toYmd down to $fromYmd (inclusive, newest first).
 *
 * @return string[]
 */
function pcc_date_range(string $fromYmd, string $toYmd): array
{
    if (!preg_match('/^\d{8}$/', $fromYmd) || !preg_match('/^\d{8}$/', $toYmd)) {
        throw new InvalidArgumentException("Invalid YYYYMMDD date range: {$fromYmd}..{$toYmd}");
    }
    $tz = new DateTimeZone('Asia/Taipei');
    $fromDt = DateTimeImmutable::createFromFormat('!Ymd', $fromYmd, $tz);
    $toDt = DateTimeImmutable::createFromFormat('!Ymd', $toYmd, $tz);
    if (!$fromDt || !$toDt || $fromDt > $toDt) {
        throw new InvalidArgumentException("Invalid date range: {$fromYmd}..{$toYmd}");
    }
    $dates = [];
    $cur = $toDt;
    while ($cur >= $fromDt) {
        $dates[] = $cur->format('Ymd');
        $cur = $cur->modify('-1 day');
    }
    return $dates;
}

/**
 * Normalize PCC category strings such as "<工程類>5137運動及娛樂工程" -> "工程類".
 */
function pcc_normalize_category(?string $raw): ?string
{
    if ($raw === null || trim($raw) === '') {
        return null;
    }
    if (preg_match('/(工程類|財物類|勞務類)/u', $raw, $m)) {
        return $m[1];
    }
    return trim($raw);
}

/**
 * Columns requested from OpenFun /api/listbydate (29 columns, within 30-column token limit).
 *
 * @return string[]
 */
function pcc_openfun_columns(): array
{
    return [
        '已公告資料:標的分類',
        '採購資料:標的分類',
        '決標資料:決標方式',
        '已公告資料:決標方式',
        '決標資料:底價金額',
        '決標資料:底價金額是否公開',
        '決標品項:第1品項:底價金額',
        '投標廠商:投標廠商家數',
        '投標廠商:投標廠商1:決標金額',
        '投標廠商:投標廠商2:決標金額',
        '投標廠商:投標廠商3:決標金額',
        '投標廠商:投標廠商4:決標金額',
        '投標廠商:投標廠商5:決標金額',
        '投標廠商:投標廠商6:決標金額',
        '投標廠商:投標廠商7:決標金額',
        '投標廠商:投標廠商8:決標金額',
        '投標廠商:投標廠商9:決標金額',
        '投標廠商:投標廠商10:決標金額',
        '決標品項:第1品項:得標廠商1:決標金額',
        '決標品項:第1品項:得標廠商1:評選序位或總評分',
        '決標品項:第1品項:未得標廠商1:未得標原因',
        '決標品項:第1品項:未得標廠商1:評選序位或總評分',
        '決標品項:第1品項:未得標廠商2:未得標原因',
        '決標品項:第1品項:未得標廠商2:評選序位或總評分',
        '決標品項:第1品項:未得標廠商3:未得標原因',
        '決標品項:第1品項:未得標廠商3:評選序位或總評分',
        '領投開標:截止投標',
        '招標資料:招標方式',
        '招標資料:決標方式',
    ];
}

/**
 * Extract a compact summary record from Parser::parseHTML() output.
 *
 * @return array<string, mixed>
 */
function pcc_build_summary_record(stdClass $parsed, string $ymd, string $filename, string $url): array
{
    $stat = EntityData::extractStat($parsed);

    $unitId = $parsed->{'機關資料:機關代碼'}
        ?? $parsed->{'標案內容:招標機關代碼'}
        ?? $parsed->{'標案內容:機關代碼'}
        ?? $parsed->{'無法決標公告:機關代碼'}
        ?? null;

    $unitName = $parsed->{'機關資料:機關名稱'}
        ?? $parsed->{'標案內容:招標機關名稱'}
        ?? $parsed->{'標案內容:機關名稱'}
        ?? $parsed->{'無法決標公告:機關名稱'}
        ?? $parsed->{'標案內容:刊登機關'}
        ?? $parsed->{'標案內容:提報機關'}
        ?? null;

    $jobNumber = $parsed->{'採購資料:標案案號'}
        ?? $parsed->{'已公告資料:標案案號'}
        ?? $parsed->{'標案內容:標案案號'}
        ?? $parsed->{'標案內容:案號'}
        ?? $parsed->{'無法決標公告:標案案號'}
        ?? null;

    $title = $parsed->{'採購資料:標案名稱'}
        ?? $parsed->{'已公告資料:標案名稱'}
        ?? $parsed->{'標案內容:標案名稱'}
        ?? $parsed->{'標案內容:財物名稱'}
        ?? $parsed->{'無法決標公告:標案名稱'}
        ?? null;

    $categoryRaw = $parsed->{'已公告資料:標的分類'} ?? $parsed->{'採購資料:標的分類'} ?? null;
    $awardMethod = $parsed->{'決標資料:決標方式'} ?? $parsed->{'已公告資料:決標方式'} ?? null;

    $bottomPrice = null;
    foreach (['決標資料:底價金額', '決標品項:第1品項:底價金額', '決標品項:第1品項:得標廠商1:底價金額'] as $bk) {
        if (property_exists($parsed, $bk) && ($amt = EntityData::parseAmount($parsed->{$bk})) !== null) {
            $bottomPrice = $amt;
            break;
        }
    }
    $bottomPricePublic = $parsed->{'決標資料:底價金額是否公開'} ?? null;
    $bidderCountRaw = $parsed->{'投標廠商:投標廠商家數'} ?? null;
    $bidderCount = is_numeric($bidderCountRaw) ? (int)$bidderCountRaw : null;

    $nameToId = [];
    $bidderAwardAmt = [];
    $biddersMap = [];
    foreach ($parsed as $k => $v) {
        if (!is_scalar($v) || trim((string)$v) === '') {
            continue;
        }
        $val = trim((string)$v);
        if (preg_match('#^投標廠商:(投標廠商\d+(?:\(共同投標廠商\)\d*)?):廠商名稱$#u', $k, $m)) {
            $idKey = "投標廠商:{$m[1]}:廠商代碼";
            $cid = property_exists($parsed, $idKey) ? trim((string)$parsed->{$idKey}) : '';
            if ($cid !== '') {
                $nameToId[$val] = $cid;
            }
            $amtKey = "投標廠商:{$m[1]}:決標金額";
            if (property_exists($parsed, $amtKey)) {
                $parsedAmt = EntityData::parseAmount($parsed->{$amtKey});
                if ($parsedAmt !== null && $parsedAmt > 0) {
                    $bidderAwardAmt[$val] = $parsedAmt;
                }
            }
            if (!isset($biddersMap[$val])) {
                $biddersMap[$val] = [
                    'company_id' => $cid !== '' ? $cid : null,
                    'company_name' => $val,
                    'role' => 'bidder',
                    'amount' => null,
                    'reason' => null,
                    'score' => null,
                ];
            }
        }
    }

    // Fallback to 投標廠商N:決標金額 when EntityData::extractStat left winner amount null,
    // and guard against unsplit joint tenders where every co-bidder repeats the full total.
    $winnerList = $stat['winners'];
    foreach ($winnerList as &$wRef) {
        $wn = $wRef['company_name'];
        if (($wRef['amount'] === null || $wRef['amount'] <= 0) && isset($bidderAwardAmt[$wn])) {
            $wRef['amount'] = $bidderAwardAmt[$wn];
        }
    }
    unset($wRef);
    if (count($winnerList) > 1 && ($stat['award_amount'] ?? 0) > 0) {
        $sumAmt = 0;
        $posCount = 0;
        foreach ($winnerList as $wChk) {
            if (($wChk['amount'] ?? 0) > 0) {
                $sumAmt += (int)$wChk['amount'];
                $posCount++;
            }
        }
        if ($posCount > 1 && $sumAmt > (int)round(((int)$stat['award_amount']) * 1.05)) {
            foreach ($winnerList as &$wClr) {
                $wClr['amount'] = null;
            }
            unset($wClr);
        }
    }
    $stat['winners'] = $winnerList;

    foreach ($stat['winners'] as $w) {
        $wn = $w['company_name'];
        $biddersMap[$wn] = [
            'company_id' => $w['company_id'] ?? ($nameToId[$wn] ?? null),
            'company_name' => $wn,
            'role' => 'winner',
            'amount' => $w['amount'],
            'reason' => null,
            'score' => null,
        ];
    }

    foreach ($parsed as $k => $v) {
        if (!is_scalar($v) || trim((string)$v) === '') {
            continue;
        }
        $val = trim((string)$v);
        if (preg_match('#^(決標品項:第\d+品項:未得標廠商\d+(?:\(共同投標廠商\))?):未得標廠商$#u', $k, $m)) {
            $reasonKey = "{$m[1]}:未得標原因";
            $scoreKey = "{$m[1]}:評選序位或總評分";
            $reason = property_exists($parsed, $reasonKey) ? trim((string)$parsed->{$reasonKey}) : null;
            $score = property_exists($parsed, $scoreKey) ? trim((string)$parsed->{$scoreKey}) : null;
            if (!isset($biddersMap[$val])) {
                $biddersMap[$val] = [
                    'company_id' => $nameToId[$val] ?? null,
                    'company_name' => $val,
                    'role' => 'loser',
                    'amount' => null,
                    'reason' => $reason ?: null,
                    'score' => $score ?: null,
                ];
            } elseif ($biddersMap[$val]['role'] !== 'winner') {
                $biddersMap[$val]['role'] = 'loser';
                $biddersMap[$val]['reason'] = $biddersMap[$val]['reason'] ?? ($reason ?: null);
                $biddersMap[$val]['score'] = $biddersMap[$val]['score'] ?? ($score ?: null);
            }
        }
    }

    $bidders = array_values($biddersMap);
    if ($bidderCount === null && count($bidders) > 0) {
        $bidderCount = count($bidders);
    }

    return [
        'date' => $ymd,
        'filename' => pcc_record_key($filename),
        'type' => $parsed->type ?? null,
        'category' => pcc_normalize_category($categoryRaw),
        'category_raw' => $categoryRaw,
        'award_method' => $awardMethod ? trim((string)$awardMethod) : null,
        'unit_id' => $unitId,
        'unit_name' => $unitName,
        'dept_name' => $stat['dept_name'],
        'job_number' => $jobNumber,
        'title' => $title,
        'budget_amount' => $stat['budget_amount'],
        'bottom_price' => $bottomPrice,
        'bottom_price_public' => $bottomPricePublic ? trim((string)$bottomPricePublic) : null,
        'award_amount' => $stat['award_amount'],
        'bidder_count' => $bidderCount,
        'winners' => $stat['winners'],
        'bidders' => $bidders,
        'source_url' => Entity::sourceUrl($ymd, $filename, $parsed->pkPmsMain ?? null) ?? $url,
    ];
}

/**
 * Normalize a record from OpenFun pcc-api /api/listbydate into the same summary schema.
 *
 * @param array<string, mixed> $apiRecord
 * @return array<string, mixed>
 */
function pcc_build_summary_from_api_record(array $apiRecord): array
{
    $ymd = (string)($apiRecord['date'] ?? '');
    $filename = pcc_record_key((string)($apiRecord['filename'] ?? ''));
    $brief = is_array($apiRecord['brief'] ?? null) ? $apiRecord['brief'] : [];
    $companies = is_array($brief['companies'] ?? null) ? $brief['companies'] : [];
    $detail = is_array($apiRecord['detail'] ?? null) ? $apiRecord['detail'] : [];

    // Match bidder prefix -> company_id so we can attach IDs to winners & losers
    $prefixToId = [];
    $idKeyMap = is_array($companies['id_key'] ?? null) ? $companies['id_key'] : [];
    foreach ($idKeyMap as $cid => $keys) {
        if (!is_array($keys)) {
            continue;
        }
        foreach ($keys as $k) {
            if (is_string($k) && preg_match('#^投標廠商:(投標廠商\d+(?:\(共同投標廠商\)\d*)?):廠商代碼$#u', $k, $m)) {
                $prefixToId[$m[1]] = (string)$cid;
            }
        }
    }

    $nameToId = [];
    $bidderAwardAmt = [];
    $itemAwardAmt = [];
    $winnerScoreMap = [];
    $winnerNames = [];
    $loserMeta = [];
    $allCompanyNames = [];
    $nameKeyMap = is_array($companies['name_key'] ?? null) ? $companies['name_key'] : [];
    foreach ($nameKeyMap as $cname => $keys) {
        $cnameStr = (string)$cname;
        $allCompanyNames[$cnameStr] = true;
        if (!is_array($keys)) {
            continue;
        }
        foreach ($keys as $k) {
            if (!is_string($k)) {
                continue;
            }
            if (preg_match('#^投標廠商:(投標廠商\d+(?:\(共同投標廠商\)\d*)?):廠商名稱$#u', $k, $m)) {
                if (isset($prefixToId[$m[1]])) {
                    $nameToId[$cnameStr] = $prefixToId[$m[1]];
                }
                $amt = EntityData::parseAmount($detail["投標廠商:{$m[1]}:決標金額"] ?? null);
                if ($amt !== null && $amt > 0) {
                    $bidderAwardAmt[$cnameStr] = $amt;
                }
            }
            if (preg_match('#^(決標品項:第\d+品項:得標廠商\d+(?:\(共同投標廠商\))?):得標廠商$#u', $k, $wm)) {
                $winnerNames[$cnameStr] = true;
                $itemAmt = EntityData::parseAmount($detail["{$wm[1]}:決標金額"] ?? null);
                if ($itemAmt !== null && $itemAmt > 0) {
                    $itemAwardAmt[$cnameStr] = ($itemAwardAmt[$cnameStr] ?? 0) + $itemAmt;
                }
                $wScoreRaw = $detail["{$wm[1]}:評選序位或總評分"] ?? null;
                if (!isset($winnerScoreMap[$cnameStr]) && is_scalar($wScoreRaw) && trim((string)$wScoreRaw) !== '') {
                    $winnerScoreMap[$cnameStr] = trim((string)$wScoreRaw);
                }
            } elseif (str_ends_with($k, ':得標廠商')) {
                $winnerNames[$cnameStr] = true;
            } elseif (preg_match('#^(決標品項:第1品項:未得標廠商\d+):未得標廠商$#u', $k, $lm)) {
                if (!isset($loserMeta[$cnameStr])) {
                    $reason = $detail["{$lm[1]}:未得標原因"] ?? null;
                    $score = $detail["{$lm[1]}:評選序位或總評分"] ?? null;
                    $loserMeta[$cnameStr] = [
                        'reason' => is_string($reason) && trim($reason) !== '' ? trim($reason) : null,
                        'score' => is_scalar($score) && trim((string)$score) !== '' ? trim((string)$score) : null,
                    ];
                }
            } elseif (str_ends_with($k, ':未得標廠商')) {
                if (!isset($loserMeta[$cnameStr])) {
                    $loserMeta[$cnameStr] = ['reason' => null, 'score' => null];
                }
            }
        }
    }

    $idList = is_array($companies['ids'] ?? null) ? $companies['ids'] : [];
    $nameList = is_array($companies['names'] ?? null) ? $companies['names'] : [];
    foreach ($nameList as $n) {
        if (is_string($n) && trim($n) !== '') {
            $allCompanyNames[trim($n)] = true;
        }
    }
    if (count($idList) === 1 && count($allCompanyNames) === 1) {
        $onlyName = array_key_first($allCompanyNames);
        if ($onlyName !== null && !isset($nameToId[$onlyName])) {
            $nameToId[$onlyName] = (string)$idList[0];
        }
    }

    $tenderAwardAmt = isset($apiRecord['award_amount']) && $apiRecord['award_amount'] !== null
        ? (int)$apiRecord['award_amount']
        : null;
    $firstItemAwardAmt = EntityData::parseAmount($detail['決標品項:第1品項:得標廠商1:決標金額'] ?? null);
    $singleWinnerOnly = count($winnerNames) === 1;

    // Resolve each winner's individual award amount (prefer 投標廠商N:決標金額, then sum of 決標品項:決標金額)
    $resolvedWinnerAmt = [];
    foreach (array_keys($winnerNames) as $wName) {
        $amt = $bidderAwardAmt[$wName] ?? $itemAwardAmt[$wName] ?? null;
        if ($amt === null && $singleWinnerOnly && $firstItemAwardAmt !== null && $firstItemAwardAmt > 0) {
            $amt = $firstItemAwardAmt;
        }
        $resolvedWinnerAmt[$wName] = $amt;
    }

    // Double-counting guard: if a multi-winner tender lists the full tender total on every co-bidder,
    // clear individual amounts so downstream treats it honestly as an unsplit joint award.
    if (count($winnerNames) > 1 && $tenderAwardAmt !== null && $tenderAwardAmt > 0) {
        $sumAmt = 0;
        $posCount = 0;
        foreach ($resolvedWinnerAmt as $amtVal) {
            if ($amtVal !== null && $amtVal > 0) {
                $sumAmt += $amtVal;
                $posCount++;
            }
        }
        if (
            ($posCount > 1 && $sumAmt > (int)round($tenderAwardAmt * 1.05))
            || ($posCount === 1 && $sumAmt >= $tenderAwardAmt)
        ) {
            foreach (array_keys($resolvedWinnerAmt) as $wName) {
                $resolvedWinnerAmt[$wName] = null;
            }
        }
    }

    $winners = [];
    $bidders = [];
    foreach (array_keys($allCompanyNames) as $cname) {
        $cid = $nameToId[$cname] ?? null;
        if (isset($winnerNames[$cname])) {
            $wAmt = $resolvedWinnerAmt[$cname] ?? null;
            $wScore = $winnerScoreMap[$cname] ?? null;
            $wEntry = [
                'company_id' => $cid,
                'company_name' => $cname,
                'amount' => $wAmt,
            ];
            $winners[] = $wEntry;
            $bidders[] = [
                'company_id' => $cid,
                'company_name' => $cname,
                'role' => 'winner',
                'amount' => $wAmt,
                'reason' => null,
                'score' => $wScore,
            ];
        } elseif (isset($loserMeta[$cname])) {
            $bidders[] = [
                'company_id' => $cid,
                'company_name' => $cname,
                'role' => 'loser',
                'amount' => null,
                'reason' => $loserMeta[$cname]['reason'],
                'score' => $loserMeta[$cname]['score'],
            ];
        } else {
            $bidders[] = [
                'company_id' => $cid,
                'company_name' => $cname,
                'role' => 'bidder',
                'amount' => null,
                'reason' => null,
                'score' => null,
            ];
        }
    }

    $categoryRaw = $detail['已公告資料:標的分類'] ?? $detail['採購資料:標的分類'] ?? ($brief['category'] ?? null);
    $categoryRawStr = is_string($categoryRaw) && trim($categoryRaw) !== '' ? trim($categoryRaw) : null;
    $awardMethod = $detail['決標資料:決標方式'] ?? $detail['已公告資料:決標方式'] ?? $detail['招標資料:決標方式'] ?? null;
    $awardMethodStr = is_string($awardMethod) && trim($awardMethod) !== '' ? trim($awardMethod) : null;
    $tenderMethod = $detail['招標資料:招標方式'] ?? null;
    $tenderMethodStr = is_string($tenderMethod) && trim($tenderMethod) !== '' ? trim($tenderMethod) : null;
    $deadline = $detail['領投開標:截止投標'] ?? null;
    $deadlineStr = is_string($deadline) && trim($deadline) !== '' ? trim($deadline) : null;

    $bottomPrice = EntityData::parseAmount($detail['決標資料:底價金額'] ?? null)
        ?? EntityData::parseAmount($detail['決標品項:第1品項:底價金額'] ?? null);
    $bottomPricePublic = $detail['決標資料:底價金額是否公開'] ?? null;
    $bidderCountRaw = $detail['投標廠商:投標廠商家數'] ?? null;
    $bidderCount = is_numeric($bidderCountRaw) ? (int)$bidderCountRaw : (count($bidders) > 0 ? count($bidders) : null);

    return [
        'date' => $ymd,
        'filename' => $filename,
        'type' => $brief['type'] ?? null,
        'category' => pcc_normalize_category($categoryRawStr),
        'category_raw' => $categoryRawStr,
        'tender_method' => $tenderMethodStr,
        'award_method' => $awardMethodStr,
        'deadline' => $deadlineStr,
        'unit_id' => $apiRecord['unit_id'] ?? null,
        'unit_name' => $apiRecord['unit_name'] ?? null,
        'dept_name' => $apiRecord['dept_name'] ?? null,
        'job_number' => $apiRecord['job_number'] ?? null,
        'title' => $brief['title'] ?? null,
        'budget_amount' => isset($apiRecord['budget_amount']) && $apiRecord['budget_amount'] !== null ? (int)$apiRecord['budget_amount'] : null,
        'bottom_price' => $bottomPrice,
        'bottom_price_public' => is_string($bottomPricePublic) && trim($bottomPricePublic) !== '' ? trim($bottomPricePublic) : null,
        'award_amount' => isset($apiRecord['award_amount']) && $apiRecord['award_amount'] !== null ? (int)$apiRecord['award_amount'] : null,
        'bidder_count' => $bidderCount,
        'winners' => $winners,
        'bidders' => $bidders,
        'source_url' => $apiRecord['source_url'] ?? Entity::sourceUrl($ymd, $filename),
    ];
}

/**
 * Atomically write arbitrary bytes to disk.
 */
function pcc_atomic_write(string $path, string $bytes): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $tmp = $path . '.tmp.' . getmypid();
    if (file_put_contents($tmp, $bytes) === false) {
        throw new RuntimeException("Failed writing temporary file: {$tmp}");
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException("Failed renaming {$tmp} -> {$path}");
    }
}

/**
 * Load accumulated daily tender summaries from a .jsonl.gz file, keyed by filename.
 *
 * @return array<string, array<string, mixed>>
 */
function pcc_load_tenders_jsonl_gz(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return [];
    }
    $decoded = @gzdecode($raw);
    if ($decoded === false) {
        return [];
    }

    $records = [];
    foreach (explode("\n", $decoded) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $row = json_decode($line, true);
        if (is_array($row) && !empty($row['filename'])) {
            $records[(string)$row['filename']] = $row;
        }
    }
    return $records;
}

/**
 * Persist accumulated tender summaries deterministically as .jsonl.gz.
 *
 * @param array<string, array<string, mixed>> $recordsByKey
 */
function pcc_save_tenders_jsonl_gz(string $path, array $recordsByKey): void
{
    ksort($recordsByKey, SORT_STRING);
    $lines = [];
    foreach ($recordsByKey as $row) {
        $lines[] = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $payload = $lines ? (implode("\n", $lines) . "\n") : '';
    $gz = gzencode($payload, 6);
    if ($gz === false) {
        throw new RuntimeException("Failed to gzip tender JSONL for {$path}");
    }
    pcc_atomic_write($path, $gz);
}

/**
 * Load a saved daily list snapshot (.json.gz), or null if missing/unreadable.
 *
 * @return array<string, mixed>|null
 */
function pcc_load_json_gz(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return null;
    }
    $decoded = @gzdecode($raw);
    if ($decoded === false) {
        return null;
    }
    $data = json_decode($decoded, true);
    return is_array($data) ? $data : null;
}

/**
 * Save daily list snapshot (.json.gz) only when content changed, returning true if written.
 *
 * @param array<string, mixed> $payload
 */
function pcc_save_list_snapshot_if_changed(string $path, array $payload): bool
{
    $existing = pcc_load_json_gz($path);
    if ($existing !== null) {
        $samePub = ($existing['publish'] ?? null) === ($payload['publish'] ?? null);
        $sameUnpub = ($existing['unpublish'] ?? null) === ($payload['unpublish'] ?? null);
        $sameSkip = ($existing['skipped_unpublish'] ?? null) === ($payload['skipped_unpublish'] ?? null);
        $sameUnk = ($existing['unknown_unpublish'] ?? null) === ($payload['unknown_unpublish'] ?? null);
        if ($samePub && $sameUnpub && $sameSkip && $sameUnk) {
            return false;
        }
    }

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $gz = gzencode($json, 6);
    if ($gz === false) {
        throw new RuntimeException("Failed to gzip list snapshot for {$path}");
    }
    pcc_atomic_write($path, $gz);
    return true;
}

/**
 * Update data/manifest.json with latest per-date accumulation stats.
 * Writes only when date entries or totals actually changed, so clean runs cause no git diff.
 *
 * @param array<string, array<string, mixed>> $dateUpdates
 * @return array{written: bool, manifest: array<string, mixed>}
 */
function pcc_update_manifest(string $manifestPath, array $dateUpdates, array $runMeta): array
{
    $existing = [];
    if (is_file($manifestPath)) {
        $decoded = json_decode((string)file_get_contents($manifestPath), true);
        if (is_array($decoded)) {
            $existing = $decoded;
        }
    }

    $dates = is_array($existing['dates'] ?? null) ? $existing['dates'] : [];
    $changed = false;

    foreach ($dateUpdates as $ymd => $entry) {
        $prev = $dates[$ymd] ?? null;
        if ($prev !== $entry) {
            $dates[$ymd] = $entry;
            $changed = true;
        }
    }

    if (!$changed && is_file($manifestPath)) {
        return ['written' => false, 'manifest' => $existing];
    }

    krsort($dates, SORT_STRING);
    $totalParsed = 0;
    $totalListed = 0;
    foreach ($dates as $entry) {
        $totalParsed += (int)($entry['parsed_count'] ?? 0);
        $totalListed += (int)($entry['list_total'] ?? 0);
    }

    $dateKeys = array_keys($dates);
    $manifest = [
        'schema_version' => 1,
        'source' => 'https://web.pcc.gov.tw/',
        'updated_at' => $runMeta['finished_at'] ?? date('c'),
        'latest_date' => $dateKeys[0] ?? null,
        'oldest_date' => $dateKeys ? $dateKeys[count($dateKeys) - 1] : null,
        'total_dates' => count($dates),
        'total_listed_records' => $totalListed,
        'total_parsed_records' => $totalParsed,
        'last_run' => $runMeta,
        'dates' => $dates,
    ];

    $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    pcc_atomic_write($manifestPath, $encoded);
    return ['written' => true, 'manifest' => $manifest];
}

/**
 * Subset of <= 3 OpenFun API columns permitted without an API token.
 *
 * @return string[]
 */
function pcc_openfun_columns_public(): array
{
    return [
        '已公告資料:標的分類',
        '決標資料:決標方式',
        '決標資料:底價金額',
    ];
}

/**
 * Fetch and cache Taiwan public holidays / weekends from TaiwanCalendar CDN for a given year.
 *
 * @return array<string, string> Map of YYYYMMDD => holiday description
 */
function pcc_load_taiwan_holidays(string $year, string $dataDir, bool $allowNetwork = true): array
{
    if (!preg_match('/^\d{4}$/', $year)) {
        return [];
    }
    $cacheFile = rtrim($dataDir, '/') . "/holidays/{$year}.json";
    if (is_file($cacheFile)) {
        $cached = json_decode((string)file_get_contents($cacheFile), true);
        if (is_array($cached)) {
            return $cached;
        }
    }
    if (!$allowNetwork) {
        return [];
    }

    $url = "https://cdn.jsdelivr.net/gh/ruyut/TaiwanCalendar/data/{$year}.json";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_USERAGENT => 'pcc-actions-probe/1.0',
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if (!is_string($body) || $code !== 200) {
        return [];
    }
    $rows = json_decode($body, true);
    if (!is_array($rows)) {
        return [];
    }

    $map = [];
    foreach ($rows as $row) {
        if (!is_array($row) || empty($row['isHoliday']) || empty($row['date'])) {
            continue;
        }
        $ymd = preg_replace('/\D/', '', (string)$row['date']);
        if (strlen($ymd) === 8) {
            $desc = trim((string)($row['description'] ?? ''));
            $map[$ymd] = $desc !== '' ? $desc : '例假日';
        }
    }
    ksort($map, SORT_STRING);
    pcc_atomic_write($cacheFile, json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
    return $map;
}

function pcc_normalize_company_base(string $name): string
{
    $cleaned = preg_replace('/\s*(?:\([^)]*\)|（[^）]*）)\s*$/u', '', trim($name));
    return trim((string)$cleaned);
}

function pcc_name_lookup_key(string $name): string
{
    $base = pcc_normalize_company_base($name);
    $base = str_replace('台', '臺', $base);
    return preg_replace('/\s+/u', '', $base) ?? $base;
}

function pcc_extract_company_branch_head(string $baseName): ?string
{
    if (preg_match('/^(.+?(?:股份有限公司|有限公司))(.+)$/u', $baseName, $m)) {
        return trim($m[1]);
    }
    return null;
}

/**
 * Prepare fast lookup tables for listed companies (byTaxId, affiliatedByTaxId) and their head office names.
 *
 * @param array<string, mixed> $listedPayload
 * @return array<string, mixed>
 */
function pcc_prepare_listed_lookup(array $listedPayload): array
{
    $byTaxId = is_array($listedPayload['byTaxId'] ?? null) ? $listedPayload['byTaxId'] : [];
    $affByTaxId = is_array($listedPayload['affiliatedByTaxId'] ?? null) ? $listedPayload['affiliatedByTaxId'] : [];

    $byName = [];
    foreach ($byTaxId as $entry) {
        if (!is_array($entry) || empty($entry['name'])) {
            continue;
        }
        $rawName = trim((string)$entry['name']);
        $byName[$rawName] = $entry;
        $normKey = pcc_name_lookup_key($rawName);
        if ($normKey !== '') {
            $byName[$normKey] = $entry;
        }
    }

    $affByName = [];
    foreach ($affByTaxId as $entry) {
        if (!is_array($entry) || empty($entry['name'])) {
            continue;
        }
        $rawName = trim((string)$entry['name']);
        $affByName[$rawName] = $entry;
        $normKey = pcc_name_lookup_key($rawName);
        if ($normKey !== '') {
            $affByName[$normKey] = $entry;
        }
    }

    return [
        'byTaxId' => $byTaxId,
        'byName' => $byName,
        'affiliatedByTaxId' => $affByTaxId,
        'affiliatedByName' => $affByName,
    ];
}

/**
 * Resolve a tender winner against direct TWSE/TPEx companies, branch offices (分公司/營運處), and corporate subsidiaries.
 *
 * @return array<string, mixed>
 */
function pcc_match_listed_winner(?string $taxId, string $companyName, array $lookup): array
{
    $cleanId = '';
    $digits = preg_replace('/\D/', '', (string)$taxId);
    if ($digits !== '' && strlen($digits) <= 8) {
        $cleanId = str_pad($digits, 8, '0', STR_PAD_LEFT);
    }

    $baseName = pcc_normalize_company_base($companyName);
    $normBase = pcc_name_lookup_key($baseName);
    $branchHead = pcc_extract_company_branch_head($baseName);
    $normBranchHead = $branchHead !== null ? pcc_name_lookup_key($branchHead) : null;

    $byTaxId = $lookup['byTaxId'] ?? [];
    $byName = $lookup['byName'] ?? [];
    $affByTaxId = $lookup['affiliatedByTaxId'] ?? [];
    $affByName = $lookup['affiliatedByName'] ?? [];

    $direct = null;
    $matchType = null;
    if ($cleanId !== '' && isset($byTaxId[$cleanId])) {
        $direct = $byTaxId[$cleanId];
        $matchType = 'direct';
    } elseif ($baseName !== '' && isset($byName[$baseName])) {
        $direct = $byName[$baseName];
        $matchType = 'direct';
    } elseif ($normBase !== '' && isset($byName[$normBase])) {
        $direct = $byName[$normBase];
        $matchType = 'direct';
    } elseif ($branchHead !== null && isset($byName[$branchHead])) {
        $direct = $byName[$branchHead];
        $matchType = 'branch';
    } elseif ($normBranchHead !== null && isset($byName[$normBranchHead])) {
        $direct = $byName[$normBranchHead];
        $matchType = 'branch';
    }

    if (is_array($direct)) {
        return [
            'is_listed' => true,
            'is_listed_group' => true,
            'listed_match_type' => $matchType,
            'stock_code' => $direct['code'] ?? null,
            'stock_market' => $direct['market'] ?? null,
            'stock_symbol' => $direct['symbol'] ?? null,
            'stock_alias' => $direct['alias'] ?? null,
            'registered_name' => $direct['name'] ?? null,
            'parent_listed' => $matchType === 'branch' ? [[
                'tax_id' => $direct['tax_id'] ?? null,
                'code' => $direct['code'] ?? null,
                'market' => $direct['market'] ?? null,
                'symbol' => $direct['symbol'] ?? null,
                'alias' => $direct['alias'] ?? null,
                'name' => $direct['name'] ?? null,
            ]] : [],
            'network_url' => $direct['webUrl'] ?? ('https://taiwan-company-network.david888.com/graph?company=' . rawurlencode((string)($direct['name'] ?? $baseName))),
        ];
    }

    $aff = null;
    if ($cleanId !== '' && isset($affByTaxId[$cleanId])) {
        $aff = $affByTaxId[$cleanId];
    } elseif ($baseName !== '' && isset($affByName[$baseName])) {
        $aff = $affByName[$baseName];
    } elseif ($normBase !== '' && isset($affByName[$normBase])) {
        $aff = $affByName[$normBase];
    } elseif ($branchHead !== null && isset($affByName[$branchHead])) {
        $aff = $affByName[$branchHead];
    } elseif ($normBranchHead !== null && isset($affByName[$normBranchHead])) {
        $aff = $affByName[$normBranchHead];
    }

    if (is_array($aff) && !empty($aff['parents']) && is_array($aff['parents'])) {
        $primaryParent = $aff['parents'][0];
        return [
            'is_listed' => false,
            'is_listed_group' => true,
            'listed_match_type' => 'subsidiary',
            'stock_code' => $primaryParent['code'] ?? null,
            'stock_market' => $primaryParent['market'] ?? null,
            'stock_symbol' => $primaryParent['symbol'] ?? null,
            'stock_alias' => $primaryParent['alias'] ?? null,
            'registered_name' => $aff['name'] ?? $baseName,
            'parent_listed' => $aff['parents'],
            'network_url' => $aff['webUrl'] ?? ('https://taiwan-company-network.david888.com/graph?company=' . rawurlencode((string)($aff['name'] ?? $baseName))),
        ];
    }

    return [
        'is_listed' => false,
        'is_listed_group' => false,
        'listed_match_type' => null,
        'stock_code' => null,
        'stock_market' => null,
        'stock_symbol' => null,
        'stock_alias' => null,
        'registered_name' => $baseName !== '' ? $baseName : null,
        'parent_listed' => [],
        'network_url' => $baseName !== '' ? ('https://taiwan-company-network.david888.com/graph?company=' . rawurlencode($baseName)) : null,
    ];
}


