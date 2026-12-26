<?php
declare(strict_types=1);

/**
 * 原始資料檔檢查工具（階段 4A）。
 * - 僅限命令列（CLI）執行；直接由 HTTP 存取一律回傳 HTTP 403。
 * - 唯讀掃描 database/raw/（略過 .gitkeep 與隱藏檔），不會覆寫、移動或刪除原始檔。
 * - 可選擇以命令列第一個參數指定其他唯讀掃描目錄，供離線驗證解析路徑使用。
 */

date_default_timezone_set('Asia/Taipei');

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo '<!doctype html><html lang="zh-Hant-TW"><head><meta charset="utf-8"><title>403 存取被拒</title></head>'
        . '<body style="font-family:sans-serif;background:#0b2545;color:#e8eef7;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0">'
        . '<div style="background:#13315c;padding:32px;border-radius:14px;text-align:center;max-width:540px">'
        . '<h1 style="margin:0 0 12px">403 存取被拒</h1>'
        . '<p style="margin:0;color:#c7d5e8">原始資料檔檢查工具僅供命令列（CLI）使用，禁止由網址直接存取。</p>'
        . '</div></body></html>';
    exit;
}

function inspect_out(string $line = ''): void
{
    echo $line . PHP_EOL;
}

function inspect_pretty_json(mixed $value): string
{
    $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $encoded === false ? var_export($value, true) : $encoded;
}

function inspect_indent_block(string $text, string $prefix): string
{
    $lines = explode("\n", $text);
    $out = [];
    foreach ($lines as $line) {
        $out[] = $prefix . $line;
    }
    return implode(PHP_EOL, $out);
}

function inspect_is_blank_row(array $row): bool
{
    foreach ($row as $cell) {
        if ($cell !== null && trim((string) $cell) !== '') {
            return false;
        }
    }
    return true;
}

/**
 * 判斷單一儲存格是否為民國年格式（例如 113/01、11401、115-01、113年1月、民國113年）。
 */
function inspect_is_roc_format(string $value, string $columnName): bool
{
    $v = trim($value);
    if ($v === '') {
        return false;
    }

    // 113年、113年01月、民國113年1月2日
    if (preg_match('/^(?:民國\s*)?(?:8\d|9\d|1[0-4]\d)\s*年(?:\s*(?:0?[1-9]|1[0-2])\s*月)?(?:\s*\d{1,2}\s*日)?$/u', $v) === 1) {
        return true;
    }
    // 113/01、115-01、113.1、113/01/05
    if (preg_match('/^(?:民國\s*)?(?:8\d|9\d|1[0-4]\d)\s*[\/\-\.]\s*(?:0?[1-9]|1[0-2])(?:\s*[\/\-\.]\s*\d{1,2})?$/u', $v) === 1) {
        return true;
    }
    // 11401、11312、1140105：僅在欄位標題具日期／年份含意時偵測，避免將一般數量誤判為民國年
    if (
        preg_match('/(?:year|年|民國|日期|date|期間|月份|month)/iu', $columnName) === 1
        && preg_match('/^(?:民國\s*)?(?:8\d|9\d|1[0-4]\d)(?:0[1-9]|1[0-2])(?:\d{2})?$/u', $v) === 1
    ) {
        return true;
    }
    // 單獨 3 碼年份：僅在欄位標題具日期／年份含意時偵測，避免誤判一般數量
    if (
        preg_match('/(?:year|年|民國|日期|date|期間|月份|month)/iu', $columnName) === 1
        && preg_match('/^(?:8\d|9\d|1[0-4]\d)$/u', $v) === 1
    ) {
        return true;
    }
    return false;
}

function inspect_has_thousand_separator(string $value): bool
{
    return preg_match('/[+-]?\d{1,3}(?:,\d{3})+(?:\.\d+)?/', $value) === 1;
}

function inspect_add_sample(array &$samples, string $sample, int $limit = 5): void
{
    if ($sample === '' || in_array($sample, $samples, true)) {
        return;
    }
    if (count($samples) < $limit) {
        $samples[] = $sample;
    }
}

function inspect_map_csv_row(array $headers, array $row): array
{
    $mapped = [];
    foreach ($row as $idx => $cell) {
        $key = isset($headers[$idx]) && $headers[$idx] !== '' ? $headers[$idx] : '欄位' . ($idx + 1);
        if (array_key_exists($key, $mapped)) {
            $key .= '#' . ($idx + 1);
        }
        $mapped[$key] = $cell;
    }
    if (count($row) < count($headers)) {
        for ($i = count($row); $i < count($headers); $i++) {
            $key = $headers[$i] !== '' ? $headers[$i] : '欄位' . ($i + 1);
            if (!array_key_exists($key, $mapped)) {
                $mapped[$key] = '';
            }
        }
    }
    return $mapped;
}

/**
 * @return array{
 *   headers:array<int,string>, total:int, samples:array<int,array<string,mixed>>,
 *   roc_samples:array<int,string>, thousand_samples:array<int,string>
 * }
 */
function inspect_analyze_csv(string $content): array
{
    $fp = fopen('php://temp', 'r+');
    if ($fp === false) {
        throw new RuntimeException('無法建立暫存解析串流。');
    }

    try {
        fwrite($fp, $content);
        rewind($fp);

        $headerRow = fgetcsv($fp, null, ',', '"', '');
        if ($headerRow === false) {
            throw new RuntimeException('CSV 檔案為空或無法解析標題列。');
        }
        $headers = [];
        foreach ($headerRow as $idx => $cell) {
            $value = trim((string) $cell);
            if ($idx === 0) {
                $value = preg_replace('/^\xEF\xBB\xBF/', '', $value) ?? $value;
            }
            $headers[] = $value;
        }
        if (inspect_is_blank_row($headers)) {
            throw new RuntimeException('CSV 標題列為空白。');
        }

        $total = 0;
        $samples = [];
        $rocSamples = [];
        $thousandSamples = [];

        while (($row = fgetcsv($fp, null, ',', '"', '')) !== false) {
            if ($row === [null] || inspect_is_blank_row($row)) {
                continue;
            }
            $total++;

            if (count($samples) < 3) {
                $samples[] = inspect_map_csv_row($headers, $row);
            }

            foreach ($row as $idx => $cell) {
                $value = trim((string) $cell);
                if ($value === '') {
                    continue;
                }
                $columnName = $headers[$idx] ?? ('欄位' . ($idx + 1));
                if (inspect_is_roc_format($value, $columnName)) {
                    inspect_add_sample($rocSamples, $value);
                }
                if (inspect_has_thousand_separator($value)) {
                    inspect_add_sample($thousandSamples, $value);
                }
            }
        }

        return [
            'headers' => $headers,
            'total' => $total,
            'samples' => $samples,
            'roc_samples' => $rocSamples,
            'thousand_samples' => $thousandSamples,
        ];
    } finally {
        fclose($fp);
    }
}

function inspect_json_to_plain(mixed $value): mixed
{
    if (is_object($value)) {
        $result = [];
        foreach (get_object_vars($value) as $key => $item) {
            $result[(string) $key] = inspect_json_to_plain($item);
        }
        return $result;
    }
    if (is_array($value)) {
        $result = [];
        foreach ($value as $item) {
            $result[] = inspect_json_to_plain($item);
        }
        return $result;
    }
    return $value;
}

/**
 * @return array{
 *   top_type:string, container_key:?string, total:int,
 *   keys:array<int,string>, samples:array<int,mixed>
 * }
 */
function inspect_analyze_json(string $content): array
{
    $decoded = json_decode($content, false, 512, JSON_THROW_ON_ERROR);

    if (is_array($decoded)) {
        $topType = '陣列 (array)';
    } elseif (is_object($decoded)) {
        $topType = '物件 (object)';
    } else {
        $topType = '純量 (' . gettype($decoded) . ')';
    }

    $records = [];
    $containerKey = null;

    if (is_array($decoded)) {
        $records = $decoded;
    } elseif (is_object($decoded)) {
        $vars = get_object_vars($decoded);
        foreach ($vars as $key => $value) {
            if (
                is_array($value)
                && array_is_list($value)
                && ($value === [] || is_object($value[0]) || is_array($value[0]))
            ) {
                $containerKey = (string) $key;
                $records = $value;
                break;
            }
        }
        if ($containerKey === null) {
            $records = [$decoded];
        }
    } else {
        $records = [$decoded];
    }

    $keys = [];
    foreach ($records as $record) {
        $recordKeys = [];
        if (is_object($record)) {
            $recordKeys = array_keys(get_object_vars($record));
        } elseif (is_array($record)) {
            $recordKeys = array_keys($record);
        }
        foreach ($recordKeys as $key) {
            $keyStr = (string) $key;
            if (!in_array($keyStr, $keys, true)) {
                $keys[] = $keyStr;
            }
        }
    }

    $samples = [];
    foreach (array_slice($records, 0, 2) as $record) {
        $samples[] = inspect_json_to_plain($record);
    }

    return [
        'top_type' => $topType,
        'container_key' => $containerKey,
        'total' => count($records),
        'keys' => $keys,
        'samples' => $samples,
    ];
}

function inspect_xml_to_plain(SimpleXMLElement $element): mixed
{
    $attributes = [];
    foreach ($element->attributes() as $name => $value) {
        $attributes[(string) $name] = (string) $value;
    }

    $children = [];
    foreach ($element->children() as $child) {
        $name = $child->getName();
        $childValue = inspect_xml_to_plain($child);
        if (!array_key_exists($name, $children)) {
            $children[$name] = $childValue;
        } else {
            if (!is_array($children[$name]) || !array_is_list($children[$name])) {
                $children[$name] = [$children[$name]];
            }
            $children[$name][] = $childValue;
        }
    }

    $text = trim((string) $element);
    if ($children === []) {
        $result = $text;
    } else {
        $result = $children;
    }

    if ($attributes !== []) {
        if (is_array($result)) {
            $result = ['@attributes' => $attributes] + $result;
        } else {
            $result = ['@attributes' => $attributes, '#text' => $result];
        }
    }

    return $result;
}

function inspect_collect_xml_tags(SimpleXMLElement $element, array &$tags): void
{
    $name = $element->getName();
    if (!in_array($name, $tags, true)) {
        $tags[] = $name;
    }
    foreach ($element->children() as $child) {
        inspect_collect_xml_tags($child, $tags);
    }
}

/**
 * 遞迴尋找同一父節點下重複出現最多次的子標籤（例如 <SHIPS><SHIP>...）。
 */
function inspect_find_xml_record_tag(
    SimpleXMLElement $element,
    int $depth,
    int &$bestCount,
    int &$bestDepth,
    ?string &$bestTag
): void {
    $counts = [];
    foreach ($element->children() as $child) {
        $name = $child->getName();
        $counts[$name] = ($counts[$name] ?? 0) + 1;
    }
    foreach ($counts as $name => $count) {
        if ($count > $bestCount || ($count === $bestCount && $count >= 2 && $depth > $bestDepth)) {
            $bestCount = $count;
            $bestDepth = $depth;
            $bestTag = (string) $name;
        }
    }
    foreach ($element->children() as $child) {
        inspect_find_xml_record_tag($child, $depth + 1, $bestCount, $bestDepth, $bestTag);
    }
}

function inspect_collect_xml_nodes_by_name(SimpleXMLElement $element, string $tag, array &$nodes): void
{
    foreach ($element->children() as $child) {
        if ($child->getName() === $tag) {
            $nodes[] = $child;
        }
        inspect_collect_xml_nodes_by_name($child, $tag, $nodes);
    }
}

/**
 * @return array{
 *   declared_encoding:?string, root_name:string, record_tag:?string,
 *   total:int, tags:array<int,string>, samples:array<int,mixed>
 * }
 */
function inspect_analyze_xml(string $content): array
{
    $declaredEncoding = null;
    if (preg_match('/^\s*<\?xml[^>]*encoding\s*=\s*["\']([^"\']+)["\']/i', $content, $matches) === 1) {
        $declaredEncoding = $matches[1];
    }

    // 內容已統一為 UTF-8；若原宣告為 big5 等編碼，先改為 UTF-8 避免宣告與實際位元組衝突
    $prepared = $content;
    if ($declaredEncoding !== null) {
        $replaced = preg_replace(
            '/(<\?xml[^>]*encoding\s*=\s*["\'])[^"\']+(["\'])/i',
            '$1UTF-8$2',
            $prepared,
            1
        );
        if ($replaced === null) {
            throw new RuntimeException('無法調整 XML 宣告的編碼屬性。');
        }
        $prepared = $replaced;
    }

    // 禁止解析外部實體：遇到 DOCTYPE／ENTITY 宣告直接拒絕解析，不進入實體載入流程
    if (preg_match('/<!DOCTYPE\b/i', $prepared) === 1 || preg_match('/<!ENTITY\b/i', $prepared) === 1) {
        throw new RuntimeException('偵測到 DOCTYPE／ENTITY 宣告，為避免解析外部實體，已基於安全拒絕解析此 XML 檔案。');
    }

    $previousSetting = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $xml = simplexml_load_string($prepared, SimpleXMLElement::class, LIBXML_NONET);
    $libxmlErrors = libxml_get_errors();
    libxml_clear_errors();
    libxml_use_internal_errors($previousSetting);

    if ($xml === false) {
        $messages = [];
        foreach ($libxmlErrors as $error) {
            $messages[] = '第 ' . $error->line . ' 行：' . trim($error->message);
        }
        throw new RuntimeException(
            'XML 解析失敗：' . ($messages !== [] ? implode('；', $messages) : '未知解析錯誤')
        );
    }

    $rootName = $xml->getName();
    $recordTag = null;
    $bestCount = 0;
    $bestDepth = -1;
    inspect_find_xml_record_tag($xml, 0, $bestCount, $bestDepth, $recordTag);
    if ($bestCount < 2) {
        // 若無重複子標籤，沿用根節點第一個子標籤作為單筆範例
        $firstChild = null;
        foreach ($xml->children() as $child) {
            $firstChild = $child;
            break;
        }
        $recordTag = $firstChild !== null ? $firstChild->getName() : null;
    }

    $recordNodes = [];
    if ($recordTag !== null) {
        inspect_collect_xml_nodes_by_name($xml, $recordTag, $recordNodes);
    }

    $tags = [];
    foreach ($xml->children() as $child) {
        inspect_collect_xml_tags($child, $tags);
    }

    $samples = [];
    foreach (array_slice($recordNodes, 0, 2) as $node) {
        $samples[] = inspect_xml_to_plain($node);
    }

    return [
        'declared_encoding' => $declaredEncoding,
        'root_name' => $rootName,
        'record_tag' => $recordTag,
        'total' => count($recordNodes),
        'tags' => $tags,
        'samples' => $samples,
    ];
}

function inspect_print_text_preview(string $content, int $maxLines = 15): void
{
    $normalized = str_replace(["\r\n", "\r"], "\n", $content);
    $lines = explode("\n", $normalized);
    $count = min(count($lines), $maxLines);
    if ($count === 0) {
        inspect_out('  （無文字內容）');
        return;
    }
    for ($i = 0; $i < $count; $i++) {
        $line = rtrim($lines[$i], " \t");
        if (mb_strlen($line, 'UTF-8') > 400) {
            $line = mb_substr($line, 0, 400, 'UTF-8') . '…（已截斷）';
        }
        inspect_out(sprintf('  %2d | %s', $i + 1, $line));
    }
    if (count($lines) > $maxLines) {
        inspect_out('  ...（其餘 ' . (count($lines) - $maxLines) . ' 行未顯示）');
    }
}

$targetDir = $argv[1] ?? (dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'raw');
$realTargetDir = realpath($targetDir);

inspect_out('=== 原始資料檔檢查報告（scripts/inspect_raw.php） ===');
inspect_out('執行時間：' . date('Y-m-d H:i:s') . '（Asia/Taipei）');

if ($realTargetDir === false || !is_dir($realTargetDir)) {
    inspect_out('錯誤：找不到掃描目錄：' . $targetDir);
    exit(1);
}
inspect_out('掃描目錄：' . $realTargetDir);

$entries = @scandir($realTargetDir);
if ($entries === false) {
    inspect_out('錯誤：無法讀取掃描目錄：' . $realTargetDir);
    exit(1);
}

$files = [];
foreach ($entries as $entry) {
    if ($entry === '.' || $entry === '..') {
        continue;
    }
    if ($entry === '.gitkeep' || str_starts_with($entry, '.')) {
        continue;
    }
    $fullPath = $realTargetDir . DIRECTORY_SEPARATOR . $entry;
    if (!is_file($fullPath)) {
        continue;
    }
    $files[] = $entry;
}
sort($files, SORT_NATURAL | SORT_FLAG_CASE);

if ($files === []) {
    inspect_out('掃描結果：目前 database/raw/ 尚未放入任何原始資料檔案（已忽略 .gitkeep 與隱藏檔）。');
    inspect_out('提醒：請將待檢驗的 CSV／JSON／XML／TXT／HTML 原始檔放入 database/raw/ 後重新執行。');
    exit(0);
}

inspect_out('發現檔案數：' . count($files));

foreach ($files as $index => $fileName) {
    $fullPath = $realTargetDir . DIRECTORY_SEPARATOR . $fileName;
    inspect_out('');
    inspect_out('--------------------------------------------------------------------------------');
    inspect_out('[' . ($index + 1) . '/' . count($files) . '] 檔名：' . $fileName);

    try {
        $raw = @file_get_contents($fullPath);
        if ($raw === false) {
            throw new RuntimeException('無法讀取檔案內容（請確認讀取權限）。');
        }

        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $hasBom = str_starts_with($raw, "\xEF\xBB\xBF");
        $rawWithoutBom = $hasBom ? substr($raw, 3) : $raw;

        inspect_out('  副檔名：' . ($extension !== '' ? $extension : '（無副檔名）'));
        inspect_out('  檔案大小：' . strlen($raw) . ' bytes');
        inspect_out('  UTF-8 BOM：' . ($hasBom ? '是' : '否'));

        if (mb_check_encoding($rawWithoutBom, 'UTF-8')) {
            $content = $rawWithoutBom;
            inspect_out('  編碼偵測：UTF-8（有效，無須轉碼）');
        } else {
            $isValidBig5 = mb_check_encoding($rawWithoutBom, 'BIG5');
            $converted = mb_convert_encoding($rawWithoutBom, 'UTF-8', 'BIG5,UTF-8');
            $hasAnomaly = !mb_check_encoding($converted, 'UTF-8')
                || str_contains($converted, "\u{FFFD}")
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $converted) === 1;
            inspect_out(
                '  編碼偵測：非 UTF-8（疑似 BIG5／非 UTF-8；mb_check_encoding(BIG5)='
                . ($isValidBig5 ? '是' : '否')
                . '；已暫以 BIG5→UTF-8 轉碼預覽）'
            );
            if ($hasAnomaly) {
                inspect_out('  [編碼提醒] BIG5 轉碼後仍偵測到異常字元（U+FFFD 或控制字元），可能不是 BIG5 或檔案已毀損，請人工確認。');
            }
            $content = $converted;
        }

        $format = match ($extension) {
            'csv' => 'CSV',
            'json' => 'JSON',
            'xml' => 'XML',
            'txt' => 'TXT',
            'html', 'htm' => 'HTML',
            default => null,
        };

        if ($format === null) {
            $trimmed = ltrim($content, " \t\r\n\0\x0B");
            if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
                $format = 'JSON（依內容開頭判斷）';
            } elseif (str_starts_with($trimmed, '<')) {
                $format = 'XML（依內容開頭判斷）';
            } else {
                $format = 'TXT／其他（依內容判斷）';
            }
        }
        inspect_out('  解析格式：' . $format);

        if ($format === 'CSV') {
            $csv = inspect_analyze_csv($content);
            inspect_out('  --- CSV 結構 ---');
            inspect_out('  欄位標題（' . count($csv['headers']) . ' 欄）：' . implode(' | ', $csv['headers']));
            inspect_out('  資料總列數（扣除標題列）：' . $csv['total']);
            if ($csv['roc_samples'] !== []) {
                inspect_out(
                    '  偵測民國年格式：是（疑似範例：' . implode('、', $csv['roc_samples']) . '）'
                );
            } else {
                inspect_out('  偵測民國年格式：否');
            }
            if ($csv['thousand_samples'] !== []) {
                inspect_out(
                    '  偵測千分位逗號數字：是（範例：' . implode('、', $csv['thousand_samples']) . '）'
                );
            } else {
                inspect_out('  偵測千分位逗號數字：否');
            }
            inspect_out('  前 3 筆資料：');
            if ($csv['samples'] === []) {
                inspect_out('    （無資料列）');
            } else {
                foreach ($csv['samples'] as $i => $sample) {
                    inspect_out('    ' . ($i + 1) . '.');
                    inspect_out(inspect_indent_block(inspect_pretty_json($sample), '       '));
                }
            }
        } elseif (str_starts_with($format, 'JSON')) {
            $json = inspect_analyze_json($content);
            inspect_out('  --- JSON 結構 ---');
            inspect_out('  頂層型別：' . $json['top_type']);
            if ($json['container_key'] !== null) {
                inspect_out('  資料容器鍵：' . $json['container_key']);
            }
            inspect_out('  紀錄總筆數：' . $json['total']);
            inspect_out(
                '  鍵名聯集（' . count($json['keys']) . ' 個）：'
                . ($json['keys'] !== [] ? implode('、', $json['keys']) : '（無）')
            );
            inspect_out('  前 2 筆範例：');
            if ($json['samples'] === []) {
                inspect_out('    （無紀錄）');
            } else {
                foreach ($json['samples'] as $i => $sample) {
                    inspect_out('    ' . ($i + 1) . '.');
                    inspect_out(inspect_indent_block(inspect_pretty_json($sample), '       '));
                }
            }
        } elseif (str_starts_with($format, 'XML')) {
            $xml = inspect_analyze_xml($content);
            inspect_out('  --- XML 結構 ---');
            if ($xml['declared_encoding'] === null) {
                inspect_out('  XML 宣告編碼：無（視為 UTF-8 解析）');
            } elseif (strtoupper((string) $xml['declared_encoding']) === 'UTF-8') {
                inspect_out('  XML 宣告編碼：UTF-8');
            } else {
                inspect_out(
                    '  XML 宣告編碼：' . $xml['declared_encoding']
                    . '（與轉碼後 UTF-8 內容不一致，已於解析前將宣告正規化為 UTF-8）'
                );
            }
            inspect_out('  根節點：' . $xml['root_name']);
            if ($xml['record_tag'] !== null) {
                inspect_out('  重複資料列標籤：' . $xml['record_tag'] . '（共 ' . $xml['total'] . ' 筆）');
            } else {
                inspect_out('  重複資料列標籤：未偵測到子節點資料列');
            }
            inspect_out('  總筆數：' . $xml['total']);
            inspect_out(
                '  所有子標籤名稱（' . count($xml['tags']) . ' 個）：'
                . ($xml['tags'] !== [] ? implode('、', $xml['tags']) : '（無）')
            );
            inspect_out('  前 2 筆範例：');
            if ($xml['samples'] === []) {
                inspect_out('    （無資料列）');
            } else {
                foreach ($xml['samples'] as $i => $sample) {
                    inspect_out('    ' . ($i + 1) . '.');
                    inspect_out(inspect_indent_block(inspect_pretty_json($sample), '       '));
                }
            }
        } else {
            inspect_out('  --- 轉碼後前 15 行文字預覽 ---');
            inspect_print_text_preview($content, 15);
        }
    } catch (Throwable $e) {
        inspect_out('  [解析失敗] ' . $e->getMessage());
    }
}

inspect_out('');
inspect_out('=== 掃描結束 ===');
exit(0);
