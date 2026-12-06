# BookingOne — Off-Host Isolated Staging Restore Drill Playbook (`:3307`)

> **ABSOLUTE SAFETY RULE:** **NEVER** execute a restore drill against the live production/local `ql_datphongkhachsan` database or MariaDB port `3306`! Every restore drill MUST run on a **separate staging host** or an **ephemeral isolated MariaDB container bound strictly to `127.0.0.1:3307`**.  
> **Execution Gate:** Requires Business Owner approval & isolated Docker / staging host availability. Zero live DB writes occur during this drill.

---

## 1. Pre-Drill Prerequisites & Evidence Sheet
Prepare an empty drill log record capturing:
- Drill timestamp (`+07:00`), operator role, target isolated host/container (`127.0.0.1:3307`).
- Backup ID, `.sql.enc` filename, `key_id`, ciphertext SHA-256, plaintext SHA-256.
- Start/end timestamps for **Step 2 (Decrypt)**, **Step 4 (Import)**, and **Step 5 (Verify)** to compute real measured **RTO** and **RPO**.

---

## 2. Step-by-Step Safe Restore Drill Procedure

### Step 1 — Fetch Encrypted Archive & Verify Ciphertext Checksum (`.sql.enc.sha256`)
```powershell
$ErrorActionPreference = 'Stop'
$workDir = Join-Path $env:TEMP ("bo_restore_drill_" + (Get-Date -Format 'yyyyMMdd_HHmmss'))
New-Item -ItemType Directory -Path $workDir -Force | Out-Null

# Fetch newest manifest & encrypted archive (from offsite WORM bucket or automated_daily)
$manifestPath = 'D:\Do_An_Tot_Nghiep\BookingOne\backups\automated_daily\latest_backup_manifest.json'
$m = Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json
if (-not $m.encryption.enabled) { throw "Latest backup is not encrypted! Abort drill." }

$encSrc = Join-Path 'D:\Do_An_Tot_Nghiep\BookingOne' ($m.encryption.rel_path -replace '/', '\')
$shaSrc = Join-Path 'D:\Do_An_Tot_Nghiep\BookingOne' ($m.encryption.sha256_rel_path -replace '/', '\')

$calcEncSha = (Get-FileHash -LiteralPath $encSrc -Algorithm SHA256).Hash.ToLowerInvariant()
$expEncSha  = ((Get-Content -LiteralPath $shaSrc -Raw).Trim() -split '\s+')[0].ToLowerInvariant()
if ($calcEncSha -ne $expEncSha) { throw "CIPHERTEXT SHA-256 MISMATCH! Abort drill." }

Write-Output "PASS Step 1: Ciphertext SHA-256 matched ($calcEncSha), key_id=$($m.encryption.key_id)"
```

### Step 2 — Decrypt Archive with Escrowed Master Key & Verify Plaintext Integrity
```powershell
$decryptedSql = Join-Path $workDir 'restored_drill.sql'
$env:BO_BACKUP_KEY_FILE = 'D:\Do_An_Tot_Nghiep\BookingOne\config_secrets\backup_master.key'
try {
    $decOut = & C:\xampp\php\php.exe -f D:\Do_An_Tot_Nghiep\BookingOne\database\backup_crypto.php -- decrypt `
        --in $encSrc --out $decryptedSql
    if ($LASTEXITCODE -ne 0) { throw "Decrypt failed: $decOut" }
} finally {
    Remove-Item Env:BO_BACKUP_KEY_FILE -ErrorAction SilentlyContinue
}

# Verify plaintext SHA-256 matches manifest AND trailing '-- Dump completed' exists
$decSha = (Get-FileHash -LiteralPath $decryptedSql -Algorithm SHA256).Hash.ToLowerInvariant()
if ($decSha -ne $m.encryption.plaintext_sha256) { throw "PLAINTEXT SHA-256 MISMATCH!" }
$tail = Get-Content -LiteralPath $decryptedSql -Tail 10 | Out-String
if ($tail -notmatch '--\s+Dump completed') { throw "Dump tail missing '-- Dump completed' marker!" }

Write-Output "PASS Step 2: Decrypted & verified bit-for-bit ($decSha)"
```

### Step 3 — Launch Isolated Ephemeral MariaDB 10.11/11.4 LTS Staging Container on `:3307`
```bash
# Confirm port 3307 is unused and NEVER touch port 3306!
docker run --rm -d \
  --name bo_restore_drill_3307 \
  -e MARIADB_ROOT_PASSWORD='<CHANGE_ME_EPHEMERAL_DRILL_PASS>' \
  -e TZ=Asia/Ho_Chi_Minh \
  -p 127.0.0.1:3307:3306 \
  mariadb:10.11 \
  --character-set-server=utf8mb4 \
  --collation-server=utf8mb4_unicode_ci \
  --default-time-zone='+07:00'

# Wait until MariaDB on 127.0.0.1:3307 responds ready
until docker exec bo_restore_drill_3307 mariadb-admin ping -h 127.0.0.1 --silent; do sleep 1; done
```

### Step 4 — Import into Isolated Schema & Measure Real RTO
```bash
export MYSQL_PWD='<CHANGE_ME_EPHEMERAL_DRILL_PASS>'
START_TS=$(date +%s)

mariadb -h 127.0.0.1 -P 3307 -u root -e \
  "CREATE DATABASE bookingone_restore_drill CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

mariadb -h 127.0.0.1 -P 3307 -u root --default-character-set=utf8mb4 \
  bookingone_restore_drill < "${WORK_DIR}/restored_drill.sql"

END_TS=$(date +%s)
echo "Measured SQL Import Duration: $((END_TS - START_TS))s"
unset MYSQL_PWD
```

### Step 5 — Automated Schema, Row-Count, FK & Inventory Invariant Verification
Run strictly against `127.0.0.1:3307` / `bookingone_restore_drill`:
```sql
-- 1. Schema object counts (must match live baseline: >= 73 base tables, 3 views, routines & triggers)
SELECT
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE') AS base_tables,
  (SELECT COUNT(*) FROM information_schema.views  WHERE table_schema = DATABASE()) AS views_cnt,
  (SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND constraint_type = 'FOREIGN KEY') AS fk_cnt,
  (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()) AS triggers_cnt;

-- 2. Critical domain table row counts (compare against live baseline metrics)
SELECT 'KHACHSAN'   AS tbl, COUNT(*) AS rows_cnt FROM KHACHSAN
UNION ALL SELECT 'LOAI_PHONG', COUNT(*) FROM LOAI_PHONG
UNION ALL SELECT 'DATPHONG',   COUNT(*) FROM DATPHONG
UNION ALL SELECT 'THANHTOAN',  COUNT(*) FROM THANHTOAN
UNION ALL SELECT 'NGUOIDUNG',  COUNT(*) FROM NGUOIDUNG
UNION ALL SELECT 'PHONG_TON',  COUNT(*) FROM PHONG_TON
UNION ALL SELECT 'GIA_PHONG',  COUNT(*) FROM GIA_PHONG;

-- 3. Inventory conservation invariant (MUST equal 0!)
SELECT COUNT(*) AS broken_inventory_rows
FROM PHONG_TON
WHERE So_Phong_Con_Trong < 0
   OR (So_Phong_Da_Dat + COALESCE(So_Phong_Bao_Tri, 0) + So_Phong_Con_Trong) <> Tong_So_Phong;

-- 4. Financial parity check (no NULL/negative totals on paid/confirmed bookings)
SELECT COUNT(*) AS invalid_confirmed_bookings
FROM DATPHONG
WHERE Trang_Thai IN ('da_xac_nhan', 'da_nhan_phong', 'da_tra_phong', 'hoan_thanh')
  AND (Tong_Tien IS NULL OR Tong_Tien <= 0);
```

### Step 6 — Optional Ephemeral Smoke Test Against Staging Container
Point a temporary CLI read-only probe with `BOOKINGONE_DB_ENV_FILE` overridden to `127.0.0.1:3307` / `bookingone_restore_drill` (NEVER editing production `db_runtime.local.env`) and verify hotel search + room availability queries succeed cleanly.

### Step 7 — Mandatory Teardown & Plaintext Cleanup
```bash
# Destroy ephemeral container (zero lingering ports/volumes)
docker rm -f bo_restore_drill_3307

# Securely remove temporary decrypted SQL from TEMP
rm -rf "${WORK_DIR}"
```
Record drill results (date, `backup_id`, `key_id`, ciphertext SHA-256, measured RTO seconds, RPO hours, table/row parity, `broken_inventory_rows = 0`, PASS/FAIL verdict) into the operations audit register.
