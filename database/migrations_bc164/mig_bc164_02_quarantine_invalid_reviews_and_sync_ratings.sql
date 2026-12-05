-- ============================================================================
-- BC164 Migration 02: Quarantine Invalid Public Reviews (DANHGIA #1/#2)
--                     & Reconcile Public Hotel Rating Caches (KHACHSAN #1..#4)
-- File      : mig_bc164_02_quarantine_invalid_reviews_and_sync_ratings.sql
-- Target DB : ql_datphongkhachsan (Official Main Stack ONLY)
-- Author    : Agent 04 (review-catalog-honesty) — Deployed by Lead in Phase I
-- Rollback  : rollback_bc164_02_quarantine_invalid_reviews_and_sync_ratings.sql
--
-- Scope & Safety Guarantees:
--   1. Pure DML (0 DDL / 0 schema alteration to DANHGIA or KHACHSAN):
--      Uses existing DANHGIA.Trang_Thai ENUM('active','hidden') -> 'hidden'.
--   2. NEVER deletes DANHGIA #1 or #2; preserves all historical fields verbatim.
--      - DANHGIA #1: KS #1 (Saigon Central Hotel), DP #1 (BK001) = 'da_huy'
--      - DANHGIA #2: KS #4 (Danang Beach Resort),  DP #2 (BK002) = 'da_xac_nhan'
--        (never checked out / not 'da_tra_phong'; review dated 2026-05-07 before
--         scheduled stay 2026-05-20..2026-05-22)
--   3. Records structured quarantine audit trail in LICH_SU_PHAN_LOAI_DU_LIEU
--      (Loai_Doi_Tuong = 'danhgia', Ma_Doi_Tuong IN (1, 2), Ly_Do LIKE '[BC164-02]%').
--   4. Reconciles KHACHSAN.Diem_Danh_Gia = 0.0 and So_Luong_Danh_Gia = 0 on
--      KS #1 and KS #4 (preserving Ngay_Cap_Nhat) so ALL 4 public hotels
--      (KS #1..#4) honestly show 0.0 / 0 ('Chưa có đánh giá sau lưu trú').
--   5. NEVER alters DATPHONG (#1, #2 or any protected order), THANHTOAN,
--      118 hidden-hotel sample reviews (#101..#218 on KS #5..#50), DOITAC #39,
--      or the 5 pending hotels (#174/#183/#184/#187/#190).
--   6. 100% idempotent (Run 2 affects 0 rows) and 100% reversible via
--      rollback_bc164_02_quarantine_invalid_reviews_and_sync_ratings.sql.
--      Wrap execution in START TRANSACTION ... COMMIT (or ROLLBACK for dry-run).
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- STEP 1: Log quarantine audit entries in LICH_SU_PHAN_LOAI_DU_LIEU
--         BEFORE mutating DANHGIA.Trang_Thai (ensures 100% idempotency)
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
    'danhgia' AS Loai_Doi_Tuong,
    dg.Ma_Danh_Gia AS Ma_Doi_Tuong,
    'legacy_seed_review' AS Nguon_Cu,
    'quarantined_invalid_review' AS Nguon_Moi,
    'internal_thesis' AS Moi_Truong_Cu,
    'quarantined' AS Moi_Truong_Moi,
    dg.Trang_Thai AS Trang_Thai_Cu,
    'hidden' AS Trang_Thai_Moi,
    CONCAT(
        '[BC164-02] Cách ly đánh giá #', dg.Ma_Danh_Gia,
        ' chưa đủ điều kiện sau lưu trú: đơn DP #', dp.Ma_Dat_Phong,
        ' (', COALESCE(dp.Ma_Don_Dat_Phong, ''), ') đang ở trạng thái ',
        CASE dp.Trang_Thai_Dat_Phong
            WHEN 'da_huy' THEN 'Đã hủy'
            WHEN 'da_xac_nhan' THEN 'Đã xác nhận (chưa trả phòng)'
            WHEN 'cho_xac_nhan' THEN 'Chờ xác nhận'
            WHEN 'da_nhan_phong' THEN 'Đang lưu trú (chưa trả phòng)'
            WHEN 'khong_den' THEN 'Khách không đến'
            ELSE 'Chưa hoàn tất lưu trú'
        END,
        ' (yêu cầu đã hoàn tất trả phòng) — bảo toàn nguyên bản ghi lịch sử'
    ) AS Ly_Do,
    NULL AS Nguoi_Thuc_Hien,
    NOW() AS Ngay_Thuc_Hien
FROM DANHGIA dg
JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
JOIN KHACHSAN k  ON k.Ma_Khach_San  = dg.Ma_Khach_San
WHERE dg.Ma_Danh_Gia IN (1, 2)
  AND dg.Trang_Thai = 'active'
  AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
  AND dp.Trang_Thai_Dat_Phong <> 'da_tra_phong'
  AND NOT EXISTS (
      SELECT 1
      FROM LICH_SU_PHAN_LOAI_DU_LIEU l
      WHERE l.Loai_Doi_Tuong = 'danhgia'
        AND l.Ma_Doi_Tuong = dg.Ma_Danh_Gia
        AND l.Ly_Do LIKE '[BC164-02]%'
  );

-- ----------------------------------------------------------------------------
-- STEP 2: Quarantine invalid public reviews DANHGIA #1 & #2 (preserve rows!)
--         Uses existing ENUM value 'hidden' so ZERO invalid reviews remain active.
-- ----------------------------------------------------------------------------
UPDATE DANHGIA dg
JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
JOIN KHACHSAN k  ON k.Ma_Khach_San  = dg.Ma_Khach_San
SET dg.Trang_Thai = 'hidden'
WHERE dg.Ma_Danh_Gia IN (1, 2)
  AND dg.Trang_Thai = 'active'
  AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
  AND dp.Trang_Thai_Dat_Phong <> 'da_tra_phong';

-- ----------------------------------------------------------------------------
-- STEP 3: Reconcile KHACHSAN.Diem_Danh_Gia & So_Luong_Danh_Gia on public hotels
--         KS #1..#4 strictly from active, post-stay eligible DANHGIA records.
--         Result: KS #1..#4 all reconcile honestly to 0.0 / 0.
-- ----------------------------------------------------------------------------
UPDATE KHACHSAN k
SET
    k.Diem_Danh_Gia = COALESCE((
        SELECT ROUND(AVG(dg.So_Diem), 1)
        FROM DANHGIA dg
        LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
        WHERE dg.Ma_Khach_San = k.Ma_Khach_San
          AND dg.Trang_Thai = 'active'
          AND (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
    ), 0.0),
    k.So_Luong_Danh_Gia = (
        SELECT COUNT(*)
        FROM DANHGIA dg
        LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
        WHERE dg.Ma_Khach_San = k.Ma_Khach_San
          AND dg.Trang_Thai = 'active'
          AND (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
    ),
    k.Ngay_Cap_Nhat = k.Ngay_Cap_Nhat
WHERE k.Ma_Khach_San IN (1, 2, 3, 4)
  AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
  AND (
      COALESCE(k.Diem_Danh_Gia, 0.0) <> COALESCE((
          SELECT ROUND(AVG(dg2.So_Diem), 1)
          FROM DANHGIA dg2
          LEFT JOIN DATPHONG dp2 ON dp2.Ma_Dat_Phong = dg2.Ma_Dat_Phong
          WHERE dg2.Ma_Khach_San = k.Ma_Khach_San
            AND dg2.Trang_Thai = 'active'
            AND (dg2.Ma_Dat_Phong IS NULL OR dp2.Trang_Thai_Dat_Phong = 'da_tra_phong')
      ), 0.0)
      OR COALESCE(k.So_Luong_Danh_Gia, 0) <> (
          SELECT COUNT(*)
          FROM DANHGIA dg3
          LEFT JOIN DATPHONG dp3 ON dp3.Ma_Dat_Phong = dg3.Ma_Dat_Phong
          WHERE dg3.Ma_Khach_San = k.Ma_Khach_San
            AND dg3.Trang_Thai = 'active'
            AND (dg3.Ma_Dat_Phong IS NULL OR dp3.Trang_Thai_Dat_Phong = 'da_tra_phong')
      )
  );
