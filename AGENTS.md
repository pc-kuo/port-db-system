# AGENTS.md — 開發規範（硬性規則）

## 專案定位

- **專案名稱**：港灣動態歸檔、碼頭指泊與營運分析資料庫系統
- 本專案為**純資料庫系統**，禁止加入任何 AI / LLM 功能，禁止使用任何付費 API 金鑰。
- 開發採分階段進行，每階段只執行該階段被指派的範圍，不得提前撰寫後續階段的內容。

## 後端技術

- 原生 PHP，**相容本機 PHP 8.6.1**（CLI 路徑：`C:\xampp\php\php.exe`；原始規範下限為 8.2）。
- 禁止使用已棄用或會產生 deprecation warning 的寫法。例如呼叫 `fputcsv()` 時必須明確傳入全部參數（delimiter、enclosure、escape、eol），確保 CSV 輸出不被警告污染：
  `fputcsv($handle, $fields, ',', '"', '', "\r\n")`。
- 禁止安裝 Composer、Laravel 或任何 Node.js 框架／套件；不得產生 `composer.json`、`package.json`、`node_modules/`、`vendor/`。

## 資料庫

- 使用 XAMPP 內建 **MariaDB 10.11**，資料庫名稱 `port_db`。
- 所有資料表一律使用 **InnoDB**、`utf8mb4`、`utf8mb4_unicode_ci`。
- 一律使用 **PDO Prepared Statements**，連線設定必須包含：
  - `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`
  - `PDO::ATTR_EMULATE_PREPARES => false`
  - 字元集 `utf8mb4`
- **禁止**字串拼接 SQL（包含 WHERE、ORDER BY、LIMIT、表名等），動態部分須以白名單或參數化處理。
- 資料庫連線設定放於 `config/config.local.php`（已列入 `.gitignore`，不可提交）。

## 前端

- 僅使用 **CDN** 引入鎖定版本：
  - **Bootstrap 5.3.9**
  - **Leaflet 1.9.4**（**禁用 2.0 beta**）＋ **OpenStreetMap** 圖磚
  - **Chart.js 4.6.3**
- 不得下載或打包前端框架，不得使用其他版本或替代 CDN 函式庫。

## 介面與環境

- 全站介面文字一律使用**繁體中文**。
- 時區一律設定為 **Asia/Taipei**：
  - 入口點必須呼叫 `date_default_timezone_set('Asia/Taipei')`（本機 CLI 預設時區為 `Europe/Berlin`，不可依賴 php.ini 預設值）。
  - PDO 連線建立後必須立即執行 `SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci` 與 `SET time_zone = '+08:00'`（伺服器預設 collation 為 `utf8mb4_uca1400_ai_ci`，避免混用錯誤）。
- `BASE_URL` 固定為 `/port-db-system`。

## 資安底線

- 密碼雜湊一律使用 `password_hash()` 與 `password_verify()`，禁止明文或弱雜湊（MD5 / SHA1）。
- 所有 HTML 輸出必須經過 `h()` 函式轉義，`h()` 必須使用 `htmlspecialchars($value, ENT_QUOTES, 'UTF-8')`。
- 所有 POST 表單（**包含登出**）必須驗證 Session CSRF Token。
- `admin/` 底下所有頁面必須呼叫 `require_login()` 並驗證對應角色（`ADMIN` / `OPERATOR`）。
- CSV 匯出必須包含 **UTF-8 BOM**（`\xEF\xBB\xBF`），並防止公式注入（以 `=`、`+`、`-`、`@`、Tab、CR 開頭之儲存格須加單引號前綴或等效處理）。

## 資料庫關鍵實作

- `berth_allocations` 新增或狀態變更為 `APPROVED` 時，必須：
  1. 啟動 PDO Transaction（`beginTransaction()`）。
  2. 對碼頭資料列執行 `SELECT ... FOR UPDATE` 鎖定。
  3. 檢查同時段重疊衝突。
  4. 檢查船舶長度／吃水規則。
  5. 檢查預報浪高閾值（`alert_rules.max_wave_height_m`），超標時標記 `wave_warning`。
  6. 通過後才 `commit()`，失敗則 `rollBack()`。
- 外部資料同步失敗時，**禁止刪除或覆蓋本地舊資料**；錯誤必須寫入 `sync_logs`（`status = 'FAILED'`、`error_message` 等）。
- BIG5 編碼檔案入庫前，必須以 `mb_convert_encoding($content, 'UTF-8', 'BIG5,UTF-8')` 轉碼，不得直接寫入資料庫。

## 驗收規則

- 後續每階段完成後，必須對所有新增與修改的 `.php` 檔執行 `php -l`，確認**零語法錯誤**後才可回報完成。
- `database/schema.sql` 必須相容 MariaDB 10.11 且可重複匯入（不因重複執行而失敗）。
- **重要**：`database/schema.sql` 內含 `DROP TABLE`，僅供首次初始化使用；系統資料建立後，後續階段一律禁止重跑本檔覆蓋資料（會清空既有資料與稽核紀錄）。

## 目錄結構

```
config/               設定檔（config.local.php 不進版控）
includes/             共用 PHP 函式庫與樣板片段
database/schema.sql   資料庫結構定義（13 表、3 VIEW、4 TRIGGER）
database/raw/         外部原始資料（不進版控，僅保留 .gitkeep）
database/processed/   處理後資料
scripts/              匯入／同步／維運 CLI 腳本
public/               前台入口頁面
admin/                後台入口頁面（須登入與角色驗證）
assets/css/           自訂樣式
assets/js/            自訂腳本
```
