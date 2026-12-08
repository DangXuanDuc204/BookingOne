"""
Module tính khoảng cách địa lý Haversine cho hệ thống BookingOne.

Chức năng chính:
1. Kiểm tra tính hợp lệ của tọa độ địa lý (Vĩ độ [-90, 90], Kinh độ [-180, 180]),
   xử lý NULL/None, dữ liệu sai định dạng, NaN/Inf, kiểu boolean.
2. Tính khoảng cách đường chim bay (great-circle distance) bằng công thức Haversine
   giữa vị trí điểm đến của khách hàng và vị trí khách sạn theo đơn vị kilômét (km).
3. Xử lý chính xác trường hợp hai vị trí trùng nhau (0.0 km) và tọa độ âm.
4. Tính khoảng cách tới danh sách khách sạn có tọa độ hợp lệ và sắp xếp tăng dần
   theo khoảng cách (bỏ qua khách sạn thiếu tọa độ hoặc tọa độ không hợp lệ, tuyệt đối
   không tự gán tọa độ giả).
5. Thiết kế độc lập, dễ dàng tái sử dụng trong Recommendation System.
"""

from __future__ import annotations

import math
import re
from typing import Any, Dict, Iterable, List, Optional, Tuple, Union

# Bán kính trung bình của Trái Đất theo chuẩn IUGG (đơn vị: km)
BAN_KINH_TRAI_DAT_KM: float = 6371.0
EARTH_RADIUS_KM: float = BAN_KINH_TRAI_DAT_KM

_NUMERIC_PATTERN = re.compile(r"^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$")


def _parse_single_coordinate(value: Any, ten_truong: str) -> Tuple[bool, bool, Optional[float], str, str]:
    """
    Phân tích và kiểm tra một giá trị tọa độ đơn lẻ (vĩ độ hoặc kinh độ).

    Returns:
        Tuple (hop_le, is_null, gia_tri_float, ma_loi, thong_bao)
    """
    if value is None:
        return (
            False,
            True,
            None,
            "null_coordinate",
            f"{ten_truong} đang để trống (NULL/None).",
        )

    # Trong Python, isinstance(True, (int, float)) == True nên phải chặn bool trước
    if isinstance(value, bool):
        return (
            False,
            False,
            None,
            "invalid_type",
            f"{ten_truong} không chấp nhận kiểu boolean ({value}).",
        )

    if isinstance(value, (list, tuple, dict, set)):
        return (
            False,
            False,
            None,
            "invalid_type",
            f"{ten_truong} có kiểu dữ liệu cấu trúc không hợp lệ ({type(value).__name__}).",
        )

    if isinstance(value, (int, float)):
        if math.isnan(value) or math.isinf(value):
            return (
                False,
                False,
                None,
                "non_finite",
                f"{ten_truong} không được là NaN hoặc vô cực (Inf).",
            )
        return True, False, float(value), "ok", "Hợp lệ."

    if isinstance(value, str):
        text = value.strip()
        if text == "" or text.lower() in {"null", "none", "nil"}:
            return (
                False,
                True,
                None,
                "null_coordinate",
                f"{ten_truong} đang là chuỗi rỗng hoặc NULL.",
            )
        if text.lower() in {"nan", "+nan", "-nan", "inf", "+inf", "-inf", "infinity", "-infinity"}:
            return (
                False,
                False,
                None,
                "non_finite",
                f"{ten_truong} không được là NaN hoặc Inf.",
            )
        if not _NUMERIC_PATTERN.match(text):
            return (
                False,
                False,
                None,
                "non_numeric",
                f"{ten_truong} ('{value}') không phải định dạng số thực hợp lệ.",
            )
        try:
            num = float(text)
        except ValueError:
            return (
                False,
                False,
                None,
                "non_numeric",
                f"Không thể chuyển đổi {ten_truong} ('{value}') sang số thực.",
            )
        if math.isnan(num) or math.isinf(num):
            return (
                False,
                False,
                None,
                "non_finite",
                f"{ten_truong} vượt ngưỡng số thực hữu hạn.",
            )
        return True, False, num, "ok", "Hợp lệ."

    return (
        False,
        False,
        None,
        "invalid_type",
        f"{ten_truong} có kiểu dữ liệu không được hỗ trợ ({type(value).__name__}).",
    )


def kiem_tra_toa_do(vi_do: Any, kinh_do: Any) -> Dict[str, Any]:
    """
    Kiểm tra tính hợp lệ của cặp tọa độ (Vĩ độ, Kinh độ).

    Quy tắc:
    - Không chấp nhận NULL/None, chuỗi rỗng, kiểu boolean, chữ cái, NaN, Inf.
    - Vĩ độ (vi_do / latitude) phải nằm trong đoạn [-90.0, 90.0].
    - Kinh độ (kinh_do / longitude) phải nằm trong đoạn [-180.0, 180.0].

    Args:
        vi_do: Vĩ độ cần kiểm tra.
        kinh_do: Kinh độ cần kiểm tra.

    Returns:
        Dict chứa trạng thái 'hop_le' ('valid'), 'is_null', 'vi_do', 'kinh_do',
        'ma_loi' ('reason') và 'thong_bao' ('message').
    """
    ok_lat, null_lat, lat_val, err_lat, msg_lat = _parse_single_coordinate(vi_do, "Vĩ độ (Vi_Do)")
    ok_lng, null_lng, lng_val, err_lng, msg_lng = _parse_single_coordinate(kinh_do, "Kinh độ (Kinh_Do)")

    if null_lat and null_lng:
        return {
            "hop_le": False,
            "valid": False,
            "is_null": True,
            "vi_do": None,
            "kinh_do": None,
            "ma_loi": "null_coordinates",
            "reason": "null_coordinates",
            "thong_bao": "Cả Vĩ độ và Kinh độ đều đang để trống (NULL).",
            "message": "Cả Vĩ độ và Kinh độ đều đang để trống (NULL).",
        }

    if null_lat or null_lng:
        missing_name = "Vĩ độ (Vi_Do)" if null_lat else "Kinh độ (Kinh_Do)"
        return {
            "hop_le": False,
            "valid": False,
            "is_null": True,
            "vi_do": None,
            "kinh_do": None,
            "ma_loi": "partial_null",
            "reason": "partial_null",
            "thong_bao": f"Thiếu {missing_name}; phải cung cấp đủ cả Vĩ độ và Kinh độ.",
            "message": f"Thiếu {missing_name}; phải cung cấp đủ cả Vĩ độ và Kinh độ.",
        }

    if not ok_lat:
        return {
            "hop_le": False,
            "valid": False,
            "is_null": False,
            "vi_do": None,
            "kinh_do": None,
            "ma_loi": err_lat,
            "reason": err_lat,
            "thong_bao": msg_lat,
            "message": msg_lat,
        }

    if not ok_lng:
        return {
            "hop_le": False,
            "valid": False,
            "is_null": False,
            "vi_do": None,
            "kinh_do": None,
            "ma_loi": err_lng,
            "reason": err_lng,
            "thong_bao": msg_lng,
            "message": msg_lng,
        }

    assert lat_val is not None and lng_val is not None

    if lat_val < -90.0 or lat_val > 90.0:
        msg = f"Vĩ độ ({lat_val}) vượt giới hạn hợp lệ [-90, 90]."
        return {
            "hop_le": False,
            "valid": False,
            "is_null": False,
            "vi_do": None,
            "kinh_do": None,
            "ma_loi": "lat_out_of_range",
            "reason": "lat_out_of_range",
            "thong_bao": msg,
            "message": msg,
        }

    if lng_val < -180.0 or lng_val > 180.0:
        msg = f"Kinh độ ({lng_val}) vượt giới hạn hợp lệ [-180, 180]."
        return {
            "hop_le": False,
            "valid": False,
            "is_null": False,
            "vi_do": None,
            "kinh_do": None,
            "ma_loi": "lng_out_of_range",
            "reason": "lng_out_of_range",
            "thong_bao": msg,
            "message": msg,
        }

    return {
        "hop_le": True,
        "valid": True,
        "is_null": False,
        "vi_do": round(lat_val, 7),
        "kinh_do": round(lng_val, 7),
        "ma_loi": "ok",
        "reason": "ok",
        "thong_bao": "Tọa độ hợp lệ.",
        "message": "Tọa độ hợp lệ.",
    }


def tinh_khoang_cach_chi_tiet(
    vi_do_diem_den: Any,
    kinh_do_diem_den: Any,
    vi_do_khach_san: Any,
    kinh_do_khach_san: Any,
    so_chu_so_thap_phan: Optional[int] = 4,
    ban_kinh_trai_dat_km: float = BAN_KINH_TRAI_DAT_KM,
) -> Dict[str, Any]:
    """
    Tính khoảng cách đường chim bay Haversine giữa điểm đến của khách hàng và khách sạn,
    trả về kết quả chi tiết kèm trạng thái kiểm tra.

    Công thức Haversine:
        Δφ = rad(φ2 - φ1)
        Δλ = rad(λ2 - λ1)
        a  = sin²(Δφ / 2) + cos(rad(φ1)) * cos(rad(φ2)) * sin²(Δλ / 2)
        c  = 2 * atan2(√a, √(1 - a))
        d  = R * c  (với R = 6371.0 km)

    Args:
        vi_do_diem_den: Vĩ độ điểm đến của khách hàng [-90, 90].
        kinh_do_diem_den: Kinh độ điểm đến của khách hàng [-180, 180].
        vi_do_khach_san: Vĩ độ khách sạn [-90, 90].
        kinh_do_khach_san: Kinh độ khách sạn [-180, 180].
        so_chu_so_thap_phan: Số chữ số thập phân làm tròn kết quả km (None để giữ nguyên float).
        ban_kinh_trai_dat_km: Bán kính Trái Đất tính bằng km (mặc định 6371.0 km).

    Returns:
        Dict kết quả gồm:
            - hop_le (bool): Có tính được khoảng cách hợp lệ hay không
            - khoang_cach_km (float | None): Khoảng cách đường chim bay (km)
            - don_vi (str): 'km'
            - trung_vi_tri (bool): True nếu hai tọa độ trùng nhau
            - diem_den (dict | None): {'vi_do': float, 'kinh_do': float}
            - khach_san (dict | None): {'vi_do': float, 'kinh_do': float}
            - ma_loi (str): Mã lỗi nếu có ('ok' nếu thành công)
            - thong_bao (str): Mô tả chi tiết
    """
    check_dest = kiem_tra_toa_do(vi_do_diem_den, kinh_do_diem_den)
    if not check_dest["hop_le"]:
        return {
            "hop_le": False,
            "valid": False,
            "khoang_cach_km": None,
            "distance_km": None,
            "don_vi": "km",
            "trung_vi_tri": False,
            "diem_den": None,
            "khach_san": None,
            "ma_loi": f"destination_{check_dest['ma_loi']}",
            "thong_bao": f"Tọa độ điểm đến không hợp lệ: {check_dest['thong_bao']}",
        }

    check_hotel = kiem_tra_toa_do(vi_do_khach_san, kinh_do_khach_san)
    if not check_hotel["hop_le"]:
        return {
            "hop_le": False,
            "valid": False,
            "khoang_cach_km": None,
            "distance_km": None,
            "don_vi": "km",
            "trung_vi_tri": False,
            "diem_den": {"vi_do": check_dest["vi_do"], "kinh_do": check_dest["kinh_do"]},
            "khach_san": None,
            "ma_loi": f"hotel_{check_hotel['ma_loi']}",
            "thong_bao": f"Tọa độ khách sạn không hợp lệ: {check_hotel['thong_bao']}",
        }

    lat1 = float(check_dest["vi_do"])
    lng1 = float(check_dest["kinh_do"])
    lat2 = float(check_hotel["vi_do"])
    lng2 = float(check_hotel["kinh_do"])

    # Trường hợp hai vị trí trùng nhau hoàn toàn
    if math.isclose(lat1, lat2, abs_tol=1e-9) and math.isclose(lng1, lng2, abs_tol=1e-9):
        return {
            "hop_le": True,
            "valid": True,
            "khoang_cach_km": 0.0,
            "distance_km": 0.0,
            "don_vi": "km",
            "trung_vi_tri": True,
            "diem_den": {"vi_do": lat1, "kinh_do": lng1},
            "khach_san": {"vi_do": lat2, "kinh_do": lng2},
            "ma_loi": "ok",
            "thong_bao": "Hai vị trí trùng nhau (khoảng cách = 0.0 km).",
        }

    # Chuyển đổi từ độ sang radian
    phi1 = math.radians(lat1)
    phi2 = math.radians(lat2)
    delta_phi = math.radians(lat2 - lat1)
    delta_lambda = math.radians(lng2 - lng1)

    # Công thức Haversine
    sin_half_dphi = math.sin(delta_phi / 2.0)
    sin_half_dlambda = math.sin(delta_lambda / 2.0)

    a = (sin_half_dphi ** 2) + math.cos(phi1) * math.cos(phi2) * (sin_half_dlambda ** 2)
    # Giới hạn a trong [0.0, 1.0] để tránh sai số dấu phẩy động ở hai cực đối xứng
    a = min(1.0, max(0.0, a))
    c = 2.0 * math.atan2(math.sqrt(a), math.sqrt(1.0 - a))

    distance_km = float(ban_kinh_trai_dat_km) * c
    if so_chu_so_thap_phan is not None:
        distance_km = round(distance_km, int(so_chu_so_thap_phan))

    return {
        "hop_le": True,
        "valid": True,
        "khoang_cach_km": distance_km,
        "distance_km": distance_km,
        "don_vi": "km",
        "trung_vi_tri": False,
        "diem_den": {"vi_do": lat1, "kinh_do": lng1},
        "khach_san": {"vi_do": lat2, "kinh_do": lng2},
        "ma_loi": "ok",
        "thong_bao": "Tính khoảng cách Haversine thành công.",
    }


def tinh_khoang_cach_haversine(
    vi_do_diem_den: Any,
    kinh_do_diem_den: Any,
    vi_do_khach_san: Any,
    kinh_do_khach_san: Any,
    so_chu_so_thap_phan: Optional[int] = 4,
    raise_on_error: bool = False,
) -> Optional[float]:
    """
    Tính khoảng cách đường chim bay (km) giữa điểm đến của khách hàng và khách sạn.

    Args:
        vi_do_diem_den: Vĩ độ điểm đến của khách hàng [-90, 90].
        kinh_do_diem_den: Kinh độ điểm đến của khách hàng [-180, 180].
        vi_do_khach_san: Vĩ độ khách sạn [-90, 90].
        kinh_do_khach_san: Kinh độ khách sạn [-180, 180].
        so_chu_so_thap_phan: Số chữ số thập phân làm tròn (mặc định 4 chữ số thập phân).
        raise_on_error: Nếu True, ném ValueError khi tọa độ NULL hoặc sai định dạng;
                        nếu False (mặc định), trả về None khi tọa độ không hợp lệ.

    Returns:
        Khoảng cách tính bằng km (float) hoặc None nếu tọa độ không hợp lệ.
    """
    res = tinh_khoang_cach_chi_tiet(
        vi_do_diem_den=vi_do_diem_den,
        kinh_do_diem_den=kinh_do_diem_den,
        vi_do_khach_san=vi_do_khach_san,
        kinh_do_khach_san=kinh_do_khach_san,
        so_chu_so_thap_phan=so_chu_so_thap_phan,
    )
    if not res["hop_le"]:
        if raise_on_error:
            raise ValueError(res["thong_bao"])
        return None
    return float(res["khoang_cach_km"])


def _trich_xuat_toa_do_tu_ban_ghi(hotel: Dict[str, Any]) -> Tuple[Any, Any]:
    """
    Trích xuất cặp (vi_do, kinh_do) từ dictionary khách sạn.
    Hỗ trợ linh hoạt tên cột từ MySQL KHACHSAN ('Vi_Do', 'Kinh_Do')
    hoặc JSON/Python ('vi_do', 'kinh_do', 'lat', 'lng', 'latitude', 'longitude').
    """
    lat_keys = ("Vi_Do", "vi_do", "lat", "latitude")
    lng_keys = ("Kinh_Do", "kinh_do", "lng", "lon", "longitude")

    raw_lat = None
    for k in lat_keys:
        if k in hotel:
            raw_lat = hotel[k]
            break

    raw_lng = None
    for k in lng_keys:
        if k in hotel:
            raw_lng = hotel[k]
            break

    return raw_lat, raw_lng


def phan_loai_va_tinh_khoang_cach_khach_san(
    vi_do_diem_den: Any,
    kinh_do_diem_den: Any,
    danh_sach_khach_san: Iterable[Dict[str, Any]],
    ban_kinh_toi_da_km: Optional[float] = None,
    so_chu_so_thap_phan: Optional[int] = 4,
    exclude_estimated: bool = True,
) -> Dict[str, Any]:
    """
    Tính khoảng cách từ điểm đến của khách hàng tới danh sách khách sạn,
    tách bạch rõ:
      - Các khách sạn có tọa độ hợp lệ (được gắn thêm 'khoang_cach_km' và sắp xếp tăng dần).
      - Các khách sạn bị bỏ qua do tọa độ NULL hoặc không hợp lệ (ví dụ 7 khách sạn mẫu
        chưa xác minh tọa độ trong DB).

    Args:
        vi_do_diem_den: Vĩ độ điểm đến của khách hàng.
        kinh_do_diem_den: Kinh độ điểm đến của khách hàng.
        danh_sach_khach_san: Danh sách các dict thông tin khách sạn.
        ban_kinh_toi_da_km: Nếu truyền vào (> 0), chỉ giữ lại các khách sạn có
                            khoang_cach_km <= ban_kinh_toi_da_km.
        so_chu_so_thap_phan: Số chữ số thập phân làm tròn khoảng cách km.

    Returns:
        Dict tổng hợp gồm:
            - hop_le (bool)
            - diem_den (dict | None)
            - danh_sach_hop_le (List[Dict]): Đã sắp xếp tăng dần theo 'khoang_cach_km'
            - danh_sach_bo_qua (List[Dict]): Các khách sạn có tọa độ NULL / không hợp lệ / ngoài bán kính
            - tong_so_khach_san (int)
            - so_khach_san_hop_le (int)
            - so_khach_san_bo_qua (int)
            - ma_loi (str)
            - thong_bao (str)
    """
    check_dest = kiem_tra_toa_do(vi_do_diem_den, kinh_do_diem_den)
    if not check_dest["hop_le"]:
        return {
            "hop_le": False,
            "valid": False,
            "diem_den": None,
            "danh_sach_hop_le": [],
            "danh_sach_bo_qua": [],
            "tong_so_khach_san": 0,
            "so_khach_san_hop_le": 0,
            "so_khach_san_bo_qua": 0,
            "ma_loi": f"destination_{check_dest['ma_loi']}",
            "thong_bao": f"Tọa độ điểm đến không hợp lệ: {check_dest['thong_bao']}",
        }

    if ban_kinh_toi_da_km is not None:
        if isinstance(ban_kinh_toi_da_km, bool) or not isinstance(ban_kinh_toi_da_km, (int, float)) or ban_kinh_toi_da_km < 0:
            return {
                "hop_le": False,
                "valid": False,
                "diem_den": {"vi_do": check_dest["vi_do"], "kinh_do": check_dest["kinh_do"]},
                "danh_sach_hop_le": [],
                "danh_sach_bo_qua": [],
                "tong_so_khach_san": 0,
                "so_khach_san_hop_le": 0,
                "so_khach_san_bo_qua": 0,
                "ma_loi": "invalid_max_radius",
                "thong_bao": "Bán kính tối đa (ban_kinh_toi_da_km) phải là số không âm.",
            }

    if danh_sach_khach_san is None or not isinstance(danh_sach_khach_san, Iterable) or isinstance(danh_sach_khach_san, (str, bytes, dict)):
        return {
            "hop_le": False,
            "valid": False,
            "diem_den": {"vi_do": check_dest["vi_do"], "kinh_do": check_dest["kinh_do"]},
            "danh_sach_hop_le": [],
            "danh_sach_bo_qua": [],
            "tong_so_khach_san": 0,
            "so_khach_san_hop_le": 0,
            "so_khach_san_bo_qua": 0,
            "ma_loi": "invalid_hotel_list",
            "thong_bao": "Danh sách khách sạn phải là một list/iterable các bản ghi dictionary.",
        }

    valid_hotels: List[Dict[str, Any]] = []
    skipped_hotels: List[Dict[str, Any]] = []
    total_count = 0

    for idx, item in enumerate(danh_sach_khach_san):
        total_count += 1
        if not isinstance(item, dict):
            skipped_hotels.append({
                "index": idx,
                "du_lieu_goc": item,
                "ma_loi": "invalid_record_type",
                "ly_do_bo_qua": "Phần tử không phải là kiểu dict.",
            })
            continue

        is_est_coord = bool(
            int(item.get("Toa_Do_Uoc_Luong") or item.get("toa_do_uoc_luong") or 0) == 1
            or bool(item.get("is_estimated_coordinates"))
        )
        if exclude_estimated and is_est_coord:
            skipped_copy = dict(item)
            skipped_copy["khoang_cach_km"] = None
            skipped_copy["ma_loi_toa_do"] = "estimated_coordinates_excluded"
            skipped_copy["ma_loi"] = "estimated_coordinates_excluded"
            skipped_copy["ly_do_bo_qua"] = "Khách sạn chỉ có vị trí ước lượng theo khu vực, không dùng cho lọc bán kính chính xác."
            skipped_hotels.append(skipped_copy)
            continue

        raw_lat, raw_lng = _trich_xuat_toa_do_tu_ban_ghi(item)
        detail = tinh_khoang_cach_chi_tiet(
            vi_do_diem_den=check_dest["vi_do"],
            kinh_do_diem_den=check_dest["kinh_do"],
            vi_do_khach_san=raw_lat,
            kinh_do_khach_san=raw_lng,
            so_chu_so_thap_phan=so_chu_so_thap_phan,
        )

        if not detail["hop_le"]:
            skipped_copy = dict(item)
            skipped_copy["khoang_cach_km"] = None
            skipped_copy["ma_loi_toa_do"] = detail["ma_loi"]
            skipped_copy["ly_do_bo_qua"] = detail["thong_bao"]
            skipped_hotels.append(skipped_copy)
            continue

        dist_km = float(detail["khoang_cach_km"])
        if ban_kinh_toi_da_km is not None and dist_km > float(ban_kinh_toi_da_km):
            skipped_copy = dict(item)
            skipped_copy["khoang_cach_km"] = dist_km
            skipped_copy["ma_loi_toa_do"] = "exceeded_max_radius"
            skipped_copy["ly_do_bo_qua"] = (
                f"Khoảng cách ({dist_km} km) vượt quá bán kính tối đa ({ban_kinh_toi_da_km} km)."
            )
            skipped_hotels.append(skipped_copy)
            continue

        enriched = dict(item)
        enriched["vi_do_hop_le"] = detail["khach_san"]["vi_do"]
        enriched["kinh_do_hop_le"] = detail["khach_san"]["kinh_do"]
        enriched["khoang_cach_km"] = dist_km
        enriched["distance_km"] = dist_km
        enriched["don_vi_khoang_cach"] = "km"
        enriched["trung_vi_tri"] = detail["trung_vi_tri"]
        valid_hotels.append(enriched)

    # Sắp xếp tăng dần theo khoảng cách (nếu bằng nhau thì ưu tiên theo Ma_Khach_San / id tăng dần)
    valid_hotels.sort(
        key=lambda h: (
            h["khoang_cach_km"],
            int(h.get("Ma_Khach_San") or h.get("ma_khach_san") or h.get("id") or 0),
        )
    )

    for rank_idx, h in enumerate(valid_hotels, start=1):
        h["thu_hang_khoang_cach"] = rank_idx

    return {
        "hop_le": True,
        "valid": True,
        "diem_den": {"vi_do": check_dest["vi_do"], "kinh_do": check_dest["kinh_do"]},
        "danh_sach_hop_le": valid_hotels,
        "danh_sach_bo_qua": skipped_hotels,
        "tong_so_khach_san": total_count,
        "so_khach_san_hop_le": len(valid_hotels),
        "so_khach_san_bo_qua": len(skipped_hotels),
        "ma_loi": "ok",
        "thong_bao": (
            f"Đã tính khoảng cách thành công cho {len(valid_hotels)}/{total_count} khách sạn "
            f"(bỏ qua {len(skipped_hotels)} khách sạn thiếu hoặc sai tọa độ)."
        ),
    }


def tinh_khoang_cach_danh_sach_khach_san(
    vi_do_diem_den: Any,
    kinh_do_diem_den: Any,
    danh_sach_khach_san: Iterable[Dict[str, Any]],
    ban_kinh_toi_da_km: Optional[float] = None,
    so_chu_so_thap_phan: Optional[int] = 4,
    raise_on_invalid_destination: bool = True,
    loai_tru_toa_do_uoc_luong: bool = True,
) -> List[Dict[str, Any]]:
    """
    Hàm tiện ích trả về danh sách các khách sạn có tọa độ hợp lệ kèm trường
    'khoang_cach_km', đã được sắp xếp tăng dần theo khoảng cách từ điểm đến.

    Các khách sạn có tọa độ NULL, không hợp lệ hoặc tọa độ ước lượng (`Toa_Do_Uoc_Luong=1`
    khi `loai_tru_toa_do_uoc_luong=True`) tự động bị loại khỏi danh sách kết quả.

    Args:
        vi_do_diem_den: Vĩ độ điểm đến của khách hàng [-90, 90].
        kinh_do_diem_den: Kinh độ điểm đến của khách hàng [-180, 180].
        danh_sach_khach_san: Danh sách các dict thông tin khách sạn.
        ban_kinh_toi_da_km: Bán kính lọc tối đa (km), mặc định None (không giới hạn).
        so_chu_so_thap_phan: Số chữ số thập phân làm tròn khoảng cách km.
        raise_on_invalid_destination: Ném ValueError nếu tọa độ điểm đến của khách hàng không hợp lệ.
        loai_tru_toa_do_uoc_luong: Mặc định True (BC180 WP8-G3) — loại trừ các bản ghi có
            `Toa_Do_Uoc_Luong=1` / `toa_do_uoc_luong=1` / `is_estimated_coordinates=True`.

    Returns:
        List[Dict[str, Any]]: Danh sách khách sạn hợp lệ đã sắp xếp tăng dần theo 'khoang_cach_km'.
    """
    result = phan_loai_va_tinh_khoang_cach_khach_san(
        vi_do_diem_den=vi_do_diem_den,
        kinh_do_diem_den=kinh_do_diem_den,
        danh_sach_khach_san=danh_sach_khach_san,
        ban_kinh_toi_da_km=ban_kinh_toi_da_km,
        so_chu_so_thap_phan=so_chu_so_thap_phan,
        exclude_estimated=bool(loai_tru_toa_do_uoc_luong),
    )
    if not result["hop_le"]:
        if raise_on_invalid_destination:
            raise ValueError(result["thong_bao"])
        return []
    return result["danh_sach_hop_le"]


class HaversineDistanceCalculator:
    """
    Class tính toán khoảng cách địa lý Haversine phục vụ tái sử dụng trong
    Recommendation System của BookingOne.
    """

    def __init__(
        self,
        earth_radius_km: float = BAN_KINH_TRAI_DAT_KM,
        precision: int = 4,
    ) -> None:
        self.earth_radius_km = float(earth_radius_km)
        self.precision = int(precision)

    def validate(self, vi_do: Any, kinh_do: Any) -> Dict[str, Any]:
        """Kiểm tra cặp tọa độ (vi_do, kinh_do)."""
        return kiem_tra_toa_do(vi_do, kinh_do)

    def calculate_distance(
        self,
        vi_do_diem_den: Any,
        kinh_do_diem_den: Any,
        vi_do_khach_san: Any,
        kinh_do_khach_san: Any,
        raise_on_error: bool = False,
    ) -> Optional[float]:
        """Tính khoảng cách đường chim bay (km) giữa điểm đến và khách sạn."""
        res = tinh_khoang_cach_chi_tiet(
            vi_do_diem_den=vi_do_diem_den,
            kinh_do_diem_den=kinh_do_diem_den,
            vi_do_khach_san=vi_do_khach_san,
            kinh_do_khach_san=kinh_do_khach_san,
            so_chu_so_thap_phan=self.precision,
            ban_kinh_trai_dat_km=self.earth_radius_km,
        )
        if not res["hop_le"]:
            if raise_on_error:
                raise ValueError(res["thong_bao"])
            return None
        return float(res["khoang_cach_km"])

    def rank_hotels(
        self,
        vi_do_diem_den: Any,
        kinh_do_diem_den: Any,
        danh_sach_khach_san: Iterable[Dict[str, Any]],
        ban_kinh_toi_da_km: Optional[float] = None,
        exclude_estimated: bool = False,
    ) -> Dict[str, Any]:
        """
        Tính khoảng cách và xếp hạng danh sách khách sạn tăng dần theo khoảng cách.
        Trả về đầy đủ cả danh_sach_hop_le và danh_sach_bo_qua.
        """
        return phan_loai_va_tinh_khoang_cach_khach_san(
            vi_do_diem_den=vi_do_diem_den,
            kinh_do_diem_den=kinh_do_diem_den,
            danh_sach_khach_san=danh_sach_khach_san,
            ban_kinh_toi_da_km=ban_kinh_toi_da_km,
            so_chu_so_thap_phan=self.precision,
            exclude_estimated=exclude_estimated,
        )


__all__ = [
    "BAN_KINH_TRAI_DAT_KM",
    "EARTH_RADIUS_KM",
    "kiem_tra_toa_do",
    "tinh_khoang_cach_chi_tiet",
    "tinh_khoang_cach_haversine",
    "phan_loai_va_tinh_khoang_cach_khach_san",
    "tinh_khoang_cach_danh_sach_khach_san",
    "HaversineDistanceCalculator",
]


def _cli_json_entrypoint() -> int:
    """
    Cổng giao tiếp JSON qua stdin/stdout để website PHP tái sử dụng trực tiếp
    module tinh_khoang_cach.py mà không cần viết lại công thức Haversine trong PHP.
    """
    import json
    import sys

    if hasattr(sys.stdin, "reconfigure"):
        sys.stdin.reconfigure(encoding="utf-8")
    if hasattr(sys.stdout, "reconfigure"):
        sys.stdout.reconfigure(encoding="utf-8")

    raw_input = sys.stdin.read()
    if not raw_input or not raw_input.strip():
        sys.stdout.write(
            json.dumps(
                {"hop_le": False, "ma_loi": "empty_payload", "thong_bao": "Payload JSON đầu vào rỗng."},
                ensure_ascii=False,
            )
        )
        return 0

    try:
        payload = json.loads(raw_input)
    except Exception as exc:
        sys.stdout.write(
            json.dumps(
                {"hop_le": False, "ma_loi": "invalid_json", "thong_bao": f"Lỗi đọc JSON: {exc}"},
                ensure_ascii=False,
            )
        )
        return 0

    if not isinstance(payload, dict):
        sys.stdout.write(
            json.dumps(
                {"hop_le": False, "ma_loi": "invalid_payload_type", "thong_bao": "Payload phải là JSON object."},
                ensure_ascii=False,
            )
        )
        return 0

    mode = str(payload.get("mode", "list")).strip().lower()
    precision = payload.get("so_chu_so_thap_phan", 2)
    dest_lat = payload.get("vi_do_diem_den", payload.get("dest_lat"))
    dest_lng = payload.get("kinh_do_diem_den", payload.get("dest_lng"))

    if mode == "single":
        hotel_lat = payload.get("vi_do_khach_san", payload.get("Vi_Do"))
        hotel_lng = payload.get("kinh_do_khach_san", payload.get("Kinh_Do"))
        out = tinh_khoang_cach_chi_tiet(
            vi_do_diem_den=dest_lat,
            kinh_do_diem_den=dest_lng,
            vi_do_khach_san=hotel_lat,
            kinh_do_khach_san=hotel_lng,
            so_chu_so_thap_phan=precision,
        )
    else:
        hotels = payload.get("danh_sach_khach_san", [])
        max_radius = payload.get("ban_kinh_toi_da_km", None)
        out = phan_loai_va_tinh_khoang_cach_khach_san(
            vi_do_diem_den=dest_lat,
            kinh_do_diem_den=dest_lng,
            danh_sach_khach_san=hotels,
            ban_kinh_toi_da_km=max_radius,
            so_chu_so_thap_phan=precision,
        )

    sys.stdout.write(json.dumps(out, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    import sys

    sys.exit(_cli_json_entrypoint())

