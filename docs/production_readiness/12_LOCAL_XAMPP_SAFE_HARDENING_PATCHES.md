# BookingOne — Local XAMPP Safe Reversible Hardening Patches (Coordinator Reference — BC174)

> **CRITICAL SAFETY NOTICE:** These candidate patches are prepared for **Coordinator execution strictly AFTER Stage 2A DB migrations finish** (never modify `C:\xampp\mysql\bin\my.ini` or restart `mysqld.exe` while DB migration workers are active!).  
> **Companion Patch Files:**
> - `docs/production_readiness/local_xampp_my_ini_patch.txt` (exact line-matched edits for `C:\xampp\mysql\bin\my.ini`)
> - `docs/production_readiness/local_xampp_php_ini_patch.txt` (exact line-matched edits for `C:\xampp\php\php.ini`)

---

## 1. MariaDB Local XAMPP Patch (`C:\xampp\mysql\bin\my.ini`)

### Why These Exact Values Are Safe on the Local Dev Host
- Observed host RAM: ~15.7 GB total, ~1.44 GB free under active dev workload; `ql_datphongkhachsan` dataset is 10.922 MB across 73 InnoDB tables + 3 views.
- Current `innodb_buffer_pool_size = 16M` leaves zero growth margin (52,015 physical disk reads) and `tmp_table_size = 16M` causes 11.26% temporary tables to spill to disk.
- Current `bind-address` is commented out (listening on wildcard `:: :3306` across all LAN interfaces), `local_infile` is `ON`, and `slow_query_log` is `OFF`.
- **DO NOT change `innodb_log_file_size=5M` on live XAMPP** to prevent InnoDB redo-log size mismatch startup failure on MariaDB 10.4!

### Summary of Exact Candidate Changes (see `local_xampp_my_ini_patch.txt`)
1. Line 37: `max_allowed_packet=1M` -> `max_allowed_packet=16M`
2. Line 46: uncomment `# bind-address="127.0.0.1"` -> `bind-address=127.0.0.1`
3. Under `[mysqld]` (after line 46): add `local_infile=0`, `tmp_table_size=64M`, `max_heap_table_size=64M`, `slow_query_log=1`, `slow_query_log_file="bookingone-slow.log"`, `long_query_time=1`
4. Line 144: `innodb_buffer_pool_size=16M` -> `innodb_buffer_pool_size=256M`
5. Line 146: **KEEP** `innodb_log_file_size=5M` unchanged!
6. Line 157: keep `sql_mode=NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION` in Phase 1; test `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO` in session mode against the full regression suite before persisting globally.

### Safe Online Account Cleanup (Zero Restart Needed)
- Safe zero-impact removal of unused empty-password `pma@localhost` (`phpMyAdmin` does not use `pma`; `controluser` is already commented out):
  ```sql
  DROP USER IF EXISTS 'pma'@'localhost';
  FLUSH PRIVILEGES;
  ```
- **Local `root` password governance:** DO NOT silently change local XAMPP `root` password without Owner present to store the 32+ char secret in the Owner password manager.

### Controlled Maintenance Restart & Instant Rollback Procedure
1. Verify fresh pre-change encrypted backup (`run_daily_backup.ps1 -Encrypt`) and backup `C:\xampp\mysql\bin\my.ini` -> `backups\bc174_before_production_readiness\config_backups\my.ini.pre_bc174_tune.bak`.
2. Apply `local_xampp_my_ini_patch.txt` changes to `C:\xampp\mysql\bin\my.ini`.
3. Cleanly stop MariaDB via `C:\xampp\mysql\bin\mysqladmin.exe -u root shutdown` (**NEVER** use `Stop-Process -Force` or `taskkill /F`!). Wait until `mysqld.exe` PID exits completely.
4. Start MariaDB via `C:\xampp\mysql\bin\mysqld.exe --defaults-file=C:\xampp\mysql\bin\my.ini --standalone` (or XAMPP Control Panel).
5. Verify:
   - `Get-NetTCPConnection -State Listen -LocalPort 3306` shows `LocalAddress = 127.0.0.1` ONLY (0 wildcard `::` or `0.0.0.0`).
   - `SHOW GLOBAL VARIABLES WHERE Variable_name IN ('bind_address','local_infile','innodb_buffer_pool_size','tmp_table_size','max_heap_table_size','max_allowed_packet','slow_query_log','long_query_time');`
   - `GET http://127.0.0.1/BookingOne/health.php` returns HTTP `200` (`db_ok: true`, `flask_ai_ok: true`).
6. **Instant Rollback:** Copy `my.ini.pre_bc174_tune.bak` back over `C:\xampp\mysql\bin\my.ini`, run `mysqladmin.exe -u root shutdown`, restart `mysqld.exe`.

---

## 2. PHP Local XAMPP Patch (`C:\xampp\php\php.ini`)

### Observed Gaps on Local `C:\xampp\php\php.ini`
Even though `booking_khach_san/config/config.php` overrides error display and session flags at runtime, hardening `php.ini` directly closes defense-in-depth gaps for any PHP file invoked before `config.php`:
- Line 501: `display_errors=On` -> `display_errors=Off`
- Line 510: `display_startup_errors=On` -> `display_startup_errors=Off`
- Line 964 (duplicate XAMPP directive!): `display_startup_errors=On` -> `display_startup_errors=Off`
- Line 1376: `session.use_strict_mode=0` -> `session.use_strict_mode=1`
- Line 1415: `session.cookie_httponly=` -> `session.cookie_httponly=1`
- Line 1421: `session.cookie_samesite=` -> `session.cookie_samesite=Lax`
- Keep `;session.cookie_secure =` unset locally on HTTP `127.0.0.1` (`config.php` auto-enables `Secure` whenever HTTPS or `BOOKINGONE_TRUST_PROXY=1` + `X-Forwarded-Proto: https` is present).
- Keep existing BC173 OPcache, `expose_php=Off`, and `date.timezone=Asia/Ho_Chi_Minh` intact.

### Controlled Apache Reload & Instant Rollback Procedure
1. Backup `C:\xampp\php\php.ini` -> `backups\bc174_before_production_readiness\config_backups\php.ini.pre_bc174_tune.bak`.
2. Apply `local_xampp_php_ini_patch.txt` edits to `C:\xampp\php\php.ini`.
3. Validate PHP CLI parse: `C:\xampp\php\php.exe -i | Select-String -Pattern 'display_errors|session\.use_strict_mode|session\.cookie_httponly|session\.cookie_samesite'`.
4. Validate Apache config syntax: `C:\xampp\apache\bin\httpd.exe -t` (must output `Syntax OK`).
5. Restart Apache cleanly and verify `GET http://127.0.0.1/BookingOne/health.php` = HTTP `200`, `GET http://127.0.0.1/BookingOne/index.php` = HTTP `200`, and zero `X-Powered-By` header.
6. **Instant Rollback:** Copy `php.ini.pre_bc174_tune.bak` back over `C:\xampp\php\php.ini` and restart Apache.
