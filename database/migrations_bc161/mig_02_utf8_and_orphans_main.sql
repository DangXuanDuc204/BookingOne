-- =============================================================================
-- BookingOne BC161 — Official Main Migration 02: Lossless UTF-8 & Verified Orphans
-- Target DB    : `ql_datphongkhachsan` (Official Main Production/Thesis DB)
-- Idempotent   : YES (every UPDATE/DELETE/ALTER guarded; safe to re-run)
-- Rollback     : `rollback_02_utf8_and_orphans_main.sql`
--
-- Included Verified Changes (100% deterministic / zero '?' guessing):
--   2.1 DICHVU #62..#68 (`Don_Vi_Tinh`):
--       Lossless CP850->UTF-8 bijective fix:
--       BEFORE: 'lã░ß╗út' (HEX 6CC3A3E29691C39FE29597C3BA74)
--       AFTER : 'lượt'    (HEX 6CC6B0E1BBA374)
--       Rows  : 7
--   2.2 DICHVU #24, #25 (`Trang_Thai`):
--       Safe deactivation (`'active'` -> `'inactive'`) of 2 zero-reference test
--       rows containing irrecoverable lossy '?' bytes. Original text columns
--       (`Ten_Dich_Vu`, `Don_Vi_Tinh`) are preserved byte-for-byte intact!
--       Verified 0 FK refs across `khachsan_dichvu`, `datphong_dichvu`,
--       and `yeu_cau_dat_phong_dichvu`.
--       Rows  : 2
--   2.3 LICH_SU_YEU_CAU_HOP_TAC #25, #26:
--       Safe DELETE of 2 provably orphaned BC114/BC115 test audit log rows
--       (`Ma_Yeu_Cau IN (12, 14)` where `yeu_cau_hop_tac` has 0 rows AND
--       `Nguoi_Thuc_Hien IN (1085, 1088)` do not exist in `nguoidung` AND
--       0 dependent tables reference `lich_su_yeu_cau_hop_tac`).
--       Rows  : 2
--   2.4 HOP_DONG_DOI_TAC.`Chinh_Sach_Huy_Mac_Dinh` (DDL column DEFAULT):
--       Lossless MySQL-latin1->UTF-8 bijective fix of column DEFAULT:
--       BEFORE HEX (inner): 48C3A1C2BBC2A779206D69C3A1C2BBE280A66E207068C383C2AD207472C386C2B0C3A1C2BBE280BA63203732206769C3A1C2BBC29D3B207361752068C3A1C2BAC2A16E20686FC383C2A06E207468656F207468C3A1C2BBC28F6120746875C3A1C2BAC2AD6E20C384E28098C3A1C2BBE28098692074C383C2A163
--       AFTER  HEX (inner): 48E1BBA779206D69E1BB856E207068C3AD207472C6B0E1BB9B63203732206769E1BB9D3B207361752068E1BAA16E20686FC3A06E207468656F207468E1BB8F6120746875E1BAAD6E20C491E1BB91692074C3A163
--       AFTER  STRING     : 'Hủy miễn phí trước 72 giờ; sau hạn hoàn theo thỏa thuận đối tác'
--       Existing rows in `hop_dong_doi_tac`: 0
--
-- Explicitly UNTOUCHED in mig_02 (strict anti-guessing & history policy):
--   - `DOITAC #39.Can_Cu_Hop_Tac`: never existed uncorrupted in any SQL backup
--     (classified NEED_APPROVAL; sibling batch evidence with #79/#80/#81
--     documented in `report.md` and `optional_need_approval_archival_and_orphans.sql`).
--   - `LICH_SU_TON_PHONG #40..#57`: preserved intact per "0 deleted stock history".
--   - All protected historical bookings (#427/#429/#465), payments (#374/#375),
--     19 historical refunds (89,660,000 VND), `HOANTIEN=0`, and 14 `NGUOIDUNG`
--     accounts are 100% UNTOUCHED.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+07:00';
USE `ql_datphongkhachsan`;

-- Part A: Transactional DML (atomic rollback on any error)
START TRANSACTION;

-- 2.1 Lossless deterministic CP850->UTF-8 fix for DICHVU #62..#68 (7 rows)
UPDATE `dichvu`
SET    `Don_Vi_Tinh` = 'lượt'
WHERE  `Ma_Dich_Vu` IN (62, 63, 64, 65, 66, 67, 68)
  AND  HEX(`Don_Vi_Tinh`) = '6CC3A3E29691C39FE29597C3BA74';

-- 2.2 Safe deactivation of zero-ref lossy '?' test rows DICHVU #24 & #25 (2 rows)
--     Preserves `Ten_Dich_Vu` and `Don_Vi_Tinh` verbatim (ZERO '?' guessing).
UPDATE `dichvu`
SET    `Trang_Thai` = 'inactive'
WHERE  `Ma_Dich_Vu` IN (24, 25)
  AND  `Trang_Thai` = 'active'
  AND  NOT EXISTS (SELECT 1 FROM `khachsan_dichvu` ksdv WHERE ksdv.`Ma_Dich_Vu` = `dichvu`.`Ma_Dich_Vu`)
  AND  NOT EXISTS (SELECT 1 FROM `datphong_dichvu` dpdv WHERE dpdv.`Ma_Dich_Vu` = `dichvu`.`Ma_Dich_Vu`)
  AND  NOT EXISTS (SELECT 1 FROM `yeu_cau_dat_phong_dichvu` ycdv WHERE ycdv.`Ma_Dich_Vu` = `dichvu`.`Ma_Dich_Vu`);

-- 2.3 Safe DELETE of 2 verified orphan BC114/BC115 test rows in LICH_SU_YEU_CAU_HOP_TAC
DELETE `l`
FROM `lich_su_yeu_cau_hop_tac` `l`
LEFT JOIN `yeu_cau_hop_tac` `y` ON `y`.`Ma_Yeu_Cau` = `l`.`Ma_Yeu_Cau`
WHERE `l`.`Ma_Lich_Su` IN (25, 26)
  AND `l`.`Ma_Yeu_Cau` IN (12, 14)
  AND `y`.`Ma_Yeu_Cau` IS NULL;

COMMIT;

-- Part B: Idempotent DDL (MariaDB implicit commit boundary kept explicit)
-- 2.4 Lossless MySQL-latin1->UTF-8 fix for HOP_DONG_DOI_TAC.Chinh_Sach_Huy_Mac_Dinh DEFAULT
ALTER TABLE `hop_dong_doi_tac`
    MODIFY COLUMN `Chinh_Sach_Huy_Mac_Dinh` varchar(255)
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    NOT NULL
    DEFAULT 'Hủy miễn phí trước 72 giờ; sau hạn hoàn theo thỏa thuận đối tác';
