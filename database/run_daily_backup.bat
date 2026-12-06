@echo off
setlocal EnableExtensions DisableDelayedExpansion

REM ============================================================================
REM BookingOne [BC172 GATE 36] - Automated Daily SQL Backup Runner Wrapper
REM Executes database\run_daily_backup.ps1 (MYSQL_PWD child env only, ZERO CLI
REM password args, --single-transaction --routines --triggers, SHA-256 manifest,
REM icacls ACL restriction, 14-day retention strictly inside backups\automated_daily).
REM ============================================================================

set "PS_SCRIPT=%~dp0run_daily_backup.ps1"

if not exist "%PS_SCRIPT%" (
    echo [ERROR] Backup script not found: %PS_SCRIPT% 1>&2
    exit /b 126
)

powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "%PS_SCRIPT%" %*
set "EXIT_CODE=%ERRORLEVEL%"

endlocal & exit /b %EXIT_CODE%
