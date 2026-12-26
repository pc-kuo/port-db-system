<?php
declare(strict_types=1);

/**
 * 階段 7C-1：免金鑰真實海域與礙航圖資同步（179037 航船布告 GeoJSON、49099 人工魚礁禁漁區 JSON）。
 *
 * - 直接由 HTTP 網頁請求存取本檔一律回傳 HTTP 403。
 * - 僅供 CLI 直接執行，或由後台頁面定義 PORTDB_SYNC_INTERNAL 後 require 引入。
 * - 下載流程：cURL（保留 SSL 憑證驗證、禁用連線重用、Connection: close）→ 暫存檔
 *   → 檢查 HTTP 200／非 HTML／WAF 攔截／JSON 結構與筆數 → 通過後才 rename 原子替換 raw
 *   → 以 Prepared Statement 逐筆冪等 Upsert。
 * - 179037 追蹤官方 301 重導向時僅允許 HTTPS（CURLOPT_PROTOCOLS／CURLOPT_REDIR_PROTOCOLS、
 *   CURLOPT_FOLLOWLOCATION=true、CURLOPT_MAXREDIRS=3），並驗證最終 effective URL 仍為 https://。
 * - 任一步驟失敗：刪除暫存檔、保留既有 raw 與既有 DB 資料、寫入 sync_logs FAILED，不中斷其他來源。
 * - --dry-run：只下載至暫存檔完成驗證與解析、刪除暫存檔；不覆蓋 raw、不寫入 DB、不寫 sync_logs。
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
        . '<p style="margin:0;color:#c7d5e8">海域與礙航圖資同步模組僅供命令列（CLI）或後台管理頁面內部呼叫，禁止由網址直接存取。</p>'
        . '</div></body></html>';
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/port_registry.php';

const GIS_NEAR_PORT_RADIUS_KM = 35.0;

/**
 * 正式官方直連來源清單。
 *
 * @return array<string, array<string, mixed>>
 */
function gis_open_data_sources(): array
{
    return [
        '179037' => [
            'source_name' => 'AUTO_GIS:179037',
            'label' => '179037 航船布告（GeoJSON）',
            'url' => 'https://aton.motcmpb.gov.tw/navmark/get_notice_opendata',
            'raw_file' => '179037_navigation_notices.geojson',
            'timeout' => 90,
            'follow_redirect' => true,
            'max_redirects' => 3,
        ],
        '49099' => [
            'source_name' => 'AUTO_GIS:49099',
            'label' => '49099 人工魚礁禁漁區（JSON）',
            'url' => 'https://data.moa.gov.tw/Service/OpenData/FaRss.aspx?key=015&IsTransData=1&UnitId=725',
            'raw_file' => '49099_artificial_reefs.json',
            'timeout' => 60,
            'follow_redirect' => false,
            'max_redirects' => 0,
        ],
    ];
}

function gis_open_data_raw_dir(): string
{
    return __DIR__ . '/../database/raw';
}

/**
 * 正規化來源篩選清單（合法代號：179037、49099）。
 * - null 代表不篩選（執行全部 2 來源）。
 * - 空陣列、空白代號或未支援代號一律拋出 InvalidArgumentException。
 *
 * @param array<int, mixed>|null $onlySources
 * @return array<int, string>|null
 */
function gis_open_data_normalize_source_keys(?array $onlySources): ?array
{
    if ($onlySources === null) {
        return null;
    }
    $allowed = array_map('strval', array_keys(gis_open_data_sources()));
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
 * 以 cURL 下載至暫存檔；保留 SSL 憑證驗證、僅允許 HTTPS、禁用連線重用。
 * 注意：PHP 8.6 不呼叫已棄用的 curl_close()。
 *
 * @return array{ok:bool,http_code:int,bytes:int,effective_url:string,redirect_count:int,error?:string}
 */
function gis_open_data_download(
    string $url,
    string $tmpPath,
    int $timeout,
    bool $followRedirect,
    int $maxRedirects
): array {
    if (!function_exists('curl_init')) {
        return [
            'ok' => false,
            'http_code' => 0,
            'bytes' => 0,
            'effective_url' => '',
            'redirect_count' => 0,
            'error' => 'PHP cURL 擴充未啟用，無法下載官方 OpenData。',
        ];
    }

    $fp = @fopen($tmpPath, 'wb');
    if ($fp === false) {
        return [
            'ok' => false,
            'http_code' => 0,
            'bytes' => 0,
            'effective_url' => '',
            'redirect_count' => 0,
            'error' => '無法建立暫存檔：' . basename($tmpPath),
        ];
    }

    $curl = curl_init($url);
    if ($curl === false) {
        fclose($fp);
        @unlink($tmpPath);
        return [
            'ok' => false,
            'http_code' => 0,
            'bytes' => 0,
            'effective_url' => '',
            'redirect_count' => 0,
            'error' => '無法初始化 cURL 連線。',
        ];
    }

    $options = [
        CURLOPT_FILE => $fp,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_USERAGENT => 'PortDbSystem/1.0 (MOTCMPB/MOA GIS OpenData sync; educational demo)',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FORBID_REUSE => true,
        CURLOPT_HTTPHEADER => ['Accept: application/json,application/geo+json,*/*', 'Connection: close'],
        CURLOPT_FOLLOWLOCATION => $followRedirect,
        CURLOPT_MAXREDIRS => $maxRedirects,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    ];
    curl_setopt_array($curl, $options);

    $execResult = curl_exec($curl);
    $errno = curl_errno($curl);
    $curlError = curl_error($curl);
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $effectiveUrl = (string) curl_getinfo($curl, CURLINFO_EFFECTIVE_URL);
    $redirectCount = (int) curl_getinfo($curl, CURLINFO_REDIRECT_COUNT);
    fclose($fp);

    $bytes = is_file($tmpPath) ? (int) filesize($tmpPath) : 0;

    if ($execResult === false || $errno !== 0) {
        $message = '下載連線失敗（cURL errno ' . $errno . '）：' . $curlError;
        if ($errno === 60) {
            $message .= '；SSL 憑證驗證失敗，請檢查 XAMPP 的 cacert.pem 憑證設定（php.ini 的 curl.cainfo／openssl.cafile 是否指向有效憑證檔）。';
        }
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'bytes' => $bytes,
            'effective_url' => $effectiveUrl,
            'redirect_count' => $redirectCount,
            'error' => $message,
        ];
    }

    if ($httpCode !== 200) {
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'bytes' => $bytes,
            'effective_url' => $effectiveUrl,
            'redirect_count' => $redirectCount,
            'error' => 'HTTP 狀態碼非 200（實際 ' . $httpCode . '），拒絕採用下載內容。',
        ];
    }

    if ($bytes <= 0) {
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'bytes' => $bytes,
            'effective_url' => $effectiveUrl,
            'redirect_count' => $redirectCount,
            'error' => '下載檔案大小為 0 bytes，拒絕匯入。',
        ];
    }

    if (preg_match('#^https://#i', $effectiveUrl) !== 1) {
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'bytes' => $bytes,
            'effective_url' => $effectiveUrl,
            'redirect_count' => $redirectCount,
            'error' => '最終 effective URL 非 https://（實際：' . $effectiveUrl . '），拒絕採用下載內容。',
        ];
    }

    if ($redirectCount > $maxRedirects) {
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'bytes' => $bytes,
            'effective_url' => $effectiveUrl,
            'redirect_count' => $redirectCount,
            'error' => '重導向次數超過上限（' . $redirectCount . ' > ' . $maxRedirects . '），拒絕採用下載內容。',
        ];
    }

    return [
        'ok' => true,
        'http_code' => $httpCode,
        'bytes' => $bytes,
        'effective_url' => $effectiveUrl,
        'redirect_count' => $redirectCount,
    ];
}

/**
 * 檢查下載內容開頭是否為 HTML／WAF 攔截頁。
 */
function gis_open_data_assert_not_html(string $tmpPath): void
{
    $head = file_get_contents($tmpPath, false, null, 0, 2048);
    if ($head === false) {
        throw new RuntimeException('無法讀取暫存檔開頭內容。');
    }
    $headCheck = str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head;
    $trimmed = ltrim($headCheck);
    if ($trimmed !== '' && str_starts_with($trimmed, '<')) {
        throw new RuntimeException('下載內容開頭為 HTML／XML 標籤，非 JSON，拒絕匯入。');
    }
    if (preg_match('/<\s*!\s*doctype\s+html\b|<\s*html\b/i', $headCheck) === 1) {
        throw new RuntimeException('下載內容開頭含 HTML 錯誤頁或驗證頁（<!doctype html／<html），拒絕匯入。');
    }
    if (preg_match('/疑似有\s*SQL\s*Injection|Request Rejected|Web Application Firewall|Access Denied/i', $headCheck) === 1) {
        throw new RuntimeException('下載內容疑似遭 WAF／防火牆攔截，拒絕匯入。');
    }
}

/**
 * 讀取並解析 JSON 檔（UTF-8）。
 *
 * @return mixed
 */
function gis_open_data_decode_json(string $tmpPath)
{
    $raw = file_get_contents($tmpPath);
    if ($raw === false) {
        throw new RuntimeException('無法讀取暫存下載檔：' . basename($tmpPath));
    }
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);
    }
    try {
        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException('JSON 解析失敗：' . $e->getMessage());
    }
}

/**
 * Haversine 距離（公里）。
 */
function gis_haversine_km(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $earthRadiusKm = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return 2.0 * $earthRadiusKm * asin(min(1.0, sqrt($a)));
}

/**
 * 讀取 ports 表非空且有效之港心座標，依 port_code 字母序排序（等距決策用）。
 *
 * @return array<int, array{port_code:string, lat:float, lng:float}>
 */
function gis_load_ports_for_geo(PDO $pdo): array
{
    $allPorts = get_all_ports($pdo);
    $portsGeo = [];
    foreach ($allPorts as $port) {
        $code = trim((string) ($port['port_code'] ?? ''));
        if ($code === '' || !isset($port['lat'], $port['lng'])) {
            continue;
        }
        if ($port['lat'] === null || $port['lng'] === null || $port['lat'] === '' || $port['lng'] === '') {
            continue;
        }
        if (!is_numeric($port['lat']) || !is_numeric($port['lng'])) {
            continue;
        }
        $lat = (float) $port['lat'];
        $lng = (float) $port['lng'];
        if (!is_finite($lat) || !is_finite($lng)) {
            continue;
        }
        $portsGeo[] = ['port_code' => $code, 'lat' => $lat, 'lng' => $lng];
    }
    usort($portsGeo, static fn(array $a, array $b): int => strcmp($a['port_code'], $b['port_code']));
    if ($portsGeo === []) {
        throw new RuntimeException('ports 資料表沒有可用的非空座標資料。');
    }
    return $portsGeo;
}

/**
 * @param array<int, array{port_code:string, lat:float, lng:float}> $portsGeo
 * @return array<string, int>
 */
function gis_near_counts_init(array $portsGeo): array
{
    $counts = [];
    foreach ($portsGeo as $port) {
        $counts[$port['port_code']] = 0;
    }
    $counts['OTHER'] = 0;
    return $counts;
}

/**
 * 依 ports 非空座標動態計算 35 公里內最近港口（等距以 port_code 字母序）。
 *
 * @param array<int, array{port_code:string, lat:float, lng:float}> $portsGeo
 */
function gis_resolve_near_port(?float $lat, ?float $lng, array $portsGeo): string
{
    if ($lat === null || $lng === null || !is_finite($lat) || !is_finite($lng)) {
        return 'OTHER';
    }
    $bestCode = 'OTHER';
    $bestDistance = null;
    foreach ($portsGeo as $port) {
        $distance = gis_haversine_km($lat, $lng, $port['lat'], $port['lng']);
        if ($distance > GIS_NEAR_PORT_RADIUS_KM) {
            continue;
        }
        if ($bestDistance === null || $distance < $bestDistance - 1e-12) {
            $bestDistance = $distance;
            $bestCode = $port['port_code'];
            continue;
        }
        if (abs($distance - $bestDistance) <= 1e-12 && strcmp($port['port_code'], $bestCode) < 0) {
            $bestCode = $port['port_code'];
        }
    }
    return $bestCode;
}

/**
 * 遞迴收集 GeoJSON 座標中的所有合法 [lng, lat] 點。
 *
 * @param mixed $coords
 * @param array<int, array{0:float,1:float}> $points
 */
function gis_collect_geo_points($coords, array &$points): void
{
    if (!is_array($coords)) {
        return;
    }
    if (count($coords) >= 2 && !is_array($coords[0]) && !is_array($coords[1])) {
        if (is_numeric($coords[0]) && is_numeric($coords[1])) {
            $lng = (float) $coords[0];
            $lat = (float) $coords[1];
            if (is_finite($lat) && is_finite($lng) && $lat >= -90.0 && $lat <= 90.0 && $lng >= -180.0 && $lng <= 180.0) {
                $points[] = [$lng, $lat];
            }
        }
        return;
    }
    foreach ($coords as $child) {
        if (is_array($child)) {
            gis_collect_geo_points($child, $points);
        }
    }
}

/**
 * 驗證並正規化 179037 的 geometry。
 *
 * @param mixed $geometry
 * @return array{type:?string,geojson:?string,center_lat:?float,center_lng:?float,valid_points:int}
 */
function gis_normalize_geometry($geometry): array
{
    $allowedTypes = ['Point', 'MultiPoint', 'LineString', 'MultiLineString', 'Polygon', 'MultiPolygon'];
    if (!is_array($geometry) || !isset($geometry['type'], $geometry['coordinates'])) {
        return ['type' => null, 'geojson' => null, 'center_lat' => null, 'center_lng' => null, 'valid_points' => 0];
    }
    $type = (string) $geometry['type'];
    if (!in_array($type, $allowedTypes, true)) {
        return ['type' => null, 'geojson' => null, 'center_lat' => null, 'center_lng' => null, 'valid_points' => 0];
    }
    $coords = $geometry['coordinates'];
    if (!is_array($coords)) {
        return ['type' => null, 'geojson' => null, 'center_lat' => null, 'center_lng' => null, 'valid_points' => 0];
    }
    $points = [];
    gis_collect_geo_points($coords, $points);
    if ($points === []) {
        return ['type' => null, 'geojson' => null, 'center_lat' => null, 'center_lng' => null, 'valid_points' => 0];
    }
    $sumLng = 0.0;
    $sumLat = 0.0;
    foreach ($points as $pt) {
        $sumLng += $pt[0];
        $sumLat += $pt[1];
    }
    $count = count($points);
    $centerLat = $sumLat / $count;
    $centerLng = $sumLng / $count;
    $canonical = ['type' => $type, 'coordinates' => $coords];
    $geojson = json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($geojson === false) {
        return ['type' => null, 'geojson' => null, 'center_lat' => null, 'center_lng' => null, 'valid_points' => 0];
    }
    return [
        'type' => $type,
        'geojson' => $geojson,
        'center_lat' => $centerLat,
        'center_lng' => $centerLng,
        'valid_points' => $count,
    ];
}

/**
 * 解析 "Y/m/d H:i:s" 為 MySQL DATETIME 字串；空字串或無法解析回傳 null。
 */
function gis_parse_datetime(?string $value): ?string
{
    $v = trim((string) $value);
    if ($v === '') {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('Y/m/d H:i:s', $v);
    if ($dt instanceof DateTimeImmutable) {
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors === false || ((int) $errors['warning_count'] === 0 && (int) $errors['error_count'] === 0)) {
            return $dt->format('Y-m-d H:i:s');
        }
    }
    try {
        return (new DateTimeImmutable($v))->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * 僅允許 http:// 或 https:// 開頭的 URL，其餘回傳 null（防 XSS）。
 */
function gis_sanitize_url(?string $value): ?string
{
    $v = trim((string) $value);
    if ($v === '' || preg_match('#^https?://#i', $v) !== 1) {
        return null;
    }
    return mb_substr($v, 0, 500, 'UTF-8');
}

/**
 * 將字串截斷至指定長度；空字串轉 null。
 */
function gis_nullable_text(?string $value, int $maxLength): ?string
{
    $v = trim((string) $value);
    if ($v === '') {
        return null;
    }
    return mb_substr($v, 0, $maxLength, 'UTF-8');
}

/**
 * 解析 179037 GeoJSON 為唯一 feature_key 的資料列。
 *
 * @param mixed $decoded
 * @param array<int, array{port_code:string, lat:float, lng:float}> $portsGeo
 * @return array{rows:array<string,array<string,mixed>>,stats:array<string,mixed>}
 */
function gis_prepare_179037($decoded, array $portsGeo): array
{
    if (!is_array($decoded) || !isset($decoded['features']) || !is_array($decoded['features'])) {
        throw new RuntimeException('179037 JSON 缺少 features 陣列。');
    }
    $features = $decoded['features'];
    $featureCount = count($features);
    if ($featureCount <= 0) {
        throw new RuntimeException('179037 features 筆數為 0，拒絕匯入。');
    }

    $rows = [];
    $duplicates = 0;
    $badUrlCount = 0;
    $nowTs = time();

    foreach ($features as $feature) {
        if (!is_array($feature)) {
            continue;
        }
        $props = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
        // 逐筆解析 21 個屬性（部分欄位依資料表結構僅用於 feature_key 或未持久化）。
        $code = trim((string) ($props['code'] ?? ''));
        $name = trim((string) ($props['name'] ?? ''));
        $dept = trim((string) ($props['dept'] ?? ''));
        $lifetime = trim((string) ($props['lifetime'] ?? ''));
        $noticeKind = trim((string) ($props['noticekind'] ?? ''));
        $startDateRaw = trim((string) ($props['startdate'] ?? ''));
        $endDateRaw = trim((string) ($props['enddate'] ?? ''));
        $govDoc = trim((string) ($props['gov_doc'] ?? ''));
        $info = trim((string) ($props['info'] ?? ''));
        $webUrlRaw = trim((string) ($props['web_url'] ?? ''));
        $pdfUrlRaw = trim((string) ($props['pdf_url'] ?? ''));
        $otherFile = trim((string) ($props['other_file'] ?? ''));
        $ldate = trim((string) ($props['ldate'] ?? ''));
        $shapeName = trim((string) ($props['shape_name'] ?? ''));
        $shape = trim((string) ($props['shape'] ?? ''));
        $radius = trim((string) ($props['radius'] ?? ''));
        $unit = trim((string) ($props['unit'] ?? ''));
        $start = trim((string) ($props['start'] ?? ''));
        $end = trim((string) ($props['end'] ?? ''));
        $shapeStartTimes = trim((string) ($props['shape_start_times'] ?? ''));
        $shapeEndTimes = trim((string) ($props['shape_end_times'] ?? ''));
        unset($lifetime, $otherFile, $ldate, $shape, $shapeStartTimes, $shapeEndTimes);

        $geom = gis_normalize_geometry($feature['geometry'] ?? null);
        $geometryType = $geom['type'];
        $geojson = $geom['geojson'];
        $centerLat = $geom['center_lat'];
        $centerLng = $geom['center_lng'];

        if ($geometryType === null || $geojson === null) {
            $geometryType = null;
            $geojson = null;
            $centerLat = null;
            $centerLng = null;
            $nearPort = 'OTHER';
        } else {
            $nearPort = gis_resolve_near_port($centerLat, $centerLng, $portsGeo);
        }

        $webUrl = gis_sanitize_url($webUrlRaw);
        $pdfUrl = gis_sanitize_url($pdfUrlRaw);
        if ($webUrlRaw !== '' && $webUrl === null) {
            $badUrlCount++;
        }
        if ($pdfUrlRaw !== '' && $pdfUrl === null) {
            $badUrlCount++;
        }

        $startDate = gis_parse_datetime($startDateRaw);
        $endDate = gis_parse_datetime($endDateRaw);
        $isActive = ($endDate === null) || (strtotime($endDate) !== false && strtotime($endDate) >= $nowTs);

        $radiusText = null;
        if ($radius !== '') {
            $radiusText = gis_nullable_text($radius . ($unit !== '' ? ' ' . $unit : ''), 100);
        }

        $featureKey = hash(
            'sha256',
            $code . '|' . ($geojson ?? 'null') . '|' . $shapeName . '|' . $start . '|' . $end
        );

        if (isset($rows[$featureKey])) {
            $duplicates++;
        }
        $rows[$featureKey] = [
            'feature_key' => $featureKey,
            'notice_code' => gis_nullable_text($code, 50),
            'name' => gis_nullable_text($name, 500),
            'dept' => gis_nullable_text($dept, 120),
            'notice_kind' => gis_nullable_text($noticeKind, 100),
            'start_date' => $startDate,
            'end_date' => $endDate,
            'gov_doc' => gis_nullable_text($govDoc, 120),
            'info' => gis_nullable_text($info, 65535),
            'web_url' => $webUrl,
            'pdf_url' => $pdfUrl,
            'shape_name' => gis_nullable_text($shapeName, 255),
            'radius_text' => $radiusText,
            'geometry_type' => $geometryType,
            'geojson' => $geojson,
            'center_lat' => $centerLat,
            'center_lng' => $centerLng,
            'near_port' => $nearPort,
            'data_source' => 'MOTCMPB_179037',
            'is_active' => $isActive,
        ];
    }

    if ($rows === []) {
        throw new RuntimeException('179037 無任何可匯入的 feature。');
    }

    // 統計以唯一 feature_key 的實際入庫列為準，確保與資料表筆數一致。
    $geomCounts = [
        'Point' => 0,
        'LineString' => 0,
        'Polygon' => 0,
        'MultiPoint' => 0,
        'MultiLineString' => 0,
        'MultiPolygon' => 0,
        'null' => 0,
    ];
    $nearCounts = gis_near_counts_init($portsGeo);
    $activeCount = 0;
    $expiredCount = 0;
    $nullGeomCount = 0;
    foreach ($rows as $row) {
        $gt = $row['geometry_type'];
        if ($gt === null) {
            $geomCounts['null']++;
            $nullGeomCount++;
        } else {
            $geomCounts[$gt] = ($geomCounts[$gt] ?? 0) + 1;
        }
        $np = (string) $row['near_port'];
        $nearCounts[$np] = ($nearCounts[$np] ?? 0) + 1;
        if (!empty($row['is_active'])) {
            $activeCount++;
        } else {
            $expiredCount++;
        }
    }

    return [
        'rows' => $rows,
        'stats' => [
            'features' => $featureCount,
            'unique_rows' => count($rows),
            'duplicates_skipped' => $duplicates,
            'geom_counts' => $geomCounts,
            'near_counts' => $nearCounts,
            'active' => $activeCount,
            'expired' => $expiredCount,
            'null_geometry' => $nullGeomCount,
            'bad_urls' => $badUrlCount,
        ],
    ];
}

/**
 * 正規化全形／半形符號，供 DMS 解析使用。
 */
function gis_normalize_dms_text(string $raw): string
{
    $s = $raw;
    if (function_exists('mb_convert_kana')) {
        $s = mb_convert_kana($s, 'as', 'UTF-8');
    }
    $map = [
        '，' => ',',
        '、' => ',',
        '．' => '.',
        '：' => ':',
        '　' => ' ',
        '”' => '"',
        '“' => '"',
        '″' => '"',
        '’' => "'",
        '‘' => "'",
        '′' => "'",
        'º' => '°',
        '度' => '°',
        '分' => "'",
        '秒' => '"',
        '〞' => '"',
        '〝' => '"',
    ];
    return str_replace(array_keys($map), array_values($map), $s);
}

/**
 * 穩健解析 DMS 字串（相容全形／半形逗號、度分秒符號 ° ' " ′ ″），
 * 回傳依原順序配對的 WGS84 十進位座標點列表。
 *
 * @return array<int, array{lat:float,lng:float}>
 */
function gis_parse_dms_points(string $raw): array
{
    $s = gis_normalize_dms_text($raw);
    $tokens = [];
    $pattern = '/([NSEW])\s*(\d{1,3})\s*°\s*(\d{1,2})\s*\'\s*(\d{1,2}(?:\.\d+)?)\s*(?:"|\'\'|′′)?/u';
    if (preg_match_all($pattern, $s, $matches, PREG_SET_ORDER) > 0) {
        foreach ($matches as $m) {
            $tokens[] = [
                'hem' => strtoupper((string) $m[1]),
                'deg' => (int) $m[2],
                'min' => (int) $m[3],
                'sec' => (float) $m[4],
            ];
        }
    } else {
        // 後備：十進位度（例如 N25.123° E121.456°）
        $patternDec = '/([NSEW])\s*(\d{1,3}(?:\.\d+)?)\s*°?/u';
        if (preg_match_all($patternDec, $s, $matchesDec, PREG_SET_ORDER) > 0) {
            foreach ($matchesDec as $m) {
                $tokens[] = [
                    'hem' => strtoupper((string) $m[1]),
                    'deg' => (float) $m[2],
                    'min' => 0,
                    'sec' => 0.0,
                    'decimal' => true,
                ];
            }
        }
    }

    $points = [];
    $pendingLat = null;
    $pendingLng = null;
    foreach ($tokens as $tok) {
        $hem = $tok['hem'];
        $deg = (float) $tok['deg'];
        $min = (float) $tok['min'];
        $sec = (float) $tok['sec'];
        if (!empty($tok['decimal'])) {
            $value = $deg;
        } else {
            if ($min >= 60.0 || $sec >= 60.0) {
                continue;
            }
            $value = $deg + $min / 60.0 + $sec / 3600.0;
        }
        if ($hem === 'S' || $hem === 'W') {
            $value = -$value;
        }
        if ($hem === 'N' || $hem === 'S') {
            if ($value < -90.0 || $value > 90.0) {
                continue;
            }
            $pendingLat = $value;
        } else {
            if ($value < -180.0 || $value > 180.0) {
                continue;
            }
            $pendingLng = $value;
        }
        if ($pendingLat !== null && $pendingLng !== null) {
            $points[] = ['lat' => $pendingLat, 'lng' => $pendingLng];
            $pendingLat = null;
            $pendingLng = null;
        }
    }
    return $points;
}

/**
 * 以中心點與半徑（公尺）產生 32 邊形閉合 WGS84 GeoJSON Polygon（[lng, lat] 順序）。
 *
 * @return array{type:string,coordinates:array<int,array<int,array{0:float,1:float}>>}
 */
function gis_circle_polygon(float $lat, float $lng, float $radiusMeters, int $sides = 32): array
{
    $earthRadius = 6371000.0;
    $angular = $radiusMeters / $earthRadius;
    $latRad = deg2rad($lat);
    $lngRad = deg2rad($lng);
    $ring = [];
    for ($i = 0; $i < $sides; $i++) {
        $bearing = 2.0 * M_PI * $i / $sides;
        $lat2 = asin(sin($latRad) * cos($angular) + cos($latRad) * sin($angular) * cos($bearing));
        $lng2 = $lngRad + atan2(
            sin($bearing) * sin($angular) * cos($latRad),
            cos($angular) - sin($latRad) * sin($lat2)
        );
        $lngDeg = rad2deg($lng2);
        $lngDeg = fmod($lngDeg + 540.0, 360.0) - 180.0;
        $ring[] = [round($lngDeg, 7), round(rad2deg($lat2), 7)];
    }
    $ring[] = $ring[0];
    return ['type' => 'Polygon', 'coordinates' => [$ring]];
}

/**
 * 解析平均水深（僅接受單一數值，範圍字串保守回傳 null）。
 */
function gis_parse_depth(?string $value): ?float
{
    $s = trim((string) $value);
    if ($s === '') {
        return null;
    }
    $s = preg_replace('/\s*(?:M|m|公尺)\s*$/u', '', $s) ?? $s;
    if (preg_match('/^\d+(?:\.\d+)?$/', $s) === 1) {
        return (float) $s;
    }
    return null;
}

/**
 * 解析 49099 人工魚礁禁漁區 JSON 為唯一 reef_key 的資料列。
 *
 * @param mixed $decoded
 * @param array<int, array{port_code:string, lat:float, lng:float}> $portsGeo
 * @return array{rows:array<string,array<string,mixed>>,stats:array<string,mixed>}
 */
function gis_prepare_49099($decoded, array $portsGeo): array
{
    if (!is_array($decoded) || !array_is_list($decoded)) {
        throw new RuntimeException('49099 JSON 最外層必須為陣列。');
    }
    $recordCount = count($decoded);
    if ($recordCount <= 0) {
        throw new RuntimeException('49099 資料筆數為 0，拒絕匯入。');
    }

    $rows = [];
    $duplicates = 0;
    $skipped = 0;
    $polygonRadiusNm = 0;
    $polygonRadiusM = 0;
    $polygonFourPoint = 0;
    $pointCount = 0;
    $degradedCount = 0;
    $degradedReasons = [
        'radius_m' => 0,
        'other' => 0,
        'fourpoint_failed' => 0,
        'center_invalid' => 0,
        'line_buffer' => 0,
    ];
    $nearCounts = gis_near_counts_init($portsGeo);

    foreach ($decoded as $record) {
        if (!is_array($record)) {
            $skipped++;
            continue;
        }
        $countyCode = trim((string) ($record['縣市別'] ?? ''));
        $reefName = trim((string) ($record['禁漁區名稱'] ?? ''));
        if ($reefName === '') {
            $skipped++;
            continue;
        }
        $centerRaw = (string) ($record['中心位置經緯度'] ?? '');
        $avgDepthRaw = (string) ($record['平均水深'] ?? '');
        $announceDate = trim((string) ($record['公告日期'] ?? ''));
        $rangeText = trim((string) ($record['範圍'] ?? ''));
        $coordSystem = trim((string) ($record['座標系統'] ?? ''));

        $centerPoints = gis_parse_dms_points($centerRaw);
        $centerLat = null;
        $centerLng = null;
        if ($centerPoints !== []) {
            $sumLat = 0.0;
            $sumLng = 0.0;
            foreach ($centerPoints as $pt) {
                $sumLat += $pt['lat'];
                $sumLng += $pt['lng'];
            }
            $centerLat = $sumLat / count($centerPoints);
            $centerLng = $sumLng / count($centerPoints);
        }

        $geometryType = 'POINT';
        $geojsonArray = null;
        $isDegraded = false;

        $isFourPoint = str_contains($rangeText, '四點')
            || preg_match('/A\s*[、,，]\s*B\s*[、,，]\s*C\s*[、,，]\s*D/u', $rangeText) === 1;
        // id 43「以A、B兩點所連成之標示直線周圍1000公尺以內水域均屬之」為直線緩衝，
        // 無單一中心半徑語意，保守維持中心 Point（不臆造多邊形）。
        $isLineBuffer = str_contains($rangeText, '直線')
            && preg_match('/A\s*[、,，]\s*B\s*兩點/u', $rangeText) === 1;

        if (preg_match('/半徑\s*([0-9]+(?:\.[0-9]+)?)\s*浬/u', $rangeText, $radiusMatch) === 1) {
            $radiusNm = (float) $radiusMatch[1];
            if ($centerLat !== null && $centerLng !== null && $radiusNm > 0.0) {
                $geometryType = 'POLYGON';
                $geojsonArray = gis_circle_polygon($centerLat, $centerLng, $radiusNm * 1852.0, 32);
                $polygonRadiusNm++;
            } else {
                $isDegraded = true;
                $degradedReasons['center_invalid']++;
            }
        } elseif (preg_match('/半徑\s*([0-9]+(?:\.[0-9]+)?)\s*公尺/u', $rangeText, $radiusMMatch) === 1) {
            // 階段 8D：「半徑 X 公尺」7 種文字變體（有／無逗號、範圍內／範圍以內水域均屬之）
            // 皆以中心點展開 32 邊形閉合 WGS84 Polygon；半徑防呆 1～50,000 公尺。
            $radiusM = (float) $radiusMMatch[1];
            if ($centerLat !== null && $centerLng !== null && $radiusM >= 1.0 && $radiusM <= 50000.0) {
                $geometryType = 'POLYGON';
                $geojsonArray = gis_circle_polygon($centerLat, $centerLng, $radiusM, 32);
                $polygonRadiusM++;
            } elseif ($centerLat === null || $centerLng === null) {
                $isDegraded = true;
                $degradedReasons['center_invalid']++;
            } else {
                $isDegraded = true;
                $degradedReasons['radius_m']++;
            }
        } elseif ($isFourPoint) {
            if (count($centerPoints) === 4) {
                $ring = [];
                foreach ($centerPoints as $pt) {
                    $ring[] = [round($pt['lng'], 7), round($pt['lat'], 7)];
                }
                $ring[] = $ring[0];
                $geometryType = 'POLYGON';
                $geojsonArray = ['type' => 'Polygon', 'coordinates' => [$ring]];
                $polygonFourPoint++;
            } else {
                $isDegraded = true;
                $degradedReasons['fourpoint_failed']++;
            }
        } elseif ($isLineBuffer) {
            $isDegraded = true;
            $degradedReasons['line_buffer']++;
        } else {
            $isDegraded = true;
            if (preg_match('/半徑\s*[0-9]+(?:\.[0-9]+)?\s*公尺/u', $rangeText) === 1) {
                $degradedReasons['radius_m']++;
            } else {
                $degradedReasons['other']++;
            }
        }

        if ($geometryType === 'POINT') {
            $pointCount++;
            if ($isDegraded) {
                $degradedCount++;
            }
            if ($centerLat !== null && $centerLng !== null) {
                $geojsonArray = [
                    'type' => 'Point',
                    'coordinates' => [round($centerLng, 7), round($centerLat, 7)],
                ];
            } else {
                $geojsonArray = null;
            }
        }

        $geojson = $geojsonArray !== null
            ? json_encode($geojsonArray, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        if ($geojson === false) {
            $geojson = null;
        }

        $nearPort = gis_resolve_near_port($centerLat, $centerLng, $portsGeo);
        $nearCounts[$nearPort] = ($nearCounts[$nearPort] ?? 0) + 1;

        $reefKey = hash('sha256', $countyCode . '|' . $reefName);
        if (isset($rows[$reefKey])) {
            $duplicates++;
        }
        $rows[$reefKey] = [
            'reef_key' => $reefKey,
            'county_code' => gis_nullable_text($countyCode, 20),
            'reef_name' => mb_substr($reefName, 0, 150, 'UTF-8'),
            'center_lat' => $centerLat,
            'center_lng' => $centerLng,
            'avg_depth_m' => gis_parse_depth($avgDepthRaw),
            'announce_date' => gis_nullable_text($announceDate, 20),
            'range_text' => gis_nullable_text($rangeText, 65535),
            'coord_system' => gis_nullable_text($coordSystem, 30),
            'geometry_type' => $geometryType,
            'geojson' => $geojson,
            'near_port' => $nearPort,
            'data_source' => 'MOA_49099',
        ];
    }

    if ($rows === []) {
        throw new RuntimeException('49099 無任何可匯入的人工魚礁禁漁區。');
    }

    return [
        'rows' => $rows,
        'stats' => [
            'records' => $recordCount,
            'unique_rows' => count($rows),
            'duplicates_skipped' => $duplicates,
            'skipped' => $skipped,
            'polygon_radius_nm' => $polygonRadiusNm,
            'polygon_radius_m' => $polygonRadiusM,
            'polygon_fourpoint' => $polygonFourPoint,
            'polygon' => $polygonRadiusNm + $polygonRadiusM + $polygonFourPoint,
            'point' => $pointCount,
            'degraded' => $degradedCount,
            'degraded_reasons' => $degradedReasons,
            'near_counts' => $nearCounts,
        ],
    ];
}

/**
 * 寫入 sync_logs（沿用既有慣例：SUCCESS 的備註文字存於 error_message 欄位）。
 */
function gis_write_sync_log(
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
        $stmt->bindValue(':records_processed', max(0, $recordsProcessed), PDO::PARAM_INT);
        if ($encodingDetected === null) {
            $stmt->bindValue(':encoding_detected', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':encoding_detected', mb_substr($encodingDetected, 0, 32, 'UTF-8'), PDO::PARAM_STR);
        }
        if ($note === null) {
            $stmt->bindValue(':error_message', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':error_message', $note, PDO::PARAM_STR);
        }
        $stmt->bindValue(':started_at', $startedAt, PDO::PARAM_STR);
        $stmt->bindValue(':finished_at', $finishedAt, PDO::PARAM_STR);
        $stmt->execute();
    } catch (Throwable $e) {
        // 同步紀錄寫入失敗不覆蓋原始錯誤，僅記錄於 STDERR（CLI）。
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, '[sync_gis_open_data] 寫入 sync_logs 失敗：' . $e->getMessage() . PHP_EOL);
        }
    }
}

/**
 * 逐筆 Upsert 179037 航船布告。
 *
 * @param array<string, array<string, mixed>> $rows
 * @return array{inserted:int,updated:int,unchanged:int}
 */
function gis_upsert_navigation_notices(PDO $pdo, array $rows, string $syncedAt): array
{
    $sql = 'INSERT INTO navigation_notices
                (feature_key, notice_code, name, dept, notice_kind, start_date, end_date, gov_doc, info,
                 web_url, pdf_url, shape_name, radius_text, geometry_type, geojson,
                 center_lat, center_lng, near_port, data_source, synced_at)
            VALUES
                (:feature_key, :notice_code, :name, :dept, :notice_kind, :start_date, :end_date, :gov_doc, :info,
                 :web_url, :pdf_url, :shape_name, :radius_text, :geometry_type, :geojson,
                 :center_lat, :center_lng, :near_port, :data_source, :synced_at)
            ON DUPLICATE KEY UPDATE
                notice_code = VALUES(notice_code),
                name = VALUES(name),
                dept = VALUES(dept),
                notice_kind = VALUES(notice_kind),
                start_date = VALUES(start_date),
                end_date = VALUES(end_date),
                gov_doc = VALUES(gov_doc),
                info = VALUES(info),
                web_url = VALUES(web_url),
                pdf_url = VALUES(pdf_url),
                shape_name = VALUES(shape_name),
                radius_text = VALUES(radius_text),
                geometry_type = VALUES(geometry_type),
                geojson = VALUES(geojson),
                center_lat = VALUES(center_lat),
                center_lng = VALUES(center_lng),
                near_port = VALUES(near_port),
                data_source = VALUES(data_source),
                synced_at = VALUES(synced_at)';
    $stmt = $pdo->prepare($sql);
    $inserted = 0;
    $updated = 0;
    $unchanged = 0;

    $pdo->beginTransaction();
    try {
        foreach ($rows as $row) {
            $stmt->bindValue(':feature_key', (string) $row['feature_key'], PDO::PARAM_STR);
            $stmt->bindValue(':notice_code', $row['notice_code'], $row['notice_code'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':name', $row['name'], $row['name'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':dept', $row['dept'], $row['dept'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':notice_kind', $row['notice_kind'], $row['notice_kind'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':start_date', $row['start_date'], $row['start_date'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':end_date', $row['end_date'], $row['end_date'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':gov_doc', $row['gov_doc'], $row['gov_doc'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':info', $row['info'], $row['info'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':web_url', $row['web_url'], $row['web_url'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':pdf_url', $row['pdf_url'], $row['pdf_url'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':shape_name', $row['shape_name'], $row['shape_name'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':radius_text', $row['radius_text'], $row['radius_text'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':geometry_type', $row['geometry_type'], $row['geometry_type'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':geojson', $row['geojson'], $row['geojson'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(
                ':center_lat',
                $row['center_lat'] === null ? null : sprintf('%.7F', (float) $row['center_lat']),
                $row['center_lat'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR
            );
            $stmt->bindValue(
                ':center_lng',
                $row['center_lng'] === null ? null : sprintf('%.7F', (float) $row['center_lng']),
                $row['center_lng'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR
            );
            $stmt->bindValue(':near_port', (string) $row['near_port'], PDO::PARAM_STR);
            $stmt->bindValue(':data_source', (string) $row['data_source'], PDO::PARAM_STR);
            $stmt->bindValue(':synced_at', $syncedAt, PDO::PARAM_STR);
            $stmt->execute();
            $rc = $stmt->rowCount();
            if ($rc === 1) {
                $inserted++;
            } elseif ($rc === 2) {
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
 * 逐筆 Upsert 49099 人工魚礁禁漁區。
 *
 * @param array<string, array<string, mixed>> $rows
 * @return array{inserted:int,updated:int,unchanged:int}
 */
function gis_upsert_artificial_reefs(PDO $pdo, array $rows, string $syncedAt): array
{
    $sql = 'INSERT INTO artificial_reefs
                (reef_key, county_code, reef_name, center_lat, center_lng, avg_depth_m,
                 announce_date, range_text, coord_system, geometry_type, geojson,
                 near_port, data_source, synced_at)
            VALUES
                (:reef_key, :county_code, :reef_name, :center_lat, :center_lng, :avg_depth_m,
                 :announce_date, :range_text, :coord_system, :geometry_type, :geojson,
                 :near_port, :data_source, :synced_at)
            ON DUPLICATE KEY UPDATE
                county_code = VALUES(county_code),
                reef_name = VALUES(reef_name),
                center_lat = VALUES(center_lat),
                center_lng = VALUES(center_lng),
                avg_depth_m = VALUES(avg_depth_m),
                announce_date = VALUES(announce_date),
                range_text = VALUES(range_text),
                coord_system = VALUES(coord_system),
                geometry_type = VALUES(geometry_type),
                geojson = VALUES(geojson),
                near_port = VALUES(near_port),
                data_source = VALUES(data_source),
                synced_at = VALUES(synced_at)';
    $stmt = $pdo->prepare($sql);
    $inserted = 0;
    $updated = 0;
    $unchanged = 0;

    $pdo->beginTransaction();
    try {
        foreach ($rows as $row) {
            $stmt->bindValue(':reef_key', (string) $row['reef_key'], PDO::PARAM_STR);
            $stmt->bindValue(':county_code', $row['county_code'], $row['county_code'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':reef_name', (string) $row['reef_name'], PDO::PARAM_STR);
            $stmt->bindValue(
                ':center_lat',
                $row['center_lat'] === null ? null : sprintf('%.7F', (float) $row['center_lat']),
                $row['center_lat'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR
            );
            $stmt->bindValue(
                ':center_lng',
                $row['center_lng'] === null ? null : sprintf('%.7F', (float) $row['center_lng']),
                $row['center_lng'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR
            );
            $stmt->bindValue(
                ':avg_depth_m',
                $row['avg_depth_m'] === null ? null : sprintf('%.2F', (float) $row['avg_depth_m']),
                $row['avg_depth_m'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR
            );
            $stmt->bindValue(':announce_date', $row['announce_date'], $row['announce_date'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':range_text', $row['range_text'], $row['range_text'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':coord_system', $row['coord_system'], $row['coord_system'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':geometry_type', (string) $row['geometry_type'], PDO::PARAM_STR);
            $stmt->bindValue(':geojson', $row['geojson'], $row['geojson'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':near_port', (string) $row['near_port'], PDO::PARAM_STR);
            $stmt->bindValue(':data_source', (string) $row['data_source'], PDO::PARAM_STR);
            $stmt->bindValue(':synced_at', $syncedAt, PDO::PARAM_STR);
            $stmt->execute();
            $rc = $stmt->rowCount();
            if ($rc === 1) {
                $inserted++;
            } elseif ($rc === 2) {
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
 * 組合 179037 成功備註。
 *
 * @param array<string,mixed> $stats
 * @param array{inserted:int,updated:int,unchanged:int} $import
 */
function gis_179037_success_note(int $downloadBytes, array $stats, array $import): string
{
    $geom = (array) ($stats['geom_counts'] ?? []);
    $near = (array) ($stats['near_counts'] ?? []);
    $nearParts = [];
    foreach ($near as $code => $count) {
        $nearParts[] = (string) $code . '=' . (int) $count;
    }
    $parts = [
        '下載大小=' . $downloadBytes . ' bytes',
        '來源 features=' . (int) ($stats['features'] ?? 0),
        '唯一 feature_key=' . (int) ($stats['unique_rows'] ?? 0),
        '重複略過=' . (int) ($stats['duplicates_skipped'] ?? 0),
        'geometry 分布：Point=' . (int) ($geom['Point'] ?? 0)
            . '、LineString=' . (int) ($geom['LineString'] ?? 0)
            . '、Polygon=' . (int) ($geom['Polygon'] ?? 0)
            . '、MultiPoint=' . (int) ($geom['MultiPoint'] ?? 0)
            . '、MultiLineString=' . (int) ($geom['MultiLineString'] ?? 0)
            . '、MultiPolygon=' . (int) ($geom['MultiPolygon'] ?? 0)
            . '、null=' . (int) ($geom['null'] ?? 0),
        '有效=' . (int) ($stats['active'] ?? 0),
        '過期=' . (int) ($stats['expired'] ?? 0),
        '最近港分布：' . implode('、', $nearParts),
        'geometry null 保留=' . (int) ($stats['null_geometry'] ?? 0),
        '非 http(s) URL 轉 NULL=' . (int) ($stats['bad_urls'] ?? 0),
        '新增=' . (int) ($import['inserted'] ?? 0),
        '更新=' . (int) ($import['updated'] ?? 0),
        '未變更=' . (int) ($import['unchanged'] ?? 0),
        '處理筆數=' . (int) ($stats['unique_rows'] ?? 0),
        '註記：官方 301 重導向僅允許 HTTPS；feature_key 以 code+geometry/shape_name/start/end 產生 SHA-256',
    ];
    return implode('；', $parts);
}

/**
 * 組合 49099 成功備註。
 *
 * @param array<string,mixed> $stats
 * @param array{inserted:int,updated:int,unchanged:int} $import
 */
function gis_49099_success_note(int $downloadBytes, array $stats, array $import): string
{
    $near = (array) ($stats['near_counts'] ?? []);
    $reasons = (array) ($stats['degraded_reasons'] ?? []);
    $nearParts = [];
    foreach ($near as $code => $count) {
        $nearParts[] = (string) $code . '=' . (int) $count;
    }
    $parts = [
        '下載大小=' . $downloadBytes . ' bytes',
        '來源筆數=' . (int) ($stats['records'] ?? 0),
        '唯一 reef_key=' . (int) ($stats['unique_rows'] ?? 0),
        '重複略過=' . (int) ($stats['duplicates_skipped'] ?? 0),
        'Polygon=' . (int) ($stats['polygon'] ?? 0)
            . '（半徑浬 32 邊形=' . (int) ($stats['polygon_radius_nm'] ?? 0)
            . '、半徑公尺 32 邊形=' . (int) ($stats['polygon_radius_m'] ?? 0)
            . '、四點多邊形=' . (int) ($stats['polygon_fourpoint'] ?? 0) . '）',
        'Point=' . (int) ($stats['point'] ?? 0),
        '降級=' . (int) ($stats['degraded'] ?? 0)
            . '（半徑公尺無效=' . (int) ($reasons['radius_m'] ?? 0)
            . '、其他=' . (int) ($reasons['other'] ?? 0)
            . '、四點解析失敗=' . (int) ($reasons['fourpoint_failed'] ?? 0)
            . '、中心無效=' . (int) ($reasons['center_invalid'] ?? 0)
            . '、A/B 直線緩衝=' . (int) ($reasons['line_buffer'] ?? 0) . '）',
        '最近港分布：' . implode('、', $nearParts),
        '新增=' . (int) ($import['inserted'] ?? 0),
        '更新=' . (int) ($import['updated'] ?? 0),
        '未變更=' . (int) ($import['unchanged'] ?? 0),
        '處理筆數=' . (int) ($stats['unique_rows'] ?? 0),
        '註記：半徑浬與半徑公尺（1～50,000 公尺防呆）皆產生 32 邊形閉合 Polygon；四點型完整解析 4 組 DMS 才產生 Polygon；A/B 直線緩衝（無單一中心半徑）維持中心 Point',
    ];
    return implode('；', $parts);
}

/**
 * 海域與礙航圖資同步主流程。
 *
 * @param PDO $pdo
 * @param bool $dryRun 只下載至暫存檔驗證與解析並刪除，不覆蓋 raw、不寫 DB 與 sync_logs
 * @param array<int, mixed>|null $onlySources null 執行全部 2 來源；陣列可只篩選指定合法代號
 * @param string|null $localFile 階段 8D 最小本地檔案模式：僅限 --sources=49099，
 *                               以既有本地 raw JSON 重跑（不發外部 HTTP 請求）
 * @return array<string, mixed>
 */
function sync_gis_open_data(
    PDO $pdo,
    bool $dryRun = false,
    ?array $onlySources = null,
    ?string $localFile = null
): array {
    $startedAt = date('Y-m-d H:i:s');
    $allSources = gis_open_data_sources();
    $normalizedOnlySources = gis_open_data_normalize_source_keys($onlySources);
    if ($normalizedOnlySources === null) {
        $sources = $allSources;
    } else {
        $sources = [];
        foreach ($normalizedOnlySources as $sourceKey) {
            $sources[$sourceKey] = $allSources[$sourceKey];
        }
    }
    $localFilePath = null;
    $localFileLabel = '';
    if ($localFile !== null) {
        if ($normalizedOnlySources !== ['49099']) {
            throw new InvalidArgumentException('--local-file 僅支援 --sources=49099 的本地重跑模式。');
        }
        $resolvedLocal = realpath($localFile);
        if ($resolvedLocal === false || !is_file($resolvedLocal) || !is_readable($resolvedLocal)) {
            throw new InvalidArgumentException('--local-file 指定的本地檔案不存在或不可讀。');
        }
        $localFilePath = $resolvedLocal;
        $localFileLabel = 'local-file:' . basename($resolvedLocal);
    }
    $rawDir = gis_open_data_raw_dir();
    if (!is_dir($rawDir) && !@mkdir($rawDir, 0775, true)) {
        throw new RuntimeException('無法建立原始檔目錄：' . $rawDir);
    }
    $portsGeo = gis_load_ports_for_geo($pdo);

    $results = [];
    $anySuccess = false;
    $anyValidated = false;
    $anyFailed = false;

    foreach ($sources as $key => $def) {
        $sourceKey = (string) $key;
        $sourceName = (string) ($def['source_name'] ?? ('AUTO_GIS:' . $sourceKey));
        $label = (string) ($def['label'] ?? $sourceKey);
        $url = (string) ($def['url'] ?? '');
        $rawFile = (string) ($def['raw_file'] ?? '');
        $timeout = (int) ($def['timeout'] ?? 60);
        $followRedirect = (bool) ($def['follow_redirect'] ?? false);
        $maxRedirects = (int) ($def['max_redirects'] ?? 0);
        $safeKey = preg_replace('/[^A-Za-z0-9_-]/', '_', $sourceKey) ?? 'source';
        $tmpPath = $rawDir . DIRECTORY_SEPARATOR . '.tmp_' . $safeKey . '_' . bin2hex(random_bytes(6)) . '.part';

        $downloadBytes = 0;
        $effectiveUrl = '';
        $redirectCount = 0;
        $status = 'FAILED';
        $errorMessage = null;
        $recordsProcessed = 0;
        $note = '';
        $prepared = null;
        $import = null;
        $stats = null;

        try {
            if ($url === '' || $rawFile === '') {
                throw new RuntimeException('來源定義不完整（缺少 url／raw_file）。');
            }

            if ($localFilePath !== null) {
                if ($sourceKey !== '49099') {
                    throw new RuntimeException('--local-file 僅支援 49099 來源。');
                }
                if (!@copy($localFilePath, $tmpPath)) {
                    throw new RuntimeException('本地檔案複製至暫存檔失敗：' . basename($localFilePath));
                }
                $downloadBytes = (int) (@filesize($tmpPath) ?: 0);
                $effectiveUrl = $localFileLabel;
                $redirectCount = 0;
            } else {
                $download = gis_open_data_download($url, $tmpPath, $timeout, $followRedirect, $maxRedirects);
                $downloadBytes = (int) ($download['bytes'] ?? 0);
                $effectiveUrl = (string) ($download['effective_url'] ?? '');
                $redirectCount = (int) ($download['redirect_count'] ?? 0);
                if (!$download['ok']) {
                    throw new RuntimeException((string) ($download['error'] ?? '下載失敗'));
                }
            }

            gis_open_data_assert_not_html($tmpPath);
            $decoded = gis_open_data_decode_json($tmpPath);

            if ($sourceKey === '179037') {
                $prepared = gis_prepare_179037($decoded, $portsGeo);
            } elseif ($sourceKey === '49099') {
                $prepared = gis_prepare_49099($decoded, $portsGeo);
            } else {
                throw new RuntimeException('不支援的來源代號：' . $sourceKey);
            }
            $stats = (array) $prepared['stats'];
            $rows = (array) $prepared['rows'];
            $recordsProcessed = count($rows);

            if ($dryRun) {
                if (!@unlink($tmpPath) && is_file($tmpPath)) {
                    throw new RuntimeException('--dry-run 暫存檔刪除失敗：' . basename($tmpPath));
                }
                $status = 'VALIDATED';
                if ($sourceKey === '179037') {
                    $note = '下載大小=' . $downloadBytes . ' bytes；effective URL=' . $effectiveUrl
                        . '；重導向次數=' . $redirectCount
                        . '；' . gis_179037_success_note($downloadBytes, $stats, ['inserted' => 0, 'updated' => 0, 'unchanged' => 0])
                        . '；--dry-run 驗證通過（暫存檔已刪除；未覆蓋 raw、未寫入 DB／sync_logs）';
                } else {
                    $note = '下載大小=' . $downloadBytes . ' bytes；effective URL=' . $effectiveUrl
                        . '；' . gis_49099_success_note($downloadBytes, $stats, ['inserted' => 0, 'updated' => 0, 'unchanged' => 0])
                        . '；--dry-run 驗證通過（暫存檔已刪除；未覆蓋 raw、未寫入 DB／sync_logs）';
                }
            } else {
                $targetPath = $rawDir . DIRECTORY_SEPARATOR . $rawFile;
                if (!@rename($tmpPath, $targetPath)) {
                    throw new RuntimeException('暫存檔原子替換失敗：' . basename($tmpPath) . ' → ' . $rawFile);
                }
                $syncedAt = date('Y-m-d H:i:s');
                if ($sourceKey === '179037') {
                    $import = gis_upsert_navigation_notices($pdo, $rows, $syncedAt);
                    $note = gis_179037_success_note($downloadBytes, $stats, $import);
                } else {
                    $import = gis_upsert_artificial_reefs($pdo, $rows, $syncedAt);
                    $note = gis_49099_success_note($downloadBytes, $stats, $import);
                }
                $note .= '；effective URL=' . $effectiveUrl . '；重導向次數=' . $redirectCount;
                $status = 'SUCCESS';
            }
        } catch (Throwable $e) {
            $status = 'FAILED';
            $errorMessage = $e->getMessage();
            $note = '下載大小=' . $downloadBytes . ' bytes；'
                . ($effectiveUrl !== '' ? 'effective URL=' . $effectiveUrl . '；' : '')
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
            gis_write_sync_log(
                $pdo,
                $sourceName,
                $logStatus,
                $status === 'SUCCESS' ? $recordsProcessed : 0,
                $status === 'SUCCESS' ? 'UTF-8' : null,
                $note,
                $startedAt
            );
        }

        $results[$sourceKey] = [
            'source_name' => $sourceName,
            'label' => $label,
            'url' => $localFilePath !== null ? $localFileLabel : $url,
            'raw_file' => $rawFile,
            'status' => $status,
            'download_bytes' => $downloadBytes,
            'effective_url' => $effectiveUrl,
            'redirect_count' => $redirectCount,
            'records_processed' => $recordsProcessed,
            'inserted' => $import['inserted'] ?? null,
            'updated' => $import['updated'] ?? null,
            'unchanged' => $import['unchanged'] ?? null,
            'stats' => $stats,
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
 * CLI 主流程：支援 --dry-run 與 --sources=清單。
 *
 * @param array<int,string> $argv
 */
function gis_open_data_cli_main(array $argv = []): int
{
    $dryRun = false;
    $onlySources = null;
    $localFile = null;
    foreach (array_slice($argv, 1) as $arg) {
        $argStr = (string) $arg;
        if ($argStr === '--dry-run') {
            $dryRun = true;
        } elseif (str_starts_with($argStr, '--sources=')) {
            $rawSources = substr($argStr, 10);
            try {
                $onlySources = gis_open_data_normalize_source_keys(explode(',', $rawSources));
            } catch (InvalidArgumentException $e) {
                fwrite(STDERR, '來源參數錯誤：' . $e->getMessage() . PHP_EOL);
                return 2;
            }
        } elseif (str_starts_with($argStr, '--local-file=')) {
            $localFile = substr($argStr, 13);
            if ($localFile === '') {
                fwrite(STDERR, '參數錯誤：--local-file= 不可為空。' . PHP_EOL);
                return 2;
            }
        } elseif ($argStr === '--help' || $argStr === '-h') {
            echo '用法：php scripts/sync_gis_open_data.php [--dry-run] [--sources=179037,49099] [--local-file=路徑]' . PHP_EOL;
            echo '  --dry-run      只下載至暫存檔驗證與解析並刪除，不覆蓋 database/raw、不寫入 DB／sync_logs' . PHP_EOL;
            echo '  --sources=清單 以逗號篩選來源（合法代號：179037、49099；未傳預設全部）' . PHP_EOL;
            echo '  --local-file=路徑 僅搭配 --sources=49099：以既有本地 raw JSON 重跑（不發外部 HTTP 請求）' . PHP_EOL;
            echo '  無參數         正式下載、驗證、原子替換 raw 並以 Prepared Statement 逐筆冪等 Upsert，逐來源寫入 sync_logs' . PHP_EOL;
            return 0;
        } else {
            fwrite(STDERR, '不支援的參數：' . $argStr . '（可使用 --dry-run、--sources=清單、--local-file=路徑或 --help）' . PHP_EOL);
            return 2;
        }
    }

    echo '=== 海域與礙航圖資官方直連同步（階段 8C-1：全 9 港動態歸屬；179037／49099） ===' . PHP_EOL;
    echo '執行時間：' . date('Y-m-d H:i:s') . '（Asia/Taipei）' . PHP_EOL;
    echo '模式：' . ($dryRun ? '--dry-run（只下載至暫存檔驗證與解析，不覆蓋 raw、不寫入 DB／sync_logs）' : '正式下載／驗證／原子替換／逐筆冪等 Upsert') . PHP_EOL;
    if ($onlySources !== null) {
        echo '來源篩選：' . implode(',', $onlySources) . PHP_EOL;
    }
    if ($localFile !== null) {
        echo '本地重跑模式：' . $localFile . '（不發外部 HTTP 請求）' . PHP_EOL;
    }

    try {
        $pdo = db();
    } catch (Throwable $e) {
        fwrite(STDERR, '[sync_gis_open_data] 資料庫連線失敗：' . $e->getMessage() . PHP_EOL);
        return 1;
    }

    try {
        $result = sync_gis_open_data($pdo, $dryRun, $onlySources, $localFile);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, '來源參數錯誤：' . $e->getMessage() . PHP_EOL);
        return 2;
    } catch (Throwable $e) {
        fwrite(STDERR, '[sync_gis_open_data] 執行失敗：' . $e->getMessage() . PHP_EOL);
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
        echo '  下載大小：' . (int) $src['download_bytes'] . ' bytes；effective URL：'
            . ((string) $src['effective_url'] !== '' ? (string) $src['effective_url'] : '—')
            . '；重導向次數：' . (int) $src['redirect_count'] . PHP_EOL;
        if ($src['status'] === 'SUCCESS') {
            $successCount++;
            echo '  處理筆數=' . (int) $src['records_processed']
                . '（新增=' . (int) $src['inserted']
                . '、更新=' . (int) $src['updated']
                . '、未變更=' . (int) $src['unchanged'] . '）' . PHP_EOL;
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
        echo '=== --dry-run 完成：已下載至暫存檔完成驗證與解析並刪除，未覆蓋 database/raw、未寫入 DB 與 sync_logs ===' . PHP_EOL;
    } else {
        echo '=== 海域與礙航圖資同步完成：成功 ' . $successCount . ' 來源、失敗 ' . $failedCount . ' 來源 ===' . PHP_EOL;
    }

    return $result['ok'] ? 0 : 1;
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    exit(gis_open_data_cli_main($_SERVER['argv'] ?? []));
}
