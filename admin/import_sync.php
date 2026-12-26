<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/port_registry.php';
require_once __DIR__ . '/../includes/admin_helpers.php';

define('PORTDB_SYNC_INTERNAL', true);
require_once __DIR__ . '/../scripts/sync_open_data.php';
require_once __DIR__ . '/../scripts/sync_monthly_open_data.php';
require_once __DIR__ . '/../scripts/sync_gis_open_data.php';
require_once __DIR__ . '/../scripts/sync_cwa_observations.php';

start_session();
require_login();
$user = require_role(['ADMIN', 'OPERATOR']);

$pageTitle = '匯入與同步';
$pdo = db();

$syncStatusLabels = [
    'SUCCESS' => '成功',
    'PARTIAL' => '部分成功',
    'FAILED' => '失敗',
];
$syncStatusBadges = [
    'SUCCESS' => 'port-status-badge status-approved',
    'PARTIAL' => 'port-status-badge status-pending',
    'FAILED' => 'port-status-badge status-rejected',
];

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// 下載匯入範本（唯讀 GET，不改變狀態）
if ($method === 'GET') {
    $template = admin_get_string('template');
    if ($template === 'port_monthly_stats') {
        $headers = ['port_code', 'stat_year', 'stat_month', 'vessel_calls', 'gross_tonnage_total', 'container_teu', 'cargo_throughput_mt', 'gate_vehicles', 'cruise_passengers', 'data_source'];
        $rows = [
            ['TWKHH', '2026', '1', '120', '4500000', '380000.00', '520000.00', '8500', '1200', 'CSV_IMPORT'],
        ];
        safe_csv_download('template_port_monthly_stats.csv', $headers, $rows);
    } elseif ($template === 'berths') {
        $headers = ['port_code', 'berth_code', 'berth_name', 'category', 'length_m', 'width_m', 'depth_m', 'operator_unit', 'status'];
        $rows = [
            ['TWKHH', 'EXAMPLE-01', '範例碼頭（格式示意）', 'OPERATIONAL', '300.00', '50.00', '14.00', '臺灣港務股份有限公司高雄分公司', 'ACTIVE'],
        ];
        safe_csv_download('template_berths.csv', $headers, $rows);
    }
}

if ($method === 'POST') {
    verify_csrf();
    $action = admin_post_string('action');

    if ($action === 'sync_meteo') {
        try {
            $result = sync_open_meteo_marine($pdo);
            $status = (string) $result['status'];
            $records = (int) $result['records_processed'];
            $errorText = $result['error_message'] !== null && $result['error_message'] !== ''
                ? ' 詳細訊息：' . (string) $result['error_message']
                : '';
            if ($status === 'SUCCESS') {
                set_flash('success', 'Open-Meteo 海氣象同步完成，共寫入／更新 ' . $records . ' 筆預報資料。');
            } elseif ($status === 'PARTIAL') {
                set_flash('warning', 'Open-Meteo 海氣象部分同步完成，成功寫入／更新 ' . $records . ' 筆；部分港口失敗且未覆蓋本地既有資料。' . $errorText);
            } else {
                set_flash('danger', 'Open-Meteo 海氣象同步失敗，本地既有資料未被刪除或覆蓋。' . $errorText);
            }
        } catch (Throwable $e) {
            admin_log_db_error($e, 'Open-Meteo 同步');
            set_flash('danger', 'Open-Meteo 海氣象同步發生未預期錯誤，本地既有資料未被刪除或覆蓋；詳細原因已寫入系統紀錄。');
        }
        redirect('admin/import_sync.php');
    }

    if ($action === 'sync_twport') {
        $mode = admin_post_string('mode');
        if (!in_array($mode, ['live', 'local'], true)) {
            set_flash('danger', '港務動態同步失敗：請選擇即時抓官方 API（live）或讀取本機 raw XML（local）。');
            redirect('admin/import_sync.php');
        }
        try {
            $result = sync_twport_xml($pdo, $mode);
            $status = (string) $result['status'];
            $sources = is_array($result['sources'] ?? null) ? $result['sources'] : [];
            $parts = [];
            foreach ($sources as $src) {
                $srcStatus = (string) $src['status'];
                $line = (string) $src['source_name'] . '：' . ($syncStatusLabels[$srcStatus] ?? $srcStatus);
                if ($srcStatus === 'FAILED') {
                    $line .= '（' . (string) $src['error_message'] . '）';
                } else {
                    $line .= '，movements 新增 ' . (int) $src['movement_inserted']
                        . '／更新 ' . (int) $src['movement_updated']
                        . '，vessels 新增 ' . (int) $src['vessel_inserted']
                        . '／更新 ' . (int) $src['vessel_updated']
                        . '，碼頭命中 ' . (int) $src['berth_matched']
                        . '／未命中 ' . (int) $src['berth_unmatched'];
                    $srcWarnings = is_array($src['warnings'] ?? null) ? $src['warnings'] : [];
                    if ($srcWarnings !== []) {
                        $line .= '，警告 ' . count($srcWarnings) . ' 則（'
                            . implode('；', array_slice($srcWarnings, 0, 3))
                            . (count($srcWarnings) > 3 ? '…' : '') . '）';
                    }
                    if ($srcStatus === 'PARTIAL') {
                        $line .= '（' . (string) $src['error_message'] . '）';
                    }
                }
                $parts[] = $line;
            }
            $detail = '港務動態同步（' . strtoupper($mode) . '）：' . ($parts !== [] ? implode('｜', $parts) : '無來源結果');
            if ($status === 'SUCCESS') {
                set_flash('success', $detail . '（已冪等寫入 vessels／vessel_movements 並記錄 sync_logs）');
            } elseif ($status === 'PARTIAL') {
                set_flash('warning', $detail . '；部分來源失敗，失敗來源未刪除或覆蓋本地既有資料。');
            } else {
                set_flash('danger', $detail . '；全部來源失敗，本地既有資料未被刪除或覆蓋。');
            }
        } catch (Throwable $e) {
            admin_log_db_error($e, '港務動態 XML 同步');
            set_flash('danger', '港務動態 XML 同步發生未預期錯誤，本地既有資料未被刪除或覆蓋；詳細原因已寫入系統紀錄。');
        }
        redirect('admin/import_sync.php');
    }

    if ($action === 'sync_monthly') {
        try {
            $result = sync_monthly_open_data($pdo, false);
            $status = (string) $result['status'];
            $sources = is_array($result['sources'] ?? null) ? $result['sources'] : [];
            $parts = [];
            foreach ($sources as $src) {
                $srcStatus = (string) $src['status'];
                $line = (string) $src['source_name'] . '：' . ($syncStatusLabels[$srcStatus] ?? $srcStatus)
                    . '，下載 ' . (int) $src['download_bytes'] . ' bytes'
                    . '，編碼 ' . ($src['encoding_detected'] !== null ? (string) $src['encoding_detected'] : '未知');
                if ($srcStatus === 'SUCCESS') {
                    $line .= '，新增 ' . (int) ($src['inserted'] ?? 0)
                        . '／更新 ' . (int) ($src['updated'] ?? 0)
                        . '（處理 ' . (int) $src['records_processed'] . ' 筆）';
                } else {
                    $line .= '，錯誤：' . (string) ($src['error_message'] ?? '未知');
                }
                $parts[] = $line;
            }
            $detail = '月報與碼頭同步（' . strtoupper($status) . '）：'
                . ($parts !== [] ? implode('｜', $parts) : '無來源結果');
            if ($status === 'SUCCESS') {
                set_flash('success', $detail . '（已冪等寫入 port_monthly_stats／berths 並記錄 sync_logs）');
            } elseif ($status === 'PARTIAL') {
                set_flash('warning', $detail . '；部分來源失敗，失敗來源未刪除或覆蓋本地既有資料。');
            } else {
                set_flash('danger', $detail . '；全部來源失敗，本地既有資料未被刪除或覆蓋。');
            }
        } catch (Throwable $e) {
            admin_log_db_error($e, '月報與碼頭同步');
            set_flash('danger', '月報與碼頭同步發生未預期錯誤，本地既有資料未被刪除或覆蓋；詳細原因已寫入系統紀錄。');
        }
        redirect('admin/import_sync.php');
    }

    if ($action === 'sync_gis') {
        try {
            $result = sync_gis_open_data($pdo, false);
            $status = (string) $result['status'];
            $sources = is_array($result['sources'] ?? null) ? $result['sources'] : [];
            $parts = [];
            foreach ($sources as $src) {
                $srcStatus = (string) $src['status'];
                $line = (string) $src['source_name'] . '：' . ($syncStatusLabels[$srcStatus] ?? $srcStatus)
                    . '，下載 ' . (int) $src['download_bytes'] . ' bytes';
                if ($srcStatus === 'SUCCESS') {
                    $line .= '，新增 ' . (int) ($src['inserted'] ?? 0)
                        . '／更新 ' . (int) ($src['updated'] ?? 0)
                        . '（處理 ' . (int) $src['records_processed'] . ' 筆）';
                } else {
                    $line .= '，錯誤：' . (string) ($src['error_message'] ?? '未知');
                }
                $parts[] = $line;
            }
            $detail = '海域與礙航圖資同步（' . strtoupper($status) . '）：'
                . ($parts !== [] ? implode('｜', $parts) : '無來源結果');
            if ($status === 'SUCCESS') {
                set_flash('success', $detail . '（已冪等寫入 navigation_notices／artificial_reefs 並記錄 sync_logs）');
            } elseif ($status === 'PARTIAL') {
                set_flash('warning', $detail . '；部分來源失敗，失敗來源未刪除或覆蓋本地既有資料。');
            } else {
                set_flash('danger', $detail . '；全部來源失敗，本地既有資料未被刪除或覆蓋。');
            }
        } catch (Throwable $e) {
            admin_log_db_error($e, '海域與礙航圖資同步');
            set_flash('danger', '海域與礙航圖資同步發生未預期錯誤，本地既有資料未被刪除或覆蓋；詳細原因已寫入系統紀錄。');
        }
        redirect('admin/import_sync.php');
    }

    if ($action === 'sync_cwa') {
        try {
            $result = sync_cwa_observations($pdo, false);
            $status = (string) $result['status'];
            $sources = is_array($result['sources'] ?? null) ? $result['sources'] : [];
            $parts = [];
            foreach ($sources as $src) {
                $srcStatus = (string) $src['status'];
                $line = (string) $src['source_name'] . '：' . ($syncStatusLabels[$srcStatus] ?? $srcStatus);
                if ($srcStatus === 'SUCCESS') {
                    $line .= '，處理 ' . (int) $src['records_processed'] . ' 筆';
                    if ($src['inserted'] !== null) {
                        $line .= '（新增 ' . (int) $src['inserted']
                            . '／更新 ' . (int) $src['updated']
                            . '／未變更 ' . (int) $src['unchanged'] . '）';
                    }
                } else {
                    $line .= '，錯誤：' . (string) ($src['error_message'] ?? '未知');
                }
                $parts[] = $line;
            }
            $detail = '中央氣象署即時海況／潮位同步（' . strtoupper($status) . '）：'
                . ($parts !== [] ? implode('｜', $parts) : '無來源結果');
            if ($status === 'SUCCESS') {
                set_flash('success', $detail . '（已冪等寫入 marine_observations 並記錄 sync_logs）');
            } elseif ($status === 'PARTIAL') {
                set_flash('warning', $detail . '；部分來源失敗，失敗來源未刪除或覆蓋本地既有資料。');
            } else {
                set_flash('danger', $detail . '；全部來源失敗，本地既有資料未被刪除或覆蓋。');
            }
        } catch (Throwable $e) {
            admin_log_db_error($e, '中央氣象署海況／潮位同步');
            set_flash('danger', '中央氣象署海況／潮位同步發生未預期錯誤，本地既有資料未被刪除或覆蓋；詳細原因已寫入系統紀錄。');
        }
        redirect('admin/import_sync.php');
    }

    if ($action === 'import_csv') {
        $targetType = admin_post_string('target_type');
        if (!in_array($targetType, ['port_monthly_stats', 'berths'], true)) {
            set_flash('danger', 'CSV 匯入失敗：請選擇有效的匯入目標。');
            redirect('admin/import_sync.php');
        }

        $file = $_FILES['csv_file'] ?? null;
        if (!is_array($file) || !isset($file['error']) || is_array($file['error'])) {
            set_flash('danger', 'CSV 匯入失敗：請選擇要上傳的 CSV 檔案。');
            redirect('admin/import_sync.php');
        }

        $uploadError = (int) $file['error'];
        if ($uploadError !== UPLOAD_ERR_OK) {
            $uploadMessages = [
                UPLOAD_ERR_INI_SIZE => '檔案超過 PHP 上傳大小限制。',
                UPLOAD_ERR_FORM_SIZE => '檔案超過表單大小限制。',
                UPLOAD_ERR_PARTIAL => '檔案僅部分上傳，請重新嘗試。',
                UPLOAD_ERR_NO_FILE => '未選擇檔案。',
                UPLOAD_ERR_NO_TMP_DIR => '伺服器缺少暫存目錄。',
                UPLOAD_ERR_CANT_WRITE => '伺服器無法寫入暫存檔。',
                UPLOAD_ERR_EXTENSION => 'PHP 擴充中止了檔案上傳。',
            ];
            set_flash('danger', 'CSV 匯入失敗：' . ($uploadMessages[$uploadError] ?? '檔案上傳錯誤（代碼 ' . $uploadError . '）。'));
            redirect('admin/import_sync.php');
        }

        $originalName = isset($file['name']) && is_string($file['name']) ? $file['name'] : '';
        $size = isset($file['size']) ? (int) $file['size'] : 0;
        $tmpName = isset($file['tmp_name']) && is_string($file['tmp_name']) ? $file['tmp_name'] : '';

        if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'csv') {
            set_flash('danger', 'CSV 匯入失敗：僅接受副檔名為 .csv 的檔案。');
            redirect('admin/import_sync.php');
        }
        if ($size <= 0) {
            set_flash('danger', 'CSV 匯入失敗：檔案內容為空。');
            redirect('admin/import_sync.php');
        }
        if ($size > 2 * 1024 * 1024) {
            set_flash('danger', 'CSV 匯入失敗：檔案大小上限為 2 MB。');
            redirect('admin/import_sync.php');
        }
        if ($tmpName === '' || !is_uploaded_file($tmpName)) {
            set_flash('danger', 'CSV 匯入失敗：找不到有效的上傳暫存檔。');
            redirect('admin/import_sync.php');
        }

        $tempPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . 'portdb_csv_' . bin2hex(random_bytes(8)) . '.csv';
        if (!move_uploaded_file($tmpName, $tempPath)) {
            set_flash('danger', 'CSV 匯入失敗：無法移動上傳檔案至暫存位置。');
            redirect('admin/import_sync.php');
        }

        try {
            $result = import_csv_file($pdo, $targetType, $tempPath);
            $status = (string) $result['status'];
            $records = (int) $result['records_processed'];
            $encoding = $result['encoding_detected'] !== null ? (string) $result['encoding_detected'] : '未知';
            if ($status === 'SUCCESS') {
                set_flash('success', 'CSV 匯入成功：偵測編碼 ' . $encoding . '，共處理 ' . $records . ' 筆資料（冪等寫入）。');
            } else {
                $errText = $result['error_message'] !== null && $result['error_message'] !== ''
                    ? ' 原因：' . (string) $result['error_message']
                    : '';
                set_flash('danger', 'CSV 匯入失敗：偵測編碼 ' . $encoding . '，未寫入任何資料（交易已回滾）。' . $errText);
            }
        } catch (Throwable $e) {
            admin_log_db_error($e, 'CSV 匯入');
            set_flash('danger', 'CSV 匯入發生未預期錯誤，未寫入任何資料。');
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
        redirect('admin/import_sync.php');
    }

    set_flash('danger', '未識別的操作請求。');
    redirect('admin/import_sync.php');
}

$healthDefinitions = [
    [
        'key' => 'twport_8157',
        'label' => '高雄港進港預報 8157',
        'tier' => 'fast',
        'tier_label' => 'Fast（每 15 分鐘）',
        'official_frequency' => '官方頻率：每 10 分',
        'threshold_seconds' => 45 * 60,
        'threshold_label' => '逾期閾值：超過 45 分鐘',
        'overdue_label' => '待更新',
        'overdue_detail' => '已超過 45 分鐘未成功',
        'ok_detail' => '45 分鐘內成功',
        'source_names' => ['TWPORT_8157_LIVE', 'TWPORT_8157_LOCAL'],
        'description' => '高雄港進港預報次序（XML）',
        'note' => null,
    ],
    [
        'key' => 'twport_16826',
        'label' => '高雄港近 24h 出港 16826',
        'tier' => 'fast',
        'tier_label' => 'Fast（每 15 分鐘）',
        'official_frequency' => '官方頻率：每 10 分',
        'threshold_seconds' => 45 * 60,
        'threshold_label' => '逾期閾值：超過 45 分鐘',
        'overdue_label' => '待更新',
        'overdue_detail' => '已超過 45 分鐘未成功',
        'ok_detail' => '45 分鐘內成功',
        'source_names' => ['TWPORT_16826_LIVE', 'TWPORT_16826_LOCAL'],
        'description' => '高雄港最近 24 小時船舶實際進／出港時間（XML）',
        'note' => null,
    ],
    [
        'key' => 'twport_16826_in',
        'label' => '高雄港近 24h 實際進港／移泊 16826 type=6',
        'tier' => 'fast',
        'tier_label' => 'Fast（每 15 分鐘）',
        'official_frequency' => '官方頻率：每 10 分',
        'threshold_seconds' => 45 * 60,
        'threshold_label' => '逾期閾值：超過 45 分鐘',
        'overdue_label' => '待更新',
        'overdue_detail' => '已超過 45 分鐘未成功',
        'ok_detail' => '45 分鐘內成功',
        'source_names' => ['TWPORT_16826_IN_LIVE', 'TWPORT_16826_IN_LOCAL'],
        'description' => '高雄港最近 24 小時船舶實際進港與移泊（XML，type=6）',
        'note' => null,
    ],
    [
        'key' => 'twport_17017',
        'label' => '基隆港近 24h 出港 17017',
        'tier' => 'hourly',
        'tier_label' => 'Hourly（每 1 小時）',
        'official_frequency' => '官方頻率：不定期更新',
        'threshold_seconds' => 3 * 3600,
        'threshold_label' => '逾期閾值：超過 3 小時',
        'overdue_label' => '待更新',
        'overdue_detail' => '已超過 3 小時未成功',
        'ok_detail' => '3 小時內成功',
        'source_names' => ['TWPORT_17017_LIVE', 'TWPORT_17017_LOCAL'],
        'description' => '基隆港最近 24 小時船舶實際進／出港時間（XML）',
        'note' => null,
    ],
    [
        'key' => 'twport_17018',
        'label' => '基隆港進港預報 17018',
        'tier' => 'hourly',
        'tier_label' => 'Hourly（每 1 小時）',
        'official_frequency' => '官方頻率：不定期更新',
        'threshold_seconds' => 3 * 3600,
        'threshold_label' => '逾期閾值：超過 3 小時',
        'overdue_label' => '待更新',
        'overdue_detail' => '已超過 3 小時未成功',
        'ok_detail' => '3 小時內成功',
        'source_names' => ['TWPORT_17018_LIVE', 'TWPORT_17018_LOCAL'],
        'description' => '基隆港進港預報次序（XML，type=6）',
        'note' => null,
    ],
    [
        'key' => 'open_meteo',
        'label' => 'Open-Meteo 海氣象',
        'tier' => 'hourly',
        'tier_label' => 'Hourly（每 1 小時）',
        'official_frequency' => '官方頻率：逐小時預報',
        'threshold_seconds' => 3 * 3600,
        'threshold_label' => '逾期閾值：超過 3 小時',
        'overdue_label' => '待更新',
        'overdue_detail' => '已超過 3 小時未成功',
        'ok_detail' => '3 小時內成功',
        'source_names' => ['OPEN_METEO_MARINE'],
        'description' => '每小時海氣象預報（浪高、浪向、浪週期、海表溫）',
        'note' => null,
    ],
    [
        'key' => 'cwa_buoy',
        'label' => 'CWA 海象浮標 O-B0076-001',
        'tier' => 'hourly',
        'tier_label' => 'Hourly（每 1 小時）',
        'official_frequency' => '官方頻率：逐小時',
        'threshold_seconds' => 3 * 3600,
        'threshold_label' => '逾期閾值：超過 3 小時',
        'overdue_label' => '待更新',
        'overdue_detail' => '已超過 3 小時未成功',
        'ok_detail' => '3 小時內成功',
        'source_names' => ['CWA_O-B0076-001'],
        'description' => '中央氣象署即時海況測站中繼資料（84 站座標／屬性，用於挑選代表測站）',
        'note' => 'O-B0076-001 實測僅含測站中繼資料與狀態（StationObsTimes 全為 null），數值觀測在 O-B0075-001',
    ],
    [
        'key' => 'cwa_tide',
        'label' => 'CWA 潮位站 O-B0075-001',
        'tier' => 'hourly',
        'tier_label' => 'Hourly（每 1 小時）',
        'official_frequency' => '官方頻率：逐小時',
        'threshold_seconds' => 3 * 3600,
        'threshold_label' => '逾期閾值：超過 3 小時',
        'overdue_label' => '待更新',
        'overdue_detail' => '已超過 3 小時未成功',
        'ok_detail' => '3 小時內成功',
        'source_names' => ['CWA_O-B0075-001'],
        'description' => '中央氣象署即時海況／潮位數值觀測（浪高、週期、海溫、潮位、風速）',
        'note' => '階段 8D 已擴充為 9 港 18 主站＋4 備援浮標站（共 22 站，port_cwa_stations／O-B0076-001 測站中繼資料）；缺測值清洗為 NULL',
    ],
    [
        'key' => 'monthly_8365',
        'label' => '8365 進出港船舶艘次／噸位',
        'tier' => 'monthly',
        'tier_label' => 'Monthly（每月 1、15 日 03:30）',
        'official_frequency' => '官方頻率：每 1 月',
        'threshold_seconds' => 20 * 86400,
        'threshold_label' => '逾期閾值：超過 20 天',
        'overdue_label' => '建議更新',
        'overdue_detail' => '已超過 20 天未成功',
        'ok_detail' => '20 天內成功',
        'source_names' => ['AUTO_MONTHLY:8365', 'REAL_IMPORT:8365'],
        'description' => '7 港進港艘次與總噸位月報（2001-01～2026-10）',
        'note' => null,
    ],
    [
        'key' => 'monthly_8368',
        'label' => '8368 貨櫃裝卸量 TEU',
        'tier' => 'monthly',
        'tier_label' => 'Monthly（每月 1、15 日 03:30）',
        'official_frequency' => '官方頻率：每 1 月',
        'threshold_seconds' => 20 * 86400,
        'threshold_label' => '逾期閾值：超過 20 天',
        'overdue_label' => '建議更新',
        'overdue_detail' => '已超過 20 天未成功',
        'ok_detail' => '20 天內成功',
        'source_names' => ['AUTO_MONTHLY:8368', 'REAL_IMPORT:8368'],
        'description' => '7 港貨櫃 TEU 月報（2001-01～2026-10）',
        'note' => null,
    ],
    [
        'key' => 'monthly_8369',
        'label' => '8369 貨物吞吐量',
        'tier' => 'monthly',
        'tier_label' => 'Monthly（每月 1、15 日 03:30）',
        'official_frequency' => '官方頻率：每 1 月',
        'threshold_seconds' => 20 * 86400,
        'threshold_label' => '逾期閾值：超過 20 天',
        'overdue_label' => '建議更新',
        'overdue_detail' => '已超過 20 天未成功',
        'ok_detail' => '20 天內成功',
        'source_names' => ['AUTO_MONTHLY:8369', 'REAL_IMPORT:8369'],
        'description' => '7 港貨物吞吐量月報（8369 最新至 2026-08）',
        'note' => null,
    ],
    [
        'key' => 'monthly_8366',
        'label' => '8366 郵輪旅客人次',
        'tier' => 'monthly',
        'tier_label' => 'Monthly（每月 1、15 日 03:30）',
        'official_frequency' => '官方頻率：每 1 月',
        'threshold_seconds' => 20 * 86400,
        'threshold_label' => '逾期閾值：超過 20 天',
        'overdue_label' => '建議更新',
        'overdue_detail' => '已超過 20 天未成功',
        'ok_detail' => '20 天內成功',
        'source_names' => ['AUTO_MONTHLY:8366', 'REAL_IMPORT:8366'],
        'description' => '7 港郵輪旅客人次月報（郵輪母港人次＋郵輪掛靠港人次）',
        'note' => null,
    ],
    [
        'key' => 'monthly_43488',
        'label' => '43488 基隆港門哨',
        'tier' => 'annual',
        'tier_label' => 'Annual（每季 1 日 04:00）',
        'official_frequency' => '官方頻率：每 1 年',
        'threshold_seconds' => 110 * 86400,
        'threshold_label' => '逾期閾值：超過 110 天',
        'overdue_label' => '建議更新',
        'overdue_detail' => '已超過 110 天未成功',
        'ok_detail' => '110 天內成功',
        'source_names' => ['AUTO_MONTHLY:43488', 'REAL_IMPORT:43488'],
        'description' => '基隆港門哨進出車輛月報（年報層）',
        'note' => '114 年／2025 固定年度資源，新年度需確認官方資源 ID',
    ],
    [
        'key' => 'monthly_43479',
        'label' => '43479 高雄港門哨',
        'tier' => 'annual',
        'tier_label' => 'Annual（每季 1 日 04:00）',
        'official_frequency' => '官方頻率：每 1 年',
        'threshold_seconds' => 110 * 86400,
        'threshold_label' => '逾期閾值：超過 110 天',
        'overdue_label' => '建議更新',
        'overdue_detail' => '已超過 110 天未成功',
        'ok_detail' => '110 天內成功',
        'source_names' => ['AUTO_MONTHLY:43479', 'REAL_IMPORT:43479'],
        'description' => '高雄港門哨進出車輛月報（年報層）',
        'note' => '114 年／2025 固定年度資源，新年度需確認官方資源 ID',
    ],
    [
        'key' => 'monthly_100783',
        'label' => '100783 高雄港碼頭設施',
        'tier' => 'annual',
        'tier_label' => 'Annual（每季 1 日 04:00）',
        'official_frequency' => '官方頻率：每 1 年',
        'threshold_seconds' => 110 * 86400,
        'threshold_label' => '逾期閾值：超過 110 天',
        'overdue_label' => '建議更新',
        'overdue_detail' => '已超過 110 天未成功',
        'ok_detail' => '110 天內成功',
        'source_names' => ['AUTO_MONTHLY:100783', 'REAL_IMPORT:100783'],
        'description' => '高雄港碼頭設施與尺寸資料',
        'note' => null,
    ],
    [
        'key' => 'monthly_73218',
        'label' => '73218 基隆港碼頭設施',
        'tier' => 'annual',
        'tier_label' => 'Annual（每季 1 日 04:00）',
        'official_frequency' => '官方頻率：不定期更新',
        'threshold_seconds' => 110 * 86400,
        'threshold_label' => '逾期閾值：超過 110 天',
        'overdue_label' => '建議更新',
        'overdue_detail' => '已超過 110 天未成功',
        'ok_detail' => '110 天內成功',
        'source_names' => ['AUTO_MONTHLY:73218', 'REAL_IMPORT:73218'],
        'description' => '基隆港碼頭設施與尺寸資料（58 列）',
        'note' => '同碼重複列以類別後綴區隔；僅寫入官方碼頭資料',
    ],
    [
        'key' => 'gis_179037',
        'label' => '179037 航船布告',
        'tier' => 'daily',
        'tier_label' => 'Daily（每日 04:15）',
        'official_frequency' => '官方頻率：不定期更新',
        'threshold_seconds' => 36 * 3600,
        'threshold_label' => '逾期閾值：超過 36 小時',
        'overdue_label' => '待更新',
        'overdue_detail' => '已超過 36 小時未成功',
        'ok_detail' => '36 小時內成功',
        'source_names' => ['AUTO_GIS:179037'],
        'description' => '航船布告／礙航警示（GeoJSON，Point／LineString／Polygon）',
        'note' => '官方 301 重導向僅允許 HTTPS；geometry 為 null 者保留但 near_port=OTHER',
    ],
    [
        'key' => 'gis_49099',
        'label' => '49099 人工魚礁禁漁區',
        'tier' => 'annual',
        'tier_label' => 'Annual（每季 1 日 04:00）',
        'official_frequency' => '官方頻率：不定期更新',
        'threshold_seconds' => 110 * 86400,
        'threshold_label' => '逾期閾值：超過 110 天',
        'overdue_label' => '建議更新',
        'overdue_detail' => '已超過 110 天未成功',
        'ok_detail' => '110 天內成功',
        'source_names' => ['AUTO_GIS:49099'],
        'description' => '人工魚礁禁漁區（Polygon／Point）',
        'note' => '半徑浬產生 32 邊形 Polygon、四點型完整解析才產生 Polygon；其餘保守降級中心 Point',
    ],
    // 階段 8C-2：新增 3 張彙總群組卡片（原 18 張保留不破壞，合計 21 張）
    [
        'key' => 'tpnet_7ports_t5',
        'label' => '7 港 tpnet 進港預報（type=5）',
        'tier' => 'fast',
        'tier_label' => 'Fast（每 15 分鐘）',
        'official_frequency' => '官方頻率：每 10 分',
        'threshold_seconds' => 45 * 60,
        'threshold_label' => '逾期閾值：超過 45 分鐘',
        'overdue_label' => '待更新',
        'overdue_detail' => '已超過 45 分鐘未成功',
        'ok_detail' => '45 分鐘內成功',
        'source_names' => [
            'TWPORT_TPE_T5_LIVE', 'TWPORT_TXG_T5_LIVE', 'TWPORT_TXG_T5_LOCAL',
            'TWPORT_HUN_T5_LIVE', 'TWPORT_SUO_T5_LIVE', 'TWPORT_APG_T5_LIVE',
            'TWPORT_PUT_T5_LIVE', 'TWPORT_MZG_T5_LIVE',
        ],
        'description' => '7 港（臺北／臺中／花蓮／蘇澳／安平／布袋／澎湖）tpnet type=5 進港預報彙總',
        'note' => '彙總群組卡：各港仍逐一寫入 sync_logs；TWPORT_TXG 另有本機 raw 來源',
    ],
    [
        'key' => 'tpnet_7ports_t6',
        'label' => '7 港 tpnet 進港實際（type=6）',
        'tier' => 'fast',
        'tier_label' => 'Fast（每 15 分鐘）',
        'official_frequency' => '官方頻率：每 10 分',
        'threshold_seconds' => 45 * 60,
        'threshold_label' => '逾期閾值：超過 45 分鐘',
        'overdue_label' => '待更新',
        'overdue_detail' => '已超過 45 分鐘未成功',
        'ok_detail' => '45 分鐘內成功',
        'source_names' => [
            'TWPORT_TPE_T6_LIVE', 'TWPORT_TXG_T6_LIVE', 'TWPORT_TXG_T6_LOCAL',
            'TWPORT_HUN_T6_LIVE', 'TWPORT_SUO_T6_LIVE', 'TWPORT_APG_T6_LIVE',
            'TWPORT_PUT_T6_LIVE', 'TWPORT_MZG_T6_LIVE',
        ],
        'description' => '7 港 tpnet type=6 進港實際／移泊彙總',
        'note' => '彙總群組卡：部分港口（花蓮／蘇澳／安平）來源為空 placeholder（SUCCESS 0 筆）仍保留登錄',
    ],
    [
        'key' => 'tpnet_7ports_t7',
        'label' => '7 港 tpnet 出港實際（type=7）',
        'tier' => 'fast',
        'tier_label' => 'Fast（每 15 分鐘）',
        'official_frequency' => '官方頻率：每 10 分',
        'threshold_seconds' => 45 * 60,
        'threshold_label' => '逾期閾值：超過 45 分鐘',
        'overdue_label' => '待更新',
        'overdue_detail' => '已超過 45 分鐘未成功',
        'ok_detail' => '45 分鐘內成功',
        'source_names' => [
            'TWPORT_TPE_T7_LIVE', 'TWPORT_TXG_T7_LIVE', 'TWPORT_TXG_T7_LOCAL',
            'TWPORT_HUN_T7_LIVE', 'TWPORT_SUO_T7_LIVE', 'TWPORT_APG_T7_LIVE',
            'TWPORT_PUT_T7_LIVE', 'TWPORT_MZG_T7_LIVE',
        ],
        'description' => '7 港 tpnet type=7 出港實際彙總',
        'note' => '彙總群組卡：蘇澳／安平 T7 為空 placeholder（SUCCESS 0 筆）仍保留登錄',
    ],
];

$syncLogs = [];
$listError = null;
$healthLogs = [];
$healthError = null;
$weatherStats = null;
$twportStats = null;
$gisStats = null;
$cwaStats = null;
$allPorts = [];
$portSourceMatrix = [];
$sourceMatrixCategories = [
    'MONTHLY_STATS' => '月營運統計',
    'BERTHS' => '碼頭設施',
    'GATE_VEHICLES' => '門哨車輛',
    'TPNET_ARRIVAL_FORECAST' => 'TPNET T5 進港預報',
    'TPNET_ARRIVAL_ACTUAL' => 'TPNET T6 進港實際',
    'TPNET_DEPARTURE_ACTUAL' => 'TPNET T7 出港實際',
    'TPNET_ANCHOR_SHIFT' => 'TPNET T4 移泊',
    'CRUISE_FORECAST' => '郵輪預報',
    'CRUISE_HISTORY' => '郵輪歷史',
    'FERRY_FORECAST' => '渡輪預報',
    'FERRY_HISTORY' => '渡輪歷史',
];
$sourceAvailabilityLabels = [
    'AVAILABLE' => '可用',
    'EMPTY_PLACEHOLDER' => '空 placeholder',
    'UNAVAILABLE' => '無資料',
];
try {
    $allPorts = get_all_ports($pdo);
    $stmt = $pdo->prepare(
        'SELECT id, source_name, status, records_processed, encoding_detected, error_message, started_at, finished_at
           FROM sync_logs
          ORDER BY id DESC
          LIMIT 30'
    );
    $stmt->execute();
    $syncLogs = $stmt->fetchAll();

    // 健康卡片僅需每個來源最新一次執行與最新一次成功紀錄；以視窗函數限制每來源最多 2 筆，避免全表撈入 PHP。
    $stmt = $pdo->prepare(
        "SELECT id, source_name, status, records_processed, encoding_detected, error_message, started_at, finished_at
           FROM (
               SELECT id, source_name, status, records_processed, encoding_detected, error_message, started_at, finished_at,
                      ROW_NUMBER() OVER (PARTITION BY source_name ORDER BY id DESC) AS rn_any,
                      ROW_NUMBER() OVER (PARTITION BY source_name, status ORDER BY id DESC) AS rn_status
                 FROM sync_logs
                WHERE LEFT(source_name, 13) <> :test_prefix
           ) AS ranked_logs
          WHERE rn_any = 1
             OR (status = 'SUCCESS' AND rn_status = 1)
          ORDER BY id DESC"
    );
    $stmt->execute([':test_prefix' => 'TEST_FAILURE:']);
    $healthLogs = $stmt->fetchAll();

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS total_rows,
                SUM(CASE WHEN data_source = 'OPEN_METEO' THEN 1 ELSE 0 END) AS open_meteo_rows,
                MIN(forecast_time) AS min_time,
                MAX(forecast_time) AS max_time
           FROM weather_forecasts"
    );
    $stmt->execute();
    $weatherStats = $stmt->fetch() ?: null;

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS total_rows,
                COALESCE(SUM(CASE WHEN data_source LIKE 'TWPORT_%' THEN 1 ELSE 0 END), 0) AS twport_rows,
                SUM(CASE WHEN data_source = 'TWPORT_8157' THEN 1 ELSE 0 END) AS rows_8157,
                SUM(CASE WHEN data_source = 'TWPORT_16826' THEN 1 ELSE 0 END) AS rows_16826,
                SUM(CASE WHEN data_source = 'TWPORT_16826_IN' THEN 1 ELSE 0 END) AS rows_16826_in,
                SUM(CASE WHEN data_source = 'TWPORT_17017' THEN 1 ELSE 0 END) AS rows_17017,
                SUM(CASE WHEN data_source = 'TWPORT_17018' THEN 1 ELSE 0 END) AS rows_17018
           FROM vessel_movements"
    );
    $stmt->execute();
    $twportStats = $stmt->fetch() ?: null;
    if ($twportStats !== null) {
        $stmt = $pdo->prepare('SELECT COUNT(*) AS total_vessels FROM vessels');
        $stmt->execute();
        $twportStats['total_vessels'] = (int) ($stmt->fetchColumn() ?: 0);
    }

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS total_rows,
                COALESCE(SUM(CASE WHEN end_date IS NULL OR end_date >= NOW() THEN 1 ELSE 0 END), 0) AS active_rows,
                COALESCE(SUM(CASE WHEN geojson IS NOT NULL AND geometry_type IS NOT NULL THEN 1 ELSE 0 END), 0) AS valid_geom_rows,
                COALESCE(SUM(CASE WHEN near_port = 'OTHER' THEN 1 ELSE 0 END), 0) AS other_rows,
                MAX(synced_at) AS last_synced_at
           FROM navigation_notices"
    );
    $stmt->execute();
    $noticeStats = $stmt->fetch() ?: [];

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS total_rows,
                COALESCE(SUM(CASE WHEN geometry_type = 'POLYGON' THEN 1 ELSE 0 END), 0) AS polygon_rows,
                COALESCE(SUM(CASE WHEN geometry_type = 'POINT' THEN 1 ELSE 0 END), 0) AS point_rows,
                COALESCE(SUM(CASE WHEN near_port = 'OTHER' THEN 1 ELSE 0 END), 0) AS other_rows,
                MAX(synced_at) AS last_synced_at
           FROM artificial_reefs"
    );
    $stmt->execute();
    $reefStats = $stmt->fetch() ?: [];

    $noticeByPort = [];
    $stmt = $pdo->prepare('SELECT near_port, COUNT(*) AS cnt FROM navigation_notices GROUP BY near_port');
    $stmt->execute();
    foreach ($stmt->fetchAll() as $r) {
        $np = (string) $r['near_port'];
        if ($np !== 'OTHER' && $np !== '') {
            $noticeByPort[$np] = (int) $r['cnt'];
        }
    }
    $reefByPort = [];
    $stmt = $pdo->prepare('SELECT near_port, COUNT(*) AS cnt FROM artificial_reefs GROUP BY near_port');
    $stmt->execute();
    foreach ($stmt->fetchAll() as $r) {
        $np = (string) $r['near_port'];
        if ($np !== 'OTHER' && $np !== '') {
            $reefByPort[$np] = (int) $r['cnt'];
        }
    }

    $gisStats = [
        'notices' => [
            'total' => (int) ($noticeStats['total_rows'] ?? 0),
            'active' => (int) ($noticeStats['active_rows'] ?? 0),
            'valid_geometry' => (int) ($noticeStats['valid_geom_rows'] ?? 0),
            'other' => (int) ($noticeStats['other_rows'] ?? 0),
            'by_port' => $noticeByPort,
            'last_synced_at' => ($noticeStats['last_synced_at'] ?? null) !== null ? (string) $noticeStats['last_synced_at'] : null,
        ],
        'reefs' => [
            'total' => (int) ($reefStats['total_rows'] ?? 0),
            'polygon' => (int) ($reefStats['polygon_rows'] ?? 0),
            'point' => (int) ($reefStats['point_rows'] ?? 0),
            'other' => (int) ($reefStats['other_rows'] ?? 0),
            'by_port' => $reefByPort,
            'last_synced_at' => ($reefStats['last_synced_at'] ?? null) !== null ? (string) $reefStats['last_synced_at'] : null,
        ],
    ];

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS total_rows,
                COUNT(DISTINCT station_id) AS station_count,
                COALESCE(SUM(CASE WHEN obs_type = 'BUOY' THEN 1 ELSE 0 END), 0) AS buoy_rows,
                COALESCE(SUM(CASE WHEN obs_type = 'TIDE' THEN 1 ELSE 0 END), 0) AS tide_rows,
                MIN(obs_time) AS min_obs_time,
                MAX(obs_time) AS max_obs_time,
                MAX(fetched_at) AS last_fetched_at
           FROM marine_observations"
    );
    $stmt->execute();
    $cwaStats = $stmt->fetch() ?: null;

    // 階段 8C-2：9 港 × 外部資料來源登錄矩陣（port_data_sources JOIN ports＋最新 sync_logs，排除 TEST_FAILURE:*）
    $latestSyncByName = [];
    $stmt = $pdo->prepare(
        "SELECT source_name, MAX(COALESCE(finished_at, started_at)) AS last_at
           FROM sync_logs
          WHERE LEFT(source_name, 13) <> :test_prefix
          GROUP BY source_name"
    );
    $stmt->execute([':test_prefix' => 'TEST_FAILURE:']);
    foreach ($stmt->fetchAll() as $r) {
        $latestSyncByName[(string) $r['source_name']] = (string) ($r['last_at'] ?? '');
    }

    $stmt = $pdo->prepare(
        'SELECT s.id, s.port_id, p.port_code, p.port_name, p.sort_order, s.source_category,
                s.dataset_code, s.availability, s.is_enabled, s.notes
           FROM port_data_sources s
           JOIN ports p ON p.id = s.port_id
          ORDER BY p.sort_order ASC, s.source_category ASC, s.id ASC'
    );
    $stmt->execute();
    $sourceRows = $stmt->fetchAll();

    $tpnetKeysByPort = [
        'TWTPE' => 'TPE', 'TWTXG' => 'TXG', 'TWHUN' => 'HUN', 'TWSUO' => 'SUO',
        'TWAPG' => 'APG', 'TWBDA' => 'PUT', 'TWMZG' => 'MZG',
    ];
    $matrixByPort = [];
    foreach ($allPorts as $portRow) {
        $matrixByPort[(string) $portRow['port_code']] = [
            'port_code' => (string) $portRow['port_code'],
            'port_name' => (string) $portRow['port_name'],
            'total' => 0,
            'enabled' => 0,
            'available' => 0,
            'empty' => 0,
            'unavailable' => 0,
            'categories' => [],
            'latest_sync_at' => null,
            'latest_sync_source' => null,
        ];
    }
    foreach ($sourceRows as $row) {
        $code = (string) $row['port_code'];
        if (!isset($matrixByPort[$code])) {
            continue;
        }
        $cat = (string) $row['source_category'];
        $avail = (string) $row['availability'];
        $enabled = (int) $row['is_enabled'] === 1;
        $matrixByPort[$code]['total']++;
        if ($enabled) {
            $matrixByPort[$code]['enabled']++;
        }
        if ($avail === 'AVAILABLE') {
            $matrixByPort[$code]['available']++;
        } elseif ($avail === 'EMPTY_PLACEHOLDER') {
            $matrixByPort[$code]['empty']++;
        } else {
            $matrixByPort[$code]['unavailable']++;
        }
        $matrixByPort[$code]['categories'][$cat] = [
            'availability' => $avail,
            'is_enabled' => $enabled,
            'dataset_code' => $row['dataset_code'] !== null ? (string) $row['dataset_code'] : null,
            'notes' => $row['notes'] !== null ? (string) $row['notes'] : '',
        ];

        // 由 dataset_code 推導對應的 sync_logs 來源名稱，取最近一次非 TEST_FAILURE 紀錄
        $datasetCode = $row['dataset_code'] !== null ? (string) $row['dataset_code'] : '';
        $candidateNames = [];
        if (preg_match('/^TPNET:type=(\d)$/', $datasetCode, $m) === 1) {
            $typeNo = $m[1];
            if ($code === 'TWKHH') {
                if ($typeNo === '5') {
                    $candidateNames[] = 'TWPORT_8157_LIVE';
                    $candidateNames[] = 'TWPORT_8157_LOCAL';
                } elseif ($typeNo === '6') {
                    $candidateNames[] = 'TWPORT_16826_IN_LIVE';
                } elseif ($typeNo === '7') {
                    $candidateNames[] = 'TWPORT_16826_LIVE';
                }
            } elseif ($code === 'TWKEL') {
                if ($typeNo === '5') {
                    $candidateNames[] = 'TWPORT_17018_LIVE';
                } elseif ($typeNo === '7') {
                    $candidateNames[] = 'TWPORT_17017_LIVE';
                }
            } elseif (isset($tpnetKeysByPort[$code]) && in_array($typeNo, ['5', '6', '7'], true)) {
                $tKey = $tpnetKeysByPort[$code];
                $candidateNames[] = 'TWPORT_' . $tKey . '_T' . $typeNo . '_LIVE';
                $candidateNames[] = 'TWPORT_' . $tKey . '_T' . $typeNo . '_LOCAL';
            }
        } elseif ($datasetCode !== '') {
            foreach (preg_split('/[\/,]/', $datasetCode) ?: [] as $part) {
                $part = trim($part);
                if ($part === '') {
                    continue;
                }
                $candidateNames[] = 'AUTO_MONTHLY:' . $part;
                $candidateNames[] = 'REAL_IMPORT:' . $part;
            }
        }
        foreach ($candidateNames as $cand) {
            if (!isset($latestSyncByName[$cand])) {
                continue;
            }
            $candAt = $latestSyncByName[$cand];
            if ($candAt === '') {
                continue;
            }
            if ($matrixByPort[$code]['latest_sync_at'] === null || $candAt > $matrixByPort[$code]['latest_sync_at']) {
                $matrixByPort[$code]['latest_sync_at'] = $candAt;
                $matrixByPort[$code]['latest_sync_source'] = $cand;
            }
        }
    }
    $portSourceMatrix = array_values($matrixByPort);
} catch (Throwable $e) {
    admin_log_db_error($e, '同步紀錄查詢');
    $listError = '無法載入同步紀錄，請稍後再試。';
    $healthError = '無法載入同步健康狀態，請稍後再試。';
}

$healthSources = [];
$healthNow = time();
foreach ($healthDefinitions as $def) {
    $latestRun = null;
    $latestSuccess = null;
    foreach ($healthLogs as $log) {
        $sourceName = (string) $log['source_name'];
        if (!in_array($sourceName, $def['source_names'], true)) {
            continue;
        }
        if ($latestRun === null) {
            $latestRun = $log;
        }
        if ($latestSuccess === null && (string) $log['status'] === 'SUCCESS') {
            $latestSuccess = $log;
        }
        if ($latestRun !== null && $latestSuccess !== null) {
            break;
        }
    }

    $successTs = null;
    if ($latestSuccess !== null) {
        $tsRaw = (string) ($latestSuccess['finished_at'] ?? '');
        if ($tsRaw === '') {
            $tsRaw = (string) ($latestSuccess['started_at'] ?? '');
        }
        $ts = $tsRaw !== '' ? strtotime($tsRaw) : false;
        if ($ts !== false) {
            $successTs = $ts;
        }
    }
    $ageSeconds = $successTs !== null ? max(0, $healthNow - $successTs) : null;
    $threshold = (int) $def['threshold_seconds'];
    $overdueLabel = (string) $def['overdue_label'];

    if ($latestSuccess === null || $ageSeconds === null) {
        $healthLevel = 'danger';
        $healthLabel = $overdueLabel;
        $healthDetail = '尚無成功紀錄';
    } elseif ($ageSeconds > $threshold) {
        $healthLevel = 'warning';
        $healthLabel = $overdueLabel;
        $healthDetail = (string) $def['overdue_detail'];
    } else {
        $healthLevel = 'success';
        $healthLabel = '正常';
        $healthDetail = (string) $def['ok_detail'];
    }

    $ageText = '—';
    if ($ageSeconds !== null) {
        if ($ageSeconds < 60) {
            $ageText = '不到 1 分鐘';
        } elseif ($ageSeconds < 3600) {
            $ageText = intdiv($ageSeconds, 60) . ' 分鐘';
        } elseif ($ageSeconds < 86400) {
            $ageText = intdiv($ageSeconds, 3600) . ' 小時';
        } else {
            $ageText = intdiv($ageSeconds, 86400) . ' 天';
        }
    }

    $modeLabel = null;
    if ($latestSuccess !== null) {
        $successSource = (string) $latestSuccess['source_name'];
        if (str_ends_with($successSource, '_LIVE')) {
            $modeLabel = '即時（LIVE）';
        } elseif (str_ends_with($successSource, '_LOCAL')) {
            $modeLabel = '本機（LOCAL）';
        }
    }

    $healthSources[] = [
        'key' => $def['key'],
        'label' => $def['label'],
        'tier' => $def['tier'],
        'category_label' => $def['tier_label'],
        'official_frequency' => $def['official_frequency'],
        'description' => $def['description'],
        'threshold_seconds' => $threshold,
        'threshold_label' => $def['threshold_label'],
        'note' => $def['note'],
        'latest_run' => $latestRun,
        'latest_success' => $latestSuccess,
        'latest_success_mode' => $modeLabel,
        'health_level' => $healthLevel,
        'health_label' => $healthLabel,
        'health_detail' => $healthDetail,
        'age_text' => $ageText,
    ];
}

require __DIR__ . '/../includes/header.php';
?>
<div class="row g-4">
  <div class="col-12 col-lg-3">
    <?php require __DIR__ . '/../includes/admin_nav.php'; ?>
  </div>
  <div class="col-12 col-lg-9">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <div>
        <h1 class="port-section-title fs-4 mb-1"><i class="bi bi-cloud-arrow-down me-2"></i>匯入與同步</h1>
        <p class="text-muted small mb-0">Open-Meteo 海氣象、中央氣象署即時海況／潮位（O-B0076-001／O-B0075-001）、港務動態、月報與碼頭、海域與礙航圖資（179037／49099）一鍵同步、CSV 範本下載與 UTF-8／BIG5 匯入；同步失敗不刪除也不覆蓋本地既有資料。</p>
      </div>
    </div>

    <div class="card port-card mb-4">
      <div class="port-card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-heart-pulse me-1"></i>自動同步健康狀態總覽（共 <?= h((string) count($healthSources)) ?> 張；含 3 張 7 港 tpnet 彙總群組卡）</span>
        <span class="small fw-normal text-muted">依 sync_logs 最近一次 SUCCESS 計算；已排除 TEST_FAILURE:*</span>
      </div>
      <div class="card-body">
        <?php if ($healthError !== null): ?>
          <div class="alert alert-danger mb-0" role="alert"><?= h($healthError) ?></div>
        <?php else: ?>
          <div class="row g-3">
            <?php foreach ($healthSources as $hs): ?>
              <?php
                $level = (string) $hs['health_level'];
                $badgeClass = $level === 'success' ? 'text-bg-success' : ($level === 'warning' ? 'text-bg-warning' : 'text-bg-danger');
                $run = $hs['latest_run'];
                $success = $hs['latest_success'];
              ?>
              <div class="col-12 col-md-6 col-xl-4">
                <div class="card h-100 border">
                  <div class="card-body p-3">
                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                      <div>
                        <div class="fw-semibold"><?= h((string) $hs['label']) ?></div>
                        <div class="small text-muted"><?= h((string) $hs['category_label']) ?></div>
                        <div class="small text-muted"><?= h((string) $hs['description']) ?></div>
                      </div>
                      <span class="badge <?= h($badgeClass) ?>"><?= h((string) $hs['health_label']) ?></span>
                    </div>
                    <div class="small text-muted mb-1"><?= h((string) $hs['official_frequency']) ?>｜<?= h((string) $hs['threshold_label']) ?></div>
                    <div class="small mb-2"><?= h((string) $hs['health_detail']) ?>（<?= h((string) $hs['age_text']) ?>）</div>
                    <div class="small mb-1">
                      <span class="text-muted">最近成功：</span>
                      <?php if ($success !== null): ?>
                        <?= h(admin_format_dt($success['finished_at'] !== null ? (string) $success['finished_at'] : (string) $success['started_at'])) ?>
                        <span class="text-muted">（<?= h((string) $success['source_name']) ?><?php if ($hs['latest_success_mode'] !== null): ?>・<?= h((string) $hs['latest_success_mode']) ?><?php endif; ?>）</span>
                      <?php else: ?>
                        <span class="text-danger">尚無成功紀錄</span>
                      <?php endif; ?>
                    </div>
                    <div class="small">
                      <span class="text-muted">最近執行：</span>
                      <?php if ($run !== null): ?>
                        <?php $runStatus = (string) $run['status']; ?>
                        <span class="<?= h($syncStatusBadges[$runStatus] ?? 'port-status-badge status-cancelled') ?>"><?= h($syncStatusLabels[$runStatus] ?? $runStatus) ?></span>
                        <span class="text-muted"><?= h((string) $run['source_name']) ?>・<?= h(admin_format_dt($run['finished_at'] !== null ? (string) $run['finished_at'] : (string) $run['started_at'])) ?>・<?= h(number_format((int) $run['records_processed'])) ?> 筆</span>
                        <?php if ($runStatus === 'FAILED' && $run['error_message'] !== null && $run['error_message'] !== ''): ?>
                          <div class="text-danger-emphasis mt-1"><?= h((string) $run['error_message']) ?></div>
                        <?php endif; ?>
                      <?php else: ?>
                        <span class="text-muted">尚無執行紀錄</span>
                      <?php endif; ?>
                    </div>
                    <?php if ($hs['note'] !== null): ?>
                      <div class="port-data-note mt-2"><?= h((string) $hs['note']) ?></div>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <!-- 階段 8C-2：9 港 × 外部資料來源登錄矩陣（唯讀） -->
    <div class="card port-card mb-4">
      <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span><i class="bi bi-grid-3x3-gap me-1"></i>9 港 × 外部資料來源登錄矩陣（唯讀）</span>
        <span class="small fw-normal text-muted">port_data_sources JOIN ports＋最新 sync_logs（已排除 TEST_FAILURE:*）；每格為「啟用狀態／可用性」</span>
      </div>
      <div class="card-body p-0">
        <?php if ($portSourceMatrix === []): ?>
          <div class="port-empty-state">
            <i class="bi bi-inbox"></i>目前無法載入外部資料來源登錄矩陣
          </div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-hover port-table port-table-sm align-middle mb-0">
              <thead>
                <tr>
                  <th scope="col">港口</th>
                  <?php foreach ($sourceMatrixCategories as $catLabel): ?>
                    <th scope="col" class="text-nowrap small"><?= h($catLabel) ?></th>
                  <?php endforeach; ?>
                  <th scope="col" class="text-nowrap">登錄合計（啟用／可用／空／無）</th>
                  <th scope="col" class="text-nowrap">最近同步紀錄</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($portSourceMatrix as $mx): ?>
                  <tr>
                    <td class="text-nowrap">
                      <div class="fw-semibold"><?= h($mx['port_name']) ?></div>
                      <div class="small text-muted"><?= h($mx['port_code']) ?></div>
                    </td>
                    <?php foreach ($sourceMatrixCategories as $catKey => $catLabel): ?>
                      <?php $cell = $mx['categories'][$catKey] ?? null; ?>
                      <td class="small text-nowrap">
                        <?php if ($cell === null): ?>
                          <span class="text-muted">—</span>
                        <?php else: ?>
                          <span class="badge <?= $cell['is_enabled'] ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= h($cell['is_enabled'] ? '啟用' : '停用') ?></span>
                          <span class="text-muted"><?= h($sourceAvailabilityLabels[$cell['availability']] ?? $cell['availability']) ?></span>
                          <?php if ($cell['dataset_code'] !== null && $cell['dataset_code'] !== ''): ?>
                            <div class="text-muted" style="font-size:0.72rem;"><?= h($cell['dataset_code']) ?></div>
                          <?php endif; ?>
                        <?php endif; ?>
                      </td>
                    <?php endforeach; ?>
                    <td class="small text-nowrap">
                      <?= h((string) $mx['total']) ?> 筆（啟用 <?= h((string) $mx['enabled']) ?>／可用 <?= h((string) $mx['available']) ?>／空 <?= h((string) $mx['empty']) ?>／無 <?= h((string) $mx['unavailable']) ?>）
                    </td>
                    <td class="small text-nowrap">
                      <?php if ($mx['latest_sync_at'] !== null): ?>
                        <?= h(admin_format_dt((string) $mx['latest_sync_at'])) ?>
                        <div class="text-muted"><?= h((string) ($mx['latest_sync_source'] ?? '')) ?></div>
                      <?php else: ?>
                        <span class="text-muted">尚無對應成功紀錄</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
      <div class="card-body border-top small text-muted">
        <i class="bi bi-info-circle me-1"></i>來源登錄矩陣為唯讀顯示，資料來自 <code>port_data_sources</code>（99 列＝9 港 × 11 類別）與 <code>sync_logs</code> 最近紀錄；布袋港（TWBDA）與澎湖港（TWMZG）月營運統計為 UNAVAILABLE，不臆造月報資料。
      </div>
    </div>

    <div class="row g-3 mb-4">
      <div class="col-12 col-xl-6">
        <div class="card port-card h-100">
          <div class="port-card-header"><i class="bi bi-cloud-sun me-1"></i>Open-Meteo 海氣象同步</div>
          <div class="card-body">
            <p class="small text-muted mb-3">
              呼叫 <code>https://marine-api.open-meteo.com/v1/marine</code>，擷取每小時浪高、浪向、浪週期與海表溫（timezone=Asia/Taipei、forecast_days=3）。
              為避免岸邊座標落在陸地網格，依動態 9 港（<code>ports</code>）使用各港外海取樣點（目前 9 港）。
              連線逾時 15 秒、保留 SSL 憑證驗證；以 <code>ON DUPLICATE KEY UPDATE</code> 冪等寫入 <code>weather_forecasts</code>。
            </p>
            <?php if ($weatherStats !== null): ?>
              <div class="border rounded-3 px-3 py-2 mb-3 small">
                目前預報共 <strong><?= h((string) $weatherStats['total_rows']) ?></strong> 筆，
                其中 OPEN_METEO 來源 <strong><?= h((string) ($weatherStats['open_meteo_rows'] ?? 0)) ?></strong> 筆；
                時間範圍 <?= h(admin_format_dt($weatherStats['min_time'] !== null ? (string) $weatherStats['min_time'] : null)) ?>
                ～ <?= h(admin_format_dt($weatherStats['max_time'] !== null ? (string) $weatherStats['max_time'] : null)) ?>。
              </div>
            <?php endif; ?>
            <form method="post" action="<?= h(BASE_URL . '/admin/import_sync.php') ?>" data-once>
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="sync_meteo">
              <button type="submit" class="btn btn-port-primary">
                <i class="bi bi-cloud-arrow-down me-1"></i>一鍵同步 Open-Meteo 海氣象
              </button>
            </form>
            <div class="port-data-note mt-2">
              <i class="bi bi-shield-check me-1"></i>若 SSL 憑證驗證失敗（cURL errno 60），錯誤訊息會提示檢查 XAMPP 的 cacert.pem，並完整寫入 sync_logs。
            </div>
          </div>
        </div>
      </div>

      <div class="col-12 col-xl-6">
        <div class="card port-card h-100">
          <div class="port-card-header"><i class="bi bi-filetype-csv me-1"></i>CSV 上傳匯入</div>
          <div class="card-body">
            <form method="post" action="<?= h(BASE_URL . '/admin/import_sync.php') ?>" enctype="multipart/form-data" data-once>
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="import_csv">
              <div class="mb-3">
                <label for="target_type" class="form-label">匯入目標 <span class="text-danger">*</span></label>
                <select class="form-select" id="target_type" name="target_type" required>
                  <option value="port_monthly_stats">港埠月報統計（port_monthly_stats）</option>
                  <option value="berths">碼頭資料（berths）</option>
                </select>
              </div>
              <div class="mb-3">
                <label for="csv_file" class="form-label">CSV 檔案（上限 2 MB） <span class="text-danger">*</span></label>
                <input type="file" class="form-control" id="csv_file" name="csv_file" accept=".csv,text/csv" required>
                <div class="form-text">自動偵測 UTF-8（含 BOM）或 BIG5 並轉為 UTF-8；使用單一交易與 ON DUPLICATE KEY UPDATE 冪等寫入。</div>
              </div>
              <button type="submit" class="btn btn-port-primary">
                <i class="bi bi-upload me-1"></i>上傳並匯入
              </button>
            </form>
            <hr>
            <div class="d-flex flex-wrap gap-2">
              <a href="<?= h(BASE_URL . '/admin/import_sync.php?template=port_monthly_stats') ?>" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-download me-1"></i>下載匯入範本（port_monthly_stats）
              </a>
              <a href="<?= h(BASE_URL . '/admin/import_sync.php?template=berths') ?>" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-download me-1"></i>下載匯入範本（berths）
              </a>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="card port-card mb-4">
      <div class="port-card-header"><i class="bi bi-broadcast me-1"></i>港務動態 XML 同步（既有 8157 / 16826 / 16826_in / 17017 / 17018＋7 港 tpnet T5／T6／T7）</div>
      <div class="card-body">
        <p class="small text-muted mb-3">
          解析港務 OpenData 之 BIG5 XML：既有 8157（高雄港進港預報次序）、16826（高雄港最近 24 小時實際出港）、16826_in（高雄港最近 24 小時實際進港／移泊，type=6）、17017（基隆港最近 24 小時實際出港）、17018（基隆港進港預報次序，type=6），以及階段 8C-1 擴充之 7 港（臺北／臺中／花蓮／蘇澳／安平／布袋／澎湖）tpnet type=5／6／7 來源（TWPORT_{TPE|TXG|HUN|SUO|APG|PUT|MZG}_T{5|6|7}_LIVE）。
          先將 BIG5 轉 UTF-8、阻擋 DOCTYPE／ENTITY（XXE 防護），再以封閉式 STATUS 對照表轉換動態，冪等 Upsert 至 <code>vessels</code> 與 <code>vessel_movements</code>。
          單一來源失敗時不刪除也不覆蓋本地既有資料，並逐一來源寫入 <code>sync_logs</code>（TWPORT_8157_LIVE／LOCAL、TWPORT_TXG_T5_LIVE 等）。
        </p>
        <?php if ($twportStats !== null): ?>
          <div class="border rounded-3 px-3 py-2 mb-3 small">
            目前船舶 <strong><?= h((string) ($twportStats['total_vessels'] ?? 0)) ?></strong> 筆；
            船舶動態共 <strong><?= h((string) ($twportStats['total_rows'] ?? 0)) ?></strong> 筆，
            其中 TWPORT 系列來源共 <strong><?= h((string) ($twportStats['twport_rows'] ?? 0)) ?></strong> 筆
            （既有雙港：8157 <strong><?= h((string) ($twportStats['rows_8157'] ?? 0)) ?></strong>、
            16826 <strong><?= h((string) ($twportStats['rows_16826'] ?? 0)) ?></strong>、
            16826_IN <strong><?= h((string) ($twportStats['rows_16826_in'] ?? 0)) ?></strong>、
            17017 <strong><?= h((string) ($twportStats['rows_17017'] ?? 0)) ?></strong>、
            17018 <strong><?= h((string) ($twportStats['rows_17018'] ?? 0)) ?></strong>；其餘為 7 港 tpnet T5／T6／T7）。
          </div>
        <?php endif; ?>
        <form method="post" action="<?= h(BASE_URL . '/admin/import_sync.php') ?>" data-once>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="sync_twport">
          <div class="d-flex flex-wrap gap-2">
            <button type="submit" name="mode" value="live" class="btn btn-port-primary">
              <i class="bi bi-cloud-download me-1"></i>一鍵同步港務動態（即時抓官方 API）
            </button>
            <button type="submit" name="mode" value="local" class="btn btn-outline-secondary">
              <i class="bi bi-hdd me-1"></i>同步港務動態（讀取本機 raw XML）
            </button>
          </div>
        </form>
        <div class="port-data-note mt-2">
          <i class="bi bi-shield-check me-1"></i>即時模式保留 SSL 憑證驗證（CURLOPT_SSL_VERIFYPEER=true、CURLOPT_SSL_VERIFYHOST=2、逾時 20 秒）；若 cURL errno 60 會提示檢查 XAMPP 的 cacert.pem。
        </div>
      </div>
    </div>

    <div class="card port-card mb-4">
      <div class="port-card-header"><i class="bi bi-calendar2-data me-1"></i>一鍵線上同步月報與碼頭（8365 / 8368 / 8369 / 8366 / 43488 / 43479 / 100783 / 73218）</div>
      <div class="card-body">
        <p class="small text-muted mb-3">
          由官方 OpenData 直連下載既有 8365 進出港船舶艘次／噸位、8368 貨櫃裝卸量 TEU、8369 貨物吞吐量、8366 郵輪旅客人次、43488 基隆港門哨進出車輛、43479 高雄港門哨進出車輛、100783 高雄港碼頭設施、73218 基隆港碼頭設施，以及階段 8C-1 擴充之 6 個新來源（43480／43489／43490／157870 門哨車輛與 8133／67140 碼頭設施，共 7 港月報涵蓋）。
          下載至暫存檔並驗證 HTTP 200、非 HTML、編碼（UTF-8／BIG5）、必要欄位與資料列數後，才原子替換 <code>database/raw/</code> 並以單一交易冪等匯入；失敗不覆蓋既有 raw 與 DB，且逐來源寫入 <code>sync_logs</code>。
        </p>
        <form method="post" action="<?= h(BASE_URL . '/admin/import_sync.php') ?>" data-once>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="sync_monthly">
          <button type="submit" class="btn btn-port-primary">
            <i class="bi bi-cloud-arrow-down me-1"></i>一鍵線上同步月報與碼頭（既有 8 來源＋新港 6 來源）
          </button>
        </form>
        <div class="port-data-note mt-2">
          <i class="bi bi-info-circle me-1"></i>8366 郵輪旅客人次口徑為「郵輪母港人次＋郵輪掛靠港人次」（7 港具月報，2001～2011 維持 NULL）；布袋港（TWBDA）與澎湖港（TWMZG）無月報資料（port_data_sources 登錄為 UNAVAILABLE，不臆造）；43488／43479 為民國 114 年（2025）固定年度資源，新年度需確認官方資源 ID；73218 為基隆港碼頭設施（58 列，重複碼以類別後綴區隔，僅寫入官方碼頭資料）。113 年雙港門哨（<code>scripts/backfill_gate_113.php</code>）與 99641 船舶船籍（<code>scripts/backfill_vessels_99641.php</code>）為一次性手動回補 CLI，不在排程中執行。
        </div>
      </div>
    </div>

    <div class="card port-card mb-4">
      <div class="port-card-header"><i class="bi bi-globe-asia-australia me-1"></i>一鍵線上同步海域與礙航圖資（179037 / 49099）</div>
      <div class="card-body">
        <p class="small text-muted mb-3">
          由官方 OpenData 直連下載 179037 航船布告 GeoJSON（交通部航港局，約 9.6 MB，追蹤官方 301 重導向且僅允許 HTTPS）與 49099 人工魚礁禁漁區 JSON（農業部漁業署）。
          下載至暫存檔並驗證 HTTP 200、非 HTML／WAF、JSON 結構與筆數後，才原子替換 <code>database/raw/</code> 並以 Prepared Statement 逐筆冪等 Upsert 至 <code>navigation_notices</code>／<code>artificial_reefs</code>；失敗不覆蓋既有 raw 與 DB，且逐來源寫入 <code>sync_logs</code>（<code>AUTO_GIS:179037</code>／<code>AUTO_GIS:49099</code>）。
        </p>
        <?php if (is_array($gisStats)): ?>
          <div class="border rounded-3 px-3 py-2 mb-3 small">
            航船布告 <strong><?= h((string) $gisStats['notices']['total']) ?></strong> 筆
            （有效 <strong><?= h((string) $gisStats['notices']['active']) ?></strong>、具 geometry <strong><?= h((string) $gisStats['notices']['valid_geometry']) ?></strong>；
            <?php foreach ($allPorts as $gp): ?><?php $gpc = (string) $gp['port_code']; ?><?= h($gpc) ?> <?= h((string) ($gisStats['notices']['by_port'][$gpc] ?? 0)) ?>／<?php endforeach; ?>OTHER <?= h((string) $gisStats['notices']['other']) ?>；
            最後同步 <?= h($gisStats['notices']['last_synced_at'] ?? '尚無資料') ?>）；
            人工魚礁 <strong><?= h((string) $gisStats['reefs']['total']) ?></strong> 筆
            （Polygon <strong><?= h((string) $gisStats['reefs']['polygon']) ?></strong>／Point <strong><?= h((string) $gisStats['reefs']['point']) ?></strong>；
            <?php foreach ($allPorts as $gp): ?><?php $gpc = (string) $gp['port_code']; ?><?= h($gpc) ?> <?= h((string) ($gisStats['reefs']['by_port'][$gpc] ?? 0)) ?>／<?php endforeach; ?>OTHER <?= h((string) $gisStats['reefs']['other']) ?>；
            最後同步 <?= h($gisStats['reefs']['last_synced_at'] ?? '尚無資料') ?>）。
          </div>
        <?php endif; ?>
        <form method="post" action="<?= h(BASE_URL . '/admin/import_sync.php') ?>" data-once>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="sync_gis">
          <button type="submit" class="btn btn-port-primary">
            <i class="bi bi-cloud-arrow-down me-1"></i>一鍵線上同步海域與礙航圖資（179037 / 49099）
          </button>
        </form>
        <div class="port-data-note mt-2">
          <i class="bi bi-info-circle me-1"></i>179037 由 Daily 排程（每日 04:15）同步，49099 由 Annual 排程 Step 2（每季 1 日 04:00）同步；地圖頁透過 <code>public/api_gis.php</code>（階段 8C-2 已支援 ALL＋9 港白名單）動態載入圖層，不將全部筆數直接內嵌 HTML。中央氣象署即時海況／潮位已併入 Hourly 排程（每小時 :07，9 港 18 主站＋4 備援浮標站共 22 站）；<code>public/api_live.php</code> 已提供 9 港 <code>ports_summary</code> 與免 F5 自動刷新（每 60 秒）。
        </div>
      </div>
    </div>

    <div class="card port-card mb-4">
      <div class="port-card-header"><i class="bi bi-water me-1"></i>一鍵線上同步中央氣象署即時海況／潮位（O-B0076-001 / O-B0075-001）</div>
      <div class="card-body">
        <p class="small text-muted mb-3">
          以 <code>config/config.local.php</code> 的 <code>cwa_api_key</code> 作為 <code>Authorization</code> 標頭呼叫中央氣象署 OpenData API（不將授權碼放入 URL、不寫入日誌或錯誤訊息）。
          實測 O-B0076-001（<code>fileapi</code>，追蹤重導向僅允許 HTTPS）僅含 84 站測站中繼資料與狀態、無數值觀測；O-B0075-001（<code>rest/datastore</code>）提供 85 站逐時海況／潮位數值。
          同步時以 O-B0076-001 座標與 <code>port_cwa_stations</code> 動態挑選 9 港 18 主站＋4 備援浮標站（共 22 站）；前台主站優先，必要時明示「備援測站：…（距港心 … km）」不冒充主站，
          清洗 <code>None</code>／<code>-</code>／<code>-99</code>／<code>-999</code> 等缺測值為 <code>NULL</code> 後，以 Prepared Statement 冪等 Upsert 至 <code>marine_observations</code>；失敗不覆蓋既有資料，逐來源寫入 <code>sync_logs</code>（<code>CWA_O-B0076-001</code>／<code>CWA_O-B0075-001</code>）。
        </p>
        <?php if (is_array($cwaStats)): ?>
          <div class="border rounded-3 px-3 py-2 mb-3 small">
            目前實測共 <strong><?= h((string) ($cwaStats['total_rows'] ?? 0)) ?></strong> 筆
            （代表測站 <strong><?= h((string) ($cwaStats['station_count'] ?? 0)) ?></strong> 站；
            BUOY <strong><?= h((string) ($cwaStats['buoy_rows'] ?? 0)) ?></strong>／TIDE <strong><?= h((string) ($cwaStats['tide_rows'] ?? 0)) ?></strong>）；
            觀測時間範圍 <?= h(admin_format_dt($cwaStats['min_obs_time'] !== null ? (string) $cwaStats['min_obs_time'] : null)) ?>
            ～ <?= h(admin_format_dt($cwaStats['max_obs_time'] !== null ? (string) $cwaStats['max_obs_time'] : null)) ?>；
            最後同步 <?= h(admin_format_dt($cwaStats['last_fetched_at'] !== null ? (string) $cwaStats['last_fetched_at'] : null)) ?>。
          </div>
        <?php endif; ?>
        <form method="post" action="<?= h(BASE_URL . '/admin/import_sync.php') ?>" data-once>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="sync_cwa">
          <button type="submit" class="btn btn-port-primary">
            <i class="bi bi-cloud-download me-1"></i>一鍵線上同步中央氣象署即時海況／潮位（O-B0076-001 / O-B0075-001）
          </button>
        </form>
        <div class="port-data-note mt-2">
          <i class="bi bi-shield-check me-1"></i>已併入 Hourly 排程（每小時 :07，<code>scripts\run_sync_scheduled.bat</code> Step 3）；保留 SSL 憑證驗證（<code>CURLOPT_SSL_VERIFYPEER=true</code>、<code>CURLOPT_SSL_VERIFYHOST=2</code>），任一來源失敗皆不刪除既有資料，錯誤訊息中的授權碼一律遮罩為 <code>***REDACTED***</code>。
        </div>
      </div>
    </div>

    <div class="card port-card mb-4">
      <div class="port-card-header">
        <button class="btn btn-link text-decoration-none p-0 text-reset fw-semibold" type="button" data-bs-toggle="collapse" data-bs-target="#scheduledTaskHelp" aria-expanded="false" aria-controls="scheduledTaskHelp">
          <i class="bi bi-calendar2-week me-1"></i>Windows 自動排程設定與維護說明
        </button>
      </div>
      <div id="scheduledTaskHelp" class="collapse">
        <div class="card-body small">
          <p class="mb-2">本機排程分為五層（皆使用各自獨立的 <code>logs\*.lock</code> 防重入，日誌附加於 <code>logs\</code>，結束時刪除 lock 並記錄 exit code）：</p>
          <div class="table-responsive mb-3">
            <table class="table table-sm port-table align-middle mb-0">
              <thead>
                <tr>
                  <th>任務名稱</th>
                  <th>觸發時間</th>
                  <th>批次檔與內容</th>
                  <th>日誌／Lock</th>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <td><code>PortDbSystem_Sync_Fast</code></td>
                  <td>每 15 分鐘（:00／:15／:30／:45）</td>
                  <td><code>scripts\run_sync_fast.bat</code>（既有 8157／16826／16826_in）</td>
                  <td><code>logs\sync_fast.log</code>／<code>logs\sync_fast.lock</code></td>
                </tr>
                <tr>
                  <td><code>PortDbSystem_Sync_Hourly</code></td>
                  <td>每小時 :07</td>
                  <td><code>scripts\run_sync_scheduled.bat</code>（9 港 Open-Meteo＋既有 17017／17018＋7 港 tpnet T5／T6／T7＋9 港 18 主站＋4 備援站中央氣象署 O-B0076-001／O-B0075-001）</td>
                  <td><code>logs\sync_scheduled.log</code>／<code>logs\sync_scheduled.lock</code></td>
                </tr>
                <tr>
                  <td><code>PortDbSystem_Sync_Monthly</code></td>
                  <td>每月 1、15 日 03:30</td>
                  <td><code>scripts\run_sync_monthly.bat</code>（7 港月報 8365／8368／8369／8366）</td>
                  <td><code>logs\sync_monthly.log</code>／<code>logs\sync_monthly.lock</code></td>
                </tr>
                <tr>
                  <td><code>PortDbSystem_Sync_Annual</code></td>
                  <td>每年 1、4、7、10 月 1 日 04:00</td>
                  <td><code>scripts\run_sync_annual.bat</code>（Step 1：既有 43488／43479／100783／73218＋新港 43480／43489／43490／157870／8133／67140；Step 2：49099 人工魚礁禁漁區）</td>
                  <td><code>logs\sync_annual.log</code>／<code>logs\sync_annual.lock</code></td>
                </tr>
                <tr>
                  <td><code>PortDbSystem_Sync_Daily</code></td>
                  <td>每日 04:15</td>
                  <td><code>scripts\run_sync_daily.bat</code>（179037 航船布告）</td>
                  <td><code>logs\sync_daily.log</code>／<code>logs\sync_daily.lock</code></td>
                </tr>
              </tbody>
            </table>
          </div>
          <p class="mb-2"><strong>錯開設計：</strong>Fast 於整刻鐘 :00／:15／:30／:45 執行，Hourly 固定於 :07 執行以避開 Fast 時段；Monthly（03:30）、Annual（04:00）與 Daily（04:15）亦彼此錯開，降低同時連線與 lock 競爭。</p>
          <p class="mb-2">五個任務皆設定 <code>StartWhenAvailable=True</code> 與 <code>WorkingDirectory=C:\xampp\htdocs\port-db-system</code>；完整 PowerShell 建立、查詢、立即測試與移除指令請見 <code>README.md</code>。</p>
          <p class="mb-2">註：民國 113 年雙港門哨回補（<code>scripts\backfill_gate_113.php</code>）與 99641 船舶船籍回填（<code>scripts\backfill_vessels_99641.php</code>）為一次性手動回補 CLI，均未納入 Windows 工作排程。</p>
          <div class="port-data-note">
            <i class="bi bi-exclamation-triangle me-1"></i>需確保 MariaDB 服務執行中；若遇突發斷電或程序異常終止導致排程持續略過，先確認沒有同步程序執行中，再檢查並刪除殘留的 <code>logs\*.lock</code>，下次排程即可恢復。
          </div>
        </div>
      </div>
    </div>

    <div class="card port-card">
      <div class="port-card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-clock-history me-1"></i>最近 30 筆同步與匯入紀錄（sync_logs）</span>
        <span class="small fw-normal text-muted">顯示最新 30 筆，依 id 遞減</span>
      </div>
      <div class="card-body p-0">
        <div class="small text-muted px-3 pt-3">TEST_FAILURE:* 為階段 5A 失敗防呆實測紀錄，不列入健康狀態警示。</div>
        <?php if ($listError !== null): ?>
          <div class="alert alert-danger m-3 mb-0" role="alert"><?= h($listError) ?></div>
        <?php elseif ($syncLogs === []): ?>
          <div class="port-empty-state">
            <i class="bi bi-clock"></i>目前尚無同步或匯入紀錄
          </div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-hover port-table port-table-sm mb-0">
              <thead>
                <tr>
                  <th>#</th>
                  <th>來源</th>
                  <th>狀態</th>
                  <th>處理筆數</th>
                  <th>編碼</th>
                  <th>錯誤／訊息</th>
                  <th>開始時間</th>
                  <th>完成時間</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($syncLogs as $log): ?>
                  <tr>
                    <td><code><?= h((string) $log['id']) ?></code></td>
                    <td class="small fw-semibold"><?= h((string) $log['source_name']) ?></td>
                    <td>
                      <span class="<?= h($syncStatusBadges[(string) $log['status']] ?? 'port-status-badge status-cancelled') ?>">
                        <?= h($syncStatusLabels[(string) $log['status']] ?? (string) $log['status']) ?>
                      </span>
                    </td>
                    <td class="text-end"><?= h(number_format((int) $log['records_processed'])) ?></td>
                    <td class="small"><?= $log['encoding_detected'] !== null ? h((string) $log['encoding_detected']) : '—' ?></td>
                    <td class="small" style="min-width: 220px;">
                      <?php if ($log['error_message'] !== null && $log['error_message'] !== ''): ?>
                        <span class="text-danger-emphasis"><?= nl2br(h((string) $log['error_message'])) ?></span>
                      <?php else: ?>
                        <span class="text-muted">—</span>
                      <?php endif; ?>
                    </td>
                    <td class="small text-nowrap"><?= h(admin_format_dt((string) $log['started_at'])) ?></td>
                    <td class="small text-nowrap"><?= h(admin_format_dt($log['finished_at'] !== null ? (string) $log['finished_at'] : null)) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
