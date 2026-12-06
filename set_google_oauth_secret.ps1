<#
.SYNOPSIS
    BookingOne [BC174 GATE 30] - Securely configure or rotate GOOGLE_OAUTH_CLIENT_SECRET
    in the outside-webroot ACL-locked secrets file (`config_secrets/app_secrets.local.env`).

.DESCRIPTION
    - Targets outside-webroot `config_secrets/app_secrets.local.env` (NEVER writes secrets
      into legacy webroot `booking_khach_san/.env`).
    - Reads secret interactively via `Read-Host -AsSecureString` with zero console echo.
    - Enforces strict NTFS ACLs (`NT AUTHORITY\SYSTEM`, `BUILTIN\Administrators`, current
      operator only; inheritance disabled) on both `config_secrets/` and `app_secrets.local.env`.
    - Supports `-ForceRotate` to replace an existing secret value during key rotation.
    - Runs `check_google_oauth_config.php` to verify configuration status without printing secrets.
#>

[CmdletBinding()]
param(
    [string]$ProjectRoot = '',
    [string]$EnvPath = '',
    [string]$PhpExe = 'C:\xampp\php\php.exe',
    [switch]$ForceRotate
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

if ([string]::IsNullOrWhiteSpace($ProjectRoot)) {
    $ProjectRoot = $PSScriptRoot
}
$ProjectRoot = [System.IO.Path]::GetFullPath($ProjectRoot)

$secretsDir = Join-Path $ProjectRoot 'config_secrets'
if ([string]::IsNullOrWhiteSpace($EnvPath)) {
    $EnvPath = Join-Path $secretsDir 'app_secrets.local.env'
}
$EnvPath = [System.IO.Path]::GetFullPath($EnvPath)

# Safety guard: refuse to write live OAuth secret into legacy Apache webroot booking_khach_san/.env
$legacyWebrootEnv = [System.IO.Path]::GetFullPath((Join-Path $ProjectRoot 'booking_khach_san\.env'))
if ($EnvPath.Equals($legacyWebrootEnv, [System.StringComparison]::OrdinalIgnoreCase)) {
    throw "SAFETY BLOCK: Refusing to store GOOGLE_OAUTH_CLIENT_SECRET inside Apache webroot ('$legacyWebrootEnv'). Use outside-webroot 'config_secrets/app_secrets.local.env'."
}

$checkPhp = Join-Path $ProjectRoot 'check_google_oauth_config.php'
if (-not (Test-Path -LiteralPath $checkPhp)) {
    throw "Khong tim thay file kiem tra $checkPhp"
}
if (-not (Test-Path -LiteralPath $PhpExe)) {
    $phpCmd = Get-Command php -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($null -ne $phpCmd -and $phpCmd.Source) {
        $PhpExe = $phpCmd.Source
    } else {
        throw "Khong tim thay php.exe tai $PhpExe"
    }
}

function Protect-BookingOneSecretAcl {
    param(
        [string]$TargetPath,
        [bool]$IsDirectory = $false
    )
    $currentUser = [Security.Principal.WindowsIdentity]::GetCurrent().Name
    $perm = if ($IsDirectory) { '(OI)(CI)(F)' } else { '(F)' }
    $out = & icacls.exe $TargetPath /inheritance:r /grant:r "NT AUTHORITY\SYSTEM:$perm" "BUILTIN\Administrators:$perm" "${currentUser}:$perm" 2>&1
    if ($LASTEXITCODE -ne 0) {
        throw "icacls failed for '$TargetPath' (exit=$LASTEXITCODE): $(($out | Out-String).Trim())"
    }
}

if (-not (Test-Path -LiteralPath $secretsDir)) {
    New-Item -ItemType Directory -Path $secretsDir -Force | Out-Null
}
Protect-BookingOneSecretAcl -TargetPath $secretsDir -IsDirectory $true

$existingLines = @()
if (Test-Path -LiteralPath $EnvPath) {
    $existingLines = @(Get-Content -LiteralPath $EnvPath -Encoding UTF8)
} else {
    $existingLines = @(
        '# BookingOne Outside-Webroot Application Secrets (NEVER commit to Git)',
        '# Managed via set_google_oauth_secret.ps1 (NTFS ACL restricted)'
    )
}

$hasSecret = $false
foreach ($line in $existingLines) {
    if ($line -match '^\s*GOOGLE_OAUTH_CLIENT_SECRET\s*=\s*(.+)$') {
        $val = $Matches[1].Trim().Trim('"').Trim("'")
        if ($val -ne '' -and $val -notlike 'CHANGE_ME*') {
            $hasSecret = $true
            break
        }
    }
}

if ($hasSecret -and -not $ForceRotate.IsPresent) {
    Write-Output 'GOOGLE_OAUTH_CLIENT_SECRET da ton tai trong config_secrets/app_secrets.local.env (dung -ForceRotate de thay moi).'
} else {
    $sec = Read-Host 'Nhap Google OAuth Client Secret (ky tu se bi an)' -AsSecureString
    $bstr = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($sec)
    $plain = $null
    try {
        $plain = [System.Runtime.InteropServices.Marshal]::PtrToStringAuto($bstr)
    } finally {
        [System.Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
    }

    if ([string]::IsNullOrWhiteSpace($plain)) {
        throw 'Client Secret khong duoc de trong.'
    }

    $plain = $plain.Trim()
    $secretKeyName = 'GOOGLE_OAUTH_CLIENT_SECRET'
    $updated = @($existingLines | Where-Object { $_ -notmatch '^\s*GOOGLE_OAUTH_CLIENT_SECRET\s*=' })
    $updated += ('{0}={1}' -f $secretKeyName, $plain)
    $utf8NoBom = New-Object System.Text.UTF8Encoding($false)
    [System.IO.File]::WriteAllText($EnvPath, ($updated -join [Environment]::NewLine) + [Environment]::NewLine, $utf8NoBom)
    $plain = $null
    $updated = $null
    Write-Output 'Da luu GOOGLE_OAUTH_CLIENT_SECRET vao config_secrets/app_secrets.local.env (da an gia tri).'
}

Protect-BookingOneSecretAcl -TargetPath $EnvPath -IsDirectory $false

# Run non-secret OAuth status check (never prints secret value)
& $PhpExe $checkPhp
