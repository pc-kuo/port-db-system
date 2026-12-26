<?php
declare(strict_types=1);

/**
 * 階段 5A／7B-2／8C-1：月報（8365／8368／8369／8366）、年報（43488／43479／43490／43480／43489／157870）
 * 與各港碼頭設施（100783／73218／8133／67140）官方直連自動下載與匯入。
 *
 * - 直接由 HTTP 網頁請求存取本檔一律回傳 HTTP 403。
 * - 僅供 CLI 直接執行，或由未來後台頁面定義 PORTDB_SYNC_INTERNAL 後 require 引入。
 * - 下載流程：cURL（保留 SSL 憑證驗證、逾時 45 秒、禁用連線重用）→ 暫存檔 → 檢查 HTTP 200／大小／非 HTML
 *   → 唯讀轉碼與欄位／資料列驗證 → 解析清洗 → 通過後才 rename 原子替換 raw → 單一交易冪等匯入。
 * - 任一步驟失敗：刪除暫存檔、保留既有 raw 與既有 DB 資料、寫入 sync_logs FAILED，不中斷其他來源。
 * - --dry-run：只下載至暫存檔完成驗證、刪除暫存檔；不覆蓋 raw、不寫入 DB、不寫 sync_logs。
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
        . '<p style="margin:0;color:#c7d5e8">月報與碼頭自動同步模組僅供命令列（CLI）或後台管理頁面內部呼叫，禁止由網址直接存取。</p>'
        . '</div></body></html>';
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/import_real_stage4b.php';

/**
 * 正式官方直連來源清單（來自階段 4B-1 已驗證之免登入直連網址）。
 *
 * @return array<string, array<string, mixed>>
 */
function monthly_open_data_sources(): array
{
    return [
        '8365' => [
            'source_name' => 'AUTO_MONTHLY:8365',
            'label' => '8365 高雄／基隆港進港艘次與總噸位',
            'url' => 'https://www.twport.com.tw/fapi/opendata?id=13869',
            'raw_file' => '8365_vessel_calls.csv',
            'expected_encoding' => 'UTF-8',
            'required_headers' => ['年月', '港口別', '進港艘次-總計', '進港總噸位-總計'],
            'annual_fixed' => false,
        ],
        '8368' => [
            'source_name' => 'AUTO_MONTHLY:8368',
            'label' => '8368 高雄／基隆港貨櫃 TEU',
            'url' => 'https://www.twport.com.tw/fapi/opendata?id=13878',
            'raw_file' => '8368_container_teu.csv',
            'expected_encoding' => 'UTF-8',
            'required_headers' => ['年月', '港口別', '總計'],
            'annual_fixed' => false,
        ],
        '8369' => [
            'source_name' => 'AUTO_MONTHLY:8369',
            'label' => '8369 高雄／基隆港貨物吞吐量',
            'url' => 'https://www.twport.com.tw/fapi/opendata?id=13875',
            'raw_file' => '8369_cargo_throughput.csv',
            'expected_encoding' => 'UTF-8',
            'required_headers' => ['年月', '港口別', '總計'],
            'annual_fixed' => false,
        ],
        '8366' => [
            'source_name' => 'AUTO_MONTHLY:8366',
            'label' => '8366 高雄／基隆港郵輪旅客人次',
            'url' => 'https://www.twport.com.tw/fapi/opendata?id=13879&format=csv',
            'raw_file' => '8366_cruise_passengers.csv',
            'expected_encoding' => 'UTF-8',
            'required_headers' => ['年月', '高雄港郵輪母港人次', '高雄港郵輪掛靠港人次', '基隆港郵輪母港人次', '基隆港郵輪掛靠港人次'],
            'annual_fixed' => false,
        ],
        '43488' => [
            'source_name' => 'AUTO_MONTHLY:43488',
            'label' => '43488 基隆港門哨進出車輛（民國 114 年固定資源）',
            'url' => 'https://www.twport.com.tw/fapi/opendata?id=15741&format=csv',
            'raw_file' => '43488_kel_gate_vehicles_114.csv',
            'expected_encoding' => 'BIG5',
            'required_headers' => ['月份', '進出', 'Total'],
            'annual_fixed' => true,
        ],
        '43479' => [
            'source_name' => 'AUTO_MONTHLY:43479',
            'label' => '43479 高雄港門哨進出車輛（民國 114 年固定資源）',
            'url' => 'https://www.twport.com.tw/fapi/opendata?id=15742&format=csv',
            'raw_file' => '43479_kaohsiung_gate_114.csv',
            'expected_encoding' => 'UTF-8',
            'required_headers' => ['月份', '進出'],
            'annual_fixed' => true,
        ],
        '100783' => [
            'source_name' => 'AUTO_MONTHLY:100783',
            'label' => '100783 高雄港碼頭設施',
            'url' => 'https://kh.twport.com.tw/fapi/opendata?id=13980&format=csv',
            'raw_file' => '100783_khh_berth_facilities.csv',
            'expected_encoding' => 'UTF-8',
            'required_headers' => ['碼頭編號', '長度公尺', '寬度公尺', '使用水深公尺', '碼頭類別', '使用單位/財產單位', '備註'],
            'annual_fixed' => false,
        ],
        '73218' => [
            'source_name' => 'AUTO_MONTHLY:73218',
            'label' => '73218 基隆港碼頭設施',
            'url' => 'https://kl.twport.com.tw/fapi/opendata?id=13658',
            'raw_file' => '73218_keelung_berths.csv',
            'expected_encoding' => 'UTF-8',
            'required_headers' => ['碼頭類別', '碼頭區及編號', '長度', '深度', '裝卸機具', '後線土地使用情形'],
            'annual_fixed' => false,
        ],
        '8133' => [
            'source_name' => 'AUTO_MONTHLY:8133',
            'label' => '8133 臺中港區碼頭設施',
            'url' => 'https://tc.twport.com.tw/fapi/opendata?id=13535',
            'raw_file' => '8133_taichung_berths.csv',
            'expected_encoding' => 'UTF-8',
            'required_headers' => ['碼頭區及編號', '碼頭類別', '長度', '深度', '裝卸機具', '後線土地使用情形', '設施'],
            'annual_fixed' => false,
        ],
        '67140' => [
            'source_name' => 'AUTO_MONTHLY:67140',
            'label' => '67140 花蓮港區碼頭設施',
            'url' => 'https://hl.twport.com.tw/fapi/opendata?id=13564&format=csv',
            'raw_file' => '67140_hualien_berths.csv',
            'expected_encoding' => 'UTF-8',
            'required_headers' => ['碼頭名稱', '長度公尺', '設計深度公尺', '可靠泊水深公尺', '泊船噸位', '船舶加水設施', '岸水岸電設施', '地表水設施', '用途說明'],
            'annual_fixed' => false,
        ],
        '43490' => [
            'source_name' => 'AUTO_MONTHLY:43490',
            'label' => '43490 臺北港門哨進出車輛（民國 114 年固定資源）',
            'url' => 'https://www.twport.com.tw/fapi/opendata?id=15743&format=csv',
            'raw_file' => '43490_tpe_gate_vehicles_114.csv',
            'expected_encoding' => 'BIG5',
            'required_headers' => ['月份', '進出', 'Total'],
            'annual_fixed' => true,
        ],
        '43480' => [
            'source_name' => 'AUTO_MONTHLY:43480',
            'label' => '43480 臺中港門哨進出車輛（民國 114 年固定資源）',
            'url' => 'https://www.twport.com.tw/fapi/opendata?id=15744&format=csv',
            'raw_file' => '43480_taichung_gate_vehicles_114.csv',
            'expected_encoding' => 'BIG5',
            'required_headers' => ['月份', '進出', 'Total'],
            'annual_fixed' => true,
        ],
        '43489' => [
            'source_name' => 'AUTO_MONTHLY:43489',
            'label' => '43489 花蓮港門哨進出車輛（民國 114 年固定資源）',
            'url' => 'https://www.twport.com.tw/fapi/opendata?id=15740&format=csv',
            'raw_file' => '43489_hualien_gate_vehicles_114.csv',
            'expected_encoding' => 'BIG5',
            'required_headers' => ['月份', '進出', 'Total'],
            'annual_fixed' => true,
        ],
        '157870' => [
            'source_name' => 'AUTO_MONTHLY:157870',
            'label' => '157870 安平港門哨進出車輛（民國 114 年固定資源）',
            'url' => 'https://www.twport.com.tw/fapi/opendata?id=15739&format=csv',
            'raw_file' => '157870_anping_gate_vehicles_114.csv',
            'expected_encoding' => 'BIG5',
            'required_headers' => ['月份', '進出', 'Total'],
            'annual_fixed' => true,
        ],
    ];
}

function monthly_open_data_raw_dir(): string
{
    return __DIR__ . '/../database/raw';
}

/**
 * 正規化月報／年報來源篩選清單（合法代號：8365／8368／8369／8366／43488／43479／100783／73218／
 * 8133／67140／43490／43480／43489／157870）。
 * - null 代表不篩選（執行全部 14 來源）。
 * - 空陣列、空白代號或未支援代號一律拋出 InvalidArgumentException。
 *
 * @param array<int, mixed>|null $onlySources
 * @return array<int, string>|null
 */
function monthly_open_data_normalize_source_keys(?array $onlySources): ?array
{
    if ($onlySources === null) {
        return null;
    }
    $allowed = array_map('strval', array_keys(monthly_open_data_sources()));
    $normalized = [];
    foreach ($onlySources as $rawKey) {
        if (!is_string($rawKey) && !is_int($rawKey)) {
            throw new InvalidArgumentException('--sources 來源代號格式不正確；合法代號：' . implode('、', $allowed) . '。');
        }
        $key = trim((string) $rawKey);
        if ($key === '') {
            throw new InvalidArgumentException('--sources 不可包含空白來源代號；合法代號：' . implode('、', $allowed) . '。');
        }
        if (!in_array($key, $allowed, true)) {
            throw new InvalidArgumentException('不支援的 --sources 來源代號：' . $key . '（合法代號：' . implode('、', $allowed) . '）。');
        }
        if (!in_array($key, $normalized, true)) {
            $normalized[] = $key;
        }
    }
    if ($normalized === []) {
        throw new InvalidArgumentException('--sources 不可為空；合法代號：' . implode('、', $allowed) . '。');
    }
    return $normalized;
}

/**
 * 以 cURL 下載至暫存檔；保留 SSL 憑證驗證，逾時 45 秒。
 * 注意：PHP 8.6 不呼叫已棄用的 curl_close()。
 *
 * @return array{ok:bool,http_code:int,bytes:int,error?:string}
 */
function monthly_open_data_download(string $url, string $tmpPath): array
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
        CURLOPT_USERAGENT => 'PortDbSystem/1.0 (TWPort monthly OpenData sync; educational demo)',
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
            $message .= '；SSL 憑證驗證失敗，請檢查 XAMPP 的 cacert.pem 憑證設定（php.ini 的 curl.cainfo／openssl.cafile 是否指向有效憑證檔）。';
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
        return ['ok' => false, 'http_code' => $httpCode, 'bytes' => $bytes, 'error' => '下載檔案大小為 0 bytes，拒絕匯入。'];
    }

    return ['ok' => true, 'http_code' => $httpCode, 'bytes' => $bytes];
}

/**
 * 唯讀驗證暫存檔：非 HTML、可轉碼、必要欄位齊全、資料列數 > 0。
 * 不覆寫暫存檔，也不寫入資料庫。
 *
 * @param array<string, mixed> $sourceDef
 * @return array{bytes:int,encoding:string,bom:bool,headers_count:int,data_rows:int}
 */
function monthly_open_data_validate_download(string $tmpPath, array $sourceDef): array
{
    if (!is_file($tmpPath)) {
        throw new RuntimeException('找不到暫存下載檔：' . basename($tmpPath));
    }
    $bytes = (int) filesize($tmpPath);
    if ($bytes <= 0) {
        throw new RuntimeException('下載檔案大小為 0 bytes。');
    }

    $head = file_get_contents($tmpPath, false, null, 0, 1024);
    if ($head === false) {
        throw new RuntimeException('無法讀取暫存檔開頭內容。');
    }
    $headCheck = str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head;
    if (preg_match('/<\s*!\s*doctype\s+html\b|<\s*html\b/i', $headCheck) === 1) {
        throw new RuntimeException('下載內容開頭含 HTML 錯誤頁或驗證頁（<!doctype html／<html），拒絕匯入。');
    }

    $csv = stage4b2_read_csv($tmpPath);
    stage4b2_assert_headers($csv['headers'], (array) $sourceDef['required_headers'], (string) $sourceDef['raw_file']);
    if ((int) $csv['raw_count'] <= 0) {
        throw new RuntimeException('CSV 資料列數為 0，拒絕匯入。');
    }

    return [
        'bytes' => $bytes,
        'encoding' => (string) $csv['encoding'],
        'bom' => (bool) $csv['bom'],
        'headers_count' => count($csv['headers']),
        'data_rows' => (int) $csv['raw_count'],
    ];
}

/**
 * 組合正式成功寫入 sync_logs 的備註文字（含下載大小、編碼、筆數與清洗摘要）。
 *
 * @param array<string,mixed> $prepared
 * @param array<string,mixed> $import
 * @param array<string,mixed> $sourceDef
 */
function monthly_open_data_success_note(
    string $sourceKey,
    array $prepared,
    array $import,
    int $downloadBytes,
    string $encodingDetected,
    array $sourceDef
): string {
    $meta = (array) ($prepared['meta'] ?? []);
    $parts = [
        '下載大小=' . $downloadBytes . ' bytes',
        '編碼=' . $encodingDetected,
        '原始資料列=' . (int) ($meta['total_rows'] ?? 0),
        '解析目標列=' . (int) ($meta['target_rows'] ?? count((array) ($prepared['rows'] ?? []))),
    ];

    if ($sourceKey === '8366') {
        $parts[] = '郵輪旅客人次＝郵輪母港人次＋郵輪掛靠港人次（去空白／逗號轉整數）';
        $parts[] = '7 個國際商港（TWKHH／TWKEL／TWTPE／TWTXG／TWHUN／TWSUO／TWAPG）；來源月數=' . (int) ($meta['source_months'] ?? 0) . '（2012-01～2026-10，2001-01～2011-12 維持 NULL）';
        $parts[] = '僅更新 cruise_passengers，不覆蓋其他欄位';
        $parts[] = '無既有月份列略過=' . (int) ($import['skipped_missing'] ?? 0);
    } elseif ($sourceKey === '43488') {
        $parts[] = '年度固定資源（民國 114 年→stat_year=2025，僅 TWKEL）';
        $parts[] = '合計欄=' . (string) ($meta['total_column'] ?? '');
        $parts[] = '年度合計=' . number_format((int) ($meta['annual_total'] ?? 0)) . '（12 個月 In+Out 加總校驗一致）';
        $parts[] = '略過年度合計列=' . (int) ($meta['skipped_total'] ?? 0);
        $parts[] = '月份明細列=' . (int) ($meta['target_rows'] ?? 0);
    } elseif ($sourceKey === '43479') {
        $parts[] = '年度固定資源（民國 114 年→stat_year=2025，僅 TWKHH）';
        $parts[] = '合計欄=' . (string) ($meta['total_column'] ?? '');
        $parts[] = '年度合計=' . number_format((int) ($meta['annual_total'] ?? 0)) . '（官方年度合計 9,639,316 校驗一致）';
        $parts[] = '略過年度合計列=' . (int) ($meta['skipped_total'] ?? 0);
        $parts[] = '月份明細列=' . (int) ($meta['target_rows'] ?? 0);
    } elseif (in_array($sourceKey, ['43490', '43480', '43489', '157870'], true)) {
        $gatePorts = ['43490' => 'TWTPE', '43480' => 'TWTXG', '43489' => 'TWHUN', '157870' => 'TWAPG'];
        $parts[] = '年度固定資源（民國 114 年→stat_year=2025，僅 ' . $gatePorts[$sourceKey] . '）';
        $parts[] = '合計欄=' . (string) ($meta['total_column'] ?? '');
        $parts[] = '年度合計=' . number_format((int) ($meta['annual_total'] ?? 0)) . '（12 個月 In+Out 加總校驗一致）';
        $parts[] = '略過年度合計列=' . (int) ($meta['skipped_total'] ?? 0);
        $parts[] = '月份明細列=' . (int) ($meta['target_rows'] ?? 0);
        $parts[] = '僅更新既有月份 gate_vehicles，保留既有 data_source';
    } elseif ($sourceKey === '8133') {
        $statusCounts = (array) ($meta['status_counts'] ?? []);
        $parts[] = '碼頭類別封閉白名單映射（OPERATIONAL／NON_OPERATIONAL）';
        $parts[] = '長度清洗 each／千分位、深度負值轉正與範圍取最小值=' . (int) ($meta['depth_range_count'] ?? 0);
        $parts[] = '同碼重複列以序號後綴區隔=' . (int) ($meta['duplicate_disambiguated'] ?? 0);
        $parts[] = '空白碼頭列略過=' . (int) ($meta['skipped_blank_rows'] ?? 0);
        $parts[] = '清洗格數=' . (int) ($meta['cleaned_count'] ?? 0);
        $parts[] = '狀態 ACTIVE=' . (int) ($statusCounts['ACTIVE'] ?? 0)
            . '、MAINTENANCE=' . (int) ($statusCounts['MAINTENANCE'] ?? 0)
            . '、CLOSED=' . (int) ($statusCounts['CLOSED'] ?? 0);
        $parts[] = '保留既有示範碼頭列（不 DELETE）';
    } elseif ($sourceKey === '67140') {
        $statusCounts = (array) ($meta['status_counts'] ?? []);
        $parts[] = '用途說明封閉白名單映射（OPERATIONAL／NON_OPERATIONAL）';
        $parts[] = 'depth_m 採可靠泊水深公尺；噸位＝清洗後合計 ' . number_format((int) ($meta['tonnage_total'] ?? 0)) . '（schema 無噸位欄位，不寫入）';
        $parts[] = '設施欄清洗格數=' . (int) ($meta['facility_cleaned_cells'] ?? 0)
            . '、非白名單值=' . count((array) ($meta['facility_unknown'] ?? []));
        $parts[] = '清洗格數=' . (int) ($meta['cleaned_count'] ?? 0);
        $parts[] = '狀態 ACTIVE=' . (int) ($statusCounts['ACTIVE'] ?? 0)
            . '、MAINTENANCE=' . (int) ($statusCounts['MAINTENANCE'] ?? 0)
            . '、CLOSED=' . (int) ($statusCounts['CLOSED'] ?? 0);
        $parts[] = '保留既有示範碼頭列（不 DELETE）';
    } elseif ($sourceKey === '100783') {
        $statusCounts = (array) ($meta['status_counts'] ?? []);
        $parts[] = '碼頭類別封閉對照表 STAGE4B2_CATEGORY_MAP';
        $parts[] = '清洗格數=' . (int) ($meta['cleaned_count'] ?? 0) . '（非數字／範圍字串轉 NULL）';
        $parts[] = '狀態 ACTIVE=' . (int) ($statusCounts['ACTIVE'] ?? 0)
            . '、MAINTENANCE=' . (int) ($statusCounts['MAINTENANCE'] ?? 0)
            . '、CLOSED=' . (int) ($statusCounts['CLOSED'] ?? 0);
        $parts[] = '保留既有示範碼頭列（不 DELETE）';
    } elseif ($sourceKey === '73218') {
        $statusCounts = (array) ($meta['status_counts'] ?? []);
        $parts[] = '碼頭類別白名單映射（OPERATIONAL／NON_OPERATIONAL）';
        $parts[] = '深度範圍字串取最小值=' . (int) ($meta['depth_range_count'] ?? 0);
        $parts[] = '同碼重複列以類別後綴區隔=' . (int) ($meta['duplicate_disambiguated'] ?? 0);
        $parts[] = '清洗格數=' . (int) ($meta['cleaned_count'] ?? 0);
        $parts[] = '狀態 ACTIVE=' . (int) ($statusCounts['ACTIVE'] ?? 0)
            . '、MAINTENANCE=' . (int) ($statusCounts['MAINTENANCE'] ?? 0)
            . '、CLOSED=' . (int) ($statusCounts['CLOSED'] ?? 0);
        $parts[] = '保留既有示範碼頭列（不 DELETE）';
    } else {
        $skippedTotal = (int) ($meta['skipped_total'] ?? 0);
        if ($skippedTotal > 0) {
            $parts[] = '略過非目標港口 ' . $skippedTotal . ' 列：' . stage4b2_format_skipped((array) ($meta['skipped_by_port'] ?? []));
        }
    }

    $parts[] = '新增=' . (int) ($import['inserted'] ?? 0);
    $parts[] = '更新=' . (int) ($import['updated'] ?? 0);
    $parts[] = '處理筆數=' . (int) ($import['records_processed'] ?? 0);
    if (!empty($sourceDef['annual_fixed'])) {
        $parts[] = '註記：年度固定資源';
    }
    return implode('；', $parts);
}

/**
 * 月報與碼頭官方直連自動下載與冪等匯入。
 *
 * @param PDO $pdo
 * @param bool $dryRun 只下載至暫存檔驗證並刪除，不覆蓋 raw、不寫 DB 與 sync_logs
 * @param array<string, array<string, mixed>>|null $sourceOverride 僅供 CLI 測試失敗防呆用，正式清單不變
 * @param array<int, mixed>|null $onlySources null 執行全部 14 來源；陣列可只篩選指定合法代號
 * @return array<string, mixed>
 */
function sync_monthly_open_data(PDO $pdo, bool $dryRun = false, ?array $sourceOverride = null, ?array $onlySources = null): array
{
    $startedAt = date('Y-m-d H:i:s');
    $allSources = monthly_open_data_sources();
    $normalizedOnlySources = monthly_open_data_normalize_source_keys($onlySources);
    if ($sourceOverride !== null) {
        $sources = $sourceOverride;
    } elseif ($normalizedOnlySources === null) {
        $sources = $allSources;
    } else {
        $sources = [];
        foreach ($normalizedOnlySources as $sourceKey) {
            $sources[$sourceKey] = $allSources[$sourceKey];
        }
    }
    $rawDir = monthly_open_data_raw_dir();
    if (!is_dir($rawDir) && !@mkdir($rawDir, 0775, true)) {
        throw new RuntimeException('無法建立原始檔目錄：' . $rawDir);
    }

    $portIdByCode = [];
    $stmt = $pdo->prepare('SELECT id, port_code FROM ports');
    $stmt->execute();
    foreach ($stmt->fetchAll() as $row) {
        $portIdByCode[(string) $row['port_code']] = (int) $row['id'];
    }
    foreach (STAGE4B2_PORT_NAME_TO_CODE as $name => $code) {
        if (!isset($portIdByCode[$code])) {
            throw new RuntimeException('ports 表缺少必要港口：' . $name . '（' . $code . '）');
        }
    }

    $results = [];
    $anySuccess = false;
    $anyValidated = false;
    $anyFailed = false;

    foreach ($sources as $key => $def) {
        $sourceKey = (string) $key;
        $sourceName = (string) ($def['source_name'] ?? ('AUTO_MONTHLY:' . $sourceKey));
        $label = (string) ($def['label'] ?? $sourceKey);
        $url = (string) ($def['url'] ?? '');
        $rawFile = (string) ($def['raw_file'] ?? '');
        $safeKey = preg_replace('/[^A-Za-z0-9_-]/', '_', $sourceKey) ?? 'source';
        $tmpPath = $rawDir . DIRECTORY_SEPARATOR . '.tmp_' . $safeKey . '_' . bin2hex(random_bytes(6)) . '.part';

        $downloadBytes = 0;
        $encodingDetected = null;
        $status = 'FAILED';
        $errorMessage = null;
        $recordsProcessed = 0;
        $note = '';
        $validation = null;
        $prepared = null;
        $import = null;

        try {
            if ($url === '' || $rawFile === '' || !isset($def['required_headers']) || !is_array($def['required_headers'])) {
                throw new RuntimeException('來源定義不完整（缺少 url／raw_file／required_headers）。');
            }

            $download = monthly_open_data_download($url, $tmpPath);
            $downloadBytes = (int) ($download['bytes'] ?? 0);
            if (!$download['ok']) {
                throw new RuntimeException((string) ($download['error'] ?? '下載失敗'));
            }

            $validation = monthly_open_data_validate_download($tmpPath, $def);
            $downloadBytes = (int) $validation['bytes'];
            $encodingDetected = $validation['encoding'] . ($validation['bom'] ? ' BOM' : '');

            // 先唯讀解析清洗，確認語意與欄位值皆可匯入，再決定是否替換 raw。
            $prepared = stage5_prepare_source_rows($sourceKey, $tmpPath, $portIdByCode);

            if ($dryRun) {
                if (!@unlink($tmpPath) && is_file($tmpPath)) {
                    throw new RuntimeException('--dry-run 暫存檔刪除失敗：' . basename($tmpPath));
                }
                $recordsProcessed = count((array) $prepared['rows']);
                $status = 'VALIDATED';
                $note = '下載大小=' . $downloadBytes . ' bytes；編碼=' . $encodingDetected
                    . '；CSV 資料列=' . $validation['data_rows']
                    . '；解析目標列=' . $recordsProcessed
                    . '；--dry-run 驗證通過（暫存檔已刪除；未覆蓋 raw、未寫入 DB／sync_logs）';
            } else {
                $targetPath = $rawDir . DIRECTORY_SEPARATOR . $rawFile;
                if (!@rename($tmpPath, $targetPath)) {
                    throw new RuntimeException('暫存檔原子替換失敗：' . basename($tmpPath) . ' → ' . $rawFile);
                }
                $import = stage5_import_prepared_source($pdo, $sourceKey, (array) $prepared['rows'], (array) $prepared['meta']);
                $recordsProcessed = (int) $import['records_processed'];
                $status = 'SUCCESS';
                $note = monthly_open_data_success_note($sourceKey, $prepared, $import, $downloadBytes, $encodingDetected, $def);
            }
        } catch (Throwable $e) {
            $status = 'FAILED';
            $errorMessage = $e->getMessage();
            $note = '下載大小=' . $downloadBytes . ' bytes；'
                . ($encodingDetected !== null ? '編碼=' . $encodingDetected . '；' : '')
                . '失敗原因：' . $errorMessage;
        } finally {
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }

        if (is_file($tmpPath)) {
            @unlink($tmpPath);
            if (is_file($tmpPath)) {
                $status = 'FAILED';
                $extra = '暫存檔清理失敗：' . basename($tmpPath);
                $errorMessage = $errorMessage !== null ? ($errorMessage . '；' . $extra) : $extra;
                $note .= '；' . $extra;
            }
        }

        if ($status === 'SUCCESS') {
            $anySuccess = true;
        } elseif ($status === 'VALIDATED') {
            $anyValidated = true;
        } else {
            $anyFailed = true;
        }

        if (!$dryRun) {
            $logStatus = $status === 'SUCCESS' ? 'SUCCESS' : 'FAILED';
            stage4b2_log($pdo, $sourceName, $logStatus, $recordsProcessed, $encodingDetected, $note, $startedAt);
        }

        $results[$sourceKey] = [
            'source_name' => $sourceName,
            'label' => $label,
            'url' => $url,
            'raw_file' => $rawFile,
            'status' => $status,
            'download_bytes' => $downloadBytes,
            'encoding_detected' => $encodingDetected,
            'bom' => $validation['bom'] ?? null,
            'headers_count' => $validation['headers_count'] ?? null,
            'data_rows' => $validation['data_rows'] ?? null,
            'target_rows' => $prepared !== null ? count((array) $prepared['rows']) : null,
            'records_processed' => $recordsProcessed,
            'inserted' => $import['inserted'] ?? null,
            'updated' => $import['updated'] ?? null,
            'note' => $note,
            'error_message' => $errorMessage,
        ];
    }

    if ($sources === []) {
        $status = 'FAILED';
        $ok = false;
    } elseif ($dryRun) {
        $status = $anyFailed ? ($anyValidated ? 'PARTIAL' : 'FAILED') : 'SUCCESS';
        $ok = !$anyFailed;
    } elseif (!$anyFailed) {
        $status = 'SUCCESS';
        $ok = true;
    } elseif ($anySuccess) {
        $status = 'PARTIAL';
        $ok = false;
    } else {
        $status = 'FAILED';
        $ok = false;
    }

    return [
        'ok' => $ok,
        'status' => $status,
        'dry_run' => $dryRun,
        'started_at' => $startedAt,
        'finished_at' => date('Y-m-d H:i:s'),
        'sources' => $results,
    ];
}

/**
 * CLI 主流程：支援 --dry-run 與 --sources=清單，正式執行時由 sync_monthly_open_data() 寫入各來源 sync_logs。
 *
 * @param array<int,string> $argv
 */
function monthly_open_data_cli_main(array $argv = []): int
{
    $dryRun = false;
    $onlySources = null;
    foreach (array_slice($argv, 1) as $arg) {
        $argStr = (string) $arg;
        if ($argStr === '--dry-run') {
            $dryRun = true;
        } elseif (str_starts_with($argStr, '--sources=')) {
            $rawSources = substr($argStr, 10);
            try {
                $onlySources = monthly_open_data_normalize_source_keys(explode(',', $rawSources));
            } catch (InvalidArgumentException $e) {
                fwrite(STDERR, '來源參數錯誤：' . $e->getMessage() . PHP_EOL);
                return 2;
            }
        } elseif ($argStr === '--help' || $argStr === '-h') {
            echo '用法：php scripts/sync_monthly_open_data.php [--dry-run] [--sources=8365,8368,8369,8366,43488,43479,100783,73218,8133,67140,43490,43480,43489,157870]' . PHP_EOL;
            echo '  --dry-run      只下載至暫存檔驗證並刪除，不覆蓋 database/raw、不寫入 DB／sync_logs' . PHP_EOL;
            echo '  --sources=清單 以逗號篩選來源（合法代號：8365、8368、8369、8366、43488、43479、100783、73218、8133、67140、43490、43480、43489、157870；未傳預設全部）' . PHP_EOL;
            echo '  無參數         正式下載、驗證、原子替換 raw 並冪等匯入，逐來源寫入 sync_logs' . PHP_EOL;
            return 0;
        } else {
            fwrite(STDERR, '不支援的參數：' . $argStr . '（可使用 --dry-run、--sources=清單或 --help）' . PHP_EOL);
            return 2;
        }
    }

    echo '=== 月報與碼頭官方直連自動下載與匯入（階段 5A／7B-2） ===' . PHP_EOL;
    echo '執行時間：' . date('Y-m-d H:i:s') . '（Asia/Taipei）' . PHP_EOL;
    echo '模式：' . ($dryRun ? '--dry-run（只下載至暫存檔驗證，不覆蓋 raw、不寫入 DB／sync_logs）' : '正式下載／驗證／原子替換／冪等匯入') . PHP_EOL;
    if ($onlySources !== null) {
        echo '來源篩選：' . implode(',', $onlySources) . PHP_EOL;
    }

    try {
        $pdo = db();
    } catch (Throwable $e) {
        fwrite(STDERR, '[sync_monthly_open_data] 資料庫連線失敗：' . $e->getMessage() . PHP_EOL);
        return 1;
    }

    try {
        $result = sync_monthly_open_data($pdo, $dryRun, null, $onlySources);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, '來源參數錯誤：' . $e->getMessage() . PHP_EOL);
        return 2;
    } catch (Throwable $e) {
        fwrite(STDERR, '[sync_monthly_open_data] 執行失敗：' . $e->getMessage() . PHP_EOL);
        return 1;
    }

    $successCount = 0;
    $failedCount = 0;
    foreach ($result['sources'] as $key => $src) {
        echo PHP_EOL . str_repeat('-', 78) . PHP_EOL;
        echo '[' . (string) $src['status'] . '] ' . (string) $src['source_name']
            . '（' . (string) $src['label'] . '）' . PHP_EOL;
        echo '  URL：' . (string) $src['url'] . PHP_EOL;
        echo '  目標 raw：' . (string) $src['raw_file'] . PHP_EOL;
        echo '  下載大小：' . (int) $src['download_bytes'] . ' bytes；編碼：'
            . ($src['encoding_detected'] !== null ? (string) $src['encoding_detected'] : '未知（尚未驗證）') . PHP_EOL;
        if ($src['data_rows'] !== null) {
            echo '  欄位數=' . (int) $src['headers_count'] . '；CSV 資料列=' . (int) $src['data_rows'];
            if ($src['target_rows'] !== null) {
                echo '；解析目標列=' . (int) $src['target_rows'];
            }
            echo PHP_EOL;
        }
        if ($src['status'] === 'SUCCESS') {
            $successCount++;
            echo '  處理筆數=' . (int) $src['records_processed']
                . '（新增=' . (int) $src['inserted']
                . '、更新=' . (int) $src['updated'] . '）' . PHP_EOL;
            echo '  備註：' . (string) $src['note'] . PHP_EOL;
        } elseif ($src['status'] === 'VALIDATED') {
            echo '  驗證通過（--dry-run：暫存檔已刪除，未覆蓋 raw、未寫入 DB／sync_logs）' . PHP_EOL;
            echo '  備註：' . (string) $src['note'] . PHP_EOL;
        } else {
            $failedCount++;
            echo '  失敗原因：' . (string) ($src['error_message'] ?? '未知') . PHP_EOL;
            echo '  備註：' . (string) $src['note'] . PHP_EOL;
        }
    }

    echo PHP_EOL . '整體結果：' . (string) $result['status']
        . '（ok=' . ($result['ok'] ? 'true' : 'false') . '）' . PHP_EOL;
    if ($dryRun) {
        echo '=== --dry-run 完成：已下載至暫存檔完成驗證並刪除，未覆蓋 database/raw、未寫入 DB 與 sync_logs ===' . PHP_EOL;
    } else {
        echo '=== 自動同步完成：成功 ' . $successCount . ' 來源、失敗 ' . $failedCount . ' 來源 ===' . PHP_EOL;
    }

    return $result['ok'] ? 0 : 1;
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    exit(monthly_open_data_cli_main($_SERVER['argv'] ?? []));
}
