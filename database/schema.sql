-- =====================================================================
-- 港灣動態歸檔、碼頭指泊與營運分析資料庫系統
-- database/schema.sql
-- 目標環境：MariaDB 10.11 (XAMPP) / InnoDB / utf8mb4_unicode_ci
-- 特性：可重複匯入（DROP VIEW / DROP TABLE / DROP TRIGGER IF EXISTS）
-- 提醒：本檔僅供首次初始化使用；系統既有資料請勿重跑匯入。
-- 匯入前請確認連線已執行 SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
-- =====================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+08:00';

CREATE DATABASE IF NOT EXISTS port_db
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE port_db;

-- ---------------------------------------------------------------------
-- 清除既有物件（確保可重複匯入）
-- ---------------------------------------------------------------------
DROP VIEW IF EXISTS v_vessel_delay_summary;
DROP VIEW IF EXISTS v_port_monthly_kpi;
DROP VIEW IF EXISTS v_berth_utilization;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS audit_logs;
DROP TABLE IF EXISTS sync_logs;
DROP TABLE IF EXISTS port_monthly_stats;
DROP TABLE IF EXISTS incidents;
DROP TABLE IF EXISTS berth_allocations;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS alert_rules;
DROP TABLE IF EXISTS weather_forecasts;
DROP TABLE IF EXISTS vessel_movements;
DROP TABLE IF EXISTS shipping_zones;
DROP TABLE IF EXISTS vessels;
DROP TABLE IF EXISTS berths;
DROP TABLE IF EXISTS ports;
SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------
-- 1. ports 港埠
-- ---------------------------------------------------------------------
CREATE TABLE ports (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  port_code  VARCHAR(16)  NOT NULL,
  port_name  VARCHAR(64)  NOT NULL,
  lat        DECIMAL(9,6) NULL,
  lng        DECIMAL(9,6) NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ports_port_code (port_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2. berths 碼頭
-- ---------------------------------------------------------------------
CREATE TABLE berths (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  port_id        INT UNSIGNED NOT NULL,
  berth_code     VARCHAR(32)  NOT NULL,
  berth_name     VARCHAR(64)  NOT NULL,
  category       ENUM('OPERATIONAL','NON_OPERATIONAL') NOT NULL DEFAULT 'OPERATIONAL',
  length_m       DECIMAL(7,2) NULL,
  width_m        DECIMAL(7,2) NULL,
  depth_m        DECIMAL(5,2) NULL,
  operator_unit  VARCHAR(128) NULL,
  status         ENUM('ACTIVE','MAINTENANCE','CLOSED') NOT NULL DEFAULT 'ACTIVE',
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_berths_port_code (port_id, berth_code),
  KEY idx_berths_port_id (port_id),
  CONSTRAINT fk_berths_port FOREIGN KEY (port_id) REFERENCES ports (id)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT chk_berths_length_m CHECK (length_m IS NULL OR length_m > 0),
  CONSTRAINT chk_berths_depth_m  CHECK (depth_m  IS NULL OR depth_m  > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 3. vessels 船舶
-- ---------------------------------------------------------------------
CREATE TABLE vessels (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  imo_no           VARCHAR(20)  NULL,
  call_sign        VARCHAR(20)  NULL,
  vessel_name      VARCHAR(128) NOT NULL,
  vessel_type      VARCHAR(64)  NULL,
  flag_country     VARCHAR(64)  NULL,
  length_m         DECIMAL(7,2) NULL,
  draft_m          DECIMAL(5,2) NULL,
  gross_tonnage    INT UNSIGNED NULL,
  agent_name       VARCHAR(128) NULL,
  updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vessels_imo_no (imo_no),
  KEY idx_vessels_vessel_name (vessel_name),
  KEY idx_vessels_vessel_type (vessel_type),
  CONSTRAINT chk_vessels_length_m CHECK (length_m IS NULL OR length_m > 0),
  CONSTRAINT chk_vessels_draft_m  CHECK (draft_m  IS NULL OR draft_m  > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 4. shipping_zones 航行區域
-- ---------------------------------------------------------------------
CREATE TABLE shipping_zones (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  port_id     INT UNSIGNED NOT NULL,
  zone_code   VARCHAR(32)  NOT NULL,
  zone_name   VARCHAR(128) NOT NULL,
  zone_type   ENUM('TSS','ANCHORAGE','RESTRICTED') NOT NULL,
  geojson     LONGTEXT     NOT NULL,
  description VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_shipping_zones_zone_code (zone_code),
  KEY idx_shipping_zones_port_id (port_id),
  CONSTRAINT fk_shipping_zones_port FOREIGN KEY (port_id) REFERENCES ports (id)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT chk_shipping_zones_geojson CHECK (JSON_VALID(geojson))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 5. vessel_movements 船舶動態
-- ---------------------------------------------------------------------
CREATE TABLE vessel_movements (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  movement_key   VARCHAR(128) NOT NULL,
  port_id        INT UNSIGNED NOT NULL,
  vessel_id      INT UNSIGNED NOT NULL,
  berth_id       INT UNSIGNED NULL,
  move_type      ENUM('ARRIVAL','DEPARTURE','SHIFT') NOT NULL,
  prev_next_port VARCHAR(128) NULL,
  scheduled_time DATETIME     NULL,
  actual_time    DATETIME     NULL,
  delay_minutes  INT          NULL,
  status         ENUM('FORECAST','BERTHED','COMPLETED','CANCELLED') NOT NULL DEFAULT 'FORECAST',
  data_source    VARCHAR(64)  NOT NULL DEFAULT 'DEMO_SEED',
  synced_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vessel_movements_key (movement_key),
  KEY idx_vm_port_actual (port_id, actual_time),
  KEY idx_vm_status_scheduled (status, scheduled_time),
  KEY idx_vm_berth_scheduled (berth_id, scheduled_time),
  KEY idx_vm_vessel_id (vessel_id),
  CONSTRAINT fk_vm_port FOREIGN KEY (port_id) REFERENCES ports (id)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_vm_vessel FOREIGN KEY (vessel_id) REFERENCES vessels (id)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_vm_berth FOREIGN KEY (berth_id) REFERENCES berths (id)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 6. weather_forecasts 海象預報
-- ---------------------------------------------------------------------
CREATE TABLE weather_forecasts (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  port_id            INT UNSIGNED NOT NULL,
  forecast_time      DATETIME     NOT NULL,
  wave_height_m      DECIMAL(5,2) NULL,
  wave_direction_deg DECIMAL(5,2) NULL,
  wave_period_s      DECIMAL(5,2) NULL,
  sea_surface_temp_c DECIMAL(4,1) NULL,
  data_source        VARCHAR(64)  NOT NULL DEFAULT 'OPEN_METEO',
  fetched_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_weather_port_time (port_id, forecast_time),
  CONSTRAINT fk_weather_port FOREIGN KEY (port_id) REFERENCES ports (id)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 7. alert_rules 預警規則
-- ---------------------------------------------------------------------
CREATE TABLE alert_rules (
  id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  rule_code            VARCHAR(32)  NOT NULL,
  berth_category       ENUM('ALL','OPERATIONAL','NON_OPERATIONAL') NOT NULL DEFAULT 'ALL',
  max_wave_height_m    DECIMAL(5,2) NOT NULL,
  draft_safety_margin_m DECIMAL(4,2) NOT NULL DEFAULT 0.50,
  length_ratio_limit   DECIMAL(4,2) NOT NULL DEFAULT 1.00,
  is_active            TINYINT(1)   NOT NULL DEFAULT 1,
  updated_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_alert_rules_rule_code (rule_code),
  CONSTRAINT chk_alert_rules_max_wave CHECK (max_wave_height_m > 0),
  CONSTRAINT chk_alert_rules_draft_margin CHECK (draft_safety_margin_m >= 0),
  CONSTRAINT chk_alert_rules_length_ratio CHECK (length_ratio_limit > 0 AND length_ratio_limit <= 1.50)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 8. users 使用者
-- ---------------------------------------------------------------------
CREATE TABLE users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(64)  NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  display_name  VARCHAR(64)  NOT NULL,
  role          ENUM('ADMIN','OPERATOR','VIEWER') NOT NULL DEFAULT 'VIEWER',
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 9. berth_allocations 碼頭指泊配置
-- ---------------------------------------------------------------------
CREATE TABLE berth_allocations (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  berth_id        INT UNSIGNED NOT NULL,
  vessel_id       INT UNSIGNED NULL,
  allocation_type ENUM('BERTHING','MAINTENANCE') NOT NULL DEFAULT 'BERTHING',
  start_time      DATETIME     NOT NULL,
  end_time        DATETIME     NOT NULL,
  purpose         VARCHAR(255) NOT NULL,
  status          ENUM('PENDING','APPROVED','REJECTED','COMPLETED','CANCELLED') NOT NULL DEFAULT 'PENDING',
  conflict_note   VARCHAR(255) NULL,
  wave_warning    TINYINT(1)   NOT NULL DEFAULT 0,
  created_by      INT UNSIGNED NOT NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ba_berth_status_time (berth_id, status, start_time, end_time),
  KEY idx_ba_vessel_id (vessel_id),
  KEY idx_ba_created_by (created_by),
  CONSTRAINT fk_ba_berth FOREIGN KEY (berth_id) REFERENCES berths (id)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_ba_vessel FOREIGN KEY (vessel_id) REFERENCES vessels (id)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_ba_created_by FOREIGN KEY (created_by) REFERENCES users (id)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT chk_ba_time_range CHECK (end_time > start_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 10. incidents 事件通報
-- ---------------------------------------------------------------------
CREATE TABLE incidents (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  port_id         INT UNSIGNED NOT NULL,
  berth_id        INT UNSIGNED NULL,
  vessel_id       INT UNSIGNED NULL,
  severity        ENUM('LOW','MEDIUM','HIGH','CRITICAL') NOT NULL DEFAULT 'MEDIUM',
  title           VARCHAR(160) NOT NULL,
  description     TEXT         NOT NULL,
  status          ENUM('OPEN','IN_PROGRESS','RESOLVED') NOT NULL DEFAULT 'OPEN',
  reported_by     INT UNSIGNED NOT NULL,
  resolution_note TEXT         NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  resolved_at     DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_incidents_status_sev_created (status, severity, created_at),
  KEY idx_incidents_port_id (port_id),
  KEY idx_incidents_berth_id (berth_id),
  KEY idx_incidents_vessel_id (vessel_id),
  KEY idx_incidents_reported_by (reported_by),
  CONSTRAINT fk_incidents_port FOREIGN KEY (port_id) REFERENCES ports (id)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_incidents_berth FOREIGN KEY (berth_id) REFERENCES berths (id)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_incidents_vessel FOREIGN KEY (vessel_id) REFERENCES vessels (id)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT fk_incidents_reported_by FOREIGN KEY (reported_by) REFERENCES users (id)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 11. port_monthly_stats 港埠月報統計
-- ---------------------------------------------------------------------
CREATE TABLE port_monthly_stats (
  id                   INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  port_id              INT UNSIGNED   NOT NULL,
  stat_year            SMALLINT UNSIGNED NOT NULL,
  stat_month           TINYINT UNSIGNED  NOT NULL,
  vessel_calls         INT UNSIGNED   NOT NULL DEFAULT 0,
  gross_tonnage_total  BIGINT UNSIGNED NOT NULL DEFAULT 0,
  container_teu        DECIMAL(12,2)  NOT NULL DEFAULT 0.00,
  cargo_throughput_mt  DECIMAL(14,2)  NOT NULL DEFAULT 0.00,
  gate_vehicles        INT UNSIGNED   NULL,
  cruise_passengers    INT UNSIGNED   NULL,
  data_source          VARCHAR(64)    NOT NULL DEFAULT 'DEMO_SEED',
  updated_at           DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pms_port_year_month (port_id, stat_year, stat_month),
  KEY idx_pms_year_month (stat_year, stat_month),
  CONSTRAINT fk_pms_port FOREIGN KEY (port_id) REFERENCES ports (id)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT chk_pms_stat_year  CHECK (stat_year  BETWEEN 2000 AND 2100),
  CONSTRAINT chk_pms_stat_month CHECK (stat_month BETWEEN 1 AND 12)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 12. audit_logs 稽核紀錄
-- ---------------------------------------------------------------------
CREATE TABLE audit_logs (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  table_name VARCHAR(64)     NOT NULL,
  record_id  BIGINT UNSIGNED NOT NULL,
  action     ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  old_data   LONGTEXT        NULL,
  new_data   LONGTEXT        NULL,
  changed_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_table_changed (table_name, changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 13. sync_logs 同步紀錄
-- ---------------------------------------------------------------------
CREATE TABLE sync_logs (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  source_name       VARCHAR(128)    NOT NULL,
  status            ENUM('SUCCESS','FAILED','PARTIAL') NOT NULL,
  records_processed INT UNSIGNED    NOT NULL DEFAULT 0,
  encoding_detected VARCHAR(32)     NULL,
  error_message     TEXT            NULL,
  started_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at       DATETIME        NULL,
  PRIMARY KEY (id),
  KEY idx_sync_started_at (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- VIEWS
-- =====================================================================

-- ---------------------------------------------------------------------
-- v_vessel_delay_summary：船舶動態延誤摘要
-- ---------------------------------------------------------------------
CREATE OR REPLACE VIEW v_vessel_delay_summary AS
SELECT
  vm.id,
  vm.port_id,
  p.port_code,
  p.port_name,
  v.vessel_name,
  v.vessel_type,
  b.berth_code,
  vm.move_type,
  vm.prev_next_port,
  vm.scheduled_time,
  vm.actual_time,
  COALESCE(vm.delay_minutes, TIMESTAMPDIFF(MINUTE, vm.scheduled_time, vm.actual_time)) AS delay_minutes,
  CASE
    WHEN COALESCE(vm.delay_minutes, TIMESTAMPDIFF(MINUTE, vm.scheduled_time, vm.actual_time)) IS NULL THEN 'PENDING'
    WHEN COALESCE(vm.delay_minutes, TIMESTAMPDIFF(MINUTE, vm.scheduled_time, vm.actual_time)) <= 30  THEN 'ON_TIME'
    WHEN COALESCE(vm.delay_minutes, TIMESTAMPDIFF(MINUTE, vm.scheduled_time, vm.actual_time)) <= 120 THEN 'SLIGHT_DELAY'
    ELSE 'MAJOR_DELAY'
  END AS delay_level,
  vm.status,
  vm.data_source
FROM vessel_movements vm
JOIN ports p   ON p.id = vm.port_id
JOIN vessels v ON v.id = vm.vessel_id
LEFT JOIN berths b ON b.id = vm.berth_id;

-- ---------------------------------------------------------------------
-- v_port_monthly_kpi：港埠月報 KPI（MoM 成長率與 TEU 排名）
-- ---------------------------------------------------------------------
CREATE OR REPLACE VIEW v_port_monthly_kpi AS
SELECT
  s.id,
  s.port_id,
  p.port_code,
  p.port_name,
  s.stat_year,
  s.stat_month,
  s.vessel_calls,
  s.gross_tonnage_total,
  s.container_teu,
  s.cargo_throughput_mt,
  s.gate_vehicles,
  s.cruise_passengers,
  ROUND(
    (s.container_teu - LAG(s.container_teu) OVER w)
    / NULLIF(LAG(s.container_teu) OVER w, 0) * 100, 2
  ) AS teu_mom_pct,
  ROUND(
    (s.cargo_throughput_mt - LAG(s.cargo_throughput_mt) OVER w)
    / NULLIF(LAG(s.cargo_throughput_mt) OVER w, 0) * 100, 2
  ) AS cargo_mom_pct,
  RANK() OVER (PARTITION BY s.stat_year, s.stat_month ORDER BY s.container_teu DESC) AS teu_port_rank,
  s.data_source
FROM port_monthly_stats s
JOIN ports p ON p.id = s.port_id
WINDOW w AS (PARTITION BY s.port_id ORDER BY s.stat_year, s.stat_month);

-- ---------------------------------------------------------------------
-- v_berth_utilization：碼頭使用率
-- ---------------------------------------------------------------------
CREATE OR REPLACE VIEW v_berth_utilization AS
SELECT
  b.id AS berth_id,
  b.port_id,
  p.port_name,
  b.berth_code,
  b.berth_name,
  b.category,
  b.length_m,
  b.depth_m,
  b.status AS berth_status,
  COUNT(a.id) AS approved_alloc_count,
  COALESCE(ROUND(SUM(TIMESTAMPDIFF(MINUTE, a.start_time, a.end_time)) / 60, 2), 0.00) AS reserved_hours
FROM berths b
JOIN ports p ON p.id = b.port_id
LEFT JOIN berth_allocations a
  ON a.berth_id = b.id
 AND a.status = 'APPROVED'
GROUP BY
  b.id, b.port_id, p.port_name, b.berth_code, b.berth_name,
  b.category, b.length_m, b.depth_m, b.status;

-- =====================================================================
-- TRIGGERS（自動稽核）
-- =====================================================================
DELIMITER //

DROP TRIGGER IF EXISTS trg_berth_allocations_ai//
CREATE TRIGGER trg_berth_allocations_ai
AFTER INSERT ON berth_allocations
FOR EACH ROW
BEGIN
  INSERT INTO audit_logs (table_name, record_id, action, old_data, new_data)
  VALUES (
    'berth_allocations',
    NEW.id,
    'INSERT',
    NULL,
    JSON_OBJECT(
      'id', NEW.id,
      'berth_id', NEW.berth_id,
      'vessel_id', NEW.vessel_id,
      'allocation_type', NEW.allocation_type,
      'start_time', NEW.start_time,
      'end_time', NEW.end_time,
      'purpose', NEW.purpose,
      'status', NEW.status,
      'conflict_note', NEW.conflict_note,
      'wave_warning', NEW.wave_warning,
      'created_by', NEW.created_by
    )
  );
END//

DROP TRIGGER IF EXISTS trg_berth_allocations_au//
CREATE TRIGGER trg_berth_allocations_au
AFTER UPDATE ON berth_allocations
FOR EACH ROW
BEGIN
  INSERT INTO audit_logs (table_name, record_id, action, old_data, new_data)
  VALUES (
    'berth_allocations',
    NEW.id,
    'UPDATE',
    JSON_OBJECT(
      'berth_id', OLD.berth_id,
      'status', OLD.status,
      'start_time', OLD.start_time,
      'end_time', OLD.end_time,
      'conflict_note', OLD.conflict_note,
      'wave_warning', OLD.wave_warning
    ),
    JSON_OBJECT(
      'berth_id', NEW.berth_id,
      'status', NEW.status,
      'start_time', NEW.start_time,
      'end_time', NEW.end_time,
      'conflict_note', NEW.conflict_note,
      'wave_warning', NEW.wave_warning
    )
  );
END//

DROP TRIGGER IF EXISTS trg_berth_allocations_ad//
CREATE TRIGGER trg_berth_allocations_ad
AFTER DELETE ON berth_allocations
FOR EACH ROW
BEGIN
  INSERT INTO audit_logs (table_name, record_id, action, old_data, new_data)
  VALUES (
    'berth_allocations',
    OLD.id,
    'DELETE',
    JSON_OBJECT(
      'id', OLD.id,
      'berth_id', OLD.berth_id,
      'vessel_id', OLD.vessel_id,
      'allocation_type', OLD.allocation_type,
      'start_time', OLD.start_time,
      'end_time', OLD.end_time,
      'purpose', OLD.purpose,
      'status', OLD.status,
      'conflict_note', OLD.conflict_note,
      'wave_warning', OLD.wave_warning,
      'created_by', OLD.created_by
    ),
    NULL
  );
END//

DROP TRIGGER IF EXISTS trg_alert_rules_au//
CREATE TRIGGER trg_alert_rules_au
AFTER UPDATE ON alert_rules
FOR EACH ROW
BEGIN
  INSERT INTO audit_logs (table_name, record_id, action, old_data, new_data)
  VALUES (
    'alert_rules',
    NEW.id,
    'UPDATE',
    JSON_OBJECT(
      'max_wave_height_m', OLD.max_wave_height_m,
      'draft_safety_margin_m', OLD.draft_safety_margin_m,
      'length_ratio_limit', OLD.length_ratio_limit,
      'is_active', OLD.is_active
    ),
    JSON_OBJECT(
      'max_wave_height_m', NEW.max_wave_height_m,
      'draft_safety_margin_m', NEW.draft_safety_margin_m,
      'length_ratio_limit', NEW.length_ratio_limit,
      'is_active', NEW.is_active
    )
  );
END//

DELIMITER ;
