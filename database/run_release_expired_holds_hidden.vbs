Option Explicit
Dim shell, cmd, rc
Set shell = CreateObject("WScript.Shell")
cmd = Chr(34) & "C:\xampp\php\php.exe" & Chr(34) & " -f " & Chr(34) & "D:\Do_An_Tot_Nghiep\BookingOne\database\cron_release_expired_holds.php" & Chr(34) & " -- --source=windows_task_scheduler --limit=100"
rc = shell.Run(cmd, 0, True)
WScript.Quit rc
