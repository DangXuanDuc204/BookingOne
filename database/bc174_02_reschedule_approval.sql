-- ============================================================================
-- BC174 Stage 2A Migration 02: Two-Mode Date-Change & HotelAdmin Approval
--                              Workflow (WR-POST-006 / Nhom9 Section 5.12)
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% ADDITIVE & IDEMPOTENT (ZERO DROP, ZERO historical mutation)
-- Blueprint : evidence/bc174/02_arch_email_resched/BC174_EMAIL_AND_RESCHEDULE_BLUEPRINT.json
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- SECTION 1: Extend CHINHSACH_KHACHSAN with per-hotel reschedule approval mode
--            Default 'require_approval' fulfills Nhom9 5.12 verbatim out of
--            the box while allowing per-hotel toggling to 'instant'.
-- ----------------------------------------------------------------------------

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'chinhsach_khachsan'
  AND LOWER(COLUMN_NAME) = 'che_do_doi_ngay';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE CHINHSACH_KHACHSAN ADD COLUMN Che_Do_Doi_Ngay ENUM(''require_approval'',''instant'') NOT NULL DEFAULT ''require_approval'' COMMENT ''Mode B require_approval (Nhom9 5.12) vs Mode A instant'' AFTER Ty_Le_Hoan_Sau_Han',
    'SELECT ''SKIP: CHINHSACH_KHACHSAN.Che_Do_Doi_Ngay already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'chinhsach_khachsan'
  AND LOWER(COLUMN_NAME) = 'han_xu_ly_doi_ngay_gio';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE CHINHSACH_KHACHSAN ADD COLUMN Han_Xu_Ly_Doi_Ngay_Gio INT(11) NOT NULL DEFAULT 24 COMMENT ''Approval SLA window in hours (1..168, default 24h) before auto-expiry'' AFTER Che_Do_Doi_Ngay',
    'SELECT ''SKIP: CHINHSACH_KHACHSAN.Han_Xu_Ly_Doi_Ngay_Gio already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 2: Create YEU_CAU_DOI_NGAY (37 columns, 4 FKs, 4 explicit indexes)
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS YEU_CAU_DOI_NGAY (
    Ma_Yeu_Cau_Doi_Ngay INT(11) NOT NULL AUTO_INCREMENT,
    Ma_Dat_Phong INT(11) NOT NULL,
    Ma_Khach_San INT(11) NOT NULL,
    Ma_Nguoi_Dung INT(11) NOT NULL,
    Ngay_Nhan_Cu DATE NOT NULL,
    Ngay_Tra_Cu DATE NOT NULL,
    So_Dem_Cu INT(11) NOT NULL,
    Ngay_Nhan_Moi DATE NOT NULL,
    Ngay_Tra_Moi DATE NOT NULL,
    So_Dem_Moi INT(11) NOT NULL,
    Snapshot_Phong_Json MEDIUMTEXT NOT NULL,
    Tien_Phong_Cu DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Tien_Phong_Moi DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Tien_Dich_Vu DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Thue_Phi_Cu DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Thue_Phi_Moi DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Ty_Le_Thue_Phi DECIMAL(5,2) NOT NULL DEFAULT 10.00,
    Giam_Gia_Ma_Cu DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Giam_Gia_Ma_Moi DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Giam_Gia_Diem_Cu DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Giam_Gia_Diem_Moi DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Tong_Tien_Cu DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Tong_Tien_Moi DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Chenh_Lech_Tien DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Da_Thanh_Toan_Luc_Gui DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Con_Thieu_Sau_Doi DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Tra_Du_Sau_Doi DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    Trang_Thai ENUM('cho_duyet','da_duyet','tu_choi','khach_huy','het_han') NOT NULL DEFAULT 'cho_duyet',
    Han_Xu_Ly DATETIME NOT NULL,
    Ly_Do_Khach TEXT NULL DEFAULT NULL,
    Ly_Do_Xu_Ly TEXT NULL DEFAULT NULL,
    Ma_Nguoi_Xu_Ly INT(11) NULL DEFAULT NULL,
    Vai_Tro_Xu_Ly VARCHAR(30) NULL DEFAULT NULL,
    Da_Ap_Dung_Chenh_Lech TINYINT(1) NOT NULL DEFAULT 0,
    Ngay_Xu_Ly DATETIME NULL DEFAULT NULL,
    Ngay_Tao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Ngay_Cap_Nhat DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_Yeu_Cau_Doi_Ngay),
    KEY idx_ycdn_dp_status (Ma_Dat_Phong, Trang_Thai),
    KEY idx_ycdn_ks_status (Ma_Khach_San, Trang_Thai, Ngay_Tao),
    KEY idx_ycdn_user_status (Ma_Nguoi_Dung, Trang_Thai, Ngay_Tao),
    KEY idx_ycdn_expiry (Trang_Thai, Han_Xu_Ly),
    CONSTRAINT fk_ycdn_datphong FOREIGN KEY (Ma_Dat_Phong) REFERENCES DATPHONG (Ma_Dat_Phong) ON DELETE CASCADE,
    CONSTRAINT fk_ycdn_khachsan FOREIGN KEY (Ma_Khach_San) REFERENCES KHACHSAN (Ma_Khach_San) ON DELETE CASCADE,
    CONSTRAINT fk_ycdn_nguoidung FOREIGN KEY (Ma_Nguoi_Dung) REFERENCES NGUOIDUNG (Ma_Nguoi_Dung) ON DELETE CASCADE,
    CONSTRAINT fk_ycdn_processor FOREIGN KEY (Ma_Nguoi_Xu_Ly) REFERENCES NGUOIDUNG (Ma_Nguoi_Dung) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ANALYZE TABLE CHINHSACH_KHACHSAN, YEU_CAU_DOI_NGAY;

SELECT 'BC174_02_RESCHEDULE_APPROVAL_OK' AS migration_status;
