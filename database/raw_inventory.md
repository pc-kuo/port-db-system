# 原始資料盤點追蹤表（階段 4：真實公開資料介接）

- 建立日期：2026-12-24（Asia/Taipei）
- 最後更新：2026-12-26（Asia/Taipei，階段 8F 清除 5 組示範業務／航區資料、`alert_rules` 升級為 WMO Sea State Code 浪高分級；`database/raw/` 現有 43 個原始檔）
- 原始檔目錄：`database/raw/`（僅保留 `.gitkeep` 進版控，其餘原始檔由 `.gitignore` 排除）
- 檢驗工具：`scripts/inspect_raw.php`（CLI 專用；HTTP 直接存取回傳 403；唯讀掃描，不覆寫原始檔）
- 匯入工具：
  - 階段 4B：`scripts/import_real_stage4b.php`（CLI 專用；HTTP 直接存取回傳 403；支援 `--dry-run`；寫入 `port_monthly_stats`、`berths`、`sync_logs`）
  - 階段 4C：`scripts/import_real_stage4c.php`（CLI 專用；HTTP 直接存取回傳 403；支援 `--dry-run`、`--mode=local|live`；呼叫 `scripts/sync_open_data.php` 共用 `sync_twport_xml()` 寫入 `vessels`、`vessel_movements`、`sync_logs`；後台 `admin/import_sync.php` 另提供一鍵同步按鈕）
- 階段 4D 歷史狀態（早期 10 檔紀錄）：已取得並檢驗 10 個真實原始檔；階段 4B-2 已匯入 `port_monthly_stats`（T1/T2/T3/O2，620 列、0 列 `DEMO_SEED`）與 `berths`（T6，新增 139 列、總計 155 列）；階段 4C 已匯入 T4/T5 XML（8157／16826／17017）並完成 local 冪等匯入與 live 官方 API 同步；階段 4D 已確認無子表外鍵參照 `vessel_movements` 後刪除 40 列 `DEMO_SEED`，使 `vessel_movements` 達成 100% 真實 TWPORT 資料（111 列），`vessels` 112 列、`berths` 155 列等其餘資料表維持不變。T7 暫未找到官方直接下載連結；O1（42759）與 O3（43490）本階段暫緩匯入。
- **階段 8F 現況（2026-12-26）**：`database/raw/` 目前共 **43 檔**（不含 `.gitkeep`）：早期階段 4 的 10 檔（8365／8368／8369／42759／8157／16826／17017／43488／43490／100783）屬歷史紀錄，後續階段 8 已補入 43479／43480／43489／157870／8133／67140／8366／49099／179037／99641 與 7 港 tpnet type 5／6／7 XML 等共 33 檔。資料庫已清除 5 組示範資料（`berth_allocations` 6、`incidents` 5、示範 `vessels` 20、示範 `berths` 16、`shipping_zones` 3），`berths` 308 筆全為官方碼頭、`vessels` 269+ 筆全為 TWPORT 真實船舶、`shipping_zones` 0 筆（尚無官方 TSS／錨泊區圖資）；`alert_rules` 3 條改採 WMO Sea State Code（1.25／2.50／4.00 m，`berth_category='ALL'`）。T7 仍暫未找到官方直接下載檔。

## 狀態定義

| 狀態 | 說明 |
|---|---|
| 未下載 | 尚未取得原始檔，或原始檔尚未放入 `database/raw/` |
| 已檢驗 | 已放入 `database/raw/` 並執行 `scripts/inspect_raw.php` 完成編碼、格式與欄位檢驗，尚未寫入資料庫 |
| 需人工下載 | 官方頁面需要人工操作（登入、同意條款、CAPTCHA、JS 動態頁面或找不到直接下載連結），無法以程式直接取得原始檔 |
| 暫未找到 | 已搜尋政府公開頁面，但目前找不到對應的官方原始檔下載連結 |
| 已匯入 | 已完成轉檔並冪等寫入對應資料表，且已核對筆數與抽樣內容 |

## 階段 4D 最終資料狀態矩陣（13 張資料表；歷史紀錄，現況見上方階段 8F）

| 資料表 | 4D 完成時筆數 | 真實 vs 內部示範狀態 | 說明 |
|---|---:|---|---|
| `ports` | 2 | 系統基礎資料 | 高雄港 `TWKHH`、基隆港 `TWKEL`；非外部匯入統計 |
| `berths` | 155 | **混合**：真實 139＋內部示範 16 | 139 列為 T6 100783 真實高雄港碼頭；既有 KHH 10 列與 KEL 6 列示範碼頭依 4D 邊界保留不刪；**基隆港（KEL）碼頭未對接**：T5 官方碼頭名稱（西19、東08 等）與 `KEL-01`～`KEL-06` 示範名稱無精準對應，保守規則不建立假碼頭，`vessel_movements.berth_id` 對 KEL 全部維持 NULL |
| `vessels` | 112 | **混合**：真實 92＋內部示範 20 | 92 列為 TWPORT 8157／16826／17017 真實船舶（無效 IMO 存 NULL、未猜測尺寸／船旗）；20 列既有示範船舶保留（含 10 列無 IMO 示範），4D 未修改或刪除 |
| `shipping_zones` | 3 | **內部業務示範** | 3 筆示範 WGS84 航區；**T7 高雄港分道航行制及錨區配置經緯度暫未找到官方下載檔**，保留示範範圍待官方座標覆蓋，地圖頁維持示範提示 |
| `vessel_movements` | 111 | **100% 真實外部資料** | 4D 前 151 列（TWPORT 111＋`DEMO_SEED` 40）；確認 `information_schema.KEY_COLUMN_USAGE` 零外鍵參照後刪除 `DEMO_SEED` 40 列，現存 `TWPORT_8157` 64、`TWPORT_16826` 32、`TWPORT_17017` 15，`DEMO_SEED` 0 列（live 排程同步可再更新／新增現行資料） |
| `weather_forecasts` | 192 | **真實外部資料** | 全數 `OPEN_METEO` 即時海氣象預報（TWKHH／TWKEL 各 96 筆）；4D 開始時為 144 筆，實測 `run_sync_scheduled.bat` 執行 Open-Meteo live 同步成功後增至 192 筆，未刪除或覆蓋舊資料 |
| `alert_rules` | 2 | 系統設定／內部業務 | 作業碼頭／非作業碼頭浪高警戒門檻，支撐指泊審核與首頁警戒指標 |
| `users` | 3 | 系統紀錄／帳號 | `admin`／`operator`／`viewer` 三組測試帳號（密碼雜湊儲存） |
| `berth_allocations` | 6 | **內部業務示範** | 保留支撐碼頭指泊、衝突檢查與地圖／統計示範，4D 不修改 |
| `incidents` | 5 | **內部業務示範** | 保留支撐異常通報與首頁 KPI 示範，4D 不修改 |
| `port_monthly_stats` | 620 | **真實外部資料** | T1/T2/T3/O2（8365／8368／8369／43488），0 列 `DEMO_SEED`；2026-09、2026-10 之 8369 尚未發布，前台 `analytics.php` 已顯示「尚未發布」與「—」，圖表以 JSON `null` 斷點呈現 |
| `audit_logs` | 15 | 系統紀錄 | 既有操作稽核紀錄（4D 不修改） |
| `sync_logs` | 32 | 系統紀錄 | 4C 結束時 28 筆；4D 實測排程同步新增 4 筆（OPEN_METEO 1＋TWPORT 3）後共 32 筆，日後每次同步／匯入持續新增紀錄 |

- 階段 4D 備份：`database/port_db_before_stage4d.sql`（192,102 bytes，匯入前）與最終備份 `database/port_db_final_realdata.sql`，皆由 `.gitignore` 排除。
- 階段 4D 排程包裝檔：`scripts/run_sync_scheduled.bat`（依序執行 Open-Meteo 與港務動態 live 同步，日誌附加至 `logs\sync_scheduled.log`）；僅提供 `schtasks` 指令範例，未在 Windows 系統註冊永久排程任務。

## 一、本階段預計對接的 7 項目標資料

| 編號 | 資料集名稱 | 本地檔名 | 來源／介接網址（實際下載網址） | HTTP | 編碼 | 格式 | 日期／數字格式備註 | 狀態 | 對應資料表 | 實測欄位清單 |
|---|---|---|---|---|---|---|---|---|---|---|
| T1 | 8365 臺灣地區國際商港進出港船舶艘次及噸位（頁面標題「國際商港進出港船舶」） | `8365_vessel_calls.csv`（216,323 bytes） | 資料集頁面：https://data.gov.tw/dataset/8365 ；實際下載：https://www.twport.com.tw/fapi/opendata?id=13869 | 200 | UTF-8（含 BOM） | CSV | 年月為西元 `YYYYMM`（`200101`～`202610`）；數字無千分位逗號；港口別為「國際商港（總計）／基隆港／臺中港／高雄港／臺北港／花蓮港／安平港／蘇澳港」；無民國年 | 已匯入 | `port_monthly_stats` | 14 欄：`年月`、`港口別`、`進港艘次-總計`、`進港總噸位-總計`、`進港艘次-國外`、`進港總噸位-國外`、`進港艘次-國內`、`進港總噸位-國內`、`出港艘次-總計`、`出港總噸位-總計`、`出港艘次-國外`、`出港總噸位-國外`、`出港艘次-國內`、`出港總噸位-國內`；資料列 2,480 列。**階段 4B-2 已匯入**：TWKHH／TWKEL 共 620 列（2001-01～202610）；`進港艘次-總計`→`vessel_calls`、`進港總噸位-總計`→`gross_tonnage_total`（採進港總計，避免進出重複計算同一船舶艘次）；略過「國際商港」彙總列及其他港口共 1,860 列；upsert 僅更新本檔負責欄位 |
| T2 | 8368 臺灣地區國際商港貨櫃裝卸量（頁面標題「國際商港貨櫃裝卸量」） | `8368_container_teu.csv`（88,972 bytes） | 資料集頁面：https://data.gov.tw/dataset/8368 ；實際下載：https://www.twport.com.tw/fapi/opendata?id=13878 | 200 | UTF-8（含 BOM） | CSV | 年月為西元 `YYYYMM`（`200101`～`202610`）；TEU 為數值字串，部分含 1～2 位小數（如 `757557.75`）；無千分位逗號；港口別拼法同上；無民國年 | 已匯入 | `port_monthly_stats` | 5 欄：`年月`、`港口別`、`總計`、`進港`、`出港`；資料列 2,480 列。**階段 4B-2 已匯入**：TWKHH／TWKEL 共 620 列；`總計`→`container_teu`（保留小數 2 位）；略過 1,860 列；upsert 僅更新 `container_teu` |
| T3 | 8369 臺灣地區國際商港貨物吞吐量（頁面標題「國際商港貨物吞吐量」） | `8369_cargo_throughput.csv`（116,221 bytes） | 資料集頁面：https://data.gov.tw/dataset/8369 ；實際下載：https://www.twport.com.tw/fapi/opendata?id=13875 | 200 | UTF-8（含 BOM） | CSV | 年月為西元 `YYYYMM`（`200101`～`202608`）；吞吐量為整數字串（未標示單位，應為公噸）；無千分位逗號；港口別拼法同上；無民國年 | 已匯入 | `port_monthly_stats` | 6 欄：`年月`、`港口別`、`總計`、`進口貨`、`出口貨`、`國內貨物`；資料列 2,464 列。**階段 4B-2 已匯入**：TWKHH／TWKEL 共 616 列（2001-01～202608）；`總計`→`cargo_throughput_mt`（保留小數 2 位）；略過 1,848 列；2026-09、2026-10 尚未發布（TWKHH／TWKEL 各 2 列共 4 列），該 4 列無 8369 資料，`cargo_throughput_mt` 維持 0.00、`data_source='TWPORT_8365_8368'` |
| T4 | 8157 高雄港進港預報次序 | `8157_khh_forecast.xml`（46,140 bytes） | 資料集頁面：https://data.gov.tw/dataset/8157 ；實際下載：https://tpnet.twport.com.tw/IFAWeb/Reports/OpenData/GetOpenData?port=KHH&type=5 | 200 | BIG5（實際位元組，宣告 `encoding="big5"`） | XML | 根節點 `OPEN_DATA`，資料列標籤 `SHIPS/SHIP`，共 57 筆（2026-12-24 抓取）；日期為西元 `YYYY/MM/DD 上午/下午 hh:mm:ss`；`STATUS` 含「進港」「移泊」；`PORT` 皆 `KHH`；港口名稱拼法「Kaohsiung Harbor•高雄港」「Taichung Harbor•臺中港」等（英文＋•＋中文）；`VISA_NO` 格式如 `AKHH115005706` | 已匯入 | `vessels` + `vessel_movements` | 根節點 `OPEN_DATA` 含 `DESCRIPTION`、`SHIPS/SHIP`；每筆 22 欄：`PORT`、`VISA_NO`、`STATUS`、`VESSEL_NO`、`VESSEL_CNAME`、`VESSEL_ENAME`、`WHARF_CODE`、`WHARF_NAME`、`SIGNAL_DT`、`ETA_DT`、`ETD_DT`、`LEAVE_DT`、`ACT_PORT_DT`、`SHIP_TYPE`、`SHIP_TYPE_NAME`、`GOAL_ARRIVAL`、`PBG_NO`、`PBG_NAME`、`BEFORE_PORT`、`NEXT_PORT`、`CALL_SIGN`、`IMO`；資料列 57 筆。**階段 4C 已匯入**：BIG5→UTF-8、阻擋 DOCTYPE／ENTITY 後解析；`STATUS` 進港 37 列→ARRIVAL/FORECAST、移泊 20 列→SHIFT/FORECAST；`data_source='TWPORT_8157'`；local 驗證冪等，live 官方 API 同步取得 61 列並併入（不刪除既有），最終庫內 TWPORT_8157 共 64 列（ARRIVAL 42、SHIFT 22） |
| T5 | 高雄港／基隆港最近 24 小時船舶實際進／出港時間 | `16826_khh_recent24h.xml`（24,392 bytes）、`17017_kel_recent24h.xml`（12,794 bytes） | 高雄港資料集頁面：https://data.gov.tw/dataset/16826 ；實際下載：https://tpnet.twport.com.tw/IFAWeb/Reports/OpenData/GetOpenData?port=KHH&type=7 ；基隆港資料集頁面：https://data.gov.tw/dataset/17017 ；實際下載：https://tpnet.twport.com.tw/IFAWeb/Reports/OpenData/GetOpenData?port=KEL&type=7 | 200（兩檔） | BIG5（實際位元組，宣告 `encoding="big5"`） | XML | 根節點 `OPEN_DATA`，資料列標籤 `SHIPS/SHIP`；高雄港 28 筆、基隆港 15 筆（2026-12-24 抓取）；日期為西元 `YYYY/MM/DD 上午/下午 hh:mm:ss`；**官方此資源目前僅含「出港」資料**（XML `DESCRIPTION` 為「…最近24小時船舶實際出港時間」，`STATUS` 皆為「出港」），未含進港紀錄；`PORT` 分別為 `KHH`／`KEL`；`VISA_NO` 如 `AKHH115020103`／`AKEL115004571` | 已匯入 | `vessels` + `vessel_movements` | 每筆 22 欄，與 T4 相同：`PORT`、`VISA_NO`、`STATUS`、`VESSEL_NO`、`VESSEL_CNAME`、`VESSEL_ENAME`、`WHARF_CODE`、`WHARF_NAME`、`SIGNAL_DT`、`ETA_DT`、`ETD_DT`、`LEAVE_DT`、`ACT_PORT_DT`、`SHIP_TYPE`、`SHIP_TYPE_NAME`、`GOAL_ARRIVAL`、`PBG_NO`、`PBG_NAME`、`BEFORE_PORT`、`NEXT_PORT`、`CALL_SIGN`、`IMO`；資料列 28＋15 筆。**階段 4C 已匯入**：**官方 T5 目前僅含出港資料**（`STATUS` 全為「出港」→DEPARTURE/COMPLETED）；`16826`→`data_source='TWPORT_16826'`、`17017`→`data_source='TWPORT_17017'`；local 為 28＋15 列；live 同步取得 31＋10 列（24 小時滾動視窗，較舊列自然移出，既有資料不刪除）；最終庫內 TWPORT_16826 共 32 列、TWPORT_17017 共 15 列 |
| T6 | 100783 高雄港區碼頭設施（139 座） | `100783_khh_berth_facilities.csv`（10,688 bytes） | 資料集頁面：https://data.gov.tw/dataset/100783 ；實際下載：https://kh.twport.com.tw/fapi/opendata?id=13980&format=csv | 200 | UTF-8（含 BOM） | CSV | 長度／寬度／水深為公尺數值字串，含 1～2 位小數或整數（如 `139.20`、`250.27`、`200`）；無千分位逗號；無民國年；碼頭編號如「新濱一號」「一號」「S14碼頭」，碼頭類別如「軍用」「國內客輪」；空白備註存在 | 已匯入 | `berths` | 7 欄：`碼頭編號`、`長度公尺`、`寬度公尺`、`使用水深公尺`、`碼頭類別`、`使用單位/財產單位`、`備註`；資料列 **139 列**。**階段 4B-2 已匯入**：`port_id=TWKHH` 新增 139 列；`berth_code=trim(碼頭編號)`、`berth_name=trim(碼頭編號)＋'碼頭'`（原名已含「碼頭」者不重複附加）、`operator_unit=trim(使用單位/財產單位)`；類別 20 類對照為 OPERATIONAL 119 列／NON_OPERATIONAL 20 列；狀態 ACTIVE 133 列、MAINTENANCE 4 列（二十七號、七十九號、八十號、八十一號）、CLOSED 2 列（S20碼頭、港勤船渠碼頭）；8 個非數值尺寸儲存格（寬度 2、水深 6）清洗為 NULL；保留既有 10 列 KHH 示範碼頭不動，`berths` 總計 155 列（KHH 149、KEL 6） |
| T7 | 高雄港分道航行制及錨區配置經緯度（WGS84） | （未取得） | 已搜尋 https://data.gov.tw/datasets/search 與 data.gov.tw 公開 API（關鍵字：分道航行制、錨區配置、航行制、錨泊區、高雄港 錨 等），並檢視高雄港務分公司 Open Data 清單頁 https://kh.twport.com.tw/opendata/OpenData?a=3001 ；皆未找到可下載的原始檔或介接網址 | 無（無下載連結） | — | — | 需 WGS84 經緯度格式與轉為 GeoJSON Polygon；目前尚無官方檔案可檢驗 | 暫未找到（需人工下載／確認） | `shipping_zones` | 尚無 |

## 二、選配資料集

| 編號 | 資料集名稱 | 本地檔名 | 來源／介接網址（實際下載網址） | HTTP | 編碼 | 格式 | 日期／數字格式備註 | 狀態 | 對應資料表 | 實測欄位清單 |
|---|---|---|---|---|---|---|---|---|---|---|
| O1 | 42759 臺灣地區國際商港進出港貨物國輪與外輪承運量 | `42759_domestic_foreign_cargo.csv`（203,416 bytes） | 資料集頁面：https://data.gov.tw/dataset/42759 ；實際下載：https://www.twport.com.tw/fapi/opendata?id=13874 | 200 | UTF-8（含 BOM） | CSV | 年月為西元 `YYYYMM`（`200101`～`202608`）；整數字串、無千分位逗號；港口別拼法同 T1；無民國年 | 已檢驗（本階段暫緩匯入） | `port_monthly_stats`（評估） | 11 欄：`年月`、`港口別`、`總計`、`國輪合計`、`外輪合計`、`進港合計`、`進港國輪`、`進港外輪`、`出港合計`、`出港國輪`、`出港外輪`；資料列 2,464 列。**暫緩匯入原因**：現有 `port_monthly_stats` schema 無國輪／外輪細分欄位，不將就塞入既有彙總欄位；原始檔保留待後續 schema 評估 |
| O2 | 43488 基隆港進出自動化門哨車輛總數 | `43488_kel_gate_vehicles_114.csv`（1,248 bytes） | 資料集頁面：https://data.gov.tw/dataset/43488 ；實際下載（114 年資源）：https://www.twport.com.tw/fapi/opendata?id=15741&format=csv | 200 | BIG5（無 BOM） | CSV | 資源為「114年基隆港各查驗站進出自動化車道的通行車次」；`月份` 為 1～12，無年份欄；`進出` 為 `In`／`Out`；含 1 列 `月份` 空白之 `Total` 彙總列；**彙總列數字含千分位逗號**（如 `"115,743"`）；月份明細列無逗號；無民國年欄位 | 已匯入 | `port_monthly_stats` | 10 欄：`月份`、`進出`、`南櫃場`、`北櫃場`、`中國櫃場`、`東7庫`、`東12庫`、`西16庫`、`西29庫`、`Total`；資料列 25 列（12 個月×In/Out＋1 列 Total）。**階段 4B-2 已匯入**：TWKEL `stat_year=2025`（民國 114 年）12 列；BIG5→UTF-8、去除千分位逗號、略過 Total 彙總列 1 列；依月份將 In＋Out 相加寫入 `gate_vehicles`（1 月 75,693、2 月 64,136、3 月 82,032、4 月 80,569、5 月 78,541、6 月 84,974、7 月 87,971、8 月 82,826、9 月 80,223、10 月 84,180、11 月 82,954、12 月 93,105；全年合計 977,204 與 CSV Total 列相符）；`data_source='TWPORT_8365_8368_8369_43488'`；upsert 僅更新 `gate_vehicles` |
| O3 | 43490 臺北港進出自動化門哨車輛總數 | `43490_tpe_gate_vehicles_114.csv`（1,070 bytes） | 資料集頁面：https://data.gov.tw/dataset/43490 ；實際下載（114 年資源）：https://www.twport.com.tw/fapi/opendata?id=15743&format=csv | 200 | BIG5（無 BOM） | CSV | 資源為「114年臺北港各查驗站進出自動化車道的通行車次」；`月份` 為 1～12，無年份欄；`進出` 為 `In`／`Out`；含 1 列 `Total` 彙總列；**彙總列數字含千分位逗號**（如 `"1,860,533"`）；月份明細列無逗號；無民國年欄位 | 已檢驗（本階段暫緩匯入） | `port_monthly_stats`（評估） | 8 欄：`月份`、`進出`、`一號門哨`、`二號門哨`、`三號門哨`、`五號門哨`、`南碼頭門哨`、`Total`；資料列 25 列（12 個月×In/Out＋1 列 Total）。**暫緩匯入原因**：`ports` 目前僅 TWKHH／TWKEL，尚無 TWTPE（臺北港），無法對應 `port_id`；原始檔保留待後續建入港口後再匯入 |
| O4 | 郵輪統計 | （未取得） | 本階段未下載；資料集清單中另有「高雄港國際郵輪船期預報表」（https://data.gov.tw/dataset/6140）與「高雄港國際郵輪船期歷年報表」（https://data.gov.tw/dataset/40353），非本階段指定下載項目，未存檔 | — | — | — | 可作為 `cruise_passengers` 評估來源；精確旅客統計資料集頁面待後續確認 | 未下載 | `port_monthly_stats`（評估） | 尚無 |
| O5 | 基隆港船席指泊明細 | （未取得） | 本階段未下載；高雄港務分公司 Open Data 清單列有「當日船席指泊明細表」等高雄港資料集，基隆港船席指泊明細的官方下載連結待後續確認 | — | — | — | 可補充 `berth_allocations` 或 `vessel_movements` | 未下載 | `berth_allocations`／`vessel_movements`（評估） | 尚無 |

## 三、需人工下載／待確認清單

1. **T7 高雄港分道航行制及錨區配置經緯度（WGS84）**
   - 建議先用瀏覽器開啟政府資料開放平臺搜尋頁：https://data.gov.tw/datasets/search?qs=%E9%AB%98%E9%9B%84%E6%B8%AF%E5%88%86%E9%81%93%E8%88%AA%E8%A1%8C%E5%88%B6
   - 另可開啟高雄港務分公司 Open Data（資料開放）清單頁：https://kh.twport.com.tw/opendata/OpenData?a=3001
   - 下載提醒：若找到官方提供之 CSV／GeoJSON／SHP／KML／PDF 圖資，請優先下載「WGS84 經緯度」格式原始檔放入 `database/raw/`（請勿自行手動輸入或猜測座標）；若僅有 PDF 或圖片，請記錄實際網址與頁碼，待階段 4 後續判斷是否可合法轉檔。
2. **T5 進港部分（選用）**
   - 目前 data.gov.tw 的 16826／17017 資源僅提供「最近 24 小時實際出港時間」。若需要進港資料，請以瀏覽器檢查 https://data.gov.tw/dataset/16826 與 https://data.gov.tw/dataset/17017 是否有新增進港資源，或改由高雄港進港預報次序（T4）對接預報進港資料。
3. **O4 郵輪統計、O5 基隆港船席指泊明細**
   - 屬選配資料集；可先以瀏覽器開啟政府資料開放平臺搜尋頁查詢「郵輪 統計」「基隆港 船席 指泊」後，確認官方下載連結再放入 `database/raw/`。

## 四、檢驗紀錄

| 日期時間 | 執行命令 | 掃描檔案數 | 結果摘要 |
|---|---|---:|---|
| 2026-12-24 22:49 | `C:\xampp\php\php.exe -d display_errors=1 -d error_reporting=E_ALL scripts\inspect_raw.php` | 0 | 當時 `database/raw/` 尚無原始資料檔案（僅 `.gitkeep`），正常結束（exit 0） |
| 2026-12-24 23:01 | `C:\xampp\php\php.exe -d display_errors=1 -d error_reporting=E_ALL scripts\inspect_raw.php` | 10 | 全數完成編碼／格式／欄位檢驗，exit code 0、STDERR 為空、零警告；5 檔 UTF-8（皆含 BOM：8365、8368、8369、42759、100783）、5 檔 BIG5（3 個 XML：8157、16826、17017；2 個 CSV：43488、43490，皆無 BOM） |
| 2026-12-25 01:21 | `C:\xampp\php\php.exe -d display_errors=1 -d error_reporting=E_ALL scripts\import_real_stage4b.php --dry-run` | 5 | 只讀解析與清洗檢查，未寫入 DB／sync_logs；exit 0、STDERR 為空；預計 `port_monthly_stats` 620 列、`berths` 155 列 |
| 2026-12-25 01:22 | `C:\xampp\php\php.exe -d display_errors=1 -d error_reporting=E_ALL scripts\import_real_stage4b.php`（連續執行兩次） | 5 | 兩次皆 exit 0、STDERR 為空；第一次 `port_monthly_stats` 24→620、`berths` 16→155、`sync_logs` 6→11；第二次筆數與各欄總和完全不變（`sync_logs` 11→16，每次正式執行留存 5 筆） |

### 階段 4C 匯入紀錄（`vessels`、`vessel_movements`）

- 匯入前備份：`database/port_db_before_stage4c.sql`（153,696 bytes，受 `.gitignore` 排除）；匯入前 `vessels` 20 列、`vessel_movements` 40 列（皆 `DEMO_SEED`）、`sync_logs` 16 列；既有 `DEMO_SEED` 資料均保留未刪、未修改。
- 解析安全：3 檔皆先偵測非 UTF-8 後以 `mb_convert_encoding($raw, 'UTF-8', 'BIG5,UTF-8')` 轉碼，並將 XML 宣告 `encoding="big5"` 正規化為 UTF-8；含 `DOCTYPE`／`ENTITY` 一律拒絕解析（XXE 防護），以 `LIBXML_NONET` 解析；`encoding_detected='BIG5'` 寫入 `sync_logs`。
- 封閉式 STATUS 對照表（未知 STATUS 記警告並略過，不猜測；本次 0 列未知）：
  - `進港` → `move_type=ARRIVAL`、`status=FORECAST`
  - `移泊` → `move_type=SHIFT`、`status=FORECAST`
  - `出港` → `move_type=DEPARTURE`、`status=COMPLETED`
- 時間與延遲換算：
  - `parse_twport_datetime()` 解析 `YYYY/MM/DD 上午|下午 hh:mm:ss`（單位數月／日可接受）→ `YYYY-MM-DD HH:MM:SS`；`上午 12`→00 時、`下午 12`→12 時、`下午 01`→13 時；空白轉 NULL；異常字串轉 NULL 並計警告不中斷（本次 0 筆異常）。
  - 出港（DEPARTURE）：`scheduled_time = ETD_DT`（空則退 `ETA_DT`）；`actual_time = LEAVE_DT`（空則退 `SIGNAL_DT`，再退 `ACT_PORT_DT`）。
  - 8157 進港／移泊（ARRIVAL／SHIFT）：`scheduled_time = ETA_DT`（空則退 `ETD_DT`）；`actual_time = ACT_PORT_DT`（空則退 `SIGNAL_DT`）。
  - `scheduled_time` 與 `actual_time` 皆非 NULL 時 `delay_minutes = (int) round((actual - scheduled) / 60)`（可為負），否則 NULL。
  - `prev_next_port`：DEPARTURE 取 `NEXT_PORT`、ARRIVAL／SHIFT 取 `BEFORE_PORT`（空→NULL，超 128 字元截斷並警告；本次無截斷）。
- `movement_key` 規則（<=128 字元）：基底 `TWPORT:{PORT}:{move_type}:{VISA_NO}`（`PORT` 取 XML `PORT`，如 `KHH`／`KEL`；`VISA_NO` 空時以 `V{VESSEL_NO}` 替代並警告）。同檔重複基底 key 時加 `:{YYYYMMDDHHMMSS}:{WHARF_CODE}` 區隔（時間為空用 `NA`；仍重複再加 `VESSEL_NO:列序`），超 128 字元改以 SHA-256 雜湊濃縮。8157 共 10 列加時間後綴：`AKHH115014937`×2、`AKHH115018643`×6、`AKHH115020217`×2；`AKHH115020401`×2 為進港／移泊不同 `move_type`，基底 key 本即不同。16826／17017 檔內重複 0 列。所有寫入採 `INSERT ... ON DUPLICATE KEY UPDATE`，`data_source` 分別為 `TWPORT_8157`／`TWPORT_16826`／`TWPORT_17017`。
- 船舶清洗與冪等 upsert：
  - IMO 僅接受 5～10 碼純數字且非全 0，否則轉 NULL 並計警告（local 8157 8 列、16826 1 列，共 9 列；例如 `#923931`、`#927703`、`#931185` 等非數字值不猜測、不寫入）。有 IMO 以 `imo_no` 查詢；無 IMO 以 `vessel_name = ? AND (call_sign <=> ?)` 查詢。
  - 更新時僅寫入本次非 NULL 的新值，不覆蓋既有 `length_m`／`draft_m`／`gross_tonnage`／`flag_country`；本次新增船舶的 `flag_country`、`length_m`、`draft_m`、`gross_tonnage` 一律 NULL（公開 XML 未提供，不猜測）。
  - `vessel_name` 優先 `VESSEL_CNAME`，空才用 `VESSEL_ENAME`（超 128 截斷）；`vessel_type=SHIP_TYPE_NAME`、`agent_name=PBG_NAME`、`call_sign` 保留原樣（如 `#012362`、`#014043`、`#015494`、`#005512`），空→NULL、超 20 截斷（本次無截斷）。
- 碼頭比對（可審計、寧嚴勿寬，限同 `port_id`）：先完全符合 `berth_code`／`berth_name`；KHH 另允許 `#N碼頭`／`#N號碼頭` 轉既有中文號碼碼頭（1～99 中文數字如 `七十九號`，100～145 全形數字風格如 `一０五號`、`一一九號`、`一二二號`）且須唯一命中；`S{n}貨櫃碼頭` 正規化為 `S{n}碼頭` 且唯一命中；其餘（水域、防波堤、浮筒、修造船廠、前鎮漁港等）及 KEL 現有示範碼頭（`KEL-01`～`KEL-06`，名稱格式不同）一律 `berth_id = NULL`，不建立假碼頭。
- local 匯入驗證（`--dry-run` 不寫 DB／`sync_logs`；連續兩次正式匯入）：

| 來源 | 列數 | 碼頭命中／未命中 | local 首次 movements 新增 | local 第二次 movements 更新 | local 首次 vessels 新增／更新 |
|---|---:|---:|---:|---:|---:|
| TWPORT_8157 | 57 | 37／20（64.9%） | 57 | 57 | 49／0 |
| TWPORT_16826 | 28 | 25／3（89.3%） | 28 | 28 | 27／1（跨來源同船） |
| TWPORT_17017 | 15 | 0／15（0%） | 15 | 15 | 10／5（跨來源同船） |
| 合計 | 100 | 62／38（62.0%） | 100 | 100 | 86／6 |

  - local 第一次正式匯入：`vessels` 20→106、`vessel_movements` 40→140、`sync_logs` 16→19；第二次：三來源皆 SUCCESS、movements 新增 0／更新 100、`vessels` 20→106→106、`vessel_movements` 40→140→140、`sync_logs` 19→22，證明冪等。
- live 同步驗證（1 次，官方 API，SSL 憑證驗證保留）：
  - `TWPORT_8157_LIVE`：61 列（BIG5），movements 新增 7／更新 54，vessels 新增 4／更新 49，碼頭命中 41／未命中 20。
  - `TWPORT_16826_LIVE`：31 列（BIG5），movements 新增 4／更新 27，vessels 新增 2／更新 29，碼頭命中 28／未命中 3。
  - `TWPORT_17017_LIVE`：10 列（BIG5），movements 新增 0／更新 10，vessels 新增 0／更新 10，碼頭命中 0／未命中 10（24 小時視窗較 local 快照少 5 列，既有列不受影響）。
  - 三來源皆 `status=SUCCESS`、`encoding_detected='BIG5'`；同步後 `vessels` 112、`vessel_movements` 151（TWPORT 111＋DEMO_SEED 40）、`sync_logs` 25。
- 後台按鈕實測：ADMIN 登入後 `admin/import_sync.php` 以 CSRF POST `action=sync_twport&mode=local`，回傳成功 flash（三來源更新 57／28／15，碼頭命中 37／25／0），寫入 `sync_logs` id 26～28；最終 `vessels` 112、`vessel_movements` 151、`sync_logs` 28。
- 最終資料分布（`vessel_movements` 之 TWPORT 共 111 列，`berth_id` 命中 72／未命中 39）：
  - `TWPORT_8157` 64 列（ARRIVAL/FORECAST 42、SHIFT/FORECAST 22）；`TWPORT_16826` 32 列（DEPARTURE/COMPLETED）；`TWPORT_17017` 15 列（DEPARTURE/COMPLETED）。
  - `v_vessel_delay_summary` 之 TWPORT `delay_level`：TWPORT_8157—ON_TIME 1、PENDING 63；TWPORT_16826—ON_TIME 13、SLIGHT_DELAY 19；TWPORT_17017—ON_TIME 4、SLIGHT_DELAY 3、MAJOR_DELAY 8；延遲分鐘範圍 -1357～315 分（含提前與延誤，依公式四捨五入）。
  - `vessels` 112 列＝既有 20 列（示範 10 列＋10 列無 IMO）＋TWPORT 關聯 92 列；IMO 為 NULL 共 24 列（既有 10＋TWPORT 14）；新增船舶 `flag_country`／`length_m`／`draft_m`／`gross_tonnage` 非 NULL 筆數為 0。
- 警告與異常摘要（皆未中斷同步，亦無未知 STATUS、無時間格式異常、無空白船名、無截斷、無 skipped）：
  - TWPORT_8157：IMO 非 5～10 碼純數字或全 0 共 8 筆轉 NULL；重複基底 key 10 列以時間後綴區隔。
  - TWPORT_16826：IMO 非純數字 1 筆（`#923931`）轉 NULL。
  - TWPORT_17017：無警告；碼頭 15 列全未命中（既有 KEL 僅示範碼頭，不強行比對）。
  - 全部來源 `sync_logs.error_message` 均保存摘要（含碼頭命中／未命中與未命中碼頭清單），寫入成功。
- 未命中碼頭清單（local 匯入）：8157—施工水域(港內)×3、二港口防坡堤內水域×2、前鎮漁港碼頭×2、前鎮河南岸起水碼頭水域×2、海事工作船渠南後堤、海事工作船渠東右內堤、鴻誠修造船廠碼頭、海事工作船渠西二堤、二港口港外(防波堤外)、三陽修造船廠、豐寶修造船廠、中油外海浮筒、23-24浮筒、53-54浮筒、一港口港外(防波堤外)（共 20 列／去重 15 項）；16826—中油外海浮筒、51-52浮筒、高港修造船廠（3 列／3 項）；17017—西19×3、西23×2、東08、西17、西32、東10、西16、西12B、西03、西25、西20、西06（15 列／去重 12 項）。live 清單與 local 相同（17017 少 東08、東10、西12B 等 5 列，見 live 10 列版本）。

### 階段 4B-2 匯入紀錄（`port_monthly_stats`、`berths`）

- 匯入前備份：`database/port_db_before_stage4b2.sql`（67,994 bytes，受 `.gitignore` 排除）。
- 匯入目標港口僅限 `ports` 既有港口：高雄港 → TWKHH、基隆港 → TWKEL；略過「國際商港」彙總列及臺中港、花蓮港、臺北港、蘇澳港、安平港。
- `port_monthly_stats`：24 列 → 620 列（2001-01～2026-10，TWKHH／TWKEL 各 310 個月）。
  - `data_source` 分布：`TWPORT_8365_8368_8369` 604 列、`TWPORT_8365_8368_8369_43488` 12 列（TWKEL 2025 年）、`TWPORT_8365_8368` 4 列（TWKHH／TWKEL 2026-09、2026-10）；`DEMO_SEED` 0 列。
  - 原有 24 列 `DEMO_SEED` 處置：20 列被真實資料覆蓋（2026-01～2026-10），其中 `gate_vehicles` 無真實來源者 20 列設 NULL、`cruise_passengers` 20 列設 NULL、`cargo_throughput_mt` 無 8369 來源者（2026-09、2026-10 共 4 列）歸零；殘留 `DEMO_SEED` 4 列（2026-11、2026-12）刪除。
  - 單檔欄位對應：8365 `進港艘次-總計`→`vessel_calls`、`進港總噸位-總計`→`gross_tonnage_total`（採進港總計，避免進出重複計算）；8368 `總計`→`container_teu`；8369 `總計`→`cargo_throughput_mt`；43488 民國 114 年＝`stat_year=2025`、TWKEL 逐月 In＋Out→`gate_vehicles`。各檔 upsert 僅更新自身負責欄位。
- `berths`：16 列 → 155 列（TWKHH 新增 139 列，既有 KHH 10 列示範碼頭保留不 DELETE，TWKEL 6 列示範碼頭未更動）。
  - 碼頭類別對照（20 類全數明列）：OPERATIONAL—貨櫃 31、專用 25、雜貨 17、大宗貨 11、國際客輪 8、其他 7、大宗液貨/公用 4、石化油品 4、大宗液貨 3、水泥管道 2、穀類 2、原木 1、國內客輪 1、大宗乾貨/專用 1、大宗液貨/專用 1、雜貨/液化 1（合計 119）；NON_OPERATIONAL—親水遊憩碼頭/其他 9、親水遊憩碼頭 8、軍用 2、遊艇 1（合計 20）。
  - 非 ACTIVE 狀態（依備註）：MAINTENANCE 4 列—二十七號（碼頭改建中）、七十九號／八十號／八十一號（第五貨櫃中心，貨櫃碼頭整建中）；CLOSED 2 列—S20碼頭、港勤船渠碼頭（碼頭尚未營運）；其餘 ACTIVE 133 列。
  - 數值清洗 8 個儲存格轉 NULL（非數字範圍字串）：寬度—十一號、十二號「3.6-4.0」；使用水深—淺水一號「8.5~4」、二十一號「10~4.5」、五十八號「10~4」、九十一號「10~3.5」、九十九號「12~7」、一一七號「16.5~14」。其餘長度 139 列、寬度 137 列、水深 133 列皆有效正數。
  - 重複／長度檢查：139 列無重複碼頭編號、無空白、與既有 KHH 碼頭代碼（含 KHH-01～KHH-10）重疊 0；最長碼頭代碼／名稱 7 字元、最長營運單位 12 字元，皆未超過欄位上限。
- 本階段暫緩匯入：`42759_domestic_foreign_cargo.csv`（schema 無國輪／外輪細分欄位）、`43490_tpe_gate_vehicles_114.csv`（TWTPE 尚未建入 `ports`）；8157／16826／17017 XML 留待階段 4C。
- HTTP 驗證：`public/analytics.php` 預設年度 2026 回傳 HTTP 200（表格 20 列）、`?year=2025` 200（24 列）、`?year=2001` 200（24 列）；`public/index.php` 200；`admin/berths.php` 未登入 302 導向登入頁，ADMIN 登入後 200 且顯示「共 155 筆」。頁面無 PHP Notice／Warning／Deprecated／Fatal／SQLSTATE。
- UI 觀察（留待階段 4D 微調）：`analytics.php` 2026 年度表格中，2026-09 兩港因 `cargo_throughput_mt=0.00`、`cargo_mom_pct` 顯示 `-100.00%`（8369 尚未發布，屬誤導性下降）；2026-10 兩港 `cargo_throughput_mt=0.00`、`cargo_mom_pct` 因前月為 0 顯示「—」。TEU 與艘次／總噸位均為真實資料且正常顯示。

### 階段 4B-1 檢驗發現與注意事項

1. **CSV 主要月報無民國年、無千分位**：`8365`、`8368`、`8369`、`42759` 的 `年月` 皆為西元 `YYYYMM`（如 `200101`），數值欄位皆為純數字字串，無逗號；先前檢查工具對 6～7 碼長數字（如 `1070509`）誤判民國年，已於 `scripts/inspect_raw.php` 修正為「無分隔線的緊湊數字格式須欄位名稱具日期／年份含意才判定」，修正後這 4 檔皆正確顯示「偵測民國年格式：否」。`43488`／`43490` 的 114 年僅來自資料集資源名稱與檔名，CSV 本身沒有年份欄。
2. **千分位逗號僅出現在 O2／O3 的 Total 彙總列**：`43488`／`43490` 的月份明細列沒有逗號，最後一列 `Total` 的數字有千分位逗號（如 `"115,743"`、`"1,860,533"`）；匯入時須去除逗號，且不得把 `Total` 列當成月份資料。
3. **XML 為 BIG5 且含中文上／下午時間格式**：`8157`、`16826`、`17017` 實際位元組為 BIG5，XML 宣告也為 `encoding="big5"`；`scripts/inspect_raw.php` 先以 `mb_convert_encoding(..., 'UTF-8', 'BIG5')` 轉碼並把宣告正規化為 UTF-8 後解析。日期格式如 `2026/12/25 上午 08:30:00`、`2026/12/24 下午 12:50:00`，後續匯入須轉為 `YYYY-MM-DD HH:MM:SS`。
4. **XML 巢狀資料列**：`8157`、`16826`、`17017` 的實際資料列位於 `OPEN_DATA/SHIPS/SHIP`，不是根節點直接子節點；已修正 `scripts/inspect_raw.php` 的 XML 重複標籤偵測，正確回報 `SHIP` 筆數（57／28／15）與前 2 筆範例。
5. **T5 僅有出港資料**：`16826`（KHH）與 `17017`（KEL）的 XML `DESCRIPTION` 為「最近24小時船舶實際出港時間」，`STATUS` 全部為「出港」；若需要實際進港時間，目前此介接資源無法提供。
6. **港口名稱拼法**：主要 CSV 的 `港口別` 使用「國際商港」「基隆港」「臺中港」「高雄港」「臺北港」「花蓮港」「安平港」「蘇澳港」（「臺」非「台」）；XML 的 `PORT` 使用代碼 `KHH`／`KEL`，前後港字串為 `英文港名•中文港名`（如 `TWTXG Taichung Harbor•臺中港`、`TWKHH Kaohsiung Harbor•高雄港`）。
7. **T7 尚未找到官方直接下載檔**：已透過 data.gov.tw 搜尋與 API、以及高雄港務分公司 Open Data 清單頁查詢，未找到「高雄港分道航行制及錨區配置經緯度」的可下載原始檔；目前 `shipping_zones` 仍保留原有 3 筆示範資料，未覆蓋。

### 放入原始檔後的後續匯入原則

1. BIG5 檔案入庫前，必須以 `mb_convert_encoding($content, 'UTF-8', 'BIG5,UTF-8')` 轉碼後再解析，不得直接寫入資料庫。
2. 年月為西元 `YYYYMM`（如 `200101`）須拆分為 `stat_year=2001`、`stat_month=1`；若後續資料出現民國年（如 `113/01`、`11401`、`115-01`），須換算為西元年（民國年 + 1911）再對應 `stat_year`。千分位逗號須去除後轉數值。
3. 匯入時須對照目標表 UNIQUE 鍵執行冪等寫入：
   - `port_monthly_stats`：`(port_id, stat_year, stat_month)`
   - `berths`：`(port_id, berth_code)`
   - `vessels`：`imo_no`（可為 NULL；多筆 NULL 不視為重複）
   - `vessel_movements`：`movement_key`
   - `shipping_zones`：`zone_code`
4. 每次匯入／同步結果皆須留存於 `sync_logs`，失敗不得刪除或覆蓋既有資料。
