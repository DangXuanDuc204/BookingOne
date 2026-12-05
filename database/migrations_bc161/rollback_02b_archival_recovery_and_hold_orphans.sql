-- =============================================================================
-- BookingOne BC161 — Rollback for OPTIONAL / NEED_APPROVAL Supplementary Patch
-- Target DB : `ql_datphongkhachsan`
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+07:00';
USE `ql_datphongkhachsan`;

START TRANSACTION;

-- R-OPT-A1: Restore pre-patch KHACHSAN #226
UPDATE `khachsan`
SET    `Ten_Khach_San`  = 'Mu?ng Thanh Luxury Ph? Qu?c',
       `Dia_Chi`        = 'L? CH1, Khu ph?c h?p B?i Tru?ng, ?p ?u?ng B?o, d?c khu Ph? Qu?c, An Giang, Vi?t Nam',
       `Loai_Hinh`      = 'Kh?ch s?n',
       `Mo_Ta_Ngan`     = 'Mu?ng Thanh Luxury Ph? Qu?c t?a l?c t?i L? CH1, Khu ph?c h?p B?i Tru?ng, ?p ?u?ng B?o, d?c khu Ph? Qu?c, An Giang, Vi?t Nam. Ngu?n d?i chi?u ch?nh th?c t? h? th?ng kh?ch s?n Mu?ng Thanh.',
       `Mo_Ta_Chi_Tiet` = 'Mu?ng Thanh Luxury Ph? Qu?c t?a l?c t?i L? CH1, Khu ph?c h?p B?i Tru?ng, ?p ?u?ng B?o, d?c khu Ph? Qu?c, An Giang, Vi?t Nam. Ngu?n d?i chi?u ch?nh th?c t? h? th?ng kh?ch s?n Mu?ng Thanh.'
WHERE  `Ma_Khach_San` = 226;

-- R-OPT-A2: Restore pre-patch LOAI_PHONG #256..#259
UPDATE `loai_phong`
SET    `Ten_Loai_Phong` = 'Ph?ng Deluxe King',
       `Loai_Giuong`    = '1 giu?ng King',
       `Mo_Ta_Ngan`     = 'Ph?ng Deluxe King t?i Mu?ng Thanh Luxury Ph? Qu?c.'
WHERE  `Ma_Loai_Phong` = 256;

UPDATE `loai_phong`
SET    `Ten_Loai_Phong` = 'Ph?ng Executive Suite',
       `Loai_Giuong`    = '1 giu?ng King + ph?ng kh?ch',
       `Mo_Ta_Ngan`     = 'Ph?ng Executive Suite t?i Mu?ng Thanh Luxury Ph? Qu?c.'
WHERE  `Ma_Loai_Phong` = 257;

UPDATE `loai_phong`
SET    `Ten_Loai_Phong` = 'Ph?ng Deluxe Twin',
       `Loai_Giuong`    = '2 giu?ng don',
       `Mo_Ta_Ngan`     = 'Ph?ng Deluxe Twin t?i Mu?ng Thanh Luxury Ph? Qu?c.'
WHERE  `Ma_Loai_Phong` = 258;

UPDATE `loai_phong`
SET    `Ten_Loai_Phong` = 'Ph?ng Deluxe Triple',
       `Loai_Giuong`    = '1 giu?ng d?i / 2 giu?ng don',
       `Mo_Ta_Ngan`     = 'Ph?ng Deluxe Triple t?i Mu?ng Thanh Luxury Ph? Qu?c.'
WHERE  `Ma_Loai_Phong` = 259;

-- R-OPT-B: Restore LICH_SU_GIU_PHONG #102, #193, #196
INSERT IGNORE INTO `lich_su_giu_phong` (
    `Ma_Log_Giu_Phong`, `Ma_Dat_Phong`, `Ma_Khach_San`, `Ma_Loai_Phong`,
    `So_Luong_Phong`, `Hanh_Dong`, `Thoi_Han_Giu_Cho`, `Trang_Thai_Truoc`,
    `Trang_Thai_Sau`, `Nguoi_Thuc_Hien`, `Vai_Tro_Thuc_Hien`, `Ghi_Chu`, `Thoi_Diem`
)
VALUES
    (102, 460, 1, 1, 1, 'hold_confirmed', NULL, 'cho_xac_nhan', 'da_xac_nhan', 1082, 'hotel_admin', 'Đã xác nhận phòng với mã KS: HTL110OK', '2026-11-29 00:42:48'),
    (193, 461, 1, 1, 1, 'hold_cancelled_released', NULL, 'cho_xac_nhan', 'da_huy', 1085, 'operator', 'Hủy đơn & hoàn trả tồn phòng: Huy don test 114', '2026-11-29 08:12:44'),
    (196, 463, 1, 1, 1, 'hold_cancelled_released', NULL, 'cho_xac_nhan', 'da_huy', 1089, 'operator', 'Hủy đơn & hoàn trả tồn phòng: Huy don test 115', '2026-11-29 08:21:46');

-- R-OPT-C: Restore exact pre-patch bytes of DOITAC #39.Can_Cu_Hop_Tac
UPDATE `doitac`
SET    `Can_Cu_Hop_Tac` = CONVERT(UNHEX('436F20733F20763F6E2068C3936E68206E3F6920623F20426F6F6B696E674F6E6520286DC2B669207472753F6E67206B693F6D2074683F20633F6320623F29') USING utf8mb4)
WHERE  `Ma_Doi_Tac` = 39;

COMMIT;
