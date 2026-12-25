-- =====================================================================
-- 階段 7C-1：免金鑰真實海域與礙航圖資（只增不改結構遷移）
-- 新增 2 張圖資表：navigation_notices（179037 航船布告）、
-- artificial_reefs（49099 人工魚礁禁漁區）。
-- 不動既有 13 張表／3 個 VIEW／4 個 TRIGGER，不刪除任何既有資料。
-- 可重複執行（CREATE TABLE IF NOT EXISTS）。
--
-- near_port 判定規則（由 scripts/sync_gis_open_data.php 計算）：
--   高雄港中心（22.616, 120.285）、基隆港中心（25.134, 121.740），
--   以 Haversine 計算距離，35 公里內標記 TWKHH／TWKEL；
--   若同時在兩港 35 公里內，取距離較短者；其餘為 OTHER。
-- =====================================================================

-- ---------------------------------------------------------------------
-- navigation_notices：航船布告（交通部航港局 179037 GeoJSON）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `navigation_notices` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `feature_key`   VARCHAR(64)  NOT NULL COMMENT 'code + geometry/shape_name/start/end 之穩定 SHA-256',
  `notice_code`   VARCHAR(50)  NULL,
  `name`          VARCHAR(500) NULL,
  `dept`          VARCHAR(120) NULL,
  `notice_kind`   VARCHAR(100) NULL,
  `start_date`    DATETIME     NULL,
  `end_date`      DATETIME     NULL,
  `gov_doc`       VARCHAR(120) NULL,
  `info`          TEXT         NULL,
  `web_url`       VARCHAR(500) NULL,
  `pdf_url`       VARCHAR(500) NULL,
  `shape_name`    VARCHAR(255) NULL,
  `radius_text`   VARCHAR(100) NULL,
  `geometry_type` VARCHAR(30)  NULL,
  `geojson`       LONGTEXT     NULL,
  `center_lat`    DECIMAL(10,7) NULL,
  `center_lng`    DECIMAL(10,7) NULL,
  `near_port`     ENUM('TWKHH','TWKEL','OTHER') NOT NULL DEFAULT 'OTHER',
  `data_source`   VARCHAR(40)  NOT NULL DEFAULT 'MOTCMPB_179037',
  `synced_at`     DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_navigation_notices_feature_key` (`feature_key`),
  KEY `idx_navigation_notices_port_end` (`near_port`, `end_date`),
  KEY `idx_navigation_notices_notice_code` (`notice_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- artificial_reefs：人工魚礁禁漁區（農業部漁業署 49099 JSON）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `artificial_reefs` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reef_key`      VARCHAR(64)  NOT NULL COMMENT '縣市代碼 + 禁漁區名稱之穩定 SHA-256',
  `county_code`   VARCHAR(20)  NULL,
  `reef_name`     VARCHAR(150) NOT NULL,
  `center_lat`    DECIMAL(10,7) NULL,
  `center_lng`    DECIMAL(10,7) NULL,
  `avg_depth_m`   DECIMAL(6,2) NULL,
  `announce_date` VARCHAR(20)  NULL,
  `range_text`    TEXT         NULL,
  `coord_system`  VARCHAR(30)  NULL,
  `geometry_type` ENUM('POLYGON','POINT') NOT NULL,
  `geojson`       LONGTEXT     NULL,
  `near_port`     ENUM('TWKHH','TWKEL','OTHER') NOT NULL DEFAULT 'OTHER',
  `data_source`   VARCHAR(40)  NOT NULL DEFAULT 'MOA_49099',
  `synced_at`     DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_artificial_reefs_reef_key` (`reef_key`),
  KEY `idx_artificial_reefs_near_port` (`near_port`),
  KEY `idx_artificial_reefs_county_code` (`county_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
