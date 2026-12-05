-- ============================================================================
-- BC163 Phase I Rollback 01: Exact Reversible Rollback for mig_bc163_01
-- File: rollback_bc163_01_data_classification_and_safe_cleanup.sql
-- Target DB: ql_datphongkhachsan (Official Main Database ONLY)
-- Author: Agent 01 (data-cleanup-architect)
--
-- Reverts EVERY change performed by mig_bc163_01 bit-for-bit:
--   1. Restores 4 PASSWORD_RESET_RATE_LIMIT rows (Ma_RL 28..31).
--   2. Restores 18 LICH_SU_TON_PHONG rows (Ma_Lich_Su_Ton 40..57).
--   3. Reverts ONLY THANHTOAN (116 rows) and DATPHONG (116 rows) tagged by
--      mig_bc163_01 back to Moi_Truong_Du_Lieu = NULL, Nguon_Du_Lieu_Giao_Dich = NULL.
--   4. Removes ONLY [BC163-01] audit entries from LICH_SU_PHAN_LOAI_DU_LIEU.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- STEP 1: Restore 4 PASSWORD_RESET_RATE_LIMIT rows (Ma_RL 28..31)
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO PASSWORD_RESET_RATE_LIMIT (Ma_RL, Ip_Hash, Created_At) VALUES
(28, 'eff8e7ca506627fe15dda5e0e512fcaad70b6d520f37cc76597fdb4f2d83a1a3', '2026-11-21 20:30:37'),
(29, 'eff8e7ca506627fe15dda5e0e512fcaad70b6d520f37cc76597fdb4f2d83a1a3', '2026-11-21 20:32:36'),
(30, 'eff8e7ca506627fe15dda5e0e512fcaad70b6d520f37cc76597fdb4f2d83a1a3', '2026-11-21 20:34:52'),
(31, 'eff8e7ca506627fe15dda5e0e512fcaad70b6d520f37cc76597fdb4f2d83a1a3', '2026-11-21 20:37:50');

-- ----------------------------------------------------------------------------
-- STEP 2: Restore 18 LICH_SU_TON_PHONG rows (Ma_Lich_Su_Ton 40..57)
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO LICH_SU_TON_PHONG (
    Ma_Lich_Su_Ton, Ma_Loai_Phong, Ngay_Luu_Tru,
    Tong_So_Phong_Truoc, Tong_So_Phong_Sau,
    So_Phong_Trong_Truoc, So_Phong_Trong_Sau,
    Dung_Ban_Sau, Nguon_Cap_Nhat, Nguoi_Thuc_Hien,
    Vai_Tro_Thuc_Hien, Ghi_Chu, Thoi_Diem_Thay_Doi
) VALUES
(40, 514, '2027-01-21', NULL, 5, NULL, 5, 0, 'admin_manual', 952, 'hotel_admin', 'open_sell', '2026-11-22 10:24:03'),
(41, 514, '2027-01-22', NULL, 5, NULL, 5, 0, 'admin_manual', 952, 'hotel_admin', 'open_sell', '2026-11-22 10:24:03'),
(42, 515, '2026-11-22', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(43, 515, '2026-11-23', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(44, 515, '2026-11-24', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(45, 515, '2026-11-25', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(46, 515, '2026-11-26', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(47, 515, '2026-11-27', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(48, 515, '2026-11-28', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(49, 515, '2026-11-29', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(50, 515, '2026-11-30', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(51, 515, '2026-12-01', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(52, 515, '2026-12-02', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(53, 515, '2026-12-03', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(54, 515, '2026-12-04', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(55, 515, '2026-12-05', NULL, 5, NULL, 5, 0, 'admin_manual', 953, 'hotel_admin', 'open_sell', '2026-11-22 10:25:48'),
(56, 516, '2027-01-21', NULL, 5, NULL, 5, 0, 'admin_manual', 955, 'hotel_admin', 'open_sell', '2026-11-22 10:54:50'),
(57, 516, '2027-01-22', NULL, 5, NULL, 5, 0, 'admin_manual', 955, 'hotel_admin', 'open_sell', '2026-11-22 10:54:50');

-- ----------------------------------------------------------------------------
-- STEP 3: Revert ONLY THANHTOAN (116 rows) & DATPHONG (116 rows) tagged by [BC163-01]
-- ----------------------------------------------------------------------------
UPDATE THANHTOAN tt
JOIN LICH_SU_PHAN_LOAI_DU_LIEU l
  ON l.Loai_Doi_Tuong = 'thanhtoan'
 AND l.Ma_Doi_Tuong = tt.Ma_Thanh_Toan
 AND l.Ly_Do LIKE '[BC163-01]%'
SET
    tt.Moi_Truong_Du_Lieu = l.Moi_Truong_Cu,
    tt.Nguon_Du_Lieu_Giao_Dich = l.Nguon_Cu
WHERE tt.Moi_Truong_Du_Lieu = 'historical_demo'
  AND tt.Nguon_Du_Lieu_Giao_Dich IN ('seed_r73_demo', 'seed_hidden_hotel');

UPDATE DATPHONG dp
JOIN LICH_SU_PHAN_LOAI_DU_LIEU l
  ON l.Loai_Doi_Tuong = 'datphong'
 AND l.Ma_Doi_Tuong = dp.Ma_Dat_Phong
 AND l.Ly_Do LIKE '[BC163-01]%'
SET
    dp.Moi_Truong_Du_Lieu = l.Moi_Truong_Cu,
    dp.Nguon_Du_Lieu_Giao_Dich = l.Nguon_Cu,
    dp.Ngay_Cap_Nhat = dp.Ngay_Cap_Nhat
WHERE dp.Moi_Truong_Du_Lieu = 'historical_demo'
  AND dp.Nguon_Du_Lieu_Giao_Dich IN ('seed_r73_demo', 'seed_hidden_hotel');

-- ----------------------------------------------------------------------------
-- STEP 4: Remove ONLY [BC163-01] audit entries from LICH_SU_PHAN_LOAI_DU_LIEU
-- ----------------------------------------------------------------------------
DELETE FROM LICH_SU_PHAN_LOAI_DU_LIEU
WHERE Ly_Do LIKE '[BC163-01]%';
