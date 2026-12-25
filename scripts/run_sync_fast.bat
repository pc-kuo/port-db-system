@echo off
setlocal EnableExtensions
chcp 65001 >nul

set "PROJECT_DIR=C:\xampp\htdocs\port-db-system"
set "PHP_EXE=C:\xampp\php\php.exe"
set "LOG_DIR=%PROJECT_DIR%\logs"
set "LOG_FILE=%LOG_DIR%\sync_fast.log"
set "LOCK_FILE=%LOG_DIR%\sync_fast.lock"

cd /d "%PROJECT_DIR%"
if errorlevel 1 (
  echo 無法切換至專案目錄：%PROJECT_DIR%
  exit /b 1
)

if not exist "%LOG_DIR%" mkdir "%LOG_DIR%"

if exist "%LOCK_FILE%" (
  >>"%LOG_FILE%" echo ============================================================
  >>"%LOG_FILE%" echo [%DATE% %TIME%] 已有快速同步作業執行中，略過本次排程（lock：%LOCK_FILE%）
  endlocal & exit /b 0
)

>"%LOCK_FILE%" echo [%DATE% %TIME%] PID=%RANDOM% 快速同步執行中
if errorlevel 1 (
  >>"%LOG_FILE%" echo [%DATE% %TIME%] 無法建立 lock 檔：%LOCK_FILE%，中止本次排程
  endlocal & exit /b 1
)

>>"%LOG_FILE%" echo ============================================================
>>"%LOG_FILE%" echo [%DATE% %TIME%] 開始執行快速同步（8157／16826／16826_in，Asia/Taipei 系統時間）
>>"%LOG_FILE%" echo --- 港務動態 XML 即時同步：scripts\import_real_stage4c.php --mode=live --sources=8157,16826,16826_in ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=8157,16826,16826_in >>"%LOG_FILE%" 2>&1
set "SYNC_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [FastSync] 結束碼=%SYNC_EXIT%

if exist "%LOCK_FILE%" del /f /q "%LOCK_FILE%" >nul 2>&1

if "%SYNC_EXIT%"=="0" (
  >>"%LOG_FILE%" echo [%DATE% %TIME%] 快速同步完成（全部成功，exit code=0）
  endlocal & exit /b 0
)

>>"%LOG_FILE%" echo [%DATE% %TIME%] 快速同步完成（部分或全部失敗，exit code=%SYNC_EXIT%，請檢查上方日誌）
endlocal & exit /b 1
