# BookingOne — Encrypted Backup, Key Rotation, Offsite WORM & RPO/RTO Policy (WR-NFR-004 / GATE 36)

> **Scope:** Authoritative operational specification for BookingOne automated AES-256-GCM AEAD backup encryption, master key lifecycle & rotation, off-host immutable (WORM) replication, and RPO/RTO recovery targets.  
> **Security Guarantee:** Contains **0 real keys, passwords, or customer PII**.

---

## 1. Local & Cross-Platform AES-256-GCM AEAD Architecture

BookingOne implements authenticated encryption via `database/backup_crypto.php` (CLI-only, HTTP `403` fail-closed, native PHP OpenSSL `aes-256-gcm`) invoked by `database/run_daily_backup.ps1`:

- **Why Native PHP OpenSSL `aes-256-gcm` instead of Windows DPAPI?**
  - Identical cross-platform binary format across Windows Server, Ubuntu/Rocky Linux, and ephemeral Docker restore containers (DPAPI blobs cannot be decrypted on Linux staging hosts).
  - Zero external binary dependencies beyond PHP OpenSSL.
  - Streaming constant-memory 4 MiB chunked AEAD handles multi-GB production SQL dumps cleanly without PHP memory exhaustion.

### 1.1 Binary Envelope Format (`B1GCM01` v1)
```text
MAGIC (7 bytes: "B1GCM01")
|| VERSION (1 byte: 0x01)
|| BASE_NONCE (12 bytes: 96-bit CSPRNG random_bytes(12))
|| HEADER_TAG (16 bytes: AES-256-GCM GMAC over MAGIC||VERSION||BASE_NONCE||AAD_LEN||AAD with counter=0)
|| AAD_LEN (2 bytes: uint16 big-endian)
|| AAD (UTF-8 JSON: v, alg, mode, chunk_size, key_id, backup_id, db, plain_bytes, plain_sha256, created_at)
|| CHUNKS[0..N-1]:
     CHUNK_CT_LEN (4 bytes: uint32 big-endian)
     || CHUNK_TAG (16 bytes: AES-256-GCM tag using nonce = BASE_NONCE XOR uint64_be(idx+1)
                    and AAD = AAD_JSON || "|c:" || idx || "|f:" || (isFinal ? "1" : "0"))
     || CHUNK_CIPHERTEXT (CHUNK_CT_LEN bytes)
```

**Tamper & Truncation Defenses:**
1. Modifying any byte in header/AAD fails `HEADER_TAG` GMAC before reading ciphertext.
2. Flipping any bit in ciphertext, chunk tag, or chunk length fails per-chunk GCM tag immediately.
3. Reordering or duplicating chunks fails because `idx` is bound in both nonce derivation and per-chunk AAD.
4. Truncating trailing chunks fails because `|f:1` is authenticated strictly on the true EOF chunk AND final decrypted bytes + SHA-256 must match AAD `plain_bytes` + `plain_sha256`.

### 1.2 Automated Daily Backup Execution Modes
| Mode | Command | On-Disk Result in `backups/automated_daily/` |
|---|---|---|
| **Local Transition / Dual Sidecar (default when key exists)** | `database\run_daily_backup.ps1 -Encrypt` | ACL-locked `.sql`, `.sql.sha256`, `.sql.enc`, `.sql.enc.sha256`, `.manifest.json`, `latest_backup_manifest.json` (preserves Admin System Monitor `.sql` inspection while proving round-trip AES-256-GCM encryption). |
| **Strict Zero-Plaintext-At-Rest (Production Recommended)** | `database\run_daily_backup.ps1 -Encrypt -RemovePlaintext` | Produces `.sql.enc`, `.sql.enc.sha256`, `.manifest.json`, `latest_backup_manifest.json` ONLY; deletes plaintext `.sql` and `.sql.sha256` **strictly after** streaming round-trip decrypt + GCM tag + bit-for-bit SHA-256 verification succeeds. |

**Secret Isolation Guarantee:**
- Database password enters `mysqldump.exe` exclusively via child-process `MYSQL_PWD` environment variable.
- Master key path enters `backup_crypto.php` exclusively via child-process `BO_BACKUP_KEY_FILE` environment variable.
- Zero passwords or key material ever appear in CLI arguments, process listings, manifests, or logs.

---

## 2. Master Key Management, Escrow & Rotation (`config_secrets/backup_master.key`)

1. **Storage & ACLs:**
   - Stored strictly outside webroot at `config_secrets/backup_master.key` (gitignored via `.gitignore` rule `config_secrets/`).
   - **Windows NTFS:** Restricted to `NT AUTHORITY\SYSTEM`, `BUILTIN\Administrators`, operator (and read-only `(R)` for `BookingOneSvc`).
   - **Linux POSIX:** `chmod 600` owned by `bookingone-backup:bookingone-backup`.
   - **NEVER** store `backup_master.key` inside `backups/` or the same offsite S3/R2 bucket as the `.sql.enc` archives!
2. **Non-Secret Key Identifier (`key_id`):**
   - `key_id = substr(sha256(raw_32_byte_key), 0, 8)` (8 hex chars).
   - Stored in archive AAD JSON and `*.manifest.json` so operators always know which escrowed key decrypts a historical 14-day/weekly/monthly archive.
3. **Mandatory Offline Key Escrow:**
   - Before relying on encrypted backups for commercial DR, escrow the 64-hex master key + its `key_id` in at least two independent offline vaults (e.g., Owner Hardware Password Manager / Cloud KMS envelope key + sealed physical break-glass copy).
4. **Zero-Downtime Key Rotation Procedure (Every 90–180 days or on suspected compromise):**
   1. Generate a new 256-bit key (`64` CSPRNG hex chars) into a staging keyfile (`backup_master_new.key`) with strict `600`/NTFS ACL.
   2. Verify new `key_id`: `php database/backup_crypto.php key-id --key-file <new_key>` (prints `key_id` only).
   3. Update `config_secrets/backup_master.key` so **line 1** is the new active key and **line 2** preserves the retired previous key for historical decryption during the 14-day/monthly overlap window (or keep archived keys in a KMS keyring passed via `--keyring`).
   4. Check existing archives with `rotate-key-check`:
      ```powershell
      php database/backup_crypto.php rotate-key-check `
        --enc backups/automated_daily/ql_datphongkhachsan_YYYYMMDD_HHMMSS.sql.enc `
        --old-key-file config_secrets/backup_master_prev.key `
        --new-key-file config_secrets/backup_master.key
      ```
   5. Optionally re-encrypt long-term monthly archives under the new key with `--reencrypt-out <new.sql.enc>`.
   6. Trigger a fresh encrypted backup (`run_daily_backup.ps1 -Encrypt`) and confirm `latest_backup_manifest.json` reports the new `key_id` and `roundtrip_decrypt_verified: true`.

---

## 3. Offsite Immutable (WORM) Replication Hook (Cloudflare R2 / AWS S3 / Azure Blob)

> **Status:** Local encryption is **LIVE**. Offsite cloud bucket provisioning is gated on Business Owner cloud account approval.

### 3.1 Target Retention & Immutability Policy
- **Local Disk (`backups/automated_daily/`):** 14 daily encrypted snapshots (auto-pruned strictly inside `backups/automated_daily/`; never touches `backups/bc*`).
- **Offsite Object Storage (Object Lock — Governance/Compliance WORM Mode):**
  - **14 Daily** snapshots (locked 14 days)
  - **4 Weekly** Sunday snapshots (locked 35 days)
  - **3 Monthly** 1st-of-month snapshots (locked 100 days)
- **Companion Media & Private Documents Sync:** Daily encrypted sync (`rclone` / `aws s3 sync` with SSE-KMS) covering:
  - `booking_khach_san/assets/images/`
  - `storage_private/refund_proofs/`
  - `storage_secure_partner_docs/`

### 3.2 Sample Offsite Upload Hook (`-OffsiteHook`)
Invoke via `run_daily_backup.ps1 -Encrypt -RemovePlaintext -OffsiteHook D:\BookingOne\ops\upload_worm_s3.ps1`:
```powershell
param([string]$ArchivePath, [string]$ManifestPath)
$ErrorActionPreference = 'Stop'
$bucket = $env:BO_OFFSITE_BACKUP_BUCKET # e.g. s3://bookingone-prod-backups-worm/daily
if ([string]::IsNullOrWhiteSpace($bucket)) { throw "BO_OFFSITE_BACKUP_BUCKET not configured." }
& aws s3 cp $ArchivePath "$bucket/" --storage-class STANDARD_IA --only-show-errors
& aws s3 cp "$ArchivePath.sha256" "$bucket/" --only-show-errors
& aws s3 cp $ManifestPath "$bucket/" --only-show-errors
```
*(Bucket IAM policy MUST grant `s3:PutObject` ONLY to the backup uploader principal — explicitly DENY `s3:DeleteObject`, `s3:DeleteObjectVersion`, and `s3:PutObjectRetention` so ransomware on the app host cannot erase offsite backups!)*

---

## 4. RPO & RTO Recovery Service-Level Targets

| Environment Tier | Mechanism | Target RPO | Target RTO | Verification Cadence |
|---|---|---|---|---|
| **Local / Single-Node Daily Tier (Current)** | Automated daily `mysqldump --single-transaction` + AES-256-GCM (`backup_crypto.php`) + immediate round-trip verify | **24 hours** | **15 minutes** (4.5 MB DB decrypt + import takes ~3–8 s) | Automated round-trip verify on **every** daily run |
| **Commercial Production Tier (Target)** | Daily full AES-256-GCM dump + MariaDB `ROW` binlog shipping every 15 min to offsite WORM bucket + media sync | **15 minutes** | **30 minutes** (fetch offsite + decrypt + restore + binlog replay + health/invariant gate) | Quarterly isolated `:3307` staging restore drill (`07_OFFHOST_STAGING_RESTORE_DRILL_PLAYBOOK.md`) |
