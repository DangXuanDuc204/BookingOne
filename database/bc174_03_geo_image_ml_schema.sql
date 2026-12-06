-- ============================================================================
-- BC174 Stage 2A Migration 03: Geo Provenance & 33 OSM Verified Coordinates
--                              (WR-SRCH-006), Image Rights Governance Table &
--                              IMG-GOV-P1-01/P1-02 Remediation, and Partner
--                              Consented ML Price Staging Schema (WR-AI-010)
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% ADDITIVE & IDEMPOTENT (ZERO DROP, ZERO fabricated coords or
--             ML prices, ZERO mutations on the 21 unverified/approximate hotels)
-- Sources   : evidence/bc174/04_ml_map_catalog/verified_coordinates_candidates.json
--             evidence/bc174/04_ml_map_catalog/BC174_ML_MAP_CATALOG_AUDIT.json
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- SECTION 1: KHACHSAN — Additive Coordinate Provenance Columns (WR-SRCH-006)
-- ----------------------------------------------------------------------------

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(COLUMN_NAME) = 'nguon_toa_do';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHACHSAN ADD COLUMN Nguon_Toa_Do VARCHAR(160) NULL DEFAULT NULL COMMENT ''Coordinate verification source (e.g. OpenStreetMap Nominatim (ODbL), partner_pin)'' AFTER Muc_Do_Chinh_Xac_Toa_Do',
    'SELECT ''SKIP: KHACHSAN.Nguon_Toa_Do already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(COLUMN_NAME) = 'osm_id';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHACHSAN ADD COLUMN Osm_Id VARCHAR(40) NULL DEFAULT NULL COMMENT ''OpenStreetMap element reference (node/way/relation + numeric id)'' AFTER Nguon_Toa_Do',
    'SELECT ''SKIP: KHACHSAN.Osm_Id already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(COLUMN_NAME) = 'ngay_xac_minh_toa_do';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHACHSAN ADD COLUMN Ngay_Xac_Minh_Toa_Do DATETIME NULL DEFAULT NULL COMMENT ''Timestamp when exact hotel coordinate was verified'' AFTER Osm_Id',
    'SELECT ''SKIP: KHACHSAN.Ngay_Xac_Minh_Toa_Do already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(INDEX_NAME) = 'idx_ks_osm_id';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_ks_osm_id ON KHACHSAN (Osm_Id)',
    'SELECT ''SKIP: idx_ks_osm_id already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- SECTION 2: Update ONLY the exact 33 VERIFIED_EXACT_MATCH OSM Hotels
--            (54 estimated -> 21 remaining estimated; 12 STREET_OR_WARD_APPROX
--             + 9 UNVERIFIED_KEEP_CENTROID strictly remain Toa_Do_Uoc_Luong=1)
-- ----------------------------------------------------------------------------

-- #01 KS#227: Muong Thanh Luxury Bac Giang (way/1050691171)
UPDATE KHACHSAN
SET Vi_Do = '21.282202', Kinh_Do = '106.203075', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/1050691171', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 227 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '21.282202' OR Kinh_Do <> '106.203075' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/1050691171' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #02 KS#228: Muong Thanh Luxury Bac Ninh (way/964416579)
UPDATE KHACHSAN
SET Vi_Do = '21.183227', Kinh_Do = '106.066131', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/964416579', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 228 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '21.183227' OR Kinh_Do <> '106.066131' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/964416579' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #03 KS#229: Muong Thanh Luxury Ca Mau (way/1060318605)
UPDATE KHACHSAN
SET Vi_Do = '9.189419', Kinh_Do = '105.141255', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/1060318605', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 229 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '9.189419' OR Kinh_Do <> '105.141255' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/1060318605' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #04 KS#230: Muong Thanh Luxury Can Tho (way/455256288)
UPDATE KHACHSAN
SET Vi_Do = '10.042431', Kinh_Do = '105.790168', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/455256288', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 230 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '10.042431' OR Kinh_Do <> '105.790168' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/455256288' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #05 KS#231: Muong Thanh Luxury Cao Bang (way/1149062825)
UPDATE KHACHSAN
SET Vi_Do = '22.662675', Kinh_Do = '106.259578', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/1149062825', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 231 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '22.662675' OR Kinh_Do <> '106.259578' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/1149062825' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #06 KS#232: Muong Thanh Grand Quang Nam (node/5167300634)
UPDATE KHACHSAN
SET Vi_Do = '15.561084', Kinh_Do = '108.486831', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'node/5167300634', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 232 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '15.561084' OR Kinh_Do <> '108.486831' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'node/5167300634' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #07 KS#235: Muong Thanh Luxury Buon Ma Thuot (way/1151316824)
UPDATE KHACHSAN
SET Vi_Do = '12.692798', Kinh_Do = '108.063072', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/1151316824', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 235 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '12.692798' OR Kinh_Do <> '108.063072' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/1151316824' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #08 KS#238: Muong Thanh Grand Gia Lai (way/1342195685)
UPDATE KHACHSAN
SET Vi_Do = '13.970603', Kinh_Do = '108.015734', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/1342195685', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 238 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '13.970603' OR Kinh_Do <> '108.015734' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/1342195685' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #09 KS#240: Muong Thanh Grand Ha Noi (way/905067707)
UPDATE KHACHSAN
SET Vi_Do = '20.969436', Kinh_Do = '105.826960', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/905067707', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 240 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '20.969436' OR Kinh_Do <> '105.826960' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/905067707' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #10 KS#241: Muong Thanh Grand Ha Noi Centre (way/704147367)
UPDATE KHACHSAN
SET Vi_Do = '21.023313', Kinh_Do = '105.847631', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/704147367', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 241 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '21.023313' OR Kinh_Do <> '105.847631' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/704147367' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #11 KS#242: Muong Thanh Grand Xa La (way/938437580)
UPDATE KHACHSAN
SET Vi_Do = '20.960541', Kinh_Do = '105.791878', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/938437580', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 242 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '20.960541' OR Kinh_Do <> '105.791878' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/938437580' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #12 KS#243: Muong Thanh Grand Ha Tinh (node/12887963201)
UPDATE KHACHSAN
SET Vi_Do = '18.051726', Kinh_Do = '106.355765', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'node/12887963201', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 243 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '18.051726' OR Kinh_Do <> '106.355765' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'node/12887963201' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #13 KS#247: Muong Thanh Luxury Nha Trang (way/232453953)
UPDATE KHACHSAN
SET Vi_Do = '12.236536', Kinh_Do = '109.196494', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/232453953', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 247 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '12.236536' OR Kinh_Do <> '109.196494' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/232453953' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #14 KS#248: Muong Thanh Luxury Vien Trieu (way/777337269)
UPDATE KHACHSAN
SET Vi_Do = '12.273993', Kinh_Do = '109.201355', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/777337269', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 248 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '12.273993' OR Kinh_Do <> '109.201355' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/777337269' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #15 KS#250: Muong Thanh Holiday Da Lat (node/1152347479)
UPDATE KHACHSAN
SET Vi_Do = '11.943752', Kinh_Do = '108.439997', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'node/1152347479', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 250 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '11.943752' OR Kinh_Do <> '108.439997' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'node/1152347479' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #16 KS#252: Muong Thanh Luxury Lang Son (way/718902594)
UPDATE KHACHSAN
SET Vi_Do = '21.852913', Kinh_Do = '106.768543', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/718902594', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 252 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '21.852913' OR Kinh_Do <> '106.768543' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/718902594' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #17 KS#254: Muong Thanh Sa Pa (node/4198265989)
UPDATE KHACHSAN
SET Vi_Do = '22.337946', Kinh_Do = '103.848329', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'node/4198265989', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 254 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '22.337946' OR Kinh_Do <> '103.848329' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'node/4198265989' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #18 KS#258: Muong Thanh Grand Hoang Mai (Nghe An) (node/4385155690)
UPDATE KHACHSAN
SET Vi_Do = '19.258395', Kinh_Do = '105.713674', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'node/4385155690', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 258 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '19.258395' OR Kinh_Do <> '105.713674' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'node/4385155690' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #19 KS#261: Muong Thanh Luxury Dien Lam (node/14180318427)
UPDATE KHACHSAN
SET Vi_Do = '19.143561', Kinh_Do = '105.515388', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'node/14180318427', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 261 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '19.143561' OR Kinh_Do <> '105.515388' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'node/14180318427' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #20 KS#262: Muong Thanh Luxury Song Lam (node/10300054010)
UPDATE KHACHSAN
SET Vi_Do = '18.668020', Kinh_Do = '105.673757', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'node/10300054010', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 262 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '18.668020' OR Kinh_Do <> '105.673757' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'node/10300054010' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #21 KS#263: Muong Thanh Thanh Nien Vinh (way/450192489)
UPDATE KHACHSAN
SET Vi_Do = '18.675686', Kinh_Do = '105.684151', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/450192489', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 263 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '18.675686' OR Kinh_Do <> '105.684151' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/450192489' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #22 KS#267: Muong Thanh Luxury Phu Tho (way/1454902671)
UPDATE KHACHSAN
SET Vi_Do = '21.314027', Kinh_Do = '105.392197', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/1454902671', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 267 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '21.314027' OR Kinh_Do <> '105.392197' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/1454902671' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #23 KS#269: Muong Thanh Grand Ha Long (way/674647546)
UPDATE KHACHSAN
SET Vi_Do = '20.954247', Kinh_Do = '107.022384', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/674647546', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 269 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '20.954247' OR Kinh_Do <> '107.022384' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/674647546' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #24 KS#271: Muong Thanh Luxury Ha Long Centre (relation/19730970)
UPDATE KHACHSAN
SET Vi_Do = '20.955826', Kinh_Do = '107.047721', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'relation/19730970', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 271 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '20.955826' OR Kinh_Do <> '107.047721' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'relation/19730970' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #25 KS#273: Muong Thanh Luxury Quang Ninh (relation/19032748)
UPDATE KHACHSAN
SET Vi_Do = '20.956381', Kinh_Do = '107.049178', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'relation/19032748', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 273 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '20.956381' OR Kinh_Do <> '107.049178' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'relation/19032748' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #26 KS#274: Muong Thanh Grand Quang Tri (node/4714980122)
UPDATE KHACHSAN
SET Vi_Do = '16.818936', Kinh_Do = '107.105452', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'node/4714980122', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 274 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '16.818936' OR Kinh_Do <> '107.105452' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'node/4714980122' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #27 KS#275: Muong Thanh Holiday Quang Binh (node/6447209434)
UPDATE KHACHSAN
SET Vi_Do = '17.486359', Kinh_Do = '106.626811', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'node/6447209434', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 275 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '17.486359' OR Kinh_Do <> '106.626811' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'node/6447209434' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #28 KS#278: Muong Thanh Luxury Son La (way/1028840322)
UPDATE KHACHSAN
SET Vi_Do = '21.327659', Kinh_Do = '103.912765', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/1028840322', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 278 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '21.327659' OR Kinh_Do <> '103.912765' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/1028840322' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #29 KS#279: Muong Thanh Grand Thanh Hoa (node/3525248964)
UPDATE KHACHSAN
SET Vi_Do = '19.782547', Kinh_Do = '105.777844', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'node/3525248964', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 279 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '19.782547' OR Kinh_Do <> '105.777844' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'node/3525248964' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #30 KS#280: Muong Thanh Holiday Hue (node/7127627927 — exact 38 Le Loi building)
UPDATE KHACHSAN
SET Vi_Do = '16.469496', Kinh_Do = '107.593337', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'node/7127627927', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 280 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '16.469496' OR Kinh_Do <> '107.593337' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'node/7127627927' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #31 KS#281: Muong Thanh Grand Sai Gon Centre (way/801958369)
UPDATE KHACHSAN
SET Vi_Do = '10.784197', Kinh_Do = '106.700532', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/801958369', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 281 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '10.784197' OR Kinh_Do <> '106.700532' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/801958369' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #32 KS#282: Muong Thanh Holiday Vung Tau (way/118950645)
UPDATE KHACHSAN
SET Vi_Do = '10.345951', Kinh_Do = '107.075433', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'way/118950645', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 282 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '10.345951' OR Kinh_Do <> '107.075433' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'way/118950645' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- #33 KS#284: Muong Thanh Grand Tuyen Quang (node/9937078417)
UPDATE KHACHSAN
SET Vi_Do = '21.819406', Kinh_Do = '105.214002', Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac', Nguon_Toa_Do = 'OpenStreetMap Nominatim (ODbL)',
    Osm_Id = 'node/9937078417', Ngay_Xac_Minh_Toa_Do = COALESCE(Ngay_Xac_Minh_Toa_Do, NOW())
WHERE Ma_Khach_San = 284 AND Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0
  AND (Vi_Do <> '21.819406' OR Kinh_Do <> '105.214002' OR Toa_Do_Uoc_Luong <> 0
       OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac' OR COALESCE(Nguon_Toa_Do,'') <> 'OpenStreetMap Nominatim (ODbL)'
       OR COALESCE(Osm_Id,'') <> 'node/9937078417' OR Ngay_Xac_Minh_Toa_Do IS NULL);

-- ----------------------------------------------------------------------------
-- SECTION 3: Create QUAN_TRI_BAN_QUYEN_ANH (Image Rights & SHA-256 Governance)
--            Seeded deterministically from IMAGE_LICENSES.json v2.0 by
--            run_bc174_migrations.php (0 commercial_verified by default!)
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS QUAN_TRI_BAN_QUYEN_ANH (
    Ma_Ban_Quyen BIGINT NOT NULL AUTO_INCREMENT,
    Duong_Dan_Anh VARCHAR(255) NOT NULL,
    Sha256_Hash CHAR(64) NOT NULL,
    Trang_Thai_Ban_Quyen ENUM(
        'commercial_verified',
        'academic_reference_unlicensed',
        'cc_attribution_required',
        'cc0_public_domain',
        'demo_seed',
        'pending_review',
        'rejected'
    ) NOT NULL DEFAULT 'academic_reference_unlicensed',
    Pham_Vi_Su_Dung ENUM(
        'academic_reference_unlicensed_for_commercial',
        'internal_illustrative_demo',
        'cc_attribution_required',
        'cc0_public_domain',
        'partner_contract_licensed'
    ) NOT NULL DEFAULT 'academic_reference_unlicensed_for_commercial',
    Da_Xac_Minh_Thuong_Mai TINYINT(1) NOT NULL DEFAULT 0,
    Can_Ghi_Nguon_Tac_Gia TINYINT(1) NOT NULL DEFAULT 0,
    Nguon_Goc VARCHAR(500) NULL DEFAULT NULL,
    Giay_Phep VARCHAR(255) NULL DEFAULT NULL,
    Ghi_Chu_Tac_Gia VARCHAR(500) NULL DEFAULT NULL,
    Nhom_Trung_Sha256 VARCHAR(64) NULL DEFAULT NULL,
    Trang_Thai_Trung_Lap ENUM('duy_nhat','trung_lap_can_thay','ngoai_le_chuoi_cung_chu') NOT NULL DEFAULT 'duy_nhat',
    Ma_Hop_Dong_Doi_Tac VARCHAR(120) NULL DEFAULT NULL COMMENT 'Required non-empty before commercial_verified / Da_Xac_Minh_Thuong_Mai=1',
    Duong_Dan_Chung_Tu VARCHAR(255) NULL DEFAULT NULL COMMENT 'Path inside storage_secure_partner_docs/',
    Ghi_Chu_Quan_Tri VARCHAR(500) NULL DEFAULT NULL,
    Ma_Nguoi_Duyet INT(11) NULL DEFAULT NULL,
    Ngay_Duyet DATETIME NULL DEFAULT NULL,
    Ngay_Tao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Ngay_Cap_Nhat DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_Ban_Quyen),
    UNIQUE KEY uk_qtbqa_duong_dan (Duong_Dan_Anh),
    KEY idx_qtbqa_sha256 (Sha256_Hash),
    KEY idx_qtbqa_status (Trang_Thai_Ban_Quyen, Da_Xac_Minh_Thuong_Mai),
    KEY idx_qtbqa_dup_group (Nhom_Trung_Sha256, Trang_Thai_Trung_Lap),
    CONSTRAINT fk_qtbqa_nguoiduyet FOREIGN KEY (Ma_Nguoi_Duyet) REFERENCES NGUOIDUNG (Ma_Nguoi_Dung) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- SECTION 4: IMG-GOV-P1-01 & IMG-GOV-P1-02 Remediation (Idempotent DML)
-- ----------------------------------------------------------------------------

-- 4.1 IMG-GOV-P1-01: Reset the exact 62 false-positive LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh = 1
--     flags on unlicensed public reference rooms back to 0.
UPDATE LOAI_PHONG lp
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET lp.Xac_Nhan_Quyen_Hinh_Anh = 0
WHERE lp.Xac_Nhan_Quyen_Hinh_Anh = 1
  AND ks.Trang_Thai = 'reference'
  AND ks.An_Danh_Muc_Chinh = 0
  AND lp.Ma_Loai_Phong BETWEEN 539 AND 600;

-- 4.2 IMG-GOV-P1-02: Tag honest reference/duplicate illustrative disclaimer in
--     ANH_LOAI_PHONG.Mo_Ta across all 13 cross-hotel SHA-256 duplicate room image
--     groups (23 reference ANH_LOAI_PHONG rows currently having Mo_Ta IS NULL).
UPDATE ANH_LOAI_PHONG a
INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
SET a.Mo_Ta = '[Ảnh tham khảo nội bộ đồ án — ảnh dùng chung giữa các khách sạn tham khảo, chưa xác thực bản quyền thương mại]'
WHERE a.Ma_Anh IN (
    290, 345, 868, 870, 871, 875, 879, 886, 887, 894, 896, 900,
    904, 905, 907, 908, 910, 912, 914, 915, 922, 924, 926
)
  AND ks.Trang_Thai = 'reference'
  AND ks.An_Danh_Muc_Chinh = 0
  AND (a.Mo_Ta IS NULL OR TRIM(a.Mo_Ta) = '');

-- ----------------------------------------------------------------------------
-- SECTION 5: Partner-Consented VNĐ ML Price History Staging Table (WR-AI-010)
--            Intentionally EMPTY (0 rows) — ready for future legitimate
--            partner-consented rate-card & settled-booking ingestion only.
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS LICH_SU_GIA_THI_TRUONG_DOI_TAC (
    Ma_Ban_Ghi BIGINT NOT NULL AUTO_INCREMENT,
    Ma_Khach_San INT(11) NOT NULL,
    Ma_Loai_Phong INT(11) NULL DEFAULT NULL,
    Ma_Tinh_Thanh INT(11) NOT NULL,
    Ngay_Ap_Dung DATE NOT NULL,
    La_Cuoi_Tuan TINYINT(1) NOT NULL DEFAULT 0,
    Mua_Vu ENUM('thap_diem','binh_thuong','cao_diem_he','le_tet') NOT NULL DEFAULT 'binh_thuong',
    Gia_Niem_Yet_VND DECIMAL(12,2) NOT NULL,
    Gia_Thuc_Te_VND DECIMAL(12,2) NOT NULL,
    Nguon_Du_Lieu ENUM('partner_rate_card_consented','production_gia_phong','production_booking_settled') NOT NULL,
    Ma_Ho_So_Dong_Y VARCHAR(100) NOT NULL COMMENT 'Partner consent/contract reference',
    Trang_Thai_Xac_Minh ENUM('chua_xac_minh','da_xac_minh') NOT NULL DEFAULT 'chua_xac_minh',
    Created_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_Ban_Ghi),
    KEY idx_lsgtt_ks_date (Ma_Khach_San, Ngay_Ap_Dung),
    KEY idx_lsgtt_lp_date (Ma_Loai_Phong, Ngay_Ap_Dung),
    KEY idx_lsgtt_city_season (Ma_Tinh_Thanh, Mua_Vu, Trang_Thai_Xac_Minh),
    KEY idx_lsgtt_source_verify (Nguon_Du_Lieu, Trang_Thai_Xac_Minh),
    CONSTRAINT fk_lsgtt_khachsan FOREIGN KEY (Ma_Khach_San) REFERENCES KHACHSAN (Ma_Khach_San) ON DELETE CASCADE,
    CONSTRAINT fk_lsgtt_loaiphong FOREIGN KEY (Ma_Loai_Phong) REFERENCES LOAI_PHONG (Ma_Loai_Phong) ON DELETE SET NULL,
    CONSTRAINT fk_lsgtt_tinhthanh FOREIGN KEY (Ma_Tinh_Thanh) REFERENCES TINH_THANH (Ma_Tinh_Thanh)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ANALYZE TABLE KHACHSAN, QUAN_TRI_BAN_QUYEN_ANH, LOAI_PHONG, ANH_LOAI_PHONG, LICH_SU_GIA_THI_TRUONG_DOI_TAC;

SELECT 'BC174_03_GEO_IMAGE_ML_SCHEMA_OK' AS migration_status;
