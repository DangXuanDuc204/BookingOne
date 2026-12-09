-- ============================================================================
-- BC181 Wave 2 Migration 01: Verified Official Coordinates (11/13)
--                            & Verified Official Room Catalogs (10/45, 50 rooms)
-- Target DB : ql_datphongkhachsan (MariaDB 10.4 / InnoDB / utf8mb4_unicode_ci)
-- Source    : evidence/bc181/03_verified_data_enrichment/VERIFIED_DATA_ENRICHMENT_MANIFEST_BC181.json
-- Safety    : 100% TRANSACTIONAL & IDEMPOTENT (0 duplicate rows on re-run).
--             - Keeps #237 & #268 untouched as Toa_Do_Uoc_Luong = 1.
--             - Strictly Trang_Thai='active', Trang_Thai_Mo_Ban='tham_khao',
--               Gia_Tham_Khao_VND=NULL, Nguon_Xac_Minh_Du_Lieu='verified_official'.
--             - ZERO writes to DATPHONG, NGUOIDUNG, DANHGIA, GIA_PHONG, PHONG_TON,
--               QUAN_TRI_BAN_QUYEN_ANH, anh_khachsan, or anh_loai_phong.
-- ============================================================================

SET NAMES utf8mb4;
SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

START TRANSACTION;

-- ----------------------------------------------------------------------------
-- SECTION 1: Verified Exact Coordinates (11/13 Estimated Public Hotels)
--            Keeps #237 (Dien Bien) & #268 (Grand Bai Chay) untouched (est=1).
-- ----------------------------------------------------------------------------

-- KS#244: Mường Thanh Luxury Xuân Thành (delta=33524.9m, osm=way/1031600632)
UPDATE KHACHSAN
SET Vi_Do = '18.629977',
    Kinh_Do = '105.808893',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'BC181 verified (way/1031600632): Official booking.muongthanh.com tight-zoom Google Maps embed (1d=3780m) cross-checked via OpenStreetMap Nominatim reverse ge...',
    Osm_Id = COALESCE(NULLIF('way/1031600632', ''), Osm_Id),
    Ngay_Xac_Minh_Toa_Do = '2026-12-08 00:00:00'
WHERE Ma_Khach_San = 244
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '18.629977'
      OR COALESCE(Kinh_Do, '') <> '105.808893'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'BC181 verified (way/1031600632): Official booking.muongthanh.com tight-zoom Google Maps embed (1d=3780m) cross-checked via OpenStreetMap Nominatim reverse ge...'
  );

-- KS#246: Mường Thanh Luxury Khánh Hòa (delta=2242.9m, osm=way/818325447)
UPDATE KHACHSAN
SET Vi_Do = '12.258914',
    Kinh_Do = '109.198249',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'BC181 verified (way/818325447): Building GPS from Mapy.com (12.2589139, 109.1982489) cross-checked via OSM Nominatim reverse geocoding onto Trần Phú / Cồn Tâ...',
    Osm_Id = COALESCE(NULLIF('way/818325447', ''), Osm_Id),
    Ngay_Xac_Minh_Toa_Do = '2026-12-08 00:00:00'
WHERE Ma_Khach_San = 246
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '12.258914'
      OR COALESCE(Kinh_Do, '') <> '109.198249'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'BC181 verified (way/818325447): Building GPS from Mapy.com (12.2589139, 109.1982489) cross-checked via OSM Nominatim reverse geocoding onto Trần Phú / Cồn Tâ...'
  );

-- KS#249: Mường Thanh Lai Châu (delta=1516.5m, osm=way/704878114)
UPDATE KHACHSAN
SET Vi_Do = '22.394530',
    Kinh_Do = '103.472811',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'BC181 verified (way/704878114): Official booking.muongthanh.com tight-zoom Google Maps embed (1d=3689m) cross-checked via OSM Nominatim reverse geocoding in...',
    Osm_Id = COALESCE(NULLIF('way/704878114', ''), Osm_Id),
    Ngay_Xac_Minh_Toa_Do = '2026-12-08 00:00:00'
WHERE Ma_Khach_San = 249
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '22.394530'
      OR COALESCE(Kinh_Do, '') <> '103.472811'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'BC181 verified (way/704878114): Official booking.muongthanh.com tight-zoom Google Maps embed (1d=3689m) cross-checked via OSM Nominatim reverse geocoding in...'
  );

-- KS#256: Mường Thanh Diễn Châu (delta=34215.8m, osm=node/4685020090)
UPDATE KHACHSAN
SET Vi_Do = '18.977800',
    Kinh_Do = '105.601100',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'BC181 verified (node/4685020090): Wikimapia building pin (18°58''40"N 105°36''04"E) cross-checked via OSM Nominatim reverse geocoding onto Quốc lộ 1, Xã Diễn C...',
    Osm_Id = COALESCE(NULLIF('node/4685020090', ''), Osm_Id),
    Ngay_Xac_Minh_Toa_Do = '2026-12-08 00:00:00'
WHERE Ma_Khach_San = 256
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '18.977800'
      OR COALESCE(Kinh_Do, '') <> '105.601100'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'BC181 verified (node/4685020090): Wikimapia building pin (18°58''40"N 105°36''04"E) cross-checked via OSM Nominatim reverse geocoding onto Quốc lộ 1, Xã Diễn C...'
  );

-- KS#257: Mường Thanh Grand Cửa Lò (delta=34.9m, osm=way/864852617)
UPDATE KHACHSAN
SET Vi_Do = '18.804539',
    Kinh_Do = '105.724974',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'BC181 verified (way/864852617): Maptons exact building GPS for 232 Bình Minh, Cửa Lò (18.804539, 105.724974) cross-checked via OSM Nominatim reverse geocodin...',
    Osm_Id = COALESCE(NULLIF('way/864852617', ''), Osm_Id),
    Ngay_Xac_Minh_Toa_Do = '2026-12-08 00:00:00'
WHERE Ma_Khach_San = 257
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '18.804539'
      OR COALESCE(Kinh_Do, '') <> '105.724974'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'BC181 verified (way/864852617): Maptons exact building GPS for 232 Bình Minh, Cửa Lò (18.804539, 105.724974) cross-checked via OSM Nominatim reverse geocodin...'
  );

-- KS#259: Mường Thanh Grand Phương Đông (delta=1394.1m, osm=way/208980565)
UPDATE KHACHSAN
SET Vi_Do = '18.667380',
    Kinh_Do = '105.684260',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'BC181 verified (way/208980565): Official booking.muongthanh.com ultra-tight Google Maps embed (1d=1124m) cross-checked via OSM Nominatim reverse geocoding at...',
    Osm_Id = COALESCE(NULLIF('way/208980565', ''), Osm_Id),
    Ngay_Xac_Minh_Toa_Do = '2026-12-08 00:00:00'
WHERE Ma_Khach_San = 259
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '18.667380'
      OR COALESCE(Kinh_Do, '') <> '105.684260'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'BC181 verified (way/208980565): Official booking.muongthanh.com ultra-tight Google Maps embed (1d=1124m) cross-checked via OSM Nominatim reverse geocoding at...'
  );

-- KS#265: Mường Thanh Luxury Hà Nam (delta=288.2m, osm=way/167101322)
UPDATE KHACHSAN
SET Vi_Do = '20.541100',
    Kinh_Do = '105.910800',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'BC181 verified (way/167101322): Wikimapia pin (20°32''28"N 105°54''39"E) cross-checked via OSM Nominatim reverse geocoding directly onto Cầu Hồng Phú, Phường P...',
    Osm_Id = COALESCE(NULLIF('way/167101322', ''), Osm_Id),
    Ngay_Xac_Minh_Toa_Do = '2026-12-08 00:00:00'
WHERE Ma_Khach_San = 265
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '20.541100'
      OR COALESCE(Kinh_Do, '') <> '105.910800'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'BC181 verified (way/167101322): Wikimapia pin (20°32''28"N 105°54''39"E) cross-checked via OSM Nominatim reverse geocoding directly onto Cầu Hồng Phú, Phường P...'
  );

-- KS#266: Mường Thanh Luxury Ninh Bình (delta=3841.8m, osm=way/841697570)
UPDATE KHACHSAN
SET Vi_Do = '20.284215',
    Kinh_Do = '105.965991',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'BC181 verified (way/841697570): Official booking.muongthanh.com tight-zoom Google Maps embed (1d=4478m) cross-checked via OSM Nominatim reverse geocoding in...',
    Osm_Id = COALESCE(NULLIF('way/841697570', ''), Osm_Id),
    Ngay_Xac_Minh_Toa_Do = '2026-12-08 00:00:00'
WHERE Ma_Khach_San = 266
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '20.284215'
      OR COALESCE(Kinh_Do, '') <> '105.965991'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'BC181 verified (way/841697570): Official booking.muongthanh.com tight-zoom Google Maps embed (1d=4478m) cross-checked via OSM Nominatim reverse geocoding in...'
  );

-- KS#270: Mường Thanh Holiday Suối Mơ (delta=551.4m, osm=relation/19730969)
UPDATE KHACHSAN
SET Vi_Do = '20.957810',
    Kinh_Do = '107.047316',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'BC181 verified (relation/19730969): Official booking.muongthanh.com pin-centered Google Maps embed (!1m14!1m8) cross-checked via OSM Nominatim reverse geocod...',
    Osm_Id = COALESCE(NULLIF('relation/19730969', ''), Osm_Id),
    Ngay_Xac_Minh_Toa_Do = '2026-12-08 00:00:00'
WHERE Ma_Khach_San = 270
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '20.957810'
      OR COALESCE(Kinh_Do, '') <> '107.047316'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'BC181 verified (relation/19730969): Official booking.muongthanh.com pin-centered Google Maps embed (!1m14!1m8) cross-checked via OSM Nominatim reverse geocod...'
  );

-- KS#272: Mường Thanh Luxury Hạ Long Centre II (delta=468.7m, osm=way/231176999)
UPDATE KHACHSAN
SET Vi_Do = '20.955864',
    Kinh_Do = '107.043801',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'BC181 verified (way/231176999): Official booking.muongthanh.com tight-zoom Google Maps embed (1d=3726m) cross-checked via OSM Nominatim reverse geocoding ont...',
    Osm_Id = COALESCE(NULLIF('way/231176999', ''), Osm_Id),
    Ngay_Xac_Minh_Toa_Do = '2026-12-08 00:00:00'
WHERE Ma_Khach_San = 272
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '20.955864'
      OR COALESCE(Kinh_Do, '') <> '107.043801'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'BC181 verified (way/231176999): Official booking.muongthanh.com tight-zoom Google Maps embed (1d=3726m) cross-checked via OSM Nominatim reverse geocoding ont...'
  );

-- KS#276: Mường Thanh Luxury Nhật Lệ (delta=92505.6m, osm=way/241574879)
UPDATE KHACHSAN
SET Vi_Do = '17.507050',
    Kinh_Do = '106.615054',
    Toa_Do_Uoc_Luong = 0,
    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',
    Nguon_Toa_Do = 'BC181 verified (way/241574879): Official booking.muongthanh.com tight-zoom Google Maps embed (1d=3805m) cross-checked via OSM Nominatim reverse geocoding ont...',
    Osm_Id = COALESCE(NULLIF('way/241574879', ''), Osm_Id),
    Ngay_Xac_Minh_Toa_Do = '2026-12-08 00:00:00'
WHERE Ma_Khach_San = 276
  AND (
      Toa_Do_Uoc_Luong <> 0
      OR COALESCE(Vi_Do, '') <> '17.507050'
      OR COALESCE(Kinh_Do, '') <> '106.615054'
      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'
      OR COALESCE(Nguon_Toa_Do, '') <> 'BC181 verified (way/241574879): Official booking.muongthanh.com tight-zoom Google Maps embed (1d=3805m) cross-checked via OSM Nominatim reverse geocoding ont...'
  );

-- ----------------------------------------------------------------------------
-- SECTION 2: Verified Official Room Types (10/45 Roomless Public Hotels, 50 Rooms)
--            Strictly tham_khao, Gia_Tham_Khao_VND = NULL, verified_official.
-- ----------------------------------------------------------------------------

-- === KS#362: Khách sạn Renaissance Riverside Sài Gòn (6 verified rooms) ===

-- Room 1: KS#362 / Deluxe City View King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    362, 'Deluxe City View King', 'Deluxe', 'ks-362-deluxe-city-view-king',
    'Phòng Deluxe 34m² hướng thành phố, 1 giường King, bàn làm việc, minibar và Wi-Fi tốc độ cao.', 34.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 362 AND Ten_Loai_Phong = 'Deluxe City View King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 362 AND Ten_Loai_Phong = 'Deluxe City View King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 2: KS#362 / Deluxe City View Twin
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    362, 'Deluxe City View Twin', 'Deluxe', 'ks-362-deluxe-city-view-twin',
    'Phòng Deluxe 34m² hướng thành phố, 2 giường đơn, bàn làm việc và phòng tắm đá cẩm thạch.', 34.00, 2, 1,
    3, '2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 362 AND Ten_Loai_Phong = 'Deluxe City View Twin'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 362 AND Ten_Loai_Phong = 'Deluxe City View Twin' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'single' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 3: KS#362 / Deluxe River View King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    362, 'Deluxe River View King', 'Deluxe', 'ks-362-deluxe-river-view-king',
    'Phòng Deluxe 34m² hướng sông Sài Gòn, 1 giường King, cửa sổ kính lớn toàn cảnh.', 34.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 362 AND Ten_Loai_Phong = 'Deluxe River View King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 362 AND Ten_Loai_Phong = 'Deluxe River View King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 4: KS#362 / Deluxe River View Twin
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    362, 'Deluxe River View Twin', 'Deluxe', 'ks-362-deluxe-river-view-twin',
    'Phòng Deluxe 34m² hướng sông Sài Gòn, 2 giường đơn và tiện nghi 5 sao chuẩn Marriott.', 34.00, 2, 1,
    3, '2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 362 AND Ten_Loai_Phong = 'Deluxe River View Twin'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 362 AND Ten_Loai_Phong = 'Deluxe River View Twin' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'single' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 5: KS#362 / R Club Room King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    362, 'R Club Room King', 'Executive', 'ks-362-r-club-room-king',
    'Phòng R Club tầng cao 34m², 1 giường King, kèm đặc quyền sử dụng Club Lounge.', 34.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 362 AND Ten_Loai_Phong = 'R Club Room King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 362 AND Ten_Loai_Phong = 'R Club Room King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 6: KS#362 / Deluxe Suite King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    362, 'Deluxe Suite King', 'Suite', 'ks-362-deluxe-suite-king',
    'Suite 64m² gồm phòng khách riêng biệt, 1 giường King, bồn tắm nằm và đặc quyền Club Lounge.', 64.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 362 AND Ten_Loai_Phong = 'Deluxe Suite King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 362 AND Ten_Loai_Phong = 'Deluxe Suite King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- === KS#371: Khách sạn & Suites JW Marriott Sài Gòn (6 verified rooms) ===

-- Room 7: KS#371 / Deluxe Guest Room King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    371, 'Deluxe Guest Room King', 'Deluxe', 'ks-371-deluxe-guest-room-king',
    'Phòng Deluxe 38m² hướng thành phố, 1 giường King, phòng tắm đá cẩm thạch có bồn tắm đứng và bồn tắm nằm.', 38.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 371 AND Ten_Loai_Phong = 'Deluxe Guest Room King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 371 AND Ten_Loai_Phong = 'Deluxe Guest Room King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 8: KS#371 / Deluxe Guest Room Twin
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    371, 'Deluxe Guest Room Twin', 'Deluxe', 'ks-371-deluxe-guest-room-twin',
    'Phòng Deluxe 38m² hướng thành phố, 2 giường đơn, bồn tắm nằm riêng biệt và bàn làm việc.', 38.00, 2, 1,
    3, '2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 371 AND Ten_Loai_Phong = 'Deluxe Guest Room Twin'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 371 AND Ten_Loai_Phong = 'Deluxe Guest Room Twin' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'single' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 9: KS#371 / Deluxe Corner Guest Room King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    371, 'Deluxe Corner Guest Room King', 'Deluxe', 'ks-371-deluxe-corner-guest-room-king',
    'Phòng góc Deluxe Corner 45m² tầm nhìn rộng hướng trung tâm Quận 1, 1 giường King.', 45.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 371 AND Ten_Loai_Phong = 'Deluxe Corner Guest Room King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 371 AND Ten_Loai_Phong = 'Deluxe Corner Guest Room King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 10: KS#371 / Executive Lounge Access Guest Room King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    371, 'Executive Lounge Access Guest Room King', 'Executive', 'ks-371-executive-lounge-access-guest-room-king',
    'Phòng Executive 38m², 1 giường King, kèm quyền sử dụng Executive Lounge tầng 19.', 38.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 371 AND Ten_Loai_Phong = 'Executive Lounge Access Guest Room King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 371 AND Ten_Loai_Phong = 'Executive Lounge Access Guest Room King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 11: KS#371 / Executive Lounge Access Guest Room Twin
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    371, 'Executive Lounge Access Guest Room Twin', 'Executive', 'ks-371-executive-lounge-access-guest-room-twin',
    'Phòng Executive 38m², 2 giường đơn, kèm quyền sử dụng Executive Lounge tầng 19.', 38.00, 2, 1,
    3, '2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 371 AND Ten_Loai_Phong = 'Executive Lounge Access Guest Room Twin'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 371 AND Ten_Loai_Phong = 'Executive Lounge Access Guest Room Twin' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'single' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 12: KS#371 / Executive Corner Guest Room King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    371, 'Executive Corner Guest Room King', 'Executive', 'ks-371-executive-corner-guest-room-king',
    'Phòng góc Executive Corner 45m², 1 giường King, kèm quyền sử dụng Executive Lounge tầng 19.', 45.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 371 AND Ten_Loai_Phong = 'Executive Corner Guest Room King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 371 AND Ten_Loai_Phong = 'Executive Corner Guest Room King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- === KS#421: The Wind Boutique Hotel Vũng Tàu (5 verified rooms) ===

-- Room 13: KS#421 / Deluxe Room
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    421, 'Deluxe Room', 'Deluxe', 'ks-421-deluxe-room',
    'Phòng Deluxe 34m², 1 giường Queen, sofa thư giãn và tầm nhìn thành phố Vũng Tàu.', 34.00, 2, 1,
    3, '1 giường Queen', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.thewind.com.vn/hotel', 'verified_official',
    'https://www.thewind.com.vn/hotel', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 421 AND Ten_Loai_Phong = 'Deluxe Room'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 421 AND Ten_Loai_Phong = 'Deluxe Room' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'queen' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 21);

-- Room 14: KS#421 / Suite Room
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    421, 'Suite Room', 'Suite', 'ks-421-suite-room',
    'Phòng Suite 58m² gồm phòng ngủ 1 giường King riêng biệt, phòng khách và bếp đầy đủ tiện nghi.', 58.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.thewind.com.vn/hotel', 'verified_official',
    'https://www.thewind.com.vn/hotel', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 421 AND Ten_Loai_Phong = 'Suite Room'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 421 AND Ten_Loai_Phong = 'Suite Room' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 21);

-- Room 15: KS#421 / Garden Suite
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    421, 'Garden Suite', 'Suite', 'ks-421-garden-suite',
    'Garden Suite 69m² có sân vườn riêng hướng thành phố, bồn tắm nước nóng ngoài trời và khu bếp.', 69.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.thewind.com.vn/hotel', 'verified_official',
    'https://www.thewind.com.vn/hotel', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 421 AND Ten_Loai_Phong = 'Garden Suite'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 421 AND Ten_Loai_Phong = 'Garden Suite' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 21);

-- Room 16: KS#421 / Movie Suite
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    421, 'Movie Suite', 'Suite', 'ks-421-movie-suite',
    'Movie Suite 70m² tích hợp phòng chiếu phim riêng màn hình 3m và bếp đầy đủ tiện nghi.', 70.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.thewind.com.vn/hotel', 'verified_official',
    'https://www.thewind.com.vn/hotel', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 421 AND Ten_Loai_Phong = 'Movie Suite'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 421 AND Ten_Loai_Phong = 'Movie Suite' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 21);

-- Room 17: KS#421 / Royal 2-Bedroom Suite
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    421, 'Royal 2-Bedroom Suite', 'Suite', 'ks-421-royal-2-bedroom-suite',
    'Royal 2-Bedroom Suite rộng 150m² trọn tầng, 2 giường King, phòng khách lớn và bếp đầy đủ.', 150.00, 4, 2,
    6, '2 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.thewind.com.vn/hotel', 'verified_official',
    'https://www.thewind.com.vn/hotel', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 421 AND Ten_Loai_Phong = 'Royal 2-Bedroom Suite'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 421 AND Ten_Loai_Phong = 'Royal 2-Bedroom Suite' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 9), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 21);

-- === KS#435: Hilton Garden Inn Hanoi (3 verified rooms) ===

-- Room 18: KS#435 / King Guest Room
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    435, 'King Guest Room', 'Standard', 'ks-435-king-guest-room',
    'Phòng tiêu chuẩn 25m², 1 giường King, bàn làm việc công thái học, máy pha cà phê/trà và két an toàn.', 25.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hilton.com/en/hotels/hanopgi-hilton-garden-inn-hanoi', 'verified_official',
    'https://www.hilton.com/en/hotels/hanopgi-hilton-garden-inn-hanoi', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 435 AND Ten_Loai_Phong = 'King Guest Room'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 435 AND Ten_Loai_Phong = 'King Guest Room' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 19: KS#435 / Twin Guest Room
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    435, 'Twin Guest Room', 'Standard', 'ks-435-twin-guest-room',
    'Phòng tiêu chuẩn 25m², 2 giường đơn, bàn làm việc, tủ lạnh mini và Wi-Fi tốc độ cao.', 25.00, 2, 1,
    3, '2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hilton.com/en/hotels/hanopgi-hilton-garden-inn-hanoi', 'verified_official',
    'https://www.hilton.com/en/hotels/hanopgi-hilton-garden-inn-hanoi', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 435 AND Ten_Loai_Phong = 'Twin Guest Room'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 435 AND Ten_Loai_Phong = 'Twin Guest Room' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'single' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 20: KS#435 / King Guest Suite
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    435, 'King Guest Suite', 'Suite', 'ks-435-king-guest-suite',
    'Phòng Suite 50m², 1 giường King với khu vực tiếp khách tách biệt và bồn tắm.', 50.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hilton.com/en/hotels/hanopgi-hilton-garden-inn-hanoi', 'verified_official',
    'https://www.hilton.com/en/hotels/hanopgi-hilton-garden-inn-hanoi', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 435 AND Ten_Loai_Phong = 'King Guest Suite'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 435 AND Ten_Loai_Phong = 'King Guest Suite' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- === KS#460: Hyatt Regency West Hanoi (6 verified rooms) ===

-- Room 21: KS#460 / 1 King Bed
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    460, '1 King Bed', 'Standard', 'ks-460-1-king-bed',
    'Phòng tiêu chuẩn 34m², 1 giường King, cửa sổ kính kịch trần, vòi tắm đứng và bồn tắm riêng.', 34.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh', 'verified_official',
    'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 460 AND Ten_Loai_Phong = '1 King Bed'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 460 AND Ten_Loai_Phong = '1 King Bed' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 22: KS#460 / 2 Twin Beds
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    460, '2 Twin Beds', 'Standard', 'ks-460-2-twin-beds',
    'Phòng tiêu chuẩn 34m², 2 giường đơn, bàn làm việc, vòi tắm đứng và bồn tắm nằm.', 34.00, 2, 1,
    3, '2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh', 'verified_official',
    'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 460 AND Ten_Loai_Phong = '2 Twin Beds'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 460 AND Ten_Loai_Phong = '2 Twin Beds' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'single' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 23: KS#460 / 1 King Bed with Kitchenette
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    460, '1 King Bed with Kitchenette', 'Deluxe', 'ks-460-1-king-bed-with-kitchenette',
    'Phòng lưu trú dài ngày 40m², 1 giường King, trang bị bếp nhỏ tiện nghi.', 40.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh', 'verified_official',
    'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 460 AND Ten_Loai_Phong = '1 King Bed with Kitchenette'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 460 AND Ten_Loai_Phong = '1 King Bed with Kitchenette' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 24: KS#460 / Deluxe King Bed with Kitchenette
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    460, 'Deluxe King Bed with Kitchenette', 'Deluxe', 'ks-460-deluxe-king-bed-with-kitchenette',
    'Phòng Deluxe 56m², 1 giường King, khu vực tiếp khách rộng và bếp nhỏ.', 56.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh', 'verified_official',
    'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 460 AND Ten_Loai_Phong = 'Deluxe King Bed with Kitchenette'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 460 AND Ten_Loai_Phong = 'Deluxe King Bed with Kitchenette' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 25: KS#460 / Regency Suite King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    460, 'Regency Suite King', 'Suite', 'ks-460-regency-suite-king',
    'Regency Suite 68m² hướng sân vận động Mỹ Đình, phòng khách riêng và 1 giường King.', 68.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh', 'verified_official',
    'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 460 AND Ten_Loai_Phong = 'Regency Suite King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 460 AND Ten_Loai_Phong = 'Regency Suite King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 26: KS#460 / Regency Executive Suite King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    460, 'Regency Executive Suite King', 'Suite', 'ks-460-regency-executive-suite-king',
    'Regency Executive Suite 101m² tầng cao tầm nhìn toàn cảnh, phòng khách riêng và bồn tắm nằm.', 101.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh', 'verified_official',
    'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 460 AND Ten_Loai_Phong = 'Regency Executive Suite King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 460 AND Ten_Loai_Phong = 'Regency Executive Suite King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- === KS#493: Four Points by Sheraton Danang (5 verified rooms) ===

-- Room 27: KS#493 / Superior King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    493, 'Superior King', 'Superior', 'ks-493-superior-king',
    'Phòng Superior 35m² có ban công riêng, 1 giường King Four Comfort™, bàn làm việc và vòi tắm đứng.', 35.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 493 AND Ten_Loai_Phong = 'Superior King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 493 AND Ten_Loai_Phong = 'Superior King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 28: KS#493 / Superior Twin
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    493, 'Superior Twin', 'Superior', 'ks-493-superior-twin',
    'Phòng Superior 35m² có ban công riêng, 2 giường đơn Four Comfort™ và vòi tắm đứng.', 35.00, 2, 1,
    3, '2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 493 AND Ten_Loai_Phong = 'Superior Twin'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 493 AND Ten_Loai_Phong = 'Superior Twin' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'single' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 29: KS#493 / Deluxe King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    493, 'Deluxe King', 'Deluxe', 'ks-493-deluxe-king',
    'Phòng Deluxe 40m² hướng biển, ban công riêng, 1 giường King, bồn tắm nằm và vòi tắm đứng tách biệt.', 40.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 493 AND Ten_Loai_Phong = 'Deluxe King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 493 AND Ten_Loai_Phong = 'Deluxe King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 30: KS#493 / Deluxe Twin
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    493, 'Deluxe Twin', 'Deluxe', 'ks-493-deluxe-twin',
    'Phòng Deluxe 40m² hướng biển, ban công riêng, 2 giường đơn và phòng tắm có bồn tắm nằm.', 40.00, 2, 1,
    3, '2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 493 AND Ten_Loai_Phong = 'Deluxe Twin'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 493 AND Ten_Loai_Phong = 'Deluxe Twin' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'single' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 31: KS#493 / Corner Suite 1-Bedroom King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    493, 'Corner Suite 1-Bedroom King', 'Suite', 'ks-493-corner-suite-1-bedroom-king',
    'Corner Suite 76m² vị trí góc toàn cảnh biển và thành phố, phòng khách riêng, ban công rộng và bồn tắm nằm.', 76.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 493 AND Ten_Loai_Phong = 'Corner Suite 1-Bedroom King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 493 AND Ten_Loai_Phong = 'Corner Suite 1-Bedroom King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- === KS#494: Hilton Garden Inn Da Nang (3 verified rooms) ===

-- Room 32: KS#494 / King Guest Room
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    494, 'King Guest Room', 'Standard', 'ks-494-king-guest-room',
    'Phòng tiêu chuẩn 26m² ven biển Mỹ Khê, 1 giường King, bàn làm việc công thái học và máy pha cà phê.', 26.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hilton.com/en/hotels/daddagi-hilton-garden-inn-da-nang/', 'verified_official',
    'https://www.hilton.com/en/hotels/daddagi-hilton-garden-inn-da-nang/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 494 AND Ten_Loai_Phong = 'King Guest Room'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 494 AND Ten_Loai_Phong = 'King Guest Room' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 33: KS#494 / Twin Guest Room
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    494, 'Twin Guest Room', 'Standard', 'ks-494-twin-guest-room',
    'Phòng tiêu chuẩn 26m² ven biển Mỹ Khê, 2 giường đơn, két an toàn và Wi-Fi miễn phí.', 26.00, 2, 1,
    3, '2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hilton.com/en/hotels/daddagi-hilton-garden-inn-da-nang/', 'verified_official',
    'https://www.hilton.com/en/hotels/daddagi-hilton-garden-inn-da-nang/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 494 AND Ten_Loai_Phong = 'Twin Guest Room'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 494 AND Ten_Loai_Phong = 'Twin Guest Room' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'single' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 34: KS#494 / Junior Suite King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    494, 'Junior Suite King', 'Suite', 'ks-494-junior-suite-king',
    'Junior Suite 60m² hướng biển với ban công đôi, 1 giường King và khu vực tiếp khách rộng rãi.', 60.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hilton.com/en/hotels/daddagi-hilton-garden-inn-da-nang/', 'verified_official',
    'https://www.hilton.com/en/hotels/daddagi-hilton-garden-inn-da-nang/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 494 AND Ten_Loai_Phong = 'Junior Suite King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 494 AND Ten_Loai_Phong = 'Junior Suite King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- === KS#505: Hyatt Regency Danang Resort and Spa (7 verified rooms) ===

-- Room 35: KS#505 / 1 King Bed Guestroom
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    505, '1 King Bed Guestroom', 'Standard', 'ks-505-1-king-bed-guestroom',
    'Phòng 40m² kèm ban công riêng 12m² có giường tắm nắng, 1 giường King, bồn tắm nằm và vòi tắm đứng.', 40.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', 'verified_official',
    'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = '1 King Bed Guestroom'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = '1 King Bed Guestroom' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 36: KS#505 / 2 Twin Beds Guestroom
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    505, '2 Twin Beds Guestroom', 'Standard', 'ks-505-2-twin-beds-guestroom',
    'Phòng 40m² kèm ban công riêng 12m², 2 giường đơn, bồn tắm nằm và tiện nghi resort 5 sao.', 40.00, 2, 1,
    3, '2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', 'verified_official',
    'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = '2 Twin Beds Guestroom'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = '2 Twin Beds Guestroom' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'single' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 37: KS#505 / Regency Club 1 King Bed
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    505, 'Regency Club 1 King Bed', 'Executive', 'ks-505-regency-club-1-king-bed',
    'Phòng Regency Club 40m² + ban công 12m², 1 giường King, kèm quyền sử dụng Regency Club Lounge.', 40.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', 'verified_official',
    'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = 'Regency Club 1 King Bed'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = 'Regency Club 1 King Bed' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 38: KS#505 / Regency Club 2 Twin Beds
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    505, 'Regency Club 2 Twin Beds', 'Executive', 'ks-505-regency-club-2-twin-beds',
    'Phòng Regency Club 40m² + ban công 12m², 2 giường đơn, kèm quyền sử dụng Regency Club Lounge.', 40.00, 2, 1,
    3, '2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', 'verified_official',
    'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = 'Regency Club 2 Twin Beds'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = 'Regency Club 2 Twin Beds' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'single' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 39: KS#505 / Regency Suite King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    505, 'Regency Suite King', 'Suite', 'ks-505-regency-suite-king',
    'Regency Suite 80m² + ban công 27m², phòng khách riêng, 1 giường King và đặc quyền Regency Club.', 80.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', 'verified_official',
    'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = 'Regency Suite King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = 'Regency Suite King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 40: KS#505 / 2-Bedroom Residence
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    505, '2-Bedroom Residence', 'Family Room', 'ks-505-2-bedroom-residence',
    'Căn hộ nghỉ dưỡng 2 phòng ngủ 105m² + ban công 8m², có phòng khách và bếp đầy đủ tiện nghi.', 105.00, 4, 2,
    6, '2 phòng ngủ (King + Twin/King)', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', 'verified_official',
    'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = '2-Bedroom Residence'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = '2-Bedroom Residence' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 9), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 41: KS#505 / 3-Bedroom Ocean View Pool Villa
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    505, '3-Bedroom Ocean View Pool Villa', 'Villa', 'ks-505-3-bedroom-ocean-view-pool-villa',
    'Biệt thự hồ bơi riêng 3 phòng ngủ rộng 307m², hướng biển Non Nước, phòng khách và bếp riêng.', 307.00, 6, 3,
    9, '2 giường King + 2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', 'verified_official',
    'https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = '3-Bedroom Ocean View Pool Villa'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 505 AND Ten_Loai_Phong = '3-Bedroom Ocean View Pool Villa' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 9), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- === KS#507: Danang Marriott Resort & Spa (5 verified rooms) ===

-- Room 42: KS#507 / Deluxe Room King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    507, 'Deluxe Room King', 'Deluxe', 'ks-507-deluxe-room-king',
    'Phòng Deluxe 54m² phong cách Đông Dương, ban công riêng, 1 giường King và bồn tắm nằm.', 54.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 507 AND Ten_Loai_Phong = 'Deluxe Room King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 507 AND Ten_Loai_Phong = 'Deluxe Room King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 43: KS#507 / Deluxe Room Twin
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    507, 'Deluxe Room Twin', 'Deluxe', 'ks-507-deluxe-room-twin',
    'Phòng Deluxe 54m² phong cách Đông Dương, ban công riêng, 2 giường đơn và bồn tắm nằm.', 54.00, 2, 1,
    3, '2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 507 AND Ten_Loai_Phong = 'Deluxe Room Twin'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 507 AND Ten_Loai_Phong = 'Deluxe Room Twin' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'single' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 44: KS#507 / Premier Suite King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    507, 'Premier Suite King', 'Suite', 'ks-507-premier-suite-king',
    'Premier Suite 69m² có phòng khách tách biệt, ban công riêng và 1 giường King.', 69.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 507 AND Ten_Loai_Phong = 'Premier Suite King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 507 AND Ten_Loai_Phong = 'Premier Suite King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 45: KS#507 / Executive Suite King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    507, 'Executive Suite King', 'Suite', 'ks-507-executive-suite-king',
    'Executive Suite 109m² tầm nhìn biển Non Nước, phòng khách rộng, ban công và bồn tắm nằm cao cấp.', 109.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 507 AND Ten_Loai_Phong = 'Executive Suite King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 507 AND Ten_Loai_Phong = 'Executive Suite King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 46: KS#507 / 3-Bedroom Garden/Ocean Pool Villa
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    507, '3-Bedroom Garden/Ocean Pool Villa', 'Villa', 'ks-507-3-bedroom-garden-ocean-pool-villa',
    'Biệt thự 3 phòng ngủ rộng 328m² có hồ bơi riêng, sân hiên gỗ, phòng khách và phòng ăn.', 328.00, 6, 3,
    9, '2 giường King + 2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/', 'verified_official',
    'https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 507 AND Ten_Loai_Phong = '3-Bedroom Garden/Ocean Pool Villa'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 507 AND Ten_Loai_Phong = '3-Bedroom Garden/Ocean Pool Villa' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 9), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- === KS#517: Khách sạn Green Plaza (4 verified rooms) ===

-- Room 47: KS#517 / Superior Double/Twin
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    517, 'Superior Double/Twin', 'Superior', 'ks-517-superior-double-twin',
    'Phòng Superior 30m² sàn gỗ tự nhiên, ban công riêng, hướng thành phố/sông Hàn.', 30.00, 2, 1,
    3, '1 giường đôi hoặc 2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://vietnamtourism.org.vn', 'verified_official',
    'https://vietnamtourism.org.vn', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 517 AND Ten_Loai_Phong = 'Superior Double/Twin'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 517 AND Ten_Loai_Phong = 'Superior Double/Twin' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'double' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 48: KS#517 / Deluxe River/Ocean View King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    517, 'Deluxe River/Ocean View King', 'Deluxe', 'ks-517-deluxe-river-ocean-view-king',
    'Phòng Deluxe 45m² kiến trúc Champa kết hợp hiện đại, 1 giường King, ban công riêng và bồn tắm nằm.', 45.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://vietnamtourism.org.vn', 'verified_official',
    'https://vietnamtourism.org.vn', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 517 AND Ten_Loai_Phong = 'Deluxe River/Ocean View King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 517 AND Ten_Loai_Phong = 'Deluxe River/Ocean View King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 49: KS#517 / Deluxe River/Ocean View Twin
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    517, 'Deluxe River/Ocean View Twin', 'Deluxe', 'ks-517-deluxe-river-ocean-view-twin',
    'Phòng Deluxe 45m² hướng sông Hàn/biển, 2 giường đơn, khu tiếp khách nhỏ và bồn tắm nằm.', 45.00, 2, 1,
    3, '2 giường đơn', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://vietnamtourism.org.vn', 'verified_official',
    'https://vietnamtourism.org.vn', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 517 AND Ten_Loai_Phong = 'Deluxe River/Ocean View Twin'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 517 AND Ten_Loai_Phong = 'Deluxe River/Ocean View Twin' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 2, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'single' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

-- Room 50: KS#517 / Presidential Suite King
INSERT INTO LOAI_PHONG (
    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
)
SELECT
    517, 'Presidential Suite King', 'Suite', 'ks-517-presidential-suite-king',
    'Presidential Suite 90m² cao cấp nhất tại 238 Bạch Đằng, phòng khách riêng và tầm nhìn toàn cảnh sông Hàn.', 90.00, 2, 1,
    3, '1 giường King', 0, NULL,
    NULL, 0, 0,
    'active', 'tham_khao', 'https://vietnamtourism.org.vn', 'verified_official',
    'https://vietnamtourism.org.vn', '2026-12-08', 1, 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM LOAI_PHONG
    WHERE Ma_Khach_San = 517 AND Ten_Loai_Phong = 'Presidential Suite King'
);
SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = 517 AND Ten_Loai_Phong = 'Presidential Suite King' ORDER BY Ma_Loai_Phong ASC LIMIT 1);
INSERT IGNORE INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, 1, '', 'BC181 official spec' FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = 'king' AND @bc181_lp_id IS NOT NULL;
INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (@bc181_lp_id, 1), (@bc181_lp_id, 5), (@bc181_lp_id, 12), (@bc181_lp_id, 13), (@bc181_lp_id, 14), (@bc181_lp_id, 15), (@bc181_lp_id, 16), (@bc181_lp_id, 17), (@bc181_lp_id, 18), (@bc181_lp_id, 19), (@bc181_lp_id, 20), (@bc181_lp_id, 21);

COMMIT;

SELECT 'bc181_01_verified_coords_and_rooms_done' AS migration_status;
