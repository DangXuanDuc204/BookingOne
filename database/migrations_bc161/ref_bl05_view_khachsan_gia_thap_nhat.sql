-- =============================================================================
-- [BC159 / BL-05] Migration SQL Preview for `view_khachsan_gia_thap_nhat`
-- CLASSIFICATION: NEED_APPROVAL (DO NOT RUN ON PRODUCTION `ql_datphongkhachsan`
--                 WITHOUT EXPLICIT USER APPROVAL!)
--
-- Current view defects vs BC158 3-state pricing rules (includes/price-functions.php):
--   1. Missing `lp.Trang_Thai = 'active'` filter (includes inactive/pending rooms).
--   2. `COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem)` treats `Gia_Khuyen_Mai = 0`
--      as 0 VND and allows `Gia_Khuyen_Mai >= Gia_Moi_Dem` + `Gia_Moi_Dem <= 0`.
--   3. Missing date-effective rule (`Ngay_Ap_Dung <= CURDATE()`, latest effective
--      rate per room type -> explicit/inherited, excluding future-only or superseded rates).
--   4. Missing `legacy_seed` exclusion for public hotels (`An_Danh_Muc_Chinh = 0`).
--   5. Missing `ks.Trang_Thai = 'active'` guard (reference/inactive hotels should not
--      expose bookable minimum rates).
--
-- Note: Codebase grep confirms `view_khachsan_gia_thap_nhat` currently has 0 PHP
--       callers in `booking_khach_san/`. Applying this preview on an isolated clone
--       aligns the SQL view with BC158 `getRoomEffectivePriceSnapshot()` & `index.php`.
-- =============================================================================

CREATE OR REPLACE SQL SECURITY INVOKER VIEW `view_khachsan_gia_thap_nhat` AS
SELECT
    ks.Ma_Khach_San        AS Ma_Khach_San,
    ks.Ten_Khach_San       AS Ten_Khach_San,
    ks.Slug                AS Slug,
    ks.Dia_Chi             AS Dia_Chi,
    ks.So_Sao              AS So_Sao,
    ks.Diem_Danh_Gia       AS Diem_Danh_Gia,
    ks.So_Luong_Danh_Gia   AS So_Luong_Danh_Gia,
    ks.Noi_Bat             AS Noi_Bat,
    ks.Trang_Thai          AS Trang_Thai,
    tt.Ten_Tinh_Thanh      AS Ten_Tinh_Thanh,
    CASE
        WHEN ks.Trang_Thai = 'active' THEN (
            SELECT MIN(
                CASE
                    WHEN gp.Gia_Khuyen_Mai IS NOT NULL
                     AND gp.Gia_Khuyen_Mai > 0
                     AND gp.Gia_Khuyen_Mai < gp.Gia_Moi_Dem
                    THEN gp.Gia_Khuyen_Mai
                    ELSE gp.Gia_Moi_Dem
                END
            )
            FROM loai_phong lp
            JOIN gia_phong gp
              ON gp.Ma_Loai_Phong = lp.Ma_Loai_Phong
            WHERE lp.Ma_Khach_San = ks.Ma_Khach_San
              AND lp.Trang_Thai   = 'active'
              AND gp.Trang_Thai   = 'active'
              AND gp.Gia_Moi_Dem  > 0
              AND (
                  COALESCE(ks.An_Danh_Muc_Chinh, 0) = 1
                  OR COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
              )
              AND gp.Ngay_Ap_Dung = (
                  SELECT MAX(gp2.Ngay_Ap_Dung)
                  FROM gia_phong gp2
                  WHERE gp2.Ma_Loai_Phong = lp.Ma_Loai_Phong
                    AND gp2.Trang_Thai    = 'active'
                    AND gp2.Gia_Moi_Dem   > 0
                    AND (
                        COALESCE(ks.An_Danh_Muc_Chinh, 0) = 1
                        OR COALESCE(gp2.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
                    )
                    AND gp2.Ngay_Ap_Dung <= CURDATE()
              )
        )
        ELSE NULL
    END AS Gia_Thap_Nhat
FROM khachsan ks
JOIN tinh_thanh tt ON ks.Ma_Tinh_Thanh = tt.Ma_Tinh_Thanh;
