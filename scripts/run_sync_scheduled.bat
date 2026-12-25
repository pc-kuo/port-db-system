@echo off
setlocal EnableExtensions
chcp 65001 >nul

set "PROJECT_DIR=C:\xampp\htdocs\port-db-system"
set "PHP_EXE=C:\xampp\php\php.exe"
set "LOG_DIR=%PROJECT_DIR%\logs"
set "LOG_FILE=%LOG_DIR%\sync_scheduled.log"
set "LOCK_FILE=%LOG_DIR%\sync_scheduled.lock"

cd /d "%PROJECT_DIR%"
if errorlevel 1 (
  echo 無法切換至專案目錄：%PROJECT_DIR%
  exit /b 1
)

if not exist "%LOG_DIR%" mkdir "%LOG_DIR%"

if exist "%LOCK_FILE%" (
  >>"%LOG_FILE%" echo ============================================================
  >>"%LOG_FILE%" echo [%DATE% %TIME%] 已有排程同步作業執行中，略過本次排程（lock：%LOCK_FILE%）
  endlocal & exit /b 0
)

>"%LOCK_FILE%" echo [%DATE% %TIME%] PID=%RANDOM% 排程同步執行中
if errorlevel 1 (
  >>"%LOG_FILE%" echo [%DATE% %TIME%] 無法建立 lock 檔：%LOCK_FILE%，中止本次排程
  endlocal & exit /b 1
)

>>"%LOG_FILE%" echo ============================================================
>>"%LOG_FILE%" echo [%DATE% %TIME%] 開始執行排程同步（Open-Meteo＋17017／17018＋中央氣象署即時海況／潮位，Asia/Taipei 系統時間）
>>"%LOG_FILE%" echo --- Open-Meteo 海氣象即時同步：scripts\sync_open_data.php ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\sync_open_data.php" >>"%LOG_FILE%" 2>&1
set "OM_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [Open-Meteo] 結束碼=%OM_EXIT%

>>"%LOG_FILE%" echo --- 港務動態 XML 即時同步：scripts\import_real_stage4c.php --mode=live --sources=17017,17018 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=17017,17018 >>"%LOG_FILE%" 2>&1
set "TW_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort] 結束碼=%TW_EXIT%

>>"%LOG_FILE%" echo --- 中央氣象署即時海況／潮位同步：scripts\sync_cwa_observations.php ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\sync_cwa_observations.php" >>"%LOG_FILE%" 2>&1
set "CWA_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [CWA] 結束碼=%CWA_EXIT%

if exist "%LOCK_FILE%" del /f /q "%LOCK_FILE%" >nul 2>&1

if "%OM_EXIT%"=="0" if "%TW_EXIT%"=="0" if "%CWA_EXIT%"=="0" (
  >>"%LOG_FILE%" echo [%DATE% %TIME%] 排程同步完成（全部成功，Open-Meteo exit code=0、TWPort exit code=0、CWA exit code=0）
  endlocal & exit /b 0
)

>>"%LOG_FILE%" echo [%DATE% %TIME%] 排程同步完成（部分或全部失敗，Open-Meteo exit code=%OM_EXIT%、TWPort exit code=%TW_EXIT%、CWA exit code=%CWA_EXIT%，請檢查上方日誌）
endlocal & exit /b 1
