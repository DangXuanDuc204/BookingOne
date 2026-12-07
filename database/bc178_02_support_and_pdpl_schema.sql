-- ============================================================================
-- BC178 Wave 2A-1 Migration 02: Support Ticket Classification & PDPL Schema
--                               (Resolves SUP-GAP-01 on LIEN_HE_HOTRO)
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% ADDITIVE & IDEMPOTENT (ZERO DROP, preserves all existing
--             LIEN_HE_HOTRO rows, maintains least-privilege grants for
--             bookingone_app CRUD and bookingone_ai_ro SELECT-only)
-- Sources   : evidence/bc178/05_pms_ops_runtime/PMS_PAYMENT_OPS_AUDIT_BC178.json
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- SECTION 1: LIEN_HE_HOTRO — Additive Classification & Priority Columns + Index
-- ----------------------------------------------------------------------------

-- 1.1 Phan_Loai VARCHAR(50) NOT NULL DEFAULT 'chung'
--     Canonical values: chung, dat_phong, thanh_toan, doi_ngay_huy,
--                       du_lieu_ca_nhan, ky_thuat, doi_tac
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'lien_he_hotro'
  AND LOWER(COLUMN_NAME) = 'phan_loai';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE LIEN_HE_HOTRO ADD COLUMN Phan_Loai VARCHAR(50) NOT NULL DEFAULT ''chung'' COMMENT ''Phan loai phieu ho tro: chung, dat_phong, thanh_toan, doi_ngay_huy, du_lieu_ca_nhan, ky_thuat, doi_tac'' AFTER Chu_De',
    'SELECT ''SKIP: LIEN_HE_HOTRO.Phan_Loai already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.2 Muc_Do_Uu_Tien ENUM('thap','trung_binh','cao','khan_cap') NOT NULL DEFAULT 'trung_binh'
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'lien_he_hotro'
  AND LOWER(COLUMN_NAME) = 'muc_do_uu_tien';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE LIEN_HE_HOTRO ADD COLUMN Muc_Do_Uu_Tien ENUM(''thap'',''trung_binh'',''cao'',''khan_cap'') NOT NULL DEFAULT ''trung_binh'' COMMENT ''Muc do uu tien xu ly phieu ho tro'' AFTER Phan_Loai',
    'SELECT ''SKIP: LIEN_HE_HOTRO.Muc_Do_Uu_Tien already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.3 Index idx_lhht_phanloai_uutien
SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'lien_he_hotro'
  AND LOWER(INDEX_NAME) = 'idx_lhht_phanloai_uutien';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_lhht_phanloai_uutien ON LIEN_HE_HOTRO (Phan_Loai, Muc_Do_Uu_Tien, Trang_Thai)',
    'SELECT ''SKIP: idx_lhht_phanloai_uutien already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 2: Idempotent Auto-Classification for Existing PDPL (PRV-*) Tickets
--            Does not break or alter non-PRV rows (defaults: 'chung', 'trung_binh').
-- ----------------------------------------------------------------------------
UPDATE LIEN_HE_HOTRO
SET Phan_Loai = 'du_lieu_ca_nhan',
    Muc_Do_Uu_Tien = 'cao'
WHERE (Ma_Ticket LIKE 'PRV-%' OR Chu_De LIKE '%PRV-%')
  AND (Phan_Loai <> 'du_lieu_ca_nhan' OR Muc_Do_Uu_Tien <> 'cao');

SELECT 'bc178_02_support_and_pdpl_schema_done' AS migration_status;
