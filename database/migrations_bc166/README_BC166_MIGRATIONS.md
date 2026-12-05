# BC166 Security & Database Least-Privilege Migrations (`ql_datphongkhachsan`)

This directory documents the two idempotent security hardening migrations deployed in **BC166** against the official BookingOne database `ql_datphongkhachsan` (MariaDB `10.4.32`). No secrets, passwords, hashes, tokens, or raw PII are stored in this repository.

## 1. `mig_bc166_01` — Legacy Auth Hash Upgrade (`NGUOIDUNG` `#1..#5` -> bcrypt cost=10)

- **Target:** `ql_datphongkhachsan.NGUOIDUNG` (`Ma_Nguoi_Dung IN (1, 2, 3, 4, 5)`).
- **Root Cause:** 5 seeded accounts retained 6-character non-bcrypt `Mat_Khau_Hash` values while `includes/auth.php:273` allowed a legacy plaintext fallback.
- **Change Deployed:**
  - Removed plaintext password fallback in `booking_khach_san/includes/auth.php`.
  - Upgraded `#1..#5` in-place inside a single transaction using `password_hash(..., PASSWORD_BCRYPT, ['cost' => 10])` with in-transaction `password_verify()` + `verifyPassword()` verification and zero lockout (Owner existing passwords continue working).
  - Post-apply verification: `14/14` accounts use 60-char `$2y$10$` bcrypt (`0` legacy non-bcrypt remaining); idempotent Run 2 modified `0` rows.
  - **Owner Action Required (`NEED_OWNER_RESET`):** Accounts `#1..#5` still use weak 6-character underlying passwords until the Project Owner personally rotates them to `>=14`-char strong passwords via `ho-so.php` or `quen-mat-khau.php`.
- **Rollback Procedure:** Restore `NGUOIDUNG` from the ACL-protected pre-BC166 backup (`backups/bc166_before_final_release/databases/ql_datphongkhachsan_before_bc166.sql`).

## 2. `mig_bc166_02` — MariaDB Least-Privilege Runtime Provisioning (`SEC-06`)

- **Pre-Provisioning System Repair:** Detected pre-existing crashed Aria index on `mysql.global_priv` (`Found 4 keys of 6 — Corrupt`) and orphaned `mysql.db` grant rows for deleted historical test DBs (`ql_datphongkhachsan_test118..127`). Backed up `mysql/global_priv.*` and `mysql/db.*` to `backups/bc166_before_final_release/mysql_system_priv_backup/`, executed `REPAIR TABLE mysql.global_priv`, removed orphaned `mysql.db` rows for `bookingone_app`, and executed `FLUSH PRIVILEGES`.
- **Accounts Provisioned (Scoped Strictly to `ql_datphongkhachsan.*`):**
  1. `bookingone_app@localhost` & `bookingone_app@127.0.0.1` — `SELECT, INSERT, UPDATE, DELETE, LOCK TABLES, SHOW VIEW, EXECUTE` (for PHP web app & CLI schedulers).
  2. `bookingone_ai_ro@localhost` & `bookingone_ai_ro@127.0.0.1` — `SELECT, SHOW VIEW` ONLY (strictly read-only for Flask AI `:5000`).
- **Protected Accounts:** MariaDB `root` (`localhost`, `127.0.0.1`, `::1`) and `pma@localhost` remain 100% untouched for XAMPP/phpMyAdmin continuity.
- **Credential Storage:** 32-char CSPRNG passwords stored outside public webroot in ACL-hardened, gitignored `storage_secure_config/db_runtime.local.env` (`NT AUTHORITY\SYSTEM`, `BUILTIN\Administrators`, current Owner ONLY); `booking_khach_san/.env` updated ONLY with `DB_USER=bookingone_app` and `DB_PASS` (AI keys excluded from webroot `.env`).
- **Verification:** `26/26` positive, negative-deny (`DROP`, `ALTER`, `CREATE`, `CREATE DATABASE`, `mysql.user`, `GRANT`, `FILE`, and `INSERT/UPDATE/DELETE/LOCK TABLES` on `bookingone_ai_ro`), PHP loader, and Python AI loader checks PASS (`root_and_pma_unchanged=true`, `app_tables_unchanged=true`).
