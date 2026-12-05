-- ============================================================================
-- BC164 Rollback 02: Exact Reversible Rollback for mig_bc164_02
-- File      : rollback_bc164_02_quarantine_invalid_reviews_and_sync_ratings.sql
-- Target DB : ql_datphongkhachsan (Official Main Stack ONLY)
-- Author    : Agent 04 (review-catalog-honesty)
--
-- Restores exact pre-BC164 baseline state:
--   1. Restores DANHGIA #1 & #2 Trang_Thai back from 'hidden' to 'active'
--      (only rows logged with [BC164-02] audit trail or still in hidden state).
--   2. Reconciles KHACHSAN #1 & #4 rating caches back to exact baseline
--      (Diem_Danh_Gia = 5.0, So_Luong_Danh_Gia = 1; preserving Ngay_Cap_Nhat).
--   3. Removes ONLY the 2 '[BC164-02]%' audit rows in LICH_SU_PHAN_LOAI_DU_LIEU.
--   4. 100% idempotent (Run 2 affects 0 rows).
--      Wrap execution in START TRANSACTION ... COMMIT (or ROLLBACK for dry-run).
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- STEP 1: Restore DANHGIA #1 & #2 Trang_Thai -> 'active'
-- ----------------------------------------------------------------------------
UPDATE DANHGIA
SET Trang_Thai = 'active'
WHERE Ma_Danh_Gia IN (1, 2)
  AND Trang_Thai = 'hidden';

-- ----------------------------------------------------------------------------
-- STEP 2: Restore KHACHSAN #1 & #4 rating caches to pre-BC164 baseline
--         (computed directly from active DANHGIA rows = 5.0 / 1)
-- ----------------------------------------------------------------------------
UPDATE KHACHSAN k
SET
    k.Diem_Danh_Gia = COALESCE((
        SELECT ROUND(AVG(dg.So_Diem), 1)
        FROM DANHGIA dg
        WHERE dg.Ma_Khach_San = k.Ma_Khach_San
          AND dg.Trang_Thai = 'active'
    ), 0.0),
    k.So_Luong_Danh_Gia = (
        SELECT COUNT(*)
        FROM DANHGIA dg
        WHERE dg.Ma_Khach_San = k.Ma_Khach_San
          AND dg.Trang_Thai = 'active'
    ),
    k.Ngay_Cap_Nhat = k.Ngay_Cap_Nhat
WHERE k.Ma_Khach_San IN (1, 4)
  AND (
      COALESCE(k.Diem_Danh_Gia, 0.0) <> COALESCE((
          SELECT ROUND(AVG(dg2.So_Diem), 1)
          FROM DANHGIA dg2
          WHERE dg2.Ma_Khach_San = k.Ma_Khach_San
            AND dg2.Trang_Thai = 'active'
      ), 0.0)
      OR COALESCE(k.So_Luong_Danh_Gia, 0) <> (
          SELECT COUNT(*)
          FROM DANHGIA dg3
          WHERE dg3.Ma_Khach_San = k.Ma_Khach_San
            AND dg3.Trang_Thai = 'active'
      )
  );

-- ----------------------------------------------------------------------------
-- STEP 3: Remove ONLY [BC164-02] quarantine audit entries
-- ----------------------------------------------------------------------------
DELETE FROM LICH_SU_PHAN_LOAI_DU_LIEU
WHERE Loai_Doi_Tuong = 'danhgia'
  AND Ma_Doi_Tuong IN (1, 2)
  AND Ly_Do LIKE '[BC164-02]%';
