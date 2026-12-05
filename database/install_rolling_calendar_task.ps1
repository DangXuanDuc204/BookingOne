<#
.SYNOPSIS
    BookingOne [BC164 Section 7] - Windows Task Scheduler installer & status manager
    for BookingOne_ExtendRollingCalendar (completely independent of BookingOne_ReleaseExpiredHolds).

.DESCRIPTION
    Supports -Mode DryRun | Apply | Disable | Remove | Status.
    - Generates valid Windows Task Scheduler XML v1.2 with <StartWhenAvailable>true</StartWhenAvailable>
      (automatic catch-up if PC was powered off during the scheduled 02:15 run),
      LeastPrivilege, MultipleInstancesPolicy=IgnoreNew, ExecutionTimeLimit=PT15M.
    - Passes hardened --max-rows=3000 (configurable) and optional --room-types=1,2,3,4,5,6 filter.
    - NEVER modifies, enables, disables, or removes \BookingOne_ReleaseExpiredHolds.
    - Refuses to register unsupervised --apply write mode unless -ConfirmOwnerApproval is explicitly passed.
    - Reports exact LastRunTime, LastTaskResult, NextRunTime, State, StartWhenAvailable, and Actions cleanly in PowerShell 5.1.

.EXAMPLE
    .\install_rolling_calendar_task.ps1 -Mode Status
    .\install_rolling_calendar_task.ps1 -Mode DryRun
    .\install_rolling_calendar_task.ps1 -Mode DryRun -RoomTypes "1,2,3,4,5,6" -MaxRows 3000
    .\install_rolling_calendar_task.ps1 -Mode Apply -ConfirmOwnerApproval
    .\install_rolling_calendar_task.ps1 -Mode Disable
    .\install_rolling_calendar_task.ps1 -Mode Remove
#>

[CmdletBinding()]
param(
    [ValidateSet('DryRun', 'Apply', 'Disable', 'Remove', 'Status')]
    [string]$Mode = 'Status',

    [string]$TaskName = 'BookingOne_ExtendRollingCalendar',

    [string]$RunTime = '02:15',

    [int]$HorizonDays = 365,

    [int]$MaxRows = 3000,

    [string]$RoomTypes = '',

    [switch]$ConfirmOwnerApproval,

    [string]$ExportXmlPath = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

# Hard safety guard: NEVER touch BookingOne_ReleaseExpiredHolds
if ($TaskName -ieq 'BookingOne_ReleaseExpiredHolds' -or $TaskName -like '*ReleaseExpiredHolds*') {
    [Console]::Error.WriteLine("SAFETY BLOCK: This installer strictly manages BookingOne_ExtendRollingCalendar and MUST NEVER touch BookingOne_ReleaseExpiredHolds.")
    exit 2
}

if ($HorizonDays -lt 30 -or $HorizonDays -gt 365) {
    Write-Error "HorizonDays must be between 30 and 365 (got: $HorizonDays)."
    exit 2
}

if ($MaxRows -lt 1 -or $MaxRows -gt 50000) {
    Write-Error "MaxRows must be between 1 and 50000 (got: $MaxRows)."
    exit 2
}

$CleanRoomTypes = ($RoomTypes -replace '\s+', '')
if (-not [string]::IsNullOrEmpty($CleanRoomTypes) -and $CleanRoomTypes -notmatch '^[1-9]\d*(,[1-9]\d*)*$') {
    Write-Error "RoomTypes must be a comma-separated list of positive integers (e.g., '1,2,3,4,5,6'). Got: $RoomTypes"
    exit 2
}

if ($RunTime -notmatch '^([01]\d|2[0-3]):([0-5]\d)$') {
    Write-Error "RunTime must be HH:mm in 24-hour format (e.g., 02:15). Got: $RunTime"
    exit 2
}

$BatPath = 'D:\Do_An_Tot_Nghiep\BookingOne\database\run_extend_rolling_calendar.bat'
$WorkDir = 'D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san'
$LogFile = 'D:\Do_An_Tot_Nghiep\BookingOne\storage\logs\rolling_calendar_scheduler.log'

$CurrentIdentity = [Security.Principal.WindowsIdentity]::GetCurrent()
$Principal = New-Object Security.Principal.WindowsPrincipal($CurrentIdentity)
$IsAdministrator = $Principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
$CurrentUser = $CurrentIdentity.Name

function New-RollingCalendarTaskXml {
    param(
        [string]$RunMode,
        [string]$DailyTime,
        [int]$Days,
        [int]$MaxRowsPerRun,
        [string]$RoomTypesCsv,
        [string]$UserId,
        [string]$CommandPath,
        [string]$WorkingDirectory
    )

    $modeFlag = if ($RunMode -eq 'Apply') { '--apply --acquire-lock' } else { '--dry-run --acquire-lock' }
    $arguments = "$modeFlag --days=$Days --max-rows=$MaxRowsPerRun"
    if (-not [string]::IsNullOrEmpty($RoomTypesCsv)) {
        $arguments = "$arguments --room-types=$RoomTypesCsv"
    }
    $startBoundary = (Get-Date -Format 'yyyy-MM-dd') + "T" + $DailyTime + ":00"
    $author = [System.Security.SecurityElement]::Escape($UserId)
    $escCmd = [System.Security.SecurityElement]::Escape($CommandPath)
    $escArg = [System.Security.SecurityElement]::Escape($arguments)
    $escWdr = [System.Security.SecurityElement]::Escape($WorkingDirectory)
    $desc   = [System.Security.SecurityElement]::Escape("BookingOne BC164 Rolling Calendar Extension ($RunMode, ${Days}d, max-rows=${MaxRowsPerRun}). StartWhenAvailable=true catch-up. Independent of BookingOne_ReleaseExpiredHolds.")

    return @"
<?xml version="1.0" encoding="UTF-16"?>
<Task version="1.2" xmlns="http://schemas.microsoft.com/windows/2004/02/mit/task">
  <RegistrationInfo>
    <Author>$author</Author>
    <Description>$desc</Description>
    <URI>\$TaskName</URI>
  </RegistrationInfo>
  <Triggers>
    <CalendarTrigger>
      <StartBoundary>$startBoundary</StartBoundary>
      <Enabled>true</Enabled>
      <ScheduleByDay>
        <DaysInterval>1</DaysInterval>
      </ScheduleByDay>
    </CalendarTrigger>
  </Triggers>
  <Principals>
    <Principal id="Author">
      <UserId>$author</UserId>
      <LogonType>InteractiveToken</LogonType>
      <RunLevel>LeastPrivilege</RunLevel>
    </Principal>
  </Principals>
  <Settings>
    <MultipleInstancesPolicy>IgnoreNew</MultipleInstancesPolicy>
    <DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries>
    <StopIfGoingOnBatteries>false</StopIfGoingOnBatteries>
    <AllowHardTerminate>true</AllowHardTerminate>
    <StartWhenAvailable>true</StartWhenAvailable>
    <RunOnlyIfNetworkAvailable>false</RunOnlyIfNetworkAvailable>
    <IdleSettings>
      <StopOnIdleEnd>false</StopOnIdleEnd>
      <RestartOnIdle>false</RestartOnIdle>
    </IdleSettings>
    <AllowStartOnDemand>true</AllowStartOnDemand>
    <Enabled>true</Enabled>
    <Hidden>false</Hidden>
    <RunOnlyIfIdle>false</RunOnlyIfIdle>
    <WakeToRun>false</WakeToRun>
    <ExecutionTimeLimit>PT15M</ExecutionTimeLimit>
    <Priority>7</Priority>
  </Settings>
  <Actions Context="Author">
    <Exec>
      <Command>$escCmd</Command>
      <Arguments>$escArg</Arguments>
      <WorkingDirectory>$escWdr</WorkingDirectory>
    </Exec>
  </Actions>
</Task>
"@
}

function Get-RollingTaskStatusObject {
    param([string]$Name)

    $result = [ordered]@{
        TaskName                = $Name
        Exists                  = $false
        State                   = 'NotInstalled'
        Enabled                 = $false
        StartWhenAvailable      = $false
        XmlStartWhenAvailable   = $false
        MultipleInstancesPolicy = $null
        ExecutionTimeLimit      = $null
        AllowStartOnDemand      = $false
        LastRunTime             = $null
        LastTaskResult          = $null
        NextRunTime             = $null
        Actions                 = $null
        ScheduledMode           = $null
        IsAdministrator         = $IsAdministrator
        CurrentUser             = $CurrentUser
        LogFile                 = $LogFile
        LogFileExists           = (Test-Path -LiteralPath $LogFile)
    }

    try {
        $task = Get-ScheduledTask -TaskName $Name -ErrorAction SilentlyContinue
        if ($null -ne $task) {
            $info = Get-ScheduledTaskInfo -TaskName $Name -ErrorAction SilentlyContinue
            $actStrings = @()
            foreach ($a in $task.Actions) {
                $actStrings += ("{0} {1}" -f $a.Execute, $a.Arguments).Trim()
            }
            $actJoined = ($actStrings -join '; ')
            $schedMode = 'Unknown'
            if ($actJoined -match '--apply') {
                $schedMode = 'Apply'
            } elseif ($actJoined -match '--dry-run' -or $actJoined -match 'run_extend_rolling_calendar\.bat') {
                $schedMode = 'DryRun'
            }

            $xmlStartAvail = $false
            try {
                $exportedXmlStr = Export-ScheduledTask -TaskName $Name -ErrorAction SilentlyContinue
                if (-not [string]::IsNullOrWhiteSpace($exportedXmlStr)) {
                    [xml]$expXml = $exportedXmlStr
                    if ($null -ne $expXml.Task -and $null -ne $expXml.Task.Settings) {
                        $xmlStartAvail = ([string]$expXml.Task.Settings.StartWhenAvailable -ieq 'true')
                    }
                }
            } catch {
                $xmlStartAvail = $false
            }

            $allowDemand = $false
            if ($null -ne $task.Settings.PSObject.Properties['AllowDemandStart']) {
                $allowDemand = [bool]$task.Settings.AllowDemandStart
            } elseif ($null -ne $task.Settings.PSObject.Properties['AllowStartOnDemand']) {
                $allowDemand = [bool]$task.Settings.AllowStartOnDemand
            }

            $result.Exists                  = $true
            $result.State                   = [string]$task.State
            $result.Enabled                 = [bool]$task.Settings.Enabled
            $result.StartWhenAvailable      = [bool]$task.Settings.StartWhenAvailable
            $result.XmlStartWhenAvailable   = $xmlStartAvail
            $result.MultipleInstancesPolicy = [string]$task.Settings.MultipleInstances
            $result.ExecutionTimeLimit      = [string]$task.Settings.ExecutionTimeLimit
            $result.AllowStartOnDemand      = $allowDemand
            $result.LastRunTime             = if ($null -ne $info -and $info.LastRunTime -and $info.LastRunTime.Year -gt 1999) { $info.LastRunTime.ToString('yyyy-MM-ddTHH:mm:ssK') } else { $null }
            $result.LastTaskResult          = if ($null -ne $info) { [int]$info.LastTaskResult } else { $null }
            $result.NextRunTime             = if ($null -ne $info -and $info.NextRunTime -and $info.NextRunTime.Year -gt 1999) { $info.NextRunTime.ToString('yyyy-MM-ddTHH:mm:ssK') } else { $null }
            $result.Actions                 = $actJoined
            $result.ScheduledMode           = $schedMode
        }
    } catch {
        $result.Error = $_.Exception.Message
    }

    return [PSCustomObject]$result
}

if ($Mode -eq 'Status') {
    $rollingStatus = Get-RollingTaskStatusObject -Name $TaskName
    $holdsStatus   = Get-RollingTaskStatusObject -Name 'BookingOne_ReleaseExpiredHolds'
    $out = [ordered]@{
        ok                  = $true
        action              = 'Status'
        rolling_task        = $rollingStatus
        holds_task_readonly = [ordered]@{
            TaskName           = $holdsStatus.TaskName
            Exists             = $holdsStatus.Exists
            State              = $holdsStatus.State
            StartWhenAvailable = $holdsStatus.StartWhenAvailable
            LastRunTime        = $holdsStatus.LastRunTime
            LastTaskResult     = $holdsStatus.LastTaskResult
            NextRunTime        = $holdsStatus.NextRunTime
            Note               = 'Read-only status check; strictly independent & untouched.'
        }
    }
    $out | ConvertTo-Json -Depth 6
    exit 0
}

if ($Mode -eq 'Apply' -and -not $ConfirmOwnerApproval) {
    $blocked = [ordered]@{
        ok              = $false
        action          = 'Apply'
        status          = 'NEED_APPROVAL'
        message         = 'Auto-apply write scheduling (--apply) requires explicit owner approval via -ConfirmOwnerApproval. Use -Mode DryRun for safe read-only scheduling.'
        is_admin        = $IsAdministrator
        recommended_cmd = "powershell -ExecutionPolicy Bypass -File `"$PSCommandPath`" -Mode Apply -ConfirmOwnerApproval"
    }
    $blocked | ConvertTo-Json -Depth 5
    exit 3
}

if ($Mode -eq 'DryRun' -or $Mode -eq 'Apply') {
    if (-not (Test-Path -LiteralPath $BatPath)) {
        Write-Error "Batch runner not found: $BatPath"
        exit 1
    }

    $xmlContent = New-RollingCalendarTaskXml `
        -RunMode $Mode `
        -DailyTime $RunTime `
        -Days $HorizonDays `
        -MaxRowsPerRun $MaxRows `
        -RoomTypesCsv $CleanRoomTypes `
        -UserId $CurrentUser `
        -CommandPath $BatPath `
        -WorkingDirectory $WorkDir

    $xmlValid = $false
    $xmlStartWhenAvailable = $false
    try {
        [xml]$parsed = $xmlContent
        $xmlValid = ($null -ne $parsed.Task)
        $xmlStartWhenAvailable = ($null -ne $parsed.Task.Settings -and ([string]$parsed.Task.Settings.StartWhenAvailable -ieq 'true'))
    } catch {
        Write-Error "Generated Task Scheduler XML failed validation: $($_.Exception.Message)"
        exit 1
    }

    if (-not $xmlStartWhenAvailable) {
        Write-Error "Generated Task Scheduler XML is missing <StartWhenAvailable>true</StartWhenAvailable>."
        exit 1
    }

    if (-not [string]::IsNullOrWhiteSpace($ExportXmlPath)) {
        $parentDir = Split-Path -Parent $ExportXmlPath
        if ($parentDir -and -not (Test-Path -LiteralPath $parentDir)) {
            New-Item -ItemType Directory -Path $parentDir -Force | Out-Null
        }
        [System.IO.File]::WriteAllText($ExportXmlPath, $xmlContent, [System.Text.Encoding]::Unicode)
    }

    $tmpXml = Join-Path $env:TEMP ("bo_rolling_task_" + [Guid]::NewGuid().ToString('N') + ".xml")
    try {
        [System.IO.File]::WriteAllText($tmpXml, $xmlContent, [System.Text.Encoding]::Unicode)
        $schOut = & schtasks.exe /Create /TN $TaskName /XML $tmpXml /F 2>&1
        $schRc  = $LASTEXITCODE
    } finally {
        if (Test-Path -LiteralPath $tmpXml) {
            Remove-Item -LiteralPath $tmpXml -Force -ErrorAction SilentlyContinue
        }
    }

    if ($schRc -ne 0) {
        $errText = ($schOut | Out-String).Trim()
        $res = [ordered]@{
            ok                       = $false
            action                   = $Mode
            status                   = if (-not $IsAdministrator) { 'NEED_APPROVAL_OR_ELEVATED_PRIVILEGE_REQUIRED' } else { 'REGISTER_FAILED' }
            exit_code                = $schRc
            is_admin                 = $IsAdministrator
            xml_valid                = $xmlValid
            xml_start_when_available = $xmlStartWhenAvailable
            schtasks_output          = $errText
            task_status              = Get-RollingTaskStatusObject -Name $TaskName
        }
        $res | ConvertTo-Json -Depth 6
        exit $schRc
    }

    $res = [ordered]@{
        ok                       = $true
        action                   = $Mode
        status                   = 'REGISTERED'
        exit_code                = 0
        is_admin                 = $IsAdministrator
        xml_valid                = $xmlValid
        xml_start_when_available = $xmlStartWhenAvailable
        schtasks_output          = (($schOut | Out-String).Trim())
        task_status              = Get-RollingTaskStatusObject -Name $TaskName
    }
    $res | ConvertTo-Json -Depth 6
    exit 0
}

if ($Mode -eq 'Disable') {
    $schOut = & schtasks.exe /Change /TN $TaskName /DISABLE 2>&1
    $schRc  = $LASTEXITCODE
    $res = [ordered]@{
        ok              = ($schRc -eq 0)
        action          = 'Disable'
        exit_code       = $schRc
        is_admin        = $IsAdministrator
        schtasks_output = (($schOut | Out-String).Trim())
        task_status     = Get-RollingTaskStatusObject -Name $TaskName
    }
    $res | ConvertTo-Json -Depth 6
    exit $schRc
}

if ($Mode -eq 'Remove') {
    $schOut = & schtasks.exe /Delete /TN $TaskName /F 2>&1
    $schRc  = $LASTEXITCODE
    $res = [ordered]@{
        ok              = ($schRc -eq 0)
        action          = 'Remove'
        exit_code       = $schRc
        is_admin        = $IsAdministrator
        schtasks_output = (($schOut | Out-String).Trim())
        task_status     = Get-RollingTaskStatusObject -Name $TaskName
    }
    $res | ConvertTo-Json -Depth 6
    exit $schRc
}
