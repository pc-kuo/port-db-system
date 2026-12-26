-- =====================================================================
-- 階段 8D：資料精簡收尾強化（只更新資料，零 DDL、不刪除任何既有資料）
--   1. port_cwa_stations 新增 4 個備援浮標站（is_primary = 0）：
--      TWBDA 46778A 七股資料浮標（距港心 35.44 km）
--      TWTXG 46757B 新竹資料浮標（距港心 62.19 km）
--      TWSUO OAC005 蜜月灣浮標（距港心 39.98 km）
--      TWMZG C6W10 七美資料浮標（距港心 42.45 km）
--      備援站不綁定其他港既有主站（OAC004／46706A），避免
--      marine_observations UNIQUE(dataset_id, station_id, obs_time) 覆蓋其他港資料。
--   2. port_data_sources 更新 TWKEL FERRY_HISTORY（161494 基隆港兩岸渡輪歷年）：
--      實測端點 HTTP 200、111 bytes、雙重 UTF-8 BOM、0 資料列，
--      登錄為 EMPTY_PLACEHOLDER、is_enabled = 0。
--   可重複執行（idempotent）：重跑僅覆寫相同值，不新增重複列。
-- =====================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+08:00';

-- ---------------------------------------------------------------------
-- A. 4 個 CWA 備援浮標站（is_primary = 0）
-- ---------------------------------------------------------------------
INSERT INTO `port_cwa_stations`
    (`port_id`, `obs_type`, `station_id`, `station_name`, `distance_km`,
     `is_primary`, `data_source`, `notes`, `updated_at`)
SELECT p.`id`, 'BUOY', '46778A', '七股資料浮標', 35.44,
       0, 'CWA_O-B0076-001',
       '8D 備援浮標（主站 WRA005 全數缺測時改顯示；距港心 35.44 km）', NOW()
  FROM `ports` p
 WHERE p.`port_code` = 'TWBDA'
ON DUPLICATE KEY UPDATE
    `station_name` = VALUES(`station_name`),
    `distance_km` = VALUES(`distance_km`),
    `is_primary` = VALUES(`is_primary`),
    `data_source` = VALUES(`data_source`),
    `notes` = VALUES(`notes`),
    `updated_at` = VALUES(`updated_at`);

INSERT INTO `port_cwa_stations`
    (`port_id`, `obs_type`, `station_id`, `station_name`, `distance_km`,
     `is_primary`, `data_source`, `notes`, `updated_at`)
SELECT p.`id`, 'BUOY', '46757B', '新竹資料浮標', 62.19,
       0, 'CWA_O-B0076-001',
       '8D 備援浮標（主站 C6F01 最新時段浪高／海溫缺測時改顯示；距港心 62.19 km）', NOW()
  FROM `ports` p
 WHERE p.`port_code` = 'TWTXG'
ON DUPLICATE KEY UPDATE
    `station_name` = VALUES(`station_name`),
    `distance_km` = VALUES(`distance_km`),
    `is_primary` = VALUES(`is_primary`),
    `data_source` = VALUES(`data_source`),
    `notes` = VALUES(`notes`),
    `updated_at` = VALUES(`updated_at`);

INSERT INTO `port_cwa_stations`
    (`port_id`, `obs_type`, `station_id`, `station_name`, `distance_km`,
     `is_primary`, `data_source`, `notes`, `updated_at`)
SELECT p.`id`, 'BUOY', 'OAC005', '蜜月灣浮標', 39.98,
       0, 'CWA_O-B0076-001',
       '8D 備援浮標（主站 46706A 最新時段海溫缺測時改顯示；距港心 39.98 km）', NOW()
  FROM `ports` p
 WHERE p.`port_code` = 'TWSUO'
ON DUPLICATE KEY UPDATE
    `station_name` = VALUES(`station_name`),
    `distance_km` = VALUES(`distance_km`),
    `is_primary` = VALUES(`is_primary`),
    `data_source` = VALUES(`data_source`),
    `notes` = VALUES(`notes`),
    `updated_at` = VALUES(`updated_at`);

INSERT INTO `port_cwa_stations`
    (`port_id`, `obs_type`, `station_id`, `station_name`, `distance_km`,
     `is_primary`, `data_source`, `notes`, `updated_at`)
SELECT p.`id`, 'BUOY', 'C6W10', '七美資料浮標', 42.45,
       0, 'CWA_O-B0076-001',
       '8D 備援浮標（主站 46735A 最新時段浪高／海溫缺測時改顯示；距港心 42.45 km）', NOW()
  FROM `ports` p
 WHERE p.`port_code` = 'TWMZG'
ON DUPLICATE KEY UPDATE
    `station_name` = VALUES(`station_name`),
    `distance_km` = VALUES(`distance_km`),
    `is_primary` = VALUES(`is_primary`),
    `data_source` = VALUES(`data_source`),
    `notes` = VALUES(`notes`),
    `updated_at` = VALUES(`updated_at`);

-- ---------------------------------------------------------------------
-- B. 161494 基隆港兩岸渡輪歷年（TWKEL FERRY_HISTORY）
--    實測端點 HTTP 200、111 bytes、雙重 UTF-8 BOM、0 資料列；
--    僅登錄為空 placeholder，不啟用、不臆造資料。
-- ---------------------------------------------------------------------
UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '161494',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetPastYearsReport?pid=13',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'EMPTY_PLACEHOLDER',
    s.`is_enabled` = 0,
    s.`notes` = '端點 HTTP 200、111 bytes、雙重 UTF-8 BOM、0 資料列（8D 實測；161494 基隆港兩岸渡輪歷年）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'FERRY_HISTORY'
  AND p.`port_code` = 'TWKEL';
