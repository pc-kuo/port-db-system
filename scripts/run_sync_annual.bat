@echo off
setlocal EnableExtensions
chcp 65001 >nul

set "PROJECT_DIR=C:\xampp\htdocs\port-db-system"
set "PHP_EXE=C:\xampp\php\php.exe"
set "LOG_DIR=%PROJECT_DIR%\logs"
set "LOG_FILE=%LOG_DIR%\sync_annual.log"
set "LOCK_FILE=%LOG_DIR%\sync_annual.lock"

cd /d "%PROJECT_DIR%"
if errorlevel 1 (
  echo 無法切換至專案目錄：%PROJECT_DIR%
  exit /b 1
)

if not exist "%LOG_DIR%" mkdir "%LOG_DIR%"

if exist "%LOCK_FILE%" (
  >>"%LOG_FILE%" echo ============================================================
  >>"%LOG_FILE%" echo [%DATE% %TIME%] 已有年報與碼頭同步作業執行中，略過本次排程（lock：%LOCK_FILE%）
  endlocal & exit /b 0
)

>"%LOCK_FILE%" echo [%DATE% %TIME%] PID=%RANDOM% 年報與碼頭同步執行中
if errorlevel 1 (
  >>"%LOG_FILE%" echo [%DATE% %TIME%] 無法建立 lock 檔：%LOCK_FILE%，中止本次排程
  endlocal & exit /b 1
)

>>"%LOG_FILE%" echo ============================================================
>>"%LOG_FILE%" echo [%DATE% %TIME%] 開始執行年報與碼頭官方直連自動同步（Step 1：43488／43479／43490／43480／43489／157870／100783／73218／8133／67140；Step 2：49099 人工魚礁禁漁區，Asia/Taipei 系統時間）

>>"%LOG_FILE%" echo --- Step 1／2：年報與碼頭官方直連同步：scripts\sync_monthly_open_data.php --sources=43488,43479,43490,43480,43489,157870,100783,73218,8133,67140 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\sync_monthly_open_data.php" --sources=43488,43479,43490,43480,43489,157870,100783,73218,8133,67140 >>"%LOG_FILE%" 2>&1
set "STEP1_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [AnnualOpenData] 結束碼=%STEP1_EXIT%

>>"%LOG_FILE%" echo --- Step 2／2：人工魚礁禁漁區官方直連同步：scripts\sync_gis_open_data.php --sources=49099 ---
"%PHP_EXE%" -d error_reporting=E_ALL -d display_errors=1 "%PROJECT_DIR%\scripts\sync_gis_open_data.php" --sources=49099 >>"%LOG_FILE%" 2>&1
set "STEP2_EXIT=%ERRORLEVEL%"
>>"%LOG_FILE%" echo [AnnualGisOpenData] 結束碼=%STEP2_EXIT%

if exist "%LOCK_FILE%" del /f /q "%LOCK_FILE%" >nul 2>&1

set "FINAL_EXIT=0"
if not "%STEP1_EXIT%"=="0" set "FINAL_EXIT=%STEP1_EXIT%"
if not "%STEP2_EXIT%"=="0" if "%FINAL_EXIT%"=="0" set "FINAL_EXIT=%STEP2_EXIT%"

if "%FINAL_EXIT%"=="0" (
  >>"%LOG_FILE%" echo [%DATE% %TIME%] 年報與碼頭同步完成（Step 1 與 Step 2 全部成功，exit code=0）
  endlocal & exit /b 0
)

>>"%LOG_FILE%" echo [%DATE% %TIME%] 年報與碼頭同步完成（部分或全部失敗，Step 1 結束碼=%STEP1_EXIT%、Step 2 結束碼=%STEP2_EXIT%，exit code=%FINAL_EXIT%，請檢查上方日誌）
endlocal & exit /b %FINAL_EXIT%
