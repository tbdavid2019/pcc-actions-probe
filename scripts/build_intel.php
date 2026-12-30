<?php
/**
 * Build per-company win-rate & competitive intelligence static shards from data/tenders/.
 * Uses low-memory bucketed aggregation (10 shard passes) so full-year+ datasets run safely under 512MB RAM.
 *
 * Output under data/intel/:
 *   - summary.json        : dataset coverage & build metadata
 *   - search_index.json   : compact array for instant name/tax-ID search & leaderboard
 *   - open_tenders.json.gz: latest open solicitations excluding closed awards
 *   - by_id/<prefix>.json : 100 tax-ID prefix shards (00..99) + other.json
 *
 * Usage:
 *   php scripts/build_intel.php [--data-dir=data]
 */

require_once __DIR__ . '/probe_lib.php';

date_default_timezone_set('Asia/Taipei');
ini_set('memory_limit', '8G');

$options = getopt('', ['data-dir::']);
$dataDir = rtrim((string)($options['data-dir'] ?? (getenv('PCC_DATA_DIR') ?: 'data')), '/');
$tendersRoot = "{$dataDir}/tenders";
$intelRoot = "{$dataDir}/intel";
$byIdRoot = "{$intelRoot}/by_id";

function pcc_intel_shard(string $companyKey): string
{
    if (preg_match('/^(\d{2})\d{6}$/', $companyKey, $m)) {
        return $m[1];
    }
    return 'other';
}

function pcc_intel_bucket(string $shard): int
{
    if ($shard === 'other') {
        return 24;
    }
    return min(24, intdiv((int)$shard, 4));
}

function pcc_intel_company_key(?string $cid, string $cname): string
{
    $cid = trim((string)$cid);
    if ($cid !== '' && preg_match('/^\d{8}$/', $cid)) {
        return $cid;
    }
    return 'NAME:' . trim($cname);
}

function pcc_is_solicitation_type(string $type): bool
{
    if ($type === '' || mb_strpos($type, '決標') !== false || mb_strpos($type, '拒絕往來') !== false) {
        return false;
    }
    foreach (['招標', '公開取得', '公開徵求', '公開閱覽', '財物變賣', '財物出租'] as $kw) {
        if (mb_strpos($type, $kw) !== false) {
            return true;
        }
    }
    return false;
}

$files = glob("{$tendersRoot}/*/*.jsonl.gz") ?: [];
sort($files, SORT_STRING);

$recentFileCutoff = max(0, count($files) - 25);

// Step 1: Load and deduplicate competitive award tenders by (unit_id, job_number), keeping latest notice
// Only retain solicitations from the most recent ~25 files to bound memory.
$dedupedAwards = [];
$dedupedAwardRev = [];
$solicitationMap = [];
$closedKeys = [];
$dailyNoticeStats = [];
$totalRecords = 0;
$datesSeen = [];

foreach ($files as $fileIdx => $file) {
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') {
        continue;
    }
    $decoded = @gzdecode($raw);
    if ($decoded === false) {
        continue;
    }
    $collectSolicitations = ($fileIdx >= $recentFileCutoff);

    foreach (explode("\n", $decoded) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $row = json_decode($line, true);
        if (!is_array($row)) {
            continue;
        }
        $totalRecords++;
        $ymd = (string)($row['date'] ?? '');
        $type = (string)($row['type'] ?? '');
        if ($ymd !== '') {
            $datesSeen[$ymd] = true;
            if (!isset($dailyNoticeStats[$ymd])) {
                $dailyNoticeStats[$ymd] = ['tot' => 0, 'sol' => 0, 'fail' => 0];
            }
            $dailyNoticeStats[$ymd]['tot']++;
        }
        $unitId = trim((string)($row['unit_id'] ?? ''));
        $jobNum = trim((string)($row['job_number'] ?? ''));
        $dedupKey = ($unitId !== '' && $jobNum !== '')
            ? "{$unitId}|{$jobNum}"
            : "{$ymd}|" . ($row['filename'] ?? uniqid('', true));

        if (in_array($type, ['決標公告', '更正決標公告', '無法決標公告', '更正無法決標公告'], true)) {
            if (!isset($closedKeys[$dedupKey]) || strcmp($ymd, $closedKeys[$dedupKey]) > 0) {
                $closedKeys[$dedupKey] = $ymd;
            }
            if ($ymd !== '' && in_array($type, ['無法決標公告', '更正無法決標公告'], true)) {
                $dailyNoticeStats[$ymd]['fail']++;
            }
        } elseif (pcc_is_solicitation_type($type)) {
            if ($ymd !== '') {
                $dailyNoticeStats[$ymd]['sol']++;
            }
            if ($collectSolicitations) {
                if (!isset($solicitationMap[$dedupKey]) || strcmp($ymd, (string)$solicitationMap[$dedupKey]['date']) >= 0) {
                    $solicitationMap[$dedupKey] = $row;
                }
            }
        }

        if (!in_array($type, ['決標公告', '更正決標公告'], true)) {
            continue;
        }

        $fn = (string)($row['filename'] ?? '');
        $revNum = 0;
        if (preg_match('/^BDM-(\d+)-(\d+)$/', $fn, $bm)) {
            $revNum = (int)$bm[1];
            $baseNoticeId = $bm[2];
        } elseif (preg_match('/^aaa-(\d+)$/', $fn, $am)) {
            $revNum = ($type === '更正決標公告') ? 2 : 1;
            $baseNoticeId = 'aaa-' . $am[1];
        } else {
            $baseNoticeId = $fn !== '' ? $fn : uniqid('', true);
        }
        $awardDedupKey = ($unitId !== '' && $jobNum !== '')
            ? "{$unitId}|{$jobNum}|{$baseNoticeId}"
            : "{$ymd}|{$baseNoticeId}";

        if (!isset($dedupedAwards[$awardDedupKey])) {
            $dedupedAwards[$awardDedupKey] = $row;
            $dedupedAwardRev[$awardDedupKey] = $revNum;
        } else {
            $dateCmp = strcmp($ymd, (string)$dedupedAwards[$awardDedupKey]['date']);
            $prevRev = $dedupedAwardRev[$awardDedupKey] ?? 0;
            if ($dateCmp > 0 || ($dateCmp === 0 && $revNum >= $prevRev)) {
                $dedupedAwards[$awardDedupKey] = $row;
                $dedupedAwardRev[$awardDedupKey] = $revNum;
            }
        }
    }
}

$dateKeys = array_keys($datesSeen);
sort($dateKeys, SORT_STRING);
$openDatesWindow = array_slice($dateKeys, -14);
$openDateSet = array_flip($openDatesWindow);

$openTenders = [];
foreach ($solicitationMap as $dedupKey => $row) {
    $ymd = (string)($row['date'] ?? '');
    if (!isset($openDateSet[$ymd])) {
        continue;
    }
    if (isset($closedKeys[$dedupKey]) && strcmp($closedKeys[$dedupKey], $ymd) >= 0) {
        continue;
    }
    $openTenders[] = [
        'date' => $ymd,
        'filename' => $row['filename'] ?? '',
        'type' => $row['type'] ?? '',
        'category' => $row['category'] ?? null,
        'category_raw' => $row['category_raw'] ?? null,
        'tender_method' => $row['tender_method'] ?? null,
        'award_method' => $row['award_method'] ?? null,
        'deadline' => $row['deadline'] ?? null,
        'unit_id' => $row['unit_id'] ?? '',
        'unit_name' => $row['unit_name'] ?? '',
        'dept_name' => $row['dept_name'] ?? '',
        'job_number' => $row['job_number'] ?? '',
        'title' => $row['title'] ?? '',
        'budget_amount' => isset($row['budget_amount']) && $row['budget_amount'] !== null ? (int)$row['budget_amount'] : null,
        'source_url' => $row['source_url'] ?? null,
    ];
}

usort($openTenders, static function (array $a, array $b): int {
    $cmp = strcmp((string)$b['date'], (string)$a['date']);
    if ($cmp !== 0) {
        return $cmp;
    }
    return ($b['budget_amount'] ?? 0) <=> ($a['budget_amount'] ?? 0);
});

$openPayload = json_encode([
    'schema_version' => 1,
    'generated_at' => date('c'),
    'dates' => array_values($openDatesWindow),
    'count' => count($openTenders),
    'items' => $openTenders,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
pcc_atomic_write("{$intelRoot}/open_tenders.json.gz", gzencode($openPayload ?: '{}', 6));
$openTendersCount = count($openTenders);

unset($solicitationMap, $closedKeys, $openTenders, $openPayload, $openDateSet, $files);
gc_collect_cycles();

// Sort newest first so capped recent arrays naturally hold the newest tenders
uasort($dedupedAwards, static function (array $a, array $b): int {
    $cmp = strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? ''));
    return $cmp !== 0 ? $cmp : strcmp((string)($b['filename'] ?? ''), (string)($a['filename'] ?? ''));
});

// Build Today / Recent Awards & Listed Company Stock-Impact Open API feeds
$listedFile = "{$dataDir}/listed_companies.json";
$listedPayload = [];
if (is_file($listedFile)) {
    $decodedListed = json_decode((string)file_get_contents($listedFile), true);
    if (is_array($decodedListed)) {
        $listedPayload = $decodedListed;
    }
}
if (!empty($listedPayload)) {
    pcc_atomic_write("{$intelRoot}/listed_companies.json", json_encode($listedPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
}
$listedLookup = pcc_prepare_listed_lookup($listedPayload);

$awardDatesSeen = [];
foreach ($dedupedAwards as $row) {
    $ymd = (string)($row['date'] ?? '');
    if ($ymd !== '') {
        $awardDatesSeen[$ymd] = true;
    }
}
$awardDatesDesc = array_map('strval', array_keys($awardDatesSeen));
rsort($awardDatesDesc, SORT_STRING);
$recentAwardDates = array_slice($awardDatesDesc, 0, 14);
$recentAwardDateSet = array_flip($recentAwardDates);
$latestAwardsDate = isset($recentAwardDates[0]) ? (string)$recentAwardDates[0] : null;

$dailyAwardTendersSeen = [];
$dailyUniqueWinners = [];
$dailyDirectListedTickers = [];
$dailyGroupListedTickers = [];
$dailyListedWinnersMap = [];
$dailyStatsByDate = [];
foreach ($recentAwardDates as $d) {
    $dailyAwardTendersSeen[$d] = [];
    $dailyUniqueWinners[$d] = [];
    $dailyDirectListedTickers[$d] = [];
    $dailyGroupListedTickers[$d] = [];
    $dailyStatsByDate[$d] = [
        'date' => $d,
        'award_tenders_count' => 0,
        'unique_winners_count' => 0,
        'total_win_records' => 0,
        'listed_direct_winners_count' => 0,
        'listed_branch_winners_count' => 0,
        'listed_subsidiary_winners_count' => 0,
        'listed_winners_count' => 0,
        'listed_group_winners_count' => 0,
        'listed_win_records' => 0,
        'listed_group_win_records' => 0,
        'twse_winners_count' => 0,
        'tpex_winners_count' => 0,
        'total_award_amount' => 0,
        'listed_exclusive_award_amount' => 0,
        'listed_group_exclusive_award_amount' => 0,
    ];
}

$recentAwardItems = [];
$recentListedItems = [];
$todayAwardItems = [];
$twseGroupByDate = [];
$tpexGroupByDate = [];
foreach ($recentAwardDates as $d) {
    $twseGroupByDate[$d] = [];
    $tpexGroupByDate[$d] = [];
}

foreach ($dedupedAwards as $row) {
    $ymd = (string)($row['date'] ?? '');
    if (!isset($recentAwardDateSet[$ymd])) {
        continue;
    }

    $rowWinners = is_array($row['winners'] ?? null) ? $row['winners'] : [];
    if (empty($rowWinners) && is_array($row['bidders'] ?? null)) {
        foreach ($row['bidders'] as $b) {
            if (($b['role'] ?? '') === 'winner') {
                $rowWinners[] = [
                    'company_id' => $b['company_id'] ?? null,
                    'company_name' => $b['company_name'] ?? '',
                    'amount' => $b['amount'] ?? null,
                ];
            }
        }
    }
    if (empty($rowWinners)) {
        continue;
    }

    $tenderKey = (string)($row['filename'] ?? '');
    $tenderAwardAmt = isset($row['award_amount']) && $row['award_amount'] !== null ? (int)$row['award_amount'] : null;
    if ($tenderKey !== '' && !isset($dailyAwardTendersSeen[$ymd][$tenderKey])) {
        $dailyAwardTendersSeen[$ymd][$tenderKey] = true;
        $dailyStatsByDate[$ymd]['award_tenders_count']++;
        if ($tenderAwardAmt !== null && $tenderAwardAmt > 0) {
            $dailyStatsByDate[$ymd]['total_award_amount'] += $tenderAwardAmt;
        }
    }

    $budgetAmt = isset($row['budget_amount']) && $row['budget_amount'] !== null ? (int)$row['budget_amount'] : null;
    $bottomPrice = isset($row['bottom_price']) && $row['bottom_price'] !== null ? (int)$row['bottom_price'] : null;
    $floorRatio = ($bottomPrice !== null && $bottomPrice > 0 && $tenderAwardAmt !== null && $tenderAwardAmt > 0)
        ? round(($tenderAwardAmt / $bottomPrice) * 100, 2)
        : null;
    $winnersCount = count($rowWinners);
    $isJointAward = $winnersCount > 1;
    $bidderCount = isset($row['bidder_count']) && $row['bidder_count'] !== null ? (int)$row['bidder_count'] : null;

    // Verify whether multi-winner tender carries reliable per-winner split amounts (sum <= tender total * 1.05)
    $jointWinnerAmtSum = 0;
    $jointWinnersWithAmt = 0;
    if ($isJointAward) {
        foreach ($rowWinners as $wChk) {
            $wa = isset($wChk['amount']) && $wChk['amount'] !== null ? (int)$wChk['amount'] : 0;
            if ($wa > 0) {
                $jointWinnerAmtSum += $wa;
                $jointWinnersWithAmt++;
            }
        }
    }
    $jointAmountsReliable = !$isJointAward
        || ($jointWinnersWithAmt > 0
            && ($tenderAwardAmt === null || $tenderAwardAmt <= 0 || $jointWinnerAmtSum <= (int)round($tenderAwardAmt * 1.05)));

    foreach ($rowWinners as $w) {
        $cname = trim((string)($w['company_name'] ?? ''));
        if ($cname === '') {
            continue;
        }
        $rawCid = trim((string)($w['company_id'] ?? ''));
        $digitsCid = preg_replace('/\D/', '', $rawCid);
        $taxId = ($digitsCid !== '' && strlen($digitsCid) <= 8) ? str_pad($digitsCid, 8, '0', STR_PAD_LEFT) : null;
        $winnerKey = $taxId ?? ('NAME:' . $cname);
        $rawWinnerAmt = isset($w['amount']) && $w['amount'] !== null && (int)$w['amount'] > 0 ? (int)$w['amount'] : null;
        if (!$isJointAward) {
            $winnerAmt = $rawWinnerAmt ?? $tenderAwardAmt;
            $exclusiveAmt = $winnerAmt;
        } else {
            $winnerAmt = ($jointAmountsReliable && $rawWinnerAmt !== null && ($tenderAwardAmt === null || $rawWinnerAmt < $tenderAwardAmt))
                ? $rawWinnerAmt
                : null;
            $exclusiveAmt = $winnerAmt;
        }

        $match = pcc_match_listed_winner($taxId, $cname, $listedLookup);
        $item = [
            'date' => $ymd,
            'filename' => $tenderKey,
            'type' => $row['type'] ?? '',
            'tax_id' => $taxId,
            'company_name' => $cname,
            'is_listed' => $match['is_listed'],
            'is_listed_group' => $match['is_listed_group'],
            'listed_match_type' => $match['listed_match_type'],
            'stock_code' => $match['stock_code'],
            'stock_market' => $match['stock_market'],
            'stock_symbol' => $match['stock_symbol'],
            'stock_alias' => $match['stock_alias'],
            'registered_name' => $match['registered_name'],
            'parent_listed' => $match['parent_listed'],
            'award_amount' => $tenderAwardAmt,
            'winner_amount' => $winnerAmt,
            'exclusive_amount' => $exclusiveAmt,
            'budget_amount' => $budgetAmt,
            'bottom_price' => $bottomPrice,
            'floor_ratio' => $floorRatio,
            'is_joint_award' => $isJointAward,
            'winners_count' => $winnersCount,
            'bidder_count' => $bidderCount,
            'title' => $row['title'] ?? '',
            'category' => $row['category'] ?? null,
            'category_raw' => $row['category_raw'] ?? null,
            'award_method' => $row['award_method'] ?? null,
            'unit_id' => $row['unit_id'] ?? '',
            'unit_name' => $row['unit_name'] ?? '',
            'dept_name' => $row['dept_name'] ?? '',
            'job_number' => $row['job_number'] ?? '',
            'source_url' => $row['source_url'] ?? null,
            'network_url' => $match['network_url'],
            'tender_intel_url' => 'https://taiwan-tender.david888.com/?tab=intel&company=' . rawurlencode($winnerKey),
        ];

        $recentAwardItems[] = $item;
        $dailyUniqueWinners[$ymd][$winnerKey] = true;
        $dailyStatsByDate[$ymd]['total_win_records']++;

        if ($match['is_listed_group']) {
            $recentListedItems[] = $item;
            $dailyStatsByDate[$ymd]['listed_group_win_records']++;
            $stockCode = (string)($match['stock_code'] ?? '');
            if ($match['listed_match_type'] === 'direct') {
                $dailyStatsByDate[$ymd]['listed_direct_winners_count']++;
            } elseif ($match['listed_match_type'] === 'branch') {
                $dailyStatsByDate[$ymd]['listed_branch_winners_count']++;
            } elseif ($match['listed_match_type'] === 'subsidiary') {
                $dailyStatsByDate[$ymd]['listed_subsidiary_winners_count']++;
            }
            if ($match['is_listed']) {
                $dailyStatsByDate[$ymd]['listed_win_records']++;
                if ($stockCode !== '') {
                    $dailyDirectListedTickers[$ymd][$stockCode] = true;
                }
                if ($exclusiveAmt !== null && $exclusiveAmt > 0) {
                    $dailyStatsByDate[$ymd]['listed_exclusive_award_amount'] += $exclusiveAmt;
                }
            }
            if ($stockCode !== '') {
                $dailyGroupListedTickers[$ymd][$stockCode] = true;
                if (($match['stock_market'] ?? '') === 'TPEx') {
                    $tpexGroupByDate[$ymd][$stockCode] = true;
                } elseif (($match['stock_market'] ?? '') === 'TWSE') {
                    $twseGroupByDate[$ymd][$stockCode] = true;
                }
            }
            if ($exclusiveAmt !== null && $exclusiveAmt > 0) {
                $dailyStatsByDate[$ymd]['listed_group_exclusive_award_amount'] += $exclusiveAmt;
            }
        }

        if ($ymd === $latestAwardsDate) {
            $todayAwardItems[] = $item;
            if ($match['is_listed_group'] && !empty($match['stock_code'])) {
                $sCode = (string)$match['stock_code'];
                if (!isset($dailyListedWinnersMap[$sCode])) {
                    $dailyListedWinnersMap[$sCode] = [
                        'stock_code' => $sCode,
                        'stock_market' => $match['stock_market'],
                        'stock_symbol' => $match['stock_symbol'],
                        'stock_alias' => $match['stock_alias'],
                        'listed_company_name' => $match['listed_match_type'] === 'direct'
                            ? $match['registered_name']
                            : ($match['parent_listed'][0]['name'] ?? $match['registered_name']),
                        'listed_tax_id' => $match['listed_match_type'] === 'direct'
                            ? $taxId
                            : ($match['parent_listed'][0]['tax_id'] ?? $taxId),
                        'match_types' => [],
                        'win_count' => 0,
                        'exclusive_award_amount' => 0,
                        'joint_award_tender_count' => 0,
                        'max_tender_award_amount' => 0,
                        'network_url' => 'https://taiwan-company-network.david888.com/graph?company=' . rawurlencode((string)(
                            $match['listed_match_type'] === 'direct'
                                ? $match['registered_name']
                                : ($match['parent_listed'][0]['name'] ?? $match['registered_name'])
                        )),
                        'stock_url' => 'https://stockdata.david888.com/',
                        'wins' => [],
                    ];
                }
                $entry = &$dailyListedWinnersMap[$sCode];
                if (!in_array($match['listed_match_type'], $entry['match_types'], true)) {
                    $entry['match_types'][] = $match['listed_match_type'];
                }
                $entry['win_count']++;
                if ($exclusiveAmt !== null && $exclusiveAmt > 0) {
                    $entry['exclusive_award_amount'] += $exclusiveAmt;
                } elseif ($isJointAward) {
                    $entry['joint_award_tender_count']++;
                }
                if ($tenderAwardAmt !== null && $tenderAwardAmt > $entry['max_tender_award_amount']) {
                    $entry['max_tender_award_amount'] = $tenderAwardAmt;
                }
                $entry['wins'][] = [
                    'filename' => $tenderKey,
                    'tax_id' => $taxId,
                    'company_name' => $cname,
                    'match_type' => $match['listed_match_type'],
                    'award_amount' => $tenderAwardAmt,
                    'winner_amount' => $winnerAmt,
                    'exclusive_amount' => $exclusiveAmt,
                    'is_joint_award' => $isJointAward,
                    'winners_count' => $winnersCount,
                    'title' => $row['title'] ?? '',
                    'category' => $row['category'] ?? null,
                    'category_raw' => $row['category_raw'] ?? null,
                    'unit_name' => $row['unit_name'] ?? '',
                    'source_url' => $row['source_url'] ?? null,
                ];
                unset($entry);
            }
        }
    }
}

foreach ($recentAwardDates as $d) {
    $dailyStatsByDate[$d]['unique_winners_count'] = count($dailyUniqueWinners[$d]);
    $dailyStatsByDate[$d]['listed_winners_count'] = count($dailyDirectListedTickers[$d]);
    $dailyStatsByDate[$d]['listed_group_winners_count'] = count($dailyGroupListedTickers[$d]);
    $dailyStatsByDate[$d]['twse_winners_count'] = count($twseGroupByDate[$d]);
    $dailyStatsByDate[$d]['tpex_winners_count'] = count($tpexGroupByDate[$d]);
}

$dailyListedSummary = array_values($dailyListedWinnersMap);
usort($dailyListedSummary, static function (array $a, array $b): int {
    $cmp = ($b['exclusive_award_amount'] ?: $b['max_tender_award_amount']) <=> ($a['exclusive_award_amount'] ?: $a['max_tender_award_amount']);
    return $cmp !== 0 ? $cmp : ($b['win_count'] <=> $a['win_count']);
});

$todayTaipei = date('Ymd');
$latestAwardsStats = $latestAwardsDate && isset($dailyStatsByDate[$latestAwardsDate])
    ? $dailyStatsByDate[$latestAwardsDate]
    : null;

$dailyTodayPayload = [
    'schema_version' => 1,
    'generated_at' => date('c'),
    'today_taipei' => $todayTaipei,
    'date' => $latestAwardsDate,
    'is_today' => $latestAwardsDate === $todayTaipei,
    'sources' => [
        'tenders' => 'https://web.pcc.gov.tw/',
        'listed_companies' => 'https://taiwan-company-network.david888.com/api/v1/listed-by-tax-id.json',
    ],
    'stats' => $latestAwardsStats,
    'listed_winners_summary' => $dailyListedSummary,
    'items' => $todayAwardItems,
];
pcc_atomic_write(
    "{$intelRoot}/daily_awards_today.json",
    json_encode($dailyTodayPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
);

$recentListedPayload = [
    'schema_version' => 1,
    'generated_at' => date('c'),
    'today_taipei' => $todayTaipei,
    'dates' => array_values($recentAwardDates),
    'daily_stats' => array_values($dailyStatsByDate),
    'count' => count($recentListedItems),
    'items' => $recentListedItems,
];
pcc_atomic_write(
    "{$intelRoot}/recent_listed_awards.json",
    json_encode($recentListedPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
);

$recentAwardsPayload = json_encode([
    'schema_version' => 1,
    'generated_at' => date('c'),
    'today_taipei' => $todayTaipei,
    'dates' => array_values($recentAwardDates),
    'daily_stats' => array_values($dailyStatsByDate),
    'count' => count($recentAwardItems),
    'items' => $recentAwardItems,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
pcc_atomic_write("{$intelRoot}/recent_awards.json.gz", gzencode($recentAwardsPayload ?: '{}', 6));

// Build Market Analytics Dashboard dataset (full multi-year daily series + per-window deep breakdowns)
$dash30Set = array_flip(array_slice($awardDatesDesc, 0, 30));
$dash90Set = array_flip(array_slice($awardDatesDesc, 0, 90));

$dashCatKey = static function (?string $cat, ?string $catRaw): string {
    $c = trim((string)$cat);
    $r = trim((string)$catRaw);
    if ($c === '工程類' || str_starts_with($r, '工程')) {
        return 'eng';
    }
    if ($c === '財物類' || str_starts_with($r, '財物')) {
        return 'goods';
    }
    if ($c === '勞務類' || str_starts_with($r, '勞務')) {
        return 'svc';
    }
    return 'other';
};

$dashAwardMethod = static function (?string $m): string {
    $s = trim((string)$m);
    if ($s === '') {
        return '其他／未載明';
    }
    if (mb_strpos($s, '準用最有利標') !== false) {
        return '準用最有利標';
    }
    if (mb_strpos($s, '最有利標精神') !== false) {
        return '取最有利標精神';
    }
    if (mb_strpos($s, '最有利標') !== false) {
        return '最有利標';
    }
    if (mb_strpos($s, '最低標') !== false) {
        return '最低標';
    }
    if (mb_strpos($s, '最高標') !== false) {
        return '最高標';
    }
    return '其他／未載明';
};

$dashAmountBucket = static function (?int $amt): string {
    if ($amt === null || $amt <= 0) {
        return 'undisclosed';
    }
    if ($amt < 1000000) {
        return 'lt_1m';
    }
    if ($amt < 10000000) {
        return '1m_10m';
    }
    if ($amt < 50000000) {
        return '10m_50m';
    }
    if ($amt < 200000000) {
        return '50m_200m';
    }
    return 'ge_200m';
};

$dashBidderBucket = static function (int $cnt): ?string {
    if ($cnt <= 0) {
        return null;
    }
    if ($cnt === 1) {
        return '1';
    }
    if ($cnt === 2) {
        return '2';
    }
    if ($cnt === 3) {
        return '3';
    }
    if ($cnt <= 5) {
        return '4_5';
    }
    return '6_plus';
};

$makeEmptyWindow = static function (): array {
    return [
        'methods' => [],
        'amount_buckets' => [
            'lt_1m' => ['id' => 'lt_1m', 'label' => '< 100 萬', 'count' => 0, 'amount' => 0],
            '1m_10m' => ['id' => '1m_10m', 'label' => '100 萬–1,000 萬', 'count' => 0, 'amount' => 0],
            '10m_50m' => ['id' => '10m_50m', 'label' => '1,000 萬–5,000 萬', 'count' => 0, 'amount' => 0],
            '50m_200m' => ['id' => '50m_200m', 'label' => '5,000 萬–2 億', 'count' => 0, 'amount' => 0],
            'ge_200m' => ['id' => 'ge_200m', 'label' => '≥ 2 億（巨額）', 'count' => 0, 'amount' => 0],
            'undisclosed' => ['id' => 'undisclosed', 'label' => '未公開金額', 'count' => 0, 'amount' => 0],
        ],
        'bidder_buckets' => [
            '1' => ['id' => '1', 'label' => '1 家（獨家）', 'count' => 0, 'amount' => 0, 'fr_sum' => 0.0, 'fr_cnt' => 0],
            '2' => ['id' => '2', 'label' => '2 家', 'count' => 0, 'amount' => 0, 'fr_sum' => 0.0, 'fr_cnt' => 0],
            '3' => ['id' => '3', 'label' => '3 家', 'count' => 0, 'amount' => 0, 'fr_sum' => 0.0, 'fr_cnt' => 0],
            '4_5' => ['id' => '4_5', 'label' => '4–5 家', 'count' => 0, 'amount' => 0, 'fr_sum' => 0.0, 'fr_cnt' => 0],
            '6_plus' => ['id' => '6_plus', 'label' => '6 家以上', 'count' => 0, 'amount' => 0, 'fr_sum' => 0.0, 'fr_cnt' => 0],
        ],
        'agencies' => [],
        'top_awards' => [],
        'top_min' => 0,
    ];
};

$dashDailyMap = [];
foreach ($dateKeys as $dKey) {
    $dStr = (string)$dKey;
    $dtObj = DateTimeImmutable::createFromFormat('Ymd', $dStr);
    $dow = $dtObj ? (int)$dtObj->format('N') : 0;
    $ns = $dailyNoticeStats[$dStr] ?? ['tot' => 0, 'sol' => 0, 'fail' => 0];
    $dashDailyMap[$dStr] = [
        'd' => $dStr,
        'dow' => $dow,
        'tot' => (int)$ns['tot'],
        'sol' => (int)$ns['sol'],
        'aw' => 0,
        'fail' => (int)$ns['fail'],
        'amt' => 0,
        'eng' => [0, 0],
        'goods' => [0, 0],
        'svc' => [0, 0],
        'other' => [0, 0],
        'single' => 0,
        'comp' => 0,
        'fr_sum' => 0.0,
        'fr_cnt' => 0,
        'max_a' => 0,
    ];
}

$dashYearsSet = [];
$dashWindows = [
    '30d' => $makeEmptyWindow(),
    '90d' => $makeEmptyWindow(),
    'all' => $makeEmptyWindow(),
];

foreach ($dedupedAwards as $row) {
    $ymd = (string)($row['date'] ?? '');
    if ($ymd === '' || !isset($dashDailyMap[$ymd])) {
        continue;
    }
    $year = substr($ymd, 0, 4);
    if (preg_match('/^\d{4}$/', $year)) {
        $dashYearsSet[$year] = true;
        if (!isset($dashWindows[$year])) {
            $dashWindows[$year] = $makeEmptyWindow();
        }
    }

    $catK = $dashCatKey($row['category'] ?? null, $row['category_raw'] ?? null);
    $amt = isset($row['award_amount']) && $row['award_amount'] !== null && (int)$row['award_amount'] > 0
        ? (int)$row['award_amount']
        : null;
    $amtVal = $amt ?? 0;
    $bottom = isset($row['bottom_price']) && $row['bottom_price'] !== null && (int)$row['bottom_price'] > 0
        ? (int)$row['bottom_price']
        : null;
    $floorRatio = null;
    if ($bottom !== null && $amt !== null) {
        $fr = ($amt / $bottom) * 100.0;
        if ($fr >= 10.0 && $fr <= 200.0) {
            $floorRatio = $fr;
        }
    }

    $biddersArr = is_array($row['bidders'] ?? null) ? $row['bidders'] : [];
    $bidderCnt = isset($row['bidder_count']) && $row['bidder_count'] !== null
        ? (int)$row['bidder_count']
        : count($biddersArr);
    $isSingle = ($bidderCnt === 1);
    $hasComp = ($bidderCnt > 0);

    $dd = &$dashDailyMap[$ymd];
    $dd['aw']++;
    $dd['amt'] += $amtVal;
    $dd[$catK][0]++;
    $dd[$catK][1] += $amtVal;
    if ($hasComp) {
        $dd['comp']++;
        if ($isSingle) {
            $dd['single']++;
        }
    }
    if ($floorRatio !== null) {
        $dd['fr_sum'] += $floorRatio;
        $dd['fr_cnt']++;
    }
    if ($amtVal > $dd['max_a']) {
        $dd['max_a'] = $amtVal;
    }
    unset($dd);

    $methodLabel = $dashAwardMethod($row['award_method'] ?? null);
    $amtBucket = $dashAmountBucket($amt);
    $bidBucket = $dashBidderBucket($bidderCnt);
    $unitId = trim((string)($row['unit_id'] ?? ''));
    $unitName = trim((string)($row['unit_name'] ?? ''));
    $agKey = $unitId !== '' ? $unitId : $unitName;

    $targetWins = ['all'];
    if (isset($dashWindows[$year])) {
        $targetWins[] = $year;
    }
    if (isset($dash30Set[$ymd])) {
        $targetWins[] = '30d';
    }
    if (isset($dash90Set[$ymd])) {
        $targetWins[] = '90d';
    }

    $winnerNamesCache = null;
    foreach ($targetWins as $wk) {
        $w = &$dashWindows[$wk];

        if (!isset($w['methods'][$methodLabel])) {
            $w['methods'][$methodLabel] = [
                'name' => $methodLabel,
                'count' => 0,
                'amount' => 0,
                'single_cnt' => 0,
                'comp_cnt' => 0,
                'fr_sum' => 0.0,
                'fr_cnt' => 0,
            ];
        }
        $w['methods'][$methodLabel]['count']++;
        $w['methods'][$methodLabel]['amount'] += $amtVal;
        if ($hasComp) {
            $w['methods'][$methodLabel]['comp_cnt']++;
            if ($isSingle) {
                $w['methods'][$methodLabel]['single_cnt']++;
            }
        }
        if ($floorRatio !== null) {
            $w['methods'][$methodLabel]['fr_sum'] += $floorRatio;
            $w['methods'][$methodLabel]['fr_cnt']++;
        }

        $w['amount_buckets'][$amtBucket]['count']++;
        $w['amount_buckets'][$amtBucket]['amount'] += $amtVal;

        if ($bidBucket !== null) {
            $w['bidder_buckets'][$bidBucket]['count']++;
            $w['bidder_buckets'][$bidBucket]['amount'] += $amtVal;
            if ($floorRatio !== null) {
                $w['bidder_buckets'][$bidBucket]['fr_sum'] += $floorRatio;
                $w['bidder_buckets'][$bidBucket]['fr_cnt']++;
            }
        }

        if ($agKey !== '') {
            if (!isset($w['agencies'][$agKey])) {
                $w['agencies'][$agKey] = [
                    'unit_id' => $unitId ?: null,
                    'unit_name' => $unitName ?: $unitId,
                    'count' => 0,
                    'amount' => 0,
                    'eng' => 0,
                    'goods' => 0,
                    'svc' => 0,
                    'single_cnt' => 0,
                    'comp_cnt' => 0,
                ];
            }
            $w['agencies'][$agKey]['count']++;
            $w['agencies'][$agKey]['amount'] += $amtVal;
            if ($catK === 'eng' || $catK === 'goods' || $catK === 'svc') {
                $w['agencies'][$agKey][$catK] += $amtVal;
            }
            if ($hasComp) {
                $w['agencies'][$agKey]['comp_cnt']++;
                if ($isSingle) {
                    $w['agencies'][$agKey]['single_cnt']++;
                }
            }
        }

        if ($amtVal > 0 && (count($w['top_awards']) < 15 || $amtVal > $w['top_min'])) {
            if ($winnerNamesCache === null) {
                $winnerNamesCache = [];
                $wSrc = is_array($row['winners'] ?? null) && !empty($row['winners'])
                    ? $row['winners']
                    : array_filter($biddersArr, static fn($b) => ($b['role'] ?? '') === 'winner');
                foreach ($wSrc as $wn) {
                    $nm = trim((string)($wn['company_name'] ?? ''));
                    if ($nm !== '' && !in_array($nm, $winnerNamesCache, true)) {
                        $winnerNamesCache[] = $nm;
                        if (count($winnerNamesCache) >= 3) {
                            break;
                        }
                    }
                }
            }
            $w['top_awards'][] = [
                'date' => $ymd,
                'title' => (string)($row['title'] ?? ''),
                'unit_name' => $unitName,
                'category' => (string)($row['category'] ?? '其他'),
                'amount' => $amtVal,
                'award_method' => $methodLabel,
                'bidder_count' => $bidderCnt > 0 ? $bidderCnt : null,
                'winners' => $winnerNamesCache,
                'source_url' => $row['source_url'] ?? null,
            ];
            if (count($w['top_awards']) > 30) {
                usort($w['top_awards'], static fn(array $a, array $b): int => $b['amount'] <=> $a['amount']);
                $w['top_awards'] = array_slice($w['top_awards'], 0, 15);
                $w['top_min'] = $w['top_awards'][14]['amount'];
            }
        }
        unset($w);
    }
}

$dashDailyOut = [];
foreach ($dashDailyMap as $dd) {
    $dd['fr_sum'] = round((float)$dd['fr_sum'], 1);
    $dashDailyOut[] = $dd;
}

$dashYears = array_map('strval', array_keys($dashYearsSet));
rsort($dashYears, SORT_STRING);

$dashBreakdownsOut = [];
foreach ($dashWindows as $wk => $w) {
    $methodsOut = [];
    foreach ($w['methods'] as $m) {
        $methodsOut[] = [
            'name' => $m['name'],
            'count' => $m['count'],
            'amount' => $m['amount'],
            'single_rate' => $m['comp_cnt'] > 0 ? round(($m['single_cnt'] / $m['comp_cnt']) * 100, 1) : null,
            'floor_avg' => $m['fr_cnt'] > 0 ? round($m['fr_sum'] / $m['fr_cnt'], 2) : null,
            'floor_cnt' => $m['fr_cnt'],
        ];
    }
    usort($methodsOut, static fn(array $a, array $b): int => $b['amount'] <=> $a['amount']);

    $bidderOut = [];
    foreach ($w['bidder_buckets'] as $bb) {
        $bidderOut[] = [
            'id' => $bb['id'],
            'label' => $bb['label'],
            'count' => $bb['count'],
            'amount' => $bb['amount'],
            'floor_avg' => $bb['fr_cnt'] > 0 ? round($bb['fr_sum'] / $bb['fr_cnt'], 2) : null,
            'floor_cnt' => $bb['fr_cnt'],
        ];
    }

    $agList = array_values($w['agencies']);
    usort($agList, static fn(array $a, array $b): int => $b['amount'] <=> $a['amount']);
    $topAgenciesOut = [];
    foreach (array_slice($agList, 0, 15) as $ag) {
        $topAgenciesOut[] = [
            'unit_id' => $ag['unit_id'],
            'unit_name' => $ag['unit_name'],
            'count' => $ag['count'],
            'amount' => $ag['amount'],
            'eng' => $ag['eng'],
            'goods' => $ag['goods'],
            'svc' => $ag['svc'],
            'single_rate' => $ag['comp_cnt'] > 0 ? round(($ag['single_cnt'] / $ag['comp_cnt']) * 100, 1) : null,
        ];
    }

    usort($w['top_awards'], static fn(array $a, array $b): int => $b['amount'] <=> $a['amount']);
    $topAwardsOut = array_slice($w['top_awards'], 0, 15);

    $dashBreakdownsOut[(string)$wk] = [
        'award_methods' => $methodsOut,
        'amount_buckets' => array_values($w['amount_buckets']),
        'bidder_buckets' => $bidderOut,
        'top_agencies' => $topAgenciesOut,
        'top_awards' => $topAwardsOut,
    ];
}

$marketDashboardPayload = json_encode([
    'schema_version' => 1,
    'generated_at' => date('c'),
    'date_range' => [
        'from' => $dateKeys ? $dateKeys[0] : null,
        'to' => $dateKeys ? $dateKeys[count($dateKeys) - 1] : null,
        'total_dates' => count($dashDailyOut),
    ],
    'years' => $dashYears,
    'daily' => $dashDailyOut,
    'breakdowns' => $dashBreakdownsOut,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
pcc_atomic_write("{$intelRoot}/market_dashboard.json.gz", gzencode($marketDashboardPayload ?: '{}', 6));

unset(
    $dash30Set,
    $dash90Set,
    $dashDailyMap,
    $dashDailyOut,
    $dashWindows,
    $dashBreakdownsOut,
    $marketDashboardPayload,
    $dailyNoticeStats,
    $listedPayload,
    $listedLookup,
    $awardDatesSeen,
    $awardDatesDesc,
    $recentAwardDateSet,
    $dailyAwardTendersSeen,
    $dailyUniqueWinners,
    $dailyDirectListedTickers,
    $dailyGroupListedTickers,
    $dailyListedWinnersMap,
    $recentAwardItems,
    $recentListedItems,
    $todayAwardItems,
    $dailyListedSummary,
    $dailyTodayPayload,
    $recentListedPayload,
    $recentAwardsPayload,
    $twseGroupByDate,
    $tpexGroupByDate
);
gc_collect_cycles();

// Clean stale shard files before writing fresh ones
if (is_dir($byIdRoot)) {
    foreach (glob("{$byIdRoot}/*.{json,json.gz}", GLOB_BRACE) ?: [] as $oldShard) {
        @unlink($oldShard);
    }
}

$shardMeta = [];
$searchIndex = [];

// Step 2 & 3: Aggregate and flush in 25 shard buckets so memory stays tiny across 3-year+ histories
for ($bucket = 0; $bucket < 25; $bucket++) {
    $companies = [];

    foreach ($dedupedAwards as $row) {
        $bidders = is_array($row['bidders'] ?? null) ? $row['bidders'] : [];
        if (empty($bidders) && !empty($row['winners']) && is_array($row['winners'])) {
            foreach ($row['winners'] as $w) {
                $bidders[] = [
                    'company_id' => $w['company_id'] ?? null,
                    'company_name' => $w['company_name'] ?? '',
                    'role' => 'winner',
                    'amount' => $w['amount'] ?? null,
                    'reason' => null,
                    'score' => null,
                ];
            }
        }
        if (empty($bidders)) {
            continue;
        }

        $normalizedBidders = [];
        $targetKeys = [];
        $winnerSummaries = [];
        $winnerScore = null;

        foreach ($bidders as $b) {
            $cname = trim((string)($b['company_name'] ?? ''));
            if ($cname === '') {
                continue;
            }
            $cid = isset($b['company_id']) ? trim((string)$b['company_id']) : null;
            $ckey = pcc_intel_company_key($cid, $cname);
            $validCid = ($cid && preg_match('/^\d{8}$/', $cid)) ? $cid : null;
            $role = (string)($b['role'] ?? 'bidder');
            $shard = pcc_intel_shard($ckey);
            $inBucket = (pcc_intel_bucket($shard) === $bucket);

            if ($inBucket) {
                $targetKeys[$ckey] = true;
                if (!isset($companies[$ckey])) {
                    $companies[$ckey] = [
                        'id' => $validCid,
                        'name' => $cname,
                        'shard' => $shard,
                        'award_tenders' => 0,
                        'wins' => 0,
                        'losses' => 0,
                        'single_bid_count' => 0,
                        'total_award_amount' => 0,
                        'floor_ratio_sum' => 0.0,
                        'floor_ratio_count' => 0,
                        'floor_ratio_min' => null,
                        'floor_ratio_max' => null,
                        'floor_samples' => [],
                        'yearly' => [],
                        'agencies' => [],
                        'rivals' => [],
                        'recent_wins' => [],
                        'recent_losses' => [],
                    ];
                } elseif (mb_strlen($cname) > mb_strlen($companies[$ckey]['name'])) {
                    $companies[$ckey]['name'] = $cname;
                }
            }

            $normalizedBidders[$ckey] = [
                'key' => $ckey,
                'id' => $validCid,
                'name' => $cname,
                'role' => $role,
                'amount' => isset($b['amount']) && $b['amount'] !== null && (int)$b['amount'] > 0 ? (int)$b['amount'] : null,
                'reason' => $b['reason'] ?? null,
                'score' => $b['score'] ?? null,
            ];
            if ($role === 'winner') {
                $winnerSummaries[] = [
                    'id' => $validCid,
                    'name' => $cname,
                    'score' => $b['score'] ?? null,
                ];
                if ($winnerScore === null && !empty($b['score'])) {
                    $winnerScore = (string)$b['score'];
                }
            }
        }

        if (empty($targetKeys) || empty($normalizedBidders)) {
            continue;
        }

        $ymd = (string)($row['date'] ?? '');
        $year = substr($ymd, 0, 4);
        $unitId = (string)($row['unit_id'] ?? '');
        $unitName = (string)($row['unit_name'] ?? '');
        $agencyKey = $unitId !== '' ? $unitId : $unitName;
        $awardAmt = isset($row['award_amount']) && $row['award_amount'] !== null ? (int)$row['award_amount'] : null;
        $budgetAmt = isset($row['budget_amount']) && $row['budget_amount'] !== null ? (int)$row['budget_amount'] : null;
        $bottomPrice = isset($row['bottom_price']) && $row['bottom_price'] !== null ? (int)$row['bottom_price'] : null;
        $bidderCount = isset($row['bidder_count']) && $row['bidder_count'] !== null ? (int)$row['bidder_count'] : count($bidders);
        $isSingleBid = ($bidderCount === 1);
        $isMultiWinner = count($winnerSummaries) > 1;
        $winnerAmtSumStep2 = 0;
        if ($isMultiWinner) {
            foreach ($normalizedBidders as $nbChk) {
                if ($nbChk['role'] === 'winner' && $nbChk['amount'] !== null) {
                    $winnerAmtSumStep2 += $nbChk['amount'];
                }
            }
        }
        $multiAmountsReliableStep2 = !$isMultiWinner
            || ($winnerAmtSumStep2 > 0 && ($awardAmt === null || $awardAmt <= 0 || $winnerAmtSumStep2 <= (int)round($awardAmt * 1.05)));

        $floorRatio = null;
        if ($bottomPrice !== null && $bottomPrice > 0 && $awardAmt !== null && $awardAmt > 0) {
            $floorRatio = round(($awardAmt / $bottomPrice) * 100, 2);
        }

        foreach (array_keys($targetKeys) as $ckey) {
            $me = $normalizedBidders[$ckey];
            $c = &$companies[$ckey];
            $c['award_tenders']++;

            if (!isset($c['yearly'][$year])) {
                $c['yearly'][$year] = ['award_tenders' => 0, 'wins' => 0, 'losses' => 0, 'award_amount' => 0];
            }
            $c['yearly'][$year]['award_tenders']++;

            if ($isSingleBid) {
                $c['single_bid_count']++;
            }

            if ($agencyKey !== '') {
                if (!isset($c['agencies'][$agencyKey])) {
                    $c['agencies'][$agencyKey] = [
                        'unit_id' => $unitId ?: null,
                        'unit_name' => $unitName ?: $unitId,
                        'wins' => 0,
                        'losses' => 0,
                        'award_amount' => 0,
                    ];
                }
            }

            if ($me['role'] === 'winner') {
                $c['wins']++;
                $c['yearly'][$year]['wins']++;
                $myWinAmt = !$isMultiWinner
                    ? ($me['amount'] ?? $awardAmt)
                    : (($multiAmountsReliableStep2 && $me['amount'] !== null && ($awardAmt === null || $me['amount'] < $awardAmt)) ? $me['amount'] : null);
                if ($myWinAmt !== null) {
                    $c['total_award_amount'] += $myWinAmt;
                    $c['yearly'][$year]['award_amount'] += $myWinAmt;
                }
                if ($agencyKey !== '') {
                    $c['agencies'][$agencyKey]['wins']++;
                    if ($myWinAmt !== null) {
                        $c['agencies'][$agencyKey]['award_amount'] += $myWinAmt;
                    }
                }
                if ($floorRatio !== null && $floorRatio <= 150.0) {
                    $c['floor_ratio_sum'] += $floorRatio;
                    $c['floor_ratio_count']++;
                    $c['floor_ratio_min'] = $c['floor_ratio_min'] === null ? $floorRatio : min($c['floor_ratio_min'], $floorRatio);
                    $c['floor_ratio_max'] = $c['floor_ratio_max'] === null ? $floorRatio : max($c['floor_ratio_max'], $floorRatio);
                    if (count($c['floor_samples']) < 20) {
                        $c['floor_samples'][] = [
                            'date' => $ymd,
                            'title' => $row['title'] ?? '',
                            'unit_name' => $unitName,
                            'award_amount' => $awardAmt,
                            'bottom_price' => $bottomPrice,
                            'ratio' => $floorRatio,
                        ];
                    }
                }
                if (count($c['recent_wins']) < 20) {
                    $rivalNames = [];
                    foreach ($normalizedBidders as $okey => $other) {
                        if ($okey !== $ckey) {
                            $rivalNames[] = $other['name'];
                        }
                    }
                    $c['recent_wins'][] = [
                        'date' => $ymd,
                        'filename' => $row['filename'] ?? '',
                        'title' => $row['title'] ?? '',
                        'unit_id' => $unitId ?: null,
                        'unit_name' => $unitName,
                        'job_number' => $row['job_number'] ?? '',
                        'category' => $row['category'] ?? null,
                        'award_method' => $row['award_method'] ?? null,
                        'budget_amount' => $budgetAmt,
                        'bottom_price' => $bottomPrice,
                        'award_amount' => $awardAmt,
                        'floor_ratio' => $floorRatio,
                        'bidder_count' => $bidderCount,
                        'rivals' => array_slice($rivalNames, 0, 10),
                        'source_url' => $row['source_url'] ?? null,
                    ];
                }
            } elseif ($me['role'] === 'loser') {
                $c['losses']++;
                $c['yearly'][$year]['losses']++;
                if ($agencyKey !== '') {
                    $c['agencies'][$agencyKey]['losses']++;
                }
                if (count($c['recent_losses']) < 20) {
                    $c['recent_losses'][] = [
                        'date' => $ymd,
                        'filename' => $row['filename'] ?? '',
                        'title' => $row['title'] ?? '',
                        'unit_id' => $unitId ?: null,
                        'unit_name' => $unitName,
                        'job_number' => $row['job_number'] ?? '',
                        'category' => $row['category'] ?? null,
                        'award_method' => $row['award_method'] ?? null,
                        'budget_amount' => $budgetAmt,
                        'bottom_price' => $bottomPrice,
                        'award_amount' => $awardAmt,
                        'bidder_count' => $bidderCount,
                        'winners' => $winnerSummaries,
                        'my_reason' => $me['reason'],
                        'my_score' => $me['score'],
                        'winner_score' => $winnerScore,
                        'source_url' => $row['source_url'] ?? null,
                    ];
                }
            }

            foreach ($normalizedBidders as $okey => $other) {
                if ($okey === $ckey) {
                    continue;
                }
                if (!isset($c['rivals'][$okey])) {
                    $c['rivals'][$okey] = [
                        'key' => $okey,
                        'id' => $other['id'],
                        'name' => $other['name'],
                        'encounters' => 0,
                        'my_wins' => 0,
                        'their_wins' => 0,
                        'both_lost' => 0,
                        'agencies' => [],
                        'cases' => [],
                    ];
                }
                $r = &$c['rivals'][$okey];
                $r['encounters']++;
                if ($me['role'] === 'winner') {
                    $r['my_wins']++;
                    $outcome = 'win';
                } elseif ($other['role'] === 'winner') {
                    $r['their_wins']++;
                    $outcome = 'loss';
                } else {
                    $r['both_lost']++;
                    $outcome = 'both_lost';
                }

                if ($agencyKey !== '') {
                    if (!isset($r['agencies'][$agencyKey])) {
                        $r['agencies'][$agencyKey] = [
                            'unit_id' => $unitId ?: null,
                            'unit_name' => $unitName ?: $unitId,
                            'my_wins' => 0,
                            'their_wins' => 0,
                            'encounters' => 0,
                        ];
                    }
                    $r['agencies'][$agencyKey]['encounters']++;
                    if ($outcome === 'win') {
                        $r['agencies'][$agencyKey]['my_wins']++;
                    } elseif ($outcome === 'loss') {
                        $r['agencies'][$agencyKey]['their_wins']++;
                    }
                }

                if (count($r['cases']) < 12) {
                    $r['cases'][] = [
                        'date' => $ymd,
                        'unit_id' => $unitId ?: null,
                        'unit_name' => $unitName,
                        'job_number' => $row['job_number'] ?? '',
                        'title' => $row['title'] ?? '',
                        'outcome' => $outcome,
                        'award_method' => $row['award_method'] ?? null,
                        'budget_amount' => $budgetAmt,
                        'bottom_price' => $bottomPrice,
                        'award_amount' => $awardAmt,
                        'my_score' => $me['score'],
                        'their_score' => $other['score'],
                        'my_reason' => $me['reason'],
                        'source_url' => $row['source_url'] ?? null,
                    ];
                }
                unset($r);
            }
            unset($c);
        }
    }

    $shards = [];
    foreach ($companies as $ckey => $c) {
        $decided = $c['wins'] + $c['losses'];
        $winRate = $decided > 0 ? round(($c['wins'] / $decided) * 100, 1) : 0.0;
        $singleBidRate = $c['award_tenders'] > 0 ? round(($c['single_bid_count'] / $c['award_tenders']) * 100, 1) : 0.0;
        $floorAvg = $c['floor_ratio_count'] > 0 ? round($c['floor_ratio_sum'] / $c['floor_ratio_count'], 2) : null;

        $agencies = array_values($c['agencies']);
        usort($agencies, static function (array $a, array $b): int {
            $cmp = ($b['wins'] + $b['losses']) <=> ($a['wins'] + $a['losses']);
            return $cmp !== 0 ? $cmp : ($b['award_amount'] <=> $a['award_amount']);
        });
        $agencies = array_slice($agencies, 0, 15);

        $rivals = array_values($c['rivals']);
        usort($rivals, static function (array $a, array $b): int {
            $cmp = $b['encounters'] <=> $a['encounters'];
            return $cmp !== 0 ? $cmp : ($b['their_wins'] <=> $a['their_wins']);
        });
        $rivals = array_slice($rivals, 0, 25);
        foreach ($rivals as &$r) {
            $rag = array_values($r['agencies']);
            usort($rag, static fn(array $a, array $b): int => $b['encounters'] <=> $a['encounters']);
            $r['agencies'] = array_slice($rag, 0, 8);
        }
        unset($r);

        krsort($c['yearly'], SORT_STRING);

        $profile = [
            'key' => $ckey,
            'id' => $c['id'],
            'name' => $c['name'],
            'shard' => $c['shard'],
            'stats' => [
                'award_tenders' => $c['award_tenders'],
                'wins' => $c['wins'],
                'losses' => $c['losses'],
                'win_rate' => $winRate,
                'single_bid_count' => $c['single_bid_count'],
                'single_bid_rate' => $singleBidRate,
                'total_award_amount' => $c['total_award_amount'],
                'floor_ratio_avg' => $floorAvg,
                'floor_ratio_min' => $c['floor_ratio_min'],
                'floor_ratio_max' => $c['floor_ratio_max'],
                'floor_ratio_count' => $c['floor_ratio_count'],
            ],
            'yearly' => $c['yearly'],
            'floor_samples' => $c['floor_samples'],
            'top_agencies' => $agencies,
            'rivals' => $rivals,
            'recent_wins' => $c['recent_wins'],
            'recent_losses' => $c['recent_losses'],
        ];

        $shards[$c['shard']][$ckey] = $profile;
        $searchIndex[] = [
            'k' => $ckey,
            'id' => $c['id'],
            'n' => $c['name'],
            's' => $c['shard'],
            't' => $c['award_tenders'],
            'w' => $c['wins'],
            'l' => $c['losses'],
            'r' => $winRate,
            'sb' => $singleBidRate,
            'a' => $c['total_award_amount'],
        ];
    }

    ksort($shards, SORT_STRING);
    foreach ($shards as $shardName => $payload) {
        $shardPath = "{$byIdRoot}/{$shardName}.json.gz";
        $encodedShard = json_encode([
            'shard' => $shardName,
            'count' => count($payload),
            'data' => $payload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        pcc_atomic_write($shardPath, gzencode($encodedShard ?: '{}', 6));
        $shardMeta[$shardName] = count($payload);
    }

    unset($companies, $shards);
    gc_collect_cycles();
}

ksort($shardMeta, SORT_STRING);

usort($searchIndex, static function (array $a, array $b): int {
    $cmp = $b['t'] <=> $a['t'];
    return $cmp !== 0 ? $cmp : ($b['a'] <=> $a['a']);
});

$summary = [
    'schema_version' => 1,
    'generated_at' => date('c'),
    'date_range' => [
        'from' => $dateKeys ? $dateKeys[0] : null,
        'to' => $dateKeys ? $dateKeys[count($dateKeys) - 1] : null,
        'total_dates' => count($dateKeys),
    ],
    'total_tender_records' => $totalRecords,
    'competitive_award_tenders' => count($dedupedAwards),
    'total_companies' => count($searchIndex),
    'open_tenders_count' => $openTendersCount,
    'open_tenders_dates' => array_values($openDatesWindow),
    'latest_awards_date' => $latestAwardsDate,
    'recent_awards_dates' => array_values($recentAwardDates),
    'latest_awards_stats' => $latestAwardsStats,
    'endpoints' => [
        'daily_awards_today' => 'daily_awards_today.json',
        'recent_listed_awards' => 'recent_listed_awards.json',
        'recent_awards' => 'recent_awards.json.gz',
        'market_dashboard' => 'market_dashboard.json.gz',
        'listed_companies' => 'listed_companies.json',
        'open_tenders' => 'open_tenders.json.gz',
        'search_index' => 'search_index.json.gz',
    ],
    'shards' => $shardMeta,
];

pcc_atomic_write("{$intelRoot}/summary.json", json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
$searchPayload = json_encode($searchIndex, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
pcc_atomic_write("{$intelRoot}/search_index.json.gz", gzencode($searchPayload ?: '[]', 6));
@unlink("{$intelRoot}/search_index.json");

fwrite(
    STDERR,
    sprintf(
        "[intel] Built %d shards, %d companies, %d open solicitations from %d competitive awards (%d total records, peak_ram=%d MB)\n",
        count($shardMeta),
        count($searchIndex),
        $openTendersCount,
        count($dedupedAwards),
        $totalRecords,
        (int)round(memory_get_peak_usage(true) / (1024 * 1024))
    )
);
