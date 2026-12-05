"""
Bộ kiểm thử thực tế cho module BookingOne_AI/src/tinh_khoang_cach.py.

Kiểm thử đầy đủ các kịch bản bắt buộc:
1. TC01: Hai tọa độ trùng nhau (khoảng cách = 0.0 km).
2. TC02: Khoảng cách gần (nội thành TP.HCM) và khoảng cách xa (Hà Nội - Đà Nẵng - TP.HCM).
3. TC03: Tọa độ âm (Nam bán cầu, Tây bán cầu, cả Vĩ độ và Kinh độ đều âm).
4. TC04: Tọa độ NULL / None / chuỗi rỗng / thiếu 1 chiều tọa độ.
5. TC05: Tọa độ vượt giới hạn [-90, 90], [-180, 180] và dữ liệu sai định dạng (chữ, bool, NaN, Inf).
6. TC06: Tính khoảng cách tới danh sách nhiều khách sạn (kết hợp dữ liệu test tách biệt có tọa độ
         xác minh và 7 khách sạn mẫu có tọa độ NULL đọc trực tiếp từ MySQL QL_DatPhongKhachSan)
         và kiểm tra sắp xếp tăng dần theo khoảng cách.
7. TC07: Kiểm tra khả năng lọc theo bán kính tối đa và tái sử dụng qua class HaversineDistanceCalculator.
"""

from __future__ import annotations

import json
import math
import os
import sys
from typing import Any, Dict, List

# Thêm thư mục gốc BookingOne_AI vào sys.path
CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(CURRENT_DIR)
if PROJECT_ROOT not in sys.path:
    sys.path.insert(0, PROJECT_ROOT)

from src.tinh_khoang_cach import (
    BAN_KINH_TRAI_DAT_KM,
    HaversineDistanceCalculator,
    kiem_tra_toa_do,
    phan_loai_va_tinh_khoang_cach_khach_san,
    tinh_khoang_cach_chi_tiet,
    tinh_khoang_cach_danh_sach_khach_san,
    tinh_khoang_cach_haversine,
)


def _fetch_mysql_sample_hotels() -> List[Dict[str, Any]]:
    """
    Đọc trực tiếp 7 khách sạn mẫu từ bảng KHACHSAN trong MySQL QL_DatPhongKhachSan
    (chỉ đọc SELECT, tuyệt đối không sửa đổi database).
    """
    try:
        import pymysql  # type: ignore

        conn = pymysql.connect(
            host="localhost",
            user="root",
            password="",
            database="QL_DatPhongKhachSan",
            charset="utf8mb4",
            cursorclass=pymysql.cursors.DictCursor,
        )
        with conn:
            with conn.cursor() as cur:
                cur.execute(
                    "SELECT Ma_Khach_San, Ten_Khach_San, Dia_Chi, Vi_Do, Kinh_Do, Trang_Thai "
                    "FROM KHACHSAN ORDER BY Ma_Khach_San ASC"
                )
                return list(cur.fetchall())
    except Exception:
        import subprocess

        php_code = (
            "$pdo = new PDO('mysql:host=localhost;dbname=QL_DatPhongKhachSan;charset=utf8mb4', 'root', '');"
            "$rows = $pdo->query('SELECT Ma_Khach_San, Ten_Khach_San, Dia_Chi, Vi_Do, Kinh_Do, Trang_Thai FROM KHACHSAN ORDER BY Ma_Khach_San ASC')->fetchAll(PDO::FETCH_ASSOC);"
            "echo json_encode($rows, JSON_UNESCAPED_UNICODE);"
        )
        proc = subprocess.run(
            [r"C:\xampp\php\php.exe", "-r", php_code],
            capture_output=True,
            text=True,
            encoding="utf-8",
            check=True,
        )
        return json.loads(proc.stdout)


def run_all_tests() -> int:
    results: List[Dict[str, Any]] = []

    def record(tc_id: str, name: str, passed: bool, evidence: str) -> None:
        status = "PASS" if passed else "FAIL"
        results.append({"id": tc_id, "name": name, "status": status, "evidence": evidence})
        print(f"[{status}] {tc_id} - {name}")
        print(f"   Evidence: {evidence}\n")

    print("=== BẮT ĐẦU KIỂM THỬ MODULE HAVERSINE (BookingOne_AI/src/tinh_khoang_cach.py) ===")
    print(f"Bán kính Trái Đất áp dụng: R = {BAN_KINH_TRAI_DAT_KM} km\n")

    # =========================================================================
    # TC01: Hai tọa độ trùng nhau
    # =========================================================================
    d_same_float = tinh_khoang_cach_haversine(10.772500, 106.698000, 10.772500, 106.698000)
    detail_same_str = tinh_khoang_cach_chi_tiet("10.772500", "106.698000", 10.7725, 106.698)
    tc01_pass = (
        d_same_float == 0.0
        and detail_same_str["hop_le"] is True
        and detail_same_str["khoang_cach_km"] == 0.0
        and detail_same_str["trung_vi_tri"] is True
    )
    record(
        "TC01",
        "Hai tọa độ trùng nhau (trả về đúng 0.0 km và cờ trung_vi_tri = True)",
        tc01_pass,
        f"Point=(10.772500, 106.698000) -> d_float={d_same_float} km | "
        f"StringvsFloat: hop_le={detail_same_str['hop_le']}, d={detail_same_str['khoang_cach_km']} km, "
        f"trung_vi_tri={detail_same_str['trung_vi_tri']}",
    )

    # =========================================================================
    # TC02: Khoảng cách gần (nội thành) và khoảng cách xa (liên tỉnh)
    # =========================================================================
    # Gần 1: Chợ Bến Thành (10.772500, 106.698000) -> Rex Hotel Saigon (10.775659, 106.701424)
    d_near_1 = tinh_khoang_cach_haversine(10.772500, 106.698000, 10.775659, 106.701424)
    # Gần 2: Chợ Bến Thành (10.772500, 106.698000) -> Lotte Hotel Saigon (10.779784, 106.706635)
    d_near_2 = tinh_khoang_cach_haversine(10.772500, 106.698000, 10.779784, 106.706635)
    # Xa 1: Hồ Hoàn Kiếm, Hà Nội (21.028511, 105.854167) -> Cầu Rồng, Đà Nẵng (16.061100, 108.227200)
    d_far_1 = tinh_khoang_cach_haversine(21.028511, 105.854167, 16.061100, 108.227200)
    # Xa 2: Hồ Hoàn Kiếm, Hà Nội (21.028511, 105.854167) -> Chợ Bến Thành, TP.HCM (10.772500, 106.698000)
    d_far_2 = tinh_khoang_cach_haversine(21.028511, 105.854167, 10.772500, 106.698000)

    tc02_pass = (
        d_near_1 is not None and 0.45 <= d_near_1 <= 0.60
        and d_near_2 is not None and 1.15 <= d_near_2 <= 1.35
        and d_far_1 is not None and 600.0 <= d_far_1 <= 615.0
        and d_far_2 is not None and 1135.0 <= d_far_2 <= 1155.0
        and d_near_1 < d_near_2 < d_far_1 < d_far_2
    )
    record(
        "TC02",
        "Tính khoảng cách gần (nội thành TP.HCM) và khoảng cách xa (Hà Nội - Đà Nẵng - TP.HCM)",
        tc02_pass,
        f"Bến Thành -> Rex Hotel = {d_near_1} km | "
        f"Bến Thành -> Lotte Hotel = {d_near_2} km | "
        f"Hà Nội -> Đà Nẵng = {d_far_1} km | "
        f"Hà Nội -> TP.HCM = {d_far_2} km",
    )

    # =========================================================================
    # TC03: Tọa độ âm (Nam bán cầu, Tây bán cầu, cả Vĩ độ & Kinh độ âm)
    # =========================================================================
    # Sydney (-33.856784, 151.215297) -> Melbourne (-37.818271, 144.967062)
    d_neg_lat = tinh_khoang_cach_haversine(-33.856784, 151.215297, -37.818271, 144.967062)
    # New York (40.758000, -73.985500) -> London (51.500729, -0.124625)
    d_neg_lng = tinh_khoang_cach_haversine(40.758000, -73.985500, 51.500729, -0.124625)
    # Buenos Aires (-34.603722, -58.381592) -> São Paulo (-23.550520, -46.633308)
    d_neg_both = tinh_khoang_cach_haversine(-34.603722, -58.381592, -23.550520, -46.633308)

    tc03_pass = (
        d_neg_lat is not None and 710.0 <= d_neg_lat <= 720.0
        and d_neg_lng is not None and 5560.0 <= d_neg_lng <= 5580.0
        and d_neg_both is not None and 1670.0 <= d_neg_both <= 1680.0
    )
    record(
        "TC03",
        "Tính khoảng cách với tọa độ âm (Nam bán cầu, Tây bán cầu, và cả 2 chiều đều âm)",
        tc03_pass,
        f"Sydney(-33.8568, 151.2153) -> Melbourne(-37.8183, 144.9671) = {d_neg_lat} km | "
        f"NewYork(40.7580, -73.9855) -> London(51.5007, -0.1246) = {d_neg_lng} km | "
        f"BuenosAires(-34.6037, -58.3816) -> SaoPaulo(-23.5505, -46.6333) = {d_neg_both} km",
    )

    # =========================================================================
    # TC04: Tọa độ NULL / None / chuỗi rỗng / thiếu 1 chiều tọa độ
    # =========================================================================
    r_null_both = tinh_khoang_cach_chi_tiet(10.7725, 106.6980, None, None)
    r_null_dest = tinh_khoang_cach_chi_tiet(None, 106.6980, 10.7756, 106.7014)
    r_empty_str = tinh_khoang_cach_chi_tiet(10.7725, 106.6980, "", "   ")
    r_null_str = tinh_khoang_cach_chi_tiet(10.7725, 106.6980, "NULL", "none")
    r_partial = tinh_khoang_cach_chi_tiet(10.7725, 106.6980, 10.7756, None)
    d_safe_none = tinh_khoang_cach_haversine(10.7725, 106.6980, None, None, raise_on_error=False)

    raised_on_null = False
    try:
        tinh_khoang_cach_haversine(10.7725, 106.6980, None, None, raise_on_error=True)
    except ValueError:
        raised_on_null = True

    tc04_pass = (
        not r_null_both["hop_le"] and r_null_both["ma_loi"] == "hotel_null_coordinates"
        and not r_null_dest["hop_le"] and r_null_dest["ma_loi"] == "destination_partial_null"
        and not r_empty_str["hop_le"] and r_empty_str["ma_loi"] == "hotel_null_coordinates"
        and not r_null_str["hop_le"] and r_null_str["ma_loi"] == "hotel_null_coordinates"
        and not r_partial["hop_le"] and r_partial["ma_loi"] == "hotel_partial_null"
        and d_safe_none is None
        and raised_on_null
    )
    record(
        "TC04",
        "Xử lý tọa độ NULL, None, chuỗi rỗng, 'NULL' và thiếu 1 chiều tọa độ",
        tc04_pass,
        f"BothNone={r_null_both['ma_loi']} | DestPartial={r_null_dest['ma_loi']} | "
        f"EmptyStr={r_empty_str['ma_loi']} | StrNULL={r_null_str['ma_loi']} | "
        f"HotelPartial={r_partial['ma_loi']} | safeReturn={d_safe_none} | raiseOnError={raised_on_null}",
    )

    # =========================================================================
    # TC05: Tọa độ vượt giới hạn [-90, 90] / [-180, 180] và sai định dạng
    # =========================================================================
    r_lat_high = tinh_khoang_cach_chi_tiet(10.7725, 106.6980, 95.123, 106.700)
    r_lat_low = tinh_khoang_cach_chi_tiet(10.7725, 106.6980, -90.001, 106.700)
    r_lng_high = tinh_khoang_cach_chi_tiet(10.7725, 106.6980, 10.775, 180.500)
    r_lng_low = tinh_khoang_cach_chi_tiet(10.7725, 106.6980, 10.775, -195.000)
    r_alpha = tinh_khoang_cach_chi_tiet(10.7725, 106.6980, "abc", "106.700")
    r_bool = tinh_khoang_cach_chi_tiet(10.7725, 106.6980, True, False)
    r_nan = tinh_khoang_cach_chi_tiet(10.7725, 106.6980, float("nan"), 106.700)
    r_inf = tinh_khoang_cach_chi_tiet(10.7725, 106.6980, 10.775, float("inf"))

    # Biên hợp lệ đúng bằng ±90 và ±180 phải được chấp nhận
    r_boundary = kiem_tra_toa_do(-90.0, 180.0)

    tc05_pass = (
        not r_lat_high["hop_le"] and r_lat_high["ma_loi"] == "hotel_lat_out_of_range"
        and not r_lat_low["hop_le"] and r_lat_low["ma_loi"] == "hotel_lat_out_of_range"
        and not r_lng_high["hop_le"] and r_lng_high["ma_loi"] == "hotel_lng_out_of_range"
        and not r_lng_low["hop_le"] and r_lng_low["ma_loi"] == "hotel_lng_out_of_range"
        and not r_alpha["hop_le"] and r_alpha["ma_loi"] == "hotel_non_numeric"
        and not r_bool["hop_le"] and r_bool["ma_loi"] == "hotel_invalid_type"
        and not r_nan["hop_le"] and r_nan["ma_loi"] == "hotel_non_finite"
        and not r_inf["hop_le"] and r_inf["ma_loi"] == "hotel_non_finite"
        and r_boundary["hop_le"] is True
    )
    record(
        "TC05",
        "Từ chối tọa độ vượt giới hạn [-90, 90], [-180, 180] và dữ liệu sai định dạng (chữ, bool, NaN, Inf)",
        tc05_pass,
        f"Lat>90={r_lat_high['ma_loi']} | Lat<-90={r_lat_low['ma_loi']} | "
        f"Lng>180={r_lng_high['ma_loi']} | Lng<-180={r_lng_low['ma_loi']} | "
        f"Alpha={r_alpha['ma_loi']} | Bool={r_bool['ma_loi']} | "
        f"NaN={r_nan['ma_loi']} | Inf={r_inf['ma_loi']} | Boundary(-90,180)={r_boundary['hop_le']}",
    )

    # =========================================================================
    # TC06: Danh sách nhiều khách sạn (7 khách sạn mẫu NULL từ MySQL + 5 khách sạn test có tọa độ xác minh)
    # =========================================================================
    mysql_sample_hotels = _fetch_mysql_sample_hotels()

    # Dữ liệu test tách biệt (các khách sạn có địa chỉ & tọa độ thực tế đã xác minh, xếp lộn xộn)
    verified_test_hotels = [
        {
            "Ma_Khach_San": 101,
            "Ten_Khach_San": "Furama Resort Danang (Test Verified)",
            "Dia_Chi": "103-105 Võ Nguyên Giáp, Khuê Mỹ, Ngũ Hành Sơn, Đà Nẵng",
            "Vi_Do": 16.039645,
            "Kinh_Do": 108.251361,
        },
        {
            "Ma_Khach_San": 102,
            "Ten_Khach_San": "Lotte Hotel Saigon (Test Verified)",
            "Dia_Chi": "2A-4A Tôn Đức Thắng, Phường Bến Nghé, Quận 1, TP. Hồ Chí Minh",
            "Vi_Do": 10.779784,
            "Kinh_Do": 106.706635,
        },
        {
            "Ma_Khach_San": 103,
            "Ten_Khach_San": "Rex Hotel Saigon (Test Verified)",
            "Dia_Chi": "141 Nguyễn Huệ, Phường Bến Nghé, Quận 1, TP. Hồ Chí Minh",
            "Vi_Do": 10.775659,
            "Kinh_Do": 106.701424,
        },
        {
            "Ma_Khach_San": 104,
            "Ten_Khach_San": "Sofitel Legend Metropole Hanoi (Test Verified)",
            "Dia_Chi": "15 Ngô Quyền, Phường Tràng Tiền, Quận Hoàn Kiếm, Hà Nội",
            "Vi_Do": 21.025611,
            "Kinh_Do": 105.855528,
        },
        {
            "Ma_Khach_San": 105,
            "Ten_Khach_San": "Caravelle Saigon Hotel (Test Verified)",
            "Dia_Chi": "19-23 Công trường Lam Sơn, Phường Bến Nghé, Quận 1, TP. Hồ Chí Minh",
            "Vi_Do": 10.776530,
            "Kinh_Do": 106.703190,
        },
        {
            "Ma_Khach_San": 106,
            "Ten_Khach_San": "Khách Sạn Test Tọa Độ Lỗi",
            "Dia_Chi": "Địa chỉ lỗi tọa độ",
            "Vi_Do": 99.999999,
            "Kinh_Do": 106.700000,
        },
    ]

    combined_hotels = mysql_sample_hotels + verified_test_hotels

    # Điểm đến của khách hàng: Chợ Bến Thành, Quận 1, TP.HCM (10.772500, 106.698000)
    dest_lat, dest_lng = 10.772500, 106.698000
    full_rank = phan_loai_va_tinh_khoang_cach_khach_san(dest_lat, dest_lng, combined_hotels)
    sorted_valid = tinh_khoang_cach_danh_sach_khach_san(dest_lat, dest_lng, combined_hotels)

    distances = [h["khoang_cach_km"] for h in sorted_valid]
    ordered_ids = [h["Ma_Khach_San"] for h in sorted_valid]
    is_sorted_asc = all(distances[i] <= distances[i + 1] for i in range(len(distances) - 1))

    # Kiểm tra các khách sạn thiếu tọa độ NULL trong MySQL đều nằm trong danh_sach_bo_qua
    # và khách sạn test tọa độ lỗi (#106) bị loại, không tự gán tọa độ giả.
    null_mysql_ids = {
        int(h["Ma_Khach_San"])
        for h in mysql_sample_hotels
        if h.get("Vi_Do") is None or h.get("Kinh_Do") is None
    }
    skipped_ids = [int(h["Ma_Khach_San"]) for h in full_rank["danh_sach_bo_qua"] if "Ma_Khach_San" in h]
    skipped_set = set(skipped_ids)
    all_null_skipped = null_mysql_ids.issubset(skipped_set)

    tc06_pass = (
        all_null_skipped
        and full_rank["tong_so_khach_san"] == len(combined_hotels)
        and full_rank["so_khach_san_hop_le"] + full_rank["so_khach_san_bo_qua"] == len(combined_hotels)
        and 106 in skipped_set
        and is_sorted_asc
        and [x for x in ordered_ids if x in {103, 105, 102, 101, 104}] == [103, 105, 102, 101, 104]
        and len(sorted_valid) >= 5
    )
    summary_sorted = ", ".join(
        f"#{h['Ma_Khach_San']} {h['Ten_Khach_San']} ({h['khoang_cach_km']} km - hạng {h['thu_hang_khoang_cach']})"
        for h in sorted_valid
    )
    record(
        "TC06",
        "Tính khoảng cách danh sách khách sạn (7 KS mẫu NULL từ MySQL + 5 KS hợp lệ + 1 KS tọa độ lỗi) & sắp xếp tăng dần",
        tc06_pass,
        f"Total={full_rank['tong_so_khach_san']} | Valid={full_rank['so_khach_san_hop_le']} | "
        f"Skipped={full_rank['so_khach_san_bo_qua']} (IDs={skipped_ids}) | "
        f"SortedAsc={is_sorted_asc} | Order: [{summary_sorted}]",
    )

    # =========================================================================
    # TC07: Lọc theo bán kính tối đa (ban_kinh_toi_da_km) & tái sử dụng qua class HaversineDistanceCalculator
    # =========================================================================
    calc = HaversineDistanceCalculator(precision=4)
    within_5km = calc.rank_hotels(dest_lat, dest_lng, combined_hotels, ban_kinh_toi_da_km=5.0)
    within_ids = [h["Ma_Khach_San"] for h in within_5km["danh_sach_hop_le"]]

    tc07_pass = (
        within_5km["hop_le"] is True
        and within_5km["so_khach_san_hop_le"] >= 3
        and [x for x in within_ids if x in {103, 105, 102}] == [103, 105, 102]
        and all(x not in within_ids for x in [101, 104])
        and all(h["khoang_cach_km"] <= 5.0 for h in within_5km["danh_sach_hop_le"])
    )
    record(
        "TC07",
        "Lọc khách sạn trong bán kính 5.0 km quanh điểm đến qua class HaversineDistanceCalculator",
        tc07_pass,
        f"Within5km Count={within_5km['so_khach_san_hop_le']} | IDs={within_ids} | "
        f"Distances={[h['khoang_cach_km'] for h in within_5km['danh_sach_hop_le']]} km",
    )

    passed_count = sum(1 for r in results if r["status"] == "PASS")
    print("=========================================================================")
    print(f"TỔNG KẾT KIỂM THỬ: {passed_count}/{len(results)} TEST CASES PASS")
    print("=========================================================================")
    return 0 if passed_count == len(results) else 1


if __name__ == "__main__":
    sys.exit(run_all_tests())
