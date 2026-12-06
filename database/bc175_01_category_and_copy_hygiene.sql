-- ============================================================================
-- BC175 Stage 2A Migration 01: Category Index, 14 Confirmed Misclassified
--                              Non-Public Taxonomy Fixes & 9 Live Public DB
--                              Copy Hygiene Fixes
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% ADDITIVE & IDEMPOTENT (ZERO DROP, ZERO changes to the 8
--             ambiguous hotels, ZERO exposure of the 46 hidden demo hotels,
--             ZERO deletion of coupons/services, ZERO historical booking edits,
--             ZERO Tu_Dong_Ap_Dung activation, ZERO verification guard weakening)
-- Sources   : evidence/bc175/03_category_search_audit/CATEGORY_SEARCH_INTEGRITY_BC175.json
--             evidence/bc175/04_image_catalog_audit/CUSTOMER_COPY_AUDIT_BC175.json
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- SECTION 1: KHACHSAN — Composite Category/Visibility Filter Index (Guarded)
-- ----------------------------------------------------------------------------

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'khachsan'
  AND LOWER(INDEX_NAME) = 'idx_ks_loai_hinh_public';

SET @sql = IF(
    @idx_exists = 0,
    'CREATE INDEX idx_ks_loai_hinh_public ON KHACHSAN (Loai_Hinh, Trang_Thai, An_Danh_Muc_Chinh)',
    'SELECT ''SKIP: idx_ks_loai_hinh_public already exists'' AS migration_note'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 2: Exact 14 CONFIRMED_MISCLASSIFIED Non-Public Taxonomy Fixes
--            (0 public-visible hotels changed; 8 ambiguous hotels untouched;
--             all 46 hidden demo hotels strictly remain An_Danh_Muc_Chinh = 1)
-- ----------------------------------------------------------------------------

-- 2.1 Pending real property #183: Sapa Odyssey Hostel (Khách sạn -> Hostel)
UPDATE KHACHSAN
SET Loai_Hinh = 'Hostel'
WHERE Ma_Khach_San = 183
  AND Trang_Thai = 'pending'
  AND COALESCE(Loai_Hinh, '') <> 'Hostel';

-- 2.2 Pending real property #190: Vinpearl Discovery 1 Nha Trang (Khách sạn -> Resort)
UPDATE KHACHSAN
SET Loai_Hinh = 'Resort'
WHERE Ma_Khach_San = 190
  AND Trang_Thai = 'pending'
  AND COALESCE(Loai_Hinh, '') <> 'Resort';

-- 2.3 Exact 5 hidden Demo properties: 'Villa' -> 'Biệt thự' (An_Danh_Muc_Chinh = 1 stays 1)
--     IDs: #9, #22, #26, #32, #46
UPDATE KHACHSAN
SET Loai_Hinh = 'Biệt thự'
WHERE Ma_Khach_San IN (9, 22, 26, 32, 46)
  AND An_Danh_Muc_Chinh = 1
  AND COALESCE(Loai_Hinh, '') <> 'Biệt thự';

-- 2.4 Exact 7 hidden Demo properties: 'Boutique Hotel' -> 'Khách sạn' (An_Danh_Muc_Chinh = 1 stays 1)
--     IDs: #8, #12, #15, #17, #24, #31, #42
UPDATE KHACHSAN
SET Loai_Hinh = 'Khách sạn'
WHERE Ma_Khach_San IN (8, 12, 15, 17, 24, 31, 42)
  AND An_Danh_Muc_Chinh = 1
  AND COALESCE(Loai_Hinh, '') <> 'Khách sạn';

-- ----------------------------------------------------------------------------
-- SECTION 3: Exact 9 Live Public DB Copy Fixes (CUSTOMER_COPY_AUDIT_BC175.json)
--            Preserves all IDs, prices, Nguon_Xac_Minh_URL='internal://...',
--            Trang_Thai_Xac_Minh, Ma_Tien_Nghi_Lien_Ket=8, and quarantined
--            legacy demo DICHVU #41..#52.
-- ----------------------------------------------------------------------------

-- Copy Fix #1 & #2: DICHVU #93 (Ten_Dich_Vu + Mo_Ta)
UPDATE DICHVU
SET Ten_Dich_Vu = 'Đưa đón sân bay (1 chiều)',
    Mo_Ta       = 'Dịch vụ xe riêng đưa đón sân bay 1 chiều theo lịch hẹn của khách hàng.'
WHERE Ma_Dich_Vu = 93
  AND (
      COALESCE(Ten_Dich_Vu, '') <> 'Đưa đón sân bay (1 chiều)'
      OR COALESCE(Mo_Ta, '') <> 'Dịch vụ xe riêng đưa đón sân bay 1 chiều theo lịch hẹn của khách hàng.'
  );

-- Copy Fix #3: DICHVU #94 (Mo_Ta)
UPDATE DICHVU
SET Mo_Ta = 'Dịch vụ giặt ủi nhanh và giao trả trang phục trong ngày.'
WHERE Ma_Dich_Vu = 94
  AND COALESCE(Mo_Ta, '') <> 'Dịch vụ giặt ủi nhanh và giao trả trang phục trong ngày.';

-- Copy Fix #4: DICHVU #95 (Mo_Ta)
UPDATE DICHVU
SET Mo_Ta = 'Phục vụ nước uống chào mừng miễn phí tại sảnh khi khách làm thủ tục nhận phòng.'
WHERE Ma_Dich_Vu = 95
  AND COALESCE(Mo_Ta, '') <> 'Phục vụ nước uống chào mừng miễn phí tại sảnh khi khách làm thủ tục nhận phòng.';

-- Copy Fix #5: DICHVU #96 (Mo_Ta)
UPDATE DICHVU
SET Mo_Ta = 'Gia hạn giờ trả phòng tiêu chuẩn đến 15:00 tùy theo tình trạng phòng trống.'
WHERE Ma_Dich_Vu = 96
  AND COALESCE(Mo_Ta, '') <> 'Gia hạn giờ trả phòng tiêu chuẩn đến 15:00 tùy theo tình trạng phòng trống.';

-- Copy Fix #6: DICHVU #97 (Mo_Ta; preserves Ma_Tien_Nghi_Lien_Ket = 8 anti-double-charge FK)
UPDATE DICHVU
SET Mo_Ta = 'Bữa sáng buffet tiêu chuẩn tại nhà hàng khách sạn, đã bao gồm trong giá phòng.'
WHERE Ma_Dich_Vu = 97
  AND COALESCE(Mo_Ta, '') <> 'Bữa sáng buffet tiêu chuẩn tại nhà hàng khách sạn, đã bao gồm trong giá phòng.';

-- Copy Fix #7: DICHVU #98 (Mo_Ta)
UPDATE DICHVU
SET Mo_Ta = 'Liệu trình chăm sóc và thư giãn toàn thân 60 phút tại khu Spa khách sạn.'
WHERE Ma_Dich_Vu = 98
  AND COALESCE(Mo_Ta, '') <> 'Liệu trình chăm sóc và thư giãn toàn thân 60 phút tại khu Spa khách sạn.';

-- Copy Fix #8: DICHVU #66 (Mo_Ta; preserves KHACHSAN_DICHVU.Gia = NULL price-on-request)
UPDATE DICHVU
SET Mo_Ta = 'Khu vực Spa tại tầng 4; mức phí xác nhận trực tiếp theo dịch vụ khách lựa chọn.'
WHERE Ma_Dich_Vu = 66
  AND COALESCE(Mo_Ta, '') <> 'Khu vực Spa tại tầng 4; mức phí xác nhận trực tiếp theo dịch vụ khách lựa chọn.';

-- Copy Fix #9: Quarantine unused demo coupons MA_GIAM_GIA #3/#4/#5 (DEMO10/DEMO15/DEMO20)
--              without deleting rows or enabling Tu_Dong_Ap_Dung, and clean linked
--              KHUYENMAI #3 display description ("...toàn hệ thống Demo." -> BookingOne)
--              so active public coupon SOLO80K (#16) displays clean Vietnamese copy.
UPDATE MA_GIAM_GIA
SET Trang_Thai = 'inactive'
WHERE Ma_Giam_Gia IN (3, 4, 5)
  AND UPPER(Code) IN ('DEMO10', 'DEMO15', 'DEMO20')
  AND COALESCE(So_Lan_Da_Dung, 0) = 0
  AND COALESCE(Tu_Dong_Ap_Dung, 0) = 0
  AND Trang_Thai <> 'inactive';

UPDATE KHUYENMAI
SET Mo_Ta = 'Giảm giá đặt phòng mùa thu áp dụng trên toàn hệ thống BookingOne.'
WHERE Ma_Khuyen_Mai = 3
  AND COALESCE(Tu_Dong_Ap_Dung, 0) = 0
  AND COALESCE(Mo_Ta, '') <> 'Giảm giá đặt phòng mùa thu áp dụng trên toàn hệ thống BookingOne.';

ANALYZE TABLE KHACHSAN, DICHVU, MA_GIAM_GIA, KHUYENMAI;

SELECT 'BC175_01_CATEGORY_AND_COPY_HYGIENE_OK' AS migration_status;
