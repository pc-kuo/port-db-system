<?php
declare(strict_types=1);

/**
 * 階段 7C-2：中央氣象署即時海況／潮位觀測同步模組。
 *
 * 資料集實測（2026-12-25）：
 * - O-B0076-001（fileapi / opendataapi JSON）：即時海況測站中繼資料與狀態，
 *   共 84 站（StationName／StationLatitude／StationLongitude／StationAttribute）；
 *   StationObsTimes 全部為 null，無數值觀測。
 * - O-B0075-001（rest / datastore JSON）：85 站逐時海況／潮位數值觀測，
 *   Location.Station 僅含 StationID，需以 O-B0076-001 中繼資料補齊站名與座標。
 *
 * 同步策略：
 * - 階段 8D：依 port_cwa_stations 動態讀取 9 港 18 主站 + 4 備援浮標站（共 22 站），
 *   以 O-B0076-001 測站中繼資料為權威對照，挑選各港代表浮標站與潮位站。
 * - 僅將這 22 站在 O-B0075-001 的數值觀測寫入 marine_observations（Prepared Statement
 *   冪等 Upsert，UNIQUE(dataset_id, station_id, obs_time)）；同一 station_id 不可
 *   同時對應不同港口，避免覆蓋其他港資料。
 * - 缺測值（None、-、空字串、-99、-999 等）一律清洗為 NULL，不當真實數值入庫。
 * - 任一來源失敗不刪除／覆蓋既有資料，寫入 sync_logs FAILED；錯誤訊息遮罩授權碼。
 * - 授權碼只從 config/config.local.php 的 cwa_api_key 讀取，以 Authorization 標頭傳送，
 *   不放在 URL、不輸出、不寫入日誌或錯誤訊息。
 * - 直接由 HTTP 網頁請求存取本檔一律回傳 HTTP 403。
 * - CLI 支援 --dry-run、--sources=O-B0076-001,O-B0075-001（非法來源 exit 2 且不寫 DB）。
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
        . '<p style="margin:0;color:#c7d5e8">中央氣象署海況／潮位同步模組僅供命令列（CLI）或後台管理頁面內部呼叫，禁止由網址直接存取。</p>'
        . '</div></body></html>';
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/port_registry.php';

/**
 * 正式官方來源清單（授權碼一律以 Authorization 標頭傳送，不出現在 URL）。
 *
 * @return array<string, array<string, mixed>>
 */
function cwa_observation_sources(): array
{
    return [
        'O-B0076-001' => [
            'source_name' => 'CWA_O-B0076-001',
            'label' => '中央氣象署即時海況測站中繼資料（O-B0076-001）',
            'url' => 'https://opendata.cwa.gov.tw/fileapi/v1/opendataapi/O-B0076-001?downloadType=WEB&format=JSON',
            'timeout' => 60,
            'follow_redirect' => true,
            'max_redirects' => 5,
        ],
        'O-B0075-001' => [
            'source_name' => 'CWA_O-B0075-001',
            'label' => '中央氣象署即時海況／潮位數值觀測（O-B0075-001）',
            'url' => 'https://opendata.cwa.gov.tw/api/v1/rest/datastore/O-B0075-001?format=JSON',
            'timeout' => 90,
            'follow_redirect' => false,
            'max_redirects' => 0,
        ],
    ];
}

/**
 * 正規化 --sources 清單（合法代號：O-B0076-001、O-B0075-001）。
 *
 * @param array<int, mixed>|null $onlySources
 * @return array<int, string>|null
 */
function cwa_normalize_source_keys(?array $onlySources): ?array
{
    if ($onlySources === null) {
        return null;
    }
    $allowed = array_map('strval', array_keys(cwa_observation_sources()));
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
 * 取得中央氣象署授權碼（只檢查鍵名與非空，錯誤訊息絕不含授權碼內容）。
 */
function cwa_observation_api_key(): string
{
    $config = $GLOBALS['APP_CONFIG'] ?? null;
    if (!is_array($config) || !array_key_exists('cwa_api_key', $config)) {
        throw new RuntimeException('缺少中央氣象署授權碼：config/config.local.php 未設定 cwa_api_key。');
    }
    $raw = $config['cwa_api_key'];
    if (!is_string($raw) || trim($raw) === '') {
        throw new RuntimeException('缺少中央氣象署授權碼：config/config.local.php 的 cwa_api_key 為空。');
    }
    $key = trim($raw);
    if (preg_match('/^(YOUR_|CHANGE_ME|xxx|TODO|PUT_|PASTE_|REPLACE_|example)/i', $key) === 1) {
        throw new RuntimeException('中央氣象署授權碼尚未設定：請在 config/config.local.php 填入有效的 cwa_api_key。');
    }
    return $key;
}

/**
 * 遮罩任何可能出現的授權碼文字（含 Authorization 參數）。
 */
function cwa_redact_text(string $text, string $apiKey): string
{
    $safe = $text;
    if ($apiKey !== '') {
        $safe = str_replace($apiKey, '***REDACTED***', $safe);
    }
    $safe = preg_replace('/((?:Authorization|authorization)=)[^&\s"\'<>]+/', '$1***REDACTED***', $safe) ?? $safe;
    $safe = preg_replace('/Authorization:\s*[^\r\n]+/i', 'Authorization: ***REDACTED***', $safe) ?? $safe;
    return $safe;
}

/**
 * 以 cURL 取得 JSON（保留 SSL 憑證驗證、僅允許 HTTPS、不呼叫 curl_close()）。
 *
 * @return array{ok:bool,http_code?:int,bytes?:int,effective_url?:string,data?:mixed,error?:string}
 */
function cwa_fetch_json(
    string $url,
    string $apiKey,
    int $timeout,
    bool $followRedirect,
    int $maxRedirects
): array {
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'PHP cURL 擴充未啟用，無法呼叫中央氣象署 OpenData API。'];
    }

    $curl = curl_init($url);
    if ($curl === false) {
        return ['ok' => false, 'error' => '無法初始化 cURL 連線。'];
    }

    $headers = ['Accept: application/json', 'Connection: close'];
    if ($apiKey !== '') {
        $headers[] = 'Authorization: ' . $apiKey;
    }

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_USERAGENT => 'PortDbSystem/1.0 (CWA OpenData sync; educational demo)',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FORBID_REUSE => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => $followRedirect,
        CURLOPT_MAXREDIRS => $maxRedirects,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    ]);

    $body = curl_exec($curl);
    $errno = curl_errno($curl);
    $curlError = curl_error($curl);
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $effectiveUrl = cwa_redact_text((string) curl_getinfo($curl, CURLINFO_EFFECTIVE_URL), $apiKey);
    $bytes = is_string($body) ? strlen($body) : 0;

    if ($body === false || $errno !== 0) {
        $message = '中央氣象署 API 連線失敗（cURL errno ' . $errno . '）：' . $curlError;
        if ($errno === 60) {
            $message .= '；SSL 憑證驗證失敗，請檢查 XAMPP 的 cacert.pem 憑證設定（php.ini 的 curl.cainfo／openssl.cafile 是否指向有效憑證檔）。';
        }
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'bytes' => $bytes,
            'effective_url' => $effectiveUrl,
            'error' => cwa_redact_text($message, $apiKey),
        ];
    }

    if ($httpCode !== 200) {
        $snippet = mb_substr(trim((string) $body), 0, 200, 'UTF-8');
        $snippet = cwa_redact_text($snippet, $apiKey);
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'bytes' => $bytes,
            'effective_url' => $effectiveUrl,
            'error' => '中央氣象署 API 回應 HTTP 狀態碼非 200（實際 ' . $httpCode . '）：' . $snippet,
        ];
    }

    if ($bytes <= 0) {
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'bytes' => $bytes,
            'effective_url' => $effectiveUrl,
            'error' => '中央氣象署 API 回應內容為空（0 bytes），拒絕匯入。',
        ];
    }

    if (preg_match('#^https://#i', $effectiveUrl) !== 1) {
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'bytes' => $bytes,
            'effective_url' => $effectiveUrl,
            'error' => '最終 effective URL 非 https://，拒絕採用下載內容。',
        ];
    }

    try {
        $data = json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'bytes' => $bytes,
            'effective_url' => $effectiveUrl,
            'error' => '中央氣象署 API 回應非有效 JSON：' . $e->getMessage(),
        ];
    }

    return [
        'ok' => true,
        'http_code' => $httpCode,
        'bytes' => $bytes,
        'effective_url' => $effectiveUrl,
        'data' => $data,
    ];
}

/**
 * 將單一物件或清單統一轉為清單。
 *
 * @return array<int, mixed>
 */
function cwa_as_list(mixed $value): array
{
    if (!is_array($value)) {
        return [];
    }
    if (array_is_list($value)) {
        return $value;
    }
    return [$value];
}

/**
 * 解析 O-B0076-001 測站中繼資料。
 *
 * @return array{stations:array<int, array<string, mixed>>, count:int}
 */
function cwa_parse_metadata(mixed $data): array
{
    if (!is_array($data)) {
        throw new RuntimeException('O-B0076-001 回應不是 JSON 物件。');
    }
    $root = $data['cwaopendata'] ?? null;
    if (!is_array($root)) {
        throw new RuntimeException('O-B0076-001 回應缺少 cwaopendata 根節點。');
    }
    $resources = cwa_as_list($root['Resources']['Resource'] ?? null);
    if ($resources === []) {
        throw new RuntimeException('O-B0076-001 回應缺少 Resources.Resource。');
    }

    $stations = [];
    foreach ($resources as $resource) {
        if (!is_array($resource)) {
            continue;
        }
        $locations = cwa_as_list($resource['Data']['SeaSurfaceObs']['Location'] ?? null);
        foreach ($locations as $location) {
            if (!is_array($location) || !is_array($location['Station'] ?? null)) {
                continue;
            }
            $station = $location['Station'];
            $stationId = trim((string) ($station['StationID'] ?? ''));
            if ($stationId === '') {
                continue;
            }
            $stationName = trim((string) ($station['StationName'] ?? ''));
            if ($stationName === '') {
                $stationName = trim((string) ($station['StationNameEN'] ?? ''));
            }
            if ($stationName === '') {
                $stationName = $stationId;
            }
            $latRaw = $station['StationLatitude'] ?? null;
            $lngRaw = $station['StationLongitude'] ?? null;
            $lat = (is_int($latRaw) || is_float($latRaw) || is_string($latRaw)) && is_numeric($latRaw) ? (float) $latRaw : null;
            $lng = (is_int($lngRaw) || is_float($lngRaw) || is_string($lngRaw)) && is_numeric($lngRaw) ? (float) $lngRaw : null;
            $stations[$stationId] = [
                'station_id' => $stationId,
                'station_name' => mb_substr($stationName, 0, 100, 'UTF-8'),
                'lat' => $lat,
                'lng' => $lng,
                'attribute' => trim((string) ($station['StationAttribute'] ?? '')),
            ];
        }
    }

    if ($stations === []) {
        throw new RuntimeException('O-B0076-001 回應中找不到任何測站中繼資料。');
    }

    return ['stations' => array_values($stations), 'count' => count($stations)];
}

/**
 * 清洗數值欄位：None／-／空字串／非數值／-99／-999 等缺測標記一律轉 NULL。
 */
function cwa_clean_numeric(mixed $raw, int &$cleanedMissing): ?string
{
    if ($raw === null || is_bool($raw) || is_array($raw) || is_object($raw)) {
        return null;
    }
    if (is_int($raw) || is_float($raw)) {
        $value = (float) $raw;
        if (!is_finite($value) || $value <= -99.0) {
            $cleanedMissing++;
            return null;
        }
        return number_format($value, 2, '.', '');
    }
    $text = trim((string) $raw);
    if ($text === '') {
        $cleanedMissing++;
        return null;
    }
    $lower = strtolower($text);
    if (in_array($lower, ['none', 'null', 'nan', 'na', 'n/a', '-', '--', '—', '無', '缺測', '*'], true)) {
        $cleanedMissing++;
        return null;
    }
    if (!is_numeric($text)) {
        $cleanedMissing++;
        return null;
    }
    $value = (float) $text;
    if (!is_finite($value) || $value <= -99.0) {
        $cleanedMissing++;
        return null;
    }
    return number_format($value, 2, '.', '');
}

/**
 * 清洗文字欄位（潮位狀態）；缺測標記轉 NULL。
 */
function cwa_clean_text(mixed $raw): ?string
{
    if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
        return null;
    }
    $text = trim((string) $raw);
    if ($text === '') {
        return null;
    }
    $lower = strtolower($text);
    if (in_array($lower, ['none', 'null', 'nan', '-', '--', '—', '缺測'], true)) {
        return null;
    }
    return mb_substr($text, 0, 30, 'UTF-8');
}

/**
 * 解析 API 的 ISO 時間字串並轉為 Asia/Taipei 的 DATETIME 字串。
 */
function cwa_parse_obs_time(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    try {
        $dt = new DateTimeImmutable($raw);
    } catch (Throwable $e) {
        return null;
    }
    return $dt->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d H:i:s');
}

/**
 * 解析 O-B0075-001 數值觀測。
 *
 * @return array{by_station:array<string, array<int, array<string, mixed>>>, total_rows:int, cleaned_missing:int}
 */
function cwa_parse_observations(mixed $data): array
{
    if (!is_array($data)) {
        throw new RuntimeException('O-B0075-001 回應不是 JSON 物件。');
    }
    if (array_key_exists('Success', $data)) {
        $success = $data['Success'];
        $ok = $success === true || $success === 1 || (is_string($success) && strtolower($success) === 'true');
        if (!$ok) {
            throw new RuntimeException('O-B0075-001 回應 Success 非 true，拒絕匯入。');
        }
    }
    $locations = cwa_as_list($data['Records']['SeaSurfaceObs']['Location'] ?? null);
    if ($locations === []) {
        throw new RuntimeException('O-B0075-001 回應缺少 Records.SeaSurfaceObs.Location。');
    }

    $byStation = [];
    $cleanedMissing = 0;
    foreach ($locations as $location) {
        if (!is_array($location)) {
            continue;
        }
        $stationId = trim((string) ($location['Station']['StationID'] ?? ''));
        if ($stationId === '') {
            continue;
        }
        $times = cwa_as_list($location['StationObsTimes']['StationObsTime'] ?? null);
        foreach ($times as $timeItem) {
            if (!is_array($timeItem)) {
                continue;
            }
            $obsTime = cwa_parse_obs_time((string) ($timeItem['DateTime'] ?? ''));
            if ($obsTime === null) {
                continue;
            }
            $elements = is_array($timeItem['WeatherElements'] ?? null) ? $timeItem['WeatherElements'] : [];
            $anemometer = $elements['PrimaryAnemometer'] ?? null;
            if (is_array($anemometer) && array_is_list($anemometer)) {
                $anemometer = $anemometer[0] ?? null;
            }
            $windRaw = is_array($anemometer) ? ($anemometer['WindSpeed'] ?? null) : null;

            $rawWaveHeight = $elements['WaveHeight'] ?? null;
            $rawWavePeriod = $elements['WavePeriod'] ?? null;
            $rawWaveDirection = $elements['WaveDirection'] ?? null;
            $rawSeaTemp = $elements['SeaTemperature'] ?? null;
            $rawTideHeight = $elements['TideHeight'] ?? null;
            $rawTideStatus = $elements['TideLevel'] ?? null;

            $byStation[$stationId][$obsTime] = [
                'station_id' => $stationId,
                'obs_time' => $obsTime,
                'wave_height_m' => cwa_clean_numeric($rawWaveHeight, $cleanedMissing),
                'wave_period_s' => cwa_clean_numeric($rawWavePeriod, $cleanedMissing),
                'wave_direction_deg' => cwa_clean_numeric($rawWaveDirection, $cleanedMissing),
                'sea_temp_c' => cwa_clean_numeric($rawSeaTemp, $cleanedMissing),
                'tide_height_m' => cwa_clean_numeric($rawTideHeight, $cleanedMissing),
                'tide_status' => cwa_clean_text($rawTideStatus),
                'wind_speed_ms' => cwa_clean_numeric($windRaw, $cleanedMissing),
            ];
        }
    }

    if ($byStation === []) {
        throw new RuntimeException('O-B0075-001 回應中找不到任何有效觀測資料。');
    }

    $totalRows = 0;
    foreach ($byStation as $stationId => $rows) {
        ksort($rows);
        $byStation[$stationId] = array_values($rows);
        $totalRows += count($byStation[$stationId]);
    }

    return [
        'by_station' => $byStation,
        'total_rows' => $totalRows,
        'cleaned_missing' => $cleanedMissing,
    ];
}

/**
 * 依 port_cwa_stations（9 港 18 主站 + 4 備援站，共 22 站）並以 O-B0076-001
 * 中繼資料為權威對照，組出本次要寫入的值觀測代表站清單。
 *
 * 同一港口同一 obs_type 僅允許 1 個主站（is_primary = 1），可有多個備援站
 * （is_primary = 0）；同一 station_id 不可對應不同港口，避免
 * UNIQUE(dataset_id, station_id, obs_time) 覆蓋其他港資料。
 *
 * @param array<int, array<string, mixed>> $stations O-B0076-001 解析後測站
 * @return array<int, array<string, mixed>>
 */
function cwa_select_representative_stations(PDO $pdo, array $stations): array
{
    $registered = get_port_cwa_stations($pdo);
    if ($registered === []) {
        throw new RuntimeException('port_cwa_stations 代表站對照表為空。');
    }

    $metaById = [];
    foreach ($stations as $station) {
        $stationId = trim((string) ($station['station_id'] ?? ''));
        if ($stationId !== '') {
            $metaById[$stationId] = $station;
        }
    }

    $selected = [];
    $seenStation = [];
    $seenPrimary = [];
    $stationPort = [];
    foreach ($registered as $row) {
        $portCode = trim((string) ($row['port_code'] ?? ''));
        $portId = (int) ($row['port_id'] ?? 0);
        $obsType = trim((string) ($row['obs_type'] ?? ''));
        $stationId = trim((string) ($row['station_id'] ?? ''));
        $isPrimary = (int) ($row['is_primary'] ?? 1) === 1 ? 1 : 0;
        if ($portCode === '' || $portId <= 0 || $stationId === '' || !in_array($obsType, ['BUOY', 'TIDE'], true)) {
            throw new RuntimeException('port_cwa_stations 存在不完整或非法對照列（port_code=' . $portCode . '）。');
        }
        $stationKey = $portCode . ':' . $obsType . ':' . $stationId;
        if (isset($seenStation[$stationKey])) {
            throw new RuntimeException('port_cwa_stations 存在重複測站：' . $stationKey . '。');
        }
        $seenStation[$stationKey] = true;

        if ($isPrimary === 1) {
            $primaryKey = $portCode . ':' . $obsType;
            if (isset($seenPrimary[$primaryKey])) {
                throw new RuntimeException('port_cwa_stations 存在重複主站：' . $primaryKey . '。');
            }
            $seenPrimary[$primaryKey] = true;
        }

        if (isset($stationPort[$stationId]) && $stationPort[$stationId] !== $portCode) {
            throw new RuntimeException(
                'port_cwa_stations 測站 ' . $stationId . ' 同時對應不同港口（'
                . $stationPort[$stationId] . '／' . $portCode . '），拒絕覆蓋其他港資料。'
            );
        }
        $stationPort[$stationId] = $portCode;

        $meta = $metaById[$stationId] ?? null;
        if ($meta === null) {
            throw new RuntimeException('O-B0076-001 中繼資料找不到代表測站：' . $portCode . ' ' . $stationId . '。');
        }
        $lat = $meta['lat'] ?? null;
        $lng = $meta['lng'] ?? null;
        if ($lat === null || $lng === null || !is_finite((float) $lat) || !is_finite((float) $lng)) {
            throw new RuntimeException('O-B0076-001 代表測站缺少有效座標：' . $stationId . '。');
        }
        $attribute = (string) ($meta['attribute'] ?? '');
        $typeOk = $obsType === 'TIDE'
            ? str_contains($attribute, '潮位')
            : (str_contains($attribute, '浮標') || str_contains($attribute, '浮球'));
        if (!$typeOk) {
            throw new RuntimeException('代表測站型別與中繼資料屬性不一致：' . $stationId . '（' . $attribute . '）。');
        }

        $selected[] = [
            'port_code' => $portCode,
            'port_id' => $portId,
            'port_name' => (string) ($row['port_name'] ?? ''),
            'obs_type' => $obsType,
            'station_id' => $stationId,
            'station_name' => (string) ($meta['station_name'] ?? $row['station_name'] ?? $stationId),
            'lat' => round((float) $lat, 7),
            'lng' => round((float) $lng, 7),
            'distance_km' => round((float) ($row['distance_km'] ?? 0.0), 2),
            'is_primary' => $isPrimary,
            'attribute' => $attribute,
        ];
    }

    return $selected;
}

/**
 * 產生 sync_logs 註記用的代表測站名稱與距離字串（9 港 18 主站 + 4 備援站）。
 *
 * @param array<int, array<string, mixed>> $selected
 */
function cwa_format_selection_note(array $selected): string
{
    $byPort = [];
    $portCount = 0;
    $primaryCount = 0;
    $backupCount = 0;
    foreach ($selected as $station) {
        $code = (string) $station['port_code'];
        if (!isset($byPort[$code])) {
            $byPort[$code] = [];
            $portCount++;
        }
        $typeLabel = $station['obs_type'] === 'BUOY' ? '浮標' : '潮位';
        $isPrimary = (int) ($station['is_primary'] ?? 1) === 1;
        if ($isPrimary) {
            $primaryCount++;
        } else {
            $backupCount++;
        }
        $roleLabel = $isPrimary ? '主站' : '備援';
        $byPort[$code][] = $typeLabel . $roleLabel . ' ' . (string) $station['station_id'] . ' '
            . (string) $station['station_name']
            . '（' . number_format((float) $station['distance_km'], 2) . ' km）';
    }
    $parts = [];
    foreach ($byPort as $code => $items) {
        $parts[] = $code . '：' . implode('、', $items);
    }
    return '共 ' . $portCount . ' 港 ' . count($selected) . ' 站（'
        . $primaryCount . ' 主站 + ' . $backupCount . ' 備援站）；' . implode('；', $parts);
}

/**
 * 將 O-B0075-001 觀測資料組裝為 marine_observations 寫入列（僅所選代表測站）。
 *
 * @param array<int, array<string, mixed>> $selected
 * @param array<string, array<int, array<string, mixed>>> $obsByStation
 * @return array{rows:array<int, array<string, mixed>>, missing_station_ids:array<int, string>}
 */
function cwa_build_observation_rows(array $selected, array $obsByStation, string $fetchedAt): array
{
    $rows = [];
    $missingStationIds = [];
    foreach ($selected as $station) {
        $stationId = (string) $station['station_id'];
        $stationRows = $obsByStation[$stationId] ?? [];
        if ($stationRows === []) {
            $missingStationIds[] = $stationId;
            continue;
        }
        foreach ($stationRows as $obs) {
            $rows[] = [
                'port_id' => (int) $station['port_id'],
                'dataset_id' => 'O-B0075-001',
                'station_id' => $stationId,
                'station_name' => (string) $station['station_name'],
                'obs_type' => (string) $station['obs_type'],
                'obs_time' => (string) $obs['obs_time'],
                'wave_height_m' => $obs['wave_height_m'],
                'wave_period_s' => $obs['wave_period_s'],
                'wave_direction_deg' => $obs['wave_direction_deg'],
                'sea_temp_c' => $obs['sea_temp_c'],
                'tide_height_m' => $obs['tide_height_m'],
                'tide_status' => $obs['tide_status'],
                'wind_speed_ms' => $obs['wind_speed_ms'],
                'raw_station_lat' => $station['lat'],
                'raw_station_lng' => $station['lng'],
                'distance_km' => $station['distance_km'],
                'data_source' => 'CWA_O-B0075-001',
                'fetched_at' => $fetchedAt,
            ];
        }
    }
    return ['rows' => $rows, 'missing_station_ids' => $missingStationIds];
}

/**
 * 以單一交易與 Prepared Statement 冪等 Upsert marine_observations。
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array{inserted:int, updated:int, unchanged:int}
 */
function cwa_upsert_observations(PDO $pdo, array $rows): array
{
    $sql = 'INSERT INTO marine_observations
                (port_id, dataset_id, station_id, station_name, obs_type, obs_time,
                 wave_height_m, wave_period_s, wave_direction_deg, sea_temp_c,
                 tide_height_m, tide_status, wind_speed_ms,
                 raw_station_lat, raw_station_lng, distance_km, data_source, fetched_at)
             VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                port_id = VALUES(port_id),
                station_name = VALUES(station_name),
                obs_type = VALUES(obs_type),
                wave_height_m = VALUES(wave_height_m),
                wave_period_s = VALUES(wave_period_s),
                wave_direction_deg = VALUES(wave_direction_deg),
                sea_temp_c = VALUES(sea_temp_c),
                tide_height_m = VALUES(tide_height_m),
                tide_status = VALUES(tide_status),
                wind_speed_ms = VALUES(wind_speed_ms),
                raw_station_lat = VALUES(raw_station_lat),
                raw_station_lng = VALUES(raw_station_lng),
                distance_km = VALUES(distance_km),
                data_source = VALUES(data_source),
                fetched_at = VALUES(fetched_at)';
    $stmt = $pdo->prepare($sql);
    $inserted = 0;
    $updated = 0;
    $unchanged = 0;

    $pdo->beginTransaction();
    try {
        foreach ($rows as $row) {
            $values = [
                $row['port_id'],
                $row['dataset_id'],
                $row['station_id'],
                $row['station_name'],
                $row['obs_type'],
                $row['obs_time'],
                $row['wave_height_m'],
                $row['wave_period_s'],
                $row['wave_direction_deg'],
                $row['sea_temp_c'],
                $row['tide_height_m'],
                $row['tide_status'],
                $row['wind_speed_ms'],
                $row['raw_station_lat'],
                $row['raw_station_lng'],
                $row['distance_km'],
                $row['data_source'],
                $row['fetched_at'],
            ];
            foreach ($values as $index => $value) {
                $param = $index + 1;
                if ($value === null) {
                    $stmt->bindValue($param, null, PDO::PARAM_NULL);
                } elseif (is_int($value)) {
                    $stmt->bindValue($param, $value, PDO::PARAM_INT);
                } else {
                    $stmt->bindValue($param, (string) $value, PDO::PARAM_STR);
                }
            }
            $stmt->execute();
            $rowCount = $stmt->rowCount();
            if ($rowCount === 1) {
                $inserted++;
            } elseif ($rowCount === 2) {
                $updated++;
            } else {
                $unchanged++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['inserted' => $inserted, 'updated' => $updated, 'unchanged' => $unchanged];
}

/**
 * 寫入 sync_logs（內容不含授權碼）。
 */
function cwa_write_sync_log(
    PDO $pdo,
    string $sourceName,
    string $status,
    int $recordsProcessed,
    ?string $encodingDetected,
    ?string $message,
    string $startedAt
): void {
    if (!in_array($status, ['SUCCESS', 'FAILED', 'PARTIAL'], true)) {
        $status = 'FAILED';
    }
    $finishedAt = date('Y-m-d H:i:s');
    if ($message !== null) {
        $message = mb_substr($message, 0, 10000, 'UTF-8');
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
        if ($message === null || $message === '') {
            $stmt->bindValue(':error_message', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':error_message', $message, PDO::PARAM_STR);
        }
        $stmt->bindValue(':started_at', $startedAt, PDO::PARAM_STR);
        $stmt->bindValue(':finished_at', $finishedAt, PDO::PARAM_STR);
        $stmt->execute();
    } catch (Throwable $e) {
        error_log('[port-db-system] 寫入 CWA sync_logs 失敗：' . $e->getMessage());
    }
}

/**
 * 同步中央氣象署即時海況／潮位觀測。
 *
 * @param array<int, mixed>|null $onlySources
 * @return array<string, mixed>
 */
function sync_cwa_observations(PDO $pdo, bool $dryRun = false, ?array $onlySources = null): array
{
    $startedAt = date('Y-m-d H:i:s');
    $allSources = cwa_observation_sources();
    $normalizedOnlySources = cwa_normalize_source_keys($onlySources);
    $requestedKeys = $normalizedOnlySources ?? array_keys($allSources);

    $emptySourceResult = static function (string $sourceKey, array $def): array {
        return [
            'key' => $sourceKey,
            'source_name' => (string) $def['source_name'],
            'label' => (string) $def['label'],
            'url' => (string) $def['url'],
            'status' => 'FAILED',
            'records_processed' => 0,
            'download_bytes' => 0,
            'effective_url' => '',
            'inserted' => null,
            'updated' => null,
            'unchanged' => null,
            'cleaned_missing' => null,
            'selected_stations' => [],
            'note' => '',
            'error_message' => null,
            'started_at' => '',
        ];
    };

    $results = [];

    try {
        $apiKey = cwa_observation_api_key();
    } catch (Throwable $e) {
        $message = cwa_redact_text($e->getMessage(), '');
        foreach ($requestedKeys as $sourceKey) {
            $def = $allSources[$sourceKey];
            if (!$dryRun) {
                cwa_write_sync_log($pdo, (string) $def['source_name'], 'FAILED', 0, null, $message, $startedAt);
            }
            $item = $emptySourceResult($sourceKey, $def);
            $item['note'] = $message;
            $item['error_message'] = $message;
            $item['started_at'] = $startedAt;
            $results[$sourceKey] = $item;
        }
        return [
            'ok' => false,
            'status' => 'FAILED',
            'dry_run' => $dryRun,
            'started_at' => $startedAt,
            'finished_at' => date('Y-m-d H:i:s'),
            'sources' => $results,
        ];
    }

    $wantMeta = in_array('O-B0076-001', $requestedKeys, true);
    $wantObs = in_array('O-B0075-001', $requestedKeys, true);

    $metaDef = $allSources['O-B0076-001'];
    $metaStartedAt = date('Y-m-d H:i:s');
    $metaFetch = null;
    $metaStations = null;
    $metaError = null;

    if ($wantMeta || $wantObs) {
        $metaFetch = cwa_fetch_json(
            (string) $metaDef['url'],
            $apiKey,
            (int) $metaDef['timeout'],
            (bool) $metaDef['follow_redirect'],
            (int) $metaDef['max_redirects']
        );
        if (!$metaFetch['ok']) {
            $metaError = cwa_redact_text((string) ($metaFetch['error'] ?? 'O-B0076-001 抓取失敗'), $apiKey);
        } else {
            try {
                $parsedMeta = cwa_parse_metadata($metaFetch['data']);
                $metaStations = $parsedMeta['stations'];
            } catch (Throwable $e) {
                $metaError = cwa_redact_text('O-B0076-001 解析失敗：' . $e->getMessage(), $apiKey);
            }
        }
    }

    $selected = [];
    $selectionNote = '';
    $selectionError = null;
    if ($metaStations !== null) {
        try {
            $selected = cwa_select_representative_stations($pdo, $metaStations);
            $selectionNote = cwa_format_selection_note($selected);
        } catch (Throwable $e) {
            $selectionError = cwa_redact_text($e->getMessage(), $apiKey);
        }
    }

    if ($wantMeta) {
        $item = $emptySourceResult('O-B0076-001', $metaDef);
        $item['started_at'] = $metaStartedAt;
        $item['effective_url'] = cwa_redact_text((string) ($metaFetch['effective_url'] ?? ''), $apiKey);
        $item['download_bytes'] = (int) ($metaFetch['bytes'] ?? 0);
        $item['selected_stations'] = array_map(
            static fn(array $s): array => [
                'port_code' => $s['port_code'],
                'port_id' => $s['port_id'],
                'obs_type' => $s['obs_type'],
                'station_id' => $s['station_id'],
                'station_name' => $s['station_name'],
                'distance_km' => $s['distance_km'],
                'lat' => $s['lat'],
                'lng' => $s['lng'],
            ],
            $selected
        );

        if ($metaError !== null) {
            $item['status'] = 'FAILED';
            $item['error_message'] = $metaError;
            $item['note'] = $metaError;
        } elseif ($selectionError !== null) {
            $item['status'] = 'FAILED';
            $item['error_message'] = '測站中繼資料解析成功，但代表測站選取失敗：' . $selectionError;
            $item['note'] = (string) $item['error_message'];
        } else {
            $item['status'] = $dryRun ? 'VALIDATED' : 'SUCCESS';
            $item['records_processed'] = count($metaStations);
            $item['note'] = '測站中繼資料 ' . count($metaStations) . ' 站（權威對照）；選用代表測站：' . $selectionNote
                . '；下載大小=' . $item['download_bytes'] . ' bytes'
                . '；effective URL=' . $item['effective_url']
                . ($dryRun ? '；--dry-run 驗證通過（未寫入 DB／sync_logs）' : '');
        }

        if (!$dryRun) {
            $logStatus = $item['status'] === 'SUCCESS' ? 'SUCCESS' : 'FAILED';
            cwa_write_sync_log(
                $pdo,
                (string) $metaDef['source_name'],
                $logStatus,
                $logStatus === 'SUCCESS' ? (int) $item['records_processed'] : 0,
                $logStatus === 'SUCCESS' ? 'UTF-8' : null,
                $item['note'],
                $metaStartedAt
            );
        }
        $results['O-B0076-001'] = $item;
    }

    if ($wantObs) {
        $obsDef = $allSources['O-B0075-001'];
        $obsStartedAt = date('Y-m-d H:i:s');
        $item = $emptySourceResult('O-B0075-001', $obsDef);
        $item['started_at'] = $obsStartedAt;
        $obsFetch = null;

        try {
            if ($metaStations === null || $selected === []) {
                $reason = $metaError !== null
                    ? ('無法取得 O-B0076-001 測站中繼資料以選取代表測站：' . $metaError)
                    : ('代表測站選取失敗：' . ($selectionError ?? '未知原因'));
                throw new RuntimeException($reason);
            }

            $obsFetch = cwa_fetch_json(
                (string) $obsDef['url'],
                $apiKey,
                (int) $obsDef['timeout'],
                (bool) $obsDef['follow_redirect'],
                (int) $obsDef['max_redirects']
            );
            if (!$obsFetch['ok']) {
                throw new RuntimeException((string) ($obsFetch['error'] ?? 'O-B0075-001 抓取失敗'));
            }

            $parsedObs = cwa_parse_observations($obsFetch['data']);
            $fetchedAt = date('Y-m-d H:i:s');
            $built = cwa_build_observation_rows($selected, $parsedObs['by_station'], $fetchedAt);
            $rows = $built['rows'];
            if ($rows === []) {
                throw new RuntimeException('O-B0075-001 回應中找不到所選代表測站的觀測資料。');
            }

            $item['download_bytes'] = (int) $obsFetch['bytes'];
            $item['effective_url'] = cwa_redact_text((string) ($obsFetch['effective_url'] ?? ''), $apiKey);
            $item['cleaned_missing'] = (int) $parsedObs['cleaned_missing'];
            $item['records_processed'] = count($rows);
            $item['selected_stations'] = array_map(
                static fn(array $s): array => [
                    'port_code' => $s['port_code'],
                    'port_id' => $s['port_id'],
                    'obs_type' => $s['obs_type'],
                    'station_id' => $s['station_id'],
                    'station_name' => $s['station_name'],
                    'distance_km' => $s['distance_km'],
                    'lat' => $s['lat'],
                    'lng' => $s['lng'],
                ],
                $selected
            );

            $missingNote = $built['missing_station_ids'] !== []
                ? '；無觀測資料之測站：' . implode('、', $built['missing_station_ids'])
                : '';
            if ($dryRun) {
                $item['status'] = 'VALIDATED';
                $item['note'] = '可寫入 marine_observations ' . count($rows) . ' 筆'
                    . '；缺測值清洗為 NULL ' . (int) $parsedObs['cleaned_missing'] . ' 個'
                    . '；選用代表測站：' . $selectionNote
                    . $missingNote
                    . '；下載大小=' . $item['download_bytes'] . ' bytes'
                    . '；effective URL=' . $item['effective_url']
                    . '；--dry-run 驗證通過（未寫入 DB／sync_logs）';
            } else {
                $upsert = cwa_upsert_observations($pdo, $rows);
                $item['status'] = 'SUCCESS';
                $item['inserted'] = $upsert['inserted'];
                $item['updated'] = $upsert['updated'];
                $item['unchanged'] = $upsert['unchanged'];
                $item['note'] = '寫入 marine_observations ' . count($rows) . ' 筆'
                    . '（新增 ' . $upsert['inserted'] . '／更新 ' . $upsert['updated'] . '／未變更 ' . $upsert['unchanged'] . '）'
                    . '；缺測值清洗為 NULL ' . (int) $parsedObs['cleaned_missing'] . ' 個'
                    . '；選用代表測站：' . $selectionNote
                    . $missingNote
                    . '；下載大小=' . $item['download_bytes'] . ' bytes'
                    . '；effective URL=' . $item['effective_url'];
            }
        } catch (Throwable $e) {
            $message = cwa_redact_text($e->getMessage(), $apiKey);
            $item['status'] = 'FAILED';
            $item['records_processed'] = 0;
            $item['error_message'] = $message;
            $item['note'] = '下載大小=' . (int) ($obsFetch['bytes'] ?? 0) . ' bytes；失敗原因：' . $message;
            if (is_array($obsFetch) && ($obsFetch['effective_url'] ?? '') !== '') {
                $item['effective_url'] = cwa_redact_text((string) $obsFetch['effective_url'], $apiKey);
            }
        }

        if (!$dryRun) {
            $logStatus = $item['status'] === 'SUCCESS' ? 'SUCCESS' : 'FAILED';
            cwa_write_sync_log(
                $pdo,
                (string) $obsDef['source_name'],
                $logStatus,
                $logStatus === 'SUCCESS' ? (int) $item['records_processed'] : 0,
                $logStatus === 'SUCCESS' ? 'UTF-8' : null,
                $item['note'],
                $obsStartedAt
            );
        }
        $results['O-B0075-001'] = $item;
    }

    $anyFailed = false;
    $anySuccess = false;
    $anyValidated = false;
    foreach ($results as $item) {
        $status = (string) $item['status'];
        if ($status === 'FAILED') {
            $anyFailed = true;
        } elseif ($status === 'VALIDATED') {
            $anyValidated = true;
        } else {
            $anySuccess = true;
        }
    }

    if ($dryRun) {
        $status = $anyFailed ? (($anyValidated || $anySuccess) ? 'PARTIAL' : 'FAILED') : 'SUCCESS';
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
 * CLI 主流程：支援 --dry-run 與 --sources=清單。
 *
 * @param array<int, string> $argv
 */
function cwa_observation_cli_main(array $argv = []): int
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
                $onlySources = cwa_normalize_source_keys(explode(',', $rawSources));
            } catch (InvalidArgumentException $e) {
                fwrite(STDERR, '來源參數錯誤：' . $e->getMessage() . PHP_EOL);
                return 2;
            }
        } elseif ($argStr === '--help' || $argStr === '-h') {
            echo '用法：php scripts/sync_cwa_observations.php [--dry-run] [--sources=O-B0076-001,O-B0075-001]' . PHP_EOL;
            echo '  --dry-run      只抓取與驗證解析，不寫入 DB 與 sync_logs' . PHP_EOL;
            echo '  --sources=清單 以逗號篩選來源（合法代號：O-B0076-001、O-B0075-001；未傳預設全部）' . PHP_EOL;
            echo '  無參數         正式抓取並冪等 Upsert 至 marine_observations，逐來源寫入 sync_logs' . PHP_EOL;
            return 0;
        } else {
            fwrite(STDERR, '不支援的參數：' . $argStr . '（可使用 --dry-run、--sources=清單或 --help）' . PHP_EOL);
            return 2;
        }
    }

    echo '=== 中央氣象署即時海況／潮位觀測同步（階段 8D：9 港 18 主站 + 4 備援站；O-B0076-001／O-B0075-001） ===' . PHP_EOL;
    echo '執行時間：' . date('Y-m-d H:i:s') . '（Asia/Taipei）' . PHP_EOL;
    echo '模式：' . ($dryRun ? '--dry-run（只抓取與驗證解析，不寫入 DB／sync_logs）' : '正式抓取／冪等 Upsert／寫入 sync_logs') . PHP_EOL;
    if ($onlySources !== null) {
        echo '來源篩選：' . implode(',', $onlySources) . PHP_EOL;
    }

    try {
        $pdo = db();
    } catch (Throwable $e) {
        fwrite(STDERR, '[sync_cwa_observations] 資料庫連線失敗：' . $e->getMessage() . PHP_EOL);
        return 1;
    }

    try {
        $result = sync_cwa_observations($pdo, $dryRun, $onlySources);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, '來源參數錯誤：' . $e->getMessage() . PHP_EOL);
        return 2;
    } catch (Throwable $e) {
        fwrite(STDERR, '[sync_cwa_observations] 執行失敗：' . $e->getMessage() . PHP_EOL);
        return 1;
    }

    $successCount = 0;
    $failedCount = 0;
    foreach ($result['sources'] as $src) {
        echo PHP_EOL . str_repeat('-', 78) . PHP_EOL;
        $status = (string) $src['status'];
        echo '[' . $status . '] ' . (string) $src['source_name'] . '（' . (string) $src['label'] . '）' . PHP_EOL;
        echo '  URL：' . (string) $src['url'] . PHP_EOL;
        if ($status === 'SUCCESS' || $status === 'VALIDATED') {
            $successCount++;
            echo '  處理筆數=' . (int) $src['records_processed'];
            if ($src['inserted'] !== null) {
                echo '（新增=' . (int) $src['inserted']
                    . '、更新=' . (int) $src['updated']
                    . '、未變更=' . (int) $src['unchanged'] . '）';
            }
            echo PHP_EOL;
            if ($status === 'VALIDATED') {
                echo '  驗證通過（--dry-run：未寫入 DB／sync_logs）' . PHP_EOL;
            }
            echo '  備註：' . (string) $src['note'] . PHP_EOL;
        } else {
            $failedCount++;
            echo '  失敗原因：' . (string) ($src['error_message'] ?? '未知') . PHP_EOL;
            if ((string) $src['note'] !== '') {
                echo '  備註：' . (string) $src['note'] . PHP_EOL;
            }
        }
    }

    echo PHP_EOL . '整體結果：' . (string) $result['status']
        . '（ok=' . ($result['ok'] ? 'true' : 'false') . '）' . PHP_EOL;
    if ($dryRun) {
        echo '=== --dry-run 完成：未寫入 DB 與 sync_logs ===' . PHP_EOL;
    } else {
        echo '=== 中央氣象署海況／潮位同步完成：成功 ' . $successCount . ' 來源、失敗 ' . $failedCount . ' 來源 ===' . PHP_EOL;
    }

    return $result['ok'] ? 0 : 1;
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    exit(cwa_observation_cli_main($_SERVER['argv'] ?? []));
}
