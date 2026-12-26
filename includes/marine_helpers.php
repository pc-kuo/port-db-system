<?php
declare(strict_types=1);

/**
 * 階段 7C-2／8C-2／8D：中央氣象署即時海況／潮位實測與 Open-Meteo 預報對照共用函式。
 * 供前台 public/index.php、public/analytics.php 與 public/api_live.php 使用；
 * 所有輸出由頁面以 h() 轉義，動態港口一律以 ports 資料表／port_registry 為準。
 *
 * 階段 8D：port_cwa_stations 支援每港多個浮標站（1 主站 + 備援站）。
 * 前台優先顯示主站；僅當主站無有效浮標值或最新時段浪高／海溫缺測，
 * 且有備援站有效觀測時，才改顯示備援站並以 is_backup 標記，絕不冒充主站。
 */

/**
 * 載入全部港口（或指定港口）的代表測站實測（marine_observations 最新有效值）
 * 及同時段 Open-Meteo 預報（weather_forecasts 最接近觀測時間之預報）。
 *
 * 階段 8C-2 起改為動態讀取 ports（目前 9 港）；階段 8D 起依 port_cwa_stations
 * 優先選主站，必要時選備援浮標站（僅 BUOY）。指定 $portCode 時僅回傳該港
 * （呼叫端須先以 includes/port_registry.php 驗證白名單）。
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

        $stationStmt = $pdo->prepare(
            'SELECT id, port_id, obs_type, station_id, station_name, distance_km,
                    is_primary, data_source, notes
               FROM port_cwa_stations
              ORDER BY port_id ASC, obs_type ASC, is_primary DESC, distance_km ASC, station_id ASC'
        );
        $stationStmt->execute();
        $stationsByPortType = [];
        foreach ($stationStmt->fetchAll() as $stationRow) {
            $stationPortId = (int) ($stationRow['port_id'] ?? 0);
            $stationObsType = (string) ($stationRow['obs_type'] ?? '');
            if ($stationPortId <= 0 || !in_array($stationObsType, ['BUOY', 'TIDE'], true)) {
                continue;
            }
            $stationsByPortType[$stationPortId][$stationObsType][] = $stationRow;
        }

        $latestStmt = $pdo->prepare(
            'SELECT id, port_id, dataset_id, station_id, station_name, obs_type, obs_time,
                    wave_height_m, wave_period_s, wave_direction_deg, sea_temp_c,
                    tide_height_m, tide_status, wind_speed_ms,
                    raw_station_lat, raw_station_lng, distance_km, data_source, fetched_at
               FROM marine_observations
              WHERE port_id = :port_id AND obs_type = :obs_type AND station_id = :station_id
              ORDER BY obs_time DESC
              LIMIT 1'
        );
        $validStmt = $pdo->prepare(
            'SELECT id, port_id, dataset_id, station_id, station_name, obs_type, obs_time,
                    wave_height_m, wave_period_s, wave_direction_deg, sea_temp_c,
                    tide_height_m, tide_status, wind_speed_ms,
                    raw_station_lat, raw_station_lng, distance_km, data_source, fetched_at
               FROM marine_observations
              WHERE port_id = :port_id AND obs_type = :obs_type AND station_id = :station_id
                AND (wave_height_m IS NOT NULL OR wave_period_s IS NOT NULL
                     OR wave_direction_deg IS NOT NULL OR sea_temp_c IS NOT NULL
                     OR tide_height_m IS NOT NULL OR tide_status IS NOT NULL
                     OR wind_speed_ms IS NOT NULL)
              ORDER BY obs_time DESC
              LIMIT 1'
        );
        $legacyLatestStmt = $pdo->prepare(
            'SELECT id, port_id, dataset_id, station_id, station_name, obs_type, obs_time,
                    wave_height_m, wave_period_s, wave_direction_deg, sea_temp_c,
                    tide_height_m, tide_status, wind_speed_ms,
                    raw_station_lat, raw_station_lng, distance_km, data_source, fetched_at
               FROM marine_observations
              WHERE port_id = :port_id AND obs_type = :obs_type
              ORDER BY obs_time DESC
              LIMIT 1'
        );
        $legacyValidStmt = $pdo->prepare(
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

        $loadStationData = static function (array $registryRow) use ($latestStmt, $validStmt, $forecastStmt): ?array {
            $portId = (int) $registryRow['port_id'];
            $obsType = (string) $registryRow['obs_type'];
            $stationId = (string) $registryRow['station_id'];

            $latestStmt->execute([
                ':port_id' => $portId,
                ':obs_type' => $obsType,
                ':station_id' => $stationId,
            ]);
            $latestRow = $latestStmt->fetch();
            if ($latestRow === false) {
                return null;
            }

            $validStmt->execute([
                ':port_id' => $portId,
                ':obs_type' => $obsType,
                ':station_id' => $stationId,
            ]);
            $validRow = $validStmt->fetch();
            $row = $validRow !== false ? $validRow : $latestRow;
            $latestObsTime = (string) $latestRow['obs_time'];
            $shownObsTime = (string) $row['obs_time'];

            $forecastStmt->execute([
                ':port_id' => $portId,
                ':target_time' => $shownObsTime,
            ]);
            $forecastRow = $forecastStmt->fetch();

            return [
                'row' => $row,
                'obs_time' => $shownObsTime,
                'latest_obs_time' => $latestObsTime,
                'latest_is_missing' => $shownObsTime !== $latestObsTime,
                'all_missing' => $validRow === false,
                'forecast' => $forecastRow !== false ? $forecastRow : null,
                'latest_row' => $latestRow,
            ];
        };

        $loadLegacyData = static function (int $portId, string $obsType) use ($legacyLatestStmt, $legacyValidStmt, $forecastStmt): ?array {
            $legacyLatestStmt->execute([':port_id' => $portId, ':obs_type' => $obsType]);
            $latestRow = $legacyLatestStmt->fetch();
            if ($latestRow === false) {
                return null;
            }
            $legacyValidStmt->execute([':port_id' => $portId, ':obs_type' => $obsType]);
            $validRow = $legacyValidStmt->fetch();
            $row = $validRow !== false ? $validRow : $latestRow;
            $latestObsTime = (string) $latestRow['obs_time'];
            $shownObsTime = (string) $row['obs_time'];
            $forecastStmt->execute([':port_id' => $portId, ':target_time' => $shownObsTime]);
            $forecastRow = $forecastStmt->fetch();
            return [
                'row' => $row,
                'obs_time' => $shownObsTime,
                'latest_obs_time' => $latestObsTime,
                'latest_is_missing' => $shownObsTime !== $latestObsTime,
                'all_missing' => $validRow === false,
                'forecast' => $forecastRow !== false ? $forecastRow : null,
                'latest_row' => $latestRow,
            ];
        };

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
                $registryRows = $stationsByPortType[$portId][$obsType] ?? [];
                if ($registryRows === []) {
                    $legacyData = $loadLegacyData($portId, $obsType);
                    $entry['stations'][$obsType] = $legacyData === null
                        ? null
                        : marine_finalize_station($legacyData, false, null, null);
                    continue;
                }

                $primaryRegistry = null;
                $backupRegistries = [];
                foreach ($registryRows as $registryRow) {
                    if ((int) ($registryRow['is_primary'] ?? 1) === 1) {
                        if ($primaryRegistry === null) {
                            $primaryRegistry = $registryRow;
                        }
                    } else {
                        $backupRegistries[] = $registryRow;
                    }
                }

                $primaryData = $primaryRegistry !== null ? $loadStationData($primaryRegistry) : null;

                if ($obsType === 'TIDE') {
                    $entry['stations'][$obsType] = $primaryData === null
                        ? null
                        : marine_finalize_station($primaryData, false, null, null);
                    continue;
                }

                $fallbackReason = null;
                if ($primaryData === null) {
                    $fallbackReason = 'primary_no_observation';
                } elseif ($primaryData['all_missing']) {
                    $fallbackReason = 'primary_all_missing';
                } else {
                    $latestRow = $primaryData['latest_row'];
                    $waveMissing = ($latestRow['wave_height_m'] ?? null) === null;
                    $tempMissing = ($latestRow['sea_temp_c'] ?? null) === null;
                    if ($waveMissing && $tempMissing) {
                        $fallbackReason = 'primary_latest_wave_and_sea_temp_missing';
                    } elseif ($waveMissing) {
                        $fallbackReason = 'primary_latest_wave_missing';
                    } elseif ($tempMissing) {
                        $fallbackReason = 'primary_latest_sea_temp_missing';
                    }
                }

                $chosenData = $primaryData;
                $isBackup = false;
                if ($fallbackReason !== null && $backupRegistries !== []) {
                    foreach ($backupRegistries as $backupRegistry) {
                        $backupData = $loadStationData($backupRegistry);
                        if ($backupData === null || $backupData['all_missing']) {
                            continue;
                        }
                        $backupRow = $backupData['row'];
                        $hasBuoyValue = ($backupRow['wave_height_m'] ?? null) !== null
                            || ($backupRow['wave_period_s'] ?? null) !== null
                            || ($backupRow['wave_direction_deg'] ?? null) !== null
                            || ($backupRow['sea_temp_c'] ?? null) !== null
                            || ($backupRow['wind_speed_ms'] ?? null) !== null;
                        if (!$hasBuoyValue) {
                            continue;
                        }
                        $chosenData = $backupData;
                        $isBackup = true;
                        break;
                    }
                }

                if ($chosenData === null) {
                    $entry['stations'][$obsType] = null;
                    continue;
                }

                $primaryMeta = null;
                if ($isBackup && $primaryRegistry !== null) {
                    $primaryMeta = [
                        'primary_station_id' => (string) ($primaryRegistry['station_id'] ?? ''),
                        'primary_station_name' => (string) ($primaryRegistry['station_name'] ?? ''),
                        'primary_distance_km' => (float) ($primaryRegistry['distance_km'] ?? 0.0),
                    ];
                }
                $entry['stations'][$obsType] = marine_finalize_station(
                    $chosenData,
                    $isBackup,
                    $primaryMeta,
                    $isBackup ? $fallbackReason : null
                );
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
 * 組裝單一測站對照結果，加入主站／備援站標記。
 *
 * @param array<string, mixed> $data
 * @param array<string, mixed>|null $primaryMeta
 * @return array<string, mixed>
 */
function marine_finalize_station(
    array $data,
    bool $isBackup,
    ?array $primaryMeta = null,
    ?string $fallbackReason = null
): array {
    return [
        'row' => $data['row'],
        'obs_time' => $data['obs_time'],
        'latest_obs_time' => $data['latest_obs_time'],
        'latest_is_missing' => $data['latest_is_missing'],
        'all_missing' => $data['all_missing'],
        'forecast' => $data['forecast'],
        'is_backup' => $isBackup,
        'station_role' => $isBackup ? 'BACKUP' : 'PRIMARY',
        'fallback_reason' => $isBackup ? $fallbackReason : null,
        'fallback_reason_label' => $isBackup ? marine_fallback_reason_label($fallbackReason) : null,
        'primary_station_id' => $isBackup ? ($primaryMeta['primary_station_id'] ?? null) : null,
        'primary_station_name' => $isBackup ? ($primaryMeta['primary_station_name'] ?? null) : null,
        'primary_distance_km' => $isBackup ? ($primaryMeta['primary_distance_km'] ?? null) : null,
    ];
}

/**
 * 備援測站改用原因的中文說明（前台會在前面組裝「主站 {station_id} 」，
 * 因此此處不重複「主站」字樣，避免出現「主站 WRA005 主站全數缺測」）。
 */
function marine_fallback_reason_label(?string $reason): string
{
    return match ($reason) {
        'primary_no_observation' => '尚無觀測資料',
        'primary_all_missing' => '全數缺測',
        'primary_latest_wave_missing' => '最新時段浪高缺測',
        'primary_latest_sea_temp_missing' => '最新時段海溫缺測',
        'primary_latest_wave_and_sea_temp_missing' => '最新時段浪高與海溫缺測',
        default => '無有效浮標值',
    };
}

/**
 * 判斷該測站結果是否為備援測站。
 */
function marine_station_is_backup(?array $station): bool
{
    return is_array($station) && (bool) ($station['is_backup'] ?? false);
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
