#!/usr/bin/env python3
"""
Report 73.2: Refine image paths (resolve 18+ legacy paths, match themes, avoid duplicate room files)
and populate LOAI_PHONG.Mo_Ta_Chi_Tiet for all 127 Demo room types.
"""

import subprocess
from pathlib import Path

BASE = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san")
OUT_SQL = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\database\migration_report73_2_refine_images_and_details.sql")
MYSQL = r"C:\xampp\mysql\bin\mysql.exe"

lines = [
    "-- Report 73.2: Standardize local images, resolve legacy paths, and complete room details",
    "SET NAMES utf8mb4;",
    "START TRANSACTION;",
    "",
    "-- 1. Resolve legacy TINH_THANH (1..7) Hinh_Anh to verified local files",
    "UPDATE TINH_THANH SET Hinh_Anh='assets/images/properties/saigon_hotel_1.jpg' WHERE Ma_Tinh_Thanh=1;",
    "UPDATE TINH_THANH SET Hinh_Anh='assets/images/properties/hanoi_hotel_1.jpg' WHERE Ma_Tinh_Thanh=2;",
    "UPDATE TINH_THANH SET Hinh_Anh='assets/images/properties/danang_hotel_1.jpg' WHERE Ma_Tinh_Thanh=3;",
    "UPDATE TINH_THANH SET Hinh_Anh='assets/images/properties/demo_mountain_lodge_1.jpg' WHERE Ma_Tinh_Thanh=4;",
    "UPDATE TINH_THANH SET Hinh_Anh='assets/images/properties/demo_resort_beach_1.jpg' WHERE Ma_Tinh_Thanh=5;",
    "UPDATE TINH_THANH SET Hinh_Anh='assets/images/properties/my_khe_ocean_hotel_1.jpg' WHERE Ma_Tinh_Thanh=6;",
    "UPDATE TINH_THANH SET Hinh_Anh='assets/images/properties/demo_villa_garden_1.jpg' WHERE Ma_Tinh_Thanh=7;",
    "",
    "-- 2. Resolve legacy ANH_KHACHSAN (1..10) to verified matching local files",
    "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh='assets/images/properties/saigon_hotel_1.jpg' WHERE Ma_Anh=1;",
    "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh='assets/images/properties/ben_thanh_avenue_hotel_1.jpg' WHERE Ma_Anh=2;",
    "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh='assets/images/properties/saigon_riverside_boutique_hotel_1.jpg' WHERE Ma_Anh=3;",
    "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh='assets/images/properties/tan_son_nhat_plaza_hotel_1.jpg' WHERE Ma_Anh=4;",
    "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh='assets/images/properties/hanoi_hotel_1.jpg' WHERE Ma_Anh=5;",
    "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh='assets/images/properties/danang_hotel_1.jpg' WHERE Ma_Anh=6;",
    "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh='assets/images/properties/my_khe_ocean_hotel_1.jpg' WHERE Ma_Anh=7;",
    "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh='assets/images/properties/demo_mountain_lodge_1.jpg' WHERE Ma_Anh=8;",
    "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh='assets/images/properties/demo_resort_beach_1.jpg' WHERE Ma_Anh=9;",
    "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh='assets/images/properties/demo_villa_garden_1.jpg' WHERE Ma_Anh=10;",
    "",
    "-- 3. Resolve legacy ANH_LOAI_PHONG (1..10) to verified matching local files",
    "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh='assets/images/rooms/hcm_phong_don.jpg' WHERE Ma_Anh=1;",
    "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh='assets/images/rooms/hcm_phong_doi.jpg' WHERE Ma_Anh=2;",
    "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh='assets/images/rooms/demo_room_city_standard_1.jpg' WHERE Ma_Anh=3;",
    "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh='assets/images/rooms/hcm_presidential_suite.jpg' WHERE Ma_Anh=4;",
    "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh='assets/images/rooms/hn_phong_doi.jpg' WHERE Ma_Anh=5;",
    "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh='assets/images/rooms/dn_premium.jpg' WHERE Ma_Anh=6;",
    "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh='assets/images/rooms/demo_room_ocean_suite_1.jpg' WHERE Ma_Anh=7;",
    "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh='assets/images/rooms/demo_room_mountain_chalet_1.jpg' WHERE Ma_Anh=8;",
    "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh='assets/images/rooms/demo_room_ocean_suite_1.jpg' WHERE Ma_Anh=9;",
    "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh='assets/images/rooms/demo_room_garden_villa_1.jpg' WHERE Ma_Anh=10;",
    "",
    "-- 4. Assign thematic primary images to Demo hotels (8..50) using newly generated & clean assets",
    "UPDATE ANH_KHACHSAN a JOIN KHACHSAN k ON k.Ma_Khach_San=a.Ma_Khach_San SET a.Duong_Dan_Anh='assets/images/properties/demo_resort_beach_1.jpg' WHERE a.La_Anh_Chinh=1 AND k.Ma_Khach_San>=8 AND k.Loai_Hinh='Resort';",
    "UPDATE ANH_KHACHSAN a JOIN KHACHSAN k ON k.Ma_Khach_San=a.Ma_Khach_San SET a.Duong_Dan_Anh='assets/images/properties/demo_mountain_lodge_1.jpg' WHERE a.La_Anh_Chinh=1 AND k.Ma_Khach_San>=8 AND (k.Ma_Tinh_Thanh IN (4,10,18,19) OR k.Loai_Hinh='Homestay');",
    "UPDATE ANH_KHACHSAN a JOIN KHACHSAN k ON k.Ma_Khach_San=a.Ma_Khach_San SET a.Duong_Dan_Anh='assets/images/properties/demo_heritage_boutique_1.jpg' WHERE a.La_Anh_Chinh=1 AND k.Ma_Khach_San>=8 AND k.Loai_Hinh='Boutique Hotel';",
    "UPDATE ANH_KHACHSAN a JOIN KHACHSAN k ON k.Ma_Khach_San=a.Ma_Khach_San SET a.Duong_Dan_Anh='assets/images/properties/demo_villa_garden_1.jpg' WHERE a.La_Anh_Chinh=1 AND k.Ma_Khach_San>=8 AND k.Loai_Hinh='Villa';",
    "",
    "-- 5. Assign thematic images to Demo room types (10..136) avoiding duplicate room byte files",
    "UPDATE ANH_LOAI_PHONG a JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong=a.Ma_Loai_Phong JOIN KHACHSAN k ON k.Ma_Khach_San=lp.Ma_Khach_San SET a.Duong_Dan_Anh='assets/images/rooms/demo_room_city_standard_1.jpg' WHERE lp.Ma_Loai_Phong>=10 AND lp.Ten_Loai_Phong LIKE '%Standard%' AND k.Ma_Tinh_Thanh NOT IN (4,10,18,19);",
    "UPDATE ANH_LOAI_PHONG a JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong=a.Ma_Loai_Phong JOIN KHACHSAN k ON k.Ma_Khach_San=lp.Ma_Khach_San SET a.Duong_Dan_Anh='assets/images/rooms/demo_room_mountain_chalet_1.jpg' WHERE lp.Ma_Loai_Phong>=10 AND k.Ma_Tinh_Thanh IN (4,10,18,19);",
    "UPDATE ANH_LOAI_PHONG a JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong=a.Ma_Loai_Phong JOIN KHACHSAN k ON k.Ma_Khach_San=lp.Ma_Khach_San SET a.Duong_Dan_Anh='assets/images/rooms/demo_room_indochine_deluxe_1.jpg' WHERE lp.Ma_Loai_Phong>=10 AND lp.Ten_Loai_Phong LIKE '%Deluxe%' AND k.Loai_Hinh='Boutique Hotel';",
    "UPDATE ANH_LOAI_PHONG a JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong=a.Ma_Loai_Phong JOIN KHACHSAN k ON k.Ma_Khach_San=lp.Ma_Khach_San SET a.Duong_Dan_Anh='assets/images/rooms/demo_room_ocean_suite_1.jpg' WHERE lp.Ma_Loai_Phong>=10 AND lp.Ten_Loai_Phong LIKE '%Deluxe%' AND k.Loai_Hinh='Resort';",
    "UPDATE ANH_LOAI_PHONG a JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong=a.Ma_Loai_Phong JOIN KHACHSAN k ON k.Ma_Khach_San=lp.Ma_Khach_San SET a.Duong_Dan_Anh='assets/images/rooms/demo_room_garden_villa_1.jpg' WHERE lp.Ma_Loai_Phong>=10 AND k.Loai_Hinh='Villa';",
    "UPDATE ANH_LOAI_PHONG a JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong=a.Ma_Loai_Phong SET a.Duong_Dan_Anh='assets/images/rooms/demo_room_family_connecting_1.jpg' WHERE lp.Ma_Loai_Phong>=10 AND lp.Ten_Loai_Phong LIKE '%Family%';",
    "",
    "-- 6. Complete LOAI_PHONG.Mo_Ta_Chi_Tiet for all 127 Demo room types where NULL",
    "UPDATE LOAI_PHONG lp JOIN KHACHSAN k ON k.Ma_Khach_San=lp.Ma_Khach_San",
    "SET lp.Mo_Ta_Chi_Tiet = CONCAT(",
    "    '<p><strong>', lp.Ten_Loai_Phong, '</strong> tại <em>', k.Ten_Khach_San, '</em> có diện tích ', ROUND(lp.Dien_Tich_M2, 0), ' m², bố trí ', lp.Loai_Giuong, ",
    "    ', sức chứa tiêu chuẩn ', lp.So_Nguoi_Lon_Toi_Da, ' người lớn và tối đa ', lp.So_Tre_Em_Toi_Da, ' trẻ em. ',",
    "    'Trang bị điều hòa, TV màn hình phẳng, tủ lạnh, nước nóng và Wi-Fi miễn phí. (Dữ liệu mô phỏng [Demo] phục vụ kiểm thử hệ thống BookingOne).</p>'",
    ")",
    "WHERE lp.Mo_Ta_Chi_Tiet IS NULL OR TRIM(lp.Mo_Ta_Chi_Tiet) = '';",
    "",
    "COMMIT;",
]

OUT_SQL.write_text("\n".join(lines), encoding="utf-8")
subprocess.run([MYSQL, "-u", "root", "--default-character-set=utf8mb4", "ql_datphongkhachsan"], input=OUT_SQL.read_bytes(), check=True)

q_verify = """
SELECT 'legacy_anh_ks', COUNT(*) FROM ANH_KHACHSAN WHERE Duong_Dan_Anh LIKE 'assets/images/hotels/%'
UNION ALL SELECT 'legacy_anh_lp', COUNT(*) FROM ANH_LOAI_PHONG WHERE Duong_Dan_Anh LIKE 'assets/images/rooms/room-%'
UNION ALL SELECT 'legacy_tinh_thanh', COUNT(*) FROM TINH_THANH WHERE Hinh_Anh LIKE '%city-%'
UNION ALL SELECT 'lp_null_detail_desc', COUNT(*) FROM LOAI_PHONG WHERE Mo_Ta_Chi_Tiet IS NULL OR TRIM(Mo_Ta_Chi_Tiet)='';
"""
print(subprocess.check_output([MYSQL, "-u", "root", "ql_datphongkhachsan", "-e", q_verify], text=True))

out_paths = subprocess.check_output([
    MYSQL, "-u", "root", "-N", "ql_datphongkhachsan", "-e",
    "SELECT Duong_Dan_Anh FROM ANH_KHACHSAN UNION SELECT Duong_Dan_Anh FROM ANH_LOAI_PHONG UNION SELECT Hinh_Anh FROM TINH_THANH;"
], text=True)
paths = [p.strip() for p in out_paths.splitlines() if p.strip()]
missing = [p for p in paths if not (BASE / p).is_file()]
print(f"ALL DB IMAGE PATHS CHECKED: {len(paths)}, MISSING ON DISK: {len(missing)}")
if missing:
    print(missing)
    raise SystemExit(1)
