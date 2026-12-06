-- ============================================================================
-- BC174 Stage 2A Migration 01: Async Email Retry Queue (WR-BOOK-016)
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% ADDITIVE & IDEMPOTENT (ZERO DROP, preserves all 33 historical
--             sent EMAIL_LOG rows and fk_email_log_datphong ON DELETE CASCADE)
-- Blueprint : evidence/bc174/02_arch_email_resched/BC174_EMAIL_AND_RESCHEDULE_BLUEPRINT.json
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- SECTION 1: Extend existing EMAIL_LOG columns in-place (idempotent guards)
-- ----------------------------------------------------------------------------

-- 1.1 Make Ma_Dat_Phong NULLABLE so non-booking emails (registration_welcome,
--     token-free partner_onboarding_approved, queue_self_test) share EMAIL_LOG
--     while retaining fk_email_log_datphong (ON DELETE CASCADE) for booking emails.
SELECT COUNT(*) INTO @needs_mod
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'email_log'
  AND LOWER(COLUMN_NAME) = 'ma_dat_phong'
  AND IS_NULLABLE = 'NO';
SET @sql = IF(@needs_mod > 0,
    'ALTER TABLE EMAIL_LOG MODIFY COLUMN Ma_Dat_Phong INT(11) NULL DEFAULT NULL',
    'SELECT ''SKIP: EMAIL_LOG.Ma_Dat_Phong already nullable'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.2 Expand Loai_Email from VARCHAR(40) to VARCHAR(60)
SELECT COUNT(*) INTO @needs_mod
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'email_log'
  AND LOWER(COLUMN_NAME) = 'loai_email'
  AND COALESCE(CHARACTER_MAXIMUM_LENGTH, 0) < 60;
SET @sql = IF(@needs_mod > 0,
    'ALTER TABLE EMAIL_LOG MODIFY COLUMN Loai_Email VARCHAR(60) NOT NULL DEFAULT ''booking_created''',
    'SELECT ''SKIP: EMAIL_LOG.Loai_Email already >= VARCHAR(60)'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.3 Expand Trang_Thai ENUM to full async queue lifecycle while preserving
--     legacy 'sent', 'failed', and 'skipped' values verbatim.
SELECT COUNT(*) INTO @needs_mod
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'email_log'
  AND LOWER(COLUMN_NAME) = 'trang_thai'
  AND COLUMN_TYPE NOT LIKE '%failed_permanent%';
SET @sql = IF(@needs_mod > 0,
    'ALTER TABLE EMAIL_LOG MODIFY COLUMN Trang_Thai ENUM(''queued'',''processing'',''retrying'',''sent'',''failed'',''failed_permanent'',''skipped'') NOT NULL DEFAULT ''queued''',
    'SELECT ''SKIP: EMAIL_LOG.Trang_Thai already has async queue ENUM values'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 2: Add async queue, retry backoff & crash-recovery columns
-- ----------------------------------------------------------------------------

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log' AND LOWER(COLUMN_NAME) = 'so_lan_thu';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE EMAIL_LOG ADD COLUMN So_Lan_Thu TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER Trang_Thai',
    'SELECT ''SKIP: EMAIL_LOG.So_Lan_Thu already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log' AND LOWER(COLUMN_NAME) = 'so_lan_thu_toi_da';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE EMAIL_LOG ADD COLUMN So_Lan_Thu_Toi_Da TINYINT UNSIGNED NOT NULL DEFAULT 5 AFTER So_Lan_Thu',
    'SELECT ''SKIP: EMAIL_LOG.So_Lan_Thu_Toi_Da already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log' AND LOWER(COLUMN_NAME) = 'thoi_diem_thu_lai_tiep';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE EMAIL_LOG ADD COLUMN Thoi_Diem_Thu_Lai_Tiep DATETIME NULL DEFAULT NULL AFTER So_Lan_Thu_Toi_Da',
    'SELECT ''SKIP: EMAIL_LOG.Thoi_Diem_Thu_Lai_Tiep already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log' AND LOWER(COLUMN_NAME) = 'loi_cuoi';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE EMAIL_LOG ADD COLUMN Loi_Cuoi VARCHAR(500) NULL DEFAULT NULL AFTER Thong_Bao_Loi',
    'SELECT ''SKIP: EMAIL_LOG.Loi_Cuoi already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log' AND LOWER(COLUMN_NAME) = 'payload_json';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE EMAIL_LOG ADD COLUMN Payload_Json MEDIUMTEXT NULL DEFAULT NULL AFTER Loi_Cuoi',
    'SELECT ''SKIP: EMAIL_LOG.Payload_Json already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log' AND LOWER(COLUMN_NAME) = 'uu_tien';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE EMAIL_LOG ADD COLUMN Uu_Tien TINYINT UNSIGNED NOT NULL DEFAULT 50 AFTER Payload_Json',
    'SELECT ''SKIP: EMAIL_LOG.Uu_Tien already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log' AND LOWER(COLUMN_NAME) = 'locked_by';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE EMAIL_LOG ADD COLUMN Locked_By VARCHAR(80) NULL DEFAULT NULL AFTER Uu_Tien',
    'SELECT ''SKIP: EMAIL_LOG.Locked_By already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log' AND LOWER(COLUMN_NAME) = 'locked_at';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE EMAIL_LOG ADD COLUMN Locked_At DATETIME NULL DEFAULT NULL AFTER Locked_By',
    'SELECT ''SKIP: EMAIL_LOG.Locked_At already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log' AND LOWER(COLUMN_NAME) = 'ngay_tao';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE EMAIL_LOG ADD COLUMN Ngay_Tao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER Ngay_Gui',
    'SELECT ''SKIP: EMAIL_LOG.Ngay_Tao already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log' AND LOWER(COLUMN_NAME) = 'ngay_cap_nhat';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE EMAIL_LOG ADD COLUMN Ngay_Cap_Nhat DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER Ngay_Tao',
    'SELECT ''SKIP: EMAIL_LOG.Ngay_Cap_Nhat already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 3: Idempotent backfill of legacy sent rows (preserves Trang_Thai='sent'
--            and original Ngay_Gui; populates only newly added metadata fields)
-- ----------------------------------------------------------------------------

UPDATE EMAIL_LOG
SET So_Lan_Thu = 1,
    Ngay_Tao = Ngay_Gui,
    Ngay_Cap_Nhat = Ngay_Gui
WHERE Trang_Thai = 'sent'
  AND So_Lan_Thu = 0;

-- ----------------------------------------------------------------------------
-- SECTION 4: Add async queue indexes (MariaDB 10.4.32 safe atomic claim)
-- ----------------------------------------------------------------------------

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log' AND LOWER(INDEX_NAME) = 'idx_email_queue_claim';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_email_queue_claim ON EMAIL_LOG (Trang_Thai, Thoi_Diem_Thu_Lai_Tiep, Uu_Tien, Ma_Email_Log)',
    'SELECT ''SKIP: idx_email_queue_claim already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log' AND LOWER(INDEX_NAME) = 'idx_email_queue_stale_lock';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_email_queue_stale_lock ON EMAIL_LOG (Trang_Thai, Locked_At)',
    'SELECT ''SKIP: idx_email_queue_stale_lock already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log' AND LOWER(INDEX_NAME) = 'idx_email_queue_worker';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_email_queue_worker ON EMAIL_LOG (Locked_By, Trang_Thai)',
    'SELECT ''SKIP: idx_email_queue_worker already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

ANALYZE TABLE EMAIL_LOG;

SELECT 'BC174_01_EMAIL_QUEUE_OK' AS migration_status;
