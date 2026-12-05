-- =============================================================================
-- BookingOne BC161 — Rollback 02: Restore Pre-BC161 State for Mig 02
-- Target DB    : `ql_datphongkhachsan`
-- Idempotent   : YES (byte-exact restoration using UNHEX / INSERT IGNORE)
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+07:00';
USE `ql_datphongkhachsan`;

-- Part A: Transactional DML Rollback
START TRANSACTION;

-- R2.1 Restore exact pre-BC161 bytes for DICHVU #62..#68 (`HEX 6CC3A3E29691C39FE29597C3BA74`)
UPDATE `dichvu`
SET    `Don_Vi_Tinh` = CONVERT(UNHEX('6CC3A3E29691C39FE29597C3BA74') USING utf8mb4)
WHERE  `Ma_Dich_Vu` IN (62, 63, 64, 65, 66, 67, 68)
  AND  HEX(`Don_Vi_Tinh`) = '6CC6B0E1BBA374';

-- R2.2 Restore DICHVU #24 & #25 `Trang_Thai` back to `'active'`
UPDATE `dichvu`
SET    `Trang_Thai` = 'active'
WHERE  `Ma_Dich_Vu` IN (24, 25)
  AND  `Trang_Thai` = 'inactive';

-- R2.3 Restore exact pre-BC161 rows `LICH_SU_YEU_CAU_HOP_TAC` #25 & #26
INSERT IGNORE INTO `lich_su_yeu_cau_hop_tac` (
    `Ma_Lich_Su`, `Ma_Yeu_Cau`, `Trang_Thai_Truoc`, `Trang_Thai_Sau`,
    `Hanh_Dong`, `Noi_Dung`, `Nguoi_Thuc_Hien`, `Vai_Tro_Thuc_Hien`, `Thoi_Gian`
)
VALUES
    (25, 12, 'moi_tiep_nhan', 'dang_xac_minh', 'process_dang_xac_minh', 'Dang tham dinh 114', 1085, 'operator', '2026-11-29 08:11:29'),
    (26, 14, 'moi_tiep_nhan', 'tu_choi', 'process_tu_choi', 'Tu choi ho so test 115', 1088, 'admin', '2026-11-29 08:22:17');

COMMIT;

-- Part B: Restore exact pre-BC161 column DEFAULT on HOP_DONG_DOI_TAC.Chinh_Sach_Huy_Mac_Dinh
ALTER TABLE `hop_dong_doi_tac`
    MODIFY COLUMN `Chinh_Sach_Huy_Mac_Dinh` varchar(255)
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    NOT NULL
    DEFAULT 'Há»§y miá»…n phÃ­ trÆ°á»›c 72 giá»; sau háº¡n hoÃ n theo thá»a thuáº­n Ä‘á»‘i tÃ¡c';
