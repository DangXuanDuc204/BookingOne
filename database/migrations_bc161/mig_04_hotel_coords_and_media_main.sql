-- =============================================================================
-- BookingOne BC161 — Official Main Migration 04: Reference Coordinates & Honest Media Remediation
-- Target DB    : `ql_datphongkhachsan` (Official Main Thesis/Production DB)
-- Author       : Agent 02 (`catalog-price-media`)
-- Idempotent   : YES (DDL uses `ADD COLUMN IF NOT EXISTS`; all UPDATEs guarded)
-- Rollback     : `rollback_04_hotel_coords_and_media_main.sql`
--
-- Scope & Strict Integrity Guarantees:
--   PART A — District/Area Reference Coordinates for Internal Bookable Hotels (`KS #1, #2, #4`):
--     - `KS #1` (Saigon Central Hotel, "Quận 1, TP. Hồ Chí Minh"):
--         Vi_Do='10.775659', Kinh_Do='106.701424'
--         Accuracy: District-level reference coordinate (Quận 1 center / Nguyễn Huệ area,
--         consistent with `BookingOne_AI/src/danh_gia_he_tu_van.py:51`). NOT a commercial GPS survey!
--     - `KS #2` (Saigon Luxury Palace, "Quận 3, TP. Hồ Chí Minh"):
--         Vi_Do='10.784369', Kinh_Do='106.684409'
--         Accuracy: District-level reference coordinate (Quận 3 administrative centroid, TP.HCM).
--         NOT a commercial GPS survey!
--     - `KS #3` (Hanoi Lake View Hotel, "Hoàn Kiếm, Hà Nội"):
--         EXISTING coordinates (`21.031399`, `105.854941`) PRESERVED UNCHANGED; only annotates
--         NULL `Nguon_Du_Lieu` for provenance consistency.
--     - `KS #4` (Danang Beach Resort, "Mỹ Khê, Đà Nẵng"):
--         Vi_Do='16.059400', Kinh_Do='108.246200'
--         Accuracy: Area/beach-level reference coordinate (khu vực biển Mỹ Khê, Đà Nẵng).
--         NOT a commercial GPS survey!
--     - NEVER modifies `Trang_Thai`, `An_Danh_Muc_Chinh`, or coordinates of `reference`,
--       `pending`, `inactive`, or hidden demo hotels (`KS #5..#347`).
--
--   PART B — Non-Destructive Media Transparency Schema (`Mo_Ta` column) & Honest Remediation:
--     - Adds optional nullable `Mo_Ta VARCHAR(255) DEFAULT NULL` to `ANH_KHACHSAN` and
--       `ANH_LOAI_PHONG` (100% backwards-compatible: all PHP INSERTs use explicit column lists).
--     - NEVER deletes any `ANH_KHACHSAN` / `ANH_LOAI_PHONG` row or physical file on disk.
--     - NEVER assigns another real hotel's branded photo to `KS #1..#4` or `LP #1..#6`!
--     - Replaces severe brand/context defects on `KS #2, #3, #4` covers using EXISTING
--       unbranded BookingOne project-owned AI-generated illustrative assets on disk
--       (0 brand logos, 0 MD5 collisions across all 536 `ANH_KHACHSAN` rows):
--         * `ANH_KHACHSAN #1`  (KS #1): keep `assets/images/hotels/hotel_01/cover.jpg` (unbranded 3D CGI lobby)
--         * `ANH_KHACHSAN #6`  (KS #2): `hotel_02/cover.jpg` (THE WESTIN DUBAI!) -> `assets/images/properties/demo_villa_garden_1.jpg`
--         * `ANH_KHACHSAN #11` (KS #3): `hotel_03/cover.jpg` (unverified lobby crest) -> `assets/images/properties/demo_heritage_boutique_1.jpg`
--         * `ANH_KHACHSAN #16` (KS #4): `hotel_04/cover.jpg` (urban condo pool deck) -> `assets/images/properties/demo_resort_beach_1.jpg`
--     - Deduplicates all 6 public room main photos (`ANH_LOAI_PHONG`, `LP #1..#6`, `La_Anh_Chinh = 1`)
--       using EXISTING unbranded BookingOne project-owned illustrative assets on disk, resolving
--       `sys.catalog.duplicate_room_photos` (6 rooms / 2 MD5 groups -> 0 rooms / 0 duplicate groups)
--       AND fixing bed/context mismatches (Twin room shows 2 beds; Q.3 Luxury Suite no longer shows ocean):
--         * `ANH_LOAI_PHONG #1`  (LP #1 Superior Twin, 2 beds) : `room_001/main.jpg` -> `assets/images/rooms/demo_room_family_connecting_1.jpg` (md5 faeeda7d85)
--         * `ANH_LOAI_PHONG #3`  (LP #2 Deluxe Double, 1 bed)  : keep `assets/images/rooms/room_002/main.jpg`                                   (md5 4da7c0925b)
--         * `ANH_LOAI_PHONG #5`  (LP #3 Luxury Suite, Q.3 HCM) : `room_003/main.jpg` -> `assets/images/rooms/demo_room_indochine_deluxe_1.jpg`  (md5 2c49dafc11)
--         * `ANH_LOAI_PHONG #7`  (LP #4 Lake View Room, HN)    : `room_004/main.jpg` -> `assets/images/rooms/hn_suite.jpg`                      (md5 f9e9fc0674)
--         * `ANH_LOAI_PHONG #9`  (LP #5 Ocean Deluxe, Mỹ Khê)  : keep `assets/images/rooms/room_005/main.jpg`                                   (md5 f19eb7e19d)
--         * `ANH_LOAI_PHONG #11` (LP #6 Beach Suite, Mỹ Khê)   : `room_006/main.jpg` -> `assets/images/rooms/demo_room_garden_villa_1.jpg`      (md5 15125f7a77)
--     - Updates `Mo_Ta` on ALL 4 `ANH_KHACHSAN` rows (`KS #1..#4`) and ALL 12 `ANH_LOAI_PHONG`
--       rows (`LP #1..#6`) with transparent illustrative project disclosure:
--       `[Ảnh minh họa nội bộ đồ án — chờ ảnh đối tác xác thực]`.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+07:00';
USE `ql_datphongkhachsan`;

-- -----------------------------------------------------------------------------
-- Step 1: Idempotent Non-Destructive DDL (runs BEFORE transaction — DDL auto-commits)
-- -----------------------------------------------------------------------------
ALTER TABLE `ANH_KHACHSAN`
    ADD COLUMN IF NOT EXISTS `Mo_Ta` VARCHAR(255) DEFAULT NULL
    COMMENT 'Chú thích nguồn/tính chất ảnh khách sạn (ảnh minh họa nội bộ hay ảnh đối tác xác thực)'
    AFTER `Thu_Tu_Hien_Thi`;

ALTER TABLE `ANH_LOAI_PHONG`
    ADD COLUMN IF NOT EXISTS `Mo_Ta` VARCHAR(255) DEFAULT NULL
    COMMENT 'Chú thích nguồn/tính chất ảnh loại phòng (ảnh minh họa nội bộ hay ảnh đối tác xác thực)'
    AFTER `Thu_Tu_Hien_Thi`;

-- -----------------------------------------------------------------------------
-- Step 2: Atomic DML Updates for Reference Coordinates & Honest Media Remediation
-- -----------------------------------------------------------------------------
START TRANSACTION;

-- 2A. District/Area Reference Coordinates on KS #1, #2, #4 (guarded: only fills NULL/blank coords)
UPDATE `KHACHSAN`
SET    `Vi_Do`         = '10.775659',
       `Kinh_Do`       = '106.701424',
       `Nguon_Du_Lieu` = COALESCE(NULLIF(TRIM(`Nguon_Du_Lieu`), ''), 'Nội bộ đồ án BookingOne — tọa độ tham chiếu cấp quận (Quận 1, TP.HCM; chưa khảo sát GPS thương mại)')
WHERE  `Ma_Khach_San` = 1
  AND  `Trang_Thai`   = 'active'
  AND  COALESCE(`An_Danh_Muc_Chinh`, 0) = 0
  AND  (`Vi_Do` IS NULL OR TRIM(`Vi_Do`) = '' OR `Kinh_Do` IS NULL OR TRIM(`Kinh_Do`) = '');

UPDATE `KHACHSAN`
SET    `Vi_Do`         = '10.784369',
       `Kinh_Do`       = '106.684409',
       `Nguon_Du_Lieu` = COALESCE(NULLIF(TRIM(`Nguon_Du_Lieu`), ''), 'Nội bộ đồ án BookingOne — tọa độ tham chiếu cấp quận (Quận 3, TP.HCM; chưa khảo sát GPS thương mại)')
WHERE  `Ma_Khach_San` = 2
  AND  `Trang_Thai`   = 'active'
  AND  COALESCE(`An_Danh_Muc_Chinh`, 0) = 0
  AND  (`Vi_Do` IS NULL OR TRIM(`Vi_Do`) = '' OR `Kinh_Do` IS NULL OR TRIM(`Kinh_Do`) = '');

-- KS #3 already has valid Hoàn Kiếm reference coordinates (21.031399, 105.854941): preserve coords, only annotate NULL Nguon_Du_Lieu
UPDATE `KHACHSAN`
SET    `Nguon_Du_Lieu` = 'Nội bộ đồ án BookingOne — tọa độ tham chiếu khu vực (Hoàn Kiếm, Hà Nội; chưa khảo sát GPS thương mại)'
WHERE  `Ma_Khach_San` = 3
  AND  `Trang_Thai`   = 'active'
  AND  COALESCE(`An_Danh_Muc_Chinh`, 0) = 0
  AND  (`Nguon_Du_Lieu` IS NULL OR TRIM(`Nguon_Du_Lieu`) = '');

UPDATE `KHACHSAN`
SET    `Vi_Do`         = '16.059400',
       `Kinh_Do`       = '108.246200',
       `Nguon_Du_Lieu` = COALESCE(NULLIF(TRIM(`Nguon_Du_Lieu`), ''), 'Nội bộ đồ án BookingOne — tọa độ tham chiếu khu vực (biển Mỹ Khê, Đà Nẵng; chưa khảo sát GPS thương mại)')
WHERE  `Ma_Khach_San` = 4
  AND  `Trang_Thai`   = 'active'
  AND  COALESCE(`An_Danh_Muc_Chinh`, 0) = 0
  AND  (`Vi_Do` IS NULL OR TRIM(`Vi_Do`) = '' OR `Kinh_Do` IS NULL OR TRIM(`Kinh_Do`) = '');

-- 2B. Hotel Cover Remediation & Transparent Captions (`ANH_KHACHSAN` for KS #1..#4)
UPDATE `ANH_KHACHSAN`
SET    `Mo_Ta` = '[Ảnh minh họa nội bộ đồ án — chờ ảnh đối tác xác thực] Phối cảnh 3D không gian sảnh khách sạn khu vực Quận 1, TP.HCM.'
WHERE  `Ma_Anh` = 1 AND `Ma_Khach_San` = 1;

UPDATE `ANH_KHACHSAN`
SET    `Duong_Dan_Anh` = 'assets/images/properties/demo_villa_garden_1.jpg',
       `Mo_Ta`         = '[Ảnh minh họa nội bộ đồ án — chờ ảnh đối tác xác thực] Ảnh minh họa không gắn thương hiệu (thay ảnh cũ sai ngữ cảnh The Westin Dubai).'
WHERE  `Ma_Anh` = 6 AND `Ma_Khach_San` = 2;

UPDATE `ANH_KHACHSAN`
SET    `Duong_Dan_Anh` = 'assets/images/properties/demo_heritage_boutique_1.jpg',
       `Mo_Ta`         = '[Ảnh minh họa nội bộ đồ án — chờ ảnh đối tác xác thực] Ảnh minh họa phong cách di sản khu vực Hoàn Kiếm, Hà Nội.'
WHERE  `Ma_Anh` = 11 AND `Ma_Khach_San` = 3;

UPDATE `ANH_KHACHSAN`
SET    `Duong_Dan_Anh` = 'assets/images/properties/demo_resort_beach_1.jpg',
       `Mo_Ta`         = '[Ảnh minh họa nội bộ đồ án — chờ ảnh đối tác xác thực] Ảnh minh họa khu nghỉ dưỡng ven biển Mỹ Khê, Đà Nẵng.'
WHERE  `Ma_Anh` = 16 AND `Ma_Khach_San` = 4;

-- 2C. Public Room Main Photo Deduplication & Contextual Alignment (`ANH_LOAI_PHONG` LP #1..#6)
--     Eliminates all exact-MD5 collisions among public LP #1..#6 (6 distinct verified unbranded assets)
UPDATE `ANH_LOAI_PHONG`
SET    `Duong_Dan_Anh` = 'assets/images/rooms/demo_room_family_connecting_1.jpg',
       `Mo_Ta`         = '[Ảnh minh họa nội bộ đồ án — chờ ảnh đối tác xác thực] Minh họa phòng 2 giường (Superior Twin).'
WHERE  `Ma_Anh` = 1 AND `Ma_Loai_Phong` = 1 AND `La_Anh_Chinh` = 1;

UPDATE `ANH_LOAI_PHONG`
SET    `Mo_Ta` = '[Ảnh minh họa nội bộ đồ án — chờ ảnh đối tác xác thực] Minh họa phòng đôi tiêu chuẩn khu vực trung tâm (Deluxe Double).'
WHERE  `Ma_Anh` = 3 AND `Ma_Loai_Phong` = 2 AND `La_Anh_Chinh` = 1;

UPDATE `ANH_LOAI_PHONG`
SET    `Duong_Dan_Anh` = 'assets/images/rooms/demo_room_indochine_deluxe_1.jpg',
       `Mo_Ta`         = '[Ảnh minh họa nội bộ đồ án — chờ ảnh đối tác xác thực] Minh họa hạng phòng Luxury Suite nội đô Quận 3 (thay ảnh view biển sai ngữ cảnh).'
WHERE  `Ma_Anh` = 5 AND `Ma_Loai_Phong` = 3 AND `La_Anh_Chinh` = 1;

UPDATE `ANH_LOAI_PHONG`
SET    `Duong_Dan_Anh` = 'assets/images/rooms/hn_suite.jpg',
       `Mo_Ta`         = '[Ảnh minh họa nội bộ đồ án — chờ ảnh đối tác xác thực] Phối cảnh 3D phòng nghỉ khu vực Hoàn Kiếm (Lake View Room).'
WHERE  `Ma_Anh` = 7 AND `Ma_Loai_Phong` = 4 AND `La_Anh_Chinh` = 1;

UPDATE `ANH_LOAI_PHONG`
SET    `Mo_Ta` = '[Ảnh minh họa nội bộ đồ án — chờ ảnh đối tác xác thực] Minh họa phòng hướng biển (Ocean Deluxe).'
WHERE  `Ma_Anh` = 9 AND `Ma_Loai_Phong` = 5 AND `La_Anh_Chinh` = 1;

UPDATE `ANH_LOAI_PHONG`
SET    `Duong_Dan_Anh` = 'assets/images/rooms/demo_room_garden_villa_1.jpg',
       `Mo_Ta`         = '[Ảnh minh họa nội bộ đồ án — chờ ảnh đối tác xác thực] Minh họa hạng phòng nghỉ dưỡng sân vườn ven biển (Beach Suite).'
WHERE  `Ma_Anh` = 11 AND `Ma_Loai_Phong` = 6 AND `La_Anh_Chinh` = 1;

-- 2D. Transparent Illustrative Notice on all 6 secondary room gallery rows (`La_Anh_Chinh = 0`) of LP #1..#6
UPDATE `ANH_LOAI_PHONG`
SET    `Mo_Ta` = '[Ảnh minh họa nội bộ đồ án — chờ ảnh đối tác xác thực] Ảnh góc phụ minh họa nội thất phòng.'
WHERE  `Ma_Loai_Phong` IN (1, 2, 3, 4, 5, 6)
  AND  `La_Anh_Chinh` = 0;

COMMIT;

-- -----------------------------------------------------------------------------
-- Post-Execution Verification Queries (Read-only summary)
-- -----------------------------------------------------------------------------
SELECT Ma_Khach_San, Ten_Khach_San, Dia_Chi, Vi_Do, Kinh_Do, Nguon_Du_Lieu
FROM   KHACHSAN
WHERE  Ma_Khach_San IN (1, 2, 3, 4)
ORDER  BY Ma_Khach_San;

SELECT Ma_Anh, Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Mo_Ta
FROM   ANH_KHACHSAN
WHERE  Ma_Khach_San IN (1, 2, 3, 4)
ORDER  BY Ma_Khach_San, Ma_Anh;

SELECT Ma_Anh, Ma_Loai_Phong, Duong_Dan_Anh, La_Anh_Chinh, Mo_Ta
FROM   ANH_LOAI_PHONG
WHERE  Ma_Loai_Phong IN (1, 2, 3, 4, 5, 6)
ORDER  BY Ma_Loai_Phong, La_Anh_Chinh DESC, Ma_Anh;
