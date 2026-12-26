<?php
declare(strict_types=1);

/**
 * 階段 4B-2：真實靜態與月報資料匯入（port_monthly_stats、berths）。
 *
 * - 僅限命令列（CLI）執行；直接由 HTTP 存取一律回傳 HTTP 403。
 * - 支援 --dry-run：只做解析、檢核與預計筆數輸出，不寫入任何資料表與 sync_logs。
 * - 僅修改 port_monthly_stats、berths 與 sync_logs。
 * - 保留既有 berths 示範列（不執行 DELETE），真實碼頭以 ON DUPLICATE KEY UPDATE 冪等寫入。
 * - 階段 5A 共用函式支援 8365／8368／8369／8366／43488／43479／100783／73218。
 * - 階段 8C-1 擴充：7 個國際商港月報、8366 七港郵輪、8133（臺中港碼頭）、67140（花蓮港碼頭）、
 *   新門哨年報 43490（TWTPE）／43480（TWTXG）／43489（TWHUN）／157870（TWAPG）。
 * - 不處理 8157 / 16826 / 17017 等 XML、42759。
 */

date_default_timezone_set('Asia/Taipei');

if (PHP_SAPI !== 'cli' && !defined('PORTDB_SYNC_INTERNAL')) {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo '<!doctype html><html lang="zh-Hant-TW"><head><meta charset="utf-8"><title>403 存取被拒</title></head>'
        . '<body style="font-family:sans-serif;background:#0b2545;color:#e8eef7;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0">'
        . '<div style="background:#13315c;padding:32px;border-radius:14px;text-align:center;max-width:540px">'
        . '<h1 style="margin:0 0 12px">403 存取被拒</h1>'
        . '<p style="margin:0;color:#c7d5e8">真實資料匯入腳本僅供命令列（CLI）使用，禁止由網址直接存取。</p>'
        . '</div></body></html>';
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';

const STAGE4B2_RAW_DIR = __DIR__ . '/../database/raw';

/**
 * 月報「港口別」對照至系統港口代碼（7 個國際商港）；「國際商港」為彙總列，不放進此對照表。
 */
const STAGE4B2_PORT_NAME_TO_CODE = [
    '高雄港' => 'TWKHH',
    '基隆港' => 'TWKEL',
    '臺中港' => 'TWTXG',
    '花蓮港' => 'TWHUN',
    '臺北港' => 'TWTPE',
    '蘇澳港' => 'TWSUO',
    '安平港' => 'TWAPG',
];

/**
 * 100783 真實「碼頭類別」→ berths.category 明確可審計對照表。
 * 規則：
 * - 商業裝卸／客運／專用／其他作業碼頭 → OPERATIONAL
 * - 軍用、親水遊憩、遊艇等非商業港埠作業用途 → NON_OPERATIONAL
 */
const STAGE4B2_CATEGORY_MAP = [
    '貨櫃' => 'OPERATIONAL',
    '雜貨' => 'OPERATIONAL',
    '雜貨/液化' => 'OPERATIONAL',
    '大宗貨' => 'OPERATIONAL',
    '大宗液貨' => 'OPERATIONAL',
    '大宗液貨/公用' => 'OPERATIONAL',
    '大宗液貨/專用' => 'OPERATIONAL',
    '大宗乾貨/專用' => 'OPERATIONAL',
    '石化油品' => 'OPERATIONAL',
    '水泥管道' => 'OPERATIONAL',
    '穀類' => 'OPERATIONAL',
    '原木' => 'OPERATIONAL',
    '專用' => 'OPERATIONAL',
    '國內客輪' => 'OPERATIONAL',
    '國際客輪' => 'OPERATIONAL',
    '其他' => 'OPERATIONAL',
    '軍用' => 'NON_OPERATIONAL',
    '親水遊憩碼頭' => 'NON_OPERATIONAL',
    '親水遊憩碼頭/其他' => 'NON_OPERATIONAL',
    '遊艇' => 'NON_OPERATIONAL',
];

/**
 * 73218 基隆港「碼頭類別」→ berths.category 白名單對照表。
 * 未列於表中者一律拋出例外，不靜默猜測。
 */
const STAGE5_73218_CATEGORY_MAP = [
    '客貨運碼頭' => 'OPERATIONAL',
    '雜貨碼頭' => 'OPERATIONAL',
    '多功能碼頭' => 'OPERATIONAL',
    '貨櫃碼頭' => 'OPERATIONAL',
    '散雜貨碼頭' => 'OPERATIONAL',
    '水泥碼頭' => 'OPERATIONAL',
    '油類碼頭' => 'OPERATIONAL',
    '修船碼頭' => 'NON_OPERATIONAL',
    '公務碼頭' => 'NON_OPERATIONAL',
    '港勤碼頭' => 'NON_OPERATIONAL',
    '軍方碼頭' => 'NON_OPERATIONAL',
    '海巡署使用' => 'NON_OPERATIONAL',
];

/**
 * 8133 臺中港「碼頭類別」→ berths.category 封閉白名單對照表（23 種非空白類別）。
 * 未列於表中者一律拋出例外，不靜默猜測。
 */
const STAGE5_8133_CATEGORY_MAP = [
    '散雜貨碼頭' => 'OPERATIONAL',
    '散雜貨碼頭-未興建碼頭' => 'NON_OPERATIONAL',
    '散雜貨碼頭(煤炭)' => 'OPERATIONAL',
    '散雜貨碼頭(雜貨)' => 'OPERATIONAL',
    '散雜貨碼頭(砂石)' => 'OPERATIONAL',
    '化學品碼頭' => 'OPERATIONAL',
    '化學品兼油品碼頭' => 'OPERATIONAL',
    '化學品兼散雜貨碼頭' => 'OPERATIONAL',
    '液體貨碼頭' => 'OPERATIONAL',
    '水泥碼頭' => 'OPERATIONAL',
    '貨櫃碼頭' => 'OPERATIONAL',
    '貨櫃碼頭-暫作為散雜貨碼頭' => 'OPERATIONAL',
    '暫作為散雜貨碼頭' => 'OPERATIONAL',
    '穀類碼頭' => 'OPERATIONAL',
    '客貨碼頭' => 'OPERATIONAL',
    '重件兼貨櫃碼頭' => 'OPERATIONAL',
    '重件兼散雜貨碼頭' => 'OPERATIONAL',
    '重件兼雜貨碼頭' => 'OPERATIONAL',
    '大宗散雜貨碼頭' => 'OPERATIONAL',
    'LNG碼頭' => 'OPERATIONAL',
    '工作船碼頭' => 'NON_OPERATIONAL',
    '公務浮動碼頭' => 'NON_OPERATIONAL',
    '遊艇碼頭(興建中)' => 'NON_OPERATIONAL',
];

/**
 * 67140 花蓮港「用途說明」→ berths.category 封閉白名單對照表（10 類）。
 * 未列於表中者一律拋出例外，不靜默猜測。
 */
const STAGE5_67140_CATEGORY_MAP = [
    '公務碼頭' => 'NON_OPERATIONAL',
    '客運、散雜貨碼頭' => 'OPERATIONAL',
    '砂石專業碼頭' => 'OPERATIONAL',
    '散雜貨碼頭' => 'OPERATIONAL',
    '調度碼頭' => 'OPERATIONAL',
    '亞泥專用碼頭' => 'OPERATIONAL',
    '客運、散雜貨碼頭暨船修特定碼頭' => 'OPERATIONAL',
    '專業碼頭' => 'OPERATIONAL',
    '中鋼專用碼頭' => 'OPERATIONAL',
    '客運碼頭' => 'OPERATIONAL',
];

function stage4b2_out(string $line = ''): void
{
    echo $line . PHP_EOL;
}

/**
 * 讀取 CSV，自動處理 UTF-8 BOM 與 BIG5 轉碼。
 * 使用 fgetcsv() 全部參數（delimiter、enclosure、escape），相容 PHP 8.6。
 *
 * @return array{encoding:string, bom:bool, headers:array<int,string>, rows:array<int,array<string,mixed>>, raw_count:int}
 */
function stage4b2_read_csv(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException('找不到原始檔：' . $path);
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException('無法讀取檔案：' . $path);
    }
    $hasBom = str_starts_with($raw, "\xEF\xBB\xBF");
    $rawWithoutBom = $hasBom ? substr($raw, 3) : $raw;

    if (mb_check_encoding($rawWithoutBom, 'UTF-8')) {
        $content = $rawWithoutBom;
        $encoding = 'UTF-8';
    } else {
        $content = mb_convert_encoding($rawWithoutBom, 'UTF-8', 'BIG5,UTF-8');
        if (!mb_check_encoding($content, 'UTF-8') || str_contains($content, "\u{FFFD}")) {
            throw new RuntimeException('檔案非 UTF-8 且 BIG5 轉碼失敗：' . basename($path));
        }
        $encoding = 'BIG5';
    }

    $fp = fopen('php://temp', 'r+');
    if ($fp === false) {
        throw new RuntimeException('無法建立暫存串流解析 CSV。');
    }
    try {
        fwrite($fp, $content);
        rewind($fp);
        $headerRow = fgetcsv($fp, null, ',', '"', '');
        if ($headerRow === false) {
            throw new RuntimeException('CSV 為空：' . basename($path));
        }
        $headers = [];
        foreach ($headerRow as $idx => $cell) {
            $value = trim((string) $cell);
            if ($idx === 0) {
                $value = preg_replace('/^\xEF\xBB\xBF/', '', $value) ?? $value;
            }
            $headers[] = $value;
        }
        $rows = [];
        $lineNo = 1;
        while (($row = fgetcsv($fp, null, ',', '"', '')) !== false) {
            $lineNo++;
            $isBlank = true;
            foreach ($row as $cell) {
                if ($cell !== null && trim((string) $cell) !== '') {
                    $isBlank = false;
                    break;
                }
            }
            if ($isBlank) {
                continue;
            }
            $assoc = [];
            foreach ($headers as $idx => $header) {
                $assoc[$header] = isset($row[$idx]) ? trim((string) $row[$idx]) : '';
            }
            $assoc['_line'] = $lineNo;
            $rows[] = $assoc;
        }
        return [
            'encoding' => $encoding,
            'bom' => $hasBom,
            'headers' => $headers,
            'rows' => $rows,
            'raw_count' => count($rows),
        ];
    } finally {
        fclose($fp);
    }
}

/**
 * 驗證必要欄位存在。
 *
 * @param array<int,string> $headers
 * @param array<int,string> $required
 */
function stage4b2_assert_headers(array $headers, array $required, string $label): void
{
    foreach ($required as $column) {
        if (!in_array($column, $headers, true)) {
            throw new RuntimeException($label . ' 缺少必要欄位：' . $column . '（實際欄位：' . implode('、', $headers) . '）');
        }
    }
}

function stage4b2_parse_unsigned_int(string $value, string $label): int
{
    $v = trim($value);
    if (preg_match('/^\d+$/', $v) !== 1) {
        throw new RuntimeException($label . ' 非有效非負整數：' . $value);
    }
    $int = (int) $v;
    if ($int < 0 || (string) $int !== ltrim($v, '0') && $v !== '0') {
        // 僅防止超範圍；一般來源數值皆在安全整數內
        if ((float) $v > PHP_INT_MAX) {
            throw new RuntimeException($label . ' 超出整數範圍：' . $value);
        }
    }
    return $int;
}

function stage4b2_parse_nonnegative_decimal(string $value, string $label, float $max): string
{
    $v = trim($value);
    if (preg_match('/^\d+(?:\.\d+)?$/', $v) !== 1) {
        throw new RuntimeException($label . ' 非有效非負數值：' . $value);
    }
    $num = (float) $v;
    if ($num < 0 || $num > $max) {
        throw new RuntimeException($label . ' 超出欄位數值範圍：' . $value);
    }
    return number_format($num, 2, '.', '');
}

function stage4b2_parse_ym(string $value, string $label): array
{
    $v = trim($value);
    if (preg_match('/^(\d{4})(\d{2})$/', $v, $m) !== 1) {
        throw new RuntimeException($label . ' 年月格式非 YYYYMM：' . $value);
    }
    $year = (int) $m[1];
    $month = (int) $m[2];
    if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
        throw new RuntimeException($label . ' 年月超出範圍：' . $value);
    }
    return [$year, $month];
}

/**
 * 解析主要月報 CSV，只保留目標港口（高雄港/基隆港）列，並統計略過港口。
 *
 * @param array<string,int> $portIdByCode
 * @return array{encoding:string, bom:bool, total_rows:int, target:array<int,array<string,mixed>>, skipped_by_port:array<string,int>, skipped_total:int}
 */
function stage4b2_parse_monthly_port_csv(
    string $filename,
    array $requiredColumns,
    array $portIdByCode
): array {
    $path = STAGE4B2_RAW_DIR . DIRECTORY_SEPARATOR . $filename;
    $csv = stage4b2_read_csv($path);
    stage4b2_assert_headers($csv['headers'], array_merge(['年月', '港口別'], $requiredColumns), $filename);

    $target = [];
    $skipped = [];
    foreach ($csv['rows'] as $row) {
        $portName = (string) $row['港口別'];
        [$year, $month] = stage4b2_parse_ym((string) $row['年月'], $filename . ' 第 ' . $row['_line'] . ' 列');
        if (!array_key_exists($portName, STAGE4B2_PORT_NAME_TO_CODE)) {
            $skipped[$portName] = ($skipped[$portName] ?? 0) + 1;
            continue;
        }
        $portCode = STAGE4B2_PORT_NAME_TO_CODE[$portName];
        if (!isset($portIdByCode[$portCode])) {
            throw new RuntimeException('ports 表缺少必要港口代碼：' . $portCode . '（' . $portName . '）');
        }
        $target[] = [
            'port_id' => $portIdByCode[$portCode],
            'port_code' => $portCode,
            'port_name' => $portName,
            'stat_year' => $year,
            'stat_month' => $month,
            'row' => $row,
        ];
    }
    $skippedTotal = array_sum($skipped);
    return [
        'encoding' => $csv['encoding'],
        'bom' => $csv['bom'],
        'total_rows' => $csv['raw_count'],
        'target' => $target,
        'skipped_by_port' => $skipped,
        'skipped_total' => $skippedTotal,
    ];
}

function stage4b2_key(int $portId, int $year, int $month): string
{
    return $portId . ':' . $year . ':' . $month;
}

/**
 * @param array<string,int> $skipped
 */
function stage4b2_format_skipped(array $skipped): string
{
    if ($skipped === []) {
        return '無';
    }
    arsort($skipped);
    $parts = [];
    foreach ($skipped as $name => $count) {
        $parts[] = $name . ' ' . $count . ' 列';
    }
    return implode('、', $parts);
}

function stage4b2_log(
    PDO $pdo,
    string $sourceName,
    string $status,
    int $recordsProcessed,
    ?string $encodingDetected,
    ?string $note,
    string $startedAt
): void {
    if (!in_array($status, ['SUCCESS', 'FAILED', 'PARTIAL'], true)) {
        $status = 'FAILED';
    }
    $finishedAt = date('Y-m-d H:i:s');
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO sync_logs
                (source_name, status, records_processed, encoding_detected, error_message, started_at, finished_at)
             VALUES
                (:source_name, :status, :records_processed, :encoding_detected, :error_message, :started_at, :finished_at)'
        );
        $stmt->bindValue(':source_name', mb_substr($sourceName, 0, 128, 'UTF-8'), PDO::PARAM_STR);
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
        $stmt->bindValue(':records_processed', $recordsProcessed, PDO::PARAM_INT);
        if ($encodingDetected === null) {
            $stmt->bindValue(':encoding_detected', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':encoding_detected', mb_substr($encodingDetected, 0, 32, 'UTF-8'), PDO::PARAM_STR);
        }
        if ($note === null || $note === '') {
            $stmt->bindValue(':error_message', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':error_message', mb_substr($note, 0, 10000, 'UTF-8'), PDO::PARAM_STR);
        }
        $stmt->bindValue(':started_at', $startedAt, PDO::PARAM_STR);
        $stmt->bindValue(':finished_at', $finishedAt, PDO::PARAM_STR);
        $stmt->execute();
    } catch (Throwable $e) {
        error_log('[port-db-system] 寫入 sync_logs 失敗：' . $e->getMessage());
    }
}

/**
 * 依「備註」判定碼頭狀態；預設 ACTIVE。
 * - 明確「封閉／停用／關閉／尚未營運」→ CLOSED
 * - 明確「改建中／整建中／施工中」→ MAINTENANCE
 */
function stage4b2_berth_status(string $note): array
{
    $n = trim($note);
    if ($n === '') {
        return ['ACTIVE', ''];
    }
    if (preg_match('/(尚未營運|封閉|停用|關閉)/u', $n) === 1) {
        return ['CLOSED', '備註含「尚未營運／封閉／停用／關閉」'];
    }
    if (preg_match('/(改建中|整建中|施工中)/u', $n) === 1) {
        return ['MAINTENANCE', '備註含「改建中／整建中／施工中」'];
    }
    return ['ACTIVE', ''];
}

/**
 * 清洗尺寸欄位：空白、非數字、<=0 或超出欄位範圍一律轉 NULL。
 *
 * @return array{0:?string, 1:?string} [清洗後值, 清洗原因（NULL 代表未清洗）]
 */
function stage4b2_clean_measure(string $raw, float $max): array
{
    $v = trim($raw);
    if ($v === '') {
        return [null, '空白'];
    }
    if (preg_match('/^\d+(?:\.\d+)?$/', $v) !== 1) {
        return [null, '非數字（' . $v . '）'];
    }
    $num = (float) $v;
    if ($num <= 0) {
        return [null, '<=0（' . $v . '）'];
    }
    if ($num > $max) {
        return [null, '超出欄位上限（' . $v . '）'];
    }
    return [number_format($num, 2, '.', ''), null];
}

/**
 * 73218 深度欄位：單一數值或「最小值-最大值」範圍字串，範圍字串取最小值。
 *
 * @return array{0:?string,1:?string,2:bool} [清洗後值, 清洗原因（NULL 代表未清洗）, 是否為範圍字串]
 */
function stage5_parse_73218_depth(string $raw): array
{
    $v = trim($raw);
    if ($v === '') {
        return [null, '空白', false];
    }
    if (preg_match('/^(\d+(?:\.\d+)?)\s*-\s*(\d+(?:\.\d+)?)$/', $v, $m) === 1) {
        $min = min((float) $m[1], (float) $m[2]);
        if ($min <= 0) {
            return [null, '<=0（' . $v . '）', true];
        }
        if ($min > 999.99) {
            return [null, '超出欄位上限（' . $v . '）', true];
        }
        return [number_format($min, 2, '.', ''), null, true];
    }
    [$value, $reason] = stage4b2_clean_measure($v, 999.99);
    return [$value, $reason, false];
}

function stage4b2_print_category_mapping(array $categoryCounts): void
{
    stage4b2_out('  --- 碼頭類別對照表（實際出現 20 類）---');
    $allCategories = array_keys(STAGE4B2_CATEGORY_MAP);
    sort($allCategories, SORT_STRING);
    foreach ($allCategories as $category) {
        $mapped = STAGE4B2_CATEGORY_MAP[$category];
        $count = $categoryCounts[$category] ?? 0;
        stage4b2_out(sprintf('    %-20s → %-16s（%d 列）', $category, $mapped, $count));
    }
}

/**
 * 階段 5A 共用：解析指定路徑的月報 CSV，只保留高雄港／基隆港列。
 * 使用既有 stage4b2_read_csv() 的 UTF-8 BOM／BIG5 轉碼與欄位驗證規則。
 *
 * @param array<int,string> $requiredColumns
 * @param array<string,int> $portIdByCode
 * @return array{encoding:string,bom:bool,total_rows:int,target:array<int,array<string,mixed>>,skipped_by_port:array<string,int>,skipped_total:int}
 */
function stage5_parse_monthly_path(
    string $path,
    string $label,
    array $requiredColumns,
    array $portIdByCode
): array {
    $csv = stage4b2_read_csv($path);
    stage4b2_assert_headers($csv['headers'], array_merge(['年月', '港口別'], $requiredColumns), $label);

    $target = [];
    $skipped = [];
    foreach ($csv['rows'] as $row) {
        $portName = (string) $row['港口別'];
        [$year, $month] = stage4b2_parse_ym((string) $row['年月'], $label . ' 第 ' . $row['_line'] . ' 列');
        if (!array_key_exists($portName, STAGE4B2_PORT_NAME_TO_CODE)) {
            $skipped[$portName] = ($skipped[$portName] ?? 0) + 1;
            continue;
        }
        $portCode = STAGE4B2_PORT_NAME_TO_CODE[$portName];
        if (!isset($portIdByCode[$portCode])) {
            throw new RuntimeException('ports 表缺少必要港口代碼：' . $portCode . '（' . $portName . '）');
        }
        $target[] = [
            'port_id' => $portIdByCode[$portCode],
            'port_code' => $portCode,
            'port_name' => $portName,
            'stat_year' => $year,
            'stat_month' => $month,
            'row' => $row,
        ];
    }

    return [
        'encoding' => $csv['encoding'],
        'bom' => $csv['bom'],
        'total_rows' => $csv['raw_count'],
        'target' => $target,
        'skipped_by_port' => $skipped,
        'skipped_total' => array_sum($skipped),
    ];
}

/**
 * 依表頭欄名精確定位欄位（不使用固定索引）。
 *
 * @param array<int,string> $headers
 */
function stage5_find_header_column(array $headers, string $target, string $label): string
{
    $found = 0;
    foreach ($headers as $header) {
        if ((string) $header === $target) {
            $found++;
        }
    }
    if ($found !== 1) {
        throw new RuntimeException($label . ' 找不到或重複表頭欄位：' . $target . '（實際欄位數 ' . count($headers) . '）。');
    }
    return $target;
}

/**
 * 門哨年報表頭動態定位「總計」或「Total」欄。
 *
 * @param array<int,string> $headers
 */
function stage5_find_gate_total_column(array $headers, string $label): string
{
    $candidates = [];
    foreach (['總計', 'Total'] as $name) {
        if (in_array($name, $headers, true)) {
            $candidates[] = $name;
        }
    }
    if ($candidates === []) {
        throw new RuntimeException($label . ' 缺少年度合計欄（需有「Total」或「總計」）；實際欄位：' . implode('、', $headers));
    }
    if (count($candidates) > 1) {
        throw new RuntimeException($label . ' 同時存在「Total」與「總計」欄，無法判定年度合計欄。');
    }
    return $candidates[0];
}

/**
 * 解析含空白與千分位逗號的非負整數。
 */
function stage5_parse_unsigned_with_separators(string $value, string $label, bool $allowEmpty = false): int
{
    $cleaned = preg_replace('/[\s,]+/u', '', trim($value));
    $cleaned = $cleaned ?? '';
    if ($cleaned === '') {
        if ($allowEmpty) {
            return 0;
        }
        throw new RuntimeException($label . ' 為空白，無法轉為非負整數。');
    }
    if (preg_match('/^\d+$/', $cleaned) !== 1) {
        throw new RuntimeException($label . ' 非有效非負整數：' . $value);
    }
    if (strlen($cleaned) > 10 || (float) $cleaned > 4294967295) {
        throw new RuntimeException($label . ' 超出 unsigned int 範圍：' . $value);
    }
    return (int) $cleaned;
}

/**
 * 解析民國年月（例如 10101 → 2012-01、11510 → 2026-10）。
 *
 * @return array{0:int,1:int} [西元年, 月]
 */
function stage5_parse_roc_ym(string $value, string $label): array
{
    $v = trim($value);
    if (preg_match('/^(\d{2,3})(\d{2})$/', $v, $m) !== 1) {
        throw new RuntimeException($label . ' 民國年月格式不正確：' . $value);
    }
    $year = (int) $m[1] + 1911;
    $month = (int) $m[2];
    if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
        throw new RuntimeException($label . ' 民國年月超出範圍：' . $value);
    }
    return [$year, $month];
}

/**
 * 階段 7B-2 共用：解析門哨年報 CSV（43488／43479 與 113 年回補共用）。
 * - 依表頭動態定位「Total」或「總計」欄。
 * - 略過年度合計列（月份空白、進出為 Total／總計）。
 * - 去千分位後同月 In + Out 寫入 gate_vehicles。
 * - 驗證 12 個月 In+Out 加總等於 CSV 年度合計列；不符即中止。
 *
 * @param array<string,int> $portIdByCode
 * @return array{rows:array<int,array<string,mixed>>,meta:array<string,mixed>}
 */
function stage5_parse_gate_csv_path(
    string $path,
    string $label,
    array $portIdByCode,
    string $portCode,
    int $statYear,
    ?int $expectedAnnualTotal = null
): array {
    if (!isset($portIdByCode[$portCode])) {
        throw new RuntimeException('ports 表缺少必要港口代碼：' . $portCode);
    }
    $csv = stage4b2_read_csv($path);
    stage4b2_assert_headers($csv['headers'], ['月份', '進出'], $label . '（' . basename($path) . '）');
    $totalColumn = stage5_find_gate_total_column($csv['headers'], $label);

    $gateByMonth = [];
    $totalRows = 0;
    $annualOfficial = null;
    foreach ($csv['rows'] as $row) {
        $monthRaw = trim((string) ($row['月份'] ?? ''));
        $inOutRaw = trim((string) ($row['進出'] ?? ''));
        if ($monthRaw === '' && in_array(strtoupper($inOutRaw), ['TOTAL', '總計'], true)) {
            $totalRows++;
            if ($totalRows > 1) {
                throw new RuntimeException($label . ' 出現多列年度合計列。');
            }
            $annualOfficial = stage5_parse_unsigned_with_separators(
                (string) ($row[$totalColumn] ?? ''),
                $label . ' 年度合計 ' . $totalColumn . ' 第 ' . $row['_line'] . ' 列'
            );
            continue;
        }
        if (preg_match('/^(0?[1-9]|1[0-2])$/', $monthRaw) !== 1 || !in_array($inOutRaw, ['In', 'Out'], true)) {
            throw new RuntimeException($label . ' 出現非預期列（第 ' . $row['_line'] . ' 列）：' . $monthRaw . ' / ' . $inOutRaw);
        }
        $month = (int) $monthRaw;
        if (isset($gateByMonth[$month][$inOutRaw])) {
            throw new RuntimeException($label . ' 月份 ' . $month . ' 的 ' . $inOutRaw . ' 明細列重複。');
        }
        $gateByMonth[$month][$inOutRaw] = stage5_parse_unsigned_with_separators(
            (string) ($row[$totalColumn] ?? ''),
            $label . ' ' . $totalColumn . ' 第 ' . $row['_line'] . ' 列'
        );
    }

    for ($m = 1; $m <= 12; $m++) {
        if (!isset($gateByMonth[$m]['In'], $gateByMonth[$m]['Out'])) {
            throw new RuntimeException($label . ' 缺少月份 ' . $m . ' 的 In 或 Out 明細列。');
        }
    }
    if ($totalRows !== 1 || $annualOfficial === null) {
        throw new RuntimeException($label . ' 應有且僅有 1 列年度合計列（Total／總計），實際 ' . $totalRows . ' 列。');
    }

    $rows = [];
    $monthlySum = 0;
    for ($m = 1; $m <= 12; $m++) {
        $monthly = (int) $gateByMonth[$m]['In'] + (int) $gateByMonth[$m]['Out'];
        if ($monthly > 4294967295) {
            throw new RuntimeException($label . ' 月份 ' . $m . ' 的 In+Out 超出 unsigned int 範圍。');
        }
        $monthlySum += $monthly;
        $rows[] = [
            'port_id' => $portIdByCode[$portCode],
            'port_code' => $portCode,
            'stat_year' => $statYear,
            'stat_month' => $m,
            'gate_vehicles' => $monthly,
        ];
    }

    if ($monthlySum !== $annualOfficial) {
        throw new RuntimeException(
            $label . ' 年度加總校驗失敗：12 個月 In+Out 合計=' . $monthlySum
            . '、CSV 年度合計列（' . $totalColumn . '）=' . $annualOfficial . '，拒絕寫入。'
        );
    }
    if ($expectedAnnualTotal !== null && $annualOfficial !== $expectedAnnualTotal) {
        throw new RuntimeException(
            $label . ' 年度合計與預期不符：CSV=' . $annualOfficial . '、預期=' . $expectedAnnualTotal . '，拒絕寫入。'
        );
    }

    return [
        'rows' => $rows,
        'meta' => [
            'encoding' => $csv['encoding'],
            'bom' => $csv['bom'],
            'total_rows' => $csv['raw_count'],
            'target_rows' => count($rows),
            'skipped_total' => $totalRows,
            'skipped_by_port' => [],
            'total_column' => $totalColumn,
            'annual_total' => $annualOfficial,
            'monthly_sum' => $monthlySum,
        ],
    ];
}

/**
 * 階段 7B-2／8C-1：解析 8366 郵輪旅客人次月報（UTF-8 BOM、寬表、民國年月）。
 * - 讀取 7 個國際商港（高雄／基隆／臺中／花蓮／蘇澳／臺北／安平）的郵輪母港人次＋郵輪掛靠港人次。
 * - 一律依表頭欄名動態定位，不使用固定欄索引。
 *
 * @param array<string,int> $portIdByCode
 * @return array{rows:array<int,array<string,mixed>>,meta:array<string,mixed>}
 */
function stage5_parse_cruise_8366_path(string $path, array $portIdByCode): array
{
    $portNameByCode = [
        'TWKHH' => '高雄港',
        'TWKEL' => '基隆港',
        'TWTXG' => '臺中港',
        'TWHUN' => '花蓮港',
        'TWSUO' => '蘇澳港',
        'TWTPE' => '臺北港',
        'TWAPG' => '安平港',
    ];
    $requiredColumns = ['年月'];
    foreach ($portNameByCode as $portName) {
        $requiredColumns[] = $portName . '郵輪母港人次';
        $requiredColumns[] = $portName . '郵輪掛靠港人次';
    }
    $csv = stage4b2_read_csv($path);
    stage4b2_assert_headers($csv['headers'], $requiredColumns, '8366');
    $colYm = stage5_find_header_column($csv['headers'], '年月', '8366');
    $columnMap = [];
    foreach ($portNameByCode as $portCode => $portName) {
        $columnMap[$portCode] = [
            'mother' => stage5_find_header_column($csv['headers'], $portName . '郵輪母港人次', '8366'),
            'call' => stage5_find_header_column($csv['headers'], $portName . '郵輪掛靠港人次', '8366'),
        ];
    }
    foreach (array_keys($columnMap) as $portCode) {
        if (!isset($portIdByCode[$portCode])) {
            throw new RuntimeException('ports 表缺少必要港口代碼：' . $portCode);
        }
    }

    $rows = [];
    $seenMonths = [];
    foreach ($csv['rows'] as $row) {
        [$year, $month] = stage5_parse_roc_ym((string) ($row[$colYm] ?? ''), '8366 第 ' . $row['_line'] . ' 列年月');
        $ymKey = $year . '-' . sprintf('%02d', $month);
        if (isset($seenMonths[$ymKey])) {
            throw new RuntimeException('8366 年月重複：' . $ymKey);
        }
        $seenMonths[$ymKey] = true;
        foreach ($columnMap as $portCode => $cols) {
            $mother = stage5_parse_unsigned_with_separators(
                (string) ($row[$cols['mother']] ?? ''),
                '8366 ' . $cols['mother'] . ' 第 ' . $row['_line'] . ' 列',
                true
            );
            $call = stage5_parse_unsigned_with_separators(
                (string) ($row[$cols['call']] ?? ''),
                '8366 ' . $cols['call'] . ' 第 ' . $row['_line'] . ' 列',
                true
            );
            if ($mother + $call > 4294967295) {
                throw new RuntimeException('8366 ' . $portCode . ' ' . $ymKey . ' 郵輪旅客人次超出 unsigned int 範圍。');
            }
            $rows[] = [
                'port_id' => $portIdByCode[$portCode],
                'port_code' => $portCode,
                'stat_year' => $year,
                'stat_month' => $month,
                'cruise_passengers' => $mother + $call,
            ];
        }
    }
    if ($rows === []) {
        throw new RuntimeException('8366 無有效資料列。');
    }

    return [
        'rows' => $rows,
        'meta' => [
            'encoding' => $csv['encoding'],
            'bom' => $csv['bom'],
            'total_rows' => $csv['raw_count'],
            'target_rows' => count($rows),
            'skipped_total' => 0,
            'skipped_by_port' => [],
            'source_months' => count($seenMonths),
            'formula' => '郵輪母港人次＋郵輪掛靠港人次',
            'ports' => array_keys($portNameByCode),
        ],
    ];
}

/**
 * 依既有 data_source 與本次來源代號重組來源標記（保留其他來源）。
 */
function stage5_compose_data_source(string $oldSource, string $sourceKey): string
{
    $has8369 = str_contains($oldSource, '8369') || $sourceKey === '8369';
    $has43488 = str_contains($oldSource, '43488') || $sourceKey === '43488';
    $has8366 = str_contains($oldSource, '8366') || $sourceKey === '8366';
    $has43479 = str_contains($oldSource, '43479') || $sourceKey === '43479';
    $newSource = 'TWPORT_8365_8368';
    if ($has8369) {
        $newSource .= '_8369';
    }
    if ($has43488) {
        $newSource .= '_43488';
    }
    if ($has8366) {
        $newSource .= '_8366';
    }
    if ($has43479) {
        $newSource .= '_43479';
    }
    return $newSource;
}

/**
 * 依類別／用途文字判定碼頭狀態（階段 8C-1 8133／67140 共用）。
 *
 * @return array{0:string,1:string} [status, reason]
 */
function stage5_berth_status_from_label(string $label): array
{
    $n = trim($label);
    if ($n === '') {
        return ['ACTIVE', ''];
    }
    if (preg_match('/(未興建|尚未營運|封閉|停用|關閉)/u', $n) === 1) {
        return ['CLOSED', '類別／用途含「未興建／尚未營運／封閉／停用／關閉」'];
    }
    if (preg_match('/(興建中|施工中|改建中|整建中)/u', $n) === 1) {
        return ['MAINTENANCE', '類別／用途含「興建中／施工中／改建中／整建中」'];
    }
    return ['ACTIVE', ''];
}

/**
 * 8133 長度欄：容許「N each」、千分位逗號與小數，其餘非數字轉 NULL。
 *
 * @return array{0:?string,1:?string} [清洗後值, 清洗原因（NULL 代表未清洗）]
 */
function stage5_parse_8133_length(string $raw): array
{
    $orig = trim($raw);
    if ($orig === '') {
        return [null, '空白'];
    }
    $v = preg_replace('/\s*each\s*$/iu', '', $orig) ?? $orig;
    $v = preg_replace('/[\s,，]+/u', '', $v) ?? $v;
    if (preg_match('/^\d+(?:\.\d+)?$/', $v) !== 1) {
        return [null, '非數字（' . $orig . '）'];
    }
    return stage4b2_clean_measure($v, 99999.99);
}

/**
 * 8133 深度欄：負值轉正、範圍字串（例 -5~-9、-3.5~-4.5）取最小值，其餘非數字轉 NULL。
 *
 * @return array{0:?string,1:?string,2:bool} [清洗後值, 清洗原因（NULL 代表未清洗）, 是否為範圍字串]
 */
function stage5_parse_8133_depth(string $raw): array
{
    $orig = trim($raw);
    if ($orig === '') {
        return [null, '空白', false];
    }
    $v = str_replace(['～', '~', '－', '−'], ['~', '~', '-', '-'], $orig);
    $isRange = str_contains($v, '~');
    $parts = explode('~', $v);
    $numbers = [];
    foreach ($parts as $part) {
        $part = trim($part);
        $part = ltrim($part, '-');
        $part = trim($part);
        if ($part === '' || preg_match('/^\d+(?:\.\d+)?$/', $part) !== 1) {
            return [null, '非數字（' . $orig . '）', $isRange];
        }
        $numbers[] = (float) $part;
    }
    if ($numbers === []) {
        return [null, '空白', $isRange];
    }
    $min = min($numbers);
    if ($min <= 0) {
        return [null, '<=0（' . $orig . '）', $isRange];
    }
    if ($min > 999.99) {
        return [null, '超出欄位上限（' . $orig . '）', $isRange];
    }
    return [number_format($min, 2, '.', ''), null, $isRange];
}

/**
 * 67140 數值欄清洗：去除千分位逗號與空白後轉非負數值；空白或非數字轉 NULL。
 *
 * @return array{0:?string,1:?string} [清洗後值, 清洗原因（NULL 代表原值直接有效）]
 */
function stage5_parse_67140_measure(string $raw, float $max): array
{
    $orig = trim($raw);
    if ($orig === '') {
        return [null, '空白'];
    }
    $v = preg_replace('/[\s,，]+/u', '', $orig) ?? $orig;
    if ($v !== $orig) {
        if (preg_match('/^\d+(?:\.\d+)?$/', $v) !== 1) {
            return [null, '非數字（' . $orig . '）'];
        }
        [$value, $reason] = stage4b2_clean_measure($v, $max);
        return [$value, $reason === null ? '已去除千分位／空白（' . $orig . '→' . $v . '）' : $reason];
    }
    return stage4b2_clean_measure($orig, $max);
}

/**
 * 67140 設施欄位保守清洗：正規化全形空白／逗號與 220V 大小寫，回傳清洗後字串與是否變更。
 *
 * @return array{0:string,1:bool}
 */
function stage5_clean_67140_facility(string $raw): array
{
    $orig = trim($raw);
    $v = str_replace(["\xC2\xA0", '　'], ' ', $raw);
    $v = trim($v);
    $v = str_replace(',', '，', $v);
    $v = preg_replace('/\s*，\s*/u', '，', $v) ?? $v;
    $v = preg_replace('/220v/i', '220V', $v) ?? $v;
    $v = trim($v);
    return [$v, $v !== $orig];
}

/**
 * 階段 8C-1：解析 8133 臺中港區碼頭設施 CSV（UTF-8 BOM、7 欄、87 列其中 1 列全空）。
 *
 * @param array<string,int> $portIdByCode
 * @return array{rows:array<int,array<string,mixed>>,meta:array<string,mixed>}
 */
function stage5_parse_8133_path(string $path, array $portIdByCode): array
{
    $csv = stage4b2_read_csv($path);
    stage4b2_assert_headers(
        $csv['headers'],
        ['碼頭區及編號', '碼頭類別', '長度', '深度', '裝卸機具', '後線土地使用情形', '設施'],
        '8133'
    );
    if (!isset($portIdByCode['TWTXG'])) {
        throw new RuntimeException('ports 表缺少必要港口代碼：TWTXG（臺中港）');
    }
    $portId = $portIdByCode['TWTXG'];
    $rows = [];
    $cleanedMeasurements = [];
    $categoryCounts = [];
    $statusCounts = ['ACTIVE' => 0, 'MAINTENANCE' => 0, 'CLOSED' => 0];
    $depthRangeCount = 0;
    $duplicateDisambiguated = 0;
    $skippedBlankRows = 0;
    $seenCodes = [];
    foreach ($csv['rows'] as $row) {
        $officialCode = trim((string) $row['碼頭區及編號']);
        if ($officialCode === '') {
            $skippedBlankRows++;
            continue;
        }
        $categoryRaw = trim((string) $row['碼頭類別']);
        if (!array_key_exists($categoryRaw, STAGE5_8133_CATEGORY_MAP)) {
            throw new RuntimeException('8133 出現未定義碼頭類別（第 ' . $row['_line'] . ' 列）：' . $categoryRaw . '，拒絕靜默對應。');
        }
        $category = STAGE5_8133_CATEGORY_MAP[$categoryRaw];
        $categoryCounts[$categoryRaw] = ($categoryCounts[$categoryRaw] ?? 0) + 1;

        $code = mb_substr($officialCode, 0, 32, 'UTF-8');
        if (isset($seenCodes[$code])) {
            $n = 2;
            do {
                $suffix = '（' . $n . '）';
                $prefixLen = 32 - mb_strlen($suffix, 'UTF-8');
                $candidate = mb_substr($officialCode, 0, max(1, $prefixLen), 'UTF-8') . $suffix;
                $n++;
            } while (isset($seenCodes[$candidate]));
            $code = $candidate;
            $duplicateDisambiguated++;
        }
        $seenCodes[$code] = true;
        $name = mb_substr($officialCode, 0, 64, 'UTF-8');

        [$lengthM, $reason] = stage5_parse_8133_length((string) $row['長度']);
        if ($reason !== null) {
            $cleanedMeasurements[] = [
                'line' => $row['_line'],
                'berth_code' => $officialCode,
                'field' => 'length_m',
                'raw' => (string) $row['長度'],
                'reason' => $reason,
            ];
        }
        [$depthM, $reason, $isDepthRange] = stage5_parse_8133_depth((string) $row['深度']);
        if ($isDepthRange) {
            $depthRangeCount++;
        }
        if ($reason !== null) {
            $cleanedMeasurements[] = [
                'line' => $row['_line'],
                'berth_code' => $officialCode,
                'field' => 'depth_m',
                'raw' => (string) $row['深度'],
                'reason' => $reason,
            ];
        }

        $operator = trim((string) $row['後線土地使用情形']);
        if ($operator === '') {
            $operator = null;
        } elseif (mb_strlen($operator, 'UTF-8') > 128) {
            $cleanedMeasurements[] = [
                'line' => $row['_line'],
                'berth_code' => $officialCode,
                'field' => 'operator_unit',
                'raw' => $operator,
                'reason' => '超過 128 字截斷',
            ];
            $operator = mb_substr($operator, 0, 128, 'UTF-8');
        }

        [$status, $statusReason] = stage5_berth_status_from_label($categoryRaw);
        $statusCounts[$status]++;
        $rows[] = [
            'port_id' => $portId,
            'berth_code' => $code,
            'berth_name' => $name,
            'category' => $category,
            'category_raw' => $categoryRaw,
            'length_m' => $lengthM,
            'width_m' => null,
            'depth_m' => $depthM,
            'operator_unit' => $operator,
            'status' => $status,
            'status_reason' => $statusReason,
            'line' => $row['_line'],
            'official_code' => $officialCode,
        ];
    }
    if ($rows === []) {
        throw new RuntimeException('8133 無有效資料列。');
    }
    return ['rows' => $rows, 'meta' => [
        'encoding' => $csv['encoding'],
        'bom' => $csv['bom'],
        'total_rows' => $csv['raw_count'],
        'target_rows' => count($rows),
        'skipped_total' => $skippedBlankRows,
        'skipped_by_port' => [],
        'skipped_blank_rows' => $skippedBlankRows,
        'cleaned_count' => count($cleanedMeasurements),
        'cleaned_measurements' => $cleanedMeasurements,
        'category_counts' => $categoryCounts,
        'status_counts' => $statusCounts,
        'depth_range_count' => $depthRangeCount,
        'duplicate_disambiguated' => $duplicateDisambiguated,
    ]];
}

/**
 * 階段 8C-1：解析 67140 花蓮港區碼頭設施 CSV（UTF-8 BOM、9 欄、25 列）。
 * depth_m 採「可靠泊水深公尺」；噸位與設施欄清洗後僅計入摘要（schema berths 無對應欄位）。
 *
 * @param array<string,int> $portIdByCode
 * @return array{rows:array<int,array<string,mixed>>,meta:array<string,mixed>}
 */
function stage5_parse_67140_path(string $path, array $portIdByCode): array
{
    $csv = stage4b2_read_csv($path);
    stage4b2_assert_headers(
        $csv['headers'],
        ['碼頭名稱', '長度公尺', '設計深度公尺', '可靠泊水深公尺', '泊船噸位', '船舶加水設施', '岸水岸電設施', '地表水設施', '用途說明'],
        '67140'
    );
    if (!isset($portIdByCode['TWHUN'])) {
        throw new RuntimeException('ports 表缺少必要港口代碼：TWHUN（花蓮港）');
    }
    $portId = $portIdByCode['TWHUN'];
    $rows = [];
    $cleanedMeasurements = [];
    $categoryCounts = [];
    $statusCounts = ['ACTIVE' => 0, 'MAINTENANCE' => 0, 'CLOSED' => 0];
    $seenCodes = [];
    $facilityColumns = ['船舶加水設施', '岸水岸電設施', '地表水設施'];
    $facilitySummary = [];
    foreach ($facilityColumns as $facilityColumn) {
        $facilitySummary[$facilityColumn] = [];
    }
    $facilityCleanedCells = 0;
    $facilityUnknown = [];
    $tonnageTotal = 0;
    foreach ($csv['rows'] as $row) {
        $codeOriginal = trim((string) $row['碼頭名稱']);
        if ($codeOriginal === '') {
            throw new RuntimeException('67140 第 ' . $row['_line'] . ' 列碼頭名稱空白。');
        }
        if (isset($seenCodes[$codeOriginal])) {
            throw new RuntimeException('67140 出現重複碼頭名稱：' . $codeOriginal);
        }
        $seenCodes[$codeOriginal] = true;
        $code = mb_substr($codeOriginal, 0, 32, 'UTF-8');
        if ($code !== $codeOriginal) {
            $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'berth_code', 'raw' => $codeOriginal, 'reason' => '超過 32 字截斷'];
        }
        $name = mb_substr($codeOriginal, 0, 64, 'UTF-8');
        if ($name !== $codeOriginal) {
            $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'berth_name', 'raw' => $codeOriginal, 'reason' => '超過 64 字截斷'];
        }
        $purposeRaw = trim((string) $row['用途說明']);
        if (!array_key_exists($purposeRaw, STAGE5_67140_CATEGORY_MAP)) {
            throw new RuntimeException('67140 出現未定義用途說明（第 ' . $row['_line'] . ' 列）：' . $purposeRaw . '，拒絕靜默對應。');
        }
        $category = STAGE5_67140_CATEGORY_MAP[$purposeRaw];
        $categoryCounts[$purposeRaw] = ($categoryCounts[$purposeRaw] ?? 0) + 1;

        [$lengthM, $reason] = stage5_parse_67140_measure((string) $row['長度公尺'], 99999.99);
        if ($reason !== null) {
            $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'length_m', 'raw' => (string) $row['長度公尺'], 'reason' => $reason];
        }
        [$designDepthRaw, $reason] = stage5_parse_67140_measure((string) $row['設計深度公尺'], 999.99);
        if ($reason !== null) {
            $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => '設計深度公尺', 'raw' => (string) $row['設計深度公尺'], 'reason' => $reason];
        }
        [$depthM, $reason] = stage5_parse_67140_measure((string) $row['可靠泊水深公尺'], 999.99);
        if ($reason !== null) {
            $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'depth_m', 'raw' => (string) $row['可靠泊水深公尺'], 'reason' => $reason];
        }
        [$tonnage, $reason] = stage5_parse_67140_measure((string) $row['泊船噸位'], 999999999.99);
        if ($reason !== null) {
            $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => '泊船噸位', 'raw' => (string) $row['泊船噸位'], 'reason' => $reason];
        }
        if ($tonnage !== null) {
            $tonnageTotal += (int) round((float) $tonnage);
        }

        $facilityValues = [];
        foreach ($facilityColumns as $facilityColumn) {
            [$cleanedFacility, $wasCleaned] = stage5_clean_67140_facility((string) $row[$facilityColumn]);
            if ($wasCleaned) {
                $facilityCleanedCells++;
            }
            $facilityValues[$facilityColumn] = $cleanedFacility;
            $label = $cleanedFacility === '' ? '空白' : $cleanedFacility;
            $facilitySummary[$facilityColumn][$label] = ($facilitySummary[$facilityColumn][$label] ?? 0) + 1;
            if ($cleanedFacility !== '' && !in_array($cleanedFacility, ['有', '無', '有，220V'], true)) {
                $facilityUnknown[] = ['line' => $row['_line'], 'field' => $facilityColumn, 'value' => $cleanedFacility];
            }
        }

        [$status, $statusReason] = stage5_berth_status_from_label($purposeRaw);
        $statusCounts[$status]++;
        $rows[] = [
            'port_id' => $portId,
            'berth_code' => $code,
            'berth_name' => $name,
            'category' => $category,
            'category_raw' => $purposeRaw,
            'length_m' => $lengthM,
            'width_m' => null,
            'depth_m' => $depthM,
            'operator_unit' => null,
            'status' => $status,
            'status_reason' => $statusReason,
            'line' => $row['_line'],
            'design_depth_m' => $designDepthRaw,
            'tonnage' => $tonnage,
            'facilities' => $facilityValues,
        ];
    }
    if ($rows === []) {
        throw new RuntimeException('67140 無有效資料列。');
    }
    return ['rows' => $rows, 'meta' => [
        'encoding' => $csv['encoding'],
        'bom' => $csv['bom'],
        'total_rows' => $csv['raw_count'],
        'target_rows' => count($rows),
        'skipped_total' => 0,
        'skipped_by_port' => [],
        'cleaned_count' => count($cleanedMeasurements),
        'cleaned_measurements' => $cleanedMeasurements,
        'category_counts' => $categoryCounts,
        'status_counts' => $statusCounts,
        'facility_cleaned_cells' => $facilityCleanedCells,
        'facility_summary' => $facilitySummary,
        'facility_unknown' => $facilityUnknown,
        'tonnage_total' => $tonnageTotal,
        'depth_source' => '可靠泊水深公尺',
    ]];
}

/**
 * 階段 5A／7B-2／8C-1 共用：解析通過下載驗證的月報／碼頭原始檔為清洗後列（不寫入 DB）。
 * 沿用 STAGE4B2_CATEGORY_MAP、尺寸清洗與狀態判定等既有規則。
 * 階段 7B-2 新增 8366（郵輪旅客）與 43479（高雄港門哨 114 年）。
 *
 * @param array<string,int> $portIdByCode
 * @return array{rows:array<int,array<string,mixed>>,meta:array<string,mixed>}
 */
function stage5_prepare_source_rows(string $sourceKey, string $path, array $portIdByCode): array
{
    if ($sourceKey === '8365') {
        $p = stage5_parse_monthly_path($path, '8365', ['進港艘次-總計', '進港總噸位-總計'], $portIdByCode);
        $rows = [];
        foreach ($p['target'] as $item) {
            $r = $item['row'];
            $rows[] = [
                'port_id' => $item['port_id'],
                'port_code' => $item['port_code'],
                'stat_year' => $item['stat_year'],
                'stat_month' => $item['stat_month'],
                'vessel_calls' => stage4b2_parse_unsigned_int((string) $r['進港艘次-總計'], '8365 進港艘次-總計 第 ' . $r['_line'] . ' 列'),
                'gross_tonnage_total' => stage4b2_parse_unsigned_int((string) $r['進港總噸位-總計'], '8365 進港總噸位-總計 第 ' . $r['_line'] . ' 列'),
            ];
        }
        return ['rows' => $rows, 'meta' => [
            'encoding' => $p['encoding'],
            'bom' => $p['bom'],
            'total_rows' => $p['total_rows'],
            'target_rows' => count($rows),
            'skipped_total' => $p['skipped_total'],
            'skipped_by_port' => $p['skipped_by_port'],
        ]];
    }

    if ($sourceKey === '8368') {
        $p = stage5_parse_monthly_path($path, '8368', ['總計'], $portIdByCode);
        $rows = [];
        foreach ($p['target'] as $item) {
            $r = $item['row'];
            $rows[] = [
                'port_id' => $item['port_id'],
                'port_code' => $item['port_code'],
                'stat_year' => $item['stat_year'],
                'stat_month' => $item['stat_month'],
                'container_teu' => stage4b2_parse_nonnegative_decimal((string) $r['總計'], '8368 總計 第 ' . $r['_line'] . ' 列', 9999999999.99),
            ];
        }
        return ['rows' => $rows, 'meta' => [
            'encoding' => $p['encoding'],
            'bom' => $p['bom'],
            'total_rows' => $p['total_rows'],
            'target_rows' => count($rows),
            'skipped_total' => $p['skipped_total'],
            'skipped_by_port' => $p['skipped_by_port'],
        ]];
    }

    if ($sourceKey === '8369') {
        $p = stage5_parse_monthly_path($path, '8369', ['總計'], $portIdByCode);
        $rows = [];
        foreach ($p['target'] as $item) {
            $r = $item['row'];
            $rows[] = [
                'port_id' => $item['port_id'],
                'port_code' => $item['port_code'],
                'stat_year' => $item['stat_year'],
                'stat_month' => $item['stat_month'],
                'cargo_throughput_mt' => stage4b2_parse_nonnegative_decimal((string) $r['總計'], '8369 總計 第 ' . $r['_line'] . ' 列', 999999999999.99),
            ];
        }
        return ['rows' => $rows, 'meta' => [
            'encoding' => $p['encoding'],
            'bom' => $p['bom'],
            'total_rows' => $p['total_rows'],
            'target_rows' => count($rows),
            'skipped_total' => $p['skipped_total'],
            'skipped_by_port' => $p['skipped_by_port'],
        ]];
    }

    if ($sourceKey === '8366') {
        return stage5_parse_cruise_8366_path($path, $portIdByCode);
    }

    if ($sourceKey === '43488') {
        return stage5_parse_gate_csv_path($path, '43488', $portIdByCode, 'TWKEL', 2025, null);
    }

    if ($sourceKey === '43479') {
        return stage5_parse_gate_csv_path($path, '43479', $portIdByCode, 'TWKHH', 2025, 9639316);
    }

    if ($sourceKey === '43490') {
        return stage5_parse_gate_csv_path($path, '43490', $portIdByCode, 'TWTPE', 2025, 2891381);
    }

    if ($sourceKey === '43480') {
        return stage5_parse_gate_csv_path($path, '43480', $portIdByCode, 'TWTXG', 2025, 4102244);
    }

    if ($sourceKey === '43489') {
        return stage5_parse_gate_csv_path($path, '43489', $portIdByCode, 'TWHUN', 2025, 0);
    }

    if ($sourceKey === '157870') {
        return stage5_parse_gate_csv_path($path, '157870', $portIdByCode, 'TWAPG', 2025, 118329);
    }

    if ($sourceKey === '8133') {
        return stage5_parse_8133_path($path, $portIdByCode);
    }

    if ($sourceKey === '67140') {
        return stage5_parse_67140_path($path, $portIdByCode);
    }

    if ($sourceKey === '73218') {
        $csv = stage4b2_read_csv($path);
        stage4b2_assert_headers(
            $csv['headers'],
            ['碼頭類別', '碼頭區及編號', '長度', '深度', '裝卸機具', '後線土地使用情形'],
            '73218'
        );
        if (!isset($portIdByCode['TWKEL'])) {
            throw new RuntimeException('ports 表缺少必要港口代碼：TWKEL（基隆港）');
        }
        $kelPortId = $portIdByCode['TWKEL'];
        $rows = [];
        $cleanedMeasurements = [];
        $categoryCounts = [];
        $statusCounts = ['ACTIVE' => 0, 'MAINTENANCE' => 0, 'CLOSED' => 0];
        $depthRangeCount = 0;
        $duplicateDisambiguated = 0;
        $seenCodes = [];
        foreach ($csv['rows'] as $row) {
            $officialCode = trim((string) $row['碼頭區及編號']);
            if ($officialCode === '') {
                throw new RuntimeException('73218 第 ' . $row['_line'] . ' 列碼頭區及編號空白。');
            }
            $categoryRaw = trim((string) $row['碼頭類別']);
            if (!array_key_exists($categoryRaw, STAGE5_73218_CATEGORY_MAP)) {
                throw new RuntimeException('73218 出現未定義碼頭類別（第 ' . $row['_line'] . ' 列）：' . $categoryRaw . '，拒絕靜默對應。');
            }
            $category = STAGE5_73218_CATEGORY_MAP[$categoryRaw];
            $categoryCounts[$categoryRaw] = ($categoryCounts[$categoryRaw] ?? 0) + 1;

            // 官方 58 列中有 2 組重複「碼頭區及編號」；首列保留官方碼，重複列以類別後綴區隔，避免覆蓋。
            $code = $officialCode;
            if (isset($seenCodes[$code])) {
                $suffix = '（' . $categoryRaw . '）';
                $candidate = mb_substr($officialCode . $suffix, 0, 32, 'UTF-8');
                $n = 2;
                while (isset($seenCodes[$candidate])) {
                    $candidate = mb_substr($officialCode . $suffix . '#' . $n, 0, 32, 'UTF-8');
                    $n++;
                }
                $code = $candidate;
                $duplicateDisambiguated++;
            }
            $seenCodes[$code] = true;
            $name = $code;

            [$lengthM, $reason] = stage4b2_clean_measure((string) $row['長度'], 99999.99);
            if ($reason !== null) {
                $cleanedMeasurements[] = [
                    'line' => $row['_line'],
                    'berth_code' => $officialCode,
                    'field' => 'length_m',
                    'raw' => (string) $row['長度'],
                    'reason' => $reason,
                ];
            }
            [$depthM, $reason, $isDepthRange] = stage5_parse_73218_depth((string) $row['深度']);
            if ($isDepthRange) {
                $depthRangeCount++;
            }
            if ($reason !== null) {
                $cleanedMeasurements[] = [
                    'line' => $row['_line'],
                    'berth_code' => $officialCode,
                    'field' => 'depth_m',
                    'raw' => (string) $row['深度'],
                    'reason' => $reason,
                ];
            }

            $status = 'ACTIVE';
            $statusCounts[$status]++;
            $rows[] = [
                'port_id' => $kelPortId,
                'berth_code' => $code,
                'berth_name' => $name,
                'category' => $category,
                'category_raw' => $categoryRaw,
                'length_m' => $lengthM,
                'width_m' => null,
                'depth_m' => $depthM,
                'operator_unit' => null,
                'status' => $status,
                'note' => trim((string) $row['後線土地使用情形']),
                'line' => $row['_line'],
                'official_code' => $officialCode,
            ];
        }
        if ($rows === []) {
            throw new RuntimeException('73218 無有效資料列。');
        }
        return ['rows' => $rows, 'meta' => [
            'encoding' => $csv['encoding'],
            'bom' => $csv['bom'],
            'total_rows' => $csv['raw_count'],
            'target_rows' => count($rows),
            'skipped_total' => 0,
            'skipped_by_port' => [],
            'cleaned_count' => count($cleanedMeasurements),
            'cleaned_measurements' => $cleanedMeasurements,
            'category_counts' => $categoryCounts,
            'status_counts' => $statusCounts,
            'depth_range_count' => $depthRangeCount,
            'duplicate_disambiguated' => $duplicateDisambiguated,
        ]];
    }

    if ($sourceKey === '100783') {
        $csv = stage4b2_read_csv($path);
        stage4b2_assert_headers(
            $csv['headers'],
            ['碼頭編號', '長度公尺', '寬度公尺', '使用水深公尺', '碼頭類別', '使用單位/財產單位', '備註'],
            '100783'
        );
        if (!isset($portIdByCode['TWKHH'])) {
            throw new RuntimeException('ports 表缺少必要港口代碼：TWKHH（高雄港）');
        }
        $khhPortId = $portIdByCode['TWKHH'];
        $rows = [];
        $cleanedMeasurements = [];
        $categoryCounts = [];
        $statusCounts = ['ACTIVE' => 0, 'MAINTENANCE' => 0, 'CLOSED' => 0];
        $statusExceptions = [];
        $seenCodes = [];
        foreach ($csv['rows'] as $row) {
            $codeOriginal = trim((string) $row['碼頭編號']);
            if ($codeOriginal === '') {
                throw new RuntimeException('100783 第 ' . $row['_line'] . ' 列碼頭編號空白。');
            }
            if (isset($seenCodes[$codeOriginal])) {
                throw new RuntimeException('100783 出現重複碼頭編號：' . $codeOriginal);
            }
            $seenCodes[$codeOriginal] = true;
            $code = mb_substr($codeOriginal, 0, 32, 'UTF-8');
            if ($code !== $codeOriginal) {
                $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'berth_code', 'raw' => $codeOriginal, 'reason' => '超過 32 字截斷'];
            }
            $nameOriginal = str_contains($codeOriginal, '碼頭') ? $codeOriginal : ($codeOriginal . '碼頭');
            $name = mb_substr($nameOriginal, 0, 64, 'UTF-8');
            if ($name !== $nameOriginal) {
                $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'berth_name', 'raw' => $nameOriginal, 'reason' => '超過 64 字截斷'];
            }
            $categoryRaw = trim((string) $row['碼頭類別']);
            if (!array_key_exists($categoryRaw, STAGE4B2_CATEGORY_MAP)) {
                throw new RuntimeException('100783 出現未定義碼頭類別（第 ' . $row['_line'] . ' 列）：' . $categoryRaw . '，拒絕靜默對應。');
            }
            $category = STAGE4B2_CATEGORY_MAP[$categoryRaw];
            $categoryCounts[$categoryRaw] = ($categoryCounts[$categoryRaw] ?? 0) + 1;

            $operator = trim((string) $row['使用單位/財產單位']);
            if ($operator === '') {
                $operator = null;
            } elseif (mb_strlen($operator, 'UTF-8') > 128) {
                $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'operator_unit', 'raw' => $operator, 'reason' => '超過 128 字截斷'];
                $operator = mb_substr($operator, 0, 128, 'UTF-8');
            }

            [$lengthM, $reason] = stage4b2_clean_measure((string) $row['長度公尺'], 99999.99);
            if ($reason !== null) {
                $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'length_m', 'raw' => (string) $row['長度公尺'], 'reason' => $reason];
            }
            [$widthM, $reason] = stage4b2_clean_measure((string) $row['寬度公尺'], 99999.99);
            if ($reason !== null) {
                $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'width_m', 'raw' => (string) $row['寬度公尺'], 'reason' => $reason];
            }
            [$depthM, $reason] = stage4b2_clean_measure((string) $row['使用水深公尺'], 999.99);
            if ($reason !== null) {
                $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'depth_m', 'raw' => (string) $row['使用水深公尺'], 'reason' => $reason];
            }

            $note = trim((string) $row['備註']);
            [$status, $statusReason] = stage4b2_berth_status($note);
            $statusCounts[$status]++;
            if ($statusReason !== '') {
                $statusExceptions[] = [
                    'line' => $row['_line'],
                    'berth_code' => $codeOriginal,
                    'note' => $note,
                    'status' => $status,
                    'reason' => $statusReason,
                ];
            }

            $rows[] = [
                'port_id' => $khhPortId,
                'berth_code' => $code,
                'berth_name' => $name,
                'category' => $category,
                'category_raw' => $categoryRaw,
                'length_m' => $lengthM,
                'width_m' => $widthM,
                'depth_m' => $depthM,
                'operator_unit' => $operator,
                'status' => $status,
                'note' => $note,
                'line' => $row['_line'],
            ];
        }
        if (count($rows) !== 139) {
            throw new RuntimeException('100783 資料列數應為 139，實際 ' . count($rows) . '。');
        }
        return ['rows' => $rows, 'meta' => [
            'encoding' => $csv['encoding'],
            'bom' => $csv['bom'],
            'total_rows' => $csv['raw_count'],
            'target_rows' => count($rows),
            'skipped_total' => 0,
            'skipped_by_port' => [],
            'cleaned_count' => count($cleanedMeasurements),
            'cleaned_measurements' => $cleanedMeasurements,
            'category_counts' => $categoryCounts,
            'status_counts' => $statusCounts,
            'status_exceptions' => $statusExceptions,
        ]];
    }

    throw new RuntimeException('不支援的月報／碼頭來源：' . $sourceKey);
}

/**
 * 階段 5A 共用：以單一交易冪等寫入已解析列。
 * - port_monthly_stats 各來源僅更新負責欄位，不刪除、不清空既有資料列。
 * - berths 僅 upsert 100783／73218 真實列，保留既有示範碼頭列。
 *
 * @param array<int,array<string,mixed>> $rows
 * @param array<string,mixed> $meta
 * @return array{inserted:int,updated:int,records_processed:int}
 */
function stage5_import_prepared_source(PDO $pdo, string $sourceKey, array $rows, array $meta): array
{
    $inserted = 0;
    $updated = 0;
    $skippedMissing = 0;
    $pdo->beginTransaction();
    try {
        if (in_array($sourceKey, ['8365', '8368', '8369', '8366', '43488', '43479'], true)) {
            $stmt = $pdo->query('SELECT port_id, stat_year, stat_month, data_source FROM port_monthly_stats FOR UPDATE');
            $existing = [];
            foreach ($stmt->fetchAll() as $r) {
                $key = stage4b2_key((int) $r['port_id'], (int) $r['stat_year'], (int) $r['stat_month']);
                $existing[$key] = (string) $r['data_source'];
            }

            if ($sourceKey === '8365') {
                $stmtUp = $pdo->prepare(
                    'INSERT INTO port_monthly_stats
                        (port_id, stat_year, stat_month, vessel_calls, gross_tonnage_total, data_source)
                     VALUES
                        (:port_id, :stat_year, :stat_month, :vessel_calls, :gross_tonnage_total, :data_source)
                     ON DUPLICATE KEY UPDATE
                        vessel_calls = VALUES(vessel_calls),
                        gross_tonnage_total = VALUES(gross_tonnage_total)'
                );
            } elseif ($sourceKey === '8368') {
                $stmtUp = $pdo->prepare(
                    'INSERT INTO port_monthly_stats
                        (port_id, stat_year, stat_month, container_teu, data_source)
                     VALUES
                        (:port_id, :stat_year, :stat_month, :container_teu, :data_source)
                     ON DUPLICATE KEY UPDATE
                        container_teu = VALUES(container_teu)'
                );
            } elseif ($sourceKey === '8369') {
                $stmtUp = $pdo->prepare(
                    'INSERT INTO port_monthly_stats
                        (port_id, stat_year, stat_month, cargo_throughput_mt, data_source)
                     VALUES
                        (:port_id, :stat_year, :stat_month, :cargo_throughput_mt, :data_source)
                     ON DUPLICATE KEY UPDATE
                        cargo_throughput_mt = VALUES(cargo_throughput_mt)'
                );
            } elseif ($sourceKey === '8366') {
                // 8366 僅更新既有月份列（不改動其他欄位）；無既有列者略過並註記。
                $stmtUp = $pdo->prepare(
                    'UPDATE port_monthly_stats
                        SET cruise_passengers = :cruise_passengers
                      WHERE port_id = :port_id AND stat_year = :stat_year AND stat_month = :stat_month'
                );
            } else {
                $stmtUp = $pdo->prepare(
                    'INSERT INTO port_monthly_stats
                        (port_id, stat_year, stat_month, gate_vehicles, data_source)
                     VALUES
                        (:port_id, :stat_year, :stat_month, :gate_vehicles, :data_source)
                     ON DUPLICATE KEY UPDATE
                        gate_vehicles = VALUES(gate_vehicles)'
                );
            }

            $stmtDs = $pdo->prepare(
                'UPDATE port_monthly_stats
                    SET data_source = :data_source
                  WHERE port_id = :port_id AND stat_year = :stat_year AND stat_month = :stat_month'
            );

            foreach ($rows as $r) {
                $key = stage4b2_key((int) $r['port_id'], (int) $r['stat_year'], (int) $r['stat_month']);
                $isExisting = array_key_exists($key, $existing);
                if ($sourceKey === '8366' && !$isExisting) {
                    $skippedMissing++;
                    continue;
                }
                if ($sourceKey === '8365') {
                    $stmtUp->execute([
                        ':port_id' => $r['port_id'],
                        ':stat_year' => $r['stat_year'],
                        ':stat_month' => $r['stat_month'],
                        ':vessel_calls' => $r['vessel_calls'],
                        ':gross_tonnage_total' => $r['gross_tonnage_total'],
                        ':data_source' => 'TWPORT_8365_8368',
                    ]);
                } elseif ($sourceKey === '8368') {
                    $stmtUp->execute([
                        ':port_id' => $r['port_id'],
                        ':stat_year' => $r['stat_year'],
                        ':stat_month' => $r['stat_month'],
                        ':container_teu' => $r['container_teu'],
                        ':data_source' => 'TWPORT_8365_8368',
                    ]);
                } elseif ($sourceKey === '8369') {
                    $stmtUp->execute([
                        ':port_id' => $r['port_id'],
                        ':stat_year' => $r['stat_year'],
                        ':stat_month' => $r['stat_month'],
                        ':cargo_throughput_mt' => $r['cargo_throughput_mt'],
                        ':data_source' => 'TWPORT_8365_8368_8369',
                    ]);
                } elseif ($sourceKey === '8366') {
                    $stmtUp->execute([
                        ':port_id' => $r['port_id'],
                        ':stat_year' => $r['stat_year'],
                        ':stat_month' => $r['stat_month'],
                        ':cruise_passengers' => $r['cruise_passengers'],
                    ]);
                } elseif ($sourceKey === '43479') {
                    $stmtUp->execute([
                        ':port_id' => $r['port_id'],
                        ':stat_year' => $r['stat_year'],
                        ':stat_month' => $r['stat_month'],
                        ':gate_vehicles' => $r['gate_vehicles'],
                        ':data_source' => 'TWPORT_8365_8368_43479',
                    ]);
                } else {
                    $stmtUp->execute([
                        ':port_id' => $r['port_id'],
                        ':stat_year' => $r['stat_year'],
                        ':stat_month' => $r['stat_month'],
                        ':gate_vehicles' => $r['gate_vehicles'],
                        ':data_source' => 'TWPORT_8365_8368_8369_43488',
                    ]);
                }

                if ($isExisting) {
                    $updated++;
                    $oldSource = $existing[$key];
                } else {
                    $inserted++;
                    $oldSource = 'TWPORT_8365_8368';
                    $existing[$key] = $oldSource;
                }

                $newSource = stage5_compose_data_source($oldSource, $sourceKey);
                if ($newSource !== $oldSource) {
                    $stmtDs->execute([
                        ':data_source' => $newSource,
                        ':port_id' => $r['port_id'],
                        ':stat_year' => $r['stat_year'],
                        ':stat_month' => $r['stat_month'],
                    ]);
                    $existing[$key] = $newSource;
                }
            }
        } elseif (in_array($sourceKey, ['43490', '43480', '43489', '157870'], true)) {
            // 階段 8C-1 新門哨來源：僅更新既有月份列的 gate_vehicles，保留既有 data_source 與其他欄位。
            $stmt = $pdo->query('SELECT port_id, stat_year, stat_month FROM port_monthly_stats FOR UPDATE');
            $existingKeys = [];
            foreach ($stmt->fetchAll() as $r) {
                $key = stage4b2_key((int) $r['port_id'], (int) $r['stat_year'], (int) $r['stat_month']);
                $existingKeys[$key] = true;
            }
            $stmtUp = $pdo->prepare(
                'UPDATE port_monthly_stats
                    SET gate_vehicles = :gate_vehicles
                  WHERE port_id = :port_id AND stat_year = :stat_year AND stat_month = :stat_month'
            );
            foreach ($rows as $r) {
                $key = stage4b2_key((int) $r['port_id'], (int) $r['stat_year'], (int) $r['stat_month']);
                if (!isset($existingKeys[$key])) {
                    $skippedMissing++;
                    continue;
                }
                $stmtUp->execute([
                    ':gate_vehicles' => $r['gate_vehicles'],
                    ':port_id' => $r['port_id'],
                    ':stat_year' => $r['stat_year'],
                    ':stat_month' => $r['stat_month'],
                ]);
                $updated++;
            }
        } elseif (in_array($sourceKey, ['100783', '73218', '8133', '67140'], true)) {
            $portId = $rows !== [] ? (int) $rows[0]['port_id'] : 0;
            $stmt = $pdo->prepare('SELECT berth_code FROM berths WHERE port_id = :port_id FOR UPDATE');
            $stmt->execute([':port_id' => $portId]);
            $existingCodes = [];
            foreach ($stmt->fetchAll() as $r) {
                $existingCodes[(string) $r['berth_code']] = true;
            }
            $stmtUp = $pdo->prepare(
                'INSERT INTO berths
                    (port_id, berth_code, berth_name, category, length_m, width_m, depth_m, operator_unit, status)
                 VALUES
                    (:port_id, :berth_code, :berth_name, :category, :length_m, :width_m, :depth_m, :operator_unit, :status)
                 ON DUPLICATE KEY UPDATE
                    berth_name = VALUES(berth_name),
                    category = VALUES(category),
                    length_m = VALUES(length_m),
                    width_m = VALUES(width_m),
                    depth_m = VALUES(depth_m),
                    operator_unit = VALUES(operator_unit),
                    status = VALUES(status)'
            );
            foreach ($rows as $b) {
                $code = (string) $b['berth_code'];
                if (isset($existingCodes[$code])) {
                    $updated++;
                } else {
                    $inserted++;
                    $existingCodes[$code] = true;
                }
                $stmtUp->execute([
                    ':port_id' => $b['port_id'],
                    ':berth_code' => $b['berth_code'],
                    ':berth_name' => $b['berth_name'],
                    ':category' => $b['category'],
                    ':length_m' => $b['length_m'],
                    ':width_m' => $b['width_m'],
                    ':depth_m' => $b['depth_m'],
                    ':operator_unit' => $b['operator_unit'],
                    ':status' => $b['status'],
                ]);
            }
        } else {
            throw new RuntimeException('不支援的匯入來源：' . $sourceKey);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'inserted' => $inserted,
        'updated' => $updated,
        'skipped_missing' => $skippedMissing,
        'records_processed' => $inserted + $updated,
    ];
}

function stage4b2_run_cli(array $argv = []): int
{
$dryRun = false;
if (isset($argv[1])) {
    if ($argv[1] === '--dry-run') {
        $dryRun = true;
    } else {
        fwrite(STDERR, '用法：php scripts/import_real_stage4b.php [--dry-run]' . PHP_EOL);
        return 2;
    }
}

$runStartedAt = date('Y-m-d H:i:s');
stage4b2_out('=== 階段 4B-2 真實資料匯入（port_monthly_stats、berths） ===');
stage4b2_out('執行時間：' . $runStartedAt . '（Asia/Taipei）');
stage4b2_out('模式：' . ($dryRun ? '--dry-run（只讀檢查，不寫入 DB／sync_logs）' : '正式匯入'));

try {
    $pdo = db();
} catch (Throwable $e) {
    fwrite(STDERR, '[import_real_stage4b] 資料庫連線失敗：' . $e->getMessage() . PHP_EOL);
    return 1;
}

$fileLogs = [];
$failedSource = null;
$failureMessage = null;

try {
    // ------------------------------------------------------------------
    // 讀取港口對照（僅目前 ports 表已存在的港口）
    // ------------------------------------------------------------------
    $portIdByCode = [];
    $portNameByCode = [];
    $stmt = $pdo->query('SELECT id, port_code, port_name FROM ports');
    foreach ($stmt->fetchAll() as $row) {
        $portIdByCode[(string) $row['port_code']] = (int) $row['id'];
        $portNameByCode[(string) $row['port_code']] = (string) $row['port_name'];
    }
    foreach (STAGE4B2_PORT_NAME_TO_CODE as $name => $code) {
        if (!isset($portIdByCode[$code])) {
            throw new RuntimeException('ports 表缺少必要港口：' . $name . '（' . $code . '）');
        }
    }
    stage4b2_out('目標港口：高雄港 → TWKHH（port_id=' . $portIdByCode['TWKHH'] . '）、基隆港 → TWKEL（port_id=' . $portIdByCode['TWKEL'] . '）');

    // 確認 port_monthly_stats 未被其他資料表以 FK 參照
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'port_monthly_stats'"
    );
    $stmt->execute();
    $refCount = (int) $stmt->fetchColumn();
    if ($refCount > 0) {
        throw new RuntimeException('port_monthly_stats 被其他資料表外鍵參照，禁止清理資料列。');
    }
    stage4b2_out('外鍵檢查：port_monthly_stats 沒有被子表參照（可安全清理殘留 DEMO_SEED）。');

    // ------------------------------------------------------------------
    // 1) 解析 8365 / 8368 / 8369
    // ------------------------------------------------------------------
    $p8365 = stage4b2_parse_monthly_port_csv('8365_vessel_calls.csv', ['進港艘次-總計', '進港總噸位-總計'], $portIdByCode);
    $rows8365 = [];
    foreach ($p8365['target'] as $item) {
        $r = $item['row'];
        $rows8365[] = [
            'port_id' => $item['port_id'],
            'port_code' => $item['port_code'],
            'stat_year' => $item['stat_year'],
            'stat_month' => $item['stat_month'],
            'vessel_calls' => stage4b2_parse_unsigned_int((string) $r['進港艘次-總計'], '8365 進港艘次-總計 第 ' . $r['_line'] . ' 列'),
            'gross_tonnage_total' => stage4b2_parse_unsigned_int((string) $r['進港總噸位-總計'], '8365 進港總噸位-總計 第 ' . $r['_line'] . ' 列'),
        ];
    }
    // 註：gross_tonnage_total 採用「進港總噸位-總計」，避免進港＋出港重複計算同一船舶艘次。

    $p8368 = stage4b2_parse_monthly_port_csv('8368_container_teu.csv', ['總計'], $portIdByCode);
    $rows8368 = [];
    foreach ($p8368['target'] as $item) {
        $r = $item['row'];
        $rows8368[] = [
            'port_id' => $item['port_id'],
            'port_code' => $item['port_code'],
            'stat_year' => $item['stat_year'],
            'stat_month' => $item['stat_month'],
            'container_teu' => stage4b2_parse_nonnegative_decimal((string) $r['總計'], '8368 總計 第 ' . $r['_line'] . ' 列', 9999999999.99),
        ];
    }

    $p8369 = stage4b2_parse_monthly_port_csv('8369_cargo_throughput.csv', ['總計'], $portIdByCode);
    $rows8369 = [];
    foreach ($p8369['target'] as $item) {
        $r = $item['row'];
        $rows8369[] = [
            'port_id' => $item['port_id'],
            'port_code' => $item['port_code'],
            'stat_year' => $item['stat_year'],
            'stat_month' => $item['stat_month'],
            'cargo_throughput_mt' => stage4b2_parse_nonnegative_decimal((string) $r['總計'], '8369 總計 第 ' . $r['_line'] . ' 列', 999999999999.99),
        ];
    }

    // ------------------------------------------------------------------
    // 2) 解析 43488（BIG5→UTF-8、民國 114 年 = 2025、只取 TWKEL、略過 Total 列、去逗號）
    // ------------------------------------------------------------------
    $csv43488 = stage4b2_read_csv(STAGE4B2_RAW_DIR . DIRECTORY_SEPARATOR . '43488_kel_gate_vehicles_114.csv');
    stage4b2_assert_headers($csv43488['headers'], ['月份', '進出', 'Total'], '43488');
    $kelPortId = $portIdByCode['TWKEL'];
    $gateByMonth = [];
    $totalRowsSkipped = 0;
    $cropped43488Total = null;
    foreach ($csv43488['rows'] as $row) {
        $monthRaw = trim((string) $row['月份']);
        $inOut = trim((string) $row['進出']);
        if ($monthRaw === '' && $inOut === 'Total') {
            $totalRowsSkipped++;
            $cropped43488Total = $row;
            continue;
        }
        if (preg_match('/^\d{1,2}$/', $monthRaw) !== 1 || !in_array($inOut, ['In', 'Out'], true)) {
            throw new RuntimeException('43488 出現非預期列（第 ' . $row['_line'] . ' 列）：' . $monthRaw . ' / ' . $inOut);
        }
        $month = (int) $monthRaw;
        if ($month < 1 || $month > 12) {
            throw new RuntimeException('43488 月份超出範圍：' . $monthRaw);
        }
        $totalRaw = str_replace(',', '', trim((string) $row['Total']));
        if (preg_match('/^\d+$/', $totalRaw) !== 1) {
            throw new RuntimeException('43488 Total 欄非整數（第 ' . $row['_line'] . ' 列）：' . $row['Total']);
        }
        $gateByMonth[$month][$inOut] = (int) $totalRaw;
    }
    for ($m = 1; $m <= 12; $m++) {
        if (!isset($gateByMonth[$m]['In'], $gateByMonth[$m]['Out'])) {
            throw new RuntimeException('43488 缺少月份 ' . $m . ' 的 In 或 Out 明細列。');
        }
    }
    if ($totalRowsSkipped !== 1) {
        throw new RuntimeException('43488 應有且僅有 1 列 Total 彙總列，實際 ' . $totalRowsSkipped . ' 列。');
    }
    $rows43488 = [];
    foreach ($gateByMonth as $month => $pair) {
        $rows43488[] = [
            'port_id' => $kelPortId,
            'port_code' => 'TWKEL',
            'stat_year' => 2025, // 民國 114 年 + 1911 = 2025
            'stat_month' => (int) $month,
            'gate_vehicles' => (int) ($pair['In'] + $pair['Out']),
        ];
    }
    usort($rows43488, static fn (array $a, array $b): int => $a['stat_month'] <=> $b['stat_month']);

    // ------------------------------------------------------------------
    // 3) 解析 100783 碼頭設施 139 列
    // ------------------------------------------------------------------
    $csv100783 = stage4b2_read_csv(STAGE4B2_RAW_DIR . DIRECTORY_SEPARATOR . '100783_khh_berth_facilities.csv');
    stage4b2_assert_headers(
        $csv100783['headers'],
        ['碼頭編號', '長度公尺', '寬度公尺', '使用水深公尺', '碼頭類別', '使用單位/財產單位', '備註'],
        '100783'
    );
    $khhPortId = $portIdByCode['TWKHH'];
    $berthRows = [];
    $cleanedMeasurements = [];
    $categoryCounts = [];
    $statusCounts = ['ACTIVE' => 0, 'MAINTENANCE' => 0, 'CLOSED' => 0];
    $statusExceptions = [];
    $seenCodes = [];
    foreach ($csv100783['rows'] as $row) {
        $codeOriginal = trim((string) $row['碼頭編號']);
        if ($codeOriginal === '') {
            throw new RuntimeException('100783 第 ' . $row['_line'] . ' 列碼頭編號空白。');
        }
        if (isset($seenCodes[$codeOriginal])) {
            throw new RuntimeException('100783 出現重複碼頭編號：' . $codeOriginal);
        }
        $seenCodes[$codeOriginal] = true;
        $code = mb_substr($codeOriginal, 0, 32, 'UTF-8');
        if ($code !== $codeOriginal) {
            $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'berth_code', 'raw' => $codeOriginal, 'reason' => '超過 32 字截斷'];
        }
        $name = str_contains($codeOriginal, '碼頭') ? $codeOriginal : ($codeOriginal . '碼頭');
        $nameOriginal = $name;
        $name = mb_substr($nameOriginal, 0, 64, 'UTF-8');
        if ($name !== $nameOriginal) {
            $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'berth_name', 'raw' => $nameOriginal, 'reason' => '超過 64 字截斷'];
        }
        $categoryRaw = trim((string) $row['碼頭類別']);
        if (!array_key_exists($categoryRaw, STAGE4B2_CATEGORY_MAP)) {
            throw new RuntimeException('100783 出現未定義碼頭類別（第 ' . $row['_line'] . ' 列）：' . $categoryRaw . '，拒絕靜默對應。');
        }
        $category = STAGE4B2_CATEGORY_MAP[$categoryRaw];
        $categoryCounts[$categoryRaw] = ($categoryCounts[$categoryRaw] ?? 0) + 1;

        $operator = trim((string) $row['使用單位/財產單位']);
        if ($operator === '') {
            $operator = null;
        } elseif (mb_strlen($operator, 'UTF-8') > 128) {
            $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'operator_unit', 'raw' => $operator, 'reason' => '超過 128 字截斷'];
            $operator = mb_substr($operator, 0, 128, 'UTF-8');
        }

        [$lengthM, $reason] = stage4b2_clean_measure((string) $row['長度公尺'], 99999.99);
        if ($reason !== null) {
            $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'length_m', 'raw' => (string) $row['長度公尺'], 'reason' => $reason];
        }
        [$widthM, $reason] = stage4b2_clean_measure((string) $row['寬度公尺'], 99999.99);
        if ($reason !== null) {
            $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'width_m', 'raw' => (string) $row['寬度公尺'], 'reason' => $reason];
        }
        [$depthM, $reason] = stage4b2_clean_measure((string) $row['使用水深公尺'], 999.99);
        if ($reason !== null) {
            $cleanedMeasurements[] = ['line' => $row['_line'], 'berth_code' => $codeOriginal, 'field' => 'depth_m', 'raw' => (string) $row['使用水深公尺'], 'reason' => $reason];
        }

        $note = trim((string) $row['備註']);
        [$status, $statusReason] = stage4b2_berth_status($note);
        $statusCounts[$status]++;
        if ($statusReason !== '') {
            $statusExceptions[] = [
                'line' => $row['_line'],
                'berth_code' => $codeOriginal,
                'note' => $note,
                'status' => $status,
                'reason' => $statusReason,
            ];
        }

        $berthRows[] = [
            'port_id' => $khhPortId,
            'berth_code' => $code,
            'berth_name' => $name,
            'category' => $category,
            'category_raw' => $categoryRaw,
            'length_m' => $lengthM,
            'width_m' => $widthM,
            'depth_m' => $depthM,
            'operator_unit' => $operator,
            'status' => $status,
            'note' => $note,
            'line' => $row['_line'],
        ];
    }
    if (count($berthRows) !== 139) {
        throw new RuntimeException('100783 資料列數應為 139，實際 ' . count($berthRows) . '。');
    }

    // 建立鍵集合
    $keys8365 = [];
    foreach ($rows8365 as $r) {
        $keys8365[stage4b2_key($r['port_id'], $r['stat_year'], $r['stat_month'])] = true;
    }
    $keys8368 = [];
    foreach ($rows8368 as $r) {
        $keys8368[stage4b2_key($r['port_id'], $r['stat_year'], $r['stat_month'])] = true;
    }
    $keys8369 = [];
    foreach ($rows8369 as $r) {
        $keys8369[stage4b2_key($r['port_id'], $r['stat_year'], $r['stat_month'])] = true;
    }
    $keys43488 = [];
    foreach ($rows43488 as $r) {
        $keys43488[stage4b2_key($r['port_id'], $r['stat_year'], $r['stat_month'])] = true;
    }
    if ($keys8365 !== $keys8368) {
        throw new RuntimeException('8365 與 8368 的目標港口年月集合不一致，請人工確認。');
    }
    foreach ($keys43488 as $key => $unused) {
        if (!isset($keys8365[$key])) {
            throw new RuntimeException('43488 的 TWKEL 2025 年月在 8365/8368 中不存在：' . $key);
        }
    }

    // ------------------------------------------------------------------
    // 讀取目前 DB 狀態（用於 dry-run 預計筆數與正式匯入前快照）
    // ------------------------------------------------------------------
    $existingStats = [];
    $stmt = $pdo->query('SELECT port_id, stat_year, stat_month, data_source FROM port_monthly_stats');
    foreach ($stmt->fetchAll() as $row) {
        $key = stage4b2_key((int) $row['port_id'], (int) $row['stat_year'], (int) $row['stat_month']);
        $existingStats[$key] = (string) $row['data_source'];
    }
    $existingBerths = [];
    $stmt = $pdo->prepare('SELECT berth_code FROM berths WHERE port_id = :port_id');
    $stmt->execute([':port_id' => $khhPortId]);
    foreach ($stmt->fetchAll() as $row) {
        $existingBerths[(string) $row['berth_code']] = true;
    }
    $totalExistingBerths = (int) $pdo->query('SELECT COUNT(*) FROM berths')->fetchColumn();

    $demoKeysOriginal = [];
    foreach ($existingStats as $key => $dataSource) {
        if ($dataSource === 'DEMO_SEED') {
            $demoKeysOriginal[$key] = true;
        }
    }

    // ------------------------------------------------------------------
    // 列印解析與清洗摘要（dry-run 與正式匯入皆印出）
    // ------------------------------------------------------------------
    stage4b2_out('');
    stage4b2_out('--- 檔案解析摘要 ---');
    stage4b2_out('8365_vessel_calls.csv：編碼=' . $p8365['encoding'] . ($p8365['bom'] ? '（BOM）' : '') . '，資料列=' . $p8365['total_rows'] . '，目標=' . count($rows8365) . '，略過=' . $p8365['skipped_total']);
    stage4b2_out('  略過港口：' . stage4b2_format_skipped($p8365['skipped_by_port']));
    stage4b2_out('  欄位對應：進港艘次-總計→vessel_calls、進港總噸位-總計→gross_tonnage_total（採進港總計，避免進出重複計算）');
    stage4b2_out('8368_container_teu.csv：編碼=' . $p8368['encoding'] . ($p8368['bom'] ? '（BOM）' : '') . '，資料列=' . $p8368['total_rows'] . '，目標=' . count($rows8368) . '，略過=' . $p8368['skipped_total']);
    stage4b2_out('  略過港口：' . stage4b2_format_skipped($p8368['skipped_by_port']));
    stage4b2_out('  欄位對應：總計→container_teu（decimal(12,2)）');
    stage4b2_out('8369_cargo_throughput.csv：編碼=' . $p8369['encoding'] . ($p8369['bom'] ? '（BOM）' : '') . '，資料列=' . $p8369['total_rows'] . '，目標=' . count($rows8369) . '，略過=' . $p8369['skipped_total']);
    stage4b2_out('  略過港口：' . stage4b2_format_skipped($p8369['skipped_by_port']));
    stage4b2_out('  欄位對應：總計→cargo_throughput_mt（decimal(14,2)）');
    stage4b2_out('43488_kel_gate_vehicles_114.csv：編碼=' . $csv43488['encoding'] . ($csv43488['bom'] ? '（BOM）' : '') . '，月份明細列=24（12 月×In/Out），略過 Total 彙總列=' . $totalRowsSkipped);
    stage4b2_out('  民國 114 年 → stat_year=2025；In+Out 寫入 TWKEL gate_vehicles；略過 Total 列（含千分位逗號，不匯入）。');
    stage4b2_out('  逐月 In+Out 合計：' . implode('、', array_map(static fn (array $r): string => $r['stat_month'] . '月=' . $r['gate_vehicles'], $rows43488)));
    $overlapWithExisting = array_values(array_intersect(array_column($berthRows, 'berth_code'), array_keys($existingBerths)));
    stage4b2_out('100783_khh_berth_facilities.csv：編碼=' . $csv100783['encoding'] . ($csv100783['bom'] ? '（BOM）' : '') . '，資料列=' . count($berthRows) . '，與既有 KHH 碼頭代碼重疊=' . count($overlapWithExisting) . ($overlapWithExisting !== [] ? '（' . implode('、', $overlapWithExisting) . '）' : '（既有 KHH-01～KHH-10）'));
    stage4b2_print_category_mapping($categoryCounts);
    stage4b2_out('  狀態統計：ACTIVE=' . $statusCounts['ACTIVE'] . '、MAINTENANCE=' . $statusCounts['MAINTENANCE'] . '、CLOSED=' . $statusCounts['CLOSED']);
    if ($statusExceptions !== []) {
        stage4b2_out('  非 ACTIVE 狀態明細（依備註判定）：');
        foreach ($statusExceptions as $ex) {
            stage4b2_out('    第 ' . $ex['line'] . ' 列 ' . $ex['berth_code'] . ' → ' . $ex['status'] . '（' . $ex['reason'] . '；備註：' . $ex['note'] . '）');
        }
    }
    stage4b2_out('  尺寸清洗列數：' . count($cleanedMeasurements));
    foreach ($cleanedMeasurements as $clean) {
        stage4b2_out('    第 ' . $clean['line'] . ' 列 ' . $clean['berth_code'] . ' 的 ' . $clean['field'] . ' 原值「' . $clean['raw'] . '」→ NULL（' . $clean['reason'] . '）');
    }

    // 類別統計核對：所有 20 類皆出現在對照表且無未預期類別（解析時已拋錯）
    foreach (array_keys($categoryCounts) as $cat) {
        if (!array_key_exists($cat, STAGE4B2_CATEGORY_MAP)) {
            throw new RuntimeException('未定義碼頭類別：' . $cat);
        }
    }

    // ------------------------------------------------------------------
    // 預計筆數模擬（dry-run 與正式匯入共用）
    // ------------------------------------------------------------------
    $simExisting = $existingStats;
    $plan = [];
    $simulateStats = static function (string $label, array $rows, array $keys) use (&$simExisting): array {
        $insert = 0;
        $update = 0;
        foreach ($keys as $key => $unused) {
            if (isset($simExisting[$key])) {
                $update++;
            } else {
                $insert++;
                $simExisting[$key] = 'PLANNED';
            }
        }
        return ['label' => $label, 'insert' => $insert, 'update' => $update, 'skip' => 0];
    };

    $plan['8365'] = $simulateStats('8365', $rows8365, $keys8365);
    $plan['8365']['skip'] = $p8365['skipped_total'];
    $plan['8368'] = $simulateStats('8368', $rows8368, $keys8368);
    $plan['8368']['skip'] = $p8368['skipped_total'];
    $plan['8369'] = $simulateStats('8369', $rows8369, $keys8369);
    $plan['8369']['skip'] = $p8369['skipped_total'];
    $plan['43488'] = $simulateStats('43488', $rows43488, $keys43488);
    $plan['43488']['skip'] = $totalRowsSkipped;

    $berthInsert = 0;
    $berthUpdate = 0;
    foreach ($berthRows as $b) {
        if (isset($existingBerths[$b['berth_code']])) {
            $berthUpdate++;
        } else {
            $berthInsert++;
        }
    }
    $plan['100783'] = ['label' => '100783', 'insert' => $berthInsert, 'update' => $berthUpdate, 'skip' => 0];

    $demoOverwritten = 0;
    foreach ($demoKeysOriginal as $key => $unused) {
        if (isset($keys8365[$key])) {
            $demoOverwritten++;
        }
    }
    $demoDelete = count($demoKeysOriginal) - $demoOverwritten;
    $demoGateClears = 0;
    $demoCargoClears = 0;
    foreach ($demoKeysOriginal as $key => $unused) {
        if (!isset($keys8365[$key])) {
            continue;
        }
        if (!isset($keys43488[$key])) {
            $demoGateClears++;
        }
        if (!isset($keys8369[$key])) {
            $demoCargoClears++;
        }
    }

    // 資料來源分布試算
    $plannedSourceCounts = [];
    foreach ($keys8365 as $key => $unused) {
        if (isset($keys43488[$key])) {
            $ds = 'TWPORT_8365_8368_8369_43488';
        } elseif (isset($keys8369[$key])) {
            $ds = 'TWPORT_8365_8368_8369';
        } else {
            $ds = 'TWPORT_8365_8368';
        }
        $plannedSourceCounts[$ds] = ($plannedSourceCounts[$ds] ?? 0) + 1;
    }

    stage4b2_out('');
    stage4b2_out('--- 預計匯入／更新／清洗／略過筆數 ---');
    foreach (['8365', '8368', '8369', '43488', '100783'] as $label) {
        $p = $plan[$label];
        stage4b2_out(sprintf(
            '  %-7s 新增=%d、更新=%d、略過=%d',
            $label,
            $p['insert'],
            $p['update'],
            $p['skip']
        ));
    }
    stage4b2_out('  port_monthly_stats 最終預計列數=' . count($keys8365));
    stage4b2_out('  berths 最終預計列數=' . ($totalExistingBerths + count($berthRows) - $berthUpdate) . '（全港既有 ' . $totalExistingBerths . ' + 真實 KHH ' . count($berthRows) . ' - 重疊更新 ' . $berthUpdate . '；其中 KHH 既有 ' . count($existingBerths) . '）');
    stage4b2_out('  資料來源分布試算：');
    foreach ($plannedSourceCounts as $ds => $cnt) {
        stage4b2_out('    ' . $ds . ' = ' . $cnt . ' 列');
    }
    stage4b2_out('  原 DEMO_SEED 列處置：被真實資料覆蓋=' . $demoOverwritten . ' 列（gate_vehicles 無真實來源者設 NULL=' . $demoGateClears . ' 列、cruise_passengers 全設 NULL=' . $demoOverwritten . ' 列、cargo_throughput_mt 無 8369 來源者歸零=' . $demoCargoClears . ' 列）；殘留 DEMO_SEED 刪除=' . $demoDelete . ' 列');

    stage4b2_out('');
    stage4b2_out('--- 前幾筆映射結果 ---');
    stage4b2_out('8365 前 3 筆：');
    foreach (array_slice($rows8365, 0, 3) as $r) {
        stage4b2_out('  ' . $r['port_code'] . ' ' . $r['stat_year'] . '-' . sprintf('%02d', $r['stat_month']) . ' vessel_calls=' . $r['vessel_calls'] . ' gross_tonnage_total=' . $r['gross_tonnage_total']);
    }
    stage4b2_out('8368 前 3 筆：');
    foreach (array_slice($rows8368, 0, 3) as $r) {
        stage4b2_out('  ' . $r['port_code'] . ' ' . $r['stat_year'] . '-' . sprintf('%02d', $r['stat_month']) . ' container_teu=' . $r['container_teu']);
    }
    stage4b2_out('8369 前 3 筆：');
    foreach (array_slice($rows8369, 0, 3) as $r) {
        stage4b2_out('  ' . $r['port_code'] . ' ' . $r['stat_year'] . '-' . sprintf('%02d', $r['stat_month']) . ' cargo_throughput_mt=' . $r['cargo_throughput_mt']);
    }
    stage4b2_out('43488 前 3 筆：');
    foreach (array_slice($rows43488, 0, 3) as $r) {
        stage4b2_out('  ' . $r['port_code'] . ' ' . $r['stat_year'] . '-' . sprintf('%02d', $r['stat_month']) . ' gate_vehicles=' . $r['gate_vehicles']);
    }
    stage4b2_out('100783 前 3 筆：');
    foreach (array_slice($berthRows, 0, 3) as $b) {
        stage4b2_out('  ' . $b['berth_code'] . ' → name=' . $b['berth_name'] . '、category=' . $b['category'] . '（' . $b['category_raw'] . '）、length=' . ($b['length_m'] ?? 'NULL') . '、width=' . ($b['width_m'] ?? 'NULL') . '、depth=' . ($b['depth_m'] ?? 'NULL') . '、operator=' . ($b['operator_unit'] ?? 'NULL') . '、status=' . $b['status']);
    }
    stage4b2_out('  註：42759（schema 無國輪/外輪細分欄位）與 43490（TWTPE 尚未建入 ports）本階段暫緩匯入。');

    if ($dryRun) {
        stage4b2_out('');
        stage4b2_out('=== --dry-run 完成：以上皆為預計結果，未寫入資料庫與 sync_logs ===');
        return 0;
    }

    // ------------------------------------------------------------------
    // 正式匯入（交易）
    // ------------------------------------------------------------------
    $pdo->beginTransaction();
    try {
        // 鎖定既有 DEMO_SEED 列並記錄原始 key
        $stmt = $pdo->query("SELECT port_id, stat_year, stat_month FROM port_monthly_stats WHERE data_source = 'DEMO_SEED' FOR UPDATE");
        $demoKeysInTx = [];
        foreach ($stmt->fetchAll() as $row) {
            $demoKeysInTx[stage4b2_key((int) $row['port_id'], (int) $row['stat_year'], (int) $row['stat_month'])] = true;
        }

        // 8365 upsert：只更新 vessel_calls、gross_tonnage_total
        $sql8365 = 'INSERT INTO port_monthly_stats
                (port_id, stat_year, stat_month, vessel_calls, gross_tonnage_total, data_source)
             VALUES
                (:port_id, :stat_year, :stat_month, :vessel_calls, :gross_tonnage_total, :data_source)
             ON DUPLICATE KEY UPDATE
                vessel_calls = VALUES(vessel_calls),
                gross_tonnage_total = VALUES(gross_tonnage_total)';
        $stmt8365 = $pdo->prepare($sql8365);
        $processed8365 = 0;
        foreach ($rows8365 as $r) {
            $stmt8365->execute([
                ':port_id' => $r['port_id'],
                ':stat_year' => $r['stat_year'],
                ':stat_month' => $r['stat_month'],
                ':vessel_calls' => $r['vessel_calls'],
                ':gross_tonnage_total' => $r['gross_tonnage_total'],
                ':data_source' => 'TWPORT_8365_8368',
            ]);
            $processed8365++;
        }
        $note8365 = '採進港總計（進港艘次-總計→vessel_calls、進港總噸位-總計→gross_tonnage_total，避免進出重複計算）；略過非目標港口 ' . $p8365['skipped_total'] . ' 列：' . stage4b2_format_skipped($p8365['skipped_by_port']);
        $fileLogs[] = ['REAL_IMPORT:8365', $processed8365, $p8365['encoding'] . ($p8365['bom'] ? ' BOM' : ''), $note8365];

        // 8368 upsert：只更新 container_teu
        $sql8368 = 'INSERT INTO port_monthly_stats
                (port_id, stat_year, stat_month, container_teu, data_source)
             VALUES
                (:port_id, :stat_year, :stat_month, :container_teu, :data_source)
             ON DUPLICATE KEY UPDATE
                container_teu = VALUES(container_teu)';
        $stmt8368 = $pdo->prepare($sql8368);
        $processed8368 = 0;
        foreach ($rows8368 as $r) {
            $stmt8368->execute([
                ':port_id' => $r['port_id'],
                ':stat_year' => $r['stat_year'],
                ':stat_month' => $r['stat_month'],
                ':container_teu' => $r['container_teu'],
                ':data_source' => 'TWPORT_8365_8368',
            ]);
            $processed8368++;
        }
        $note8368 = '總計→container_teu（保留 2 位小數）；略過非目標港口 ' . $p8368['skipped_total'] . ' 列：' . stage4b2_format_skipped($p8368['skipped_by_port']);
        $fileLogs[] = ['REAL_IMPORT:8368', $processed8368, $p8368['encoding'] . ($p8368['bom'] ? ' BOM' : ''), $note8368];

        // 8369 upsert：只更新 cargo_throughput_mt
        $sql8369 = 'INSERT INTO port_monthly_stats
                (port_id, stat_year, stat_month, cargo_throughput_mt, data_source)
             VALUES
                (:port_id, :stat_year, :stat_month, :cargo_throughput_mt, :data_source)
             ON DUPLICATE KEY UPDATE
                cargo_throughput_mt = VALUES(cargo_throughput_mt)';
        $stmt8369 = $pdo->prepare($sql8369);
        $processed8369 = 0;
        foreach ($rows8369 as $r) {
            $stmt8369->execute([
                ':port_id' => $r['port_id'],
                ':stat_year' => $r['stat_year'],
                ':stat_month' => $r['stat_month'],
                ':cargo_throughput_mt' => $r['cargo_throughput_mt'],
                ':data_source' => 'TWPORT_8365_8368_8369',
            ]);
            $processed8369++;
        }
        $note8369 = '總計→cargo_throughput_mt（保留 2 位小數）；資料涵蓋 2001-01～2026-08（2026-09、2026-10 尚未發布，保留 0.00）；略過非目標港口 ' . $p8369['skipped_total'] . ' 列：' . stage4b2_format_skipped($p8369['skipped_by_port']);
        $fileLogs[] = ['REAL_IMPORT:8369', $processed8369, $p8369['encoding'] . ($p8369['bom'] ? ' BOM' : ''), $note8369];

        // 43488 upsert：只更新 gate_vehicles
        $sql43488 = 'INSERT INTO port_monthly_stats
                (port_id, stat_year, stat_month, gate_vehicles, data_source)
             VALUES
                (:port_id, :stat_year, :stat_month, :gate_vehicles, :data_source)
             ON DUPLICATE KEY UPDATE
                gate_vehicles = VALUES(gate_vehicles)';
        $stmt43488 = $pdo->prepare($sql43488);
        $processed43488 = 0;
        foreach ($rows43488 as $r) {
            $stmt43488->execute([
                ':port_id' => $r['port_id'],
                ':stat_year' => $r['stat_year'],
                ':stat_month' => $r['stat_month'],
                ':gate_vehicles' => $r['gate_vehicles'],
                ':data_source' => 'TWPORT_8365_8368_8369_43488',
            ]);
            $processed43488++;
        }
        $note43488 = 'BIG5→UTF-8；民國 114 年→stat_year=2025；僅 TWKEL；In+Out 併入 gate_vehicles；略過 Total 彙總列 1 列（含千分位逗號）；月份明細 24 列';
        $fileLogs[] = ['REAL_IMPORT:43488', $processed43488, $csv43488['encoding'] . ($csv43488['bom'] ? ' BOM' : ''), $note43488];

        // data_source 最終校正（依實際覆蓋檔案）
        $stmtDs = $pdo->prepare(
            'UPDATE port_monthly_stats
                SET data_source = :data_source
              WHERE port_id = :port_id AND stat_year = :stat_year AND stat_month = :stat_month'
        );
        foreach ($keys8365 as $key => $unused) {
            if (isset($keys43488[$key])) {
                $ds = 'TWPORT_8365_8368_8369_43488';
            } elseif (isset($keys8369[$key])) {
                $ds = 'TWPORT_8365_8368_8369';
            } else {
                $ds = 'TWPORT_8365_8368';
            }
            [$portId, $year, $month] = array_map('intval', explode(':', $key));
            $stmtDs->execute([
                ':data_source' => $ds,
                ':port_id' => $portId,
                ':stat_year' => $year,
                ':stat_month' => $month,
            ]);
        }

        // 清除被真實資料覆蓋之原 DEMO_SEED 列殘留的示範欄位：
        // - gate_vehicles：43488 已提供者保留，其餘設 NULL
        // - cruise_passengers：本階段無真實來源，全部設 NULL
        // - cargo_throughput_mt：8369 未涵蓋之月份（如 2026-09、2026-10）歸零，避免示範數值殘留
        $stmtClearGate = $pdo->prepare(
            'UPDATE port_monthly_stats SET gate_vehicles = NULL
              WHERE port_id = :port_id AND stat_year = :stat_year AND stat_month = :stat_month'
        );
        $stmtClearCruise = $pdo->prepare(
            'UPDATE port_monthly_stats SET cruise_passengers = NULL
              WHERE port_id = :port_id AND stat_year = :stat_year AND stat_month = :stat_month'
        );
        $stmtClearCargo = $pdo->prepare(
            'UPDATE port_monthly_stats SET cargo_throughput_mt = 0.00
              WHERE port_id = :port_id AND stat_year = :stat_year AND stat_month = :stat_month'
        );
        $clearedDemoFieldRows = 0;
        $clearedDemoGateRows = 0;
        $clearedDemoCargoRows = 0;
        foreach ($demoKeysInTx as $key => $unused) {
            if (!isset($keys8365[$key])) {
                continue;
            }
            [$portId, $year, $month] = array_map('intval', explode(':', $key));
            if (!isset($keys43488[$key])) {
                $stmtClearGate->execute([':port_id' => $portId, ':stat_year' => $year, ':stat_month' => $month]);
                $clearedDemoGateRows++;
            }
            $stmtClearCruise->execute([':port_id' => $portId, ':stat_year' => $year, ':stat_month' => $month]);
            if (!isset($keys8369[$key])) {
                $stmtClearCargo->execute([':port_id' => $portId, ':stat_year' => $year, ':stat_month' => $month]);
                $clearedDemoCargoRows++;
            }
            $clearedDemoFieldRows++;
        }

        // 清除殘留 DEMO_SEED 列（例如 2026-11、2026-12）
        $deletedDemo = $pdo->exec("DELETE FROM port_monthly_stats WHERE data_source = 'DEMO_SEED'");

        // 100783 berths upsert（保留既有 DEMO_SEED 碼頭列，不 DELETE）
        $sqlBerth = 'INSERT INTO berths
                (port_id, berth_code, berth_name, category, length_m, width_m, depth_m, operator_unit, status)
             VALUES
                (:port_id, :berth_code, :berth_name, :category, :length_m, :width_m, :depth_m, :operator_unit, :status)
             ON DUPLICATE KEY UPDATE
                berth_name = VALUES(berth_name),
                category = VALUES(category),
                length_m = VALUES(length_m),
                width_m = VALUES(width_m),
                depth_m = VALUES(depth_m),
                operator_unit = VALUES(operator_unit),
                status = VALUES(status)';
        $stmtBerth = $pdo->prepare($sqlBerth);
        $processedBerths = 0;
        foreach ($berthRows as $b) {
            $stmtBerth->execute([
                ':port_id' => $b['port_id'],
                ':berth_code' => $b['berth_code'],
                ':berth_name' => $b['berth_name'],
                ':category' => $b['category'],
                ':length_m' => $b['length_m'],
                ':width_m' => $b['width_m'],
                ':depth_m' => $b['depth_m'],
                ':operator_unit' => $b['operator_unit'],
                ':status' => $b['status'],
            ]);
            $processedBerths++;
        }
        $note100783 = 'port_id=TWKHH；保留既有示範碼頭列不 DELETE；真實 139 列 upsert；尺寸清洗 ' . count($cleanedMeasurements) . ' 個儲存格→NULL；狀態 ACTIVE=' . $statusCounts['ACTIVE'] . '、MAINTENANCE=' . $statusCounts['MAINTENANCE'] . '、CLOSED=' . $statusCounts['CLOSED'];
        $fileLogs[] = ['REAL_IMPORT:100783', $processedBerths, $csv100783['encoding'] . ($csv100783['bom'] ? ' BOM' : ''), $note100783];

        $pdo->commit();

        stage4b2_out('');
        stage4b2_out('--- 正式匯入結果 ---');
        stage4b2_out('交易已提交。');
        stage4b2_out('8365 已處理 ' . $processed8365 . ' 列');
        stage4b2_out('8368 已處理 ' . $processed8368 . ' 列');
        stage4b2_out('8369 已處理 ' . $processed8369 . ' 列');
        stage4b2_out('43488 已處理 ' . $processed43488 . ' 列（略過 Total 列 1 列）');
        stage4b2_out('100783 已處理 ' . $processedBerths . ' 列');
        stage4b2_out('data_source 校正 ' . count($keys8365) . ' 列；原 DEMO_SEED 被覆蓋 ' . $clearedDemoFieldRows . ' 列（gate_vehicles 設 NULL ' . $clearedDemoGateRows . ' 列、cruise_passengers 設 NULL ' . $clearedDemoFieldRows . ' 列、cargo_throughput_mt 歸零 ' . $clearedDemoCargoRows . ' 列）；刪除殘留 DEMO_SEED 列 ' . $deletedDemo . ' 列');

        // 交易提交後寫入各檔案 sync_logs
        foreach ($fileLogs as [$sourceName, $processed, $encoding, $note]) {
            stage4b2_log($pdo, $sourceName, 'SUCCESS', $processed, $encoding, $note, $runStartedAt);
        }
        stage4b2_out('sync_logs 已寫入 ' . count($fileLogs) . ' 筆（' . implode('、', array_map(static fn (array $l): string => $l[0], $fileLogs)) . '）');
        stage4b2_out('');
        stage4b2_out('=== 匯入完成 ===');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
} catch (Throwable $e) {
    $failureMessage = $e->getMessage();
    fwrite(STDERR, '[import_real_stage4b] 匯入失敗，已中止：' . $failureMessage . PHP_EOL);
    if (!$dryRun) {
        $failedSource = 'REAL_IMPORT:STAGE4B2';
        stage4b2_log($pdo, $failedSource, 'FAILED', 0, null, $failureMessage, $runStartedAt);
    }
    return 1;
}

return 0;
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    exit(stage4b2_run_cli($_SERVER['argv'] ?? []));
}
