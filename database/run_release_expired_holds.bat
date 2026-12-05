@echo off
setlocal EnableExtensions DisableDelayedExpansion

REM ============================================================================
REM BookingOne [BC165 Section 8 / BC167 OA-02] - Hardened Release Expired Holds Runner
REM Task: \BookingOne_ReleaseExpiredHolds
REM Manual default (no args): --dry-run --acquire-lock --max-orders=50 --source=windows_task_scheduler
REM Safe read-only preview by default; explicit --apply arguments (e.g. from Owner-approved
REM Task Scheduler OA-02 after OA-03) are cleanly forwarded with ZERO secrets in arguments.
REM DB credentials are loaded securely from storage_secure_config/db_runtime.local.env (bookingone_app).
REM Enforces all 9 BC165 Section 8 safety criteria via includes/booking-hold-functions.php.
REM ============================================================================

set "PHP_BIN=C:\xampp\php\php.exe"
set "CRON_SCRIPT=D:\Do_An_Tot_Nghiep\BookingOne\database\cron_release_expired_holds.php"
set "LOG_DIR=D:\Do_An_Tot_Nghiep\BookingOne\database\logs"
set "LOG_FILE=%LOG_DIR%\release_expired_holds.log"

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
set "HAS_MAX_FLAG=0"
set "HAS_SRC_FLAG=0"
set "IS_HELP=0"

for %%A in (%*) do (
    for /f "tokens=1 delims==" %%K in ("%%~A") do (
        if /I "%%~K"=="--apply" set "HAS_MODE_FLAG=1"
        if /I "%%~K"=="--dry-run" set "HAS_MODE_FLAG=1"
        if /I "%%~K"=="--acquire-lock" set "HAS_LOCK_FLAG=1"
        if /I "%%~K"=="--no-lock" set "HAS_LOCK_FLAG=1"
        if /I "%%~K"=="--max-orders" set "HAS_MAX_FLAG=1"
        if /I "%%~K"=="--limit" set "HAS_MAX_FLAG=1"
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
if "%IS_HELP%"=="0" if "%HAS_MAX_FLAG%"=="0" set "PREFIX_ARGS=%PREFIX_ARGS% --max-orders=50"
if "%IS_HELP%"=="0" if "%HAS_SRC_FLAG%"=="0" set "PREFIX_ARGS=%PREFIX_ARGS% --source=windows_task_scheduler"

"%PHP_BIN%" -f "%CRON_SCRIPT%" -- %PREFIX_ARGS% %*
set "EXIT_CODE=%ERRORLEVEL%"

endlocal & exit /b %EXIT_CODE%
