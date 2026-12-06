# BookingOne — Deployment & Operations Runbook (Commercial Hardening)

> **Scope:** Operational runbook for deploying, hardening, monitoring, backing up, and safely restoring **BookingOne** (PHP + MariaDB/MySQL + Flask AI Recommendation Service).  
> **Security Guarantee:** Contains **0 real passwords**, **0 private keys**, and **0 customer PII**. All configuration snippets use placeholder values only.

---

## 1. Architecture & Runtime Baseline

| Component | Recommended Commercial Production | Current Local Baseline (XAMPP) |
|---|---|---|
| **Web / PHP** | Nginx + PHP-FPM **8.2 / 8.3+** (Zend OPcache ON, `expose_php=Off`, `display_errors=Off`) | Apache 2.4.58 + PHP 8.0.30 (`http://localhost/BookingOne/`) |
| **Database** | MariaDB **10.11 LTS / 11.4 LTS** (`bind-address=127.0.0.1`, `innodb_buffer_pool_size >= 512M`, `STRICT_TRANS_TABLES`) | MariaDB 10.4.32 (`ql_datphongkhachsan`, `+07:00`) |
| **AI Service** | Python 3.11–3.13 + **Gunicorn** (Linux) / **Waitress** (Windows) + **`pymysql`**, loopback/private VPC `:5000` | Python 3.13.1 + Flask `:5000` (`127.0.0.1:5000`) |
| **Timezone** | `Asia/Ho_Chi_Minh` (`+07:00`) across OS, PHP, MariaDB, and Python | Synchronized `+07:00` |

**Least-Privilege Database Accounts (Mandatory):**
- **PHP Web App (`bookingone_app`):** `SELECT, INSERT, UPDATE, DELETE, LOCK TABLES, EXECUTE, SHOW VIEW` on `ql_datphongkhachsan.*` only. Never run web traffic as `root`.
- **Flask AI (`bookingone_ai_ro`):** `SELECT, SHOW VIEW` on `ql_datphongkhachsan.*` only.
- **DDL Migrations:** Executed exclusively via controlled maintenance account during release windows.

---

## 2. Environment Setup & Outside-Webroot Secrets

1. **Outside-webroot DB credentials** (never inside `booking_khach_san/`):
   - Copy `storage_secure_config/db_runtime.example.env` -> `storage_secure_config/db_runtime.local.env`.
   - Set strong passwords for `bookingone_app` and `bookingone_ai_ro`.
   - Restrict OS permissions:
     - **Windows NTFS:**
       ```powershell
       icacls storage_secure_config\db_runtime.local.env /inheritance:r /grant:r "$env:USERNAME:(R,W)" "SYSTEM:(F)"
       ```
     - **Linux:**
       ```bash
       chmod 600 storage_secure_config/db_runtime.local.env
       chown www-data:www-data storage_secure_config/db_runtime.local.env
       ```
2. **Outside-webroot VNPAY Merchant config:**
   - Copy `storage_secure_config/vnpay_merchant.example.env` -> `storage_secure_config/vnpay_merchant.local.env` and apply identical strict ACL/`chmod 600`.
3. **Application runtime environment variables:**
   - Use `booking_khach_san/.env.example` as reference. In production, inject secrets via OS/systemd/Docker/Vault environment variables rather than storing `.env` inside the webroot.
   - Verify `.htaccess` (Apache) or Nginx `location ~ /\.(env|git|ht)` returns **HTTP 403/404** for `.env`, `includes/`, `config/`, `classes/`, `admin/includes/`, and blocks PHP execution inside `assets/images/` (`booking_khach_san/assets/images/.htaccess`).

---

## 3. HTTPS, Reverse-Proxy & Host Security Flags

`booking_khach_san/config/config.php` is environment-driven so local sandbox safety and commercial domain deployment work cleanly without code edits:

| Environment Variable | Local Default | Commercial Production Value | Behavior |
|---|---|---|---|
| `APP_ENV` | `local` | `production` | Blocks `@test.local` accounts fail-closed. |
| `BOOKINGONE_ALLOW_EXTERNAL_HOST` | `0` | `1` | When `0`, external domains / non-loopback `X-Forwarded-For` are restricted to `vnpay-ipn.php` & `vnpay-return.php` (403 elsewhere). When `1`, serves public traffic validated against `BOOKINGONE_ALLOWED_HOSTS`. |
| `BOOKINGONE_ALLOWED_HOSTS` | *(empty)* | `bookingone.vn,www.bookingone.vn` | Whitelists allowed `Host` headers; unknown hosts receive HTTP `400 Bad Request` (prevents Host Header Injection). |
| `BOOKINGONE_BASE_URL` | *(auto)* | `https://bookingone.vn/` | Canonical URL used for password reset links, emails, and OAuth callbacks. |
| `BOOKINGONE_TRUST_PROXY` | `0` | `1` *(ONLY behind trusted TLS proxy)* | Honors `X-Forwarded-Proto: https` to set `PHPSESSID` `Secure` flag, `Strict-Transport-Security`, and `X-Forwarded-For` client IP resolution. |
| `BOOKINGONE_SESSION_IDLE_MINUTES` | `120` | `60`–`120` | Server-side idle expiry for authenticated sessions (redirects to `dang-nhap.php?expired=1` or JSON `401`). |

**Reverse Proxy (Nginx) Required Headers (when `BOOKINGONE_TRUST_PROXY=1`):**
```nginx
proxy_set_header Host              $host;
proxy_set_header X-Real-IP         $remote_addr;
proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
proxy_set_header X-Forwarded-Proto $scheme;
```
> **Warning:** Never expose Apache/PHP directly on public port 80/8080 with `BOOKINGONE_TRUST_PROXY=1`; firewall the origin so only the trusted reverse proxy can reach it.

**HTTP Security Headers Verified on Every Response (`config/config.php`):**
- `X-Content-Type-Options: nosniff`
- `X-Frame-Options: SAMEORIGIN`
- `Referrer-Policy: strict-origin-when-cross-origin`
- `Permissions-Policy: camera=(), microphone=(), geolocation=(self)`
- `Content-Security-Policy` (allows MapLibre GL `blob:` workers, OpenFreeMap/OSM tiles, Chart.js, FontAwesome, Google Fonts; sets `object-src 'none'; base-uri 'self'; frame-ancestors 'self'`)
- `Strict-Transport-Security: max-age=31536000; includeSubDomains` (sent automatically over HTTPS)
- `X-Powered-By` stripped via `header_remove('X-Powered-By')` (also set `ServerTokens Prod` & `ServerSignature Off` in Apache or `server_tokens off;` in Nginx).

---

## 4. Health Monitoring & Security Audit Logs

- **Health Endpoint:** `GET /BookingOne/health.php` (or `GET /health.php` at root domain)
  - Returns HTTP **200** JSON (`status: "ok"` or `"degraded"` if Flask AI is offline while DB is healthy) or HTTP **503** (`status: "unhealthy"`) if MariaDB is unreachable.
  - Response fields: `status`, `db_ok`, `flask_ai_ok`, `scheduler_last_run` (`release_expired_holds`, `rolling_calendar`), `app_tz`, `timestamp`. Contains **0 secrets / 0 versions / 0 PII**.
- **Security Audit Logs:**
  - Database table: `SECURITY_AUDIT_LOG` (auth failures, lockouts, password resets, idle timeouts, logins).
  - Outside-webroot fallback JSONL log: `storage_secure_config/security_audit.log`.
  - Application error log: `runtime_logs/php_errors.log` — configure log rotation (Linux `logrotate` weekly, keep 8 compressed archives; Windows scheduled rotation when > 20 MB).

---

## 5. Scheduler Operations (Windows `run_hidden.vbs` & Linux Cron)

Two independent scheduled jobs maintain inventory integrity:

| Job | Frequency | Script / Runner | Safety Guarantees |
|---|---|---|---|
| **Expired Hold Release** (`BookingOne_ReleaseExpiredHolds`) | Every **5 minutes** | `database/run_release_expired_holds.bat` -> `database/cron_release_expired_holds.php` | Advisory lock `bookingone_release_holds_lock`, batch cap `<= 50`, paid-booking immunity, late-VNPAY guard (Criteria C1–C9). Default `--dry-run`; pass `--apply` only when approved. |
| **Rolling Calendar Extension** (`BookingOne_ExtendRollingCalendar`) | Daily at **02:15 (+07:00)** | `database/run_extend_rolling_calendar.bat` -> `booking_khach_san/cron_extend_rolling_calendar.php` | Advisory lock `bookingone_rolling_calendar_extend`, `--max-rows=3000`, structured JSONL log in `storage/logs/rolling_calendar_scheduler.log`. |

### Windows Task Scheduler (Headless / Non-Interactive Setup)
- Run via `wscript.exe` + `database\run_hidden.vbs` so no console window flashes:
  ```text
  Program:   C:\Windows\System32\wscript.exe
  Arguments: //B //Nologo "D:\Do_An_Tot_Nghiep\BookingOne\database\run_hidden.vbs" "D:\Do_An_Tot_Nghiep\BookingOne\database\run_release_expired_holds.bat" --apply --acquire-lock --max-orders=50 --source=windows_task_scheduler
  ```
- **Production Requirement:** Configure task security options to **"Run whether user is logged on or not"** under a dedicated least-privilege Windows service account (do **not** leave as `Interactive only`).

### Linux Cron Equivalent (`/etc/cron.d/bookingone`)
```cron
TZ=Asia/Ho_Chi_Minh
*/5 * * * * www-data /usr/bin/php -f /srv/bookingone/database/cron_release_expired_holds.php -- --apply --acquire-lock --max-orders=50 --source=linux_cron >> /srv/bookingone/database/logs/release_expired_holds.log 2>&1
15 2 * * *  www-data /usr/bin/php -f /srv/bookingone/booking_khach_san/cron_extend_rolling_calendar.php -- --apply --acquire-lock --days=365 --max-rows=3000 >> /srv/bookingone/storage/logs/rolling_calendar_scheduler.log 2>&1
```

---

## 6. Backup & Safe Non-Destructive Restore Drill Procedure

### 6.1 Automated Daily Backup Policy
- **Frequency:** Daily at `03:00 (+07:00)` + mandatory pre-release snapshot before every migration.
- **Database Dump Command** (using `bookingone_app` or dedicated backup reader, NEVER putting passwords in CLI argv — use `--defaults-extra-file` or `MYSQL_PWD` in restricted subshell):
  ```bash
  mysqldump --defaults-extra-file=/etc/bookingone/backup_my.cnf \
    --single-transaction --routines --triggers --default-character-set=utf8mb4 \
    ql_datphongkhachsan | gzip -9 > /var/backups/bookingone/ql_datphongkhachsan_$(date +%Y%m%d_%H%M).sql.gz
  ```
- **Checksum & Offsite Copy:** Compute `sha256sum`, encrypt archive (`age`/`gpg`/KMS), sync to offsite object storage (S3/R2/Azure Blob with Object Lock), retain **7 daily + 4 weekly + 3 monthly** snapshots.
- **Files to Back Up Alongside SQL:** `booking_khach_san/assets/images/` (uploaded photos) and `storage_secure_partner_docs/` (encrypted partner legal vault).

### 6.2 Safe Non-Destructive Restore Drill (Quarterly / Pre-Go-Live)
> **Rule:** Never run a restore drill against the live production database. Always restore into an **isolated staging/ephemeral MariaDB instance** (e.g., separate staging host or ephemeral Docker container).

1. **Verify integrity before restore:**
   ```powershell
   Get-FileHash -Algorithm SHA256 backups\bc172_before_commercial_readiness\ql_datphongkhachsan_pre_bc172.sql
   ```
   Confirm SHA-256 matches `backup_manifest_*.json`.
2. **Spin up isolated staging DB container / staging instance** (separate port/host from production):
   ```bash
   docker run --rm -d --name bo_restore_drill -e MARIADB_ROOT_PASSWORD=DRILL_ONLY_PASS -p 127.0.0.1:3307:3306 mariadb:10.11
   ```
3. **Import backup into isolated instance** and measure elapsed time (RTO):
   ```bash
   mysql -h 127.0.0.1 -P 3307 -u root -p -e "CREATE DATABASE ql_datphongkhachsan CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   mysql -h 127.0.0.1 -P 3307 -u root -p ql_datphongkhachsan < ql_datphongkhachsan_backup.sql
   ```
4. **Verify row counts, routines, triggers & integrity:**
   - Compare row counts of `KHACHSAN`, `LOAI_PHONG`, `DATPHONG`, `THANHTOAN`, `NGUOIDUNG`, `PHONG_TON`, `GIA_PHONG` against the backup manifest.
   - Verify `SHOW TRIGGERS` and `SHOW PROCEDURE STATUS` match expected counts and `DATPHONG` totals reconcile.
5. **Tear down ephemeral drill instance** (`docker rm -f bo_restore_drill`) and record RPO/RTO results in the ops audit log.

---

## 7. VNPAY Production & Commercial Go-Live Checklist

Do **not** flip `VNPAY_ALLOW_PRODUCTION=1` until **every** gate below is verified and signed off by the Business Owner:

### Engineering & Security Gates
- [ ] Supported runtime installed: PHP 8.2/8.3+ (OPcache ON), MariaDB 10.11/11.4 LTS (`bind-address=127.0.0.1`, `STRICT_TRANS_TABLES`), Flask behind Gunicorn/Waitress + `pymysql`.
- [ ] Valid TLS certificate (HTTPS) on public domain + `BOOKINGONE_ALLOW_EXTERNAL_HOST=1`, `BOOKINGONE_ALLOWED_HOSTS=<domain>`, `BOOKINGONE_BASE_URL=https://<domain>/`, `BOOKINGONE_TRUST_PROXY=1` (if behind proxy).
- [ ] `APP_ENV=production` verified; all `@test.local` accounts disabled (`Trang_Thai='inactive'`, never deleted due to FK history).
- [ ] All local/dev secrets rotated (DB passwords, SMTP password, Google OAuth Client Secret, 256-bit `BOOKINGONE_INTERNAL_API_TOKEN`, MariaDB `root` password).
- [ ] `GET /health.php` returns HTTP 200 (`status: "ok"`, `db_ok: true`, `flask_ai_ok: true`), security headers verified, and `assets/images/.htaccess` blocks `.php` execution while serving images HTTP 200.
- [ ] Non-destructive restore drill passed on staging within target RTO/RPO; automated daily offsite backups active.

### VNPAY Production Switchover (`storage_secure_config/vnpay_merchant.local.env`)
- [ ] Signed commercial VNPAY Merchant contract and received live `VNPAY_TMN_CODE` & `VNPAY_HASH_SECRET`.
- [ ] Whitelisted production server outbound IP (for QueryDR & Refund APIs) and registered public HTTPS IPN URL (`https://<domain>/vnpay-ipn.php`) with VNPAY.
- [ ] Updated `VNPAY_URL=https://pay.vnpayment.vn/vpcpay.html`, `VNPAY_RETURN_URL=https://<domain>/vnpay-return.php`, `VNPAY_IPN_PUBLIC_BASE_URL=https://<domain>`, and verified `VNPAY_CA_BUNDLE` CA certificate bundle.
- [ ] Enabled `VNPAY_ALLOW_PRODUCTION=1` ONLY after completing VNPAY Production UAT (pay, IPN `RspCode=00`, QueryDR fail-closed HMAC check, partial/full refund reconciliation).

### Business, Legal & Content Gates (Owner Sign-Off Required)
- [ ] Vietnam e-commerce notification/registration with Ministry of Industry & Trade (MOIT — Decree 52/2013 & Decree 85/2021) and Personal Data Protection notice (Decree 13/2023/ND-CP).
- [ ] Signed partner contracts (`HOP_DONG_DOI_TAC`) & verified commission configurations (`CAU_HINH_HOA_HONG`) for live bookable hotels.
- [ ] Commercially licensed hotel & guide photography verified for all active listings.
- [ ] Production SMTP sender domain authenticated (SPF, DKIM, DMARC) and Google OAuth production consent screen verified.
