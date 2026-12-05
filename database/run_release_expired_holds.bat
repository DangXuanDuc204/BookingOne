@echo off
REM [BC83.6] Script cho Windows Task Scheduler chay dinh ky moi 5 phut:
REM schtasks /Create /TN "BookingOne_ReleaseExpiredHolds" /TR "D:\Do_An_Tot_Nghiep\BookingOne\database\run_release_expired_holds.bat" /SC MINUTE /MO 5 /F
"C:\xampp\php\php.exe" -f "D:\Do_An_Tot_Nghiep\BookingOne\database\cron_release_expired_holds.php" -- --source=windows_task_scheduler --limit=100
