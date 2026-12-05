-- ============================================================================
-- BC162 Rollback 03: Exact Reversal of mig_bc162_03_services_and_ratings_main.sql
-- Target Database : ql_datphongkhachsan (MariaDB 10.4+)
-- Author          : Agent 04 (catalog-service-rating)
-- Date            : 2026-12-05 (+07:00)
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

START TRANSACTION;

-- R1. Restore exact pre-BC162 cached KHACHSAN ratings & counts on KS #1..#8
UPDATE `KHACHSAN` SET `Diem_Danh_Gia` = 8.7, `So_Luong_Danh_Gia` = 245 WHERE `Ma_Khach_San` = 1;
UPDATE `KHACHSAN` SET `Diem_Danh_Gia` = 9.1, `So_Luong_Danh_Gia` = 180 WHERE `Ma_Khach_San` = 2;
UPDATE `KHACHSAN` SET `Diem_Danh_Gia` = 8.8, `So_Luong_Danh_Gia` = 198 WHERE `Ma_Khach_San` = 3;
UPDATE `KHACHSAN` SET `Diem_Danh_Gia` = 9.2, `So_Luong_Danh_Gia` = 320 WHERE `Ma_Khach_San` = 4;
UPDATE `KHACHSAN` SET `Diem_Danh_Gia` = 8.9, `So_Luong_Danh_Gia` = 210 WHERE `Ma_Khach_San` = 5;
UPDATE `KHACHSAN` SET `Diem_Danh_Gia` = 8.6, `So_Luong_Danh_Gia` = 160 WHERE `Ma_Khach_San` = 6;
UPDATE `KHACHSAN` SET `Diem_Danh_Gia` = 9.3, `So_Luong_Danh_Gia` = 280 WHERE `Ma_Khach_San` = 7;
UPDATE `KHACHSAN` SET `Diem_Danh_Gia` = 5.8, `So_Luong_Danh_Gia` =   4 WHERE `Ma_Khach_San` = 8;

-- R2. Remove the 2 Suite-level LOAI_PHONG_DICHVU overrides added by mig_bc162_03
DELETE FROM `LOAI_PHONG_DICHVU`
WHERE `Ma_Loai_Phong` IN (3, 6)
  AND `Ma_Dich_Vu` = 96;

-- R3. Remove the 22 internal operational KHACHSAN_DICHVU links added by mig_bc162_03
DELETE FROM `KHACHSAN_DICHVU`
WHERE `Ma_Khach_San` IN (1, 2, 3, 4)
  AND `Ma_Dich_Vu` IN (93, 94, 95, 96, 97, 98)
  AND `Nguon_Xac_Minh_URL` = 'internal://bookingone-operational-catalog';

-- R4. Remove the 6 internal operational DICHVU rows added by mig_bc162_03
--     (Guarded against deleting any service already referenced by a booking.)
DELETE FROM `DICHVU`
WHERE `Ma_Dich_Vu` IN (93, 94, 95, 96, 97, 98)
  AND `Nguon_Xac_Minh_URL` = 'internal://bookingone-operational-catalog'
  AND NOT EXISTS (
      SELECT 1 FROM `DATPHONG_DICHVU` dpdv WHERE dpdv.`Ma_Dich_Vu` = `DICHVU`.`Ma_Dich_Vu`
  );

-- R5. Restore the exact 16 legacy (Demo) KHACHSAN_DICHVU links on KS #1..#4 to active
UPDATE `KHACHSAN_DICHVU`
SET `Trang_Thai` = 'active'
WHERE `Ma_KS_Dich_Vu` IN (47, 48, 49, 50, 54, 55, 56, 57, 61, 62, 63, 64, 68, 71, 72, 73)
  AND `Ma_Khach_San` IN (1, 2, 3, 4)
  AND `Ma_Dich_Vu` IN (41, 42, 43, 44, 45)
  AND `Trang_Thai_Xac_Minh` = 'chua_xac_minh';

COMMIT;

-- R6. Drop DANHGIA.Thang_Diem column (DDL after transaction)
ALTER TABLE `DANHGIA`
    DROP COLUMN IF EXISTS `Thang_Diem`;
