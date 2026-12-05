#!/usr/bin/env python3
"""
Generate idempotent SQL migration for Report 73:
Expand demo data for BookingOne (ql_datphongkhachsan) without modifying:
- existing 7 hotels (IDs 1..7) coordinates (remain NULL)
- existing 5 bookings (IDs 1..5)
- existing Google OAuth users (IDs 296, 297) or any existing NGUOIDUNG rows
"""

from datetime import date, timedelta
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent.parent
IMG_PROP_DIR = BASE_DIR / "booking_khach_san" / "assets" / "images" / "properties"
IMG_ROOM_DIR = BASE_DIR / "booking_khach_san" / "assets" / "images" / "rooms"
OUT_SQL = Path(__file__).resolve().parent / "migration_report73_expand_demo_data.sql"

PROP_IMAGES = sorted(
    f"assets/images/properties/{p.name}"
    for p in IMG_PROP_DIR.iterdir()
    if p.is_file() and p.name not in {"default-property.jpg", "promo1.png", "promo2.png", "promo3.png"}
)

ROOM_IMAGES_STD = sorted(
    f"assets/images/rooms/{p.name}"
    for p in IMG_ROOM_DIR.iterdir()
    if p.is_file() and ("standard" in p.name or "phong_don" in p.name or p.name in {"phong1.png", "phong2.png"})
)
ROOM_IMAGES_DLX = sorted(
    f"assets/images/rooms/{p.name}"
    for p in IMG_ROOM_DIR.iterdir()
    if p.is_file() and ("deluxe" in p.name or "superior" in p.name or "phong_doi" in p.name or p.name in {"phong3.png"})
)
ROOM_IMAGES_FAM = sorted(
    f"assets/images/rooms/{p.name}"
    for p in IMG_ROOM_DIR.iterdir()
    if p.is_file() and ("family" in p.name or "suite" in p.name or "premium" in p.name or "giadinh" in p.name or p.name in {"phong4.png"})
)

assert len(PROP_IMAGES) >= 25, f"Not enough property images: {len(PROP_IMAGES)}"
assert len(ROOM_IMAGES_STD) >= 10 and len(ROOM_IMAGES_DLX) >= 10 and len(ROOM_IMAGES_FAM) >= 10

# 15 new cities (IDs 8..22) -> total 22 cities
CITIES_NEW = [
    (8, "Huế", "hue", "Cố đô di sản với Hoàng Thành, sông Hương và ẩm thực cung đình.", 16.4637, 107.5909),
    (9, "Hội An", "hoi-an", "Phố cổ đèn lồng bên sông Hoài, gần biển An Bàng.", 15.8801, 108.3380),
    (10, "Sa Pa", "sa-pa", "Thị trấn mờ sương vùng núi Tây Bắc với ruộng bậc thang và Fansipan.", 22.3364, 103.8438),
    (11, "Hạ Long", "ha-long", "Vịnh di sản thiên nhiên thế giới với hàng nghìn đảo đá vôi.", 20.9599, 107.0425),
    (12, "Quy Nhơn", "quy-nhon", "Thành phố biển bình yên với Kỳ Co, Eo Gió và hải sản tươi ngon.", 13.7830, 109.2197),
    (13, "Ninh Bình", "ninh-binh", "Quần thể danh thắng Tràng An, Tam Cốc - Bích Động hùng vĩ.", 20.2506, 105.9745),
    (14, "Phan Thiết", "phan-thiet", "Thủ đô resort Mũi Né với đồi cát bay và bờ biển nắng ấm.", 10.9289, 108.1021),
    (15, "Cần Thơ", "can-tho", "Trung tâm miền Tây sông nước nổi tiếng với chợ nổi Cái Răng.", 10.0452, 105.7469),
    (16, "Hải Phòng", "hai-phong", "Thành phố cảng hoa phượng đỏ, cửa ngõ ra đảo Cát Bà.", 20.8449, 106.6881),
    (17, "Côn Đảo", "con-dao", "Quần đảo hoang sơ với bãi biển trong xanh và di tích lịch sử.", 8.6833, 106.6000),
    (18, "Tam Đảo", "tam-dao", "Khu nghỉ dưỡng khí hậu mát mẻ quanh năm gần Hà Nội.", 21.4567, 105.6433),
    (19, "Mộc Châu", "moc-chau", "Cao nguyên xanh với đồi chè trái tim và mùa hoa rực rỡ.", 20.8453, 104.6406),
    (20, "Cát Bà", "cat-ba", "Đảo ngọc vịnh Lan Hạ với rừng quốc gia và vịnh biển đẹp.", 20.7278, 107.0486),
    (21, "Lý Sơn", "ly-son", "Đảo núi lửa nổi tiếng với cổng Tò Vò và biển xanh ngọc.", 15.3792, 109.1208),
    (22, "Tuy Hòa", "tuy-hoa", "Xứ hoa vàng trên cỏ xanh với Ghềnh Đá Đĩa và tháp Nhạn.", 13.0955, 109.3209),
]

CITY_COORDS = {
    1: (10.7769, 106.7009),
    2: (21.0285, 105.8542),
    3: (16.0544, 108.2022),
    4: (11.9404, 108.4583),
    5: (12.2388, 109.1967),
    6: (10.3460, 107.0843),
    7: (10.2899, 103.9840),
    **{cid: (lat, lng) for cid, _, _, _, lat, lng in CITIES_NEW},
}

CITY_NAMES = {
    1: "TP. Hồ Chí Minh",
    2: "Hà Nội",
    3: "Đà Nẵng",
    4: "Đà Lạt",
    5: "Nha Trang",
    6: "Vũng Tàu",
    7: "Phú Quốc",
    **{cid: name for cid, name, _, _, _, _ in CITIES_NEW},
}

# 18 new amenities (IDs 15..32) -> total 32
AMENITIES_NEW = [
    (15, "Ban công riêng", "fa-wind", "room"),
    (16, "Bồn tắm nằm", "fa-bath", "room"),
    (17, "Két an toàn", "fa-vault", "room"),
    (18, "Máy sấy tóc", "fa-fan", "room"),
    (19, "Ấm đun siêu tốc", "fa-mug-hot", "room"),
    (20, "Bàn làm việc", "fa-laptop", "room"),
    (21, "TV màn hình phẳng", "fa-tv", "room"),
    (22, "Dịch vụ giặt là", "fa-shirt", "hotel"),
    (23, "Thuê xe máy/ô tô", "fa-car", "hotel"),
    (24, "Đưa đón sân bay", "fa-plane-arrival", "hotel"),
    (25, "Quầy bar", "fa-martini-glass", "hotel"),
    (26, "Hồ bơi vô cực", "fa-water-ladder", "hotel"),
    (27, "Phòng họp", "fa-briefcase", "hotel"),
    (28, "Khu vui chơi trẻ em", "fa-children", "hotel"),
    (29, "Xe đạp miễn phí", "fa-bicycle", "hotel"),
    (30, "Trạm sạc xe điện", "fa-charging-station", "hotel"),
    (31, "Bãi biển riêng", "fa-umbrella-beach", "hotel"),
    (32, "Sân thượng ngắm cảnh", "fa-city", "hotel"),
]

# 16 new services (IDs 46..61) -> total 23
SERVICES_NEW = [
    (46, "Thuê xe máy (Demo)", "Thuê xe tay ga/xe số giao nhận tại sảnh khách sạn.", "di_chuyen", "ngày", 23),
    (47, "Giặt ủi nhanh (Demo)", "Dịch vụ giặt hấp và ủi đồ lấy trong ngày.", "tien_ich", "kg", 22),
    (48, "Đặt tour tham quan (Demo)", "Tour nửa ngày hoặc cả ngày khám phá địa phương.", "khac", "người", None),
    (49, "Trà chiều thư giãn (Demo)", "Set trà bánh Việt/Âu phục vụ tại lounge hoặc ban công.", "an_uong", "set", 25),
    (50, "Set up phòng kỷ niệm (Demo)", "Trang trí hoa tươi, nến và thiệp chúc mừng.", "khac", "gói", None),
    (51, "Giường phụ Extra Bed (Demo)", "Bổ sung giường phụ kèm gối chăn tiêu chuẩn.", "tien_ich", "đêm", None),
    (52, "Trả phòng muộn (Demo)", "Gia hạn giờ trả phòng đến 15:00 theo tình trạng phòng.", "tien_ich", "lượt", 6),
    (53, "Nhận phòng sớm (Demo)", "Nhận phòng từ 10:00 sáng kèm nước chào mừng.", "tien_ich", "lượt", 6),
    (54, "Phòng Gym & Sauna (Demo)", "Sử dụng phòng tập thể hình và phòng xông hơi.", "thu_gian", "lượt", 11),
    (55, "Tiệc BBQ ngoài trời (Demo)", "Set hải sản và thịt nướng tại sân vườn/hồ bơi.", "an_uong", "người", 4),
    (56, "Thuê xe đạp dạo phố (Demo)", "Xe đạp địa hình/thành phố kèm khóa an toàn.", "di_chuyen", "ngày", 29),
    (57, "Cano tham quan đảo (Demo)", "Vé cano ghép hoặc riêng theo tuyến biển đảo.", "di_chuyen", "lượt", 7),
    (58, "Dịch vụ trông trẻ (Demo)", "Hỗ trợ chăm sóc trẻ em theo giờ tại khu vui chơi.", "tien_ich", "giờ", 28),
    (59, "Gói trang trí sinh nhật (Demo)", "Bóng bay, bánh kem nhỏ và banner chúc mừng.", "khac", "gói", None),
    (60, "Bữa tối lãng mạn (Demo)", "Thực đơn 4 món kèm rượu vang tại nhà hàng.", "an_uong", "cặp đôi", 4),
    (61, "Thuê xe ô tô riêng (Demo)", "Xe 4-7 chỗ có tài xế đưa đón theo lịch trình.", "di_chuyen", "chuyến", 24),
]

# 43 new [Demo] hotels (IDs 8..50) -> total 50 hotels
# Spread across all 22 cities!
HOTEL_TEMPLATES = [
    # (city_id, name, loai_hinh, stars, base_price, lat_off, lng_off, noi_bat)
    (1, "[Demo] Saigon Riverside Boutique", "Boutique Hotel", 4, 1450000, 0.008, 0.011, 1),
    (1, "[Demo] Thảo Điền Garden Villa", "Villa", 4, 2100000, 0.025, 0.032, 0),
    (1, "[Demo] Tân Sơn Nhất Plaza Hotel", "Khách sạn", 3, 850000, 0.038, -0.035, 0),
    (1, "[Demo] Bến Thành Avenue Stay", "Khách sạn", 4, 1250000, -0.005, -0.004, 1),
    (2, "[Demo] Old Quarter Lantern Hotel", "Boutique Hotel", 4, 1300000, 0.006, 0.002, 1),
    (2, "[Demo] West Lake Emerald Suites", "Khách sạn", 5, 2400000, 0.032, -0.025, 1),
    (2, "[Demo] Ba Đình Lotus Inn", "Khách sạn", 3, 780000, 0.009, -0.018, 0),
    (2, "[Demo] Hanoi Heritage Boutique", "Boutique Hotel", 4, 1550000, -0.007, 0.005, 0),
    (3, "[Demo] Mỹ Khê Oceanfront Resort", "Resort", 5, 2650000, 0.005, 0.044, 1),
    (3, "[Demo] Dragon Bridge Boutique", "Boutique Hotel", 4, 1180000, 0.006, 0.024, 1),
    (3, "[Demo] Han River Central Hotel", "Khách sạn", 3, 820000, 0.012, 0.020, 0),
    (3, "[Demo] Ngũ Hành Sơn Garden Retreat", "Resort", 4, 1750000, -0.048, 0.056, 0),
    (4, "[Demo] Đà Lạt Misty Pine Homestay", "Homestay", 3, 690000, 0.012, -0.014, 0),
    (4, "[Demo] Hồ Xuân Hương Grand Hotel", "Khách sạn", 4, 1350000, -0.003, 0.006, 1),
    (4, "[Demo] Thung Lũng Hoa Villa", "Villa", 5, 2900000, 0.022, 0.015, 0),
    (5, "[Demo] Trần Phú Seaview Resort", "Resort", 5, 2500000, -0.006, 0.004, 1),
    (5, "[Demo] Nha Trang Bay Boutique", "Boutique Hotel", 4, 1150000, 0.008, -0.005, 0),
    (6, "[Demo] Bãi Sau Sunrise Hotel", "Khách sạn", 4, 1200000, 0.004, 0.012, 1),
    (6, "[Demo] Long Hải Cliffside Villa", "Villa", 5, 3100000, 0.045, 0.095, 0),
    (7, "[Demo] Dương Đông Pearl Resort", "Resort", 5, 2850000, -0.065, -0.015, 1),
    (7, "[Demo] Nam Đảo Coral Homestay", "Homestay", 3, 720000, -0.180, 0.020, 0),
    (8, "[Demo] Sông Hương Imperial Hotel", "Khách sạn", 5, 2200000, 0.004, 0.008, 1),
    (8, "[Demo] Kinh Thành Garden Homestay", "Homestay", 3, 620000, 0.010, -0.008, 0),
    (9, "[Demo] Phố Cổ Hoài River Boutique", "Boutique Hotel", 4, 1480000, -0.002, 0.003, 1),
    (9, "[Demo] An Bàng Beachfront Villa", "Villa", 5, 2750000, 0.032, 0.004, 1),
    (10, "[Demo] Fansipan Cloud View Resort", "Resort", 5, 2450000, -0.006, -0.007, 1),
    (10, "[Demo] Bản Cát Cát Timber Homestay", "Homestay", 3, 650000, -0.014, -0.009, 0),
    (11, "[Demo] Bãi Cháy Bayview Hotel", "Khách sạn", 4, 1400000, 0.002, 0.009, 1),
    (11, "[Demo] Tuần Châu Marina Resort", "Resort", 5, 2950000, -0.028, -0.045, 0),
    (12, "[Demo] Eo Gió Coastal Retreat", "Resort", 4, 1650000, 0.075, 0.070, 1),
    (12, "[Demo] Quy Nhơn City Central", "Khách sạn", 3, 750000, -0.004, 0.005, 0),
    (13, "[Demo] Tràng An Bamboo Ecolodge", "Resort", 4, 1580000, 0.008, -0.045, 1),
    (13, "[Demo] Tam Cốc Ricefield Homestay", "Homestay", 3, 590000, -0.025, -0.035, 0),
    (14, "[Demo] Mũi Né Golden Sand Resort", "Resort", 5, 2350000, 0.015, 0.165, 1),
    (14, "[Demo] Hàm Tiến Palm Boutique", "Boutique Hotel", 4, 1120000, 0.010, 0.095, 0),
    (15, "[Demo] Ninh Kiều Wharf Hotel", "Khách sạn", 4, 1080000, -0.012, 0.038, 1),
    (16, "[Demo] Lạch Tray Harbor Hotel", "Khách sạn", 4, 1190000, -0.005, 0.006, 0),
    (17, "[Demo] Côn Sơn Bay Heritage Resort", "Resort", 5, 3200000, 0.004, 0.009, 1),
    (18, "[Demo] Tam Đảo Pine Summit Villa", "Villa", 4, 1850000, 0.003, -0.002, 0),
    (19, "[Demo] Đồi Chè Mộc Châu Homestay", "Homestay", 3, 580000, -0.008, 0.014, 0),
    (20, "[Demo] Vịnh Lan Hạ Seascape Hotel", "Khách sạn", 4, 1320000, 0.004, 0.003, 1),
    (21, "[Demo] Đảo Ngọc Lý Sơn Stay", "Homestay", 3, 640000, -0.002, -0.004, 0),
    (22, "[Demo] Ghềnh Đá Đĩa Ocean Resort", "Resort", 4, 1490000, 0.012, 0.005, 0),
]

assert len(HOTEL_TEMPLATES) == 43  # 7 + 43 = 50 hotels

PROMOS_NEW = [
    (3, "Ưu đãi mùa thu 2026", "Giảm giá đặt phòng mùa thu trên toàn hệ thống Demo.", "2026-09-01", "2026-12-31"),
    (4, "Combo nghỉ dưỡng cuối tuần", "Ưu đãi cho khách đặt phòng từ 2 đêm trở lên.", "2026-10-01", "2027-03-31"),
    (5, "Khám phá di sản miền Trung", "Khuyến mãi khu vực Huế - Đà Nẵng - Hội An - Quy Nhơn.", "2026-10-15", "2027-05-31"),
    (6, "Đặt sớm giảm sâu 2027", "Ưu đãi đặt trước 14 ngày cho kỳ nghỉ năm 2027.", "2026-11-01", "2027-06-30"),
]

COUPONS_NEW = [
    (3, 3, None, "DEMO10", "phan_tram", 10, 500000, 200),
    (4, 3, None, "DEMO15", "phan_tram", 15, 1200000, 150),
    (5, 4, None, "DEMO20", "phan_tram", 20, 2500000, 100),
    (6, 5, 16, "DANANG200K", "so_tien", 200000, 1000000, 100),
    (7, 3, 21, "DALAT150K", "so_tien", 150000, 800000, 100),
    (8, 4, 27, "PHUQUOC500K", "so_tien", 500000, 2500000, 80),
    (9, 5, 29, "HUE100K", "so_tien", 100000, 600000, 120),
    (10, 3, 33, "SAPA120K", "so_tien", 120000, 700000, 120),
    (11, 4, 35, "HALONG300K", "so_tien", 300000, 1500000, 90),
    (12, 4, None, "WEEKEND12", "phan_tram", 12, 900000, 150),
    (13, 4, None, "FAMILY250K", "so_tien", 250000, 1800000, 100),
    (14, 6, None, "EARLYBIRD18", "phan_tram", 18, 1500000, 120),
    (15, 6, None, "VIP500K", "so_tien", 500000, 3500000, 60),
    (16, 3, None, "SOLO80K", "so_tien", 80000, 500000, 200),
    (17, 4, None, "COUPLE150K", "so_tien", 150000, 1000000, 150),
    (18, 6, None, "WINTER2026", "phan_tram", 14, 1000000, 150),
]

REVIEW_TITLES = [
    "[Demo] Vị trí thuận tiện, phòng sạch sẽ",
    "[Demo] Nhân viên thân thiện, đáng tiền",
    "[Demo] Không gian yên tĩnh, view đẹp",
    "[Demo] Bữa sáng ngon, check-in nhanh",
    "[Demo] Phù hợp cho kỳ nghỉ gia đình",
    "[Demo] Phòng rộng rãi, tiện nghi đầy đủ",
]

REVIEW_BODIES = [
    "Trải nghiệm lưu trú rất tốt, phòng đúng như hình ảnh mô tả và được dọn dẹp sạch sẽ mỗi ngày.",
    "Lễ tân hỗ trợ nhiệt tình từ lúc nhận phòng đến khi trả phòng, vị trí dễ di chuyển ra trung tâm.",
    "Không gian thoáng mát, wifi ổn định, phù hợp cả đi công tác lẫn nghỉ dưỡng cuối tuần.",
    "Giá phòng hợp lý so với chất lượng dịch vụ, chắc chắn sẽ quay lại trong chuyến đi tiếp theo.",
    "Gia đình mình có trẻ nhỏ nhưng mọi thứ đều rất tiện nghi và an toàn.",
]

def esc(s: str) -> str:
    return s.replace("\\", "\\\\").replace("'", "''")

lines = [
    "-- =============================================================================",
    "-- Report 73: Idempotent Demo Data Expansion for BookingOne (ql_datphongkhachsan)",
    "-- Generated by generate_migration_report73.py",
    "-- Preserves KHACHSAN 1..7 (NULL coords), DATPHONG 1..5, and NGUOIDUNG (296, 297).",
    "-- =============================================================================",
    "SET NAMES utf8mb4;",
    "SET FOREIGN_KEY_CHECKS = 0;",
    "START TRANSACTION;",
    "",
    "-- 1. TINH_THANH (15 new -> 22 total)",
]

for idx, (cid, name, slug, desc, _, _) in enumerate(CITIES_NEW):
    img = PROP_IMAGES[idx % len(PROP_IMAGES)]
    lines.append(
        f"INSERT INTO TINH_THANH (Ma_Tinh_Thanh, Ten_Tinh_Thanh, Slug, Hinh_Anh, Mo_Ta, Trang_Thai) "
        f"VALUES ({cid}, '{esc(name)}', '{slug}', '{img}', '{esc(desc)}', 'active') "
        f"ON DUPLICATE KEY UPDATE Ten_Tinh_Thanh=VALUES(Ten_Tinh_Thanh), Hinh_Anh=VALUES(Hinh_Anh);"
    )

lines += ["", "-- 2. TIENNGHI (18 new -> 32 total)"]
for tid, name, icon, loai in AMENITIES_NEW:
    lines.append(
        f"INSERT INTO TIENNGHI (Ma_Tien_Nghi, Ten_Tien_Nghi, Icon, Loai_Tien_Nghi, Trang_Thai) "
        f"VALUES ({tid}, '{esc(name)}', '{icon}', '{loai}', 'active') "
        f"ON DUPLICATE KEY UPDATE Ten_Tien_Nghi=VALUES(Ten_Tien_Nghi);"
    )

lines += ["", "-- 3. DICHVU (16 new -> 23 total)"]
for sid, name, desc, loai, unit, link in SERVICES_NEW:
    link_sql = "NULL" if link is None else str(link)
    lines.append(
        f"INSERT INTO DICHVU (Ma_Dich_Vu, Ten_Dich_Vu, Mo_Ta, Loai_Dich_Vu, Don_Vi_Tinh, Ma_Tien_Nghi_Lien_Ket, Trang_Thai) "
        f"VALUES ({sid}, '{esc(name)}', '{esc(desc)}', '{loai}', '{esc(unit)}', {link_sql}, 'active') "
        f"ON DUPLICATE KEY UPDATE Ten_Dich_Vu=VALUES(Ten_Dich_Vu);"
    )

lines += ["", "-- 4. KHACHSAN (43 new [Demo] hotels, IDs 8..50 -> 50 total)"]
hotel_rooms = []  # (room_id, hotel_id, tier_idx, price, total_rooms)
room_id = 10
anh_ks_id = 11
anh_lp_id = 11
chinh_sach_id = 8

for h_idx, (cid, name, loai_hinh, stars, base_price, lat_off, lng_off, noi_bat) in enumerate(HOTEL_TEMPLATES):
    hid = 8 + h_idx
    slug = f"demo-khach-san-{hid:02d}"
    base_lat, base_lng = CITY_COORDS[cid]
    lat = f"{base_lat + lat_off:.6f}"
    lng = f"{base_lng + lng_off:.6f}"
    city_name = CITY_NAMES[cid]
    dia_chi = f"Số {10 + h_idx * 3} Đường Trung Tâm (Demo), {city_name}"
    mo_ta_ngan = f"Cơ sở lưu trú [Demo] tiêu chuẩn {stars} sao tại {city_name}, thuận tiện tham quan và nghỉ dưỡng."
    mo_ta_ct = (
        f"<p><strong>{name}</strong> là dữ liệu mẫu phục vụ kiểm thử hệ thống BookingOne tại {city_name}. "
        f"Tọa độ ({lat}, {lng}) là tọa độ đại diện khu vực thành phố cho dữ liệu Demo.</p>"
    )
    lines.append(
        f"INSERT INTO KHACHSAN (Ma_Khach_San, Ma_Doi_Tac, Ma_Tinh_Thanh, Ten_Khach_San, Slug, Dia_Chi, "
        f"Mo_Ta_Ngan, Mo_Ta_Chi_Tiet, Loai_Hinh, So_Sao, Diem_Danh_Gia, So_Luong_Danh_Gia, Vi_Do, Kinh_Do, Trang_Thai, Noi_Bat) "
        f"VALUES ({hid}, 1, {cid}, '{esc(name)}', '{slug}', '{esc(dia_chi)}', "
        f"'{esc(mo_ta_ngan)}', '{esc(mo_ta_ct)}', '{loai_hinh}', {stars}, 4.5, 0, '{lat}', '{lng}', 'active', {noi_bat}) "
        f"ON DUPLICATE KEY UPDATE Ten_Khach_San=VALUES(Ten_Khach_San), Vi_Do=VALUES(Vi_Do), Kinh_Do=VALUES(Kinh_Do);"
    )

    # CHINHSACH_KHACHSAN
    lines.append(
        f"INSERT IGNORE INTO CHINHSACH_KHACHSAN (Ma_Chinh_Sach, Ma_Khach_San, Gio_Nhan_Phong, Gio_Tra_Phong, "
        f"Chinh_Sach_Tre_Em, Chinh_Sach_Thu_Cung, Chinh_Sach_Hut_Thuoc, Chinh_Sach_Huy, Quy_Dinh_Khac) VALUES ("
        f"{chinh_sach_id}, {hid}, '14:00:00', '12:00:00', "
        f"'Miễn phí 1 trẻ em dưới 6 tuổi ngủ chung giường.', 'Không nhận thú cưng.', 'Không hút thuốc trong phòng.', "
        f"'Hủy miễn phí trước 48 giờ nhận phòng.', 'Xuất trình CCCD/Hộ chiếu khi nhận phòng.');"
    )
    chinh_sach_id += 1

    # 2 images per hotel
    img1 = PROP_IMAGES[(h_idx * 2) % len(PROP_IMAGES)]
    img2 = PROP_IMAGES[(h_idx * 2 + 1) % len(PROP_IMAGES)]
    lines.append(
        f"INSERT IGNORE INTO ANH_KHACHSAN (Ma_Anh, Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi) "
        f"VALUES ({anh_ks_id}, {hid}, '{img1}', 1, 1), ({anh_ks_id + 1}, {hid}, '{img2}', 0, 2);"
    )
    anh_ks_id += 2

    # Hotel amenities (8 per hotel)
    h_amenities = [1, 3, 5, 6, 12, 13, 14]
    if stars >= 4:
        h_amenities += [2, 4, 8, 22]
    if stars == 5:
        h_amenities += [10, 11, 24, 26]
    val_str = ", ".join(f"({hid}, {aid})" for aid in sorted(set(h_amenities)))
    lines.append(f"INSERT IGNORE INTO KHACHSAN_TIENNGHI (Ma_Khach_San, Ma_Tien_Nghi) VALUES {val_str};")

    # Hotel services (4-6 per hotel)
    svc_ids = [41, 42, 43, 46, 47]
    if stars >= 4:
        svc_ids += [44, 45, 49, 52]
    for s_idx, sid in enumerate(svc_ids):
        is_free = 1 if sid == 43 else 0
        s_price = 0 if is_free else (120000 + (sid % 5) * 60000)
        lines.append(
            f"INSERT IGNORE INTO KHACHSAN_DICHVU (Ma_Khach_San, Ma_Dich_Vu, Gia_Dich_Vu, Mien_Phi, Bao_Gom_Trong_Gia_Phong, Ap_Dung_Tu_So_Nguoi, Trang_Thai) "
            f"VALUES ({hid}, {sid}, {s_price}, {is_free}, 0, 1, 'active');"
        )

    # Room types: 3 for 4-5 star hotels, 2 for 3-star hotels -> ~116 new room types (total 125)
    tiers = [
        ("Standard", 24, 2, 0, "1 Giường Đôi (Queen)", 1.0, 8, ROOM_IMAGES_STD),
        ("Deluxe View", 32, 2, 1, "1 Giường King hoặc 2 Giường Đơn", 1.35, 6, ROOM_IMAGES_DLX),
    ]
    if stars >= 4 or h_idx % 2 == 0:
        tiers.append(("Family Suite", 48, 4, 2, "2 Giường Đôi Lớn", 1.85, 4, ROOM_IMAGES_FAM))

    for t_idx, (t_name, sqm, adults, kids, bed, mult, qty, img_pool) in enumerate(tiers):
        r_price = int(round((base_price * mult) / 10000) * 10000)
        r_promo = int(round((r_price * 0.9) / 10000) * 10000) if t_idx >= 1 else "NULL"
        r_slug = f"demo-lp-{hid:02d}-{t_idx + 1}"
        lines.append(
            f"INSERT INTO LOAI_PHONG (Ma_Loai_Phong, Ma_Khach_San, Ten_Loai_Phong, Slug, Mo_Ta_Ngan, "
            f"Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Loai_Giuong, So_Luong_Phong, Trang_Thai) "
            f"VALUES ({room_id}, {hid}, '[Demo] Phòng {t_name}', '{r_slug}', "
            f"'Phòng {t_name} diện tích {sqm}m2 dành cho tối đa {adults} người lớn.', "
            f"{sqm}.00, {adults}, {kids}, '{bed}', {qty}, 'active') "
            f"ON DUPLICATE KEY UPDATE Ten_Loai_Phong=VALUES(Ten_Loai_Phong), So_Luong_Phong=VALUES(So_Luong_Phong);"
        )
        lines.append(
            f"INSERT INTO GIA_PHONG (Ma_Loai_Phong, Ngay_Ap_Dung, Gia_Moi_Dem, Gia_Khuyen_Mai, Trang_Thai) "
            f"VALUES ({room_id}, '2026-05-01', {r_price}.00, {r_promo if r_promo == 'NULL' else f'{r_promo}.00'}, 'active') "
            f"ON DUPLICATE KEY UPDATE Gia_Moi_Dem=VALUES(Gia_Moi_Dem), Gia_Khuyen_Mai=VALUES(Gia_Khuyen_Mai);"
        )
        r_img1 = img_pool[(h_idx + t_idx) % len(img_pool)]
        lines.append(
            f"INSERT IGNORE INTO ANH_LOAI_PHONG (Ma_Anh, Ma_Loai_Phong, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi) "
            f"VALUES ({anh_lp_id}, {room_id}, '{r_img1}', 1, 1);"
        )
        anh_lp_id += 1
        r_amen = [5, 12, 13, 14, 18, 19, 21] + ([15, 16, 20] if t_idx >= 1 else []) + ([9, 17] if t_idx == 2 else [])
        r_amen_str = ", ".join(f"({room_id}, {aid})" for aid in sorted(set(r_amen)))
        lines.append(f"INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES {r_amen_str};")

        hotel_rooms.append((room_id, hid, t_idx, r_price, qty))
        room_id += 1

lines += ["", "-- 5. KHUYENMAI & MA_GIAM_GIA (total 6 promos, 18 codes)"]
for pid, title, desc, d1, d2 in PROMOS_NEW:
    lines.append(
        f"INSERT INTO KHUYENMAI (Ma_Khuyen_Mai, Ten_Khuyen_Mai, Mo_Ta, Ngay_Bat_Dau, Ngay_Ket_Thuc, Trang_Thai) "
        f"VALUES ({pid}, '{esc(title)}', '{esc(desc)}', '{d1}', '{d2}', 'active') "
        f"ON DUPLICATE KEY UPDATE Ten_Khuyen_Mai=VALUES(Ten_Khuyen_Mai), Ngay_Ket_Thuc=VALUES(Ngay_Ket_Thuc);"
    )

for gid, pid, hid, code, loai, val, min_val, qty in COUPONS_NEW:
    h_sql = "NULL" if hid is None else str(hid)
    lines.append(
        f"INSERT INTO MA_GIAM_GIA (Ma_Giam_Gia, Ma_Khuyen_Mai, Ma_Khach_San, Code, Loai_Giam, Gia_Tri_Giam, Gia_Tri_Don_Toi_Thieu, So_Luong, Trang_Thai) "
        f"VALUES ({gid}, {pid}, {h_sql}, '{code}', '{loai}', {val}.00, {min_val}.00, {qty}, 'active') "
        f"ON DUPLICATE KEY UPDATE Gia_Tri_Giam=VALUES(Gia_Tri_Giam), Trang_Thai='active';"
    )

lines += [
    "",
    "-- 6. PHONG_TON: 180 days from 2026-11-19 across all active LOAI_PHONG (INSERT IGNORE preserves existing rows)",
    "INSERT IGNORE INTO PHONG_TON (Ma_Loai_Phong, Ngay_Luu_Tru, Tong_So_Phong, So_Phong_Da_Dat, So_Phong_Con_Trong, Dung_Ban)",
    "SELECT lp.Ma_Loai_Phong, DATE_ADD('2026-11-19', INTERVAL seq.n DAY), lp.So_Luong_Phong, 0, lp.So_Luong_Phong, 0",
    "FROM LOAI_PHONG lp",
    "CROSS JOIN (",
    "  SELECT a.N + b.N * 10 + c.N * 100 AS n",
    "  FROM (SELECT 0 N UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) a",
    "  CROSS JOIN (SELECT 0 N UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) b",
    "  CROSS JOIN (SELECT 0 N UNION ALL SELECT 1) c",
    "  WHERE a.N + b.N * 10 + c.N * 100 < 180",
    ") seq",
    "WHERE lp.Trang_Thai = 'active';",
]

lines += ["", "-- 7. DATPHONG + DATPHONG_PHONG + THANHTOAN + HOA_HONG_DON (115 [Demo] bookings -> 120 total)"]
statuses = [
    ("da_tra_phong", "da_thanh_toan", "thanh_cong", "du_dieu_kien"),
    ("da_xac_nhan", "da_thanh_toan", "thanh_cong", "du_dieu_kien"),
    ("da_nhan_phong", "da_thanh_toan", "thanh_cong", "du_dieu_kien"),
    ("cho_xac_nhan", "chua_thanh_toan", "cho_thanh_toan", "chua_du_dieu_kien"),
    ("da_huy", "hoan_tien", "hoan_tien", "da_huy_hoac_hoan"),
    ("da_xac_nhan", "dat_coc", "thanh_cong", "du_kien_dat_coc"),
]
gateways = ["vnpay", "momo", "bank_transfer", "cash"]
customers = [
    (3, "Nguyễn Văn An (Demo)", "an@gmail.com", "0901000003"),
    (4, "Trần Thị Bình (Demo)", "binh@gmail.com", "0901000004"),
    (5, "Lê Minh Khang (Demo)", "khang@gmail.com", "0901000005"),
]

start_base = date(2026, 10, 1)
for b_idx in range(115):
    dp_id = 101 + b_idx
    code = f"R73-DEMO-{b_idx + 1:03d}"
    r_id, h_id, _, r_price, _ = hotel_rooms[b_idx % len(hotel_rooms)]
    uid, cname, cemail, cphone = customers[b_idx % len(customers)]
    st_dp, st_tt, st_pay, st_hh = statuses[b_idx % len(statuses)]
    gw = gateways[b_idx % len(gateways)]
    nights = 1 + (b_idx % 4)
    if st_dp == "da_tra_phong":
        ci = start_base + timedelta(days=(b_idx % 35))
    elif st_dp == "da_nhan_phong":
        ci = date(2026, 11, 18)
    else:
        ci = date(2026, 11, 20) + timedelta(days=(b_idx % 45))
    co = ci + timedelta(days=nights)
    tam_tinh = r_price * nights
    giam = int(tam_tinh * 0.1) if b_idx % 3 == 0 else 0
    tong = tam_tinh - giam
    paid_amt = int(tong * 0.3) if st_tt == "dat_coc" else tong
    hh_rate = 10.00
    hh_exp = round(tong * 0.10, 2)
    hh_act = hh_exp if st_hh == "du_dieu_kien" else 0.00

    lines.append(
        f"INSERT IGNORE INTO DATPHONG (Ma_Dat_Phong, Ma_Don_Dat_Phong, Ma_Nguoi_Dung, Ma_Khach_San, Ngay_Nhan_Phong, Ngay_Tra_Phong, So_Dem, "
        f"Tam_Tinh, So_Tien_Giam, Tong_Tien, Trang_Thai_Dat_Phong, Trang_Thai_Thanh_Toan, Ten_Nguoi_Lien_He, Email_Lien_He, So_Dien_Thoai_Lien_He, Yeu_Cau_Dac_Biet) "
        f"VALUES ({dp_id}, '{code}', {uid}, {h_id}, '{ci}', '{co}', {nights}, {tam_tinh}.00, {giam}.00, {tong}.00, "
        f"'{st_dp}', '{st_tt}', '{esc(cname)}', '{cemail}', '{cphone}', '[Demo] Đặt phòng kiểm thử Report 73');"
    )
    lines.append(
        f"INSERT IGNORE INTO DATPHONG_PHONG (Ma_Dat_Phong_Phong, Ma_Dat_Phong, Ma_Loai_Phong, So_Luong_Phong, So_Nguoi_Lon, So_Tre_Em, Gia_Moi_Dem, Thanh_Tien) "
        f"VALUES ({dp_id}, {dp_id}, {r_id}, 1, 2, 0, {r_price}.00, {tam_tinh}.00);"
    )
    lines.append(
        f"INSERT IGNORE INTO THANHTOAN (Ma_Thanh_Toan, Ma_Dat_Phong, Ma_Giao_Dich, Cong_Thanh_Toan, So_Tien, Trang_Thai, Noi_Dung) "
        f"VALUES ({dp_id}, {dp_id}, 'TXN-{code}', '{gw}', {paid_amt}.00, '{st_pay}', '[Demo] Thanh toán {code}');"
    )
    lines.append(
        f"INSERT IGNORE INTO HOA_HONG_DON (Ma_Hoa_Hong_Don, Ma_Dat_Phong, Ma_Khach_San, Ty_Le_Hoa_Hong, Co_So_Tinh, Tien_Hoa_Hong_Du_Kien, Tien_Hoa_Hong_Thuc_Nhan, Trang_Thai_Ghi_Nhan) "
        f"VALUES ({dp_id}, {dp_id}, {h_id}, {hh_rate:.2f}, {tong}.00, {hh_exp:.2f}, {hh_act:.2f}, '{st_hh}');"
    )

lines += ["", "-- 8. DANHGIA (118 [Demo] reviews -> 120 total, attached to KHACHSAN 8..50)"]
for r_idx in range(118):
    dg_id = 101 + r_idx
    hid = 8 + (r_idx % 43)
    uid = customers[r_idx % len(customers)][0]
    score = 4 if r_idx % 3 == 0 else 5
    title = REVIEW_TITLES[r_idx % len(REVIEW_TITLES)]
    body = REVIEW_BODIES[r_idx % len(REVIEW_BODIES)]
    lines.append(
        f"INSERT IGNORE INTO DANHGIA (Ma_Danh_Gia, Ma_Nguoi_Dung, Ma_Khach_San, Ma_Dat_Phong, So_Diem, Tieu_De, Noi_Dung, Trang_Thai) "
        f"VALUES ({dg_id}, {uid}, {hid}, NULL, {score}, '{esc(title)}', '{esc(body)}', 'active');"
    )

lines += [
    "",
    "-- Update review aggregates ONLY for [Demo] hotels 8..50",
    "UPDATE KHACHSAN k",
    "SET k.So_Luong_Danh_Gia = (SELECT COUNT(*) FROM DANHGIA d WHERE d.Ma_Khach_San = k.Ma_Khach_San AND d.Trang_Thai = 'active'),",
    "    k.Diem_Danh_Gia = IFNULL((SELECT ROUND(AVG(d.So_Diem), 1) FROM DANHGIA d WHERE d.Ma_Khach_San = k.Ma_Khach_San AND d.Trang_Thai = 'active'), 4.5)",
    "WHERE k.Ma_Khach_San >= 8;",
    "",
    "COMMIT;",
    "SET FOREIGN_KEY_CHECKS = 1;",
]

OUT_SQL.write_text("\n".join(lines), encoding="utf-8")
print(f"Generated {OUT_SQL} ({len(lines)} lines, {len(hotel_rooms)} new room types).")
