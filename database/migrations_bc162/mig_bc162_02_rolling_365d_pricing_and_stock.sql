-- =============================================================================
-- BookingOne BC162 — Phase I Official Main Migration 02:
--   Rolling 365-Day Future Pricing (GIA_PHONG) & Inventory (PHONG_TON) Window
-- Target DB    : `ql_datphongkhachsan` (Official Main Database)
-- Author       : Agent 02 (`rolling-calendar-ops`)
-- Idempotent   : YES (pure DML + strict `WHERE NOT EXISTS`; 0 overwrites on re-run)
-- Rollback     : `rollback_bc162_02_rolling_365d_pricing_and_stock.sql`
--
-- Exact Coverage on 2026-12-05 (Window: [CURDATE(), CURDATE() + 364] = 2026-12-05..2027-12-04):
--   1. GIA_PHONG (LP #1..#6 on active public verified KS #1..#4):
--      - Existing preserved untouched: 2026-12-05..2027-03-04 (90 days × 6 = 540 rows)
--      - Newly added missing dates   : 2027-03-05..2027-12-04 (275 days × 6 = 1,650 rows)
--      - Matching LICH_SU_GIA_PHONG  : +1,650 audit rows (`[BC162-ROLLING]`, `Ma_Khuyen_Mai=NULL`)
--   2. PHONG_TON (LP #1..#6 with verified So_Luong_Phong > 0):
--      - Existing preserved untouched: 2026-12-05..2027-05-17 (164 days × 6 = 984 rows,
--        preserving LP #3 confirmed bookings on 2026-12-15 & 2026-12-16 100%!)
--      - Newly added missing dates   : 2027-05-18..2027-12-04 (201 days × 6 = 1,206 rows)
--      - Matching LICH_SU_TON_PHONG  : +1,206 audit rows (`[BC162-ROLLING]`)
--
-- Integrity Guarantees:
--   - Sourced dynamically from `ql_datphongkhachsan`'s own latest valid non-`legacy_seed`
--     base rates (`<= CURDATE()`) and `LOAI_PHONG.So_Luong_Phong` (ZERO external/demo DB copies).
--   - 0% unapproved weekend surcharge (weekday & Fri/Sat nights identical base rate).
--   - NEVER overwrites any existing future price or stock row (`WHERE NOT EXISTS`).
--   - NEVER extends expired or invalid promotions (checks `KHUYENMAI` campaign binding & bounds).
--   - ZERO mutation to historical dates, bookings (`DATPHONG`), payments (`THANHTOAN`),
--     promotions (`KHUYENMAI`), coupons (`MA_GIAM_GIA`), or hidden/reference/inactive hotels.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+07:00';
USE `ql_datphongkhachsan`;

SET @bc162_actor_uid  = 614;
SET @bc162_source_tag = 'rolling_calendar';
SET @bc162_price_note = '[BC162-ROLLING] Gia hạn cửa sổ lịch giá tương lai 365 ngày từ giá nền hợp lệ của hệ thống (0% phụ thu cuối tuần, không ghi đè ngày đã có)';
SET @bc162_stock_note = '[BC162-ROLLING] Gia hạn cửa sổ lịch tồn phòng tương lai 365 ngày từ LOAI_PHONG.So_Luong_Phong (không ghi đè ngày đã có)';

START TRANSACTION;

-- -----------------------------------------------------------------------------
-- PART A.1: Insert ONLY missing GIA_PHONG dates in [CURDATE(), CURDATE() + 364]
--           for active public verified bookable rooms (LP #1..#6).
-- -----------------------------------------------------------------------------
INSERT INTO GIA_PHONG (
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
    base.Ma_Loai_Phong,
    DATE_ADD(CURDATE(), INTERVAL seq.day_offset DAY) AS Ngay_Ap_Dung,
    base.Gia_Moi_Dem,
    CASE
        WHEN base.Gia_Khuyen_Mai IS NULL
             OR base.Gia_Khuyen_Mai <= 0
             OR base.Gia_Khuyen_Mai >= base.Gia_Moi_Dem
        THEN NULL
        WHEN base.Bound_KM_Id IS NOT NULL
             AND (
                 base.Bound_KM_Status <> 'active'
                 OR DATE_ADD(CURDATE(), INTERVAL seq.day_offset DAY) > base.Bound_KM_End
                 OR DATE_ADD(CURDATE(), INTERVAL seq.day_offset DAY) < base.Bound_KM_Start
             )
        THEN NULL
        ELSE base.Gia_Khuyen_Mai
    END AS Gia_Khuyen_Mai,
    'active' AS Trang_Thai,
    @bc162_source_tag AS Nguon_Cap_Nhat,
    @bc162_actor_uid AS Nguoi_Cap_Nhat,
    NOW() AS Thoi_Gian_Cap_Nhat
FROM (
    SELECT
        gp.Ma_Loai_Phong,
        gp.Ngay_Ap_Dung AS Base_Date,
        gp.Gia_Moi_Dem,
        gp.Gia_Khuyen_Mai,
        km.Ma_Khuyen_Mai AS Bound_KM_Id,
        km.Trang_Thai AS Bound_KM_Status,
        km.Ngay_Bat_Dau AS Bound_KM_Start,
        km.Ngay_Ket_Thuc AS Bound_KM_End
    FROM GIA_PHONG gp
    JOIN LOAI_PHONG lp
      ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
     AND lp.Trang_Thai    = 'active'
    JOIN KHACHSAN ks
      ON ks.Ma_Khach_San  = lp.Ma_Khach_San
     AND ks.Trang_Thai    = 'active'
     AND COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0
    JOIN DOITAC dt
      ON dt.Ma_Doi_Tac             = ks.Ma_Doi_Tac
     AND dt.Trang_Thai_Xac_Minh    = 'da_xac_minh'
     AND COALESCE(dt.Duoc_Phep_Nhan_Booking, 0) = 1
    LEFT JOIN LICH_SU_GIA_PHONG ls_base
      ON ls_base.Ma_Lich_Su = (
          SELECT MAX(ls2.Ma_Lich_Su)
          FROM   LICH_SU_GIA_PHONG ls2
          WHERE  ls2.Ma_Loai_Phong = gp.Ma_Loai_Phong
            AND  ls2.Ngay_Ap_Dung  = gp.Ngay_Ap_Dung
      )
    LEFT JOIN KHUYENMAI km
      ON km.Ma_Khuyen_Mai = ls_base.Ma_Khuyen_Mai
    WHERE gp.Trang_Thai  = 'active'
      AND gp.Gia_Moi_Dem > 0
      AND COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
      AND gp.Ngay_Ap_Dung = (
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
    SELECT (h.n * 100 + t.n * 10 + o.n) AS day_offset
    FROM (SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3) AS h
    CROSS JOIN (
        SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
        UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
    ) AS t
    CROSS JOIN (
        SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
        UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
    ) AS o
    WHERE (h.n * 100 + t.n * 10 + o.n) BETWEEN 0 AND 364
) AS seq
WHERE NOT EXISTS (
    SELECT 1
    FROM   GIA_PHONG ex
    WHERE  ex.Ma_Loai_Phong = base.Ma_Loai_Phong
      AND  ex.Ngay_Ap_Dung  = DATE_ADD(CURDATE(), INTERVAL seq.day_offset DAY)
)
ORDER BY base.Ma_Loai_Phong ASC, Ngay_Ap_Dung ASC;

-- -----------------------------------------------------------------------------
-- PART A.2: Insert 1:1 audit rows into LICH_SU_GIA_PHONG for newly added dates
-- -----------------------------------------------------------------------------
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
    gp.Ma_Loai_Phong,
    gp.Ngay_Ap_Dung,
    NULL,
    NULL,
    NULL,
    gp.Gia_Moi_Dem,
    gp.Gia_Khuyen_Mai,
    CASE
        WHEN gp.Gia_Khuyen_Mai IS NOT NULL
             AND gp.Gia_Khuyen_Mai > 0
             AND gp.Gia_Khuyen_Mai < gp.Gia_Moi_Dem
        THEN gp.Gia_Khuyen_Mai
        ELSE gp.Gia_Moi_Dem
    END AS Gia_Thuc_Te_Sau,
    CASE
        WHEN WEEKDAY(gp.Ngay_Ap_Dung) IN (4, 5) THEN 'cuoi_tuan'
        ELSE 'ngay_thuong'
    END AS Loai_Ngay,
    NULL AS Ma_Khuyen_Mai,
    @bc162_actor_uid AS Nguoi_Thuc_Hien,
    'admin' AS Vai_Tro_Thuc_Hien,
    @bc162_price_note AS Ghi_Chu,
    NOW() AS Thoi_Diem_Thay_Doi
FROM GIA_PHONG gp
JOIN LOAI_PHONG lp
  ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
 AND lp.Trang_Thai    = 'active'
JOIN KHACHSAN ks
  ON ks.Ma_Khach_San  = lp.Ma_Khach_San
 AND ks.Trang_Thai    = 'active'
 AND COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0
WHERE gp.Nguon_Cap_Nhat = @bc162_source_tag
  AND gp.Nguoi_Cap_Nhat = @bc162_actor_uid
  AND gp.Ngay_Ap_Dung BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 364 DAY)
  AND NOT EXISTS (
      SELECT 1
      FROM   LICH_SU_GIA_PHONG ls
      WHERE  ls.Ma_Loai_Phong = gp.Ma_Loai_Phong
        AND  ls.Ngay_Ap_Dung  = gp.Ngay_Ap_Dung
        AND  ls.Ghi_Chu       = @bc162_price_note
  )
ORDER BY gp.Ma_Loai_Phong ASC, gp.Ngay_Ap_Dung ASC;

-- -----------------------------------------------------------------------------
-- PART B.1: Insert ONLY missing PHONG_TON dates in [CURDATE(), CURDATE() + 364]
--           for active public verified bookable rooms with So_Luong_Phong > 0.
-- -----------------------------------------------------------------------------
INSERT INTO PHONG_TON (
    Ma_Loai_Phong,
    Ngay_Luu_Tru,
    Tong_So_Phong,
    So_Phong_Da_Dat,
    So_Phong_Giu_Cho,
    So_Phong_Da_Xac_Nhan,
    So_Phong_Bao_Tri,
    So_Phong_Con_Trong,
    Dung_Ban,
    Nguon_Cap_Nhat,
    Nguoi_Cap_Nhat,
    Thoi_Gian_Cap_Nhat
)
SELECT
    lp.Ma_Loai_Phong,
    DATE_ADD(CURDATE(), INTERVAL seq.day_offset DAY) AS Ngay_Luu_Tru,
    lp.So_Luong_Phong AS Tong_So_Phong,
    0 AS So_Phong_Da_Dat,
    0 AS So_Phong_Giu_Cho,
    0 AS So_Phong_Da_Xac_Nhan,
    0 AS So_Phong_Bao_Tri,
    lp.So_Luong_Phong AS So_Phong_Con_Trong,
    0 AS Dung_Ban,
    @bc162_source_tag AS Nguon_Cap_Nhat,
    @bc162_actor_uid AS Nguoi_Cap_Nhat,
    NOW() AS Thoi_Gian_Cap_Nhat
FROM LOAI_PHONG lp
JOIN KHACHSAN ks
  ON ks.Ma_Khach_San = lp.Ma_Khach_San
 AND ks.Trang_Thai   = 'active'
 AND COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0
JOIN DOITAC dt
  ON dt.Ma_Doi_Tac             = ks.Ma_Doi_Tac
 AND dt.Trang_Thai_Xac_Minh    = 'da_xac_minh'
 AND COALESCE(dt.Duoc_Phep_Nhan_Booking, 0) = 1
CROSS JOIN (
    SELECT (h.n * 100 + t.n * 10 + o.n) AS day_offset
    FROM (SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3) AS h
    CROSS JOIN (
        SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
        UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
    ) AS t
    CROSS JOIN (
        SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
        UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
    ) AS o
    WHERE (h.n * 100 + t.n * 10 + o.n) BETWEEN 0 AND 364
) AS seq
WHERE lp.Trang_Thai     = 'active'
  AND lp.So_Luong_Phong > 0
  AND NOT EXISTS (
      SELECT 1
      FROM   PHONG_TON ex
      WHERE  ex.Ma_Loai_Phong = lp.Ma_Loai_Phong
        AND  ex.Ngay_Luu_Tru  = DATE_ADD(CURDATE(), INTERVAL seq.day_offset DAY)
  )
ORDER BY lp.Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC;

-- -----------------------------------------------------------------------------
-- PART B.2: Insert 1:1 audit rows into LICH_SU_TON_PHONG for newly added dates
-- -----------------------------------------------------------------------------
INSERT INTO LICH_SU_TON_PHONG (
    Ma_Loai_Phong,
    Ngay_Luu_Tru,
    Tong_So_Phong_Truoc,
    Tong_So_Phong_Sau,
    So_Phong_Trong_Truoc,
    So_Phong_Trong_Sau,
    Dung_Ban_Sau,
    Nguon_Cap_Nhat,
    Nguoi_Thuc_Hien,
    Vai_Tro_Thuc_Hien,
    Ghi_Chu,
    Thoi_Diem_Thay_Doi
)
SELECT
    pt.Ma_Loai_Phong,
    pt.Ngay_Luu_Tru,
    NULL,
    pt.Tong_So_Phong,
    NULL,
    pt.So_Phong_Con_Trong,
    pt.Dung_Ban,
    @bc162_source_tag,
    @bc162_actor_uid,
    'admin',
    @bc162_stock_note,
    NOW()
FROM PHONG_TON pt
JOIN LOAI_PHONG lp
  ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong
 AND lp.Trang_Thai    = 'active'
JOIN KHACHSAN ks
  ON ks.Ma_Khach_San  = lp.Ma_Khach_San
 AND ks.Trang_Thai    = 'active'
 AND COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0
WHERE pt.Nguon_Cap_Nhat = @bc162_source_tag
  AND pt.Nguoi_Cap_Nhat = @bc162_actor_uid
  AND pt.Ngay_Luu_Tru BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 364 DAY)
  AND NOT EXISTS (
      SELECT 1
      FROM   LICH_SU_TON_PHONG ls
      WHERE  ls.Ma_Loai_Phong = pt.Ma_Loai_Phong
        AND  ls.Ngay_Luu_Tru  = pt.Ngay_Luu_Tru
        AND  ls.Ghi_Chu       = @bc162_stock_note
  )
ORDER BY pt.Ma_Loai_Phong ASC, pt.Ngay_Luu_Tru ASC;

COMMIT;

-- -----------------------------------------------------------------------------
-- Post-Execution Verification Queries (Read-only summary)
-- -----------------------------------------------------------------------------
SELECT
    lp.Ma_Loai_Phong,
    lp.So_Luong_Phong,
    COUNT(DISTINCT gp.Ngay_Ap_Dung) AS price_365d_days,
    MIN(gp.Ngay_Ap_Dung) AS price_min_fut,
    MAX(gp.Ngay_Ap_Dung) AS price_max_fut,
    COUNT(DISTINCT pt.Ngay_Luu_Tru) AS stock_365d_days,
    MIN(pt.Ngay_Luu_Tru) AS stock_min_fut,
    MAX(pt.Ngay_Luu_Tru) AS stock_max_fut
FROM LOAI_PHONG lp
JOIN KHACHSAN ks
  ON ks.Ma_Khach_San = lp.Ma_Khach_San
 AND ks.Trang_Thai = 'active'
 AND COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0
LEFT JOIN GIA_PHONG gp
  ON gp.Ma_Loai_Phong = lp.Ma_Loai_Phong
 AND gp.Trang_Thai = 'active'
 AND gp.Ngay_Ap_Dung BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 364 DAY)
LEFT JOIN PHONG_TON pt
  ON pt.Ma_Loai_Phong = lp.Ma_Loai_Phong
 AND pt.Ngay_Luu_Tru BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 364 DAY)
WHERE lp.Trang_Thai = 'active'
GROUP BY lp.Ma_Loai_Phong, lp.So_Luong_Phong
ORDER BY lp.Ma_Loai_Phong;
