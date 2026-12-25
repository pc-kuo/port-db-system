-- =====================================================================
-- 階段 7C-2：中央氣象署即時海況／潮位觀測（只增不改結構遷移）
-- 新增 1 張實測資料表：marine_observations
--   - 來源 O-B0076-001（即時海況測站中繼資料，fileapi JSON）與
--     O-B0075-001（即時海況／潮位數值觀測，rest/datastore JSON）
--   - 僅寫入高雄港（TWKHH）與基隆港（TWKEL）港心 35 公里內最近代表測站：
--     潮位站（C4P01 高雄潮位站、C4B01 基隆潮位站）
--     浮標站（COMC08 彌陀資料浮標、OAC004 潮境浮標）
-- 不動既有 15 張表／3 個 VIEW／4 個 TRIGGER，不刪除任何既有資料。
-- 可重複執行（CREATE TABLE IF NOT EXISTS）。
--
-- 註：ports 資料表主鍵為 id（INT UNSIGNED），故 marine_observations.port_id
--     採相同型別 INT UNSIGNED 並建立 FOREIGN KEY 指向 ports(id)。
-- =====================================================================

CREATE TABLE IF NOT EXISTS `marine_observations` (
  `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `port_id`            INT UNSIGNED NOT NULL,
  `dataset_id`         VARCHAR(30)  NOT NULL COMMENT '氣象署資料集代號（O-B0076-001／O-B0075-001）',
  `station_id`         VARCHAR(40)  NOT NULL COMMENT '氣象署測站代號',
  `station_name`       VARCHAR(100) NOT NULL COMMENT '測站中文名稱（取自 O-B0076-001 中繼資料）',
  `obs_type`           ENUM('BUOY','TIDE') NOT NULL COMMENT 'BUOY=浮標站、TIDE=潮位站',
  `obs_time`           DATETIME     NOT NULL COMMENT '觀測時間（Asia/Taipei）',
  `wave_height_m`      DECIMAL(6,2) NULL COMMENT '浪高（公尺）；缺測為 NULL',
  `wave_period_s`      DECIMAL(6,2) NULL COMMENT '浪週期（秒）；缺測為 NULL',
  `wave_direction_deg` DECIMAL(6,2) NULL COMMENT '浪向（度）；缺測為 NULL',
  `sea_temp_c`         DECIMAL(5,2) NULL COMMENT '海表溫度（°C）；缺測為 NULL',
  `tide_height_m`      DECIMAL(6,2) NULL COMMENT '潮位高度（公尺，TWVD2001）；缺測為 NULL',
  `tide_status`        VARCHAR(30)  NULL COMMENT '潮位狀態（漲潮／退潮等）；缺測為 NULL',
  `wind_speed_ms`      DECIMAL(6,2) NULL COMMENT '風速（m/s）；缺測為 NULL',
  `raw_station_lat`    DECIMAL(10,7) NULL COMMENT '測站緯度（WGS84，取自 O-B0076-001）',
  `raw_station_lng`    DECIMAL(10,7) NULL COMMENT '測站經度（WGS84，取自 O-B0076-001）',
  `distance_km`        DECIMAL(6,2) NULL COMMENT '測站距港口中心 Haversine 距離（公里）',
  `data_source`        VARCHAR(40)  NOT NULL COMMENT '寫入來源（CWA_O-B0076-001／CWA_O-B0075-001）',
  `fetched_at`         DATETIME     NOT NULL COMMENT '同步抓取時間（Asia/Taipei）',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_marine_obs_dataset_station_time` (`dataset_id`, `station_id`, `obs_time`),
  KEY `idx_marine_obs_port_type_time` (`port_id`, `obs_type`, `obs_time`),
  KEY `idx_marine_obs_station` (`station_id`),
  CONSTRAINT `fk_marine_obs_port` FOREIGN KEY (`port_id`) REFERENCES `ports` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
