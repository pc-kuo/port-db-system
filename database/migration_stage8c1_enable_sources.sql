-- =====================================================================
-- 階段 8C-1：啟用 7 個國際商港外部資料來源（僅更新 port_data_sources）
--   - 不改任何資料表結構、不刪除任何資料。
--   - 僅將 AVAILABLE 且已驗證可同步之來源列設為 is_enabled = 1 並更新 notes。
--   - 維持停用：UNAVAILABLE（TWMZG id=5、TWBDA id=6 之 MONTHLY_STATS）、
--     安平港 T6／T7 與蘇澳港 T7（EMPTY_PLACEHOLDER id=37/46/52）、TPNET type=4、
--     tpapim-es 及其他未列入白名單者（例如 TWKEL T5 id=30）。
--   - 可重複執行（idempotent）：重跑僅覆寫相同值。
-- =====================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+08:00';

-- ---------------------------------------------------------------------
-- A. MONTHLY_STATS（8365／8368／8369／8366）：TWAPG id=1、TWHUN id=2、
--    TWSUO id=7、TWTPE id=8、TWTXG id=9
-- ---------------------------------------------------------------------
UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通；8365 id=13869、8368 id=13878、8369 id=13875、8366 id=13879'
WHERE id IN (1, 2, 7, 8, 9)
  AND source_category = 'MONTHLY_STATS'
  AND availability = 'AVAILABLE';

-- ---------------------------------------------------------------------
-- B. BERTHS：TWHUN 67140 id=11、TWTXG 8133 id=18
-- ---------------------------------------------------------------------
UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（67140 花蓮港區碼頭設施）'
WHERE id = 11
  AND source_category = 'BERTHS'
  AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（8133 臺中港區碼頭設施）'
WHERE id = 18
  AND source_category = 'BERTHS'
  AND availability = 'AVAILABLE';

-- ---------------------------------------------------------------------
-- C. GATE_VEHICLES（114 年固定資源）：TWAPG 157870 id=19、TWHUN 43489 id=20、
--    TWTPE 43490 id=26、TWTXG 43480 id=27
-- ---------------------------------------------------------------------
UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（157870 安平港門哨，114 年固定資源）'
WHERE id = 19
  AND source_category = 'GATE_VEHICLES'
  AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（43489 花蓮港門哨，114 年固定資源）'
WHERE id = 20
  AND source_category = 'GATE_VEHICLES'
  AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（43490 臺北港門哨，114 年固定資源）'
WHERE id = 26
  AND source_category = 'GATE_VEHICLES'
  AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（43480 臺中港門哨，114 年固定資源）'
WHERE id = 27
  AND source_category = 'GATE_VEHICLES'
  AND availability = 'AVAILABLE';

-- ---------------------------------------------------------------------
-- D. TPNET type=5（進港預報次序）：TPAPG id=28、TWHUN id=29、TWMZG id=32、
--    TWBDA id=33、TWSUO id=34、TWTPE id=35、TWTXG id=36
-- ---------------------------------------------------------------------
UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_APG_T5；tpnet type=5 進港預報次序）'
WHERE id = 28 AND source_category = 'TPNET_ARRIVAL_FORECAST' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_HUN_T5；tpnet type=5 進港預報次序）'
WHERE id = 29 AND source_category = 'TPNET_ARRIVAL_FORECAST' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_MZG_T5；tpnet type=5 進港預報次序）'
WHERE id = 32 AND source_category = 'TPNET_ARRIVAL_FORECAST' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_PUT_T5；tpnet type=5 進港預報次序）'
WHERE id = 33 AND source_category = 'TPNET_ARRIVAL_FORECAST' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_SUO_T5；tpnet type=5 進港預報次序）'
WHERE id = 34 AND source_category = 'TPNET_ARRIVAL_FORECAST' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_TPE_T5；tpnet type=5 進港預報次序）'
WHERE id = 35 AND source_category = 'TPNET_ARRIVAL_FORECAST' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_TXG_T5；tpnet type=5 進港預報次序）'
WHERE id = 36 AND source_category = 'TPNET_ARRIVAL_FORECAST' AND availability = 'AVAILABLE';

-- ---------------------------------------------------------------------
-- E. TPNET type=6（最近 24h 實際進港）：TWHUN id=38、TWMZG id=41、TWBDA id=42、
--    TWSUO id=43、TWTPE id=44、TWTXG id=45
-- ---------------------------------------------------------------------
UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_HUN_T6；tpnet type=6 最近 24h 實際進港）'
WHERE id = 38 AND source_category = 'TPNET_ARRIVAL_ACTUAL' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_MZG_T6；tpnet type=6 最近 24h 實際進港）'
WHERE id = 41 AND source_category = 'TPNET_ARRIVAL_ACTUAL' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_PUT_T6；tpnet type=6 最近 24h 實際進港）'
WHERE id = 42 AND source_category = 'TPNET_ARRIVAL_ACTUAL' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_SUO_T6；tpnet type=6 最近 24h 實際進港）'
WHERE id = 43 AND source_category = 'TPNET_ARRIVAL_ACTUAL' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_TPE_T6；tpnet type=6 最近 24h 實際進港）'
WHERE id = 44 AND source_category = 'TPNET_ARRIVAL_ACTUAL' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_TXG_T6；tpnet type=6 最近 24h 實際進港）'
WHERE id = 45 AND source_category = 'TPNET_ARRIVAL_ACTUAL' AND availability = 'AVAILABLE';

-- ---------------------------------------------------------------------
-- F. TPNET type=7（最近 24h 實際出港）：TWHUN id=47、TWMZG id=50、TWBDA id=51、
--    TWTPE id=53、TWTXG id=54（不含 TWSUO id=52、TWAPG id=46）
-- ---------------------------------------------------------------------
UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_HUN_T7；tpnet type=7 最近 24h 實際出港）'
WHERE id = 47 AND source_category = 'TPNET_DEPARTURE_ACTUAL' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_MZG_T7；tpnet type=7 最近 24h 實際出港）'
WHERE id = 50 AND source_category = 'TPNET_DEPARTURE_ACTUAL' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_PUT_T7；tpnet type=7 最近 24h 實際出港）'
WHERE id = 51 AND source_category = 'TPNET_DEPARTURE_ACTUAL' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_TPE_T7；tpnet type=7 最近 24h 實際出港）'
WHERE id = 53 AND source_category = 'TPNET_DEPARTURE_ACTUAL' AND availability = 'AVAILABLE';

UPDATE port_data_sources
SET is_enabled = 1,
    notes = '已接通（TWPORT_TXG_T7；tpnet type=7 最近 24h 實際出港）'
WHERE id = 54 AND source_category = 'TPNET_DEPARTURE_ACTUAL' AND availability = 'AVAILABLE';
