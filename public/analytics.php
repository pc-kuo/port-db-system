<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/port_registry.php';
require_once __DIR__ . '/../includes/marine_helpers.php';

start_session();

$includeChartJs = true;
$pageTitle = '9 港營運統計';

$dbError = null;
$years = [];
$selectedYear = (int) date('Y');
$monthlyRows = [];
$longTermRows = [];
$berthRows = [];
$berthHasAllocations = false;
$cwaComparison = null;
$allPorts = [];
$validPortCodes = [];
$monthlyPortCodes = [];
$nonMonthlyPorts = [];
$requestedPort = 'ALL';
$selectedPort = 'ALL';
$portScopeInvalid = false;
$portPalette = [
    'TWKHH' => '#1d6fa5',
    'TWKEL' => '#2a9d8f',
    'TWTPE' => '#e0a800',
    'TWTXG' => '#7c5cbf',
    'TWHUN' => '#c0392b',
    'TWSUO' => '#0f766e',
    'TWAPG' => '#c2410c',
];
$fallbackColors = ['#1d6fa5', '#2a9d8f', '#e0a800', '#7c5cbf', '#c0392b', '#0f766e', '#c2410c', '#8d99ae'];

$requestedPortRaw = $_GET['port'] ?? 'ALL';
if (is_string($requestedPortRaw)) {
    $requestedPort = strtoupper(trim($requestedPortRaw));
}
if ($requestedPort === '') {
    $requestedPort = 'ALL';
}

try {
    $pdo = db();

    // 階段 8C-2：動態 9 港白名單與月報覆蓋（7 港具月報，TWBDA／TWMZG 無月報）
    $validPortCodes = get_valid_port_codes($pdo);
    $allPorts = get_all_ports($pdo);
    foreach ($allPorts as $portRow) {
        if ((int) ($portRow['has_monthly_stats'] ?? 0) === 1) {
            $monthlyPortCodes[] = (string) $portRow['port_code'];
        } else {
            $nonMonthlyPorts[] = [
                'port_code' => (string) $portRow['port_code'],
                'port_name' => (string) $portRow['port_name'],
            ];
        }
    }
    if ($requestedPort !== 'ALL' && in_array($requestedPort, $validPortCodes, true)) {
        $selectedPort = $requestedPort;
    } elseif ($requestedPort !== 'ALL') {
        $portScopeInvalid = true;
    }

    // 動態讀取可選年度
    $stmt = $pdo->prepare('SELECT DISTINCT stat_year FROM v_port_monthly_kpi ORDER BY stat_year DESC');
    $stmt->execute();
    foreach ($stmt->fetchAll() as $yearRow) {
        $years[] = (int) $yearRow['stat_year'];
    }

    $requestedYear = trim((string) ($_GET['year'] ?? ''));
    if ($requestedYear !== '' && ctype_digit($requestedYear) && in_array((int) $requestedYear, $years, true)) {
        $selectedYear = (int) $requestedYear;
    } elseif ($years !== []) {
        $selectedYear = $years[0];
    }

    if ($years !== []) {
        $stmt = $pdo->prepare(
            'SELECT id, port_id, port_code, port_name, stat_year, stat_month,
                    vessel_calls, gross_tonnage_total, container_teu, cargo_throughput_mt,
                    gate_vehicles, cruise_passengers, teu_mom_pct, cargo_mom_pct,
                    teu_port_rank, data_source
               FROM v_port_monthly_kpi
              WHERE stat_year = :stat_year
              ORDER BY stat_month ASC, port_code ASC'
        );
        $stmt->bindValue(':stat_year', $selectedYear, PDO::PARAM_INT);
        $stmt->execute();
        $allMonthlyRows = $stmt->fetchAll();
        $monthlyRows = $selectedPort === 'ALL'
            ? $allMonthlyRows
            : array_values(array_filter(
                $allMonthlyRows,
                static fn (array $r): bool => (string) $r['port_code'] === $selectedPort
            ));
    }

    // 郵輪旅客（8366）與門哨車輛（43488／43479）長期月序列（動態 7 港 has_monthly_stats=1）
    $stmt = $pdo->prepare(
        'SELECT port_code, stat_year, stat_month, vessel_calls, container_teu,
                cargo_throughput_mt, cruise_passengers, gate_vehicles, data_source
           FROM v_port_monthly_kpi
          WHERE port_code IN (SELECT port_code FROM ports WHERE has_monthly_stats = 1)
          ORDER BY stat_year ASC, stat_month ASC, port_code ASC'
    );
    $stmt->execute();
    $longTermRows = $stmt->fetchAll();

    // 核准排程時數前 10 名碼頭（階段 8F：尚無正式 APPROVED 排程時不顯示全數 0 的假排行）
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM berth_allocations WHERE status = 'APPROVED'");
    $stmt->execute();
    $berthHasAllocations = (int) $stmt->fetchColumn() > 0;
    if ($berthHasAllocations) {
        $stmt = $pdo->prepare(
            'SELECT berth_id, port_id, port_name, berth_code, berth_name, category,
                    length_m, depth_m, berth_status, approved_alloc_count, reserved_hours
               FROM v_berth_utilization
              ORDER BY reserved_hours DESC, berth_code ASC
              LIMIT :limit'
        );
        $stmt->bindValue(':limit', 10, PDO::PARAM_INT);
        $stmt->execute();
        $berthRows = $stmt->fetchAll();
    }

    // 階段 7C-2／8C-2／8D：中央氣象署即時海況／潮位實測對照（動態 9 港 18 主站＋4 備援站，可依 ?port= 篩選）
    $allMarineComparison = marine_comparison_data($pdo);
    if ($allMarineComparison === null) {
        $cwaComparison = null;
    } elseif ($selectedPort === 'ALL') {
        $cwaComparison = $allMarineComparison;
    } else {
        $cwaComparison = isset($allMarineComparison[$selectedPort])
            ? [$selectedPort => $allMarineComparison[$selectedPort]]
            : [];
    }
} catch (Throwable $e) {
    error_log('[public/analytics] 統計資料讀取失敗: ' . $e->getMessage());
    $dbError = '資料庫暫時無法讀取，請稍後再試。';
}

$selectedPortName = '全部 9 港';
$selectedPortHasMonthly = $selectedPort === 'ALL';
foreach ($allPorts as $portRow) {
    if ((string) $portRow['port_code'] === $selectedPort) {
        $selectedPortName = (string) $portRow['port_name'] . '（' . $selectedPort . '）';
        $selectedPortHasMonthly = (int) ($portRow['has_monthly_stats'] ?? 0) === 1;
        break;
    }
}
$nonMonthlyNames = array_map(
    static fn (array $p): string => $p['port_name'] . '（' . $p['port_code'] . '）',
    $nonMonthlyPorts
);
$nonMonthlyText = $nonMonthlyNames !== [] ? implode('、', $nonMonthlyNames) : '—';
$activeMonthlyCodes = [];
if ($selectedPort === 'ALL') {
    $activeMonthlyCodes = $monthlyPortCodes;
} elseif (in_array($selectedPort, $monthlyPortCodes, true)) {
    $activeMonthlyCodes = [$selectedPort];
}

$monthLabels = [];
for ($month = 1; $month <= 12; $month++) {
    $monthLabels[] = $month . '月';
}

$series = [];
$portNameByCode = [];
$portColorByCode = [];
$paletteIndex = 0;
foreach ($allPorts as $portRow) {
    $code = (string) $portRow['port_code'];
    $portNameByCode[$code] = (string) $portRow['port_name'];
    $portColorByCode[$code] = $portPalette[$code] ?? $fallbackColors[$paletteIndex % count($fallbackColors)];
    $paletteIndex++;
    if ((int) ($portRow['has_monthly_stats'] ?? 0) !== 1) {
        continue;
    }
    if ($selectedPort !== 'ALL' && $code !== $selectedPort) {
        continue;
    }
    $series[$code] = [
        'name' => (string) $portRow['port_name'],
        'color' => $portColorByCode[$code],
        'teu' => array_fill(0, 12, null),
        'mom' => array_fill(0, 12, null),
        'cargo' => array_fill(0, 12, null),
    ];
}

// 貨物吞吐量（8369）未發布判定：data_source 不含 8369 且 cargo_throughput_mt 為 0（或 NULL）
// 未發布月份不可當成實際 0 吞吐量。
$cargoUnpublishedFlags = [];
foreach ($monthlyRows as $row) {
    $sourceKey = (string) $row['port_code'];
    $monthKey = (int) $row['stat_month'];
    if ($monthKey < 1 || $monthKey > 12) {
        continue;
    }
    $sourceName = (string) $row['data_source'];
    $cargoRaw = $row['cargo_throughput_mt'];
    $cargoIsZeroOrNull = $cargoRaw === null || (is_numeric($cargoRaw) && (float) $cargoRaw === 0.0);
    $cargoUnpublishedFlags[$sourceKey][$monthKey] = (strpos($sourceName, '8369') === false) && $cargoIsZeroOrNull;
}

foreach ($monthlyRows as $row) {
    $portCode = (string) $row['port_code'];
    if (!isset($series[$portCode])) {
        if ($selectedPort !== 'ALL' && $portCode !== $selectedPort) {
            continue;
        }
        $series[$portCode] = [
            'name' => (string) $row['port_name'],
            'color' => $portColorByCode[$portCode] ?? '#8d99ae',
            'teu' => array_fill(0, 12, null),
            'mom' => array_fill(0, 12, null),
            'cargo' => array_fill(0, 12, null),
        ];
    }

    $month = (int) $row['stat_month'];
    if ($month < 1 || $month > 12) {
        continue;
    }

    // 明確保留 SQL NULL 為 null，不可轉成 0
    $series[$portCode]['teu'][$month - 1] = $row['container_teu'] !== null
        ? round((float) $row['container_teu'], 2)
        : null;
    $series[$portCode]['mom'][$month - 1] = $row['teu_mom_pct'] !== null
        ? round((float) $row['teu_mom_pct'], 2)
        : null;

    // 未發布月份輸出 JSON null（不以 0 呈現，避免圖表斷崖式掉到零）
    $isCargoUnpublished = $cargoUnpublishedFlags[$portCode][$month] ?? false;
    if ($isCargoUnpublished || $row['cargo_throughput_mt'] === null) {
        $series[$portCode]['cargo'][$month - 1] = null;
    } else {
        $series[$portCode]['cargo'][$month - 1] = round((float) $row['cargo_throughput_mt'], 2);
    }
}

// 郵輪旅客長期序列：NULL 保留為 null（無來源期間不可誤標 0）。
// 階段 8C-2：動態 7 港（has_monthly_stats=1），可依 ?port= 單港檢視。
$cruiseMap = [];
$gateMap = [];
foreach ($monthlyPortCodes as $mc) {
    $cruiseMap[$mc] = [];
    $gateMap[$mc] = [];
}
$cruiseMinYm = null;
$cruiseMaxYm = null;
foreach ($longTermRows as $row) {
    $portCode = (string) $row['port_code'];
    if (!isset($cruiseMap[$portCode])) {
        continue;
    }
    $year = (int) $row['stat_year'];
    $month = (int) $row['stat_month'];
    if ($month < 1 || $month > 12) {
        continue;
    }
    if (!in_array($portCode, $activeMonthlyCodes, true)) {
        continue;
    }
    $ym = $year * 100 + $month;
    if ($cruiseMinYm === null || $ym < $cruiseMinYm) {
        $cruiseMinYm = $ym;
    }
    if ($cruiseMaxYm === null || $ym > $cruiseMaxYm) {
        $cruiseMaxYm = $ym;
    }
    $cruiseMap[$portCode][$ym] = $row['cruise_passengers'] !== null ? (int) $row['cruise_passengers'] : null;
    $gateMap[$portCode][$ym] = $row['gate_vehicles'] !== null ? (int) $row['gate_vehicles'] : null;
}

$cruiseLongLabels = [];
$cruiseLongSeries = [];
foreach ($activeMonthlyCodes as $mc) {
    $cruiseLongSeries[$mc] = [];
}
$cruiseFirstLabel = null;
$cruiseLastLabel = null;
if ($cruiseMinYm !== null && $cruiseMaxYm !== null && $cruiseMinYm <= $cruiseMaxYm) {
    $cursorYear = intdiv($cruiseMinYm, 100);
    $cursorMonth = $cruiseMinYm % 100;
    $maxYear = intdiv($cruiseMaxYm, 100);
    $maxMonth = $cruiseMaxYm % 100;
    while ($cursorYear < $maxYear || ($cursorYear === $maxYear && $cursorMonth <= $maxMonth)) {
        $ym = $cursorYear * 100 + $cursorMonth;
        $label = sprintf('%d-%02d', $cursorYear, $cursorMonth);
        $cruiseLongLabels[] = $label;
        $hasCruiseValue = false;
        foreach ($activeMonthlyCodes as $portCode) {
            $value = $cruiseMap[$portCode][$ym] ?? null;
            $cruiseLongSeries[$portCode][] = $value;
            if ($value !== null) {
                $hasCruiseValue = true;
            }
        }
        if ($hasCruiseValue) {
            if ($cruiseFirstLabel === null) {
                $cruiseFirstLabel = $label;
            }
            $cruiseLastLabel = $label;
        }
        $cursorMonth++;
        if ($cursorMonth > 12) {
            $cursorMonth = 1;
            $cursorYear++;
        }
    }
}

// 門哨進出車輛：依實際有值年份動態產生標籤（未發布年度不延伸、不以 0 表示）。
$gateMinYm = null;
$gateMaxYm = null;
foreach ($activeMonthlyCodes as $mc) {
    foreach ($gateMap[$mc] as $ym => $value) {
        if ($value === null) {
            continue;
        }
        if ($gateMinYm === null || $ym < $gateMinYm) {
            $gateMinYm = $ym;
        }
        if ($gateMaxYm === null || $ym > $gateMaxYm) {
            $gateMaxYm = $ym;
        }
    }
}
$gateLongLabels = [];
$gateLongSeries = [];
foreach ($activeMonthlyCodes as $mc) {
    $gateLongSeries[$mc] = [];
}
$gateFirstLabel = null;
$gateLastLabel = null;
if ($gateMinYm !== null && $gateMaxYm !== null && $gateMinYm <= $gateMaxYm) {
    $gYear = intdiv($gateMinYm, 100);
    $gMonth = $gateMinYm % 100;
    $gMaxYear = intdiv($gateMaxYm, 100);
    $gMaxMonth = $gateMaxYm % 100;
    while ($gYear < $gMaxYear || ($gYear === $gMaxYear && $gMonth <= $gMaxMonth)) {
        $label = sprintf('%d-%02d', $gYear, $gMonth);
        $ym = $gYear * 100 + $gMonth;
        $gateLongLabels[] = $label;
        $hasGateValue = false;
        foreach ($activeMonthlyCodes as $portCode) {
            $value = $gateMap[$portCode][$ym] ?? null;
            $gateLongSeries[$portCode][] = $value;
            if ($value !== null) {
                $hasGateValue = true;
            }
        }
        if ($hasGateValue) {
            if ($gateFirstLabel === null) {
                $gateFirstLabel = $label;
            }
            $gateLastLabel = $label;
        }
        $gMonth++;
        if ($gMonth > 12) {
            $gMonth = 1;
            $gYear++;
        }
    }
}

// 動態計算資料涵蓋期間與未發布年份／月份，避免跨年度後文案仍寫死年份或月份。
$ymLabel = static function (?int $ym): string {
    if ($ym === null) {
        return '無資料';
    }
    return sprintf('%d-%02d', intdiv($ym, 100), $ym % 100);
};
$monthlyAvailableYm = [];
$monthlyDataMaxYm = null;
$cargoPublishedYmSet = [];
$gateYearValues = [];
foreach ($longTermRows as $row) {
    $rowYear = (int) $row['stat_year'];
    $rowMonth = (int) $row['stat_month'];
    if ($rowMonth < 1 || $rowMonth > 12) {
        continue;
    }
    $ym = $rowYear * 100 + $rowMonth;
    $monthlyAvailableYm[$ym] = true;
    if (($row['vessel_calls'] ?? null) !== null || ($row['container_teu'] ?? null) !== null) {
        if ($monthlyDataMaxYm === null || $ym > $monthlyDataMaxYm) {
            $monthlyDataMaxYm = $ym;
        }
    }
    $sourceName = (string) ($row['data_source'] ?? '');
    $cargoRaw = $row['cargo_throughput_mt'] ?? null;
    $cargoIsUnpublished = strpos($sourceName, '8369') === false
        && ($cargoRaw === null || (is_numeric($cargoRaw) && (float) $cargoRaw === 0.0));
    if (!$cargoIsUnpublished && $cargoRaw !== null) {
        $cargoPublishedYmSet[$ym] = true;
    }
    if (($row['gate_vehicles'] ?? null) !== null) {
        $gateYearValues[$rowYear] = true;
    }
}
ksort($monthlyAvailableYm);
$cargoPublishedMaxYm = $cargoPublishedYmSet !== [] ? (int) max(array_keys($cargoPublishedYmSet)) : null;
$cargoPendingLabels = [];
if ($cargoPublishedMaxYm !== null) {
    foreach (array_keys($monthlyAvailableYm) as $ym) {
        $ym = (int) $ym;
        if ($ym > $cargoPublishedMaxYm && !isset($cargoPublishedYmSet[$ym])) {
            $cargoPendingLabels[] = $ymLabel($ym);
        }
    }
}
$monthlyLatestLabel = $ymLabel($monthlyDataMaxYm);
$cargoLatestLabel = $ymLabel($cargoPublishedMaxYm);
$cargoPendingText = $cargoPendingLabels !== [] ? implode('、', $cargoPendingLabels) : '';

$earliestMonthlyYm = $monthlyAvailableYm !== [] ? (int) array_key_first($monthlyAvailableYm) : null;
$cruiseFirstYm = $cruiseFirstLabel !== null ? (int) str_replace('-', '', $cruiseFirstLabel) : null;
$cruiseMissingEndYm = null;
if ($cruiseFirstYm !== null) {
    $prevYear = intdiv($cruiseFirstYm, 100);
    $prevMonth = $cruiseFirstYm % 100 - 1;
    if ($prevMonth < 1) {
        $prevMonth = 12;
        $prevYear--;
    }
    $cruiseMissingEndYm = $prevYear * 100 + $prevMonth;
}
$cruiseMissingRangeText = null;
if ($earliestMonthlyYm !== null && $cruiseMissingEndYm !== null && $earliestMonthlyYm <= $cruiseMissingEndYm) {
    $cruiseMissingRangeText = $ymLabel($earliestMonthlyYm) . '～' . $ymLabel($cruiseMissingEndYm);
}
$cruiseRangeText = ($cruiseFirstLabel !== null && $cruiseLastLabel !== null)
    ? $cruiseFirstLabel . '～' . $cruiseLastLabel
    : '無資料';
$cruiseLatestLabel = $cruiseLastLabel ?? '無資料';

$gateRangeText = ($gateFirstLabel !== null && $gateLastLabel !== null)
    ? $gateFirstLabel . '～' . $gateLastLabel
    : '無資料';
$gateFirstYear = $gateFirstLabel !== null ? (int) substr($gateFirstLabel, 0, 4) : null;
$gateLastYear = $gateLastLabel !== null ? (int) substr($gateLastLabel, 0, 4) : null;
$gateFirstYearText = $gateFirstYear !== null ? (string) $gateFirstYear : '—';
$gateLastYearText = $gateLastYear !== null ? (string) $gateLastYear : '—';
$gateFirstRocText = $gateFirstYear !== null ? (string) ($gateFirstYear - 1911) : '—';
$gateLastRocText = $gateLastYear !== null ? (string) ($gateLastYear - 1911) : '—';
$gateUnpublishedFromYear = $gateLastYear !== null ? $gateLastYear + 1 : null;
$gateUnpublishedYears = [];
if ($gateUnpublishedFromYear !== null) {
    foreach (array_keys($monthlyAvailableYm) as $ym) {
        $yearValue = intdiv((int) $ym, 100);
        if (
            $yearValue >= $gateUnpublishedFromYear
            && !isset($gateYearValues[$yearValue])
            && !in_array($yearValue, $gateUnpublishedYears, true)
        ) {
            $gateUnpublishedYears[] = $yearValue;
        }
    }
}
sort($gateUnpublishedYears);
$gateUnpublishedYearsText = implode('、', $gateUnpublishedYears);
$gateNullPortLabels = [];
$gateZeroPortLabels = [];
if ($gateLastYear !== null) {
    $latestGateValuesByPort = [];
    foreach ($longTermRows as $row) {
        $portCode = (string) $row['port_code'];
        if ((int) $row['stat_year'] !== $gateLastYear || !in_array($portCode, $monthlyPortCodes, true)) {
            continue;
        }
        if (!isset($latestGateValuesByPort[$portCode])) {
            $latestGateValuesByPort[$portCode] = ['has_non_null' => false, 'max' => null];
        }
        if ($row['gate_vehicles'] !== null) {
            $gateNumber = (int) $row['gate_vehicles'];
            $latestGateValuesByPort[$portCode]['has_non_null'] = true;
            if (
                $latestGateValuesByPort[$portCode]['max'] === null
                || $gateNumber > $latestGateValuesByPort[$portCode]['max']
            ) {
                $latestGateValuesByPort[$portCode]['max'] = $gateNumber;
            }
        }
    }
    foreach ($monthlyPortCodes as $portCode) {
        $portLabel = (string) ($portNameByCode[$portCode] ?? $portCode) . '（' . $portCode . '）';
        $portGateInfo = $latestGateValuesByPort[$portCode] ?? ['has_non_null' => false, 'max' => null];
        if (!$portGateInfo['has_non_null']) {
            $gateNullPortLabels[] = $portLabel;
        } elseif ((int) $portGateInfo['max'] === 0) {
            $gateZeroPortLabels[] = $portLabel;
        }
    }
}
$gateNullPortsText = $gateNullPortLabels !== [] ? implode('、', $gateNullPortLabels) : '部分港口';
$gateZeroPortsText = $gateZeroPortLabels !== [] ? implode('、', $gateZeroPortLabels) : '部分港口';

$teuDatasets = [];
$momDatasets = [];
$cargoDatasets = [];
foreach ($series as $portCode => $item) {
    $teuDatasets[] = [
        'label' => $item['name'] . '（' . $portCode . '）',
        'data' => $item['teu'],
        'color' => $item['color'],
    ];
    $momDatasets[] = [
        'label' => $item['name'] . '（' . $portCode . '）',
        'data' => $item['mom'],
        'color' => $item['color'],
    ];
    $cargoDatasets[] = [
        'label' => $item['name'] . '（' . $portCode . '）',
        'data' => $item['cargo'],
        'color' => $item['color'],
    ];
}

$berthLabels = [];
$berthValues = [];
$berthColors = [];
$berthMeta = [];
$palette = ['#1d6fa5', '#2a9d8f', '#e0a800', '#7c5cbf', '#c0392b'];
$portColorMap = [];
foreach ($berthRows as $berth) {
    $portId = (int) $berth['port_id'];
    if (!isset($portColorMap[$portId])) {
        $portColorMap[$portId] = $palette[count($portColorMap) % count($palette)];
    }
    $berthLabels[] = (string) $berth['port_name'] . ' ' . (string) $berth['berth_code'];
    $berthValues[] = $berth['reserved_hours'] !== null ? round((float) $berth['reserved_hours'], 2) : null;
    $berthColors[] = $portColorMap[$portId];
    $berthMeta[] = [
        'berth_name' => (string) $berth['berth_name'],
        'category' => (string) $berth['category'],
        'approved_alloc_count' => (int) $berth['approved_alloc_count'],
        'berth_status' => (string) $berth['berth_status'],
    ];
}

$cruiseLongDatasets = [];
$gateLongDatasets = [];
foreach ($activeMonthlyCodes as $mc) {
    $mcName = $portNameByCode[$mc] ?? $mc;
    $mcColor = $portColorByCode[$mc] ?? '#8d99ae';
    $cruiseLongDatasets[] = [
        'label' => $mcName . '（' . $mc . '）',
        'data' => $cruiseLongSeries[$mc] ?? [],
        'color' => $mcColor,
    ];
    $gateLongDatasets[] = [
        'label' => $mcName . '（' . $mc . '）',
        'data' => $gateLongSeries[$mc] ?? [],
        'color' => $mcColor,
    ];
}

$analyticsPayload = [
    'monthly' => [
        'labels' => $monthLabels,
        'teu' => $teuDatasets,
        'mom' => $momDatasets,
        'cargo' => $cargoDatasets,
    ],
    'cruise_long' => [
        'labels' => $cruiseLongLabels,
        'datasets' => $cruiseLongDatasets,
    ],
    'gate_long' => [
        'labels' => $gateLongLabels,
        'datasets' => $gateLongDatasets,
    ],
    'berth' => [
        'labels' => $berthLabels,
        'values' => $berthValues,
        'colors' => $berthColors,
        'meta' => $berthMeta,
    ],
];

$formatNumber = static function (mixed $value, int $decimals = 0): string {
    if ($value === null || $value === '' || !is_numeric($value)) {
        return '—';
    }
    return number_format((float) $value, $decimals);
};

$formatPercent = static function (mixed $value): string {
    if ($value === null || $value === '' || !is_numeric($value)) {
        return '—';
    }
    $number = (float) $value;
    return ($number > 0 ? '+' : '') . number_format($number, 2) . '%';
};

$formatRank = static function (mixed $value): string {
    if ($value === null || $value === '' || !is_numeric($value)) {
        return '—';
    }
    return '第 ' . number_format((float) $value, 0) . ' 名';
};

require __DIR__ . '/../includes/header.php';
?>
<div class="port-hero mb-4">
  <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-start gap-3">
    <div>
      <h1>9 港營運統計與碼頭使用率</h1>
      <p>檢視 9 港中具月營運統計之 <?= h((string) count($monthlyPortCodes)) ?> 港貨櫃 TEU、貨物吞吐量、郵輪旅客人次與門哨進出車輛月趨勢（<?= h($nonMonthlyText) ?> 無月報），並依核准排程時數檢視碼頭使用排行。</p>
    </div>
    <div class="text-lg-end">
      <span class="badge rounded-pill text-bg-light text-dark px-3 py-2">資料來源：v_port_monthly_kpi／v_berth_utilization／marine_observations</span>
      <div class="mt-2 small">目前年度：<?= h((string) $selectedYear) ?> 年</div>
    </div>
  </div>
</div>

<?php if ($dbError !== null): ?>
  <div class="alert alert-danger" role="alert">
    <i class="bi bi-exclamation-triangle-fill me-1"></i>
    <strong>資料庫連線或查詢失敗：</strong><?= h($dbError) ?>
  </div>
<?php endif; ?>

<div class="card port-card mb-4">
  <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
    <div>
      <div class="port-section-title"><i class="bi bi-calendar3 me-1"></i>統計範圍（動態 9 港 / 7 港月報）</div>
      <div class="small text-muted mt-1">目前範圍：<strong><?= h($selectedPortName) ?></strong>；年度選項由 v_port_monthly_kpi 現有 stat_year 動態產生，預設為最新年度。<?= h($nonMonthlyText) ?> 無月營運統計，不臆造數字。</div>
    </div>
    <form method="get" action="<?= h(BASE_URL . '/public/analytics.php') ?>" class="d-flex flex-wrap align-items-center gap-2">
      <label for="stat-port" class="form-label mb-0 small fw-semibold">港口</label>
      <select id="stat-port" name="port" class="form-select form-select-sm" style="width: auto;">
        <option value="ALL"<?= $selectedPort === 'ALL' ? ' selected' : '' ?>>全部 9 港（7 港月報）</option>
        <?php foreach ($allPorts as $portOption): ?>
          <?php $optCode = (string) $portOption['port_code']; ?>
          <option value="<?= h($optCode) ?>"<?= $selectedPort === $optCode ? ' selected' : '' ?>>
            <?= h((string) $portOption['port_name']) ?>（<?= h($optCode) ?>）<?= (int) ($portOption['has_monthly_stats'] ?? 0) === 1 ? '' : '－無月報' ?>
          </option>
        <?php endforeach; ?>
      </select>
      <label for="stat-year" class="form-label mb-0 small fw-semibold ms-2">年度</label>
      <select id="stat-year" name="year" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
        <?php if ($years === []): ?>
          <option value="">無資料</option>
        <?php else: ?>
          <?php foreach ($years as $year): ?>
            <option value="<?= h((string) $year) ?>"<?= $year === $selectedYear ? ' selected' : '' ?>><?= h((string) $year) ?> 年</option>
          <?php endforeach; ?>
        <?php endif; ?>
      </select>
      <button type="submit" class="btn btn-sm btn-port-primary">套用</button>
      <a href="<?= h(BASE_URL . '/public/analytics.php') ?>" class="btn btn-sm btn-outline-secondary">重設</a>
    </form>
  </div>
</div>

<?php if ($portScopeInvalid): ?>
  <div class="alert alert-warning" role="alert">
    <i class="bi bi-exclamation-triangle-fill me-1"></i>查無指定的港口代碼，已改為顯示全部 9 港。
  </div>
<?php endif; ?>

<?php if ($selectedPort !== 'ALL' && !$selectedPortHasMonthly): ?>
  <div class="alert alert-warning d-flex align-items-start gap-2 mb-4" role="note">
    <i class="bi bi-exclamation-triangle-fill mt-1"></i>
    <div class="small">
      <strong><?= h($selectedPortName) ?> 無月營運統計資料：</strong>port_data_sources 將月報來源標記為 UNAVAILABLE，本頁不臆造月報數字；仍可查看該港中央氣象署即時海況／潮位實測對照。
    </div>
  </div>
<?php endif; ?>

<div class="alert alert-info d-flex align-items-start gap-2 mb-4" role="note">
  <i class="bi bi-info-circle-fill mt-1"></i>
  <div class="small">
    <strong>資料發布進度：</strong>8365／8368 最新至 <?= h($monthlyLatestLabel) ?>；
    8369 貨物吞吐量最新至 <?= h($cargoLatestLabel) ?><?php if ($cargoPendingLabels !== []): ?>（<?= h($cargoPendingText) ?> 尚未發布）<?php endif; ?>；
    8366 郵輪旅客人次 <?= h($cruiseRangeText) ?><?php if ($cruiseFirstLabel !== null && $cruiseLastLabel !== null && $cruiseMissingRangeText !== null): ?>（<?= h($cruiseMissingRangeText) ?> 無來源資料，維持 NULL／表格以「—」呈現，不誤標 0）<?php endif; ?>；
    <?php if ($gateFirstLabel !== null && $gateLastLabel !== null): ?>
      43488／43479 門哨進出車輛涵蓋 <?= h($gateRangeText) ?>（<?php if ($gateUnpublishedYears !== []): ?><?= h($gateUnpublishedYearsText) ?> 官方尚未發布；<?php endif; ?><?= h($gateNullPortsText) ?> 門哨欄位為 NULL、<?= h($gateZeroPortsText) ?> <?= h($gateLastYearText) ?> 年門哨為 0）。
    <?php else: ?>
      43488／43479 門哨進出車輛：無資料。
    <?php endif; ?>
    <?= h($nonMonthlyText) ?> 無月報資料；尚未發布月份之貨物吞吐量以「尚未發布」淡化顯示、月成長率以「—」呈現，圖表資料輸出 JSON <code>null</code> 斷點，不以 0 誤導。
  </div>
</div>

<!-- 階段 7C-2：中央氣象署即時海況／潮位實測對照 -->
<div class="card port-card mb-4">
  <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-water me-1"></i>中央氣象署即時海況／潮位實測對照（9 港 18 主站＋4 備援站）</span>
    <span class="small text-muted fw-normal">實測：marine_observations（O-B0075-001 數值；O-B0076-001 測站中繼資料）｜預報：Open-Meteo weather_forecasts</span>
  </div>
  <div class="card-body">
    <?php if ($cwaComparison === null): ?>
      <div class="port-empty-state">
        <i class="bi bi-cloud-slash"></i>
        <div class="fw-semibold">目前無法載入中央氣象署實測對照資料</div>
        <div class="small mt-1">請稍後再試，或由後台執行中央氣象署同步。</div>
      </div>
    <?php elseif ($cwaComparison === []): ?>
      <div class="port-empty-state">
        <i class="bi bi-inbox"></i>
        <div class="fw-semibold">目前尚無中央氣象署實測資料</div>
        <div class="small mt-1">請執行 <code>scripts/sync_cwa_observations.php</code> 或由後台一鍵同步。</div>
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-sm port-table port-table-sm align-middle mb-0">
          <thead>
            <tr>
              <th scope="col">港口／代表測站</th>
              <th scope="col">觀測時間</th>
              <th scope="col">氣象署實測</th>
              <th scope="col">Open-Meteo 預報（同時段）</th>
              <th scope="col">差異（實測 − 預報）</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($cwaComparison as $portCode => $portEntry): ?>
              <?php foreach (['BUOY' => '浮標站', 'TIDE' => '潮位站'] as $obsType => $obsTypeLabel): ?>
                <?php $station = $portEntry['stations'][$obsType] ?? null; ?>
                <?php if ($station === null) { continue; } ?>
                <?php
                  $row = is_array($station['row'] ?? null) ? $station['row'] : [];
                  $forecast = is_array($station['forecast'] ?? null) ? $station['forecast'] : null;
                  $isMissing = marine_is_missing_station($station);
                  $isBackup = marine_station_is_backup($station);
                ?>
                <tr>
                  <td>
                    <div class="fw-semibold"><?= h((string) $portEntry['port_name']) ?> <span class="text-muted fw-normal">（<?= h((string) $portCode) ?>）</span></div>
                    <div class="small">
                      <?php if ($isBackup): ?>
                        <?= h($obsTypeLabel) ?>：<span class="text-info-emphasis">備援測站：<?= h((string) ($row['station_name'] ?? '—')) ?>（距港心 <?= h(marine_format_value($row['distance_km'] ?? null, 2, ' km')) ?>）</span>
                        <span class="text-muted">（<?= h((string) ($row['station_id'] ?? '—')) ?>；主站 <?= h((string) ($station['primary_station_id'] ?? '—')) ?> <?= h((string) ($station['fallback_reason_label'] ?? '無有效浮標值')) ?>）</span>
                      <?php else: ?>
                        <?= h($obsTypeLabel) ?>：<?= h((string) ($row['station_name'] ?? '—')) ?>
                        <span class="text-muted">（<?= h((string) ($row['station_id'] ?? '—')) ?>，距港心 <?= h(marine_format_value($row['distance_km'] ?? null, 2, ' km')) ?>）</span>
                      <?php endif; ?>
                    </div>
                    <span class="badge <?= $isMissing ? 'text-bg-secondary' : ($isBackup ? 'text-bg-info' : 'port-badge-live') ?>"><?= h($isMissing ? '缺測' : ($isBackup ? '備援實測' : '氣象署實測')) ?></span>
                    <?php if ($isBackup): ?>
                      <span class="small text-muted ms-1">此為備援測站，非主站數值</span>
                    <?php endif; ?>
                  </td>
                  <td class="small text-nowrap">
                    <?php $obsTimeRaw = (string) ($station['obs_time'] ?? ''); ?>
                    <?= h($obsTimeRaw !== '' && strtotime($obsTimeRaw) !== false ? date('Y-m-d H:i', strtotime($obsTimeRaw)) : '—') ?>
                    <?php if (($station['latest_is_missing'] ?? false) === true): ?>
                      <div class="text-muted">最新時段 <?= h(date('Y-m-d H:i', strtotime((string) $station['latest_obs_time']))) ?> 全數缺測，改顯示最近有效觀測</div>
                    <?php endif; ?>
                  </td>
                  <?php if ($isMissing): ?>
                    <td class="small text-muted" colspan="3">此代表測站目前全數缺測（缺測值已清洗為 NULL，不以 0 或 -99 顯示）。</td>
                  <?php elseif ($obsType === 'BUOY'): ?>
                    <?php
                      $obsWave = $row['wave_height_m'] ?? null;
                      $fcWave = is_array($forecast) ? ($forecast['wave_height_m'] ?? null) : null;
                      $obsPeriod = $row['wave_period_s'] ?? null;
                      $fcPeriod = is_array($forecast) ? ($forecast['wave_period_s'] ?? null) : null;
                      $obsTemp = $row['sea_temp_c'] ?? null;
                      $fcTemp = is_array($forecast) ? ($forecast['sea_surface_temp_c'] ?? null) : null;
                    ?>
                    <td class="small">
                      浪高 <?= h(marine_format_value($obsWave, 2, ' m')) ?>／週期 <?= h(marine_format_value($obsPeriod, 2, ' s')) ?>／
                      浪向 <?= h(marine_format_value($row['wave_direction_deg'] ?? null, 0, '°')) ?>／海溫 <?= h(marine_format_value($obsTemp, 1, ' °C')) ?>／
                      風速 <?= h(marine_format_value($row['wind_speed_ms'] ?? null, 1, ' m/s')) ?>
                    </td>
                    <td class="small">
                      <div class="text-muted">預報時間：<?= h(is_array($forecast) ? date('Y-m-d H:i', strtotime((string) ($forecast['forecast_time'] ?? ''))) : '—') ?></div>
                      浪高 <?= h(marine_format_value($fcWave, 2, ' m')) ?>／週期 <?= h(marine_format_value($fcPeriod, 2, ' s')) ?>／
                      浪向 <?= h(marine_format_value(is_array($forecast) ? ($forecast['wave_direction_deg'] ?? null) : null, 0, '°')) ?>／海溫 <?= h(marine_format_value($fcTemp, 1, ' °C')) ?>
                    </td>
                    <td class="small">
                      浪高 <?= h(marine_format_diff($obsWave, $fcWave, 2, ' m')) ?>／週期 <?= h(marine_format_diff($obsPeriod, $fcPeriod, 2, ' s')) ?>／海溫 <?= h(marine_format_diff($obsTemp, $fcTemp, 1, ' °C')) ?>
                    </td>
                  <?php else: ?>
                    <?php
                      $obsTide = $row['tide_height_m'] ?? null;
                      $obsTemp = $row['sea_temp_c'] ?? null;
                      $fcTemp = is_array($forecast) ? ($forecast['sea_surface_temp_c'] ?? null) : null;
                    ?>
                    <td class="small">
                      潮位 <?= h(marine_format_value($obsTide, 2, ' m')) ?>／狀態 <?= h(($row['tide_status'] ?? null) !== null && $row['tide_status'] !== '' ? (string) $row['tide_status'] : '—') ?>／
                      海溫 <?= h(marine_format_value($obsTemp, 1, ' °C')) ?>
                    </td>
                    <td class="small">
                      <div class="text-muted">預報時間：<?= h(is_array($forecast) ? date('Y-m-d H:i', strtotime((string) ($forecast['forecast_time'] ?? ''))) : '—') ?></div>
                      海溫 <?= h(marine_format_value($fcTemp, 1, ' °C')) ?>（Open-Meteo 無潮位預報）
                    </td>
                    <td class="small">海溫 <?= h(marine_format_diff($obsTemp, $fcTemp, 1, ' °C')) ?>／潮位 —</td>
                  <?php endif; ?>
                </tr>
              <?php endforeach; ?>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="port-data-note mt-3">
        <i class="bi bi-info-circle me-1"></i>代表測站由 <code>port_cwa_stations</code> 與 O-B0076-001 測站中繼資料動態挑選各港港心 35 公里內最近浮標站與潮位站（9 港共 18 主站）；另登錄 4 個備援浮標站，主站無有效浮標值或最新時段浪高／海溫缺測且有備援站有效觀測時，明示「備援測站：…（距港心 … km）」改顯示備援，不冒充主站。
        Open-Meteo 預報為最接近觀測時間之網格預報值。缺測值（None／-／-99／-999）一律清洗為 NULL，前台誠實顯示「—／缺測」，不顯示 -99 或假 0。
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="row g-4 mb-4">
  <!-- 圖表 1：貨櫃 TEU 月趨勢 -->
  <div class="col-12 col-xl-6">
    <div class="card port-card h-100">
      <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span><i class="bi bi-graph-up-arrow me-1"></i>各港貨櫃 TEU 月趨勢（<?= h($selectedPort === 'ALL' ? count($activeMonthlyCodes) . ' 港' : $selectedPortName) ?>）</span>
        <span class="badge text-bg-light border text-muted"><?= h((string) $selectedYear) ?> 年</span>
      </div>
      <div class="card-body">
        <?php if ($monthlyRows === []): ?>
          <div class="port-empty-state">
            <i class="bi bi-bar-chart"></i>
            <div class="fw-semibold">此年度尚無 TEU 月趨勢資料</div>
          </div>
        <?php else: ?>
          <div class="port-chart-box">
            <canvas id="teuTrendChart" aria-label="所選港口貨櫃 TEU 月趨勢折線圖" role="img"></canvas>
          </div>
          <div class="port-data-note mt-2">單位：TEU（二十呎標準貨櫃當量）；缺資料月份保留空白。</div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- 圖表 2：TEU 月成長率 -->
  <div class="col-12 col-xl-6">
    <div class="card port-card h-100">
      <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span><i class="bi bi-bar-chart-line me-1"></i>貨櫃 TEU 月成長率（teu_mom_pct %）</span>
        <span class="badge text-bg-light border text-muted"><?= h((string) $selectedYear) ?> 年</span>
      </div>
      <div class="card-body">
        <?php if ($monthlyRows === []): ?>
          <div class="port-empty-state">
            <i class="bi bi-bar-chart"></i>
            <div class="fw-semibold">此年度尚無月成長率資料</div>
          </div>
        <?php else: ?>
          <div class="port-chart-box">
            <canvas id="teuMomChart" aria-label="所選港口貨櫃 TEU 月成長率長條圖" role="img"></canvas>
          </div>
          <div class="port-data-note mt-2">首月無前月比較基準時 teu_mom_pct 為 NULL，圖表保留空白間距，不以 0% 呈現。</div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<!-- 圖表 3：貨物吞吐量月趨勢（未發布月份以 null 斷點呈現） -->
<div class="card port-card mb-4">
  <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-graph-up me-1"></i>各港貨物吞吐量月趨勢（<?= h($selectedPort === 'ALL' ? count($activeMonthlyCodes) . ' 港' : $selectedPortName) ?>）</span>
    <span class="badge text-bg-light border text-muted"><?= h((string) $selectedYear) ?> 年｜8369 最新至 <?= h($cargoLatestLabel) ?></span>
  </div>
  <div class="card-body">
    <?php if ($monthlyRows === []): ?>
      <div class="port-empty-state">
        <i class="bi bi-bar-chart"></i>
        <div class="fw-semibold">此年度尚無貨物吞吐量月趨勢資料</div>
      </div>
    <?php else: ?>
      <div class="port-chart-box">
        <canvas id="cargoTrendChart" aria-label="所選港口貨物吞吐量月趨勢折線圖" role="img"></canvas>
      </div>
      <div class="port-data-note mt-2">單位：公噸；8369 尚未發布月份以 JSON null 輸出，圖表保留斷點（spanGaps=false），不以 0 掉崖。</div>
    <?php endif; ?>
  </div>
</div>

<!-- 圖表 4：郵輪旅客人次長期月趨勢（無來源期間保留 NULL 斷點） -->
<div class="card port-card mb-4">
  <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-graph-up me-1"></i>各港郵輪旅客人次月趨勢（<?= h($selectedPort === 'ALL' ? count($activeMonthlyCodes) . ' 港' : $selectedPortName) ?>）</span>
    <span class="badge text-bg-light border text-muted">8366 最新至 <?= h($cruiseLatestLabel) ?></span>
  </div>
  <div class="card-body">
    <div class="port-chart-box">
      <canvas id="cruiseLongChart" aria-label="所選港口郵輪旅客人次長期月趨勢折線圖" role="img"></canvas>
    </div>
    <div class="port-data-note mt-2">
      口徑：<strong>郵輪母港人次＋郵輪掛靠港人次</strong>（去空白／逗號後相加）；依 <code>ports.has_monthly_stats=1</code> 動態呈現 7 港（<?= h($nonMonthlyText) ?> 無月報）。
      <?php if ($cruiseFirstLabel !== null && $cruiseLastLabel !== null && $cruiseMissingRangeText !== null): ?>
        <?= h($cruiseMissingRangeText) ?> 無來源資料，維持 NULL／圖表空白（表格以「—」顯示），不誤標為 0；資料自 <?= h($cruiseFirstLabel) ?> 起至 <?= h($cruiseLastLabel) ?>；缺值維持 <code>null</code>。
      <?php elseif ($cruiseFirstLabel !== null && $cruiseLastLabel !== null): ?>
        資料自 <?= h($cruiseFirstLabel) ?> 起至 <?= h($cruiseLastLabel) ?>；缺值維持 <code>null</code>。
      <?php else: ?>
        目前無資料；缺值維持 <code>null</code>。
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- 圖表 5：門哨進出車輛月趨勢（依實際有值年份動態呈現） -->
<div class="card port-card mb-4">
  <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-bar-chart-line me-1"></i>各港門哨進出車輛月趨勢（<?= h($selectedPort === 'ALL' ? count($activeMonthlyCodes) . ' 港' : $selectedPortName) ?>）</span>
    <span class="badge text-bg-light border text-muted"><?= h($gateRangeText) ?><?= $gateFirstLabel !== null && $gateLastLabel !== null ? ' 真實資料' : '' ?></span>
  </div>
  <div class="card-body">
    <div class="port-chart-box">
      <canvas id="gateLongChart" aria-label="所選港口門哨進出車輛月趨勢長條圖" role="img"></canvas>
    </div>
    <div class="port-data-note mt-2">
      口徑：同月 In＋Out 進出車輛數（去千分位）；<?= h($gateFirstYearText) ?> 年為 <?= h($gateFirstRocText) ?> 年官方年報一次性回補（43488／43479，僅高雄／基隆），<?= h($gateLastYearText) ?> 年為 <?= h($gateLastRocText) ?> 年官方年報（43488／43479）。
      誠實標註：<?php if ($gateUnpublishedYears !== []): ?><strong><?= h($gateUnpublishedYearsText) ?> 年官方尚未發布</strong>，不延伸圖表、不以 0 表示；<?php else: ?><strong>後續年度尚無未發布資料</strong>；<?php endif; ?><strong><?= h($gateNullPortsText) ?> 門哨欄位為 NULL</strong>、<strong><?= h($gateZeroPortsText) ?> <?= h($gateLastYearText) ?> 年門哨為 0</strong>、其餘港口自 <?= h($gateLastYearText) ?> 年起有值；年度明細表<?php if ($gateUnpublishedYears !== []): ?> <?= h($gateUnpublishedYearsText) ?> 年<?php endif; ?>顯示「尚未發布」。
    </div>
  </div>
</div>

<!-- 圖表 6：核准排程時數前 10 名碼頭 -->
<div class="card port-card mb-4">
  <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-list-ol me-1"></i>核准排程時數前 10 名碼頭排行</span>
    <span class="small text-muted fw-normal">v_berth_utilization：依 reserved_hours 由高至低取前 10 名（全部年度核准配置）</span>
  </div>
  <div class="card-body">
    <?php if ($berthRows === []): ?>
      <div class="port-empty-state">
        <i class="bi bi-inbox"></i>
        <div class="fw-semibold">目前尚無正式靠泊排程紀錄</div>
      </div>
    <?php else: ?>
      <div class="port-chart-box">
        <canvas id="berthTopChart" aria-label="核准排程時數前 10 名碼頭排行橫條圖" role="img"></canvas>
      </div>
      <div class="port-data-note mt-2">核准排程時數為 berth_allocations 中狀態為 APPROVED 的配置時段合計；橫條顏色依港口區分，滑鼠停留可查看碼頭名稱、類別與核准配置筆數。</div>
    <?php endif; ?>
  </div>
</div>

<!-- 結構化明細表 -->
<div class="card port-card">
  <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-table me-1"></i><?= h((string) $selectedYear) ?> 年度營運統計明細</span>
    <span class="small text-muted fw-normal">共 <?= h(number_format(count($monthlyRows))) ?> 筆</span>
  </div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-hover port-table port-table-sm align-middle mb-0">
        <thead>
          <tr>
            <th scope="col">港口</th>
            <th scope="col">年月</th>
            <th scope="col" class="text-end">艘次</th>
            <th scope="col" class="text-end">總噸位</th>
            <th scope="col" class="text-end">貨櫃 TEU</th>
            <th scope="col" class="text-end">TEU 月成長率</th>
            <th scope="col" class="text-end">貨物吞吐量</th>
            <th scope="col" class="text-end">吞吐量月成長率</th>
            <th scope="col" class="text-end">郵輪旅客人次</th>
            <th scope="col" class="text-end">門哨進出車輛</th>
            <th scope="col" class="text-center">TEU 港排名</th>
            <th scope="col">資料來源</th>
          </tr>
        </thead>
        <tbody>
          <?php if ($monthlyRows === []): ?>
            <tr>
              <td colspan="12">
                <div class="port-empty-state">
                  <i class="bi bi-inbox"></i>
                  <div class="fw-semibold">此年度尚無營運統計資料</div>
                  <div class="small mt-1">請選擇其他年度，或確認 port_monthly_stats 是否已匯入資料。</div>
                </div>
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($monthlyRows as $row): ?>
              <?php
                $source = (string) $row['data_source'];
                $isDemo = strtoupper($source) === 'DEMO_SEED';
                $teuMomPct = $row['teu_mom_pct'];
                $rowPortCode = (string) $row['port_code'];
                $rowMonth = (int) $row['stat_month'];
                $cargoUnpublished = $cargoUnpublishedFlags[$rowPortCode][$rowMonth] ?? false;
                $prevMonthFlags = $cargoUnpublishedFlags[$rowPortCode] ?? [];
                $prevMonthMissingOrUnpublished = $rowMonth > 1
                    && (!array_key_exists($rowMonth - 1, $prevMonthFlags) || ($prevMonthFlags[$rowMonth - 1] ?? false));
                $cargoMomPct = ($cargoUnpublished || $prevMonthMissingOrUnpublished) ? null : $row['cargo_mom_pct'];
                $gateUnpublished = $row['gate_vehicles'] === null
                    && $gateUnpublishedFromYear !== null
                    && (int) $row['stat_year'] >= $gateUnpublishedFromYear;
              ?>
              <tr>
                <td class="text-nowrap">
                  <div class="fw-semibold"><?= h($row['port_name']) ?></div>
                  <div class="small text-muted"><?= h($row['port_code']) ?></div>
                </td>
                <td class="text-nowrap"><?= h(sprintf('%d-%02d', (int) $row['stat_year'], (int) $row['stat_month'])) ?></td>
                <td class="text-end"><?= h($formatNumber($row['vessel_calls'], 0)) ?></td>
                <td class="text-end"><?= h($formatNumber($row['gross_tonnage_total'], 0)) ?></td>
                <td class="text-end"><?= h($formatNumber($row['container_teu'], 2)) ?></td>
                <td class="text-end <?= is_numeric($teuMomPct) ? ((float) $teuMomPct < 0 ? 'text-danger' : 'text-success') : 'text-muted' ?>">
                  <?= h($formatPercent($teuMomPct)) ?>
                </td>
                <td class="text-end<?= $cargoUnpublished ? ' text-muted' : '' ?>">
                  <?php if ($cargoUnpublished): ?>
                    <span class="port-unpublished" title="8369 貨物吞吐量尚未發布">尚未發布</span>
                  <?php else: ?>
                    <?= h($formatNumber($row['cargo_throughput_mt'], 2)) ?>
                  <?php endif; ?>
                </td>
                <td class="text-end <?= is_numeric($cargoMomPct) ? ((float) $cargoMomPct < 0 ? 'text-danger' : 'text-success') : 'text-muted' ?>">
                  <?= h($formatPercent($cargoMomPct)) ?>
                </td>
                <td class="text-end"><?= h($formatNumber($row['cruise_passengers'], 0)) ?></td>
                <td class="text-end<?= $gateUnpublished ? ' text-muted' : '' ?>">
                  <?php if ($gateUnpublished): ?>
                    <span class="port-unpublished" title="門哨進出車輛官方尚未發布（<?= h((string) (int) $row['stat_year']) ?>）">尚未發布</span>
                  <?php else: ?>
                    <?= h($formatNumber($row['gate_vehicles'], 0)) ?>
                  <?php endif; ?>
                </td>
                <td class="text-center text-nowrap"><?= h($formatRank($row['teu_port_rank'])) ?></td>
                <td class="text-nowrap">
                  <span class="badge <?= $isDemo ? 'port-badge-demo' : 'port-badge-live' ?>">
                    <?= h($isDemo ? '示範資料 DEMO_SEED' : '外部資料 ' . $source) ?>
                  </span>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
  <div class="card-body border-top small text-muted">
    <i class="bi bi-info-circle me-1"></i>
    貨物吞吐量單位依 port_monthly_stats 定義（公噸）；TEU 月成長率與吞吐量月成長率為 NULL 時以「—」顯示（首月或前月未發布／缺漏致無比較基準）。8369 尚未發布月份顯示「尚未發布」，不以 0 或 -100.00% 假象呈現。
    郵輪旅客人次口徑為「郵輪母港人次＋郵輪掛靠港人次」，<?php if ($cruiseMissingRangeText !== null): ?><?= h($cruiseMissingRangeText) ?> 無來源資料顯示「—」；<?php endif; ?>門哨進出車輛為同月 In＋Out，官方年報資料涵蓋 <?= h($gateRangeText) ?>；<?= h($gateUnpublishedYears !== [] ? $gateUnpublishedYearsText . ' 年' : '後續年度') ?>官方尚未發布顯示「尚未發布」。
  </div>
</div>

<script type="application/json" id="analytics-chart-data"><?= json_encode($analyticsPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  'use strict';
  var dataEl = document.getElementById('analytics-chart-data');
  if (!dataEl || !window.Chart) {
    return;
  }

  var payload;
  try {
    payload = JSON.parse(dataEl.textContent || '{}');
  } catch (e) {
    return;
  }

  var monthly = payload.monthly || {};
  var berth = payload.berth || {};
  var ChartCtor = window.Chart;

  // 圖表 1：貨櫃 TEU 月趨勢折線圖
  var teuCanvas = document.getElementById('teuTrendChart');
  if (teuCanvas) {
    new ChartCtor(teuCanvas, {
      type: 'line',
      data: {
        labels: monthly.labels || [],
        datasets: (monthly.teu || []).map(function (ds) {
          return {
            label: ds.label,
            data: ds.data || [],
            borderColor: ds.color,
            backgroundColor: ds.color,
            borderWidth: 2.5,
            pointRadius: 3,
            pointHoverRadius: 5,
            pointBackgroundColor: ds.color,
            pointBorderColor: '#ffffff',
            tension: 0.28,
            fill: false,
            spanGaps: false
          };
        })
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: {
            position: 'bottom',
            labels: { usePointStyle: true, boxWidth: 8, padding: 14 }
          },
          tooltip: {
            callbacks: {
              label: function (ctx) {
                var value = ctx.parsed.y;
                if (value === null || value === undefined || isNaN(Number(value))) {
                  return ctx.dataset.label + '：—';
                }
                return ctx.dataset.label + '：' + Number(value).toLocaleString('zh-TW', { maximumFractionDigits: 2 }) + ' TEU';
              }
            }
          }
        },
        scales: {
          x: {
            title: { display: true, text: '月份' },
            grid: { color: 'rgba(11, 37, 69, 0.06)' }
          },
          y: {
            beginAtZero: true,
            title: { display: true, text: '貨櫃 TEU' },
            ticks: {
              callback: function (value) {
                return Number(value).toLocaleString('zh-TW');
              }
            },
            grid: { color: 'rgba(11, 37, 69, 0.06)' }
          }
        }
      }
    });
  }

  // 圖表 2：貨櫃 TEU 月成長率長條圖（保留 null 空白）
  var momCanvas = document.getElementById('teuMomChart');
  if (momCanvas) {
    new ChartCtor(momCanvas, {
      type: 'bar',
      data: {
        labels: monthly.labels || [],
        datasets: (monthly.mom || []).map(function (ds) {
          return {
            label: ds.label,
            data: ds.data || [],
            backgroundColor: ds.color,
            borderColor: ds.color,
            borderWidth: 1,
            borderRadius: 3,
            barPercentage: 0.82,
            categoryPercentage: 0.72
          };
        })
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: {
            position: 'bottom',
            labels: { boxWidth: 12, padding: 14 }
          },
          tooltip: {
            callbacks: {
              label: function (ctx) {
                var value = ctx.parsed.y;
                if (value === null || value === undefined || isNaN(Number(value))) {
                  return ctx.dataset.label + '：—';
                }
                return ctx.dataset.label + '：' + Number(value).toFixed(2) + '%';
              }
            }
          }
        },
        scales: {
          x: {
            title: { display: true, text: '月份' },
            grid: { display: false }
          },
          y: {
            title: { display: true, text: '月成長率（%）' },
            ticks: {
              callback: function (value) {
                return Number(value).toLocaleString('zh-TW', { maximumFractionDigits: 2 }) + '%';
              }
            },
            grid: { color: 'rgba(11, 37, 69, 0.06)' }
          }
        }
      }
    });
  }

  // 圖表 3：貨物吞吐量月趨勢折線圖（未發布月份資料為 null，保留斷點）
  var cargoCanvas = document.getElementById('cargoTrendChart');
  if (cargoCanvas) {
    new ChartCtor(cargoCanvas, {
      type: 'line',
      data: {
        labels: monthly.labels || [],
        datasets: (monthly.cargo || []).map(function (ds) {
          return {
            label: ds.label,
            data: ds.data || [],
            borderColor: ds.color,
            backgroundColor: ds.color,
            borderWidth: 2.5,
            pointRadius: 3,
            pointHoverRadius: 5,
            pointBackgroundColor: ds.color,
            pointBorderColor: '#ffffff',
            tension: 0.28,
            fill: false,
            spanGaps: false
          };
        })
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: {
            position: 'bottom',
            labels: { usePointStyle: true, boxWidth: 8, padding: 14 }
          },
          tooltip: {
            callbacks: {
              label: function (ctx) {
                var value = ctx.parsed.y;
                if (value === null || value === undefined || isNaN(Number(value))) {
                  return ctx.dataset.label + '：尚未發布／無資料';
                }
                return ctx.dataset.label + '：' + Number(value).toLocaleString('zh-TW', { maximumFractionDigits: 2 }) + ' 公噸';
              }
            }
          }
        },
        scales: {
          x: {
            title: { display: true, text: '月份' },
            grid: { color: 'rgba(11, 37, 69, 0.06)' }
          },
          y: {
            beginAtZero: true,
            title: { display: true, text: '貨物吞吐量（公噸）' },
            ticks: {
              callback: function (value) {
                return Number(value).toLocaleString('zh-TW');
              }
            },
            grid: { color: 'rgba(11, 37, 69, 0.06)' }
          }
        }
      }
    });
  }

  // 圖表 4：郵輪旅客人次長期月趨勢折線圖（無來源期間為 null，圖表保持空白斷點）
  var cruise = payload.cruise_long || {};
  var cruiseCanvas = document.getElementById('cruiseLongChart');
  if (cruiseCanvas) {
    new ChartCtor(cruiseCanvas, {
      type: 'line',
      data: {
        labels: cruise.labels || [],
        datasets: (cruise.datasets || []).map(function (ds) {
          return {
            label: ds.label,
            data: ds.data || [],
            borderColor: ds.color,
            backgroundColor: ds.color,
            borderWidth: 2,
            pointRadius: 1.5,
            pointHoverRadius: 4,
            pointBackgroundColor: ds.color,
            pointBorderColor: '#ffffff',
            tension: 0.2,
            fill: false,
            spanGaps: false
          };
        })
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: {
            position: 'bottom',
            labels: { usePointStyle: true, boxWidth: 8, padding: 14 }
          },
          tooltip: {
            callbacks: {
              label: function (ctx) {
                var value = ctx.parsed.y;
                if (value === null || value === undefined || isNaN(Number(value))) {
                  return ctx.dataset.label + '：—（無資料）';
                }
                return ctx.dataset.label + '：' + Number(value).toLocaleString('zh-TW') + ' 人次';
              }
            }
          }
        },
        scales: {
          x: {
            title: {
              display: true,
              text: '年月（' + ((cruise.labels && cruise.labels.length > 0)
                ? (cruise.labels[0] + '～' + cruise.labels[cruise.labels.length - 1])
                : '無資料') + '）'
            },
            ticks: { autoSkip: true, maxTicksLimit: 12 },
            grid: { color: 'rgba(11, 37, 69, 0.06)' }
          },
          y: {
            beginAtZero: true,
            title: { display: true, text: '郵輪旅客人次' },
            ticks: {
              callback: function (value) {
                return Number(value).toLocaleString('zh-TW');
              }
            },
            grid: { color: 'rgba(11, 37, 69, 0.06)' }
          }
        }
      }
    });
  }

  // 圖表 5：門哨進出車輛月趨勢長條圖（依實際有值年份動態呈現，未發布年度不延伸）
  var gate = payload.gate_long || {};
  var gateCanvas = document.getElementById('gateLongChart');
  if (gateCanvas) {
    new ChartCtor(gateCanvas, {
      type: 'bar',
      data: {
        labels: gate.labels || [],
        datasets: (gate.datasets || []).map(function (ds) {
          return {
            label: ds.label,
            data: ds.data || [],
            backgroundColor: ds.color,
            borderColor: ds.color,
            borderWidth: 1,
            borderRadius: 3,
            barPercentage: 0.82,
            categoryPercentage: 0.72
          };
        })
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: {
            position: 'bottom',
            labels: { boxWidth: 12, padding: 14 }
          },
          tooltip: {
            callbacks: {
              label: function (ctx) {
                var value = ctx.parsed.y;
                if (value === null || value === undefined || isNaN(Number(value))) {
                  return ctx.dataset.label + '：尚未發布／無資料';
                }
                return ctx.dataset.label + '：' + Number(value).toLocaleString('zh-TW') + ' 輛';
              }
            }
          }
        },
        scales: {
          x: {
            title: {
              display: true,
              text: '年月（' + ((gate.labels && gate.labels.length > 0)
                ? (gate.labels[0] + '～' + gate.labels[gate.labels.length - 1])
                : '無資料') + '）'
            },
            ticks: { autoSkip: true, maxTicksLimit: 12 },
            grid: { display: false }
          },
          y: {
            beginAtZero: true,
            title: { display: true, text: '門哨進出車輛（輛）' },
            ticks: {
              callback: function (value) {
                return Number(value).toLocaleString('zh-TW');
              }
            },
            grid: { color: 'rgba(11, 37, 69, 0.06)' }
          }
        }
      }
    });
  }

  // 圖表 6：核准排程時數前 10 名碼頭排行橫條圖
  var berthCanvas = document.getElementById('berthTopChart');
  if (berthCanvas) {
    new ChartCtor(berthCanvas, {
      type: 'bar',
      data: {
        labels: berth.labels || [],
        datasets: [{
          label: '核准排程時數（小時）',
          data: berth.values || [],
          backgroundColor: berth.colors || '#1d6fa5',
          borderRadius: 4,
          barPercentage: 0.68,
          categoryPercentage: 0.82
        }]
      },
      options: {
        indexAxis: 'y',
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              label: function (ctx) {
                var value = ctx.parsed.x;
                if (value === null || value === undefined || isNaN(Number(value))) {
                  return '核准排程時數：—';
                }
                return '核准排程時數：' + Number(value).toFixed(2) + ' 小時';
              },
              afterLabel: function (ctx) {
                var meta = (berth.meta || [])[ctx.dataIndex] || {};
                var category = meta.category === 'NON_OPERATIONAL' ? '非作業碼頭' : '作業碼頭';
                return '碼頭：' + (meta.berth_name || '—') + '／核准配置 ' + Number(meta.approved_alloc_count || 0) + ' 筆／' + category;
              }
            }
          }
        },
        scales: {
          x: {
            beginAtZero: true,
            title: { display: true, text: '核准排程時數（小時）' },
            grid: { color: 'rgba(11, 37, 69, 0.06)' }
          },
          y: {
            grid: { display: false },
            ticks: { autoSkip: false, font: { size: 11 } }
          }
        }
      }
    });
  }
});
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
