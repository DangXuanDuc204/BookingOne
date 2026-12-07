# BookingOne — Deployment & Operations Runbook (Commercial Production Readiness — BC174)

> **Scope:** Operational runbook for deploying, hardening, monitoring, encrypting backups, upgrading runtimes, configuring least-privilege schedulers, and safely restoring **BookingOne** (PHP + MariaDB/MySQL + Flask AI Recommendation Service).  
> **Companion Commercial Package:** Complete 12-artifact production deployment manifest package located under `docs/production_readiness/` (`01`–`12`, `php_extensions.json`, candidate local XAMPP patches) plus strictly pinned `BookingOne_AI/requirements.lock`.  
> **Security Guarantee:** Contains **0 real passwords**, **0 private keys**, **0 tokens**, **0 personal usernames**, and **0 customer PII**. All configuration snippets use placeholders only.

---

## 1. Architecture, Local Tuning Status & Commercial Production Package (`docs/production_readiness/`)

| Component | Recommended Commercial Production | Current Local Baseline (XAMPP — Dev Only) | EOL / Risk Status |
|---|---|---|---|
| **Web / PHP** | Nginx 1.26+ + PHP-FPM **8.3 LTS / 8.4** (or Apache 2.4.62+ + PHP-FPM 8.3/8.4; Zend OPcache ON, `expose_php=Off`, `display_errors=Off`) | Apache 2.4.58 (`ServerTokens Prod`, `ServerSignature Off`, `mod_deflate` + `mod_expires` ON) + PHP 8.0.30 (`opcache` ON, `expose_php=Off`, `date.timezone=Asia/Ho_Chi_Minh`) | PHP 8.0.30 is **EOL** (ended 2023-11-26). BC174 scan of 186 PHP files confirmed **0** PHP 8.3 incompatibilities; only 7 `fputcsv()` calls require explicit `$escape` arg for PHP 8.4. |
| **Database** | MariaDB **10.11 LTS / 11.4 LTS** (`bind-address=127.0.0.1`, `local_infile=0`, `innodb_buffer_pool_size >= 512M–4G`, `STRICT_TRANS_TABLES`, strong `root` password, no `pma@localhost`) | MariaDB 10.4.32 (`ql_datphongkhachsan`, `+07:00`, 73 InnoDB tables + 3 views, `bookingone_app` & `bookingone_ai_ro` least-privilege) | MariaDB 10.4.32 is **EOL** (ended 2024-06-18). Safe reversible local XAMPP patches ready in `docs/production_readiness/12_LOCAL_XAMPP_SAFE_HARDENING_PATCHES.md`. |
| **AI Service** | Python 3.12–3.13 dedicated isolated `.venv` installed from **`BookingOne_AI/requirements.lock`** (13 direct + 24 transitive pinned pkgs, `pip check=0`) + **Gunicorn** (Linux) / **Waitress** (Windows Service via NSSM) + `pymysql`, loopback `127.0.0.1:5000`, 256-bit internal token auth | Python 3.13.1 + Waitress 3.0.2 (`127.0.0.1:5000`, 8 threads, ident `BookingOne-AI`) | Active support; deploy inside isolated `.venv` using `BookingOne_AI/requirements.lock` in staging/production. |
| **Timezone** | `Asia/Ho_Chi_Minh` (`+07:00`) across OS, PHP (`php.ini` + `config.php`), MariaDB, and Python `ZoneInfo` | Synchronized `+07:00` across Web, CLI, MariaDB, and Python | Verified. |

### 1.1 Commercial Production Readiness Package Index (`docs/production_readiness/`)
1. `01_RUNTIME_AND_STACK_MANIFEST.json` + `php_extensions.json` — Machine-readable LTS stack manifest & verified PHP extension requirements.
2. `02_APACHE_NGINX_HTTPS_HSTS_CSP.conf` — Production Nginx 1.26+ & Apache 2.4.62+ TLS 1.3, HSTS preload, strict CSP nonce reference, edge rate limits, and query-string log redaction (`SEC-LOG-02`).
3. `03_MARIADB_PRODUCTION_MY.cnf` — Production MariaDB 10.11/11.4 LTS tuning, binlog PITR, least-privilege grants, and DBA `root` rotation checklist.
4. `04_SERVICE_STARTUP_WAITRESS_AND_WINDOWS_LINUX.md` — Hardened Linux `systemd` units/timers & Windows NSSM service setup for Waitress/Gunicorn, PHP-FPM, and MariaDB.
5. `05_setup_least_privilege_schedulers.ps1` — Elevated Administrator script configuring dedicated least-privilege non-interactive **`BookingOneSvc`** / AD **`gMSA`** (explicitly NOT `SYSTEM`!) across all 4 BookingOne scheduled tasks.
6. `06_BACKUP_ENCRYPTION_OFFSITE_RPO_RTO.md` — AES-256-GCM (`B1GCM01`) key management, rotation, offsite WORM S3/R2 replication hook, and RPO/RTO targets.
7. `07_OFFHOST_STAGING_RESTORE_DRILL_PLAYBOOK.md` — Isolated `:3307` / separate-host decrypt-and-restore drill playbook (never touches live `ql_datphongkhachsan`).
8. `08_STAGING_SOAK_LOAD_TEST_PLAN_K6.js` + `.md` — Controlled 50–200 CCU off-host staging soak & bounded checkout contention suite.
9. `09_SECRET_ROTATION_AND_LOG_REDACTION.md` — Zero-downtime rotation SOP for all 7 secret classes plus log redaction & rotation policy.
10. `10_MIGRATION_ROLLBACK_AND_RELEASE_CHECKLIST.md` — Zero-data-loss migration SOP, instant rollback runbooks, and master Go-Live checklist.
11. `11_VIETNAM_LEGAL_COMPLIANCE_2025_2026.md` — Verified 2025–2026 Vietnam statutory checklist for legal & tax counsel sign-off.
12. `12_LOCAL_XAMPP_SAFE_HARDENING_PATCHES.md` + `local_xampp_my_ini_patch.txt` + `local_xampp_php_ini_patch.txt` — Exact reversible local XAMPP tuning patches for controlled Coordinator rollout.

### 1.2 Least-Privilege Database Accounts (Mandatory)
- **PHP Web App (`bookingone_app`):** `SELECT, INSERT, UPDATE, DELETE, LOCK TABLES, EXECUTE, SHOW VIEW` on `ql_datphongkhachsan.*` only. Never run web traffic as `root`.
- **Flask AI (`bookingone_ai_ro`):** `SELECT, SHOW VIEW` on `ql_datphongkhachsan.*` only.
- **Logical Backup (`bookingone_backup` in production; `bookingone_app` locally):** Read + `LOCK TABLES, SHOW VIEW, TRIGGER, EVENT` only.
- **DDL Migrations:** Executed exclusively via controlled DBA maintenance account during release windows.

---

## 2. Environment Setup, Outside-Webroot Secrets & NTFS/POSIX ACLs (GATE 30/37)

All live credentials reside strictly **outside the webroot (`booking_khach_san/`)** and load centrally via `booking_khach_san/config/env-loader.php`:

### 2.1 Outside-Webroot Secret Files & Precedence
1. **OS / Process environment variables** (highest priority — systemd/Docker/Vault injection never overwritten).
2. **`storage_secure_config/db_runtime.local.env`** (`DB_*` for `bookingone_app` and `AI_DB_*` for `bookingone_ai_ro`; override via `BOOKINGONE_DB_ENV_FILE`).
3. **`config_secrets/app_secrets.local.env`** (SMTP, Google OAuth, `BOOKINGONE_*`; managed for OAuth via `set_google_oauth_secret.ps1` which enforces outside-webroot storage and refuses legacy `booking_khach_san/.env`).
4. **`config_secrets/ai_internal_token.local.env`** (256-bit `BOOKINGONE_AI_INTERNAL_TOKEN` & `BOOKINGONE_INTERNAL_API_TOKEN`).
5. **`config_secrets/backup_master.key`** (256-bit CSPRNG AES-256-GCM master key for encrypted daily backups; gitignored; strictly ACL-locked; NEVER printed or stored inside `backups/`).
6. **`storage_secure_config/vnpay_merchant.local.env`** (VNPAY TMN, HashSecret, URLs, CA bundle `storage_secure_config/cacert.pem`).
7. **`booking_khach_san/.env`** contains **ZERO live secrets** (comment pointer only) and is denied HTTP `403 Forbidden`.

### 2.2 Mandatory OS File Permissions (Secrets + Private Document Storage)
Both secret directories AND private upload directories (`storage_private/` refund proofs and `storage_secure_partner_docs/` partner KYC/commission proofs) MUST block broad `Users` / `Authenticated Users` access:

- **Windows NTFS (PowerShell — dynamic current operator, zero hardcoded username):**
  ```powershell
  $u = [Security.Principal.WindowsIdentity]::GetCurrent().Name
  foreach ($d in @(
      'D:\Do_An_Tot_Nghiep\BookingOne\config_secrets',
      'D:\Do_An_Tot_Nghiep\BookingOne\storage_secure_config',
      'D:\Do_An_Tot_Nghiep\BookingOne\storage_private',
      'D:\Do_An_Tot_Nghiep\BookingOne\storage_secure_partner_docs',
      'D:\Do_An_Tot_Nghiep\BookingOne\backups\automated_daily'
  )) {
      icacls $d /inheritance:r /grant:r "NT AUTHORITY\SYSTEM:(OI)(CI)(F)" "BUILTIN\Administrators:(OI)(CI)(F)" "${u}:(OI)(CI)(F)"
  }
  icacls D:\Do_An_Tot_Nghiep\BookingOne\config_secrets\backup_master.key /inheritance:r /grant:r "NT AUTHORITY\SYSTEM:(F)" "BUILTIN\Administrators:(F)" "${u}:(F)"
  ```
- **Linux (`chmod 700` / `600`):** See `docs/production_readiness/04_SERVICE_STARTUP_WAITRESS_AND_WINDOWS_LINUX.md` Section 1.1.
- **Webroot Denial Verification:** Assert HTTP `403`/`404` for `/.env`, `/config/`, `/includes/`, `/classes/`, `/admin/includes/`, `/config_secrets/`, `/storage_secure_config/`, `/router.php`, `/cron_*.php`, `/assets/images/IMAGE_LICENSES.json`, and verify `booking_khach_san/assets/images/.htaccess` blocks `.php` execution.

---

## 3. HTTPS, Reverse-Proxy, HTTP Headers, CSP Nonce & Log Redaction

Configure production environment variables via Nginx/Apache (`02_APACHE_NGINX_HTTPS_HSTS_CSP.conf`) with zero code edits:

| Environment Variable | Local Default | Commercial Production Value | Behavior |
|---|---|---|---|
| `APP_ENV` | `local` | `production` | Blocks `@test.local` accounts fail-closed. |
| `BOOKINGONE_ALLOW_EXTERNAL_HOST` | `0` | `1` | When `0`, external domains are blocked except VNPAY callbacks; when `1`, validates against `BOOKINGONE_ALLOWED_HOSTS`. |
| `BOOKINGONE_ALLOWED_HOSTS` | *(empty)* | `<DOMAIN>,www.<DOMAIN>` | Whitelists valid `Host` headers (HTTP `400` otherwise). |
| `BOOKINGONE_BASE_URL` | *(auto)* | `https://<DOMAIN>/` | Canonical origin for reset links, emails, and OAuth callbacks. |
| `BOOKINGONE_TRUST_PROXY` | `0` | `1` *(ONLY behind trusted TLS proxy)* | Honors `X-Forwarded-Proto: https` for `PHPSESSID` `Secure` cookie & HSTS. |
| `BOOKINGONE_SESSION_IDLE_MINUTES` | `120` | `60`–`120` | Server-side idle expiry for authenticated sessions. |

- **HTTP Security & CSP Policy:** `ServerTokens Prod`, `ServerSignature Off`, absent `X-Powered-By`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy`, HSTS over HTTPS, and per-request CSP cryptographic nonce (`script-src-elem 'self' 'nonce-<rand>' ...`; zero `unsafe-eval`).
- **Log Redaction & Rotation (`09_SECRET_ROTATION_AND_LOG_REDACTION.md`):** Never log raw `receipt_token`, `vnp_SecureHash`, `vnp_TmnCode`, `vnp_TxnRef`, `token`, `code`, or `state` in HTTP access logs (`SEC-LOG-02`) or security audit logs (`SEC-LOG-01`). Rotate all web, app, scheduler, and MariaDB slow logs daily (14-day retention).

---

## 4. Health Monitoring & Security Audit Logs

- **Health Endpoint:** `GET /BookingOne/health.php` (or `GET /health.php` at root domain) -> HTTP `200` JSON (`status`, `db_ok`, `flask_ai_ok`, `scheduler_last_run`, `app_tz`, `timestamp`) or HTTP `503` if MariaDB is unreachable. Contains **0 secrets / 0 versions / 0 PII**.
- **AI Health Endpoint:** `GET http://127.0.0.1:5000/api/health` (loopback only).
- **Operational Logs:** `SECURITY_AUDIT_LOG` table, `storage_secure_config/security_audit.log`, `storage/logs/rolling_calendar_scheduler.log`, `storage/logs/daily_backup_scheduler.log`, `database/logs/release_expired_holds.log`, `runtime_logs/php_errors.log`, and MariaDB `bookingone-slow.log`.

---

## 5. Least-Privilege Non-Interactive Scheduler Operations (WR-NFR-004 / GATE 35)

Four scheduled jobs maintain inventory integrity, async email reliability, and encrypted disaster recovery:

| Job | Frequency | Script / Runner | Safety Guarantees |
|---|---|---|---|
| **Expired Hold Release** (`BookingOne_ReleaseExpiredHolds`) | Every **5 minutes** | `database/run_release_expired_holds.bat` -> `database/cron_release_expired_holds.php` | Advisory lock `bookingone_release_holds_lock`, batch cap `<= 50`, paid-booking immunity, late-VNPAY guard (C1–C9). |
| **Rolling Calendar Extension** (`BookingOne_ExtendRollingCalendar`) | Daily at **02:15 (+07:00)** | `database/run_extend_rolling_calendar.bat` -> `booking_khach_san/cron_extend_rolling_calendar.php` | Dynamic discovery + 9 eligibility checks + verified hotel policy guard + advisory lock + `--max-rows=3000`. |
| **Encrypted Daily Backup** (`BookingOne_DailyBackup`) | Daily at **03:00 (+07:00)** | `database/run_daily_backup.bat -Encrypt` -> `database/run_daily_backup.ps1` + `database/backup_crypto.php` | `MYSQL_PWD` & `BO_BACKUP_KEY_FILE` child env only, AES-256-GCM AEAD (`B1GCM01`), round-trip decrypt SHA-256 verify, ACL lock, 14-day retention strictly inside `backups/automated_daily/`. |
| **Async Email Queue Worker** (`BookingOne_ProcessEmailQueue`) | Every **5 minutes (PT5M)** | `database/run_email_queue.bat` -> `database/cron_process_email_queue.php` *(WR-BOOK-016)* | Advisory lock, bounded retry/backoff, masked PII logging, zero checkout blocking. |

### 5.1 Windows Production: Dedicated Least-Privilege `BookingOneSvc` / AD `gMSA` (EXPLICITLY NOT `SYSTEM`!)
> **Security Rule (BC174):** **DO NOT** run PHP/PowerShell/batch scheduled tasks as `NT AUTHORITY\SYSTEM`! Running application automation as `SYSTEM` violates Principle of Least Privilege because script compromise yields full OS takeover.

Run the elevated Administrator setup script (`docs/production_readiness/05_setup_least_privilege_schedulers.ps1`) to switch all 4 tasks from local `Interactive` mode to non-interactive `RunLevel = Limited` execution under **`.\BookingOneSvc`** (standalone Windows) or **`DOMAIN\gMSA_BookingOne$`** (Active Directory):

```powershell
# Run in an ELEVATED Administrator PowerShell window (Run as Administrator)
# Standalone Windows Server / Windows 11 (creates non-admin .\BookingOneSvc + grants SeBatchLogonRight + minimal NTFS ACLs):
.\docs\production_readiness\05_setup_least_privilege_schedulers.ps1 -Mode LocalServiceAccount

# Enterprise Active Directory (zero manual password management via gMSA):
.\docs\production_readiness\05_setup_least_privilege_schedulers.ps1 -Mode gMSA -ServiceAccount 'CORP\gMSA_BookingOne$'

# Read-only status audit:
.\docs\production_readiness\05_setup_least_privilege_schedulers.ps1 -VerifyOnly
```

### 5.2 Linux Production (`systemd` Timers)
Use hardened `systemd` timers running under dedicated `/usr/sbin/nologin` users `bookingone-cron` and `bookingone-backup` (`docs/production_readiness/04_SERVICE_STARTUP_WAITRESS_AND_WINDOWS_LINUX.md` Section 1.4).

---

## 6. AES-256-GCM Encrypted Backup & Isolated `:3307` Restore Drill (WR-NFR-004 / GATE 36)

Full technical procedures reside in `docs/production_readiness/06_BACKUP_ENCRYPTION_OFFSITE_RPO_RTO.md` and `docs/production_readiness/07_OFFHOST_STAGING_RESTORE_DRILL_PLAYBOOK.md`:

- **Local Live Automated Encryption:** `BookingOne_DailyBackup` invokes `database/run_daily_backup.ps1 -Encrypt`, which dumps `ql_datphongkhachsan`, encrypts via native PHP OpenSSL `aes-256-gcm` (`database/backup_crypto.php`, 4 MiB streaming chunks, 12-byte random base IV + per-chunk counter nonce, 16-byte GCM tags on header + every chunk, `key_id` in authenticated AAD), writes `.sql.enc` + `.sql.enc.sha256`, locks NTFS ACLs, and executes **mandatory streaming round-trip decrypt + SHA-256 bit-for-bit verification** before recording success in `latest_backup_manifest.json`.
- **Zero-Plaintext Production Flag:** Pass `-Encrypt -RemovePlaintext` (plus `-OffsiteHook <worm_upload.ps1>`) on production servers so plaintext `.sql` is deleted immediately after round-trip verification passes and `.sql.enc` replicates to WORM object storage (14 daily + 4 weekly + 3 monthly).
- **Master Key Escrow & Rotation:** Store `config_secrets/backup_master.key` offline in Owner KMS/Password Manager before relying on backups for DR; rotate every 90–180 days using `php database/backup_crypto.php rotate-key-check`.
- **Quarterly Off-Host Restore Drill:** **NEVER** restore into live port `3306` / `ql_datphongkhachsan`. Always decrypt and import into an ephemeral isolated MariaDB 10.11/11.4 container on `127.0.0.1:3307`, verifying `>= 73` tables, `3` views, row-count parity, `0` broken `PHONG_TON` rows, and measured RTO (`<= 30 min` commercial target).

---

## 7. Media Licensing Governance (`IMAGE_LICENSES.json` v2.4-bc178)

- `booking_khach_san/assets/images/IMAGE_LICENSES.json` (HTTP `403` blocked) accounts for **100% (1,865 / 1,865)** of disk image files with **0** untracked assets and exact 3-way parity (`disk == QUAN_TRI_BAN_QUYEN_ANH == IMAGE_LICENSES.json v2.4-bc178`).
- **Honest Commercial Status:** `verified_commercial_partner_hotel_photos_count = 0` (`commercial_verified = false`, Guard 1E HTTP `422` locked, `LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh = 0`). All academic-reference and illustrative demo assets MUST be replaced with commercially licensed hotel/guide imagery before public launch.

---

## 8. VNPAY Production & Commercial Go-Live Sign-Off

Full master checklist is maintained in `docs/production_readiness/10_MIGRATION_ROLLBACK_AND_RELEASE_CHECKLIST.md` and `docs/production_readiness/11_VIETNAM_LEGAL_COMPLIANCE_2025_2026.md`. Do **not** flip `VNPAY_ALLOW_PRODUCTION=1` until **every** technical, financial, and legal gate below is signed off by the Business Owner:

### Technical, Security & DR Gates
- [ ] Supported LTS stack provisioned (`01_RUNTIME_AND_STACK_MANIFEST.json`): **PHP 8.3/8.4 LTS**, **MariaDB 10.11/11.4 LTS** (`03_MARIADB_PRODUCTION_MY.cnf`), **Python 3.13 dedicated `.venv`** from `BookingOne_AI/requirements.lock`.
- [ ] HTTPS TLS 1.3 + HSTS + per-request CSP nonce + redacted/rotated access logs (`02_APACHE_NGINX_HTTPS_HSTS_CSP.conf`), `APP_ENV=production`, `@test.local` disabled (`Trang_Thai='inactive'`).
- [ ] All 7 secret classes rotated for production outside webroot (`09_SECRET_ROTATION_AND_LOG_REDACTION.md`); strict NTFS/POSIX ACLs verified on secrets, `storage_private/`, `storage_secure_partner_docs/`, and `backups/automated_daily/`.
- [ ] All 4 scheduled tasks running non-interactively under least-privilege `BookingOneSvc` / AD `gMSA` (or Linux `systemd` timers) — NEVER `SYSTEM` or `root`.
- [ ] Offsite WORM encrypted backups active + key escrowed offline + isolated `:3307` staging restore drill PASSED (`07_OFFHOST_STAGING_RESTORE_DRILL_PLAYBOOK.md`).
- [ ] Off-host 50–200 CCU k6 staging soak & bounded checkout contention suite PASSED (`08_STAGING_SOAK_LOAD_TEST_PLAN_K6.md`).

### VNPAY Production Switchover (`storage_secure_config/vnpay_merchant.local.env`)
- [ ] Signed commercial VNPAY Merchant contract, live `VNPAY_TMN_CODE` & `VNPAY_HASH_SECRET`, whitelisted outbound IPv4 for QueryDR/Refund, registered public HTTPS IPN URL (`https://<DOMAIN>/vnpay-ipn.php`), and passed Production UAT before setting `VNPAY_ALLOW_PRODUCTION=1`.

### Business, Content & Vietnam 2025–2026 Legal Compliance (Qualified Counsel Sign-Off Required)
- [ ] **Personal Data Protection:** Law on Personal Data Protection **No. 91/2025/QH15** & **Decree No. 356/2025/ND-CP** (effective 2026-01-01, replacing Decree 13/2023/ND-CP) — explicit consent, data subject rights, DPIA/OTIA filings within 60 days, breach notification SOP (`11_VIETNAM_LEGAL_COMPLIANCE_2025_2026.md`).
- [ ] **E-Commerce Platform Governance:** **Law on E-Commerce No. 122/2025/QH15** (effective 2026-07-01, transitioning from Decree 52/2013 & 85/2021) — MOIT registration (`online.gov.vn`), partner KYC, published operating regulations & dispute workflow.
- [ ] **Electronic Invoices:** **Decree No. 70/2025/ND-CP** & **Circular No. 32/2025/TT-BTC** (effective 2025-06-01) — authorized GDT e-invoice integration for commission fees and compliant adjustment/replacement workflow.
- [ ] **Platform Tax Withholding:** **Decree No. 117/2025/ND-CP** (effective 2025-07-01) — partner corporate vs individual/household business tax classification & monthly VAT/PIT withholding/remittance workflow.
- [ ] Signed partner contracts (`HOP_DONG_DOI_TAC`), verified commissions (`CAU_HINH_HOA_HONG`), commercially licensed imagery, authenticated SMTP (SPF/DKIM/DMARC), and verified Google OAuth production consent screen.

---

## 9. BC177 Real-Photography Governance v2.3, Room Catalog Expansion & Post-BC177 Restore Drill (`W2-OPS-01`)

> **Scope:** Repeatable, idempotent local & staging operational procedures introduced in **BC177** covering Governance v2.3 real-photography enforcement (`1,842` tracked assets, `66` real camera room photos, `374/374` unique covers, `0` non-real active refs, `commercial_verified = 0`), official-source room catalog expansion (`1,126` room types / `1,304` bed rows / `230` roomed public hotels / `66` awaiting room catalogs / `285` exact coords + `11` estimated), and isolated local restore drill verification on post-BC177 AES-256-GCM `.sql.enc` backups.

### 9.1 Idempotent Database Migration Runner (`database/run_bc177_migrations.php`)
- **Pre-Flight Backup Mandatory:** Capture a full pre-change backup (`ql_datphongkhachsan` SQL + SHA-256 + git bundle) under `backups/` before executing any migration.
- **Execution (Strictly CLI-only, never HTTP-accessible):**
  ```powershell
  # Run #1: Applies Governance v2.3 forensic columns, W2-PERF-01 covering indexes,
  #         9 exact coordinate upgrades, 44 official-verified legacy room fixes,
  #         and +563 verified official reference room types (LP#613..#1175).
  C:\xampp\php\php.exe D:\Do_An_Tot_Nghiep\BookingOne\database\run_bc177_migrations.php

  # Run #2 (Mandatory Idempotency Verification): MUST report 0 errors and 0 DB mutations!
  C:\xampp\php\php.exe D:\Do_An_Tot_Nghiep\BookingOne\database\run_bc177_migrations.php
  ```
- **Hard Safety Invariants Verified Automatically:**
  - `LOAI_PHONG` = **`1,126`** (`+563` new `LP#613..#1175` strictly at `Trang_Thai_Mo_Ban='tham_khao'`, `So_Luong_Phong=0`, `0` fake `GIA_PHONG`, `0` fake `PHONG_TON`).
  - `loai_phong_giuong` = **`1,304`**; public roomed hotels = **`230/296`** (`66` public hotels honestly awaiting room catalogs); exact public coordinates = **`285/296`** (`11` remaining `Toa_Do_Uoc_Luong = 1`).
  - `46` hidden historical demos (`An_Danh_Muc_Chinh = 1`) remain strictly isolated; **`0`** hotels auto-opened; **`0`** active/future confirmed bookings modified (Booking `#427` / Room `#3` intact).
  - Covering indexes (`idx_lp_ks_status_adults_id`, `idx_anhlp_lp_main_order`, `idx_ks_public_status_rank`, `idx_qt_phan_loai_phap_y`) active with `Using filesort = false` on room/thumb queries.

### 9.2 Idempotent Real-Photography & Governance v2.3 Sync (`database/bc177_02_sync_real_photos_v23.py`)
- **Strict Scope:** Updates only `ANH_KHACHSAN`, `ANH_LOAI_PHONG`, `QUAN_TRI_BAN_QUYEN_ANH`, `assets/images/room_library/` (`66` genuine real camera photos across `16` canonical groups), `assets/images/hotels/bc177_*.jpg`, and `booking_khach_san/assets/images/IMAGE_LICENSES.json` (`schema_version = 2.3-bc177`).
- **Execution & Idempotency Check:**
  ```powershell
  # Run #1: Installs verified real photographs, populates Phan_Loai_Phap_Y + author/URL/EXIF provenance,
  #         retires 0-ref legacy graphic/wireframe files, and syncs IMAGE_LICENSES.json v2.3-bc177.
  python D:\Do_An_Tot_Nghiep\BookingOne\database\bc177_02_sync_real_photos_v23.py

  # Run #2 (Mandatory Idempotency Verification): MUST report 0 DB mutations and 0 manifest mutations!
  python D:\Do_An_Tot_Nghiep\BookingOne\database\bc177_02_sync_real_photos_v23.py
  ```
- **Post-Sync Governance v2.3 Checks:**
  - `374/374` hotel covers unique (`0` SHA-256 duplicates, `0` dHash/pHash `<= 6` collisions).
  - **`0`** `GENERATED_GRAPHIC`, `AI_GENERATED_IMAGE`, `CGI_RENDER`, `WIREFRAME`, or `DESTINATION_PHOTO` on active hotel covers & room references.
  - **`66`** valid real `room_library/` photos tracked with `Phan_Loai_Phap_Y = 'REAL_GENERIC_ROOM_PHOTO'` and `Trang_Thai_Trung_Lap = 'thu_vien_dung_chung_hop_le'`.
  - **`commercial_verified = 0`** across all `1,842` tracked files, **`LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh = 0`** across all `1,126` rooms, and **HTTP `422` Guard 1E** strictly blocking promotion of `REAL_GENERIC_*` / non-real / unlicensed assets.
  - After catalog/media sync, invalidate or reload the loopback Flask AI service (`127.0.0.1:5000`) cache so new room & forensic metadata refreshes cleanly.

### 9.3 Post-BC177 Encrypted Backup & Isolated Local Restore Drill Verification (`:3307` Only)
> **ABSOLUTE RULE:** **NEVER** import or test-restore any dump against live port `3306` (`ql_datphongkhachsan`). Always run restore verification against an ephemeral isolated MariaDB instance on `127.0.0.1:3307` (`docs/production_readiness/07_OFFHOST_STAGING_RESTORE_DRILL_PLAYBOOK.md`).

1. **Trigger Post-BC177 AES-256-GCM Encrypted Snapshot:**
   ```powershell
   powershell -NoProfile -ExecutionPolicy Bypass -File D:\Do_An_Tot_Nghiep\BookingOne\database\run_daily_backup.ps1 -Encrypt
   ```
   Verify `backups/automated_daily/latest_backup_manifest.json` reports `"ok": true`, `"algorithm": "AES-256-GCM"`, `"gcm_tag_verified": true`, `"roundtrip_decrypt_verified": true`, and `"bit_for_bit_match": true`.
2. **Execute Isolated Local Decrypt & `:3307` Restore Verification:**
   - Follow Steps 1–4 of `docs/production_readiness/07_OFFHOST_STAGING_RESTORE_DRILL_PLAYBOOK.md` (`backup_crypto.php decrypt` with `BO_BACKUP_KEY_FILE` child env only -> import into `127.0.0.1:3307` / `bookingone_restore_drill`).
   - Assert exact post-BC177 parity on `127.0.0.1:3307`:
     - Schema: **`79`** base tables, **`3`** views, **`102`** foreign keys, Governance v2.3 columns (`Phan_Loai_Phap_Y`, `Tac_Gia_Anh`, `Url_Trang_Nguon`, `Url_Tep_Goc`, `Bang_Chung_Camera_Exif`), and W2-PERF-01 covering indexes present.
     - Domain counts: `KHACHSAN = 374` (`296` public: `230` roomed / `66` awaiting rooms; `46` hidden demos; `285` exact / `11` estimated coords), `LOAI_PHONG = 1,126`, `loai_phong_giuong = 1,304`, `QUAN_TRI_BAN_QUYEN_ANH = 1,842` (`commercial_verified = 0`, `66` `room_library/` rows).
     - Safety invariants: `0` broken `PHONG_TON` rows (`So_Phong_Con_Trong < 0` or conservation mismatch), `0` `LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh = 1`, `0` fake `PHONG` rows (`PHONG = 0`).
3. **Mandatory Teardown:** Destroy the ephemeral `:3307` container (`docker rm -f bo_restore_drill_3307`) and securely delete the temporary decrypted `.sql` workspace under `$env:TEMP` immediately after recording measured RTO/RPO.
