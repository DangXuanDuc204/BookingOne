-- ============================================================================
-- BC175 Stage 2A Migration 02: 9 Deterministic Own-Gallery Landscape Cover Swaps,
--                              #344/#345 Clean 4:3 BookingOne Placeholders,
--                              13 -> 0 Public Cross-Hotel Room SHA-256 Deduplication,
--                              Wrong-Theme Reference Room Remediation &
--                              5 Misclassified CC Rights Fixes
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% IDEMPOTENT & LEGAL-HONEST:
--             - commercial_verified / Da_Xac_Minh_Thuong_Mai strictly stays 0
--             - LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh strictly stays 0
--             - ZERO original valid disk images deleted
--             - ZERO hazard orphans reused (Westin Dubai / Tokyo Tower / Arabic bottle)
--             - Active KS #1..#4 primary room rows strictly preserved
-- Source    : evidence/bc175/04_image_catalog_audit/IMAGE_QUALITY_AUDIT_BC175.json
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- SECTION 1: 9 Deterministic Own-Gallery Landscape Cover Swaps (ANH_KHACHSAN)
--            (5 Wikimedia CC/CC0 swaps incl. KS#189 CC0 upgrade +
--             4 academic_reference_unlicensed swaps incl. KS#304 416x90 logo
--             and KS#205 1200x320 strip)
-- ----------------------------------------------------------------------------

-- Swap #1: KS#143 Caravelle Saigon (1068x1600 portrait Ma_Anh=257 -> 1600x1067 landscape Ma_Anh=258, CC BY-SA 4.0)
UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 0, Thu_Tu_Hien_Thi = 2
WHERE Ma_Anh = 257 AND Ma_Khach_San = 143
  AND (COALESCE(La_Anh_Chinh, 0) <> 0 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 2);

UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 1, Thu_Tu_Hien_Thi = 1
WHERE Ma_Anh = 258 AND Ma_Khach_San = 143
  AND (COALESCE(La_Anh_Chinh, 0) <> 1 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 1);

-- Swap #2: KS#150 Novotel Danang Premier Han River (897x1600 Ma_Anh=271 -> 1920x1280 Ma_Anh=272, CC BY 2.0)
UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 0, Thu_Tu_Hien_Thi = 2
WHERE Ma_Anh = 271 AND Ma_Khach_San = 150
  AND (COALESCE(La_Anh_Chinh, 0) <> 0 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 2);

UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 1, Thu_Tu_Hien_Thi = 1
WHERE Ma_Anh = 272 AND Ma_Khach_San = 150
  AND (COALESCE(La_Anh_Chinh, 0) <> 1 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 1);

-- Swap #3: KS#155 The Imperial Hotel Vung Tau (1536x2048 Ma_Anh=278 -> 1920x1080 Ma_Anh=279, CC BY 3.0)
UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 0, Thu_Tu_Hien_Thi = 2
WHERE Ma_Anh = 278 AND Ma_Khach_San = 155
  AND (COALESCE(La_Anh_Chinh, 0) <> 0 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 2);

UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 1, Thu_Tu_Hien_Thi = 1
WHERE Ma_Anh = 279 AND Ma_Khach_San = 155
  AND (COALESCE(La_Anh_Chinh, 0) <> 1 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 1);

-- Swap #4: KS#164 Liberty Central Saigon Citypoint (1200x1598 Ma_Anh=316 -> 1200x675 Ma_Anh=467, CC BY-SA 4.0)
UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 0, Thu_Tu_Hien_Thi = 38
WHERE Ma_Anh = 316 AND Ma_Khach_San = 164
  AND (COALESCE(La_Anh_Chinh, 0) <> 0 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 38);

UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 1, Thu_Tu_Hien_Thi = 1
WHERE Ma_Anh = 467 AND Ma_Khach_San = 164
  AND (COALESCE(La_Anh_Chinh, 0) <> 1 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 1);

-- Swap #5: KS#189 InterContinental Danang Sun Peninsula Resort (1080x1440 Ma_Anh=342 -> 1200x800 Ma_Anh=356, CC0)
UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 0, Thu_Tu_Hien_Thi = 16
WHERE Ma_Anh = 342 AND Ma_Khach_San = 189
  AND (COALESCE(La_Anh_Chinh, 0) <> 0 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 16);

UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 1, Thu_Tu_Hien_Thi = 1
WHERE Ma_Anh = 356 AND Ma_Khach_San = 189
  AND (COALESCE(La_Anh_Chinh, 0) <> 1 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 1);

-- Swap #6: KS#304 Liberty Central Nha Trang Hotel (416x90 transparent logo Ma_Anh=803 -> 1200x700 exterior Ma_Anh=804)
UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 0, Thu_Tu_Hien_Thi = 999
WHERE Ma_Anh = 803 AND Ma_Khach_San = 304
  AND (COALESCE(La_Anh_Chinh, 0) <> 0 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 999);

UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 1, Thu_Tu_Hien_Thi = 1
WHERE Ma_Anh = 804 AND Ma_Khach_San = 304
  AND (COALESCE(La_Anh_Chinh, 0) <> 1 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 1);

UPDATE ANH_KHACHSAN
SET Thu_Tu_Hien_Thi = 2
WHERE Ma_Anh = 805 AND Ma_Khach_San = 304
  AND COALESCE(Thu_Tu_Hien_Thi, 0) <> 2;

-- Swap #7: KS#205 Mercure Hai Phong (1200x320 strip Ma_Anh=520 -> 1200x800 Ma_Anh=648; demote 1200x320 strips 520..523)
UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 0, Thu_Tu_Hien_Thi = 990
WHERE Ma_Anh = 520 AND Ma_Khach_San = 205
  AND (COALESCE(La_Anh_Chinh, 0) <> 0 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 990);

UPDATE ANH_KHACHSAN
SET Thu_Tu_Hien_Thi = 991
WHERE Ma_Anh = 521 AND Ma_Khach_San = 205
  AND COALESCE(Thu_Tu_Hien_Thi, 0) <> 991;

UPDATE ANH_KHACHSAN
SET Thu_Tu_Hien_Thi = 992
WHERE Ma_Anh = 522 AND Ma_Khach_San = 205
  AND COALESCE(Thu_Tu_Hien_Thi, 0) <> 992;

UPDATE ANH_KHACHSAN
SET Thu_Tu_Hien_Thi = 993
WHERE Ma_Anh = 523 AND Ma_Khach_San = 205
  AND COALESCE(Thu_Tu_Hien_Thi, 0) <> 993;

UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 1, Thu_Tu_Hien_Thi = 1
WHERE Ma_Anh = 648 AND Ma_Khach_San = 205
  AND (COALESCE(La_Anh_Chinh, 0) <> 1 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 1);

UPDATE ANH_KHACHSAN
SET Thu_Tu_Hien_Thi = 2
WHERE Ma_Anh = 647 AND Ma_Khach_San = 205
  AND COALESCE(Thu_Tu_Hien_Thi, 0) <> 2;

UPDATE ANH_KHACHSAN
SET Thu_Tu_Hien_Thi = 3
WHERE Ma_Anh = 646 AND Ma_Khach_San = 205
  AND COALESCE(Thu_Tu_Hien_Thi, 0) <> 3;

-- Swap #8: KS#256 Mường Thanh Diễn Châu (576x768 Ma_Anh=706 -> 1200x651 Ma_Anh=707)
UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 0, Thu_Tu_Hien_Thi = 2
WHERE Ma_Anh = 706 AND Ma_Khach_San = 256
  AND (COALESCE(La_Anh_Chinh, 0) <> 0 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 2);

UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 1, Thu_Tu_Hien_Thi = 1
WHERE Ma_Anh = 707 AND Ma_Khach_San = 256
  AND (COALESCE(La_Anh_Chinh, 0) <> 1 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 1);

-- Swap #9: KS#272 Mường Thanh Luxury Hạ Long Centre II (1066x1600 Ma_Anh=731 -> 800x533 Ma_Anh=732)
UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 0, Thu_Tu_Hien_Thi = 2
WHERE Ma_Anh = 731 AND Ma_Khach_San = 272
  AND (COALESCE(La_Anh_Chinh, 0) <> 0 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 2);

UPDATE ANH_KHACHSAN
SET La_Anh_Chinh = 1, Thu_Tu_Hien_Thi = 1
WHERE Ma_Anh = 732 AND Ma_Khach_San = 272
  AND (COALESCE(La_Anh_Chinh, 0) <> 1 OR COALESCE(Thu_Tu_Hien_Thi, 0) <> 1);

-- Non-destructive gallery demotion of ultra-wide strips & tiny 222x137 thumbnail
UPDATE ANH_KHACHSAN
SET Thu_Tu_Hien_Thi = 990
WHERE Ma_Anh = 610 AND Ma_Khach_San = 211 AND COALESCE(Thu_Tu_Hien_Thi, 0) <> 990;

UPDATE ANH_KHACHSAN
SET Thu_Tu_Hien_Thi = 991
WHERE Ma_Anh = 611 AND Ma_Khach_San = 211 AND COALESCE(Thu_Tu_Hien_Thi, 0) <> 991;

UPDATE ANH_KHACHSAN
SET Thu_Tu_Hien_Thi = 990
WHERE Ma_Anh = 768 AND Ma_Khach_San = 291 AND COALESCE(Thu_Tu_Hien_Thi, 0) <> 990;

UPDATE ANH_KHACHSAN
SET Thu_Tu_Hien_Thi = 990
WHERE Ma_Anh = 795 AND Ma_Khach_San = 301 AND COALESCE(Thu_Tu_Hien_Thi, 0) <> 990;

-- ----------------------------------------------------------------------------
-- SECTION 2: Clean 4:3 BookingOne Architectural Placeholders for the 2
--            Zero-Photo Public Hotels (#344 The Reverie Saigon &
--            #345 Four Seasons Resort The Nam Hai)
-- ----------------------------------------------------------------------------

INSERT INTO ANH_KHACHSAN (Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta)
SELECT 344,
       'assets/images/placeholders/hotel_344_city_luxury.jpg',
       1,
       1,
       'Ảnh minh họa BookingOne — Khách sạn trung tâm (đang cập nhật hình ảnh từ cơ sở lưu trú).'
FROM DUAL
WHERE EXISTS (SELECT 1 FROM KHACHSAN WHERE Ma_Khach_San = 344)
  AND NOT EXISTS (
      SELECT 1 FROM ANH_KHACHSAN
      WHERE Ma_Khach_San = 344
        AND Duong_Dan_Anh = 'assets/images/placeholders/hotel_344_city_luxury.jpg'
  );

INSERT INTO ANH_KHACHSAN (Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta)
SELECT 345,
       'assets/images/placeholders/hotel_345_coastal_resort.jpg',
       1,
       1,
       'Ảnh minh họa BookingOne — Khu nghỉ dưỡng ven biển (đang cập nhật hình ảnh từ cơ sở lưu trú).'
FROM DUAL
WHERE EXISTS (SELECT 1 FROM KHACHSAN WHERE Ma_Khach_San = 345)
  AND NOT EXISTS (
      SELECT 1 FROM ANH_KHACHSAN
      WHERE Ma_Khach_San = 345
        AND Duong_Dan_Anh = 'assets/images/placeholders/hotel_345_coastal_resort.jpg'
  );

-- ----------------------------------------------------------------------------
-- SECTION 3: Resolve ALL 13 Public Cross-Hotel SHA-256 Duplicate Room Groups +
--            Wrong-Theme Reference Rooms + Intra-Hotel Public Room Duplicates
--            (Updates ONLY reference hotel room rows; active KS #1..#4 primary
--             rooms remain 100% intact; each assigned asset has unique SHA-256)
-- ----------------------------------------------------------------------------

-- Dup G01 (KS#1 active intact -> update KS#194 reference LP#209 Ma_Anh=345)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_194_209_pool_villa.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Biệt thự hồ bơi ven biển (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 345 AND a.Ma_Loai_Phong = 209 AND ks.Ma_Khach_San = 194 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_194_209_pool_villa.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Biệt thự hồ bơi ven biển (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Dup G02 (KS#2 active intact -> update KS#146 reference LP#547 Ma_Anh=868)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_146_547_city_deluxe.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Phòng Deluxe trung tâm (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 868 AND a.Ma_Loai_Phong = 547 AND ks.Ma_Khach_San = 146 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_146_547_city_deluxe.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Phòng Deluxe trung tâm (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Dup G03 (KS#3 active intact -> update KS#181 reference LP#544 Ma_Anh=894)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_181_544_river_deluxe.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Phòng Deluxe hướng sông (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 894 AND a.Ma_Loai_Phong = 544 AND ks.Ma_Khach_San = 181 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_181_544_river_deluxe.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Phòng Deluxe hướng sông (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Dup G04 (KS#4 active intact -> update KS#166 reference LP#154 Ma_Anh=290)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_166_154_garden_bungalow.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Bungalow sân vườn nghỉ dưỡng (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 290 AND a.Ma_Loai_Phong = 154 AND ks.Ma_Khach_San = 166 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_166_154_garden_bungalow.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Bungalow sân vườn nghỉ dưỡng (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Dup G05 (KS#146 vs KS#304 -> update KS#304 reference LP#594 Ma_Anh=922)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_304_594_coastal_suite.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Phòng Suite hướng biển (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 922 AND a.Ma_Loai_Phong = 594 AND ks.Ma_Khach_San = 304 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_304_594_coastal_suite.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Phòng Suite hướng biển (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Dup G06 + Wrong-Theme Fix (KS#298 Ana Mandara Dalat using ocean suite -> highland villa studio Ma_Anh=910)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_298_597_highland_villa_studio.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Biệt thự Studio cao nguyên (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 910 AND a.Ma_Loai_Phong = 597 AND ks.Ma_Khach_San = 298 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_298_597_highland_villa_studio.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Biệt thự Studio cao nguyên (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Dup G07 (KS#152 vs KS#344 -> update KS#344 reference LP#571 Ma_Anh=924)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_344_571_grand_deluxe.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Phòng Grand Deluxe trung tâm (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 924 AND a.Ma_Loai_Phong = 571 AND ks.Ma_Khach_San = 344 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_344_571_grand_deluxe.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Phòng Grand Deluxe trung tâm (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Dup G08 (KS#154 vs KS#181 -> update KS#181 reference LP#546 Ma_Anh=896)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_181_546_deluxe_suite.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Phòng Deluxe Suite trung tâm (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 896 AND a.Ma_Loai_Phong = 546 AND ks.Ma_Khach_San = 181 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_181_546_deluxe_suite.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Phòng Deluxe Suite trung tâm (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Dup G09 (KS#157 vs KS#172 -> update KS#157 reference LP#553 Ma_Anh=886)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_157_553_three_bedroom_villa.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Biệt thự 3 phòng ngủ nghỉ dưỡng (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 886 AND a.Ma_Loai_Phong = 553 AND ks.Ma_Khach_San = 157 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_157_553_three_bedroom_villa.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Biệt thự 3 phòng ngủ nghỉ dưỡng (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Dup G10 (KS#191 vs KS#201 -> update KS#201 reference LP#566 Ma_Anh=904)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_201_566_executive_room.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Phòng Executive hiện đại (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 904 AND a.Ma_Loai_Phong = 566 AND ks.Ma_Khach_San = 201 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_201_566_executive_room.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Phòng Executive hiện đại (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Dup G11 + Wrong-Theme Fix (KS#201 Hilton Đà Nẵng using mountain chalet -> urban presidential suite Ma_Anh=907)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_201_569_presidential_suite.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Presidential Suite tầm nhìn thành phố (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 907 AND a.Ma_Loai_Phong = 569 AND ks.Ma_Khach_San = 201 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_201_569_presidential_suite.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Presidential Suite tầm nhìn thành phố (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Dup G11 Intra-Hotel Cleanup (KS#298 LP#599 Ma_Anh=912 deduplicated from LP#595 Ma_Anh=908)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_298_599_highland_grande_suite.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Grande Suite cao nguyên (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 912 AND a.Ma_Loai_Phong = 599 AND ks.Ma_Khach_San = 298 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_298_599_highland_grande_suite.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Grande Suite cao nguyên (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Dup G12 (KS#201 vs KS#303 -> update KS#303 reference LP#554 Ma_Anh=914)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_303_554_resort_superior.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Phòng Superior khu nghỉ dưỡng biển (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 914 AND a.Ma_Loai_Phong = 554 AND ks.Ma_Khach_San = 303 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_303_554_resort_superior.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Phòng Superior khu nghỉ dưỡng biển (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Dup G13 (KS#303 vs KS#344 -> update KS#344 reference LP#573 Ma_Anh=926)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_344_573_junior_suite.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Phòng Junior Suite sang trọng (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 926 AND a.Ma_Loai_Phong = 573 AND ks.Ma_Khach_San = 344 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_344_573_junior_suite.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Phòng Junior Suite sang trọng (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Intra-Hotel Public Room Dup Cleanup (KS#157 LP#551 Ma_Anh=884 deduplicated from LP#550 Ma_Anh=883)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_157_551_boutique_room.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Phòng nghỉ dưỡng cổ điển ven biển (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 884 AND a.Ma_Loai_Phong = 551 AND ks.Ma_Khach_San = 157 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_157_551_boutique_room.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Phòng nghỉ dưỡng cổ điển ven biển (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- Portrait Legacy Demo Room Fix (KS#345 Four Seasons The Nam Hai LP#575 Ma_Anh=928)
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Duong_Dan_Anh = 'assets/images/placeholders/room_345_575_family_villa.jpg',
    a.Mo_Ta         = 'Ảnh minh họa BookingOne — Biệt thự gia đình ven biển (chờ hình ảnh xác thực từ cơ sở lưu trú).'
WHERE a.Ma_Anh = 928 AND a.Ma_Loai_Phong = 575 AND ks.Ma_Khach_San = 345 AND ks.Trang_Thai = 'reference'
  AND (
      a.Duong_Dan_Anh <> 'assets/images/placeholders/room_345_575_family_villa.jpg'
      OR COALESCE(a.Mo_Ta, '') <> 'Ảnh minh họa BookingOne — Biệt thự gia đình ven biển (chờ hình ảnh xác thực từ cơ sở lưu trú).'
  );

-- ----------------------------------------------------------------------------
-- SECTION 4: Fix the 5 Misclassified Wikimedia CC Rows in QUAN_TRI_BAN_QUYEN_ANH
--            (BQ#675, #682, #745, #748, #755: demo_seed -> cc_attribution_required)
-- ----------------------------------------------------------------------------

UPDATE QUAN_TRI_BAN_QUYEN_ANH
SET Trang_Thai_Ban_Quyen   = 'cc_attribution_required',
    Pham_Vi_Su_Dung        = 'cc_attribution_required',
    Can_Ghi_Nguon_Tac_Gia  = 1,
    Da_Xac_Minh_Thuong_Mai = 0,
    Ghi_Chu_Tac_Gia        = 'Wikimedia Commons — File:Hotel room Hotel Burgenland in Eisenstadt.JPG (CC BY-SA 3.0)'
WHERE Ma_Ban_Quyen = 675
  AND Duong_Dan_Anh = 'assets/images/rooms/room_012/r78_7_family.jpg'
  AND (
      Trang_Thai_Ban_Quyen <> 'cc_attribution_required'
      OR Pham_Vi_Su_Dung <> 'cc_attribution_required'
      OR Can_Ghi_Nguon_Tac_Gia <> 1
      OR Da_Xac_Minh_Thuong_Mai <> 0
      OR COALESCE(Ghi_Chu_Tac_Gia, '') <> 'Wikimedia Commons — File:Hotel room Hotel Burgenland in Eisenstadt.JPG (CC BY-SA 3.0)'
  );

UPDATE QUAN_TRI_BAN_QUYEN_ANH
SET Trang_Thai_Ban_Quyen   = 'cc_attribution_required',
    Pham_Vi_Su_Dung        = 'cc_attribution_required',
    Can_Ghi_Nguon_Tac_Gia  = 1,
    Da_Xac_Minh_Thuong_Mai = 0,
    Ghi_Chu_Tac_Gia        = 'Wikimedia Commons — File:Forest Of Hope Guest House.jpg (CC BY-SA 4.0)'
WHERE Ma_Ban_Quyen = 682
  AND Duong_Dan_Anh = 'assets/images/rooms/room_015/r78_7_family.jpg'
  AND (
      Trang_Thai_Ban_Quyen <> 'cc_attribution_required'
      OR Pham_Vi_Su_Dung <> 'cc_attribution_required'
      OR Can_Ghi_Nguon_Tac_Gia <> 1
      OR Da_Xac_Minh_Thuong_Mai <> 0
      OR COALESCE(Ghi_Chu_Tac_Gia, '') <> 'Wikimedia Commons — File:Forest Of Hope Guest House.jpg (CC BY-SA 4.0)'
  );

UPDATE QUAN_TRI_BAN_QUYEN_ANH
SET Trang_Thai_Ban_Quyen   = 'cc_attribution_required',
    Pham_Vi_Su_Dung        = 'cc_attribution_required',
    Can_Ghi_Nguon_Tac_Gia  = 1,
    Da_Xac_Minh_Thuong_Mai = 0,
    Ghi_Chu_Tac_Gia        = 'Wikimedia Commons — File:Cozy wooden cabin interior with seating area and bedroom space.jpg (CC BY 2.0)'
WHERE Ma_Ban_Quyen = 745
  AND Duong_Dan_Anh = 'assets/images/rooms/room_046/r78_7_chalet.jpg'
  AND (
      Trang_Thai_Ban_Quyen <> 'cc_attribution_required'
      OR Pham_Vi_Su_Dung <> 'cc_attribution_required'
      OR Can_Ghi_Nguon_Tac_Gia <> 1
      OR Da_Xac_Minh_Thuong_Mai <> 0
      OR COALESCE(Ghi_Chu_Tac_Gia, '') <> 'Wikimedia Commons — File:Cozy wooden cabin interior with seating area and bedroom space.jpg (CC BY 2.0)'
  );

UPDATE QUAN_TRI_BAN_QUYEN_ANH
SET Trang_Thai_Ban_Quyen   = 'cc_attribution_required',
    Pham_Vi_Su_Dung        = 'cc_attribution_required',
    Can_Ghi_Nguon_Tac_Gia  = 1,
    Da_Xac_Minh_Thuong_Mai = 0,
    Ghi_Chu_Tac_Gia        = 'Wikimedia Commons — File:Rustic wood cabin interior with dining table kitchenette and bedroom area.jpg (CC BY 2.0)'
WHERE Ma_Ban_Quyen = 748
  AND Duong_Dan_Anh = 'assets/images/rooms/room_047/r78_7_chalet.jpg'
  AND (
      Trang_Thai_Ban_Quyen <> 'cc_attribution_required'
      OR Pham_Vi_Su_Dung <> 'cc_attribution_required'
      OR Can_Ghi_Nguon_Tac_Gia <> 1
      OR Da_Xac_Minh_Thuong_Mai <> 0
      OR COALESCE(Ghi_Chu_Tac_Gia, '') <> 'Wikimedia Commons — File:Rustic wood cabin interior with dining table kitchenette and bedroom area.jpg (CC BY 2.0)'
  );

UPDATE QUAN_TRI_BAN_QUYEN_ANH
SET Trang_Thai_Ban_Quyen   = 'cc_attribution_required',
    Pham_Vi_Su_Dung        = 'cc_attribution_required',
    Can_Ghi_Nguon_Tac_Gia  = 1,
    Da_Xac_Minh_Thuong_Mai = 0,
    Ghi_Chu_Tac_Gia        = 'Wikimedia Commons — File:Modern bedroom design in a stylish hotel room featuring geometric patterns and soft linens.jpg (CC BY 2.0)'
WHERE Ma_Ban_Quyen = 755
  AND Duong_Dan_Anh = 'assets/images/rooms/room_050/r78_8_deluxe.jpg'
  AND (
      Trang_Thai_Ban_Quyen <> 'cc_attribution_required'
      OR Pham_Vi_Su_Dung <> 'cc_attribution_required'
      OR Can_Ghi_Nguon_Tac_Gia <> 1
      OR Da_Xac_Minh_Thuong_Mai <> 0
      OR COALESCE(Ghi_Chu_Tac_Gia, '') <> 'Wikimedia Commons — File:Modern bedroom design in a stylish hotel room featuring geometric patterns and soft linens.jpg (CC BY 2.0)'
  );

ANALYZE TABLE ANH_KHACHSAN, ANH_LOAI_PHONG, QUAN_TRI_BAN_QUYEN_ANH, LOAI_PHONG;

SELECT 'BC175_02_IMAGE_QUALITY_AND_RIGHTS_SYNC_OK' AS migration_status;
