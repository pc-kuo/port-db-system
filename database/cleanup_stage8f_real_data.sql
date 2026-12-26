-- =====================================================================
-- 港灣動態歸檔、碼頭指泊與營運分析資料庫系統
-- database/cleanup_stage8f_real_data.sql
--
-- 一次性淨化腳本：僅供由示範狀態切換至純真實資料狀態時執行，
-- 切勿對已有真實排程／異常／正式航區之資料庫重跑。
--
-- 階段 8F：
--   1. 交易內依序清除 5 組示範業務／航區資料（每步檢查 ROW_COUNT()，
--      與預期筆數不符立即 ROLLBACK 並中止）。
--   2. 保留 3 組測試帳號、全部 sync_logs、既有 audit_logs 與全部官方／外部資料。
--   3. 將 alert_rules 升級為 WMO Sea State Code 浪高分級（3 條 ALL 規則：
--      SS4 1.25 m、SS5 2.50 m、SS6 4.00 m）；零 DDL。
--
-- 執行方式（MariaDB 10.11 CLI）：
--   mysql -u root --default-character-set=utf8mb4 port_db < database/cleanup_stage8f_real_data.sql
-- =====================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+08:00';

START TRANSACTION;

DELIMITER //

BEGIN NOT ATOMIC
  DECLARE rc INT DEFAULT 0;

  -- 1. 示範靠泊排程（預期 6 筆：id 2..7）
  DELETE FROM berth_allocations WHERE id IN (2, 3, 4, 5, 6, 7);
  SET rc = ROW_COUNT();
  IF rc <> 6 THEN
    ROLLBACK;
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '階段 8F 中止：berth_allocations 刪除筆數與預期 6 筆不符，已 ROLLBACK。';
  END IF;

  -- 2. 示範異常通報（預期 5 筆：id 1..5）
  DELETE FROM incidents WHERE id IN (1, 2, 3, 4, 5);
  SET rc = ROW_COUNT();
  IF rc <> 5 THEN
    ROLLBACK;
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '階段 8F 中止：incidents 刪除筆數與預期 5 筆不符，已 ROLLBACK。';
  END IF;

  -- 3. 示範船舶（預期 20 筆：id 2..21）
  DELETE FROM vessels
   WHERE id IN (2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21);
  SET rc = ROW_COUNT();
  IF rc <> 20 THEN
    ROLLBACK;
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '階段 8F 中止：vessels 刪除筆數與預期 20 筆不符，已 ROLLBACK。';
  END IF;

  -- 4. 示範碼頭（預期 16 筆：id 2..17）
  DELETE FROM berths
   WHERE id IN (2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17);
  SET rc = ROW_COUNT();
  IF rc <> 16 THEN
    ROLLBACK;
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '階段 8F 中止：berths 刪除筆數與預期 16 筆不符，已 ROLLBACK。';
  END IF;

  -- 5. 示範航區（預期 3 筆：id 1..3）
  DELETE FROM shipping_zones WHERE id IN (1, 2, 3);
  SET rc = ROW_COUNT();
  IF rc <> 3 THEN
    ROLLBACK;
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '階段 8F 中止：shipping_zones 刪除筆數與預期 3 筆不符，已 ROLLBACK。';
  END IF;

  -- 6. alert_rules 升級為 WMO Sea State Code 浪高分級（3 條 ALL 規則）
  --    既有 id 2／3 更新為 SS4／SS5，新增 SS6；更新由 trg_alert_rules_au 寫入 audit_logs。
  UPDATE alert_rules
     SET rule_code = 'WAVE-SEA-STATE-4',
         berth_category = 'ALL',
         max_wave_height_m = 1.25,
         draft_safety_margin_m = 0.50,
         length_ratio_limit = 1.00,
         is_active = 1
   WHERE id = 2;
  SET rc = ROW_COUNT();
  IF rc <> 1 THEN
    ROLLBACK;
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '階段 8F 中止：alert_rules id 2 更新筆數與預期 1 筆不符，已 ROLLBACK。';
  END IF;

  UPDATE alert_rules
     SET rule_code = 'WAVE-SEA-STATE-5',
         berth_category = 'ALL',
         max_wave_height_m = 2.50,
         draft_safety_margin_m = 0.50,
         length_ratio_limit = 1.00,
         is_active = 1
   WHERE id = 3;
  SET rc = ROW_COUNT();
  IF rc <> 1 THEN
    ROLLBACK;
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '階段 8F 中止：alert_rules id 3 更新筆數與預期 1 筆不符，已 ROLLBACK。';
  END IF;

  INSERT INTO alert_rules
    (rule_code, berth_category, max_wave_height_m, draft_safety_margin_m, length_ratio_limit, is_active)
  VALUES
    ('WAVE-SEA-STATE-6', 'ALL', 4.00, 0.50, 1.00, 1);
  SET rc = ROW_COUNT();
  IF rc <> 1 THEN
    ROLLBACK;
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '階段 8F 中止：alert_rules 新增 SS6 筆數與預期 1 筆不符，已 ROLLBACK。';
  END IF;
END//

DELIMITER ;

COMMIT;
