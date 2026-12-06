# BookingOne — Database Migration, Rollback & Commercial Release Checklist (GATE 37)

> **Scope:** Controlled change-management SOP for schema migrations, runtime config changes, zero-data-loss rollback, and final Go-Live release sign-off.  
> **Security Guarantee:** Zero real passwords, secrets, or PII.

---

## 1. Schema Migration & Config Change SOP (Zero-Data-Loss Protocol)

### Phase A — Pre-Change Freeze & Verified Snapshot
1. Announce maintenance window (or enable brief read-only maintenance banner for breaking DDL).
2. Capture a fresh encrypted + verified full backup:
   ```powershell
   powershell -NoProfile -ExecutionPolicy Bypass -File database\run_daily_backup.ps1 -Encrypt
   ```
3. Confirm `latest_backup_manifest.json` reports:
   - `ok = true`, `dump_completed_marker_verified = true`, `encryption.roundtrip_decrypt_verified = true`, `bit_for_bit_match = true`.
4. Copy active server configs (`my.cnf`/`my.ini`, `php.ini`, Nginx/Apache vhosts) to timestamped `config_backups/` directory.
5. Verify SQL migration scripts are **idempotent additive DDL** (`CREATE TABLE IF NOT EXISTS`, `INFORMATION_SCHEMA` column/index checks before `ALTER TABLE`, ZERO `DROP TABLE` / `TRUNCATE` on transactional tables!).

### Phase B — Controlled Execution
1. Apply SQL migrations via dedicated DBA maintenance account (NOT `bookingone_app`).
2. Record exact migration filename, SHA-256, execution timestamp, and row/table counts before and after.
3. For `my.cnf`/`my.ini` changes:
   - Execute **clean shutdown** (`mysqladmin -u root -p shutdown` or `systemctl restart mariadb`). **NEVER** use `kill -9` or `Stop-Process -Force` on `mysqld`!
   - Keep `innodb_log_file_size` unchanged during minor live maintenance restarts unless following the official MariaDB clean-shutdown redo-log resize procedure.
4. For PHP / web server releases:
   - Run `php -l` across 100% of modified `.php` files (must equal 0 syntax errors).
   - Run `nginx -t` / `httpd -t` before graceful reload (`systemctl reload php8.3-fpm nginx`).

### Phase C — Post-Release Verification Gate
- [ ] `GET https://<DOMAIN>/health.php` -> HTTP `200` (`status: "ok"`, `db_ok: true`, `flask_ai_ok: true`).
- [ ] Security headers present (`Strict-Transport-Security`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, per-request `Content-Security-Policy` nonce, absent `X-Powered-By`, minimal `Server` banner).
- [ ] Webroot secret denial verified: HTTP `403`/`404` on `/.env`, `/config/`, `/includes/`, `/classes/`, `/cron_*.php`, `/router.php`, `/assets/images/IMAGE_LICENSES.json`.
- [ ] MariaDB `SHOW GLOBAL VARIABLES LIKE 'bind_address'` = `127.0.0.1` (or private VPC), `local_infile` = `OFF`.
- [ ] Inventory invariant: `0` rows in `PHONG_TON` with `So_Phong_Con_Trong < 0` or stock sum mismatch.
- [ ] Smoke test customer browse, search, hotel detail, AI recommendations, login, booking hold, and admin dashboard.
- [ ] All 4 scheduled tasks/timers return `exit_code = 0`.

---

## 2. Instant Rollback Procedure

### Scenario 1 — Application Code Regression (Zero DB Rollback Needed for Additive DDL)
1. Switch release symlink / `git checkout <previous_release_tag>` cleanly.
2. Reload PHP-FPM (`systemctl reload php8.3-fpm`) to flush OPcache immediately.
3. Verify `GET /health.php` = `200` and zero new PHP fatal errors in `runtime_logs/php_errors.log`.

### Scenario 2 — Config (`my.ini` / `php.ini` / Nginx) Regression
1. Copy backed-up config file from `config_backups/` back over active path.
2. Validate syntax (`nginx -t` / `httpd -t`).
3. Cleanly reload/restart affected daemon (`mysqladmin shutdown` + start, or `systemctl reload`).

### Scenario 3 — Severe Data Corruption (Last-Resort Point-in-Time Restore)
1. Stop web traffic (Nginx maintenance 503) and pause all 4 schedulers to prevent split-brain writes.
2. Decrypt latest verified `.sql.enc` using `php database/backup_crypto.php decrypt` + escrowed `backup_master.key`.
3. Validate plaintext SHA-256 + `-- Dump completed`.
4. Restore into a fresh database schema, replay binlogs up to exact pre-incident timestamp/position (commercial tier), swap schema, verify `PHONG_TON` & `DATPHONG` invariants, and resume traffic.

---

## 3. Master Commercial Go-Live Sign-Off Checklist

### Engineering, Security & Runtime (Gates 30, 34, 35, 36, 37)
- [ ] **Supported LTS Stack:** PHP 8.3/8.4 LTS (OPcache ON, `display_errors=Off`, 7 PHP 8.4 `fputcsv` calls patched) + MariaDB 10.11/11.4 LTS (`bind-address=127.0.0.1`, `local_infile=0`, `STRICT_TRANS_TABLES`, strong `root` password, `pma@localhost` dropped) + Python 3.13 dedicated `.venv` installed from `BookingOne_AI/requirements.lock`.
- [ ] **HTTPS & Headers:** Valid TLS 1.3 certificate, HSTS enabled, `APP_ENV=production`, `BOOKINGONE_ALLOW_EXTERNAL_HOST=1`, `BOOKINGONE_ALLOWED_HOSTS=<DOMAIN>`, `BOOKINGONE_BASE_URL=https://<DOMAIN>/`, `BOOKINGONE_TRUST_PROXY=1`.
- [ ] **CSP & Log Hygiene:** Per-request CSP nonce active; sensitive query params (`receipt_token`, `vnp_SecureHash`, `vnp_TmnCode`, `token`, `code`, `state`) redacted in web & security audit logs; daily logrotate enabled.
- [ ] **Secrets & ACLs:** All secrets stored strictly outside webroot (`config_secrets/`, `storage_secure_config/`), all local/dev passwords & tokens rotated for production, strict NTFS/POSIX ACLs locked on secrets, `storage_private/`, `storage_secure_partner_docs/`, and `backups/automated_daily/`.
- [ ] **Demo Accounts Disabled:** All `@test.local` accounts set to `Trang_Thai='inactive'` (never deleted to preserve FK audit history) and blocked fail-closed under `APP_ENV=production`.
- [ ] **Least-Privilege Schedulers:** All 4 tasks running non-interactively under `BookingOneSvc` / AD `gMSA` (Windows) or `systemd` timers under `bookingone-cron`/`bookingone-backup` (Linux) — NEVER `SYSTEM` or `root`.
- [ ] **Encrypted Offsite DR & Restore Drill:** AES-256-GCM backups replicating to WORM offsite bucket + offline key escrow confirmed + isolated `:3307` staging restore drill PASSED within RTO/RPO.
- [ ] **Off-Host Staging Soak Test:** 50–200 CCU k6 soak & bounded checkout contention suite PASSED on approved staging host (`08_STAGING_SOAK_LOAD_TEST_PLAN_K6.md`).

### Integrations, Business Content & Vietnam Legal Sign-Off
- [ ] **VNPAY Production Cutover:** Commercial contract signed, outbound IPv4 whitelisted for QueryDR/Refund, live HTTPS IPN registered, Production UAT passed before flipping `VNPAY_ALLOW_PRODUCTION=1`.
- [ ] **Google OAuth & SMTP Production:** Production OAuth consent screen verified, production SMTP domain SPF/DKIM/DMARC passing.
- [ ] **Commercial Media & Partner Contracts:** Every live hotel/room/guide photo carries verified commercial license (all `commercial_verified: false` demo/academic assets replaced); signed `HOP_DONG_DOI_TAC` & verified `CAU_HINH_HOA_HONG` active.
- [ ] **Vietnam Legal & Tax Counsel Sign-Off:** Complete checklist in `11_VIETNAM_LEGAL_COMPLIANCE_2025_2026.md` reviewed and signed off by qualified Vietnamese legal and tax advisors.
