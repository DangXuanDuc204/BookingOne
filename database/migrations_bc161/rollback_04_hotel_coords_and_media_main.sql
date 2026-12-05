-- =============================================================================
-- BookingOne BC161 — Official Main Rollback 04: Revert Reference Coordinates & Media Remediation
-- Target DB    : `ql_datphongkhachsan`
-- Reverts      : `mig_04_hotel_coords_and_media_main.sql`
-- Idempotent   : YES (safe to re-run; restores exact pre-BC161 values byte-for-byte)
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+07:00';
USE `ql_datphongkhachsan`;

-- -----------------------------------------------------------------------------
-- Step 1: Atomic DML Rollback (runs BEFORE DDL DROP COLUMN)
-- -----------------------------------------------------------------------------
START TRANSACTION;

-- 1A. Restore pre-BC161 NULL coordinates & Nguon_Du_Lieu on KS #1, #2, #4 (keep KS #3 coords 21.031399, 105.854941 intact!)
UPDATE `KHACHSAN`
SET    `Vi_Do`         = NULL,
       `Kinh_Do`       = NULL,
       `Nguon_Du_Lieu` = NULL
WHERE  `Ma_Khach_San` IN (1, 2, 4)
  AND  `Nguon_Du_Lieu` LIKE 'Nội bộ đồ án BookingOne — tọa độ tham chiếu%';

UPDATE `KHACHSAN`
SET    `Nguon_Du_Lieu` = NULL
WHERE  `Ma_Khach_San` = 3
  AND  `Nguon_Du_Lieu` LIKE 'Nội bộ đồ án BookingOne — tọa độ tham chiếu%';

-- 1B. Restore original ANH_KHACHSAN paths for KS #2, #3, #4
UPDATE `ANH_KHACHSAN`
SET    `Duong_Dan_Anh` = 'assets/images/hotels/hotel_02/cover.jpg'
WHERE  `Ma_Anh` = 6 AND `Ma_Khach_San` = 2;

UPDATE `ANH_KHACHSAN`
SET    `Duong_Dan_Anh` = 'assets/images/hotels/hotel_03/cover.jpg'
WHERE  `Ma_Anh` = 11 AND `Ma_Khach_San` = 3;

UPDATE `ANH_KHACHSAN`
SET    `Duong_Dan_Anh` = 'assets/images/hotels/hotel_04/cover.jpg'
WHERE  `Ma_Anh` = 16 AND `Ma_Khach_San` = 4;

-- 1C. Restore original ANH_LOAI_PHONG main paths for LP #1, #3, #4, #6
UPDATE `ANH_LOAI_PHONG`
SET    `Duong_Dan_Anh` = 'assets/images/rooms/room_001/main.jpg'
WHERE  `Ma_Anh` = 1 AND `Ma_Loai_Phong` = 1;

UPDATE `ANH_LOAI_PHONG`
SET    `Duong_Dan_Anh` = 'assets/images/rooms/room_003/main.jpg'
WHERE  `Ma_Anh` = 5 AND `Ma_Loai_Phong` = 3;

UPDATE `ANH_LOAI_PHONG`
SET    `Duong_Dan_Anh` = 'assets/images/rooms/room_004/main.jpg'
WHERE  `Ma_Anh` = 7 AND `Ma_Loai_Phong` = 4;

UPDATE `ANH_LOAI_PHONG`
SET    `Duong_Dan_Anh` = 'assets/images/rooms/room_006/main.jpg'
WHERE  `Ma_Anh` = 11 AND `Ma_Loai_Phong` = 6;

COMMIT;

-- -----------------------------------------------------------------------------
-- Step 2: Idempotent DDL Rollback (drop optional Mo_Ta columns added by mig_04)
-- -----------------------------------------------------------------------------
ALTER TABLE `ANH_KHACHSAN`
    DROP COLUMN IF EXISTS `Mo_Ta`;

ALTER TABLE `ANH_LOAI_PHONG`
    DROP COLUMN IF EXISTS `Mo_Ta`;

-- Post-Rollback Verification Query
SELECT Ma_Khach_San, Ten_Khach_San, Vi_Do, Kinh_Do, Nguon_Du_Lieu
FROM   KHACHSAN
WHERE  Ma_Khach_San IN (1, 2, 3, 4)
ORDER  BY Ma_Khach_San;
