-- ============================================================================
-- BC162 Migration 03: Internal Operational Services & Honest Rating Sync (MAIN)
-- Target Database : ql_datphongkhachsan (MariaDB 10.4+)
-- Author          : Agent 04 (catalog-service-rating)
-- Date            : 2026-12-05 (+07:00)
-- Idempotent      : YES (safe to re-run without duplicating rows or altering newer 1-10 reviews)
-- Rollback Script : rollback_bc162_03_services_and_ratings_main.sql
--
-- HONESTY & SAFETY GUARANTEES:
--   1. ZERO fabricated reviews; ZERO blind doubling of legacy 1-5 ratings.
--   2. ZERO renaming of legacy (Demo) services (#41..#61); ZERO deleting of FK-bound records.
--   3. ZERO guessing of corrupted '?' bytes (DICHVU #24/#25, DOITAC #39 stay untouched).
--   4. ZERO mass-deletion of the 46 quarantined hidden demo hotels (KS #5..#50) or 6 hidden-hotel coupons (#6..#11).
--   5. ZERO extension/mutation of promo/coupon dates.
--   6. Internal operational services on KS #1..#4 (all DOITAC.Phuong_Thuc_Xac_Nhan='manual_admin')
--      are transparently tagged with Nguon_Xac_Minh_URL='internal://bookingone-operational-catalog'
--      ("Dịch vụ nội bộ đồ án"), strictly distinguished from external commercial partner proofs.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- PART A (DDL): Add explicit scale column DANHGIA.Thang_Diem (run BEFORE transaction)
-- All 120 existing DANHGIA rows are on the legacy 1-5 scale (So_Diem in {4, 5}),
-- so DEFAULT 5 accurately records their original scale without mutating scores.
-- ----------------------------------------------------------------------------
ALTER TABLE `DANHGIA`
    ADD COLUMN IF NOT EXISTS `Thang_Diem` TINYINT UNSIGNED NOT NULL DEFAULT 5
    COMMENT 'Thang điểm gốc (5 cho dữ liệu lịch sử 1-5; 10 cho đánh giá mới sau checkout; không nhân đôi)'
    AFTER `So_Diem`;

-- ----------------------------------------------------------------------------
-- PART B (ATOMIC DML): Rating reconciliation + Internal operational services
-- ----------------------------------------------------------------------------
START TRANSACTION;

-- B1. Ensure any review with So_Diem > 5 is explicitly marked Thang_Diem = 10
--     (Preserves future 1-10 reviews that score <= 5 and already have Thang_Diem = 10.)
UPDATE `DANHGIA`
SET `Thang_Diem` = 10
WHERE `So_Diem` > 5
  AND `Thang_Diem` <> 10;

-- B2. Reconcile stale KHACHSAN.Diem_Danh_Gia & KHACHSAN.So_Luong_Danh_Gia cache
--     on the exact 8 hotels (KS #1..#8) whose cached values diverge from active DANHGIA:
--       KS #1: 8.7 / 245 -> 5.0 / 1
--       KS #2: 9.1 / 180 -> 0.0 / 0
--       KS #3: 8.8 / 198 -> 0.0 / 0
--       KS #4: 9.2 / 320 -> 5.0 / 1
--       KS #5: 8.9 / 210 -> 0.0 / 0
--       KS #6: 8.6 / 160 -> 0.0 / 0
--       KS #7: 9.3 / 280 -> 0.0 / 0
--       KS #8: 5.8 /   4 -> 4.7 / 3
--     (All remaining 199/207 hotels KS #9..#207 already match DANHGIA 100%.)
UPDATE `KHACHSAN` k
SET
    k.`So_Luong_Danh_Gia` = (
        SELECT COUNT(*)
        FROM `DANHGIA` dg
        WHERE dg.`Ma_Khach_San` = k.`Ma_Khach_San`
          AND dg.`Trang_Thai` = 'active'
    ),
    k.`Diem_Danh_Gia` = COALESCE((
        SELECT ROUND(AVG(dg.`So_Diem`), 1)
        FROM `DANHGIA` dg
        WHERE dg.`Ma_Khach_San` = k.`Ma_Khach_San`
          AND dg.`Trang_Thai` = 'active'
    ), 0.0)
WHERE k.`Ma_Khach_San` IN (1, 2, 3, 4, 5, 6, 7, 8);

-- B3. Quarantine the 16 unverified (Demo) service links on public active KS #1..#4
--     (Zero deletions; DICHVU #41..#61 remain untouched & chua_xac_minh.)
UPDATE `KHACHSAN_DICHVU`
SET `Trang_Thai` = 'inactive'
WHERE `Ma_KS_Dich_Vu` IN (47, 48, 49, 50, 54, 55, 56, 57, 61, 62, 63, 64, 68, 71, 72, 73)
  AND `Ma_Khach_San` IN (1, 2, 3, 4)
  AND `Ma_Dich_Vu` IN (41, 42, 43, 44, 45)
  AND `Trang_Thai_Xac_Minh` = 'chua_xac_minh';

-- B4. Insert 6 clean internal operational catalog services (DICHVU #93..#98)
--     Explicitly marked with internal://bookingone-operational-catalog provenance.
INSERT INTO `DICHVU` (
    `Ma_Dich_Vu`, `Ten_Dich_Vu`, `Mo_Ta`, `Loai_Dich_Vu`, `Don_Vi_Tinh`,
    `Ma_Tien_Nghi_Lien_Ket`, `Trang_Thai`, `Nguon_Xac_Minh_URL`, `Ngay_Xac_Minh`, `Trang_Thai_Xac_Minh`
)
SELECT
    93,
    'Đưa đón sân bay nội bộ',
    'Dịch vụ xe đưa đón sân bay 1 chiều do cơ sở nội bộ đồ án cấu hình vận hành (không phải hợp đồng đối tác thương mại ngoài).',
    'di_chuyen',
    'lượt',
    NULL,
    'active',
    'internal://bookingone-operational-catalog',
    '2026-12-05',
    'da_xac_minh'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `DICHVU` WHERE `Ma_Dich_Vu` = 93);

INSERT INTO `DICHVU` (
    `Ma_Dich_Vu`, `Ten_Dich_Vu`, `Mo_Ta`, `Loai_Dich_Vu`, `Don_Vi_Tinh`,
    `Ma_Tien_Nghi_Lien_Ket`, `Trang_Thai`, `Nguon_Xac_Minh_URL`, `Ngay_Xac_Minh`, `Trang_Thai_Xac_Minh`
)
SELECT
    94,
    'Giặt ủi nhanh trong ngày',
    'Dịch vụ giặt ủi và hoàn trả trong ngày do cơ sở nội bộ đồ án cấu hình vận hành.',
    'tien_ich',
    'kg',
    NULL,
    'active',
    'internal://bookingone-operational-catalog',
    '2026-12-05',
    'da_xac_minh'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `DICHVU` WHERE `Ma_Dich_Vu` = 94);

INSERT INTO `DICHVU` (
    `Ma_Dich_Vu`, `Ten_Dich_Vu`, `Mo_Ta`, `Loai_Dich_Vu`, `Don_Vi_Tinh`,
    `Ma_Tien_Nghi_Lien_Ket`, `Trang_Thai`, `Nguon_Xac_Minh_URL`, `Ngay_Xac_Minh`, `Trang_Thai_Xac_Minh`
)
SELECT
    95,
    'Nước uống chào mừng khi nhận phòng',
    'Phục vụ nước uống chào mừng miễn phí tại sảnh khi nhận phòng (cấu hình nội bộ đồ án).',
    'an_uong',
    'lượt',
    NULL,
    'active',
    'internal://bookingone-operational-catalog',
    '2026-12-05',
    'da_xac_minh'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `DICHVU` WHERE `Ma_Dich_Vu` = 95);

INSERT INTO `DICHVU` (
    `Ma_Dich_Vu`, `Ten_Dich_Vu`, `Mo_Ta`, `Loai_Dich_Vu`, `Don_Vi_Tinh`,
    `Ma_Tien_Nghi_Lien_Ket`, `Trang_Thai`, `Nguon_Xac_Minh_URL`, `Ngay_Xac_Minh`, `Trang_Thai_Xac_Minh`
)
SELECT
    96,
    'Trả phòng muộn đến 15:00',
    'Gia hạn giờ trả phòng tiêu chuẩn đến 15:00 theo tình trạng phòng thực tế (cấu hình nội bộ đồ án).',
    'tien_ich',
    'lượt',
    NULL,
    'active',
    'internal://bookingone-operational-catalog',
    '2026-12-05',
    'da_xac_minh'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `DICHVU` WHERE `Ma_Dich_Vu` = 96);

INSERT INTO `DICHVU` (
    `Ma_Dich_Vu`, `Ten_Dich_Vu`, `Mo_Ta`, `Loai_Dich_Vu`, `Don_Vi_Tinh`,
    `Ma_Tien_Nghi_Lien_Ket`, `Trang_Thai`, `Nguon_Xac_Minh_URL`, `Ngay_Xac_Minh`, `Trang_Thai_Xac_Minh`
)
SELECT
    97,
    'Bữa sáng Buffet tiêu chuẩn',
    'Bữa sáng buffet tiêu chuẩn đã bao gồm trong giá phòng của cơ sở nội bộ đồ án (liên kết tiện nghi Bữa sáng #8 để chống tính phí trùng).',
    'an_uong',
    'suất/ngày',
    8,
    'active',
    'internal://bookingone-operational-catalog',
    '2026-12-05',
    'da_xac_minh'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `DICHVU` WHERE `Ma_Dich_Vu` = 97);

INSERT INTO `DICHVU` (
    `Ma_Dich_Vu`, `Ten_Dich_Vu`, `Mo_Ta`, `Loai_Dich_Vu`, `Don_Vi_Tinh`,
    `Ma_Tien_Nghi_Lien_Ket`, `Trang_Thai`, `Nguon_Xac_Minh_URL`, `Ngay_Xac_Minh`, `Trang_Thai_Xac_Minh`
)
SELECT
    98,
    'Liệu trình Spa thư giãn 60 phút',
    'Liệu trình chăm sóc thư giãn 60 phút tại khu Spa của cơ sở nội bộ đồ án.',
    'thu_gian',
    'lượt',
    NULL,
    'active',
    'internal://bookingone-operational-catalog',
    '2026-12-05',
    'da_xac_minh'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `DICHVU` WHERE `Ma_Dich_Vu` = 98);

-- B5. Configure 22 internal operational KHACHSAN_DICHVU rows on KS #1..#4
--     (All 4 hotels belong to DOITAC with Phuong_Thuc_Xac_Nhan = 'manual_admin'.)
--     KS #1 (Saigon Central Hotel): #93 (300k), #94 (70k), #95 (free), #96 (200k), #97 (included)
INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 1, 93, 300000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 1 AND `Ma_Dich_Vu` = 93);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 1, 94, 70000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 1 AND `Ma_Dich_Vu` = 94);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 1, 95, 0.00, 1, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 1 AND `Ma_Dich_Vu` = 95);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 1, 96, 200000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 1 AND `Ma_Dich_Vu` = 96);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 1, 97, 0.00, 0, 1, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 1 AND `Ma_Dich_Vu` = 97);

--     KS #2 (Saigon Luxury Palace): #93 (350k), #94 (85k), #95 (free), #96 (300k), #97 (included), #98 (550k)
INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 2, 93, 350000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 2 AND `Ma_Dich_Vu` = 93);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 2, 94, 85000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 2 AND `Ma_Dich_Vu` = 94);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 2, 95, 0.00, 1, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 2 AND `Ma_Dich_Vu` = 95);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 2, 96, 300000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 2 AND `Ma_Dich_Vu` = 96);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 2, 97, 0.00, 0, 1, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 2 AND `Ma_Dich_Vu` = 97);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 2, 98, 550000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 2 AND `Ma_Dich_Vu` = 98);

--     KS #3 (Hanoi Lake View Hotel): #93 (320k), #94 (65k), #95 (free), #96 (220k), #97 (included)
INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 3, 93, 320000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 3 AND `Ma_Dich_Vu` = 93);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 3, 94, 65000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 3 AND `Ma_Dich_Vu` = 94);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 3, 95, 0.00, 1, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 3 AND `Ma_Dich_Vu` = 95);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 3, 96, 220000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 3 AND `Ma_Dich_Vu` = 96);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 3, 97, 0.00, 0, 1, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 3 AND `Ma_Dich_Vu` = 97);

--     KS #4 (Danang Beach Resort): #93 (280k), #94 (75k), #95 (free), #96 (250k), #97 (included), #98 (450k)
INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 4, 93, 280000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 4 AND `Ma_Dich_Vu` = 93);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 4, 94, 75000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 4 AND `Ma_Dich_Vu` = 94);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 4, 95, 0.00, 1, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 4 AND `Ma_Dich_Vu` = 95);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 4, 96, 250000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 4 AND `Ma_Dich_Vu` = 96);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 4, 97, 0.00, 0, 1, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 4 AND `Ma_Dich_Vu` = 97);

INSERT INTO `KHACHSAN_DICHVU` (`Ma_Khach_San`,`Ma_Dich_Vu`,`Gia_Dich_Vu`,`Mien_Phi`,`Bao_Gom_Trong_Gia_Phong`,`Ap_Dung_Tu_So_Nguoi`,`Trang_Thai`,`Nguon_Xac_Minh_URL`,`Ngay_Xac_Minh`,`Trang_Thai_Xac_Minh`)
SELECT 4, 98, 450000.00, 0, 0, 1, 'active', 'internal://bookingone-operational-catalog', '2026-12-05', 'da_xac_minh' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `KHACHSAN_DICHVU` WHERE `Ma_Khach_San` = 4 AND `Ma_Dich_Vu` = 98);

-- B6. Insert 2 Suite-level LOAI_PHONG_DICHVU overrides (anti-double-charge):
--     LP #3 (Luxury Suite @ KS #2) & LP #6 (Beach Suite @ KS #4) include #96 Late Check-out 15:00
INSERT INTO `LOAI_PHONG_DICHVU` (`Ma_Loai_Phong`, `Ma_Dich_Vu`, `Gia_Dich_Vu`, `Mien_Phi`, `Bao_Gom_Trong_Gia_Phong`, `Trang_Thai`)
SELECT 3, 96, 0.00, 0, 1, 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `LOAI_PHONG_DICHVU` WHERE `Ma_Loai_Phong` = 3 AND `Ma_Dich_Vu` = 96);

INSERT INTO `LOAI_PHONG_DICHVU` (`Ma_Loai_Phong`, `Ma_Dich_Vu`, `Gia_Dich_Vu`, `Mien_Phi`, `Bao_Gom_Trong_Gia_Phong`, `Trang_Thai`)
SELECT 6, 96, 0.00, 0, 1, 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `LOAI_PHONG_DICHVU` WHERE `Ma_Loai_Phong` = 6 AND `Ma_Dich_Vu` = 96);

COMMIT;
