-- ============================================================================
-- BC163 Phase I Migration 01: Historical Sample Provenance Tagging & Safe Zero-FK Cleanup
-- File: mig_bc163_01_data_classification_and_safe_cleanup.sql
-- Target DB: ql_datphongkhachsan (Official Main Database ONLY)
-- Author: Agent 01 (data-cleanup-architect)
--
-- Scope & Safety Guarantees:
--   1. Explicitly tags untagged (NULL) historical sample records in DATPHONG (116 rows:
--      115 R73-DEMO orders #101..#215 + 1 hidden KS #5 order #5) and THANHTOAN (116 rows)
--      with Moi_Truong_Du_Lieu = 'historical_demo' and Nguon_Du_Lieu_Giao_Dich =
--      'seed_r73_demo' / 'seed_hidden_hotel', logging audit entries in
--      LICH_SU_PHAN_LOAI_DU_LIEU.
--   2. NEVER overwrites any existing non-NULL tags (all staging/Sandbox tags on #423..#465
--      and TX #370..#401 stay 100% untouched).
--   3. NEVER alters protected bookings (#2, #3, #4, #427, #429, #465), protected TX
--      (#374, #375), any financial amounts/statuses/dates, 19 historical refunds
--      (89.660.000 VND, Trang_Thai = 'hoan_tien'), or HOANTIEN = 0.
--   4. NEVER mass-deletes FK-bound hotels (KS #5..#50), room types, orders, TX, reviews,
--      commissions, stock, or photos.
--   5. Cleans ONLY strictly verified Group E zero-FK unneeded test residue outside
--      Agent 04's scope (DICHVU #24/#25 & MA_GIAM_GIA #6..#11 belong to mig_bc163_02):
--        - 18 dangling orphan rows in LICH_SU_TON_PHONG (Ma_Lich_Su_Ton 40..57)
--          referencing deleted test room types (Ma_Loai_Phong 514, 515, 516) and
--          deleted test users (952, 953, 955).
--        - 4 expired Nov 21 test IP rows in PASSWORD_RESET_RATE_LIMIT (Ma_RL 28..31).
--   6. 100% idempotent (Run 2 affects 0 rows) and 100% reversible via
--      rollback_bc163_01_data_classification_and_safe_cleanup.sql.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- STEP 1: Record classification audit entries in LICH_SU_PHAN_LOAI_DU_LIEU
--         BEFORE mutating NULL provenance columns (ensures 100% idempotency)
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
    CASE
        WHEN dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' THEN 'seed_r73_demo'
        ELSE 'seed_hidden_hotel'
    END AS Nguon_Moi,
    dp.Moi_Truong_Du_Lieu AS Moi_Truong_Cu,
    'historical_demo' AS Moi_Truong_Moi,
    dp.Trang_Thai_Xac_Minh_Du_Lieu AS Trang_Thai_Cu,
    dp.Trang_Thai_Xac_Minh_Du_Lieu AS Trang_Thai_Moi,
    '[BC163-01] Gan nhan phan loai kho lich su mau (KS #5..#50 / R73-DEMO), bao toan nguyen trang du lieu tai chinh' AS Ly_Do,
    NULL AS Nguoi_Thuc_Hien,
    NOW() AS Ngay_Thuc_Hien
FROM DATPHONG dp
JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
WHERE dp.Ma_Dat_Phong NOT IN (2, 3, 4, 427, 429, 465)
  AND (
      dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%'
      OR (COALESCE(k.An_Danh_Muc_Chinh, 0) = 1 AND k.Trang_Thai = 'active')
  )
  AND (dp.Moi_Truong_Du_Lieu IS NULL OR TRIM(dp.Moi_Truong_Du_Lieu) = '')
  AND (dp.Nguon_Du_Lieu_Giao_Dich IS NULL OR TRIM(dp.Nguon_Du_Lieu_Giao_Dich) = '')
  AND NOT EXISTS (
      SELECT 1
      FROM LICH_SU_PHAN_LOAI_DU_LIEU l
      WHERE l.Loai_Doi_Tuong = 'datphong'
        AND l.Ma_Doi_Tuong = dp.Ma_Dat_Phong
        AND l.Ly_Do LIKE '[BC163-01]%'
  );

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
    CASE
        WHEN dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' THEN 'seed_r73_demo'
        ELSE 'seed_hidden_hotel'
    END AS Nguon_Moi,
    tt.Moi_Truong_Du_Lieu AS Moi_Truong_Cu,
    'historical_demo' AS Moi_Truong_Moi,
    tt.Trang_Thai_Xac_Minh_Du_Lieu AS Trang_Thai_Cu,
    tt.Trang_Thai_Xac_Minh_Du_Lieu AS Trang_Thai_Moi,
    '[BC163-01] Gan nhan phan loai giao dich lich su mau (KS #5..#50 / R73-DEMO), khong doi so tien hay trang thai' AS Ly_Do,
    NULL AS Nguoi_Thuc_Hien,
    NOW() AS Ngay_Thuc_Hien
FROM THANHTOAN tt
JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
WHERE tt.Ma_Thanh_Toan NOT IN (374, 375)
  AND dp.Ma_Dat_Phong NOT IN (2, 3, 4, 427, 429, 465)
  AND (
      dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%'
      OR (COALESCE(k.An_Danh_Muc_Chinh, 0) = 1 AND k.Trang_Thai = 'active')
  )
  AND (tt.Moi_Truong_Du_Lieu IS NULL OR TRIM(tt.Moi_Truong_Du_Lieu) = '')
  AND (tt.Nguon_Du_Lieu_Giao_Dich IS NULL OR TRIM(tt.Nguon_Du_Lieu_Giao_Dich) = '')
  AND NOT EXISTS (
      SELECT 1
      FROM LICH_SU_PHAN_LOAI_DU_LIEU l
      WHERE l.Loai_Doi_Tuong = 'thanhtoan'
        AND l.Ma_Doi_Tuong = tt.Ma_Thanh_Toan
        AND l.Ly_Do LIKE '[BC163-01]%'
  );

-- ----------------------------------------------------------------------------
-- STEP 2: Explicitly tag untagged (NULL) historical sample bookings (116 rows)
--         (115 R73-DEMO #101..#215 -> seed_r73_demo; 1 hidden KS #5 order #5 -> seed_hidden_hotel)
-- ----------------------------------------------------------------------------
UPDATE DATPHONG dp
JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
SET
    dp.Moi_Truong_Du_Lieu = 'historical_demo',
    dp.Nguon_Du_Lieu_Giao_Dich = CASE
        WHEN dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' THEN 'seed_r73_demo'
        ELSE 'seed_hidden_hotel'
    END,
    dp.Ngay_Cap_Nhat = dp.Ngay_Cap_Nhat
WHERE dp.Ma_Dat_Phong NOT IN (2, 3, 4, 427, 429, 465)
  AND (
      dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%'
      OR (COALESCE(k.An_Danh_Muc_Chinh, 0) = 1 AND k.Trang_Thai = 'active')
  )
  AND (dp.Moi_Truong_Du_Lieu IS NULL OR TRIM(dp.Moi_Truong_Du_Lieu) = '')
  AND (dp.Nguon_Du_Lieu_Giao_Dich IS NULL OR TRIM(dp.Nguon_Du_Lieu_Giao_Dich) = '');

-- ----------------------------------------------------------------------------
-- STEP 3: Explicitly tag untagged (NULL) historical sample payments (116 rows)
--         (Preserves exact So_Tien, Trang_Thai incl. 19 hoan_tien = 89.660.000đ,
--          Ngay_Thanh_Toan, and Trang_Thai_Xac_Minh_Du_Lieu = 'chua_xac_minh')
-- ----------------------------------------------------------------------------
UPDATE THANHTOAN tt
JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
SET
    tt.Moi_Truong_Du_Lieu = 'historical_demo',
    tt.Nguon_Du_Lieu_Giao_Dich = CASE
        WHEN dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' THEN 'seed_r73_demo'
        ELSE 'seed_hidden_hotel'
    END
WHERE tt.Ma_Thanh_Toan NOT IN (374, 375)
  AND dp.Ma_Dat_Phong NOT IN (2, 3, 4, 427, 429, 465)
  AND (
      dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%'
      OR (COALESCE(k.An_Danh_Muc_Chinh, 0) = 1 AND k.Trang_Thai = 'active')
  )
  AND (tt.Moi_Truong_Du_Lieu IS NULL OR TRIM(tt.Moi_Truong_Du_Lieu) = '')
  AND (tt.Nguon_Du_Lieu_Giao_Dich IS NULL OR TRIM(tt.Nguon_Du_Lieu_Giao_Dich) = '');

-- ----------------------------------------------------------------------------
-- STEP 4: Clean strictly verified Group E zero-FK dangling orphan test rows
--         4A: 18 orphan LICH_SU_TON_PHONG rows (Ma_Lich_Su_Ton 40..57) pointing to
--             non-existent deleted test room types (514, 515, 516) & users (952, 953, 955)
-- ----------------------------------------------------------------------------
DELETE l
FROM LICH_SU_TON_PHONG l
LEFT JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = l.Ma_Loai_Phong
WHERE l.Ma_Lich_Su_Ton BETWEEN 40 AND 57
  AND l.Ma_Loai_Phong IN (514, 515, 516)
  AND l.Nguoi_Thuc_Hien IN (952, 953, 955)
  AND lp.Ma_Loai_Phong IS NULL;

-- ----------------------------------------------------------------------------
--         4B: 4 expired test IP rows in PASSWORD_RESET_RATE_LIMIT (Ma_RL 28..31)
--             from 2026-11-21 test run (0 FK impact)
-- ----------------------------------------------------------------------------
DELETE FROM PASSWORD_RESET_RATE_LIMIT
WHERE Ma_RL IN (28, 29, 30, 31)
  AND Ip_Hash = 'eff8e7ca506627fe15dda5e0e512fcaad70b6d520f37cc76597fdb4f2d83a1a3'
  AND Created_At < '2026-11-22 00:00:00';
