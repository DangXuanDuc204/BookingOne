# BookingOne — Deployment & Operations Runbook (Commercial Hardening — BC173)

> **Scope:** Operational runbook for deploying, hardening, monitoring, backing up, upgrading, and safely restoring **BookingOne** (PHP + MariaDB/MySQL + Flask AI Recommendation Service).  
> **Security Guarantee:** Contains **0 real passwords**, **0 private keys**, **0 tokens**, and **0 customer PII**. All configuration snippets use placeholders only.

---

## 1. Architecture, Local Tuning Status & Commercial Upgrade Manifest

| Component | Recommended Commercial Production | Current Local Baseline (XAMPP — BC173 Tuned) | EOL / Risk Status |
|---|---|---|---|
| **Web / PHP** | Nginx + PHP-FPM **8.3 LTS / 8.4** (or Apache 2.4.62+ + PHP 8.3/8.4; Zend OPcache ON, `expose_php=Off`, `display_errors=Off`) | Apache 2.4.58 (`ServerTokens Prod`, `ServerSignature Off`, `mod_deflate` + `mod_expires` ON) + PHP 8.0.30 (`opcache` ON, `expose_php=Off`, `date.timezone=Asia/Ho_Chi_Minh`) | PHP 8.0.30 is **EOL** (ended Nov 2023). BC173 static scan of 174 PHP files found **0** PHP 8.3/8.4 deprecated fn or implicit-nullable incompatibilities. |
| **Database** | MariaDB **10.11 LTS / 11.4 LTS** (`bind-address=127.0.0.1`, `innodb_buffer_pool_size >= 512M–1G`, `STRICT_TRANS_TABLES`, strong `root` password, no `pma@localhost`) | MariaDB 10.4.32 (`ql_datphongkhachsan`, `+07:00`, `bookingone_app` & `bookingone_ai_ro` least-privilege) | MariaDB 10.4.32 is **EOL** (ended Jun 2024); local `my.ini` still has `innodb_buffer_pool_size=16M`, wildcard `bind-address`, and empty local XAMPP `root` password. |
| **AI Service** | Python 3.11–3.13 dedicated `venv` with pinned `requirements.lock` + **Gunicorn** (Linux) / **Waitress** (Windows) + **`pymysql`**, loopback/private VPC `:5000`, internal token auth | Python 3.13.1 + Waitress 3.0.2 (`127.0.0.1:5000`, 8 threads, ident `BookingOne-AI`) | Active support; isolate into dedicated `venv` + lockfile in production. |
| **Timezone** | `Asia/Ho_Chi_Minh` (`+07:00`) across OS, PHP (`php.ini` + `config.php`), MariaDB, and Python | Synchronized `+07:00` (including CLI via `php.ini`) | Verified. |

**Least-Privilege Database Accounts (Mandatory):**
- **PHP Web App (`bookingone_app`):** `SELECT, INSERT, UPDATE, DELETE, LOCK TABLES, EXECUTE, SHOW VIEW` on `ql_datphongkhachsan.*` only. Never run web traffic as `root`.
- **Flask AI (`bookingone_ai_ro`):** `SELECT, SHOW VIEW` on `ql_datphongkhachsan.*` only.
- **DDL Migrations:** Executed exclusively via controlled maintenance account during release windows.

### 1.1 Reversible Local XAMPP Runtime Tuning Applied in BC173
Backups of every pre-BC173 XAMPP config are stored at `backups/bc173_before_wave2/config_backups/` (`php.ini.pre_bc173.bak`, `httpd.conf.pre_bc173.bak`, `httpd-default.conf.pre_bc173.bak`, `httpd-bookingone.conf.pre_bc173.bak`, `my.ini.pre_bc173.bak`).
- **`C:\xampp\php\php.ini`:** Enabled `zend_extension=opcache`, `opcache.enable=1`, `opcache.memory_consumption=128`, `opcache.interned_strings_buffer=16`, `opcache.max_accelerated_files=10000`, `opcache.validate_timestamps=1`, `opcache.revalidate_freq=0` (instant reflection for dev/Wave 2 edits), `expose_php=Off`, `date.timezone=Asia/Ho_Chi_Minh`. *(Note: PHP 8.0.30 Win64 ZTS emits benign one-time `VirtualProtect() failed [87]` lines in Apache `error.log` when first caching a script into OPcache; this PHP 8.0 Windows bug is resolved in PHP 8.3/8.4 LTS and does not affect HTTP execution.)*
- **`C:\xampp\apache\conf\httpd.conf` & `extra\httpd-default.conf`:** Enabled `mod_deflate` + `mod_expires`, set `ServerTokens Prod` and `ServerSignature Off`.
- **Rollback:** Copy `backups/bc173_before_wave2/config_backups/*.pre_bc173.bak` back over their original paths, run `C:\xampp\apache\bin\httpd.exe -t`, and restart Apache.

### 1.2 Commercial Production Config Templates (`php.ini`, `httpd.conf`, `my.ini`)

#### Production `php.ini` (PHP 8.3 / 8.4 LTS)
```ini
expose_php = Off
display_errors = Off
display_startup_errors = Off
log_errors = On
date.timezone = Asia/Ho_Chi_Minh
memory_limit = 256M
max_execution_time = 60
session.use_strict_mode = 1
session.use_only_cookies = 1
session.cookie_httponly = 1
session.cookie_samesite = Lax
session.cookie_secure = 1

[opcache]
zend_extension = opcache
opcache.enable = 1
opcache.enable_cli = 0
opcache.memory_consumption = 256
opcache.interned_strings_buffer = 16
opcache.max_accelerated_files = 20000
; Use 0 for immutable CI/CD deployments (reload PHP-FPM on release) or 1 + revalidate_freq=2 for mutable servers
opcache.validate_timestamps = 0
opcache.revalidate_freq = 2
```

#### Production Apache (`httpd.conf` / `httpd-default.conf`)
```apache
ServerTokens Prod
ServerSignature Off
Timeout 60
KeepAlive On
MaxKeepAliveRequests 200
KeepAliveTimeout 5

LoadModule deflate_module modules/mod_deflate.so
LoadModule expires_module modules/mod_expires.so
LoadModule headers_module modules/mod_headers.so
LoadModule filter_module modules/mod_filter.so
```

#### Production MariaDB 10.11 / 11.4 LTS (`my.ini` / `50-server.cnf`) & Root Hardening
> **WARNING:** Do **not** modify or restart the live local `mysqld.exe` without a verified pre-change backup. Apply the following during a planned maintenance window or on the target production host:
```ini
[mysqld]
bind-address = 127.0.0.1
port = 3306
character-set-server = utf8mb4
collation-server = utf8mb4_unicode_ci
default-time-zone = '+07:00'

# Memory & Durability (size buffer pool to 50-70% of dedicated DB RAM; 256M minimum for small local/staging)
innodb_buffer_pool_size = 512M
innodb_log_file_size = 64M
innodb_log_buffer_size = 16M
innodb_flush_log_at_trx_commit = 1
innodb_lock_wait_timeout = 50
max_allowed_packet = 16M
max_connections = 151

# Observability & Strict SQL Mode (verify full regression suite before enforcing STRICT_TRANS_TABLES)
slow_query_log = 1
slow_query_log_file = /var/log/mysql/bookingone-slow.log
long_query_time = 0.5
sql_mode = STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION
```
**MariaDB Account Hardening SQL (run as DBA in staging/production):**
```sql
-- Replace <STRONG_ROOT_PASSWORD_32+_CHARS> via password manager; never commit real passwords
ALTER USER 'root'@'localhost' IDENTIFIED BY '<STRONG_ROOT_PASSWORD_32+_CHARS>';
ALTER USER 'root'@'127.0.0.1' IDENTIFIED BY '<STRONG_ROOT_PASSWORD_32+_CHARS>';
ALTER USER 'root'@'::1'       IDENTIFIED BY '<STRONG_ROOT_PASSWORD_32+_CHARS>';
-- Remove unused XAMPP phpMyAdmin account in production
DROP USER IF EXISTS 'pma'@'localhost';
FLUSH PRIVILEGES;
```

---

## 2. Environment Setup & Outside-Webroot Secrets (BC173 GATE 30/37)

All live credentials have been migrated **outside the Apache webroot (`booking_khach_san/`)** and are loaded centrally via `booking_khach_san/config/env-loader.php` (wired into `config/config.php`, `config/database.php`, and `config/google-oauth.php`).

### 2.1 Outside-Webroot Secret Files & Precedence
1. **OS / Process environment variables** (highest priority — Docker/Kubernetes/systemd/Vault secret injection never overwritten).
2. **`storage_secure_config/db_runtime.local.env`** (DB credentials `DB_*` for least-privilege `bookingone_app` and `AI_DB_*` for `bookingone_ai_ro`; override via `BOOKINGONE_DB_ENV_FILE`).
3. **`config_secrets/app_secrets.local.env`** (migrated SMTP, Google OAuth, `BOOKINGONE_*`, and internal AI token keys; override via `BOOKINGONE_APP_ENV_FILE` or `BOOKINGONE_SECRETS_DIR`).
4. **`config_secrets/ai_internal_token.local.env`** (256-bit random `BOOKINGONE_AI_INTERNAL_TOKEN` & `BOOKINGONE_INTERNAL_API_TOKEN` shared by PHP and Flask AI; override via `BOOKINGONE_AI_TOKEN_ENV_FILE`).
5. **`storage_secure_config/vnpay_merchant.local.env`** (VNPAY Sandbox/Production TMN, HashSecret, URLs, and CA bundle path `storage_secure_config/cacert.pem`).
6. **`booking_khach_san/.env`** contains **ZERO live secrets** (pointer comment only) and is additionally blocked with HTTP `403 Forbidden` by `.htaccess`.

### 2.2 Mandatory OS File Permissions
- **Windows NTFS (PowerShell):**
  ```powershell
  $u = [Security.Principal.WindowsIdentity]::GetCurrent().Name
  icacls D:\Do_An_Tot_Nghiep\BookingOne\config_secrets /inheritance:r /grant:r "NT AUTHORITY\SYSTEM:(OI)(CI)(F)" "BUILTIN\Administrators:(OI)(CI)(F)" "${u}:(OI)(CI)(F)"
  icacls D:\Do_An_Tot_Nghiep\BookingOne\config_secrets\app_secrets.local.env /inheritance:r /grant:r "NT AUTHORITY\SYSTEM:(F)" "BUILTIN\Administrators:(F)" "${u}:(F)"
  icacls D:\Do_An_Tot_Nghiep\BookingOne\config_secrets\ai_internal_token.local.env /inheritance:r /grant:r "NT AUTHORITY\SYSTEM:(F)" "BUILTIN\Administrators:(F)" "${u}:(F)"
  ```
- **Linux (`www-data` / service account):**
  ```bash
  chmod 700 /srv/bookingone/config_secrets /srv/bookingone/storage_secure_config
  chmod 600 /srv/bookingone/config_secrets/*.local.env /srv/bookingone/storage_secure_config/*.local.env
  chown -R www-data:www-data /srv/bookingone/config_secrets /srv/bookingone/storage_secure_config
  ```
- **Webroot Denial Verification:** Ensure HTTP `403`/`404` for `/.env`, `/BookingOne/.env`, `/BookingOne/config_secrets/`, `/BookingOne/config/`, `/BookingOne/includes/`, `/BookingOne/classes/`, `/BookingOne/router.php`, `/BookingOne/cron_*.php`, `/BookingOne/assets/images/IMAGE_LICENSES.json`, and ensure `booking_khach_san/assets/images/.htaccess` blocks PHP execution.

---

## 3. HTTPS, Reverse-Proxy, HTTP Headers & CSP Roadmap

`booking_khach_san/config/config.php` is environment-driven so local sandbox safety and commercial domain deployment work cleanly without code edits:

| Environment Variable | Local Default | Commercial Production Value | Behavior |
|---|---|---|---|
| `APP_ENV` | `local` | `production` | Blocks `@test.local` accounts fail-closed. |
| `BOOKINGONE_ALLOW_EXTERNAL_HOST` | `0` | `1` | When `0`, external domains / non-loopback `X-Forwarded-For` are restricted to `vnpay-ipn.php` & `vnpay-return.php` (403 elsewhere). When `1`, serves public traffic validated against `BOOKINGONE_ALLOWED_HOSTS`. |
| `BOOKINGONE_ALLOWED_HOSTS` | *(empty)* | `bookingone.vn,www.bookingone.vn` | Whitelists allowed `Host` headers; unknown hosts receive HTTP `400 Bad Request`. |
| `BOOKINGONE_BASE_URL` | *(auto)* | `https://bookingone.vn/` | Canonical URL used for password reset links, emails, and OAuth callbacks. |
| `BOOKINGONE_TRUST_PROXY` | `0` | `1` *(ONLY behind trusted TLS proxy)* | Honors `X-Forwarded-Proto: https` for `PHPSESSID` `Secure` flag, HSTS, and client IP resolution. |
| `BOOKINGONE_SESSION_IDLE_MINUTES` | `120` | `60`–`120` | Server-side idle expiry for authenticated sessions. |

**HTTP Security Headers Verified on Every Response (BC173):**
- `Server: Apache` (`ServerTokens Prod`, `ServerSignature Off` — zero OS/OpenSSL/PHP version disclosure)
- `X-Powered-By`: **absent** globally (`php.ini expose_php=Off`, `config.php header_remove`, `.htaccess Header always unset X-Powered-By`)
- `X-Content-Type-Options: nosniff` (single clean header on PHP pages, static assets, and 403/404 error responses)
- `X-Frame-Options: SAMEORIGIN`
- `Referrer-Policy: strict-origin-when-cross-origin`
- `Permissions-Policy: camera=(), microphone=(), geolocation=(self)`
- `Content-Security-Policy` (BC173 tightened): removed `'unsafe-eval'`, removed dev loopback `http://127.0.0.1:5000 http://localhost:5000` (AI calls are proxied server-side by PHP), removed wildcard `http:` from `img-src`, added `form-action 'self' https:;`, preserves MapLibre GL 4.7.1 `blob:` workers, Chart.js 4.4.4, FontAwesome 6.5.0, and Google Fonts.
- `Strict-Transport-Security: max-age=31536000; includeSubDomains` (sent automatically over HTTPS).

### 3.1 CSP Per-Request Nonce Migration Roadmap (Dropping `'unsafe-inline'`)
> **Critical CSP Rule:** Never add `'nonce-<val>'` alongside `'unsafe-inline'` in an enforcing `Content-Security-Policy` header until **all** inline `<script>` blocks carry that nonce (modern browsers ignore `'unsafe-inline'` the moment any `'nonce-...'` token is present).
1. **Phase 1 (Preparation):** Define `BOOKINGONE_CSP_NONCE = base64_encode(random_bytes(16))` in `config/config.php` and emit a parallel `Content-Security-Policy-Report-Only` header with `'nonce-...'` while keeping the enforcing policy functional.
2. **Phase 2 (Template Migration):** Refactor inline `onclick="..."`/`onchange="..."` attributes into external event listeners in `assets/js/` and add `nonce="<?= htmlspecialchars(BOOKINGONE_CSP_NONCE, ENT_QUOTES, 'UTF-8') ?>"` to every remaining `<script>` tag across public and admin templates.
3. **Phase 3 (Enforcement):** Verify 0 CSP violation reports across all user/admin/VNPAY/MapLibre journeys, then remove `'unsafe-inline'` from `script-src` in `config/config.php` and enable strict nonce enforcement.

---

## 4. Health Monitoring & Security Audit Logs

- **Health Endpoint:** `GET /BookingOne/health.php` (or `GET /health.php` at root domain)
  - Returns HTTP **200** JSON (`status: "ok"` or `"degraded"` if Flask AI is offline while DB is healthy) or HTTP **503** (`status: "unhealthy"`) if MariaDB is unreachable.
  - Response fields: `status`, `db_ok`, `flask_ai_ok`, `scheduler_last_run` (`release_expired_holds`, `rolling_calendar`), `app_tz`, `timestamp`. Contains **0 secrets / 0 versions / 0 PII**.
- **Security & Operational Logs:**
  - Database table: `SECURITY_AUDIT_LOG` (auth failures, lockouts, password resets, idle timeouts, logins).
  - Outside-webroot audit log: `storage_secure_config/security_audit.log`.
  - Scheduler JSONL logs: `storage/logs/rolling_calendar_scheduler.log`, `storage/logs/daily_backup_scheduler.log`, `database/logs/release_expired_holds.log`.
  - Application error log: `runtime_logs/php_errors.log` — configure log rotation (Linux `logrotate` weekly, keep 8 compressed archives; Windows scheduled rotation when > 20 MB).

---

## 5. Scheduler Operations (Windows `run_hidden.vbs`, Elevated `SYSTEM`/`S4U` & Linux Cron)

Three independent scheduled jobs maintain inventory integrity and disaster-recovery readiness:

| Job | Frequency | Script / Runner | Safety Guarantees |
|---|---|---|---|
| **Expired Hold Release** (`BookingOne_ReleaseExpiredHolds`) | Every **5 minutes** | `database/run_release_expired_holds.bat` -> `database/cron_release_expired_holds.php` *(canonical outside-webroot; obsolete `booking_khach_san/cron_release_expired_holds.php` retired to 403/CLI exit-2 stub)* | Advisory lock `bookingone_release_holds_lock`, batch cap `<= 50`, paid-booking immunity, late-VNPAY guard (Criteria C1–C9). |
| **Rolling Calendar Extension** (`BookingOne_ExtendRollingCalendar`) | Daily at **02:15 (+07:00)** | `database/run_extend_rolling_calendar.bat` -> `booking_khach_san/cron_extend_rolling_calendar.php` | **Dynamic discovery (BC173: `--room-types` allowlist removed from Task Scheduler)** + 9 eligibility checks + verified `CHINHSACH_KHACHSAN.Trang_Thai_Xac_Minh_Chinh_Sach='da_xac_minh'` policy guard + advisory lock `bookingone_rolling_calendar_extend` + `--max-rows=3000` water-filling cap. *(Onboarding requirement: a newly approved room type enters automatic 365-day extension once its partner is verified, its hotel payment/deposit policy is verified, and at least one verified `GIA_PHONG` rate with `Ngay_Ap_Dung <= CURDATE()` exists.)* |
| **Automated Daily Backup** (`BookingOne_DailyBackup`) | Daily at **03:00 (+07:00)** | `database/run_daily_backup.bat` -> `database/run_daily_backup.ps1` | Reads `storage_secure_config/db_runtime.local.env`, passes password ONLY via child `MYSQL_PWD` env, verifies non-zero size + `-- Dump completed`, writes `.sql` + `.sql.sha256` + `.manifest.json`, locks NTFS ACL via `icacls`, prunes ONLY `backups/automated_daily/` files older than 14 days. |

### 5.1 Silent Execution via `wscript.exe` + `run_hidden.vbs` (Zero Flashing Terminal)
All three tasks run via `C:\Windows\System32\wscript.exe` with `//B //NoLogo "D:\Do_An_Tot_Nghiep\BookingOne\database\run_hidden.vbs"` so no console window flashes on screen and exact exit codes propagate to Task Scheduler.

### 5.2 Elevated Administrator Commands: Switch Tasks to Non-Interactive `SYSTEM` / `S4U` Mode
> **Why:** On Windows, tasks registered from a non-elevated Medium-IL user shell use `LogonType=Interactive` and pause when the user logs off or after an unattended reboot. To run **whether user is logged on or not** without storing any user password, open **PowerShell as Administrator (UAC High-IL)** and run **Option A (`NT AUTHORITY\SYSTEM`, recommended for servers)** or **Option B (`S4U` under current user)**.

#### Option A — Run as `NT AUTHORITY\SYSTEM` (Non-Interactive, Survives Logoff & Reboot)
```powershell
# Run in an ELEVATED Administrator PowerShell window (Run as Administrator)
$ErrorActionPreference = 'Stop'
$sysPrincipal = New-ScheduledTaskPrincipal -UserId 'NT AUTHORITY\SYSTEM' -LogonType ServiceAccount -RunLevel Highest

foreach ($taskName in @(
    'BookingOne_ReleaseExpiredHolds',
    'BookingOne_ExtendRollingCalendar',
    'BookingOne_DailyBackup'
)) {
    Set-ScheduledTask -TaskName $taskName -Principal $sysPrincipal | Out-Null
}

# Verify all 3 tasks are Ready with LogonType=ServiceAccount (NT AUTHORITY\SYSTEM)
Get-ScheduledTask | Where-Object { $_.TaskName -like 'BookingOne*' } |
    Select-Object TaskName, State, @{N='Principal';E={$_.Principal.UserId}}, @{N='LogonType';E={$_.Principal.LogonType}}, @{N='RunLevel';E={$_.Principal.RunLevel}} |
    Format-Table -AutoSize

# Optional immediate verification trigger (checks exit code 0 under SYSTEM; verify ACLs already grant NT AUTHORITY\SYSTEM:(F))
Start-ScheduledTask -TaskName 'BookingOne_DailyBackup'
Start-ScheduledTask -TaskName 'BookingOne_ExtendRollingCalendar'
```
*(Note: `config_secrets/`, `storage_secure_config/`, and `backups/automated_daily/` already grant `NT AUTHORITY\SYSTEM:(F)` so SYSTEM execution works out of the box.)*

#### Option B — Run as Current User via `S4U` (Non-Interactive, Least-Privilege, No Password Stored)
```powershell
# Run in an ELEVATED Administrator PowerShell window (Run as Administrator)
$ErrorActionPreference = 'Stop'
$targetUser = "$env:USERDOMAIN\$env:USERNAME"
$s4uPrincipal = New-ScheduledTaskPrincipal -UserId $targetUser -LogonType S4U -RunLevel Limited

foreach ($taskName in @(
    'BookingOne_ReleaseExpiredHolds',
    'BookingOne_ExtendRollingCalendar',
    'BookingOne_DailyBackup'
)) {
    Set-ScheduledTask -TaskName $taskName -Principal $s4uPrincipal | Out-Null
}

Get-ScheduledTask | Where-Object { $_.TaskName -like 'BookingOne*' } |
    Select-Object TaskName, State, @{N='Principal';E={$_.Principal.UserId}}, @{N='LogonType';E={$_.Principal.LogonType}} |
    Format-Table -AutoSize
```

### 5.3 Linux Cron Equivalent (`/etc/cron.d/bookingone`)
```cron
TZ=Asia/Ho_Chi_Minh
*/5 * * * * www-data /usr/bin/php -f /srv/bookingone/database/cron_release_expired_holds.php -- --apply --acquire-lock --max-orders=50 --source=linux_cron >> /srv/bookingone/database/logs/release_expired_holds.log 2>&1
15 2 * * *  www-data /usr/bin/php -f /srv/bookingone/booking_khach_san/cron_extend_rolling_calendar.php -- --apply --acquire-lock --days=365 --max-rows=3000 >> /srv/bookingone/storage/logs/rolling_calendar_scheduler.log 2>&1
0  3 * * *  backup   /srv/bookingone/database/run_daily_backup.sh >> /srv/bookingone/storage/logs/daily_backup_scheduler.log 2>&1
```

---

## 6. Backup & Safe Off-Host Staging DB Restore Drill Procedure

### 6.1 Automated Daily Backup Policy
- **Local Schedule:** `BookingOne_DailyBackup` runs daily at `03:00 (+07:00)` into `backups/automated_daily/`, producing:
  - `ql_datphongkhachsan_YYYYMMDD_HHMMSS.sql` (dump via `bookingone_app`, `MYSQL_PWD` child env only, `--single-transaction --routines --triggers --default-character-set=utf8mb4`)
  - `ql_datphongkhachsan_YYYYMMDD_HHMMSS.sql.sha256` (standard checksum sidecar)
  - `ql_datphongkhachsan_YYYYMMDD_HHMMSS.manifest.json` + `latest_backup_manifest.json`
- **Retention:** Automatic 14-day retention scoped **strictly** to `backups/automated_daily/` (never touches manual `backups/bc*` snapshots).
- **Production Offsite Copy:** Encrypt archives (`age`/`gpg`/KMS) and replicate to offsite object storage (S3/R2/Azure Blob with Object Lock: **14 daily + 4 weekly + 3 monthly** snapshots). Back up `booking_khach_san/assets/images/` and `storage_secure_partner_docs/` alongside SQL dumps.

### 6.2 Safe Off-Host Staging DB Restore Drill (Quarterly / Pre-Go-Live)
> **ABSOLUTE RULE:** **NEVER** run a restore drill against the live production/local `ql_datphongkhachsan` database or on port `3306`! Always restore into a **separate staging host** or an **ephemeral isolated MariaDB container on a different port (e.g., `127.0.0.1:3307`)**.

1. **Step 1 — Verify backup file integrity & checksum BEFORE restore:**
   ```powershell
   $latest = Get-Content D:\Do_An_Tot_Nghiep\BookingOne\backups\automated_daily\latest_backup_manifest.json -Raw | ConvertFrom-Json
   $sqlFile = Join-Path D:\Do_An_Tot_Nghiep\BookingOne $latest.sql_dump.rel_path
   $shaFile = Join-Path D:\Do_An_Tot_Nghiep\BookingOne $latest.sql_dump.sha256_rel_path

   $computed = (Get-FileHash -LiteralPath $sqlFile -Algorithm SHA256).Hash.ToLowerInvariant()
   $expected = ((Get-Content -LiteralPath $shaFile -Raw).Trim() -split '\s+')[0].ToLowerInvariant()
   if ($computed -ne $expected) { throw "SHA-256 MISMATCH! Abort drill." }

   # Verify trailing '-- Dump completed' marker
   $tail = Get-Content -LiteralPath $sqlFile -Tail 10 | Out-String
   if ($tail -notmatch '--\s+Dump completed') { throw "Dump appears truncated! Abort drill." }
   Write-Output "INTEGRITY PASS: $sqlFile ($computed)"
   ```
2. **Step 2 — Launch an isolated ephemeral MariaDB staging instance (separate host or port `3307`):**
   ```bash
   docker run --rm -d --name bo_restore_drill \
     -e MARIADB_ROOT_PASSWORD='<DRILL_ONLY_EPHEMERAL_PASS>' \
     -e TZ=Asia/Ho_Chi_Minh \
     -p 127.0.0.1:3307:3306 \
     mariadb:10.11 --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci
   ```
3. **Step 3 — Create empty schema on the isolated staging instance & time the import (RTO):**
   ```bash
   # Pass password via MYSQL_PWD or prompt — never hardcode real production passwords
   export MYSQL_PWD='<DRILL_ONLY_EPHEMERAL_PASS>'
   mysql -h 127.0.0.1 -P 3307 -u root -e "CREATE DATABASE bookingone_restore_drill CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   time mysql -h 127.0.0.1 -P 3307 -u root --default-character-set=utf8mb4 bookingone_restore_drill < ql_datphongkhachsan_YYYYMMDD_HHMMSS.sql
   unset MYSQL_PWD
   ```
4. **Step 4 — Run non-destructive integrity verification queries against the isolated drill instance:**
   ```sql
   -- Execute on 127.0.0.1:3307 / bookingone_restore_drill ONLY
   SELECT
     (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE') AS base_tables,
     (SELECT COUNT(*) FROM information_schema.views  WHERE table_schema = DATABASE()) AS views_cnt,
     (SELECT COUNT(*) FROM KHACHSAN)     AS khachsan_rows,
     (SELECT COUNT(*) FROM LOAI_PHONG)   AS loaiphong_rows,
     (SELECT COUNT(*) FROM DATPHONG)     AS datphong_rows,
     (SELECT COUNT(*) FROM THANHTOAN)    AS thanhtoan_rows,
     (SELECT COUNT(*) FROM NGUOIDUNG)    AS nguoidung_rows,
     (SELECT COUNT(*) FROM PHONG_TON)    AS phong_ton_rows,
     (SELECT COUNT(*) FROM GIA_PHONG)    AS gia_phong_rows;

   -- Verify inventory invariant (0 negative stock or sum mismatches)
   SELECT COUNT(*) AS broken_inventory_rows
   FROM PHONG_TON
   WHERE So_Phong_Con_Trong < 0
      OR (So_Phong_Da_Dat + COALESCE(So_Phong_Bao_Tri,0) + So_Phong_Con_Trong) <> Tong_So_Phong;
   ```
   Confirm table count, row counts, foreign keys, and `broken_inventory_rows = 0` match the live baseline.
5. **Step 5 — Tear down the isolated staging container & record drill evidence:**
   ```bash
   docker rm -f bo_restore_drill
   ```
   Record drill date, backup filename, SHA-256, measured RTO (import seconds), RPO (backup age), and PASS/FAIL verdict in the operations log.

---

## 7. Media Licensing Governance (`IMAGE_LICENSES.json` v2.0-bc173)

- `booking_khach_san/assets/images/IMAGE_LICENSES.json` (HTTP `403` blocked) accounts for **100% (1,534 / 1,534)** of disk image files with **0** untracked assets and **0** misleading `*_official_verified` / `*_audit_verified` section tags.
- **Honest Commercial Status:** `verified_commercial_partner_hotel_photos_count = 0` (`commercial_verified = false` across all 1,534 assets).
  - **Academic Reference (`academic_reference_unlicensed_for_commercial`):** Third-party brand-scraped reference photos (`report79*` + `r81_*` + archive batches) are strictly marked `commercial_use_permitted = false` and MUST be replaced before commercial launch.
  - **Wikimedia Commons (`wikimedia_commons_attributed`):** All CC BY / CC BY-SA assets carry structured `license`, `license_url`, `author`, `source_url`, `attribution_required: true`, and `attribution_text` for compliant attribution rendering.
  - **Internal Demo (`internal_illustrative_demo_assets`):** Project demo/illustrative photos (including the 6 lossless `.png -> .jpg` normalized files) are marked `commercial_verified: false`.

---

## 8. VNPAY Production & Commercial Go-Live Checklist

Do **not** flip `VNPAY_ALLOW_PRODUCTION=1` until **every** gate below is verified and signed off by the Business Owner:

### Engineering & Security Gates
- [ ] Supported runtime installed: **PHP 8.3/8.4 LTS** (OPcache ON, `expose_php=Off`, `display_errors=Off`), **MariaDB 10.11/11.4 LTS** (`bind-address=127.0.0.1`, `STRICT_TRANS_TABLES`, strong `root` password, `pma@localhost` dropped), Flask AI behind Gunicorn/Waitress + dedicated `venv` + `pymysql`.
- [ ] Valid TLS certificate (HTTPS) on public domain + `BOOKINGONE_ALLOW_EXTERNAL_HOST=1`, `BOOKINGONE_ALLOWED_HOSTS=<domain>`, `BOOKINGONE_BASE_URL=https://<domain>/`, `BOOKINGONE_TRUST_PROXY=1` (if behind trusted TLS proxy).
- [ ] `APP_ENV=production` verified; all `@test.local` accounts disabled (`Trang_Thai='inactive'`, never deleted due to FK history).
- [ ] All local/dev secrets rotated in outside-webroot ACL-locked files (`config_secrets/` & `storage_secure_config/`): DB passwords, SMTP password, Google OAuth Client Secret, 256-bit `BOOKINGONE_AI_INTERNAL_TOKEN` / `BOOKINGONE_INTERNAL_API_TOKEN`, MariaDB `root` password.
- [ ] All 3 scheduled tasks switched to non-interactive `SYSTEM`/`S4U` (Windows Server) or `cron.d`/`systemd` timers (Linux), verified `exit_code=0`.
- [ ] `GET /health.php` returns HTTP 200 (`status: "ok"`, `db_ok: true`, `flask_ai_ok: true`), `Server: Apache` / stripped `X-Powered-By`, gzip enabled, and `assets/images/.htaccess` blocks `.php` execution.
- [ ] Off-host staging DB restore drill passed within target RTO/RPO; automated daily encrypted offsite backups active.

### VNPAY Production Switchover (`storage_secure_config/vnpay_merchant.local.env`)
- [ ] Signed commercial VNPAY Merchant contract and received live `VNPAY_TMN_CODE` & `VNPAY_HASH_SECRET`.
- [ ] Whitelisted production server outbound IPv4 (for QueryDR & Refund APIs — Sandbox WebAPI `99` confirmed external pre-HMAC failure requiring VNPAY merchant provisioning/IP whitelisting) and registered public HTTPS IPN URL (`https://<domain>/vnpay-ipn.php`) with VNPAY.
- [ ] Updated `VNPAY_URL=https://pay.vnpayment.vn/vpcpay.html`, `VNPAY_RETURN_URL=https://<domain>/vnpay-return.php`, `VNPAY_IPN_PUBLIC_BASE_URL=https://<domain>`, and verified `VNPAY_CA_BUNDLE` CA certificate bundle.
- [ ] Enabled `VNPAY_ALLOW_PRODUCTION=1` ONLY after completing VNPAY Production UAT (pay, IPN `RspCode=00`, QueryDR fail-closed HMAC check, partial/full refund reconciliation).

### Business, Legal & Content Gates (Owner Sign-Off Required)
- [ ] Vietnam e-commerce notification/registration with Ministry of Industry & Trade (MOIT — Decree 52/2013 & Decree 85/2021) and Personal Data Protection notice (Decree 13/2023/ND-CP).
- [ ] Signed partner contracts (`HOP_DONG_DOI_TAC`) & verified commission configurations (`CAU_HINH_HOA_HONG`) for live bookable hotels.
- [ ] Commercially licensed hotel & guide photography verified for all active listings (replacing all `commercial_verified: false` demo/academic-reference assets).
- [ ] Production SMTP sender domain authenticated (SPF, DKIM, DMARC) and Google OAuth production consent screen verified.
