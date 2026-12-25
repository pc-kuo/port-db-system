# 港灣動態歸檔、碼頭指泊與營運分析資料庫系統

本專案為**純資料庫系統**（原生 PHP + MariaDB，無 AI／LLM、無 Composer／Node 套件），整合港務 OpenData（8157／16826／16826_in（type=6 實際進港／移泊）／17017／17018（基隆進港預報）船舶動態、8365／8368／8369／8366 月營運統計、43488／43479 門哨進出車輛年報、100783 高雄港碼頭設施、73218 基隆港碼頭設施）、免金鑰真實海域與礙航圖資（179037 航船布告 GeoJSON、49099 人工魚礁禁漁區）、Open-Meteo 海氣象預報與中央氣象署即時海況／潮位觀測（O-B0076-001 測站中繼資料、O-B0075-001 數值實測），並以 99641（交通部航港局船舶動態）一次性回補既有船舶船籍欄位；提供前台資料查詢、圖表、地圖、每 60 秒免 F5 自動刷新（唯讀端點 `public/api_live.php`）與後台維運管理。

## 執行環境

- **XAMPP**（Apache + MariaDB 10.11），資料庫名稱：`port_db`
- **PHP 8.6.1**（CLI：`C:\xampp\php\php.exe`；程式相容下限 8.2，禁用 PHP 8.6 已棄用寫法）
- 前端僅以 CDN 鎖定版本：Bootstrap 5.3.9、Leaflet 1.9.4＋OpenStreetMap、Chart.js 4.6.3
- 連線與時區設定：`config/config.local.php`（不進版控）；全站時區 `Asia/Taipei`，`BASE_URL=/port-db-system`

### 中央氣象署授權碼設定（O-B0076-001／O-B0075-001）

- 請在 `config/config.local.php` 回傳陣列中設定鍵名 `cwa_api_key`（字串，向中央氣象署 OpenData 平台申請之授權碼）。**本檔已列入 `.gitignore`，不可提交版控**；README、程式碼、批次檔與 `sync_logs` 均不得出現真實授權碼值。
- 僅需確認鍵名存在且非空；程式只會檢查是否存在、是否為空或佔位字樣，絕不輸出授權碼內容。範例僅示範鍵名（請以實際授權碼替換佔位字樣）：

```php
// config/config.local.php（節錄，僅示意鍵名；勿將真實金鑰寫入版控或文件）
return [
    // ... host / port / db / user / pass / charset
    'cwa_api_key' => 'YOUR_CWA_API_KEY',
];
```

- 授權碼一律以 HTTP `Authorization` 標頭傳送（不放在 URL）；若錯誤訊息或 URL 意外含授權參數，會先遮罩為 `***REDACTED***` 再寫入 `sync_logs` 或輸出。若 `cwa_api_key` 未設定或為空／佔位，同步會安全中止並記錄 `FAILED`（不含授權碼文字），不發送無效 API 請求、不覆蓋既有資料。

## 目錄結構

```
port-db-system/
├─ .gitignore                  # 排除 config.local.php、logs/、database/raw/、port_db_*.sql、*.lock、*.tmp_*
├─ AGENTS.md
├─ README.md
├─ index.php                   # 導向前台首頁
├─ assets/
│  ├─ css/style.css
│  └─ js/app.js、live-refresh.js   # live-refresh.js：每 60 秒免 F5 自動刷新（安全 DOM）
├─ config/
│  ├─ config.php
│  ├─ config.local.example.php # 範例（僅示範鍵名，勿填真實金鑰後提交）
│  └─ config.local.php         # 本地連線與 cwa_api_key（已 gitignore，不進版控）
├─ includes/
│  ├─ auth.php、csrf.php、db.php、helpers.php
│  ├─ header.php、footer.php
│  ├─ marine_helpers.php       # 中央氣象署實測與 Open-Meteo 預報對照共用函式
│  └─ admin_helpers.php、admin_nav.php
├─ public/
│  ├─ index.php、movements.php、analytics.php、map.php、login.php、logout.php
│  ├─ api_gis.php              # 唯讀海域／礙航圖資 GeoJSON 端點
│  └─ api_live.php             # 唯讀即時資料 JSON 端點（階段 7C-3）
├─ admin/
│  ├─ index.php、import_sync.php、vessels.php、berths.php、allocations.php
│  └─ incidents.php、rules.php、audit_logs.php
├─ database/
│  ├─ schema.sql               # 首次初始化用（含 DROP TABLE，切勿重跑覆蓋資料）
│  ├─ migration_stage7c1_gis.sql    # 7C-1 只增不改遷移（導航布告／人工魚礁）
│  ├─ migration_stage7c2_cwa.sql    # 7C-2 只增不改遷移（marine_observations）
│  ├─ port_db_latest.sql       # 最終快照（大檔，已 gitignore）
│  ├─ port_db_before_*.sql     # 各階段前置備份（已 gitignore）
│  └─ raw/                     # 外部原始檔（已 gitignore，僅 .gitkeep 追蹤）
├─ scripts/
│  ├─ run_sync_fast.bat、run_sync_scheduled.bat、run_sync_monthly.bat、run_sync_annual.bat、run_sync_daily.bat
│  ├─ sync_open_data.php、sync_monthly_open_data.php、sync_gis_open_data.php、sync_cwa_observations.php
│  ├─ import_real_stage4b.php、import_real_stage4c.php
│  ├─ backfill_gate_113.php、backfill_vessels_99641.php
│  ├─ verify_db.php、seed_demo.php、inspect_raw.php
└─ logs/                       # 排程日誌與 lock（已 gitignore）
```

## 啟動網址

請先確認 XAMPP 的 Apache 與 MariaDB 服務已啟動（**XAMPP MariaDB 不會隨 Windows 自動啟動**，開機後請先開啟 XAMPP Control Panel 啟動 MariaDB；排程執行前亦須確認 MariaDB 服務正在執行）：

- 前台儀表板：`http://localhost/port-db-system/public/index.php`
- 前台船舶動態：`http://localhost/port-db-system/public/movements.php`
- 前台地圖：`http://localhost/port-db-system/public/map.php`
- 前台統計：`http://localhost/port-db-system/public/analytics.php`
- 即時資料端點（唯讀 JSON）：`http://localhost/port-db-system/public/api_live.php`
- 海域圖資端點（唯讀 GeoJSON）：`http://localhost/port-db-system/public/api_gis.php`
- 後台登入：`http://localhost/port-db-system/public/login.php`

## 測試帳號

| 帳號 | 密碼 | 角色 | 說明 |
|---|---|---|---|
| `admin` | `Admin@1234` | `ADMIN` | 系統管理員，可管理帳號與全部後台功能 |
| `operator` | `Oper@1234` | `OPERATOR` | 港灣營運人員，可操作指泊、異常與同步匯入 |
| `viewer` | `View@1234` | `VIEWER` | 資料檢視者，僅檢視後台資訊 |

> 密碼皆以 `password_hash()` 雜湊儲存；上述為測試帳號，正式環境請更換。

## 資料更新分類

| 分類 | 資料表 | 說明 |
|---|---|---|
| **全自動更新資料表** | `weather_forecasts`、`vessel_movements`、`vessels`、`port_monthly_stats`、`berths`（高雄與基隆真實部）、`navigation_notices`、`artificial_reefs`、`marine_observations` | 由 5 層排程或後台一鍵同步自動下載、驗證並冪等寫入；`port_monthly_stats` 另含 8366 郵輪旅客人次與 43479 高雄港門哨（114 年固定年度）；113 年雙港門哨與 99641 船舶船籍為一次性手動回補 CLI（不在排程）；`berths` 更新 100783 高雄港 139 筆與 73218 基隆港 58 筆真實碼頭，保留 16 筆既有示範碼頭（TWKHH 10、TWKEL 6）；`navigation_notices` 為 179037 航船布告 GeoJSON（Daily 每日 04:15）、`artificial_reefs` 為 49099 人工魚礁禁漁區（Annual Step 2 每季 1 日 04:00）；`marine_observations` 為中央氣象署即時海況／潮位（併入 Hourly 每小時 :07 Step 3，O-B0076-001 測站中繼資料＋O-B0075-001 代表測站數值實測） |
| **系統自動紀錄** | `audit_logs`、`sync_logs` | 由資料庫 TRIGGER 與各同步／匯入流程自動寫入；失敗紀錄保留且不覆蓋既有資料 |
| **內部業務／暫無公開源** | `ports`、`shipping_zones`、`berth_allocations`、`incidents`、`alert_rules`、`users` | 系統基礎資料、內部業務示範或設定；目前無對應公開自動下載源，維持人工／既有資料 |

## 前台免 F5 自動刷新與即時資料端點（階段 7C-3）

- **端點**：`GET /port-db-system/public/api_live.php`（唯讀，無需登入；僅支援 GET）。
- **回應標頭**：`Content-Type: application/json; charset=utf-8`、`Cache-Control: no-store, max-age=0`、`X-Content-Type-Options: nosniff`。
- **查詢參數白名單**：
  - `port=ALL|TWKHH|TWKEL`（預設 `ALL`）
  - `limit=10..50`（預設 `10`，上限 `50`）
  - 其他參數、重複或非純量參數、非法 `port`、超出範圍或非整數 `limit` 一律回傳 HTTP `400` JSON；非 GET 回傳 `405`；未預期例外僅寫伺服器端 `error_log`，回傳泛用 `500` JSON（不含 SQL／堆疊／內部細節）。
- **回應欄位**（皆為公開資料，不含 email、密碼雜湊、`cwa_api_key`、授權標頭或內部錯誤訊息）：
  - `server_time`／`server_time_iso`：Asia/Taipei 伺服器時間。
  - `kpis`：`movement_total`、`on_time_cnt`、`evaluated_cnt`、`on_time_rate`、`max_wave_48h`、`active_incidents`（與 `public/index.php` 首頁既有 KPI 計算口徑完全一致；指定 `port` 時以該港篩選）、`delay_summary_total`、`today_movements`（今日 `COALESCE(actual_time, scheduled_time)`）、`recent_7d_movements`（近 7 日含今日）、`active_notices`（`navigation_notices` 未過期：`end_date IS NULL OR end_date >= NOW()`，且 `near_port` 對應雙港／指定港）、`vessels_total`（ALL 為全部船舶；指定港為該港動態去重船舶數）、`berths_total`（全部／該港碼頭數）。
  - `marine`：呼叫 `includes/marine_helpers.php` 的雙港／指定港代表測站最新有效實測、同時段 Open-Meteo 預報與差異（`latest_is_missing`、`all_missing` 標記，缺測為 `null`）。
  - `latest_movements`：最新公開船舶動態（船名、IMO、港口、方向／類型標籤、狀態、碼頭、前後港、表定／實際時間、延遲分鐘／等級、來源標籤；無內部帳號或稽核欄位）。
  - `last_sync`：各公開資料來源最近一次 `SUCCESS` 時間（排除 `TEST_FAILURE:*`；僅來源標籤與時間戳，不含 `error_message` 或 URL）。
- **每 60 秒免 F5 自動刷新**（`assets/js/live-refresh.js`，套用於 `public/index.php` 與 `public/movements.php`）：
  - 狀態列提供「自動更新中（每 60 秒）」、「上次更新：HH:MM:SS」、「立即更新」與「暫停自動更新／繼續自動更新」切換；首次載入仍由 PHP SSR 完整輸出 HTML，無 JS 亦可正常瀏覽。
  - 每 60 秒呼叫 `public/api_live.php`（依頁面港口參數帶入 `port`）；`document.visibilitychange` 偵測分頁隱藏時暫停輪詢，切回前景且距上次更新超過 60 秒立即補抓一次；具 in-flight guard 防止併發重複請求。
  - 請求失敗時保留原有畫面資料，僅在狀態列顯示低調橘色提示「更新失敗，保留先前資料，將於下輪重試」，不使用 `alert()`。
  - 所有動態 DOM 更新一律使用 `textContent`／`createElement` 等安全 DOM 建立函式（完全不使用 `innerHTML` 拼接資料庫字串，防 XSS）。
  - `movements.php` 處於非第 1 頁或任何篩選／搜尋狀態時，僅更新頂部狀態列並顯示「篩選檢視中，保留當前列表（僅更新狀態列）」，不覆寫使用者正在查閱的歷史結果；首頁則同步更新 KPI、最新動態表格與中央氣象署實測對照區塊。

## 16 張資料表真實度對照表（最終交件）

> 下表筆數為階段 7C-2／7C-3 實測值；`vessel_movements`、`vessels`、`sync_logs` 等自動同步資料表會隨 5 層排程持續更新，實際筆數以現場查詢與 `scripts/verify_db.php` 為準。

| 資料表 | 最終交件筆數 | 分類 | 真實度／說明 |
|---|---:|---|---|
| `ports` | 2 | 系統基礎資料 | 高雄港 `TWKHH`、基隆港 `TWKEL` |
| `berths` | 213 | 混合（真實＋內部示範） | **197 筆真實**（100783 高雄港 139、73218 基隆港 58）；**16 筆既有示範保留**（TWKHH 10、TWKEL 6）。73218 重複代碼 `西岸區#6`、`東岸區#4` 首列保留官方碼、重複列以類別後綴區隔（如 `西岸區#6（港勤碼頭）`），深度範圍字串取最小值 |
| `vessels` | 184（隨同步新增） | 混合（真實＋內部示範） | **20 筆既有示範保留**（含 10 筆無 IMO）；其餘為 TWPORT 真實船舶。99641 一次性回填比對既有 176 艘，匹配 90 艘（IMO 78、呼號 11、船名 1），僅補 `flag_country` 90 筆（原 10 → **100** 筆非空）、`imo_no` 0（維持 **132** 筆）、`call_sign` 0（維持 **169** 筆）、`vessel_type` 0（維持 **171** 筆）；同名／重複呼號保守跳過 2 艘（id 175、189），不新增船舶；`length_m`／`draft_m`／`gross_tonnage` 維持僅 10 筆既有示範值，其餘保持 NULL（不從 99641 推測）；後續 TWPORT 同步新增之船舶併入真實資料 |
| `shipping_zones` | 3 | 內部業務示範 | 示範 WGS84 範圍，待官方座標覆蓋（T7 暫未找到官方下載檔） |
| `vessel_movements` | 隨排程持續累積（真實外部資料） | **真實外部資料** | 100% TWPORT 真實動態：`TWPORT_8157`、`TWPORT_16826`、`TWPORT_16826_IN`、`TWPORT_17017`、`TWPORT_17018`（Fast／Hourly 持續同步）；`DEMO_SEED` 已於 4D 清除 |
| `weather_forecasts` | 192 | **真實外部資料** | 全數 `OPEN_METEO` 海氣象即時預報（TWKHH／TWKEL 各 96 筆） |
| `alert_rules` | 2 | 系統設定／內部業務 | 作業碼頭與非作業碼頭浪高警戒門檻 |
| `users` | 3 | 系統紀錄／帳號 | 3 組測試帳號（ADMIN／OPERATOR／VIEWER） |
| `berth_allocations` | 6 | 內部業務示範 | 保留支撐碼頭指泊與衝突檢查示範 |
| `incidents` | 5 | 內部業務示範 | 保留異常通報與首頁 KPI 示範 |
| `port_monthly_stats` | 620 | **真實外部資料** | 8365／8368／8369／8366／43488／43479（另 113 年雙港門哨回補）；2026-09、2026-10 之 8369 貨物吞吐量尚未發布（前台顯示「尚未發布」，不視為 0）。郵輪旅客人次 8366 涵蓋 2012-01～2026-10（每港 178 列），2001-01～2011-12 維持 NULL；門哨進出車輛涵蓋 TWKHH／TWKEL 2024～2025（2026 官方尚未發布）；未覆蓋任何其他統計欄位 |
| `audit_logs` | 15 | 系統紀錄 | 既有操作稽核紀錄 |
| `sync_logs` | 隨排程持續累積 | 系統紀錄 | 含 4 筆 `TEST_FAILURE:*` 階段 5A 失敗防呆實測紀錄（保留且不列入健康警示）；階段 7B-1 新增 `AUTO_MONTHLY:73218`、`TWPORT_16826_IN_LIVE`、`TWPORT_17018_LIVE`；階段 7B-2 新增 `AUTO_MONTHLY:8366`（356 筆）、`AUTO_MONTHLY:43479`（12 筆）、`BACKFILL:GATE_113`（24 筆）、`BACKFILL:99641`（90 筆）；階段 7C-1 新增 `AUTO_GIS:179037`、`AUTO_GIS:49099`；階段 7C-2 新增 `CWA_O-B0076-001`（84 站中繼資料）、`CWA_O-B0075-001`（196 筆數值實測；註記選用測站名稱與距離）；每次同步／匯入留存紀錄，失敗不覆蓋既有資料 |
| `navigation_notices` | 5,053 | **真實外部資料** | 179037 航船布告 GeoJSON（交通部航港局，來源 7,662 features，依 `feature_key` 去重後 5,053 列；Point／LineString／Polygon 及 Multi*；geometry 為 null 者保留且 `near_port='OTHER'`；`web_url`／`pdf_url` 僅允許 http(s)；`near_port` 以 Haversine 35 公里內最近港口標記 TWKHH／TWKEL／OTHER） |
| `artificial_reefs` | 88 | **真實外部資料** | 49099 人工魚礁禁漁區（農業部漁業署）；半徑浬 51 筆轉 32 邊形閉合 Polygon、四點型 10 筆完整解析 4 組 DMS 轉 Polygon（合計 61 Polygon）；半徑公尺 26 筆與其他 1 筆保守降級中心 Point（合計 27 筆降級，保留原始 `range_text`）；`near_port` 以中心點 Haversine 35 公里內最近港口標記 |
| `marine_observations` | 196（4 站 × 49 筆） | **真實外部資料** | 中央氣象署 OpenData 即時海況／潮位：`O-B0076-001` 為測站中繼資料（84 站，供站名／座標／屬性與代表測站篩選），`O-B0075-001` 為逐時數值觀測（85 站，每站 49 筆）；僅寫入高雄港（TWKHH）與基隆港（TWKEL）港心 35 公里內最近代表測站：潮位站 `C4P01` 高雄潮位站（0.38 km）、`C4B01` 基隆潮位站（2.64 km），浮標站 `COMC08` 彌陀資料浮標（20.60 km）、`OAC004` 潮境浮標（6.94 km）；`unique(dataset_id, station_id, obs_time)` 冪等 Upsert；缺測值（`None`／`-`／空字串／-99／-999）一律清洗為 `NULL`（不以 0 或 -99 入庫），前台缺測顯示「—／缺測」 |

- **T7 說明**：高雄港分道航行制及錨區配置經緯度（WGS84）目前找不到官方直接下載檔，`shipping_zones` 保留示範範圍，地圖頁明確標示「示範範圍，待官方座標覆蓋」。
- **基隆港碼頭說明**：73218 建立基隆港官方碼頭（`西岸區#N`／`東岸區#N`）後，17017／17018 之碼頭名稱（如西19、東08、西12B）以保守正規化規則（去前導零、東岸區／西岸區前綴）僅在唯一命中時填入 `berth_id`，不會比對 `KEL-01`～`KEL-06` 示範碼頭；未命中者維持 `berth_id = NULL`。
- **43488／43479 說明**：43488（基隆港）與 43479（高雄港）為民國 114 年（2025）固定年度資源，分別僅對應 `stat_year = 2025`、`TWKEL`／`TWKHH`；43479 以表頭「總計」欄動態定位並跳過年度合計列，年度加總須等於官方年度合計 `9,639,316`；新年度需確認官方資源 ID 後再更新來源設定。
- **8366 說明**：8366 為 97 欄寬表（UTF-8 BOM），以表頭欄名動態定位，僅寫入 TWKHH／TWKEL；`cruise_passengers` 口徑為「郵輪母港人次＋郵輪掛靠港人次」（去空白／逗號轉整數後相加）；來源涵蓋 2012-01～2026-10（178 個月），只更新既有月份的 `cruise_passengers`，不覆蓋 `vessel_calls`／`container_teu`／`cargo_throughput_mt`／`gate_vehicles`，2001-01～2011-12 維持 NULL；若某月無既有列則安全略過並於 `sync_logs` 註記。實測 2026-10（11510）TWKHH `634 = 634 + 0`、TWKEL `60,138 = 41,847 + 18,291`。
- **113 年雙港門哨說明**：`scripts/backfill_gate_113.php` 一次性下載民國 113 年（2024）43488（BIG5，年度合計 `914,601`）與 43479（BIG5，年度合計 `10,510,476`），以共用動態欄名門哨解析跳過年度合計列，驗證 12 個月 In+Out 加總等於 CSV 年度 Total 後，僅寫入 TWKEL／TWKHH `2024-01～2024-12` 的 `gate_vehicles`，raw 原子存為 `database/raw/43488_keelung_gate_113.csv`、`database/raw/43479_kaohsiung_gate_113.csv`，`sync_logs` 為 `BACKFILL:GATE_113`；不放入排程。
- **99641 船籍回填說明**：`scripts/backfill_vessels_99641.php` 下載交通部航港局 115 年 11 月 BIG5 CSV（raw `database/raw/99641_motcmpb_11511.csv`，支援 `--url=`／`--file=`），只更新既有 `vessels`、絕不新增列；匹配順序為有效 IMO（5～10 碼純數字，排除 `#` 假碼）→ 呼號（trim＋大寫精確）→ 船名（中文或英文精確，同名多艘保守跳過），僅回填 NULL／空字串的 `flag_country`／`imo_no`／`call_sign`／`vessel_type`；`imo_no` 需不與其他列 UNIQUE 衝突；`length_m`／`draft_m`／`gross_tonnage` 維持不動；`sync_logs` 為 `BACKFILL:99641`；不放入排程。

## 日常同步與排程

### 手動執行

```bat
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\sync_open_data.php
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\import_real_stage4c.php --mode=live --sources=8157,16826,16826_in
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\import_real_stage4c.php --mode=live --sources=17017,17018
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\import_real_stage4c.php --mode=live
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\import_real_stage4c.php --mode=local --dry-run
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\sync_monthly_open_data.php --dry-run --sources=73218
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\sync_monthly_open_data.php --dry-run --sources=8365,8368,8369,8366
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\sync_monthly_open_data.php --dry-run --sources=43488,43479,100783,73218
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\sync_gis_open_data.php --dry-run --sources=179037,49099
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\sync_gis_open_data.php --sources=179037
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\sync_gis_open_data.php --sources=49099
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\sync_cwa_observations.php --dry-run
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\sync_cwa_observations.php --dry-run --sources=O-B0076-001,O-B0075-001
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\sync_cwa_observations.php --sources=O-B0075-001
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\sync_cwa_observations.php
C:\xampp\htdocs\port-db-system\scripts\run_sync_fast.bat
C:\xampp\htdocs\port-db-system\scripts\run_sync_scheduled.bat
C:\xampp\htdocs\port-db-system\scripts\run_sync_monthly.bat
C:\xampp\htdocs\port-db-system\scripts\run_sync_annual.bat
C:\xampp\htdocs\port-db-system\scripts\run_sync_daily.bat
```

一次性手動回補（皆支援 `--dry-run`，不在 Windows 排程中；CLI 直接由 HTTP 存取回傳 403）：

```bat
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\backfill_gate_113.php --dry-run
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\backfill_gate_113.php
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\backfill_vessels_99641.php --dry-run
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\backfill_vessels_99641.php
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\backfill_vessels_99641.php --dry-run --file=C:\path\to\99641.csv
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\backfill_vessels_99641.php --dry-run --url=https://example.test/99641.csv
```

- `sync_open_data.php`：Open-Meteo 海氣象同步（直接 HTTP 存取回傳 403，僅供 CLI／後台內部呼叫）。
- `import_real_stage4c.php`：港務動態 XML 同步，支援 `--mode=local|live` 與 `--sources=8157,16826,16826_in,17017,17018` 等來源篩選；cURL 保留 SSL 憑證驗證，失敗寫入 `sync_logs` 且不覆蓋既有資料。
- `sync_monthly_open_data.php`：官方直連下載 8365／8368／8369／8366／43488／43479／100783／73218，支援 `--sources=`；暫存驗證（HTTP 200、非 HTML、編碼／欄位／資料列，43479 另驗證年度合計 9,639,316）後原子替換 raw 並冪等匯入；`--dry-run` 只驗證不覆蓋 raw、不寫 DB／`sync_logs`。
- `sync_cwa_observations.php`：中央氣象署即時海況／潮位同步（`sync_cwa_observations(PDO $pdo, bool $dryRun = false, ?array $onlySources = null): array`），CLI 支援 `--dry-run`、`--sources=O-B0076-001,O-B0075-001`（非法來源代號 exit 2 且不寫 DB）。實測 `O-B0076-001` 僅以 `fileapi` JSON 提供 84 站測站中繼資料與狀態（`StationObsTimes` 全為 null，無數值），`O-B0075-001` 以 `rest/datastore` JSON 提供 85 站逐時數值（每站 49 筆，`StationObsTime` 非時間排序）；程式以 O-B0076-001 座標篩選雙港港心 35 公里內最近代表浮標站與潮位站（註記於 `sync_logs`），僅寫入這 4 站數值至 `marine_observations`，缺測清洗為 NULL、Prepared Statement 冪等 Upsert；失敗不覆蓋既有資料、遮罩授權碼並逐來源寫入 `sync_logs`（`CWA_O-B0076-001`／`CWA_O-B0075-001`）；`--dry-run` 只驗證不寫 DB／`sync_logs`。
- `sync_gis_open_data.php`：免金鑰真實海域與礙航圖資同步，支援 `--dry-run` 與 `--sources=179037,49099`（非法來源代號 exit 2 且不寫 DB）。179037 追蹤官方 301 重導向僅允許 HTTPS（`CURLOPT_FOLLOWLOCATION`、`CURLOPT_MAXREDIRS=3`、驗證最終 effective URL 為 `https://`），下載至暫存檔驗證 HTTP 200、非 HTML／WAF、JSON 含 features 且 >0 後原子替換 `database/raw/179037_navigation_notices.geojson`，逐筆 Prepared Statement 冪等 Upsert 至 `navigation_notices`；49099 驗證 JSON 陣列 >0 後原子替換 `database/raw/49099_artificial_reefs.json`，穩健解析 DMS（全形／半形逗號、° ' " ′ ″），半徑浬（1 浬＝1852 m）產生 32 邊形閉合 Polygon、四點型完整解析 4 組 DMS 才產生 Polygon，其餘保守降級中心 Point 並記錄降級數，寫入 `artificial_reefs`。下載或驗證失敗時刪除暫存檔、保留既有 raw 與 DB、寫入 `sync_logs` FAILED（`AUTO_GIS:179037`／`AUTO_GIS:49099`），不中斷其他來源；`--dry-run` 只驗證不覆蓋 raw、不寫 DB／`sync_logs`。
- `backfill_gate_113.php`：113 年（2024）雙港門哨一次性回補（43488／43479，BIG5），僅寫 `gate_vehicles`，`--dry-run` 不覆蓋 raw／不寫 DB／`sync_logs`。
- `backfill_vessels_99641.php`：99641 船舶船籍一次性回補；預設下載官方 115 年 11 月 BIG5 CSV，或使用 `--file=`／`--url=`；只補既有 `vessels` 的 NULL／空字串欄位，絕不新增船舶列；`--dry-run` 不覆蓋 raw／不寫 DB／`sync_logs`。
- 所有 `scripts/*.php` 直接由 HTTP 存取一律回傳 403。
- 後台「匯入與同步」頁提供**自動同步健康狀態總覽**（18 項核心來源，依 Fast／Hourly／Monthly／Annual／Daily 五層顯示，排除 `TEST_FAILURE:*`）與一鍵同步按鈕（含 `action=sync_gis` 海域與礙航圖資同步、`action=sync_cwa` 中央氣象署即時海況／潮位同步，皆驗證 CSRF）。

### 最終五層排程架構（階段 7C-2 完成，7C-3 沿用）

| 層級／排程 | 資料來源 | 官方標示頻率 | 階段 5／6／7 實測結果 | 排程時間與錯開設計 | 健康警示閾值 | 批次檔／日誌／Lock |
|---|---|---|---|---|---|---|
| **Fast**（每 15 分鐘） | 8157 高雄港進港預報、16826 高雄港近 24h 實際出港、16826_in 高雄港近 24h 實際進港／移泊（type=6） | 每 10 分 | 16826_in 含進港與移泊；10 分鐘輪詢期間確有變動：8157 移除 3 筆、16826 移除 1 筆；官方頁面無最後更新時間欄位，直連無 Last-Modified／ETag／Age | 每 15 分鐘，於 :00／:15／:30／:45 執行 | 距最後 SUCCESS 超過 **45 分鐘** → 黃「待更新」；否則綠「正常」 | `scripts\run_sync_fast.bat`／`logs\sync_fast.log`／`logs\sync_fast.lock` |
| **Hourly**（每 1 小時） | 17017 基隆港近 24h 實際出港、17018 基隆港進港預報（type=6）、Open-Meteo 海氣象、中央氣象署即時海況／潮位（O-B0076-001 測站中繼資料、O-B0075-001 數值實測，批次檔 Step 3） | 17017／17018 不定期更新；Open-Meteo 逐小時預報；CWA 逐小時觀測 | 17017 約 36 分鐘內未變動；17018 為進港預報次序（進港／移泊）；Open-Meteo 10 分鐘 3 輪 `hourly` 數值完全相同（僅 `generationtime_ms` 不同）；CWA `O-B0075-001` 每站 49 筆逐時資料（非時間排序），雙港 4 代表測站共 196 列 | 每小時固定於 **:07** 執行（避開 Fast 的 :00／:15／:30／:45）；同一次批次依序執行 Open-Meteo、17017／17018、CWA 三步驟，單一來源失敗不遮蓋其他步驟結果 | 距最後 SUCCESS 超過 **3 小時** → 黃「待更新」；否則綠「正常」 | `scripts\run_sync_scheduled.bat`／`logs\sync_scheduled.log`／`logs\sync_scheduled.lock` |
| **Monthly**（每月 1、15 日 03:30） | 8365 進出港船舶艘次／噸位、8368 貨櫃裝卸量 TEU、8369 貨物吞吐量、8366 郵輪旅客人次 | 每 1 月 | 階段 7B-2 實測：8366 更新 356 筆（178 個月 × 2 港，2012-01～2026-10，2001～2011 維持 NULL）、僅更新既有 `cruise_passengers` 不覆蓋其他欄位；8365／8368／8369 歷史同步皆冪等 | 每月 **1 日與 15 日 03:30**（半個月檢查一次） | 距最後 SUCCESS 超過 **20 天** → 「建議更新」；否則綠「正常」 | `scripts\run_sync_monthly.bat`（8365／8368／8369／8366）／`logs\sync_monthly.log`／`logs\sync_monthly.lock` |
| **Annual**（每季 1 日 04:00） | Step 1：43488 基隆港門哨、43479 高雄港門哨、100783 高雄港碼頭設施、73218 基隆港碼頭設施；Step 2：49099 人工魚礁禁漁區 | 每 1 年（73218 不定期；49099 不定期） | 43488／43479 為 114 年固定年度資源（各 12 筆；43479 年度合計 9,639,316 校驗通過）；100783 為 139 筆真實碼頭；73218 為 58 筆基隆港碼頭（重複碼以類別後綴區隔），重複同步冪等且保留 16 筆示範；49099 為 88 筆人工魚礁禁漁區（61 Polygon＋27 降級 Point） | 每年 **1、4、7、10 月 1 日 04:00**（每季檢查一次） | 距最後 SUCCESS 超過 **110 天** → 「建議更新」；否則綠「正常」 | `scripts\run_sync_annual.bat`（Step 1：43488／43479／100783／73218；Step 2：49099）／`logs\sync_annual.log`／`logs\sync_annual.lock` |
| **Daily**（每日 04:15） | 179037 航船布告 GeoJSON（交通部航港局） | 不定期更新 | 來源 7,662 features、依 `feature_key` 去重後 5,053 列（Point 3,4xx／LineString／Polygon／null 保留）；官方 301 重導向僅允許 HTTPS；約 9.6 MB、逾時 90 秒 | 每日 **04:15**（錯開 Monthly 03:30 與 Annual 04:00） | 距最後 SUCCESS 超過 **36 小時** → 黃「待更新」；否則綠「正常」 | `scripts\run_sync_daily.bat`（179037）／`logs\sync_daily.log`／`logs\sync_daily.lock` |

- 五支批次檔皆以完整路徑 `C:\xampp\php\php.exe` 執行、切換工作目錄至專案根目錄、各自使用獨立 `logs\*.lock` 防重入與獨立日誌，結束時刪除 lock 並記錄 exit code；Annual 任一步驟非 0 會記錄並正確回傳 exit code。
- **錯開設計**：Fast 於整刻鐘執行，Hourly 錯開至 :07；Monthly（03:30）、Annual（04:00）與 Daily（04:15）亦彼此錯開，避免同時抓取與 lock 競爭。
- **異常斷電殘留 `.lock` 排解**：若突發斷電或程序異常終止導致排程持續略過，先確認沒有同步程序執行中，再刪除 `logs\*.lock`，下次排程即可恢復。
- **MariaDB 提醒**：排程執行前需確保 XAMPP MariaDB 服務正在執行；若資料庫未啟動，同步會失敗並寫入 `sync_logs`，不會覆蓋既有資料。
- **`TEST_FAILURE:*` 說明**：`sync_logs` 中的 `TEST_FAILURE:404`、`TEST_FAILURE:CONN`、`TEST_FAILURE:HTML`、`TEST_FAILURE:HTML200` 為階段 5A 失敗防呆實測紀錄，保留作為驗證；健康狀態總覽與警示會明確排除，不列入誤判。
- **43488／43479 固定年度資源提醒**：114 年（2025）資源僅涵蓋 2025 年；新年度需先確認官方資源 ID，再更新來源設定。
- **一次性手動回補（不在排程）**：113 年（2024）雙港門哨（`scripts/backfill_gate_113.php`）與 99641 船舶船籍（`scripts/backfill_vessels_99641.php`）僅供人工執行，均未納入 5 個 Windows 工作排程；`--dry-run` 只驗證、不覆蓋 raw、不寫 DB／`sync_logs`。
- **18 張健康卡片**：Fast 3 張（8157、16826、16826_in）＋ Hourly 5 張（17017、17018、Open-Meteo、CWA 海象浮標 O-B0076-001、CWA 潮位站 O-B0075-001）＋ Monthly 4 張（8365、8368、8369、8366）＋ Annual 5 張（43488、43479、100783、73218、49099）＋ Daily 1 張（179037）；43479 卡片註記「114 年／2025 固定年度資源，新年度需確認官方資源 ID」；179037 逾 36 小時顯示「待更新」、49099 逾 110 天顯示「建議更新」；CWA 兩張卡片逾 3 小時未成功顯示「待更新」。
- **真實海域圖資與海氣象實測說明**：`navigation_notices`（179037）與 `artificial_reefs`（49099）為官方 OpenData 同步之真實圖資，前台 `public/map.php` 透過唯讀端點 `public/api_gis.php` 動態載入（不將全部筆數內嵌 HTML）；`shipping_zones` 3 筆仍為示範範圍，圖例標示「示範航區範圍（待官方港區 TSS／錨區圖資）」。中央氣象署即時海況／潮位已於階段 7C-2 併入 Hourly 串接（O-B0076-001／O-B0075-001），前台首頁與統計頁新增「中央氣象署即時海況／潮位實測」對照區塊（與同時段 Open-Meteo 預報差異，缺測顯示「—／缺測」）；階段 7C-3 已完成 `public/api_live.php` 唯讀即時端點，並於首頁與船舶動態頁啟用每 60 秒免 F5 自動刷新（分頁隱藏暫停、in-flight guard、XSS 安全 DOM 更新）。
- **最終交件總結（階段 7C-3）**：**16 張資料表**（全部 InnoDB／utf8mb4_unicode_ci）、**3 個 VIEW**、**4 個 TRIGGER**、**18 張健康卡片**（排除 `TEST_FAILURE:*`）、**5 層 Windows 工作排程**（Fast／Hourly／Monthly／Annual／Daily；Hourly 已含 Open-Meteo／17017／17018／CWA 兩來源）全部運作正常；前台首頁、船舶動態、統計、地圖頁面均可正常瀏覽，`scripts/verify_db.php` 全數通過。
- **中央氣象署 API 實測備註（2026-12-25）**：`O-B0076-001` 以 `https://opendata.cwa.gov.tw/fileapi/v1/opendataapi/O-B0076-001?downloadType=WEB&format=JSON`＋`Authorization` 標頭取得（追蹤官方 302 重導向至 S3，僅允許 HTTPS），內容為 84 站測站中繼資料（站名、經緯度、StationAttribute），`StationObsTimes` 全為 null、無數值；`O-B0075-001` 以 `https://opendata.cwa.gov.tw/api/v1/rest/datastore/O-B0075-001?format=JSON`＋`Authorization` 標頭取得，含 85 站逐時數值（每站 49 筆），`StationObsTime` 陣列非時間排序，程式解析後依時間排序並冪等寫入。缺測格式實測包含字串 `"None"`、`"-"`、欄位不存在及數值 -99／-999，一律清洗為 NULL；例如 `OAC004` 最新時段 2026-12-25 20:00 全數缺測、19:00 仍有浪高 3.0 m，前台會標示「最新時段全數缺測，改顯示最近有效觀測」。

### 實測技術備註

- **無法條件式下載**：官方直連端點皆無 `Last-Modified`、`ETag`、`Age`；港務 XML 為 `Cache-Control: private,no-cache`，月報／碼頭 CSV 為 `no-store`，因此無法用條件式請求節省流量，須實際下載後以暫存驗證、原子替換與冪等 Upsert 更新。
- **Content-Type 誤植**：港務 XML 回應的 `Content-Type` 為官方誤拼的 `application/unkown`，程式不依賴 Content-Type 判斷，而是以實際內容解析與檢查。
- **WAF 與攔截防護**：官方 WAF 曾將 `HTTP_CONNECTION:keep-alive` 誤判為 SQL Injection 攻擊；港務 XML 抓取已改送 `Connection: close` 並設定 `CURLOPT_FORBID_REUSE => true`，同時加入 HTML／WAF 字樣攔截偵測（含「疑似有SQL Injection」或去空白開頭為 `<!doctype html`／`<html`），偵測到時記錄 `sync_logs FAILED`，保留既有資料且不中斷其他來源。

### Windows 工作排程器（PowerShell）

階段 6B 已於本機註冊 4 個任務，階段 7C-1 新增第 5 個任務 `PortDbSystem_Sync_Daily`：`PortDbSystem_Sync_Fast`、`PortDbSystem_Sync_Hourly`、`PortDbSystem_Sync_Monthly`、`PortDbSystem_Sync_Annual`、`PortDbSystem_Sync_Daily`（皆 `StartWhenAvailable=True`、`WorkingDirectory=C:\xampp\htdocs\port-db-system`、允許電池執行）。若需在其他環境重建或調整，請以**系統管理員身分 PowerShell** 執行：

```powershell
# 建立：Fast（每 15 分鐘，起始時間取下一個 :00 / :15 / :30 / :45）
$now = Get-Date
$minutesToNextQuarter = 15 - ($now.Minute % 15)
$fastStart = $now.AddMinutes($minutesToNextQuarter).AddSeconds(-$now.Second).AddMilliseconds(-$now.Millisecond)
$fastAction = New-ScheduledTaskAction -Execute "C:\xampp\htdocs\port-db-system\scripts\run_sync_fast.bat" -WorkingDirectory "C:\xampp\htdocs\port-db-system"
$fastTrigger = New-ScheduledTaskTrigger -Once -At $fastStart -RepetitionInterval (New-TimeSpan -Minutes 15) -RepetitionDuration (New-TimeSpan -Days 3650)
$fastSettings = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
Register-ScheduledTask -TaskName "PortDbSystem_Sync_Fast" -Action $fastAction -Trigger $fastTrigger -Settings $fastSettings -Description "港灣資料庫快速同步（8157／16826，每 15 分鐘）" -Force

# 建立：Hourly（每小時，起始時間錯開至下一個 :07）
$hourlyStart = $now.Date.AddHours($now.Hour).AddMinutes(7)
if ($hourlyStart -le $now) { $hourlyStart = $hourlyStart.AddHours(1) }
$hourlyAction = New-ScheduledTaskAction -Execute "C:\xampp\htdocs\port-db-system\scripts\run_sync_scheduled.bat" -WorkingDirectory "C:\xampp\htdocs\port-db-system"
$hourlyTrigger = New-ScheduledTaskTrigger -Once -At $hourlyStart -RepetitionInterval (New-TimeSpan -Hours 1) -RepetitionDuration (New-TimeSpan -Days 3650)
$hourlySettings = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
Register-ScheduledTask -TaskName "PortDbSystem_Sync_Hourly" -Action $hourlyAction -Trigger $hourlyTrigger -Settings $hourlySettings -Description "港灣資料庫每小時同步（Open-Meteo＋17017／17018＋CWA 即時海況／潮位）" -Force

# 建立：Monthly（每月 1、15 日 03:30）
# 註：本機環境不支援 schtasks /D 1,15（會回報 Invalid value for /D option）。
#     因此先以 /D 1 建立，匯出 XML 後加入 <Day>15</Day>，再以 Register-ScheduledTask -Xml 註冊。
schtasks /Create /TN "PortDbSystem_Sync_Monthly" /TR "C:\xampp\htdocs\port-db-system\scripts\run_sync_monthly.bat" /SC MONTHLY /D 1 /ST 03:30 /F
$monthlyXml = Export-ScheduledTask -TaskName "PortDbSystem_Sync_Monthly"
$monthlyXml = [regex]::Replace($monthlyXml, '(<DaysOfMonth>\s*<Day>1</Day>)(\s*</DaysOfMonth>)', '$1<Day>15</Day>$2')
if ($monthlyXml -notmatch '<Day>15</Day>') { throw '無法在 Monthly 觸發程序加入 15 日' }
Register-ScheduledTask -TaskName "PortDbSystem_Sync_Monthly" -Xml $monthlyXml -Force
$monthlyAction = New-ScheduledTaskAction -Execute "C:\xampp\htdocs\port-db-system\scripts\run_sync_monthly.bat" -WorkingDirectory "C:\xampp\htdocs\port-db-system"
$monthlySettings = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
Set-ScheduledTask -TaskName "PortDbSystem_Sync_Monthly" -Action $monthlyAction -Settings $monthlySettings

# 建立：Annual（每年 1、4、7、10 月 1 日 04:00）
schtasks /Create /TN "PortDbSystem_Sync_Annual" /TR "C:\xampp\htdocs\port-db-system\scripts\run_sync_annual.bat" /SC MONTHLY /M JAN,APR,JUL,OCT /D 1 /ST 04:00 /F
$annualAction = New-ScheduledTaskAction -Execute "C:\xampp\htdocs\port-db-system\scripts\run_sync_annual.bat" -WorkingDirectory "C:\xampp\htdocs\port-db-system"
$annualSettings = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
Set-ScheduledTask -TaskName "PortDbSystem_Sync_Annual" -Action $annualAction -Settings $annualSettings

# 建立：Daily（每日 04:15，179037 航船布告）
$dailyAction = New-ScheduledTaskAction -Execute "C:\xampp\htdocs\port-db-system\scripts\run_sync_daily.bat" -WorkingDirectory "C:\xampp\htdocs\port-db-system"
$dailyTrigger = New-ScheduledTaskTrigger -Daily -At 04:15
$dailySettings = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
Register-ScheduledTask -TaskName "PortDbSystem_Sync_Daily" -Action $dailyAction -Trigger $dailyTrigger -Settings $dailySettings -Description "港灣資料庫每日海域圖資同步（179037 航船布告，每日 04:15）" -Force

# 查詢
Get-ScheduledTask -TaskName "PortDbSystem_*" | ForEach-Object {
  $info = $_ | Get-ScheduledTaskInfo
  [pscustomobject]@{
    TaskName = $_.TaskName
    State = $_.State
    NextRunTime = $info.NextRunTime
    LastTaskResult = $info.LastTaskResult
    Execute = $_.Actions.Execute
    WorkingDirectory = $_.Actions.WorkingDirectory
    StartWhenAvailable = $_.Settings.StartWhenAvailable
    Triggers = ($_.Triggers | ForEach-Object { $_.CimClass.CimClassName + ' | ' + $_.StartBoundary + ' | Repetition=' + $_.Repetition.Interval + '/' + $_.Repetition.Duration }) -join ' ; '
  }
} | Format-List
Get-ScheduledTaskInfo -TaskName "PortDbSystem_Sync_Fast"
Get-ScheduledTaskInfo -TaskName "PortDbSystem_Sync_Hourly"
Get-ScheduledTaskInfo -TaskName "PortDbSystem_Sync_Monthly"
Get-ScheduledTaskInfo -TaskName "PortDbSystem_Sync_Annual"
Get-ScheduledTaskInfo -TaskName "PortDbSystem_Sync_Daily"
(Get-ScheduledTask -TaskName "PortDbSystem_Sync_Fast").Triggers | Format-List *
(Get-ScheduledTask -TaskName "PortDbSystem_Sync_Hourly").Triggers | Format-List *
(Get-ScheduledTask -TaskName "PortDbSystem_Sync_Monthly").Triggers | Format-List *
(Get-ScheduledTask -TaskName "PortDbSystem_Sync_Annual").Triggers | Format-List *
(Get-ScheduledTask -TaskName "PortDbSystem_Sync_Daily").Triggers | Format-List *

# 立即測試（手動觸發一次；Monthly／Annual／Daily 會實際呼叫官方端點）
Start-ScheduledTask -TaskName "PortDbSystem_Sync_Fast"
Start-ScheduledTask -TaskName "PortDbSystem_Sync_Hourly"
Start-ScheduledTask -TaskName "PortDbSystem_Sync_Monthly"
Start-ScheduledTask -TaskName "PortDbSystem_Sync_Annual"
Start-ScheduledTask -TaskName "PortDbSystem_Sync_Daily"
Start-Sleep -Seconds 10
Get-ScheduledTaskInfo -TaskName "PortDbSystem_Sync_Fast"
Get-ScheduledTaskInfo -TaskName "PortDbSystem_Sync_Hourly"
Get-ScheduledTaskInfo -TaskName "PortDbSystem_Sync_Monthly"
Get-ScheduledTaskInfo -TaskName "PortDbSystem_Sync_Annual"
Get-ScheduledTaskInfo -TaskName "PortDbSystem_Sync_Daily"

# 移除
Unregister-ScheduledTask -TaskName "PortDbSystem_Sync_Fast" -Confirm:$false
Unregister-ScheduledTask -TaskName "PortDbSystem_Sync_Hourly" -Confirm:$false
Unregister-ScheduledTask -TaskName "PortDbSystem_Sync_Monthly" -Confirm:$false
Unregister-ScheduledTask -TaskName "PortDbSystem_Sync_Annual" -Confirm:$false
Unregister-ScheduledTask -TaskName "PortDbSystem_Sync_Daily" -Confirm:$false
```

> `StartWhenAvailable` 可在電腦休眠／關機錯過排程後，於下次可用時補跑。Fast 固定於整刻鐘、Hourly 固定於 :07，Monthly 03:30、Annual 04:00、Daily 04:15 彼此錯開避免同時執行；若需在未登入時執行，請以系統管理員設定執行帳號與密碼，或改用服務帳號。

## 備份與還原

### 匯出最終快照／備份

```bat
cmd /c "C:\xampp\mysql\bin\mysqldump.exe -u root --default-character-set=utf8mb4 --single-transaction --triggers --routines port_db > C:\xampp\htdocs\port-db-system\database\port_db_latest.sql"
```

- 階段 7C-3 已產出最終快照 `database/port_db_latest.sql`（含 16 張資料表、3 個 VIEW、4 個 TRIGGER、全部資料與最終狀態）；`database/port_db_*.sql` 均屬大型本機備份／快照，已由 `.gitignore` 排除，不可加入版本控制。
- 各階段前置備份（`port_db_before_stage4b2.sql`、`port_db_before_stage4c.sql`、`port_db_before_stage4d.sql`、`port_db_before_stage5.sql`、`port_db_before_stage6.sql`、`port_db_before_stage7b.sql`、`port_db_before_stage7b2.sql`、`port_db_before_stage7c1.sql`、`port_db_before_stage7c2.sql`、`port_db_before_realdata.sql`、`port_db_final_realdata.sql` 等）皆保留於 `database/`，不進版控、不刪除。

### 還原最終快照（請先確認目標資料庫可覆蓋並停止排程）

```bat
cmd /c "C:\xampp\mysql\bin\mysql.exe -u root --default-character-set=utf8mb4 port_db < C:\xampp\htdocs\port-db-system\database\port_db_latest.sql"
```

### 全新環境初始化順序（僅供空資料庫；會重建結構）

```bat
cmd /c "C:\xampp\mysql\bin\mysql.exe -u root --default-character-set=utf8mb4 < C:\xampp\htdocs\port-db-system\database\schema.sql"
cmd /c "C:\xampp\mysql\bin\mysql.exe -u root --default-character-set=utf8mb4 port_db < C:\xampp\htdocs\port-db-system\database\migration_stage7c1_gis.sql"
cmd /c "C:\xampp\mysql\bin\mysql.exe -u root --default-character-set=utf8mb4 port_db < C:\xampp\htdocs\port-db-system\database\migration_stage7c2_cwa.sql"
```

- 還原既有環境優先使用 `port_db_latest.sql`（或各階段備份）；`schema.sql` 僅供全新初始化，內含 `DROP TABLE`／`DROP VIEW`，**絕對不可在既有正式資料庫重跑**。
- 若僅需從 13 表初始結構升級至最終 16 表：依序匯入 `migration_stage7c1_gis.sql`（新增 `navigation_notices`、`artificial_reefs`）→ `migration_stage7c2_cwa.sql`（新增 `marine_observations`）；兩檔皆只增不改、使用 `CREATE TABLE IF NOT EXISTS`、可重複執行，且受版本控制追蹤。
- 匯入後請執行 `scripts/verify_db.php` 驗證 16 張資料表（InnoDB／utf8mb4_unicode_ci）、3 個 VIEW、4 個 TRIGGER 全部通過。

### 重要警示

1. **切勿重跑 `database/schema.sql`**：該檔含 `DROP TABLE`，僅供首次初始化，重跑會清空既有資料與稽核紀錄。
2. **切勿在真實資料庫上執行 `scripts/seed_demo.php`**：會重寫／覆蓋示範資料與帳號設定，造成真實資料混入或遺失；僅供全新示範環境初始化。
3. 備份檔與最終快照 `database/port_db_*.sql` 已由 `.gitignore` 排除，不可提交版控；`config/config.local.php`、`logs/`、`database/raw/`、`*.lock`、`*.tmp_*` 同樣不進版控。
4. 還原前請先停止相關同步／排程（5 個 `PortDbSystem_Sync_*` 工作），並保留還原前最新備份。

## 驗證指令

```bat
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\verify_db.php
```

- HTTP 快速檢查（唯讀）：`public/api_live.php`（含 `?port=ALL`、`?port=TWKHH&limit=10`、非法參數 400）、`public/index.php`、`public/movements.php`、`public/analytics.php`、`public/map.php`、`admin/import_sync.php`（ADMIN 200／VIEWER 403、18 張健康卡片）、`scripts/*.php`（直接存取 403）。
- 語法檢查：`C:\xampp\php\php.exe -d error_reporting=E_ALL -l <檔案>`（零語法錯誤與棄用警告）。
