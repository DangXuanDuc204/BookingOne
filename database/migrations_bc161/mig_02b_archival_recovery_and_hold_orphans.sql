-- BookingOne BC161 — Official Main Migration 02b: Archival Recovery (KS #226 + LP #256..#259) & Verified Hold Orphans
-- Source for OPT-A: D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\verified_muongthanh_batch.json
-- Strictly EXCLUDES DOITAC #39 (remains untouched / NEED_APPROVAL per zero-?-guessing rule).
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+07:00';
USE `ql_datphongkhachsan`;

START TRANSACTION;

UPDATE `khachsan`
SET    `Ten_Khach_San`  = 'Mường Thanh Luxury Phú Quốc',
       `Dia_Chi`        = 'Lô CH1, Khu phức hợp Bãi Trường, Ấp Đường Bào, đặc khu Phú Quốc, An Giang, Việt Nam',
       `Loai_Hinh`      = 'Khách sạn',
       `Mo_Ta_Ngan`     = 'Mường Thanh Luxury Phú Quốc tọa lạc tại Lô CH1, Khu phức hợp Bãi Trường, Ấp Đường Bào, đặc khu Phú Quốc, An Giang, Việt Nam. Nguồn đối chiếu chính thức từ hệ thống khách sạn Mường Thanh.',
       `Mo_Ta_Chi_Tiet` = 'Mường Thanh Luxury Phú Quốc tọa lạc tại Lô CH1, Khu phức hợp Bãi Trường, Ấp Đường Bào, đặc khu Phú Quốc, An Giang, Việt Nam. Nguồn đối chiếu chính thức từ hệ thống khách sạn Mường Thanh.'
WHERE  `Ma_Khach_San` = 226
  AND  `Slug` = 'muong-thanh-luxury-phu-quoc'
  AND  `Ten_Khach_San` LIKE '%?%';

UPDATE `loai_phong`
SET    `Ten_Loai_Phong` = 'Phòng Deluxe King',
       `Loai_Giuong`    = '1 giường King',
       `Mo_Ta_Ngan`     = 'Phòng Deluxe King tại Mường Thanh Luxury Phú Quốc.'
WHERE  `Ma_Loai_Phong` = 256 AND `Ma_Khach_San` = 226 AND `Ten_Loai_Phong` LIKE '%?%';

UPDATE `loai_phong`
SET    `Ten_Loai_Phong` = 'Phòng Executive Suite',
       `Loai_Giuong`    = '1 giường King + phòng khách',
       `Mo_Ta_Ngan`     = 'Phòng Executive Suite tại Mường Thanh Luxury Phú Quốc.'
WHERE  `Ma_Loai_Phong` = 257 AND `Ma_Khach_San` = 226 AND `Ten_Loai_Phong` LIKE '%?%';

UPDATE `loai_phong`
SET    `Ten_Loai_Phong` = 'Phòng Deluxe Twin',
       `Loai_Giuong`    = '2 giường đơn',
       `Mo_Ta_Ngan`     = 'Phòng Deluxe Twin tại Mường Thanh Luxury Phú Quốc.'
WHERE  `Ma_Loai_Phong` = 258 AND `Ma_Khach_San` = 226 AND `Ten_Loai_Phong` LIKE '%?%';

UPDATE `loai_phong`
SET    `Ten_Loai_Phong` = 'Phòng Deluxe Triple',
       `Loai_Giuong`    = '1 giường đôi / 2 giường đơn',
       `Mo_Ta_Ngan`     = 'Phòng Deluxe Triple tại Mường Thanh Luxury Phú Quốc.'
WHERE  `Ma_Loai_Phong` = 259 AND `Ma_Khach_San` = 226 AND `Ten_Loai_Phong` LIKE '%?%';

DELETE `l`
FROM `lich_su_giu_phong` `l`
LEFT JOIN `datphong` `d` ON `d`.`Ma_Dat_Phong` = `l`.`Ma_Dat_Phong`
WHERE `l`.`Ma_Log_Giu_Phong` IN (102, 193, 196)
  AND `l`.`Ma_Dat_Phong` IN (460, 461, 463)
  AND `d`.`Ma_Dat_Phong` IS NULL;

COMMIT;
