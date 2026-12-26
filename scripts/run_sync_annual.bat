@echo off
setlocal EnableExtensions

set "PROJECT_DIR=C:\xampp\htdocs\port-db-system"
set "PHP_EXE=C:\xampp\php\php.exe"
set "LOG_DIR=%PROJECT_DIR%\logs"
set "LOG_FILE=%LOG_DIR%\sync_annual.log"
set "LOCK_FILE=%LOG_DIR%\sync_annual.lock"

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
    >>"%LOG_FILE%" echo [%RUN_TS%] Another annual sync job is already running - lock is less than 30 minutes old. Skipping this run. Lock: %LOCK_FILE%
    endlocal & exit /b 0
  )
  >>"%LOG_FILE%" echo [%RUN_TS%] Stale lock detected - older than 30 minutes. Removing stale lock and continuing. Lock: %LOCK_FILE%
  del /f /q "%LOCK_FILE%" >nul 2>&1
)

powershell -NoProfile -ExecutionPolicy Bypass -Command "try { [System.IO.File]::WriteAllText('%LOCK_FILE%', '[' + $env:RUN_TS + '] annual sync run start' + [Environment]::NewLine, (New-Object System.Text.ASCIIEncoding)); exit 0 } catch { exit 1 }"
if errorlevel 1 (
  >>"%LOG_FILE%" echo [%RUN_TS%] Failed to create lock file: %LOCK_FILE%. Aborting this run.
  endlocal & exit /b 1
)

>>"%LOG_FILE%" echo ============================================================
>>"%LOG_FILE%" echo [%RUN_TS%] Starting annual sync - Step 1: sources 43488, 43479, 43490, 43480, 43489, 157870, 100783, 73218, 8133, 67140 - Step 2: 49099 artificial reefs - Asia/Taipei time

>>"%LOG_FILE%" echo --- Step 1 of 2: annual and berth official sync: scripts\sync_monthly_open_data.php --sources=43488,43479,43490,43480,43489,157870,100783,73218,8133,67140 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\sync_monthly_open_data.php" --sources=43488,43479,43490,43480,43489,157870,100783,73218,8133,67140 >>"%LOG_FILE%" 2>&1
set "STEP1_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [AnnualOpenData] exit code=%STEP1_EXIT%

>>"%LOG_FILE%" echo --- Step 2 of 2: artificial reef official sync: scripts\sync_gis_open_data.php --sources=49099 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\sync_gis_open_data.php" --sources=49099 >>"%LOG_FILE%" 2>&1
set "STEP2_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [AnnualGisOpenData] exit code=%STEP2_EXIT%

if exist "%LOCK_FILE%" del /f /q "%LOCK_FILE%" >nul 2>&1

set "FINAL_EXIT=0"
if not "%STEP1_EXIT%"=="0" set "FINAL_EXIT=%STEP1_EXIT%"
if not "%STEP2_EXIT%"=="0" if "%FINAL_EXIT%"=="0" set "FINAL_EXIT=%STEP2_EXIT%"

if "%FINAL_EXIT%"=="0" (
  >>"%LOG_FILE%" echo [%RUN_TS%] Annual sync finished successfully - Step 1 and Step 2 both succeeded, exit code=0
  endlocal & exit /b 0
)

>>"%LOG_FILE%" echo [%RUN_TS%] Annual sync finished with failure - Step 1 exit code=%STEP1_EXIT%, Step 2 exit code=%STEP2_EXIT%, exit code=%FINAL_EXIT%. Please check the log above.
endlocal & exit /b %FINAL_EXIT%
