-- =============================================================================
-- BookingOne BC161 — Rollback 01: Restore Original `view_khachsan_gia_thap_nhat`
-- Target DB    : `ql_datphongkhachsan`
-- Idempotent   : YES (`CREATE OR REPLACE`)
-- Captured From: Live `SHOW CREATE VIEW view_khachsan_gia_thap_nhat` pre-BC161
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+07:00';
USE `ql_datphongkhachsan`;

CREATE OR REPLACE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `view_khachsan_gia_thap_nhat` AS select `ks`.`Ma_Khach_San` AS `Ma_Khach_San`,`ks`.`Ten_Khach_San` AS `Ten_Khach_San`,`ks`.`Slug` AS `Slug`,`ks`.`Dia_Chi` AS `Dia_Chi`,`ks`.`So_Sao` AS `So_Sao`,`ks`.`Diem_Danh_Gia` AS `Diem_Danh_Gia`,`ks`.`So_Luong_Danh_Gia` AS `So_Luong_Danh_Gia`,`ks`.`Noi_Bat` AS `Noi_Bat`,`ks`.`Trang_Thai` AS `Trang_Thai`,`tt`.`Ten_Tinh_Thanh` AS `Ten_Tinh_Thanh`,min(coalesce(`gp`.`Gia_Khuyen_Mai`,`gp`.`Gia_Moi_Dem`)) AS `Gia_Thap_Nhat` from (((`khachsan` `ks` join `tinh_thanh` `tt` on(`ks`.`Ma_Tinh_Thanh` = `tt`.`Ma_Tinh_Thanh`)) left join `loai_phong` `lp` on(`ks`.`Ma_Khach_San` = `lp`.`Ma_Khach_San`)) left join `gia_phong` `gp` on(`lp`.`Ma_Loai_Phong` = `gp`.`Ma_Loai_Phong` and `gp`.`Trang_Thai` = 'active')) group by `ks`.`Ma_Khach_San`,`ks`.`Ten_Khach_San`,`ks`.`Slug`,`ks`.`Dia_Chi`,`ks`.`So_Sao`,`ks`.`Diem_Danh_Gia`,`ks`.`So_Luong_Danh_Gia`,`ks`.`Noi_Bat`,`ks`.`Trang_Thai`,`tt`.`Ten_Tinh_Thanh`;
