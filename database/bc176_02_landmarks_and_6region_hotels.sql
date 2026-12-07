-- ============================================================================
-- BC176 Stage 2A-1 Migration 02: Binh Duong Destination, 41 Verified 6-Region
--                                Landmarks (dia_danh_du_lich), KHACHSAN
--                                Additive Provenance Columns & #236 Exact OSM
--                                Coordinate Upgrade (21 -> 20 Estimated)
-- Target DB : ql_datphongkhachsan (MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci)
-- Safety    : 100% ADDITIVE & IDEMPOTENT (ZERO DROP, ZERO duplicate columns,
--             ZERO fabricated coordinates/prices/stars/reviews/rooms, keeps
--             remaining 20 unverified hotels strictly at Toa_Do_Uoc_Luong = 1,
--             keeps 46 hidden demo hotels strictly at An_Danh_Muc_Chinh = 1)
-- Note      : The 167 verified 6-region hotels (Trang_Thai='reference',
--             Toa_Do_Uoc_Luong=0, verified OSM amenities only, 0 fake rooms)
--             are deterministically seeded with 4-way deduplication from the
--             authoritative Wave 1 JSON manifests by run_bc176_migrations.php.
-- Sources   : evidence/bc176/03_hotel_expansion/SOUTH_HOTELS_AND_LANDMARKS_BC176.json
--             evidence/bc176/03_hotel_expansion/NORTH_CENTRAL_HOTELS_AND_LANDMARKS_BC176.json
--             evidence/bc176/05_arch_blueprint/BC176_WAVE2_ENGINEERING_BLUEPRINT.json
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- SECTION 1: Insert 'Bình Dương' into TINH_THANH (NQ 202/2025/QH15 Ma_DVHC=2)
--            Preserves search compatibility for 'Bình Dương', 'Thủ Dầu Một',
--            'Thuận An', 'Dĩ An', 'Đại Nam', 'VSIP 1'.
--            Matches booking_khach_san/assets/data/vietnam-provinces.json["77"].
-- ----------------------------------------------------------------------------

INSERT IGNORE INTO TINH_THANH
    (Ma_Tinh_Thanh, Ten_Tinh_Thanh, Slug, Hinh_Anh, Mo_Ta, Trang_Thai, Ma_DVHC, Loai_Diem_Den)
VALUES
    (77, 'Bình Dương', 'binh-duong', NULL,
     'Khu vực du lịch, công nghiệp và nghỉ dưỡng Bình Dương (Thủ Dầu Một, Thuận An, Dĩ An, Khu du lịch Đại Nam, Aeon Mall Canary, VSIP 1 — thuộc ĐVHC TP. Hồ Chí Minh theo NQ 202/2025/QH15).',
     'active', 2, 'diem_du_lich');

-- ----------------------------------------------------------------------------
-- SECTION 2: Create Normalized Landmarks Table (dia_danh_du_lich)
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS dia_danh_du_lich (
    Ma_Dia_Danh          INT(11)        NOT NULL AUTO_INCREMENT,
    Ma_Code              VARCHAR(64)    NOT NULL,
    Ma_Tinh_Thanh        INT(11)        NOT NULL,
    Ma_DVHC              INT(11)        DEFAULT NULL,
    Ten_Dia_Danh         VARCHAR(160)   NOT NULL,
    Ten_Tieng_Anh        VARCHAR(160)   DEFAULT NULL,
    Slug                 VARCHAR(180)   NOT NULL,
    Ten_Khong_Dau        VARCHAR(180)   NOT NULL,
    Tu_Khoa_Tim_Kiem     TEXT           DEFAULT NULL,
    Loai_Dia_Danh        ENUM('bai_bien','cho_dem','trung_tam','khu_du_lich','di_tich','san_bay','khu_cong_nghiep','trung_tam_thuong_mai','ho_cong_vien','khac') NOT NULL DEFAULT 'khu_du_lich',
    Khu_Vuc_Du_Lich      VARCHAR(100)   NOT NULL,
    Vi_Do                DECIMAL(10,7)  NOT NULL,
    Kinh_Do              DECIMAL(10,7)  NOT NULL,
    Ban_Kinh_Mac_Dinh_Km DECIMAL(5,2)   NOT NULL DEFAULT 5.00,
    Nguon_Du_Lieu        VARCHAR(160)   NOT NULL DEFAULT 'OpenStreetMap / Wikidata (ODbL)',
    Osm_Ref              VARCHAR(40)    DEFAULT NULL,
    Wikidata_Qid         VARCHAR(32)    DEFAULT NULL,
    Ngay_Xac_Minh        DATE           DEFAULT NULL,
    Uu_Tien_Hien_Thi     INT(11)        NOT NULL DEFAULT 100,
    Trang_Thai           ENUM('active','inactive') NOT NULL DEFAULT 'active',
    Ngay_Tao             DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Ngay_Cap_Nhat        DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_Dia_Danh),
    UNIQUE KEY uq_dddl_code (Ma_Code),
    UNIQUE KEY uniq_dddl_slug (Slug),
    KEY idx_dddl_tinh_status (Ma_Tinh_Thanh, Trang_Thai, Uu_Tien_Hien_Thi),
    KEY idx_dddl_dvhc (Ma_DVHC),
    KEY idx_dddl_ten_khong_dau (Ten_Khong_Dau),
    KEY idx_dddl_khu_vuc (Khu_Vuc_Du_Lich, Trang_Thai),
    CONSTRAINT fk_dddl_tinh_thanh FOREIGN KEY (Ma_Tinh_Thanh) REFERENCES tinh_thanh(Ma_Tinh_Thanh) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_dddl_dvhc       FOREIGN KEY (Ma_DVHC)       REFERENCES don_vi_hanh_chinh(Ma_DVHC) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- SECTION 3: Seed All 41 Verified 6-Region Landmarks (21 South + 20 North/Central)
--            100% Idempotent via UNIQUE KEY uq_dddl_code & uniq_dddl_slug.
-- ----------------------------------------------------------------------------

-- South Vietnam (21 landmarks: 8 TP.HCM, 6 Bình Dương, 7 Vũng Tàu / Hồ Tràm)
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HCM_CHO_BEN_THANH', 1, 2, 'Chợ Bến Thành', 'Ben Thanh Market', 'cho-ben-thanh', 'cho ben thanh', 'Chợ Bến Thành, Cho Ben Thanh, Bến Thành, Ben Thanh, Ben Thanh Market, gần Chợ Bến Thành', 'cho_dem', 'TP. Hồ Chí Minh', 10.7725301, 106.6980365, 2.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/39514795', 'Q3232879', '2026-12-07', 10, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HCM_PHO_DI_BO_NGUYEN_HUE', 1, 2, 'Phố đi bộ Nguyễn Huệ', 'Nguyen Hue Walking Street', 'pho-di-bo-nguyen-hue', 'pho di bo nguyen hue', 'Phố đi bộ Nguyễn Huệ, Pho di bo Nguyen Hue, Nguyễn Huệ, Nguyen Hue, Nguyen Hue Walking Street, Nguyen Hue Boulevard', 'trung_tam', 'TP. Hồ Chí Minh', 10.7738000, 106.7042150, 2.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/377881079', 'Q11300021', '2026-12-07', 20, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HCM_PHO_TAY_BUI_VIEN', 1, 2, 'Phố Tây Bùi Viện', 'Bui Vien Walking Street', 'pho-tay-bui-vien', 'pho tay bui vien', 'Phố Tây Bùi Viện, Pho Tay Bui Vien, Phố đi bộ Bùi Viện, Bùi Viện, Bui Vien, Bui Vien Walking Street, Khu phố Tây', 'trung_tam', 'TP. Hồ Chí Minh', 10.7668300, 106.6926700, 1.50, 'OpenStreetMap / Wikidata (ODbL)', 'way/459271667', 'Q11334291', '2026-12-07', 30, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HCM_LANDMARK_81', 1, 2, 'Landmark 81', 'Landmark 81', 'landmark-81', 'landmark 81', 'Landmark 81, Vincom Landmark 81, Vincom Center Landmark 81, Vinhomes Central Park, Tòa nhà Landmark 81, gần Landmark 81', 'trung_tam', 'TP. Hồ Chí Minh', 10.7950000, 106.7219444, 3.00, 'Wikidata (CC0)', NULL, 'Q18640924', '2026-12-07', 40, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HCM_SAN_BAY_TAN_SON_NHAT', 1, 2, 'Sân bay Quốc tế Tân Sơn Nhất', 'Tan Son Nhat International Airport', 'san-bay-quoc-te-tan-son-nhat', 'san bay quoc te tan son nhat', 'Sân bay Tân Sơn Nhất, San bay Tan Son Nhat, Sân bay Quốc tế Tân Sơn Nhất, Tân Sơn Nhất, Tan Son Nhat, SGN, Tan Son Nhat Airport', 'san_bay', 'TP. Hồ Chí Minh', 10.8179793, 106.6562645, 4.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/54242195', 'Q478595', '2026-12-07', 50, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HCM_DINH_DOC_LAP', 1, 2, 'Dinh Độc Lập', 'Independence Palace', 'dinh-doc-lap', 'dinh doc lap', 'Dinh Độc Lập, Dinh Doc Lap, Hội trường Thống Nhất, Hoi truong Thong Nhat, Independence Palace, Reunification Palace', 'di_tich', 'TP. Hồ Chí Minh', 10.7770348, 106.6954880, 2.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/39598493', 'Q933384', '2026-12-07', 60, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HCM_NHA_THO_DUC_BA', 1, 2, 'Nhà thờ Đức Bà Sài Gòn', 'Notre-Dame Cathedral Basilica of Saigon', 'nha-tho-duc-ba-sai-gon', 'nha tho duc ba sai gon', 'Nhà thờ Đức Bà, Nha tho Duc Ba, Nhà thờ Đức Bà Sài Gòn, Nha tho Duc Ba Sai Gon, Notre-Dame Cathedral Saigon', 'di_tich', 'TP. Hồ Chí Minh', 10.7797331, 106.6990387, 2.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/801950766', 'Q428129', '2026-12-07', 70, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HCM_BUU_DIEN_TRUNG_TAM', 1, 2, 'Bưu điện Trung tâm Sài Gòn', 'Saigon Central Post Office', 'buu-dien-trung-tam-sai-gon', 'buu dien trung tam sai gon', 'Bưu điện Trung tâm Sài Gòn, Buu dien Trung tam Sai Gon, Bưu điện Thành phố, Saigon Central Post Office', 'di_tich', 'TP. Hồ Chí Minh', 10.7799557, 106.6999921, 2.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/39514793', 'Q2227270', '2026-12-07', 80, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('BD_KHU_DU_LICH_DAI_NAM', (SELECT Ma_Tinh_Thanh FROM TINH_THANH WHERE Slug = 'binh-duong' LIMIT 1), 2, 'Khu du lịch Đại Nam', 'Dai Nam Van Hien Tourist Area', 'khu-du-lich-dai-nam', 'khu du lich dai nam', 'Khu du lịch Đại Nam, Khu du lich Dai Nam, Đại Nam, Dai Nam, Lạc Cảnh Đại Nam Văn Hiến, KDL Đại Nam, gần Đại Nam', 'khu_du_lich', 'Bình Dương', 11.0423300, 106.6291100, 8.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/147614676', 'Q8079949', '2026-12-07', 90, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('BD_AEON_MALL_CANARY', (SELECT Ma_Tinh_Thanh FROM TINH_THANH WHERE Slug = 'binh-duong' LIMIT 1), 2, 'Aeon Mall Bình Dương Canary', 'AEON MALL Binh Duong Canary', 'aeon-mall-binh-duong-canary', 'aeon mall binh duong canary', 'Aeon Mall Bình Dương Canary, Aeon Mall Binh Duong Canary, Aeon Mall Bình Dương, Aeon Canary, Aeon Thuận An, Aeon Binh Duong', 'trung_tam_thuong_mai', 'Bình Dương', 10.9325180, 106.7115036, 5.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/552277374', NULL, '2026-12-07', 100, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('BD_TRUNG_TAM_THU_DAU_MOT', (SELECT Ma_Tinh_Thanh FROM TINH_THANH WHERE Slug = 'binh-duong' LIMIT 1), 2, 'Trung tâm Thủ Dầu Một (Ngã sáu Thủ Dầu Một)', 'Thu Dau Mot City Center', 'trung-tam-thu-dau-mot-nga-sau-thu-dau-mot', 'trung tam thu dau mot (nga sau thu dau mot)', 'Trung tâm Thủ Dầu Một, Trung tam Thu Dau Mot, Thủ Dầu Một, Thu Dau Mot, Ngã sáu Thủ Dầu Một, Chợ Thủ Dầu Một, Bình Dương', 'trung_tam', 'Bình Dương', 10.9805100, 106.6543000, 5.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/264294895', 'Q524553', '2026-12-07', 110, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('BD_KCN_VSIP_1', (SELECT Ma_Tinh_Thanh FROM TINH_THANH WHERE Slug = 'binh-duong' LIMIT 1), 2, 'Khu công nghiệp VSIP 1', 'Vietnam-Singapore Industrial Park 1 (VSIP 1)', 'khu-cong-nghiep-vsip-1', 'khu cong nghiep vsip 1', 'KCN VSIP 1, VSIP 1, Khu công nghiệp VSIP 1, Khu cong nghiep VSIP 1, Khu công nghiệp Việt Nam Singapore, VSIP Bình Dương, Thuận An', 'khu_cong_nghiep', 'Bình Dương', 10.9312300, 106.7266200, 5.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/291267149', NULL, '2026-12-07', 120, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('BD_CHUA_HOI_KHANH', (SELECT Ma_Tinh_Thanh FROM TINH_THANH WHERE Slug = 'binh-duong' LIMIT 1), 2, 'Chùa Hội Khánh', 'Hoi Khanh Pagoda', 'chua-hoi-khanh', 'chua hoi khanh', 'Chùa Hội Khánh, Chua Hoi Khanh, Hoi Khanh Pagoda, Chùa Hội Khánh Bình Dương', 'di_tich', 'Bình Dương', 10.9816316, 106.6591038, 4.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/264294905', 'Q5877747', '2026-12-07', 130, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('BD_CONG_VIEN_TPM_BINH_DUONG', (SELECT Ma_Tinh_Thanh FROM TINH_THANH WHERE Slug = 'binh-duong' LIMIT 1), 2, 'Công viên Trung tâm Thành phố mới Bình Dương', 'Binh Duong New City Central Park', 'cong-vien-trung-tam-thanh-pho-moi-binh-duong', 'cong vien trung tam thanh pho moi binh duong', 'Thành phố mới Bình Dương, Thanh pho moi Binh Duong, Công viên Thành phố mới Bình Dương, Binh Duong New City', 'ho_cong_vien', 'Bình Dương', 11.0524088, 106.6786935, 5.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/306214079', NULL, '2026-12-07', 140, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('VT_BAI_SAU_THUY_VAN', 6, 2, 'Bãi Sau (Thùy Vân)', 'Back Beach (Thuy Van Beach)', 'bai-sau-thuy-van', 'bai sau (thuy van)', 'Bãi Sau, Bai Sau, Bãi Sau Thùy Vân, Bai Sau Thuy Van, Bãi Sau Vũng Tàu, Đường Thùy Vân, Back Beach Vung Tau, gần Bãi Sau Vũng Tàu', 'bai_bien', 'Vũng Tàu', 10.3426751, 107.0959866, 3.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/234800751', 'Q10742297', '2026-12-07', 150, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('VT_BAI_TRUOC', 6, 2, 'Bãi Trước Vũng Tàu', 'Front Beach Vung Tau', 'bai-truoc-vung-tau', 'bai truoc vung tau', 'Bãi Trước, Bai Truoc, Bãi Trước Vũng Tàu, Bai Truoc Vung Tau, Front Beach Vung Tau, Công viên Bãi Trước', 'bai_bien', 'Vũng Tàu', 10.3439165, 107.0740738, 2.50, 'OpenStreetMap / Wikidata (ODbL)', 'way/220821647', 'Q10742301', '2026-12-07', 160, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('VT_TUONG_CHUA_KITO_VUA', 6, 2, 'Tượng Chúa Kitô Vua', 'Christ of Vung Tau Statue', 'tuong-chua-kito-vua', 'tuong chua kito vua', 'Tượng Chúa Kitô Vua, Tuong Chua Kito Vua, Tượng Chúa Kitô, Tượng Chúa Dang Tay, Christ of Vung Tau, Núi Nhỏ Vũng Tàu', 'di_tich', 'Vũng Tàu', 10.3265017, 107.0845208, 3.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/235008112', 'Q277837', '2026-12-07', 170, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('VT_HAI_DANG_VUNG_TAU', 6, 2, 'Hải đăng Vũng Tàu', 'Vung Tau Lighthouse', 'hai-dang-vung-tau', 'hai dang vung tau', 'Hải đăng Vũng Tàu, Hai dang Vung Tau, Vung Tau Lighthouse, Ngọn hải đăng Vũng Tàu', 'di_tich', 'Vũng Tàu', 10.3341077, 107.0776554, 3.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/229301316', 'Q16480605', '2026-12-07', 180, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('VT_KHU_DU_LICH_HO_TRAM', 6, 2, 'Khu du lịch Hồ Tràm', 'Ho Tram Beach Resort Area', 'khu-du-lich-ho-tram', 'khu du lich ho tram', 'Khu du lịch Hồ Tràm, Khu du lich Ho Tram, Hồ Tràm, Ho Tram, Biển Hồ Tràm, Ho Tram Beach, Xuyên Mộc', 'bai_bien', 'Hồ Tràm', 10.4705074, 107.4357091, 8.00, 'OpenStreetMap / Wikidata (ODbL)', 'node/6920067367', NULL, '2026-12-07', 190, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('VT_MUI_NGHINH_PHONG', 6, 2, 'Mũi Nghinh Phong', 'Nghinh Phong Cape', 'mui-nghinh-phong', 'mui nghinh phong', 'Mũi Nghinh Phong, Mui Nghinh Phong, Nghinh Phong Cape, Cổng trời Vũng Tàu', 'bai_bien', 'Vũng Tàu', 10.3204661, 107.0837210, 3.00, 'OpenStreetMap / Wikidata (ODbL)', 'node/2435353682', NULL, '2026-12-07', 200, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('VT_BACH_DINH', 6, 2, 'Bạch Dinh', 'White Palace (Bach Dinh)', 'bach-dinh', 'bach dinh', 'Bạch Dinh, Bach Dinh, White Palace Vung Tau, Bạch Dinh Vũng Tàu', 'di_tich', 'Vũng Tàu', 10.3507372, 107.0686418, 2.50, 'OpenStreetMap / Wikidata (ODbL)', 'way/220753354', 'Q10743096', '2026-12-07', 210, 'active');

-- North & Central Vietnam (20 landmarks: 7 Hà Nội, 6 Đà Lạt, 7 Đà Nẵng)
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HN_HO_HOAN_KIEM', 2, 1, 'Hồ Hoàn Kiếm', 'Hoan Kiem Lake', 'ho-hoan-kiem', 'ho hoan kiem', 'Hồ Hoàn Kiếm, Ho Hoan Kiem, Hồ Gươm, Ho Guom, Hoan Kiem Lake, Bờ Hồ, Bo Ho', 'ho_cong_vien', 'Hà Nội', 21.0288310, 105.8525360, 3.00, 'OpenStreetMap / Wikidata (ODbL)', 'relation/198437', 'Q1151254', '2026-12-07', 220, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HN_PHO_CO', 2, 1, 'Phố cổ Hà Nội', 'Hanoi Old Quarter', 'pho-co-ha-noi', 'pho co ha noi', 'Phố cổ Hà Nội, Pho co Ha Noi, Phố cổ, Pho co, Hanoi Old Quarter, Old Quarter Hanoi, 36 phố phường, 36 pho phuong', 'trung_tam', 'Hà Nội', 21.0347560, 105.8516000, 2.50, 'OpenStreetMap / Wikidata (ODbL)', 'node/5137057424', NULL, '2026-12-07', 230, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HN_HO_TAY', 2, 1, 'Hồ Tây', 'West Lake', 'ho-tay', 'ho tay', 'Hồ Tây, Ho Tay, West Lake, West Lake Hanoi, Quận Tây Hồ, Tay Ho', 'ho_cong_vien', 'Hà Nội', 21.0557280, 105.8196420, 4.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/941901613', 'Q1187394', '2026-12-07', 240, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HN_LANG_BAC_BA_DINH', 2, 1, 'Lăng Chủ tịch Hồ Chí Minh / Quảng trường Ba Đình', 'Ho Chi Minh Mausoleum / Ba Dinh Square', 'lang-chu-tich-ho-chi-minh-quang-truong-ba-dinh', 'lang chu tich ho chi minh / quang truong ba dinh', 'Lăng Chủ tịch Hồ Chí Minh, Lang Chu tich Ho Chi Minh, Lăng Bác, Lang Bac, Quảng trường Ba Đình, Quang truong Ba Dinh, Ba Đình, Ba Dinh, Ho Chi Minh Mausoleum', 'di_tich', 'Hà Nội', 21.0367830, 105.8346890, 3.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/37625751', 'Q874234', '2026-12-07', 250, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HN_SVD_MY_DINH', 2, 1, 'Sân vận động Quốc gia Mỹ Đình', 'My Dinh National Stadium', 'san-van-dong-quoc-gia-my-dinh', 'san van dong quoc gia my dinh', 'Sân vận động Mỹ Đình, San van dong My Dinh, SVĐ Mỹ Đình, SVD My Dinh, Mỹ Đình, My Dinh, My Dinh National Stadium', 'khu_du_lich', 'Hà Nội', 21.0205030, 105.7639270, 4.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/533838254', 'Q1150956', '2026-12-07', 260, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HN_VAN_MIEU', 2, 1, 'Văn Miếu - Quốc Tử Giám', 'Temple of Literature', 'van-mieu-quoc-tu-giam', 'van mieu - quoc tu giam', 'Văn Miếu - Quốc Tử Giám, Van Mieu Quoc Tu Giam, Văn Miếu, Van Mieu, Quốc Tử Giám, Quoc Tu Giam, Temple of Literature', 'di_tich', 'Hà Nội', 21.0287900, 105.8359530, 3.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/1582902103', 'Q1202019', '2026-12-07', 270, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('HN_SAN_BAY_NOI_BAI', 2, 1, 'Sân bay Quốc tế Nội Bài', 'Noi Bai International Airport', 'san-bay-quoc-te-noi-bai', 'san bay quoc te noi bai', 'Sân bay Nội Bài, San bay Noi Bai, Sân bay Quốc tế Nội Bài, San bay Quoc te Noi Bai, Noi Bai Airport, HAN', 'san_bay', 'Hà Nội', 21.2188920, 105.8044600, 10.00, 'OpenStreetMap / Wikidata (ODbL)', 'relation/20136775', 'Q844098', '2026-12-07', 280, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('DL_CHO_DA_LAT', 4, 15, 'Chợ Đà Lạt', 'Da Lat Market', 'cho-da-lat', 'cho da lat', 'Chợ Đà Lạt, Cho Da Lat, Chợ đêm Đà Lạt, Cho dem Da Lat, Da Lat Market, Dalat Market, Trung tâm Đà Lạt, Trung tam Da Lat', 'cho_dem', 'Đà Lạt', 11.9434360, 108.4371780, 3.00, 'OpenStreetMap / Wikidata (ODbL)', 'relation/4119185', 'Q10748819', '2026-12-07', 290, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('DL_HO_XUAN_HUONG', 4, 15, 'Hồ Xuân Hương', 'Xuan Huong Lake', 'ho-xuan-huong', 'ho xuan huong', 'Hồ Xuân Hương, Ho Xuan Huong, Xuan Huong Lake, Ho Xuan Huong Da Lat', 'ho_cong_vien', 'Đà Lạt', 11.9450800, 108.4487220, 3.00, 'OpenStreetMap / Wikidata (ODbL)', 'relation/2390139', 'Q10772055', '2026-12-07', 300, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('DL_QUANG_TRUONG_LAM_VIEN', 4, 15, 'Quảng trường Lâm Viên', 'Lam Vien Square', 'quang-truong-lam-vien', 'quang truong lam vien', 'Quảng trường Lâm Viên, Quang truong Lam Vien, Lam Vien Square, Nụ hoa Atiso Đà Lạt, Bông hoa Dã Quỳ Đà Lạt', 'trung_tam', 'Đà Lạt', 11.9388410, 108.4450130, 3.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/1303837487', 'Q56072444', '2026-12-07', 310, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('DL_HO_TUYEN_LAM', 4, 15, 'Hồ Tuyền Lâm', 'Tuyen Lam Lake', 'ho-tuyen-lam', 'ho tuyen lam', 'Hồ Tuyền Lâm, Ho Tuyen Lam, Tuyen Lam Lake, KDL Hồ Tuyền Lâm, Khu du lịch Hồ Tuyền Lâm', 'ho_cong_vien', 'Đà Lạt', 11.8907950, 108.4250840, 5.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/125165263', 'Q10772031', '2026-12-07', 320, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('DL_THUNG_LUNG_TINH_YEU', 4, 15, 'Thung lũng Tình Yêu', 'Valley of Love', 'thung-lung-tinh-yeu', 'thung lung tinh yeu', 'Thung lũng Tình Yêu, Thung lung Tinh Yeu, Valley of Love, Valley of Love Da Lat', 'khu_du_lich', 'Đà Lạt', 11.9781850, 108.4499230, 4.00, 'OpenStreetMap / Wikidata (ODbL)', 'node/1160978742', 'Q10825388', '2026-12-07', 330, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('DL_THIEN_VIEN_TRUC_LAM', 4, 15, 'Thiền viện Trúc Lâm Đà Lạt', 'Truc Lam Zen Monastery', 'thien-vien-truc-lam-da-lat', 'thien vien truc lam da lat', 'Thiền viện Trúc Lâm, Thien vien Truc Lam, Thiền viện Trúc Lâm Đà Lạt, Truc Lam Zen Monastery, Truc Lam Monastery', 'di_tich', 'Đà Lạt', 11.9041580, 108.4347870, 4.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/1356287796', 'Q7847137', '2026-12-07', 340, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('DN_BIEN_MY_KHE', 3, 4, 'Biển Mỹ Khê', 'My Khe Beach', 'bien-my-khe', 'bien my khe', 'Biển Mỹ Khê, Bien My Khe, Bãi biển Mỹ Khê, Bai bien My Khe, Mỹ Khê, My Khe, My Khe Beach', 'bai_bien', 'Đà Nẵng', 16.0756250, 108.2468780, 4.00, 'OpenStreetMap / Wikidata (ODbL)', 'relation/19000664', 'Q10796763', '2026-12-07', 350, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('DN_CAU_RONG', 3, 4, 'Cầu Rồng', 'Dragon Bridge', 'cau-rong', 'cau rong', 'Cầu Rồng, Cau Rong, Cầu Rồng Đà Nẵng, Cau Rong Da Nang, Dragon Bridge, Dragon Bridge Da Nang', 'trung_tam', 'Đà Nẵng', 16.0611680, 108.2278970, 3.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/694831926', 'Q5305270', '2026-12-07', 360, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('DN_BAN_DAO_SON_TRA', 3, 4, 'Bán đảo Sơn Trà', 'Son Tra Peninsula', 'ban-dao-son-tra', 'ban dao son tra', 'Bán đảo Sơn Trà, Ban dao Son Tra, Sơn Trà, Son Tra, Son Tra Peninsula, Chùa Linh Ứng Sơn Trà', 'khu_du_lich', 'Đà Nẵng', 16.1204900, 108.2647080, 6.00, 'OpenStreetMap / Wikidata (ODbL)', 'node/1623183634', 'Q7560606', '2026-12-07', 370, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('DN_NGU_HANH_SON', 3, 4, 'Danh thắng Ngũ Hành Sơn', 'Marble Mountains', 'danh-thang-ngu-hanh-son', 'danh thang ngu hanh son', 'Ngũ Hành Sơn, Ngu Hanh Son, Danh thắng Ngũ Hành Sơn, Marble Mountains, Núi Ngũ Hành Sơn', 'khu_du_lich', 'Đà Nẵng', 16.0040200, 108.2627750, 5.00, 'OpenStreetMap / Wikidata (ODbL)', 'relation/8552348', 'Q6755207', '2026-12-07', 380, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('DN_SAN_BAY_DA_NANG', 3, 4, 'Sân bay Quốc tế Đà Nẵng', 'Da Nang International Airport', 'san-bay-quoc-te-da-nang', 'san bay quoc te da nang', 'Sân bay Đà Nẵng, San bay Da Nang, Sân bay Quốc tế Đà Nẵng, Da Nang Airport, Da Nang International Airport, DAD', 'san_bay', 'Đà Nẵng', 16.0425790, 108.1971610, 5.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/217476265', 'Q773330', '2026-12-07', 390, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('DN_CHO_HAN', 3, 4, 'Chợ Hàn', 'Han Market', 'cho-han', 'cho han', 'Chợ Hàn, Cho Han, Chợ Hàn Đà Nẵng, Han Market, Han Market Da Nang', 'cho_dem', 'Đà Nẵng', 16.0683520, 108.2242830, 3.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/204885903', NULL, '2026-12-07', 400, 'active');
INSERT IGNORE INTO dia_danh_du_lich (Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug, Ten_Khong_Dau, Tu_Khoa_Tim_Kiem, Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km, Nguon_Du_Lieu, Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh, Uu_Tien_Hien_Thi, Trang_Thai) VALUES ('DN_CAU_SONG_HAN', 3, 4, 'Cầu Sông Hàn', 'Han River Bridge', 'cau-song-han', 'cau song han', 'Cầu Sông Hàn, Cau Song Han, Cầu quay Sông Hàn, Han River Bridge, Song Han Bridge', 'trung_tam', 'Đà Nẵng', 16.0723600, 108.2284110, 3.00, 'OpenStreetMap / Wikidata (ODbL)', 'way/1164109461', 'Q10752400', '2026-12-07', 410, 'active');

-- ----------------------------------------------------------------------------
-- SECTION 4: Additive Non-Duplicate Provenance Columns on KHACHSAN
--            Reuses existing: Osm_Id, Website_Nguon, Nguon_Du_Lieu,
--            Nguon_Toa_Do, Ngay_Xac_Minh_Toa_Do. Adds ONLY missing columns!
-- ----------------------------------------------------------------------------

-- 4.1 Khu_Vuc_Du_Lich
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(COLUMN_NAME) = 'khu_vuc_du_lich';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHACHSAN ADD COLUMN Khu_Vuc_Du_Lich VARCHAR(100) NULL DEFAULT NULL COMMENT ''Traditional tourist region label (e.g. Bình Dương, Vũng Tàu, Hồ Tràm, Đà Lạt)'' AFTER Ma_Tinh_Thanh',
    'SELECT ''SKIP: KHACHSAN.Khu_Vuc_Du_Lich already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4.2 Wikidata_Qid
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(COLUMN_NAME) = 'wikidata_qid';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHACHSAN ADD COLUMN Wikidata_Qid VARCHAR(32) NULL DEFAULT NULL COMMENT ''Verified Wikidata entity Q-ID (CC0)'' AFTER Osm_Id',
    'SELECT ''SKIP: KHACHSAN.Wikidata_Qid already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4.3 So_Dien_Thoai_Cong_Khai
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(COLUMN_NAME) = 'so_dien_thoai_cong_khai';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHACHSAN ADD COLUMN So_Dien_Thoai_Cong_Khai VARCHAR(40) NULL DEFAULT NULL COMMENT ''Public business phone verified from OSM/Wikidata'' AFTER Website_Nguon',
    'SELECT ''SKIP: KHACHSAN.So_Dien_Thoai_Cong_Khai already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4.4 Ngay_Xac_Minh_Ho_So
SELECT COUNT(*) INTO @col_exists
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(COLUMN_NAME) = 'ngay_xac_minh_ho_so';
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE KHACHSAN ADD COLUMN Ngay_Xac_Minh_Ho_So DATE NULL DEFAULT NULL COMMENT ''Date when directory reference profile was verified'' AFTER Ngay_Xac_Minh_Toa_Do',
    'SELECT ''SKIP: KHACHSAN.Ngay_Xac_Minh_Ho_So already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Indexes on new KHACHSAN provenance columns
SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(INDEX_NAME) = 'idx_ks_wikidata_qid';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_ks_wikidata_qid ON KHACHSAN (Wikidata_Qid)',
    'SELECT ''SKIP: idx_ks_wikidata_qid already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @idx_exists
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'khachsan' AND LOWER(INDEX_NAME) = 'idx_ks_khu_vuc_du_lich';
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX idx_ks_khu_vuc_du_lich ON KHACHSAN (Khu_Vuc_Du_Lich, Trang_Thai, An_Danh_Muc_Chinh)',
    'SELECT ''SKIP: idx_ks_khu_vuc_du_lich already exists'' AS migration_note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Backfill Khu_Vuc_Du_Lich from TINH_THANH for existing KHACHSAN rows (0 rows on re-run)
UPDATE KHACHSAN k
JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
SET k.Khu_Vuc_Du_Lich = tt.Ten_Tinh_Thanh
WHERE k.Khu_Vuc_Du_Lich IS NULL;

-- ----------------------------------------------------------------------------
-- SECTION 5: Upgrade #236 Mường Thanh Grand Điện Biên Phủ to Verified OSM
--            node/4369429494 (21.400543, 103.022404; Toa_Do_Uoc_Luong: 1 -> 0).
--            Remaining 20 unverified hotels strictly keep Toa_Do_Uoc_Luong = 1.
-- ----------------------------------------------------------------------------

UPDATE KHACHSAN
SET Vi_Do                    = '21.400543',
    Kinh_Do                  = '103.022404',
    Toa_Do_Uoc_Luong         = 0,
    Muc_Do_Chinh_Xac_Toa_Do  = 'chinh_xac',
    Nguon_Toa_Do             = 'OpenStreetMap Overpass/Nominatim (ODbL)',
    Osm_Id                   = 'node/4369429494',
    Ngay_Xac_Minh_Toa_Do     = COALESCE(Ngay_Xac_Minh_Toa_Do, '2026-12-07 00:00:00'),
    Ngay_Xac_Minh_Ho_So      = COALESCE(Ngay_Xac_Minh_Ho_So, '2026-12-07')
WHERE Ma_Khach_San = 236
  AND Trang_Thai = 'reference'
  AND An_Danh_Muc_Chinh = 0
  AND (
      COALESCE(Vi_Do, '') <> '21.400543'
      OR COALESCE(Kinh_Do, '') <> '103.022404'
      OR Toa_Do_Uoc_Luong <> 0
      OR Muc_Do_Chinh_Xac_Toa_Do <> 'chinh_xac'
      OR COALESCE(Osm_Id, '') <> 'node/4369429494'
      OR Ngay_Xac_Minh_Ho_So IS NULL
  );

SELECT 'bc176_02_landmarks_and_6region_hotels_done' AS migration_status;
