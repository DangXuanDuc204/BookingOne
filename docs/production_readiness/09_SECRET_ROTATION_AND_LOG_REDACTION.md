# BookingOne — Zero-Downtime Secret Rotation & Log Redaction Playbook (WR-NFR-002 / GATE 30)

> **Scope:** Operational runbook for rotating every BookingOne credential stored outside webroot (`config_secrets/` and `storage_secure_config/`) and enforcing strict secret/PII redaction across application, security audit, and HTTP access logs.  
> **Security Guarantee:** Contains **0 real credentials, tokens, hashes, or customer PII**.

---

## 1. Secret Inventory & Rotation Cadence

| Secret Asset | Outside-Webroot Storage Location | Rotation Cadence | Emergency Trigger |
|---|---|---|---|
| **MariaDB `root`** | DBA Password Manager / Vault (never in app env files) | 90 days | DBA offboarding / host incident |
| **MariaDB `bookingone_app` & `bookingone_ai_ro`** | `storage_secure_config/db_runtime.local.env` | 90 days | Suspected leak / quarterly hygiene |
| **AI Internal Shared Token** (`BOOKINGONE_AI_INTERNAL_TOKEN` / `BOOKINGONE_INTERNAL_API_TOKEN`) | `config_secrets/ai_internal_token.local.env` | 90 days | Suspected leak / service rebuild |
| **VNPAY Merchant HashSecret & TMN** | `storage_secure_config/vnpay_merchant.local.env` | 180 days (coordinated with VNPAY portal) | Sandbox->Prod cutover or compromise |
| **Google OAuth Client Secret** | `config_secrets/app_secrets.local.env` (managed via `set_google_oauth_secret.ps1 -ForceRotate`) | 180 days | Google Cloud Console key rotation |
| **SMTP App Password / Relay Key** | `config_secrets/app_secrets.local.env` | 90–180 days | Mail provider bounce / credential alert |
| **Backup AES-256-GCM Master Key** | `config_secrets/backup_master.key` + offline KMS/Vault escrow | 90–180 days | Operator/server change or incident |

---

## 2. Step-by-Step Rotation Procedures

### 2.1 MariaDB `bookingone_app` & `bookingone_ai_ro`
1. Generate two 32-character CSPRNG passwords (avoid shell-special quotes/newlines).
2. During a brief maintenance window (or using MariaDB dual-password rotation if on 10.11+):
   ```sql
   ALTER USER 'bookingone_app'@'127.0.0.1'   IDENTIFIED BY '<CHANGE_ME_NEW_APP_PASS>';
   ALTER USER 'bookingone_app'@'localhost'   IDENTIFIED BY '<CHANGE_ME_NEW_APP_PASS>';
   ALTER USER 'bookingone_ai_ro'@'127.0.0.1' IDENTIFIED BY '<CHANGE_ME_NEW_AI_PASS>';
   ALTER USER 'bookingone_ai_ro'@'localhost' IDENTIFIED BY '<CHANGE_ME_NEW_AI_PASS>';
   FLUSH PRIVILEGES;
   ```
3. Atomically update `storage_secure_config/db_runtime.local.env` (`DB_PASS` and `AI_DB_PASS`) preserving strict `600`/NTFS ACLs.
4. Restart BookingOne AI service (`systemctl restart bookingone-ai` or `Restart-Service BookingOneAI`) and reload PHP-FPM.
5. Verify: `GET /health.php` -> `200`, `db_ok: true`, `flask_ai_ok: true`; run `BookingOne_ReleaseExpiredHolds` & `BookingOne_DailyBackup` -> `exit_code = 0`.

### 2.2 AI Internal Shared Token (`BOOKINGONE_AI_INTERNAL_TOKEN`)
1. Generate a 256-bit random hex token (`64` hex chars via `openssl rand -hex 32` or PHP `bin2hex(random_bytes(32))`).
2. Update both `BOOKINGONE_AI_INTERNAL_TOKEN` and `BOOKINGONE_INTERNAL_API_TOKEN` in `config_secrets/ai_internal_token.local.env` (and any alias line in `config_secrets/app_secrets.local.env` if duplicated).
3. Re-lock ACL (`640`/`icacls`).
4. Restart BookingOne AI service so Flask/Waitress loads the new token; PHP reads it on next request via `config/env-loader.php`.
5. Verify: unauthenticated `POST http://127.0.0.1:5000/api/recommendations` returns HTTP `401`, while `GET /goi-y-khach-san.php` returns HTTP `200` with live recommendations.

### 2.3 Google OAuth Client Secret
1. In Google Cloud Console -> Credentials -> OAuth 2.0 Client -> Add New Secret (keeps old secret temporarily active for zero downtime!).
2. Run updated helper:
   ```powershell
   .\set_google_oauth_secret.ps1 -ForceRotate
   ```
   (Writes strictly to outside-webroot `config_secrets/app_secrets.local.env`, re-applies NTFS ACL, prints `isGoogleOAuthConfigured=true` with zero secret output.)
3. Test one Google OAuth sign-in flow end-to-end.
4. Delete the previous secret in Google Cloud Console.

### 2.4 VNPAY HashSecret (Sandbox -> Production or Rotation)
1. Coordinate cutover window with VNPAY Merchant Portal.
2. Update `VNPAY_HASH_SECRET` (and production URLs/TMN on go-live) in `storage_secure_config/vnpay_merchant.local.env`.
3. Re-lock NTFS/POSIX ACL (`600`).
4. Execute controlled smoke transaction verifying HMAC-SHA512 signature validation on both `vnpay-return.php` and `vnpay-ipn.php` (`RspCode=00`) plus `vnpay-query-status.php` fail-closed signature check.

### 2.5 SMTP Password
1. Issue a fresh SMTP App Password / API key from the authenticated transactional mail provider (SPF/DKIM/DMARC verified).
2. Update `SMTP_PASSWORD` in `config_secrets/app_secrets.local.env` and verify ACL lock.
3. Send one test notification (or trigger `BookingOne_ProcessEmailQueue`) and confirm `EMAIL_LOG` records `Trang_Thai='sent'` with masked recipient address.

### 2.6 Backup AES-256-GCM Master Key (`config_secrets/backup_master.key`)
1. Follow Section 2 of `06_BACKUP_ENCRYPTION_OFFSITE_RPO_RTO.md`: prepend new 64-hex key as line 1 while retaining prior key on line 2 (or KMS keyring) until all older snapshots age past retention.
2. Escrow the new key + `key_id` offline BEFORE running rotation.
3. Verify via `php database/backup_crypto.php rotate-key-check` and a live `run_daily_backup.ps1 -Encrypt` run.

---

## 3. Mandatory Log Redaction & Rotation Policy (Closes SEC-LOG-01 & SEC-LOG-02)

### 3.1 Parameters That MUST NEVER Appear Raw in Any Log
- `receipt_token`, `token`, `reset_token`, `code`, `state`, `id_token`, `access_token`
- `vnp_SecureHash`, `vnp_TmnCode`, `vnp_TxnRef`, `vnp_CardNumber`
- `password`, `DB_PASS`, `SMTP_PASSWORD`, `GOOGLE_OAUTH_CLIENT_SECRET`, `VNPAY_HASH_SECRET`, `BOOKINGONE_AI_INTERNAL_TOKEN`
- Unmasked customer emails, phone numbers, bank account numbers, or raw key material

### 3.2 Controls Enforced Across Layers
1. **Reverse Proxy / Web Server (SEC-LOG-02):**
   - Nginx uses `map $request_uri $bo_safe_request_uri` (`02_APACHE_NGINX_HTTPS_HSTS_CSP.conf`) stripping query strings for VNPAY, receipt, OAuth, and reset URLs.
   - Apache uses `LogFormat "%h %l %u %t \"%m %U %H\" ..."` (`%U` logs path without query string).
2. **Application Audit Log (SEC-LOG-01):**
   - `boLogSecurityAudit()` strips/redacts sensitive query parameters from `REQUEST_URI` before writing `SECURITY_AUDIT_LOG` and `storage_secure_config/security_audit.log`.
   - `EMAIL_LOG` and admin audit screens mask customer emails (`ab***z@domain`) and bank numbers (`****1234`).
3. **Log Rotation (Prevents Disk Exhaustion — e.g. 97.6 MB unrotated local Apache `access.log`):**
   - Linux `/etc/logrotate.d/bookingone`: daily rotation, `rotate 14`, `compress`, `delaycompress`, `notifempty`, `create 0640` covering Nginx/Apache logs, `runtime_logs/*.log`, `storage/logs/*.log`, `database/logs/*.log`, and MariaDB slow query log.
   - Windows Server: scheduled log-rotation task archiving logs exceeding `20 MB` and retaining `14` compressed archives.
