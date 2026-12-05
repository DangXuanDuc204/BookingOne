param(
    [string]$TunnelName = "bookingone-vnpay-ipn"
)
$ErrorActionPreference = "Stop"
$gatewayScript = "D:\Do_An_Tot_Nghiep\BookingOne\tools\vnpay_ipn_gateway.py"
$cloudflared   = "D:\Do_An_Tot_Nghiep\BookingOne\tools\cloudflared.exe"

Write-Host "Starting Isolated VNPay IPN Gateway on 127.0.0.1:8090..." -ForegroundColor Cyan
Start-Process -FilePath "python" -ArgumentList "`"$gatewayScript`"" -WindowStyle Minimized

Write-Host "Starting Cloudflare Named Tunnel '$TunnelName' -> http://127.0.0.1:8090..." -ForegroundColor Cyan
& $cloudflared tunnel run --url http://127.0.0.1:8090 $TunnelName
