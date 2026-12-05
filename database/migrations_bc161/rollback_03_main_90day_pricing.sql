-- =============================================================================
-- BookingOne BC161 — Official Main Rollback 03: Revert 90-Day Internal Pricing Schedule
-- Target DB    : `ql_datphongkhachsan`
-- Reverts      : `mig_03_main_90day_pricing.sql`
-- Idempotent   : YES (safe to re-run; preserves all historical rows and any later manual edits)
--
-- Surgical Safety Guarantees:
--   1. Deletes ONLY `GIA_PHONG` rows on `LP #1..#6` matching the exact `[BC161-MAIN]`
--      audit record in `LICH_SU_GIA_PHONG` (`Nguon_Cap_Nhat='admin_manual'`, `Nguoi_Cap_Nhat=614`,
--      `Ngay_Ap_Dung >= '2026-12-05'`) that have NOT been subsequently overwritten by a newer edit.
--   2. Preserves ALL historical `GIA_PHONG` rows (`2026-05-01` & `2026-11-28`, 142 rows total).
--   3. Deletes ONLY `[BC161-MAIN]` audit rows in `LICH_SU_GIA_PHONG`.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+07:00';
USE `ql_datphongkhachsan`;

START TRANSACTION;

DELETE gp
FROM GIA_PHONG gp
JOIN LICH_SU_GIA_PHONG ls
  ON ls.Ma_Loai_Phong = gp.Ma_Loai_Phong
 AND ls.Ngay_Ap_Dung  = gp.Ngay_Ap_Dung
 AND ls.Ghi_Chu       = '[BC161-MAIN] Thiết lập lịch giá nội bộ 90 ngày từ mức giá nền hợp lệ của hệ thống (chưa phải biểu giá thương mại đối tác xác nhận)'
WHERE gp.Ma_Loai_Phong IN (1, 2, 3, 4, 5, 6)
  AND gp.Nguon_Cap_Nhat = 'admin_manual'
  AND gp.Nguoi_Cap_Nhat = 614
  AND gp.Ngay_Ap_Dung  >= '2026-12-05'
  AND NOT EXISTS (
      SELECT 1
      FROM   LICH_SU_GIA_PHONG ls_newer
      WHERE  ls_newer.Ma_Loai_Phong = gp.Ma_Loai_Phong
        AND  ls_newer.Ngay_Ap_Dung  = gp.Ngay_Ap_Dung
        AND  ls_newer.Ma_Lich_Su    > ls.Ma_Lich_Su
  );

DELETE FROM LICH_SU_GIA_PHONG
WHERE Ma_Loai_Phong IN (1, 2, 3, 4, 5, 6)
  AND Nguoi_Thuc_Hien = 614
  AND Ghi_Chu = '[BC161-MAIN] Thiết lập lịch giá nội bộ 90 ngày từ mức giá nền hợp lệ của hệ thống (chưa phải biểu giá thương mại đối tác xác nhận)';

COMMIT;

-- Post-Rollback Verification Query (Expected: total_gia_phong = 142, bc161_history = 0)
SELECT
    (SELECT COUNT(*) FROM GIA_PHONG) AS total_gia_phong,
    (SELECT COUNT(*) FROM GIA_PHONG WHERE Ma_Loai_Phong IN (1,2,3,4,5,6) AND Ngay_Ap_Dung >= CURDATE()) AS future_public_gia_phong,
    (SELECT COUNT(*) FROM LICH_SU_GIA_PHONG WHERE Ghi_Chu LIKE '[BC161-MAIN]%') AS remaining_bc161_history;
