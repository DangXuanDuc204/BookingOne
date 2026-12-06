@echo off
setlocal EnableExtensions DisableDelayedExpansion

REM ============================================================================
REM BookingOne [BC174 / WR-BOOK-016] - Hardened Async Email Queue Processor
REM Task: \BookingOne_ProcessEmailQueue (every 5 minutes via silent run_hidden.vbs)
REM Manual default (no args): --dry-run --acquire-lock --batch=20 --transport=smtp --source=manual_bat
REM Safe read-only preview by default; explicit --execute/--apply arguments from
REM Windows Task Scheduler are cleanly forwarded with ZERO secrets in arguments.
REM DB & SMTP credentials are loaded securely from outside-webroot env files.
REM ============================================================================

set "PHP_BIN=C:\xampp\php\php.exe"
set "CRON_SCRIPT=D:\Do_An_Tot_Nghiep\BookingOne\database\cron_process_email_queue.php"
set "LOG_DIR=D:\Do_An_Tot_Nghiep\BookingOne\database\logs"
set "LOG_FILE=%LOG_DIR%\process_email_queue.log"

if not exist "%LOG_DIR%" (
    mkdir "%LOG_DIR%" >nul 2>&1
)

if not exist "%PHP_BIN%" (
    echo [ERROR] PHP binary not found: %PHP_BIN% 1>&2
    exit /b 127
)

if not exist "%CRON_SCRIPT%" (
    echo [ERROR] Cron script not found: %CRON_SCRIPT% 1>&2
    exit /b 126
)

set "HAS_MODE_FLAG=0"
set "HAS_LOCK_FLAG=0"
set "HAS_BATCH_FLAG=0"
set "HAS_TRANSPORT_FLAG=0"
set "HAS_SRC_FLAG=0"
set "IS_HELP=0"

for %%A in (%*) do (
    for /f "tokens=1 delims==" %%K in ("%%~A") do (
        if /I "%%~K"=="--execute" set "HAS_MODE_FLAG=1"
        if /I "%%~K"=="--apply" set "HAS_MODE_FLAG=1"
        if /I "%%~K"=="--dry-run" set "HAS_MODE_FLAG=1"
        if /I "%%~K"=="--acquire-lock" set "HAS_LOCK_FLAG=1"
        if /I "%%~K"=="--no-lock" set "HAS_LOCK_FLAG=1"
        if /I "%%~K"=="--batch" set "HAS_BATCH_FLAG=1"
        if /I "%%~K"=="--batch-size" set "HAS_BATCH_FLAG=1"
        if /I "%%~K"=="--limit" set "HAS_BATCH_FLAG=1"
        if /I "%%~K"=="--transport" set "HAS_TRANSPORT_FLAG=1"
        if /I "%%~K"=="--source" set "HAS_SRC_FLAG=1"
        if /I "%%~K"=="--help" (
            set "HAS_MODE_FLAG=1"
            set "IS_HELP=1"
        )
        if /I "%%~K"=="-h" (
            set "HAS_MODE_FLAG=1"
            set "IS_HELP=1"
        )
    )
)

set "PREFIX_ARGS="
if "%IS_HELP%"=="0" if "%HAS_MODE_FLAG%"=="0" set "PREFIX_ARGS=--dry-run"
if "%IS_HELP%"=="0" if "%HAS_LOCK_FLAG%"=="0" set "PREFIX_ARGS=%PREFIX_ARGS% --acquire-lock"
if "%IS_HELP%"=="0" if "%HAS_BATCH_FLAG%"=="0" set "PREFIX_ARGS=%PREFIX_ARGS% --batch=20"
if "%IS_HELP%"=="0" if "%HAS_TRANSPORT_FLAG%"=="0" set "PREFIX_ARGS=%PREFIX_ARGS% --transport=smtp"
if "%IS_HELP%"=="0" if "%HAS_SRC_FLAG%"=="0" set "PREFIX_ARGS=%PREFIX_ARGS% --source=manual_bat"

"%PHP_BIN%" -f "%CRON_SCRIPT%" -- %PREFIX_ARGS% %*
set "EXIT_CODE=%ERRORLEVEL%"

endlocal & exit /b %EXIT_CODE%
