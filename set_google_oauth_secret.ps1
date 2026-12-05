$ErrorActionPreference = 'Stop'
$envPath = 'D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san\.env'
$phpExe = 'C:\xampp\php\php.exe'
$checkPhp = 'D:\Do_An_Tot_Nghiep\BookingOne\check_google_oauth_config.php'

if (-not (Test-Path $envPath)) {
    throw "Khong tim thay file .env tai $envPath"
}
if (-not (Test-Path $checkPhp)) {
    throw "Khong tim thay file kiem tra $checkPhp"
}

$existingLines = Get-Content $envPath -Encoding UTF8
$hasSecret = $false
foreach ($line in $existingLines) {
    if ($line -match '^\s*GOOGLE_OAUTH_CLIENT_SECRET\s*=\s*(.+)$') {
        $val = $Matches[1].Trim().Trim('"').Trim("'")
        if ($val -ne '') {
            $hasSecret = $true
            break
        }
    }
}

if ($hasSecret) {
    Write-Output 'GOOGLE_OAUTH_CLIENT_SECRET da ton tai trong .env, khong yeu cau nhap lai.'
} else {
    $sec = Read-Host 'Nhap Google OAuth Client Secret (ky tu se bi an)' -AsSecureString
    $bstr = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($sec)
    try {
        $plain = [System.Runtime.InteropServices.Marshal]::PtrToStringAuto($bstr)
    } finally {
        [System.Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
    }

    if ([string]::IsNullOrWhiteSpace($plain)) {
        throw 'Client Secret khong duoc de trong.'
    }

    $plain = $plain.Trim()
    $updated = @($existingLines | Where-Object { $_ -notmatch '^\s*GOOGLE_OAUTH_CLIENT_SECRET\s*=' })
    $updated += "GOOGLE_OAUTH_CLIENT_SECRET=$plain"
    Set-Content -Path $envPath -Value $updated -Encoding UTF8
    $plain = $null
    Write-Output 'Da luu GOOGLE_OAUTH_CLIENT_SECRET vao .env (da an gia tri).'
}

& $phpExe $checkPhp
