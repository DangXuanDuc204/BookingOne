-- ============================================================================
-- BC173 Stage 2A Migration 02: User Loyalty/Username, Loyalty Ledger & Tier Config
-- Covers    : WR-AUTH-002, WR-AUTH-004, WR-AUTH-011, WR-BOOK-008, WR-BOOK-015, WR-POST-004
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% ADDITIVE & IDEMPOTENT; ALL tier benefit flags default to 0 (disabled)
-- ============================================================================

SET NAMES utf8mb4;

-- ============================================================================
-- SECTION 1: ADDITIVE COLUMNS & UNIQUE INDEX ON NGUOIDUNG
-- ============================================================================

-- 1.1 NGUOIDUNG.Ten_Dang_Nhap (WR-AUTH-002)
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'nguoidung'
  AND LOWER(COLUMN_NAME) = 'ten_dang_nhap';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE NGUOIDUNG ADD COLUMN Ten_Dang_Nhap VARCHAR(60) NULL DEFAULT NULL AFTER Email',
    'SELECT ''SKIP: NGUOIDUNG.Ten_Dang_Nhap already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.1b UNIQUE KEY uk_nguoidung_username (Ten_Dang_Nhap)
SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'nguoidung'
  AND LOWER(INDEX_NAME) = 'uk_nguoidung_username';
SET @sql = IF(@idx_exists = 0,
    'ALTER TABLE NGUOIDUNG ADD UNIQUE KEY uk_nguoidung_username (Ten_Dang_Nhap)',
    'SELECT ''SKIP: uk_nguoidung_username already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.2 NGUOIDUNG.Diem_Tich_Luy (WR-AUTH-011 / WR-BOOK-015)
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'nguoidung'
  AND LOWER(COLUMN_NAME) = 'diem_tich_luy';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE NGUOIDUNG ADD COLUMN Diem_Tich_Luy INT(11) NOT NULL DEFAULT 0 AFTER Trang_Thai',
    'SELECT ''SKIP: NGUOIDUNG.Diem_Tich_Luy already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.3 NGUOIDUNG.Cap_Thanh_Vien (WR-AUTH-011 / WR-BOOK-008 / WR-BOOK-015)
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'nguoidung'
  AND LOWER(COLUMN_NAME) = 'cap_thanh_vien';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE NGUOIDUNG ADD COLUMN Cap_Thanh_Vien VARCHAR(30) NOT NULL DEFAULT ''bronze'' AFTER Diem_Tich_Luy',
    'SELECT ''SKIP: NGUOIDUNG.Cap_Thanh_Vien already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.4 NGUOIDUNG.Ngay_Doi_Mat_Khau (WR-AUTH-004 / Nhom9 Table 35 R14)
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'nguoidung'
  AND LOWER(COLUMN_NAME) = 'ngay_doi_mat_khau';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE NGUOIDUNG ADD COLUMN Ngay_Doi_Mat_Khau DATETIME NULL DEFAULT NULL AFTER Bat_Buoc_Doi_Mat_Khau',
    'SELECT ''SKIP: NGUOIDUNG.Ngay_Doi_Mat_Khau already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- SECTION 2: LICH_SU_DIEM_THUONG (NORMALIZED IDEMPOTENT LOYALTY LEDGER)
-- ============================================================================

CREATE TABLE IF NOT EXISTS LICH_SU_DIEM_THUONG (
    Ma_Giao_Dich_Diem INT(11) NOT NULL AUTO_INCREMENT,
    Ma_Nguoi_Dung INT(11) NOT NULL,
    Ma_Dat_Phong INT(11) NULL DEFAULT NULL,
    Loai_Giao_Dich ENUM('earn_booking','redeem_booking','refund_cancel','admin_adjust','migration_backfill') NOT NULL,
    So_Diem INT(11) NOT NULL,
    So_Du_Sau INT(11) NOT NULL,
    Mo_Ta VARCHAR(255) NOT NULL,
    Nguoi_Thuc_Hien INT(11) NULL DEFAULT NULL,
    Ngay_Tao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_Giao_Dich_Diem),
    UNIQUE KEY uk_lsdt_booking_type (Ma_Dat_Phong, Loai_Giao_Dich),
    KEY idx_lsdt_user_created (Ma_Nguoi_Dung, Ngay_Tao),
    KEY idx_lsdt_nguoi_thuc_hien (Nguoi_Thuc_Hien),
    CONSTRAINT fk_lsdt_user FOREIGN KEY (Ma_Nguoi_Dung) REFERENCES NGUOIDUNG (Ma_Nguoi_Dung) ON DELETE CASCADE,
    CONSTRAINT fk_lsdt_booking FOREIGN KEY (Ma_Dat_Phong) REFERENCES DATPHONG (Ma_Dat_Phong) ON DELETE SET NULL,
    CONSTRAINT fk_lsdt_actor FOREIGN KEY (Nguoi_Thuc_Hien) REFERENCES NGUOIDUNG (Ma_Nguoi_Dung) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- SECTION 3: CAU_HINH_HANG_THANH_VIEN (ADMIN-CONFIGURABLE TIER POLICY)
-- STRICT COMMERCIAL RULE: Kich_Hoat=0, Kich_Hoat_Giam_Gia=0,
-- Kich_Hoat_Chinh_Sach_Huy=0, Ty_Le_Giam_Gia=0.00 by default (ZERO hardcoded rates!)
-- ============================================================================

CREATE TABLE IF NOT EXISTS CAU_HINH_HANG_THANH_VIEN (
    Ma_Hang VARCHAR(30) NOT NULL,
    Ten_Hien_Thi VARCHAR(80) NOT NULL,
    Thu_Tu INT(11) NOT NULL DEFAULT 1,
    Diem_Toi_Thieu INT(11) NOT NULL DEFAULT 0,
    Kich_Hoat TINYINT(1) NOT NULL DEFAULT 0,
    Kich_Hoat_Giam_Gia TINYINT(1) NOT NULL DEFAULT 0,
    Ty_Le_Giam_Gia DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    Giam_Toi_Da DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    Kich_Hoat_Chinh_Sach_Huy TINYINT(1) NOT NULL DEFAULT 0,
    Gio_Huy_Mien_Phi_Them INT(11) NOT NULL DEFAULT 0,
    Ty_Le_Hoan_Tien_Uu_Dai DECIMAL(5,2) NULL DEFAULT NULL,
    Mo_Ta_Quyen_Loi VARCHAR(255) NULL DEFAULT NULL,
    Nguoi_Cap_Nhat INT(11) NULL DEFAULT NULL,
    Ngay_Cap_Nhat DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_Hang),
    KEY idx_chhtv_actor (Nguoi_Cap_Nhat),
    CONSTRAINT fk_chhtv_actor FOREIGN KEY (Nguoi_Cap_Nhat) REFERENCES NGUOIDUNG (Ma_Nguoi_Dung) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO CAU_HINH_HANG_THANH_VIEN (
    Ma_Hang,
    Ten_Hien_Thi,
    Thu_Tu,
    Diem_Toi_Thieu,
    Kich_Hoat,
    Kich_Hoat_Giam_Gia,
    Ty_Le_Giam_Gia,
    Giam_Toi_Da,
    Kich_Hoat_Chinh_Sach_Huy,
    Gio_Huy_Mien_Phi_Them,
    Ty_Le_Hoan_Tien_Uu_Dai,
    Mo_Ta_Quyen_Loi
) VALUES
    ('bronze', 'Thành viên Đồng', 1, 0, 0, 0, 0.00, 0.00, 0, 0, NULL, 'Hạng mặc định tích điểm theo cấu hình hệ thống.'),
    ('silver', 'Thành viên Bạc', 2, 500, 0, 0, 0.00, 0.00, 0, 0, NULL, 'Tích lũy từ 500 điểm; ưu đãi kích hoạt khi Quản trị viên phê duyệt.'),
    ('gold', 'Thành viên Vàng', 3, 2000, 0, 0, 0.00, 0.00, 0, 0, NULL, 'Tích lũy từ 2.000 điểm; ưu đãi kích hoạt khi Quản trị viên phê duyệt.'),
    ('platinum', 'Thành viên Bạch Kim', 4, 5000, 0, 0, 0.00, 0.00, 0, 0, NULL, 'Tích lũy từ 5.000 điểm; ưu đãi kích hoạt khi Quản trị viên phê duyệt.');

SELECT 'BC173_02_LOYALTY_AND_TIER_CONFIG_OK' AS migration_status;
