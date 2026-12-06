<#
.SYNOPSIS
    BookingOne [BC174 WR-NFR-004 / GATE 36] - Automated Daily Encrypted SQL Backup, Integrity & Retention Script.

.DESCRIPTION
    - Reads least-privilege credentials from `storage_secure_config/db_runtime.local.env`.
    - Passes DB password EXCLUSIVELY via child-process `MYSQL_PWD` environment variable
      (ZERO password in CLI arguments, process command line, stdout, or logs).
    - Dumps `ql_datphongkhachsan` via `mysqldump.exe --single-transaction --routines --triggers --default-character-set=utf8mb4`.
    - Verifies non-zero SQL file size AND trailing `-- Dump completed` marker.
    - Computes SHA-256 checksum sidecar (`.sql.sha256`).
    - When `-Encrypt` is specified (or automatically when `config_secrets\backup_master.key` exists
      and `-NoEncrypt` is not set):
        * Invokes `database/backup_crypto.php` (native PHP OpenSSL `aes-256-gcm` chunked AEAD)
          passing the keyfile path ONLY via child-process `BO_BACKUP_KEY_FILE` environment variable.
        * Writes `.sql.enc` + `.sql.enc.sha256` and locks NTFS ACLs via `icacls.exe`.
        * Performs mandatory streaming round-trip decrypt + GCM auth-tag + SHA-256 bit-for-bit
          verification against the original `.sql` BEFORE marking backup success.
        * Supports `-RemovePlaintext` for strict zero-plaintext-at-rest production hosts (removes
          plaintext `.sql` and `.sql.sha256` strictly after round-trip verification passes).
    - Writes structured manifest JSON (`*.manifest.json` + `latest_backup_manifest.json`).
    - Hardens NTFS ACLs via `icacls.exe` (SYSTEM, Administrators, current operator only; inheritance disabled).
    - Prunes ONLY automated daily backup artifacts (`.sql`, `.sql.sha256`, `.sql.enc`, `.sql.enc.sha256`,
      `.manifest.json`) older than `-RetentionDays` (default 14) strictly inside `backups/automated_daily/`
      — NEVER touches manual `backups/bc*` snapshots.
    - Appends a structured JSONL audit record to `storage/logs/daily_backup_scheduler.log`.
#>

[CmdletBinding()]
param(
    [ValidateRange(1, 365)]
    [int]$RetentionDays = 14,

    [string]$ProjectRoot = '',

    [string]$EnvFile = '',

    [string]$BackupDir = '',

    [string]$MySqlDumpExe = 'C:\xampp\mysql\bin\mysqldump.exe',

    [string]$PhpExe = 'C:\xampp\php\php.exe',

    [string]$BackupKeyFile = '',

    [string]$LogFile = '',

    [switch]$Encrypt,

    [switch]$NoEncrypt,

    [switch]$RemovePlaintext,

    [string]$OffsiteHook = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$sw = [System.Diagnostics.Stopwatch]::StartNew()
$utf8NoBom = New-Object System.Text.UTF8Encoding($false)

if ($Encrypt.IsPresent -and $NoEncrypt.IsPresent) {
    throw "Parameter conflict: -Encrypt and -NoEncrypt cannot be used together."
}

if ([string]::IsNullOrWhiteSpace($ProjectRoot)) {
    $ProjectRoot = Split-Path -Parent $PSScriptRoot
}
$ProjectRoot = [System.IO.Path]::GetFullPath($ProjectRoot)

if ([string]::IsNullOrWhiteSpace($EnvFile)) {
    $EnvFile = Join-Path $ProjectRoot 'storage_secure_config\db_runtime.local.env'
}
if ([string]::IsNullOrWhiteSpace($BackupDir)) {
    $BackupDir = Join-Path $ProjectRoot 'backups\automated_daily'
}
$BackupDir = [System.IO.Path]::GetFullPath($BackupDir)

if ([string]::IsNullOrWhiteSpace($BackupKeyFile)) {
    $BackupKeyFile = Join-Path $ProjectRoot 'config_secrets\backup_master.key'
}
$BackupKeyFile = [System.IO.Path]::GetFullPath($BackupKeyFile)

if ([string]::IsNullOrWhiteSpace($LogFile)) {
    $LogFile = Join-Path $ProjectRoot 'storage\logs\daily_backup_scheduler.log'
}

$cryptoScript = Join-Path $ProjectRoot 'database\backup_crypto.php'

# Safety rail: automated backup & retention pruning MUST stay strictly scoped under backups\automated_daily
$expectedAutoRoot = [System.IO.Path]::GetFullPath((Join-Path $ProjectRoot 'backups\automated_daily'))
if (-not ($BackupDir.Equals($expectedAutoRoot, [System.StringComparison]::OrdinalIgnoreCase) -or
          $BackupDir.StartsWith($expectedAutoRoot + [System.IO.Path]::DirectorySeparatorChar, [System.StringComparison]::OrdinalIgnoreCase))) {
    throw "SAFETY BLOCK: BackupDir must reside inside '$expectedAutoRoot' to protect manual pre-BC* backups (got: '$BackupDir')."
}

function Read-BookingOneEnvFile {
    param([string]$Path)
    $vars = @{}
    if (-not (Test-Path -LiteralPath $Path)) {
        throw "Database runtime env file not found: $Path"
    }
    foreach ($rawLine in (Get-Content -LiteralPath $Path -Encoding UTF8)) {
        $line = ($rawLine -replace "^\uFEFF", '').Trim()
        if ([string]::IsNullOrEmpty($line) -or $line.StartsWith('#') -or ($line.IndexOf('=') -lt 1)) {
            continue
        }
        $parts = $line.Split('=', 2)
        $k = $parts[0].Trim()
        $v = $parts[1].Trim().Trim('"').Trim("'")
        if (-not [string]::IsNullOrEmpty($k)) {
            $vars[$k] = $v
        }
    }
    return $vars
}

function Protect-BookingOnePathAcl {
    param(
        [string]$TargetPath,
        [bool]$IsDirectory = $false
    )
    $currentUser = [Security.Principal.WindowsIdentity]::GetCurrent().Name
    $perm = if ($IsDirectory) { '(OI)(CI)(F)' } else { '(F)' }
    $icaclsArgs = @(
        $TargetPath,
        '/inheritance:r',
        '/grant:r',
        "NT AUTHORITY\SYSTEM:$perm",
        "BUILTIN\Administrators:$perm",
        "${currentUser}:$perm"
    )
    $out = & icacls.exe @icaclsArgs 2>&1
    if ($LASTEXITCODE -ne 0) {
        throw "icacls failed for '$TargetPath' (exit=$LASTEXITCODE): $(($out | Out-String).Trim())"
    }
    return $true
}

function Write-BackupAuditLog {
    param([hashtable]$Entry)
    try {
        $logParent = Split-Path -Parent $LogFile
        if (-not [string]::IsNullOrEmpty($logParent) -and -not (Test-Path -LiteralPath $logParent)) {
            New-Item -ItemType Directory -Path $logParent -Force | Out-Null
        }
        $jsonLine = ($Entry | ConvertTo-Json -Compress -Depth 6) + [Environment]::NewLine
        [System.IO.File]::AppendAllText($LogFile, $jsonLine, $utf8NoBom)
    } catch {
        # Best-effort logging; never mask primary exit status
    }
}

function Test-DumpCompletedTail {
    param([string]$FilePath)
    $fs = [System.IO.File]::Open($FilePath, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, [System.IO.FileShare]::Read)
    try {
        $len = $fs.Length
        if ($len -le 0) { return $false }
        $readBytes = [int][Math]::Min([long]8192, $len)
        $fs.Seek(-$readBytes, [System.IO.SeekOrigin]::End) | Out-Null
        $buf = New-Object byte[] $readBytes
        $actual = $fs.Read($buf, 0, $readBytes)
        $tailText = [System.Text.Encoding]::UTF8.GetString($buf, 0, $actual)
        return ($tailText -match '(?m)^--\s+Dump completed')
    } finally {
        $fs.Dispose()
    }
}

function Invoke-BookingOneCryptoCli {
    param(
        [string]$PhpBin,
        [string]$ScriptPath,
        [string]$CliArgs,
        [string]$KeyFilePath
    )
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $PhpBin
    $psi.Arguments = "-f `"$ScriptPath`" -- $CliArgs"
    $psi.UseShellExecute = $false
    $psi.CreateNoWindow = $true
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    # Pass master keyfile path strictly via child env var (ZERO key material on CLI or logs)
    $psi.EnvironmentVariables['BO_BACKUP_KEY_FILE'] = $KeyFilePath

    $proc = New-Object System.Diagnostics.Process
    $proc.StartInfo = $psi
    $proc.Start() | Out-Null
    $stdoutTask = $proc.StandardOutput.ReadToEndAsync()
    $stderrTask = $proc.StandardError.ReadToEndAsync()
    $proc.WaitForExit()
    $code = $proc.ExitCode
    $stdoutText = ($stdoutTask.Result).Trim()
    $stderrText = ($stderrTask.Result).Trim()
    $proc.Dispose()
    $psi.EnvironmentVariables.Remove('BO_BACKUP_KEY_FILE')

    $parsed = $null
    if (-not [string]::IsNullOrWhiteSpace($stdoutText)) {
        try {
            $parsed = $stdoutText | ConvertFrom-Json
        } catch {
            $parsed = $null
        }
    }

    return [PSCustomObject]@{
        exit_code = $code
        stdout    = $stdoutText
        stderr    = $stderrText
        json      = $parsed
    }
}

$dumpFile = $null
$sha256File = $null
$encFile = $null
$encSha256File = $null
$manifestFile = $null
$dbName = 'ql_datphongkhachsan'
$dbHost = '127.0.0.1'
$dbUser = ''

try {
    $envVars = Read-BookingOneEnvFile -Path $EnvFile
    $dbHost = if ($envVars.ContainsKey('DB_HOST') -and -not [string]::IsNullOrWhiteSpace($envVars['DB_HOST'])) { $envVars['DB_HOST'] } else { '127.0.0.1' }
    $dbName = if ($envVars.ContainsKey('DB_NAME') -and -not [string]::IsNullOrWhiteSpace($envVars['DB_NAME'])) { $envVars['DB_NAME'] } else { 'ql_datphongkhachsan' }
    $dbUser = if ($envVars.ContainsKey('DB_USER')) { $envVars['DB_USER'] } else { '' }
    $dbPass = if ($envVars.ContainsKey('DB_PASS')) { $envVars['DB_PASS'] } else { '' }

    if ([string]::IsNullOrWhiteSpace($dbUser)) {
        throw "DB_USER is missing in '$EnvFile'."
    }
    if (-not (Test-Path -LiteralPath $MySqlDumpExe)) {
        $cmdFallback = Get-Command mysqldump -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($null -ne $cmdFallback -and $cmdFallback.Source) {
            $MySqlDumpExe = $cmdFallback.Source
        } else {
            throw "mysqldump.exe not found at '$MySqlDumpExe'."
        }
    }

    # Determine whether AES-256-GCM encryption is active (explicit -Encrypt OR auto-enabled when backup_master.key exists)
    $useEncrypt = $false
    if ($Encrypt.IsPresent) {
        $useEncrypt = $true
    } elseif (-not $NoEncrypt.IsPresent -and (Test-Path -LiteralPath $BackupKeyFile)) {
        $useEncrypt = $true
    }

    if ($RemovePlaintext.IsPresent -and -not $useEncrypt) {
        throw "SAFETY BLOCK: -RemovePlaintext requires AES-256-GCM encryption to be enabled."
    }

    if ($useEncrypt) {
        if (-not (Test-Path -LiteralPath $BackupKeyFile)) {
            throw "Backup encryption requested (-Encrypt) but master key file not found at '$BackupKeyFile'."
        }
        if (-not (Test-Path -LiteralPath $cryptoScript)) {
            throw "Backup crypto CLI not found at '$cryptoScript'."
        }
        if (-not (Test-Path -LiteralPath $PhpExe)) {
            $phpFallback = Get-Command php -ErrorAction SilentlyContinue | Select-Object -First 1
            if ($null -ne $phpFallback -and $phpFallback.Source) {
                $PhpExe = $phpFallback.Source
            } else {
                throw "php.exe not found at '$PhpExe'."
            }
        }
    }

    if (-not (Test-Path -LiteralPath $BackupDir)) {
        New-Item -ItemType Directory -Path $BackupDir -Force | Out-Null
    }
    Protect-BookingOnePathAcl -TargetPath $BackupDir -IsDirectory $true | Out-Null

    $now = Get-Date
    $tsStamp = $now.ToString('yyyyMMdd_HHmmss')
    $backupId = "automated_daily_$tsStamp"
    $dumpFileName = "${dbName}_${tsStamp}.sql"
    $sha256FileName = "${dbName}_${tsStamp}.sql.sha256"
    $encFileName = "${dbName}_${tsStamp}.sql.enc"
    $encSha256FileName = "${dbName}_${tsStamp}.sql.enc.sha256"
    $manifestFileName = "${dbName}_${tsStamp}.manifest.json"

    $dumpFile = Join-Path $BackupDir $dumpFileName
    $sha256File = Join-Path $BackupDir $sha256FileName
    $encFile = Join-Path $BackupDir $encFileName
    $encSha256File = Join-Path $BackupDir $encSha256FileName
    $manifestFile = Join-Path $BackupDir $manifestFileName
    $latestManifestFile = Join-Path $BackupDir 'latest_backup_manifest.json'

    $dumpFlagsDisplay = '--single-transaction --routines --triggers --default-character-set=utf8mb4'

    # Execute mysqldump with MYSQL_PWD injected ONLY into the child process environment (ZERO CLI password args)
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $MySqlDumpExe
    $psi.Arguments = "--host=`"$dbHost`" --user=`"$dbUser`" --single-transaction --routines --triggers --default-character-set=utf8mb4 --result-file=`"$dumpFile`" `"$dbName`""
    $psi.UseShellExecute = $false
    $psi.CreateNoWindow = $true
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.EnvironmentVariables['MYSQL_PWD'] = $dbPass

    $proc = New-Object System.Diagnostics.Process
    $proc.StartInfo = $psi
    $proc.Start() | Out-Null
    $stdoutTask = $proc.StandardOutput.ReadToEndAsync()
    $stderrTask = $proc.StandardError.ReadToEndAsync()
    $proc.WaitForExit()
    $dumpExitCode = $proc.ExitCode
    $dumpStderr = ($stderrTask.Result).Trim()
    $null = $stdoutTask.Result
    $proc.Dispose()
    $psi.EnvironmentVariables.Remove('MYSQL_PWD')

    if ($dumpExitCode -ne 0) {
        if ($dumpFile -and (Test-Path -LiteralPath $dumpFile)) {
            Remove-Item -LiteralPath $dumpFile -Force -ErrorAction SilentlyContinue
        }
        $safeErr = ($dumpStderr -replace [regex]::Escape($dbPass), '***')
        throw "mysqldump failed with exit code ${dumpExitCode}: $safeErr"
    }

    if (-not (Test-Path -LiteralPath $dumpFile)) {
        throw "mysqldump exited 0 but output file was not created: $dumpFile"
    }
    $dumpInfo = Get-Item -LiteralPath $dumpFile
    $dumpBytes = [long]$dumpInfo.Length
    if ($dumpBytes -le 0) {
        Remove-Item -LiteralPath $dumpFile -Force -ErrorAction SilentlyContinue
        throw "Dump file is empty (0 bytes): $dumpFile"
    }

    $dumpCompletedOk = Test-DumpCompletedTail -FilePath $dumpFile
    if (-not $dumpCompletedOk) {
        Remove-Item -LiteralPath $dumpFile -Force -ErrorAction SilentlyContinue
        throw "Dump integrity verification failed: missing trailing '-- Dump completed' marker in $dumpFileName"
    }

    $sha256 = (Get-FileHash -LiteralPath $dumpFile -Algorithm SHA256).Hash.ToLowerInvariant()
    $sha256Line = "$sha256  $dumpFileName" + [Environment]::NewLine
    [System.IO.File]::WriteAllText($sha256File, $sha256Line, $utf8NoBom)
    Protect-BookingOnePathAcl -TargetPath $dumpFile -IsDirectory $false | Out-Null
    Protect-BookingOnePathAcl -TargetPath $sha256File -IsDirectory $false | Out-Null

    $plaintextRetained = $true
    $encryptionBlock = [ordered]@{
        enabled                    = $false
        mode                       = 'plaintext_only'
        algorithm                  = $null
        roundtrip_decrypt_verified = $false
    }

    if ($useEncrypt) {
        # Step A: Encrypt .sql -> .sql.enc using AES-256-GCM AEAD (BO_BACKUP_KEY_FILE in child env only)
        $encArgs = "encrypt --in `"$dumpFile`" --out `"$encFile`" --backup-id `"$backupId`" --db `"$dbName`""
        $encRes = Invoke-BookingOneCryptoCli -PhpBin $PhpExe -ScriptPath $cryptoScript -CliArgs $encArgs -KeyFilePath $BackupKeyFile
        if ($encRes.exit_code -ne 0 -or $null -eq $encRes.json -or -not $encRes.json.ok) {
            if (Test-Path -LiteralPath $encFile) { Remove-Item -LiteralPath $encFile -Force -ErrorAction SilentlyContinue }
            $cryptoErr = if ($encRes.json -and $encRes.json.error) { $encRes.json.error } else { $encRes.stderr }
            throw "AES-256-GCM backup encryption failed (exit=$($encRes.exit_code)): $cryptoErr"
        }

        if (-not (Test-Path -LiteralPath $encFile)) {
            throw "Encryption reported ok but ciphertext file was not created: $encFile"
        }
        $encBytes = [long](Get-Item -LiteralPath $encFile).Length
        if ($encBytes -le 0) {
            Remove-Item -LiteralPath $encFile -Force -ErrorAction SilentlyContinue
            throw "Encrypted archive is empty (0 bytes): $encFile"
        }

        # Step B: Compute .sql.enc.sha256 sidecar and verify consistency with crypto CLI
        $encSha256 = (Get-FileHash -LiteralPath $encFile -Algorithm SHA256).Hash.ToLowerInvariant()
        if ($encSha256 -ne ([string]$encRes.json.ciphertext_sha256).ToLowerInvariant()) {
            Remove-Item -LiteralPath $encFile -Force -ErrorAction SilentlyContinue
            throw "Ciphertext SHA-256 verification mismatch between Get-FileHash and backup_crypto.php."
        }
        $encSha256Line = "$encSha256  $encFileName" + [Environment]::NewLine
        [System.IO.File]::WriteAllText($encSha256File, $encSha256Line, $utf8NoBom)
        Protect-BookingOnePathAcl -TargetPath $encFile -IsDirectory $false | Out-Null
        Protect-BookingOnePathAcl -TargetPath $encSha256File -IsDirectory $false | Out-Null

        # Step C: Mandatory streaming round-trip decrypt + GCM auth-tag + SHA-256 bit-for-bit verification
        $verifyArgs = "verify-roundtrip --enc `"$encFile`" --plain `"$dumpFile`""
        $verRes = Invoke-BookingOneCryptoCli -PhpBin $PhpExe -ScriptPath $cryptoScript -CliArgs $verifyArgs -KeyFilePath $BackupKeyFile
        if ($verRes.exit_code -ne 0 -or $null -eq $verRes.json -or -not $verRes.json.ok -or
            -not $verRes.json.gcm_tag_verified -or -not $verRes.json.bit_for_bit_match -or
            (([string]$verRes.json.decrypted_sha256).ToLowerInvariant() -ne $sha256)) {
            Remove-Item -LiteralPath $encFile -Force -ErrorAction SilentlyContinue
            Remove-Item -LiteralPath $encSha256File -Force -ErrorAction SilentlyContinue
            $verErr = if ($verRes.json -and $verRes.json.error) { $verRes.json.error } else { $verRes.stderr }
            throw "AES-256-GCM round-trip decrypt verification FAILED (exit=$($verRes.exit_code)): $verErr"
        }

        if ($RemovePlaintext.IsPresent) {
            Remove-Item -LiteralPath $dumpFile -Force -ErrorAction Stop
            Remove-Item -LiteralPath $sha256File -Force -ErrorAction Stop
            $plaintextRetained = $false
        }

        $encryptionBlock = [ordered]@{
            enabled                    = $true
            mode                       = if ($plaintextRetained) { 'dual_encrypted_sidecar' } else { 'encrypted_only' }
            plaintext_retained         = $plaintextRetained
            algorithm                  = 'AES-256-GCM'
            format_magic               = [string]$encRes.json.format_magic
            format_version             = [int]$encRes.json.format_version
            chunk_size_bytes           = [int]$encRes.json.chunk_size_bytes
            chunks_count               = [int]$encRes.json.chunks_count
            key_id                     = [string]$encRes.json.key_id
            key_source                 = 'config_secrets/backup_master.key'
            key_channel                = 'BO_BACKUP_KEY_FILE_child_env_only'
            filename                   = $encFileName
            rel_path                   = "backups/automated_daily/$encFileName"
            bytes                      = $encBytes
            ciphertext_sha256          = $encSha256
            sha256_file                = $encSha256FileName
            sha256_rel_path            = "backups/automated_daily/$encSha256FileName"
            plaintext_sha256           = $sha256
            gcm_tag_verified           = $true
            roundtrip_decrypt_verified = $true
            bit_for_bit_match          = $true
            acl_restricted             = $true
        }
    }

    # Optional offsite WORM replication hook (disabled by default; strictly gated on Owner approval)
    $offsiteStatus = [ordered]@{
        configured = (-not [string]::IsNullOrWhiteSpace($OffsiteHook))
        executed   = $false
        hook       = if ([string]::IsNullOrWhiteSpace($OffsiteHook)) { $null } else { Split-Path -Leaf $OffsiteHook }
    }
    if (-not [string]::IsNullOrWhiteSpace($OffsiteHook)) {
        if (-not (Test-Path -LiteralPath $OffsiteHook)) {
            throw "Configured OffsiteHook script not found: $OffsiteHook"
        }
        $uploadTarget = if ($useEncrypt) { $encFile } else { $dumpFile }
        & $OffsiteHook -ArchivePath $uploadTarget -ManifestPath $manifestFile
        if ($LASTEXITCODE -ne 0) {
            throw "OffsiteHook exited with code $LASTEXITCODE."
        }
        $offsiteStatus.executed = $true
    }

    # Prune ONLY automated daily backup artifacts older than $RetentionDays strictly inside backups\automated_daily
    $cutoff = $now.AddDays(-$RetentionDays)
    $prunedFiles = @()
    $candidateOld = Get-ChildItem -LiteralPath $BackupDir -File -ErrorAction SilentlyContinue | Where-Object {
        ($_.Name -like "${dbName}_*.sql" -or
         $_.Name -like "${dbName}_*.sql.sha256" -or
         $_.Name -like "${dbName}_*.sql.enc" -or
         $_.Name -like "${dbName}_*.sql.enc.sha256" -or
         $_.Name -like "${dbName}_*.manifest.json") -and
        ($_.FullName -ne $dumpFile) -and
        ($_.FullName -ne $sha256File) -and
        ($_.FullName -ne $encFile) -and
        ($_.FullName -ne $encSha256File) -and
        ($_.FullName -ne $manifestFile) -and
        ($_.LastWriteTime -lt $cutoff)
    }
    foreach ($oldItem in $candidateOld) {
        Remove-Item -LiteralPath $oldItem.FullName -Force -ErrorAction Stop
        $prunedFiles += $oldItem.Name
    }

    $sw.Stop()
    $durationMs = [int]$sw.ElapsedMilliseconds
    $relDumpPath = "backups/automated_daily/$dumpFileName"
    $relSha256Path = "backups/automated_daily/$sha256FileName"
    $relManifestPath = "backups/automated_daily/$manifestFileName"

    $manifest = [ordered]@{
        ok                             = $true
        backup_id                      = $backupId
        backup_type                    = 'automated_daily'
        created_at                     = $now.ToString('yyyy-MM-ddTHH:mm:ssK')
        database                       = $dbName
        dump_host                      = $dbHost
        dump_user                      = $dbUser
        env_source                     = 'storage_secure_config/db_runtime.local.env'
        password_channel               = 'MYSQL_PWD_child_env_only'
        dump_flags                     = $dumpFlagsDisplay
        non_zero_size_verified         = $true
        dump_completed_marker_verified = $true
        acl_restricted                 = $true
        retention_days                 = $RetentionDays
        pruned_files_count             = $prunedFiles.Count
        pruned_files                   = @($prunedFiles)
        sql_dump                       = [ordered]@{
            filename         = $dumpFileName
            rel_path         = $relDumpPath
            bytes            = $dumpBytes
            sha256           = $sha256
            sha256_file      = $sha256FileName
            sha256_rel_path  = $relSha256Path
            retained_on_disk = $plaintextRetained
        }
        encryption                     = $encryptionBlock
        offsite_replication            = $offsiteStatus
        manifest_rel_path              = $relManifestPath
        duration_ms                    = $durationMs
        exit_code                      = 0
    }

    $manifestJson = ($manifest | ConvertTo-Json -Depth 6) + [Environment]::NewLine
    [System.IO.File]::WriteAllText($manifestFile, $manifestJson, $utf8NoBom)
    [System.IO.File]::WriteAllText($latestManifestFile, $manifestJson, $utf8NoBom)
    Protect-BookingOnePathAcl -TargetPath $manifestFile -IsDirectory $false | Out-Null
    Protect-BookingOnePathAcl -TargetPath $latestManifestFile -IsDirectory $false | Out-Null

    Write-BackupAuditLog -Entry @{
        timestamp                      = $manifest.created_at
        task                           = 'BookingOne_DailyBackup'
        ok                             = $true
        exit_code                      = 0
        backup_id                      = $backupId
        database                       = $dbName
        dump_user                      = $dbUser
        rel_path                       = $relDumpPath
        bytes                          = $dumpBytes
        sha256                         = $sha256
        encrypted                      = [bool]$encryptionBlock.enabled
        encryption_algorithm           = $encryptionBlock.algorithm
        encryption_key_id              = if ($encryptionBlock.enabled) { $encryptionBlock.key_id } else { $null }
        enc_rel_path                   = if ($encryptionBlock.enabled) { $encryptionBlock.rel_path } else { $null }
        enc_sha256                     = if ($encryptionBlock.enabled) { $encryptionBlock.ciphertext_sha256 } else { $null }
        roundtrip_decrypt_verified     = [bool]$encryptionBlock.roundtrip_decrypt_verified
        plaintext_retained             = $plaintextRetained
        dump_completed_marker_verified = $true
        acl_restricted                 = $true
        retention_days                 = $RetentionDays
        pruned_files_count             = $prunedFiles.Count
        duration_ms                    = $durationMs
    }

    Write-Output $manifestJson.TrimEnd()
    exit 0
} catch {
    $sw.Stop()
    $errMsg = $_.Exception.Message
    $failPayload = [ordered]@{
        ok          = $false
        backup_type = 'automated_daily'
        created_at  = (Get-Date).ToString('yyyy-MM-ddTHH:mm:ssK')
        database    = $dbName
        error       = $errMsg
        duration_ms = [int]$sw.ElapsedMilliseconds
        exit_code   = 1
    }
    Write-BackupAuditLog -Entry @{
        timestamp   = $failPayload.created_at
        task        = 'BookingOne_DailyBackup'
        ok          = $false
        exit_code   = 1
        database    = $dbName
        error       = $errMsg
        duration_ms = $failPayload.duration_ms
    }
    Write-Output ($failPayload | ConvertTo-Json -Depth 4)
    exit 1
}
