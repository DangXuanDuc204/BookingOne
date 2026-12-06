@echo off
setlocal EnableExtensions DisableDelayedExpansion

REM ============================================================================
REM BookingOne [BC164 Section 7 / BC172 GATE 35] - Rolling Calendar Task Scheduler Runner
REM Independent of BookingOne_ReleaseExpiredHolds (NEVER modifies holds task).
REM Defaults: --dry-run --acquire-lock --max-rows=3000 (safe read-only preview).
REM Dynamic Room Types (BC172 GATE 35): When --room-types is NOT passed,
REM   cron_extend_rolling_calendar.php dynamically covers ALL eligible active
REM   public bookable room types (no hardcoded room ID allowlist).
REM Explicit pass-through flags such as --room-types=1,2,3 --max-rows=N are
REM   preserved verbatim when supplied.
REM Write mode (--apply) MUST ONLY be passed after explicit owner approval.
REM ============================================================================

set "PHP_BIN=C:\xampp\php\php.exe"
set "WORK_DIR=D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san"
set "CRON_SCRIPT=%WORK_DIR%\cron_extend_rolling_calendar.php"
set "LOG_DIR=D:\Do_An_Tot_Nghiep\BookingOne\storage\logs"
set "LOG_FILE=%LOG_DIR%\rolling_calendar_scheduler.log"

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

REM Inspect flags without rewriting %* (preserves commas & '=' in explicit --room-types=...)
set "HAS_MODE_FLAG=0"
set "HAS_LOCK_FLAG=0"
set "HAS_MAX_ROWS_FLAG=0"
set "HAS_ROOM_TYPES_FLAG=0"
set "IS_HELP=0"
set "REQ_MODE=dry-run"
for %%A in (%*) do (
    if /I "%%~A"=="--apply" (
        set "HAS_MODE_FLAG=1"
        set "REQ_MODE=apply"
    )
    if /I "%%~A"=="--dry-run" (
        set "HAS_MODE_FLAG=1"
        set "REQ_MODE=dry-run"
    )
    if /I "%%~A"=="--acquire-lock" set "HAS_LOCK_FLAG=1"
    if /I "%%~A"=="--no-lock" set "HAS_LOCK_FLAG=1"
    if /I "%%~A"=="--max-rows" set "HAS_MAX_ROWS_FLAG=1"
    if /I "%%~A"=="--room-types" set "HAS_ROOM_TYPES_FLAG=1"
    if /I "%%~A"=="--room-type-id" set "HAS_ROOM_TYPES_FLAG=1"
    if /I "%%~A"=="--help" (
        set "HAS_MODE_FLAG=1"
        set "IS_HELP=1"
    )
    if /I "%%~A"=="-h" (
        set "HAS_MODE_FLAG=1"
        set "IS_HELP=1"
    )
)

set "ROOM_TYPES_MODE=dynamic_all_eligible"
if "%HAS_ROOM_TYPES_FLAG%"=="1" set "ROOM_TYPES_MODE=explicit_filter"

set "PREFIX_ARGS="
if "%IS_HELP%"=="0" if "%HAS_MODE_FLAG%"=="0" set "PREFIX_ARGS=--dry-run"
if "%IS_HELP%"=="0" if "%HAS_LOCK_FLAG%"=="0" set "PREFIX_ARGS=%PREFIX_ARGS% --acquire-lock"
if "%IS_HELP%"=="0" if "%HAS_MAX_ROWS_FLAG%"=="0" set "PREFIX_ARGS=%PREFIX_ARGS% --max-rows=3000"
if "%IS_HELP%"=="0" set "PREFIX_ARGS=%PREFIX_ARGS% --skip-file-log --runner=windows_task_bat"
set "CLI_ARGS=%PREFIX_ARGS% %*"

set "TMP_OUT=%TEMP%\bo_rolling_cal_%RANDOM%_%RANDOM%.json"
set "TMP_TS=%TEMP%\bo_rolling_ts_%RANDOM%_%RANDOM%.txt"

pushd "%WORK_DIR%" || (
    echo [ERROR] Cannot switch working directory to %WORK_DIR% 1>&2
    exit /b 125
)

REM Record start timestamp in milliseconds via PHP (no parens inside cmd for-loop)
set "START_MS=0"
"%PHP_BIN%" -r "echo (int)round(microtime(true)*1000);" > "%TMP_TS%" 2>nul
if exist "%TMP_TS%" (
    set /p START_MS=<"%TMP_TS%"
    del /f /q "%TMP_TS%" >nul 2>&1
)

"%PHP_BIN%" -f "%CRON_SCRIPT%" -- %CLI_ARGS% > "%TMP_OUT%" 2>&1
set "EXIT_CODE=%ERRORLEVEL%"

REM Append structured JSONL entry (valid JSON per line: timestamp, lock, batch cap, room_types_mode, counts, exit_code) and echo JSON output
if "%IS_HELP%"=="0" (
    "%PHP_BIN%" -r "date_default_timezone_set('Asia/Ho_Chi_Minh'); $outFile=$argv[1]; $logFile=$argv[2]; $exitCode=(int)$argv[3]; $startMs=(int)$argv[4]; $reqMode=$argv[5]; $rtMode=$argv[6]; $endMs=(int)round(microtime(true)*1000); $raw=@file_get_contents($outFile); if($raw===false){$raw='';} $decoded=json_decode($raw,true); $phpDur=(is_array($decoded)&&isset($decoded['duration_ms']))?(int)$decoded['duration_ms']:0; $wallMs=($startMs>0)?max(0,$endMs-$startMs):$phpDur; $entry=['timestamp'=>date('c'),'task'=>'BookingOne_ExtendRollingCalendar','runner'=>'windows_task_bat','mode'=>$reqMode,'scope'=>null,'room_types_mode'=>$rtMode,'exit_code'=>$exitCode,'ok'=>false,'reason'=>'non_json_output','duration_ms'=>$wallMs,'php_duration_ms'=>$phpDur,'raw_bytes'=>strlen($raw)]; if(is_array($decoded)){ $rtFilter=$decoded['room_types_filter']??[]; $effRtMode=empty($rtFilter)?'dynamic_all_eligible':'explicit_filter'; $entry=['timestamp'=>date('c'),'task'=>'BookingOne_ExtendRollingCalendar','runner'=>'windows_task_bat','mode'=>$decoded['mode']??$reqMode,'scope'=>$decoded['scope']??null,'room_types_mode'=>$effRtMode,'exit_code'=>$exitCode,'ok'=>!empty($decoded['ok']),'reason'=>$decoded['reason']??(!empty($decoded['ok'])?'ok':'error'),'lock_name'=>$decoded['policy_summary']['lock_name']??($decoded['lock_name']??'bookingone_rolling_calendar_extend'),'lock_checked'=>$decoded['policy_summary']['lock_checked']??($decoded['lock_checked']??null),'lock_acquired'=>$decoded['policy_summary']['lock_acquired']??($decoded['lock_acquired']??null),'database'=>$decoded['database']??null,'mysql_curdate'=>$decoded['mysql_curdate']??null,'reference_date'=>$decoded['reference_date']??null,'horizon_days'=>$decoded['horizon_days']??null,'horizon_start'=>$decoded['horizon_start']??null,'horizon_end'=>$decoded['horizon_end']??null,'room_types_filter'=>$rtFilter,'max_rows_per_run'=>$decoded['max_rows_per_run']??null,'budget_allocation'=>$decoded['budget_allocation']??null,'total_rows_added'=>$decoded['total_rows_added']??null,'total_rows_deferred'=>$decoded['total_rows_deferred']??null,'batch_limit_reached'=>$decoded['batch_limit_reached']??false,'pricing_added'=>$decoded['pricing']['added']??null,'pricing_skipped'=>$decoded['pricing']['skipped_existing']??null,'pricing_deferred'=>$decoded['pricing']['deferred_by_max_rows']??null,'inventory_added'=>$decoded['inventory']['added']??null,'inventory_skipped'=>$decoded['inventory']['skipped_existing']??null,'inventory_deferred'=>$decoded['inventory']['deferred_by_max_rows']??null,'eligible_rooms'=>$decoded['policy_summary']['eligible_room_count']??null,'ineligible_rooms'=>$decoded['policy_summary']['ineligible_room_count']??null,'duration_ms'=>$wallMs,'php_duration_ms'=>$phpDur]; } $line=json_encode($entry,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL; @file_put_contents($logFile,$line,FILE_APPEND|LOCK_EX); echo $raw;" -- "%TMP_OUT%" "%LOG_FILE%" "%EXIT_CODE%" "%START_MS%" "%REQ_MODE%" "%ROOM_TYPES_MODE%"
) else (
    type "%TMP_OUT%"
)

if exist "%TMP_OUT%" del /f /q "%TMP_OUT%" >nul 2>&1
popd

endlocal & exit /b %EXIT_CODE%
