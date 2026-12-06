# BookingOne — Production Service Startup Guide (Waitress/Gunicorn AI, PHP-FPM/Apache, MariaDB)

> **Scope:** Unattended, auto-restarting service definitions for **Linux (`systemd`)** (primary commercial recommendation) and **Windows Server (`NSSM` / Windows Services)** so BookingOne survives reboots and operator logoffs cleanly without interactive shells.  
> **Security Guarantee:** Zero real passwords, tokens, or PII; all services run under dedicated **least-privilege non-root / non-SYSTEM** accounts and read secrets strictly from outside-webroot ACL-locked files.

---

## 1. Linux Commercial Production (`systemd` — Ubuntu 24.04 LTS / Rocky Linux 9)

### 1.1 Dedicated Service Users & Directory Permissions
```bash
# Create non-login service users (zero shell, zero sudo)
sudo useradd --system --no-create-home --shell /usr/sbin/nologin bookingone-web
sudo useradd --system --no-create-home --shell /usr/sbin/nologin bookingone-ai
sudo useradd --system --no-create-home --shell /usr/sbin/nologin bookingone-cron
sudo useradd --system --no-create-home --shell /usr/sbin/nologin bookingone-backup

# Outside-webroot secret permissions (600/640 strictly scoped)
sudo chmod 750 /srv/bookingone/config_secrets /srv/bookingone/storage_secure_config
sudo chmod 640 /srv/bookingone/config_secrets/ai_internal_token.local.env
sudo chown root:bookingone-ai /srv/bookingone/config_secrets/ai_internal_token.local.env
sudo chmod 600 /srv/bookingone/config_secrets/backup_master.key
sudo chown bookingone-backup:bookingone-backup /srv/bookingone/config_secrets/backup_master.key
sudo chmod 700 /srv/bookingone/storage_private /srv/bookingone/storage_secure_partner_docs
sudo chown -R bookingone-web:bookingone-web /srv/bookingone/storage_private /srv/bookingone/storage_secure_partner_docs
```

### 1.2 BookingOne AI Service (`systemd`: `/etc/systemd/system/bookingone-ai.service`)
Uses isolated Python 3.13 virtualenv (`BookingOne_AI/.venv`) pinned from `BookingOne_AI/requirements.lock`, bound strictly to `127.0.0.1:5000`:

```ini
[Unit]
Description=BookingOne Hybrid Recommendation AI API (Waitress/Gunicorn WSGI)
After=network-online.target mariadb.service
Wants=mariadb.service

[Service]
Type=simple
User=bookingone-ai
Group=bookingone-ai
WorkingDirectory=/srv/bookingone/BookingOne_AI

# Non-secret runtime configuration
Environment=FLASK_HOST=127.0.0.1
Environment=FLASK_PORT=5000
Environment=WAITRESS_THREADS=8
Environment=BOOKINGONE_TIMEZONE=Asia/Ho_Chi_Minh
Environment=PYTHONUNBUFFERED=1
Environment=PYTHONIOENCODING=utf-8
Environment=BOOKINGONE_DB_ENV_FILE=/srv/bookingone/storage_secure_config/db_runtime.local.env
Environment=BOOKINGONE_AI_TOKEN_ENV_FILE=/srv/bookingone/config_secrets/ai_internal_token.local.env
Environment=BOOKINGONE_LOG_FILE=/srv/bookingone/runtime_logs/flask.log

# Outside-webroot ACL-locked token & read-only AI DB credentials
EnvironmentFile=/srv/bookingone/config_secrets/ai_internal_token.local.env

# Option A: Waitress (matches Windows behavior identically)
ExecStart=/srv/bookingone/BookingOne_AI/.venv/bin/python /srv/bookingone/BookingOne_AI/wsgi.py

# Option B (High-Throughput Linux Alternative): Gunicorn multi-process gthread
# ExecStart=/srv/bookingone/BookingOne_AI/.venv/bin/gunicorn --bind 127.0.0.1:5000 --workers 2 --threads 4 --timeout 30 --access-logfile /srv/bookingone/runtime_logs/ai_access.log wsgi:application

Restart=on-failure
RestartSec=3s
TimeoutStopSec=15s

# systemd Sandbox & Resource Caps
NoNewPrivileges=yes
PrivateTmp=yes
ProtectSystem=strict
ProtectHome=yes
ProtectKernelTunables=yes
ProtectControlGroups=yes
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
ReadWritePaths=/srv/bookingone/runtime_logs
MemoryMax=1G
CPUQuota=200%

[Install]
WantedBy=multi-user.target
```

Enable and verify:
```bash
sudo systemctl daemon-reload
sudo systemctl enable --now bookingone-ai.service
sudo systemctl status bookingone-ai.service
curl -fsS http://127.0.0.1:5000/api/health
```

### 1.3 Dedicated PHP-FPM 8.3/8.4 Pool (`/etc/php/8.3/fpm/pool.d/bookingone.conf`)
```ini
[bookingone]
user = bookingone-web
group = bookingone-web
listen = /run/php/php8.3-fpm-bookingone.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

pm = dynamic
pm.max_children = 30
pm.start_servers = 6
pm.min_spare_servers = 4
pm.max_spare_servers = 12
pm.max_requests = 500
request_terminate_timeout = 60s

php_admin_value[error_log] = /srv/bookingone/runtime_logs/php_errors.log
php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_value[open_basedir] = /srv/bookingone:/tmp
```

### 1.4 Linux `systemd` Timers (Replaces Windows Task Scheduler)
Create hardened `.service` + `.timer` units for all 4 jobs under `bookingone-cron` / `bookingone-backup`:
- `bookingone-release-holds.timer`: `OnCalendar=*:0/5` -> `/usr/bin/php -f /srv/bookingone/database/cron_release_expired_holds.php -- --apply --acquire-lock --max-orders=50 --source=systemd_timer`
- `bookingone-rolling-calendar.timer`: `OnCalendar=*-*-* 02:15:00 Asia/Ho_Chi_Minh` -> `/usr/bin/php -f /srv/bookingone/booking_khach_san/cron_extend_rolling_calendar.php -- --apply --acquire-lock --days=365 --max-rows=3000`
- `bookingone-email-queue.timer`: `OnCalendar=*:0/2` -> `/usr/bin/php -f /srv/bookingone/database/cron_process_email_queue.php -- --apply --acquire-lock --batch-size=25 --source=systemd_timer`
- `bookingone-daily-backup.timer`: `OnCalendar=*-*-* 03:00:00 Asia/Ho_Chi_Minh` -> backup shell wrapper calling `mysqldump` (`MYSQL_PWD` child env) + `php /srv/bookingone/database/backup_crypto.php encrypt` (`BO_BACKUP_KEY_FILE` child env) + `verify-roundtrip` + off-host WORM sync.

---

## 2. Windows Server Production (Dedicated Windows Services via NSSM + MariaDB/Apache Services)

### 2.1 Install Waitress AI as an Auto-Start Windows Service (`NSSM`)
Run in an **elevated Administrator PowerShell** using a dedicated isolated virtualenv (`BookingOne_AI\.venv\Scripts\python.exe`) and non-admin service account `.\BookingOneSvc` (NEVER `LocalSystem`!):

```powershell
# Prerequisite: dedicated venv created from BookingOne_AI\requirements.lock
# python -m venv D:\BookingOne\BookingOne_AI\.venv
# D:\BookingOne\BookingOne_AI\.venv\Scripts\pip.exe install --no-deps -r D:\BookingOne\BookingOne_AI\requirements.lock

$nssm   = 'C:\tools\nssm\nssm.exe'
$svc    = 'BookingOneAI'
$pyExe  = 'D:\BookingOne\BookingOne_AI\.venv\Scripts\python.exe'
$wsgi   = 'D:\BookingOne\BookingOne_AI\wsgi.py'
$aiDir  = 'D:\BookingOne\BookingOne_AI'
$logDir = 'D:\BookingOne\runtime_logs'

& $nssm install $svc $pyExe "`"$wsgi`""
& $nssm set $svc AppDirectory $aiDir
& $nssm set $svc DisplayName "BookingOne AI Recommendation WSGI Service"
& $nssm set $svc Start SERVICE_AUTO_START
& $nssm set $svc AppStdout "$logDir\ai_service.stdout.log"
& $nssm set $svc AppStderr "$logDir\ai_service.stderr.log"
& $nssm set $svc AppRotateFiles 1
& $nssm set $svc AppRotateBytes 10485760
& $nssm set $svc AppEnvironmentExtra `
    "FLASK_HOST=127.0.0.1" `
    "FLASK_PORT=5000" `
    "WAITRESS_THREADS=8" `
    "BOOKINGONE_TIMEZONE=Asia/Ho_Chi_Minh" `
    "PYTHONUNBUFFERED=1" `
    "PYTHONIOENCODING=utf-8" `
    "BOOKINGONE_DB_ENV_FILE=D:\BookingOne\storage_secure_config\db_runtime.local.env" `
    "BOOKINGONE_AI_TOKEN_ENV_FILE=D:\BookingOne\config_secrets\ai_internal_token.local.env" `
    "BOOKINGONE_LOG_FILE=$logDir\flask.log"

# Bind service to dedicated least-privilege BookingOneSvc (prompted password, NEVER hardcoded!)
$cred = Get-Credential -UserName '.\BookingOneSvc' -Message 'Enter BookingOneSvc service password'
& $nssm set $svc ObjectName '.\BookingOneSvc' $cred.GetNetworkCredential().Password

# Start and verify loopback-only health
Start-Service -Name $svc
Invoke-RestMethod -Uri 'http://127.0.0.1:5000/api/health' -TimeoutSec 5
```

### 2.2 MariaDB & Apache Windows Services
- Install official **MariaDB 10.11/11.4 LTS MSI** (registers `MariaDB` Windows service cleanly with `my.ini` pointing to `03_MARIADB_PRODUCTION_MY.cnf`).
- Install **Apache Lounge 2.4.62+ Win64** + **PHP 8.3/8.4 NTS via `mod_fcgid`** (or IIS FastCGI) registered as `Apache2.4` service with `Start-Service` dependency on `MariaDB`.
- Register all 4 non-interactive scheduled tasks using `docs/production_readiness/05_setup_least_privilege_schedulers.ps1` under `.\BookingOneSvc` or AD `gMSA` (explicitly NOT `SYSTEM`).

---

## 3. Boot-Order Verification Checklist
After rebooting any production or staging host without logging in interactively:
1. `mariadb` / `MariaDB` listening strictly on `127.0.0.1:3306` (zero `0.0.0.0` / `::` exposure).
2. `bookingone-ai` / `BookingOneAI` listening strictly on `127.0.0.1:5000`, `GET /api/health` returns `status: healthy`.
3. Nginx/Apache + PHP-FPM serving `GET https://<DOMAIN>/health.php` -> HTTP `200` with `db_ok: true`, `flask_ai_ok: true`.
4. All 4 scheduled tasks/timers firing with `exit_code = 0` under non-interactive least-privilege service accounts.
