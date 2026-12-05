"""
Test-only in-memory bookable catalog fixture for BookingOne_AI unit tests.
Used after Report 79 hid all 50 Demo hotels (An_Danh_Muc_Chinh = 1) from live MySQL,
so unit tests can verify bookable ('active') logic without re-enabling Demo hotels in production.
"""
from datetime import date, timedelta


def build_test_bookable_catalog():
    today = date(2026, 5, 20)
    nights = [(today + timedelta(days=i)).isoformat() for i in range(10)]  # 2026-05-20..2026-05-29

    amenities = [
        {"Ma_Tien_Nghi": 1, "Ten_Tien_Nghi": "Wifi miễn phí", "Loai_Tien_Nghi": "hotel", "Trang_Thai": "active"},
        {"Ma_Tien_Nghi": 2, "Ten_Tien_Nghi": "Hồ bơi", "Loai_Tien_Nghi": "hotel", "Trang_Thai": "active"},
        {"Ma_Tien_Nghi": 3, "Ten_Tien_Nghi": "Bãi đỗ xe", "Loai_Tien_Nghi": "hotel", "Trang_Thai": "active"},
        {"Ma_Tien_Nghi": 4, "Ten_Tien_Nghi": "Nhà hàng", "Loai_Tien_Nghi": "hotel", "Trang_Thai": "active"},
        {"Ma_Tien_Nghi": 5, "Ten_Tien_Nghi": "Điều hòa", "Loai_Tien_Nghi": "room", "Trang_Thai": "active"},
        {"Ma_Tien_Nghi": 6, "Ten_Tien_Nghi": "Lễ tân 24h", "Loai_Tien_Nghi": "hotel", "Trang_Thai": "active"},
        {"Ma_Tien_Nghi": 7, "Ten_Tien_Nghi": "Gần biển", "Loai_Tien_Nghi": "hotel", "Trang_Thai": "active"},
        {"Ma_Tien_Nghi": 8, "Ten_Tien_Nghi": "Bữa sáng", "Loai_Tien_Nghi": "hotel", "Trang_Thai": "active"},
        {"Ma_Tien_Nghi": 9, "Ten_Tien_Nghi": "Phòng gia đình", "Loai_Tien_Nghi": "room", "Trang_Thai": "active"},
        {"Ma_Tien_Nghi": 10, "Ten_Tien_Nghi": "Spa", "Loai_Tien_Nghi": "hotel", "Trang_Thai": "active"},
        {"Ma_Tien_Nghi": 11, "Ten_Tien_Nghi": "Gym", "Loai_Tien_Nghi": "hotel", "Trang_Thai": "active"},
        {"Ma_Tien_Nghi": 12, "Ten_Tien_Nghi": "Tủ lạnh", "Loai_Tien_Nghi": "room", "Trang_Thai": "active"},
        {"Ma_Tien_Nghi": 13, "Ten_Tien_Nghi": "Nước nóng", "Loai_Tien_Nghi": "room", "Trang_Thai": "active"},
        {"Ma_Tien_Nghi": 14, "Ten_Tien_Nghi": "Vòi tắm đứng", "Loai_Tien_Nghi": "room", "Trang_Thai": "active"},
    ]

    rooms = [
        {"Ma_Loai_Phong": 1, "Ma_Khach_San": 1, "Ten_Loai_Phong": "Standard Room", "Dien_Tich_M2": 24, "So_Nguoi_Lon_Toi_Da": 2, "So_Tre_Em_Toi_Da": 1, "Loai_Giuong": "1 Giường đôi", "So_Luong_Phong": 10, "LP_Trang_Thai": "active", "Ten_Khach_San": "Test Hotel HCM 1", "Ten_Tinh_Thanh": "TP. Hồ Chí Minh", "Loai_Hinh": "Khách sạn", "So_Sao": 3, "Diem_Danh_Gia": 8.0, "So_Luong_Danh_Gia": 40, "Vi_Do": "10.774", "Kinh_Do": "106.700", "KS_Trang_Thai": "active", "An_Danh_Muc_Chinh": 0, "Gia_Hien_Tai": 429030.0},
        {"Ma_Loai_Phong": 2, "Ma_Khach_San": 1, "Ten_Loai_Phong": "Deluxe Room", "Dien_Tich_M2": 32, "So_Nguoi_Lon_Toi_Da": 2, "So_Tre_Em_Toi_Da": 1, "Loai_Giuong": "1 Giường King", "So_Luong_Phong": 8, "LP_Trang_Thai": "active", "Ten_Khach_San": "Test Hotel HCM 1", "Ten_Tinh_Thanh": "TP. Hồ Chí Minh", "Loai_Hinh": "Khách sạn", "So_Sao": 3, "Diem_Danh_Gia": 8.2, "So_Luong_Danh_Gia": 40, "Vi_Do": "10.774", "Kinh_Do": "106.700", "KS_Trang_Thai": "active", "An_Danh_Muc_Chinh": 0, "Gia_Hien_Tai": 1050000.0},
        {"Ma_Loai_Phong": 3, "Ma_Khach_San": 2, "Ten_Loai_Phong": "Executive Suite", "Dien_Tich_M2": 50, "So_Nguoi_Lon_Toi_Da": 3, "So_Tre_Em_Toi_Da": 1, "Loai_Giuong": "1 Giường King", "So_Luong_Phong": 5, "LP_Trang_Thai": "active", "Ten_Khach_San": "Test Palace HCM 2", "Ten_Tinh_Thanh": "TP. Hồ Chí Minh", "Loai_Hinh": "Khách sạn", "So_Sao": 5, "Diem_Danh_Gia": 9.1, "So_Luong_Danh_Gia": 85, "Vi_Do": "10.776", "Kinh_Do": "106.703", "KS_Trang_Thai": "active", "An_Danh_Muc_Chinh": 0, "Gia_Hien_Tai": 2200000.0},
        {"Ma_Loai_Phong": 4, "Ma_Khach_San": 3, "Ten_Loai_Phong": "Hanoi Lake Standard", "Dien_Tich_M2": 26, "So_Nguoi_Lon_Toi_Da": 2, "So_Tre_Em_Toi_Da": 1, "Loai_Giuong": "1 Giường đôi", "So_Luong_Phong": 6, "LP_Trang_Thai": "active", "Ten_Khach_San": "Test Hotel Hanoi 3", "Ten_Tinh_Thanh": "Hà Nội", "Loai_Hinh": "Khách sạn", "So_Sao": 4, "Diem_Danh_Gia": 8.5, "So_Luong_Danh_Gia": 55, "Vi_Do": "21.028", "Kinh_Do": "105.854", "KS_Trang_Thai": "active", "An_Danh_Muc_Chinh": 0, "Gia_Hien_Tai": 1250000.0},
        {"Ma_Loai_Phong": 5, "Ma_Khach_San": 4, "Ten_Loai_Phong": "Oceanfront Villa", "Dien_Tich_M2": 45, "So_Nguoi_Lon_Toi_Da": 2, "So_Tre_Em_Toi_Da": 1, "Loai_Giuong": "1 Giường King", "So_Luong_Phong": 6, "LP_Trang_Thai": "active", "Ten_Khach_San": "Test Beach Danang 4", "Ten_Tinh_Thanh": "Đà Nẵng", "Loai_Hinh": "Resort", "So_Sao": 5, "Diem_Danh_Gia": 9.3, "So_Luong_Danh_Gia": 110, "Vi_Do": "16.039", "Kinh_Do": "108.250", "KS_Trang_Thai": "active", "An_Danh_Muc_Chinh": 0, "Gia_Hien_Tai": 1600000.0},
        {"Ma_Loai_Phong": 6, "Ma_Khach_San": 4, "Ten_Loai_Phong": "Garden Resort Suite", "Dien_Tich_M2": 58, "So_Nguoi_Lon_Toi_Da": 3, "So_Tre_Em_Toi_Da": 1, "Loai_Giuong": "1 Giường King", "So_Luong_Phong": 6, "LP_Trang_Thai": "active", "Ten_Khach_San": "Test Beach Danang 4", "Ten_Tinh_Thanh": "Đà Nẵng", "Loai_Hinh": "Resort", "So_Sao": 5, "Diem_Danh_Gia": 9.2, "So_Luong_Danh_Gia": 90, "Vi_Do": "16.039", "Kinh_Do": "108.250", "KS_Trang_Thai": "active", "An_Danh_Muc_Chinh": 0, "Gia_Hien_Tai": 3200000.0},
        {"Ma_Loai_Phong": 7, "Ma_Khach_San": 5, "Ten_Loai_Phong": "Pine View Room", "Dien_Tich_M2": 28, "So_Nguoi_Lon_Toi_Da": 2, "So_Tre_Em_Toi_Da": 1, "Loai_Giuong": "1 Giường đôi", "So_Luong_Phong": 6, "LP_Trang_Thai": "active", "Ten_Khach_San": "Test Pine Dalat 5", "Ten_Tinh_Thanh": "Đà Lạt", "Loai_Hinh": "Khách sạn", "So_Sao": 4, "Diem_Danh_Gia": 8.4, "So_Luong_Danh_Gia": 50, "Vi_Do": None, "Kinh_Do": None, "KS_Trang_Thai": "active", "An_Danh_Muc_Chinh": 0, "Gia_Hien_Tai": 700000.0},
        {"Ma_Loai_Phong": 8, "Ma_Khach_San": 6, "Ten_Loai_Phong": "Sea Breeze Twin", "Dien_Tich_M2": 30, "So_Nguoi_Lon_Toi_Da": 2, "So_Tre_Em_Toi_Da": 1, "Loai_Giuong": "2 Giường đơn", "So_Luong_Phong": 7, "LP_Trang_Thai": "active", "Ten_Khach_San": "Test Ocean Nha Trang 6", "Ten_Tinh_Thanh": "Nha Trang", "Loai_Hinh": "Khách sạn", "So_Sao": 4, "Diem_Danh_Gia": 8.6, "So_Luong_Danh_Gia": 60, "Vi_Do": "12.238", "Kinh_Do": "109.196", "KS_Trang_Thai": "active", "An_Danh_Muc_Chinh": 0, "Gia_Hien_Tai": 820000.0},
        {"Ma_Loai_Phong": 9, "Ma_Khach_San": 7, "Ten_Loai_Phong": "Sunset Beach Bungalow", "Dien_Tich_M2": 45, "So_Nguoi_Lon_Toi_Da": 2, "So_Tre_Em_Toi_Da": 1, "Loai_Giuong": "1 Giường King", "So_Luong_Phong": 4, "LP_Trang_Thai": "active", "Ten_Khach_San": "Test Sunset Phu Quoc 7", "Ten_Tinh_Thanh": "Phú Quốc", "Loai_Hinh": "Resort", "So_Sao": 5, "Diem_Danh_Gia": 9.0, "So_Luong_Danh_Gia": 70, "Vi_Do": "10.175", "Kinh_Do": "103.972", "KS_Trang_Thai": "active", "An_Danh_Muc_Chinh": 0, "Gia_Hien_Tai": 1990000.0},
    ]

    hotel_amenities = [
        {"Ma_Khach_San": 1, "Ma_Tien_Nghi": 1}, {"Ma_Khach_San": 1, "Ma_Tien_Nghi": 8},
        {"Ma_Khach_San": 2, "Ma_Tien_Nghi": 1}, {"Ma_Khach_San": 2, "Ma_Tien_Nghi": 2}, {"Ma_Khach_San": 2, "Ma_Tien_Nghi": 8},
        {"Ma_Khach_San": 3, "Ma_Tien_Nghi": 1}, {"Ma_Khach_San": 3, "Ma_Tien_Nghi": 8},
        {"Ma_Khach_San": 4, "Ma_Tien_Nghi": 1}, {"Ma_Khach_San": 4, "Ma_Tien_Nghi": 2}, {"Ma_Khach_San": 4, "Ma_Tien_Nghi": 7}, {"Ma_Khach_San": 4, "Ma_Tien_Nghi": 8}, {"Ma_Khach_San": 4, "Ma_Tien_Nghi": 10},
        {"Ma_Khach_San": 5, "Ma_Tien_Nghi": 1},
        {"Ma_Khach_San": 6, "Ma_Tien_Nghi": 1}, {"Ma_Khach_San": 6, "Ma_Tien_Nghi": 7},
        {"Ma_Khach_San": 7, "Ma_Tien_Nghi": 1}, {"Ma_Khach_San": 7, "Ma_Tien_Nghi": 2}, {"Ma_Khach_San": 7, "Ma_Tien_Nghi": 7}, {"Ma_Khach_San": 7, "Ma_Tien_Nghi": 8}, {"Ma_Khach_San": 7, "Ma_Tien_Nghi": 10},
    ]
    room_amenities = [{"Ma_Loai_Phong": r["Ma_Loai_Phong"], "Ma_Tien_Nghi": 5} for r in rooms]
    room_amenities.append({"Ma_Loai_Phong": 1, "Ma_Tien_Nghi": 9})  # Phòng gia đình only on LP#1

    inventory = []
    room_prices = []
    for r in rooms:
        rid = r["Ma_Loai_Phong"]
        for d in nights:
            # Match original PHONG_TON test fixture:
            # - Only LP#1 and LP#2 have inventory on 2026-05-21 (2-night test)
            if d == "2026-05-21" and rid not in (1, 2):
                continue
            avail = 2 if (d == "2026-05-20" and rid in (1, 5, 6)) else 5
            inventory.append({"Ma_Loai_Phong": rid, "Ngay_Luu_Tru": d, "So_Phong_Con_Trong": avail, "Dung_Ban": 0})
            if rid != 1:
                room_prices.append({"Ma_Loai_Phong": rid, "Ngay_Ap_Dung": d, "Gia_Moi_Dem": r["Gia_Hien_Tai"], "Gia_Khuyen_Mai": None})
        if rid == 1:
            room_prices.append({"Ma_Loai_Phong": 1, "Ngay_Ap_Dung": "2026-05-19", "Gia_Moi_Dem": r["Gia_Hien_Tai"], "Gia_Khuyen_Mai": None})

    return {
        "rooms": rooms,
        "amenities": amenities,
        "hotel_amenities": hotel_amenities,
        "room_amenities": room_amenities,
        "inventory": inventory,
        "room_prices": room_prices,
    }
