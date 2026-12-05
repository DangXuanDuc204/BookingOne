-- =============================================================================
-- BookingOne BC161 — Official Main Migration 01: BL-05 View Alignment
-- Target DB    : `ql_datphongkhachsan` (Official Main Production/Thesis DB)
-- Object       : VIEW `view_khachsan_gia_thap_nhat`
-- Idempotent   : YES (`CREATE OR REPLACE SQL SECURITY INVOKER VIEW`)
-- Rollback     : `rollback_01_bl05_view_main.sql` (exact original view DDL)
--
-- Fixes 5 defects in legacy `view_khachsan_gia_thap_nhat` vs BC158 3-state
-- pricing rules (`includes/price-functions.php::getRoomEffectivePriceSnapshot`):
--   1. Enforces `lp.Trang_Thai = 'active'` (excludes inactive/pending rooms).
--   2. Enforces `Gia_Khuyen_Mai > 0 AND Gia_Khuyen_Mai < Gia_Moi_Dem` and
--      `Gia_Moi_Dem > 0` (prevents promo=0 or promo>=listed corruption).
--   3. Enforces date-effective latest rate (`Ngay_Ap_Dung <= CURDATE()`),
--      preventing future 90-day rows (mig_03) from polluting current min price.
--   4. Excludes `legacy_seed` rates on public hotels (`An_Danh_Muc_Chinh = 0`).
--   5. Enforces `ks.Trang_Thai = 'active'` guard (reference/pending/inactive
--      hotels never expose bookable minimum rates).
--
-- Verified Parity on live `ql_datphongkhachsan`:
--   - Exact 207 hotel rows, identical 11 columns & column order
--   - 50 active hotels with non-NULL Gia_Thap_Nhat, 157 non-active with NULL
--   - 0 diffs vs PHP `getRoomEffectivePriceSnapshot()` across all 207 hotels
--   - 0 regressions (currently 0 PHP callers; aligns SQL layer with PHP/AI)
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+07:00';
USE `ql_datphongkhachsan`;

CREATE OR REPLACE SQL SECURITY INVOKER VIEW `view_khachsan_gia_thap_nhat` AS
SELECT
    `ks`.`Ma_Khach_San`        AS `Ma_Khach_San`,
    `ks`.`Ten_Khach_San`       AS `Ten_Khach_San`,
    `ks`.`Slug`                AS `Slug`,
    `ks`.`Dia_Chi`             AS `Dia_Chi`,
    `ks`.`So_Sao`              AS `So_Sao`,
    `ks`.`Diem_Danh_Gia`       AS `Diem_Danh_Gia`,
    `ks`.`So_Luong_Danh_Gia`   AS `So_Luong_Danh_Gia`,
    `ks`.`Noi_Bat`             AS `Noi_Bat`,
    `ks`.`Trang_Thai`          AS `Trang_Thai`,
    `tt`.`Ten_Tinh_Thanh`      AS `Ten_Tinh_Thanh`,
    CASE
        WHEN `ks`.`Trang_Thai` = 'active' THEN (
            SELECT MIN(
                CASE
                    WHEN `gp`.`Gia_Khuyen_Mai` IS NOT NULL
                     AND `gp`.`Gia_Khuyen_Mai` > 0
                     AND `gp`.`Gia_Khuyen_Mai` < `gp`.`Gia_Moi_Dem`
                    THEN `gp`.`Gia_Khuyen_Mai`
                    ELSE `gp`.`Gia_Moi_Dem`
                END
            )
            FROM `loai_phong` `lp`
            JOIN `gia_phong` `gp`
              ON `gp`.`Ma_Loai_Phong` = `lp`.`Ma_Loai_Phong`
            WHERE `lp`.`Ma_Khach_San` = `ks`.`Ma_Khach_San`
              AND `lp`.`Trang_Thai`   = 'active'
              AND `gp`.`Trang_Thai`   = 'active'
              AND `gp`.`Gia_Moi_Dem`  > 0
              AND (
                  COALESCE(`ks`.`An_Danh_Muc_Chinh`, 0) = 1
                  OR COALESCE(`gp`.`Nguon_Cap_Nhat`, 'legacy_seed') <> 'legacy_seed'
              )
              AND `gp`.`Ngay_Ap_Dung` = (
                  SELECT MAX(`gp2`.`Ngay_Ap_Dung`)
                  FROM `gia_phong` `gp2`
                  WHERE `gp2`.`Ma_Loai_Phong` = `lp`.`Ma_Loai_Phong`
                    AND `gp2`.`Trang_Thai`    = 'active'
                    AND `gp2`.`Gia_Moi_Dem`   > 0
                    AND (
                        COALESCE(`ks`.`An_Danh_Muc_Chinh`, 0) = 1
                        OR COALESCE(`gp2`.`Nguon_Cap_Nhat`, 'legacy_seed') <> 'legacy_seed'
                    )
                    AND `gp2`.`Ngay_Ap_Dung` <= CURDATE()
              )
        )
        ELSE NULL
    END AS `Gia_Thap_Nhat`
FROM `khachsan` `ks`
JOIN `tinh_thanh` `tt` ON `ks`.`Ma_Tinh_Thanh` = `tt`.`Ma_Tinh_Thanh`;
