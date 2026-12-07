-- ============================================================================
-- BC176 Stage 2A-1 Migration 03: Image Rights Governance v2.2 Schema Upgrade
--                                & Least-Privilege Grants for New BC176 Tables
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% ADDITIVE & IDEMPOTENT (ZERO DROP, preserves commercial_verified=0,
--             LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh=0, HTTP 422 hard guard, and
--             strict read-only least-privilege on bookingone_ai_ro@localhost)
-- Sources   : evidence/bc176/04_image_library/IMAGE_POLICY_AND_LIBRARY_BLUEPRINT_BC176.json
--             evidence/bc176/05_arch_blueprint/BC176_WAVE2_ENGINEERING_BLUEPRINT.json
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- SECTION 1: QUAN_TRI_BAN_QUYEN_ANH — 10 Additive Governance v2.2 Columns
-- ----------------------------------------------------------------------------

-- 1.1 Vai_Tro_Anh
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'vai_tro_anh';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Vai_Tro_Anh ENUM(''hotel_cover'',''hotel_gallery'',''real_room_photo'',''shared_room_illustration'',''shared_bed_illustration'',''illustrative_hotel_cover'',''destination_banner'',''ui_asset'') NOT NULL DEFAULT ''hotel_gallery'' AFTER Duong_Dan_Anh',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Vai_Tro_Anh already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.2 Nhom_Phong_Thu_Vien
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'nhom_phong_thu_vien';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Nhom_Phong_Thu_Vien VARCHAR(40) NULL DEFAULT NULL COMMENT ''14-group room_library slug when shared_room_illustration/shared_bed_illustration'' AFTER Vai_Tro_Anh',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Nhom_Phong_Thu_Vien already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.3 Cho_Phep_Tai_Su_Dung_Lien_KS
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'cho_phep_tai_su_dung_lien_ks';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Cho_Phep_Tai_Su_Dung_Lien_KS TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 ONLY for shared_room_illustration, shared_bed_illustration, destination_banner, ui_asset; ALWAYS 0 for hotel_cover'' AFTER Nhom_Phong_Thu_Vien',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Cho_Phep_Tai_Su_Dung_Lien_KS already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.4 Dhash_64
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'dhash_64';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Dhash_64 CHAR(16) NULL DEFAULT NULL AFTER Sha256_Hash',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Dhash_64 already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.5 Phash_64
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'phash_64';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Phash_64 CHAR(16) NULL DEFAULT NULL AFTER Dhash_64',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Phash_64 already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.6 Ahash_64
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'ahash_64';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Ahash_64 CHAR(16) NULL DEFAULT NULL AFTER Phash_64',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Ahash_64 already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.7 Chieu_Rong
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'chieu_rong';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Chieu_Rong INT UNSIGNED NULL DEFAULT NULL AFTER Ahash_64',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Chieu_Rong already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.8 Chieu_Cao
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'chieu_cao';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Chieu_Cao INT UNSIGNED NULL DEFAULT NULL AFTER Chieu_Rong',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Chieu_Cao already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.9 Ty_Le_Khung_Hinh
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'ty_le_khung_hinh';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Ty_Le_Khung_Hinh DECIMAL(6,4) NULL DEFAULT NULL AFTER Chieu_Cao',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Ty_Le_Khung_Hinh already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.10 Nhom_Trung_Phash
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'nhom_trung_phash';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Nhom_Trung_Phash VARCHAR(64) NULL DEFAULT NULL AFTER Nhom_Trung_Sha256',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Nhom_Trung_Phash already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 2: Extend Trang_Thai_Trung_Lap ENUM with 'thu_vien_dung_chung_hop_le'
-- ----------------------------------------------------------------------------

SELECT COUNT(*) INTO @enum_has_shared
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh'
  AND LOWER(COLUMN_NAME) = 'trang_thai_trung_lap'
  AND COLUMN_TYPE LIKE '%thu_vien_dung_chung_hop_le%';

SET @sql = IF(@enum_has_shared = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH MODIFY COLUMN Trang_Thai_Trung_Lap ENUM(''duy_nhat'',''trung_lap_can_thay'',''ngoai_le_chuoi_cung_chu'',''thu_vien_dung_chung_hop_le'') NOT NULL DEFAULT ''duy_nhat''',
    'SELECT ''SKIP: Trang_Thai_Trung_Lap already includes thu_vien_dung_chung_hop_le'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 3: Governance v2.2 Indexes on QUAN_TRI_BAN_QUYEN_ANH
-- ----------------------------------------------------------------------------

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(INDEX_NAME) = 'idx_qtbqa_role_reuse';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_qtbqa_role_reuse ON QUAN_TRI_BAN_QUYEN_ANH (Vai_Tro_Anh, Cho_Phep_Tai_Su_Dung_Lien_KS)',
    'SELECT ''SKIP: idx_qtbqa_role_reuse already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(INDEX_NAME) = 'idx_qtbqa_dhash';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_qtbqa_dhash ON QUAN_TRI_BAN_QUYEN_ANH (Dhash_64)',
    'SELECT ''SKIP: idx_qtbqa_dhash already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(INDEX_NAME) = 'idx_qtbqa_phash';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_qtbqa_phash ON QUAN_TRI_BAN_QUYEN_ANH (Phash_64)',
    'SELECT ''SKIP: idx_qtbqa_phash already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(INDEX_NAME) = 'idx_qtbqa_room_group';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_qtbqa_room_group ON QUAN_TRI_BAN_QUYEN_ANH (Nhom_Phong_Thu_Vien)',
    'SELECT ''SKIP: idx_qtbqa_room_group already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 4: Explicit Least-Privilege Grants on New BC176 & Core Catalog Tables
--            - bookingone_app@localhost : SELECT, INSERT, UPDATE, DELETE on
--              loai_giuong_chuan, loai_phong_giuong, dia_danh_du_lich
--            - bookingone_ai_ro@localhost : STRICTLY SELECT ONLY (read-only!)
-- ----------------------------------------------------------------------------

GRANT SELECT, INSERT, UPDATE, DELETE ON `ql_datphongkhachsan`.`loai_giuong_chuan` TO 'bookingone_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ql_datphongkhachsan`.`loai_phong_giuong` TO 'bookingone_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ql_datphongkhachsan`.`dia_danh_du_lich`  TO 'bookingone_app'@'localhost';

GRANT SELECT ON `ql_datphongkhachsan`.`loai_giuong_chuan` TO 'bookingone_ai_ro'@'localhost';
GRANT SELECT ON `ql_datphongkhachsan`.`loai_phong_giuong` TO 'bookingone_ai_ro'@'localhost';
GRANT SELECT ON `ql_datphongkhachsan`.`dia_danh_du_lich`  TO 'bookingone_ai_ro'@'localhost';
GRANT SELECT ON `ql_datphongkhachsan`.`khachsan`          TO 'bookingone_ai_ro'@'localhost';
GRANT SELECT ON `ql_datphongkhachsan`.`loai_phong`        TO 'bookingone_ai_ro'@'localhost';
GRANT SELECT ON `ql_datphongkhachsan`.`phong_ton`         TO 'bookingone_ai_ro'@'localhost';
GRANT SELECT ON `ql_datphongkhachsan`.`gia_phong`         TO 'bookingone_ai_ro'@'localhost';
GRANT SELECT ON `ql_datphongkhachsan`.`tinh_thanh`        TO 'bookingone_ai_ro'@'localhost';

FLUSH PRIVILEGES;

SELECT 'bc176_03_image_governance_v22_schema_done' AS migration_status;
