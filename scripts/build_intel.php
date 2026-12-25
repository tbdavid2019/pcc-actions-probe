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
$solicitationMap = [];
$closedKeys = [];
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
        if ($ymd !== '') {
            $datesSeen[$ymd] = true;
        }
        $type = (string)($row['type'] ?? '');
        $unitId = trim((string)($row['unit_id'] ?? ''));
        $jobNum = trim((string)($row['job_number'] ?? ''));
        $dedupKey = ($unitId !== '' && $jobNum !== '')
            ? "{$unitId}|{$jobNum}"
            : "{$ymd}|" . ($row['filename'] ?? uniqid('', true));

        if (in_array($type, ['決標公告', '更正決標公告', '無法決標公告', '更正無法決標公告'], true)) {
            if (!isset($closedKeys[$dedupKey]) || strcmp($ymd, $closedKeys[$dedupKey]) > 0) {
                $closedKeys[$dedupKey] = $ymd;
            }
        } elseif ($collectSolicitations && pcc_is_solicitation_type($type)) {
            if (!isset($solicitationMap[$dedupKey]) || strcmp($ymd, (string)$solicitationMap[$dedupKey]['date']) >= 0) {
                $solicitationMap[$dedupKey] = $row;
            }
        }

        if (!in_array($type, ['決標公告', '更正決標公告'], true)) {
            continue;
        }

        if (!isset($dedupedAwards[$dedupKey]) || strcmp($ymd, (string)$dedupedAwards[$dedupKey]['date']) >= 0) {
            $dedupedAwards[$dedupKey] = $row;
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
                if ($awardAmt !== null) {
                    $c['total_award_amount'] += $awardAmt;
                    $c['yearly'][$year]['award_amount'] += $awardAmt;
                }
                if ($agencyKey !== '') {
                    $c['agencies'][$agencyKey]['wins']++;
                    if ($awardAmt !== null) {
                        $c['agencies'][$agencyKey]['award_amount'] += $awardAmt;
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
