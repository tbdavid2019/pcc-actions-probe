<?php
/**
 * Offline self-test for probe_lib.php, data/ persistence, and vendored upstream Parser/Entity/EntityData.
 */

require_once __DIR__ . '/probe_lib.php';

function assert_same($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL [{$label}]: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "PASS [{$label}]\n";
}

// 1. Default & multi-day business date resolution (Asia/Taipei)
$monTs = strtotime('2026-12-21 10:00:00 +08:00');
assert_same('20261218', pcc_default_business_date($monTs), 'Monday rolls back to Friday');
$thuTs = strtotime('2026-12-24 10:00:00 +08:00');
assert_same('20261223', pcc_default_business_date($thuTs), 'Thursday rolls back to Wednesday');
assert_same(['20261223', '20261222', '20261221', '20261218'], pcc_recent_business_dates(4, $thuTs), 'Recent 4 business days skip weekend');
$sunTs = strtotime('2026-12-27 06:00:00 +08:00');
assert_same(['20261226', '20261225', '20261224'], pcc_recent_calendar_dates(3, $sunTs), 'Recent 3 calendar days include Saturday');
assert_same(['20261227', '20261226', '20261225', '20261224'], pcc_recent_calendar_dates(4, $sunTs, true), 'Recent 4 calendar days with includeToday start at today');

// 2. ROC date conversion
assert_same('115年12月23日', pcc_roc_date_str('20261223'), 'ROC date conversion');

// 3. Publish & non-interactive unpublish list extraction (unknown href must NOT block on readline)
$pubHtml = '<html><body><a class="tenderLinkPublish" href="BDM-1-71200001.xml">t1</a><a class="other" href="x">x</a></body></html>';
$pub = pcc_extract_publish_links($pubHtml);
assert_same(['BDM-1-71200001.xml'], $pub['records'], 'Extract publish links');

$npHtml = '<html><body>'
    . '<a class="tenderLinkUnPublish" href="unPublish.award.MTIzNDU=">a</a>'
    . '<a class="tenderLinkUnPublish" href="unPublish.tender.Njc4OTA=">b</a>'
    . '<a class="tenderLinkUnPublish" href="unPublish.gpa.OTk5">c</a>'
    . '<a class="tenderLinkUnPublish" href="unPublish.brandNewType.abc">d</a>'
    . '</body></html>';
$np = pcc_extract_unpublish_links($npHtml);
assert_same(2, count($np['records']), 'Extract supported unpublish links');
assert_same(['gpa' => 1], $np['skipped'], 'Track skipped unpublish categories');
assert_same(['unPublish.brandNewType.abc'], $np['unknown'], 'Log unknown unpublish links without readline');

// 4. URL resolution via upstream Entity::getFilename & Entity::updateUrl
$r1 = pcc_resolve_record('BDM-1-71200001.xml', '20261223');
assert_same('publish', $r1['kind'], 'Resolve publish kind');
assert_same('https://web.pcc.gov.tw/prkms/tender/common/noticeDate/redirectPublic?ds=20261223&fn=BDM-1-71200001.xml', $r1['url'], 'Resolve publish URL');

$r2 = pcc_resolve_record('unPublish.award.MTIzNDU=', '20261223');
assert_same('aaa-12345', $r2['filename'], 'Resolve unpublish award filename');
assert_same('unpublish_award', $r2['kind'], 'Resolve unpublish award kind');

// 5. Incremental skip filter
$pending = pcc_pick_pending_records(['BDM-1-71200001.xml', 'BDM-1-71200002.xml'], ['unPublish.award.MTIzNDU='], '20261223', 10, ['BDM-1-71200001' => true]);
assert_same(2, count($pending), 'Pending queue skips already-saved keys');
assert_same('BDM-1-71200002', $pending[0]['key'], 'Pending queue preserves uncollected publish record');

// 6. Response classification
assert_same('captcha', pcc_classify_response(200, '<html>為預防惡意程式針對本系統進行大量</html>', '', true)['status'], 'Classify captcha');
assert_same('blocked', pcc_classify_response(403, '<html>Web Page Blocked</html>', '', true)['status'], 'Classify WAF block');
assert_same('empty_shell', pcc_classify_response(200, '<html><table><tr><td>機關代碼</td><td>  </td></tr></table></html>', '', true)['status'], 'Classify empty shell');
assert_same('ok', pcc_classify_response(200, '<html><table><tr><td>機關代碼</td><td>3.76</td></tr></table></html>', '', true)['status'], 'Classify healthy detail');

// 7. Upstream EntityData::parseAmount & summary builder
assert_same(1416000, EntityData::parseAmount('1,416,000元'), 'Upstream EntityData::parseAmount');
$synthetic = new stdClass();
$synthetic->type = '決標公告';
$synthetic->{'機關資料:機關代碼'} = 'A.41';
$synthetic->{'機關資料:機關名稱'} = '國家發展委員會';
$synthetic->{'機關資料:單位名稱'} = '資訊管理處';
$synthetic->{'採購資料:標案案號'} = 'ndc115001';
$synthetic->{'採購資料:標案名稱'} = '測試標案';
$synthetic->{'採購資料:預算金額'} = '2,000,000元';
$synthetic->{'決標資料:總決標金額'} = '1,850,000元';
$synthetic->{'投標廠商:投標廠商1:廠商名稱'} = '測試科技股份有限公司';
$synthetic->{'投標廠商:投標廠商1:廠商代碼'} = '12345678';
$synthetic->{'決標品項:第1品項:得標廠商1:得標廠商'} = '測試科技股份有限公司';
$synthetic->{'決標品項:第1品項:得標廠商1:決標金額'} = '1,850,000元';

$summary = pcc_build_summary_record($synthetic, '20261223', 'BDM-1-71200001.xml', $r1['url']);
assert_same(2000000, $summary['budget_amount'], 'Summary budget_amount');
assert_same(1850000, $summary['award_amount'], 'Summary award_amount');
assert_same('12345678', $summary['winners'][0]['company_id'], 'Summary winner company_id');

$apiSample = [
    'date' => 20261223,
    'filename' => 'BDM-1-71200001',
    'unit_id' => 'A.41',
    'unit_name' => '國家發展委員會',
    'dept_name' => '資訊管理處',
    'job_number' => 'ndc115001',
    'budget_amount' => 2000000,
    'award_amount' => 1850000,
    'source_url' => 'https://web.pcc.gov.tw/tps/QueryTender/query/searchTenderDetail?pkPmsMain=abc',
    'brief' => [
        'type' => '決標公告',
        'title' => 'API測試標案',
        'companies' => [
            'id_key' => [
                '87654321' => ['投標廠商:投標廠商1:廠商代碼'],
                '11223344' => ['投標廠商:投標廠商2:廠商代碼'],
            ],
            'name_key' => [
                '贏家股份有限公司' => ['投標廠商:投標廠商1:廠商名稱', '決標品項:第1品項:得標廠商1:得標廠商'],
                '輸家股份有限公司' => ['投標廠商:投標廠商2:廠商名稱', '決標品項:第1品項:未得標廠商1:未得標廠商'],
            ],
        ],
    ],
    'detail' => [
        '已公告資料:標的分類' => '<勞務類>842軟體執行服務',
        '已公告資料:決標方式' => '最低標',
        '決標資料:底價金額' => '1,900,000元',
        '決標資料:底價金額是否公開' => '是',
        '投標廠商:投標廠商家數' => '2',
        '決標品項:第1品項:得標廠商1:評選序位或總評分' => '490',
        '決標品項:第1品項:未得標廠商1:未得標原因' => '未達最低標',
        '決標品項:第1品項:未得標廠商1:評選序位或總評分' => '460',
    ],
];
$apiSummary = pcc_build_summary_from_api_record($apiSample);
assert_same('API測試標案', $apiSummary['title'], 'API record title');
assert_same('勞務類', $apiSummary['category'], 'API record normalized category');
assert_same('最低標', $apiSummary['award_method'], 'API record award_method');
assert_same(1900000, $apiSummary['bottom_price'], 'API record bottom_price');
assert_same(2, $apiSummary['bidder_count'], 'API record bidder_count');
assert_same('87654321', $apiSummary['winners'][0]['company_id'], 'API record winner company_id');
assert_same(2, count($apiSummary['bidders']), 'API record includes both winner and loser');
assert_same('loser', $apiSummary['bidders'][1]['role'], 'API record loser role');
assert_same('未達最低標', $apiSummary['bidders'][1]['reason'], 'API record loser reason');
assert_same('460', $apiSummary['bidders'][1]['score'], 'API record loser score');

assert_same(['20261223', '20261222', '20261221'], pcc_date_range('20261221', '20261223'), 'Date range newest first');
assert_same('工程類', pcc_normalize_category('<工程類>5137運動及娛樂工程'), 'Category normalization');

// 8. Data persistence roundtrip (.jsonl.gz + list snapshot + manifest.json) + intel builder
$tmpDir = sys_get_temp_dir() . '/pcc_probe_test_' . getmypid();
$tenderPath = $tmpDir . '/tenders/2026/20261223.jsonl.gz';
pcc_save_tenders_jsonl_gz($tenderPath, [$apiSummary['filename'] => $apiSummary]);
$loaded = pcc_load_tenders_jsonl_gz($tenderPath);
assert_same(1, count($loaded), 'Roundtrip tenders jsonl.gz count');
assert_same('API測試標案', $loaded['BDM-1-71200001']['title'], 'Roundtrip tenders jsonl.gz content');

$listPath = $tmpDir . '/lists/2026/20261223.json.gz';
assert_same(true, pcc_save_list_snapshot_if_changed($listPath, ['publish' => ['a.xml'], 'unpublish' => [], 'skipped_unpublish' => [], 'unknown_unpublish' => []]), 'Write new list snapshot');
assert_same(false, pcc_save_list_snapshot_if_changed($listPath, ['publish' => ['a.xml'], 'unpublish' => [], 'skipped_unpublish' => [], 'unknown_unpublish' => []]), 'Skip unchanged list snapshot');

$manifestPath = $tmpDir . '/manifest.json';
$m1 = pcc_update_manifest($manifestPath, ['20261223' => ['list_total' => 10, 'parsed_count' => 1]], ['finished_at' => '2026-12-24T05:00:00+08:00']);
assert_same(true, $m1['written'], 'Write initial manifest.json');
$m2 = pcc_update_manifest($manifestPath, ['20261223' => ['list_total' => 10, 'parsed_count' => 1]], ['finished_at' => '2026-12-24T06:00:00+08:00']);
assert_same(false, $m2['written'], 'Skip unchanged manifest.json');

// Run build_intel.php against $tmpDir
$cmd = sprintf('php %s --data-dir=%s 2>/dev/null', escapeshellarg(__DIR__ . '/build_intel.php'), escapeshellarg($tmpDir));
exec($cmd, $out, $rc);
assert_same(0, $rc, 'build_intel.php exits 0');
$loserShard = json_decode((string)gzdecode((string)file_get_contents($tmpDir . '/intel/by_id/11.json.gz')), true);
$loserProfile = $loserShard['data']['11223344'] ?? null;
assert_same(0.0, (float)$loserProfile['stats']['win_rate'], 'Loser win_rate computed');
assert_same('87654321', $loserProfile['rivals'][0]['id'], 'Loser rival matched');
assert_same(1, $loserProfile['rivals'][0]['their_wins'], 'Loser rival win count');
assert_same('未達最低標', $loserProfile['recent_losses'][0]['my_reason'], 'Recent loss reason preserved');

$winnerShard = json_decode((string)gzdecode((string)file_get_contents($tmpDir . '/intel/by_id/87.json.gz')), true);
$winnerProfile = $winnerShard['data']['87654321'] ?? null;
assert_same(100.0, (float)$winnerProfile['stats']['win_rate'], 'Winner win_rate computed');
assert_same(97.37, (float)$winnerProfile['stats']['floor_ratio_avg'], 'Winner floor ratio computed');
assert_same(true, is_file($tmpDir . '/intel/search_index.json.gz'), 'search_index.json.gz generated');
$dailyToday = json_decode((string)file_get_contents($tmpDir . '/intel/daily_awards_today.json'), true);
assert_same('20261223', $dailyToday['date'] ?? null, 'daily_awards_today date is string');
assert_same(1, count($dailyToday['items'] ?? []), 'daily_awards_today populates items cleanly');

// 9. Listed company matching (direct + branch + subsidiary)
$listedLookup = pcc_prepare_listed_lookup([
    'byTaxId' => [
        '16541333' => ['tax_id' => '16541333', 'code' => '5212', 'market' => 'TPEx', 'symbol' => '5212.TWO', 'alias' => '凌網', 'name' => '凌網科技股份有限公司'],
        '96979933' => ['tax_id' => '96979933', 'code' => '2412', 'market' => 'TWSE', 'symbol' => '2412.TW', 'alias' => '中華電', 'name' => '中華電信股份有限公司'],
    ],
    'affiliatedByTaxId' => [
        '56610834' => [
            'tax_id' => '56610834',
            'name' => '凌網資訊股份有限公司',
            'parents' => [['tax_id' => '16541333', 'code' => '5212', 'market' => 'TPEx', 'symbol' => '5212.TWO', 'alias' => '凌網', 'name' => '凌網科技股份有限公司']],
        ],
    ],
]);
$mDirect = pcc_match_listed_winner('96979933', '中華電信股份有限公司', $listedLookup);
assert_same(true, $mDirect['is_listed'], 'Direct listed match is_listed');
assert_same('direct', $mDirect['listed_match_type'], 'Direct listed match type');
assert_same('2412.TW', $mDirect['stock_symbol'], 'Direct listed stock symbol');

$mBranch = pcc_match_listed_winner('27950876', '中華電信股份有限公司企業客戶分公司', $listedLookup);
assert_same(true, $mBranch['is_listed'], 'Branch listed match is_listed');
assert_same('branch', $mBranch['listed_match_type'], 'Branch listed match type');
assert_same('2412', $mBranch['stock_code'], 'Branch listed stock code');

$mSub = pcc_match_listed_winner('56610834', '凌網資訊股份有限公司 (HYWEB SYSTEM SERVICES CO., LTD.)', $listedLookup);
assert_same(false, $mSub['is_listed'], 'Subsidiary is not direct listed');
assert_same(true, $mSub['is_listed_group'], 'Subsidiary is listed group');
assert_same('subsidiary', $mSub['listed_match_type'], 'Subsidiary match type');
assert_same('5212.TWO', $mSub['stock_symbol'], 'Subsidiary parent stock symbol');

$mNone = pcc_match_listed_winner('12345678', '一般未上市有限公司', $listedLookup);
assert_same(false, $mNone['is_listed_group'], 'Unlisted company remains unlisted');

// Multi-winner split award amount extraction (e.g. Taipower cable tender with 投標廠商N:決標金額)
$multiApiRec = [
    'date' => '20261230',
    'filename' => 'BDM-1-71385183.xml',
    'award_amount' => 4496371950,
    'brief' => [
        'type' => '決標公告',
        'title' => '161kV交連PE電纜及附屬器材',
        'companies' => [
            'id_key' => [
                '35412204' => ['投標廠商:投標廠商7:廠商代碼'],
                '23206102' => ['投標廠商:投標廠商5:廠商代碼'],
            ],
            'name_key' => [
                '華新麗華股份有限公司' => ['投標廠商:投標廠商7:廠商名稱', '決標品項:第9品項:得標廠商1:得標廠商'],
                '合機電線電纜股份有限公司' => ['投標廠商:投標廠商5:廠商名稱', '決標品項:第6品項:得標廠商1:得標廠商'],
            ],
        ],
    ],
    'detail' => [
        '投標廠商:投標廠商7:決標金額' => '3,080,927,850元',
        '投標廠商:投標廠商5:決標金額' => '1,415,444,100元',
    ],
];
$multiSummary = pcc_build_summary_from_api_record($multiApiRec);
$multiById = [];
foreach ($multiSummary['winners'] as $mw) {
    $multiById[$mw['company_id']] = $mw['amount'];
}
assert_same(3080927850, $multiById['35412204'] ?? null, 'Winner 7 gets individual 決標金額');
assert_same(1415444100, $multiById['23206102'] ?? null, 'Winner 5 gets individual 決標金額');

// Double-counting protection when unsplit joint tender repeats full total on every winner
$unsplitApiRec = $multiApiRec;
$unsplitApiRec['award_amount'] = 10000000;
$unsplitApiRec['detail'] = [
    '投標廠商:投標廠商7:決標金額' => '10,000,000元',
    '投標廠商:投標廠商5:決標金額' => '10,000,000元',
];
$unsplitSummary = pcc_build_summary_from_api_record($unsplitApiRec);
foreach ($unsplitSummary['winners'] as $uw) {
    assert_same(null, $uw['amount'], 'Unsplit duplicate joint amounts are cleared to null');
}
assert_same(true, count(pcc_openfun_columns()) <= 30, 'OpenFun columns stay within 30-column token limit');

// Cleanup temp directory
exec('rm -rf ' . escapeshellarg($tmpDir));

echo "All offline tests passed.\n";
