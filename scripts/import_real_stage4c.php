<?php
declare(strict_types=1);

/**
 * 階段 4C／7B-1／8C-1：港務動態 XML 匯入與同步 CLI。
 * - 僅供命令列執行；由 HTTP 直接存取一律回傳 HTTP 403。
 * - 用法：
 *     php scripts/import_real_stage4c.php [--dry-run] [--mode=local|live] [--sources=8157,16826,16826_in]
 *   預設 --mode=local（讀取 database/raw/ 各來源原始 XML）；未傳 --sources 則處理全部 26 來源
 *   （既有雙港 5 來源＋7 港 × type 5／6／7 共 21 新來源）。
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo '<!doctype html><html lang="zh-Hant-TW"><head><meta charset="utf-8"><title>403 存取被拒</title></head>'
        . '<body style="font-family:sans-serif;background:#0b2545;color:#e8eef7;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0">'
        . '<div style="background:#13315c;padding:32px;border-radius:14px;text-align:center;max-width:560px">'
        . '<h1 style="margin:0 0 12px">403 存取被拒</h1>'
        . '<p style="margin:0;color:#c7d5e8">本匯入腳本僅供命令列（CLI）執行，禁止由網址直接存取。</p>'
        . '</div></body></html>';
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/sync_open_data.php';

$dryRun = false;
$mode = 'local';
$onlySources = null;
$argvList = $_SERVER['argv'] ?? [];
foreach (array_slice($argvList, 1) as $arg) {
    $argStr = (string) $arg;
    if ($argStr === '--dry-run') {
        $dryRun = true;
    } elseif (str_starts_with($argStr, '--mode=')) {
        $mode = strtolower(trim(substr($argStr, 7)));
    } elseif (str_starts_with($argStr, '--sources=')) {
        $rawSources = substr($argStr, 10);
        try {
            $onlySources = twport_normalize_source_keys(explode(',', $rawSources));
        } catch (InvalidArgumentException $e) {
            fwrite(STDERR, '來源參數錯誤：' . $e->getMessage() . PHP_EOL);
            exit(2);
        }
    } elseif ($argStr === '--help' || $argStr === '-h') {
        echo "用法：php scripts/import_real_stage4c.php [--dry-run] [--mode=local|live] [--sources=8157,16826,16826_in]\n";
        echo "  --dry-run             只讀解析與試算，不寫入資料庫與 sync_logs\n";
        echo "  --mode=local          讀取 database/raw/ 各來源原始 XML（預設）\n";
        echo "  --mode=live           以 cURL 即時抓取官方 OpenData XML（保留 SSL 憑證驗證）\n";
        echo "  --sources=清單        以逗號篩選來源（合法代號：8157、16826、16826_in、17017、17018，\n";
        echo "                        以及 7 港 tpe／txg／hun／suo／apg／put／mzg 的 _t5、_t6、_t7，共 26 來源；未傳預設全部）\n";
        exit(0);
    } else {
        fwrite(STDERR, '未知的參數：' . $argStr . "（可用 --help 查看用法）\n");
        exit(2);
    }
}

if (!in_array($mode, ['local', 'live'], true)) {
    fwrite(STDERR, '不支援的 --mode 值：' . $mode . '（僅接受 local 或 live）' . PHP_EOL);
    exit(2);
}

try {
    $pdo = db();
    $result = sync_twport_xml($pdo, $mode, $dryRun, $onlySources);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, '來源參數錯誤：' . $e->getMessage() . PHP_EOL);
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, '港務動態同步執行失敗：' . $e->getMessage() . PHP_EOL);
    exit(1);
}

echo '=== 階段 4C 港務動態 XML ' . ($dryRun ? '乾跑（不寫入 DB／sync_logs）' : '正式匯入／同步') . ' ===' . PHP_EOL;
echo '模式：' . $mode . '｜執行時間：' . date('Y-m-d H:i:s') . PHP_EOL;
echo '整體結果：' . (string) $result['status'] . '｜處理總筆數：' . (int) $result['records_processed'] . PHP_EOL;
if ($result['error_message'] !== null && $result['error_message'] !== '') {
    echo '整體訊息：' . (string) $result['error_message'] . PHP_EOL;
}

foreach (($result['sources'] ?? []) as $src) {
    echo PHP_EOL . str_repeat('-', 78) . PHP_EOL;
    echo '[' . (string) $src['status'] . '] ' . (string) $src['source_name']
        . '｜記錄數=' . (int) $src['records_processed']
        . '｜編碼=' . (string) ($src['encoding_detected'] ?? '—') . PHP_EOL;
    if ((string) $src['status'] === 'FAILED' && (string) $src['error_message'] !== '') {
        echo '錯誤：' . (string) $src['error_message'] . PHP_EOL;
        continue;
    }
    echo '  movements 新增=' . (int) $src['movement_inserted'] . '／更新=' . (int) $src['movement_updated']
        . '｜vessels 新增=' . (int) $src['vessel_inserted'] . '／更新=' . (int) $src['vessel_updated'] . PHP_EOL;
    echo '  碼頭命中=' . (int) $src['berth_matched'] . '／未命中=' . (int) $src['berth_unmatched']
        . '｜IMO 無效轉 NULL=' . (int) $src['invalid_imo']
        . '｜重複 key 加時間區隔=' . (int) $src['disambiguated']
        . '｜略過=' . (int) $src['skipped'] . PHP_EOL;
    echo '  摘要：' . (string) $src['summary'] . PHP_EOL;

    if (($src['warnings'] ?? []) !== []) {
        echo '  警告明細（' . count($src['warnings']) . ' 則）：' . PHP_EOL;
        foreach ($src['warnings'] as $warning) {
            echo '    - ' . (string) $warning . PHP_EOL;
        }
    }
    if (($src['unmatched_wharfs'] ?? []) !== []) {
        echo '  未命中碼頭（去重）：' . PHP_EOL;
        foreach ($src['unmatched_wharfs'] as $wharfName => $count) {
            echo '    - ' . (string) $wharfName . ' × ' . (int) $count . PHP_EOL;
        }
    }

    if ($dryRun && ($src['rows'] ?? []) !== []) {
        echo '  預計寫入明細（' . count($src['rows']) . ' 列）：' . PHP_EOL;
        echo "  row\tmovement_key\tvessel_name\timo_no\tcall_sign\tmove_type/status\tberth_id\tberth_rule\tscheduled\tactual\tdelay\tprev_next\tdata_source" . PHP_EOL;
        foreach ($src['rows'] as $row) {
            echo implode("\t", [
                (string) $row['row_no'],
                (string) $row['movement_key'],
                (string) $row['vessel_name'],
                $row['imo_no'] !== null ? (string) $row['imo_no'] : 'NULL',
                $row['call_sign'] !== null ? (string) $row['call_sign'] : 'NULL',
                (string) $row['move_type'] . '/' . (string) $row['status'],
                $row['berth_id'] !== null ? (string) $row['berth_id'] : 'NULL',
                (string) $row['berth_rule'],
                $row['scheduled_time'] !== null ? (string) $row['scheduled_time'] : 'NULL',
                $row['actual_time'] !== null ? (string) $row['actual_time'] : 'NULL',
                $row['delay_minutes'] !== null ? (string) $row['delay_minutes'] : 'NULL',
                $row['prev_next_port'] !== null ? (string) $row['prev_next_port'] : 'NULL',
                (string) $row['data_source'],
            ]) . PHP_EOL;
        }
    }
}

exit(((string) $result['status']) === 'FAILED' ? 1 : 0);
