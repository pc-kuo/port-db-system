<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';

start_session();

$includeLeaflet = true;
$pageTitle = '航道錨區地圖';

$dbError = null;
$portsData = [];
$zonesData = [];
$gisStatsError = null;
$gisStats = [
    'notices' => [
        'total' => 0,
        'active' => 0,
        'valid_geometry' => 0,
        'by_port' => [],
        'other' => 0,
        'last_synced_at' => null,
    ],
    'reefs' => [
        'total' => 0,
        'by_port' => [],
        'other' => 0,
        'last_synced_at' => null,
    ],
];

// 階段 8C-2：動態 9 港視野與 portCodes（由 ports 表建立，不再硬寫雙港）
$views = [];
$portCodes = [];

$toNullableFloat = static function (mixed $value): ?float {
    return (is_numeric($value) && $value !== '') ? (float) $value : null;
};

try {
    $pdo = db();

    // 港口清單
    $stmt = $pdo->prepare('SELECT id, port_code, port_name, lat, lng FROM ports ORDER BY sort_order ASC, id ASC');
    $stmt->execute();
    $portRows = $stmt->fetchAll();

    $latestWeatherStmt = $pdo->prepare(
        'SELECT forecast_time, wave_height_m, wave_period_s, wave_direction_deg, sea_surface_temp_c
           FROM weather_forecasts
          WHERE port_id = :port_id
          ORDER BY ABS(TIMESTAMPDIFF(SECOND, forecast_time, NOW())) ASC, forecast_time ASC
          LIMIT 1'
    );
    $incidentCountStmt = $pdo->prepare(
        "SELECT COUNT(*) AS cnt
           FROM incidents
          WHERE port_id = :port_id
            AND status IN ('OPEN', 'IN_PROGRESS')"
    );

    foreach ($portRows as $portRow) {
        $portId = (int) $portRow['id'];
        $lat = $toNullableFloat($portRow['lat']);
        $lng = $toNullableFloat($portRow['lng']);

        $latestWeatherStmt->execute([':port_id' => $portId]);
        $weatherRow = $latestWeatherStmt->fetch();

        $incidentCountStmt->execute([':port_id' => $portId]);
        $activeIncidents = (int) ($incidentCountStmt->fetchColumn() ?: 0);

        $portCode = (string) $portRow['port_code'];
        $viewKey = strtolower($portCode);
        $viewLat = $lat ?? 22.6163;
        $viewLng = $lng ?? 120.2665;
        $views[$viewKey] = ['lat' => $viewLat, 'lng' => $viewLng, 'zoom' => 12];
        $portCodes[$viewKey] = $portCode;

        $portsData[] = [
            'id' => $portId,
            'view_key' => $viewKey,
            'port_code' => $portCode,
            'port_name' => (string) $portRow['port_name'],
            'lat' => $lat,
            'lng' => $lng,
            'weather' => is_array($weatherRow) ? [
                'forecast_time' => $weatherRow['forecast_time'] !== null ? (string) $weatherRow['forecast_time'] : null,
                'wave_height_m' => $toNullableFloat($weatherRow['wave_height_m'] ?? null),
                'wave_period_s' => $toNullableFloat($weatherRow['wave_period_s'] ?? null),
                'wave_direction_deg' => $toNullableFloat($weatherRow['wave_direction_deg'] ?? null),
                'sea_surface_temp_c' => $toNullableFloat($weatherRow['sea_surface_temp_c'] ?? null),
            ] : [
                'forecast_time' => null,
                'wave_height_m' => null,
                'wave_period_s' => null,
                'wave_direction_deg' => null,
                'sea_surface_temp_c' => null,
            ],
            'active_incidents' => $activeIncidents,
        ];

    }

    // 航行區域 GeoJSON（階段 8F 已清除示範航區；若無官方圖資則為空陣列，前端預設不勾選）
    $stmt = $pdo->prepare(
        'SELECT id, port_id, zone_code, zone_name, zone_type, geojson, description
           FROM shipping_zones
          ORDER BY id ASC'
    );
    $stmt->execute();
    foreach ($stmt->fetchAll() as $zoneRow) {
        $geometry = null;
        try {
            $decoded = json_decode((string) $zoneRow['geojson'], true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded) && isset($decoded['type'])) {
                $geometry = $decoded;
            }
        } catch (Throwable $e) {
            $geometry = null;
        }

        if ($geometry === null) {
            continue;
        }

        $zonesData[] = [
            'id' => (int) $zoneRow['id'],
            'port_id' => (int) $zoneRow['port_id'],
            'zone_code' => (string) $zoneRow['zone_code'],
            'zone_name' => (string) $zoneRow['zone_name'],
            'zone_type' => (string) $zoneRow['zone_type'],
            'description' => $zoneRow['description'] !== null ? (string) $zoneRow['description'] : '',
            'geojson' => $geometry,
        ];
    }

    // 真實海域圖資統計（階段 7C-1／8C-2；動態 per-port 統計）
    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) AS total_rows,
                    COALESCE(SUM(CASE WHEN end_date IS NULL OR end_date >= NOW() THEN 1 ELSE 0 END), 0) AS active_rows,
                    COALESCE(SUM(CASE WHEN geojson IS NOT NULL AND geometry_type IS NOT NULL THEN 1 ELSE 0 END), 0) AS valid_geom_rows,
                    COALESCE(SUM(CASE WHEN near_port = 'OTHER' THEN 1 ELSE 0 END), 0) AS other_rows,
                    MAX(synced_at) AS last_synced_at
               FROM navigation_notices"
        );
        $stmt->execute();
        $row = $stmt->fetch();
        if (is_array($row)) {
            $gisStats['notices'] = [
                'total' => (int) $row['total_rows'],
                'active' => (int) $row['active_rows'],
                'valid_geometry' => (int) $row['valid_geom_rows'],
                'by_port' => [],
                'other' => (int) $row['other_rows'],
                'last_synced_at' => $row['last_synced_at'] !== null ? (string) $row['last_synced_at'] : null,
            ];
        }
        $stmt = $pdo->prepare(
            'SELECT near_port, COUNT(*) AS cnt
               FROM navigation_notices
              GROUP BY near_port'
        );
        $stmt->execute();
        foreach ($stmt->fetchAll() as $row) {
            $np = (string) $row['near_port'];
            if ($np !== 'OTHER' && $np !== '') {
                $gisStats['notices']['by_port'][$np] = (int) $row['cnt'];
            }
        }

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) AS total_rows,
                    COALESCE(SUM(CASE WHEN near_port = 'OTHER' THEN 1 ELSE 0 END), 0) AS other_rows,
                    MAX(synced_at) AS last_synced_at
               FROM artificial_reefs"
        );
        $stmt->execute();
        $row = $stmt->fetch();
        if (is_array($row)) {
            $gisStats['reefs'] = [
                'total' => (int) $row['total_rows'],
                'by_port' => [],
                'other' => (int) $row['other_rows'],
                'last_synced_at' => $row['last_synced_at'] !== null ? (string) $row['last_synced_at'] : null,
            ];
        }
        $stmt = $pdo->prepare(
            'SELECT near_port, COUNT(*) AS cnt
               FROM artificial_reefs
              GROUP BY near_port'
        );
        $stmt->execute();
        foreach ($stmt->fetchAll() as $row) {
            $np = (string) $row['near_port'];
            if ($np !== 'OTHER' && $np !== '') {
                $gisStats['reefs']['by_port'][$np] = (int) $row['cnt'];
            }
        }
    } catch (Throwable $e) {
        error_log('[public/map] 圖資統計查詢失敗: ' . $e->getMessage());
        $gisStatsError = '資料庫暫時無法讀取，請稍後再試。';
    }
} catch (Throwable $e) {
    error_log('[public/map] 地圖資料讀取失敗: ' . $e->getMessage());
    $dbError = '資料庫暫時無法讀取，請稍後再試。';
}

$mapPayload = [
    'ports' => $portsData,
    'zones' => $zonesData,
    'views' => $views,
    'apiBase' => BASE_URL . '/public/api_gis.php',
    'portCodes' => $portCodes,
    'defaultViewKey' => (string) (array_key_first($views) ?? ''),
    'gisStats' => $gisStats,
];

require __DIR__ . '/../includes/header.php';
?>
<div class="port-hero mb-4">
  <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-start gap-3">
    <div>
      <h1>航道錨區地圖</h1>
      <p>以 Leaflet 1.9.4 與 OpenStreetMap 圖磚展示官方 7 大國際商港水域界線、港口位置、最新海象預報、進行中異常通報，以及 179037 航船布告與 49099 人工魚礁禁漁區真實圖資；目前尚無免金鑰官方 TSS／錨泊區圖資。</p>
    </div>
    <div class="text-lg-end">
      <span class="badge rounded-pill text-bg-light text-dark px-3 py-2">Leaflet 1.9.4／OpenStreetMap</span>
      <div class="mt-2 small">
        <?php if ($zonesData === []): ?>
          目前尚無免金鑰官方 TSS／錨泊區圖資；7 大國際商港法定界線請檢視「官方國際商港水域界線」圖層。
        <?php else: ?>
          共 <?= h((string) count($zonesData)) ?> 筆航區圖資。
        <?php endif; ?>
        7 港官方水域界線、<?= h((string) count($portsData)) ?> 個港口、<?= h((string) $gisStats['notices']['total']) ?> 筆航船布告、<?= h((string) $gisStats['reefs']['total']) ?> 筆人工魚礁
      </div>
    </div>
  </div>
</div>

<?php if ($dbError !== null): ?>
  <div class="alert alert-danger" role="alert">
    <i class="bi bi-exclamation-triangle-fill me-1"></i>
    <strong>資料庫連線或查詢失敗：</strong><?= h($dbError) ?>
  </div>
<?php endif; ?>

<div class="alert alert-warning d-flex align-items-start gap-2" role="note">
  <i class="bi bi-exclamation-triangle-fill mt-1"></i>
  <div>
    <strong>圖層說明：</strong>目前尚無免金鑰官方 TSS／錨泊區圖資；7 大國際商港法定界線請檢視「官方國際商港水域界線」圖層（空圖層預設取消勾選、不臆造範圍）。「官方國際商港水域界線（7 港）」依交通部航港局 WGS84 座標繪製，為法定商港管制界線，<strong>非法定 TSS 分道航行區或錨泊區</strong>，國內商港布袋（TWBDA）／澎湖（TWMZG）未列入該公告；「航船布告／礙航警示（179037 官方真實）」與「人工魚礁禁漁區（49099 官方真實）」為官方 OpenData 同步之真實圖資；官方航船布告資料含 1 筆疑似負經度座標異常紀錄（資料庫原值保留），僅於前端繪製時過濾異常範圍並註明「略過 1 筆疑似官方座標異常紀錄」。圖面資訊僅供系統展示與教學參考，不得作為實際航行安全或商業營運決策之唯一依據。
  </div>
</div>

<div class="card port-card mb-3">
  <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-3">
    <div class="port-map-toolbar btn-group flex-wrap" role="group" aria-label="港區視野切換（動態 9 港）">
      <?php $firstViewKey = (string) (array_key_first($views) ?? ''); ?>
      <?php foreach ($portsData as $portButton): ?>
        <?php $btnKey = (string) $portButton['view_key']; ?>
        <button type="button" class="btn btn-sm btn-outline-primary<?= $btnKey === $firstViewKey ? ' active' : '' ?>" data-map-view="<?= h($btnKey) ?>">
          <i class="bi bi-geo-alt me-1"></i><?= h((string) $portButton['port_name']) ?>
        </button>
      <?php endforeach; ?>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-3">
      <div class="form-check form-switch mb-0">
        <input class="form-check-input" type="checkbox" role="switch" id="toggleBoundaries" checked>
        <label class="form-check-label small" for="toggleBoundaries">官方國際商港水域界線（7 港）</label>
      </div>
      <div class="form-check form-switch mb-0">
        <input class="form-check-input" type="checkbox" role="switch" id="toggleZones"<?= $zonesData !== [] ? ' checked' : '' ?>>
        <label class="form-check-label small" for="toggleZones">TSS／錨泊區圖資（<?= $zonesData !== [] ? h((string) count($zonesData)) . ' 筆' : '目前無資料' ?>）</label>
      </div>
      <div class="form-check form-switch mb-0">
        <input class="form-check-input" type="checkbox" role="switch" id="toggleNotices" checked>
        <label class="form-check-label small" for="toggleNotices">航船布告／礙航警示</label>
      </div>
      <div class="form-check form-switch mb-0">
        <input class="form-check-input" type="checkbox" role="switch" id="toggleReefs" checked>
        <label class="form-check-label small" for="toggleReefs">人工魚礁禁漁區</label>
      </div>
      <div class="d-flex align-items-center gap-2">
        <label class="small text-muted mb-0" for="noticeActive">公告範圍</label>
        <select class="form-select form-select-sm" id="noticeActive" style="width:auto">
          <option value="1" selected>只看有效公告</option>
          <option value="0">含歷史公告</option>
        </select>
      </div>
      <div class="d-flex align-items-center gap-2">
        <label class="small text-muted mb-0" for="gisScope">地理範圍</label>
        <select class="form-select form-select-sm" id="gisScope" style="width:auto">
          <option value="nearby" selected>目前港口附近</option>
          <option value="all">全台範圍</option>
        </select>
      </div>
    </div>
  </div>
</div>

<div class="card port-card mb-3">
  <div class="card-body">
    <div class="port-map-legend" aria-label="圖例">
      <div class="d-flex flex-wrap align-items-center gap-2 w-100">
        <span class="fw-semibold" style="color:#071a33">目前尚無免金鑰官方 TSS／錨泊區圖資；7 大國際商港法定界線請檢視「官方國際商港水域界線」圖層。</span>
      </div>
      <div class="d-flex flex-wrap align-items-center gap-2 w-100">
        <span class="small text-muted">TSS／錨泊區圖例（保留供未來官方圖資使用）：</span>
        <span style="color:#1d6fa5">
          <span class="port-legend-swatch dashed" style="border-color:#1d6fa5"></span>TSS 分道通航區
        </span>
        <span style="color:#2a9d8f">
          <span class="port-legend-box" style="border-color:#2a9d8f; background:rgba(42,157,143,0.25)"></span>ANCHORAGE 錨泊區
        </span>
        <span style="color:#c0392b">
          <span class="port-legend-swatch" style="border-color:#c0392b; border-top-style:dotted"></span>RESTRICTED 限制區
        </span>
      </div>
      <div class="d-flex flex-wrap align-items-center gap-2 w-100">
        <span class="fw-semibold" style="color:#071a33">官方國際商港水域界線（7 港，航港局 WGS84）：</span>
        <span style="color:#6d28d9">
          <span class="port-legend-swatch dashed" style="border-color:#6d28d9; border-top-width:4px"></span>海側開放界線（法定商港管制界線，非 TSS／錨泊區）
        </span>
      </div>
      <div class="d-flex flex-wrap align-items-center gap-2 w-100">
        <span class="fw-semibold" style="color:#071a33">其他官方圖資與港口：</span>
        <span style="color:#c2410c">
          <span class="port-legend-swatch" style="border-color:#c2410c"></span>航船布告／礙航警示（179037 官方真實）
        </span>
        <span style="color:#0f766e">
          <span class="port-legend-box" style="border-color:#0f766e; background:rgba(20,184,166,0.25)"></span>人工魚礁禁漁區（49099 官方真實）
        </span>
        <span style="color:#8a6510">
          <span class="port-legend-box" style="border-color:#071a33; border-radius:50%; background:#f4c95d"></span>港口標記
        </span>
      </div>
    </div>
  </div>
</div>

<div class="card port-card mb-3">
  <div class="card-body p-2">
    <div id="shippingMap" class="port-map" style="height: 560px;" role="application" aria-label="航道錨區地圖"></div>
  </div>
</div>

<div class="card port-card mb-3">
  <div class="card-body">
    <div class="row g-3 small">
      <div class="col-12 col-lg-6">
        <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle me-1" style="color:#c2410c"></i>航船布告／礙航警示（179037 官方真實）</div>
        <div>
          資料庫總計：<strong><?= h((string) $gisStats['notices']['total']) ?></strong> 筆
          （有效 <strong><?= h((string) $gisStats['notices']['active']) ?></strong>、具 geometry <strong><?= h((string) $gisStats['notices']['valid_geometry']) ?></strong>）
        </div>
        <div class="mt-1">
          <?php foreach ($portsData as $statPort): ?>
            <?php $sCode = (string) $statPort['port_code']; ?>
            <span class="badge text-bg-light border text-dark me-1 mb-1"><?= h($sCode) ?> <?= h((string) ($gisStats['notices']['by_port'][$sCode] ?? 0)) ?></span>
          <?php endforeach; ?>
          <span class="badge text-bg-secondary me-1 mb-1">OTHER <?= h((string) $gisStats['notices']['other']) ?></span>
        </div>
        <div class="text-muted" id="noticesLastSync">最後同步：<?= h($gisStats['notices']['last_synced_at'] ?? '尚無資料') ?></div>
        <div class="mt-1" id="noticesLayerStatus">圖層載入中…</div>
      </div>
      <div class="col-12 col-lg-6">
        <div class="fw-semibold mb-1"><i class="bi bi-water me-1" style="color:#0f766e"></i>人工魚礁禁漁區（49099 官方真實）</div>
        <div>
          資料庫總計：<strong><?= h((string) $gisStats['reefs']['total']) ?></strong> 筆
        </div>
        <div class="mt-1">
          <?php foreach ($portsData as $statPort): ?>
            <?php $sCode = (string) $statPort['port_code']; ?>
            <span class="badge text-bg-light border text-dark me-1 mb-1"><?= h($sCode) ?> <?= h((string) ($gisStats['reefs']['by_port'][$sCode] ?? 0)) ?></span>
          <?php endforeach; ?>
          <span class="badge text-bg-secondary me-1 mb-1">OTHER <?= h((string) $gisStats['reefs']['other']) ?></span>
        </div>
        <div class="text-muted" id="reefsLastSync">最後同步：<?= h($gisStats['reefs']['last_synced_at'] ?? '尚無資料') ?></div>
        <div class="mt-1" id="reefsLayerStatus">圖層載入中…</div>
      </div>
    </div>
    <div class="border-top mt-3 pt-2 small">
      <div class="fw-semibold mb-1"><i class="bi bi-bounding-box me-1" style="color:#6d28d9"></i>官方國際商港水域界線（航港局 WGS84）</div>
      <div class="text-muted">資料來源：交通部航港局〈我國國際商港區域（水域經緯度座標及港區界線）〉；法定商港管制界線，非法定 TSS／錨泊區，國內商港布袋／澎湖未列入。</div>
      <div class="mt-1" id="boundariesLayerStatus">圖層載入中…</div>
      <div class="alert alert-info py-2 px-3 mt-2 mb-0 d-none" id="boundariesNoDataNote" role="status"></div>
    </div>
    <?php if ($gisStatsError !== null): ?>
      <div class="text-danger small mt-2">圖資統計查詢失敗：<?= h($gisStatsError) ?></div>
    <?php endif; ?>
  </div>
</div>

<div class="port-data-note d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
  <span>
    <i class="bi bi-info-circle me-1"></i>官方國際商港水域界線、航船布告與人工魚礁圖層由 <code>public/api_gis.php</code> 依目前港口與範圍動態載入（不將全部筆數直接內嵌於 HTML）；點擊圖徵可檢視詳細資訊。
  </span>
  <span>
    圖磚來源：<a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">© OpenStreetMap contributors</a>（OpenStreetMap）
  </span>
</div>

<script type="application/json" id="map-data"><?= json_encode($mapPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  'use strict';
  var mapEl = document.getElementById('shippingMap');
  var dataEl = document.getElementById('map-data');
  if (!mapEl || !dataEl || !window.L) {
    return;
  }

  var payload;
  try {
    payload = JSON.parse(dataEl.textContent || '{}');
  } catch (e) {
    return;
  }

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) {
      node.className = className;
    }
    if (text !== undefined && text !== null) {
      node.textContent = String(text);
    }
    return node;
  }

  function addRow(container, label, value) {
    var row = el('div');
    row.appendChild(el('strong', '', label));
    var span = el('span', '', (value === null || value === undefined || value === '') ? '—' : String(value));
    row.appendChild(span);
    container.appendChild(row);
    return span;
  }

  function safeLink(url, text) {
    if (typeof url !== 'string' || !/^https?:\/\//i.test(url)) {
      return null;
    }
    var a = document.createElement('a');
    a.href = url;
    a.target = '_blank';
    a.rel = 'noopener noreferrer';
    a.textContent = text || url;
    return a;
  }

  function fmt(value, digits, suffix) {
    if (value === null || value === undefined || value === '' || isNaN(Number(value))) {
      return '—';
    }
    return Number(value).toFixed(digits) + suffix;
  }

  function setStatus(id, text) {
    var node = document.getElementById(id);
    if (node) {
      node.textContent = text;
    }
  }

  function buildNoticePopup(props) {
    var p = props || {};
    var wrap = el('div', 'port-marker-popup');
    wrap.appendChild(el('div', 'popup-title', '航船布告 ' + (p.notice_code || '')));
    addRow(wrap, '名稱：', p.name);
    addRow(wrap, '類型：', p.notice_kind);
    addRow(wrap, '發布單位：', p.dept);
    addRow(wrap, '期間：', (p.start_date || '未載明') + ' ～ ' + (p.end_date || '未載明'));
    addRow(wrap, '狀態：', p.is_active ? '有效' : '已過期');
    addRow(wrap, '公告文號：', p.gov_doc);
    addRow(wrap, '形狀／半徑：', [p.shape_name, p.radius_text].filter(Boolean).join('／'));
    addRow(wrap, '港口：', p.near_port);
    var infoSpan = addRow(wrap, '說明：', p.info);
    infoSpan.style.whiteSpace = 'pre-line';
    var links = el('div', 'mt-1');
    var web = safeLink(p.web_url, '原始公告連結');
    if (web) {
      links.appendChild(web);
    }
    var pdf = safeLink(p.pdf_url, 'PDF 附件');
    if (pdf) {
      if (links.childNodes.length > 0) {
        links.appendChild(document.createTextNode(' ｜ '));
      }
      links.appendChild(pdf);
    }
    if (links.childNodes.length > 0) {
      wrap.appendChild(links);
    }
    return wrap;
  }

  function buildNoticeTooltip(props) {
    var p = props || {};
    return el('span', '', (p.notice_code || '') + ' ' + (p.name || ''));
  }

  function buildReefPopup(props) {
    var p = props || {};
    var wrap = el('div', 'port-marker-popup');
    wrap.appendChild(el('div', 'popup-title', '人工魚礁禁漁區 ' + (p.reef_name || '')));
    addRow(wrap, '縣市代碼：', p.county_code);
    addRow(wrap, '平均水深：', (p.avg_depth_m === null || p.avg_depth_m === undefined) ? null : fmt(p.avg_depth_m, 2, ' m'));
    addRow(wrap, '公告日期：', p.announce_date);
    addRow(wrap, '座標系統：', p.coord_system);
    addRow(wrap, '幾何類型：', p.geometry_type);
    addRow(wrap, '港口：', p.near_port);
    var rangeSpan = addRow(wrap, '範圍：', p.range_text);
    rangeSpan.style.whiteSpace = 'pre-line';
    return wrap;
  }

  function buildReefTooltip(props) {
    var p = props || {};
    return el('span', '', p.reef_name || '');
  }

  function formatVertexOrder(order) {
    if (!Array.isArray(order)) {
      return '—';
    }
    var hasNested = order.some(function (item) {
      return Array.isArray(item);
    });
    if (hasNested) {
      return order.map(function (part) {
        return Array.isArray(part) ? part.join('→') : String(part);
      }).join(' ／ ');
    }
    return order.join('→');
  }

  function buildBoundaryPopup(props) {
    var p = props || {};
    var wrap = el('div', 'port-marker-popup');
    wrap.appendChild(el('div', 'popup-title', '官方國際商港水域界線：' + (p.port_name_zh || p.port_code || '')));
    addRow(wrap, '港口代碼：', p.port_code);
    addRow(wrap, '頂點順序：', formatVertexOrder(p.vertex_order));
    var geomSpan = addRow(wrap, '界線說明：', p.geometry_type_note);
    geomSpan.style.whiteSpace = 'pre-line';
    addRow(wrap, '來源：', p.source_title);
    var noteSpan = addRow(wrap, '備註：', p.source_note);
    noteSpan.style.whiteSpace = 'pre-line';
    wrap.appendChild(el('div', 'text-muted mt-1', '非法定 TSS／錨泊區；國內商港布袋（TWBDA）／澎湖（TWMZG）未列入此公告。'));
    return wrap;
  }

  function buildBoundaryTooltip(props) {
    var p = props || {};
    return el('span', '', (p.port_name_zh || p.port_code || '') + '（官方國際商港水域界線）');
  }

  var views = payload.views || {};
  var portCodes = payload.portCodes || {};
  var apiBase = payload.apiBase || '/port-db-system/public/api_gis.php';
  var viewKeys = Object.keys(views);
  var defaultKey = payload.defaultViewKey || viewKeys[0] || '';
  var defaultView = views[defaultKey] || { lat: 22.6163, lng: 120.2665, zoom: 12 };
  var map = window.L.map(mapEl, { scrollWheelZoom: true }).setView([defaultView.lat, defaultView.lng], defaultView.zoom);

  window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
  }).addTo(map);

  var zonesLayer = window.L.layerGroup();
  if ((payload.zones || []).length > 0) {
    zonesLayer.addTo(map);
  }
  var boundariesLayer = window.L.layerGroup().addTo(map);
  var noticesLayer = window.L.layerGroup().addTo(map);
  var reefsLayer = window.L.layerGroup().addTo(map);
  var portsLayer = window.L.layerGroup().addTo(map);

  var zoneStyles = {
    TSS: { color: '#1d6fa5', weight: 3, dashArray: '10 6', fillColor: '#1d6fa5', fillOpacity: 0.16 },
    ANCHORAGE: { color: '#2a9d8f', weight: 2.5, fillColor: '#2a9d8f', fillOpacity: 0.22 },
    RESTRICTED: { color: '#c0392b', weight: 2.5, dashArray: '2 6', fillColor: '#c0392b', fillOpacity: 0.18 }
  };
  var zoneTypeLabels = {
    TSS: '分道通航區',
    ANCHORAGE: '錨泊區',
    RESTRICTED: '限制區'
  };

  (payload.zones || []).forEach(function (zone) {
    if (!zone.geojson) {
      return;
    }
    var type = String(zone.zone_type || '');
    var style = zoneStyles[type] || zoneStyles.TSS;
    var layer = window.L.geoJSON(zone.geojson, { style: style });
    var typeLabel = zoneTypeLabels[type] || type;

    var popup = el('div', 'port-marker-popup');
    popup.appendChild(el('div', 'popup-title', zone.zone_code || ''));
    addRow(popup, '區碼：', zone.zone_code);
    addRow(popup, '名稱：', zone.zone_name);
    addRow(popup, '類型：', type + '（' + typeLabel + '）');
    addRow(popup, '說明：', zone.description || '—');
    layer.bindPopup(popup);
    layer.bindTooltip(el('span', '', (zone.zone_code || '') + ' ' + (zone.zone_name || '')), { sticky: true });
    layer.addTo(zonesLayer);
  });

  (payload.ports || []).forEach(function (port) {
    if (port.lat === null || port.lat === undefined || port.lng === null || port.lng === undefined) {
      return;
    }
    var weather = port.weather || {};
    var marker = window.L.circleMarker([port.lat, port.lng], {
      radius: 10,
      color: '#071a33',
      weight: 3,
      fillColor: '#f4c95d',
      fillOpacity: 1
    });

    var popup = el('div', 'port-marker-popup');
    popup.appendChild(el('div', 'popup-title', (port.port_name || '') + '（' + (port.port_code || '') + '）'));
    addRow(popup, '預報浪高：', fmt(weather.wave_height_m, 2, ' m'));
    addRow(popup, '浪週期：', fmt(weather.wave_period_s, 2, ' 秒'));
    addRow(popup, '浪向：', fmt(weather.wave_direction_deg, 1, '°'));
    addRow(popup, '海表溫：', fmt(weather.sea_surface_temp_c, 1, ' °C'));
    addRow(popup, '進行中異常通報：', Number(port.active_incidents || 0) + ' 件');
    var timeNote = el('div', 'text-muted mt-1', weather.forecast_time ? ('預報時間：' + weather.forecast_time) : '尚無預報資料');
    popup.appendChild(timeNote);
    marker.bindPopup(popup);
    marker.bindTooltip(el('span', 'fw-semibold', (port.port_name || '') + '（' + (port.port_code || '') + '）'), {
      permanent: true,
      direction: 'right',
      offset: [10, 0]
    });
    marker.addTo(portsLayer);
  });

  function noticeStyle(feature) {
    var active = feature && feature.properties && feature.properties.is_active;
    return {
      color: active ? '#c2410c' : '#6b7280',
      weight: 2.5,
      fillColor: active ? '#f97316' : '#9ca3af',
      fillOpacity: active ? 0.18 : 0.10,
      dashArray: active ? null : '4 4'
    };
  }

  function noticePointToLayer(feature, latlng) {
    var active = feature && feature.properties && feature.properties.is_active;
    return window.L.circleMarker(latlng, {
      radius: 6,
      color: active ? '#9a3412' : '#4b5563',
      weight: 2,
      fillColor: active ? '#f97316' : '#9ca3af',
      fillOpacity: 0.9
    });
  }

  function reefStyle() {
    return { color: '#0f766e', weight: 2.5, fillColor: '#14b8a6', fillOpacity: 0.25 };
  }

  function reefPointToLayer(feature, latlng) {
    return window.L.circleMarker(latlng, {
      radius: 6,
      color: '#0f766e',
      weight: 2,
      fillColor: '#2dd4bf',
      fillOpacity: 0.9
    });
  }

  function boundaryStyle() {
    return {
      color: '#6d28d9',
      weight: 4,
      opacity: 0.95,
      dashArray: '12 6',
      lineCap: 'round',
      lineJoin: 'round',
      fill: false
    };
  }

  var currentViewKey = defaultKey;
  var currentPortCode = portCodes[defaultKey] || '';
  var noticeActive = 1;
  var gisScope = 'nearby';
  var noticesReq = 0;
  var reefsReq = 0;
  var boundariesReq = 0;
  var domesticPortLabels = { TWBDA: '布袋港', TWMZG: '澎湖港（馬公）' };

  function setBoundariesNoDataNote(message) {
    var node = document.getElementById('boundariesNoDataNote');
    if (!node) {
      return;
    }
    var text = message ? String(message) : '';
    node.textContent = text;
    node.classList.toggle('d-none', text === '');
  }

  function updateDomesticBoundaryHint() {
    var domesticName = domesticPortLabels[currentPortCode];
    if (!domesticName) {
      if (gisScope === 'all') {
        setBoundariesNoDataNote('');
      }
      return;
    }
    if (gisScope === 'all') {
      setBoundariesNoDataNote(domesticName + '（' + currentPortCode + '）為國內商港，未列入航港局國際商港區域座標公告；目前「全台範圍」僅顯示 7 大國際商港官方水域界線。');
    } else {
      setBoundariesNoDataNote(domesticName + '（' + currentPortCode + '）為國內商港，未列入航港局國際商港區域座標公告，因此無官方水域界線資料。');
    }
  }

  function loadBoundaries() {
    var reqId = ++boundariesReq;
    var portParam = gisScope === 'all' ? 'ALL' : currentPortCode;
    var url = apiBase + '?layer=boundaries&port=' + encodeURIComponent(portParam);
    setStatus('boundariesLayerStatus', '圖層載入中…');
    setBoundariesNoDataNote('');
    fetch(url, { headers: { 'Accept': 'application/json' } })
      .then(function (res) {
        return res.json().then(function (data) {
          return { ok: res.ok, data: data };
        });
      })
      .then(function (result) {
        if (reqId !== boundariesReq) {
          return;
        }
        if (!result.ok || !result.data || !Array.isArray(result.data.features)) {
          throw new Error((result.data && result.data.error) ? result.data.error : '回應格式錯誤');
        }
        boundariesLayer.clearLayers();
        var features = result.data.features;
        if (features.length > 0) {
          var geo = window.L.geoJSON(result.data, {
            style: boundaryStyle,
            onEachFeature: function (feature, layer) {
              var props = feature.properties || {};
              layer.bindPopup(buildBoundaryPopup(props));
              layer.bindTooltip(buildBoundaryTooltip(props), { sticky: true });
            }
          });
          geo.addTo(boundariesLayer);
        }
        var count = result.data.count !== undefined ? result.data.count : features.length;
        var note = result.data.meta && result.data.meta.note ? String(result.data.meta.note) : '';
        setStatus('boundariesLayerStatus', '顯示 ' + count + ' 筆（' + (portParam === 'ALL' ? '全台範圍 7 大國際商港' : portParam + ' 官方水域界線') + '）');
        if (count === 0) {
          if (portParam === 'TWBDA' || portParam === 'TWMZG') {
            setBoundariesNoDataNote(note || ('目前港口（' + portParam + '）為國內商港，未列入航港局國際商港區域座標公告，因此無官方水域界線資料。'));
          } else if (note) {
            setBoundariesNoDataNote(note);
          }
        } else if (domesticPortLabels[currentPortCode]) {
          updateDomesticBoundaryHint();
        }
      })
      .catch(function (err) {
        if (reqId !== boundariesReq) {
          return;
        }
        boundariesLayer.clearLayers();
        setStatus('boundariesLayerStatus', '載入失敗：' + (err && err.message ? err.message : '未知錯誤'));
        setBoundariesNoDataNote('');
      });
  }

  function coordinatePairOutOfRange(coord) {
    if (!Array.isArray(coord) || coord.length < 2) {
      return false;
    }
    var lng = Number(coord[0]);
    var lat = Number(coord[1]);
    if (!isFinite(lng) || !isFinite(lat)) {
      return true;
    }
    return lng < 0 || lng > 180 || lat < -90 || lat > 90;
  }

  function coordinatesOutOfRange(coords) {
    if (!Array.isArray(coords)) {
      return false;
    }
    if (coords.length >= 2 && typeof coords[0] === 'number' && typeof coords[1] === 'number') {
      return coordinatePairOutOfRange(coords);
    }
    for (var i = 0; i < coords.length; i++) {
      if (coordinatesOutOfRange(coords[i])) {
        return true;
      }
    }
    return false;
  }

  function featureHasOutOfRangeCoordinate(feature) {
    var geometry = feature && feature.geometry;
    if (!geometry) {
      return false;
    }
    if (geometry.type === 'GeometryCollection') {
      var geometries = Array.isArray(geometry.geometries) ? geometry.geometries : [];
      for (var g = 0; g < geometries.length; g++) {
        if (coordinatesOutOfRange(geometries[g] && geometries[g].coordinates)) {
          return true;
        }
      }
      return false;
    }
    return coordinatesOutOfRange(geometry.coordinates);
  }

  function loadNotices() {
    var reqId = ++noticesReq;
    var portParam = gisScope === 'all' ? 'ALL' : currentPortCode;
    var url = apiBase + '?layer=notices&port=' + encodeURIComponent(portParam) + '&active=' + encodeURIComponent(String(noticeActive));
    setStatus('noticesLayerStatus', '圖層載入中…');
    fetch(url, { headers: { 'Accept': 'application/json' } })
      .then(function (res) {
        return res.json().then(function (data) {
          return { ok: res.ok, data: data };
        });
      })
      .then(function (result) {
        if (reqId !== noticesReq) {
          return;
        }
        if (!result.ok || !result.data || !Array.isArray(result.data.features)) {
          throw new Error((result.data && result.data.error) ? result.data.error : '回應格式錯誤');
        }
        var rawFeatures = result.data.features;
        var validFeatures = [];
        var skippedInvalidCount = 0;
        rawFeatures.forEach(function (feature) {
          if (featureHasOutOfRangeCoordinate(feature)) {
            skippedInvalidCount++;
            return;
          }
          validFeatures.push(feature);
        });
        noticesLayer.clearLayers();
        var geo = window.L.geoJSON({ type: 'FeatureCollection', features: validFeatures }, {
          style: noticeStyle,
          pointToLayer: noticePointToLayer,
          onEachFeature: function (feature, layer) {
            var props = feature.properties || {};
            layer.bindPopup(buildNoticePopup(props));
            layer.bindTooltip(buildNoticeTooltip(props), { sticky: true });
          }
        });
        geo.addTo(noticesLayer);
        var baseCount = result.data.count !== undefined ? Number(result.data.count) : rawFeatures.length;
        if (!isFinite(baseCount) || baseCount < validFeatures.length) {
          baseCount = validFeatures.length;
        }
        var count = Math.max(0, baseCount - skippedInvalidCount);
        var label = '顯示 ' + count + ' 筆（' + (portParam === 'ALL' ? '全台範圍' : portParam + ' 附近') + '，' + (noticeActive === 1 ? '只看有效公告' : '含歷史公告') + '）';
        if (skippedInvalidCount > 0) {
          label += '；略過 ' + skippedInvalidCount + ' 筆疑似官方座標異常紀錄';
        }
        if (result.data.truncated) {
          label += '；全台範圍最多顯示 300 筆';
        }
        setStatus('noticesLayerStatus', label);
        if (result.data.synced_at) {
          setStatus('noticesLastSync', '最後同步：' + result.data.synced_at);
        }
      })
      .catch(function (err) {
        if (reqId !== noticesReq) {
          return;
        }
        noticesLayer.clearLayers();
        setStatus('noticesLayerStatus', '載入失敗：' + (err && err.message ? err.message : '未知錯誤'));
      });
  }

  function loadReefs() {
    var reqId = ++reefsReq;
    var portParam = gisScope === 'all' ? 'ALL' : currentPortCode;
    var url = apiBase + '?layer=reefs&port=' + encodeURIComponent(portParam);
    setStatus('reefsLayerStatus', '圖層載入中…');
    fetch(url, { headers: { 'Accept': 'application/json' } })
      .then(function (res) {
        return res.json().then(function (data) {
          return { ok: res.ok, data: data };
        });
      })
      .then(function (result) {
        if (reqId !== reefsReq) {
          return;
        }
        if (!result.ok || !result.data || !Array.isArray(result.data.features)) {
          throw new Error((result.data && result.data.error) ? result.data.error : '回應格式錯誤');
        }
        reefsLayer.clearLayers();
        var geo = window.L.geoJSON(result.data, {
          style: reefStyle,
          pointToLayer: reefPointToLayer,
          onEachFeature: function (feature, layer) {
            var props = feature.properties || {};
            layer.bindPopup(buildReefPopup(props));
            layer.bindTooltip(buildReefTooltip(props), { sticky: true });
          }
        });
        geo.addTo(reefsLayer);
        var count = result.data.count !== undefined ? result.data.count : result.data.features.length;
        setStatus('reefsLayerStatus', '顯示 ' + count + ' 筆（' + (portParam === 'ALL' ? '全台範圍' : portParam + ' 附近') + '）');
        if (result.data.synced_at) {
          setStatus('reefsLastSync', '最後同步：' + result.data.synced_at);
        }
      })
      .catch(function (err) {
        if (reqId !== reefsReq) {
          return;
        }
        reefsLayer.clearLayers();
        setStatus('reefsLayerStatus', '載入失敗：' + (err && err.message ? err.message : '未知錯誤'));
      });
  }

  function reloadGisLayers() {
    var boundariesToggle = document.getElementById('toggleBoundaries');
    if (boundariesToggle && boundariesToggle.checked) {
      loadBoundaries();
    } else {
      boundariesReq++;
      boundariesLayer.clearLayers();
      setStatus('boundariesLayerStatus', '圖層已關閉');
      setBoundariesNoDataNote('');
    }
    var noticesToggle = document.getElementById('toggleNotices');
    if (noticesToggle && noticesToggle.checked) {
      loadNotices();
    } else {
      noticesReq++;
      noticesLayer.clearLayers();
      setStatus('noticesLayerStatus', '圖層已關閉');
    }
    var reefsToggle = document.getElementById('toggleReefs');
    if (reefsToggle && reefsToggle.checked) {
      loadReefs();
    } else {
      reefsReq++;
      reefsLayer.clearLayers();
      setStatus('reefsLayerStatus', '圖層已關閉');
    }
  }

  var boundariesToggle = document.getElementById('toggleBoundaries');
  if (boundariesToggle) {
    boundariesToggle.addEventListener('change', function () {
      if (boundariesToggle.checked) {
        loadBoundaries();
      } else {
        boundariesReq++;
        boundariesLayer.clearLayers();
        setStatus('boundariesLayerStatus', '圖層已關閉');
        setBoundariesNoDataNote('');
      }
    });
  }

  var zonesToggle = document.getElementById('toggleZones');
  if (zonesToggle) {
    zonesToggle.addEventListener('change', function () {
      if (zonesToggle.checked) {
        zonesLayer.addTo(map);
      } else {
        map.removeLayer(zonesLayer);
      }
    });
  }

  var noticesToggle = document.getElementById('toggleNotices');
  if (noticesToggle) {
    noticesToggle.addEventListener('change', function () {
      if (noticesToggle.checked) {
        loadNotices();
      } else {
        noticesReq++;
        noticesLayer.clearLayers();
        setStatus('noticesLayerStatus', '圖層已關閉');
      }
    });
  }

  var reefsToggle = document.getElementById('toggleReefs');
  if (reefsToggle) {
    reefsToggle.addEventListener('change', function () {
      if (reefsToggle.checked) {
        loadReefs();
      } else {
        reefsReq++;
        reefsLayer.clearLayers();
        setStatus('reefsLayerStatus', '圖層已關閉');
      }
    });
  }

  var noticeActiveSelect = document.getElementById('noticeActive');
  if (noticeActiveSelect) {
    noticeActiveSelect.addEventListener('change', function () {
      noticeActive = parseInt(noticeActiveSelect.value, 10) === 0 ? 0 : 1;
      if (noticesToggle && noticesToggle.checked) {
        loadNotices();
      }
    });
  }

  var gisScopeSelect = document.getElementById('gisScope');
  if (gisScopeSelect) {
    gisScopeSelect.addEventListener('change', function () {
      gisScope = gisScopeSelect.value === 'all' ? 'all' : 'nearby';
      reloadGisLayers();
    });
  }

  var viewButtons = document.querySelectorAll('[data-map-view]');
  viewButtons.forEach(function (button) {
    button.addEventListener('click', function () {
      var key = button.getAttribute('data-map-view');
      var view = views[key];
      if (!view) {
        return;
      }
      currentViewKey = key;
      currentPortCode = portCodes[key] || '';
      map.setView([view.lat, view.lng], view.zoom, { animate: true });
      viewButtons.forEach(function (btn) {
        btn.classList.toggle('active', btn === button);
      });
      if (gisScope === 'nearby') {
        reloadGisLayers();
      } else if (boundariesToggle && boundariesToggle.checked) {
        updateDomesticBoundaryHint();
      }
    });
  });

  loadBoundaries();
  loadNotices();
  loadReefs();
});
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
