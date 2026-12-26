/* =====================================================================
   港灣動態歸檔、碼頭指泊與營運分析資料庫系統
   階段 7C-3：前台免 F5 自動刷新（每 60 秒呼叫 public/api_live.php）
   - 所有資料一律以 textContent / createElement 安全寫入 DOM
   - 分頁隱藏時暫停輪詢，回到前景且距上次更新超過 60 秒時立即補抓一次
   - in-flight guard 防止併發重複請求；失敗保留既有畫面資料並顯示低調提示
   ===================================================================== */
(function () {
  'use strict';

  var bar = document.querySelector('[data-live-refresh]');
  if (!bar) {
    return;
  }

  var endpoint = bar.getAttribute('data-live-endpoint') || '';
  var port = bar.getAttribute('data-live-port') || 'ALL';
  var limit = bar.getAttribute('data-live-limit') || '10';
  var mode = bar.getAttribute('data-live-mode') || 'dashboard';
  var updateList = bar.getAttribute('data-live-update-list') === '1';
  var initialTime = bar.getAttribute('data-live-initial-time') || '--:--:--';

  var statusEl = bar.querySelector('[data-live-status]');
  var updatedEl = bar.querySelector('[data-live-updated]');
  var syncEl = bar.querySelector('[data-live-sync]');
  var statsEl = bar.querySelector('[data-live-stats]');
  var noteEl = bar.querySelector('[data-live-note]');
  var refreshBtn = bar.querySelector('[data-live-refresh-now]');
  var toggleBtn = bar.querySelector('[data-live-toggle]');

  var INTERVAL_MS = 60000;
  var paused = false;
  var inFlight = false;
  var lastAttemptAt = Date.now();

  var moveTypeLabels = {
    ARRIVAL: '進港抵達',
    DEPARTURE: '離港出發',
    SHIFT: '碼頭移泊'
  };
  var statusLabels = {
    FORECAST: '預報中',
    BERTHED: '已靠泊',
    COMPLETED: '已完成',
    CANCELLED: '已取消'
  };
  var statusBadgeClasses = {
    FORECAST: 'text-bg-info',
    BERTHED: 'text-bg-primary',
    COMPLETED: 'text-bg-success',
    CANCELLED: 'text-bg-secondary'
  };
  var delayLevelLabels = {
    ON_TIME: '準點',
    SLIGHT_DELAY: '輕微延遲',
    MAJOR_DELAY: '重大延遲',
    PENDING: '待確認'
  };
  var delayBadgeClasses = {
    ON_TIME: 'text-bg-success',
    SLIGHT_DELAY: 'text-bg-warning',
    MAJOR_DELAY: 'text-bg-danger',
    PENDING: 'text-bg-secondary'
  };

  if (!endpoint || !statusEl) {
    return;
  }

  function clearNode(node) {
    while (node.firstChild) {
      node.removeChild(node.firstChild);
    }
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

  function badge(className, text) {
    return el('span', 'badge ' + className, text);
  }

  function isNumericValue(value) {
    return value !== null && value !== undefined && value !== '' && !isNaN(Number(value));
  }

  function fmtNumber(value) {
    if (!isNumericValue(value)) {
      return '0';
    }
    return Number(value).toLocaleString('zh-TW');
  }

  function fmtDecimal(value, digits, suffix) {
    if (!isNumericValue(value)) {
      return '—';
    }
    return Number(value).toFixed(digits) + (suffix || '');
  }

  function fmtPercent(value) {
    if (!isNumericValue(value)) {
      return '—';
    }
    return Number(value).toFixed(1) + '%';
  }

  function fmtShortDateTime(value) {
    if (!value) {
      return '—';
    }
    var s = String(value);
    return s.length >= 16 ? s.slice(0, 16) : s;
  }

  function fmtTime(value) {
    if (!value) {
      return '--:--:--';
    }
    var s = String(value);
    if (s.length >= 19 && s.charAt(10) === ' ') {
      return s.slice(11, 19);
    }
    return s;
  }

  function fmtDelayMinutes(value) {
    if (!isNumericValue(value)) {
      return '—';
    }
    var n = Number(value);
    return (n > 0 ? '+' : '') + n + ' 分鐘';
  }

  function marineValue(value, decimals, suffix) {
    if (!isNumericValue(value)) {
      return '—';
    }
    return Number(value).toFixed(decimals) + (suffix || '');
  }

  function marineDiff(observed, forecast, decimals, suffix) {
    if (!isNumericValue(observed) || !isNumericValue(forecast)) {
      return '—';
    }
    var raw = Number(observed) - Number(forecast);
    var rounded = Number(raw.toFixed(decimals));
    if (rounded > 0) {
      return '+' + Math.abs(rounded).toFixed(decimals) + (suffix || '');
    }
    if (rounded < 0) {
      return '−' + Math.abs(rounded).toFixed(decimals) + (suffix || '');
    }
    return '±' + Math.abs(rounded).toFixed(decimals) + (suffix || '');
  }

  function setStatus(state, text) {
    statusEl.textContent = text;
    statusEl.classList.remove('is-error', 'is-paused');
    if (state === 'error') {
      statusEl.classList.add('is-error');
    } else if (state === 'paused') {
      statusEl.classList.add('is-paused');
    }
  }

  function setNormalStatus() {
    if (paused) {
      setStatus('paused', '自動更新已暫停（每 60 秒）');
    } else {
      setStatus('ok', '自動更新中（每 60 秒）');
    }
  }

  function setKpi(name, text) {
    var nodes = document.querySelectorAll('[data-live-kpi="' + name + '"]');
    for (var i = 0; i < nodes.length; i++) {
      nodes[i].textContent = text;
    }
  }

  function updateKpis(kpis) {
    if (!kpis) {
      return;
    }
    setKpi('movement_total', fmtNumber(kpis.movement_total));
    setKpi('on_time_rate', fmtPercent(kpis.on_time_rate));
    setKpi('max_wave_48h', fmtDecimal(kpis.max_wave_48h, 2, ' m'));
    setKpi('active_incidents', fmtNumber(kpis.active_incidents));

    var sub = document.querySelector('[data-live-kpi-sub="on-time"]');
    if (sub) {
      sub.textContent = 'ON_TIME ' + fmtNumber(kpis.on_time_cnt) + ' 筆／已評定 '
        + fmtNumber(kpis.evaluated_cnt) + ' 筆（排除 PENDING）';
    }

    if (statsEl) {
      statsEl.textContent = '今日動態 ' + fmtNumber(kpis.today_movements)
        + ' 筆｜近 7 日 ' + fmtNumber(kpis.recent_7d_movements)
        + ' 筆｜有效礙航布告 ' + fmtNumber(kpis.active_notices)
        + ' 筆｜船舶 ' + fmtNumber(kpis.vessels_total)
        + '｜碼頭 ' + fmtNumber(kpis.berths_total);
    }
  }

  function updateLastSync(list) {
    if (!syncEl || !Array.isArray(list) || list.length === 0) {
      return;
    }
    var latest = list[0];
    if (!latest || !latest.last_success_at) {
      return;
    }
    syncEl.textContent = '最近成功同步：' + (latest.source || '—') + ' '
      + fmtShortDateTime(latest.last_success_at);
  }

  function sourceBadgeFor(movement) {
    var source = String(movement.data_source || '');
    var isDemo = source.toUpperCase() === 'DEMO_SEED';
    var label = movement.source_label || (isDemo ? '示範資料 DEMO_SEED' : '外部資料 ' + source);
    return badge(isDemo ? 'port-badge-demo' : 'port-badge-live', label);
  }

  function renderIndexMovements(list) {
    var tbody = document.querySelector('[data-live-movements]');
    if (!tbody) {
      return;
    }
    clearNode(tbody);

    if (!Array.isArray(list) || list.length === 0) {
      var emptyTr = document.createElement('tr');
      var emptyTd = el('td', '', '');
      emptyTd.colSpan = 7;
      var emptyBox = el('div', 'port-empty-state');
      emptyBox.appendChild(el('i', 'bi bi-inbox'));
      emptyBox.appendChild(el('div', 'fw-semibold', '目前尚無船舶動態資料'));
      emptyBox.appendChild(el('div', 'small mt-1', '請確認資料是否已匯入或同步。'));
      emptyTd.appendChild(emptyBox);
      emptyTr.appendChild(emptyTd);
      tbody.appendChild(emptyTr);
      return;
    }

    list.forEach(function (m) {
      var tr = document.createElement('tr');

      var tdTime = el('td', 'text-nowrap');
      tdTime.appendChild(el('div', 'fw-semibold', fmtShortDateTime(m.actual_time || m.scheduled_time)));
      if (m.actual_time && m.scheduled_time) {
        tdTime.appendChild(el('div', 'small text-muted', '表定 ' + fmtShortDateTime(m.scheduled_time)));
      }
      tr.appendChild(tdTime);

      var tdPort = el('td', 'text-nowrap');
      tdPort.appendChild(el('div', '', m.port_name));
      tdPort.appendChild(el('div', 'small text-muted', m.port_code));
      tr.appendChild(tdPort);

      var tdVessel = document.createElement('td');
      tdVessel.appendChild(el('div', 'fw-semibold', m.vessel_name));
      var vesselMeta = m.vessel_type || '—';
      if (m.imo_no) {
        vesselMeta += '｜IMO ' + m.imo_no;
      }
      tdVessel.appendChild(el('div', 'small text-muted', vesselMeta));
      tr.appendChild(tdVessel);

      var tdMove = document.createElement('td');
      tdMove.appendChild(el('div', '', m.move_type_label || moveTypeLabels[m.move_type] || m.move_type));
      var moveDetail = '碼頭：' + (m.berth_code || '—');
      if (m.prev_next_port) {
        moveDetail += '／' + m.prev_next_port;
      }
      tdMove.appendChild(el('div', 'small text-muted', moveDetail));
      tr.appendChild(tdMove);

      var tdDelay = el('td', 'text-nowrap');
      var delayLevel = m.delay_level || '';
      tdDelay.appendChild(badge(
        delayBadgeClasses[delayLevel] || 'text-bg-secondary',
        m.delay_level_label || delayLevelLabels[delayLevel] || delayLevel
      ));
      tdDelay.appendChild(el('div', 'small text-muted mt-1', fmtDelayMinutes(m.delay_minutes)));
      tr.appendChild(tdDelay);

      var tdStatus = el('td', 'text-nowrap');
      var status = m.status || '';
      tdStatus.appendChild(badge(
        statusBadgeClasses[status] || 'text-bg-secondary',
        m.status_label || statusLabels[status] || status
      ));
      tr.appendChild(tdStatus);

      var tdSource = el('td', 'text-nowrap');
      tdSource.appendChild(sourceBadgeFor(m));
      tr.appendChild(tdSource);

      tbody.appendChild(tr);
    });
  }

  function renderMovementRows(list) {
    var tbody = document.querySelector('[data-live-movements]');
    if (!tbody) {
      return;
    }
    clearNode(tbody);

    if (!Array.isArray(list) || list.length === 0) {
      var emptyTr = document.createElement('tr');
      var emptyTd = el('td', '', '');
      emptyTd.colSpan = 8;
      var emptyBox = el('div', 'port-empty-state');
      emptyBox.appendChild(el('i', 'bi bi-inbox'));
      emptyBox.appendChild(el('div', 'fw-semibold', '查無符合條件的船舶動態'));
      emptyBox.appendChild(el('div', 'small mt-1', '請調整港口、日期區間或關鍵字條件後再試。'));
      emptyTd.appendChild(emptyBox);
      emptyTr.appendChild(emptyTd);
      tbody.appendChild(emptyTr);
      return;
    }

    list.forEach(function (m) {
      var tr = document.createElement('tr');

      var tdTime = el('td', 'text-nowrap');
      var scheduledLine = document.createElement('div');
      scheduledLine.appendChild(el('span', 'small text-muted', '表定'));
      scheduledLine.appendChild(document.createTextNode(' ' + fmtShortDateTime(m.scheduled_time)));
      tdTime.appendChild(scheduledLine);
      var actualLine = document.createElement('div');
      actualLine.appendChild(el('span', 'small text-muted', '實際'));
      actualLine.appendChild(document.createTextNode(' ' + fmtShortDateTime(m.actual_time)));
      tdTime.appendChild(actualLine);
      tr.appendChild(tdTime);

      var tdPort = el('td', 'text-nowrap');
      tdPort.appendChild(el('div', 'fw-semibold', m.port_name));
      tdPort.appendChild(el('div', 'small text-muted', m.port_code));
      tr.appendChild(tdPort);

      var tdVessel = document.createElement('td');
      tdVessel.appendChild(el('div', 'fw-semibold', m.vessel_name));
      tdVessel.appendChild(el('div', 'small text-muted', m.vessel_type || '—'));
      tr.appendChild(tdVessel);

      var tdBerth = el('td', 'text-nowrap');
      if (m.berth_code) {
        tdBerth.appendChild(el('code', '', m.berth_code));
      } else {
        tdBerth.appendChild(el('span', 'text-muted', '—'));
      }
      tr.appendChild(tdBerth);

      var tdMove = document.createElement('td');
      tdMove.appendChild(el('div', '', m.move_type_label || moveTypeLabels[m.move_type] || m.move_type));
      tdMove.appendChild(el('div', 'small text-muted', m.prev_next_port || '—'));
      tr.appendChild(tdMove);

      var tdDelay = el('td', 'text-nowrap');
      var delayLevel = m.delay_level || '';
      tdDelay.appendChild(badge(
        delayBadgeClasses[delayLevel] || 'text-bg-secondary',
        m.delay_level_label || delayLevelLabels[delayLevel] || delayLevel
      ));
      tdDelay.appendChild(el('div', 'small text-muted mt-1', fmtDelayMinutes(m.delay_minutes)));
      tr.appendChild(tdDelay);

      var tdStatus = el('td', 'text-nowrap');
      var status = m.status || '';
      tdStatus.appendChild(badge(
        statusBadgeClasses[status] || 'text-bg-secondary',
        m.status_label || statusLabels[status] || status
      ));
      tr.appendChild(tdStatus);

      var tdSource = el('td', 'text-nowrap');
      tdSource.appendChild(sourceBadgeFor(m));
      tr.appendChild(tdSource);

      tbody.appendChild(tr);
    });
  }

  function buildMarineTable(obsType, station) {
    var responsive = el('div', 'table-responsive');
    var table = el('table', 'table table-sm port-table port-table-sm align-middle mb-0');

    var thead = document.createElement('thead');
    var headerTr = document.createElement('tr');
    ['項目', '氣象署實測', 'Open-Meteo 預報', '差異（實測 − 預報）'].forEach(function (label, index) {
      var th = el('th', index === 0 ? '' : 'text-end', label);
      th.scope = 'col';
      headerTr.appendChild(th);
    });
    thead.appendChild(headerTr);
    table.appendChild(thead);

    var tbody = document.createElement('tbody');
    var observed = station.observed || {};
    var forecast = station.forecast || {};

    function addRow(label, observedText, forecastText, diffText) {
      var tr = document.createElement('tr');
      tr.appendChild(el('td', '', label));
      tr.appendChild(el('td', 'text-end', observedText));
      tr.appendChild(el('td', 'text-end', forecastText));
      tr.appendChild(el('td', 'text-end', diffText));
      tbody.appendChild(tr);
    }

    if (obsType === 'BUOY') {
      addRow(
        '浪高',
        marineValue(observed.wave_height_m, 2, ' m'),
        marineValue(forecast.wave_height_m, 2, ' m'),
        marineDiff(observed.wave_height_m, forecast.wave_height_m, 2, ' m')
      );
      addRow(
        '浪週期',
        marineValue(observed.wave_period_s, 2, ' s'),
        marineValue(forecast.wave_period_s, 2, ' s'),
        marineDiff(observed.wave_period_s, forecast.wave_period_s, 2, ' s')
      );
      addRow(
        '海表溫',
        marineValue(observed.sea_temp_c, 1, ' °C'),
        marineValue(forecast.sea_surface_temp_c, 1, ' °C'),
        marineDiff(observed.sea_temp_c, forecast.sea_surface_temp_c, 1, ' °C')
      );
      addRow(
        '浪向／風速',
        '浪向 ' + marineValue(observed.wave_direction_deg, 0, '°')
          + ' ／風速 ' + marineValue(observed.wind_speed_ms, 1, ' m/s'),
        '浪向 ' + marineValue(forecast.wave_direction_deg, 0, '°'),
        '—'
      );
    } else {
      addRow('潮位', marineValue(observed.tide_height_m, 2, ' m'), '—', '—');
      addRow('潮位狀態', observed.tide_status || '—', '—', '—');
      addRow(
        '海表溫',
        marineValue(observed.sea_temp_c, 1, ' °C'),
        marineValue(forecast.sea_surface_temp_c, 1, ' °C'),
        marineDiff(observed.sea_temp_c, forecast.sea_surface_temp_c, 1, ' °C')
      );
    }

    table.appendChild(tbody);
    responsive.appendChild(table);
    return responsive;
  }

  function categoryLabel(code) {
    return String(code || '') === 'DOMESTIC' ? '國內商港' : '國際商港';
  }

  function renderPortsSummary(list) {
    var tbody = document.querySelector('[data-live-ports-summary]');
    if (!tbody || !Array.isArray(list) || list.length === 0) {
      return;
    }
    var base = endpoint.replace(/\/public\/api_live\.php(?:[?#].*)?$/, '');
    clearNode(tbody);

    list.forEach(function (p) {
      if (!p || !p.port_code) {
        return;
      }
      var tr = document.createElement('tr');
      tr.setAttribute('data-live-port-row', String(p.port_code));

      var tdPort = el('td', 'text-nowrap');
      var link = el('a', 'fw-semibold text-decoration-none', p.port_name || p.port_code);
      link.href = base + '/public/index.php?port=' + encodeURIComponent(String(p.port_code));
      tdPort.appendChild(link);
      tdPort.appendChild(el('div', 'small text-muted', p.port_code));
      tr.appendChild(tdPort);

      tr.appendChild(el('td', 'text-nowrap', categoryLabel(p.port_category)));
      tr.appendChild(el('td', 'text-end', fmtNumber(p.recent_7d_movements)));
      tr.appendChild(el('td', 'text-end', fmtNumber(p.active_notices)));
      tr.appendChild(el('td', 'text-end', fmtNumber(p.berths_total)));

      var tdMonthly = el('td', 'text-nowrap');
      if (p.has_monthly_stats && Number(p.monthly_stats_rows || 0) > 0) {
        tdMonthly.textContent = fmtNumber(p.monthly_stats_rows) + ' 筆（至 ' + (p.monthly_stats_latest || '—') + '）';
      } else {
        tdMonthly.appendChild(el('span', 'text-muted', '無月報資料'));
      }
      tr.appendChild(tdMonthly);

      var marine = p.marine || {};
      var buoy = marine.BUOY || null;
      var tide = marine.TIDE || null;
      var buoyText = buoy && !buoy.all_missing ? marineValue(buoy.wave_height_m, 2, ' m') : '—';
      if (buoy && buoy.all_missing) {
        buoyText += '（缺測）';
      }
      if (buoy && buoy.is_backup && !buoy.all_missing) {
        buoyText += '（備援）';
      }
      var tideText = tide && !tide.all_missing ? marineValue(tide.tide_height_m, 2, ' m') : '—';
      if (tide && tide.all_missing) {
        tideText += '（缺測）';
      }
      tr.appendChild(el('td', 'text-end', buoyText));
      tr.appendChild(el('td', 'text-end', tideText));
      tr.appendChild(el('td', 'text-end', marineValue(p.max_wave_48h, 2, ' m')));

      var tdStatus = el('td', 'text-nowrap');
      tdStatus.appendChild(badge(
        p.weather_badge_class || 'text-bg-secondary',
        p.weather_status_label || '無資料'
      ));
      tr.appendChild(tdStatus);

      tbody.appendChild(tr);
    });
  }

  function renderMarine(marine) {
    var host = document.querySelector('[data-live-marine]');
    if (!host || !marine || marine.ok !== true || !Array.isArray(marine.ports) || marine.ports.length === 0) {
      return;
    }
    clearNode(host);

    var row = el('div', 'row g-3');
    marine.ports.forEach(function (portEntry) {
      var col = el('div', 'col-12 col-xl-6');
      var box = el('div', 'border rounded-3 p-3 h-100');

      var header = el('div', 'd-flex flex-wrap justify-content-between align-items-center gap-2 mb-2');
      header.appendChild(el('div', 'fw-bold fs-5', portEntry.port_name || ''));
      header.appendChild(el('span', 'badge text-bg-light border text-muted', portEntry.port_code || ''));
      box.appendChild(header);

      var stations = portEntry.stations || {};
      if (!stations.BUOY && !stations.TIDE) {
        box.appendChild(el('div', 'small text-muted', '此港口尚無代表測站實測資料。'));
      }

      ['BUOY', 'TIDE'].forEach(function (obsType) {
        var station = stations[obsType];
        if (!station) {
          return;
        }
        var obsLabel = obsType === 'BUOY' ? '浮標站（海況）' : '潮位站';
        var wrap = el('div', obsType === 'TIDE' ? 'mb-0' : 'mb-3');

        var stationHeader = el('div', 'd-flex flex-wrap justify-content-between align-items-center gap-1 mb-1');
        var nameLine = el('div', 'fw-semibold small');
        var isBackup = station.is_backup === true;
        if (isBackup) {
          nameLine.appendChild(document.createTextNode(obsLabel + '：'));
          nameLine.appendChild(el(
            'span',
            'text-info-emphasis',
            '備援測站：' + (station.station_name || '—') + '（距港心 ' + marineValue(station.distance_km, 2, ' km') + '）'
          ));
          nameLine.appendChild(el(
            'span',
            'text-muted',
            '（' + (station.station_id || '—') + '；主站 ' + (station.primary_station_id || '—') + ' '
              + (station.fallback_reason_label || '主站無有效浮標值') + '）'
          ));
        } else {
          nameLine.appendChild(document.createTextNode(obsLabel + '：' + (station.station_name || '—')));
          nameLine.appendChild(el(
            'span',
            'text-muted',
            '（' + (station.station_id || '—') + '，距港心 ' + marineValue(station.distance_km, 2, ' km') + '）'
          ));
        }
        stationHeader.appendChild(nameLine);
        stationHeader.appendChild(badge(
          station.all_missing ? 'text-bg-secondary' : (isBackup ? 'text-bg-info' : 'port-badge-live'),
          station.all_missing ? '缺測' : (isBackup ? '備援實測' : '氣象署實測')
        ));
        wrap.appendChild(stationHeader);

        var meta = '觀測時間：' + fmtShortDateTime(station.obs_time);
        if (isBackup) {
          meta += '｜此為備援測站，非主站數值';
        }
        if (station.latest_is_missing) {
          meta += '｜最新時段 ' + fmtShortDateTime(station.latest_obs_time) + ' 全數缺測，改顯示最近有效觀測';
        }
        meta += '｜對照預報時間：' + (station.forecast ? fmtShortDateTime(station.forecast.forecast_time) : '—');
        wrap.appendChild(el('div', 'small text-muted mb-2', meta));

        if (station.all_missing) {
          wrap.appendChild(el('div', 'small text-muted', '此代表測站目前全數缺測（缺測值已清洗為 NULL，不以 0 或 -99 顯示）。'));
        } else {
          wrap.appendChild(buildMarineTable(obsType, station));
        }
        box.appendChild(wrap);
      });

      col.appendChild(box);
      row.appendChild(col);
    });
    host.appendChild(row);

    var note = el('div', 'port-data-note mt-3');
    note.appendChild(el('i', 'bi bi-info-circle me-1'));
    note.appendChild(document.createTextNode(
      '代表測站以 O-B0076-001 測站座標挑選各港港心 35 公里內最近浮標站與潮位站（9 港 18 主站）；另登錄 4 個備援浮標站，主站無有效浮標值或最新時段浪高／海溫缺測且有備援站有效觀測時，明示「備援測站：…（距港心 … km）」改顯示備援，不冒充主站。Open-Meteo 預報為同一小時（最接近觀測時間）之網格預報值，僅供對照。缺測欄位（例如浮標站無潮位、潮位站無浪高、最新時段全數缺測）一律顯示「—／缺測」，不顯示 -99 或假 0。'
    ));
    host.appendChild(note);
  }

  function applyPayload(data) {
    updateKpis(data.kpis);

    if (mode === 'dashboard') {
      renderPortsSummary(data.ports_summary);
      renderIndexMovements(data.latest_movements);
      renderMarine(data.marine);
      var pageTime = document.querySelector('[data-live-page-time]');
      if (pageTime && data.server_time) {
        pageTime.textContent = String(data.server_time);
      }
    } else if (mode === 'movements') {
      if (updateList) {
        if (data.kpis && data.kpis.delay_summary_total !== undefined) {
          var totalEl = document.querySelector('[data-live-total]');
          if (totalEl) {
            totalEl.textContent = fmtNumber(data.kpis.delay_summary_total);
          }
        }
        renderMovementRows(data.latest_movements);
      } else if (noteEl) {
        noteEl.textContent = '篩選檢視中，保留當前列表（僅更新狀態列）';
        noteEl.classList.remove('d-none');
      }
    }

    updateLastSync(data.last_sync);
  }

  function fetchLive(manual) {
    if (inFlight) {
      return;
    }
    if (typeof window.fetch !== 'function') {
      setStatus('error', '更新失敗，保留先前資料，將於下輪重試');
      return;
    }

    inFlight = true;
    lastAttemptAt = Date.now();
    if (refreshBtn) {
      refreshBtn.disabled = true;
    }
    if (manual) {
      setStatus('ok', '更新中…');
    }

    var controller = typeof window.AbortController !== 'undefined' ? new window.AbortController() : null;
    var abortTimer = controller
      ? window.setTimeout(function () { controller.abort(); }, 15000)
      : null;

    var url = endpoint + '?port=' + encodeURIComponent(port) + '&limit=' + encodeURIComponent(limit);
    var options = {
      method: 'GET',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'Accept': 'application/json' }
    };
    if (controller) {
      options.signal = controller.signal;
    }

    window.fetch(url, options)
      .then(function (response) {
        if (!response.ok) {
          throw new Error('HTTP ' + response.status);
        }
        return response.json();
      })
      .then(function (data) {
        if (!data || data.ok !== true) {
          throw new Error('invalid payload');
        }
        applyPayload(data);
        if (updatedEl) {
          updatedEl.textContent = '上次更新：' + fmtTime(data.server_time);
        }
        setNormalStatus();
        if (mode === 'movements' && !updateList && noteEl) {
          noteEl.textContent = '篩選檢視中，保留當前列表（僅更新狀態列）';
          noteEl.classList.remove('d-none');
        }
      })
      .catch(function () {
        setStatus('error', '更新失敗，保留先前資料，將於下輪重試');
      })
      .then(function () {
        if (abortTimer !== null) {
          window.clearTimeout(abortTimer);
        }
        inFlight = false;
        if (refreshBtn) {
          refreshBtn.disabled = false;
        }
      });
  }

  if (updatedEl) {
    updatedEl.textContent = '上次更新：' + initialTime;
  }

  if (refreshBtn) {
    refreshBtn.addEventListener('click', function () {
      fetchLive(true);
    });
  }

  if (toggleBtn) {
    toggleBtn.addEventListener('click', function () {
      paused = !paused;
      toggleBtn.textContent = paused ? '繼續自動更新' : '暫停自動更新';
      toggleBtn.setAttribute('aria-pressed', paused ? 'true' : 'false');
      if (paused) {
        setStatus('paused', '自動更新已暫停（每 60 秒）');
      } else {
        setNormalStatus();
        if (!document.hidden && !inFlight && (Date.now() - lastAttemptAt) >= INTERVAL_MS) {
          fetchLive(false);
        }
      }
    });
  }

  // 每 1 秒檢查是否已滿 60 秒（分頁隱藏或暫停時不輪詢）
  window.setInterval(function () {
    if (paused || document.hidden || inFlight) {
      return;
    }
    if ((Date.now() - lastAttemptAt) >= INTERVAL_MS) {
      fetchLive(false);
    }
  }, 1000);

  // 分頁切回前景：若距上次更新已超過 60 秒立即補抓一次
  document.addEventListener('visibilitychange', function () {
    if (document.hidden || paused || inFlight) {
      return;
    }
    if ((Date.now() - lastAttemptAt) >= INTERVAL_MS) {
      fetchLive(false);
    }
  });
})();
