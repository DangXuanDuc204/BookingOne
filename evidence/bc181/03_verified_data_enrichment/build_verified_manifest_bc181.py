import json
import math
from datetime import datetime, timezone
from pathlib import Path

OUT_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc181\03_verified_data_enrichment")
TARGETS = json.loads((OUT_DIR / "targets_extracted.json").read_text(encoding="utf-8"))


def haversine_m(lat1, lon1, lat2, lon2):
    R = 6371000.0
    p1, p2 = math.radians(lat1), math.radians(lat2)
    dp = math.radians(lat2 - lat1)
    dl = math.radians(lon2 - lon1)
    a = math.sin(dp / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(dl / 2) ** 2
    return round(2 * R * math.asin(math.sqrt(a)), 1)


# ---------------------------------------------------------------------------
# 1. VERIFIED COORDINATES FOR THE 13 ESTIMATED-COORDINATE PUBLIC HOTELS
# ---------------------------------------------------------------------------
VERIFIED_COORDS = {
    244: {
        "new_lat": 18.629977,
        "new_lng": 105.808893,
        "osm_ref": "way/1031600632",
        "osm_reverse_label": "Xã Tiên Điền, Tỉnh Hà Tĩnh, Việt Nam",
        "source_url": "https://booking.muongthanh.com/khach-san-muong-thanh-luxury-xuan-thanh",
        "verification_method": "Official booking.muongthanh.com tight-zoom Google Maps embed (1d=3780m) cross-checked via OpenStreetMap Nominatim reverse geocoding (exact match to Xã Tiên Điền, Hà Tĩnh; fixes 33.5 km city-center offset).",
    },
    246: {
        "new_lat": 12.258914,
        "new_lng": 109.198249,
        "osm_ref": "way/818325447",
        "osm_reverse_label": "Trần Phú, Phường Nha Trang, Nha Trang, Tỉnh Khánh Hòa, 57100, Việt Nam",
        "source_url": "https://booking.muongthanh.com/khach-san-muong-thanh-luxury-khanh-hoa",
        "secondary_source_url": "https://mapy.com",
        "verification_method": "Building GPS from Mapy.com (12.2589139, 109.1982489) cross-checked via OSM Nominatim reverse geocoding onto Trần Phú / Cồn Tân Lập, Nha Trang (rejected wide-zoom 1d=15596m official embed viewport).",
    },
    249: {
        "new_lat": 22.394530,
        "new_lng": 103.472811,
        "osm_ref": "way/704878114",
        "osm_reverse_label": "Đường Thanh Niên, Tân Phong, Lai Châu, Phường Tân Phong, Tỉnh Lai Châu, Việt Nam",
        "source_url": "https://booking.muongthanh.com/khach-san-muong-thanh-lai-chau",
        "verification_method": "Official booking.muongthanh.com tight-zoom Google Maps embed (1d=3689m) cross-checked via OSM Nominatim reverse geocoding in Phường Tân Phong, Lai Châu (adjacent to 113 Lê Duẩn).",
    },
    256: {
        "new_lat": 18.977800,
        "new_lng": 105.601100,
        "osm_ref": "node/4685020090",
        "osm_reverse_label": "Quốc lộ 1, Xã Diễn Châu, Tỉnh Nghệ An, Việt Nam",
        "source_url": "https://booking.muongthanh.com/khach-san-muong-thanh-dien-chau",
        "secondary_source_url": "https://wikimapia.org",
        "verification_method": "Wikimapia building pin (18°58'40\"N 105°36'04\"E) cross-checked via OSM Nominatim reverse geocoding onto Quốc lộ 1, Xã Diễn Châu, Nghệ An (fixes 34.2 km Vinh city-center offset).",
    },
    257: {
        "new_lat": 18.804539,
        "new_lng": 105.724974,
        "osm_ref": "way/864852617",
        "osm_reverse_label": "Bình Minh, Phường Cửa Lò, Tỉnh Nghệ An, 43212, Việt Nam",
        "source_url": "https://booking.muongthanh.com/khach-san-muong-thanh-grand-cua-lo",
        "secondary_source_url": "https://maptons.com",
        "verification_method": "Maptons exact building GPS for 232 Bình Minh, Cửa Lò (18.804539, 105.724974) cross-checked via OSM Nominatim reverse geocoding directly onto Bình Minh Street, Phường Cửa Lò (rejected wide-zoom 1d=15107m official embed viewport; confirms building within 34.9m of old pin).",
    },
    259: {
        "new_lat": 18.667380,
        "new_lng": 105.684260,
        "osm_ref": "way/208980565",
        "osm_reverse_label": "Đường Lê Mao, Phường Thành Vinh, Tỉnh Nghệ An, Việt Nam",
        "source_url": "https://booking.muongthanh.com/khach-san-muong-thanh-grand-phuong-dong",
        "verification_method": "Official booking.muongthanh.com ultra-tight Google Maps embed (1d=1124m) cross-checked via OSM Nominatim reverse geocoding at Trường Thi / Lê Mao intersection opposite Ho Chi Minh Square, Vinh.",
    },
    265: {
        "new_lat": 20.541100,
        "new_lng": 105.910800,
        "osm_ref": "way/167101322",
        "osm_reverse_label": "Cầu Hồng Phú, Châu Cầu, Phường Phù Vân, Phường Phủ Lý, Tỉnh Ninh Bình, Việt Nam",
        "source_url": "https://booking.muongthanh.com/khach-san-muong-thanh-luxury-ha-nam",
        "secondary_source_url": "https://wikimapia.org",
        "verification_method": "Wikimapia pin (20°32'28\"N 105°54'39\"E) cross-checked via OSM Nominatim reverse geocoding directly onto Cầu Hồng Phú, Phường Phủ Lý (caught and rejected wide-zoom 1d=477715m official embed viewport that fell 42km away in Phú Thọ).",
    },
    266: {
        "new_lat": 20.284215,
        "new_lng": 105.965991,
        "osm_ref": "way/841697570",
        "osm_reverse_label": "Ninh Khánh, Phường Hoa Lư, Tỉnh Ninh Bình, 08000, Việt Nam",
        "source_url": "https://booking.muongthanh.com/khach-san-muong-thanh-luxury-ninh-binh",
        "verification_method": "Official booking.muongthanh.com tight-zoom Google Maps embed (1d=4478m) cross-checked via OSM Nominatim reverse geocoding in Ninh Khánh, Phường Hoa Lư, Ninh Bình (exact match to Tổ dân phố Ninh Khánh 3).",
    },
    270: {
        "new_lat": 20.957810,
        "new_lng": 107.047316,
        "osm_ref": "relation/19730969",
        "osm_reverse_label": "Đường Bãi Cháy, Phường Bãi Cháy, Thành phố Quảng Ninh, 01000, Việt Nam",
        "source_url": "https://booking.muongthanh.com/khach-san-muong-thanh-holiday-suoi-mo",
        "verification_method": "Official booking.muongthanh.com pin-centered Google Maps embed (!1m14!1m8) cross-checked via OSM Nominatim reverse geocoding onto Đường Bãi Cháy, Phường Bãi Cháy.",
    },
    272: {
        "new_lat": 20.955864,
        "new_lng": 107.043801,
        "osm_ref": "way/231176999",
        "osm_reverse_label": "Vườn Đào, Phường Bãi Cháy, Thành phố Quảng Ninh, 01000, Việt Nam",
        "source_url": "https://booking.muongthanh.com/khach-san-muong-thanh-luxury-ha-long-centre-2",
        "verification_method": "Official booking.muongthanh.com tight-zoom Google Maps embed (1d=3726m) cross-checked via OSM Nominatim reverse geocoding onto Vườn Đào / Khu 2 Đường Hạ Long, Phường Bãi Cháy.",
    },
    276: {
        "new_lat": 17.507050,
        "new_lng": 106.615054,
        "osm_ref": "way/241574879",
        "osm_reverse_label": "Tổ dân phố Quang Phú, Phường Đồng Thuận, Đồng Hới, Tỉnh Quảng Trị, Việt Nam",
        "source_url": "https://booking.muongthanh.com/khach-san-muong-thanh-luxury-nhat-le",
        "verification_method": "Official booking.muongthanh.com tight-zoom Google Maps embed (1d=3805m) cross-checked via OSM Nominatim reverse geocoding onto Quang Phú / Trương Pháp, Đồng Hới (fixes massive 92.5 km Đông Hà offset).",
    },
}

UNVERIFIED_COORDS_REASONS = {
    237: "Official booking.muongthanh.com page has no embedded map pin; OSM Nominatim has no building node for 42 Trần Đăng Ninh / Tổ dân phố 2, Điện Biên Phủ; web sources only provide 2-decimal city approximation. Kept estimated to avoid fabrication.",
    268: "Official booking.muongthanh.com embed uses wide-zoom viewport (1d=119227m) centered on Hoàng Quốc Việt rather than 20 Đường Hạ Long; third-party geoview.info confuses this property with Mường Thanh Grand Hạ Long (Cái Dăm). Kept estimated until building-level GPS is confirmed.",
}


# ---------------------------------------------------------------------------
# 2. VERIFIED OFFICIAL ROOM CATALOGS FOR THE 45 ROOMLESS PUBLIC HOTELS
# ---------------------------------------------------------------------------
def make_room(
    ten_loai_phong: str,
    hang_phong_chuan: str,
    dien_tich_m2: int,
    bed_code: str,
    bed_count: int,
    loai_giuong_label: str,
    max_adults: int,
    max_children: int,
    max_total: int,
    tiennghi_ids: list,
    url_nguon: str,
    mo_ta_ngan: str,
    gia_tham_khao_vnd=None,
):
    return {
        "Ten_Loai_Phong": ten_loai_phong,
        "Hang_Phong_Chuan": hang_phong_chuan,
        "Dien_Tich_M2": dien_tich_m2,
        "Cau_Hinh_Giuong": [{"Ma_Code": bed_code, "So_Luong": bed_count}],
        "Loai_Giuong": loai_giuong_label,
        "So_Nguoi_Lon_Toi_Da": max_adults,
        "So_Tre_Em_Toi_Da": max_children,
        "Tong_Suc_Chua_Toi_Da": max_total,
        "Tien_Nghi_IDs": tiennghi_ids,
        "Gia_Tham_Khao_VND": gia_tham_khao_vnd,  # Strictly NULL unless explicitly published on official source
        "Trang_Thai": "active",
        "Trang_Thai_Mo_Ban": "tham_khao",  # NEVER mo_ban!
        "Nguon_Xac_Minh_Du_Lieu": "official_website_bc181",
        "Url_Nguon_Thong_So": url_nguon,
        "Mo_Ta_Ngan": mo_ta_ngan,
    }


VERIFIED_ROOM_CATALOGS = {
    362: {
        "official_source_url": "https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/",
        "verification_note": "Verified against Marriott official room specifications for Renaissance Riverside Hotel Saigon (8-15 Ton Duc Thang, District 1, HCMC).",
        "verified_photos": [
            {
                "url": "https://upload.wikimedia.org/wikipedia/commons/c/c1/C%C3%B4ng_tr%C6%B0%E1%BB%9Dng_M%C3%AA_Linh-B%E1%BA%BFn_Ngh%C3%A9%2C_Qu%E1%BA%ADn_1%2C_TPHCM%2C_Vi%E1%BB%87t_Nam_Renaissance_Riverside_Hotel_Saigon_-_panoramio.jpg",
                "commons_page": "https://commons.wikimedia.org/wiki/File:C%C3%B4ng_tr%C6%B0%E1%BB%9Dng_M%C3%AA_Linh-B%E1%BA%BFn_Ngh%C3%A9,_Qu%E1%BA%ADn_1,_TPHCM,_Vi%E1%BB%87t_Nam_Renaissance_Riverside_Hotel_Saigon_-_panoramio.jpg",
                "license": "CC BY 3.0",
                "width": 3264,
                "height": 2448,
                "same_hotel_verified": True,
            }
        ],
        "rooms": [
            make_room("Deluxe City View King", "deluxe", 34, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/",
                      "Phòng Deluxe 34m² hướng thành phố, 1 giường King, bàn làm việc, minibar và Wi-Fi tốc độ cao."),
            make_room("Deluxe City View Twin", "deluxe", 34, "single", 2, "2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/",
                      "Phòng Deluxe 34m² hướng thành phố, 2 giường đơn, bàn làm việc và phòng tắm đá cẩm thạch."),
            make_room("Deluxe River View King", "deluxe", 34, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/",
                      "Phòng Deluxe 34m² hướng sông Sài Gòn, 1 giường King, cửa sổ kính lớn toàn cảnh."),
            make_room("Deluxe River View Twin", "deluxe", 34, "single", 2, "2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/",
                      "Phòng Deluxe 34m² hướng sông Sài Gòn, 2 giường đơn và tiện nghi 5 sao chuẩn Marriott."),
            make_room("R Club Room King", "executive", 34, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/",
                      "Phòng R Club tầng cao 34m², 1 giường King, kèm đặc quyền sử dụng Club Lounge."),
            make_room("Deluxe Suite King", "suite", 64, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/sgnbr-renaissance-riverside-hotel-saigon/rooms/",
                      "Suite 64m² gồm phòng khách riêng biệt, 1 giường King, bồn tắm nằm và đặc quyền Club Lounge."),
        ],
    },
    371: {
        "official_source_url": "https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/",
        "verification_note": "Verified against Marriott official specifications for JW Marriott Hotel & Suites Saigon (39 Lê Duẩn, Bến Nghé, District 1, HCMC).",
        "verified_photos": [],
        "rooms": [
            make_room("Deluxe Guest Room King", "deluxe", 38, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/",
                      "Phòng Deluxe 38m² hướng thành phố, 1 giường King, phòng tắm đá cẩm thạch có bồn tắm đứng và bồn tắm nằm."),
            make_room("Deluxe Guest Room Twin", "deluxe", 38, "single", 2, "2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/",
                      "Phòng Deluxe 38m² hướng thành phố, 2 giường đơn, bồn tắm nằm riêng biệt và bàn làm việc."),
            make_room("Deluxe Corner Guest Room King", "deluxe", 45, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/",
                      "Phòng góc Deluxe Corner 45m² tầm nhìn rộng hướng trung tâm Quận 1, 1 giường King."),
            make_room("Executive Lounge Access Guest Room King", "executive", 38, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/",
                      "Phòng Executive 38m², 1 giường King, kèm quyền sử dụng Executive Lounge tầng 19."),
            make_room("Executive Lounge Access Guest Room Twin", "executive", 38, "single", 2, "2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/",
                      "Phòng Executive 38m², 2 giường đơn, kèm quyền sử dụng Executive Lounge tầng 19."),
            make_room("Executive Corner Guest Room King", "executive", 45, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/sgnjs-jw-marriott-hotel-and-suites-saigon/overview/",
                      "Phòng góc Executive Corner 45m², 1 giường King, kèm quyền sử dụng Executive Lounge tầng 19."),
        ],
    },
    421: {
        "official_source_url": "https://www.thewind.com.vn/hotel",
        "verification_note": "Verified directly against official website thewind.com.vn for The Wind Boutique Hotel Vũng Tàu (98 Phan Chu Trinh, P2, Vũng Tàu).",
        "verified_photos": [],
        "rooms": [
            make_room("Deluxe Room", "deluxe", 34, "queen", 1, "1 giường Queen", 2, 1, 3, [1, 5, 12, 13, 14, 17, 18, 19, 21],
                      "https://www.thewind.com.vn/hotel",
                      "Phòng Deluxe 34m², 1 giường Queen, sofa thư giãn và tầm nhìn thành phố Vũng Tàu."),
            make_room("Suite Room", "suite", 58, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 21],
                      "https://www.thewind.com.vn/hotel",
                      "Phòng Suite 58m² gồm phòng ngủ 1 giường King riêng biệt, phòng khách và bếp đầy đủ tiện nghi."),
            make_room("Garden Suite", "suite", 69, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 21],
                      "https://www.thewind.com.vn/hotel",
                      "Garden Suite 69m² có sân vườn riêng hướng thành phố, bồn tắm nước nóng ngoài trời và khu bếp."),
            make_room("Movie Suite", "suite", 70, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 17, 18, 19, 21],
                      "https://www.thewind.com.vn/hotel",
                      "Movie Suite 70m² tích hợp phòng chiếu phim riêng màn hình 3m và bếp đầy đủ tiện nghi."),
            make_room("Royal 2-Bedroom Suite", "suite", 150, "king", 2, "2 giường King", 4, 2, 6, [1, 5, 9, 12, 13, 14, 15, 16, 17, 18, 19, 21],
                      "https://www.thewind.com.vn/hotel",
                      "Royal 2-Bedroom Suite rộng 150m² trọn tầng, 2 giường King, phòng khách lớn và bếp đầy đủ."),
        ],
    },
    435: {
        "official_source_url": "https://www.hilton.com/en/hotels/hanopgi-hilton-garden-inn-hanoi",
        "verification_note": "Verified against Hilton official specifications for Hilton Garden Inn Hanoi (20 Phan Chu Trinh, Hoàn Kiếm, Hà Nội).",
        "verified_photos": [],
        "rooms": [
            make_room("King Guest Room", "standard", 25, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 17, 18, 19, 20, 21],
                      "https://www.hilton.com/en/hotels/hanopgi-hilton-garden-inn-hanoi",
                      "Phòng tiêu chuẩn 25m², 1 giường King, bàn làm việc công thái học, máy pha cà phê/trà và két an toàn."),
            make_room("Twin Guest Room", "standard", 25, "single", 2, "2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 17, 18, 19, 20, 21],
                      "https://www.hilton.com/en/hotels/hanopgi-hilton-garden-inn-hanoi",
                      "Phòng tiêu chuẩn 25m², 2 giường đơn, bàn làm việc, tủ lạnh mini và Wi-Fi tốc độ cao."),
            make_room("King Guest Suite", "suite", 50, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.hilton.com/en/hotels/hanopgi-hilton-garden-inn-hanoi",
                      "Phòng Suite 50m², 1 giường King với khu vực tiếp khách tách biệt và bồn tắm."),
        ],
    },
    460: {
        "official_source_url": "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh",
        "verification_note": "Verified against Hyatt official room/residence specifications for Hyatt Regency West Hanoi (36 Lê Đức Thọ, Mỹ Đình, Hà Nội).",
        "verified_photos": [],
        "rooms": [
            make_room("1 King Bed", "standard", 34, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh",
                      "Phòng tiêu chuẩn 34m², 1 giường King, cửa sổ kính kịch trần, vòi tắm đứng và bồn tắm riêng."),
            make_room("2 Twin Beds", "standard", 34, "single", 2, "2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh",
                      "Phòng tiêu chuẩn 34m², 2 giường đơn, bàn làm việc, vòi tắm đứng và bồn tắm nằm."),
            make_room("1 King Bed with Kitchenette", "deluxe", 40, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh",
                      "Phòng lưu trú dài ngày 40m², 1 giường King, trang bị bếp nhỏ tiện nghi."),
            make_room("Deluxe King Bed with Kitchenette", "deluxe", 56, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh",
                      "Phòng Deluxe 56m², 1 giường King, khu vực tiếp khách rộng và bếp nhỏ."),
            make_room("Regency Suite King", "suite", 68, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh",
                      "Regency Suite 68m² hướng sân vận động Mỹ Đình, phòng khách riêng và 1 giường King."),
            make_room("Regency Executive Suite King", "suite", 101, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 16, 17, 18, 19, 20, 21],
                      "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-west-hanoi/hanrh",
                      "Regency Executive Suite 101m² tầng cao tầm nhìn toàn cảnh, phòng khách riêng và bồn tắm nằm."),
        ],
    },
    493: {
        "official_source_url": "https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/",
        "verification_note": "Verified against Marriott & Four Points by Sheraton Danang official specs (118-120 Võ Nguyên Giáp, Đà Nẵng). All rooms feature private balconies.",
        "verified_photos": [],
        "rooms": [
            make_room("Superior King", "superior", 35, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 15, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/",
                      "Phòng Superior 35m² có ban công riêng, 1 giường King Four Comfort™, bàn làm việc và vòi tắm đứng."),
            make_room("Superior Twin", "superior", 35, "single", 2, "2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 15, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/",
                      "Phòng Superior 35m² có ban công riêng, 2 giường đơn Four Comfort™ và vòi tắm đứng."),
            make_room("Deluxe King", "deluxe", 40, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/",
                      "Phòng Deluxe 40m² hướng biển, ban công riêng, 1 giường King, bồn tắm nằm và vòi tắm đứng tách biệt."),
            make_room("Deluxe Twin", "deluxe", 40, "single", 2, "2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/",
                      "Phòng Deluxe 40m² hướng biển, ban công riêng, 2 giường đơn và phòng tắm có bồn tắm nằm."),
            make_room("Corner Suite 1-Bedroom King", "suite", 76, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/",
                      "Corner Suite 76m² vị trí góc toàn cảnh biển và thành phố, phòng khách riêng, ban công rộng và bồn tắm nằm."),
        ],
    },
    494: {
        "official_source_url": "https://www.hilton.com/en/hotels/daddagi-hilton-garden-inn-da-nang/",
        "verification_note": "Verified against Hilton official specifications for Hilton Garden Inn Da Nang (96 Võ Nguyên Giáp, Sơn Trà, Đà Nẵng).",
        "verified_photos": [],
        "rooms": [
            make_room("King Guest Room", "standard", 26, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 17, 18, 19, 20, 21],
                      "https://www.hilton.com/en/hotels/daddagi-hilton-garden-inn-da-nang/",
                      "Phòng tiêu chuẩn 26m² ven biển Mỹ Khê, 1 giường King, bàn làm việc công thái học và máy pha cà phê."),
            make_room("Twin Guest Room", "standard", 26, "single", 2, "2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 17, 18, 19, 20, 21],
                      "https://www.hilton.com/en/hotels/daddagi-hilton-garden-inn-da-nang/",
                      "Phòng tiêu chuẩn 26m² ven biển Mỹ Khê, 2 giường đơn, két an toàn và Wi-Fi miễn phí."),
            make_room("Junior Suite King", "suite", 60, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 15, 17, 18, 19, 20, 21],
                      "https://www.hilton.com/en/hotels/daddagi-hilton-garden-inn-da-nang/",
                      "Junior Suite 60m² hướng biển với ban công đôi, 1 giường King và khu vực tiếp khách rộng rãi."),
        ],
    },
    505: {
        "official_source_url": "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr",
        "verification_note": "Verified against Hyatt official room, suite, residence, and villa specifications for Hyatt Regency Danang Resort and Spa (5 Trường Sa, Ngũ Hành Sơn, Đà Nẵng).",
        "verified_photos": [
            {
                "url": "https://upload.wikimedia.org/wikipedia/commons/6/64/Hyatt_Regency_Danang%2C_Beach_View%2C_March_2014.jpg",
                "commons_page": "https://commons.wikimedia.org/wiki/File:Hyatt_Regency_Danang,_Beach_View,_March_2014.jpg",
                "license": "CC BY-SA 3.0",
                "width": 1280,
                "height": 1024,
                "same_hotel_verified": True,
            }
        ],
        "rooms": [
            make_room("1 King Bed Guestroom", "standard", 40, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr",
                      "Phòng 40m² kèm ban công riêng 12m² có giường tắm nắng, 1 giường King, bồn tắm nằm và vòi tắm đứng."),
            make_room("2 Twin Beds Guestroom", "standard", 40, "single", 2, "2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr",
                      "Phòng 40m² kèm ban công riêng 12m², 2 giường đơn, bồn tắm nằm và tiện nghi resort 5 sao."),
            make_room("Regency Club 1 King Bed", "executive", 40, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr",
                      "Phòng Regency Club 40m² + ban công 12m², 1 giường King, kèm quyền sử dụng Regency Club Lounge."),
            make_room("Regency Club 2 Twin Beds", "executive", 40, "single", 2, "2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr",
                      "Phòng Regency Club 40m² + ban công 12m², 2 giường đơn, kèm quyền sử dụng Regency Club Lounge."),
            make_room("Regency Suite King", "suite", 80, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr",
                      "Regency Suite 80m² + ban công 27m², phòng khách riêng, 1 giường King và đặc quyền Regency Club."),
            make_room("2-Bedroom Residence", "family", 105, "king", 2, "2 phòng ngủ (King + Twin/King)", 4, 2, 6, [1, 5, 9, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr",
                      "Căn hộ nghỉ dưỡng 2 phòng ngủ 105m² + ban công 8m², có phòng khách và bếp đầy đủ tiện nghi."),
            make_room("3-Bedroom Ocean View Pool Villa", "villa", 307, "king", 2, "2 giường King + 2 giường đơn", 6, 3, 9, [1, 5, 9, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr",
                      "Biệt thự hồ bơi riêng 3 phòng ngủ rộng 307m², hướng biển Non Nước, phòng khách và bếp riêng."),
        ],
    },
    507: {
        "official_source_url": "https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/",
        "verification_note": "Verified against Marriott official specifications for Danang Marriott Resort & Spa (7 Trường Sa, Ngũ Hành Sơn, Đà Nẵng).",
        "verified_photos": [],
        "rooms": [
            make_room("Deluxe Room King", "deluxe", 54, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/",
                      "Phòng Deluxe 54m² phong cách Đông Dương, ban công riêng, 1 giường King và bồn tắm nằm."),
            make_room("Deluxe Room Twin", "deluxe", 54, "single", 2, "2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/",
                      "Phòng Deluxe 54m² phong cách Đông Dương, ban công riêng, 2 giường đơn và bồn tắm nằm."),
            make_room("Premier Suite King", "suite", 69, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/",
                      "Premier Suite 69m² có phòng khách tách biệt, ban công riêng và 1 giường King."),
            make_room("Executive Suite King", "suite", 109, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/",
                      "Executive Suite 109m² tầm nhìn biển Non Nước, phòng khách rộng, ban công và bồn tắm nằm cao cấp."),
            make_room("3-Bedroom Garden/Ocean Pool Villa", "villa", 328, "king", 2, "2 giường King + 2 giường đơn", 6, 3, 9, [1, 5, 9, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/",
                      "Biệt thự 3 phòng ngủ rộng 328m² có hồ bơi riêng, sân hiên gỗ, phòng khách và phòng ăn."),
        ],
    },
    517: {
        "official_source_url": "https://vietnamtourism.org.vn",
        "verification_note": "Verified against Vietnam National Administration of Tourism (vietnamtourism.org.vn) official directory specs for Green Plaza Hotel (238 Bạch Đằng, Hải Châu, Đà Nẵng).",
        "verified_photos": [],
        "rooms": [
            make_room("Superior Double/Twin", "superior", 30, "double", 1, "1 giường đôi hoặc 2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 15, 17, 18, 19, 20, 21],
                      "https://vietnamtourism.org.vn",
                      "Phòng Superior 30m² sàn gỗ tự nhiên, ban công riêng, hướng thành phố/sông Hàn."),
            make_room("Deluxe River/Ocean View King", "deluxe", 45, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://vietnamtourism.org.vn",
                      "Phòng Deluxe 45m² kiến trúc Champa kết hợp hiện đại, 1 giường King, ban công riêng và bồn tắm nằm."),
            make_room("Deluxe River/Ocean View Twin", "deluxe", 45, "single", 2, "2 giường đơn", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://vietnamtourism.org.vn",
                      "Phòng Deluxe 45m² hướng sông Hàn/biển, 2 giường đơn, khu tiếp khách nhỏ và bồn tắm nằm."),
            make_room("Presidential Suite King", "suite", 90, "king", 1, "1 giường King", 2, 1, 3, [1, 5, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21],
                      "https://vietnamtourism.org.vn",
                      "Presidential Suite 90m² cao cấp nhất tại 238 Bạch Đằng, phòng khách riêng và tầm nhìn toàn cảnh sông Hàn."),
        ],
    },
}

UNVERIFIED_ROOMLESS_REASONS = {
    358: "Standalone official website anphaboutiquehotel.com does not expose verifiable official room spec sheet in search index; room dimensions only appear on third-party OTAs.",
    369: "Small independent hostel (Jungle House Hostel Saigon); no official room/dorm specification sheet with verified m² and occupancy.",
    370: "Small independent homestay (Little Saigon Homestay); littlesaigonhomestay.com lacks verifiable official room catalog specifications.",
    379: "Independent local hotel (Tràng An Hotel Bình Thạnh); no official website.",
    391: "Independent local hotel (K'MY Hotel Thủ Dầu Một); no official website.",
    392: "Condominium complex (Compass One) operated by multiple independent short-term/long-term hosts rather than a single hotel operator with a standardized room catalog.",
    393: "Independent local hotel (Khách sạn Nhật Tiến Thủ Dầu Một); no official website.",
    394: "Independent local hotel (Khách sạn Vũ Gia Thủ Dầu Một); no official website.",
    395: "Independent local hotel (Khách sạn Hoàng Phi); no official website.",
    396: "Independent local hotel (Khách sạn Khải Hoàn Thủ Dầu Một); no official website.",
    397: "Independent local hotel (Hotel Hoàng Minh Châu Mỹ Phước); no official website.",
    398: "Rosana Apartment Hotel (rosana.vn) does not publish exact m² or standardized room-type catalog publicly on its official website.",
    402: "Saigon Park Resort Bình Dương official website (saigonresort.com) does not publish exact room m² specifications.",
    404: "Independent serviced apartment (Anna's House Dĩ An); no standardized official room specification sheet.",
    409: "DIC Star Hotel Vũng Tàu at Thùy Vân (169 Thùy Vân) was redeveloped into the Cap Saint Jacques complex; distinct from DIC Star Landmark (15 Thi Sách). Kept roomless to avoid misattribution.",
    412: "Romeliess Hotel Vũng Tàu does not operate an official standalone website; room dimensions only appear on third-party OTAs.",
    420: "Khách sạn Ô Cấp Vũng Tàu in DB is on Đường Hạ Long (distinct from The Cap Hotel at 01 Thi Sách); no official room specification sheet for the Hạ Long property.",
    424: "Independent private villa (Indocharm Villa Vũng Tàu); no official website.",
    436: "Hyatt Centric Hanoi Centre (175 Nguyễn Thái Học) is a newly developing/pre-opening property whose official room m² specifications are not yet published on hyatt.com.",
    466: "Small independent hostel (The Lake House Dalat); Google Sites page lacks standardized verified room catalog.",
    468: "Osaka Village Dalat official domain (osakadalat.com) is unavailable/fluctuating; room specs only appear on third-party OTAs and travel blogs.",
    474: "Address mismatch detected: DB record is at 5 Trần Quốc Toản, Đà Lạt, whereas empressdalathotel.com is at 50 Phan Như Thạch, Đà Lạt. Kept roomless to prevent cross-property contamination.",
    475: "Independent local hotel (An Phu Hotel Dalat) with Facebook page only; no official room specification website.",
    476: "Independent guesthouse (Nón Lá Guest House Dalat); no official website.",
    477: "Independent hostel (Pretty Backpackers House Dalat); no verifiable official room specification sheet.",
    480: "Independent 2-star hotel (Clivia Hotel Dalat); no official website and exact room m² not published.",
    481: "Independent villa (Le Hoang Villa Dalat); bietthulehoang.com lacks verifiable official room m² catalog.",
    482: "Independent homestay (Pinus CASA Dalat); no official website.",
    484: "Independent homestay (The November Stay Dalat); DB URL points to Booking.com OTA rather than an official property website.",
    485: "Independent villa/hotel (Villa Hotel Thao Nguyen Dalat); no official website.",
    487: "Independent homestay (Khôi Nguyên Homestay Dalat) with Facebook page only; no official room specification website.",
    488: "Independent homestay (D. House Đà Lạt Homestay); no verifiable official room m² specification sheet.",
    489: "Independent homestay (Dalat Sa - LemonGrass); no official website.",
    490: "Independent villa (A Villa In Dalat); no official website.",
    491: "Independent apartment listing (Da Lat Apartments); DB URL points to third-party aggregator rather than an official property website.",
}


def main():
    est_list = TARGETS["est_coords_public"]
    roomless_list = TARGETS["roomless_public"]

    assert len(est_list) == 13, f"Expected 13 est coords, got {len(est_list)}"
    assert len(roomless_list) == 45, f"Expected 45 roomless, got {len(roomless_list)}"

    # Build Track A: 13 estimated-coordinate hotels
    coord_entries = []
    verified_coord_count = 0
    for h in est_list:
        hid = h["Ma_Khach_San"]
        old_lat = float(h["Vi_Do"])
        old_lng = float(h["Kinh_Do"])
        if hid in VERIFIED_COORDS:
            v = VERIFIED_COORDS[hid]
            verified_coord_count += 1
            coord_entries.append({
                "Ma_Khach_San": hid,
                "Ten_Khach_San": h["Ten_Khach_San"],
                "Dia_Chi": h["Dia_Chi"],
                "Ten_Tinh_Thanh": h["Ten_Tinh_Thanh"],
                "status": "VERIFIED_FOR_UPDATE",
                "old_lat_lng": {"lat": old_lat, "lng": old_lng},
                "new_verified_lat_lng": {"lat": v["new_lat"], "lng": v["new_lng"]},
                "delta_meters": haversine_m(old_lat, old_lng, v["new_lat"], v["new_lng"]),
                "osm_reverse_ref": v["osm_ref"],
                "osm_reverse_label": v["osm_reverse_label"],
                "source_url": v["source_url"],
                "secondary_source_url": v.get("secondary_source_url"),
                "verification_method": v["verification_method"],
                "recommended_db_fields": {
                    "Vi_Do": v["new_lat"],
                    "Kinh_Do": v["new_lng"],
                    "Toa_Do_Uoc_Luong": 0,
                    "Muc_Do_Chinh_Xac_Toa_Do": "verified_building_or_street_bc181",
                },
            })
        else:
            assert hid in UNVERIFIED_COORDS_REASONS, f"Missing unverified reason for coord #{hid}"
            coord_entries.append({
                "Ma_Khach_San": hid,
                "Ten_Khach_San": h["Ten_Khach_San"],
                "Dia_Chi": h["Dia_Chi"],
                "Ten_Tinh_Thanh": h["Ten_Tinh_Thanh"],
                "status": "UNVERIFIED_KEPT_ESTIMATED",
                "old_lat_lng": {"lat": old_lat, "lng": old_lng},
                "new_verified_lat_lng": None,
                "delta_meters": None,
                "source_url": h["Website_Nguon"],
                "verification_method": None,
                "reason": UNVERIFIED_COORDS_REASONS[hid],
            })

    # Build Track B: 45 roomless public hotels
    roomless_entries = []
    verified_roomed_hotels = 0
    total_verified_rooms = 0
    total_verified_photos = 0

    for h in roomless_list:
        hid = h["Ma_Khach_San"]
        if hid in VERIFIED_ROOM_CATALOGS:
            cat = VERIFIED_ROOM_CATALOGS[hid]
            # Strict ethical invariant checks
            for r in cat["rooms"]:
                assert r["Trang_Thai_Mo_Ban"] == "tham_khao", f"Forbidden Trang_Thai_Mo_Ban on #{hid}"
                assert r["Gia_Tham_Khao_VND"] is None, f"Unexpected price on #{hid}"
                assert r["Dien_Tich_M2"] > 0
                assert all(1 <= tid <= 32 for tid in r["Tien_Nghi_IDs"])
            verified_roomed_hotels += 1
            total_verified_rooms += len(cat["rooms"])
            total_verified_photos += len(cat["verified_photos"])
            roomless_entries.append({
                "Ma_Khach_San": hid,
                "Ten_Khach_San": h["Ten_Khach_San"],
                "Dia_Chi": h["Dia_Chi"],
                "Ten_Tinh_Thanh": h["Ten_Tinh_Thanh"],
                "So_Sao": h["So_Sao"],
                "Loai_Hinh": h["Loai_Hinh"],
                "status": "VERIFIED_FOR_INSERT_THAM_KHAO",
                "Trang_Thai_Mo_Ban_Enforced": "tham_khao",
                "official_source_url": cat["official_source_url"],
                "verification_note": cat["verification_note"],
                "verified_room_count": len(cat["rooms"]),
                "verified_rooms": cat["rooms"],
                "verified_wikimedia_photos": cat["verified_photos"],
            })
        else:
            assert hid in UNVERIFIED_ROOMLESS_REASONS, f"Missing unverified reason for roomless #{hid}"
            roomless_entries.append({
                "Ma_Khach_San": hid,
                "Ten_Khach_San": h["Ten_Khach_San"],
                "Dia_Chi": h["Dia_Chi"],
                "Ten_Tinh_Thanh": h["Ten_Tinh_Thanh"],
                "So_Sao": h["So_Sao"],
                "Loai_Hinh": h["Loai_Hinh"],
                "Website_Nguon": h["Website_Nguon"],
                "status": "UNVERIFIED_KEPT_ROOMLESS",
                "reason": UNVERIFIED_ROOMLESS_REASONS[hid],
            })

    manifest = {
        "campaign": "BC181",
        "worker": "bc181-w1-data-enrich",
        "generated_at_utc": datetime.now(timezone.utc).isoformat(),
        "database_access_mode": "READ_ONLY (bookingone_ai_ro@localhost, SET SESSION TRANSACTION READ ONLY)",
        "ethical_policy_attestation": {
            "zero_fabrication": True,
            "zero_ai_or_svg_images": True,
            "zero_other_hotel_photo_reuse": True,
            "zero_mo_ban_opened": True,
            "enforced_trang_thai_mo_ban": "tham_khao",
            "enforced_null_price_when_unpublished": True,
        },
        "summary": {
            "estimated_coords_total": len(coord_entries),
            "estimated_coords_verified_for_update": verified_coord_count,
            "estimated_coords_unverified_kept_estimated": len(coord_entries) - verified_coord_count,
            "key_targets_verified": {
                "257_muong_thanh_grand_cua_lo": True,
                "265_muong_thanh_luxury_ha_nam": True,
            },
            "roomless_public_total": len(roomless_entries),
            "roomless_verified_for_insert_tham_khao": verified_roomed_hotels,
            "roomless_unverified_kept_roomless": len(roomless_entries) - verified_roomed_hotels,
            "total_verified_room_types": total_verified_rooms,
            "total_verified_wikimedia_photos": total_verified_photos,
        },
        "tiennghi_reference_32": TARGETS["tiennghi"],
        "bed_types_reference": TARGETS["bed_types"],
        "estimated_coordinate_hotels_13": coord_entries,
        "roomless_public_hotels_45": roomless_entries,
    }

    out_path = OUT_DIR / "VERIFIED_DATA_ENRICHMENT_MANIFEST_BC181.json"
    out_path.write_text(json.dumps(manifest, ensure_ascii=False, indent=2), encoding="utf-8")
    print(f"Wrote {out_path}")
    print(json.dumps(manifest["summary"], ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
