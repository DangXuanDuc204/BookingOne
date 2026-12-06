Option Explicit
' Silent background wrapper for BookingOne Windows Scheduled Tasks.
' Runs target .bat/.exe with SW_HIDE (0) so no console window flashes on screen,
' waits for completion, and propagates the exact exit code to Task Scheduler.
Dim shell, i, arg, cmd, rc
If WScript.Arguments.Count < 1 Then WScript.Quit 1
Set shell = CreateObject("WScript.Shell")
cmd = """" & WScript.Arguments(0) & """"
For i = 1 To WScript.Arguments.Count - 1
    arg = WScript.Arguments(i)
    If InStr(arg, " ") > 0 Then
        cmd = cmd & " """ & arg & """"
    Else
        cmd = cmd & " " & arg
    End If
Next
rc = shell.Run("cmd.exe /d /c """ & cmd & """", 0, True)
WScript.Quit rc
