-- ============================================================================
-- BC173 Stage 2A Migration 03: Manager PIN (WR-HA-002), Estimated Geo Flags,
--                              Promotions/Auto-Apply (WR-BOOK-007/WR-ADM-012),
--                              Refund Proofs (WR-ADM-009) & VNPAY Traceability
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% ADDITIVE & IDEMPOTENT (ZERO DROP, ZERO commercial distortion)
-- ============================================================================

SET NAMES utf8mb4;

-- ============================================================================
-- SECTION 1: KHACHSAN — HOTEL MANAGER PIN (WR-HA-002, Nhom9 Table 27 R15-R18)
-- ============================================================================

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(COLUMN_NAME) = 'ma_pin_quan_ly_hash';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHACHSAN ADD COLUMN Ma_PIN_Quan_Ly_Hash VARCHAR(255) NULL DEFAULT NULL AFTER An_Danh_Muc_Chinh',
    'SELECT ''SKIP: KHACHSAN.Ma_PIN_Quan_Ly_Hash already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(COLUMN_NAME) = 'ma_pin_quan_ly_salt';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHACHSAN ADD COLUMN Ma_PIN_Quan_Ly_Salt VARCHAR(128) NULL DEFAULT NULL AFTER Ma_PIN_Quan_Ly_Hash',
    'SELECT ''SKIP: KHACHSAN.Ma_PIN_Quan_Ly_Salt already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(COLUMN_NAME) = 'yeu_cau_pin_quan_ly';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHACHSAN ADD COLUMN Yeu_Cau_PIN_Quan_Ly TINYINT(1) NOT NULL DEFAULT 0 AFTER Ma_PIN_Quan_Ly_Salt',
    'SELECT ''SKIP: KHACHSAN.Yeu_Cau_PIN_Quan_Ly already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(COLUMN_NAME) = 'ngay_cap_nhat_pin';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHACHSAN ADD COLUMN Ngay_Cap_Nhat_PIN DATETIME NULL DEFAULT NULL AFTER Yeu_Cau_PIN_Quan_Ly',
    'SELECT ''SKIP: KHACHSAN.Ngay_Cap_Nhat_PIN already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- SECTION 2: KHACHSAN — ESTIMATED COORDINATE PRECISION FLAGS (PRIORITY 6)
-- ============================================================================

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(COLUMN_NAME) = 'toa_do_uoc_luong';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHACHSAN ADD COLUMN Toa_Do_Uoc_Luong TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = Toa do uoc luong theo tam tinh (khong dung do khoang cach chinh xac)'' AFTER Kinh_Do',
    'SELECT ''SKIP: KHACHSAN.Toa_Do_Uoc_Luong already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(COLUMN_NAME) = 'muc_do_chinh_xac_toa_do';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHACHSAN ADD COLUMN Muc_Do_Chinh_Xac_Toa_Do ENUM(''chinh_xac'',''quan_huyen'',''tinh_thanh'',''chua_xac_minh'') NOT NULL DEFAULT ''chua_xac_minh'' AFTER Toa_Do_Uoc_Luong',
    'SELECT ''SKIP: KHACHSAN.Muc_Do_Chinh_Xac_Toa_Do already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(INDEX_NAME) = 'idx_ks_public_coord';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_ks_public_coord ON KHACHSAN (An_Danh_Muc_Chinh, Trang_Thai, Toa_Do_Uoc_Luong)',
    'SELECT ''SKIP: idx_ks_public_coord already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Flag ONLY the exact 54 verified province-centroid BC81.1 reference hotels
-- (38 in 11 duplicate clusters + 16 singleton MuongThanh BC81.1 province centroids)
UPDATE KHACHSAN
SET Toa_Do_Uoc_Luong = 1,
    Muc_Do_Chinh_Xac_Toa_Do = 'tinh_thanh'
WHERE Ma_Khach_San IN (
    227,228,229,230,231,232,233,234,235,236,237,238,
    240,241,242,243,244,245,246,247,248,249,250,252,
    254,255,256,257,258,259,260,261,262,263,264,265,
    266,267,268,269,270,271,272,273,274,275,276,278,
    279,280,281,282,283,284
)
  AND Trang_Thai = 'reference'
  AND An_Danh_Muc_Chinh = 0
  AND Nguon_Du_Lieu = 'MuongThanh Official (BC81.1)'
  AND (Toa_Do_Uoc_Luong <> 1 OR Muc_Do_Chinh_Xac_Toa_Do <> 'tinh_thanh');

-- Flag active thesis hotels #1..#4 whose Nguon_Du_Lieu states district/area reference coordinates
UPDATE KHACHSAN
SET Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'quan_huyen'
WHERE Ma_Khach_San IN (1, 2, 3, 4)
  AND Trang_Thai = 'active'
  AND An_Danh_Muc_Chinh = 0
  AND (Toa_Do_Uoc_Luong <> 0 OR Muc_Do_Chinh_Xac_Toa_Do <> 'quan_huyen');

-- ============================================================================
-- SECTION 3: KHUYENMAI & MA_GIAM_GIA — PROMO SCOPE & AUTO-APPLY (WR-ADM-012 / WR-BOOK-007)
-- ============================================================================

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khuyenmai' AND LOWER(COLUMN_NAME) = 'pham_vi_ap_dung';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHUYENMAI ADD COLUMN Pham_Vi_Ap_Dung VARCHAR(30) NOT NULL DEFAULT ''toan_he_thong'' AFTER Trang_Thai',
    'SELECT ''SKIP: KHUYENMAI.Pham_Vi_Ap_Dung already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khuyenmai' AND LOWER(COLUMN_NAME) = 'pham_vi_ngay';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHUYENMAI ADD COLUMN Pham_Vi_Ngay ENUM(''booking_date'',''check_in'') NOT NULL DEFAULT ''booking_date'' AFTER Pham_Vi_Ap_Dung',
    'SELECT ''SKIP: KHUYENMAI.Pham_Vi_Ngay already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khuyenmai' AND LOWER(COLUMN_NAME) = 'ma_khach_san';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHUYENMAI ADD COLUMN Ma_Khach_San INT(11) NULL DEFAULT NULL AFTER Pham_Vi_Ngay',
    'SELECT ''SKIP: KHUYENMAI.Ma_Khach_San already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khuyenmai' AND LOWER(COLUMN_NAME) = 'loai_giam_gia';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHUYENMAI ADD COLUMN Loai_Giam_Gia VARCHAR(30) NOT NULL DEFAULT ''percent'' AFTER Ma_Khach_San',
    'SELECT ''SKIP: KHUYENMAI.Loai_Giam_Gia already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khuyenmai' AND LOWER(COLUMN_NAME) = 'gia_tri_giam';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHUYENMAI ADD COLUMN Gia_Tri_Giam DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER Loai_Giam_Gia',
    'SELECT ''SKIP: KHUYENMAI.Gia_Tri_Giam already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khuyenmai' AND LOWER(COLUMN_NAME) = 'gia_tri_don_toi_thieu';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHUYENMAI ADD COLUMN Gia_Tri_Don_Toi_Thieu DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER Gia_Tri_Giam',
    'SELECT ''SKIP: KHUYENMAI.Gia_Tri_Don_Toi_Thieu already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khuyenmai' AND LOWER(COLUMN_NAME) = 'tu_dong_ap_dung';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHUYENMAI ADD COLUMN Tu_Dong_Ap_Dung TINYINT(1) NOT NULL DEFAULT 0 AFTER Gia_Tri_Don_Toi_Thieu',
    'SELECT ''SKIP: KHUYENMAI.Tu_Dong_Ap_Dung already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khuyenmai' AND LOWER(INDEX_NAME) = 'idx_km_khachsan';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_km_khachsan ON KHUYENMAI (Ma_Khach_San)',
    'SELECT ''SKIP: idx_km_khachsan already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @fk_exists
FROM information_schema.TABLE_CONSTRAINTS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'khuyenmai'
  AND CONSTRAINT_TYPE = 'FOREIGN KEY'
  AND LOWER(CONSTRAINT_NAME) = 'fk_km_khachsan';
SET @sql = IF(@fk_exists = 0,
    'ALTER TABLE KHUYENMAI ADD CONSTRAINT fk_km_khachsan FOREIGN KEY (Ma_Khach_San) REFERENCES KHACHSAN (Ma_Khach_San) ON DELETE SET NULL',
    'SELECT ''SKIP: fk_km_khachsan already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- MA_GIAM_GIA additive columns (WR-BOOK-007)
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'ma_giam_gia' AND LOWER(COLUMN_NAME) = 'tu_dong_ap_dung';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE MA_GIAM_GIA ADD COLUMN Tu_Dong_Ap_Dung TINYINT(1) NOT NULL DEFAULT 0 AFTER Trang_Thai',
    'SELECT ''SKIP: MA_GIAM_GIA.Tu_Dong_Ap_Dung already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'ma_giam_gia' AND LOWER(COLUMN_NAME) = 'pham_vi_ap_dung';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE MA_GIAM_GIA ADD COLUMN Pham_Vi_Ap_Dung VARCHAR(30) NOT NULL DEFAULT ''booking_date'' AFTER Tu_Dong_Ap_Dung',
    'SELECT ''SKIP: MA_GIAM_GIA.Pham_Vi_Ap_Dung already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'ma_giam_gia' AND LOWER(INDEX_NAME) = 'idx_mgg_auto_active';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_mgg_auto_active ON MA_GIAM_GIA (Trang_Thai, Tu_Dong_Ap_Dung, Ma_Khach_San)',
    'SELECT ''SKIP: idx_mgg_auto_active already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- SECTION 4: HOANTIEN — REFUND PROOF VOUCHER & TRACEABILITY (WR-ADM-009)
-- ============================================================================

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'hoantien' AND LOWER(COLUMN_NAME) = 'anh_chung_tu';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE HOANTIEN ADD COLUMN Anh_Chung_Tu VARCHAR(255) NULL DEFAULT NULL AFTER Ma_Tham_Chieu_Hoan_Tien',
    'SELECT ''SKIP: HOANTIEN.Anh_Chung_Tu already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'hoantien' AND LOWER(COLUMN_NAME) = 'anh_chung_tu_sha256';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE HOANTIEN ADD COLUMN Anh_Chung_Tu_Sha256 CHAR(64) NULL DEFAULT NULL AFTER Anh_Chung_Tu',
    'SELECT ''SKIP: HOANTIEN.Anh_Chung_Tu_Sha256 already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'hoantien' AND LOWER(COLUMN_NAME) = 'ma_giao_dich_hoan';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE HOANTIEN ADD COLUMN Ma_Giao_Dich_Hoan VARCHAR(100) NULL DEFAULT NULL AFTER Anh_Chung_Tu_Sha256',
    'SELECT ''SKIP: HOANTIEN.Ma_Giao_Dich_Hoan already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- SECTION 5: THANHTOAN — VNPAY TRACEABILITY (Vnp_Transaction_No, Vnp_Pay_Date)
-- ============================================================================

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'thanhtoan' AND LOWER(COLUMN_NAME) = 'vnp_transaction_no';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE THANHTOAN ADD COLUMN Vnp_Transaction_No VARCHAR(64) NULL DEFAULT NULL AFTER Vnp_Create_Date',
    'SELECT ''SKIP: THANHTOAN.Vnp_Transaction_No already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'thanhtoan' AND LOWER(COLUMN_NAME) = 'vnp_pay_date';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE THANHTOAN ADD COLUMN Vnp_Pay_Date CHAR(14) NULL DEFAULT NULL AFTER Vnp_Transaction_No',
    'SELECT ''SKIP: THANHTOAN.Vnp_Pay_Date already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'thanhtoan' AND LOWER(INDEX_NAME) = 'idx_tt_vnp_txn_no';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_tt_vnp_txn_no ON THANHTOAN (Vnp_Transaction_No)',
    'SELECT ''SKIP: idx_tt_vnp_txn_no already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================================
-- SECTION 6: REFRESH OPTIMIZER STATISTICS
-- ============================================================================

ANALYZE TABLE PHONG, PHAN_PHONG_LUUTRU, PHONG_BAO_TRI_LICH, LICH_SU_DIEM_THUONG, CAU_HINH_HANG_THANH_VIEN, KHACHSAN, NGUOIDUNG, KHUYENMAI, MA_GIAM_GIA, HOANTIEN, THANHTOAN;

SELECT 'BC173_03_PARTIAL_CLOSURES_AND_GEO_OK' AS migration_status;
