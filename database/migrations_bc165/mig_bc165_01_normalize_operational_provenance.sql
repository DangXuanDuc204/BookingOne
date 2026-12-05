-- ============================================================================
-- BC165 Phase I Migration 01: Normalize Legacy NULL Operational Provenance
-- File: mig_bc165_01_normalize_operational_provenance.sql
-- Target DB: ql_datphongkhachsan (Official Main Database ONLY)
-- Author: Agent 01 (bc165-scope-reconciler)
--
-- Pure-DML, 100% Idempotent, 100% Reversible via rollback_bc165_01_normalize_operational_provenance.sql
--
-- Scope & Safety Guarantees:
--   1. Replaces legacy NULL physical provenance on the 4 operational internal_thesis
--      bookings (DATPHONG #1, #2, #3, #4 on public active KS #1..#4) and their 4 linked
--      payment records (THANHTOAN #1, #2, #3, #4) with explicit non-commercial tags:
--        Moi_Truong_Du_Lieu      = 'internal_thesis'
--        Nguon_Du_Lieu_Giao_Dich = 'website_internal'
--   2. Records 8 structured audit entries (4 datphong + 4 thanhtoan) in
--      LICH_SU_PHAN_LOAI_DU_LIEU BEFORE updating so Run 2 affects exactly 0 rows.
--   3. NEVER modifies financial amounts (Tong_Tien, So_Tien), booking/payment statuses,
--      dates/timestamps (preserves DATPHONG.Ngay_Cap_Nhat = Ngay_Cap_Nhat), or commercial
--      verification flags (Trang_Thai_Xac_Minh_Du_Lieu stays 'chua_xac_minh';
--      Ma_Tham_Chieu_Xac_Minh stays NULL).
--   4. NEVER touches Sandbox/staging orders (#423..#465) or TX (#370..#401), historical
--      demo records (46 hidden hotels, 116 historical orders, 118 sample reviews, 19
--      historical refunds = 89.660.000 VND), HOA_HONG_DON, HOANTIEN, or DANHGIA.
--   5. Keeps ALL 6 canonical scopes (operational=14, internal_thesis=4, sandbox=10,
--      historical_demo=116, commercial_verified=0, all=130) and ALL financial totals
--      100% invariant while eliminating all NULL provenance cells in DATPHONG & THANHTOAN.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- STEP 1: Log audit entries for DATPHONG #1..#4 BEFORE mutating NULL tags
-- ----------------------------------------------------------------------------
INSERT INTO LICH_SU_PHAN_LOAI_DU_LIEU (
    Loai_Doi_Tuong,
    Ma_Doi_Tuong,
    Nguon_Cu,
    Nguon_Moi,
    Moi_Truong_Cu,
    Moi_Truong_Moi,
    Trang_Thai_Cu,
    Trang_Thai_Moi,
    Ly_Do,
    Nguoi_Thuc_Hien,
    Ngay_Thuc_Hien
)
SELECT
    'datphong' AS Loai_Doi_Tuong,
    dp.Ma_Dat_Phong AS Ma_Doi_Tuong,
    dp.Nguon_Du_Lieu_Giao_Dich AS Nguon_Cu,
    'website_internal' AS Nguon_Moi,
    dp.Moi_Truong_Du_Lieu AS Moi_Truong_Cu,
    'internal_thesis' AS Moi_Truong_Moi,
    dp.Trang_Thai_Xac_Minh_Du_Lieu AS Trang_Thai_Cu,
    dp.Trang_Thai_Xac_Minh_Du_Lieu AS Trang_Thai_Moi,
    '[BC165-01] Chuẩn hóa nhãn nguồn gốc đơn nội bộ đồ án (từ chưa gắn nhãn sang Nội bộ đồ án / Website nội bộ), giữ nguyên tiền, trạng thái và chưa xác minh thương mại' AS Ly_Do,
    NULL AS Nguoi_Thuc_Hien,
    NOW() AS Ngay_Thuc_Hien
FROM DATPHONG dp
JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
WHERE dp.Ma_Dat_Phong IN (1, 2, 3, 4)
  AND k.Trang_Thai = 'active'
  AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
  AND dp.Ma_Don_Dat_Phong NOT LIKE 'R73-DEMO-%'
  AND COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu, 'chua_xac_minh') = 'chua_xac_minh'
  AND (dp.Moi_Truong_Du_Lieu IS NULL OR TRIM(dp.Moi_Truong_Du_Lieu) = '')
  AND (dp.Nguon_Du_Lieu_Giao_Dich IS NULL OR TRIM(dp.Nguon_Du_Lieu_Giao_Dich) = '')
  AND NOT EXISTS (
      SELECT 1
      FROM LICH_SU_PHAN_LOAI_DU_LIEU l
      WHERE l.Loai_Doi_Tuong = 'datphong'
        AND l.Ma_Doi_Tuong = dp.Ma_Dat_Phong
        AND l.Ly_Do LIKE '[BC165-01]%'
  );

-- ----------------------------------------------------------------------------
-- STEP 2: Log audit entries for THANHTOAN #1..#4 BEFORE mutating NULL tags
-- ----------------------------------------------------------------------------
INSERT INTO LICH_SU_PHAN_LOAI_DU_LIEU (
    Loai_Doi_Tuong,
    Ma_Doi_Tuong,
    Nguon_Cu,
    Nguon_Moi,
    Moi_Truong_Cu,
    Moi_Truong_Moi,
    Trang_Thai_Cu,
    Trang_Thai_Moi,
    Ly_Do,
    Nguoi_Thuc_Hien,
    Ngay_Thuc_Hien
)
SELECT
    'thanhtoan' AS Loai_Doi_Tuong,
    tt.Ma_Thanh_Toan AS Ma_Doi_Tuong,
    tt.Nguon_Du_Lieu_Giao_Dich AS Nguon_Cu,
    'website_internal' AS Nguon_Moi,
    tt.Moi_Truong_Du_Lieu AS Moi_Truong_Cu,
    'internal_thesis' AS Moi_Truong_Moi,
    tt.Trang_Thai_Xac_Minh_Du_Lieu AS Trang_Thai_Cu,
    tt.Trang_Thai_Xac_Minh_Du_Lieu AS Trang_Thai_Moi,
    '[BC165-01] Chuẩn hóa nhãn nguồn gốc giao dịch nội bộ đồ án (từ chưa gắn nhãn sang Nội bộ đồ án / Website nội bộ), giữ nguyên số tiền, trạng thái và chưa xác minh thương mại' AS Ly_Do,
    NULL AS Nguoi_Thuc_Hien,
    NOW() AS Ngay_Thuc_Hien
FROM THANHTOAN tt
JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
WHERE tt.Ma_Thanh_Toan IN (1, 2, 3, 4)
  AND dp.Ma_Dat_Phong IN (1, 2, 3, 4)
  AND k.Trang_Thai = 'active'
  AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
  AND COALESCE(tt.Trang_Thai_Xac_Minh_Du_Lieu, 'chua_xac_minh') = 'chua_xac_minh'
  AND (tt.Moi_Truong_Du_Lieu IS NULL OR TRIM(tt.Moi_Truong_Du_Lieu) = '')
  AND (tt.Nguon_Du_Lieu_Giao_Dich IS NULL OR TRIM(tt.Nguon_Du_Lieu_Giao_Dich) = '')
  AND NOT EXISTS (
      SELECT 1
      FROM LICH_SU_PHAN_LOAI_DU_LIEU l
      WHERE l.Loai_Doi_Tuong = 'thanhtoan'
        AND l.Ma_Doi_Tuong = tt.Ma_Thanh_Toan
        AND l.Ly_Do LIKE '[BC165-01]%'
  );

-- ----------------------------------------------------------------------------
-- STEP 3: Normalize NULL provenance on DATPHONG #1..#4 (preserving Ngay_Cap_Nhat)
-- ----------------------------------------------------------------------------
UPDATE DATPHONG dp
JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
SET
    dp.Moi_Truong_Du_Lieu = 'internal_thesis',
    dp.Nguon_Du_Lieu_Giao_Dich = 'website_internal',
    dp.Ngay_Cap_Nhat = dp.Ngay_Cap_Nhat
WHERE dp.Ma_Dat_Phong IN (1, 2, 3, 4)
  AND k.Trang_Thai = 'active'
  AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
  AND dp.Ma_Don_Dat_Phong NOT LIKE 'R73-DEMO-%'
  AND COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu, 'chua_xac_minh') = 'chua_xac_minh'
  AND (dp.Moi_Truong_Du_Lieu IS NULL OR TRIM(dp.Moi_Truong_Du_Lieu) = '')
  AND (dp.Nguon_Du_Lieu_Giao_Dich IS NULL OR TRIM(dp.Nguon_Du_Lieu_Giao_Dich) = '');

-- ----------------------------------------------------------------------------
-- STEP 4: Normalize NULL provenance on THANHTOAN #1..#4 (preserving all amounts/statuses)
-- ----------------------------------------------------------------------------
UPDATE THANHTOAN tt
JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
SET
    tt.Moi_Truong_Du_Lieu = 'internal_thesis',
    tt.Nguon_Du_Lieu_Giao_Dich = 'website_internal'
WHERE tt.Ma_Thanh_Toan IN (1, 2, 3, 4)
  AND dp.Ma_Dat_Phong IN (1, 2, 3, 4)
  AND k.Trang_Thai = 'active'
  AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
  AND COALESCE(tt.Trang_Thai_Xac_Minh_Du_Lieu, 'chua_xac_minh') = 'chua_xac_minh'
  AND (tt.Moi_Truong_Du_Lieu IS NULL OR TRIM(tt.Moi_Truong_Du_Lieu) = '')
  AND (tt.Nguon_Du_Lieu_Giao_Dich IS NULL OR TRIM(tt.Nguon_Du_Lieu_Giao_Dich) = '');
