[CmdletBinding()]
param(
    [switch]$SkipApache,
    [switch]$SkipMySql,
    [switch]$SkipAI,
    [Alias('RestartFlask')]
    [switch]$RestartAI,
    [switch]$StatusOnly,
    [switch]$Json
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $MyInvocation.MyCommand.Path
$logDir = Join-Path $root 'runtime_logs'
if (-not $StatusOnly) {
    New-Item -ItemType Directory -Force -Path $logDir | Out-Null
}

$officialDbName    = 'ql_datphongkhachsan'
$officialFlaskPort = 5000
$officialWebUrl    = 'http://localhost/BookingOne/'
$healthUrl         = "http://127.0.0.1:$officialFlaskPort/api/health"
$mysqldExe         = 'C:\xampp\mysql\bin\mysqld.exe'
$mysqlIni          = 'C:\xampp\mysql\bin\my.ini'
$httpdExe          = 'C:\xampp\apache\bin\httpd.exe'
$phpExe            = 'C:\xampp\php\php.exe'
$aiDir             = Join-Path $root 'BookingOne_AI'
$wsgiScript        = Join-Path $aiDir 'wsgi.py'
$dbRuntimeEnvFile  = Join-Path $root 'storage_secure_config\db_runtime.local.env'
$ipnGatewayScript  = Join-Path $root 'tools\vnpay_ipn_gateway.py'
$stdoutLog         = Join-Path $logDir 'flask.stdout.log'
$stderrLog         = Join-Path $logDir 'flask.stderr.log'
$flaskLogFile      = Join-Path $logDir 'flask.log'

function Read-BookingOneEnvFile([string]$Path) {
    $map = @{}
    if (-not $Path -or -not (Test-Path -LiteralPath $Path)) {
        return $map
    }
    try {
        foreach ($rawLine in (Get-Content -LiteralPath $Path -Encoding UTF8 -ErrorAction Stop)) {
            $line = ($rawLine -replace "^\uFEFF", "").Trim()
            if (-not $line -or $line.StartsWith('#') -or ($line.IndexOf('=') -lt 1)) {
                continue
            }
            $parts = $line.Split('=', 2)
            $k = $parts[0].Trim()
            $v = $parts[1].Trim().Trim('"').Trim("'")
            if ($k) {
                $map[$k] = $v
            }
        }
    } catch {
        return @{}
    }
    return $map
}

function Get-PortBindAddresses([int]$Port) {
    $conns = Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue
    if (-not $conns) { return @() }
    return @($conns | Select-Object -ExpandProperty LocalAddress -Unique | Sort-Object)
}

function Test-LoopbackOnly([string[]]$Addresses) {
    if (-not $Addresses -or $Addresses.Count -eq 0) { return $false }
    foreach ($addr in $Addresses) {
        if ($addr -ne '127.0.0.1' -and $addr -ne '::1') {
            return $false
        }
    }
    return $true
}

function Test-HttpStatusCode([string]$Url, [int]$TimeoutSec = 4) {
    try {
        $resp = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec $TimeoutSec -ErrorAction Stop
        return [int]$resp.StatusCode
    } catch {
        if ($_.Exception.Response) {
            return [int]$_.Exception.Response.StatusCode
        }
        return 0
    }
}

function Get-RuntimeSecuritySurface([string]$ProjectRoot, [string]$DbEnvPath, [string]$GatewayScript, [string]$MySqlIniPath, [int]$FlaskPort) {
    $apacheAddrs  = @(Get-PortBindAddresses 80)
    $mariadbAddrs = @(Get-PortBindAddresses 3306)
    $flaskAddrs   = @(Get-PortBindAddresses $FlaskPort)
    $gwAddrs      = @(Get-PortBindAddresses 8090)

    $myIniBind = 'unconfigured_wildcard'
    if (Test-Path -LiteralPath $MySqlIniPath) {
        $bindMatch = Select-String -Path $MySqlIniPath -Pattern '^\s*bind-address\s*=\s*(.+)$' -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($bindMatch) {
            $myIniBind = $bindMatch.Matches[0].Groups[1].Value.Trim().Trim('"').Trim("'")
        }
    }

    $gwPresent = Test-Path -LiteralPath $GatewayScript
    $gwStaticOk = $false
    $gwListenHost = $null
    $gwListenPort = $null
    $gwAllowedPaths = @()
    if ($gwPresent) {
        $gwRaw = Get-Content -LiteralPath $GatewayScript -Raw -Encoding UTF8 -ErrorAction SilentlyContinue
        if ($gwRaw -match 'LISTEN_HOST\s*=\s*"([^"]+)"') { $gwListenHost = $Matches[1] }
        if ($gwRaw -match 'LISTEN_PORT\s*=\s*(\d+)') { $gwListenPort = [int]$Matches[1] }
        if ($gwRaw -match 'ALLOWED_PATHS\s*=\s*\{([^}]+)\}') {
            $gwAllowedPaths = @([regex]::Matches($Matches[1], '"([^"]+)"') | ForEach-Object { $_.Groups[1].Value })
        }
        $expectedSet = @('/BookingOne/vnpay-ipn.php', '/BookingOne/vnpay-return.php')
        $hasExactAllowed = ($gwAllowedPaths.Count -eq 2) -and
            ($gwAllowedPaths -contains $expectedSet[0]) -and
            ($gwAllowedPaths -contains $expectedSet[1])
        $hasDeny403 = ($gwRaw -match '_deny\(403\)') -and ($gwRaw -match 'do_POST')
        $gwStaticOk = ($gwListenHost -eq '127.0.0.1') -and ($gwListenPort -eq 8090) -and $hasExactAllowed -and $hasDeny403
    }

    $gwLiveProbes = $null
    if ($gwAddrs.Count -gt 0) {
        $pAdmin = Test-HttpStatusCode 'http://127.0.0.1:8090/admin/' 3
        $pPma   = Test-HttpStatusCode 'http://127.0.0.1:8090/phpmyadmin/' 3
        $pEnv   = Test-HttpStatusCode 'http://127.0.0.1:8090/BookingOne/.env' 3
        $gwLiveProbes = [PSCustomObject]@{
            admin_status      = $pAdmin
            phpmyadmin_status = $pPma
            dotenv_status     = $pEnv
            all_blocked_403   = ($pAdmin -eq 403 -and $pPma -eq 403 -and $pEnv -eq 403)
        }
    }

    $webDotEnvStatus = if ($apacheAddrs.Count -gt 0) { Test-HttpStatusCode 'http://127.0.0.1/BookingOne/.env' 3 } else { 0 }
    $webSecureCfgStatus = if ($apacheAddrs.Count -gt 0) { Test-HttpStatusCode 'http://127.0.0.1/storage_secure_config/db_runtime.local.env' 3 } else { 0 }

    return [PSCustomObject]@{
        db_runtime_env_present     = (Test-Path -LiteralPath $DbEnvPath)
        db_runtime_env_outside_web = $true
        bind_interfaces            = [PSCustomObject]@{
            apache_80    = [PSCustomObject]@{ addresses = $apacheAddrs; loopback_only = (Test-LoopbackOnly $apacheAddrs) }
            mariadb_3306 = [PSCustomObject]@{ addresses = $mariadbAddrs; loopback_only = (Test-LoopbackOnly $mariadbAddrs); my_ini_bind_address = $myIniBind }
            flask_5000   = [PSCustomObject]@{ addresses = $flaskAddrs; loopback_only = (Test-LoopbackOnly $flaskAddrs) }
            ipn_gw_8090  = [PSCustomObject]@{ addresses = $gwAddrs; running = ($gwAddrs.Count -gt 0); loopback_only = (Test-LoopbackOnly $gwAddrs) }
        }
        web_secret_isolation       = [PSCustomObject]@{
            dotenv_http_status        = $webDotEnvStatus
            secure_config_http_status = $webSecureCfgStatus
            isolated_ok               = (($webDotEnvStatus -eq 403) -and ($webSecureCfgStatus -in @(403, 404)))
        }
        vnpay_ipn_gateway          = [PSCustomObject]@{
            script_present            = $gwPresent
            listen_host               = $gwListenHost
            listen_port               = $gwListenPort
            allowed_paths             = $gwAllowedPaths
            static_isolation_verified = $gwStaticOk
            live_probes               = $gwLiveProbes
        }
    }
}

function Test-PortListening([int]$Port) {
    return [bool](Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue)
}

function Get-PortPids([int]$Port) {
    $conns = Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue
    if (-not $conns) { return @() }
    return @($conns | Select-Object -ExpandProperty OwningProcess -Unique)
}

function Resolve-PythonExecutable {
    $candidates = @()
    $cmdAll = Get-Command python -All -ErrorAction SilentlyContinue
    foreach ($c in $cmdAll) {
        if ($c.Source -and ($c.Source -notlike '*WindowsApps*')) {
            $candidates += $c.Source
        }
    }
    $localApp = $env:LOCALAPPDATA
    if ($localApp) {
        $glob = Get-ChildItem -Path (Join-Path $localApp 'Programs\Python\Python*\python.exe') -ErrorAction SilentlyContinue | Sort-Object FullName -Descending
        foreach ($g in $glob) {
            $candidates += $g.FullName
        }
    }
    foreach ($cand in ($candidates | Select-Object -Unique)) {
        if (Test-Path -LiteralPath $cand) {
            return $cand
        }
    }
    return 'python'
}

function Test-PythonDependencies([string]$PythonBin) {
    $pyCode = @'
import importlib, importlib.metadata, json, sys
required = ["flask", "flask_cors", "waitress", "xgboost", "sklearn", "joblib", "numpy", "pandas", "tzdata"]
optional = ["pymysql"]
versions = {}
missing = []
for mod in required:
    try:
        importlib.import_module(mod)
        pkg = {"flask_cors": "Flask-Cors", "sklearn": "scikit-learn"}.get(mod, mod)
        try:
            versions[mod] = importlib.metadata.version(pkg)
        except Exception:
            versions[mod] = "installed"
    except Exception:
        missing.append(mod)
opt_status = {}
for mod in optional:
    try:
        importlib.import_module(mod)
        opt_status[mod] = True
    except Exception:
        opt_status[mod] = False
print(json.dumps({
    "python_executable": sys.executable,
    "python_version": sys.version.split()[0],
    "versions": versions,
    "missing_required": missing,
    "optional": opt_status,
    "ok": len(missing) == 0
}))
'@
    try {
        $raw = ($pyCode | & $PythonBin - 2>$null) -join "`n"
        if ($LASTEXITCODE -eq 0 -and $raw) {
            return ($raw | ConvertFrom-Json)
        }
    } catch {
    }
    return [PSCustomObject]@{
        python_executable = $PythonBin
        python_version    = $null
        versions          = [PSCustomObject]@{}
        missing_required  = @('python_runtime')
        optional          = [PSCustomObject]@{}
        ok                = $false
    }
}

function Invoke-FlaskHealthCheck([string]$Url, [int]$TimeoutSec = 5) {
    try {
        $resp = Invoke-RestMethod -Uri $Url -Method Get -TimeoutSec $TimeoutSec -ErrorAction Stop
        return $resp
    } catch {
        return $null
    }
}

function Test-FlaskHealthValid($Health, [string]$ExpectedDb) {
    if (-not $Health) { return $false }
    if ($Health.status -ne 'healthy') { return $false }
    if ($Health.database_name -ne $ExpectedDb) { return $false }
    if (-not $Health.mysql_session_tz -or $Health.mysql_session_tz -ne '+07:00') { return $false }
    return $true
}

function Invoke-WebHealthCheck([string]$Url, [int]$TimeoutSec = 5) {
    try {
        $r = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec $TimeoutSec -ErrorAction Stop
        return [PSCustomObject]@{
            ok          = ($r.StatusCode -eq 200)
            status_code = [int]$r.StatusCode
            bytes       = [int]$r.Content.Length
            error       = $null
        }
    } catch {
        return [PSCustomObject]@{
            ok          = $false
            status_code = 0
            bytes       = 0
            error       = $_.Exception.Message
        }
    }
}

function Invoke-MySqlPdoCheck([string]$PhpBin, [string]$ProjectRoot, [string]$ExpectedDb) {
    if (-not (Test-Path -LiteralPath $PhpBin)) {
        return [PSCustomObject]@{ ok = $false; db = $null; session_tz = $null; mysql_now = $null; error = 'php.exe not found' }
    }
    $dbCfg = (Join-Path $ProjectRoot 'booking_khach_san\config\database.php').Replace('\', '/')
    $dbCls = (Join-Path $ProjectRoot 'booking_khach_san\classes\Database.php').Replace('\', '/')
    $phpScript = @"
<?php
require '$dbCfg';
require '$dbCls';
`$pdo = (new Database())->getConnection();
`$r = `$pdo->query("SELECT DATABASE() AS db, CURRENT_USER() AS cur_user, @@session.time_zone AS tz, DATE_FORMAT(NOW(),'%Y-%m-%d %H:%i:%s') AS now_dt")->fetch(PDO::FETCH_ASSOC);
`$r['env_source'] = defined('BOOKINGONE_DB_ENV_SOURCE') ? BOOKINGONE_DB_ENV_SOURCE : 'unknown';
echo json_encode(`$r);
"@
    try {
        $raw = ($phpScript | & $PhpBin 2>$null) -join "`n"
        if ($LASTEXITCODE -eq 0 -and $raw) {
            $parsed = $raw | ConvertFrom-Json
            $ok = ($parsed.db -eq $ExpectedDb) -and ($parsed.tz -eq '+07:00')
            return [PSCustomObject]@{
                ok           = $ok
                db           = $parsed.db
                current_user = $parsed.cur_user
                env_source   = $parsed.env_source
                session_tz   = $parsed.tz
                mysql_now    = $parsed.now_dt
                error        = if ($ok) { $null } else { "Unexpected DB ($($parsed.db)) or TZ ($($parsed.tz))" }
            }
        }
    } catch {
        return [PSCustomObject]@{ ok = $false; db = $null; current_user = $null; env_source = $null; session_tz = $null; mysql_now = $null; error = $_.Exception.Message }
    }
    return [PSCustomObject]@{ ok = $false; db = $null; current_user = $null; env_source = $null; session_tz = $null; mysql_now = $null; error = 'MySQL PDO check failed' }
}

function Get-BookingOneTaskStatus([string[]]$TaskNames) {
    $results = @()
    foreach ($tn in $TaskNames) {
        $task = Get-ScheduledTask -TaskName $tn -ErrorAction SilentlyContinue | Select-Object -First 1
        if (-not $task) {
            $results += [PSCustomObject]@{
                task_name        = $tn
                registered       = $false
                state            = 'NotRegistered'
                last_run_time    = $null
                last_task_result = $null
                next_run_time    = $null
            }
            continue
        }
        $info = Get-ScheduledTaskInfo -TaskName $task.TaskName -TaskPath $task.TaskPath -ErrorAction SilentlyContinue
        $lastRun = if ($info -and $info.LastRunTime -and $info.LastRunTime.Year -gt 1999) { $info.LastRunTime.ToString('dd/MM/yyyy HH:mm:ss') } else { 'Never' }
        $nextRun = if ($info -and $info.NextRunTime -and $info.NextRunTime.Year -gt 1999) { $info.NextRunTime.ToString('dd/MM/yyyy HH:mm:ss') } else { 'None' }
        $results += [PSCustomObject]@{
            task_name        = $task.TaskName
            registered       = $true
            state            = [string]$task.State
            last_run_time    = $lastRun
            last_task_result = if ($info) { [int]$info.LastTaskResult } else { $null }
            next_run_time    = $nextRun
        }
    }
    return $results
}

function Stop-FlaskOnPort([int]$Port, [int]$WaitReleaseSec = 6) {
    $pids = Get-PortPids $Port
    foreach ($pidToStop in $pids) {
        $proc = Get-Process -Id $pidToStop -ErrorAction SilentlyContinue
        if ($proc -and $proc.ProcessName -like 'python*') {
            Stop-Process -Id $pidToStop -Force -ErrorAction SilentlyContinue
        }
    }
    $deadline = (Get-Date).AddSeconds($WaitReleaseSec)
    while ((Test-PortListening $Port) -and ((Get-Date) -lt $deadline)) {
        Start-Sleep -Milliseconds 250
    }
}

$pythonBin = Resolve-PythonExecutable
$pyCheck = Test-PythonDependencies $pythonBin
$phpCliPresent = Test-Path -LiteralPath $phpExe
$actionsTaken = @()

# 1. Start or verify MariaDB (:3306)
if (-not $StatusOnly -and -not $SkipMySql -and -not (Test-PortListening 3306)) {
    if (-not (Test-Path -LiteralPath $mysqldExe)) {
        Write-Error "MariaDB executable not found at $mysqldExe"
        exit 1
    }
    Start-Process -FilePath $mysqldExe -ArgumentList "--defaults-file=$mysqlIni", '--standalone' -WindowStyle Hidden
    $actionsTaken += 'started_mariadb'
    for ($i = 1; $i -le 15; $i++) {
        if (Test-PortListening 3306) { break }
        Start-Sleep -Seconds 1
    }
}

# 2. Start or verify Apache (:80)
if (-not $StatusOnly -and -not $SkipApache -and -not (Test-PortListening 80)) {
    if (-not (Test-Path -LiteralPath $httpdExe)) {
        Write-Error "Apache executable not found at $httpdExe"
        exit 1
    }
    Start-Process -FilePath $httpdExe -WindowStyle Hidden
    $actionsTaken += 'started_apache'
    for ($i = 1; $i -le 10; $i++) {
        if (Test-PortListening 80) { break }
        Start-Sleep -Seconds 1
    }
}

# 3. Verify or start/recover official Flask AI (:5000)
$health = $null
if (-not $SkipAI) {
    if ($StatusOnly) {
        if (Test-PortListening $officialFlaskPort) {
            $health = Invoke-FlaskHealthCheck $healthUrl 5
        }
    } else {
        if (-not $pyCheck.ok) {
            $missingStr = ($pyCheck.missing_required -join ', ')
            Write-Error "Python AI dependency check failed (python=$pythonBin, missing=$missingStr)."
            exit 1
        }
        if (-not (Test-Path -LiteralPath $wsgiScript)) {
            Write-Error "Official Flask WSGI script not found at $wsgiScript"
            exit 1
        }

        $needStartAi = $false
        if ($RestartAI -and (Test-PortListening $officialFlaskPort)) {
            Stop-FlaskOnPort $officialFlaskPort
            $actionsTaken += 'stopped_flask_for_restart'
            $needStartAi = $true
        } elseif (Test-PortListening $officialFlaskPort) {
            $existingHealth = Invoke-FlaskHealthCheck $healthUrl 5
            if (Test-FlaskHealthValid $existingHealth $officialDbName) {
                $health = $existingHealth
            } else {
                # Stale/dead or wrong-DB listener on :5000 -> clean recovery restart
                Stop-FlaskOnPort $officialFlaskPort
                $actionsTaken += 'recovered_unhealthy_flask'
                $needStartAi = $true
            }
        } else {
            $needStartAi = $true
        }

        if ($needStartAi) {
            # Strictly pin official Flask AI to main DB ql_datphongkhachsan on port 5000 (+07:00)
            # and pass outside-webroot least-privilege read-only DB runtime env (AI_DB_USER/AI_DB_PASS).
            # IMPORTANT on Windows CRT: do NOT set $env:TZ = 'Asia/Ho_Chi_Minh' (CRT falls back to UTC);
            # clear any inherited TZ and use BOOKINGONE_TIMEZONE for Python ZoneInfo('Asia/Ho_Chi_Minh').
            Remove-Item Env:TZ -ErrorAction SilentlyContinue
            $env:DB_HOST             = '127.0.0.1'
            $env:DB_NAME             = $officialDbName
            $env:FLASK_HOST          = '127.0.0.1'
            $env:FLASK_PORT          = [string]$officialFlaskPort
            if (-not $env:WAITRESS_THREADS) {
                $env:WAITRESS_THREADS = '8'
            }
            $env:BOOKINGONE_TIMEZONE = 'Asia/Ho_Chi_Minh'
            $env:PYTHONIOENCODING    = 'utf-8'
            $env:PYTHONUNBUFFERED    = '1'
            $env:BOOKINGONE_LOG_FILE = $flaskLogFile
            if (Test-Path -LiteralPath $dbRuntimeEnvFile) {
                $env:BOOKINGONE_DB_ENV_FILE = $dbRuntimeEnvFile
                $dbRuntimeMap = Read-BookingOneEnvFile $dbRuntimeEnvFile
                if ($dbRuntimeMap.ContainsKey('AI_DB_HOST') -and $dbRuntimeMap['AI_DB_HOST']) {
                    $env:AI_DB_HOST = $dbRuntimeMap['AI_DB_HOST']
                }
                if ($dbRuntimeMap.ContainsKey('AI_DB_NAME') -and $dbRuntimeMap['AI_DB_NAME']) {
                    $env:AI_DB_NAME = $dbRuntimeMap['AI_DB_NAME']
                }
                if ($dbRuntimeMap.ContainsKey('AI_DB_USER') -and $dbRuntimeMap['AI_DB_USER']) {
                    $env:AI_DB_USER = $dbRuntimeMap['AI_DB_USER']
                    $env:AI_DB_PASS = if ($dbRuntimeMap.ContainsKey('AI_DB_PASS')) { $dbRuntimeMap['AI_DB_PASS'] } else { '' }
                    # Least privilege: clear RW app creds from Flask child env when AI_DB_USER is active
                    Remove-Item Env:DB_USER -ErrorAction SilentlyContinue
                    Remove-Item Env:DB_PASS -ErrorAction SilentlyContinue
                }
            }

            Start-Process -FilePath $pythonBin `
                -ArgumentList @($wsgiScript) `
                -WorkingDirectory $aiDir `
                -WindowStyle Hidden `
                -RedirectStandardOutput $stdoutLog `
                -RedirectStandardError $stderrLog | Out-Null
            $actionsTaken += 'started_flask_ai_waitress'

            for ($attempt = 1; $attempt -le 20; $attempt++) {
                $resp = Invoke-FlaskHealthCheck $healthUrl 5
                if (Test-FlaskHealthValid $resp $officialDbName) {
                    $health = $resp
                    break
                }
                Start-Sleep -Seconds 1
            }
        }
    }
}

# 4. Run live verification probes (strictly read-only)
$apacheListening = Test-PortListening 80
$mysqlListening  = Test-PortListening 3306
$flaskListening  = Test-PortListening $officialFlaskPort
$mysqlCheck      = if ($mysqlListening) { Invoke-MySqlPdoCheck $phpExe $root $officialDbName } else { [PSCustomObject]@{ ok = $false; db = $null; session_tz = $null; mysql_now = $null; error = 'Port 3306 not listening' } }
$webCheck        = if ($apacheListening) { Invoke-WebHealthCheck $officialWebUrl 5 } else { [PSCustomObject]@{ ok = $false; status_code = 0; bytes = 0; error = 'Port 80 not listening' } }
$flaskValid      = if ($SkipAI) { $true } else { Test-FlaskHealthValid $health $officialDbName }
$tasks           = Get-BookingOneTaskStatus @('BookingOne_ExtendRollingCalendar', 'BookingOne_ReleaseExpiredHolds')
$securitySurface = Get-RuntimeSecuritySurface $root $dbRuntimeEnvFile $ipnGatewayScript $mysqlIni $officialFlaskPort

$overallOk = $pyCheck.ok `
    -and ($SkipMySql -or ($mysqlListening -and $mysqlCheck.ok)) `
    -and ($SkipApache -or ($apacheListening -and $webCheck.ok)) `
    -and ($SkipAI -or ($flaskListening -and $flaskValid))

$summary = [PSCustomObject]@{
    mode           = if ($StatusOnly) { 'status_only' } else { 'ensure_running' }
    checked_at     = (Get-Date).ToString('yyyy-MM-ddTHH:mm:ssK')
    overall_ok     = $overallOk
    actions_taken  = $actionsTaken
    apache         = [PSCustomObject]@{
        port_80_listening = $apacheListening
        pids              = @(Get-PortPids 80)
        url               = $officialWebUrl
        http_status       = $webCheck.status_code
        response_bytes    = $webCheck.bytes
        ok                = ($SkipApache -or ($apacheListening -and $webCheck.ok))
        error             = $webCheck.error
    }
    mariadb        = [PSCustomObject]@{
        port_3306_listening = $mysqlListening
        pids                = @(Get-PortPids 3306)
        expected_db         = $officialDbName
        connected_db        = $mysqlCheck.db
        php_current_user    = $mysqlCheck.current_user
        php_env_source      = $mysqlCheck.env_source
        session_tz          = $mysqlCheck.session_tz
        mysql_now           = $mysqlCheck.mysql_now
        ok                  = ($SkipMySql -or ($mysqlListening -and $mysqlCheck.ok))
        error               = $mysqlCheck.error
    }
    python_ai_deps = [PSCustomObject]@{
        python_executable = $pyCheck.python_executable
        python_version    = $pyCheck.python_version
        xgboost_version   = if ($pyCheck.versions.PSObject.Properties['xgboost']) { $pyCheck.versions.xgboost } else { $null }
        flask_version     = if ($pyCheck.versions.PSObject.Properties['flask']) { $pyCheck.versions.flask } else { $null }
        waitress_version  = if ($pyCheck.versions.PSObject.Properties['waitress']) { $pyCheck.versions.waitress } else { $null }
        sklearn_version   = if ($pyCheck.versions.PSObject.Properties['sklearn']) { $pyCheck.versions.sklearn } else { $null }
        php_pdo_bridge    = $phpCliPresent
        missing_required  = $pyCheck.missing_required
        ok                = [bool]$pyCheck.ok
    }
    flask_ai       = [PSCustomObject]@{
        port_5000_listening = $flaskListening
        pids                = @(Get-PortPids $officialFlaskPort)
        wsgi_server         = 'waitress'
        entrypoint          = 'BookingOne_AI/wsgi.py'
        health_url          = $healthUrl
        status              = if ($health) { $health.status } else { 'unreachable' }
        database_name       = if ($health) { $health.database_name } else { $null }
        mysql_session_tz    = if ($health) { $health.mysql_session_tz } else { $null }
        server_timezone     = if ($health) { $health.server_timezone } else { $null }
        server_time         = if ($health) { $health.server_time } else { $null }
        total_room_types    = if ($health) { $health.total_room_types } else { $null }
        ok                  = ($SkipAI -or ($flaskListening -and $flaskValid))
    }
    scheduler_tasks  = $tasks
    security_surface = $securitySurface
}

if ($Json) {
    $summary | ConvertTo-Json -Depth 7
} else {
    Write-Host '================ BookingOne Unified Stack Status ================'
    Write-Host ("Mode          : {0} ({1})" -f $summary.mode, $summary.checked_at)
    Write-Host ("Apache (:80)  : Listening={0}, HTTP={1} ({2} B), URL={3}" -f $summary.apache.port_80_listening, $summary.apache.http_status, $summary.apache.response_bytes, $summary.apache.url)
    Write-Host ("MariaDB (:3306): Listening={0}, DB={1}, User={2}, EnvSource={3}, SessionTZ={4}, Now={5}" -f $summary.mariadb.port_3306_listening, $summary.mariadb.connected_db, $summary.mariadb.php_current_user, $summary.mariadb.php_env_source, $summary.mariadb.session_tz, $summary.mariadb.mysql_now)
    Write-Host ("Python & AI   : OK={0}, Python={1}, XGBoost={2}, Flask={3}, Waitress={4}, Sklearn={5}, PhpPdoBridge={6}" -f $summary.python_ai_deps.ok, $summary.python_ai_deps.python_version, $summary.python_ai_deps.xgboost_version, $summary.python_ai_deps.flask_version, $summary.python_ai_deps.waitress_version, $summary.python_ai_deps.sklearn_version, $summary.python_ai_deps.php_pdo_bridge)
    Write-Host ("Flask AI (:5000): Listening={0}, Status={1}, DB={2}, MySQLTZ={3}, ServerTime={4}, RoomTypes={5}" -f $summary.flask_ai.port_5000_listening, $summary.flask_ai.status, $summary.flask_ai.database_name, $summary.flask_ai.mysql_session_tz, $summary.flask_ai.server_time, $summary.flask_ai.total_room_types)
    Write-Host ("Security Surface: SecureDbEnv={0}, WebSecretIsolated={1}, FlaskLoopbackOnly={2}, IPNGatewayStaticOK={3}" -f $summary.security_surface.db_runtime_env_present, $summary.security_surface.web_secret_isolation.isolated_ok, $summary.security_surface.bind_interfaces.flask_5000.loopback_only, $summary.security_surface.vnpay_ipn_gateway.static_isolation_verified)
    Write-Host 'Windows Task Scheduler:'
    foreach ($t in $summary.scheduler_tasks) {
        $lr = if ($t.last_run_time) { $t.last_run_time } else { 'N/A' }
        $rc = if ($null -ne $t.last_task_result) { [string]$t.last_task_result } else { 'N/A' }
        $nr = if ($t.next_run_time) { $t.next_run_time } else { 'N/A' }
        Write-Host ("  - {0,-36} State={1,-14} LastRun={2,-20} LastResult={3,-4} NextRun={4}" -f $t.task_name, $t.state, $lr, $rc, $nr)
    }
    if ($actionsTaken.Count -gt 0) {
        Write-Host ("Actions Taken : " + ($actionsTaken -join ', '))
    }
    Write-Host ("BookingOne ready: OverallOK={0}, Apache={1}, MySQL={2}, Flask={3}, Port={4}, DB={5}, MySQLTZ={6}" -f $overallOk, $summary.apache.ok, $summary.mariadb.ok, $summary.flask_ai.status, $officialFlaskPort, $summary.flask_ai.database_name, $summary.flask_ai.mysql_session_tz)
}

if (-not $overallOk) {
    if (-not $StatusOnly -and -not $SkipAI -and -not $flaskValid) {
        Write-Error "Flask AI failed validation on $healthUrl (expected status=healthy, database_name=$officialDbName, mysql_session_tz=+07:00). Review runtime_logs/flask.stderr.log."
    }
    exit 1
}
exit 0
