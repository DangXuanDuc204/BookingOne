-- ============================================================================
-- BC165 Phase I Rollback 01: Exact Bit-for-Bit Rollback for mig_bc165_01
-- File: rollback_bc165_01_normalize_operational_provenance.sql
-- Target DB: ql_datphongkhachsan (Official Main Database ONLY)
-- Author: Agent 01 (bc165-scope-reconciler)
--
-- Pure-DML, 100% Idempotent Rollback:
--   1. Reverts ONLY THANHTOAN #1..#4 rows tagged by [BC165-01] back to their
--      exact prior Moi_Truong_Cu (NULL) & Nguon_Cu (NULL).
--   2. Reverts ONLY DATPHONG #1..#4 rows tagged by [BC165-01] back to their
--      exact prior Moi_Truong_Cu (NULL) & Nguon_Cu (NULL), preserving Ngay_Cap_Nhat.
--   3. Deletes ONLY [BC165-01] audit entries from LICH_SU_PHAN_LOAI_DU_LIEU.
--   4. NEVER touches any [BC163-01], [BC164-02], staging/Sandbox, or historical rows.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- STEP 1: Revert THANHTOAN #1..#4 tagged by [BC165-01]
-- ----------------------------------------------------------------------------
UPDATE THANHTOAN tt
JOIN LICH_SU_PHAN_LOAI_DU_LIEU l
  ON l.Loai_Doi_Tuong = 'thanhtoan'
 AND l.Ma_Doi_Tuong = tt.Ma_Thanh_Toan
 AND l.Ly_Do LIKE '[BC165-01]%'
SET
    tt.Moi_Truong_Du_Lieu = l.Moi_Truong_Cu,
    tt.Nguon_Du_Lieu_Giao_Dich = l.Nguon_Cu
WHERE tt.Ma_Thanh_Toan IN (1, 2, 3, 4)
  AND tt.Moi_Truong_Du_Lieu = 'internal_thesis'
  AND tt.Nguon_Du_Lieu_Giao_Dich = 'website_internal';

-- ----------------------------------------------------------------------------
-- STEP 2: Revert DATPHONG #1..#4 tagged by [BC165-01] (preserving Ngay_Cap_Nhat)
-- ----------------------------------------------------------------------------
UPDATE DATPHONG dp
JOIN LICH_SU_PHAN_LOAI_DU_LIEU l
  ON l.Loai_Doi_Tuong = 'datphong'
 AND l.Ma_Doi_Tuong = dp.Ma_Dat_Phong
 AND l.Ly_Do LIKE '[BC165-01]%'
SET
    dp.Moi_Truong_Du_Lieu = l.Moi_Truong_Cu,
    dp.Nguon_Du_Lieu_Giao_Dich = l.Nguon_Cu,
    dp.Ngay_Cap_Nhat = dp.Ngay_Cap_Nhat
WHERE dp.Ma_Dat_Phong IN (1, 2, 3, 4)
  AND dp.Moi_Truong_Du_Lieu = 'internal_thesis'
  AND dp.Nguon_Du_Lieu_Giao_Dich = 'website_internal';

-- ----------------------------------------------------------------------------
-- STEP 3: Remove ONLY [BC165-01] audit entries from LICH_SU_PHAN_LOAI_DU_LIEU
-- ----------------------------------------------------------------------------
DELETE FROM LICH_SU_PHAN_LOAI_DU_LIEU
WHERE Ly_Do LIKE '[BC165-01]%';
