-- ============================================================================
-- BC176 Stage 2A-1 Migration 01: Normalized Room Type, Multi-Bed & Occupancy
--                                Schema (loai_giuong_chuan, loai_phong_giuong,
--                                8 Additive Non-Duplicate LOAI_PHONG Columns
--                                & Composite Indexes)
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% ADDITIVE & IDEMPOTENT (ZERO DROP, ZERO duplicate columns,
--             preserves all existing LOAI_PHONG rows and historical bookings)
-- Source    : evidence/bc176/02_room_bed_audit/ROOM_BED_OCCUPANCY_AUDIT_BC176.json
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- SECTION 1: Canonical Bed Types Lookup Table (7 Standard Bed Types)
--            Goi_Y_Suc_Chua_Nguoi is strictly advisory — absolute occupancy
--            ALWAYS comes from LOAI_PHONG (So_Nguoi_Lon_Toi_Da,
--            So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da).
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS loai_giuong_chuan (
    Ma_Loai_Giuong       TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Ma_Code              VARCHAR(32)      NOT NULL,
    Ten_Tieng_Viet       VARCHAR(80)      NOT NULL,
    Ten_Tieng_Anh        VARCHAR(80)      NOT NULL,
    Kich_Thuoc_Tham_Khao VARCHAR(50)      DEFAULT NULL,
    Goi_Y_Suc_Chua_Nguoi TINYINT UNSIGNED NOT NULL COMMENT 'Advisory sleep hint ONLY - never overrides LOAI_PHONG occupancy',
    La_Giuong_Phu        TINYINT(1)       NOT NULL DEFAULT 0,
    Thu_Tu_Hien_Thi      TINYINT UNSIGNED NOT NULL DEFAULT 1,
    Trang_Thai           ENUM('active','inactive') NOT NULL DEFAULT 'active',
    Ngay_Tao             TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_Loai_Giuong),
    UNIQUE KEY uq_lgc_code (Ma_Code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Idempotent seed of all 7 canonical bed types (0 rows changed on re-run)
INSERT IGNORE INTO loai_giuong_chuan
    (Ma_Code, Ten_Tieng_Viet, Ten_Tieng_Anh, Kich_Thuoc_Tham_Khao, Goi_Y_Suc_Chua_Nguoi, La_Giuong_Phu, Thu_Tu_Hien_Thi, Trang_Thai)
VALUES
    ('single',    'Giường đơn',   'Single Bed',       '0.9m - 1.2m',   1, 0, 1, 'active'),
    ('double',    'Giường đôi',   'Double Bed',       '1.4m - 1.5m',   2, 0, 2, 'active'),
    ('queen',     'Giường Queen', 'Queen Bed',        '1.6m x 2.0m',   2, 0, 3, 'active'),
    ('king',      'Giường King',  'King Bed',         '1.8m - 2.0m',   2, 0, 4, 'active'),
    ('bunk',      'Giường tầng',  'Bunk Bed',         '2 tầng x 1.0m', 2, 0, 5, 'active'),
    ('sofa_bed',  'Sofa giường',  'Sofa Bed',         '1.2m - 1.4m',   1, 0, 6, 'active'),
    ('extra_bed', 'Giường phụ',   'Extra / Rollaway', '0.9m - 1.1m',   1, 1, 7, 'active');

-- ----------------------------------------------------------------------------
-- SECTION 2: Multi-Bed & Flexible Bed Configuration Junction Table
--            Nhom_Cau_Hinh=1 is primary bed config; Nhom_Cau_Hinh>=2 models
--            flexible alternative options (e.g., 1 Double OR 2 Single).
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS loai_phong_giuong (
    Ma_Cau_Hinh_Giuong  INT(11)          NOT NULL AUTO_INCREMENT,
    Ma_Loai_Phong       INT(11)          NOT NULL,
    Nhom_Cau_Hinh       TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=Primary/Option 1; 2+=Alternative flexible option (e.g. 1 King OR 2 Single)',
    Ma_Loai_Giuong      TINYINT UNSIGNED NOT NULL,
    So_Luong_Giuong     TINYINT UNSIGNED NOT NULL,
    Vi_Tri_Phong_Ngu    VARCHAR(80)      NOT NULL DEFAULT '',
    Ghi_Chu             VARCHAR(255)     DEFAULT NULL,
    Ngay_Cap_Nhat       TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_Cau_Hinh_Giuong),
    UNIQUE KEY uq_lpg_room_group_bed_zone (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, Vi_Tri_Phong_Ngu),
    KEY idx_lpg_loai_phong (Ma_Loai_Phong),
    KEY idx_lpg_loai_giuong (Ma_Loai_Giuong),
    KEY idx_lpg_giuong_phong (Ma_Loai_Giuong, Ma_Loai_Phong),
    CONSTRAINT fk_lpg_loai_phong  FOREIGN KEY (Ma_Loai_Phong)  REFERENCES loai_phong(Ma_Loai_Phong)       ON DELETE CASCADE  ON UPDATE CASCADE,
    CONSTRAINT fk_lpg_loai_giuong FOREIGN KEY (Ma_Loai_Giuong) REFERENCES loai_giuong_chuan(Ma_Loai_Giuong) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_lpg_so_luong_pos CHECK (So_Luong_Giuong > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- SECTION 3: 8 Additive Non-Duplicate Columns on LOAI_PHONG (Guarded)
--            Reuses existing: So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
--            Loai_Giuong, So_Luong_Phong, Trang_Thai, Nguon_Du_Lieu,
--            Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh.
-- ----------------------------------------------------------------------------

-- 3.1 Hang_Phong_Chuan
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(COLUMN_NAME) = 'hang_phong_chuan';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE LOAI_PHONG ADD COLUMN Hang_Phong_Chuan ENUM(''Standard'',''Superior'',''Deluxe'',''Executive'',''Suite'',''Single'',''Double'',''Twin'',''Triple'',''Quadruple'',''Family Room'',''Family Suite'',''Connecting Room'',''Studio'',''Apartment'',''Bungalow'',''Villa'') DEFAULT NULL AFTER Ten_Loai_Phong',
    'SELECT ''SKIP: LOAI_PHONG.Hang_Phong_Chuan already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3.2 Tong_Suc_Chua_Toi_Da
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(COLUMN_NAME) = 'tong_suc_chua_toi_da';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE LOAI_PHONG ADD COLUMN Tong_Suc_Chua_Toi_Da TINYINT UNSIGNED DEFAULT NULL COMMENT ''Explicit total guest cap (adults + children); NULL falls back to So_Nguoi_Lon_Toi_Da + COALESCE(So_Tre_Em_Toi_Da,0)'' AFTER So_Tre_Em_Toi_Da',
    'SELECT ''SKIP: LOAI_PHONG.Tong_Suc_Chua_Toi_Da already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3.3 Chinh_Sach_Tuoi_Tre_Em
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(COLUMN_NAME) = 'chinh_sach_tuoi_tre_em';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE LOAI_PHONG ADD COLUMN Chinh_Sach_Tuoi_Tre_Em VARCHAR(255) DEFAULT NULL AFTER Tong_Suc_Chua_Toi_Da',
    'SELECT ''SKIP: LOAI_PHONG.Chinh_Sach_Tuoi_Tre_Em already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3.4 Cho_Phep_Giuong_Phu
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(COLUMN_NAME) = 'cho_phep_giuong_phu';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE LOAI_PHONG ADD COLUMN Cho_Phep_Giuong_Phu TINYINT(1) NOT NULL DEFAULT 0 AFTER Loai_Giuong',
    'SELECT ''SKIP: LOAI_PHONG.Cho_Phep_Giuong_Phu already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3.5 Phi_Giuong_Phu
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(COLUMN_NAME) = 'phi_giuong_phu';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE LOAI_PHONG ADD COLUMN Phi_Giuong_Phu DECIMAL(12,2) DEFAULT NULL AFTER Cho_Phep_Giuong_Phu',
    'SELECT ''SKIP: LOAI_PHONG.Phi_Giuong_Phu already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3.6 Cau_Hinh_Giuong_Linh_Hoat
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(COLUMN_NAME) = 'cau_hinh_giuong_linh_hoat';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE LOAI_PHONG ADD COLUMN Cau_Hinh_Giuong_Linh_Hoat TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 if loai_phong_giuong has >= 2 Nhom_Cau_Hinh options (guest selectable at checkout)'' AFTER Phi_Giuong_Phu',
    'SELECT ''SKIP: LOAI_PHONG.Cau_Hinh_Giuong_Linh_Hoat already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3.7 Nguon_Xac_Minh_Du_Lieu
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(COLUMN_NAME) = 'nguon_xac_minh_du_lieu';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE LOAI_PHONG ADD COLUMN Nguon_Xac_Minh_Du_Lieu ENUM(''verified_official'',''partner_submitted'',''qa_scenario'',''illustrative_research'',''legacy_unverified'') NOT NULL DEFAULT ''legacy_unverified'' AFTER Nguon_Du_Lieu',
    'SELECT ''SKIP: LOAI_PHONG.Nguon_Xac_Minh_Du_Lieu already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3.8 Trang_Thai_Mo_Ban
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(COLUMN_NAME) = 'trang_thai_mo_ban';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE LOAI_PHONG ADD COLUMN Trang_Thai_Mo_Ban ENUM(''mo_ban'',''tam_dung'',''tham_khao'',''cho_xac_minh'') NOT NULL DEFAULT ''tham_khao'' AFTER Trang_Thai',
    'SELECT ''SKIP: LOAI_PHONG.Trang_Thai_Mo_Ban already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 4: Composite Indexes on LOAI_PHONG for Occupancy & Category Filters
-- ----------------------------------------------------------------------------

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(INDEX_NAME) = 'idx_lp_hang_chuan';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_lp_hang_chuan ON LOAI_PHONG (Hang_Phong_Chuan)',
    'SELECT ''SKIP: idx_lp_hang_chuan already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(INDEX_NAME) = 'idx_lp_nguon_xac_minh';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_lp_nguon_xac_minh ON LOAI_PHONG (Nguon_Xac_Minh_Du_Lieu)',
    'SELECT ''SKIP: idx_lp_nguon_xac_minh already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(INDEX_NAME) = 'idx_lp_mo_ban_cap';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_lp_mo_ban_cap ON LOAI_PHONG (Trang_Thai_Mo_Ban, So_Nguoi_Lon_Toi_Da, Tong_Suc_Chua_Toi_Da)',
    'SELECT ''SKIP: idx_lp_mo_ban_cap already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(INDEX_NAME) = 'idx_lp_ks_status_hang_cap';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_lp_ks_status_hang_cap ON LOAI_PHONG (Ma_Khach_San, Trang_Thai, Hang_Phong_Chuan, So_Nguoi_Lon_Toi_Da)',
    'SELECT ''SKIP: idx_lp_ks_status_hang_cap already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'bc176_01_room_bed_occupancy_schema_done' AS migration_status;
