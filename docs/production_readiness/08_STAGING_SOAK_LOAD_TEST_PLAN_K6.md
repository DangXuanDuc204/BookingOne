# BookingOne — Off-Host Staging Soak & Load Test Plan (50–200 CCU, WR-NFR-001 / GATE 34)

> **Honesty & Safety Policy:** BookingOne **never** claims an unmeasured 50–200 CCU commercial SLA from a single Windows developer laptop. Local benchmarks strictly measure controlled local concurrency (8/16/32 workers) and rolled-back lock races, while the 50–200 CCU soak test below is executed **exclusively on an Owner-approved dedicated staging environment** from a separate load-generator host.

---

## 1. Staging Topology Requirements
- **Web/App Tier:** Linux VM (4+ vCPU, 8 GB RAM), Nginx 1.26+ + PHP-FPM 8.3/8.4 (`pm.max_children=30–50`, OPcache 256M) + BookingOne_AI Waitress/Gunicorn (127.0.0.1:5000).
- **Database Tier:** MariaDB 10.11/11.4 LTS (`03_MARIADB_PRODUCTION_MY.cnf`: `innodb_buffer_pool_size >= 1G`, `tmp_table_size=128M`, `slow_query_log=1`, `long_query_time=0.5`, `max_connections=200`).
- **Load Generator:** Separate VM running **Grafana k6 v0.50+** targeting `https://staging.<DOMAIN>` (never co-located on the app/DB host).
- **Zero-Junk Invariant:** Staging DB snapshot is restored cleanly before the test (`07_OFFHOST_STAGING_RESTORE_DRILL_PLAYBOOK.md`) and wiped/reset after bounded checkout contention tests.

---

## 2. Four-Stage Execution Schedule (`08_STAGING_SOAK_LOAD_TEST_PLAN_K6.js`)

| Stage | Profile (`STAGE_PROFILE`) | Concurrency | Duration | Objective & Exit Criteria |
|---|---|---|---|---|
| **Stage 1 — Baseline** | `baseline` | **50 VUs** | 10 min | Verify steady-state latency (`p95 < 500 ms` web, `p95 < 450 ms` AI), `< 0.5%` HTTP errors, `health.php` 100% HTTP 200. |
| **Stage 2 — Commercial Peak** | `peak` | **100 VUs** | 15 min | Confirm sustained peak capacity with zero PHP-FPM queue exhaustion, zero MariaDB `Too many connections`, zero deadlocks (`SQLSTATE 40001`). |
| **Stage 3 — Stress / Knee Discovery** | `stress` | **200 VUs** | 15 min | Identify exact saturation knee (CPU, PHP-FPM `pm.max_children`, Waitress/Gunicorn workers, InnoDB row-lock waits) and record safe commercial headroom limit. |
| **Stage 4 — Endurance Soak** | `soak` | **50 VUs** | 60 min | Verify flat memory curve across PHP-FPM, Waitress/Gunicorn, and MariaDB (0 leaks), InnoDB buffer pool hit ratio `> 99.5%`, `0` slow queries `> 0.5s`, `0` leaked file descriptors. |

### Command Examples
```bash
# Stage 1: Baseline 50 CCU
k6 run -e STAGING_BASE_URL=https://staging.<DOMAIN> -e STAGE_PROFILE=baseline \
  --summary-export=staging_baseline_50ccu.json \
  docs/production_readiness/08_STAGING_SOAK_LOAD_TEST_PLAN_K6.js

# Stage 2: Peak 100 CCU
k6 run -e STAGING_BASE_URL=https://staging.<DOMAIN> -e STAGE_PROFILE=peak \
  --summary-export=staging_peak_100ccu.json \
  docs/production_readiness/08_STAGING_SOAK_LOAD_TEST_PLAN_K6.js

# Stage 3: Stress 200 CCU
k6 run -e STAGING_BASE_URL=https://staging.<DOMAIN> -e STAGE_PROFILE=stress \
  --summary-export=staging_stress_200ccu.json \
  docs/production_readiness/08_STAGING_SOAK_LOAD_TEST_PLAN_K6.js

# Stage 4: 60-Min Endurance Soak
k6 run -e STAGING_BASE_URL=https://staging.<DOMAIN> -e STAGE_PROFILE=soak \
  --summary-export=staging_soak_60m.json \
  docs/production_readiness/08_STAGING_SOAK_LOAD_TEST_PLAN_K6.js
```

---

## 3. Bounded Checkout Contention Test (Staging Only)
Executed separately against a dedicated isolated staging room type with `Tong_So_Phong = 1` on a far-future test date:
1. Fire **16 concurrent checkout hold requests** (`xu-ly-dat-phong.php`) with valid staging CSRF/session cookies.
2. Assert **strictly 1 booking succeeds** and **15 receive clean insufficient-inventory rejection**.
3. Run **16 concurrent opposite-order multi-room holds** (Room A + Room B vs Room B + Room A) asserting **0 SQLSTATE 40001 deadlocks** (canonical `ORDER BY Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC` lock ordering).
4. Assert `PHONG_TON` invariant: `So_Phong_Con_Trong >= 0` AND `So_Phong_Da_Dat + So_Phong_Bao_Tri + So_Phong_Con_Trong = Tong_So_Phong` across 100% of rows.

---

## 4. Mandatory Server Telemetry Captured During Every Stage
- **Application:** `p50`, `p95`, `p99`, max latency, RPS, HTTP 2xx/4xx/5xx breakdown, gzip wire ratio.
- **MariaDB (`SHOW GLOBAL STATUS` delta):** `Threads_connected`, `Max_used_connections`, `Innodb_buffer_pool_read_requests`, `Innodb_buffer_pool_reads`, `Innodb_row_lock_waits`, `Innodb_row_lock_time_avg`, `Created_tmp_disk_tables`, `Slow_queries`.
- **OS Host:** CPU % (avg/peak), RAM RSS per service (`php-fpm`, `mysqld`, `python/waitress`), disk IOPS, TCP `TIME_WAIT` sockets.
