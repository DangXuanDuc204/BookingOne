<#
.SYNOPSIS
    BookingOne [BC174 WR-NFR-004 / GATE 35] — Elevated Administrator Setup for Least-Privilege
    Non-Interactive Windows Scheduled Tasks (`BookingOneSvc` or Active Directory `gMSA`).

.DESCRIPTION
    SECURITY PRINCIPLE (LEAST PRIVILEGE — EXPLICITLY NOT NT AUTHORITY\SYSTEM):
      Running PHP, PowerShell, or batch automation tasks as `NT AUTHORITY\SYSTEM` violates the
      Principle of Least Privilege because any local file/script tampering yields immediate OS kernel
      and SAM takeover. This script configures all 4 BookingOne scheduled tasks to execute
      non-interactively (surviving user logoff and unattended reboots) under a dedicated,
      non-Administrator standard service account (`.\BookingOneSvc`) or enterprise AD Group
      Managed Service Account (`DOMAIN\gMSA_BookingOne$`) with `RunLevel = Limited`.

    CONFIGURED TASKS (all preserving silent `wscript.exe //B //NoLogo run_hidden.vbs`):
      1. BookingOne_ReleaseExpiredHolds   (Every 5 minutes)
      2. BookingOne_ExtendRollingCalendar (Daily at 02:15 +07:00)
      3. BookingOne_DailyBackup           (Daily at 03:00 +07:00, AES-256-GCM -Encrypt)
      4. BookingOne_ProcessEmailQueue     (Every 2 minutes, Wave 2 WR-BOOK-016)

    USAGE (MUST run in an elevated Administrator PowerShell — UAC High-IL):
      # Option 1 (Recommended Standalone Windows Server / Win 11): Dedicated non-admin .\BookingOneSvc
      .\05_setup_least_privilege_schedulers.ps1 -Mode LocalServiceAccount

      # Option 2 (Recommended Enterprise Active Directory): Group Managed Service Account (zero manual password)
      .\05_setup_least_privilege_schedulers.ps1 -Mode gMSA -ServiceAccount 'CORP\gMSA_BookingOne$'

      # Option 3 (Read-only inspection without applying changes):
      .\05_setup_least_privilege_schedulers.ps1 -VerifyOnly
#>

#Requires -RunAsAdministrator
[CmdletBinding(SupportsShouldProcess = $true)]
param(
    [ValidateSet('LocalServiceAccount', 'gMSA', 'S4U_Operator')]
    [string]$Mode = 'LocalServiceAccount',

    [string]$ServiceAccount = 'BookingOneSvc',

    [string]$ProjectRoot = '',

    [string]$XamppPhpDir = 'C:\xampp\php',

    [string]$XamppMySqlBinDir = 'C:\xampp\mysql\bin',

    [switch]$GenerateRandomPassword,

    [switch]$SkipTriggerVerification,

    [switch]$VerifyOnly
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

# Hard fail-closed safeguard: explicitly forbid NT AUTHORITY\SYSTEM or BUILTIN\Administrators
if ($ServiceAccount -match '^(?:NT AUTHORITY\\)?SYSTEM$' -or $ServiceAccount -match '^(?:BUILTIN\\)?Administrators$') {
    throw "SECURITY BLOCK: Refusing to bind BookingOne scheduled tasks to '$ServiceAccount'. Use a dedicated least-privilege account (.\BookingOneSvc or AD gMSA$)."
}

if ([string]::IsNullOrWhiteSpace($ProjectRoot)) {
    # Script resides at <ProjectRoot>\docs\production_readiness\05_setup_least_privilege_schedulers.ps1
    $ProjectRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
}
$ProjectRoot = [System.IO.Path]::GetFullPath($ProjectRoot)

$wscriptExe = 'C:\Windows\System32\wscript.exe'
$hiddenVbs  = Join-Path $ProjectRoot 'database\run_hidden.vbs'

if (-not (Test-Path -LiteralPath $hiddenVbs)) {
    throw "Required silent wrapper not found: $hiddenVbs"
}

# ── Win32 LSA P/Invoke for SeBatchLogonRight & SeDenyInteractiveLogonRight ───
# Works on Windows Server, Windows 11 Pro, AND Windows 11 Home (no secpol.msc dependency!)
Add-Type -TypeDefinition @"
using System;
using System.Runtime.InteropServices;
using System.Security.Principal;

public static class BookingOneLsaHelper {
    [StructLayout(LayoutKind.Sequential)]
    private struct LSA_UNICODE_STRING {
        public ushort Length;
        public ushort MaximumLength;
        public IntPtr Buffer;
    }

    [StructLayout(LayoutKind.Sequential)]
    private struct LSA_OBJECT_ATTRIBUTES {
        public int Length;
        public IntPtr RootDirectory;
        public IntPtr ObjectName;
        public uint Attributes;
        public IntPtr SecurityDescriptor;
        public IntPtr SecurityQualityOfService;
    }

    private const uint POLICY_LOOKUP_NAMES = 0x00000800;
    private const uint POLICY_CREATE_ACCOUNT = 0x00000010;

    [DllImport("advapi32.dll", SetLastError = true, PreserveSig = true)]
    private static extern uint LsaOpenPolicy(
        IntPtr SystemName,
        ref LSA_OBJECT_ATTRIBUTES ObjectAttributes,
        uint DesiredAccess,
        out IntPtr PolicyHandle);

    [DllImport("advapi32.dll", SetLastError = true, PreserveSig = true)]
    private static extern uint LsaAddAccountRights(
        IntPtr PolicyHandle,
        byte[] AccountSid,
        LSA_UNICODE_STRING[] UserRights,
        uint CountOfRights);

    [DllImport("advapi32.dll", PreserveSig = true)]
    private static extern uint LsaClose(IntPtr ObjectHandle);

    [DllImport("advapi32.dll", PreserveSig = true)]
    private static extern uint LsaNtStatusToWinError(uint status);

    public static void GrantRight(string accountName, string privilegeName) {
        NTAccount ntAcc = new NTAccount(accountName);
        SecurityIdentifier sid = (SecurityIdentifier)ntAcc.Translate(typeof(SecurityIdentifier));
        byte[] sidBytes = new byte[sid.BinaryLength];
        sid.GetBinaryForm(sidBytes, 0);

        LSA_OBJECT_ATTRIBUTES attr = new LSA_OBJECT_ATTRIBUTES();
        attr.Length = Marshal.SizeOf(typeof(LSA_OBJECT_ATTRIBUTES));
        IntPtr policyHandle;
        uint status = LsaOpenPolicy(IntPtr.Zero, ref attr, POLICY_LOOKUP_NAMES | POLICY_CREATE_ACCOUNT, out policyHandle);
        if (status != 0) {
            throw new InvalidOperationException("LsaOpenPolicy failed, Win32Error=" + LsaNtStatusToWinError(status));
        }

        IntPtr privPtr = Marshal.StringToHGlobalUni(privilegeName);
        try {
            LSA_UNICODE_STRING[] rights = new LSA_UNICODE_STRING[1];
            rights[0].Buffer = privPtr;
            rights[0].Length = (ushort)(privilegeName.Length * 2);
            rights[0].MaximumLength = (ushort)((privilegeName.Length + 1) * 2);

            uint addStatus = LsaAddAccountRights(policyHandle, sidBytes, rights, 1);
            if (addStatus != 0) {
                throw new InvalidOperationException("LsaAddAccountRights(" + privilegeName + ") failed, Win32Error=" + LsaNtStatusToWinError(addStatus));
            }
        } finally {
            Marshal.FreeHGlobal(privPtr);
            LsaClose(policyHandle);
        }
    }
}
"@ -ErrorAction Stop

function New-BookingOneRandomSecret {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*-_+='
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    $buf = New-Object byte[] 32
    $sb = New-Object System.Text.StringBuilder
    try {
        $rng.GetBytes($buf)
        for ($i = 0; $i -lt $buf.Length; $i++) {
            [void]$sb.Append($chars[$buf[$i] % $chars.Length])
        }
        return $sb.ToString()
    } finally {
        [Array]::Clear($buf, 0, $buf.Length)
        $rng.Dispose()
    }
}

function Grant-MinimalAcl {
    param(
        [string]$Path,
        [string]$Account,
        [string]$Permission
    )
    if (-not (Test-Path -LiteralPath $Path)) {
        Write-Warning "ACL target path not yet present (skipped): $Path"
        return
    }
    $out = & icacls.exe $Path /grant "${Account}:${Permission}" 2>&1
    if ($LASTEXITCODE -ne 0) {
        throw "icacls grant '${Account}:${Permission}' failed on '$Path': $(($out | Out-String).Trim())"
    }
}

if ($VerifyOnly.IsPresent) {
    Write-Output "=== BookingOne Scheduled Tasks Audit (VerifyOnly) ==="
    Get-ScheduledTask | Where-Object { $_.TaskName -like 'BookingOne*' } | ForEach-Object {
        $info = Get-ScheduledTaskInfo -TaskName $_.TaskName
        [PSCustomObject]@{
            TaskName       = $_.TaskName
            State          = $_.State
            Principal      = $_.Principal.UserId
            LogonType      = $_.Principal.LogonType
            RunLevel       = $_.Principal.RunLevel
            LastRunTime    = $info.LastRunTime
            LastTaskResult = $info.LastTaskResult
            NextRunTime    = $info.NextRunTime
        }
    } | Format-Table -AutoSize
    exit 0
}

# ── Step 1: Provision / Resolve Dedicated Least-Privilege Account ────────────
$resolvedAccount = $ServiceAccount
$plainPassword = $null

if ($Mode -eq 'LocalServiceAccount') {
    $localShortName = if ($ServiceAccount -match '\\([^\\]+)$') { $Matches[1] } else { $ServiceAccount }
    $resolvedAccount = "$env:COMPUTERNAME\$localShortName"

    $existingUser = Get-LocalUser -Name $localShortName -ErrorAction SilentlyContinue
    if ($GenerateRandomPassword.IsPresent) {
        $plainPassword = New-BookingOneRandomSecret
        Write-Output "Generated 32-character CSPRNG service password for '$resolvedAccount' (never logged; escrow via Windows Task Scheduler / Password Manager)."
    } else {
        $secPw = Read-Host "Enter strong password (20+ chars) for least-privilege account '$resolvedAccount'" -AsSecureString
        $bstr = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($secPw)
        try {
            $plainPassword = [System.Runtime.InteropServices.Marshal]::PtrToStringAuto($bstr)
        } finally {
            [System.Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
        }
        if ([string]::IsNullOrWhiteSpace($plainPassword) -or $plainPassword.Length -lt 14) {
            throw "Service account password must be at least 14 characters."
        }
    }

    $securePwObj = ConvertTo-SecureString -String $plainPassword -AsPlainText -Force
    if ($null -eq $existingUser) {
        if ($PSCmdlet.ShouldProcess($resolvedAccount, 'Create non-admin local service user')) {
            New-LocalUser -Name $localShortName `
                -Password $securePwObj `
                -FullName 'BookingOne Least-Privilege Scheduler Service' `
                -Description 'Non-interactive standard service account for BookingOne scheduled tasks (ZERO Admin privileges).' `
                -AccountNeverExpires `
                -PasswordNeverExpires `
                -UserMayNotChangePassword | Out-Null
            Write-Output "Created local standard account '$resolvedAccount' (non-admin)."
        }
    } else {
        if ($PSCmdlet.ShouldProcess($resolvedAccount, 'Update local service user password & flags')) {
            Set-LocalUser -Name $localShortName -Password $securePwObj -AccountNeverExpires -PasswordNeverExpires $true -UserMayNotChangePassword $true
            Write-Output "Updated existing local account '$resolvedAccount'."
        }
    }

    # Verify account is STRICTLY NOT a member of BUILTIN\Administrators
    $isAdminMember = @(Get-LocalGroupMember -Group 'Administrators' -ErrorAction SilentlyContinue | Where-Object { $_.Name -eq $resolvedAccount }).Count -gt 0
    if ($isAdminMember) {
        throw "SECURITY VIOLATION: '$resolvedAccount' is in BUILTIN\Administrators! Remove it before continuing."
    }

    # Grant SeBatchLogonRight (required for LogonType=Password) + deny interactive desktop login
    if ($PSCmdlet.ShouldProcess($resolvedAccount, 'Grant SeBatchLogonRight and SeDenyInteractiveLogonRight')) {
        [BookingOneLsaHelper]::GrantRight($resolvedAccount, 'SeBatchLogonRight')
        [BookingOneLsaHelper]::GrantRight($resolvedAccount, 'SeDenyInteractiveLogonRight')
        Write-Output "Granted SeBatchLogonRight + SeDenyInteractiveLogonRight to '$resolvedAccount'."
    }
} elseif ($Mode -eq 'gMSA') {
    if (-not $ServiceAccount.EndsWith('$')) {
        throw "AD gMSA account name must end with '$' (e.g., 'CORP\gMSA_BookingOne$')."
    }
    $resolvedAccount = $ServiceAccount
    Write-Output "Using Active Directory Group Managed Service Account '$resolvedAccount' (zero manual password)."
} elseif ($Mode -eq 'S4U_Operator') {
    $resolvedAccount = if ($ServiceAccount -eq 'BookingOneSvc') { [Security.Principal.WindowsIdentity]::GetCurrent().Name } else { $ServiceAccount }
    if ($PSCmdlet.ShouldProcess($resolvedAccount, 'Grant SeBatchLogonRight')) {
        [BookingOneLsaHelper]::GrantRight($resolvedAccount, 'SeBatchLogonRight')
    }
    Write-Output "Using non-interactive S4U mode for '$resolvedAccount' (RunLevel=Limited)."
}

# ── Step 2: Apply Exact Minimal NTFS ACL Matrix (ZERO FullControl on code/secrets) ──
Write-Output "Applying minimal NTFS ACL matrix for '$resolvedAccount'..."

# Read & Execute (RX) on runtime binaries and application/cron code
foreach ($rxPath in @(
    $XamppPhpDir,
    $XamppMySqlBinDir,
    (Join-Path $ProjectRoot 'booking_khach_san'),
    (Join-Path $ProjectRoot 'database')
)) {
    if ($PSCmdlet.ShouldProcess($rxPath, "icacls grant ${resolvedAccount}:(OI)(CI)(RX)")) {
        Grant-MinimalAcl -Path $rxPath -Account $resolvedAccount -Permission '(OI)(CI)(RX)'
    }
}

# Read-Only (R) on specific outside-webroot secret/env files ONLY (NO write/delete!)
foreach ($roFile in @(
    (Join-Path $ProjectRoot 'storage_secure_config\db_runtime.local.env'),
    (Join-Path $ProjectRoot 'config_secrets\backup_master.key'),
    (Join-Path $ProjectRoot 'config_secrets\app_secrets.local.env'),
    (Join-Path $ProjectRoot 'config_secrets\ai_internal_token.local.env')
)) {
    if ($PSCmdlet.ShouldProcess($roFile, "icacls grant ${resolvedAccount}:(R)")) {
        Grant-MinimalAcl -Path $roFile -Account $resolvedAccount -Permission '(R)'
    }
}

# Modify (M) ONLY on automated daily backup & operational log directories (NO TakeOwnership/ChangePerms)
foreach ($rwDir in @(
    (Join-Path $ProjectRoot 'backups\automated_daily'),
    (Join-Path $ProjectRoot 'storage\logs'),
    (Join-Path $ProjectRoot 'database\logs'),
    (Join-Path $ProjectRoot 'runtime_logs')
)) {
    if (-not (Test-Path -LiteralPath $rwDir)) {
        New-Item -ItemType Directory -Path $rwDir -Force | Out-Null
    }
    if ($PSCmdlet.ShouldProcess($rwDir, "icacls grant ${resolvedAccount}:(OI)(CI)(M)")) {
        Grant-MinimalAcl -Path $rwDir -Account $resolvedAccount -Permission '(OI)(CI)(M)'
    }
}

# ── Step 3: Build Task Definitions for ALL 4 BookingOne Scheduled Jobs ───────
$settings = New-ScheduledTaskSettingsSet `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries `
    -StartWhenAvailable `
    -MultipleInstances IgnoreNew `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 30)

$taskSpecs = @(
    @{
        Name    = 'BookingOne_ReleaseExpiredHolds'
        Desc    = 'Release expired unpaid BookingOne room holds every 5 minutes (least-privilege non-interactive).'
        BatPath = (Join-Path $ProjectRoot 'database\run_release_expired_holds.bat')
        BatArgs = '--apply --acquire-lock --max-orders=50 --source=windows_task_scheduler'
        Trigger = (New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 5) -RepetitionDuration (New-TimeSpan -Days 3650))
    },
    @{
        Name    = 'BookingOne_ExtendRollingCalendar'
        Desc    = 'Dynamically extend 365-day rolling PHONG_TON & GIA_PHONG horizon daily at 02:15 (+07:00).'
        BatPath = (Join-Path $ProjectRoot 'database\run_extend_rolling_calendar.bat')
        BatArgs = '--apply --acquire-lock --days=365 --max-rows=3000'
        Trigger = (New-ScheduledTaskTrigger -Daily -At '02:15')
    },
    @{
        Name    = 'BookingOne_DailyBackup'
        Desc    = 'Automated daily AES-256-GCM encrypted SQL dump, round-trip verify, ACL lock & 14-day retention at 03:00 (+07:00).'
        BatPath = (Join-Path $ProjectRoot 'database\run_daily_backup.bat')
        BatArgs = '-Encrypt'
        Trigger = (New-ScheduledTaskTrigger -Daily -At '03:00')
    },
    @{
        Name    = 'BookingOne_ProcessEmailQueue'
        Desc    = 'Process BookingOne async SMTP EMAIL_QUEUE retries every 2 minutes (WR-BOOK-016).'
        BatPath = (Join-Path $ProjectRoot 'database\run_process_email_queue.bat')
        BatArgs = '--apply --acquire-lock --batch-size=25 --source=windows_task_scheduler'
        Trigger = (New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 2) -RepetitionDuration (New-TimeSpan -Days 3650))
    }
)

try {
    foreach ($spec in $taskSpecs) {
        $tName = $spec.Name
        if (-not (Test-Path -LiteralPath $spec.BatPath)) {
            Write-Warning "Runner script '$($spec.BatPath)' does not exist yet — registering task '$tName' in Disabled state until Wave 2B deploys the runner."
        }

        $argLine = "//B //NoLogo `"$hiddenVbs`" `"$($spec.BatPath)`""
        if (-not [string]::IsNullOrWhiteSpace($spec.BatArgs)) {
            $argLine = "$argLine $($spec.BatArgs)"
        }
        $action = New-ScheduledTaskAction -Execute $wscriptExe -Argument $argLine -WorkingDirectory $ProjectRoot

        if ($PSCmdlet.ShouldProcess($tName, "Register non-interactive least-privilege task as $resolvedAccount")) {
            if ($Mode -eq 'LocalServiceAccount') {
                Register-ScheduledTask -TaskName $tName -Description $spec.Desc -Action $action -Trigger $spec.Trigger -Settings $settings `
                    -User $resolvedAccount -Password $plainPassword -RunLevel Limited -Force | Out-Null
            } elseif ($Mode -eq 'gMSA') {
                $principal = New-ScheduledTaskPrincipal -UserId $resolvedAccount -LogonType Password -RunLevel Limited
                Register-ScheduledTask -TaskName $tName -Description $spec.Desc -Action $action -Trigger $spec.Trigger -Settings $settings `
                    -Principal $principal -Force | Out-Null
            } else {
                $principal = New-ScheduledTaskPrincipal -UserId $resolvedAccount -LogonType S4U -RunLevel Limited
                Register-ScheduledTask -TaskName $tName -Description $spec.Desc -Action $action -Trigger $spec.Trigger -Settings $settings `
                    -Principal $principal -Force | Out-Null
            }

            if (-not (Test-Path -LiteralPath $spec.BatPath)) {
                Disable-ScheduledTask -TaskName $tName | Out-Null
            }
            Write-Output "Configured task '$tName' -> Principal='$resolvedAccount', RunLevel=Limited."
        }
    }
} finally {
    # Immediately scrub plaintext password from memory
    $plainPassword = $null
}

# ── Step 4: Verify Non-Interactive Execution (LastTaskResult = 0) ────────────
if (-not $SkipTriggerVerification.IsPresent -and -not $WhatIfPreference) {
    foreach ($verifyTask in @('BookingOne_ReleaseExpiredHolds', 'BookingOne_DailyBackup')) {
        Write-Output "Triggering live verification run for '$verifyTask'..."
        $before = (Get-ScheduledTaskInfo -TaskName $verifyTask).LastRunTime
        Start-ScheduledTask -TaskName $verifyTask
        $deadline = (Get-Date).AddSeconds(30)
        while ((Get-Date) -lt $deadline) {
            Start-Sleep -Milliseconds 500
            $st = Get-ScheduledTask -TaskName $verifyTask
            $inf = Get-ScheduledTaskInfo -TaskName $verifyTask
            if ($st.State -eq 'Ready' -and $inf.LastRunTime -gt $before) { break }
        }
        $finalInfo = Get-ScheduledTaskInfo -TaskName $verifyTask
        if ($finalInfo.LastTaskResult -ne 0) {
            throw "Verification FAILED for '$verifyTask': LastTaskResult=$($finalInfo.LastTaskResult). Check NTFS ACLs and Event Viewer > TaskScheduler."
        }
        Write-Output "PASS: '$verifyTask' completed non-interactively with LastTaskResult=0."
    }
}

Write-Output "=== Final BookingOne Scheduled Tasks Summary ==="
Get-ScheduledTask | Where-Object { $_.TaskName -like 'BookingOne*' } | ForEach-Object {
    $info = Get-ScheduledTaskInfo -TaskName $_.TaskName
    [PSCustomObject]@{
        TaskName       = $_.TaskName
        State          = $_.State
        Principal      = $_.Principal.UserId
        LogonType      = $_.Principal.LogonType
        RunLevel       = $_.Principal.RunLevel
        LastTaskResult = $info.LastTaskResult
    }
} | Format-Table -AutoSize
