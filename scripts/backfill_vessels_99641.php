<?php
declare(strict_types=1);

/**
 * 階段 7B-2 一次性手動回補 CLI：以 99641（交通部航港局船舶動態／船籍）回填既有 vessels 船籍欄位。
 *
 * - 僅限命令列（CLI）執行；直接由 HTTP 存取一律回傳 HTTP 403。
 * - 預設下載 115 年 11 月 BIG5 CSV；支援 --url= 或 --file=。
 * - 只更新既有 vessels，絕不新增船舶列；船長／吃水／總噸位維持不動。
 * - 僅回填 NULL／空字串的 flag_country、imo_no（需有效 5～10 碼純數字且不與其他列 UNIQUE 衝突）、
 *   call_sign、vessel_type。
 * - 匹配順序：有效 IMO → 呼號（trim＋大寫精確）→ 船名（中文或英文精確；同名多艘保守跳過並計數）。
 * - 支援 --dry-run：不覆蓋 raw、不寫入 DB／sync_logs。
 * - 不放入任何 Windows 排程批次檔。
 */

date_default_timezone_set('Asia/Taipei');

if (PHP_SAPI !== 'cli' && !defined('PORTDB_SYNC_INTERNAL')) {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo '<!doctype html><html lang="zh-Hant-TW"><head><meta charset="utf-8"><title>403 存取被拒</title></head>'
        . '<body style="font-family:sans-serif;background:#0b2545;color:#e8eef7;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0">'
        . '<div style="background:#13315c;padding:32px;border-radius:14px;text-align:center;max-width:560px">'
        . '<h1 style="margin:0 0 12px">403 存取被拒</h1>'
        . '<p style="margin:0;color:#c7d5e8">99641 船舶回填腳本僅供命令列（CLI）使用，禁止由網址直接存取。</p>'
        . '</div></body></html>';
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/import_real_stage4b.php';

const BACKFILL_VESSELS_99641_DEFAULT_URL = 'https://www.motcmpb.gov.tw/ServerFile/Get/c250949a-511d-43e0-92d7-9d18f60d3718?DLCount=1';
const BACKFILL_VESSELS_99641_RAW_FILE = '99641_motcmpb_11511.csv';

function backfill_vessels_99641_raw_dir(): string
{
    return __DIR__ . '/../database/raw';
}

/**
 * 下載官方 CSV 至暫存檔：保留 SSL 憑證驗證、逾時 45 秒、禁用連線重用。
 * PHP 8.6 不呼叫已棄用的 curl_close()。
 *
 * @return array{ok:bool,http_code:int,bytes:int,error?:string}
 */
function backfill_vessels_99641_download(string $url, string $tmpPath): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'http_code' => 0, 'bytes' => 0, 'error' => 'PHP cURL 擴充未啟用，無法下載官方 OpenData。'];
    }

    $fp = @fopen($tmpPath, 'wb');
    if ($fp === false) {
        return ['ok' => false, 'http_code' => 0, 'bytes' => 0, 'error' => '無法建立暫存檔：' . basename($tmpPath)];
    }

    $curl = curl_init($url);
    if ($curl === false) {
        fclose($fp);
        @unlink($tmpPath);
        return ['ok' => false, 'http_code' => 0, 'bytes' => 0, 'error' => '無法初始化 cURL 連線。'];
    }

    curl_setopt_array($curl, [
        CURLOPT_FILE => $fp,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_USERAGENT => 'PortDbSystem/1.0 (MOTCMPB 99641 vessel backfill; educational demo)',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FORBID_REUSE => true,
        CURLOPT_HTTPHEADER => ['Accept: text/csv,application/octet-stream,*/*', 'Connection: close'],
    ]);

    $execResult = curl_exec($curl);
    $errno = curl_errno($curl);
    $curlError = curl_error($curl);
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    fclose($fp);

    $bytes = is_file($tmpPath) ? (int) filesize($tmpPath) : 0;

    if ($execResult === false || $errno !== 0) {
        $message = '下載連線失敗（cURL errno ' . $errno . '）：' . $curlError;
        if ($errno === 60) {
            $message .= '；SSL 憑證驗證失敗，請檢查 XAMPP 的 cacert.pem 憑證設定。';
        }
        return ['ok' => false, 'http_code' => $httpCode, 'bytes' => $bytes, 'error' => $message];
    }
    if ($httpCode !== 200) {
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'bytes' => $bytes,
            'error' => 'HTTP 狀態碼非 200（實際 ' . $httpCode . '），拒絕採用下載內容。',
        ];
    }
    if ($bytes <= 0) {
        return ['ok' => false, 'http_code' => $httpCode, 'bytes' => 0, 'error' => '下載檔案大小為 0 bytes，拒絕匯入。'];
    }

    $head = file_get_contents($tmpPath, false, null, 0, 1024);
    if ($head === false) {
        return ['ok' => false, 'http_code' => $httpCode, 'bytes' => $bytes, 'error' => '無法讀取暫存檔開頭內容。'];
    }
    $headCheck = str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head;
    if (preg_match('/<\s*!\s*doctype\s+html\b|<\s*html\b/i', $headCheck) === 1) {
        return ['ok' => false, 'http_code' => $httpCode, 'bytes' => $bytes, 'error' => '下載內容開頭含 HTML 錯誤頁或驗證頁，拒絕匯入。'];
    }

    return ['ok' => true, 'http_code' => $httpCode, 'bytes' => $bytes];
}

/**
 * 檢查本地檔案不是 HTML 錯誤頁且大小 > 0。
 */
function backfill_vessels_99641_assert_local_file(string $path): void
{
    if (!is_file($path)) {
        throw new RuntimeException('找不到來源檔案：' . $path);
    }
    $bytes = (int) filesize($path);
    if ($bytes <= 0) {
        throw new RuntimeException('來源檔案大小為 0 bytes：' . $path);
    }
    $head = file_get_contents($path, false, null, 0, 1024);
    if ($head === false) {
        throw new RuntimeException('無法讀取來源檔案開頭：' . $path);
    }
    $headCheck = str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head;
    if (preg_match('/<\s*!\s*doctype\s+html\b|<\s*html\b/i', $headCheck) === 1) {
        throw new RuntimeException('來源檔案開頭含 HTML 錯誤頁或驗證頁，拒絕匯入：' . basename($path));
    }
}

/**
 * 解析 99641 CSV，彙整為船舶身分並建立匹配索引。
 *
 * @return array{
 *   encoding:string,bom:bool,source_rows:int,identities:array<string,array<string,string>>,
 *   by_imo:array<string,string>,by_cs:array<string,array<string,bool>>,by_name:array<string,array<string,bool>>,
 *   valid_imo_identities:int
 * }
 */
function backfill_vessels_99641_build_source(string $path): array
{
    $csv = stage4b2_read_csv($path);
    stage4b2_assert_headers(
        $csv['headers'],
        ['船舶呼號', '英文名稱', '中文名稱', 'IMO號', '船種', '船舶國籍'],
        '99641'
    );
    if ((int) $csv['raw_count'] <= 0) {
        throw new RuntimeException('99641 無資料列，拒絕回填。');
    }

    $identities = [];
    $validImoRows = 0;
    foreach ($csv['rows'] as $idx => $row) {
        $imoRaw = trim((string) ($row['IMO號'] ?? ''));
        $imo = preg_match('/^\d{5,10}$/', $imoRaw) === 1 ? $imoRaw : '';
        if ($imo !== '') {
            $validImoRows++;
        }
        $cs = strtoupper(trim((string) ($row['船舶呼號'] ?? '')));
        $cn = trim((string) ($row['中文名稱'] ?? ''));
        $en = trim((string) ($row['英文名稱'] ?? ''));
        $flag = trim((string) ($row['船舶國籍'] ?? ''));
        $type = trim((string) ($row['船種'] ?? ''));

        if ($imo !== '') {
            $idKey = 'I:' . $imo;
        } elseif ($cs !== '' && !in_array($cs, ['NA', 'N/A'], true)) {
            $idKey = 'C:' . $cs;
        } else {
            $idKey = 'N:' . $cn . '|' . $en;
        }

        $outDate = trim((string) ($row['實際出港日'] ?? ''));
        $outTime = trim((string) ($row['實際出港時間'] ?? ''));
        $inDate = trim((string) ($row['實際進港日'] ?? ''));
        $inTime = trim((string) ($row['實際進港時間'] ?? ''));
        if ($outDate !== '') {
            $sortKey = '2:' . $outDate . $outTime;
        } elseif ($inDate !== '') {
            $sortKey = '1:' . $inDate . $inTime;
        } else {
            $sortKey = '0:' . str_pad((string) $idx, 6, '0', STR_PAD_LEFT);
        }

        $candidate = [
            'imo' => $imo,
            'cs' => $cs,
            'cn' => $cn,
            'en' => $en,
            'flag' => $flag,
            'type' => $type,
        ];

        if (!isset($identities[$idKey])) {
            $identities[$idKey] = $candidate;
            $identities[$idKey]['_sort'] = $sortKey;
            continue;
        }
        // 同一船舶身分只保留各欄最新非空值；最新列優先。
        if ($sortKey >= $identities[$idKey]['_sort']) {
            $identities[$idKey]['_sort'] = $sortKey;
            foreach ($candidate as $field => $value) {
                if ($value !== '') {
                    $identities[$idKey][$field] = $value;
                }
            }
        } else {
            foreach ($candidate as $field => $value) {
                if ($value !== '' && $identities[$idKey][$field] === '') {
                    $identities[$idKey][$field] = $value;
                }
            }
        }
    }

    $byImo = [];
    $byCs = [];
    $byName = [];
    $validImoIdentities = 0;
    foreach ($identities as $idKey => $src) {
        if ($src['imo'] !== '') {
            $byImo[$src['imo']] = $idKey;
            $validImoIdentities++;
        }
        if ($src['cs'] !== '') {
            $byCs[$src['cs']][$idKey] = true;
        }
        if ($src['cn'] !== '') {
            $byName[$src['cn']][$idKey] = true;
        }
        if ($src['en'] !== '') {
            $byName[$src['en']][$idKey] = true;
        }
    }

    return [
        'encoding' => (string) $csv['encoding'],
        'bom' => (bool) $csv['bom'],
        'source_rows' => (int) $csv['raw_count'],
        'valid_imo_rows' => $validImoRows,
        'identities' => $identities,
        'by_imo' => $byImo,
        'by_cs' => $byCs,
        'by_name' => $byName,
        'valid_imo_identities' => $validImoIdentities,
    ];
}

/**
 * 比對現有 vessels 並計算回填計畫（不寫入 DB）。
 *
 * @param array<string,mixed> $source
 * @param array<int,array<string,mixed>> $vessels
 * @return array{plans:array<int,array<string,string>>,stats:array<string,int>}
 */
function backfill_vessels_99641_plan(array $source, array $vessels): array
{
    $byImo = $source['by_imo'];
    $byCs = $source['by_cs'];
    $byName = $source['by_name'];
    $identities = $source['identities'];

    $dbCsCounts = [];
    $dbNameCounts = [];
    $usedImo = [];
    foreach ($vessels as $v) {
        $cs = strtoupper(trim((string) ($v['call_sign'] ?? '')));
        if ($cs !== '') {
            $dbCsCounts[$cs] = ($dbCsCounts[$cs] ?? 0) + 1;
        }
        $name = trim((string) ($v['vessel_name'] ?? ''));
        if ($name !== '') {
            $dbNameCounts[$name] = ($dbNameCounts[$name] ?? 0) + 1;
        }
        $imo = trim((string) ($v['imo_no'] ?? ''));
        if ($imo !== '') {
            $usedImo[$imo] = (int) $v['id'];
        }
    }

    $stats = [
        'matched' => 0,
        'matched_by_imo' => 0,
        'matched_by_call_sign' => 0,
        'matched_by_name' => 0,
        'unmatched' => 0,
        'fill_flag_country' => 0,
        'fill_imo_no' => 0,
        'fill_call_sign' => 0,
        'fill_vessel_type' => 0,
        'imo_conflicts' => 0,
        'skipped_call_sign_source_ambiguous' => 0,
        'skipped_call_sign_db_duplicate' => 0,
        'skipped_name_source_ambiguous' => 0,
        'skipped_name_db_duplicate' => 0,
        'matched_no_change' => 0,
        'updated_rows' => 0,
    ];
    $plans = [];

    foreach ($vessels as $v) {
        $id = (int) $v['id'];
        $existingImo = trim((string) ($v['imo_no'] ?? ''));
        $existingCs = trim((string) ($v['call_sign'] ?? ''));
        $existingFlag = trim((string) ($v['flag_country'] ?? ''));
        $existingType = trim((string) ($v['vessel_type'] ?? ''));
        $vesselName = trim((string) ($v['vessel_name'] ?? ''));

        $matchedKey = null;
        $method = '';
        $skipReason = null;

        // 1) 有效 IMO（純數字 5～10 碼）
        if (preg_match('/^\d{5,10}$/', $existingImo) === 1 && isset($byImo[$existingImo])) {
            $matchedKey = $byImo[$existingImo];
            $method = 'imo';
        }

        // 2) 呼號（trim＋大寫精確）
        if ($matchedKey === null) {
            $csUpper = strtoupper(trim($existingCs));
            if ($csUpper !== '' && isset($byCs[$csUpper])) {
                $sourceCandidates = count($byCs[$csUpper]);
                $dbCandidates = (int) ($dbCsCounts[$csUpper] ?? 0);
                if ($sourceCandidates > 1) {
                    $stats['skipped_call_sign_source_ambiguous']++;
                    $skipReason = 'call_sign_source_ambiguous';
                } elseif ($dbCandidates > 1) {
                    $stats['skipped_call_sign_db_duplicate']++;
                    $skipReason = 'call_sign_db_duplicate';
                } else {
                    $matchedKey = (string) array_key_first($byCs[$csUpper]);
                    $method = 'call_sign';
                }
            }
        }

        // 3) 船名（中文或英文精確；同名多艘保守跳過並計數）
        if ($matchedKey === null && $skipReason === null) {
            if ($vesselName !== '' && isset($byName[$vesselName])) {
                $sourceCandidates = count($byName[$vesselName]);
                $dbCandidates = (int) ($dbNameCounts[$vesselName] ?? 0);
                if ($sourceCandidates > 1) {
                    $stats['skipped_name_source_ambiguous']++;
                    $skipReason = 'name_source_ambiguous';
                } elseif ($dbCandidates > 1) {
                    $stats['skipped_name_db_duplicate']++;
                    $skipReason = 'name_db_duplicate';
                } else {
                    $matchedKey = (string) array_key_first($byName[$vesselName]);
                    $method = 'name';
                }
            }
        }

        if ($skipReason !== null) {
            continue;
        }
        if ($matchedKey === null || !isset($identities[$matchedKey])) {
            $stats['unmatched']++;
            continue;
        }

        $stats['matched']++;
        if ($method === 'imo') {
            $stats['matched_by_imo']++;
        } elseif ($method === 'call_sign') {
            $stats['matched_by_call_sign']++;
        } elseif ($method === 'name') {
            $stats['matched_by_name']++;
        }

        $src = $identities[$matchedKey];
        $changes = [];
        if ($existingFlag === '' && $src['flag'] !== '') {
            $changes['flag_country'] = $src['flag'];
            $stats['fill_flag_country']++;
        }
        if ($existingImo === '' && $src['imo'] !== '' && preg_match('/^\d{5,10}$/', $src['imo']) === 1) {
            $owner = $usedImo[$src['imo']] ?? null;
            if ($owner !== null && $owner !== $id) {
                $stats['imo_conflicts']++;
            } else {
                $changes['imo_no'] = $src['imo'];
                $usedImo[$src['imo']] = $id;
                $stats['fill_imo_no']++;
            }
        }
        $srcCs = in_array($src['cs'], ['NA', 'N/A'], true) ? '' : $src['cs'];
        if ($existingCs === '' && $srcCs !== '') {
            $changes['call_sign'] = $srcCs;
            $stats['fill_call_sign']++;
        }
        if ($existingType === '' && $src['type'] !== '') {
            $changes['vessel_type'] = $src['type'];
            $stats['fill_vessel_type']++;
        }

        if ($changes === []) {
            $stats['matched_no_change']++;
            continue;
        }
        $stats['updated_rows']++;
        $plans[$id] = [
            'id' => (string) $id,
            'vessel_name' => $vesselName,
            'method' => $method,
            'changes' => $changes,
        ];
    }

    return ['plans' => $plans, 'stats' => $stats];
}

/**
 * @param array<int,string> $argv
 */
function backfill_vessels_99641_run(array $argv = []): int
{
    $dryRun = false;
    $url = BACKFILL_VESSELS_99641_DEFAULT_URL;
    $file = null;
    foreach (array_slice($argv, 1) as $arg) {
        $argStr = (string) $arg;
        if ($argStr === '--dry-run') {
            $dryRun = true;
        } elseif (str_starts_with($argStr, '--url=')) {
            $url = trim(substr($argStr, 6));
            if ($url === '') {
                fwrite(STDERR, '--url= 不可為空。' . PHP_EOL);
                return 2;
            }
        } elseif (str_starts_with($argStr, '--file=')) {
            $file = trim(substr($argStr, 7));
            if ($file === '') {
                fwrite(STDERR, '--file= 不可為空。' . PHP_EOL);
                return 2;
            }
        } elseif ($argStr === '--help' || $argStr === '-h') {
            echo '用法：php scripts/backfill_vessels_99641.php [--dry-run] [--url=網址 | --file=路徑]' . PHP_EOL;
            echo '  --dry-run   只驗證與比對，不覆蓋 raw、不寫入 DB／sync_logs' . PHP_EOL;
            echo '  --url=網址  改用指定網址下載（預設官方 115 年 11 月 BIG5 CSV）' . PHP_EOL;
            echo '  --file=路徑 改用本機 CSV 檔案（支援 BIG5／UTF-8）' . PHP_EOL;
            echo '  無參數      下載官方檔案、比對既有 vessels 並回填 NULL／空字串欄位' . PHP_EOL;
            return 0;
        } else {
            fwrite(STDERR, '不支援的參數：' . $argStr . '（可使用 --dry-run、--url=、--file= 或 --help）' . PHP_EOL);
            return 2;
        }
    }
    $urlExplicit = false;
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with((string) $arg, '--url=')) {
            $urlExplicit = true;
            break;
        }
    }
    if ($file !== null && $urlExplicit) {
        fwrite(STDERR, '--url= 與 --file= 不可同時指定。' . PHP_EOL);
        return 2;
    }
    if ($file === null && preg_match('/^https?:\/\//i', $url) !== 1) {
        fwrite(STDERR, '--url= 僅接受 http:// 或 https:// 網址。' . PHP_EOL);
        return 2;
    }

    $runStartedAt = date('Y-m-d H:i:s');
    echo '=== 99641 船舶船籍回填（BACKFILL:99641） ===' . PHP_EOL;
    echo '執行時間：' . $runStartedAt . '（Asia/Taipei）' . PHP_EOL;
    echo '模式：' . ($dryRun ? '--dry-run（不覆蓋 raw、不寫入 DB／sync_logs）' : '正式回填') . PHP_EOL;
    echo '來源：' . ($file !== null ? '本機檔案 ' . $file : $url) . PHP_EOL;

    $rawDir = backfill_vessels_99641_raw_dir();
    if (!is_dir($rawDir) && !@mkdir($rawDir, 0775, true)) {
        fwrite(STDERR, '[backfill_vessels_99641] 無法建立原始檔目錄：' . $rawDir . PHP_EOL);
        return 1;
    }

    $pdo = null;
    $tmpFiles = [];
    $downloadedTmpPath = null;
    $sourcePath = null;
    $rawTargetPath = $rawDir . DIRECTORY_SEPARATOR . BACKFILL_VESSELS_99641_RAW_FILE;
    $rawInstalled = false;
    $rawBytes = null;
    $encodingDetected = null;
    try {
        $pdo = db();

        if ($file !== null) {
            backfill_vessels_99641_assert_local_file($file);
            $sourcePath = $file;
            $rawBytes = file_get_contents($file);
            if ($rawBytes === false) {
                throw new RuntimeException('無法讀取本機來源檔案：' . $file);
            }
        } else {
            $downloadedTmpPath = $rawDir . DIRECTORY_SEPARATOR . '.tmp_99641_' . bin2hex(random_bytes(6)) . '.part';
            $tmpFiles[] = $downloadedTmpPath;
            $download = backfill_vessels_99641_download($url, $downloadedTmpPath);
            if (!$download['ok']) {
                throw new RuntimeException('99641 下載失敗：' . (string) ($download['error'] ?? '未知錯誤'));
            }
            $sourcePath = $downloadedTmpPath;
            echo '下載大小：' . (int) $download['bytes'] . ' bytes' . PHP_EOL;
        }

        $source = backfill_vessels_99641_build_source($sourcePath);
        $encodingDetected = $source['encoding'] . ($source['bom'] ? ' BOM' : '');
        echo '編碼=' . $encodingDetected . '；來源資料列=' . $source['source_rows']
            . '；船舶身分=' . count($source['identities'])
            . '；有效 IMO 身分=' . $source['valid_imo_identities'] . PHP_EOL;

        // 正式模式在交易內以 FOR UPDATE 鎖定 vessels 後再比對，確保只更新既有列且不受併發影響。
        if (!$dryRun) {
            $pdo->beginTransaction();
            $stmtV = $pdo->query('SELECT id, imo_no, call_sign, vessel_name, vessel_type, flag_country, length_m, draft_m, gross_tonnage FROM vessels ORDER BY id FOR UPDATE');
        } else {
            $stmtV = $pdo->query('SELECT id, imo_no, call_sign, vessel_name, vessel_type, flag_country, length_m, draft_m, gross_tonnage FROM vessels ORDER BY id');
        }
        $vessels = $stmtV->fetchAll(PDO::FETCH_ASSOC);
        $vesselCountBefore = count($vessels);

        $planned = backfill_vessels_99641_plan($source, $vessels);
        $stats = $planned['stats'];
        $plans = $planned['plans'];

        echo PHP_EOL . '--- 匹配與預計回填 ---' . PHP_EOL;
        echo '既有 vessels=' . $vesselCountBefore . '（只更新、不新增）' . PHP_EOL;
        echo '匹配=' . $stats['matched']
            . '（IMO=' . $stats['matched_by_imo']
            . '、呼號=' . $stats['matched_by_call_sign']
            . '、船名=' . $stats['matched_by_name'] . '）'
            . '；未匹配=' . $stats['unmatched'] . PHP_EOL;
        echo '可回填欄位：flag_country=' . $stats['fill_flag_country']
            . '、imo_no=' . $stats['fill_imo_no']
            . '、call_sign=' . $stats['fill_call_sign']
            . '、vessel_type=' . $stats['fill_vessel_type'] . PHP_EOL;
        echo 'IMO 衝突（UNIQUE）跳過=' . $stats['imo_conflicts']
            . '；呼號歧義／重複目標跳過=' . ($stats['skipped_call_sign_source_ambiguous'] + $stats['skipped_call_sign_db_duplicate'])
            . '（來源多身分=' . $stats['skipped_call_sign_source_ambiguous']
            . '、DB 多列同呼號=' . $stats['skipped_call_sign_db_duplicate'] . '）'
            . '；船名同名歧義跳過=' . ($stats['skipped_name_source_ambiguous'] + $stats['skipped_name_db_duplicate'])
            . '（來源多身分=' . $stats['skipped_name_source_ambiguous']
            . '、DB 多列同名=' . $stats['skipped_name_db_duplicate'] . '）' . PHP_EOL;
        echo '匹配但無欄位可補=' . $stats['matched_no_change']
            . '；預計更新列數=' . $stats['updated_rows'] . PHP_EOL;
        echo 'length_m／draft_m／gross_tonnage 維持不動（不從 99641 補值；既有 NULL 保留 NULL）' . PHP_EOL;
        if ($plans !== []) {
            echo '預計回填樣本（最多前 5 筆）：' . PHP_EOL;
            $shown = 0;
            foreach ($plans as $plan) {
                $changeParts = [];
                foreach ($plan['changes'] as $field => $value) {
                    $changeParts[] = $field . '=' . $value;
                }
                echo '  id=' . $plan['id'] . ' ' . $plan['vessel_name'] . '（' . $plan['method'] . '）→ '
                    . implode('、', $changeParts) . PHP_EOL;
                if (++$shown >= 5) {
                    break;
                }
            }
        }

        if ($dryRun) {
            echo PHP_EOL . '=== --dry-run 完成：未覆蓋 raw、未寫入 DB／sync_logs ===' . PHP_EOL;
            return 0;
        }

        // 僅更新計畫中需補值的欄位（每欄獨立 prepared statement，僅更新既有 id）。
        $fieldSql = [
            'flag_country' => 'UPDATE vessels SET flag_country = :value WHERE id = :id',
            'imo_no' => 'UPDATE vessels SET imo_no = :value WHERE id = :id',
            'call_sign' => 'UPDATE vessels SET call_sign = :value WHERE id = :id',
            'vessel_type' => 'UPDATE vessels SET vessel_type = :value WHERE id = :id',
        ];
        $fieldStmts = [];
        foreach ($fieldSql as $field => $sql) {
            $fieldStmts[$field] = $pdo->prepare($sql);
        }
        $updatedVessels = 0;
        foreach ($plans as $plan) {
            $id = (int) $plan['id'];
            foreach ($plan['changes'] as $field => $value) {
                if (!isset($fieldStmts[$field])) {
                    throw new RuntimeException('不在白名單的更新欄位：' . $field);
                }
                $fieldStmts[$field]->execute([':value' => $value, ':id' => $id]);
            }
            $updatedVessels++;
        }
        $pdo->commit();

        // 交易提交後才原子替換／寫入 raw，確保 DB 失敗不覆蓋既有 raw。
        $sourceIsRawTarget = realpath($sourcePath) !== false && realpath($rawTargetPath) !== false
            && realpath($sourcePath) === realpath($rawTargetPath);
        if ($downloadedTmpPath !== null) {
            if (!@rename($downloadedTmpPath, $rawTargetPath)) {
                throw new RuntimeException('暫存檔原子替換失敗：' . basename($downloadedTmpPath) . ' → ' . BACKFILL_VESSELS_99641_RAW_FILE);
            }
            $tmpFiles = array_values(array_filter($tmpFiles, static fn (string $p): bool => $p !== $downloadedTmpPath));
            $rawInstalled = true;
        } elseif (!$sourceIsRawTarget) {
            if ($rawBytes === null) {
                throw new RuntimeException('找不到可寫入 raw 的來源位元組。');
            }
            $writeTmp = $rawDir . DIRECTORY_SEPARATOR . '.tmp_99641_' . bin2hex(random_bytes(6)) . '.part';
            $tmpFiles[] = $writeTmp;
            if (file_put_contents($writeTmp, $rawBytes) === false) {
                throw new RuntimeException('無法建立 raw 暫存檔：' . basename($writeTmp));
            }
            if (!@rename($writeTmp, $rawTargetPath)) {
                throw new RuntimeException('暫存檔原子替換失敗：' . basename($writeTmp) . ' → ' . BACKFILL_VESSELS_99641_RAW_FILE);
            }
            $tmpFiles = array_values(array_filter($tmpFiles, static fn (string $p): bool => $p !== $writeTmp));
            $rawInstalled = true;
        }

        $note = '99641 船籍回填（115 年 11 月 BIG5 CSV）：來源列=' . $source['source_rows']
            . '、船舶身分=' . count($source['identities'])
            . '、有效 IMO 身分=' . $source['valid_imo_identities']
            . '；既有 vessels=' . $vesselCountBefore . '（絕不新增）'
            . '；匹配=' . $stats['matched']
            . '（IMO=' . $stats['matched_by_imo']
            . '、呼號=' . $stats['matched_by_call_sign']
            . '、船名=' . $stats['matched_by_name'] . '）'
            . '、未匹配=' . $stats['unmatched']
            . '；回填 flag_country=' . $stats['fill_flag_country']
            . '、imo_no=' . $stats['fill_imo_no']
            . '、call_sign=' . $stats['fill_call_sign']
            . '、vessel_type=' . $stats['fill_vessel_type']
            . '（僅 NULL／空字串）'
            . '；IMO UNIQUE 衝突跳過=' . $stats['imo_conflicts']
            . '；呼號歧義／重複目標跳過=' . ($stats['skipped_call_sign_source_ambiguous'] + $stats['skipped_call_sign_db_duplicate'])
            . '（來源多身分=' . $stats['skipped_call_sign_source_ambiguous']
            . '、DB 多列同呼號=' . $stats['skipped_call_sign_db_duplicate'] . '）'
            . '；船名同名歧義跳過=' . ($stats['skipped_name_source_ambiguous'] + $stats['skipped_name_db_duplicate'])
            . '（來源多身分=' . $stats['skipped_name_source_ambiguous']
            . '、DB 多列同名=' . $stats['skipped_name_db_duplicate'] . '）'
            . '；匹配但無欄位可補=' . $stats['matched_no_change']
            . '；實際更新列數=' . $updatedVessels
            . '；length_m／draft_m／gross_tonnage 維持不動'
            . '；raw=' . BACKFILL_VESSELS_99641_RAW_FILE;
        stage4b2_log($pdo, 'BACKFILL:99641', 'SUCCESS', $updatedVessels, $encodingDetected, $note, $runStartedAt);

        echo PHP_EOL . '--- 正式回填結果 ---' . PHP_EOL;
        echo '交易已提交：實際更新列數=' . $updatedVessels . '（vessels 未新增任何列）' . PHP_EOL;
        echo 'raw ' . ($rawInstalled ? '已原子寫入：' : '已存在且未變更：') . BACKFILL_VESSELS_99641_RAW_FILE . PHP_EOL;
        echo 'sync_logs 已寫入：BACKFILL:99641（SUCCESS）' . PHP_EOL;
        echo '=== 回填完成 ===' . PHP_EOL;
        return 0;
    } catch (Throwable $e) {
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, '[backfill_vessels_99641] 回填失敗，已中止：' . $e->getMessage() . PHP_EOL);
        if (!$dryRun && $pdo instanceof PDO) {
            stage4b2_log($pdo, 'BACKFILL:99641', 'FAILED', 0, $encodingDetected, '回填失敗：' . $e->getMessage(), $runStartedAt);
        }
        return 1;
    } finally {
        foreach ($tmpFiles as $tmpFile) {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    exit(backfill_vessels_99641_run($_SERVER['argv'] ?? []));
}
