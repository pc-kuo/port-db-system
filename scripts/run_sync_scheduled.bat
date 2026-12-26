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
>>"%LOG_FILE%" echo [%DATE% %TIME%] 開始執行排程同步（Open-Meteo 9 港＋港務動態 XML 雙港＋7 港 type 5／6／7＋中央氣象署即時海況／潮位，Asia/Taipei 系統時間）
>>"%LOG_FILE%" echo --- Open-Meteo 海氣象即時同步：scripts\sync_open_data.php ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\sync_open_data.php" >>"%LOG_FILE%" 2>&1
set "OM_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [Open-Meteo] 結束碼=%OM_EXIT%

>>"%LOG_FILE%" echo --- 港務動態 XML 即時同步（基隆港既有來源）：scripts\import_real_stage4c.php --mode=live --sources=17017,17018 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=17017,17018 >>"%LOG_FILE%" 2>&1
set "TW_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:KEL] 結束碼=%TW_EXIT%

>>"%LOG_FILE%" echo --- 港務動態 XML 即時同步（臺北港 t5／t6／t7）：scripts\import_real_stage4c.php --mode=live --sources=tpe_t5,tpe_t6,tpe_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=tpe_t5,tpe_t6,tpe_t7 >>"%LOG_FILE%" 2>&1
set "TPE_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:tpe] 結束碼=%TPE_EXIT%
if not "%TPE_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%TPE_EXIT%"

>>"%LOG_FILE%" echo --- 港務動態 XML 即時同步（臺中港 t5／t6／t7）：scripts\import_real_stage4c.php --mode=live --sources=txg_t5,txg_t6,txg_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=txg_t5,txg_t6,txg_t7 >>"%LOG_FILE%" 2>&1
set "TXG_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:txg] 結束碼=%TXG_EXIT%
if not "%TXG_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%TXG_EXIT%"

>>"%LOG_FILE%" echo --- 港務動態 XML 即時同步（花蓮港 t5／t6／t7）：scripts\import_real_stage4c.php --mode=live --sources=hun_t5,hun_t6,hun_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=hun_t5,hun_t6,hun_t7 >>"%LOG_FILE%" 2>&1
set "HUN_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:hun] 結束碼=%HUN_EXIT%
if not "%HUN_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%HUN_EXIT%"

>>"%LOG_FILE%" echo --- 港務動態 XML 即時同步（蘇澳港 t5／t6／t7）：scripts\import_real_stage4c.php --mode=live --sources=suo_t5,suo_t6,suo_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=suo_t5,suo_t6,suo_t7 >>"%LOG_FILE%" 2>&1
set "SUO_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:suo] 結束碼=%SUO_EXIT%
if not "%SUO_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%SUO_EXIT%"

>>"%LOG_FILE%" echo --- 港務動態 XML 即時同步（安平港 t5／t6／t7）：scripts\import_real_stage4c.php --mode=live --sources=apg_t5,apg_t6,apg_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=apg_t5,apg_t6,apg_t7 >>"%LOG_FILE%" 2>&1
set "APG_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:apg] 結束碼=%APG_EXIT%
if not "%APG_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%APG_EXIT%"

>>"%LOG_FILE%" echo --- 港務動態 XML 即時同步（布袋港 t5／t6／t7）：scripts\import_real_stage4c.php --mode=live --sources=put_t5,put_t6,put_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=put_t5,put_t6,put_t7 >>"%LOG_FILE%" 2>&1
set "PUT_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:put] 結束碼=%PUT_EXIT%
if not "%PUT_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%PUT_EXIT%"

>>"%LOG_FILE%" echo --- 港務動態 XML 即時同步（澎湖港 t5／t6／t7）：scripts\import_real_stage4c.php --mode=live --sources=mzg_t5,mzg_t6,mzg_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=mzg_t5,mzg_t6,mzg_t7 >>"%LOG_FILE%" 2>&1
set "MZG_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:mzg] 結束碼=%MZG_EXIT%
if not "%MZG_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%MZG_EXIT%"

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
