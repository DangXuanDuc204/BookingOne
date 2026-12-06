@echo off
setlocal EnableExtensions DisableDelayedExpansion

REM ============================================================================
REM BookingOne [BC174 WR-NFR-004 / GATE 36] - Automated Encrypted Daily SQL Backup Wrapper
REM Executes database\run_daily_backup.ps1 with AES-256-GCM AEAD encryption
REM (-Encrypt enabled by default unless -NoEncrypt is explicitly passed),
REM MYSQL_PWD & BO_BACKUP_KEY_FILE child env only (ZERO CLI secrets),
REM --single-transaction --routines --triggers, SHA-256 + round-trip decrypt
REM verification, icacls ACL lock, and 14-day retention inside backups\automated_daily.
REM ============================================================================

set "PS_SCRIPT=%~dp0run_daily_backup.ps1"

if not exist "%PS_SCRIPT%" (
    echo [ERROR] Backup script not found: %PS_SCRIPT% 1>&2
    exit /b 126
)

set "HAS_ENC_FLAG=0"
for %%A in (%*) do (
    if /I "%%~A"=="-Encrypt" set "HAS_ENC_FLAG=1"
    if /I "%%~A"=="-NoEncrypt" set "HAS_ENC_FLAG=1"
)

set "DEFAULT_ARGS="
if "%HAS_ENC_FLAG%"=="0" set "DEFAULT_ARGS=-Encrypt"

powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "%PS_SCRIPT%" %DEFAULT_ARGS% %*
set "EXIT_CODE=%ERRORLEVEL%"

endlocal & exit /b %EXIT_CODE%
