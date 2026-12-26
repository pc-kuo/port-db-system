<?php
declare(strict_types=1);

/**
 * 外部資料同步與 CSV 匯入模組。
 * - 直接以 HTTP 網頁請求存取本檔一律回傳 HTTP 403。
 * - 僅供 CLI 直接執行，或由 admin/import_sync.php 定義 PORTDB_SYNC_INTERNAL 後 require 引入。
 */
if (PHP_SAPI !== 'cli' && !defined('PORTDB_SYNC_INTERNAL')) {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo '<!doctype html><html lang="zh-Hant-TW"><head><meta charset="utf-8"><title>403 存取被拒</title></head>'
        . '<body style="font-family:sans-serif;background:#0b2545;color:#e8eef7;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0">'
        . '<div style="background:#13315c;padding:32px;border-radius:14px;text-align:center;max-width:520px">'
        . '<h1 style="margin:0 0 12px">403 存取被拒</h1>'
        . '<p style="margin:0;color:#c7d5e8">同步腳本僅供命令列（CLI）或後台管理頁面內部呼叫，禁止由網址直接存取。</p>'
        . '</div></body></html>';
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

/**
 * 寫入 sync_logs；寫入失敗僅記錄 PHP error log，不掩蓋原始同步結果。
 */
function sync_log_write(
    PDO $pdo,
    string $sourceName,
    string $status,
    int $recordsProcessed,
    ?string $encodingDetected,
    ?string $errorMessage,
    string $startedAt
): void {
    if (!in_array($status, ['SUCCESS', 'FAILED', 'PARTIAL'], true)) {
        $status = 'FAILED';
    }
    $finishedAt = date('Y-m-d H:i:s');
    if ($errorMessage !== null) {
        $errorMessage = mb_substr($errorMessage, 0, 10000, 'UTF-8');
    }
    if ($encodingDetected !== null) {
        $encodingDetected = mb_substr($encodingDetected, 0, 32, 'UTF-8');
    }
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
            $stmt->bindValue(':encoding_detected', $encodingDetected, PDO::PARAM_STR);
        }
        if ($errorMessage === null || $errorMessage === '') {
            $stmt->bindValue(':error_message', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':error_message', $errorMessage, PDO::PARAM_STR);
        }
        $stmt->bindValue(':started_at', $startedAt, PDO::PARAM_STR);
        $stmt->bindValue(':finished_at', $finishedAt, PDO::PARAM_STR);
        $stmt->execute();
    } catch (Throwable $e) {
        error_log('[port-db-system] 寫入 sync_logs 失敗：' . $e->getMessage());
    }
}

/**
 * 呼叫 Open-Meteo Marine API 取得單一取樣點的海氣象預報。
 *
 * @return array{ok:bool, data?:array<string,mixed>, error?:string}
 */
function sync_fetch_open_meteo(float $lat, float $lng): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'PHP cURL 擴充未啟用，無法呼叫 Open-Meteo API。'];
    }

    $url = 'https://marine-api.open-meteo.com/v1/marine?latitude=' . $lat
        . '&longitude=' . $lng
        . '&hourly=wave_height,wave_direction,wave_period,sea_surface_temperature'
        . '&timezone=Asia%2FTaipei&forecast_days=3';

    $curl = curl_init($url);
    if ($curl === false) {
        return ['ok' => false, 'error' => '無法初始化 cURL 連線。'];
    }

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT => 'PortDbSystem/1.0 (Open-Meteo Marine sync; educational demo)',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);

    $body = curl_exec($curl);
    $errno = curl_errno($curl);
    $curlError = curl_error($curl);
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

    if ($body === false || $errno !== 0) {
        $message = 'Open-Meteo 連線失敗（cURL errno ' . $errno . '）：' . $curlError;
        if ($errno === 60) {
            $message .= '；SSL 憑證驗證失敗，請檢查 XAMPP 的 cacert.pem 憑證設定（php.ini 的 curl.cainfo／openssl.cafile 是否指向有效憑證檔）。';
        }
        return ['ok' => false, 'error' => $message];
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        $snippet = mb_substr(trim((string) $body), 0, 200, 'UTF-8');
        return ['ok' => false, 'error' => 'Open-Meteo API 回應 HTTP ' . $httpCode . '：' . $snippet];
    }

    try {
        $data = json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return ['ok' => false, 'error' => 'Open-Meteo API 回應非有效 JSON：' . $e->getMessage()];
    }

    if (!is_array($data) || !isset($data['hourly']) || !is_array($data['hourly'])) {
        return ['ok' => false, 'error' => 'Open-Meteo API 回應缺少 hourly 欄位。'];
    }

    return ['ok' => true, 'data' => $data];
}

/**
 * 同步 Open-Meteo 海氣象預報（動態讀取 ports 全 9 港）。
 * - TWKHH／TWKEL 沿用近海外海取樣點，其餘港口使用 ports 表座標。
 * - 請求間隔 300 毫秒（每港間 usleep(300000)）；單港失敗不中斷其他港口。
 * - 失敗時不刪除或覆蓋本地既有資料，並將結果寫入 sync_logs。
 *
 * @return array{ok:bool, status:string, records_processed:int, error_message:?string}
 */
function sync_open_meteo_marine(PDO $pdo): array
{
    $startedAt = date('Y-m-d H:i:s');
    $sourceName = 'OPEN_METEO_MARINE';

    // 岸邊座標可能落在陸地網格，TWKHH／TWKEL 沿用近海外海取樣座標；其餘港口使用 ports 座標
    $samplingOverrides = [
        'TWKHH' => ['lat' => 22.58, 'lng' => 120.20],
        'TWKEL' => ['lat' => 25.18, 'lng' => 121.75],
    ];

    $ports = [];
    $failures = [];
    $processedTotal = 0;

    try {
        $stmt = $pdo->prepare('SELECT id, port_code, lat, lng FROM ports ORDER BY sort_order ASC, port_code ASC');
        $stmt->execute();
        foreach ($stmt->fetchAll() as $row) {
            $portCode = trim((string) ($row['port_code'] ?? ''));
            if ($portCode === '') {
                continue;
            }
            if (isset($samplingOverrides[$portCode])) {
                $lat = (float) $samplingOverrides[$portCode]['lat'];
                $lng = (float) $samplingOverrides[$portCode]['lng'];
            } else {
                if (
                    !isset($row['lat'], $row['lng'])
                    || $row['lat'] === null || $row['lng'] === null
                    || $row['lat'] === '' || $row['lng'] === ''
                    || !is_numeric($row['lat']) || !is_numeric($row['lng'])
                ) {
                    $failures[] = $portCode . '：ports 缺少有效座標';
                    continue;
                }
                $lat = (float) $row['lat'];
                $lng = (float) $row['lng'];
            }
            if (!is_finite($lat) || !is_finite($lng)) {
                $failures[] = $portCode . '：ports 座標非有限數值';
                continue;
            }
            $ports[] = [
                'port_id' => (int) $row['id'],
                'port_code' => $portCode,
                'lat' => $lat,
                'lng' => $lng,
            ];
        }
    } catch (Throwable $e) {
        error_log('[port-db-system] 讀取港口清單失敗：' . $e->getMessage());
        $message = '讀取港口清單失敗，無法同步 Open-Meteo 海氣象。';
        sync_log_write($pdo, $sourceName, 'FAILED', 0, null, $message, $startedAt);
        return ['ok' => false, 'status' => 'FAILED', 'records_processed' => 0, 'error_message' => $message];
    }

    $requestCount = 0;
    foreach ($ports as $port) {
        // 每港間隔 300 毫秒，節制外部 API 請求
        if ($requestCount > 0) {
            usleep(300000);
        }
        $requestCount++;

        $portCode = $port['port_code'];
        $portId = $port['port_id'];

        $fetch = sync_fetch_open_meteo($port['lat'], $port['lng']);
        if (!$fetch['ok']) {
            $failures[] = $portCode . '：' . (string) ($fetch['error'] ?? '未知錯誤');
            continue;
        }

        $hourly = $fetch['data']['hourly'];
        $times = $hourly['time'] ?? null;
        if (!is_array($times) || $times === []) {
            $failures[] = $portCode . '：API 回傳的 hourly.time 為空';
            continue;
        }

        $waveHeights = $hourly['wave_height'] ?? [];
        $waveDirections = $hourly['wave_direction'] ?? [];
        $wavePeriods = $hourly['wave_period'] ?? [];
        $seaTemps = $hourly['sea_surface_temperature'] ?? [];

        $valueAt = static function (mixed $values, int $idx): ?float {
            if (!is_array($values) || !array_key_exists($idx, $values)) {
                return null;
            }
            $v = $values[$idx];
            if ($v === null || $v === '' || !is_numeric($v)) {
                return null;
            }
            return (float) $v;
        };

        $rows = [];
        foreach ($times as $idx => $rawTime) {
            if (!is_string($rawTime) || trim($rawTime) === '') {
                continue;
            }
            $timeStr = str_replace('T', ' ', trim($rawTime));
            if (strlen($timeStr) === 16) {
                $timeStr .= ':00';
            } elseif (strlen($timeStr) > 19) {
                $timeStr = substr($timeStr, 0, 19);
            }
            $ts = strtotime($timeStr);
            if ($ts === false) {
                continue;
            }
            $rows[] = [
                'forecast_time' => date('Y-m-d H:i:s', $ts),
                'wave_height_m' => $valueAt($waveHeights, (int) $idx),
                'wave_direction_deg' => $valueAt($waveDirections, (int) $idx),
                'wave_period_s' => $valueAt($wavePeriods, (int) $idx),
                'sea_surface_temp_c' => $valueAt($seaTemps, (int) $idx),
            ];
        }

        if ($rows === []) {
            $failures[] = $portCode . '：API 回傳無有效預報時段';
            continue;
        }

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                "INSERT INTO weather_forecasts
                    (port_id, forecast_time, wave_height_m, wave_direction_deg, wave_period_s, sea_surface_temp_c, data_source, fetched_at)
                 VALUES
                    (:port_id, :forecast_time, :wave_height_m, :wave_direction_deg, :wave_period_s, :sea_surface_temp_c, 'OPEN_METEO', NOW())
                 ON DUPLICATE KEY UPDATE
                    wave_height_m = VALUES(wave_height_m),
                    wave_direction_deg = VALUES(wave_direction_deg),
                    wave_period_s = VALUES(wave_period_s),
                    sea_surface_temp_c = VALUES(sea_surface_temp_c),
                    data_source = 'OPEN_METEO',
                    fetched_at = NOW()"
            );

            $portProcessed = 0;
            foreach ($rows as $row) {
                $stmt->bindValue(':port_id', $portId, PDO::PARAM_INT);
                $stmt->bindValue(':forecast_time', $row['forecast_time'], PDO::PARAM_STR);
                if ($row['wave_height_m'] === null) {
                    $stmt->bindValue(':wave_height_m', null, PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue(':wave_height_m', number_format((float) $row['wave_height_m'], 2, '.', ''), PDO::PARAM_STR);
                }
                if ($row['wave_direction_deg'] === null) {
                    $stmt->bindValue(':wave_direction_deg', null, PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue(':wave_direction_deg', number_format((float) $row['wave_direction_deg'], 2, '.', ''), PDO::PARAM_STR);
                }
                if ($row['wave_period_s'] === null) {
                    $stmt->bindValue(':wave_period_s', null, PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue(':wave_period_s', number_format((float) $row['wave_period_s'], 2, '.', ''), PDO::PARAM_STR);
                }
                if ($row['sea_surface_temp_c'] === null) {
                    $stmt->bindValue(':sea_surface_temp_c', null, PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue(':sea_surface_temp_c', number_format((float) $row['sea_surface_temp_c'], 1, '.', ''), PDO::PARAM_STR);
                }
                $stmt->execute();
                $portProcessed++;
            }
            $pdo->commit();
            $processedTotal += $portProcessed;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[port-db-system] 寫入 Open-Meteo ' . $portCode . ' 失敗：' . $e->getMessage());
            $failures[] = $portCode . '：寫入資料庫失敗，已回滾，本地既有資料未受影響';
        }
    }

    if ($processedTotal > 0 && $failures === []) {
        $status = 'SUCCESS';
    } elseif ($processedTotal > 0) {
        $status = 'PARTIAL';
    } else {
        $status = 'FAILED';
    }
    $errorMessage = $failures !== [] ? implode('；', $failures) : null;

    sync_log_write($pdo, $sourceName, $status, $processedTotal, null, $errorMessage, $startedAt);

    return [
        'ok' => $status !== 'FAILED',
        'status' => $status,
        'records_processed' => $processedTotal,
        'error_message' => $errorMessage,
    ];
}

/**
 * 匯入 CSV（支援 port_monthly_stats 與 berths），自動處理 UTF-8 BOM 與 BIG5 轉碼，
 * 以單一交易及 ON DUPLICATE KEY UPDATE 冪等寫入，並記錄 sync_logs。
 *
 * @return array{ok:bool, status:string, records_processed:int, encoding_detected:?string, error_message:?string}
 */
function import_csv_file(PDO $pdo, string $targetType, string $filePath): array
{
    $startedAt = date('Y-m-d H:i:s');
    $sourceName = 'CSV_IMPORT:' . mb_substr($targetType, 0, 100, 'UTF-8');
    $encodingDetected = null;
    $recordsProcessed = 0;
    $status = 'FAILED';
    $errorMessage = null;
    $fp = null;

    try {
        if (!in_array($targetType, ['port_monthly_stats', 'berths'], true)) {
            throw new RuntimeException('不支援的匯入目標類型，僅接受 port_monthly_stats 或 berths。');
        }
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException('找不到上傳的 CSV 檔案或無法讀取。');
        }

        $raw = file_get_contents($filePath);
        if ($raw === false) {
            throw new RuntimeException('讀取 CSV 檔案失敗。');
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if (mb_check_encoding($raw, 'UTF-8')) {
            $content = $raw;
            $encodingDetected = 'UTF-8';
        } else {
            $content = mb_convert_encoding($raw, 'UTF-8', 'BIG5,UTF-8');
            $encodingDetected = 'BIG5';
        }

        $fp = fopen('php://temp', 'r+');
        if ($fp === false) {
            throw new RuntimeException('無法建立暫存解析串流。');
        }
        fwrite($fp, $content);
        rewind($fp);

        $header = fgetcsv($fp, null, ',', '"', '');
        if ($header === false) {
            throw new RuntimeException('CSV 檔案為空或無法解析標題列。');
        }
        $header = array_map(static function (mixed $cell): string {
            return trim((string) $cell);
        }, $header);
        // 避免殘留 BOM 或空白造成欄位名稱不符
        if (isset($header[0])) {
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]) ?? $header[0];
        }
        if (implode('', $header) === '') {
            throw new RuntimeException('CSV 標題列為空。');
        }

        $requiredByType = [
            'port_monthly_stats' => ['port_code', 'stat_year', 'stat_month', 'vessel_calls', 'gross_tonnage_total', 'container_teu', 'cargo_throughput_mt'],
            'berths' => ['port_code', 'berth_code', 'berth_name', 'category', 'status'],
        ];
        $index = array_flip($header);
        $missing = [];
        foreach ($requiredByType[$targetType] as $col) {
            if (!array_key_exists($col, $index)) {
                $missing[] = $col;
            }
        }
        if ($missing !== []) {
            throw new RuntimeException('CSV 標題列缺少必要欄位：' . implode('、', $missing));
        }

        $portMap = [];
        $stmt = $pdo->prepare('SELECT id, port_code FROM ports');
        $stmt->execute();
        foreach ($stmt->fetchAll() as $p) {
            $portMap[(string) $p['port_code']] = (int) $p['id'];
        }

        $cell = static function (array $row, array $indexMap, string $col): string {
            if (!array_key_exists($col, $indexMap)) {
                return '';
            }
            $i = $indexMap[$col];
            return isset($row[$i]) ? trim((string) $row[$i]) : '';
        };

        $records = [];
        $lineNo = 1;
        while (($row = fgetcsv($fp, null, ',', '"', '')) !== false) {
            $lineNo++;
            if ($row === [null]) {
                continue;
            }
            $nonEmpty = false;
            foreach ($row as $c) {
                if ($c !== null && trim((string) $c) !== '') {
                    $nonEmpty = true;
                    break;
                }
            }
            if (!$nonEmpty) {
                continue;
            }

            $portCode = $cell($row, $index, 'port_code');
            if ($portCode === '' || !isset($portMap[$portCode])) {
                throw new RuntimeException('第 ' . $lineNo . ' 列：port_code 不存在或為空（' . $portCode . '）。');
            }
            $portId = $portMap[$portCode];

            if ($targetType === 'port_monthly_stats') {
                $yearRaw = $cell($row, $index, 'stat_year');
                $monthRaw = $cell($row, $index, 'stat_month');
                if (!ctype_digit($yearRaw) || (int) $yearRaw < 2000 || (int) $yearRaw > 2100) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：stat_year 必須介於 2000 至 2100。');
                }
                if (!ctype_digit($monthRaw) || (int) $monthRaw < 1 || (int) $monthRaw > 12) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：stat_month 必須介於 1 至 12。');
                }
                $callsRaw = $cell($row, $index, 'vessel_calls');
                $gtRaw = $cell($row, $index, 'gross_tonnage_total');
                if (!ctype_digit($callsRaw)) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：vessel_calls 必須為非負整數。');
                }
                if (!ctype_digit($gtRaw)) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：gross_tonnage_total 必須為非負整數。');
                }
                $teuRaw = $cell($row, $index, 'container_teu');
                $cargoRaw = $cell($row, $index, 'cargo_throughput_mt');
                if (!preg_match('/^\d+(?:\.\d+)?$/', $teuRaw)) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：container_teu 必須為非負數值。');
                }
                if (!preg_match('/^\d+(?:\.\d+)?$/', $cargoRaw)) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：cargo_throughput_mt 必須為非負數值。');
                }
                $gateRaw = $cell($row, $index, 'gate_vehicles');
                $cruiseRaw = $cell($row, $index, 'cruise_passengers');
                if ($gateRaw !== '' && !ctype_digit($gateRaw)) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：gate_vehicles 必須為非負整數或空白。');
                }
                if ($cruiseRaw !== '' && !ctype_digit($cruiseRaw)) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：cruise_passengers 必須為非負整數或空白。');
                }
                $dataSource = $cell($row, $index, 'data_source');
                if ($dataSource === '') {
                    $dataSource = 'CSV_IMPORT';
                }
                if (mb_strlen($dataSource, 'UTF-8') > 64) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：data_source 最多 64 個字元。');
                }

                $records[] = [
                    'port_id' => $portId,
                    'stat_year' => (int) $yearRaw,
                    'stat_month' => (int) $monthRaw,
                    'vessel_calls' => (int) $callsRaw,
                    'gross_tonnage_total' => $gtRaw,
                    'container_teu' => number_format((float) $teuRaw, 2, '.', ''),
                    'cargo_throughput_mt' => number_format((float) $cargoRaw, 2, '.', ''),
                    'gate_vehicles' => $gateRaw !== '' ? (int) $gateRaw : null,
                    'cruise_passengers' => $cruiseRaw !== '' ? (int) $cruiseRaw : null,
                    'data_source' => $dataSource,
                ];
            } else {
                $berthCode = $cell($row, $index, 'berth_code');
                $berthName = $cell($row, $index, 'berth_name');
                $category = strtoupper($cell($row, $index, 'category'));
                $berthStatus = strtoupper($cell($row, $index, 'status'));
                if ($berthCode === '' || mb_strlen($berthCode, 'UTF-8') > 32) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：berth_code 為必填且最多 32 字元。');
                }
                if ($berthName === '' || mb_strlen($berthName, 'UTF-8') > 64) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：berth_name 為必填且最多 64 字元。');
                }
                if (!in_array($category, ['OPERATIONAL', 'NON_OPERATIONAL'], true)) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：category 必須為 OPERATIONAL 或 NON_OPERATIONAL。');
                }
                if (!in_array($berthStatus, ['ACTIVE', 'MAINTENANCE', 'CLOSED'], true)) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：status 必須為 ACTIVE、MAINTENANCE 或 CLOSED。');
                }
                $parseDim = static function (string $rawVal, string $label, float $maxVal, int $line): ?string {
                    if ($rawVal === '') {
                        return null;
                    }
                    if (!preg_match('/^\d+(?:\.\d+)?$/', $rawVal) || (float) $rawVal <= 0 || (float) $rawVal > $maxVal) {
                        throw new RuntimeException('第 ' . $line . ' 列：' . $label . ' 必須大於 0 且不超過 ' . $maxVal . '。');
                    }
                    return number_format((float) $rawVal, 2, '.', '');
                };
                $lengthM = $parseDim($cell($row, $index, 'length_m'), 'length_m', 99999.99, $lineNo);
                $widthM = $parseDim($cell($row, $index, 'width_m'), 'width_m', 99999.99, $lineNo);
                $depthM = $parseDim($cell($row, $index, 'depth_m'), 'depth_m', 999.99, $lineNo);
                $operatorUnit = $cell($row, $index, 'operator_unit');
                if ($operatorUnit !== '' && mb_strlen($operatorUnit, 'UTF-8') > 128) {
                    throw new RuntimeException('第 ' . $lineNo . ' 列：operator_unit 最多 128 個字元。');
                }

                $records[] = [
                    'port_id' => $portId,
                    'berth_code' => $berthCode,
                    'berth_name' => $berthName,
                    'category' => $category,
                    'length_m' => $lengthM,
                    'width_m' => $widthM,
                    'depth_m' => $depthM,
                    'operator_unit' => $operatorUnit !== '' ? $operatorUnit : null,
                    'status' => $berthStatus,
                ];
            }
        }

        if ($records === []) {
            throw new RuntimeException('CSV 檔案沒有可匯入的資料列。');
        }

        $pdo->beginTransaction();
        if ($targetType === 'port_monthly_stats') {
            $stmt = $pdo->prepare(
                'INSERT INTO port_monthly_stats
                    (port_id, stat_year, stat_month, vessel_calls, gross_tonnage_total, container_teu, cargo_throughput_mt, gate_vehicles, cruise_passengers, data_source)
                 VALUES
                    (:port_id, :stat_year, :stat_month, :vessel_calls, :gross_tonnage_total, :container_teu, :cargo_throughput_mt, :gate_vehicles, :cruise_passengers, :data_source)
                 ON DUPLICATE KEY UPDATE
                    vessel_calls = VALUES(vessel_calls),
                    gross_tonnage_total = VALUES(gross_tonnage_total),
                    container_teu = VALUES(container_teu),
                    cargo_throughput_mt = VALUES(cargo_throughput_mt),
                    gate_vehicles = VALUES(gate_vehicles),
                    cruise_passengers = VALUES(cruise_passengers),
                    data_source = VALUES(data_source),
                    updated_at = NOW()'
            );
            foreach ($records as $rec) {
                $stmt->bindValue(':port_id', (int) $rec['port_id'], PDO::PARAM_INT);
                $stmt->bindValue(':stat_year', (int) $rec['stat_year'], PDO::PARAM_INT);
                $stmt->bindValue(':stat_month', (int) $rec['stat_month'], PDO::PARAM_INT);
                $stmt->bindValue(':vessel_calls', (int) $rec['vessel_calls'], PDO::PARAM_INT);
                $stmt->bindValue(':gross_tonnage_total', (string) $rec['gross_tonnage_total'], PDO::PARAM_STR);
                $stmt->bindValue(':container_teu', (string) $rec['container_teu'], PDO::PARAM_STR);
                $stmt->bindValue(':cargo_throughput_mt', (string) $rec['cargo_throughput_mt'], PDO::PARAM_STR);
                if ($rec['gate_vehicles'] === null) {
                    $stmt->bindValue(':gate_vehicles', null, PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue(':gate_vehicles', (int) $rec['gate_vehicles'], PDO::PARAM_INT);
                }
                if ($rec['cruise_passengers'] === null) {
                    $stmt->bindValue(':cruise_passengers', null, PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue(':cruise_passengers', (int) $rec['cruise_passengers'], PDO::PARAM_INT);
                }
                $stmt->bindValue(':data_source', (string) $rec['data_source'], PDO::PARAM_STR);
                $stmt->execute();
            }
        } else {
            $stmt = $pdo->prepare(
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
            foreach ($records as $rec) {
                $stmt->bindValue(':port_id', (int) $rec['port_id'], PDO::PARAM_INT);
                $stmt->bindValue(':berth_code', (string) $rec['berth_code'], PDO::PARAM_STR);
                $stmt->bindValue(':berth_name', (string) $rec['berth_name'], PDO::PARAM_STR);
                $stmt->bindValue(':category', (string) $rec['category'], PDO::PARAM_STR);
                foreach (['length_m', 'width_m', 'depth_m', 'operator_unit'] as $nullableCol) {
                    $bindName = ':' . $nullableCol;
                    if ($rec[$nullableCol] === null) {
                        $stmt->bindValue($bindName, null, PDO::PARAM_NULL);
                    } else {
                        $stmt->bindValue($bindName, (string) $rec[$nullableCol], PDO::PARAM_STR);
                    }
                }
                $stmt->bindValue(':status', (string) $rec['status'], PDO::PARAM_STR);
                $stmt->execute();
            }
        }
        $pdo->commit();

        $recordsProcessed = count($records);
        $status = 'SUCCESS';
        $errorMessage = null;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $recordsProcessed = 0;
        $status = 'FAILED';
        if ($e instanceof PDOException) {
            error_log('[port-db-system] CSV 匯入資料庫錯誤：' . $e->getMessage());
            $errorMessage = '資料庫寫入失敗，已回滾本次匯入：' . $e->getMessage();
        } else {
            $errorMessage = $e->getMessage();
        }
    } finally {
        if (is_resource($fp)) {
            fclose($fp);
        }
    }

    sync_log_write($pdo, $sourceName, $status, $recordsProcessed, $encodingDetected, $errorMessage, $startedAt);

    return [
        'ok' => $status === 'SUCCESS',
        'status' => $status,
        'records_processed' => $recordsProcessed,
        'encoding_detected' => $encodingDetected,
        'error_message' => $errorMessage,
    ];
}

/**
 * 港務動態 XML 來源定義。
 * - 既有雙港來源：8157／16826／16826_in（KHH）、17017／17018（KEL）。
 * - 階段 8C-1 新增 7 港 × type 5／6／7 共 21 來源（key：{port}_t{5|6|7}）。
 *
 * @return array<string, array{source_id:string, port_code:string, xml_port:string, url:string, raw_file:string, type:int}>
 */
function twport_xml_sources(): array
{
    $sources = [
        '8157' => [
            'source_id' => 'TWPORT_8157',
            'port_code' => 'TWKHH',
            'xml_port' => 'KHH',
            'url' => 'https://tpnet.twport.com.tw/IFAWeb/Reports/OpenData/GetOpenData?port=KHH&type=5',
            'raw_file' => '8157_khh_forecast.xml',
            'type' => 5,
        ],
        '16826' => [
            'source_id' => 'TWPORT_16826',
            'port_code' => 'TWKHH',
            'xml_port' => 'KHH',
            'url' => 'https://tpnet.twport.com.tw/IFAWeb/Reports/OpenData/GetOpenData?port=KHH&type=7',
            'raw_file' => '16826_khh_recent24h.xml',
            'type' => 7,
        ],
        '16826_in' => [
            'source_id' => 'TWPORT_16826_IN',
            'port_code' => 'TWKHH',
            'xml_port' => 'KHH',
            'url' => 'https://tpnet.twport.com.tw/IFAWeb/Reports/OpenData/GetOpenData?port=KHH&type=6',
            'raw_file' => 'twport_16826_in_khh.xml',
            'type' => 6,
        ],
        '17017' => [
            'source_id' => 'TWPORT_17017',
            'port_code' => 'TWKEL',
            'xml_port' => 'KEL',
            'url' => 'https://tpnet.twport.com.tw/IFAWeb/Reports/OpenData/GetOpenData?port=KEL&type=7',
            'raw_file' => '17017_kel_recent24h.xml',
            'type' => 7,
        ],
        '17018' => [
            'source_id' => 'TWPORT_17018',
            'port_code' => 'TWKEL',
            'xml_port' => 'KEL',
            'url' => 'https://tpnet.twport.com.tw/IFAWeb/Reports/OpenData/GetOpenData?port=KEL&type=6',
            'raw_file' => 'twport_17018_kel.xml',
            'type' => 6,
        ],
    ];

    $newPorts = [
        'tpe' => ['TWTPE', 'TPE'],
        'txg' => ['TWTXG', 'TXG'],
        'hun' => ['TWHUN', 'HUN'],
        'suo' => ['TWSUO', 'SUO'],
        'apg' => ['TWAPG', 'APG'],
        'put' => ['TWBDA', 'PUT'],
        'mzg' => ['TWMZG', 'MZG'],
    ];
    foreach ($newPorts as $keyPrefix => [$portCode, $xmlPort]) {
        foreach ([5, 6, 7] as $type) {
            $suffix = '_t' . $type;
            $sources[$keyPrefix . $suffix] = [
                'source_id' => 'TWPORT_' . strtoupper($keyPrefix) . '_T' . $type,
                'port_code' => $portCode,
                'xml_port' => $xmlPort,
                'url' => 'https://tpnet.twport.com.tw/IFAWeb/Reports/OpenData/GetOpenData?port=' . $xmlPort . '&type=' . $type,
                'raw_file' => 'twport_' . $keyPrefix . $suffix . '.xml',
                'type' => $type,
            ];
        }
    }

    return $sources;
}

/**
 * 是否為階段 8C-1 新增之 7 港 tpnet 來源（{port}_t5／t6／t7）。
 */
function twport_is_new_source_key(string $sourceKey): bool
{
    return preg_match('/^(?:tpe|txg|hun|suo|apg|put|mzg)_t[567]$/', $sourceKey) === 1;
}

/**
 * 偵測港務 OpenData 回應是否為 WAF／HTML 攔截頁。
 * 不依賴官方誤拼的 Content-Type（application/unkown），只檢查實際內容：
 * - 內容含「疑似有SQL Injection」WAF 字樣
 * - 去除前導空白／BOM 後以 <!doctype html 或 <html 開頭
 *
 * @return string|null 偵測到時回傳可寫入 sync_logs 的錯誤訊息；否則回傳 null
 */
function twport_detect_waf_response(string $body): ?string
{
    if ($body === '') {
        return null;
    }
    $normalized = $body;
    if (str_starts_with($normalized, "\xEF\xBB\xBF")) {
        $normalized = substr($normalized, 3);
    }
    if (!mb_check_encoding($normalized, 'UTF-8')) {
        $normalized = mb_convert_encoding($normalized, 'UTF-8', 'BIG5,UTF-8');
    }
    $trimmed = ltrim($normalized);
    $flat = preg_replace('/\s+/u', ' ', trim($normalized));
    $snippet = mb_substr($flat !== null ? $flat : trim($normalized), 0, 200, 'UTF-8');

    if (strpos($normalized, '疑似有SQL Injection') !== false) {
        return '港務 OpenData API 疑似遭 WAF 攔截（回應內容含「疑似有SQL Injection」字樣，非 XML）：' . $snippet;
    }
    if (preg_match('/^<\s*!\s*doctype\s+html\b/i', $trimmed) === 1 || preg_match('/^<\s*html\b/i', $trimmed) === 1) {
        return '港務 OpenData API 回應為 HTML 頁面（疑似 WAF／驗證／錯誤頁攔截，非 XML）：' . $snippet;
    }
    return null;
}

/**
 * 正規化港務 XML 來源篩選清單（合法代號：8157／16826／16826_in／17017／17018 與 7 港 tpe_t5…mzg_t7）。
 * - null 代表不篩選（執行全部來源）。
 * - 空陣列、空白代號或未支援代號一律拋出 InvalidArgumentException。
 *
 * @param array<int, mixed>|null $onlySources
 * @return array<int, string>|null
 */
function twport_normalize_source_keys(?array $onlySources): ?array
{
    if ($onlySources === null) {
        return null;
    }
    $allowed = array_map('strval', array_keys(twport_xml_sources()));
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
 * 以 cURL 取得單一港務 OpenData XML；保留 SSL 憑證驗證、逾時 20 秒。
 * 加入 Connection: close 與 CURLOPT_FORBID_REUSE 避免連線重用標頭被官方 WAF 誤判。
 * 注意：PHP 8.6 不呼叫已棄用的 curl_close()。
 *
 * @return array{ok:bool, body?:string, error?:string}
 */
function twport_fetch_xml(string $url): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'PHP cURL 擴充未啟用，無法呼叫港務 OpenData API。'];
    }

    $curl = curl_init($url);
    if ($curl === false) {
        return ['ok' => false, 'error' => '無法初始化 cURL 連線。'];
    }

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT => 'PortDbSystem/1.0 (TWPort OpenData XML sync; educational demo)',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FORBID_REUSE => true,
        CURLOPT_HTTPHEADER => ['Accept: application/xml,text/xml,*/*', 'Connection: close'],
    ]);

    $body = curl_exec($curl);
    $errno = curl_errno($curl);
    $curlError = curl_error($curl);
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

    if ($body === false || $errno !== 0) {
        $message = '港務 OpenData 連線失敗（cURL errno ' . $errno . '）：' . $curlError;
        if ($errno === 60) {
            $message .= '；SSL 憑證驗證失敗，請檢查 XAMPP 的 cacert.pem 憑證設定（php.ini 的 curl.cainfo／openssl.cafile 是否指向有效憑證檔）。';
        }
        return ['ok' => false, 'error' => $message];
    }

    $bodyStr = (string) $body;
    $interception = twport_detect_waf_response($bodyStr);
    if ($interception !== null) {
        return ['ok' => false, 'error' => $interception . '（HTTP ' . $httpCode . '）'];
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        $snippet = mb_substr(trim($bodyStr), 0, 200, 'UTF-8');
        return ['ok' => false, 'error' => '港務 OpenData API 回應 HTTP ' . $httpCode . '：' . $snippet];
    }

    if (trim($bodyStr) === '') {
        return ['ok' => false, 'error' => '港務 OpenData API 回應內容為空。'];
    }

    return ['ok' => true, 'body' => $bodyStr];
}

/**
 * 將即時抓取的原始 XML 位元組原子寫入 database/raw/；失敗時不覆蓋既有 raw。
 */
function twport_write_raw_atomic(string $rawFile, string $raw): void
{
    $rawDir = __DIR__ . '/../database/raw';
    if (!is_dir($rawDir) && !@mkdir($rawDir, 0775, true)) {
        throw new RuntimeException('無法建立原始檔目錄：' . $rawDir);
    }
    $safeName = preg_replace('/[^A-Za-z0-9_-]/', '_', $rawFile) ?? 'source';
    $tmpPath = $rawDir . DIRECTORY_SEPARATOR . '.tmp_' . $safeName . '_' . bin2hex(random_bytes(6)) . '.part';
    $targetPath = $rawDir . DIRECTORY_SEPARATOR . $rawFile;
    $bytes = @file_put_contents($tmpPath, $raw, LOCK_EX);
    if ($bytes === false || $bytes !== strlen($raw)) {
        @unlink($tmpPath);
        throw new RuntimeException('寫入暫存原始檔失敗：' . basename($tmpPath));
    }
    if (!@rename($tmpPath, $targetPath)) {
        @unlink($tmpPath);
        throw new RuntimeException('暫存原始檔原子替換失敗：' . basename($tmpPath) . ' → ' . $rawFile);
    }
}

/**
 * 將 BIG5 位元組轉為 UTF-8、正規化 XML 宣告、阻擋 DOCTYPE／ENTITY（XXE 防護）後解析。
 *
 * @return array{ok:bool, encoding?:string, ships?:array<int,array<string,string>>, error?:string}
 */
function twport_decode_and_parse_xml(string $raw, string $label): array
{
    if (trim($raw) === '') {
        return ['ok' => false, 'error' => $label . '：XML 內容為空。'];
    }

    $encoding = 'UTF-8';
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = mb_convert_encoding($raw, 'UTF-8', 'BIG5,UTF-8');
        $encoding = 'BIG5';
    } elseif (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);
    }
    if (trim($raw) === '') {
        return ['ok' => false, 'error' => $label . '：轉碼後 XML 內容為空。'];
    }

    $content = preg_replace('/\bencoding\s*=\s*(["\'])big5\1/i', 'encoding="UTF-8"', $raw);
    if ($content === null) {
        return ['ok' => false, 'error' => $label . '：無法正規化 XML 編碼宣告。'];
    }

    if (preg_match('/<\s*!DOCTYPE/i', $content) || preg_match('/<\s*!ENTITY/i', $content)) {
        return ['ok' => false, 'error' => $label . '：XML 含 DOCTYPE／ENTITY，已依 XXE 防護規則拒絕解析。'];
    }

    $previousUseErrors = libxml_use_internal_errors(true);
    libxml_clear_errors();
    try {
        $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
    } catch (Throwable $e) {
        $xml = false;
    }
    $libxmlErrors = libxml_get_errors();
    libxml_clear_errors();
    libxml_use_internal_errors($previousUseErrors);

    if ($xml === false) {
        $detail = [];
        foreach (array_slice($libxmlErrors, 0, 3) as $libxmlError) {
            $detail[] = trim($libxmlError->message) . '（第 ' . (int) $libxmlError->line . ' 行）';
        }
        return [
            'ok' => false,
            'error' => $label . '：XML 解析失敗' . ($detail !== [] ? '：' . implode('；', $detail) : '。'),
        ];
    }

    if ($xml->getName() !== 'OPEN_DATA') {
        return ['ok' => false, 'error' => $label . '：XML 根節點不是 OPEN_DATA（實際為 ' . $xml->getName() . '）。'];
    }
    if (!isset($xml->SHIPS) || !isset($xml->SHIPS->SHIP)) {
        return ['ok' => false, 'error' => $label . '：XML 缺少 SHIPS/SHIP 資料列。'];
    }

    $fields = [
        'PORT', 'VISA_NO', 'STATUS', 'VESSEL_NO', 'VESSEL_CNAME', 'VESSEL_ENAME',
        'WHARF_CODE', 'WHARF_NAME', 'SIGNAL_DT', 'ETA_DT', 'ETD_DT', 'LEAVE_DT', 'ACT_PORT_DT',
        'SHIP_TYPE', 'SHIP_TYPE_NAME', 'GOAL_ARRIVAL', 'PBG_NO', 'PBG_NAME',
        'BEFORE_PORT', 'NEXT_PORT', 'CALL_SIGN', 'IMO',
    ];
    $ships = [];
    foreach ($xml->SHIPS->SHIP as $shipNode) {
        $ship = [];
        foreach ($fields as $field) {
            $ship[$field] = isset($shipNode->{$field}) ? trim((string) $shipNode->{$field}) : '';
        }
        $ships[] = $ship;
    }
    if ($ships === []) {
        return ['ok' => false, 'error' => $label . '：XML 的 SHIPS/SHIP 沒有資料列。'];
    }

    return ['ok' => true, 'encoding' => $encoding, 'ships' => $ships];
}

/**
 * 解析港務 XML 中文 AM/PM 時間字串為 Y-m-d H:i:s。
 * - 上午 12:xx:xx → 00:xx:xx；下午 12:xx:xx → 12:xx:xx；下午 01:xx:xx → 13:xx:xx
 * - 空白回傳 NULL；無法解析的異常字串回傳 NULL（由呼叫端記錄警告）。
 */
function parse_twport_datetime(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (!preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})\s+(上午|下午)\s+(\d{1,2}):(\d{2}):(\d{2})$/u', $raw, $m)) {
        return null;
    }
    $year = (int) $m[1];
    $month = (int) $m[2];
    $day = (int) $m[3];
    $ampm = $m[4];
    $hour = (int) $m[5];
    $minute = (int) $m[6];
    $second = (int) $m[7];
    if ($year < 1900 || $year > 2100 || !checkdate($month, $day, $year)) {
        return null;
    }
    if ($hour < 1 || $hour > 12 || $minute > 59 || $second > 59) {
        return null;
    }
    if ($ampm === '上午') {
        if ($hour === 12) {
            $hour = 0;
        }
    } else {
        if ($hour !== 12) {
            $hour += 12;
        }
    }
    return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
}

/**
 * STATUS → (move_type, status) 封閉對照表。
 * 依 2026-12-24 實際 XML 盤點值設計；未列於表中的值一律記錄警告並略過。
 *
 * @return array<string, array{move_type:string, status:string}>
 */
function twport_status_map(): array
{
    return [
        '進港' => ['move_type' => 'ARRIVAL', 'status' => 'FORECAST'],
        '移泊' => ['move_type' => 'SHIFT', 'status' => 'FORECAST'],
        '出港' => ['move_type' => 'DEPARTURE', 'status' => 'COMPLETED'],
    ];
}

/**
 * 依來源別取得封閉 STATUS 對照表。
 * - 16826_in（type=6 實際進港／移泊）：進港→ARRIVAL/COMPLETED、移泊→SHIFT/COMPLETED。
 * - 17018（基隆進港預報）：比照 8157 進港預報，進港→ARRIVAL/FORECAST、移泊→SHIFT/FORECAST。
 * - 新增 7 港來源依 type：type=5 進港／移泊預報；type=6 進港／移泊實際完成；type=7 出港實際完成。
 * - 其餘既有來源沿用 twport_status_map()。
 *
 * @return array<string, array{move_type:string, status:string}>
 */
function twport_status_map_for_source(string $sourceKey, int $type = 0): array
{
    if ($sourceKey === '16826_in') {
        return [
            '進港' => ['move_type' => 'ARRIVAL', 'status' => 'COMPLETED'],
            '移泊' => ['move_type' => 'SHIFT', 'status' => 'COMPLETED'],
        ];
    }
    if ($sourceKey === '17018') {
        return [
            '進港' => ['move_type' => 'ARRIVAL', 'status' => 'FORECAST'],
            '移泊' => ['move_type' => 'SHIFT', 'status' => 'FORECAST'],
        ];
    }
    if (twport_is_new_source_key($sourceKey)) {
        if ($type === 5) {
            return [
                '進港' => ['move_type' => 'ARRIVAL', 'status' => 'FORECAST'],
                '移泊' => ['move_type' => 'SHIFT', 'status' => 'FORECAST'],
            ];
        }
        if ($type === 6) {
            return [
                '進港' => ['move_type' => 'ARRIVAL', 'status' => 'COMPLETED'],
                '移泊' => ['move_type' => 'SHIFT', 'status' => 'COMPLETED'],
            ];
        }
        if ($type === 7) {
            return [
                '出港' => ['move_type' => 'DEPARTURE', 'status' => 'COMPLETED'],
            ];
        }
    }
    return twport_status_map();
}

/**
 * IMO 清洗：僅保留 5～10 碼純數字且非全 0，其餘轉 NULL 並標記 invalid。
 *
 * @return array{value:?string, invalid:bool}
 */
function twport_clean_imo(string $raw): array
{
    $value = trim($raw);
    if ($value === '') {
        return ['value' => null, 'invalid' => false];
    }
    if (preg_match('/^\d{5,10}$/', $value) && trim($value, '0') !== '') {
        return ['value' => $value, 'invalid' => false];
    }
    return ['value' => null, 'invalid' => true];
}

/**
 * 安全截斷文字欄位（UTF-8 字元計），空白轉 NULL；超過上限時記錄警告。
 *
 * @param array<int, string> $warnings
 */
function twport_limit_text(string $value, int $maxLength, array &$warnings, string $context, string $field): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $length = mb_strlen($value, 'UTF-8');
    if ($length > $maxLength) {
        $value = mb_substr($value, 0, $maxLength, 'UTF-8');
        $warnings[] = $context . '：' . $field . ' 超過 ' . $maxLength . ' 字元（原 ' . $length . ' 字元），已安全截斷';
    }
    return $value;
}

/**
 * 將 KHH 阿拉伯數字碼頭編號（1～145）轉為 100783／berths 使用之中文碼頭代碼。
 * 例：1→一號、21→二十一號、79→七十九號、105→一０五號（全形數字風格）。
 */
function twport_zh_berth_code(int $number): ?string
{
    if ($number < 1 || $number > 145) {
        return null;
    }
    $digits = ['零', '一', '二', '三', '四', '五', '六', '七', '八', '九'];
    if ($number < 10) {
        return $digits[$number] . '號';
    }
    if ($number < 100) {
        $tens = intdiv($number, 10);
        $ones = $number % 10;
        $prefix = $tens === 1 ? '' : $digits[$tens];
        return $prefix . '十' . ($ones > 0 ? $digits[$ones] : '') . '號';
    }
    $fullWidthDigits = ['０', '一', '二', '三', '四', '五', '六', '七', '八', '九'];
    $numberStr = (string) $number;
    $out = '';
    for ($i = 0, $len = strlen($numberStr); $i < $len; $i++) {
        $out .= $fullWidthDigits[(int) $numberStr[$i]];
    }
    return $out . '號';
}

/**
 * 整數轉中文數字（1～99，用於花蓮港「一號碼頭」～「二十五號碼頭」）。
 */
function twport_zh_number(int $number): ?string
{
    if ($number < 1 || $number > 99) {
        return null;
    }
    $digits = ['零', '一', '二', '三', '四', '五', '六', '七', '八', '九'];
    if ($number < 10) {
        return $digits[$number];
    }
    $tens = intdiv($number, 10);
    $ones = $number % 10;
    $prefix = $tens === 1 ? '' : $digits[$tens];
    return $prefix . '十' . ($ones > 0 ? $digits[$ones] : '');
}

/**
 * 碼頭名稱保守正規化：全形轉半形、去空白、統一同為半形 # 與大寫。
 */
function twport_normalize_berth_label(string $value): string
{
    $v = trim($value);
    if ($v === '') {
        return '';
    }
    $map = [
        '＃' => '#', '　' => '', ' ' => '', "\t" => '', "\n" => '', "\r" => '',
        '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4',
        '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9',
        'Ａ' => 'A', 'Ｂ' => 'B', 'Ｃ' => 'C', 'Ｄ' => 'D', 'Ｅ' => 'E',
        'Ｆ' => 'F', 'Ｇ' => 'G', 'Ｈ' => 'H', 'Ｉ' => 'I', 'Ｊ' => 'J',
        'Ｋ' => 'K', 'Ｌ' => 'L', 'Ｍ' => 'M', 'Ｎ' => 'N', 'Ｏ' => 'O',
        'Ｐ' => 'P', 'Ｑ' => 'Q', 'Ｒ' => 'R', 'Ｓ' => 'S', 'Ｔ' => 'T',
        'Ｕ' => 'U', 'Ｖ' => 'V', 'Ｗ' => 'W', 'Ｘ' => 'X', 'Ｙ' => 'Y', 'Ｚ' => 'Z',
        'ａ' => 'a', 'ｂ' => 'b', 'ｃ' => 'c', 'ｄ' => 'd', 'ｅ' => 'e',
        'ｆ' => 'f', 'ｇ' => 'g', 'ｈ' => 'h', 'ｉ' => 'i', 'ｊ' => 'j',
        'ｋ' => 'k', 'ｌ' => 'l', 'ｍ' => 'm', 'ｎ' => 'n', 'ｏ' => 'o',
        'ｐ' => 'p', 'ｑ' => 'q', 'ｒ' => 'r', 'ｓ' => 's', 'ｔ' => 't',
        'ｕ' => 'u', 'ｖ' => 'v', 'ｗ' => 'w', 'ｘ' => 'x', 'ｙ' => 'y', 'ｚ' => 'z',
    ];
    $v = strtr($v, $map);
    return strtoupper($v);
}

/**
 * 可審計、寧嚴勿寬的碼頭比對（限同 port_id）。
 * 規則：完全符合；KHH「#N(號)碼頭」轉中文碼唯一命中；KHH「S{n}貨櫃碼頭」正規化 S{n}碼頭唯一命中；
 * KEL「東08／西06／西12B」正規化為 73218 官方碼「東岸區#8／西岸區#6／西岸區#12B」唯一命中。
 * TXG／HUN（階段 8C-1）：以 8133／67140 官方碼為準，僅做保守正規化（去空白／全形轉半形／
 * HUN 阿拉伯數字轉中文「N號碼頭」）且必須唯一命中。
 * 其餘港口（TPE／SUO／APG／PUT／MZG）與水域、浮筒、修造船廠、KEL 既有示範碼頭 KEL-01～06 等，
 * 一律不回傳命中（berth_id = NULL）。
 *
 * @param array<int, array<int, array{id:int, code:string, name:string}>> $berthsByPort
 * @return array{berth_id:?int, rule:string}
 */
function twport_match_berth(
    array $berthsByPort,
    int $portId,
    string $portCode,
    string $wharfCode,
    string $wharfName
): array {
    $name = trim($wharfName);
    $berths = $berthsByPort[$portId] ?? [];
    if ($name === '' && trim($wharfCode) === '') {
        return ['berth_id' => null, 'rule' => '空白碼頭名稱'];
    }
    if (!in_array($portCode, ['KHH', 'KEL', 'TXG', 'HUN'], true)) {
        return ['berth_id' => null, 'rule' => '此港口不進行碼頭比對'];
    }

    if ($name !== '') {
        $exactHits = [];
        foreach ($berths as $berth) {
            if ($berth['code'] === $name || $berth['name'] === $name) {
                $exactHits[] = $berth;
            }
        }
        if (count($exactHits) === 1) {
            return ['berth_id' => (int) $exactHits[0]['id'], 'rule' => '完全符合'];
        }
        if (count($exactHits) > 1) {
            return ['berth_id' => null, 'rule' => '完全符合但多筆命中，不猜測'];
        }
    }

    if ($portCode === 'KHH' && $name !== '') {
        if (preg_match('/^#(\d+)(?:號)?碼頭$/u', $name, $m)) {
            $number = (int) $m[1];
            $candidate = twport_zh_berth_code($number);
            if ($candidate !== null) {
                $hits = [];
                foreach ($berths as $berth) {
                    if ($berth['code'] === $candidate) {
                        $hits[] = $berth;
                    }
                }
                if (count($hits) === 1) {
                    return ['berth_id' => (int) $hits[0]['id'], 'rule' => 'KHH #' . $number . '→' . $candidate];
                }
            }
            return ['berth_id' => null, 'rule' => 'KHH #' . $number . ' 無唯一中文碼命中'];
        }
        if (preg_match('/^(S\d+)貨櫃碼頭$/u', $name, $m)) {
            $candidate = $m[1] . '碼頭';
            $hits = [];
            foreach ($berths as $berth) {
                if ($berth['code'] === $candidate) {
                    $hits[] = $berth;
                }
            }
            if (count($hits) === 1) {
                return ['berth_id' => (int) $hits[0]['id'], 'rule' => 'S 碼頭正規化→' . $candidate];
            }
            return ['berth_id' => null, 'rule' => 'S 碼頭無命中 ' . $candidate];
        }
    }

    if ($portCode === 'KEL' && $name !== '') {
        if (preg_match('/^(東|西)(\d+)([A-Za-z]?)$/u', $name, $m) === 1) {
            $number = ltrim($m[2], '0');
            if ($number === '') {
                $number = '0';
            }
            $suffix = strtoupper($m[3]);
            $candidate = ($m[1] === '東' ? '東岸區' : '西岸區') . '#' . $number . $suffix;
            $hits = [];
            foreach ($berths as $berth) {
                if ($berth['code'] === $candidate || $berth['name'] === $candidate) {
                    $hits[] = $berth;
                }
            }
            if (count($hits) === 1) {
                return ['berth_id' => (int) $hits[0]['id'], 'rule' => 'KEL ' . $name . '→' . $candidate];
            }
            if (count($hits) > 1) {
                return ['berth_id' => null, 'rule' => 'KEL ' . $name . '→' . $candidate . ' 多筆命中，不猜測'];
            }
            return ['berth_id' => null, 'rule' => 'KEL ' . $name . '→' . $candidate . ' 無命中'];
        }
    }

    if ($portCode === 'TXG' && $name !== '') {
        $normalized = twport_normalize_berth_label($name);
        if ($normalized !== '') {
            $hits = [];
            foreach ($berths as $berth) {
                if (twport_normalize_berth_label($berth['code']) === $normalized
                    || twport_normalize_berth_label($berth['name']) === $normalized) {
                    $hits[] = $berth;
                }
            }
            if (count($hits) === 1) {
                return ['berth_id' => (int) $hits[0]['id'], 'rule' => 'TXG 正規化唯一命中→' . $hits[0]['code']];
            }
            if (count($hits) > 1) {
                return ['berth_id' => null, 'rule' => 'TXG 正規化多筆命中，不猜測'];
            }

            // 保守對照 8133 官方碼：只接受「N號碼頭／NA號碼頭／西N碼頭」結尾精準對應且唯一命中。
            $suffixPattern = null;
            if (preg_match('/^#?(\d+)([A-Z]?)號碼頭$/u', $normalized, $m) === 1) {
                $suffixPattern = '/#' . (int) $m[1] . preg_quote($m[2], '/') . '$/u';
            } elseif (preg_match('/^西([一二三四五六七八九十]+)號?碼頭$/u', $normalized, $m) === 1) {
                $suffixPattern = '/西' . preg_quote($m[1], '/') . '$/u';
            }
            if ($suffixPattern !== null) {
                $hits = [];
                foreach ($berths as $berth) {
                    $codeNorm = twport_normalize_berth_label($berth['code']);
                    if ($codeNorm !== '' && preg_match($suffixPattern, $codeNorm) === 1) {
                        $hits[] = $berth;
                    }
                }
                if (count($hits) === 1) {
                    return ['berth_id' => (int) $hits[0]['id'], 'rule' => 'TXG 碼尾正規化唯一命中→' . $hits[0]['code']];
                }
                if (count($hits) > 1) {
                    return ['berth_id' => null, 'rule' => 'TXG 碼尾正規化多筆命中，不猜測'];
                }
            }
        }
        return ['berth_id' => null, 'rule' => 'TXG 無精準命中'];
    }

    if ($portCode === 'HUN' && $name !== '') {
        $normalized = twport_normalize_berth_label($name);
        $candidates = [];
        if ($normalized !== '') {
            $candidates[] = $normalized;
        }
        if (preg_match('/^#?(\d{1,2})號?碼頭$/u', $normalized, $m) === 1) {
            $zh = twport_zh_number((int) $m[1]);
            if ($zh !== null) {
                $candidates[] = twport_normalize_berth_label($zh . '號碼頭');
            }
        }
        $candidates = array_values(array_unique(array_filter($candidates, static fn (string $v): bool => $v !== '')));
        foreach ($candidates as $candidate) {
            $hits = [];
            foreach ($berths as $berth) {
                if (twport_normalize_berth_label($berth['code']) === $candidate
                    || twport_normalize_berth_label($berth['name']) === $candidate) {
                    $hits[] = $berth;
                }
            }
            if (count($hits) === 1) {
                return ['berth_id' => (int) $hits[0]['id'], 'rule' => 'HUN 正規化唯一命中→' . $hits[0]['code']];
            }
            if (count($hits) > 1) {
                return ['berth_id' => null, 'rule' => 'HUN 正規化多筆命中，不猜測'];
            }
        }
        return ['berth_id' => null, 'rule' => 'HUN 無精準命中'];
    }

    return ['berth_id' => null, 'rule' => '無精準命中'];
}

/**
 * 綁定可為 NULL 的值。
 */
function twport_bind(PDOStatement $stmt, string $param, mixed $value, string $kind = 'str'): void
{
    if ($value === null) {
        $stmt->bindValue($param, null, PDO::PARAM_NULL);
    } elseif ($kind === 'int') {
        $stmt->bindValue($param, (int) $value, PDO::PARAM_INT);
    } else {
        $stmt->bindValue($param, (string) $value, PDO::PARAM_STR);
    }
}

/**
 * 將單一來源的 XML 資料列轉為清洗後的船舶與動態資料（不寫入 DB）。
 *
 * @param array<int, array<string, string>> $ships
 * @param array{source_id:string, port_code:string, xml_port:string, url:string, raw_file:string} $sourceDef
 * @param array<string, int> $portMap
 * @param array<int, array<int, array{id:int, code:string, name:string}>> $berthsByPort
 * @return array<string, mixed>
 */
function twport_prepare_source(array $ships, array $sourceDef, string $sourceKey, array $portMap, array $berthsByPort): array
{
    $portCode = $sourceDef['port_code'];
    $xmlPort = $sourceDef['xml_port'];
    if (!isset($portMap[$portCode])) {
        return ['ok' => false, 'error' => '資料庫 ports 找不到港口代碼 ' . $portCode . '。'];
    }
    $portId = (int) $portMap[$portCode];
    $sourceType = (int) ($sourceDef['type'] ?? 0);
    $statusMap = twport_status_map_for_source($sourceKey, $sourceType);
    $warnings = [];
    $unmatchedWharfs = [];
    $rows = [];
    $skipped = 0;
    $matched = 0;
    $unmatched = 0;
    $invalidImoCount = 0;
    $rowNumber = 0;

    foreach ($ships as $ship) {
        $rowNumber++;
        $context = $sourceKey . ' 第 ' . $rowNumber . ' 筆（VISA ' . ($ship['VISA_NO'] ?? '') . '）';
        $statusRaw = trim((string) ($ship['STATUS'] ?? ''));
        if (!isset($statusMap[$statusRaw])) {
            $warnings[] = $context . '：未知 STATUS「' . $statusRaw . '」，已略過此筆（不猜測對應）';
            $skipped++;
            continue;
        }
        $moveType = $statusMap[$statusRaw]['move_type'];
        $movementStatus = $statusMap[$statusRaw]['status'];

        $timeFields = ['SIGNAL_DT', 'ETA_DT', 'ETD_DT', 'LEAVE_DT', 'ACT_PORT_DT'];
        $parsedTimes = [];
        foreach ($timeFields as $field) {
            $rawTime = trim((string) ($ship[$field] ?? ''));
            $parsedTimes[$field] = parse_twport_datetime($rawTime);
            if ($rawTime !== '' && $parsedTimes[$field] === null) {
                $warnings[] = $context . '：時間欄位 ' . $field . ' 格式異常「' . $rawTime . '」，已視為 NULL';
            }
        }

        if ($sourceKey === '16826_in' || (twport_is_new_source_key($sourceKey) && $sourceType === 6)) {
            $scheduledTime = $parsedTimes['ETA_DT'];
            $actualTime = $parsedTimes['ACT_PORT_DT'];
        } elseif ($moveType === 'DEPARTURE') {
            $scheduledTime = $parsedTimes['ETD_DT'] ?? $parsedTimes['ETA_DT'];
            $actualTime = $parsedTimes['LEAVE_DT'] ?? $parsedTimes['SIGNAL_DT'] ?? $parsedTimes['ACT_PORT_DT'];
        } else {
            $scheduledTime = $parsedTimes['ETA_DT'] ?? $parsedTimes['ETD_DT'];
            $actualTime = $parsedTimes['ACT_PORT_DT'] ?? $parsedTimes['SIGNAL_DT'];
        }
        $delayMinutes = null;
        if ($scheduledTime !== null && $actualTime !== null) {
            $scheduledTs = strtotime($scheduledTime);
            $actualTs = strtotime($actualTime);
            if ($scheduledTs !== false && $actualTs !== false) {
                $delayMinutes = (int) round(($actualTs - $scheduledTs) / 60);
            }
        }

        $cname = trim((string) ($ship['VESSEL_CNAME'] ?? ''));
        $ename = trim((string) ($ship['VESSEL_ENAME'] ?? ''));
        $nameRaw = $cname !== '' ? $cname : $ename;
        if ($nameRaw === '') {
            $warnings[] = $context . '：VESSEL_CNAME 與 VESSEL_ENAME 皆為空，已略過此筆';
            $skipped++;
            continue;
        }
        $vesselName = twport_limit_text($nameRaw, 128, $warnings, $context, 'vessel_name');
        if ($vesselName === null) {
            $warnings[] = $context . '：vessel_name 清洗後為空，已略過此筆';
            $skipped++;
            continue;
        }
        $callSign = twport_limit_text((string) ($ship['CALL_SIGN'] ?? ''), 20, $warnings, $context, 'call_sign');
        $vesselType = twport_limit_text((string) ($ship['SHIP_TYPE_NAME'] ?? ''), 64, $warnings, $context, 'vessel_type');
        $agentName = twport_limit_text((string) ($ship['PBG_NAME'] ?? ''), 128, $warnings, $context, 'agent_name');

        $imoClean = twport_clean_imo((string) ($ship['IMO'] ?? ''));
        if ($imoClean['invalid']) {
            $invalidImoCount++;
        }

        $prevNextRaw = $moveType === 'DEPARTURE'
            ? (string) ($ship['NEXT_PORT'] ?? '')
            : (string) ($ship['BEFORE_PORT'] ?? '');
        $prevNextPort = twport_limit_text($prevNextRaw, 128, $warnings, $context, 'prev_next_port');

        $wharfCode = trim((string) ($ship['WHARF_CODE'] ?? ''));
        $wharfName = trim((string) ($ship['WHARF_NAME'] ?? ''));
        $berthMatch = twport_match_berth($berthsByPort, $portId, $xmlPort, $wharfCode, $wharfName);
        if ($berthMatch['berth_id'] !== null) {
            $matched++;
        } else {
            $unmatched++;
            $wharfKey = $wharfName !== '' ? $wharfName : $wharfCode;
            $unmatchedWharfs[$wharfKey] = ($unmatchedWharfs[$wharfKey] ?? 0) + 1;
        }

        $visaNo = trim((string) ($ship['VISA_NO'] ?? ''));
        $portTag = trim((string) ($ship['PORT'] ?? ''));
        if ($portTag === '') {
            $portTag = $xmlPort;
        }
        $vesselNo = trim((string) ($ship['VESSEL_NO'] ?? ''));
        if ($visaNo === '') {
            $warnings[] = $context . '：VISA_NO 為空，movement_key 改用 VESSEL_NO 與時間組成';
            $visaPart = 'V' . ($vesselNo !== '' ? $vesselNo : 'NA');
        } else {
            $visaPart = $visaNo;
        }
        $keyPrefix = 'TWPORT';
        if ($sourceKey === '16826_in') {
            $keyPrefix = 'TWPORT_16826_IN';
        } elseif ($sourceKey === '17018') {
            $keyPrefix = 'TWPORT_17018';
        } elseif (twport_is_new_source_key($sourceKey)) {
            $keyPrefix = $sourceDef['source_id'];
        }
        $baseKey = $keyPrefix . ':' . $portTag . ':' . $moveType . ':' . $visaPart;

        $rows[] = [
            'row_no' => $rowNumber,
            'visa_no' => $visaNo,
            'vessel_no' => $vesselNo,
            'port_id' => $portId,
            'port_code' => $portCode,
            'port_tag' => $portTag,
            'imo_no' => $imoClean['value'],
            'call_sign' => $callSign,
            'vessel_name' => $vesselName,
            'vessel_type' => $vesselType,
            'agent_name' => $agentName,
            'berth_id' => $berthMatch['berth_id'],
            'berth_rule' => $berthMatch['rule'],
            'wharf_code' => $wharfCode,
            'wharf_name' => $wharfName,
            'base_key' => $baseKey,
            'movement_key' => $baseKey,
            'move_type' => $moveType,
            'status' => $movementStatus,
            'scheduled_time' => $scheduledTime,
            'actual_time' => $actualTime,
            'delay_minutes' => $delayMinutes,
            'prev_next_port' => $prevNextPort,
            'data_source' => $sourceDef['source_id'],
        ];
    }

    // 同檔重複 base key 時，以 scheduled_time＋WHARF_CODE 區隔，確保跨次同步仍具決定性與冪等。
    $baseCounts = [];
    foreach ($rows as $row) {
        $baseCounts[$row['base_key']] = ($baseCounts[$row['base_key']] ?? 0) + 1;
    }
    $disambiguated = 0;
    $usedKeys = [];
    foreach ($rows as $idx => $row) {
        $key = $row['base_key'];
        if (($baseCounts[$row['base_key']] ?? 0) > 1) {
            $disambiguated++;
            $timePart = $row['scheduled_time'] !== null
                ? date('YmdHis', (int) strtotime($row['scheduled_time']))
                : 'NA';
            $key = $row['base_key'] . ':' . $timePart . ':' . $row['wharf_code'];
        }
        if (isset($usedKeys[$key])) {
            $key .= ':' . $row['vessel_no'] . ':' . $row['row_no'];
        }
        if (strlen($key) > 128) {
            $key = substr($row['base_key'], 0, 95) . ':' . substr(hash('sha256', $key), 0, 32);
            $warnings[] = $sourceKey . ' 第 ' . $row['row_no'] . ' 筆：movement_key 超過 128 字元，已改以雜湊濃縮';
        }
        $usedKeys[$key] = true;
        $rows[$idx]['movement_key'] = $key;
    }

    if ($invalidImoCount > 0) {
        $warnings[] = $sourceKey . '：IMO 非 5～10 碼純數字或全 0 共 ' . $invalidImoCount . ' 筆，已存 NULL';
    }

    $unmatchedSorted = $unmatchedWharfs;
    arsort($unmatchedSorted);

    return [
        'ok' => true,
        'port_id' => $portId,
        'port_code' => $portCode,
        'rows' => $rows,
        'total_ships' => count($ships),
        'skipped' => $skipped,
        'berth_matched' => $matched,
        'berth_unmatched' => $unmatched,
        'unmatched_wharfs' => $unmatchedSorted,
        'invalid_imo' => $invalidImoCount,
        'disambiguated' => $disambiguated,
        'warnings' => $warnings,
    ];
}

/**
 * 判斷 XML 是否僅含 1 筆全空 SHIP（港務 OpenData 對尚無資料端點回傳的 EMPTY_PLACEHOLDER）。
 *
 * @param array<int, array<string, string>> $ships
 */
function twport_is_empty_placeholder(array $ships): bool
{
    if (count($ships) !== 1) {
        return false;
    }
    foreach ($ships[0] as $value) {
        if (trim((string) $value) !== '') {
            return false;
        }
    }
    return true;
}

/**
 * 同步港務動態 XML（既有雙港 5 來源＋階段 8C-1 新增 7 港 × type 5／6／7 共 21 來源）至
 * vessels 與 vessel_movements（冪等 Upsert）。
 * - $mode = 'local'：讀取 database/raw/ 各來源 XML。
 * - $mode = 'live'：以 cURL 即時抓取官方 API（保留 SSL 驗證），成功後原子更新 raw；
 *   單一全空 placeholder 視為 EMPTY_PLACEHOLDER 成功 0 筆，不寫 raw、不寫 DB。
 * - $dryRun = true：只讀解析與試算，不寫入 DB 與 sync_logs。
 * - $onlySources = null：執行全部來源；陣列可只篩選指定合法代號（8157／16826／16826_in／17017／17018，
 *   以及 tpe_t5…mzg_t7 共 21 個新來源代號）。
 * 單一來源失敗不影響其他來源，失敗來源記錄 sync_logs FAILED，且不刪除／覆蓋既有資料。
 *
 * @param array<int, mixed>|null $onlySources
 * @return array<string, mixed>
 */
function sync_twport_xml(PDO $pdo, string $mode = 'live', bool $dryRun = false, ?array $onlySources = null): array
{
    $mode = strtolower(trim($mode));
    if (!in_array($mode, ['local', 'live'], true)) {
        return [
            'ok' => false,
            'status' => 'FAILED',
            'records_processed' => 0,
            'error_message' => '不支援的同步模式，僅接受 local 或 live。',
            'sources' => [],
        ];
    }

    $allSources = twport_xml_sources();
    $normalizedOnlySources = twport_normalize_source_keys($onlySources);
    if ($normalizedOnlySources === null) {
        $sources = $allSources;
    } else {
        $sources = [];
        foreach ($normalizedOnlySources as $sourceKey) {
            $sources[$sourceKey] = $allSources[$sourceKey];
        }
    }
    $modeLabel = strtoupper($mode);

    $portMap = [];
    $berthsByPort = [];
    try {
        $stmt = $pdo->prepare('SELECT id, port_code FROM ports');
        $stmt->execute();
        foreach ($stmt->fetchAll() as $portRow) {
            $portMap[(string) $portRow['port_code']] = (int) $portRow['id'];
        }
        $stmt = $pdo->prepare('SELECT id, port_id, berth_code, berth_name FROM berths');
        $stmt->execute();
        foreach ($stmt->fetchAll() as $berthRow) {
            $pid = (int) $berthRow['port_id'];
            $berthsByPort[$pid][] = [
                'id' => (int) $berthRow['id'],
                'code' => (string) $berthRow['berth_code'],
                'name' => (string) $berthRow['berth_name'],
            ];
        }
    } catch (Throwable $e) {
        error_log('[port-db-system] 港務動態同步預載港口／碼頭失敗：' . $e->getMessage());
        return [
            'ok' => false,
            'status' => 'FAILED',
            'records_processed' => 0,
            'error_message' => '讀取港口或碼頭清單失敗，未寫入任何資料：' . $e->getMessage(),
            'sources' => [],
        ];
    }

    $previewImos = [];
    $previewNameCalls = [];
    $previewMovementKeys = [];
    $previewMovementStmt = null;
    if ($dryRun) {
        try {
            $stmt = $pdo->prepare('SELECT id, imo_no, vessel_name, call_sign FROM vessels');
            $stmt->execute();
            foreach ($stmt->fetchAll() as $v) {
                $vid = (int) $v['id'];
                if ($v['imo_no'] !== null && $v['imo_no'] !== '') {
                    $previewImos[(string) $v['imo_no']] = $vid;
                }
                $previewNameCalls[(string) $v['vessel_name'] . "\0" . (string) ($v['call_sign'] ?? '')] = $vid;
            }
            $stmt = $pdo->prepare('SELECT movement_key FROM vessel_movements');
            $stmt->execute();
            foreach ($stmt->fetchAll() as $m) {
                $previewMovementKeys[(string) $m['movement_key']] = true;
            }
            $previewMovementStmt = $pdo->prepare('SELECT 1 FROM vessel_movements WHERE movement_key = :movement_key LIMIT 1');
        } catch (Throwable $e) {
            error_log('[port-db-system] 港務動態乾跑預載失敗：' . $e->getMessage());
            return [
                'ok' => false,
                'status' => 'FAILED',
                'records_processed' => 0,
                'error_message' => '乾跑預載既有資料失敗：' . $e->getMessage(),
                'sources' => [],
            ];
        }
    }

    $sourceResults = [];
    $aggregateRecords = 0;
    $aggregateStatuses = [];
    $previewTempVesselId = -1;

    foreach ($sources as $sourceKeyRaw => $sourceDef) {
        $sourceKey = (string) $sourceKeyRaw;
        $sourceStartedAt = date('Y-m-d H:i:s');
        $sourceName = $sourceDef['source_id'] . '_' . $modeLabel;
        $result = [
            'key' => $sourceKey,
            'source_id' => $sourceDef['source_id'],
            'source_name' => $sourceName,
            'mode' => $mode,
            'port_code' => $sourceDef['port_code'],
            'status' => 'FAILED',
            'records_processed' => 0,
            'encoding_detected' => null,
            'error_message' => null,
            'summary' => '',
            'vessel_inserted' => 0,
            'vessel_updated' => 0,
            'movement_inserted' => 0,
            'movement_updated' => 0,
            'berth_matched' => 0,
            'berth_unmatched' => 0,
            'skipped' => 0,
            'invalid_imo' => 0,
            'disambiguated' => 0,
            'warnings' => [],
            'unmatched_wharfs' => [],
            'rows' => [],
        ];

        $failSource = static function (string $message) use (
            &$result,
            &$sourceResults,
            $pdo,
            $dryRun,
            $sourceName,
            $sourceStartedAt
        ): void {
            $result['status'] = 'FAILED';
            $result['records_processed'] = 0;
            $result['error_message'] = $message;
            $result['summary'] = $message;
            if (!$dryRun) {
                sync_log_write($pdo, $sourceName, 'FAILED', 0, $result['encoding_detected'], $message, $sourceStartedAt);
            }
            $sourceResults[] = $result;
        };

        if ($mode === 'local') {
            $filePath = __DIR__ . '/../database/raw/' . $sourceDef['raw_file'];
            if (!is_file($filePath) || !is_readable($filePath)) {
                $failSource('找不到本機原始檔：database/raw/' . $sourceDef['raw_file']);
                continue;
            }
            $raw = file_get_contents($filePath);
            if ($raw === false) {
                $failSource('讀取本機原始檔失敗：database/raw/' . $sourceDef['raw_file']);
                continue;
            }
        } else {
            $fetch = twport_fetch_xml($sourceDef['url']);
            // 節制政府端請求：即時來源每次抓取後間隔 250ms。
            usleep(250000);
            if (!$fetch['ok']) {
                $failSource((string) ($fetch['error'] ?? '港務 OpenData API 抓取失敗'));
                continue;
            }
            $raw = (string) $fetch['body'];
        }

        $parsed = twport_decode_and_parse_xml($raw, $sourceName);
        if (!$parsed['ok']) {
            $failSource((string) ($parsed['error'] ?? 'XML 解析失敗'));
            continue;
        }
        $result['encoding_detected'] = $parsed['encoding'];

        // 新增 7 港來源若僅回傳 1 筆全空 SHIP，視為 EMPTY_PLACEHOLDER：SUCCESS 0 筆，不寫 raw、不寫 DB。
        if (twport_is_new_source_key($sourceKey) && twport_is_empty_placeholder($parsed['ships'])) {
            $placeholderSummary = '來源=' . $sourceDef['source_id']
                . '；端點僅回傳 1 筆全空 SHIP（EMPTY_PLACEHOLDER），視為成功 0 筆；'
                . '未寫入 vessel_movements、未覆蓋 raw；港口=' . $sourceDef['port_code'];
            $result['status'] = 'SUCCESS';
            $result['records_processed'] = 0;
            $result['summary'] = $placeholderSummary;
            $result['error_message'] = $placeholderSummary;
            if (!$dryRun) {
                sync_log_write(
                    $pdo,
                    $sourceName,
                    'SUCCESS',
                    0,
                    $result['encoding_detected'] !== null ? (string) $result['encoding_detected'] : null,
                    $placeholderSummary,
                    $sourceStartedAt
                );
            }
            $sourceResults[] = $result;
            continue;
        }

        $prepared = twport_prepare_source($parsed['ships'], $sourceDef, $sourceKey, $portMap, $berthsByPort);
        if (!$prepared['ok']) {
            $failSource((string) ($prepared['error'] ?? 'XML 資料轉換失敗'));
            continue;
        }

        $result['berth_matched'] = (int) $prepared['berth_matched'];
        $result['berth_unmatched'] = (int) $prepared['berth_unmatched'];
        $result['skipped'] = (int) $prepared['skipped'];
        $result['invalid_imo'] = (int) $prepared['invalid_imo'];
        $result['disambiguated'] = (int) $prepared['disambiguated'];
        $result['warnings'] = $prepared['warnings'];
        $result['unmatched_wharfs'] = $prepared['unmatched_wharfs'];
        $result['rows'] = $prepared['rows'];

        if ($dryRun) {
            $vesselSeen = [];
            $movementInserted = 0;
            $movementUpdated = 0;
            $vesselInserted = 0;
            $vesselUpdated = 0;
            foreach ($prepared['rows'] as $row) {
                if ($row['imo_no'] !== null) {
                    $identity = 'IMO:' . $row['imo_no'];
                    $exists = isset($previewImos[$row['imo_no']]);
                } else {
                    $identity = 'NC:' . $row['vessel_name'] . "\0" . (string) ($row['call_sign'] ?? '');
                    $exists = isset($previewNameCalls[$row['vessel_name'] . "\0" . (string) ($row['call_sign'] ?? '')]);
                }
                if (!isset($vesselSeen[$identity])) {
                    $vesselSeen[$identity] = true;
                    if ($exists) {
                        $vesselUpdated++;
                    } else {
                        $vesselInserted++;
                        if ($row['imo_no'] !== null) {
                            $previewImos[$row['imo_no']] = $previewTempVesselId--;
                        } else {
                            $previewNameCalls[$row['vessel_name'] . "\0" . (string) ($row['call_sign'] ?? '')] = $previewTempVesselId--;
                        }
                    }
                }
                $movementExists = isset($previewMovementKeys[$row['movement_key']]);
                if (!$movementExists && $previewMovementStmt !== null) {
                    $previewMovementStmt->bindValue(':movement_key', $row['movement_key'], PDO::PARAM_STR);
                    $previewMovementStmt->execute();
                    $dbHit = $previewMovementStmt->fetchColumn();
                    $previewMovementStmt->closeCursor();
                    $movementExists = $dbHit !== false;
                }
                if ($movementExists) {
                    $movementUpdated++;
                } else {
                    $movementInserted++;
                    $previewMovementKeys[$row['movement_key']] = true;
                }
            }
            $result['vessel_inserted'] = $vesselInserted;
            $result['vessel_updated'] = $vesselUpdated;
            $result['movement_inserted'] = $movementInserted;
            $result['movement_updated'] = $movementUpdated;
            $result['records_processed'] = count($prepared['rows']);
            if (count($prepared['rows']) === 0) {
                $result['status'] = 'FAILED';
            } elseif ($prepared['skipped'] > 0) {
                $result['status'] = 'PARTIAL';
            } else {
                $result['status'] = 'SUCCESS';
            }
        } else {
            try {
                $pdo->beginTransaction();

                $selVesselImo = $pdo->prepare('SELECT id FROM vessels WHERE imo_no = :imo_no LIMIT 1');
                $selVesselNameCall = $pdo->prepare(
                    'SELECT id FROM vessels WHERE vessel_name = :vessel_name AND (call_sign <=> :call_sign) LIMIT 1'
                );
                $insVessel = $pdo->prepare(
                    'INSERT INTO vessels
                        (imo_no, call_sign, vessel_name, vessel_type, flag_country, length_m, draft_m, gross_tonnage, agent_name)
                     VALUES
                        (:imo_no, :call_sign, :vessel_name, :vessel_type, NULL, NULL, NULL, NULL, :agent_name)'
                );
                $updVessel = $pdo->prepare(
                    'UPDATE vessels
                        SET vessel_name = :vessel_name,
                            call_sign = COALESCE(:call_sign, call_sign),
                            vessel_type = COALESCE(:vessel_type, vessel_type),
                            agent_name = COALESCE(:agent_name, agent_name)
                      WHERE id = :id'
                );
                $checkMovement = $pdo->prepare('SELECT id FROM vessel_movements WHERE movement_key = :movement_key LIMIT 1');
                $upsertMovement = $pdo->prepare(
                    'INSERT INTO vessel_movements
                        (movement_key, port_id, vessel_id, berth_id, move_type, prev_next_port,
                         scheduled_time, actual_time, delay_minutes, status, data_source, synced_at)
                     VALUES
                        (:movement_key, :port_id, :vessel_id, :berth_id, :move_type, :prev_next_port,
                         :scheduled_time, :actual_time, :delay_minutes, :status, :data_source, NOW())
                     ON DUPLICATE KEY UPDATE
                        port_id = VALUES(port_id),
                        vessel_id = VALUES(vessel_id),
                        berth_id = VALUES(berth_id),
                        move_type = VALUES(move_type),
                        prev_next_port = VALUES(prev_next_port),
                        scheduled_time = VALUES(scheduled_time),
                        actual_time = VALUES(actual_time),
                        delay_minutes = VALUES(delay_minutes),
                        status = VALUES(status),
                        data_source = VALUES(data_source),
                        synced_at = NOW()'
                );

                $vesselCache = [];
                $vesselInserted = 0;
                $vesselUpdated = 0;
                $movementInserted = 0;
                $movementUpdated = 0;

                foreach ($prepared['rows'] as $row) {
                    $vesselIdentity = $row['imo_no'] !== null
                        ? 'IMO:' . $row['imo_no']
                        : 'NC:' . $row['vessel_name'] . "\0" . (string) ($row['call_sign'] ?? '');

                    if (!isset($vesselCache[$vesselIdentity])) {
                        $vesselId = false;
                        if ($row['imo_no'] !== null) {
                            $selVesselImo->bindValue(':imo_no', $row['imo_no'], PDO::PARAM_STR);
                            $selVesselImo->execute();
                            $vesselId = $selVesselImo->fetchColumn();
                            $selVesselImo->closeCursor();
                        } else {
                            $selVesselNameCall->bindValue(':vessel_name', $row['vessel_name'], PDO::PARAM_STR);
                            twport_bind($selVesselNameCall, ':call_sign', $row['call_sign']);
                            $selVesselNameCall->execute();
                            $vesselId = $selVesselNameCall->fetchColumn();
                            $selVesselNameCall->closeCursor();
                        }

                        if ($vesselId === false) {
                            twport_bind($insVessel, ':imo_no', $row['imo_no']);
                            twport_bind($insVessel, ':call_sign', $row['call_sign']);
                            $insVessel->bindValue(':vessel_name', $row['vessel_name'], PDO::PARAM_STR);
                            twport_bind($insVessel, ':vessel_type', $row['vessel_type']);
                            twport_bind($insVessel, ':agent_name', $row['agent_name']);
                            $insVessel->execute();
                            $vesselId = (int) $pdo->lastInsertId();
                            $vesselInserted++;
                        } else {
                            $vesselId = (int) $vesselId;
                            $updVessel->bindValue(':id', $vesselId, PDO::PARAM_INT);
                            $updVessel->bindValue(':vessel_name', $row['vessel_name'], PDO::PARAM_STR);
                            twport_bind($updVessel, ':call_sign', $row['call_sign']);
                            twport_bind($updVessel, ':vessel_type', $row['vessel_type']);
                            twport_bind($updVessel, ':agent_name', $row['agent_name']);
                            $updVessel->execute();
                            $vesselUpdated++;
                        }
                        $vesselCache[$vesselIdentity] = $vesselId;
                    }
                    $vesselId = (int) $vesselCache[$vesselIdentity];

                    $checkMovement->bindValue(':movement_key', $row['movement_key'], PDO::PARAM_STR);
                    $checkMovement->execute();
                    $existingMovementId = $checkMovement->fetchColumn();
                    $checkMovement->closeCursor();
                    $isMovementUpdate = $existingMovementId !== false;

                    $upsertMovement->bindValue(':movement_key', $row['movement_key'], PDO::PARAM_STR);
                    $upsertMovement->bindValue(':port_id', (int) $row['port_id'], PDO::PARAM_INT);
                    $upsertMovement->bindValue(':vessel_id', $vesselId, PDO::PARAM_INT);
                    twport_bind($upsertMovement, ':berth_id', $row['berth_id'], 'int');
                    $upsertMovement->bindValue(':move_type', $row['move_type'], PDO::PARAM_STR);
                    twport_bind($upsertMovement, ':prev_next_port', $row['prev_next_port']);
                    twport_bind($upsertMovement, ':scheduled_time', $row['scheduled_time']);
                    twport_bind($upsertMovement, ':actual_time', $row['actual_time']);
                    twport_bind($upsertMovement, ':delay_minutes', $row['delay_minutes'], 'int');
                    $upsertMovement->bindValue(':status', $row['status'], PDO::PARAM_STR);
                    $upsertMovement->bindValue(':data_source', $row['data_source'], PDO::PARAM_STR);
                    $upsertMovement->execute();

                    if ($isMovementUpdate) {
                        $movementUpdated++;
                    } else {
                        $movementInserted++;
                    }
                }

                $pdo->commit();
                $result['vessel_inserted'] = $vesselInserted;
                $result['vessel_updated'] = $vesselUpdated;
                $result['movement_inserted'] = $movementInserted;
                $result['movement_updated'] = $movementUpdated;
                $result['records_processed'] = count($prepared['rows']);
                if (count($prepared['rows']) === 0) {
                    $result['status'] = 'FAILED';
                } elseif ($prepared['skipped'] > 0) {
                    $result['status'] = 'PARTIAL';
                } else {
                    $result['status'] = 'SUCCESS';
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[port-db-system] 港務動態 ' . $sourceName . ' 寫入失敗：' . $e->getMessage());
                $failSource('寫入資料庫失敗，已回滾本次來源交易，本地既有資料未受影響：' . $e->getMessage());
                continue;
            }
        }

        if ($mode === 'live' && !$dryRun && $result['status'] !== 'FAILED') {
            try {
                twport_write_raw_atomic($sourceDef['raw_file'], $raw);
            } catch (Throwable $e) {
                $result['warnings'][] = '原始 XML 原子寫入失敗（本地舊檔未覆蓋）：' . $e->getMessage();
            }
        }

        $summaryParts = [];
        $summaryParts[] = '港口=' . $sourceDef['port_code'];
        $summaryParts[] = 'movements 處理 ' . $result['records_processed']
            . ' 筆（新增 ' . $result['movement_inserted'] . '／更新 ' . $result['movement_updated'] . '）';
        $summaryParts[] = 'vessels 新增 ' . $result['vessel_inserted'] . '／更新 ' . $result['vessel_updated'];
        $summaryParts[] = '碼頭命中 ' . $result['berth_matched'] . '／未命中 ' . $result['berth_unmatched'];
        if ($result['invalid_imo'] > 0) {
            $summaryParts[] = 'IMO 無效轉 NULL ' . $result['invalid_imo'] . ' 筆';
        }
        if ($result['disambiguated'] > 0) {
            $summaryParts[] = '重複 base key 加時間區隔 ' . $result['disambiguated'] . ' 列';
        }
        if ($result['skipped'] > 0) {
            $summaryParts[] = '略過 ' . $result['skipped'] . ' 列';
        }
        if ($result['warnings'] !== []) {
            $summaryParts[] = '警告 ' . count($result['warnings']) . ' 則：'
                . implode('；', array_slice($result['warnings'], 0, 5))
                . (count($result['warnings']) > 5 ? '…' : '');
        }
        if ($result['unmatched_wharfs'] !== []) {
            $unmatchedNames = array_keys($result['unmatched_wharfs']);
            $summaryParts[] = '未命中碼頭（去重 ' . count($unmatchedNames) . ' 項）：'
                . implode('、', array_slice($unmatchedNames, 0, 12))
                . (count($unmatchedNames) > 12 ? '…' : '');
        }
        $summary = implode('；', $summaryParts);
        $result['summary'] = $summary;
        $result['error_message'] = $result['status'] === 'FAILED' ? '來源無有效資料列可寫入。' . $summary : $summary;

        if (!$dryRun) {
            sync_log_write(
                $pdo,
                $sourceName,
                (string) $result['status'],
                (int) $result['records_processed'],
                $result['encoding_detected'] !== null ? (string) $result['encoding_detected'] : null,
                (string) $result['error_message'],
                $sourceStartedAt
            );
        }
        $sourceResults[] = $result;
    }

    $aggregateStatus = 'SUCCESS';
    $anySuccess = false;
    $anyFailure = false;
    $anyPartial = false;
    foreach ($sourceResults as $srcResult) {
        $st = (string) $srcResult['status'];
        $aggregateStatuses[] = $st;
        $aggregateRecords += (int) $srcResult['records_processed'];
        if ($st === 'SUCCESS') {
            $anySuccess = true;
        } elseif ($st === 'PARTIAL') {
            $anyPartial = true;
            $anySuccess = true;
        } else {
            $anyFailure = true;
        }
    }
    if ($anyFailure && !$anySuccess) {
        $aggregateStatus = 'FAILED';
    } elseif ($anyFailure || $anyPartial) {
        $aggregateStatus = 'PARTIAL';
    }

    $errorMessages = [];
    foreach ($sourceResults as $srcResult) {
        if ($srcResult['status'] !== 'SUCCESS' && (string) $srcResult['error_message'] !== '') {
            $errorMessages[] = $srcResult['source_name'] . '：' . $srcResult['error_message'];
        }
    }

    return [
        'ok' => $aggregateStatus !== 'FAILED',
        'status' => $aggregateStatus,
        'mode' => $mode,
        'dry_run' => $dryRun,
        'records_processed' => $aggregateRecords,
        'error_message' => $errorMessages !== [] ? implode('；', $errorMessages) : null,
        'sources' => $sourceResults,
    ];
}

// CLI 直接執行本檔時執行一次 Open-Meteo 同步
if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    try {
        $pdo = db();
        $result = sync_open_meteo_marine($pdo);
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
        exit(($result['status'] ?? 'FAILED') === 'FAILED' ? 1 : 0);
    } catch (Throwable $e) {
        fwrite(STDERR, '同步執行失敗：' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
