# 臺灣商港資料庫與管理系統

本專案為**純資料庫系統**（原生 PHP + MariaDB，無 AI／LLM、無 Composer／Node 套件），階段 8 已擴充為**動態 9 港**（高雄港、基隆港、臺北港、臺中港、花蓮港、蘇澳港、安平港、布袋港、澎湖港（馬公）），港口白名單統一由 `includes/port_registry.php` 讀取 `ports` 表。整合港務 OpenData（既有 8157／16826／16826_in／17017／17018 船舶動態＋7 港 tpnet type=5／6／7 進港預報／進港實際／出港實際、8365／8368／8369／8366 月營運統計、43488／43479 既有雙港與 43480／43489／43490／157870 門哨進出車輛年報、100783／73218 既有雙港與 8133／67140 碼頭設施）、免金鑰真實海域與礙航圖資（179037 航船布告 GeoJSON、49099 人工魚礁禁漁區）、依交通部航港局 PDF 公告建立之 7 大國際商港官方水域界線 GeoJSON（階段 8E，WGS84；國內商港布袋／澎湖未列入公告）、9 港 Open-Meteo 海氣象預報與 9 港 18 主站＋4 備援浮標站（共 22 站）中央氣象署即時海況／潮位觀測（O-B0076-001 測站中繼資料、O-B0075-001 數值實測；主站優先、必要時明示備援測站），並以 99641（交通部航港局船舶動態）一次性回補既有船舶船籍欄位；提供前台資料查詢、圖表、地圖、每 60 秒免 F5 自動刷新（唯讀端點 `public/api_live.php`，含 9 港 `ports_summary`）與後台維運管理（21 張健康卡片＋9 港 × 外部資料來源登錄矩陣）。

## 實機畫面預覽

<table>
  <tr>
    <td width="50%" align="center">
      <img src="docs/images/01-login.jpg" alt="系統登入頁" /><br />
      <sub><b>系統登入頁</b> — 港口插畫背景與磨砂玻璃卡片</sub>
    </td>
    <td width="50%" align="center">
      <img src="docs/images/02-home-overview.jpg" alt="首頁 9 港總覽" /><br />
      <sub><b>首頁總覽</b> — 9 座商港切換與即時 KPI</sub>
    </td>
  </tr>
  <tr>
    <td width="50%" align="center">
      <img src="docs/images/03-map-gis.jpg" alt="GIS 航道與水域地圖" /><br />
      <sub><b>GIS 地圖</b> — 7 港官方水域界線與碼頭圖層</sub>
    </td>
    <td width="50%" align="center">
      <img src="docs/images/04-analytics.jpg" alt="營運統計分析" /><br />
      <sub><b>營運分析</b> — 2001-01～2026-11 月營運趨勢圖</sub>
    </td>
  </tr>
  <tr>
    <td width="50%" align="center">
      <img src="docs/images/05-admin-health.jpg" alt="後台排程健康監控" /><br />
      <sub><b>排程健康卡</b> — 5 層自動化排程 21/21 綠卡</sub>
    </td>
    <td width="50%" align="center">
      <img src="docs/images/06-admin-audit.jpg" alt="不可變稽核日誌" /><br />
      <sub><b>稽核紀錄</b> — MariaDB Trigger 不可變異動日誌</sub>
    </td>
  </tr>
</table>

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
│  ├─ port_registry.php        # 9 港白名單與共用查詢（動態 port_code 驗證來源）
│  ├─ marine_helpers.php       # 中央氣象署 9 港 18 主站＋4 備援站實測與 Open-Meteo 預報對照共用函式
│  └─ admin_helpers.php、admin_nav.php
├─ public/
│  ├─ index.php、movements.php、analytics.php、map.php、login.php、logout.php
│  ├─ api_gis.php              # 唯讀海域／礙航／官方港界 GeoJSON 端點
│  └─ api_live.php             # 唯讀即時資料 JSON 端點（階段 7C-3）
├─ admin/
│  ├─ index.php、import_sync.php、vessels.php、berths.php、allocations.php
│  └─ incidents.php、rules.php、audit_logs.php
├─ database/
│  ├─ schema.sql               # 首次初始化用（含 DROP TABLE，切勿重跑覆蓋資料）
│  ├─ migration_stage7c1_gis.sql    # 7C-1 只增不改遷移（導航布告／人工魚礁）
│  ├─ migration_stage7c2_cwa.sql    # 7C-2 只增不改遷移（marine_observations）
│  ├─ migration_stage8b_multiport.sql        # 8B 只增不改遷移（port_cwa_stations／port_data_sources 等）
│  ├─ migration_stage8c1_enable_sources.sql  # 8C-1 只增不改遷移（新港來源啟用）
│  ├─ migration_stage8d_data_polish.sql      # 8D 冪等資料更新（4 備援浮標站、161494 空 placeholder；零 DDL）
│  ├─ official_port_boundaries.geojson       # 8E 官方 7 大國際商港水域界線（WGS84，FeatureCollection；受版控）
│  ├─ cleanup_stage8f_real_data.sql          # 8F 一次性淨化腳本（清除 5 組示範資料＋WMO 浪高分級；切勿對已有真實業務資料重跑）
│  ├─ port_db_latest.sql       # 目前 18 表最新快照（大檔，已 gitignore；舊 16 表階段 7C-3 另存 port_db_stage7c3_16tables.sql）
│  ├─ port_db_before_*.sql     # 各階段前置備份（含 stage8b／stage8c1／stage8c2／stage8d／stage8e，已 gitignore）
│  └─ raw/                     # 外部原始檔（已 gitignore，僅 .gitkeep 追蹤）
├─ scripts/
│  ├─ run_sync_fast.bat、run_sync_scheduled.bat、run_sync_monthly.bat、run_sync_annual.bat、run_sync_daily.bat
│  ├─ sync_open_data.php、sync_monthly_open_data.php、sync_gis_open_data.php、sync_cwa_observations.php
│  ├─ import_real_stage4b.php、import_real_stage4c.php
│  ├─ backfill_gate_113.php、backfill_vessels_99641.php、recompute_gis_near_port.php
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
| `admin` | （已自版控與 `scripts/seed_demo.php` 移除；seed 需環境變數） | `ADMIN` | 系統管理員，可管理帳號與全部後台功能 |
| `operator` | （已自版控與 `scripts/seed_demo.php` 移除；seed 需環境變數） | `OPERATOR` | 港灣營運人員，可操作指泊、異常與同步匯入 |
| `viewer` | （已自版控與 `scripts/seed_demo.php` 移除；seed 需環境變數） | `VIEWER` | 資料檢視者，僅檢視後台資訊 |

> 密碼皆以 `password_hash()` 雜湊儲存；上述為測試帳號，正式環境請更換。
>
> 預設密碼已自版控與 `scripts/seed_demo.php` 移除；若需執行 `scripts/seed_demo.php` 初始化示範帳號，須先設定環境變數 `PORT_DB_DEMO_ADMIN_PASS`、`PORT_DB_DEMO_OPERATOR_PASS`、`PORT_DB_DEMO_VIEWER_PASS`，任一未設定或為空時腳本會列出缺少的環境變數名稱並以非零結束碼退出（不提供預設密碼，也不回填任何預設值）。

## 資料更新分類

| 分類 | 資料表 | 說明 |
|---|---|---|
| **全自動更新資料表** | `weather_forecasts`、`vessel_movements`、`vessels`、`port_monthly_stats`、`berths`（官方碼頭）、`navigation_notices`、`artificial_reefs`、`marine_observations` | 由 5 層排程或後台一鍵同步自動下載、驗證並冪等寫入；`port_monthly_stats` 另含 8366 郵輪旅客人次與 43479 高雄港門哨（114 年固定年度）；113 年雙港門哨與 99641 船舶船籍為一次性手動回補 CLI（不在排程）；`berths` 更新 100783 高雄港 139 筆、73218 基隆港 58 筆、8133 臺中港 86 筆、67140 花蓮港 25 筆官方碼頭（階段 8F 已清除 16 筆示範碼頭）；`navigation_notices` 為 179037 航船布告 GeoJSON（Daily 每日 04:15）、`artificial_reefs` 為 49099 人工魚礁禁漁區（Annual Step 2 每季 1 日 04:00）；`marine_observations` 為中央氣象署即時海況／潮位（併入 Hourly 每小時 :07 Step 3，O-B0076-001 測站中繼資料＋O-B0075-001 代表測站數值實測） |
| **系統自動紀錄** | `audit_logs`、`sync_logs` | 由資料庫 TRIGGER 與各同步／匯入流程自動寫入；失敗紀錄保留且不覆蓋既有資料 |
| **系統設定／尚無公開源** | `ports`、`shipping_zones`、`berth_allocations`、`incidents`、`alert_rules`、`users` | `ports` 系統基礎資料、`users` 測試帳號、`alert_rules` WMO Sea State Code 浪高分級設定；`shipping_zones`／`berth_allocations`／`incidents` 已於階段 8F 清除示範資料，目前無對應公開自動下載源，空資料不臆造 |

## 9 港登錄、代碼對照與資料覆蓋（階段 8 動態多港）

`ports` 表為唯一港口白名單來源（`includes/port_registry.php` 提供 `get_all_ports()`、`get_port_by_code()`、`get_valid_port_codes()`、`is_valid_port_code()`、`get_port_cwa_stations()`、`get_port_data_sources()`）；所有動態 `port_code` 皆先經白名單驗證，`public/api_live.php`、`public/api_gis.php` 與後台頁面不再硬寫雙港。

> **月營運統計區間**：2001-01～2026-11（7 港各 311 列，合計 2,177 列；期間無中間缺月。若計至 2026-12 為 312 個月，但 2026-12 尚未發布／目前 0 列，故現為 311 列）。

| 排序 | port_code | 港口名稱 | tpnet_code | 分類 | 月營運統計（has_monthly_stats） | 碼頭數 | Open-Meteo 預報 | 中央氣象署代表測站 |
|---:|---|---|---|---|---|---:|---|---|
| 1 | `TWKHH` | 高雄港 | `KHH` | INTERNATIONAL | 有（311 列，月營運統計區間 2001-01～2026-11） | 139 | 有 | BUOY＋TIDE |
| 2 | `TWKEL` | 基隆港 | `KEL` | INTERNATIONAL | 有（311 列） | 58 | 有 | BUOY＋TIDE |
| 3 | `TWTPE` | 臺北港 | `TPE` | INTERNATIONAL | 有（311 列） | 0 | 有 | BUOY＋TIDE |
| 4 | `TWTXG` | 臺中港 | `TXG` | INTERNATIONAL | 有（311 列） | 86 | 有 | BUOY＋TIDE |
| 5 | `TWHUN` | 花蓮港 | `HUN` | INTERNATIONAL | 有（311 列） | 25 | 有 | BUOY＋TIDE |
| 6 | `TWSUO` | 蘇澳港 | `SUO` | INTERNATIONAL | 有（311 列） | 0 | 有 | BUOY＋TIDE |
| 7 | `TWAPG` | 安平港 | `APG` | INTERNATIONAL | 有（311 列） | 0 | 有 | BUOY＋TIDE |
| 8 | `TWBDA` | 布袋港 | `PUT` | DOMESTIC | 無（UNAVAILABLE，不臆造） | 0 | 有 | BUOY＋TIDE |
| 9 | `TWMZG` | 澎湖港（馬公） | `MZG` | DOMESTIC | 無（UNAVAILABLE，不臆造） | 0 | 有 | BUOY＋TIDE |

> 注意：**UN/LOCODE 與 tpnet key 不同**——布袋港 `TWBDA` 對應 tpnet `PUT`，其餘 7 港 tpnet key 為代碼後三碼（`APG`／`MZG`／`HUN`／`SUO`／`TPE`／`TXG`）；高雄／基隆沿用既有 8157／16826／16826_in／17017／17018 來源。

### 9 港 × 資料覆蓋誠實矩陣（實測）

| 資料類別 | TWKHH | TWKEL | TWTPE | TWTXG | TWHUN | TWSUO | TWAPG | TWBDA | TWMZG |
|---|---|---|---|---|---|---|---|---|---|
| 月報（`port_monthly_stats`） | 有 | 有 | 有 | 有 | 有 | 有 | 有 | **無** | **無** |
| 郵輪旅客（8366） | 2012-01～2026-11（2001～2011 為 NULL） | 同左 | 同左 | 同左 | 同左 | 同左 | 同左 | 無 | 無 |
| 門哨車輛 | 2024～2025 | 2024～2025 | 2025 | 2025 | 2025 為 **0** | **NULL** | 2025 | 無 | 無 |
| 碼頭設施（`berths`） | 139 | 58 | 0 | 86 | 25 | 0 | 0 | 0 | 0 |
| Open-Meteo 預報 | 有 | 有 | 有 | 有 | 有 | 有 | 有 | 有 | 有 |
| CWA 即時海況／潮位（22 站＝9 港 × BUOY＋TIDE＋4 備援 BUOY） | 有 | 有 | 有 | 有（主站 `C6F01`；備援 `46757B` 新竹資料浮標 62.19 km） | 有 | 有（主站 `46706A`；備援 `OAC005` 蜜月灣浮標 39.98 km） | 有（浮標站亦含潮位欄位，原樣保留） | 主站 `WRA005` 全缺測（清洗為 NULL）；備援 `46778A` 七股資料浮標 35.44 km；潮位站有值 | 有（主站 `46735A`；備援 `C6W10` 七美資料浮標 42.45 km） |
| tpnet T5／T6／T7 資料源 | 既有 8157／16826／16826_in | 既有 17017／17018 | T5／T6／T7 | T5／T6／T7（另有 LOCAL） | T5／T7（T6 為空 placeholder） | T5（T6／T7 空 placeholder） | T5／T6（T7 空 placeholder） | T5／T6／T7 | T5／T6／T7 |
| 航船布告（有效，`near_port`） | 413 | 102 | 156 | 613 | 25 | 140 | 66 | 322 | 64 |
| 人工魚礁（`near_port`） | 13 | 9 | 5 | 7 | 4 | 3 | 9 | 1 | 11 |

- `port_data_sources` 共 **99 列＝9 港 × 11 類別**（月報、碼頭、門哨、TPNET T4／T5／T6／T7、郵輪預報／歷史、渡輪預報／歷史），登錄狀態分 `AVAILABLE`／`EMPTY_PLACEHOLDER`／`UNAVAILABLE`；`TWBDA`、`TWMZG` 月報為 `UNAVAILABLE`（3 筆可用來源、7／5 筆無資料）。TWKEL `FERRY_HISTORY` 之 **161494**（基隆港兩岸渡輪歷年）於階段 8D 實測端點 `https://tpapim-es.twport.com.tw:8065/v1.0/TcsNetOpenApi/GetPastYearsReport?pid=13` 回傳 HTTP 200、111 bytes、雙重 UTF-8 BOM、0 資料列，僅登錄為 `EMPTY_PLACEHOLDER`、`is_enabled = 0`（`dataset_code = '161494'`，不臆造資料）。
- `port_cwa_stations` 共 **22 站**（9 港各 1 主浮標＋1 潮位共 18 主站，另加 4 個備援浮標站 `is_primary = 0`）：TWKHH `C4P01`／`COMC08`、TWKEL `C4B01`／`OAC004`、TWTPE `C4A06`／`C6AH2`、TWTXG `C4F01`／`C6F01`＋備援 `46757B`（新竹資料浮標 62.19 km）、TWHUN `46699A`／`C4T01`、TWSUO `46706A`／`C4U01`＋備援 `OAC005`（蜜月灣浮標 39.98 km）、TWAPG `4A`／`C6N01`、TWBDA `C4L02`／`WRA005`＋備援 `46778A`（七股資料浮標 35.44 km）、TWMZG `46735A`／`C4W02`＋備援 `C6W10`（七美資料浮標 42.45 km）。備援站不共用以避免 `UNIQUE(dataset_id, station_id, obs_time)` 覆蓋其他港資料。
- 前台 `public/index.php` 支援 `?port=ALL|{9 港代碼}` 白名單篩選（KPI／延遲分布／最新動態／海象對照）並提供「9 港營運與海象總覽」表；`public/analytics.php` 支援 `?port=ALL|{9 港代碼}`（無月報港口誠實提示，不臆造數字）與 `?year=`；`public/movements.php` 港口篩選參數採用 `port_id`（`ports.id` 整數，非 `port_code`；例如花蓮港 `port_id=10`）與 7 港 tpnet 來源標籤動態產生；`public/map.php` 動態 9 港定位、圖層切換與各港 GIS 統計。`TWBDA`、`TWMZG` 無月報；`TWSUO` 門哨欄位為 NULL、`TWHUN` 2025 門哨為 0、2026 門哨與 2026-09～10 吞吐量尚未發布、2001～2011 郵輪旅客為 NULL，皆於前台誠實標註。

## 前台免 F5 自動刷新與即時資料端點

- **端點**：`GET /port-db-system/public/api_live.php`（唯讀，無需登入；僅支援 GET）。
- **回應標頭**：`Content-Type: application/json; charset=utf-8`、`Cache-Control: no-store, max-age=0`、`X-Content-Type-Options: nosniff`。
- **查詢參數白名單**：
  - `port=ALL|TWKHH|TWKEL|TWTPE|TWTXG|TWHUN|TWSUO|TWAPG|TWBDA|TWMZG`（預設 `ALL`；白名單由 `ports` 動態載入）
  - `limit=10..50`（預設 `10`，上限 `50`）
  - 其他參數、重複或非純量參數、非法 `port`、超出範圍或非整數 `limit` 一律回傳 HTTP `400` JSON；非 GET 回傳 `405`；未預期例外僅寫伺服器端 `error_log`，回傳泛用 `500` JSON（不含 SQL／堆疊／內部細節）。
- **回應欄位**（皆為公開資料，不含 email、密碼雜湊、`cwa_api_key`、授權標頭或內部錯誤訊息）：
  - `server_time`／`server_time_iso`：Asia/Taipei 伺服器時間。
  - `kpis`：`movement_total`、`on_time_cnt`、`evaluated_cnt`、`on_time_rate`、`max_wave_48h`、`active_incidents`（與 `public/index.php` 首頁既有 KPI 計算口徑完全一致；指定 `port` 時以該港篩選）、`delay_summary_total`、`today_movements`（今日 `COALESCE(actual_time, scheduled_time)`）、`recent_7d_movements`（近 7 日含今日）、`active_notices`（`navigation_notices` 未過期：`end_date IS NULL OR end_date >= NOW()`，且 `near_port` 對應 9 港／指定港）、`vessels_total`（ALL 為全部船舶；指定港為該港動態去重船舶數）、`berths_total`（全部／該港碼頭數）。
  - `ports_summary`：9 港摘要陣列（港口代碼／名稱／分類、月報覆蓋、近 7 日與今日動態數、有效礙航布告、異常數、碼頭數、代表測站海象與實測摘要、48 小時預報浪高與天氣燈號），供首頁總覽表以安全 DOM 重建。
  - `marine`：呼叫 `includes/marine_helpers.php` 的動態 9 港 18 主站＋4 備援站最新有效實測、同時段 Open-Meteo 預報與差異（`latest_is_missing`、`all_missing`、`is_backup`、`station_role`、`primary_station_id` 等標記，缺測為 `null`；指定 `port` 時僅回傳該港）。主站優先；僅當主站無有效浮標值或最新時段浪高／海溫缺測且有備援站有效觀測時，改顯示備援站並明示「備援測站：…（距港心 … km）」，不冒充主站。
  - `latest_movements`：最新公開船舶動態（船名、IMO、港口、方向／類型標籤、狀態、碼頭、前後港、表定／實際時間、延遲分鐘／等級、來源標籤；無內部帳號或稽核欄位）。
  - `last_sync`：各公開資料來源最近一次 `SUCCESS` 時間（排除 `TEST_FAILURE:*`；僅來源標籤與時間戳，不含 `error_message` 或 URL）。
- **海域圖資端點**：`GET /port-db-system/public/api_gis.php`（唯讀 GeoJSON；`layer=notices|reefs|boundaries`、`port=ALL|{9 港代碼}`、`notices` 另支援 `active=1|0`）；`port=ALL` 時最多 300 筆並標記 `truncated=true`，指定港口時依 `near_port` 篩選且不受 300 筆上限；非法 `layer`／`port`／`active` 回傳 HTTP `400` JSON。
  - `layer=boundaries`（階段 8E）：讀取受版控的 `database/official_port_boundaries.geojson`（FeatureCollection，WGS84 `[lng, lat]`），依 `properties.port_code` 篩選；每 Feature 含 `port_code`、`port_name_zh`、`geometry_type_note`、`vertex_order`、`raw_points_dms`、`source_title`、`source_note`。7 大國際商港（高雄、基隆、臺北、臺中、花蓮、蘇澳、安平）之官方公告僅列海側界線座標，故以開放折線呈現（端點接回海岸，非封閉多邊形；基隆港因主港嘴與東側水域為兩組分離界線，採 `MultiLineString` 兩段）。此界線為法定商港管制界線，非 TSS 分道航行區或錨泊區。`port=TWBDA`／`port=TWMZG` 為國內商港、未列入航港局國際商港區域座標公告，回傳 HTTP `200` 空 `features` 並附 `meta.note` 說明；`port=ALL` 回傳 7 筆。`database/official_port_boundaries.geojson` 受 `.htaccess`／RewriteRule 保護，HTTP 直接存取回傳 `403`，僅透過 API 提供。
- **每 60 秒免 F5 自動刷新**（`assets/js/live-refresh.js`，套用於 `public/index.php` 與 `public/movements.php`）：
  - 狀態列提供「自動更新中（每 60 秒）」、「上次更新：HH:MM:SS」、「立即更新」與「暫停自動更新／繼續自動更新」切換；首次載入仍由 PHP SSR 完整輸出 HTML，無 JS 亦可正常瀏覽。
  - 每 60 秒呼叫 `public/api_live.php`（依頁面港口參數帶入 `port`）；`document.visibilitychange` 偵測分頁隱藏時暫停輪詢，切回前景且距上次更新超過 60 秒立即補抓一次；具 in-flight guard 防止併發重複請求。
  - 請求失敗時保留原有畫面資料，僅在狀態列顯示低調橘色提示「更新失敗，保留先前資料，將於下輪重試」，不使用 `alert()`。
  - 所有動態 DOM 更新一律使用 `textContent`／`createElement` 等安全 DOM 建立函式（完全不使用 `innerHTML`／`outerHTML`／`document.write`／`eval`，防 XSS）。
  - `movements.php` 處於非第 1 頁或任何篩選／搜尋狀態時，僅更新頂部狀態列並顯示「篩選檢視中，保留當前列表（僅更新狀態列）」，不覆寫使用者正在查閱的歷史結果；首頁則同步更新 KPI、最新動態表格、9 港總覽表與中央氣象署實測對照區塊。

## 18 張資料表真實度對照表（階段 8F 淨化後實測快照，會隨排程持續成長）

> 下表筆數為階段 8F 淨化後實測快照（18 張資料表皆為 InnoDB／`utf8mb4_unicode_ci`）；`vessel_movements`、`vessels`、`sync_logs`、`marine_observations` 等自動同步資料表會隨 5 層排程持續更新，實際筆數以現場查詢與 `scripts/verify_db.php` 為準。

| 資料表 | 階段 8F 實測筆數 | 分類 | 真實度／說明 |
|---|---:|---|---|
| `ports` | 9 | 系統基礎資料 | 動態 9 港白名單：`TWKHH`、`TWKEL`、`TWTPE`、`TWTXG`、`TWHUN`、`TWSUO`、`TWAPG`、`TWBDA`、`TWMZG`（含 `tpnet_code`、分類、`has_monthly_stats`、座標與排序） |
| `berths` | 308 | **官方碼頭資料** | 100783 高雄港 139、73218 基隆港 58、8133 臺中港 86、67140 花蓮港 25；16 筆示範碼頭已於 8F 清除。73218 重複代碼以類別後綴區隔；其餘 5 港（TWTPE／TWSUO／TWAPG／TWBDA／TWMZG）目前 0 筆碼頭資料 |
| `vessels` | 269+（截至 2027-01-01 實測 711 艘，隨排程持續成長） | **真實外部資料** | 20 筆示範船舶已於 8F 清除；其餘為 TWPORT 真實船舶（含 7 港 tpnet 新來源）。99641 一次性回填僅補既有船舶船籍欄位，不新增船舶；後續 TWPORT 同步新增之船舶併入真實資料 |
| `shipping_zones` | 0 | **已清除示範資料／尚無官方圖資** | 8F 清除 3 筆示範航區；目前尚無免金鑰官方 TSS／錨泊區圖資（T7 暫未找到官方下載檔），地圖空圖層預設取消勾選並顯示友善空狀態 |
| `vessel_movements` | 593（隨排程累積） | **真實外部資料** | 100% TWPORT 真實動態：既有 5 來源（`TWPORT_8157`、`TWPORT_16826`、`TWPORT_16826_IN`、`TWPORT_17017`、`TWPORT_17018`）＋7 港 × type 5／6／7 共 21 來源（`TWPORT_{APG|HUN|MZG|PUT|SUO|TPE|TXG}_T{5|6|7}`，實際有資料 17 個）；`DEMO_SEED=0`（`data_source='DEMO_SEED'` 實測 0 列，已於 4D 清除） |
| `weather_forecasts` | 744 | **真實外部資料** | 全數 `OPEN_METEO` 海氣象即時預報（9 港：TWKHH／TWKEL 各 120 筆，其餘 7 港各 72 筆） |
| `alert_rules` | 3 | 系統設定（WMO 浪高分級） | `WAVE-SEA-STATE-4`（1.25 m，Sea State 4 Moderate）、`WAVE-SEA-STATE-5`（2.50 m，Sea State 5 Rough）、`WAVE-SEA-STATE-6`（4.00 m，Sea State 6 Very rough），皆 `berth_category='ALL'`、`draft_safety_margin_m=0.50`、`length_ratio_limit=1.00` |
| `users` | 3 | 系統紀錄／帳號 | 3 組測試帳號（ADMIN／OPERATOR／VIEWER） |
| `berth_allocations` | 0 | **已清除示範資料／尚無正式排程** | 8F 清除 6 筆示範排程；前後台顯示「目前尚無正式靠泊排程紀錄」 |
| `incidents` | 0 | **已清除示範資料／尚無正式通報** | 8F 清除 5 筆示範通報；後台顯示「目前尚無異常通報紀錄」 |
| `port_monthly_stats` | 2,177 | **真實外部資料** | 月營運統計區間 2001-01～2026-11：7 港（`has_monthly_stats=1`）各 311 列（合計 2,177 列；期間無中間缺月，2026-12 尚未發布／目前 0 列，故未達 2001-01～2026-12 的 312 個月）；`TWBDA`、`TWMZG` 無月報（0 列，不臆造）。8365／8368／8369／8366／43488／43479／43480／43489／43490／157870；2026-10、2026-11 之 8369 貨物吞吐量尚未發布（前台顯示「尚未發布」，不視為 0）。郵輪 8366 涵蓋 2012-01～2026-11（每港 179 列），2001-01～2011-12 維持 NULL；門哨涵蓋 TWKHH／TWKEL 2024～2025、TWTPE／TWTXG／TWHUN／TWAPG 2025（TWHUN 2025 為 0、TWSUO 欄位為 NULL、2026 官方尚未發布） |
| `audit_logs` | 23 | 系統紀錄 | 保留既有 15 筆（含 4 筆 alert_rules UPDATE 與排程刪除等）；8F 清除 5 組資料由 TRIGGER 新增 9 筆 `berth_allocations` DELETE 與 2 筆 `alert_rules` UPDATE，未清空或刪改稽核紀錄 |
| `sync_logs` | 757（隨排程累積） | 系統紀錄 | 含 4 筆 `TEST_FAILURE:*` 階段 5A 失敗防呆實測紀錄（保留且不列入健康警示）、id 87 `BACKFILL:GATE_113` FAILED 紀錄；階段 7B～8D 紀錄保留；階段 8C-2 新增 9 港 `CWA_O-B0075-001` 18 站數值實測，階段 8D 擴充為 22 站並以本地 raw 重跑 `AUTO_GIS:49099`（87 Polygon＋1 Point）；每次同步／匯入留存紀錄，失敗不覆蓋既有資料 |
| `navigation_notices` | 5,053 | **真實外部資料** | 179037 航船布告 GeoJSON（交通部航港局，來源 7,662 features，依 `feature_key` 去重後 5,053 列；Point／LineString／Polygon 及 Multi*；geometry 為 null 者保留且 `near_port='OTHER'`；`web_url`／`pdf_url` 僅允許 http(s)；`near_port` 以 Haversine 35 公里內最近港口標記 9 港或 `OTHER`） |
| `artificial_reefs` | 88 | **真實外部資料** | 49099 人工魚礁禁漁區（農業部漁業署）；半徑浬 51 筆轉 32 邊形閉合 Polygon、半徑公尺 26 筆（7 種文字變體，1～50,000 公尺防呆）轉 32 邊形閉合 Polygon、四點型 10 筆完整解析 4 組 DMS 轉 Polygon（合計 **87 Polygon**）；僅 id 43「內垵北海域人工魚礁禁漁區」為 A/B 兩點標示直線周圍 1,000 公尺緩衝、無單一中心半徑語意，維持中心 Point（**1 Point**，保留原始 `range_text`）；`near_port` 以中心點 Haversine 35 公里內最近港口標記 9 港或 `OTHER` |
| `marine_observations` | 1,396（22 站，隨同步累積） | **真實外部資料** | 中央氣象署 OpenData 即時海況／潮位：`O-B0076-001` 為測站中繼資料（84 站，供站名／座標／屬性與代表測站篩選），`O-B0075-001` 為逐時數值觀測；階段 8D 擴充為 **9 港 22 站**（18 主站＝每港 1 浮標＋1 潮位，另加 4 個備援浮標站，見 `port_cwa_stations`）；`unique(dataset_id, station_id, obs_time)` 冪等 Upsert；缺測值（`None`／`-`／空字串／-99／-999）一律清洗為 `NULL`（不以 0 或 -99 入庫），前台缺測顯示「—／缺測」 |
| `port_cwa_stations` | 22 | 系統登錄（真實測站中繼資料） | 9 港代表測站登錄（18 主站 `is_primary = 1`：每港 `BUOY`＋`TIDE` 各 1 站；4 備援浮標站 `is_primary = 0`：TWTXG `46757B`、TWSUO `OAC005`、TWBDA `46778A`、TWMZG `C6W10`，含站名、經緯度與港心距離）；`marine_helpers.php` 與 CWA 同步共用 |
| `port_data_sources` | 99 | 系統登錄 | 9 港 × 11 類別外部資料來源登錄（`AVAILABLE`／`EMPTY_PLACEHOLDER`／`UNAVAILABLE`、`is_enabled`、`dataset_code`、備註）；後台「匯入與同步」頁以唯讀矩陣呈現，不做 DDL／不覆蓋業務資料 |

- **T7 說明**：高雄港分道航行制及錨區配置經緯度（WGS84）目前找不到官方直接下載檔，階段 8F 已清除 3 筆示範航區，`shipping_zones` 目前 0 筆；地圖空圖層預設取消勾選並標示「目前尚無免金鑰官方 TSS／錨泊區圖資；7 大國際商港法定界線請檢視『官方國際商港水域界線』圖層」。
- **基隆港碼頭說明**：73218 建立基隆港官方碼頭（`西岸區#N`／`東岸區#N`）後，17017／17018 之碼頭名稱以保守正規化規則僅在唯一命中時填入 `berth_id`（舊 `KEL-01`～`KEL-06` 示範碼頭已於 8F 清除）；未命中者維持 `berth_id = NULL`。8133 建立臺中港 86 筆碼頭、67140 建立花蓮港 25 筆碼頭。
- **43488／43479／新門哨來源說明**：43488（基隆港）與 43479（高雄港）為民國 114 年（2025）固定年度資源，分別僅對應 `stat_year = 2025`、`TWKEL`／`TWKHH`；43479 年度加總須等於官方年度合計 `9,639,316`；新年度需確認官方資源 ID 後再更新來源設定。43480（臺中）、43489（花蓮）、43490（臺北）、157870（安平）為階段 8C-1 啟用之門哨來源（2025 年起）。
- **8366 說明**：8366 為 97 欄寬表（UTF-8 BOM），以表頭欄名動態定位，階段 8C-1 起已寫入 7 港；`cruise_passengers` 口徑為「郵輪母港人次＋郵輪掛靠港人次」（去空白／逗號轉整數後相加）；來源涵蓋 2012-01～2026-11（179 個月），只更新既有月份的 `cruise_passengers`，不覆蓋其他欄位，2001-01～2011-12 維持 NULL；`TWBDA`、`TWMZG` 無月報列、不臆造。
- **113 年雙港門哨說明**：`scripts/backfill_gate_113.php` 一次性下載民國 113 年（2024）43488（BIG5，年度合計 `914,601`）與 43479（BIG5，年度合計 `10,510,476`），以共用動態欄名門哨解析跳過年度合計列，驗證 12 個月 In+Out 加總等於 CSV 年度 Total 後，僅寫入 TWKEL／TWKHH `2024-01～2024-12` 的 `gate_vehicles`，raw 原子存為 `database/raw/43488_keelung_gate_113.csv`、`database/raw/43479_kaohsiung_gate_113.csv`，`sync_logs` 為 `BACKFILL:GATE_113`；不放入排程。
- **99641 船籍回填說明**：`scripts/backfill_vessels_99641.php` 下載交通部航港局 115 年 11 月 BIG5 CSV（raw `database/raw/99641_motcmpb_11511.csv`，支援 `--url=`／`--file=`），只更新既有 `vessels`、絕不新增列；匹配順序為有效 IMO（5～10 碼純數字，排除 `#` 假碼）→ 呼號（trim＋大寫精確）→ 船名（中文或英文精確，同名多艘保守跳過），僅回填 NULL／空字串的 `flag_country`／`imo_no`／`call_sign`／`vessel_type`；`imo_no` 需不與其他列 UNIQUE 衝突；`length_m`／`draft_m`／`gross_tonnage` 維持不動；`sync_logs` 為 `BACKFILL:99641`；不放入排程。
- **缺值原則**：船長／吃水等船舶欄位缺漏時維持 `NULL` 呈現，**缺船長／吃水不編假值**，不以 0 或推估值替代。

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

- `sync_open_data.php`：9 港 Open-Meteo 海氣象同步（直接 HTTP 存取回傳 403，僅供 CLI／後台內部呼叫）；TWKHH／TWKEL 沿用近海外海取樣點，其餘港口使用 `ports` 表座標。
- `import_real_stage4c.php`：港務動態 XML 同步，支援 `--mode=local|live` 與 `--sources=` 來源篩選：既有 `8157,16826,16826_in,17017,17018`＋7 港 tpnet `type 5／6／7` 共 21 新來源（`TWPORT_{APG|HUN|MZG|PUT|SUO|TPE|TXG}_T{5|6|7}`）；BIG5 先經 `mb_convert_encoding(..., 'UTF-8', 'BIG5,UTF-8')` 轉碼、阻擋 DOCTYPE／ENTITY、cURL 保留 SSL 憑證驗證，失敗寫入 `sync_logs` 且不刪除／不覆蓋既有資料。
- `sync_monthly_open_data.php`：官方直連下載既有 8365／8368／8369／8366／43488／43479／100783／73218 與新港 43480／43489／43490／157870／8133／67140，支援 `--sources=`；暫存驗證（HTTP 200、非 HTML、編碼／欄位／資料列，43479 另驗證年度合計 9,639,316）後原子替換 raw 並冪等匯入；`--dry-run` 只驗證不覆蓋 raw、不寫 DB／`sync_logs`。7 港月報（8365／8368／8369／8366）；`TWBDA`、`TWMZG` 無月報來源登錄為 `UNAVAILABLE`。
- `sync_cwa_observations.php`：中央氣象署即時海況／潮位同步（`sync_cwa_observations(PDO $pdo, bool $dryRun = false, ?array $onlySources = null): array`），CLI 支援 `--dry-run`、`--sources=O-B0076-001,O-B0075-001`（非法來源代號 exit 2 且不寫 DB）。實測 `O-B0076-001` 僅以 `fileapi` JSON 提供 84 站測站中繼資料與狀態（`StationObsTimes` 全為 null，無數值），`O-B0075-001` 以 `rest/datastore` JSON 提供 85 站逐時數值；階段 8D 改由 `port_cwa_stations` 動態挑選 **9 港 18 主站＋4 備援站（共 22 站）**代表浮標站與潮位站（註記於 `sync_logs`），僅寫入這 22 站數值至 `marine_observations`（現 1,462 列，隨同步累積），缺測清洗為 NULL、Prepared Statement 冪等 Upsert；同一 `station_id` 不可對應不同港口，避免覆蓋其他港資料；失敗不覆蓋既有資料、遮罩授權碼並逐來源寫入 `sync_logs`（`CWA_O-B0076-001`／`CWA_O-B0075-001`）；`--dry-run` 只驗證不寫 DB／`sync_logs`。
- `sync_gis_open_data.php`：免金鑰真實海域與礙航圖資同步，支援 `--dry-run`、`--sources=179037,49099` 與 `--local-file=路徑`（僅搭配 `--sources=49099`，以既有本地 raw JSON 重跑、不發外部 HTTP 請求；非法來源代號 exit 2 且不寫 DB）。179037 追蹤官方 301 重導向僅允許 HTTPS（`CURLOPT_FOLLOWLOCATION`、`CURLOPT_MAXREDIRS=3`、驗證最終 effective URL 為 `https://`），下載至暫存檔驗證 HTTP 200、非 HTML／WAF、JSON 含 features 且 >0 後原子替換 `database/raw/179037_navigation_notices.geojson`，逐筆 Prepared Statement 冪等 Upsert 至 `navigation_notices`；49099 驗證 JSON 陣列 >0 後原子替換 `database/raw/49099_artificial_reefs.json`，穩健解析 DMS（全形／半形逗號、° ' " ′ ″），半徑浬（1 浬＝1852 m）與階段 8D 新增之「半徑 X 公尺」7 種文字變體（半徑防呆 1～50,000 公尺）皆以 `gis_circle_polygon()` 產生 32 邊形閉合 WGS84 Polygon，四點型完整解析 4 組 DMS 才產生 Polygon，A/B 直線緩衝（id 43）與其他無法解析者保守維持中心 Point 並記錄降級數，寫入 `artificial_reefs`（現 87 Polygon＋1 Point＝88 筆）。下載或驗證失敗時刪除暫存檔、保留既有 raw 與 DB、寫入 `sync_logs` FAILED（`AUTO_GIS:179037`／`AUTO_GIS:49099`），不中斷其他來源；`--dry-run` 只驗證不覆蓋 raw、不寫 DB／`sync_logs`。
- `backfill_gate_113.php`：113 年（2024）雙港門哨一次性回補（43488／43479，BIG5），僅寫 `gate_vehicles`，`--dry-run` 不覆蓋 raw／不寫 DB／`sync_logs`。
- `backfill_vessels_99641.php`：99641 船舶船籍一次性回補；預設下載官方 115 年 11 月 BIG5 CSV，或使用 `--file=`／`--url=`；只補既有 `vessels` 的 NULL／空字串欄位，絕不新增船舶列；`--dry-run` 不覆蓋 raw／不寫 DB／`sync_logs`。
- 所有 `scripts/*.php` 直接由 HTTP 存取一律回傳 403。
- 後台「匯入與同步」頁提供**自動同步健康狀態總覽（共 21 張卡片：原 18 張＋3 張 7 港 tpnet T5／T6／T7 彙總群組卡）**，依 Fast／Hourly／Monthly／Annual／Daily 五層顯示並排除 `TEST_FAILURE:*`；另提供**9 港 × 外部資料來源登錄矩陣（唯讀）**（`port_data_sources JOIN ports`＋最新 `sync_logs`）、9 港 GIS 統計、TWPORT 全來源統計與一鍵同步按鈕（含 `action=sync_gis`、`action=sync_cwa`、`action=sync_twport`、`action=sync_monthly`，皆驗證 CSRF 與權限；OPERATOR 可操作、VIEWER 403）。

### 最終五層排程架構（階段 8C-2 9 港範圍；批次檔未改動）

| 層級／排程 | 資料來源（9 港範圍） | 官方標示頻率 | 實測結果 | 排程時間與錯開設計 | 健康警示閾值 | 批次檔／日誌／Lock |
|---|---|---|---|---|---|---|
| **Fast**（每 15 分鐘） | 8157 高雄港進港預報、16826 高雄港近 24h 實際出港、16826_in 高雄港近 24h 實際進港／移泊（type=6）；`run_sync_fast.bat` 僅呼叫 1 個 PHP 指令、來源 3 個（8157／16826／16826_in） | 每 10 分 | 16826_in 含進港與移泊；TWPORT 各來源皆有 `SUCCESS` 紀錄；官方頁面無最後更新時間欄位，直連無 Last-Modified／ETag／Age | 每 15 分鐘，於 :00／:15／:30／:45 執行 | 距最後 SUCCESS 超過 **45 分鐘** → 黃「待更新」；否則綠「正常」 | `scripts\run_sync_fast.bat`／`logs\sync_fast.log`／`logs\sync_fast.lock` |
| **Hourly**（每 1 小時） | 17017 基隆港近 24h 實際出港、17018 基隆港進港預報（type=6）、9 港 Open-Meteo 海氣象、7 港 tpnet T5／T6／T7（21 個來源：7 港 × type 5／6／7，依港分 7 個 PHP 指令執行）、9 港 18 主站＋4 備援站中央氣象署即時海況／潮位（O-B0076-001 測站中繼資料、O-B0075-001 數值實測，批次檔 Step 3）；`run_sync_scheduled.bat` 共 10 個 PHP 指令（Open-Meteo 1、17017／17018 1、7 港 tpnet 7、CWA 1） | 17017／17018 不定期更新；Open-Meteo 逐小時預報；7 港 tpnet 官方頻率依健康卡標示；CWA 逐小時觀測 | 17018 為進港預報次序（進港／移泊）；Open-Meteo 9 港共 744 筆（TWKHH／TWKEL 各 120、其餘各 72）；CWA `O-B0075-001` 22 站共 1,396 列（隨同步累積） | 每小時固定於 **:07** 執行（避開 Fast 的 :00／:15／:30／:45）；同一次批次依序執行 Open-Meteo、17017／17018、7 港 tpnet T5／T6／T7（7 個指令）、CWA 共 10 個 PHP 指令，單一來源失敗不遮蓋其他步驟結果 | 距最後 SUCCESS 超過 **3 小時** → 黃「待更新」；否則綠「正常」 | `scripts\run_sync_scheduled.bat`／`logs\sync_scheduled.log`／`logs\sync_scheduled.lock` |
| **Monthly**（每月 1、15 日 03:30） | 8365 進出港船舶艘次／噸位、8368 貨櫃裝卸量 TEU、8369 貨物吞吐量、8366 郵輪旅客人次（7 港月報） | 每 1 月 | 8366 涵蓋 7 港 × 179 個月（2012-01～2026-11，2001～2011 維持 NULL）、僅更新既有 `cruise_passengers` 不覆蓋其他欄位；`port_monthly_stats` 共 2,177 列（7 港 × 311；月營運統計區間 2001-01～2026-11，期間無中間缺月，2026-12 尚未發布／目前 0 列）；`TWBDA`／`TWMZG` 無月報不臆造 | 每月 **1 日與 15 日 03:30**（半個月檢查一次） | 距最後 SUCCESS 超過 **20 天** → 「建議更新」；否則綠「正常」 | `scripts\run_sync_monthly.bat`／`logs\sync_monthly.log`／`logs\sync_monthly.lock` |
| **Annual**（每季 1 日 04:00） | Step 1：既有 43488 基隆港門哨、43479 高雄港門哨、100783 高雄港碼頭設施、73218 基隆港碼頭設施＋新港 43480 臺中門哨、43489 花蓮門哨、43490 臺北門哨、157870 安平門哨、8133 臺中碼頭、67140 花蓮碼頭；Step 2：49099 人工魚礁禁漁區 | 每 1 年（部分不定期） | 43488／43479 為 114 年固定年度資源（43479 年度合計 9,639,316 校驗通過）；`berths` 共 308 筆官方碼頭（TWKHH 139、TWKEL 58、TWTXG 86、TWHUN 25；8F 已清除 16 筆示範）；49099 為 88 筆人工魚礁禁漁區（87 Polygon＋1 Point：半徑浬 51＋半徑公尺 26＋四點 10；id 43 A/B 直線緩衝維持 Point） | 每年 **1、4、7、10 月 1 日 04:00**（每季檢查一次） | 距最後 SUCCESS 超過 **110 天** → 「建議更新」；否則綠「正常」 | `scripts\run_sync_annual.bat`／`logs\sync_annual.log`／`logs\sync_annual.lock` |
| **Daily**（每日 04:15） | 179037 航船布告 GeoJSON（交通部航港局） | 不定期更新 | 來源 7,662 features、依 `feature_key` 去重後 5,053 列（9 港＋`OTHER`）；官方 301 重導向僅允許 HTTPS；約 9.6 MB、逾時 90 秒 | 每日 **04:15**（錯開 Monthly 03:30 與 Annual 04:00） | 距最後 SUCCESS 超過 **36 小時** → 黃「待更新」；否則綠「正常」 | `scripts\run_sync_daily.bat`（179037）／`logs\sync_daily.log`／`logs\sync_daily.lock` |

- 五支批次檔皆以完整路徑 `C:\xampp\php\php.exe` 執行、切換工作目錄至專案根目錄、各自使用獨立 `logs\*.lock` 防重入與獨立日誌，結束時刪除 lock 並記錄 exit code；Annual 任一步驟非 0 會記錄並正確回傳 exit code。
- **錯開設計**：Fast 於整刻鐘執行，Hourly 錯開至 :07；Monthly（03:30）、Annual（04:00）與 Daily（04:15）亦彼此錯開，避免同時抓取與 lock 競爭。
- **異常斷電殘留 `.lock` 排解**：若突發斷電或程序異常終止導致排程持續略過，先確認沒有同步程序執行中，再刪除 `logs\*.lock`，下次排程即可恢復。
- **MariaDB 提醒**：排程執行前需確保 XAMPP MariaDB 服務正在執行；若資料庫未啟動，同步會失敗並寫入 `sync_logs`，不會覆蓋既有資料。
- **`TEST_FAILURE:*` 說明**：`sync_logs` 中的 `TEST_FAILURE:404`、`TEST_FAILURE:CONN`、`TEST_FAILURE:HTML`、`TEST_FAILURE:HTML200` 為階段 5A 失敗防呆實測紀錄，保留作為驗證；健康狀態總覽與警示會明確排除，不列入誤判。
- **43488／43479 固定年度資源提醒**：114 年（2025）資源僅涵蓋 2025 年；新年度需先確認官方資源 ID，再更新來源設定。
- **一次性手動回補（不在排程）**：113 年（2024）雙港門哨（`scripts/backfill_gate_113.php`）與 99641 船舶船籍（`scripts/backfill_vessels_99641.php`）僅供人工執行，均未納入 5 個 Windows 工作排程；`--dry-run` 只驗證、不覆蓋 raw、不寫 DB／`sync_logs`。
- **21 張健康卡片**：原 18 張保留（Fast 3 張：8157、16826、16826_in；Hourly 5 張：17017、17018、Open-Meteo、CWA 海象浮標 O-B0076-001、CWA 潮位站 O-B0075-001；Monthly 4 張：8365、8368、8369、8366；Annual 5 張：43488、43479、100783、73218、49099；Daily 1 張：179037）＋階段 8C-2 新增 3 張 7 港 tpnet 彙總群組卡（T5 進港預報／T6 進港實際／T7 出港實際，各彙整 7 港來源與臺中 LOCAL）。43479 卡片註記「114 年／2025 固定年度資源」；179037 逾 36 小時顯示「待更新」、49099 逾 110 天顯示「建議更新」；CWA 兩張卡片逾 3 小時未成功顯示「待更新」。
- **7 港 tpnet 群組卡黃燈說明**：`tpnet_7ports_t5`／`t6`／`t7` 群組卡目前設定在 Fast 類、閾值 45 分鐘，但實際隨 Hourly（每小時 :07）同步，因此每小時 **:52～:07** 顯示黃「待更新」屬正常排程週期，非系統異常。
- **真實海域圖資與海氣象實測說明**：`navigation_notices`（179037）與 `artificial_reefs`（49099）為官方 OpenData 同步之真實圖資，前台 `public/map.php` 透過唯讀端點 `public/api_gis.php`（階段 8C-2 已支援 ALL＋9 港白名單）動態載入（不將全部筆數內嵌 HTML）；`shipping_zones` 已於階段 8F 清除示範資料（0 筆），空圖層預設取消勾選並顯示「目前尚無免金鑰官方 TSS／錨泊區圖資；7 大國際商港法定界線請檢視『官方國際商港水域界線』圖層」。階段 8E 新增「官方國際商港水域界線（7 港，航港局 WGS84）」可開關圖層，Popup 以安全 DOM（`createElement`／`textContent`）顯示頂點順序、界線說明與 DMS 座標來源；圖例註明非法定 TSS／錨泊區，切換至布袋（TWBDA）或澎湖（TWMZG）時顯示國內商港未列入公告之友善無界線提示。航船布告若遇疑似官方座標異常（如 `navigation_notices` id 499 `center_lng=-120.6208333`，資料庫原值保留），僅於 `public/map.php` 前端繪製時過濾異常範圍並註明「略過 1 筆疑似官方座標異常紀錄」。中央氣象署即時海況／潮位已併入 Hourly 串接（9 港 18 主站＋4 備援站共 22 站，O-B0076-001／O-B0075-001），前台首頁與統計頁提供「中央氣象署即時海況／潮位實測」對照區塊（與同時段 Open-Meteo 預報差異，缺測顯示「—／缺測」）；主站優先，僅當主站無有效浮標值或最新時段浪高／海溫缺測且有備援站有效觀測時，才改顯示備援並明確標示「備援測站：XXX（距港心 XX km）」與改用原因，不冒充主站；`public/api_live.php` 唯讀即時端點提供 9 港 `ports_summary`，並於首頁與船舶動態頁啟用每 60 秒免 F5 自動刷新（分頁隱藏暫停、in-flight guard、XSS 安全 DOM 更新）。
- **階段 8C-2 總結**：**18 張資料表**（全部 InnoDB／`utf8mb4_unicode_ci`）、**3 個 VIEW**、**4 個 TRIGGER**、**9 港動態白名單**（`includes/port_registry.php`）、**21 張健康卡片**（排除 `TEST_FAILURE:*`）、**9 港 × 外部資料來源登錄矩陣**、**5 層 Windows 工作排程**（Fast／Hourly／Monthly／Annual／Daily；未改同步邏輯與 `.bat`）全部運作正常；前台首頁、船舶動態、統計、地圖頁面與後台管理總覽／匯入與同步均可正常瀏覽，`scripts/verify_db.php` 全數通過（18/18 表、3/3 VIEW、4/4 TRIGGER）。
- **階段 8D 精簡收尾強化**：零 DDL、不重跑 `database/schema.sql`，以冪等 `database/migration_stage8d_data_polish.sql` 新增 4 個 CWA 備援浮標站（22 站）並將 TWKEL `FERRY_HISTORY` 之 161494 登錄為 `EMPTY_PLACEHOLDER`；`sync_cwa_observations.php` 同步 22 站；前台首頁／統計頁與 `api_live.php`／`live-refresh.js` 支援主站優先與備援站誠實標示；`sync_gis_open_data.php` 將 49099「半徑 X 公尺」26 筆展開為 32 邊形（87 Polygon＋1 Point id 43），並支援 `--local-file=` 本地重跑模式；當時保留之 16 筆示範碼頭與 3 筆示範航區已於階段 8F 清除；4 筆 `TEST_FAILURE:*` 與 id 87 FAILED 紀錄仍保留。
- **階段 8E 官方港界與備援文案修正**：零 DDL（維持 18 表、3 VIEW、4 TRIGGER）、未重跑 `schema.sql`／`seed_demo.php`、未改同步排程 `.bat`；依交通部航港局〈我國國際商港區域（水域經緯度座標及港區界線）〉PDF 公告建立 `database/official_port_boundaries.geojson`（7 大國際商港、WGS84、保留 DMS 原文與頂點順序；基隆港兩段分離海側界線採 `MultiLineString`，其餘 6 港為開放 `LineString`，不臆造跨陸連線）；`public/api_gis.php` 新增 `?layer=boundaries`（沿用 `includes/port_registry.php` 驗證 9 港白名單；非法 layer／port 回 400；TWBDA／TWMZG 回 200 空 features 並附 `meta.note`）；`public/map.php` 新增可開關官方 7 港界線圖層、Popup、圖例區分示範航區與國內商港無界線提示；並修正備援測站改用原因重複「主站」字樣（例：`46778A；主站 WRA005 全數缺測`、`46757B；主站 C6F01 最新時段浪高與海溫缺測`），同步套用於 `includes/marine_helpers.php`、`public/index.php`、`public/analytics.php` 與 `assets/js/live-refresh.js`。
### 階段 8F 純真實資料淨化與 WMO 浪高分級

- **資料淨化**：以一次性腳本 `database/cleanup_stage8f_real_data.sql`（開頭註明僅供由示範狀態切換至純真實資料狀態、切勿對已有真實排程／異常／正式航區之資料庫重跑）於單一交易依序清除 `berth_allocations` 6 筆、`incidents` 5 筆、`vessels` 20 筆（seed id 2..21）、`berths` 16 筆（seed id 2..17）、`shipping_zones` 3 筆，每步檢查 `ROW_COUNT()` 與預期不符即 `ROLLBACK`。零 DDL（維持 18 表、3 VIEW、4 TRIGGER），未重跑 `database/schema.sql` 或 `scripts/seed_demo.php`。
- **保留項目**：3 組測試帳號 `users`、全部 `sync_logs`（含 4 筆 `TEST_FAILURE:*` 與 id 87 `BACKFILL:GATE_113`）、`audit_logs`（含 8F 新增 DELETE／UPDATE 紀錄）、9 港 `ports`、308 筆官方 `berths`、269+ 筆官方 `vessels`、`vessel_movements`、`port_monthly_stats`、`weather_forecasts`、`marine_observations`、`navigation_notices`（含 id 499 原值不修改）、`artificial_reefs`、`port_cwa_stations`、`port_data_sources` 與 `official_port_boundaries.geojson`。
- **浪高分級依據**：優先核實中央氣象署官方浪級頁 1 次合法 HTTPS GET（`https://www.cwa.gov.tw/V8/C/C/MMC_STAT/sta_wave.html`，HTTP 200；僅科普描述，無明確機器可驗門檻），故採 **WMO Sea State Code（WMO-No. 306／Douglas Sea Scale）**：

| 系統規則代碼 | WMO 海象分級 | 參考浪高門檻 | 適用碼頭類別 |
|---|---|---:|---|
| `WAVE-SEA-STATE-4` | Sea State 4 Moderate（中浪）起點 | 1.25 m | ALL |
| `WAVE-SEA-STATE-5` | Sea State 5 Rough（大浪）起點 | 2.50 m | ALL |
| `WAVE-SEA-STATE-6` | Sea State 6 Very rough（巨浪）起點 | 4.00 m | ALL |

- **免責聲明**：「依據：WMO Sea State Code（WMO-No. 306／Douglas Sea Scale）；屬海象浪高分級參考門檻，非單一商港法定封港或領港停航標準，實務仍須綜合船型、風級與各港公告。」`alert_rules` 表無說明文字欄位且本階段禁止 DDL，完整依據與免責由 `includes/marine_helpers.php` 常數、`admin/rules.php` 後台 UI 與本文件呈現。
- **前後台空狀態**：排程／使用率圖表顯示「目前尚無正式靠泊排程紀錄」；異常通報顯示「目前尚無異常通報紀錄」；地圖 TSS／錨泊區空圖層預設取消勾選且不顯示假筆數。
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

- `database/port_db_latest.sql` 為目前 18 表最新快照（以 `mysqldump --default-character-set=utf8mb4 --single-transaction --triggers --routines` 產生）；階段 7C-3 的 16 表舊快照已保留為 `database/port_db_stage7c3_16tables.sql`。階段 8B／8C-1／8C-2／8D／8E／8F 另有前置備份 `port_db_before_stage8b.sql`、`port_db_before_stage8c1.sql`、`port_db_before_stage8c2.sql`、`port_db_before_stage8d.sql`、`port_db_before_stage8f.sql`。`database/port_db_*.sql` 均屬大型本機備份／快照，已由 `.gitignore` 排除，不可加入版本控制。
- 各階段前置備份（`port_db_before_stage4b2.sql`、`port_db_before_stage4c.sql`、`port_db_before_stage4d.sql`、`port_db_before_stage5.sql`、`port_db_before_stage6.sql`、`port_db_before_stage7b.sql`、`port_db_before_stage7b2.sql`、`port_db_before_stage7c1.sql`、`port_db_before_stage7c2.sql`、`port_db_before_stage8b.sql`、`port_db_before_stage8c1.sql`、`port_db_before_stage8c2.sql`、`port_db_before_realdata.sql`、`port_db_final_realdata.sql` 等）皆保留於 `database/`，不進版控、不刪除。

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

- 還原既有環境優先使用階段備份（`port_db_before_stage8c2.sql`、`port_db_before_stage8c1.sql` 等）或各階段快照；`schema.sql` 僅供全新初始化，內含 `DROP TABLE`／`DROP VIEW`，**絕對不可在既有正式資料庫重跑**。
- 若僅需從 13 表初始結構升級至最終 18 表：依序匯入 `migration_stage7c1_gis.sql`（新增 `navigation_notices`、`artificial_reefs`）→ `migration_stage7c2_cwa.sql`（新增 `marine_observations`）→ `migration_stage8b_multiport.sql`（多港結構、`port_cwa_stations`、`port_data_sources` 等）→ `migration_stage8c1_enable_sources.sql`（新港來源啟用）→ `migration_stage8d_data_polish.sql`（4 備援浮標站與 161494 登錄，可重複執行）；各檔皆只增不改、使用 `CREATE TABLE IF NOT EXISTS`／可重複執行，且受版本控制追蹤。
- 匯入後請執行 `scripts/verify_db.php` 驗證 18 張資料表（InnoDB／utf8mb4_unicode_ci）、3 個 VIEW、4 個 TRIGGER 全部通過。

### 重要警示

1. **切勿重跑 `database/schema.sql`**：該檔含 `DROP TABLE`，僅供首次初始化，重跑會清空既有資料與稽核紀錄。
2. **切勿在真實資料庫上執行 `scripts/seed_demo.php`**：會重寫／覆蓋示範資料與帳號設定，造成真實資料混入或遺失；僅供全新示範環境初始化。
3. 備份檔與最終快照 `database/port_db_*.sql` 已由 `.gitignore` 排除，不可提交版控；`config/config.local.php`、`logs/`、`database/raw/`、`*.lock`、`*.tmp_*` 同樣不進版控。
4. 還原前請先停止相關同步／排程（5 個 `PortDbSystem_Sync_*` 工作），並保留還原前最新備份。
5. **切勿對已有真實資料的資料庫重跑 `database/cleanup_stage8f_real_data.sql`**：該檔為一次性淨化腳本（含 5 組示範資料刪除與 `ROW_COUNT()` 嚴格檢查），僅供由示範狀態切換至純真實資料狀態時執行一次；若實際影響筆數不符會 `ROLLBACK` 中止。

## 驗證指令

```bat
C:\xampp\php\php.exe C:\xampp\htdocs\port-db-system\scripts\verify_db.php
```

- HTTP 快速檢查（唯讀）：`public/api_live.php`（`port=ALL` 與 9 港代碼皆 200、非法 `port`／超出範圍 `limit` 回 400、`ports_summary` 正常）、`public/api_gis.php`（`layer=notices|reefs|boundaries`＋9 港白名單、非法 `port`／`layer` 回 400；`boundaries` 之 `port=ALL` 回 7 筆、TWBDA／TWMZG 回 200 空 features＋`meta.note`）、`public/index.php`（預設、`?port=TWTXG`、`?port=TWBDA`）、`public/movements.php?port_id=10`（花蓮港；參數為 `ports.id` 整數）、`public/analytics.php`（單港／對照）、`public/map.php`、後台 `admin/index.php` 與 `admin/import_sync.php`（ADMIN／OPERATOR 200、VIEWER 403、未登入 302、無 CSRF POST 403、21 張健康卡片與 9 港來源矩陣）、`scripts/*.php`／`includes/*.php`／`config/config.local.php`／`.git`／備份 SQL／`database/official_port_boundaries.geojson`（直接存取 403）。
- 語法檢查：`C:\xampp\php\php.exe -d error_reporting=E_ALL -l <檔案>`（零語法錯誤與棄用警告）。
