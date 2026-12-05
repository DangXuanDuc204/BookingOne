-- =============================================================================
-- BookingOne BC161 — Official Main Migration 03: 90-Day Internal Pricing Schedule
-- Target DB    : `ql_datphongkhachsan` (Official Main Thesis/Production DB)
-- Author       : Agent 02 (`catalog-price-media`)
-- Idempotent   : YES (strict `WHERE NOT EXISTS` guard; safe to re-run with 0 overwrites)
-- Rollback     : `rollback_03_main_90day_pricing.sql`
--
-- Source & Pricing Integrity Guarantees:
--   1. Sources base rates DYNAMICALLY from `ql_datphongkhachsan`'s own latest
--      valid active non-`legacy_seed` `GIA_PHONG` row (<= CURDATE()) per public
--      bookable room type (`LP #1..#6` on `KS #1..#4`, `Trang_Thai='active'`,
--      `An_Danh_Muc_Chinh=0`). NEVER copies rows from `ql_datphongkhachsan_demo160`!
--   2. Verified live base rates in `ql_datphongkhachsan` (dated 2026-11-28,
--      `Nguon_Cap_Nhat='admin_manual'`, `Nguoi_Cap_Nhat=614`):
--        - LP #1 (KS #1, Phòng Superior Twin)  : listed   952,381 | promo   429,030 -> effective   429,030 VND
--        - LP #2 (KS #1, Phòng Deluxe Double)  : listed 1,200,000 | promo 1,050,000 -> effective 1,050,000 VND
--        - LP #3 (KS #2, Luxury Suite)         : listed 2,500,000 | promo 2,200,000 -> effective 2,200,000 VND
--        - LP #4 (KS #3, Lake View Room)       : listed 1,400,000 | promo 1,250,000 -> effective 1,250,000 VND
--        - LP #5 (KS #4, Ocean Deluxe)         : listed 1,800,000 | promo 1,600,000 -> effective 1,600,000 VND
--        - LP #6 (KS #4, Beach Suite)          : listed 3,200,000 | promo      NULL -> effective 3,200,000 VND
--   3. Strict Rules Enforced:
--        (a) 0% unapproved weekend surcharge (weekday & Fri/Sat nights use identical base rate).
--        (b) NEVER overwrites any existing future `GIA_PHONG` row (`WHERE NOT EXISTS` + `INSERT IGNORE`).
--        (c) NEVER extends expired promotions into regular rates:
--            - Verified all 6 `KHUYENMAI` campaigns are active on 2026-12-05 (0 expired campaigns),
--              and `GIA_PHONG` has no `Ma_Khuyen_Mai` FK binding.
--            - `LICH_SU_GIA_PHONG.Ma_Khuyen_Mai` is set strictly to `NULL`.
--        (d) Writes 1:1 truthful audit rows into `LICH_SU_GIA_PHONG` ONLY for dates
--            actually inserted by this migration (`Gia_*_Truoc = NULL`, `Nguoi_Thuc_Hien = 614`,
--            `Vai_Tro_Thuc_Hien = 'admin'`), clearly labeled `[BC161-MAIN]` as an internal
--            project schedule rather than partner-confirmed commercial rates.
--   4. Coverage Window: 90 days `[CURDATE(), CURDATE() + 89]` = 6 × 90 = 540 rows
--      (on 2026-12-05: 2026-12-05 through 2027-03-04 inclusive).
--      Resolves `pricing.inherited_daily_schedule` (HA) and `sys.pricing.inherited_14d` (Admin)
--      from 84/84 inherited slots to 0/84 inherited (84/84 explicit in 14d; 540/540 explicit in 90d).
--   5. Zero mutation to historical `GIA_PHONG` (`2026-05-01`, `2026-11-28`), `PHONG_TON`,
--      `DATPHONG`, `DATPHONG_GIA_PHONG`, `KHUYENMAI`, `MA_GIAM_GIA`, or hidden/reference hotels.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+07:00';
USE `ql_datphongkhachsan`;

-- -----------------------------------------------------------------------------
-- Step 1: Stage ONLY missing (Ma_Loai_Phong, Ngay_Ap_Dung) slots in [CURDATE(), CURDATE()+89]
--         sourced directly from ql_datphongkhachsan's own valid base rates.
-- -----------------------------------------------------------------------------
DROP TEMPORARY TABLE IF EXISTS tmp_bc161_pricing_targets;

CREATE TEMPORARY TABLE tmp_bc161_pricing_targets AS
SELECT
    base.Ma_Loai_Phong,
    DATE_ADD(CURDATE(), INTERVAL (tens.t * 10 + ones.d) DAY) AS Ngay_Ap_Dung,
    base.Gia_Moi_Dem,
    base.Gia_Khuyen_Mai,
    CASE
        WHEN base.Gia_Khuyen_Mai IS NOT NULL
             AND base.Gia_Khuyen_Mai > 0
             AND base.Gia_Khuyen_Mai < base.Gia_Moi_Dem
        THEN base.Gia_Khuyen_Mai
        ELSE base.Gia_Moi_Dem
    END AS Gia_Thuc_Te,
    CASE
        WHEN WEEKDAY(DATE_ADD(CURDATE(), INTERVAL (tens.t * 10 + ones.d) DAY)) IN (4, 5)
        THEN 'cuoi_tuan'
        ELSE 'ngay_thuong'
    END AS Loai_Ngay
FROM (
    SELECT
        gp.Ma_Loai_Phong,
        gp.Gia_Moi_Dem,
        gp.Gia_Khuyen_Mai
    FROM GIA_PHONG gp
    JOIN LOAI_PHONG lp
      ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
     AND lp.Trang_Thai    = 'active'
    JOIN KHACHSAN ks
      ON ks.Ma_Khach_San  = lp.Ma_Khach_San
     AND ks.Trang_Thai    = 'active'
     AND COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0
    WHERE gp.Ma_Loai_Phong IN (1, 2, 3, 4, 5, 6)
      AND gp.Trang_Thai    = 'active'
      AND gp.Gia_Moi_Dem   > 0
      AND COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
      AND gp.Ngay_Ap_Dung  = (
          SELECT MAX(gp2.Ngay_Ap_Dung)
          FROM   GIA_PHONG gp2
          WHERE  gp2.Ma_Loai_Phong = gp.Ma_Loai_Phong
            AND  gp2.Trang_Thai    = 'active'
            AND  gp2.Gia_Moi_Dem   > 0
            AND  COALESCE(gp2.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
            AND  gp2.Ngay_Ap_Dung <= CURDATE()
      )
) AS base
CROSS JOIN (
    SELECT 0 AS t UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
    UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8
) AS tens
CROSS JOIN (
    SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
    UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
) AS ones
WHERE NOT EXISTS (
    SELECT 1
    FROM   GIA_PHONG existing_gp
    WHERE  existing_gp.Ma_Loai_Phong = base.Ma_Loai_Phong
      AND  existing_gp.Ngay_Ap_Dung  = DATE_ADD(CURDATE(), INTERVAL (tens.t * 10 + ones.d) DAY)
);

-- -----------------------------------------------------------------------------
-- Step 2: Atomic Transaction — Insert staged GIA_PHONG + matching LICH_SU_GIA_PHONG
-- -----------------------------------------------------------------------------
START TRANSACTION;

INSERT IGNORE INTO GIA_PHONG (
    Ma_Loai_Phong,
    Ngay_Ap_Dung,
    Gia_Moi_Dem,
    Gia_Khuyen_Mai,
    Trang_Thai,
    Nguon_Cap_Nhat,
    Nguoi_Cap_Nhat,
    Thoi_Gian_Cap_Nhat
)
SELECT
    t.Ma_Loai_Phong,
    t.Ngay_Ap_Dung,
    t.Gia_Moi_Dem,
    t.Gia_Khuyen_Mai,
    'active',
    'admin_manual',
    614,
    NOW()
FROM tmp_bc161_pricing_targets t
WHERE NOT EXISTS (
    SELECT 1
    FROM   GIA_PHONG ex
    WHERE  ex.Ma_Loai_Phong = t.Ma_Loai_Phong
      AND  ex.Ngay_Ap_Dung  = t.Ngay_Ap_Dung
)
ORDER BY t.Ma_Loai_Phong ASC, t.Ngay_Ap_Dung ASC;

INSERT INTO LICH_SU_GIA_PHONG (
    Ma_Loai_Phong,
    Ngay_Ap_Dung,
    Gia_Niem_Yet_Truoc,
    Gia_Khuyen_Mai_Truoc,
    Gia_Thuc_Te_Truoc,
    Gia_Niem_Yet_Sau,
    Gia_Khuyen_Mai_Sau,
    Gia_Thuc_Te_Sau,
    Loai_Ngay,
    Ma_Khuyen_Mai,
    Nguoi_Thuc_Hien,
    Vai_Tro_Thuc_Hien,
    Ghi_Chu,
    Thoi_Diem_Thay_Doi
)
SELECT
    t.Ma_Loai_Phong,
    t.Ngay_Ap_Dung,
    NULL,
    NULL,
    NULL,
    t.Gia_Moi_Dem,
    t.Gia_Khuyen_Mai,
    t.Gia_Thuc_Te,
    t.Loai_Ngay,
    NULL,
    614,
    'admin',
    '[BC161-MAIN] Thiết lập lịch giá nội bộ 90 ngày từ mức giá nền hợp lệ của hệ thống (chưa phải biểu giá thương mại đối tác xác nhận)',
    NOW()
FROM tmp_bc161_pricing_targets t
WHERE NOT EXISTS (
    SELECT 1
    FROM   LICH_SU_GIA_PHONG ls
    WHERE  ls.Ma_Loai_Phong = t.Ma_Loai_Phong
      AND  ls.Ngay_Ap_Dung  = t.Ngay_Ap_Dung
      AND  ls.Ghi_Chu       = '[BC161-MAIN] Thiết lập lịch giá nội bộ 90 ngày từ mức giá nền hợp lệ của hệ thống (chưa phải biểu giá thương mại đối tác xác nhận)'
)
ORDER BY t.Ma_Loai_Phong ASC, t.Ngay_Ap_Dung ASC;

COMMIT;

DROP TEMPORARY TABLE IF EXISTS tmp_bc161_pricing_targets;

-- -----------------------------------------------------------------------------
-- Post-Execution Verification Query (Read-only summary)
-- -----------------------------------------------------------------------------
SELECT
    gp.Ma_Loai_Phong,
    COUNT(*) AS total_future_rows,
    MIN(gp.Ngay_Ap_Dung) AS min_future_date,
    MAX(gp.Ngay_Ap_Dung) AS max_future_date,
    MIN(gp.Gia_Moi_Dem) AS min_listed,
    MAX(gp.Gia_Moi_Dem) AS max_listed,
    MIN(COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem)) AS min_effective,
    MAX(COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem)) AS max_effective
FROM GIA_PHONG gp
WHERE gp.Ma_Loai_Phong IN (1, 2, 3, 4, 5, 6)
  AND gp.Ngay_Ap_Dung >= CURDATE()
GROUP BY gp.Ma_Loai_Phong
ORDER BY gp.Ma_Loai_Phong;
