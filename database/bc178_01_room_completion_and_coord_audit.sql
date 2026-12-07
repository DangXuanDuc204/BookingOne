-- ============================================================================
-- BC178 Wave 2A-1 Migration 01: Honest Coordinate Audit Revert (#257, #265)
--                               & Additive Room Completion Schema Preparation
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% ADDITIVE & IDEMPOTENT (ZERO DROP, ZERO fabricated data,
--             preserves commercial_verified=0, Xac_Nhan_Quyen_Hinh_Anh=0,
--             0/4 loyalty tiers, 46 hidden demos, Room #3, and strict
--             read-only least-privilege on bookingone_ai_ro)
-- Sources   : evidence/bc178/04_maps_and_coords/MAP_COORDS_AND_ARCH_AUDIT_BC178.json
--             evidence/bc178/02_room_completion/HOTEL_ROOM_COMPLETION_MANIFEST_BC178.json
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- SECTION 1: Additive Schema Preparation (100% Backward-Compatible & Idempotent)
-- ----------------------------------------------------------------------------

-- 1.1 Add 'phuong_xa' (ward/commune precision per NQ 202/2025/QH15 2-tier DVHC)
--     to KHACHSAN.Muc_Do_Chinh_Xac_Toa_Do ENUM while preserving all existing values.
SELECT COUNT(*) INTO @enum_has_px
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'khachsan'
  AND LOWER(COLUMN_NAME) = 'muc_do_chinh_xac_toa_do'
  AND LOCATE('''phuong_xa''', COLUMN_TYPE) > 0;
SET @sql = IF(@enum_has_px = 0,
    'ALTER TABLE KHACHSAN MODIFY COLUMN Muc_Do_Chinh_Xac_Toa_Do ENUM(''chinh_xac'',''phuong_xa'',''quan_huyen'',''tinh_thanh'',''chua_xac_minh'') NOT NULL DEFAULT ''chua_xac_minh''',
    'SELECT ''SKIP: KHACHSAN.Muc_Do_Chinh_Xac_Toa_Do already includes phuong_xa'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1.2 Widen LOAI_PHONG.Chinh_Sach_Tuoi_Tre_Em from VARCHAR(255) to VARCHAR(500)
--     so verified official multi-tier child age policies (up to 349 chars in BC178)
--     store verbatim without mid-sentence truncation.
SELECT COALESCE(CHARACTER_MAXIMUM_LENGTH, 0) INTO @child_pol_len
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND LOWER(TABLE_NAME) = 'loai_phong'
  AND LOWER(COLUMN_NAME) = 'chinh_sach_tuoi_tre_em';
SET @sql = IF(@child_pol_len > 0 AND @child_pol_len < 500,
    'ALTER TABLE LOAI_PHONG MODIFY COLUMN Chinh_Sach_Tuoi_Tre_Em VARCHAR(500) NULL DEFAULT NULL',
    'SELECT ''SKIP: LOAI_PHONG.Chinh_Sach_Tuoi_Tre_Em already >= 500 chars'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 2: Honest Coordinate Audit Revert (2/9 Conflicted BC177 Hotels)
--            Keeps 7/9 confirmed exact (#233, #234, #245, #255, #260, #264, #283).
--            Reverts #257 & #265 to Toa_Do_Uoc_Luong = 1, Muc_Do_Chinh_Xac_Toa_Do = 'phuong_xa'
--            while retaining their ward-level area coordinates (avoiding 14.6 km / 32.8 km
--            city-centroid regressions) and recording exact forensic conflict notes.
--            Live public exact coords: 285 -> 283 / 296 (95.61%), estimated: 11 -> 13.
--            Every UPDATE is idempotency-guarded (0 rows changed on Run #2).
-- ----------------------------------------------------------------------------

-- 2.1 KS#257: Mường Thanh Grand Cửa Lò
--     Unresolved 1,658.9 m conflict between Official Muong Thanh embed (18.801348, 105.709884)
--     and Wikidata Q111862660 (18.804464, 105.725296); 0 named OSM POIs along Duong Binh Minh.
UPDATE KHACHSAN
SET Toa_Do_Uoc_Luong = 1,
    Muc_Do_Chinh_Xac_Toa_Do = 'phuong_xa',
    Nguon_Toa_Do = 'Wikidata Q111862660 (BC178 revert: 1,658.9m conflict vs official embed; 0 named OSM POI -> estimated)',
    Ngay_Xac_Minh_Toa_Do = '2026-12-07 00:00:00'
WHERE Ma_Khach_San = 257
  AND (
      Toa_Do_Uoc_Luong <> 1
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'phuong_xa'
      OR COALESCE(Nguon_Toa_Do, '') <> 'Wikidata Q111862660 (BC178 revert: 1,658.9m conflict vs official embed; 0 named OSM POI -> estimated)'
  );

-- 2.2 KS#265: Mường Thanh Luxury Hà Nam
--     Massive 42,346.2 m conflict between Official Muong Thanh embed (Phu Tho) and Wikidata Q111862705,
--     plus OSM Cau Hong Phu (way/167101322) proves live coord sits 312.1 m SE / south side contradicting
--     official address 'Khu Dat phia Bac Cau Hong Phu'.
UPDATE KHACHSAN
SET Toa_Do_Uoc_Luong = 1,
    Muc_Do_Chinh_Xac_Toa_Do = 'phuong_xa',
    Nguon_Toa_Do = 'Wikidata Q111862705 (BC178 revert: 42.35km conflict vs embed + 312m SE/south of Cau Hong Phu -> estimated)',
    Ngay_Xac_Minh_Toa_Do = '2026-12-07 00:00:00'
WHERE Ma_Khach_San = 265
  AND (
      Toa_Do_Uoc_Luong <> 1
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'phuong_xa'
      OR COALESCE(Nguon_Toa_Do, '') <> 'Wikidata Q111862705 (BC178 revert: 42.35km conflict vs embed + 312m SE/south of Cau Hong Phu -> estimated)'
  );

SELECT 'bc178_01_room_completion_and_coord_audit_done' AS migration_status;
