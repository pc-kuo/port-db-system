-- =====================================================================
-- 階段 8B：多港資料模型遷移（可重複執行）
--   A. 擴充 ports（沿用既有 lat／lng 作為港心座標，不重複建立 center_lat／center_lng）
--   B. 解除 navigation_notices／artificial_reefs.near_port 雙港 ENUM 限制
--   C. 建立 port_cwa_stations（CWA 代表測站對照表）並寫入 9 港 18 站
--   D. 建立 port_data_sources（外部開放資料來源登錄表）並填入 8A 查證結果
--
-- 重要註記：
--   - 新增 7 港座標源自階段 8A 盤點港心座標（假設值）；正式上線前仍應確認
--     官方港界／港心座標。
--   - UN/LOCODE 係依 8A 第三方彙整（UN/LOCODE 2025-1）比對，UNECE 官方頁面
--     於 8A 回 HTTP 403；UN/LOCODE 待 UNECE 官方覆核。安平港系統碼採 TWAPG
--     （tpnet／系統內碼差異：tpnet 代碼 APG；勿與 TWANP／ANP 混淆）；
--     布袋港系統碼採 TWBDA（tpnet 代碼 PUT；勿與 TWBDU／BDU 混淆）；
--     澎湖港（馬公）採 TWMZG（tpnet 代碼 MZG）。
--   - 保留既有 ports TWKHH（id 2）、TWKEL（id 3）主鍵與既有非空座標；
--     保留既有 navigation_notices／artificial_reefs 全部資料列與 near_port 值。
--   - 不重跑 schema.sql、不刪除任何業務／稽核資料。
-- =====================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+08:00';

-- ---------------------------------------------------------------------
-- A-1. ports 條件式新增欄位（以 INFORMATION_SCHEMA 判斷，重跑不報錯）
-- ---------------------------------------------------------------------
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ports' AND COLUMN_NAME = 'tpnet_code') = 0,
    'ALTER TABLE `ports` ADD COLUMN `tpnet_code` VARCHAR(10) NULL COMMENT ''港務 OpenData 內部代碼（tpnet）'' AFTER `port_name`',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ports' AND COLUMN_NAME = 'port_category') = 0,
    'ALTER TABLE `ports` ADD COLUMN `port_category` ENUM(''INTERNATIONAL'',''DOMESTIC'') NOT NULL DEFAULT ''INTERNATIONAL'' AFTER `tpnet_code`',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ports' AND COLUMN_NAME = 'monthly_stats_name') = 0,
    'ALTER TABLE `ports` ADD COLUMN `monthly_stats_name` VARCHAR(30) NULL COMMENT ''8365/8368/8369/8366 CSV 港口名稱'' AFTER `port_category`',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ports' AND COLUMN_NAME = 'has_monthly_stats') = 0,
    'ALTER TABLE `ports` ADD COLUMN `has_monthly_stats` TINYINT(1) NOT NULL DEFAULT 0 AFTER `monthly_stats_name`',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ports' AND COLUMN_NAME = 'sort_order') = 0,
    'ALTER TABLE `ports` ADD COLUMN `sort_order` INT NOT NULL DEFAULT 100 AFTER `lng`',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 註：ports 已有 lat／lng（DECIMAL(9,6)）作為經緯度欄位，依 8B 指示沿用，不新增 center_lat／center_lng。

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ports' AND INDEX_NAME = 'uq_ports_tpnet_code') = 0,
    'ALTER TABLE `ports` ADD UNIQUE KEY `uq_ports_tpnet_code` (`tpnet_code`)',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------
-- A-2. 回填既有雙港新欄位（保留原 id 與既有非空座標）
-- ---------------------------------------------------------------------
UPDATE `ports`
   SET `tpnet_code` = 'KHH',
       `port_category` = 'INTERNATIONAL',
       `monthly_stats_name` = '高雄港',
       `has_monthly_stats` = 1,
       `sort_order` = 1
 WHERE `port_code` = 'TWKHH';

UPDATE `ports`
   SET `tpnet_code` = 'KEL',
       `port_category` = 'INTERNATIONAL',
       `monthly_stats_name` = '基隆港',
       `has_monthly_stats` = 1,
       `sort_order` = 2
 WHERE `port_code` = 'TWKEL';

-- ---------------------------------------------------------------------
-- A-3. 新增 7 港（以 port_code 唯一鍵冪等；不覆蓋既有非空座標）
-- ---------------------------------------------------------------------
INSERT INTO `ports`
    (`port_code`, `port_name`, `lat`, `lng`, `tpnet_code`, `port_category`,
     `monthly_stats_name`, `has_monthly_stats`, `sort_order`)
VALUES
    ('TWTPE', '臺北港',        25.163300, 121.378000, 'TPE', 'INTERNATIONAL', '臺北港', 1, 3),
    ('TWTXG', '臺中港',        24.286900, 120.521000, 'TXG', 'INTERNATIONAL', '臺中港', 1, 4),
    ('TWHUN', '花蓮港',        23.987000, 121.617000, 'HUN', 'INTERNATIONAL', '花蓮港', 1, 5),
    ('TWSUO', '蘇澳港',        24.594000, 121.865000, 'SUO', 'INTERNATIONAL', '蘇澳港', 1, 6),
    ('TWAPG', '安平港',        22.986000, 120.150000, 'APG', 'INTERNATIONAL', '安平港', 1, 7),
    ('TWBDA', '布袋港',        23.383000, 120.156000, 'PUT', 'DOMESTIC',      NULL,     0, 8),
    ('TWMZG', '澎湖港（馬公）', 23.565000, 119.565000, 'MZG', 'DOMESTIC',      NULL,     0, 9)
ON DUPLICATE KEY UPDATE
    `lat` = COALESCE(`lat`, VALUES(`lat`)),
    `lng` = COALESCE(`lng`, VALUES(`lng`)),
    `tpnet_code` = VALUES(`tpnet_code`),
    `port_category` = VALUES(`port_category`),
    `monthly_stats_name` = VALUES(`monthly_stats_name`),
    `has_monthly_stats` = VALUES(`has_monthly_stats`),
    `sort_order` = VALUES(`sort_order`);

-- ---------------------------------------------------------------------
-- B. 解除 GIS near_port 雙港 ENUM 限制（保留既有索引與值）
-- ---------------------------------------------------------------------
ALTER TABLE `navigation_notices`
    MODIFY COLUMN `near_port` VARCHAR(16) NOT NULL DEFAULT 'OTHER';

ALTER TABLE `artificial_reefs`
    MODIFY COLUMN `near_port` VARCHAR(16) NOT NULL DEFAULT 'OTHER';

-- ---------------------------------------------------------------------
-- C-1. 建立 port_cwa_stations（各港 CWA 代表測站對照表）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `port_cwa_stations` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `port_id`      INT UNSIGNED NOT NULL,
    `obs_type`     ENUM('BUOY','TIDE') NOT NULL,
    `station_id`   VARCHAR(40) NOT NULL,
    `station_name` VARCHAR(100) NOT NULL,
    `distance_km`  DECIMAL(6,2) NOT NULL,
    `is_primary`   TINYINT(1) NOT NULL DEFAULT 1,
    `data_source`  VARCHAR(40) NOT NULL DEFAULT 'CWA_O-B0076-001',
    `notes`        VARCHAR(255) NULL,
    `updated_at`   DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_port_cwa_station` (`port_id`, `obs_type`, `station_id`),
    KEY `idx_port_cwa_port_type_primary` (`port_id`, `obs_type`, `is_primary`),
    CONSTRAINT `fk_port_cwa_stations_port`
        FOREIGN KEY (`port_id`) REFERENCES `ports` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- C-2. 寫入 9 港 × 2 類 = 18 筆代表站（來自 8A CWA 84 站實測最近站）
-- ---------------------------------------------------------------------
INSERT INTO `port_cwa_stations`
    (`port_id`, `obs_type`, `station_id`, `station_name`, `distance_km`,
     `is_primary`, `data_source`, `notes`, `updated_at`)
SELECT
    p.`id`, s.`obs_type`, s.`station_id`, s.`station_name`, s.`distance_km`,
    1, 'CWA_O-B0076-001', '8A 盤點 35 km 內最近代表站', NOW()
FROM `ports` p
JOIN (
    SELECT 'TWKHH' AS port_code, 'BUOY' AS obs_type, 'COMC08' AS station_id, '彌陀資料浮標' AS station_name, 20.60 AS distance_km
    UNION ALL SELECT 'TWKHH', 'TIDE', 'C4P01', '高雄潮位站', 0.38
    UNION ALL SELECT 'TWKEL', 'BUOY', 'OAC004', '潮境浮標', 6.94
    UNION ALL SELECT 'TWKEL', 'TIDE', 'C4B01', '基隆潮位站', 2.64
    UNION ALL SELECT 'TWTPE', 'BUOY', 'C6AH2', '富貴角資料浮標', 21.77
    UNION ALL SELECT 'TWTPE', 'TIDE', 'C4A06', '淡海潮位站', 3.75
    UNION ALL SELECT 'TWTXG', 'BUOY', 'C6F01', '臺中資料浮標', 11.51
    UNION ALL SELECT 'TWTXG', 'TIDE', 'C4F01', '臺中港潮位站', 1.23
    UNION ALL SELECT 'TWHUN', 'BUOY', '46699A', '花蓮資料浮標', 5.19
    UNION ALL SELECT 'TWHUN', 'TIDE', 'C4T01', '花蓮潮位站', 0.98
    UNION ALL SELECT 'TWSUO', 'BUOY', '46706A', '蘇澳資料浮標', 3.58
    UNION ALL SELECT 'TWSUO', 'TIDE', 'C4U01', '蘇澳潮位站', 0.19
    UNION ALL SELECT 'TWAPG', 'BUOY', 'C6N01', '臺南水位浮標', 1.67
    UNION ALL SELECT 'TWAPG', 'TIDE', '4A', '安平潮位站', 0.26
    UNION ALL SELECT 'TWBDA', 'BUOY', 'WRA005', '外傘頂資料浮標', 34.38
    UNION ALL SELECT 'TWBDA', 'TIDE', 'C4L02', '東石潮位站', 7.64
    UNION ALL SELECT 'TWMZG', 'BUOY', '46735A', '澎湖資料浮標', 18.03
    UNION ALL SELECT 'TWMZG', 'TIDE', 'C4W02', '澎湖潮位站', 1.39
) s ON s.`port_code` = p.`port_code`
ON DUPLICATE KEY UPDATE
    `station_name` = VALUES(`station_name`),
    `distance_km` = VALUES(`distance_km`),
    `is_primary` = VALUES(`is_primary`),
    `data_source` = VALUES(`data_source`),
    `notes` = VALUES(`notes`),
    `updated_at` = VALUES(`updated_at`);

-- ---------------------------------------------------------------------
-- D-1. 建立 port_data_sources（外部來源登錄表）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `port_data_sources` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `port_id`         INT UNSIGNED NOT NULL,
    `source_category` ENUM(
        'MONTHLY_STATS','BERTHS','GATE_VEHICLES',
        'TPNET_ARRIVAL_FORECAST','TPNET_ARRIVAL_ACTUAL','TPNET_DEPARTURE_ACTUAL',
        'TPNET_ANCHOR_SHIFT','CRUISE_FORECAST','CRUISE_HISTORY',
        'FERRY_FORECAST','FERRY_HISTORY'
    ) NOT NULL,
    `dataset_code`    VARCHAR(30) NULL,
    `source_url`      VARCHAR(500) NULL,
    `file_encoding`   VARCHAR(20) NULL,
    `availability`    ENUM('AVAILABLE','EMPTY_PLACEHOLDER','UNAVAILABLE') NOT NULL,
    `is_enabled`      TINYINT(1) NOT NULL DEFAULT 0,
    `notes`           VARCHAR(255) NULL,
    `updated_at`      DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_port_data_source` (`port_id`, `source_category`),
    KEY `idx_port_data_source_category_availability` (`source_category`, `availability`),
    CONSTRAINT `fk_port_data_sources_port`
        FOREIGN KEY (`port_id`) REFERENCES `ports` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- D-2. 先建立 9 港 × 11 類別預設列（查無／未涵蓋 = UNAVAILABLE）
-- ---------------------------------------------------------------------
INSERT IGNORE INTO `port_data_sources`
    (`port_id`, `source_category`, `dataset_code`, `source_url`, `file_encoding`,
     `availability`, `is_enabled`, `notes`, `updated_at`)
SELECT
    p.`id`, c.`source_category`, NULL, NULL, NULL,
    'UNAVAILABLE', 0, '8A 查無免金鑰公開資源或來源未涵蓋', NOW()
FROM `ports` p
CROSS JOIN (
    SELECT 'MONTHLY_STATS' AS source_category
    UNION ALL SELECT 'BERTHS'
    UNION ALL SELECT 'GATE_VEHICLES'
    UNION ALL SELECT 'TPNET_ARRIVAL_FORECAST'
    UNION ALL SELECT 'TPNET_ARRIVAL_ACTUAL'
    UNION ALL SELECT 'TPNET_DEPARTURE_ACTUAL'
    UNION ALL SELECT 'TPNET_ANCHOR_SHIFT'
    UNION ALL SELECT 'CRUISE_FORECAST'
    UNION ALL SELECT 'CRUISE_HISTORY'
    UNION ALL SELECT 'FERRY_FORECAST'
    UNION ALL SELECT 'FERRY_HISTORY'
) c;

-- ---------------------------------------------------------------------
-- D-3. 月報來源（8365／8368／8369／8366）：7 個國際商港，布袋／澎湖不涵蓋
-- ---------------------------------------------------------------------
UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '8365/8368/8369/8366',
    s.`source_url` = 'https://www.twport.com.tw/fapi/opendata?id=13869',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用；8365 id=13869、8368 id=13878、8369 id=13875、8366 id=13879',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'MONTHLY_STATS'
  AND p.`port_code` IN ('TWTPE','TWTXG','TWHUN','TWSUO','TWAPG');

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '8365/8368/8369/8366',
    s.`source_url` = 'https://www.twport.com.tw/fapi/opendata?id=13869',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 1,
    s.`notes` = '已接通；8365 id=13869、8368 id=13878、8369 id=13875、8366 id=13879',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'MONTHLY_STATS'
  AND p.`port_code` IN ('TWKHH','TWKEL');

-- ---------------------------------------------------------------------
-- D-4. 碼頭設施：基隆／高雄已接通；臺中／花蓮可用待 8C-1；其餘查無
-- ---------------------------------------------------------------------
UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '100783',
    s.`source_url` = 'https://kh.twport.com.tw/fapi/opendata?id=13980&format=csv',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 1,
    s.`notes` = '已接通（100783 高雄港碼頭設施）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'BERTHS' AND p.`port_code` = 'TWKHH';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '73218',
    s.`source_url` = 'https://kl.twport.com.tw/fapi/opendata?id=13658',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 1,
    s.`notes` = '已接通（73218 基隆港碼頭設施）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'BERTHS' AND p.`port_code` = 'TWKEL';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '8133',
    s.`source_url` = 'https://tc.twport.com.tw/fapi/opendata?id=13535',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（8133 臺中港區碼頭設施）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'BERTHS' AND p.`port_code` = 'TWTXG';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '67140',
    s.`source_url` = 'https://hl.twport.com.tw/fapi/opendata?id=13564&format=csv',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（67140 花蓮港區碼頭設施）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'BERTHS' AND p.`port_code` = 'TWHUN';

-- ---------------------------------------------------------------------
-- D-5. 門哨車輛統計：高雄／基隆已接通；其餘 4 港可用待 8C-1；蘇澳／布袋／澎湖查無
-- ---------------------------------------------------------------------
UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '43479',
    s.`source_url` = 'https://www.twport.com.tw/fapi/opendata?id=15742&format=csv',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 1,
    s.`notes` = '已接通（43479 高雄港門哨，114 年固定資源）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'GATE_VEHICLES' AND p.`port_code` = 'TWKHH';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '43488',
    s.`source_url` = 'https://www.twport.com.tw/fapi/opendata?id=15741&format=csv',
    s.`file_encoding` = 'BIG5',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 1,
    s.`notes` = '已接通（43488 基隆港門哨，114 年固定資源）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'GATE_VEHICLES' AND p.`port_code` = 'TWKEL';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '43490',
    s.`source_url` = 'https://www.twport.com.tw/fapi/opendata?id=15743&format=csv',
    s.`file_encoding` = 'BIG5',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（43490 臺北港門哨，114 年固定資源）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'GATE_VEHICLES' AND p.`port_code` = 'TWTPE';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '43480',
    s.`source_url` = 'https://www.twport.com.tw/fapi/opendata?id=15744&format=csv',
    s.`file_encoding` = 'BIG5',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（43480 臺中港門哨，114 年固定資源）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'GATE_VEHICLES' AND p.`port_code` = 'TWTXG';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '43489',
    s.`source_url` = 'https://www.twport.com.tw/fapi/opendata?id=15740&format=csv',
    s.`file_encoding` = 'BIG5',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（43489 花蓮港門哨，114 年固定資源）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'GATE_VEHICLES' AND p.`port_code` = 'TWHUN';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '157870',
    s.`source_url` = 'https://www.twport.com.tw/fapi/opendata?id=15739&format=csv',
    s.`file_encoding` = 'BIG5',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（157870 安平港門哨，114 年固定資源）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'GATE_VEHICLES' AND p.`port_code` = 'TWAPG';

-- ---------------------------------------------------------------------
-- D-6. tpnet 即時 XML：type=5/6/7/4 全 9 港端點；已接通者僅既有雙港對應來源
-- ---------------------------------------------------------------------
UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = 'TPNET:type=5',
    s.`source_url` = CONCAT('https://tpnet.twport.com.tw/IFAWeb/Reports/OpenData/GetOpenData?port=', p.`tpnet_code`, '&type=5'),
    s.`file_encoding` = 'BIG5',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（tpnet type=5 進港預報次序）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'TPNET_ARRIVAL_FORECAST' AND p.`tpnet_code` IS NOT NULL;

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`is_enabled` = 1,
    s.`notes` = '已接通（TWPORT_8157；tpnet type=5 進港預報）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'TPNET_ARRIVAL_FORECAST' AND p.`port_code` = 'TWKHH';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = 'TPNET:type=6',
    s.`source_url` = CONCAT('https://tpnet.twport.com.tw/IFAWeb/Reports/OpenData/GetOpenData?port=', p.`tpnet_code`, '&type=6'),
    s.`file_encoding` = 'BIG5',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（tpnet type=6 最近 24h 實際進港）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'TPNET_ARRIVAL_ACTUAL' AND p.`tpnet_code` IS NOT NULL;

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`is_enabled` = 1,
    s.`notes` = '已接通（TWPORT_16826_IN／17018；tpnet type=6 實際進港）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'TPNET_ARRIVAL_ACTUAL' AND p.`port_code` IN ('TWKHH','TWKEL');

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`availability` = 'EMPTY_PLACEHOLDER',
    s.`is_enabled` = 0,
    s.`notes` = '端點 HTTP 200，抽查僅空 placeholder（8A）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'TPNET_ARRIVAL_ACTUAL' AND p.`port_code` = 'TWAPG';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = 'TPNET:type=7',
    s.`source_url` = CONCAT('https://tpnet.twport.com.tw/IFAWeb/Reports/OpenData/GetOpenData?port=', p.`tpnet_code`, '&type=7'),
    s.`file_encoding` = 'BIG5',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（tpnet type=7 最近 24h 實際出港）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'TPNET_DEPARTURE_ACTUAL' AND p.`tpnet_code` IS NOT NULL;

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`is_enabled` = 1,
    s.`notes` = '已接通（TWPORT_16826／17017；tpnet type=7 實際出港）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'TPNET_DEPARTURE_ACTUAL' AND p.`port_code` IN ('TWKHH','TWKEL');

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`availability` = 'EMPTY_PLACEHOLDER',
    s.`is_enabled` = 0,
    s.`notes` = '端點 HTTP 200，抽查僅空 placeholder（8A）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'TPNET_DEPARTURE_ACTUAL' AND p.`port_code` IN ('TWSUO','TWAPG');

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = 'TPNET:type=4',
    s.`source_url` = CONCAT('https://tpnet.twport.com.tw/IFAWeb/Reports/OpenData/GetOpenData?port=', p.`tpnet_code`, '&type=4'),
    s.`file_encoding` = 'BIG5',
    s.`availability` = 'EMPTY_PLACEHOLDER',
    s.`is_enabled` = 0,
    s.`notes` = '端點 HTTP 200，抽查僅空 placeholder（8A）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'TPNET_ANCHOR_SHIFT' AND p.`tpnet_code` IS NOT NULL;

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（tpnet type=4 移錨預報）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'TPNET_ANCHOR_SHIFT'
  AND p.`port_code` IN ('TWKHH','TWKEL','TWTPE','TWTXG');

-- ---------------------------------------------------------------------
-- D-7. 郵輪船期（國際郵輪預報／歷年；臺北、布袋查無）
-- ---------------------------------------------------------------------
UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '6140',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetForecastData?fid=41',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（6140 高雄港國際郵輪船期預報）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_FORECAST' AND p.`port_code` = 'TWKHH';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '9343',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetForecastData?fid=11',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（9343 基隆港國際郵輪船期預報）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_FORECAST' AND p.`port_code` = 'TWKEL';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '44823',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetForecastData?fid=31',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（44823 臺中港國際郵輪船期預報）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_FORECAST' AND p.`port_code` = 'TWTXG';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '6141',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetForecastData?fid=51',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（6141 花蓮港國際郵輪船期預報）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_FORECAST' AND p.`port_code` = 'TWHUN';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '161496',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetForecastData?fid=61',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'EMPTY_PLACEHOLDER',
    s.`is_enabled` = 0,
    s.`notes` = '端點 HTTP 200，抽查僅表頭（8A）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_FORECAST' AND p.`port_code` = 'TWSUO';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '161479',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetForecastData?fid=71',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（161479 安平港國際郵輪船期預報）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_FORECAST' AND p.`port_code` = 'TWAPG';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '161555',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetForecastData?fid=91',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（161555 澎湖港國際郵輪船期預報）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_FORECAST' AND p.`port_code` = 'TWMZG';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '40353',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetPastYearsReport?pid=41',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（40353 高雄港國際郵輪船期歷年）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_HISTORY' AND p.`port_code` = 'TWKHH';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '40359',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetPastYearsReport?pid=11',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（40359 基隆港國際郵輪船期歷年）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_HISTORY' AND p.`port_code` = 'TWKEL';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '40357',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetPastYearsReport?pid=31',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（40357 臺中港國際郵輪船期歷年）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_HISTORY' AND p.`port_code` = 'TWTXG';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '40358',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetPastYearsReport?pid=51',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（40358 花蓮港國際郵輪船期歷年）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_HISTORY' AND p.`port_code` = 'TWHUN';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '161498',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetPastYearsReport?pid=61',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（161498 蘇澳港國際郵輪船期歷年）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_HISTORY' AND p.`port_code` = 'TWSUO';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '161478',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetPastYearsReport?pid=71',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（161478 安平港國際郵輪船期歷年）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_HISTORY' AND p.`port_code` = 'TWAPG';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '161554',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetPastYearsReport?pid=91',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'AVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '待 8C-1 啟用（161554 澎湖港國際郵輪船期歷年）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'CRUISE_HISTORY' AND p.`port_code` = 'TWMZG';

-- ---------------------------------------------------------------------
-- D-8. 兩岸渡輪船期（8A 已查證者：基隆／臺北／臺中；其餘查無）
-- ---------------------------------------------------------------------
UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '7311',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetForecastData?fid=13',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'EMPTY_PLACEHOLDER',
    s.`is_enabled` = 0,
    s.`notes` = '端點 HTTP 200，抽查僅表頭（8A；7311 基隆港兩岸渡輪預報）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'FERRY_FORECAST' AND p.`port_code` = 'TWKEL';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '161493',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetForecastData?fid=23',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'EMPTY_PLACEHOLDER',
    s.`is_enabled` = 0,
    s.`notes` = '端點 HTTP 200，抽查僅表頭（8A；161493 臺北港兩岸渡輪預報）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'FERRY_FORECAST' AND p.`port_code` = 'TWTPE';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '44825',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetForecastData?fid=33',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'EMPTY_PLACEHOLDER',
    s.`is_enabled` = 0,
    s.`notes` = '端點 HTTP 200，抽查僅表頭（8A；44825 臺中港兩岸渡輪預報）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'FERRY_FORECAST' AND p.`port_code` = 'TWTXG';

-- 基隆港兩岸渡輪歷年（資料集 161494）於 8A 未實測下載端點，不登錄推測 URL；維持 UNAVAILABLE。
UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = NULL,
    s.`source_url` = NULL,
    s.`file_encoding` = NULL,
    s.`availability` = 'UNAVAILABLE',
    s.`is_enabled` = 0,
    s.`notes` = '8A 尚未實測下載端點，不登錄未查證 URL',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'FERRY_HISTORY' AND p.`port_code` = 'TWKEL';

UPDATE `port_data_sources` s
JOIN `ports` p ON p.`id` = s.`port_id`
SET s.`dataset_code` = '161495',
    s.`source_url` = 'https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetPastYearsReport?pid=23',
    s.`file_encoding` = 'UTF-8 BOM',
    s.`availability` = 'EMPTY_PLACEHOLDER',
    s.`is_enabled` = 0,
    s.`notes` = '端點 HTTP 200，抽查僅表頭（8A；161495 臺北港兩岸渡輪歷年）',
    s.`updated_at` = NOW()
WHERE s.`source_category` = 'FERRY_HISTORY' AND p.`port_code` = 'TWTPE';
