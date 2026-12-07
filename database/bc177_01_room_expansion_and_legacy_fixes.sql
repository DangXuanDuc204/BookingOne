-- ============================================================================
-- BC177 Wave 2A-1 Migration 01: Governance v2.3 Forensic Media Columns,
--                               LOAI_PHONG Official Provenance Columns,
--                               W2-PERF-01 Covering Indexes &
--                               9 Multi-Source Verified Exact Coordinates
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% ADDITIVE & IDEMPOTENT (ZERO DROP, ZERO fabricated data,
--             preserves commercial_verified=0, Xac_Nhan_Quyen_Hinh_Anh=0,
--             0/4 loyalty tiers, 46 hidden demos, Room #3, and strict
--             read-only least-privilege on bookingone_ai_ro@localhost)
-- Sources   : evidence/bc177/04_hotel_room_expansion/LEGACY_ROOMS_COORDS_WORD_AUDIT_BC177.json
--             evidence/bc177/04_hotel_room_expansion/SOUTH_NEW_HOTEL_ROOMS_BC177.json
--             evidence/bc177/04_hotel_room_expansion/NORTH_CENTRAL_NEW_HOTEL_ROOMS_BC177.json
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- SECTION 1: QUAN_TRI_BAN_QUYEN_ANH — 5 Additive Governance v2.3 Forensic
--            Provenance Columns + Index idx_qt_phan_loai_phap_y
-- ----------------------------------------------------------------------------

-- 1.1 Phan_Loai_Phap_Y
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'phan_loai_phap_y';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Phan_Loai_Phap_Y VARCHAR(40) NULL DEFAULT NULL COMMENT ''Governance v2.3 Section VII forensic class: REAL_PROPERTY_PHOTO, REAL_ROOM_PHOTO, REAL_GENERIC_ROOM_PHOTO, REAL_GENERIC_HOTEL_PHOTO, REAL_AMENITY_PHOTO, DESTINATION_PHOTO, GENERATED_GRAPHIC, AI_GENERATED_IMAGE, CGI_RENDER, WIREFRAME, SOURCE_UNKNOWN'' AFTER Vai_Tro_Anh',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Phan_Loai_Phap_Y already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.2 Tac_Gia_Anh
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'tac_gia_anh';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Tac_Gia_Anh VARCHAR(255) NULL DEFAULT NULL COMMENT ''Verified photographer or Wikimedia Commons author attribution'' AFTER Ghi_Chu_Tac_Gia',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Tac_Gia_Anh already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.3 Url_Trang_Nguon
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'url_trang_nguon';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Url_Trang_Nguon VARCHAR(500) NULL DEFAULT NULL COMMENT ''Authoritative source webpage URL (Wikimedia File page / Unsplash / Pexels)'' AFTER Nguon_Goc',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Url_Trang_Nguon already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.4 Url_Tep_Goc
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'url_tep_goc';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Url_Tep_Goc VARCHAR(500) NULL DEFAULT NULL COMMENT ''Original direct image file URL from authoritative open-licensed source'' AFTER Url_Trang_Nguon',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Url_Tep_Goc already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.5 Bang_Chung_Camera_Exif
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(COLUMN_NAME) = 'bang_chung_camera_exif';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE QUAN_TRI_BAN_QUYEN_ANH ADD COLUMN Bang_Chung_Camera_Exif VARCHAR(255) NULL DEFAULT NULL COMMENT ''Camera make/model, EXIF metadata or real-photography forensic verification note'' AFTER Url_Tep_Goc',
    'SELECT ''SKIP: QUAN_TRI_BAN_QUYEN_ANH.Bang_Chung_Camera_Exif already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.6 Index idx_qt_phan_loai_phap_y
SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh' AND LOWER(INDEX_NAME) = 'idx_qt_phan_loai_phap_y';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_qt_phan_loai_phap_y ON QUAN_TRI_BAN_QUYEN_ANH (Phan_Loai_Phap_Y)',
    'SELECT ''SKIP: idx_qt_phan_loai_phap_y already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 2: LOAI_PHONG — Additive Official Website Provenance & Reference Rate
--            Columns (Live schema has NO Gia_Co_Ban; Gia_Tham_Khao_VND stores
--            ONLY verbatim official hotel website VND rates, NEVER commercial
--            GIA_PHONG!)
-- ----------------------------------------------------------------------------

-- 2.1 Url_Nguon_Thong_So
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(COLUMN_NAME) = 'url_nguon_thong_so';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE LOAI_PHONG ADD COLUMN Url_Nguon_Thong_So VARCHAR(500) NULL DEFAULT NULL COMMENT ''Official hotel website room/catalog page URL verifying room specs'' AFTER Nguon_Xac_Minh_Du_Lieu',
    'SELECT ''SKIP: LOAI_PHONG.Url_Nguon_Thong_So already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2.2 Ngay_Xac_Minh_Thong_So
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(COLUMN_NAME) = 'ngay_xac_minh_thong_so';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE LOAI_PHONG ADD COLUMN Ngay_Xac_Minh_Thong_So DATE NULL DEFAULT NULL COMMENT ''Date when official hotel website room specs were verified'' AFTER Url_Nguon_Thong_So',
    'SELECT ''SKIP: LOAI_PHONG.Ngay_Xac_Minh_Thong_So already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2.3 Gia_Tham_Khao_VND (strictly non-commercial official reference rate; NULL when omitted)
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(COLUMN_NAME) = 'gia_tham_khao_vnd';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE LOAI_PHONG ADD COLUMN Gia_Tham_Khao_VND DECIMAL(12,2) NULL DEFAULT NULL COMMENT ''Official hotel website published VND reference rack rate ONLY when verbatim published; NULL otherwise (NEVER commercial GIA_PHONG)'' AFTER Phi_Giuong_Phu',
    'SELECT ''SKIP: LOAI_PHONG.Gia_Tham_Khao_VND already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 3: W2-PERF-01 Read-Only Covering & Lookup Indexes to Cut Filesorts
--            and MariaDB Created_tmp_disk_tables Spills on Hot Queries
-- ----------------------------------------------------------------------------

-- 3.1 LOAI_PHONG hot batch lookup ordered by (So_Nguoi_Lon_Toi_Da, Ma_Loai_Phong)
SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(INDEX_NAME) = 'idx_lp_ks_status_adults_id';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_lp_ks_status_adults_id ON LOAI_PHONG (Ma_Khach_San, Trang_Thai, So_Nguoi_Lon_Toi_Da, Ma_Loai_Phong)',
    'SELECT ''SKIP: idx_lp_ks_status_adults_id already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3.2 LOAI_PHONG deterministic hotel + room name lookup & dedup index
SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' AND LOWER(INDEX_NAME) = 'idx_lp_ks_ten_phong';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_lp_ks_ten_phong ON LOAI_PHONG (Ma_Khach_San, Ten_Loai_Phong)',
    'SELECT ''SKIP: idx_lp_ks_ten_phong already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3.3 ANH_LOAI_PHONG covering sort index (twin of idx_anhks_ks_main_order on ANH_KHACHSAN)
SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'anh_loai_phong' AND LOWER(INDEX_NAME) = 'idx_anhlp_lp_main_order';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_anhlp_lp_main_order ON ANH_LOAI_PHONG (Ma_Loai_Phong, La_Anh_Chinh, Thu_Tu_Hien_Thi)',
    'SELECT ''SKIP: idx_anhlp_lp_main_order already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3.4 KHACHSAN public catalog default ranking index (eliminates filesort on listing pages)
SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(INDEX_NAME) = 'idx_ks_public_status_rank';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_ks_public_status_rank ON KHACHSAN (An_Danh_Muc_Chinh, Trang_Thai, Noi_Bat, Diem_Danh_Gia, Ma_Khach_San)',
    'SELECT ''SKIP: idx_ks_public_status_rank already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 4: 9 Multi-Source Verified Exact Coordinates (Toa_Do_Uoc_Luong: 1 -> 0)
--            Reduces public estimated coords 20 -> 11 (285/296 = 96.28% exact).
--            Leaves the remaining 11 honestly untouched at Toa_Do_Uoc_Luong = 1.
--            Every UPDATE is idempotency-guarded (0 rows changed on Run #2).
-- ----------------------------------------------------------------------------

-- 4.1 KS#233: Mường Thanh Holiday Hội An (27.9 m agreement: Official Embed + Wikidata Q111862654 + OSM Nominatim)
UPDATE KHACHSAN
SET Vi_Do = '15.893084',
    Kinh_Do = '108.371475',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'Official Muong Thanh Embed + Wikidata Q111862654 + OSM Nominatim Reverse',
    Wikidata_Qid = 'Q111862654',
    Ngay_Xac_Minh_Toa_Do = '2026-12-07 00:00:00'
WHERE Ma_Khach_San = 233
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '15.893084'
      OR COALESCE(Kinh_Do, '') <> '108.371475'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'Official Muong Thanh Embed + Wikidata Q111862654 + OSM Nominatim Reverse'
      OR COALESCE(Wikidata_Qid, '') <> 'Q111862654'
  );

-- 4.2 KS#234: Mường Thanh Luxury Sông Hàn (22.6 m agreement: Official Embed + Wikidata Q112004628 + OSM Nominatim)
UPDATE KHACHSAN
SET Vi_Do = '16.060492',
    Kinh_Do = '108.216690',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'Official Muong Thanh Embed + Wikidata Q112004628 + OSM Nominatim Reverse',
    Wikidata_Qid = 'Q112004628',
    Ngay_Xac_Minh_Toa_Do = '2026-12-07 00:00:00'
WHERE Ma_Khach_San = 234
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '16.060492'
      OR COALESCE(Kinh_Do, '') <> '108.216690'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'Official Muong Thanh Embed + Wikidata Q112004628 + OSM Nominatim Reverse'
      OR COALESCE(Wikidata_Qid, '') <> 'Q112004628'
  );

-- 4.3 KS#245: Mường Thanh Grand Nha Trang (Wikidata Q117326071 + Official Embed + OSM Nominatim Street Match)
UPDATE KHACHSAN
SET Vi_Do = '12.290100',
    Kinh_Do = '109.205000',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'Wikidata Q117326071 + Official Muong Thanh Embed + OSM Nominatim Street Match',
    Wikidata_Qid = 'Q117326071',
    Ngay_Xac_Minh_Toa_Do = '2026-12-07 00:00:00'
WHERE Ma_Khach_San = 245
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '12.290100'
      OR COALESCE(Kinh_Do, '') <> '109.205000'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'Wikidata Q117326071 + Official Muong Thanh Embed + OSM Nominatim Street Match'
      OR COALESCE(Wikidata_Qid, '') <> 'Q117326071'
  );

-- 4.4 KS#255: Mường Thanh Cửa Đông (Wikidata Q112004346 + Official Embed + OSM Nominatim Reverse)
UPDATE KHACHSAN
SET Vi_Do = '18.686180',
    Kinh_Do = '105.699820',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'Wikidata Q112004346 + Official Muong Thanh Embed + OSM Nominatim Reverse',
    Wikidata_Qid = 'Q112004346',
    Ngay_Xac_Minh_Toa_Do = '2026-12-07 00:00:00'
WHERE Ma_Khach_San = 255
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '18.686180'
      OR COALESCE(Kinh_Do, '') <> '105.699820'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'Wikidata Q112004346 + Official Muong Thanh Embed + OSM Nominatim Reverse'
      OR COALESCE(Wikidata_Qid, '') <> 'Q112004346'
  );

-- 4.5 KS#257: Mường Thanh Grand Cửa Lò (Wikidata Q111862660 + OSM Nominatim Reverse Street Verification)
UPDATE KHACHSAN
SET Vi_Do = '18.804464',
    Kinh_Do = '105.725296',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'Wikidata Q111862660 + OSM Nominatim Reverse Street Verification',
    Wikidata_Qid = 'Q111862660',
    Ngay_Xac_Minh_Toa_Do = '2026-12-07 00:00:00'
WHERE Ma_Khach_San = 257
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '18.804464'
      OR COALESCE(Kinh_Do, '') <> '105.725296'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'Wikidata Q111862660 + OSM Nominatim Reverse Street Verification'
      OR COALESCE(Wikidata_Qid, '') <> 'Q111862660'
  );

-- 4.6 KS#260: Mường Thanh Holiday Con Cuông (Wikidata Q112004373 + Official Embed + OSM Nominatim Reverse)
UPDATE KHACHSAN
SET Vi_Do = '19.048520',
    Kinh_Do = '104.887270',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'Wikidata Q112004373 + Official Muong Thanh Embed + OSM Nominatim Reverse',
    Wikidata_Qid = 'Q112004373',
    Ngay_Xac_Minh_Toa_Do = '2026-12-07 00:00:00'
WHERE Ma_Khach_San = 260
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '19.048520'
      OR COALESCE(Kinh_Do, '') <> '104.887270'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'Wikidata Q112004373 + Official Muong Thanh Embed + OSM Nominatim Reverse'
      OR COALESCE(Wikidata_Qid, '') <> 'Q112004373'
  );

-- 4.7 KS#264: Mường Thanh Vinh (24.7 m agreement: Official Embed + Wikidata Q112004351 + OSM Nominatim Reverse)
UPDATE KHACHSAN
SET Vi_Do = '18.687831',
    Kinh_Do = '105.666319',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'Official Muong Thanh Embed + Wikidata Q112004351 + OSM Nominatim Reverse',
    Wikidata_Qid = 'Q112004351',
    Ngay_Xac_Minh_Toa_Do = '2026-12-07 00:00:00'
WHERE Ma_Khach_San = 264
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '18.687831'
      OR COALESCE(Kinh_Do, '') <> '105.666319'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'Official Muong Thanh Embed + Wikidata Q112004351 + OSM Nominatim Reverse'
      OR COALESCE(Wikidata_Qid, '') <> 'Q112004351'
  );

-- 4.8 KS#265: Mường Thanh Luxury Hà Nam (Wikidata Q111862705 + OSM Nominatim Reverse Street Verification)
UPDATE KHACHSAN
SET Vi_Do = '20.539480',
    Kinh_Do = '105.912960',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'Wikidata Q111862705 + OSM Nominatim Reverse Street Verification',
    Wikidata_Qid = 'Q111862705',
    Ngay_Xac_Minh_Toa_Do = '2026-12-07 00:00:00'
WHERE Ma_Khach_San = 265
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '20.539480'
      OR COALESCE(Kinh_Do, '') <> '105.912960'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'Wikidata Q111862705 + OSM Nominatim Reverse Street Verification'
      OR COALESCE(Wikidata_Qid, '') <> 'Q111862705'
  );

-- 4.9 KS#283: Mường Thanh Luxury Sài Gòn (Official Embed + OSM Nominatim Reverse Street Verification)
UPDATE KHACHSAN
SET Vi_Do = '10.798352',
    Kinh_Do = '106.671284',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'Official Muong Thanh Embed + OSM Nominatim Reverse Street Verification',
    Ngay_Xac_Minh_Toa_Do = '2026-12-07 00:00:00'
WHERE Ma_Khach_San = 283
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '10.798352'
      OR COALESCE(Kinh_Do, '') <> '106.671284'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'Official Muong Thanh Embed + OSM Nominatim Reverse Street Verification'
  );

SELECT 'bc177_01_room_expansion_and_legacy_fixes_done' AS migration_status;
