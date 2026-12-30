<?php
/**
 * Sync TWSE/TPEx listed company & group subsidiary tax-ID index from
 * taiwan-company-network + official TWSE/TPEx OpenAPI into data/listed_companies.json.
 *
 * Usage:
 *   php scripts/sync_listed_companies.php [--data-dir=data]
 */

require_once __DIR__ . '/probe_lib.php';

date_default_timezone_set('Asia/Taipei');

$options = getopt('', ['data-dir::']);
$dataDir = rtrim((string)($options['data-dir'] ?? (getenv('PCC_DATA_DIR') ?: 'data')), '/');
$outFile = "{$dataDir}/listed_companies.json";

function pcc_sync_fetch_json(string $url, int $timeout = 30): ?array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => [
            'User-Agent: pcc-actions-probe-listed-sync/1.0',
            'Accept: application/json',
        ],
        CURLOPT_ENCODING => '',
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if (!is_string($body) || $body === '' || $code !== 200) {
        return null;
    }
    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}

$existing = [];
if (is_file($outFile)) {
    $decoded = json_decode((string)file_get_contents($outFile), true);
    if (is_array($decoded)) {
        $existing = $decoded;
    }
}

$existingByTaxId = is_array($existing['byTaxId'] ?? null) ? $existing['byTaxId'] : [];
$affiliatedByTaxId = is_array($existing['affiliatedByTaxId'] ?? null) ? $existing['affiliatedByTaxId'] : [];

$freshByTaxId = [];
$fetchedTcn = false;
$fetchedTwse = false;
$fetchedTpex = false;

// 1. Primary source: taiwan-company-network static API (includes listed companies + group subsidiaries)
$tcn = pcc_sync_fetch_json('https://taiwan-company-network.david888.com/api/v1/listed-by-tax-id.json', 30);
if (is_array($tcn) && is_array($tcn['byTaxId'] ?? null) && count($tcn['byTaxId']) > 0) {
    $fetchedTcn = true;
    foreach ($tcn['byTaxId'] as $taxId => $entry) {
        if (!preg_match('/^\d{8}$/', (string)$taxId) || !is_array($entry)) {
            continue;
        }
        $freshByTaxId[$taxId] = $entry;
    }
    if (is_array($tcn['affiliatedByTaxId'] ?? null)) {
        $affiliatedByTaxId = $tcn['affiliatedByTaxId'];
    }
    fwrite(STDERR, "[listed] Loaded " . count($freshByTaxId) . " listed + " . count($affiliatedByTaxId) . " subsidiaries from taiwan-company-network\n");
}

// 2. Authoritative supplement / market-transfer update from TWSE & TPEx OpenAPI
$twse = pcc_sync_fetch_json('https://openapi.twse.com.tw/v1/opendata/t187ap03_L', 25);
if (is_array($twse) && count($twse) > 0) {
    $fetchedTwse = true;
    $added = 0;
    foreach ($twse as $row) {
        if (!is_array($row)) {
            continue;
        }
        $rawId = preg_replace('/\D/', '', (string)($row['營利事業統一編號'] ?? ''));
        $code = trim((string)($row['公司代號'] ?? ''));
        $name = trim((string)($row['公司名稱'] ?? ''));
        $alias = trim((string)($row['公司簡稱'] ?? ''));
        if ($rawId === '' || strlen($rawId) > 8 || $code === '' || $name === '') {
            continue;
        }
        $taxId = str_pad($rawId, 8, '0', STR_PAD_LEFT);
        if (!isset($freshByTaxId[$taxId])) {
            $added++;
        }
        $freshByTaxId[$taxId] = [
            'tax_id' => $taxId,
            'code' => $code,
            'market' => 'TWSE',
            'symbol' => "{$code}.TW",
            'alias' => $alias !== '' ? $alias : ($freshByTaxId[$taxId]['alias'] ?? null),
            'name' => $name,
            'webUrl' => $freshByTaxId[$taxId]['webUrl'] ?? ('https://taiwan-company-network.david888.com/graph?company=' . rawurlencode($name)),
        ];
    }
    fwrite(STDERR, "[listed] TWSE OpenAPI synced (+{$added} new)\n");
}

$tpex = pcc_sync_fetch_json('https://www.tpex.org.tw/openapi/v1/mopsfin_t187ap03_O', 25);
if (is_array($tpex) && count($tpex) > 0) {
    $fetchedTpex = true;
    $added = 0;
    foreach ($tpex as $row) {
        if (!is_array($row)) {
            continue;
        }
        $rawId = preg_replace('/\D/', '', (string)($row['UnifiedBusinessNo.'] ?? ''));
        $code = trim((string)($row['SecuritiesCompanyCode'] ?? ''));
        $name = trim((string)($row['CompanyName'] ?? ''));
        $alias = trim((string)($row['CompanyAbbreviation'] ?? ''));
        if ($rawId === '' || strlen($rawId) > 8 || $code === '' || $name === '') {
            continue;
        }
        $taxId = str_pad($rawId, 8, '0', STR_PAD_LEFT);
        if (!isset($freshByTaxId[$taxId])) {
            $added++;
        }
        $freshByTaxId[$taxId] = [
            'tax_id' => $taxId,
            'code' => $code,
            'market' => 'TPEx',
            'symbol' => "{$code}.TWO",
            'alias' => $alias !== '' ? $alias : ($freshByTaxId[$taxId]['alias'] ?? null),
            'name' => $name,
            'webUrl' => $freshByTaxId[$taxId]['webUrl'] ?? ('https://taiwan-company-network.david888.com/graph?company=' . rawurlencode($name)),
        ];
    }
    fwrite(STDERR, "[listed] TPEx OpenAPI synced (+{$added} new)\n");
}

// Only prune stale/delisted entries when authoritative fresh data succeeded; otherwise merge onto existing
if ($fetchedTcn || ($fetchedTwse && $fetchedTpex)) {
    $byTaxId = $freshByTaxId;
} else {
    $byTaxId = $existingByTaxId;
    foreach ($freshByTaxId as $k => $v) {
        $byTaxId[$k] = $v;
    }
}

ksort($byTaxId, SORT_STRING);
ksort($affiliatedByTaxId, SORT_STRING);

$payload = [
    'schema_version' => 1,
    'generated_at' => date('c'),
    'count' => count($byTaxId),
    'affiliatedCount' => count($affiliatedByTaxId),
    'byTaxId' => $byTaxId,
    'affiliatedByTaxId' => $affiliatedByTaxId,
];

pcc_atomic_write($outFile, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
fwrite(STDERR, "[listed] Wrote {$outFile} ({$payload['count']} listed, {$payload['affiliatedCount']} affiliates)\n");
