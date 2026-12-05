-- =============================================================================
-- BookingOne BC162 — Exact Surgical Rollback 02:
--   Revert Rolling 365-Day Future Pricing (GIA_PHONG) & Inventory (PHONG_TON)
-- Target DB    : `ql_datphongkhachsan`
-- Reverts      : `mig_bc162_02_rolling_365d_pricing_and_stock.sql`
-- Idempotent   : YES (safe to re-run; preserves ALL pre-BC162 rows, booked nights,
--                     BC161 90-day rows, and any subsequent manual edits)
--
-- Surgical Safety Guarantees:
--   1. Deletes ONLY `GIA_PHONG` rows tagged `Nguon_Cap_Nhat='rolling_calendar'` +
--      `Nguoi_Cap_Nhat=614` matching the exact `[BC162-ROLLING]` audit log AND having
--      ZERO newer edits in `LICH_SU_GIA_PHONG`.
--   2. Deletes ONLY `LICH_SU_GIA_PHONG` rows created by `mig_bc162_02` (`[BC162-ROLLING]`).
--   3. Deletes ONLY `PHONG_TON` rows tagged `Nguon_Cap_Nhat='rolling_calendar'` +
--      `Nguoi_Cap_Nhat=614` with `So_Phong_Da_Dat=0`, `So_Phong_Giu_Cho=0`,
--      `So_Phong_Da_Xac_Nhan=0` matching the exact `[BC162-ROLLING]` audit log AND
--      having ZERO newer edits in `LICH_SU_TON_PHONG`.
--   4. Deletes ONLY `LICH_SU_TON_PHONG` rows created by `mig_bc162_02` (`[BC162-ROLLING]`).
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+07:00';
USE `ql_datphongkhachsan`;

SET @bc162_actor_uid  = 614;
SET @bc162_source_tag = 'rolling_calendar';
SET @bc162_price_note = '[BC162-ROLLING] Gia hạn cửa sổ lịch giá tương lai 365 ngày từ giá nền hợp lệ của hệ thống (0% phụ thu cuối tuần, không ghi đè ngày đã có)';
SET @bc162_stock_note = '[BC162-ROLLING] Gia hạn cửa sổ lịch tồn phòng tương lai 365 ngày từ LOAI_PHONG.So_Luong_Phong (không ghi đè ngày đã có)';

START TRANSACTION;

-- 1. Surgically remove ONLY unmodified BC162 rolling GIA_PHONG rows
DELETE gp
FROM GIA_PHONG gp
JOIN LICH_SU_GIA_PHONG ls
  ON ls.Ma_Loai_Phong = gp.Ma_Loai_Phong
 AND ls.Ngay_Ap_Dung  = gp.Ngay_Ap_Dung
 AND ls.Nguoi_Thuc_Hien = @bc162_actor_uid
 AND ls.Ghi_Chu       = @bc162_price_note
WHERE gp.Nguon_Cap_Nhat = @bc162_source_tag
  AND gp.Nguoi_Cap_Nhat = @bc162_actor_uid
  AND NOT EXISTS (
      SELECT 1
      FROM   LICH_SU_GIA_PHONG ls_newer
      WHERE  ls_newer.Ma_Loai_Phong = gp.Ma_Loai_Phong
        AND  ls_newer.Ngay_Ap_Dung  = gp.Ngay_Ap_Dung
        AND  ls_newer.Ma_Lich_Su    > ls.Ma_Lich_Su
  );

-- 2. Remove matching BC162 rolling LICH_SU_GIA_PHONG audit rows
DELETE FROM LICH_SU_GIA_PHONG
WHERE Nguoi_Thuc_Hien = @bc162_actor_uid
  AND Ghi_Chu         = @bc162_price_note;

-- 3. Surgically remove ONLY unmodified & unbooked BC162 rolling PHONG_TON rows
DELETE pt
FROM PHONG_TON pt
JOIN LICH_SU_TON_PHONG ls
  ON ls.Ma_Loai_Phong   = pt.Ma_Loai_Phong
 AND ls.Ngay_Luu_Tru    = pt.Ngay_Luu_Tru
 AND ls.Nguoi_Thuc_Hien = @bc162_actor_uid
 AND ls.Ghi_Chu         = @bc162_stock_note
WHERE pt.Nguon_Cap_Nhat       = @bc162_source_tag
  AND pt.Nguoi_Cap_Nhat       = @bc162_actor_uid
  AND pt.So_Phong_Da_Dat      = 0
  AND COALESCE(pt.So_Phong_Giu_Cho, 0)     = 0
  AND COALESCE(pt.So_Phong_Da_Xac_Nhan, 0) = 0
  AND NOT EXISTS (
      SELECT 1
      FROM   LICH_SU_TON_PHONG ls_newer
      WHERE  ls_newer.Ma_Loai_Phong = pt.Ma_Loai_Phong
        AND  ls_newer.Ngay_Luu_Tru  = pt.Ngay_Luu_Tru
        AND  ls_newer.Ma_Lich_Su_Ton > ls.Ma_Lich_Su_Ton
  );

-- 4. Remove matching BC162 rolling LICH_SU_TON_PHONG audit rows
DELETE FROM LICH_SU_TON_PHONG
WHERE Nguoi_Thuc_Hien = @bc162_actor_uid
  AND Ghi_Chu         = @bc162_stock_note;

COMMIT;

-- Post-Rollback Verification Query (Expected baseline: GIA_PHONG=682, PHONG_TON=24506, LICH_SU_GIA_PHONG=540, LICH_SU_TON_PHONG=18)
SELECT
    (SELECT COUNT(*) FROM GIA_PHONG) AS total_gia_phong,
    (SELECT MAX(Ngay_Ap_Dung) FROM GIA_PHONG WHERE Ma_Loai_Phong IN (1,2,3,4,5,6)) AS max_gp_lp1_6,
    (SELECT COUNT(*) FROM LICH_SU_GIA_PHONG) AS total_ls_gia_phong,
    (SELECT COUNT(*) FROM PHONG_TON) AS total_phong_ton,
    (SELECT MAX(Ngay_Luu_Tru) FROM PHONG_TON WHERE Ma_Loai_Phong IN (1,2,3,4,5,6)) AS max_pt_lp1_6,
    (SELECT COUNT(*) FROM LICH_SU_TON_PHONG) AS total_ls_ton_phong;
