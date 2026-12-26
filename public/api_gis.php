<?php
declare(strict_types=1);

/**
 * 階段 7C-1：唯讀海域與礙航圖資 GeoJSON 端點。
 *
 * - GET public/api_gis.php?layer=notices&port=ALL|{9 港代碼}&active=1|0
 * - GET public/api_gis.php?layer=reefs&port=ALL|{9 港代碼}
 * - GET public/api_gis.php?layer=boundaries&port=ALL|{9 港代碼}（階段 8E：官方 7 大國際商港水域界線）
 * - 僅回傳公開圖資欄位，不洩漏任何內部帳號或個資。
 * - 全部使用 PDO Prepared Statements；layer／port／active 皆以白名單驗證，非法參數回傳 HTTP 400 JSON。
 * - 階段 8C-2：port 白名單改由 includes/port_registry.php 動態讀取 ports（ALL＋9 港）。
 * - notices 僅回傳具合法 geometry 的公告；active=1 僅回傳未過期或 end_date 為 NULL 者；
 *   port=ALL 時最多回傳 300 筆（truncated=true），指定港口時依 near_port 篩選。
 * - boundaries 讀取受版控的 database/official_port_boundaries.geojson（WGS84）；國內商港 TWBDA／TWMZG
 *   回傳 HTTP 200 空 features 並附 meta.note 說明未列入航港局國際商港區域座標公告。
 */

date_default_timezone_set('Asia/Taipei');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/port_registry.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

/**
 * 輸出 JSON 並結束。
 *
 * @param array<string, mixed> $payload
 */
function api_gis_respond(int $status, array $payload): void
{
    http_response_code($status);
    $json = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
    if ($json === false) {
        http_response_code(500);
        echo '{"ok":false,"error":"JSON 編碼失敗。"}';
        exit;
    }
    echo $json;
    exit;
}

function api_gis_error(int $status, string $message): void
{
    api_gis_respond($status, ['ok' => false, 'error' => $message]);
}

function api_gis_sanitize_url(?string $value): ?string
{
    $v = trim((string) $value);
    if ($v === '' || preg_match('#^https?://#i', $v) !== 1) {
        return null;
    }
    return $v;
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET') {
    api_gis_error(405, '僅支援 GET 請求。');
}

$layerRaw = $_GET['layer'] ?? null;
if (!is_string($layerRaw)) {
    api_gis_error(400, '缺少或非法的 layer 參數；合法值：notices、reefs、boundaries。');
}
$layer = trim($layerRaw);
if (!in_array($layer, ['notices', 'reefs', 'boundaries'], true)) {
    api_gis_error(400, '不支援的 layer 參數；合法值：notices、reefs、boundaries。');
}

$port = 'ALL';
if (array_key_exists('port', $_GET)) {
    if (!is_string($_GET['port'])) {
        api_gis_error(400, '非法的 port 參數；合法值：ALL 或系統登錄之港口代碼。');
    }
    $port = strtoupper(trim($_GET['port']));
    if ($port === '') {
        api_gis_error(400, '非法的 port 參數；合法值：ALL 或系統登錄之港口代碼。');
    }
}

$active = 1;
if (array_key_exists('active', $_GET)) {
    if (!is_string($_GET['active'])) {
        api_gis_error(400, '非法的 active 參數；合法值：0、1。');
    }
    $activeRaw = trim($_GET['active']);
    if (!in_array($activeRaw, ['0', '1'], true)) {
        api_gis_error(400, '不支援的 active 參數；合法值：0、1。');
    }
    $active = (int) $activeRaw;
}

try {
    $pdo = db();
} catch (Throwable $e) {
    error_log('[api_gis] DB connection failed: ' . $e->getMessage());
    api_gis_error(500, '圖資查詢失敗，請稍後再試。');
}

// 動態港口白名單（ALL＋ports 表全部港口代碼，目前 9 港）
try {
    $validPortCodes = get_valid_port_codes($pdo);
} catch (Throwable $e) {
    error_log('[api_gis] port whitelist failed: ' . $e->getMessage());
    api_gis_error(500, '圖資查詢失敗，請稍後再試。');
}
if ($port !== 'ALL' && !in_array($port, $validPortCodes, true)) {
    api_gis_error(
        400,
        '不支援的 port 參數；合法值：ALL、' . implode('、', $validPortCodes) . '。'
    );
}

try {
    if ($layer === 'boundaries') {
        $boundaryPath = __DIR__ . '/../database/official_port_boundaries.geojson';
        $boundaryRaw = @file_get_contents($boundaryPath);
        if ($boundaryRaw === false) {
            throw new RuntimeException('無法讀取官方港界 GeoJSON 檔案。');
        }
        $boundaryData = json_decode($boundaryRaw, true, 512, JSON_THROW_ON_ERROR);
        if (
            !is_array($boundaryData)
            || ($boundaryData['type'] ?? '') !== 'FeatureCollection'
            || !isset($boundaryData['features'])
            || !is_array($boundaryData['features'])
        ) {
            throw new RuntimeException('官方港界 GeoJSON 格式錯誤。');
        }

        $boundaryFeatures = [];
        foreach ($boundaryData['features'] as $feature) {
            if (!is_array($feature) || ($feature['type'] ?? '') !== 'Feature') {
                continue;
            }
            $props = $feature['properties'] ?? null;
            if (!is_array($props) || !isset($props['port_code']) || !is_string($props['port_code'])) {
                continue;
            }
            $featurePort = strtoupper(trim($props['port_code']));
            if ($port !== 'ALL' && $featurePort !== $port) {
                continue;
            }
            $boundaryFeatures[] = $feature;
        }

        if ($port === 'TWBDA') {
            $boundaryNote = '布袋港（TWBDA）為國內商港，未列入交通部航港局國際商港區域座標公告，因此無官方水域界線資料。';
        } elseif ($port === 'TWMZG') {
            $boundaryNote = '澎湖港（TWMZG，馬公）為國內商港，未列入交通部航港局國際商港區域座標公告，因此無官方水域界線資料。';
        } else {
            $boundaryNote = '資料來源：交通部航港局〈我國國際商港區域（水域經緯度座標及港區界線）〉（WGS84）；本界線為法定商港管制界線，非 TSS 分道航行區或錨泊區，國內商港 TWBDA／TWMZG 未列入。';
        }

        api_gis_respond(200, [
            'type' => 'FeatureCollection',
            'layer' => 'boundaries',
            'port' => $port,
            'count' => count($boundaryFeatures),
            'meta' => ['note' => $boundaryNote],
            'features' => $boundaryFeatures,
        ]);
    }

    if ($layer === 'notices') {
        $where = ['geojson IS NOT NULL', 'geometry_type IS NOT NULL'];
        $params = [];
        if ($port !== 'ALL') {
            $where[] = 'near_port = :port';
            $params[':port'] = $port;
        }
        if ($active === 1) {
            $where[] = '(end_date IS NULL OR end_date >= NOW())';
        }
        $sql = 'SELECT id, notice_code, name, dept, notice_kind, start_date, end_date, gov_doc, info,
                       web_url, pdf_url, shape_name, radius_text, geometry_type, geojson,
                       center_lat, center_lng, near_port, synced_at,
                       (end_date IS NULL OR end_date >= NOW()) AS is_active
                  FROM navigation_notices
                 WHERE ' . implode(' AND ', $where) . '
                 ORDER BY id DESC';
        if ($port === 'ALL') {
            $sql .= ' LIMIT 300';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $features = [];
        $syncedAt = null;
        foreach ($rows as $row) {
            $geometry = json_decode((string) $row['geojson'], true);
            if (!is_array($geometry) || !isset($geometry['type'])) {
                continue;
            }
            $rowSynced = $row['synced_at'] !== null ? (string) $row['synced_at'] : null;
            if ($rowSynced !== null && ($syncedAt === null || $rowSynced > $syncedAt)) {
                $syncedAt = $rowSynced;
            }
            $features[] = [
                'type' => 'Feature',
                'geometry' => $geometry,
                'properties' => [
                    'notice_code' => $row['notice_code'] !== null ? (string) $row['notice_code'] : null,
                    'name' => $row['name'] !== null ? (string) $row['name'] : null,
                    'dept' => $row['dept'] !== null ? (string) $row['dept'] : null,
                    'notice_kind' => $row['notice_kind'] !== null ? (string) $row['notice_kind'] : null,
                    'start_date' => $row['start_date'] !== null ? (string) $row['start_date'] : null,
                    'end_date' => $row['end_date'] !== null ? (string) $row['end_date'] : null,
                    'gov_doc' => $row['gov_doc'] !== null ? (string) $row['gov_doc'] : null,
                    'info' => $row['info'] !== null ? (string) $row['info'] : null,
                    'web_url' => api_gis_sanitize_url($row['web_url'] !== null ? (string) $row['web_url'] : null),
                    'pdf_url' => api_gis_sanitize_url($row['pdf_url'] !== null ? (string) $row['pdf_url'] : null),
                    'shape_name' => $row['shape_name'] !== null ? (string) $row['shape_name'] : null,
                    'radius_text' => $row['radius_text'] !== null ? (string) $row['radius_text'] : null,
                    'geometry_type' => $row['geometry_type'] !== null ? (string) $row['geometry_type'] : null,
                    'near_port' => (string) $row['near_port'],
                    'is_active' => (int) $row['is_active'] === 1,
                ],
            ];
        }

        api_gis_respond(200, [
            'type' => 'FeatureCollection',
            'layer' => 'notices',
            'port' => $port,
            'active' => $active,
            'count' => count($features),
            'limit' => $port === 'ALL' ? 300 : null,
            'truncated' => $port === 'ALL' && count($features) >= 300,
            'synced_at' => $syncedAt,
            'features' => $features,
        ]);
    }

    // layer === 'reefs'
    $where = ['geojson IS NOT NULL'];
    $params = [];
    if ($port !== 'ALL') {
        $where[] = 'near_port = :port';
        $params[':port'] = $port;
    }
    $sql = 'SELECT id, county_code, reef_name, center_lat, center_lng, avg_depth_m,
                   announce_date, range_text, coord_system, geometry_type, geojson,
                   near_port, synced_at
              FROM artificial_reefs
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY id ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $features = [];
    $syncedAt = null;
    foreach ($rows as $row) {
        $geometry = json_decode((string) $row['geojson'], true);
        if (!is_array($geometry) || !isset($geometry['type'])) {
            continue;
        }
        $rowSynced = $row['synced_at'] !== null ? (string) $row['synced_at'] : null;
        if ($rowSynced !== null && ($syncedAt === null || $rowSynced > $syncedAt)) {
            $syncedAt = $rowSynced;
        }
        $features[] = [
            'type' => 'Feature',
            'geometry' => $geometry,
            'properties' => [
                'reef_name' => (string) $row['reef_name'],
                'county_code' => $row['county_code'] !== null ? (string) $row['county_code'] : null,
                'avg_depth_m' => $row['avg_depth_m'] !== null ? (float) $row['avg_depth_m'] : null,
                'announce_date' => $row['announce_date'] !== null ? (string) $row['announce_date'] : null,
                'range_text' => $row['range_text'] !== null ? (string) $row['range_text'] : null,
                'coord_system' => $row['coord_system'] !== null ? (string) $row['coord_system'] : null,
                'geometry_type' => (string) $row['geometry_type'],
                'near_port' => (string) $row['near_port'],
            ],
        ];
    }

    api_gis_respond(200, [
        'type' => 'FeatureCollection',
        'layer' => 'reefs',
        'port' => $port,
        'count' => count($features),
        'synced_at' => $syncedAt,
        'features' => $features,
    ]);
} catch (Throwable $e) {
    error_log('[api_gis] query failed: ' . $e->getMessage());
    api_gis_error(500, '圖資查詢失敗，請稍後再試。');
}
