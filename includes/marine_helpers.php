<?php
declare(strict_types=1);

/**
 * 階段 7C-2／8C-2：中央氣象署即時海況／潮位實測與 Open-Meteo 預報對照共用函式。
 * 供前台 public/index.php、public/analytics.php 與 public/api_live.php 使用；
 * 所有輸出由頁面以 h() 轉義，動態港口一律以 ports 資料表／port_registry 為準。
 */

/**
 * 載入全部港口（或指定港口）的代表測站實測（marine_observations 最新有效值）
 * 及同時段 Open-Meteo 預報（weather_forecasts 最接近觀測時間之預報）。
 *
 * 階段 8C-2 起改為動態讀取 ports（目前 9 港、18 站），不再硬寫雙港；
 * 指定 $portCode 時僅回傳該港（呼叫端須先以 includes/port_registry.php 驗證白名單）。
 *
 * 若某測站最新 obs_time 的觀測值全部為 NULL（缺測），改取最近一筆至少有一項有效值的觀測，
 * 並以 latest_obs_time 保留原始最新時段以便頁面誠實標示「最新時段缺測」。
 *
 * @return array<string, array<string, mixed>>|null 查詢失敗回傳 null
 */
function marine_comparison_data(PDO $pdo, ?string $portCode = null): ?array
{
    try {
        $filterPortCode = null;
        if ($portCode !== null) {
            $normalized = strtoupper(trim($portCode));
            if ($normalized !== '' && $normalized !== 'ALL') {
                $filterPortCode = $normalized;
            }
        }

        if ($filterPortCode !== null) {
            $portStmt = $pdo->prepare(
                'SELECT id, port_code, port_name
                   FROM ports
                  WHERE port_code = :port_code
                  ORDER BY sort_order ASC
                  LIMIT 1'
            );
            $portStmt->bindValue(':port_code', $filterPortCode, PDO::PARAM_STR);
            $portStmt->execute();
            $portRows = $portStmt->fetchAll();
        } else {
            $portStmt = $pdo->prepare(
                'SELECT id, port_code, port_name
                   FROM ports
                  ORDER BY sort_order ASC, port_code ASC'
            );
            $portStmt->execute();
            $portRows = $portStmt->fetchAll();
        }

        $latestStmt = $pdo->prepare(
            'SELECT id, port_id, dataset_id, station_id, station_name, obs_type, obs_time,
                    wave_height_m, wave_period_s, wave_direction_deg, sea_temp_c,
                    tide_height_m, tide_status, wind_speed_ms,
                    raw_station_lat, raw_station_lng, distance_km, data_source, fetched_at
               FROM marine_observations
              WHERE port_id = :port_id AND obs_type = :obs_type
              ORDER BY obs_time DESC
              LIMIT 1'
        );
        $validStmt = $pdo->prepare(
            'SELECT id, port_id, dataset_id, station_id, station_name, obs_type, obs_time,
                    wave_height_m, wave_period_s, wave_direction_deg, sea_temp_c,
                    tide_height_m, tide_status, wind_speed_ms,
                    raw_station_lat, raw_station_lng, distance_km, data_source, fetched_at
               FROM marine_observations
              WHERE port_id = :port_id AND obs_type = :obs_type
                AND (wave_height_m IS NOT NULL OR wave_period_s IS NOT NULL
                     OR wave_direction_deg IS NOT NULL OR sea_temp_c IS NOT NULL
                     OR tide_height_m IS NOT NULL OR tide_status IS NOT NULL
                     OR wind_speed_ms IS NOT NULL)
              ORDER BY obs_time DESC
              LIMIT 1'
        );
        $forecastStmt = $pdo->prepare(
            'SELECT forecast_time, wave_height_m, wave_period_s, wave_direction_deg, sea_surface_temp_c
               FROM weather_forecasts
              WHERE port_id = :port_id
              ORDER BY ABS(TIMESTAMPDIFF(SECOND, forecast_time, :target_time)) ASC, forecast_time ASC
              LIMIT 1'
        );

        $result = [];
        foreach ($portRows as $port) {
            $code = (string) $port['port_code'];
            if ($filterPortCode !== null && $code !== $filterPortCode) {
                continue;
            }
            $portId = (int) $port['id'];
            $entry = [
                'port_id' => $portId,
                'port_code' => $code,
                'port_name' => (string) $port['port_name'],
                'stations' => [],
            ];

            foreach (['BUOY', 'TIDE'] as $obsType) {
                $latestStmt->execute([':port_id' => $portId, ':obs_type' => $obsType]);
                $latestRow = $latestStmt->fetch();
                if ($latestRow === false) {
                    $entry['stations'][$obsType] = null;
                    continue;
                }

                $validStmt->execute([':port_id' => $portId, ':obs_type' => $obsType]);
                $validRow = $validStmt->fetch();
                $row = $validRow !== false ? $validRow : $latestRow;
                $latestObsTime = (string) $latestRow['obs_time'];
                $shownObsTime = (string) $row['obs_time'];

                $forecastStmt->execute([
                    ':port_id' => $portId,
                    ':target_time' => $shownObsTime,
                ]);
                $forecastRow = $forecastStmt->fetch();

                $entry['stations'][$obsType] = [
                    'row' => $row,
                    'obs_time' => $shownObsTime,
                    'latest_obs_time' => $latestObsTime,
                    'latest_is_missing' => $shownObsTime !== $latestObsTime,
                    'all_missing' => $validRow === false,
                    'forecast' => $forecastRow !== false ? $forecastRow : null,
                ];
            }
            $result[$code] = $entry;
        }

        return $result;
    } catch (Throwable $e) {
        error_log('[port-db-system] 載入中央氣象署實測對照失敗：' . $e->getMessage());
        return null;
    }
}

/**
 * 格式化可為 NULL 的數值；缺測（NULL）一律顯示破折號，不顯示 0 或 -99。
 */
function marine_format_value(mixed $value, int $decimals = 2, string $suffix = ''): string
{
    if ($value === null || $value === '' || !is_numeric($value)) {
        return '—';
    }
    return number_format((float) $value, $decimals) . $suffix;
}

/**
 * 計算實測與預報差異文字（實測 − 預報）；任一缺測即顯示破折號。
 */
function marine_format_diff(mixed $observed, mixed $forecast, int $decimals = 2, string $suffix = ''): string
{
    if ($observed === null || $forecast === null || !is_numeric($observed) || !is_numeric($forecast)) {
        return '—';
    }
    $diff = (float) $observed - (float) $forecast;
    $rounded = round($diff, $decimals);
    $sign = $rounded > 0 ? '+' : ($rounded < 0 ? '−' : '±');
    return $sign . number_format(abs($rounded), $decimals) . $suffix;
}

/**
 * 判斷該測站是否完全缺測（最新有效列不存在）。
 */
function marine_is_missing_station(?array $station): bool
{
    return !is_array($station) || (bool) ($station['all_missing'] ?? false);
}
