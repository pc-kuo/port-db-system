@echo off
setlocal EnableExtensions

set "PROJECT_DIR=C:\xampp\htdocs\port-db-system"
set "PHP_EXE=C:\xampp\php\php.exe"
set "LOG_DIR=%PROJECT_DIR%\logs"
set "LOG_FILE=%LOG_DIR%\sync_fast.log"
set "LOCK_FILE=%LOG_DIR%\sync_fast.lock"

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
    >>"%LOG_FILE%" echo [%RUN_TS%] Another fast sync job is already running - lock is less than 30 minutes old. Skipping this run. Lock: %LOCK_FILE%
    endlocal & exit /b 0
  )
  >>"%LOG_FILE%" echo [%RUN_TS%] Stale lock detected - older than 30 minutes. Removing stale lock and continuing. Lock: %LOCK_FILE%
  del /f /q "%LOCK_FILE%" >nul 2>&1
)

powershell -NoProfile -ExecutionPolicy Bypass -Command "try { [System.IO.File]::WriteAllText('%LOCK_FILE%', '[' + $env:RUN_TS + '] fast sync run start' + [Environment]::NewLine, (New-Object System.Text.ASCIIEncoding)); exit 0 } catch { exit 1 }"
if errorlevel 1 (
  >>"%LOG_FILE%" echo [%RUN_TS%] Failed to create lock file: %LOCK_FILE%. Aborting this run.
  endlocal & exit /b 1
)

>>"%LOG_FILE%" echo ============================================================
>>"%LOG_FILE%" echo [%RUN_TS%] Starting fast sync - sources 8157, 16826, 16826_in - Asia/Taipei time
>>"%LOG_FILE%" echo --- TWPORT XML live sync: scripts\import_real_stage4c.php --mode=live --sources=8157,16826,16826_in ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\import_real_stage4c.php" --mode=live --sources=8157,16826,16826_in >>"%LOG_FILE%" 2>&1
set "SYNC_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [FastSync] exit code=%SYNC_EXIT%

if exist "%LOCK_FILE%" del /f /q "%LOCK_FILE%" >nul 2>&1

if "%SYNC_EXIT%"=="0" (
  >>"%LOG_FILE%" echo [%RUN_TS%] Fast sync finished successfully, exit code=0
  endlocal & exit /b 0
)

>>"%LOG_FILE%" echo [%RUN_TS%] Fast sync finished with failure, exit code=%SYNC_EXIT%. Please check the log above.
endlocal & exit /b 1
