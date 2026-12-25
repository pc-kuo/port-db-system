<?php
declare(strict_types=1);

/**
 * 階段 7B-2 一次性手動回補 CLI：民國 113 年（2024）雙港門哨進出車輛。
 *
 * - 僅限命令列（CLI）執行；直接由 HTTP 存取一律回傳 HTTP 403。
 * - 下載 43488（基隆港，id=14403，BIG5）與 43479（高雄港，id=14404，BIG5），
 *   驗證 12 個月 In+Out 加總等於 CSV 年度合計列（Total／總計）後，
 *   原子寫入 database/raw/43488_keelung_gate_113.csv 與 43479_kaohsiung_gate_113.csv，
 *   僅更新 port_monthly_stats 的 TWKEL／TWKHH 2024-01～2024-12 gate_vehicles。
 * - 支援 --dry-run：只下載至暫存檔驗證，不覆蓋 raw、不寫入 DB／sync_logs。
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
        . '<p style="margin:0;color:#c7d5e8">113 年門哨回補腳本僅供命令列（CLI）使用，禁止由網址直接存取。</p>'
        . '</div></body></html>';
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/import_real_stage4b.php';

const BACKFILL_GATE_113_SOURCES = [
    [
        'key' => '43488',
        'label' => '43488 基隆港 113 年門哨進出車輛',
        'url' => 'https://www.twport.com.tw/fapi/opendata?id=14403&format=csv',
        'raw_file' => '43488_keelung_gate_113.csv',
        'port_code' => 'TWKEL',
        'stat_year' => 2024,
        'expected_annual_total' => 914601,
    ],
    [
        'key' => '43479',
        'label' => '43479 高雄港 113 年門哨進出車輛',
        'url' => 'https://www.twport.com.tw/fapi/opendata?id=14404&format=csv',
        'raw_file' => '43479_kaohsiung_gate_113.csv',
        'port_code' => 'TWKHH',
        'stat_year' => 2024,
        'expected_annual_total' => 10510476,
    ],
];

function backfill_gate_113_raw_dir(): string
{
    return __DIR__ . '/../database/raw';
}

/**
 * 下載官方 CSV 至暫存檔：保留 SSL 憑證驗證、逾時 45 秒、禁用連線重用。
 * PHP 8.6 不呼叫已棄用的 curl_close()。
 *
 * @return array{ok:bool,http_code:int,bytes:int,error?:string}
 */
function backfill_gate_113_download(string $url, string $tmpPath): array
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
        CURLOPT_USERAGENT => 'PortDbSystem/1.0 (TWPort gate 113 backfill; educational demo)',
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
 * @param array<int,string> $argv
 */
function backfill_gate_113_run(array $argv = []): int
{
    $dryRun = false;
    foreach (array_slice($argv, 1) as $arg) {
        $argStr = (string) $arg;
        if ($argStr === '--dry-run') {
            $dryRun = true;
        } elseif ($argStr === '--help' || $argStr === '-h') {
            echo '用法：php scripts/backfill_gate_113.php [--dry-run]' . PHP_EOL;
            echo '  --dry-run  只下載至暫存檔驗證並刪除，不覆蓋 raw、不寫入 DB／sync_logs' . PHP_EOL;
            echo '  無參數     下載、驗證、原子替換 raw，並以單一交易回填 2024 年雙港 gate_vehicles' . PHP_EOL;
            return 0;
        } else {
            fwrite(STDERR, '不支援的參數：' . $argStr . '（可使用 --dry-run 或 --help）' . PHP_EOL);
            return 2;
        }
    }

    $runStartedAt = date('Y-m-d H:i:s');
    echo '=== 113 年（2024）雙港門哨回補（BACKFILL:GATE_113） ===' . PHP_EOL;
    echo '執行時間：' . $runStartedAt . '（Asia/Taipei）' . PHP_EOL;
    echo '模式：' . ($dryRun ? '--dry-run（只下載至暫存檔驗證，不覆蓋 raw、不寫入 DB／sync_logs）' : '正式回填') . PHP_EOL;

    $rawDir = backfill_gate_113_raw_dir();
    if (!is_dir($rawDir) && !@mkdir($rawDir, 0775, true)) {
        fwrite(STDERR, '[backfill_gate_113] 無法建立原始檔目錄：' . $rawDir . PHP_EOL);
        return 1;
    }

    $portIdByCode = [];
    $pdo = null;
    try {
        $pdo = db();
        $stmt = $pdo->prepare('SELECT id, port_code FROM ports');
        $stmt->execute();
        foreach ($stmt->fetchAll() as $row) {
            $portIdByCode[(string) $row['port_code']] = (int) $row['id'];
        }
    } catch (Throwable $e) {
        fwrite(STDERR, '[backfill_gate_113] 資料庫連線或港口對照失敗：' . $e->getMessage() . PHP_EOL);
        return 1;
    }

    foreach (['TWKHH', 'TWKEL'] as $requiredPort) {
        if (!isset($portIdByCode[$requiredPort])) {
            fwrite(STDERR, '[backfill_gate_113] ports 表缺少必要港口代碼：' . $requiredPort . PHP_EOL);
            return 1;
        }
    }

    $tmpFiles = [];
    $preparedSources = [];
    $encodings = [];
    $pdoWriteStarted = false;
    try {
        foreach (BACKFILL_GATE_113_SOURCES as $def) {
            $key = (string) $def['key'];
            $label = (string) $def['label'];
            $tmpPath = $rawDir . DIRECTORY_SEPARATOR . '.tmp_gate113_' . $key . '_' . bin2hex(random_bytes(6)) . '.part';
            $tmpFiles[] = $tmpPath;

            $download = backfill_gate_113_download((string) $def['url'], $tmpPath);
            if (!$download['ok']) {
                throw new RuntimeException($label . ' 下載失敗：' . (string) ($download['error'] ?? '未知錯誤'));
            }

            $parsed = stage5_parse_gate_csv_path(
                $tmpPath,
                $key,
                $portIdByCode,
                (string) $def['port_code'],
                (int) $def['stat_year'],
                (int) $def['expected_annual_total']
            );
            $meta = $parsed['meta'];
            $preparedSources[$key] = [
                'def' => $def,
                'tmp_path' => $tmpPath,
                'bytes' => (int) $download['bytes'],
                'encoding' => (string) $meta['encoding'],
                'bom' => (bool) $meta['bom'],
                'total_rows' => (int) $meta['total_rows'],
                'rows' => $parsed['rows'],
                'total_column' => (string) $meta['total_column'],
                'annual_total' => (int) $meta['annual_total'],
                'monthly_sum' => (int) $meta['monthly_sum'],
                'skipped_total' => (int) $meta['skipped_total'],
            ];
            $encodings[] = (string) $meta['encoding'];

            echo PHP_EOL . '[' . $key . '] ' . $label . PHP_EOL;
            echo '  URL：' . (string) $def['url'] . PHP_EOL;
            echo '  目標 raw：' . (string) $def['raw_file'] . PHP_EOL;
            echo '  下載大小=' . (int) $download['bytes'] . ' bytes；編碼=' . (string) $meta['encoding']
                . ((bool) $meta['bom'] ? ' BOM' : '') . '；CSV 資料列=' . (int) $meta['total_rows'] . PHP_EOL;
            echo '  合計欄=' . (string) $meta['total_column']
                . '；年度合計=' . number_format((int) $meta['annual_total'])
                . '；12 個月 In+Out 加總=' . number_format((int) $meta['monthly_sum'])
                . '（校驗一致）' . PHP_EOL;
            echo '  年度合計列略過=' . (int) $meta['skipped_total'] . '；月份明細列=' . count($parsed['rows']) . PHP_EOL;
            echo '  逐月 In+Out：' . implode('、', array_map(
                static fn (array $r): string => (int) $r['stat_month'] . '月=' . number_format((int) $r['gate_vehicles']),
                $parsed['rows']
            )) . PHP_EOL;
        }

        if ($dryRun) {
            echo PHP_EOL . '=== --dry-run 完成：雙港 2024 年 24 筆驗證通過；未覆蓋 raw、未寫入 DB 與 sync_logs ===' . PHP_EOL;
            return 0;
        }

        // 正式回填：單一交易，僅更新 gate_vehicles（以及既有 data_source 來源註記）。
        $pdo->beginTransaction();
        $pdoWriteStarted = true;
        $stmtLock = $pdo->prepare(
            'SELECT port_id, stat_year, stat_month, data_source
               FROM port_monthly_stats
              WHERE stat_year = :stat_year
              FOR UPDATE'
        );
        $stmtLock->execute([':stat_year' => 2024]);
        $existing = [];
        foreach ($stmtLock->fetchAll() as $row) {
            $key = stage4b2_key((int) $row['port_id'], (int) $row['stat_year'], (int) $row['stat_month']);
            $existing[$key] = (string) $row['data_source'];
        }

        $stmtUpdateGate = $pdo->prepare(
            'UPDATE port_monthly_stats
                SET gate_vehicles = :gate_vehicles
              WHERE port_id = :port_id AND stat_year = :stat_year AND stat_month = :stat_month'
        );
        $stmtInsert = $pdo->prepare(
            'INSERT INTO port_monthly_stats
                (port_id, stat_year, stat_month, gate_vehicles, data_source)
             VALUES
                (:port_id, :stat_year, :stat_month, :gate_vehicles, :data_source)'
        );
        $stmtDs = $pdo->prepare(
            'UPDATE port_monthly_stats
                SET data_source = :data_source
              WHERE port_id = :port_id AND stat_year = :stat_year AND stat_month = :stat_month'
        );

        $inserted = 0;
        $updated = 0;
        $processed = 0;
        foreach ($preparedSources as $key => $src) {
            foreach ((array) $src['rows'] as $r) {
                $rowKey = stage4b2_key((int) $r['port_id'], (int) $r['stat_year'], (int) $r['stat_month']);
                if (array_key_exists($rowKey, $existing)) {
                    $stmtUpdateGate->execute([
                        ':gate_vehicles' => $r['gate_vehicles'],
                        ':port_id' => $r['port_id'],
                        ':stat_year' => $r['stat_year'],
                        ':stat_month' => $r['stat_month'],
                    ]);
                    $updated++;
                    $oldSource = $existing[$rowKey];
                } else {
                    $oldSource = 'TWPORT_8365_8368_8369';
                    $newSourceForInsert = stage5_compose_data_source($oldSource, (string) $key);
                    $stmtInsert->execute([
                        ':port_id' => $r['port_id'],
                        ':stat_year' => $r['stat_year'],
                        ':stat_month' => $r['stat_month'],
                        ':gate_vehicles' => $r['gate_vehicles'],
                        ':data_source' => $newSourceForInsert,
                    ]);
                    $inserted++;
                    $existing[$rowKey] = $newSourceForInsert;
                    $oldSource = $newSourceForInsert;
                }
                $newSource = stage5_compose_data_source($oldSource, (string) $key);
                if ($newSource !== $oldSource) {
                    $stmtDs->execute([
                        ':data_source' => $newSource,
                        ':port_id' => $r['port_id'],
                        ':stat_year' => $r['stat_year'],
                        ':stat_month' => $r['stat_month'],
                    ]);
                    $existing[$rowKey] = $newSource;
                }
                $processed++;
            }
        }
        $pdo->commit();
        $pdoWriteStarted = false;

        // 交易提交後才原子替換 raw，確保 DB 失敗時不覆蓋既有 local raw。
        foreach ($preparedSources as $key => $src) {
            $targetPath = $rawDir . DIRECTORY_SEPARATOR . (string) $src['def']['raw_file'];
            if (!@rename((string) $src['tmp_path'], $targetPath)) {
                throw new RuntimeException('暫存檔原子替換失敗：' . basename((string) $src['tmp_path']) . ' → ' . (string) $src['def']['raw_file']);
            }
            $tmpFiles = array_values(array_filter($tmpFiles, static fn (string $p): bool => $p !== (string) $src['tmp_path']));
        }

        $encodingDetected = implode('/', array_values(array_unique($encodings)));
        $note = '113 年（2024）雙港門哨回補：'
            . '43488 基隆港（TWKEL）年度合計=' . number_format((int) $preparedSources['43488']['annual_total'])
            . '、12 個月 In+Out 加總=' . number_format((int) $preparedSources['43488']['monthly_sum'])
            . '；43479 高雄港（TWKHH）年度合計=' . number_format((int) $preparedSources['43479']['annual_total'])
            . '、12 個月 In+Out 加總=' . number_format((int) $preparedSources['43479']['monthly_sum'])
            . '；寫入 2024-01～2024-12 gate_vehicles 共 ' . $processed . ' 列（新增=' . $inserted . '、更新=' . $updated . '）'
            . '；僅更新 gate_vehicles，其餘統計欄位不動；raw=43488_keelung_gate_113.csv／43479_kaohsiung_gate_113.csv';
        stage4b2_log($pdo, 'BACKFILL:GATE_113', 'SUCCESS', $processed, $encodingDetected, $note, $runStartedAt);

        echo PHP_EOL . '--- 正式回填結果 ---' . PHP_EOL;
        echo '交易已提交：新增=' . $inserted . '、更新=' . $updated . '、處理筆數=' . $processed . PHP_EOL;
        echo 'raw 已原子替換：43488_keelung_gate_113.csv、43479_kaohsiung_gate_113.csv' . PHP_EOL;
        echo 'sync_logs 已寫入：BACKFILL:GATE_113（SUCCESS）' . PHP_EOL;
        echo '=== 回補完成 ===' . PHP_EOL;
        return 0;
    } catch (Throwable $e) {
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, '[backfill_gate_113] 回補失敗，已中止：' . $e->getMessage() . PHP_EOL);
        if (!$dryRun && $pdo instanceof PDO) {
            stage4b2_log($pdo, 'BACKFILL:GATE_113', 'FAILED', 0, null, '回補失敗：' . $e->getMessage(), $runStartedAt);
        }
        return 1;
    } finally {
        foreach ($tmpFiles as $tmpFile) {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
        if ($pdoWriteStarted && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    exit(backfill_gate_113_run($_SERVER['argv'] ?? []));
}
