-- ============================================================================
-- BC173 Stage 2A Migration 01: Physical Room Inventory, Assignment & Maintenance
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% ADDITIVE & IDEMPOTENT (ZERO DROP, ZERO fake rooms seeded)
-- ============================================================================

SET NAMES utf8mb4;

-- 1. PHONG: Physical room units per hotel & room type (ZERO synthetic seed rows)
CREATE TABLE IF NOT EXISTS PHONG (
    Ma_Phong INT(11) NOT NULL AUTO_INCREMENT,
    Ma_Khach_San INT(11) NOT NULL,
    Ma_Loai_Phong INT(11) NOT NULL,
    So_Phong VARCHAR(30) NOT NULL,
    Tang VARCHAR(20) NULL DEFAULT NULL,
    Khu_Vuc VARCHAR(60) NULL DEFAULT NULL,
    Trang_Thai_Phong ENUM('AVAILABLE','OCCUPIED','CLEANING','MAINTENANCE','OUT_OF_ORDER') NOT NULL DEFAULT 'AVAILABLE',
    Ghi_Chu VARCHAR(255) NULL DEFAULT NULL,
    Trang_Thai ENUM('active','inactive') NOT NULL DEFAULT 'active',
    Ngay_Tao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Ngay_Cap_Nhat DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_Phong),
    UNIQUE KEY uk_phong_hotel_number (Ma_Khach_San, So_Phong),
    KEY idx_phong_hotel_type_status (Ma_Khach_San, Ma_Loai_Phong, Trang_Thai_Phong, Trang_Thai),
    KEY idx_phong_loaiphong (Ma_Loai_Phong),
    CONSTRAINT fk_phong_khachsan FOREIGN KEY (Ma_Khach_San) REFERENCES KHACHSAN (Ma_Khach_San) ON DELETE CASCADE,
    CONSTRAINT fk_phong_loaiphong FOREIGN KEY (Ma_Loai_Phong) REFERENCES LOAI_PHONG (Ma_Loai_Phong) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. PHAN_PHONG_LUUTRU: 1:N physical room assignment & mid-stay room transfer log
CREATE TABLE IF NOT EXISTS PHAN_PHONG_LUUTRU (
    Ma_Phan_Phong INT(11) NOT NULL AUTO_INCREMENT,
    Ma_Dat_Phong INT(11) NOT NULL,
    Ma_Dat_Phong_Phong INT(11) NOT NULL,
    Ma_Phong INT(11) NOT NULL,
    Ma_Phong_Truoc INT(11) NULL DEFAULT NULL,
    Trang_Thai ENUM('dang_gan','dang_o','da_chuyen','da_tra','da_huy') NOT NULL DEFAULT 'dang_o',
    Thoi_Gian_Nhan DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Thoi_Gian_Tra DATETIME NULL DEFAULT NULL,
    Ly_Do_Chuyen VARCHAR(255) NULL DEFAULT NULL,
    Nguoi_Thuc_Hien INT(11) NULL DEFAULT NULL,
    Ngay_Tao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_Phan_Phong),
    KEY idx_ppl_booking (Ma_Dat_Phong, Trang_Thai),
    KEY idx_ppl_dpp (Ma_Dat_Phong_Phong, Trang_Thai),
    KEY idx_ppl_phong_active (Ma_Phong, Trang_Thai),
    KEY idx_ppl_phong_truoc (Ma_Phong_Truoc),
    KEY idx_ppl_nguoi_thuc_hien (Nguoi_Thuc_Hien),
    CONSTRAINT fk_ppl_datphong FOREIGN KEY (Ma_Dat_Phong) REFERENCES DATPHONG (Ma_Dat_Phong) ON DELETE CASCADE,
    CONSTRAINT fk_ppl_dpp FOREIGN KEY (Ma_Dat_Phong_Phong) REFERENCES DATPHONG_PHONG (Ma_Dat_Phong_Phong) ON DELETE CASCADE,
    CONSTRAINT fk_ppl_phong FOREIGN KEY (Ma_Phong) REFERENCES PHONG (Ma_Phong) ON DELETE RESTRICT,
    CONSTRAINT fk_ppl_phong_truoc FOREIGN KEY (Ma_Phong_Truoc) REFERENCES PHONG (Ma_Phong) ON DELETE SET NULL,
    CONSTRAINT fk_ppl_nguoi_thuc_hien FOREIGN KEY (Nguoi_Thuc_Hien) REFERENCES NGUOIDUNG (Ma_Nguoi_Dung) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. PHONG_BAO_TRI_LICH: Date-range maintenance / out-of-order schedules synced by delta with PHONG_TON
CREATE TABLE IF NOT EXISTS PHONG_BAO_TRI_LICH (
    Ma_Khoa_Bao_Tri INT(11) NOT NULL AUTO_INCREMENT,
    Ma_Phong INT(11) NOT NULL,
    Ma_Khach_San INT(11) NOT NULL,
    Ma_Loai_Phong INT(11) NOT NULL,
    Tu_Ngay DATE NOT NULL,
    Den_Ngay DATE NOT NULL,
    Loai_Khoa ENUM('MAINTENANCE','OUT_OF_ORDER') NOT NULL DEFAULT 'MAINTENANCE',
    Ly_Do VARCHAR(255) NOT NULL,
    Trang_Thai ENUM('active','completed','cancelled') NOT NULL DEFAULT 'active',
    Nguoi_Tao INT(11) NULL DEFAULT NULL,
    Ngay_Tao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Ngay_Cap_Nhat DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_Khoa_Bao_Tri),
    KEY idx_pbt_phong_dates (Ma_Phong, Trang_Thai, Tu_Ngay, Den_Ngay),
    KEY idx_pbt_type_dates (Ma_Loai_Phong, Trang_Thai, Tu_Ngay, Den_Ngay),
    KEY idx_pbt_khachsan (Ma_Khach_San, Trang_Thai),
    KEY idx_pbt_nguoi_tao (Nguoi_Tao),
    CONSTRAINT fk_pbt_phong FOREIGN KEY (Ma_Phong) REFERENCES PHONG (Ma_Phong) ON DELETE CASCADE,
    CONSTRAINT fk_pbt_khachsan FOREIGN KEY (Ma_Khach_San) REFERENCES KHACHSAN (Ma_Khach_San) ON DELETE CASCADE,
    CONSTRAINT fk_pbt_loaiphong FOREIGN KEY (Ma_Loai_Phong) REFERENCES LOAI_PHONG (Ma_Loai_Phong) ON DELETE CASCADE,
    CONSTRAINT fk_pbt_nguoi_tao FOREIGN KEY (Nguoi_Tao) REFERENCES NGUOIDUNG (Ma_Nguoi_Dung) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SELECT 'BC173_01_PHYSICAL_ROOMS_OK' AS migration_status;
