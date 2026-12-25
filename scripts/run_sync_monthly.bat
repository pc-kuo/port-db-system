@echo off
setlocal EnableExtensions
chcp 65001 >nul

set "PROJECT_DIR=C:\xampp\htdocs\port-db-system"
set "PHP_EXE=C:\xampp\php\php.exe"
set "LOG_DIR=%PROJECT_DIR%\logs"
set "LOG_FILE=%LOG_DIR%\sync_monthly.log"
set "LOCK_FILE=%LOG_DIR%\sync_monthly.lock"

cd /d "%PROJECT_DIR%"
if errorlevel 1 (
  echo 無法切換至專案目錄：%PROJECT_DIR%
  exit /b 1
)

if not exist "%LOG_DIR%" mkdir "%LOG_DIR%"

if exist "%LOCK_FILE%" (
  >>"%LOG_FILE%" echo ============================================================
  >>"%LOG_FILE%" echo [%DATE% %TIME%] 已有月報同步作業執行中，略過本次排程（lock：%LOCK_FILE%）
  endlocal & exit /b 0
)

>"%LOCK_FILE%" echo [%DATE% %TIME%] PID=%RANDOM% 月報同步執行中
if errorlevel 1 (
  >>"%LOG_FILE%" echo [%DATE% %TIME%] 無法建立 lock 檔：%LOCK_FILE%，中止本次排程
  endlocal & exit /b 1
)

>>"%LOG_FILE%" echo ============================================================
>>"%LOG_FILE%" echo [%DATE% %TIME%] 開始執行月報官方直連自動同步（8365／8368／8369／8366，Asia/Taipei 系統時間）
>>"%LOG_FILE%" echo --- 月報官方直連同步：scripts\sync_monthly_open_data.php --sources=8365,8368,8369,8366 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\sync_monthly_open_data.php" --sources=8365,8368,8369,8366 >>"%LOG_FILE%" 2>&1
set "SYNC_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [MonthlyOpenData] 結束碼=%SYNC_EXIT%

if exist "%LOCK_FILE%" del /f /q "%LOCK_FILE%" >nul 2>&1

if "%SYNC_EXIT%"=="0" (
  >>"%LOG_FILE%" echo [%DATE% %TIME%] 月報同步完成（全部成功，exit code=0）
  endlocal & exit /b 0
)

>>"%LOG_FILE%" echo [%DATE% %TIME%] 月報同步完成（部分或全部失敗，exit code=%SYNC_EXIT%，請檢查上方日誌）
endlocal & exit /b 1
