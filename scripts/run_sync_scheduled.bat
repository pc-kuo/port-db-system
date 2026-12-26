@echo off
setlocal EnableExtensions

set "PROJECT_DIR=C:\xampp\htdocs\port-db-system"
set "PHP_EXE=C:\xampp\php\php.exe"
set "LOG_DIR=%PROJECT_DIR%\logs"
set "LOG_FILE=%LOG_DIR%\sync_scheduled.log"
set "LOCK_FILE=%LOG_DIR%\sync_scheduled.lock"

for /f "usebackq delims=" %%T in (`powershell -NoProfile -ExecutionPolicy Bypass -Command "Get-Date -Format o"`) do set "RUN_TS=%%T"
if not defined RUN_TS set "RUN_TS=unknown-start-time"

cd /d "%PROJECT_DIR%"
if errorlevel 1 (
  echo Failed to switch to project directory: %PROJECT_DIR%
  exit /b 1
)

if not exist "%LOG_DIR%" mkdir "%LOG_DIR%"

if exist "%LOCK_FILE%" (
  powershell -NoProfile -ExecutionPolicy Bypass -Command "$f = Get-Item -LiteralPath '%LOCK_FILE%' -ErrorAction SilentlyContinue; if ($f -and ((Get-Date) - $f.LastWriteTime).TotalMinutes -ge 30) { exit 0 } else { exit 1 }"
  if errorlevel 1 (
    >>"%LOG_FILE%" echo [%RUN_TS%] Another scheduled sync job is already running - lock is less than 30 minutes old. Skipping this run. Lock: %LOCK_FILE%
    endlocal & exit /b 0
  )
  >>"%LOG_FILE%" echo [%RUN_TS%] Stale lock detected - older than 30 minutes. Removing stale lock and continuing. Lock: %LOCK_FILE%
  del /f /q "%LOCK_FILE%" >nul 2>&1
)

powershell -NoProfile -ExecutionPolicy Bypass -Command "try { [System.IO.File]::WriteAllText('%LOCK_FILE%', '[' + $env:RUN_TS + '] scheduled sync run start' + [Environment]::NewLine, (New-Object System.Text.ASCIIEncoding)); exit 0 } catch { exit 1 }"
if errorlevel 1 (
  >>"%LOG_FILE%" echo [%RUN_TS%] Failed to create lock file: %LOCK_FILE%. Aborting this run.
  endlocal & exit /b 1
)

>>"%LOG_FILE%" echo ============================================================
>>"%LOG_FILE%" echo [%RUN_TS%] Starting scheduled sync - Open-Meteo 9 ports + TWPORT XML 2 ports + 7 ports type 5/6/7 + CWA marine observations - Asia/Taipei time
>>"%LOG_FILE%" echo --- Open-Meteo weather and marine sync: scripts\sync_open_data.php ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\sync_open_data.php" >>"%LOG_FILE%" 2>&1
set "OM_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [Open-Meteo] exit code=%OM_EXIT%

>>"%LOG_FILE%" echo --- TWPORT XML live sync for Keelung existing sources: scripts\import_real_stage4c.php --mode=live --sources=17017,17018 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=17017,17018 >>"%LOG_FILE%" 2>&1
set "TW_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:KEL] exit code=%TW_EXIT%

>>"%LOG_FILE%" echo --- TWPORT XML live sync for Taipei Port type 5/6/7: scripts\import_real_stage4c.php --mode=live --sources=tpe_t5,tpe_t6,tpe_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=tpe_t5,tpe_t6,tpe_t7 >>"%LOG_FILE%" 2>&1
set "TPE_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:tpe] exit code=%TPE_EXIT%
if not "%TPE_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%TPE_EXIT%"

>>"%LOG_FILE%" echo --- TWPORT XML live sync for Taichung Port type 5/6/7: scripts\import_real_stage4c.php --mode=live --sources=txg_t5,txg_t6,txg_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=txg_t5,txg_t6,txg_t7 >>"%LOG_FILE%" 2>&1
set "TXG_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:txg] exit code=%TXG_EXIT%
if not "%TXG_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%TXG_EXIT%"

>>"%LOG_FILE%" echo --- TWPORT XML live sync for Hualien Port type 5/6/7: scripts\import_real_stage4c.php --mode=live --sources=hun_t5,hun_t6,hun_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=hun_t5,hun_t6,hun_t7 >>"%LOG_FILE%" 2>&1
set "HUN_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:hun] exit code=%HUN_EXIT%
if not "%HUN_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%HUN_EXIT%"

>>"%LOG_FILE%" echo --- TWPORT XML live sync for Suao Port type 5/6/7: scripts\import_real_stage4c.php --mode=live --sources=suo_t5,suo_t6,suo_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=suo_t5,suo_t6,suo_t7 >>"%LOG_FILE%" 2>&1
set "SUO_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:suo] exit code=%SUO_EXIT%
if not "%SUO_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%SUO_EXIT%"

>>"%LOG_FILE%" echo --- TWPORT XML live sync for Anping Port type 5/6/7: scripts\import_real_stage4c.php --mode=live --sources=apg_t5,apg_t6,apg_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=apg_t5,apg_t6,apg_t7 >>"%LOG_FILE%" 2>&1
set "APG_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:apg] exit code=%APG_EXIT%
if not "%APG_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%APG_EXIT%"

>>"%LOG_FILE%" echo --- TWPORT XML live sync for Budai Port type 5/6/7: scripts\import_real_stage4c.php --mode=live --sources=put_t5,put_t6,put_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=put_t5,put_t6,put_t7 >>"%LOG_FILE%" 2>&1
set "PUT_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:put] exit code=%PUT_EXIT%
if not "%PUT_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%PUT_EXIT%"

>>"%LOG_FILE%" echo --- TWPORT XML live sync for Penghu Port type 5/6/7: scripts\import_real_stage4c.php --mode=live --sources=mzg_t5,mzg_t6,mzg_t7 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=mzg_t5,mzg_t6,mzg_t7 >>"%LOG_FILE%" 2>&1
set "MZG_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [TWPort:mzg] exit code=%MZG_EXIT%
if not "%MZG_EXIT%"=="0" if "%TW_EXIT%"=="0" set "TW_EXIT=%MZG_EXIT%"

>>"%LOG_FILE%" echo --- CWA marine observations sync: scripts\sync_cwa_observations.php ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\sync_cwa_observations.php" >>"%LOG_FILE%" 2>&1
set "CWA_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [CWA] exit code=%CWA_EXIT%

if exist "%LOCK_FILE%" del /f /q "%LOCK_FILE%" >nul 2>&1

if "%OM_EXIT%"=="0" if "%TW_EXIT%"=="0" if "%CWA_EXIT%"=="0" (
  >>"%LOG_FILE%" echo [%RUN_TS%] Scheduled sync finished successfully - Open-Meteo exit code=0, TWPort exit code=0, CWA exit code=0
  endlocal & exit /b 0
)

>>"%LOG_FILE%" echo [%RUN_TS%] Scheduled sync finished with failure - Open-Meteo exit code=%OM_EXIT%, TWPort exit code=%TW_EXIT%, CWA exit code=%CWA_EXIT%. Please check the log above.
endlocal & exit /b 1
