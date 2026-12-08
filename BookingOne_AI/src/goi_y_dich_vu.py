"""
Module gợi ý dịch vụ đi kèm (Ancillary Service Recommendation) cho hệ tư vấn BookingOne.

Chức năng chính:
1. Đọc cấu trúc và dữ liệu dịch vụ thực tế từ MySQL `QL_DatPhongKhachSan`:
   `DICHVU`, `KHACHSAN_DICHVU`, `LOAI_PHONG_DICHVU`, `KHACHSAN_TIENNGHI`, `LOAI_PHONG_TIENNGHI`.
2. Tái sử dụng kiến trúc `BookingOne_AI` và kết quả từ `HybridRoomRecommender`
   (`recommend_for_hybrid_result`) mà không xây dựng lại thuật toán gợi ý phòng.
3. Ưu tiên gợi ý bữa sáng, chỗ đậu xe và các dịch vụ phụ trợ thực sự có trong CSDL.
4. Phân biệt rõ tiện nghi miễn phí / dịch vụ đã bao gồm trong giá phòng với dịch vụ có thu phí;
   tuyệt đối không gợi ý bán trùng hoặc tính phí lặp dịch vụ đã bao gồm trong giá phòng.
5. Không tự tạo dịch vụ hoặc giá giả khi CSDL chưa có dữ liệu.
"""

from __future__ import annotations

import json
import math
import os
import subprocess
import threading
import time
from typing import Any, Dict, Iterable, List, Optional, Set, Tuple

from src.goi_y_theo_noi_dung import (
    BUSINESS_TZ_OFFSET,
    DEFAULT_DB_HOST,
    DEFAULT_DB_NAME,
    DEFAULT_DB_PASS,
    DEFAULT_DB_USER,
    DEFAULT_PHP_CLI,
    SQL_ACTIVE_LATE_CHECKOUT_BOOKINGS,
    _normalize_text,
    _parse_date,
    _resolve_db_config,
    _to_float_or_none,
    _to_int_or_none,
    compute_effective_raw_available,
    count_active_late_checkout_rooms,
    get_catalog_cache_swr_sec,
    get_catalog_cache_ttl_sec,
)

LATE_CHECKOUT_SERVICE_ID = 96
LATE_CHECKOUT_POLICY_DISCLOSURE = (
    "Tùy thuộc tình trạng phòng trống ngày trả phòng; "
    "có thể trùng khung giờ nhận phòng 14:00 nếu hết phòng dự phòng"
)
# AUD-BC179-08 GOV_SVC_02: International hotel_bookings prior tie-breaker is strictly capped <= 0.15!
MAX_INTERNATIONAL_PRIOR_TIEBREAKER: float = 0.15


def _parse_cart_room_quantities(
    ma_loai_phong: Optional[Any],
    ma_loai_phong_list: Optional[Any],
    rooms_req: int,
) -> Dict[int, int]:
    """
    Chuẩn hóa danh sách hạng phòng trong giỏ đặt phòng (`room_type_id` đơn hoặc `room_type_ids` đa phòng / dict `{lp_id: qty}`).
    """
    qty_by_lp: Dict[int, int] = {}
    if isinstance(ma_loai_phong_list, dict):
        for k, v in ma_loai_phong_list.items():
            lid = _to_int_or_none(k)
            qv = _to_int_or_none(v) or 1
            if lid is not None and lid > 0 and qv > 0:
                qty_by_lp[lid] = qty_by_lp.get(lid, 0) + qv
    elif isinstance(ma_loai_phong_list, (list, tuple, set)):
        for x in ma_loai_phong_list:
            lid = _to_int_or_none(x)
            if lid is not None and lid > 0:
                qty_by_lp[lid] = qty_by_lp.get(lid, 0) + 1
    elif isinstance(ma_loai_phong_list, str) and ma_loai_phong_list.strip():
        for part in ma_loai_phong_list.split(","):
            lid = _to_int_or_none(part.strip())
            if lid is not None and lid > 0:
                qty_by_lp[lid] = qty_by_lp.get(lid, 0) + 1

    single_lp = _to_int_or_none(ma_loai_phong) if ma_loai_phong is not None else None
    if not qty_by_lp and single_lp is not None and single_lp > 0:
        qty_by_lp[single_lp] = max(1, int(rooms_req))
    return qty_by_lp


def infer_situational_trip_context(
    loai_chuyen_di: Optional[str],
    so_nguoi_lon: int,
    so_tre_em: int,
    so_dem: int,
    so_phong: int,
    ngay_nhan: Optional[str] = None,
) -> Dict[str, Any]:
    """
    AUD-BC179-08 / DEF-178A-07: Suy luận ngữ cảnh lưu trú tình huống từ giỏ phòng & lịch trình
    ngay cả khi khách chưa chọn thủ công `trip_type` (tuyệt đối không gắn nhãn cứng sai cho khách!).
    """
    explicit = _normalize_text(loai_chuyen_di or "").replace("-", " ").strip()
    is_weekday_short = False
    if ngay_nhan and _parse_date(str(ngay_nhan).strip()) is not None:
        dt_ci = _parse_date(str(ngay_nhan).strip())
        if dt_ci is not None and dt_ci.weekday() in (0, 1, 2, 3) and int(so_dem) <= 2 and int(so_nguoi_lon) <= 2 and int(so_tre_em) == 0:
            is_weekday_short = True

    explicit_map = {
        "cong tac": ("P3_WEEKDAY_SHORT", "cong_tac", "Chuyến đi công tác"),
        "cong_tac": ("P3_WEEKDAY_SHORT", "cong_tac", "Chuyến đi công tác"),
        "business": ("P3_WEEKDAY_SHORT", "cong_tac", "Chuyến đi công tác"),
        "p2 cong tac": ("P3_WEEKDAY_SHORT", "cong_tac", "Chuyến đi công tác"),
        "p2_cong_tac": ("P3_WEEKDAY_SHORT", "cong_tac", "Chuyến đi công tác"),
        "gia dinh": ("P1_FAMILY_KIDS", "gia_dinh", "Chuyến đi gia đình"),
        "gia_dinh": ("P1_FAMILY_KIDS", "gia_dinh", "Chuyến đi gia đình"),
        "family": ("P1_FAMILY_KIDS", "gia_dinh", "Chuyến đi gia đình"),
        "p1 gia dinh": ("P1_FAMILY_KIDS", "gia_dinh", "Chuyến đi gia đình"),
        "p1_gia_dinh": ("P1_FAMILY_KIDS", "gia_dinh", "Chuyến đi gia đình"),
        "p1_family_kids": ("P1_FAMILY_KIDS", "gia_dinh", "Chuyến đi gia đình"),
        "luu tru dai ngay": ("P2_LONG_STAY", "luu_tru_dai_ngay", f"Lưu trú {so_dem} đêm"),
        "luu_tru_dai_ngay": ("P2_LONG_STAY", "luu_tru_dai_ngay", f"Lưu trú {so_dem} đêm"),
        "long stay": ("P2_LONG_STAY", "luu_tru_dai_ngay", f"Lưu trú {so_dem} đêm"),
        "p7 luu tru dai ngay": ("P2_LONG_STAY", "luu_tru_dai_ngay", f"Lưu trú {so_dem} đêm"),
        "p7_luu_tru_dai_ngay": ("P2_LONG_STAY", "luu_tru_dai_ngay", f"Lưu trú {so_dem} đêm"),
        "nhom ban": ("P4_GROUP_MULTIROOM", "nhom_ban", "Chuyến đi theo nhóm"),
        "nhom_ban": ("P4_GROUP_MULTIROOM", "nhom_ban", "Chuyến đi theo nhóm"),
        "group": ("P4_GROUP_MULTIROOM", "nhom_ban", "Chuyến đi theo nhóm"),
        "p4 di theo nhom": ("P4_GROUP_MULTIROOM", "nhom_ban", "Chuyến đi theo nhóm"),
        "p4_di_theo_nhom": ("P4_GROUP_MULTIROOM", "nhom_ban", "Chuyến đi theo nhóm"),
        "p4 nhom ban": ("P4_GROUP_MULTIROOM", "nhom_ban", "Chuyến đi theo nhóm"),
        "p4_nhom_ban": ("P4_GROUP_MULTIROOM", "nhom_ban", "Chuyến đi theo nhóm"),
        "cap doi": ("P5_LEISURE_COUPLE", "cap_doi", "Kỳ nghỉ cặp đôi"),
        "cap_doi": ("P5_LEISURE_COUPLE", "cap_doi", "Kỳ nghỉ cặp đôi"),
        "couple": ("P5_LEISURE_COUPLE", "cap_doi", "Kỳ nghỉ cặp đôi"),
        "p3 cap doi": ("P5_LEISURE_COUPLE", "cap_doi", "Kỳ nghỉ cặp đôi"),
        "p3_cap_doi": ("P5_LEISURE_COUPLE", "cap_doi", "Kỳ nghỉ cặp đôi"),
        "nghi duong": ("P5_LEISURE_COUPLE", "nghi_duong", "Kỳ nghỉ thư giãn"),
        "nghi_duong": ("P5_LEISURE_COUPLE", "nghi_duong", "Kỳ nghỉ thư giãn"),
        "leisure": ("P5_LEISURE_COUPLE", "nghi_duong", "Kỳ nghỉ thư giãn"),
        "p6 nghi duong": ("P5_LEISURE_COUPLE", "nghi_duong", "Kỳ nghỉ thư giãn"),
        "p6_nghi_duong": ("P5_LEISURE_COUPLE", "nghi_duong", "Kỳ nghỉ thư giãn"),
        "mot minh": ("P3_WEEKDAY_SHORT", "mot_minh", "Khách đi một mình"),
        "mot_minh": ("P3_WEEKDAY_SHORT", "mot_minh", "Khách đi một mình"),
        "solo": ("P3_WEEKDAY_SHORT", "mot_minh", "Khách đi một mình"),
        "tiet kiem": ("P3_WEEKDAY_SHORT", "mot_minh", "Lưu trú tiết kiệm"),
        "tiet_kiem": ("P3_WEEKDAY_SHORT", "mot_minh", "Lưu trú tiết kiệm"),
        "p5 uu tien tiet kiem": ("P3_WEEKDAY_SHORT", "mot_minh", "Lưu trú tiết kiệm"),
        "p5_uu_tien_tiet_kiem": ("P3_WEEKDAY_SHORT", "mot_minh", "Lưu trú tiết kiệm"),
        "p5 tiet kiem": ("P3_WEEKDAY_SHORT", "mot_minh", "Lưu trú tiết kiệm"),
        "p5_tiet_kiem": ("P3_WEEKDAY_SHORT", "mot_minh", "Lưu trú tiết kiệm"),
    }
    explicit_sp = explicit.replace("_", " ").strip()
    if explicit and (explicit in explicit_map or explicit_sp in explicit_map):
        pid, tt, rat = explicit_map.get(explicit) or explicit_map[explicit_sp]
        return {
            "persona_id": pid,
            "trip_type_resolved": tt,
            "auto_inferred": False,
            "weekday_short_stay": is_weekday_short,
            "rationale_vi": rat,
        }

    if int(so_tre_em) > 0:
        return {
            "persona_id": "P1_FAMILY_KIDS",
            "trip_type_resolved": "gia_dinh",
            "auto_inferred": True,
            "weekday_short_stay": is_weekday_short,
            "rationale_vi": "Chuyến đi có trẻ nhỏ",
        }
    if int(so_dem) >= 3:
        return {
            "persona_id": "P2_LONG_STAY",
            "trip_type_resolved": "luu_tru_dai_ngay",
            "auto_inferred": True,
            "weekday_short_stay": is_weekday_short,
            "rationale_vi": f"Kỳ lưu trú dài ngày ({int(so_dem)} đêm)",
        }
    if int(so_phong) >= 2 or int(so_nguoi_lon) >= 3:
        return {
            "persona_id": "P4_GROUP_MULTIROOM",
            "trip_type_resolved": "nhom_ban",
            "auto_inferred": True,
            "weekday_short_stay": is_weekday_short,
            "rationale_vi": f"Đoàn {int(so_nguoi_lon)} khách / {int(so_phong)} phòng",
        }
    if is_weekday_short or (int(so_nguoi_lon) == 1 and int(so_tre_em) == 0 and int(so_phong) <= 1 and int(so_dem) <= 2):
        return {
            "persona_id": "P3_WEEKDAY_SHORT",
            "trip_type_resolved": "cong_tac",
            "auto_inferred": True,
            "weekday_short_stay": is_weekday_short,
            "rationale_vi": "Lưu trú ngắn ngày trong tuần" if is_weekday_short else "Lưu trú ngắn ngày một mình / công tác",
        }
    return {
        "persona_id": "P5_LEISURE_COUPLE",
        "trip_type_resolved": "nghi_duong",
        "auto_inferred": True,
        "weekday_short_stay": False,
        "rationale_vi": "Kỳ nghỉ thư giãn",
    }


def _compute_bounded_situational_prior(
    persona_id: str,
    ten_norm: str,
    mo_ta_norm: str,
    loai_dv: str,
    is_breakfast: bool,
    is_parking: bool,
    is_late_checkout: bool,
) -> Tuple[float, Optional[str]]:
    """
    AUD-BC179-08 GOV_SVC_02 & GOV_SVC_03:
    Tính điểm phụ trợ tình huống bị chặn chặt `<= 0.15` (loại bỏ hoàn toàn 12 quy tắc lift quốc tế bị từ chối,
    không tuyên bố xác suất thực nghiệm nội địa).
    """
    txt = f"{ten_norm} {mo_ta_norm}"
    is_laundry = ("giat" in txt) or ("laundry" in txt)
    is_airport = ("san bay" in txt) or ("airport" in txt) or ("dua don" in txt)
    is_meeting = ("hoi nghi" in txt) or ("phong hop" in txt) or ("meeting" in txt)
    is_spa = ("spa" in txt) or ("massage" in txt) or ("tam bun" in txt) or ("onsen" in txt) or (loai_dv == "thu_gian")
    is_tour = ("tour" in txt) or ("tham quan" in txt) or ("sinh thai" in txt) or ("di san" in txt)
    is_dining = is_breakfast or (loai_dv == "an_uong") or ("buffet" in txt) or ("am thuc" in txt) or ("nha hang" in txt)

    boost = 0.0
    chip: Optional[str] = None
    if persona_id == "P1_FAMILY_KIDS":
        if is_dining:
            boost, chip = 0.13, "Tiện lợi cho gia đình có trẻ nhỏ"
        elif is_airport:
            boost, chip = 0.11, "Thuận tiện di chuyển cùng trẻ nhỏ"
        elif is_tour:
            boost, chip = 0.09, "Trải nghiệm phù hợp cho cả gia đình"
    elif persona_id == "P2_LONG_STAY":
        if is_laundry:
            boost, chip = 0.15, "Thiết thực cho kỳ lưu trú nhiều đêm"
        elif is_dining:
            boost, chip = 0.10, "Tiện lợi dùng bữa cho kỳ ở dài ngày"
        elif is_airport:
            boost, chip = 0.08, "Thuận tiện di chuyển nhiều hành lý"
        elif is_spa:
            boost, chip = 0.07, "Thư giãn phục hồi trong kỳ lưu trú dài"
    elif persona_id == "P3_WEEKDAY_SHORT":
        if is_airport:
            boost, chip = 0.13, "Tiết kiệm thời gian di chuyển sân bay"
        elif is_meeting:
            boost, chip = 0.13, "Hỗ trợ làm việc và tiếp khách tại chỗ"
        elif is_laundry:
            boost, chip = 0.11, "Tiện chuẩn bị trang phục gọn gàng trong ngày"
        elif is_parking:
            boost, chip = 0.10, "Thuận tiện đỗ xe cho lịch trình ngắn ngày"
        elif is_late_checkout:
            boost, chip = 0.08, "Linh hoạt giờ trả phòng buổi chiều"
    elif persona_id == "P4_GROUP_MULTIROOM":
        if is_airport:
            boost, chip = 0.14, "Thuận tiện đưa đón chung cho cả đoàn"
        elif is_tour:
            boost, chip = 0.12, "Hoạt động tham quan phù hợp đi theo nhóm"
        elif is_dining:
            boost, chip = 0.11, "Tiện dùng bữa tập trung cho đoàn nhiều phòng"
        elif is_parking:
            boost, chip = 0.09, "Thuận tiện gửi xe cho đoàn khách"
    else:  # P5_LEISURE_COUPLE
        if is_spa:
            boost, chip = 0.14, "Trải nghiệm thư giãn nổi bật tại điểm đến"
        elif is_dining:
            boost, chip = 0.11, "Trải nghiệm ẩm thực thuận tiện tại chỗ nghỉ"
        elif is_tour:
            boost, chip = 0.09, "Gợi ý khám phá trải nghiệm bản địa"
        elif is_late_checkout:
            boost, chip = 0.08, "Thong thả nghỉ ngơi thêm trước giờ khởi hành"

    return min(MAX_INTERNATIONAL_PRIOR_TIEBREAKER, max(0.0, round(boost, 4))), chip

_SERVICE_CATALOG_CACHE_LOCK = threading.Lock()
_SERVICE_CATALOG_CACHE: Dict[Tuple[str, str, str], Tuple[float, Dict[str, Any]]] = {}
_SERVICE_CATALOG_INFLIGHT: Dict[Tuple[str, str, str], Dict[str, Any]] = {}
_SERVICE_CATALOG_CACHE_EPOCH: int = 0


def invalidate_service_catalog_cache() -> None:
    """Xóa ngay bộ đệm danh mục dịch vụ trong bộ nhớ & tăng epoch (an toàn đa luồng)."""
    global _SERVICE_CATALOG_CACHE_EPOCH
    with _SERVICE_CATALOG_CACHE_LOCK:
        _SERVICE_CATALOG_CACHE_EPOCH += 1
        _SERVICE_CATALOG_CACHE.clear()


def _fetch_service_catalog_from_mysql(
    db_host: str,
    db_name: str,
    db_user: str,
    db_pass: str,
) -> Dict[str, Any]:
    """Thực thi truy vấn SELECT trực tiếp đọc danh mục dịch vụ từ MySQL."""
    sql_services = """
        SELECT Ma_Dich_Vu, Ten_Dich_Vu, Mo_Ta, Loai_Dich_Vu, Don_Vi_Tinh,
               Ma_Tien_Nghi_Lien_Ket, Trang_Thai, Nguon_Xac_Minh_URL,
               Ngay_Xac_Minh, Trang_Thai_Xac_Minh
        FROM   DICHVU
        ORDER  BY Ma_Dich_Vu ASC
    """
    sql_ks_services = """
        SELECT Ma_KS_Dich_Vu, Ma_Khach_San, Ma_Dich_Vu, Gia_Dich_Vu,
               Mien_Phi, Bao_Gom_Trong_Gia_Phong, Ap_Dung_Tu_So_Nguoi, Trang_Thai,
               Nguon_Xac_Minh_URL, Ngay_Xac_Minh, Trang_Thai_Xac_Minh
        FROM   KHACHSAN_DICHVU
        WHERE  Trang_Thai = 'active' AND Trang_Thai_Xac_Minh = 'da_xac_minh'
        ORDER  BY Ma_Khach_San ASC, Ma_Dich_Vu ASC
    """
    sql_lp_services = """
        SELECT Ma_LP_Dich_Vu, Ma_Loai_Phong, Ma_Dich_Vu, Gia_Dich_Vu,
               Mien_Phi, Bao_Gom_Trong_Gia_Phong, Trang_Thai
        FROM   LOAI_PHONG_DICHVU
        ORDER  BY Ma_Loai_Phong ASC, Ma_Dich_Vu ASC
    """
    sql_ks_amenities = "SELECT Ma_Khach_San, Ma_Tien_Nghi FROM KHACHSAN_TIENNGHI"
    sql_lp_amenities = "SELECT Ma_Loai_Phong, Ma_Tien_Nghi FROM LOAI_PHONG_TIENNGHI"
    sql_inventory = """
        SELECT pt.Ma_Loai_Phong, pt.Ngay_Luu_Tru, pt.Tong_So_Phong, pt.So_Phong_Da_Dat,
               COALESCE(pt.So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
               pt.So_Phong_Con_Trong, pt.Dung_Ban
        FROM   PHONG_TON pt
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong
        JOIN   KHACHSAN k    ON k.Ma_Khach_San   = lp.Ma_Khach_San
        WHERE  lp.Ma_Khach_San IN (
                   SELECT DISTINCT ksd.Ma_Khach_San
                   FROM   KHACHSAN_DICHVU ksd
                   WHERE  ksd.Trang_Thai = 'active'
                     AND  ksd.Trang_Thai_Xac_Minh = 'da_xac_minh'
               )
          AND  (COALESCE(k.An_Danh_Muc_Chinh, 0) = 1 OR COALESCE(pt.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed')
        ORDER  BY pt.Ma_Loai_Phong ASC, pt.Ngay_Luu_Tru ASC
    """
    sql_active_late_checkout = SQL_ACTIVE_LATE_CHECKOUT_BOOKINGS

    try:
        import pymysql  # type: ignore

        conn = pymysql.connect(
            host=db_host,
            user=db_user,
            password=db_pass,
            database=db_name,
            charset="utf8mb4",
            cursorclass=pymysql.cursors.DictCursor,
            connect_timeout=3,
            read_timeout=5,
        )
        with conn:
            with conn.cursor() as cur:
                cur.execute(f"SET time_zone = '{BUSINESS_TZ_OFFSET}'")
                cur.execute("SELECT DATABASE() AS db_name, @@session.time_zone AS session_tz")
                db_row = cur.fetchone() or {}
                live_db_name = db_row.get("db_name")
                mysql_session_tz = db_row.get("session_tz")
                cur.execute(sql_services)
                services = list(cur.fetchall())
                cur.execute(sql_ks_services)
                ks_services = list(cur.fetchall())
                cur.execute(sql_lp_services)
                lp_services = list(cur.fetchall())
                cur.execute(sql_ks_amenities)
                ks_amenities = list(cur.fetchall())
                cur.execute(sql_lp_amenities)
                lp_amenities = list(cur.fetchall())
                cur.execute(sql_inventory)
                inventory = list(cur.fetchall())
                cur.execute(sql_active_late_checkout)
                active_late_checkout = list(cur.fetchall())
        return {
            "database_name": live_db_name,
            "mysql_session_tz": mysql_session_tz,
            "services": services,
            "hotel_services": ks_services,
            "room_services": lp_services,
            "hotel_amenities": ks_amenities,
            "room_amenities": lp_amenities,
            "inventory": inventory,
            "active_late_checkout_bookings": active_late_checkout,
        }
    except ImportError:
        pass

    php_bin = DEFAULT_PHP_CLI if os.path.exists(DEFAULT_PHP_CLI) else "php"
    php_script = (
        "$dbPass = getenv('AI_DB_PASS'); "
        "if ($dbPass === false || $dbPass === '') { $dbPass = getenv('MYSQL_PWD'); } "
        "if ($dbPass === false) { $dbPass = ''; } "
        "$pdo = new PDO('mysql:host=' . $argv[1] . ';dbname=' . $argv[2] . ';charset=utf8mb4', $argv[3], $dbPass, "
        "[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);"
        "$pdo->exec(\"SET time_zone = '+07:00'\");"
        "$meta = $pdo->query(\"SELECT DATABASE() AS db_name, @@session.time_zone AS session_tz\")->fetch(PDO::FETCH_ASSOC);"
        "$out = ["
        "'database_name' => $meta['db_name'] ?? null,"
        "'mysql_session_tz' => $meta['session_tz'] ?? null,"
        "'services' => $pdo->query(" + json.dumps(" ".join(sql_services.split())) + ")->fetchAll(PDO::FETCH_ASSOC),"
        "'hotel_services' => $pdo->query(" + json.dumps(" ".join(sql_ks_services.split())) + ")->fetchAll(PDO::FETCH_ASSOC),"
        "'room_services' => $pdo->query(" + json.dumps(" ".join(sql_lp_services.split())) + ")->fetchAll(PDO::FETCH_ASSOC),"
        "'hotel_amenities' => $pdo->query(" + json.dumps(sql_ks_amenities) + ")->fetchAll(PDO::FETCH_ASSOC),"
        "'room_amenities' => $pdo->query(" + json.dumps(sql_lp_amenities) + ")->fetchAll(PDO::FETCH_ASSOC),"
        "'inventory' => $pdo->query(" + json.dumps(" ".join(sql_inventory.split())) + ")->fetchAll(PDO::FETCH_ASSOC),"
        "'active_late_checkout_bookings' => $pdo->query(" + json.dumps(" ".join(sql_active_late_checkout.split())) + ")->fetchAll(PDO::FETCH_ASSOC)"
        "];"
        "echo json_encode($out, JSON_UNESCAPED_UNICODE);"
    )
    bridge_env = os.environ.copy()
    bridge_env["AI_DB_PASS"] = db_pass
    bridge_env["MYSQL_PWD"] = db_pass
    try:
        proc = subprocess.run(
            [php_bin, "-r", php_script, db_host, db_name, db_user],
            capture_output=True,
            text=True,
            encoding="utf-8",
            env=bridge_env,
            timeout=10,
            check=True,
        )
    except subprocess.CalledProcessError as exc:
        raise RuntimeError(
            f"MySQL service catalog bridge failed (db={db_name}, user={db_user}, exit_code={exc.returncode})"
        ) from None
    return json.loads(proc.stdout)


def _run_service_singleflight_fetch(
    cache_key: Tuple[str, str, str],
    db_host: str,
    db_name: str,
    db_user: str,
    db_pass: str,
    inflight: Dict[str, Any],
    ttl_sec: float,
) -> Dict[str, Any]:
    """Chạy đúng 1 truy vấn danh mục dịch vụ cho nhóm request singleflight và đánh thức mọi waiter."""
    start_epoch = int(inflight["epoch"])
    try:
        fresh_data = _fetch_service_catalog_from_mysql(db_host, db_name, db_user, db_pass)
        inflight["result"] = fresh_data
        with _SERVICE_CATALOG_CACHE_LOCK:
            if ttl_sec > 0.0 and _SERVICE_CATALOG_CACHE_EPOCH == start_epoch:
                _SERVICE_CATALOG_CACHE[cache_key] = (time.monotonic(), fresh_data)
            if _SERVICE_CATALOG_INFLIGHT.get(cache_key) is inflight:
                _SERVICE_CATALOG_INFLIGHT.pop(cache_key, None)
        return fresh_data
    except Exception as exc:
        inflight["error"] = exc
        with _SERVICE_CATALOG_CACHE_LOCK:
            if _SERVICE_CATALOG_INFLIGHT.get(cache_key) is inflight:
                _SERVICE_CATALOG_INFLIGHT.pop(cache_key, None)
        raise
    finally:
        inflight["event"].set()


def load_service_catalog_from_mysql(
    host: Optional[str] = None,
    database: Optional[str] = None,
    user: Optional[str] = None,
    password: Optional[str] = None,
    bypass_cache: bool = False,
) -> Dict[str, Any]:
    """
    Đọc dữ liệu dịch vụ và tiện nghi liên kết thực tế từ MySQL `QL_DatPhongKhachSan` (chỉ đọc SELECT).
    Tích hợp bộ đệm TTL ngắn + singleflight coalescing + Stale-While-Revalidate (BC173).
    """
    db_host, db_name, db_user, db_pass = _resolve_db_config(host, database, user, password)
    ttl_sec = get_catalog_cache_ttl_sec()
    swr_sec = get_catalog_cache_swr_sec()
    cache_key = (db_host, db_name, db_user)

    waiter_inflight: Optional[Dict[str, Any]] = None
    leader_inflight: Optional[Dict[str, Any]] = None
    bg_refresh_inflight: Optional[Dict[str, Any]] = None
    stale_to_serve: Optional[Dict[str, Any]] = None

    with _SERVICE_CATALOG_CACHE_LOCK:
        now_mono = time.monotonic()
        current_epoch = _SERVICE_CATALOG_CACHE_EPOCH
        entry = _SERVICE_CATALOG_CACHE.get(cache_key)

        if not bypass_cache and ttl_sec > 0.0 and entry is not None:
            age = now_mono - entry[0]
            if age < ttl_sec:
                return entry[1]
            if swr_sec > 0.0 and age < (ttl_sec + swr_sec):
                stale_to_serve = entry[1]
                existing_bg = _SERVICE_CATALOG_INFLIGHT.get(cache_key)
                if existing_bg is None or existing_bg["epoch"] != current_epoch:
                    bg_refresh_inflight = {
                        "event": threading.Event(),
                        "result": None,
                        "error": None,
                        "epoch": current_epoch,
                    }
                    _SERVICE_CATALOG_INFLIGHT[cache_key] = bg_refresh_inflight

        if stale_to_serve is None:
            existing = _SERVICE_CATALOG_INFLIGHT.get(cache_key)
            if existing is not None and existing["epoch"] == current_epoch:
                waiter_inflight = existing
            else:
                leader_inflight = {
                    "event": threading.Event(),
                    "result": None,
                    "error": None,
                    "epoch": current_epoch,
                }
                _SERVICE_CATALOG_INFLIGHT[cache_key] = leader_inflight

    if stale_to_serve is not None:
        if bg_refresh_inflight is not None:
            def _bg_worker(infl: Dict[str, Any]) -> None:
                try:
                    _run_service_singleflight_fetch(cache_key, db_host, db_name, db_user, db_pass, infl, ttl_sec)
                except Exception:
                    pass

            threading.Thread(target=_bg_worker, args=(bg_refresh_inflight,), daemon=True).start()
        return stale_to_serve

    if waiter_inflight is not None:
        waiter_inflight["event"].wait()
        if waiter_inflight["error"] is not None:
            raise waiter_inflight["error"]
        return waiter_inflight["result"]

    assert leader_inflight is not None
    return _run_service_singleflight_fetch(cache_key, db_host, db_name, db_user, db_pass, leader_inflight, ttl_sec)


def classify_service_provenance(src_url: Optional[str]) -> Tuple[str, str, bool]:
    """
    Phân loại nguồn xác minh dịch vụ đồng bộ 100% với PHP `classifyServiceProvenance()` (BC162):
    - `internal://...` -> ('internal_operational', 'Dịch vụ nội bộ đồ án', True)
    - `http(s)://...`  -> ('commercial_verified', 'Xác minh đối tác', False)
    - còn lại          -> ('verified_catalog', 'Đã xác minh danh mục', False)
    """
    cleaned = str(src_url or "").strip()
    low = cleaned.lower()
    if low.startswith("internal://"):
        return "internal_operational", "Dịch vụ nội bộ đồ án", True
    if low.startswith("http://") or low.startswith("https://"):
        return "commercial_verified", "Xác minh đối tác", False
    return "verified_catalog", "Đã xác minh danh mục", False


def is_late_checkout_service(ma_dich_vu: Optional[int], ten_dich_vu: str = "") -> bool:
    """
    Nhận diện dịch vụ Trả phòng muộn (Late Check-out #96) đồng bộ 100% với PHP `includes/service-functions.php` (BC163):
    - `ma_dich_vu == 96`, HOẶC
    - Tên chuẩn hóa chứa `'tra phong muon'` hoặc `'late check'`.
    """
    if ma_dich_vu is not None and int(ma_dich_vu) == LATE_CHECKOUT_SERVICE_ID:
        return True
    norm = _normalize_text(ten_dich_vu)
    return ("tra phong muon" in norm) or ("late check" in norm)


def count_existing_late_checkout_rooms(
    room_type_id: Optional[int],
    checkout_date: Optional[str],
    active_late_checkout_bookings: Optional[Iterable[Dict[str, Any]]] = None,
    late_checkout_usage_map: Optional[Dict[Any, Any]] = None,
    exclude_booking_id: int = 0,
) -> Tuple[int, List[int], int, int]:
    """
    Đếm tổng số phòng đang giữ dịch vụ Trả phòng muộn 15:00 (#96) trên đúng cặp
    `(room_type_id, checkout_date)` bằng hàm dùng chung `count_active_late_checkout_rooms()`
    (đồng bộ 100% cả Chiều 1 lẫn Chiều 2 với PHP `boCountActiveLateCheckoutRooms()`).
    """
    return count_active_late_checkout_rooms(
        room_type_id=room_type_id,
        target_date=checkout_date,
        active_late_checkout_bookings=active_late_checkout_bookings,
        late_checkout_usage_map=late_checkout_usage_map,
        exclude_booking_id=exclude_booking_id,
    )


def evaluate_late_checkout_availability(
    room_type_id: Optional[int],
    checkout_date: Optional[str],
    rooms_requested: int = 1,
    inventory_map: Optional[Dict[int, Dict[str, Tuple[int, int]]]] = None,
    has_inventory_data: bool = True,
    existing_late_checkout_rooms: Optional[int] = None,
    active_late_checkout_bookings: Optional[Iterable[Dict[str, Any]]] = None,
    late_checkout_usage_map: Optional[Dict[Any, Any]] = None,
    exclude_booking_id: int = 0,
) -> Dict[str, Any]:
    """
    Kiểm tra quỹ phòng trống luân chuyển tổng hợp (aggregate turnover buffer) trên `PHONG_TON`
    vào đúng `checkout_date` cho dịch vụ `#96 Trả phòng muộn đến 15:00` (trùng khung nhận phòng
    chuẩn 14:00 với giờ trả chuẩn 12:00).

    Đồng bộ 100% quy tắc BC164 với PHP `boEvaluateLateCheckoutAvailability()` & `boAssertLateCheckoutCapacityWithLock()`:
    - Trừ tổng số phòng đang giữ `#96` trên `(room_type_id, checkout_date)` từ các đơn còn hiệu lực
      (`Trang_Thai_Dat_Phong NOT IN ('da_huy', 'da_tra_phong')`, cả explicit `DATPHONG_DICHVU` và
      Suite-included `LOAI_PHONG_DICHVU`, loại trừ `exclude_booking_id`) khỏi `PHONG_TON.So_Phong_Con_Trong`.
    - `remaining_turnover_slots = max(0, So_Phong_Con_Trong - existing_late_checkout_rooms)`.
    - Thiếu bản ghi `PHONG_TON` ngày trả phòng       -> `available=False`, `status='unavailable_for_dates'`, `reason='missing_turnover_inventory'`
    - `Dung_Ban == 1`                                -> `available=False`, `status='unavailable_for_dates'`, `reason='checkout_date_stop_sell'`
    - `remaining_turnover_slots < rooms_requested`   -> `available=False`, `status='unavailable_for_dates'`, `reason='insufficient_turnover_buffer'`
    - `Dung_Ban == 0` & đủ `remaining_turnover_slots` -> `available=True`,  `status='available'`,             `reason='ok'`
    """
    req_rooms = max(1, int(rooms_requested or 1))
    excl_id = max(0, _to_int_or_none(exclude_booking_id) or 0)
    co_clean = str(checkout_date or "").strip()

    if existing_late_checkout_rooms is not None:
        existing_cnt = max(0, int(existing_late_checkout_rooms))
        holding_ids: List[int] = []
        explicit_cnt = existing_cnt
        suite_cnt = 0
    else:
        existing_cnt, holding_ids, explicit_cnt, suite_cnt = count_existing_late_checkout_rooms(
            room_type_id=room_type_id,
            checkout_date=co_clean,
            active_late_checkout_bookings=active_late_checkout_bookings,
            late_checkout_usage_map=late_checkout_usage_map,
            exclude_booking_id=excl_id,
        )

    if not co_clean or room_type_id is None or int(room_type_id) <= 0:
        return {
            "available": True,
            "status": "date_unverified",
            "reason": "checkout_date_not_provided",
            "room_type_id": room_type_id,
            "checkout_date": co_clean or None,
            "rooms_requested": req_rooms,
            "exclude_booking_id": excl_id,
            "available_turnover_rooms": None,
            "raw_turnover_rooms_available": None,
            "existing_late_checkout_rooms": existing_cnt,
            "explicit_late_checkout_rooms": explicit_cnt,
            "suite_included_late_checkout_rooms": suite_cnt,
            "existing_late_checkout_bookings": len(holding_ids),
            "holding_booking_ids": holding_ids,
            "remaining_turnover_slots": None,
            "turnover_rooms_available": None,
            "aggregate_capacity_exhausted": False,
            "stop_sell": None,
            "policy_disclosure": LATE_CHECKOUT_POLICY_DISCLOSURE,
            "message": LATE_CHECKOUT_POLICY_DISCLOSURE,
        }

    if _parse_date(co_clean) is None:
        return {
            "available": False,
            "status": "unavailable_for_dates",
            "reason": "invalid_checkout_date",
            "room_type_id": int(room_type_id),
            "checkout_date": co_clean,
            "rooms_requested": req_rooms,
            "exclude_booking_id": excl_id,
            "available_turnover_rooms": 0,
            "raw_turnover_rooms_available": 0,
            "existing_late_checkout_rooms": existing_cnt,
            "explicit_late_checkout_rooms": explicit_cnt,
            "suite_included_late_checkout_rooms": suite_cnt,
            "existing_late_checkout_bookings": len(holding_ids),
            "holding_booking_ids": holding_ids,
            "remaining_turnover_slots": 0,
            "turnover_rooms_available": 0,
            "aggregate_capacity_exhausted": False,
            "stop_sell": None,
            "policy_disclosure": LATE_CHECKOUT_POLICY_DISCLOSURE,
            "message": f"Ngày trả phòng ({co_clean}) không hợp lệ; không thể kiểm tra quỹ phòng trống luân chuyển.",
        }

    if not has_inventory_data:
        return {
            "available": True,
            "status": "date_unverified",
            "reason": "inventory_not_loaded",
            "room_type_id": int(room_type_id),
            "checkout_date": co_clean,
            "rooms_requested": req_rooms,
            "exclude_booking_id": excl_id,
            "available_turnover_rooms": None,
            "raw_turnover_rooms_available": None,
            "existing_late_checkout_rooms": existing_cnt,
            "explicit_late_checkout_rooms": explicit_cnt,
            "suite_included_late_checkout_rooms": suite_cnt,
            "existing_late_checkout_bookings": len(holding_ids),
            "holding_booking_ids": holding_ids,
            "remaining_turnover_slots": None,
            "turnover_rooms_available": None,
            "aggregate_capacity_exhausted": False,
            "stop_sell": None,
            "policy_disclosure": LATE_CHECKOUT_POLICY_DISCLOSURE,
            "message": LATE_CHECKOUT_POLICY_DISCLOSURE,
        }

    inv = inventory_map or {}
    room_inv = inv.get(int(room_type_id), {})
    if co_clean not in room_inv:
        return {
            "available": False,
            "status": "unavailable_for_dates",
            "reason": "missing_turnover_inventory",
            "room_type_id": int(room_type_id),
            "checkout_date": co_clean,
            "rooms_requested": req_rooms,
            "exclude_booking_id": excl_id,
            "available_turnover_rooms": 0,
            "raw_turnover_rooms_available": 0,
            "existing_late_checkout_rooms": existing_cnt,
            "explicit_late_checkout_rooms": explicit_cnt,
            "suite_included_late_checkout_rooms": suite_cnt,
            "existing_late_checkout_bookings": len(holding_ids),
            "holding_booking_ids": holding_ids,
            "remaining_turnover_slots": 0,
            "turnover_rooms_available": 0,
            "aggregate_capacity_exhausted": False,
            "stop_sell": None,
            "policy_disclosure": LATE_CHECKOUT_POLICY_DISCLOSURE,
            "message": (
                f"Không thể đặt trả phòng muộn 15:00 vào ngày {co_clean} do chưa có dữ liệu tồn phòng "
                f"luân chuyển (PHONG_TON). {LATE_CHECKOUT_POLICY_DISCLOSURE}."
            ),
        }

    avail, dung_ban = room_inv[co_clean]
    raw_avail_cnt = max(0, int(avail))
    is_stop_sell = (int(dung_ban) == 1)
    remaining_slots = 0 if is_stop_sell else max(0, raw_avail_cnt - existing_cnt)

    if is_stop_sell:
        return {
            "available": False,
            "status": "unavailable_for_dates",
            "reason": "checkout_date_stop_sell",
            "room_type_id": int(room_type_id),
            "checkout_date": co_clean,
            "rooms_requested": req_rooms,
            "exclude_booking_id": excl_id,
            "available_turnover_rooms": raw_avail_cnt,
            "raw_turnover_rooms_available": raw_avail_cnt,
            "existing_late_checkout_rooms": existing_cnt,
            "explicit_late_checkout_rooms": explicit_cnt,
            "suite_included_late_checkout_rooms": suite_cnt,
            "existing_late_checkout_bookings": len(holding_ids),
            "holding_booking_ids": holding_ids,
            "remaining_turnover_slots": 0,
            "turnover_rooms_available": 0,
            "aggregate_capacity_exhausted": False,
            "stop_sell": True,
            "policy_disclosure": LATE_CHECKOUT_POLICY_DISCLOSURE,
            "message": (
                f"Không khả dụng trả phòng muộn 15:00 vào ngày {co_clean} do loại phòng đang dừng bán (Dung_Ban = 1). "
                f"{LATE_CHECKOUT_POLICY_DISCLOSURE}."
            ),
        }

    if remaining_slots < req_rooms:
        agg_exhausted = (raw_avail_cnt >= req_rooms)
        detail_hold = (
            f" (tồn phòng {raw_avail_cnt}, đã có {existing_cnt} phòng đang giữ #96, còn {remaining_slots} suất trống)"
            if existing_cnt > 0
            else f" (chỉ còn {remaining_slots} phòng trống)"
        )
        return {
            "available": False,
            "status": "unavailable_for_dates",
            "reason": "insufficient_turnover_buffer",
            "room_type_id": int(room_type_id),
            "checkout_date": co_clean,
            "rooms_requested": req_rooms,
            "exclude_booking_id": excl_id,
            "available_turnover_rooms": raw_avail_cnt,
            "raw_turnover_rooms_available": raw_avail_cnt,
            "existing_late_checkout_rooms": existing_cnt,
            "explicit_late_checkout_rooms": explicit_cnt,
            "suite_included_late_checkout_rooms": suite_cnt,
            "existing_late_checkout_bookings": len(holding_ids),
            "holding_booking_ids": holding_ids,
            "remaining_turnover_slots": remaining_slots,
            "turnover_rooms_available": remaining_slots,
            "aggregate_capacity_exhausted": agg_exhausted,
            "stop_sell": False,
            "policy_disclosure": LATE_CHECKOUT_POLICY_DISCLOSURE,
            "message": (
                f"Không khả dụng trả phòng muộn 15:00 vào ngày {co_clean} do không đủ quỹ phòng luân chuyển"
                f"{detail_hold}, cần tối thiểu {req_rooms} phòng. {LATE_CHECKOUT_POLICY_DISCLOSURE}."
            ),
        }

    hold_note = (
        f"còn {remaining_slots} suất luân chuyển sau khi trừ {existing_cnt} phòng đã giữ #96 trên {raw_avail_cnt} phòng trống"
        if existing_cnt > 0
        else f"còn {remaining_slots} phòng trống luân chuyển"
    )
    return {
        "available": True,
        "status": "available",
        "reason": "ok",
        "room_type_id": int(room_type_id),
        "checkout_date": co_clean,
        "rooms_requested": req_rooms,
        "exclude_booking_id": excl_id,
        "available_turnover_rooms": raw_avail_cnt,
        "raw_turnover_rooms_available": raw_avail_cnt,
        "existing_late_checkout_rooms": existing_cnt,
        "explicit_late_checkout_rooms": explicit_cnt,
        "suite_included_late_checkout_rooms": suite_cnt,
        "existing_late_checkout_bookings": len(holding_ids),
        "holding_booking_ids": holding_ids,
        "remaining_turnover_slots": remaining_slots,
        "turnover_rooms_available": remaining_slots,
        "aggregate_capacity_exhausted": False,
        "stop_sell": False,
        "policy_disclosure": LATE_CHECKOUT_POLICY_DISCLOSURE,
        "message": (
            f"Khả dụng trả phòng muộn 15:00 ngày {co_clean} ({hold_note}). "
            f"{LATE_CHECKOUT_POLICY_DISCLOSURE}."
        ),
    }


def calculate_service_line_price(
    unit_price_vnd: Optional[float],
    unit: str,
    quantity: int = 1,
    nights: int = 1,
    guests: int = 2,
    rooms: int = 1,
    is_free: bool = False,
    is_included: bool = False,
) -> Dict[str, Any]:
    """
    Tính giá dòng dịch vụ đồng bộ 100% với PHP `validateAndCalculateBookingServices()`
    (`line_total = round(unit_price * qty, 2)`), đồng thời chuẩn hóa ước tính tham khảo theo từng đơn vị
    (`lượt`, `kg`, `suất/ngày`, `ngày`/`đêm`, `người`, `phòng`, `gói`, `tour`) và chốt chống thu phí lặp
    cho dịch vụ miễn phí / đã bao gồm trong giá phòng.
    """
    qty = max(1, int(quantity or 1))
    n_nights = max(1, int(nights or 1))
    n_guests = max(1, int(guests or 1))
    n_rooms = max(1, int(rooms or 1))
    norm_unit = _normalize_text(unit)

    if ("suat" in norm_unit and ("ngay" in norm_unit or "dem" in norm_unit)) or ("nguoi" in norm_unit and ("ngay" in norm_unit or "dem" in norm_unit)):
        pricing_mode = "per_guest_per_night"
        suggested_qty = n_guests * n_nights
    elif "phong" in norm_unit and ("ngay" in norm_unit or "dem" in norm_unit):
        pricing_mode = "per_room_per_night"
        suggested_qty = n_rooms * n_nights
    elif "ngay" in norm_unit or "dem" in norm_unit:
        pricing_mode = "per_night"
        suggested_qty = n_nights
    elif "nguoi" in norm_unit or "khach" in norm_unit:
        pricing_mode = "per_guest"
        suggested_qty = n_guests
    elif "phong" in norm_unit:
        pricing_mode = "per_room"
        suggested_qty = n_rooms
    elif "kg" in norm_unit:
        pricing_mode = "per_kg"
        suggested_qty = qty
    elif "goi" in norm_unit or "tour" in norm_unit:
        pricing_mode = "per_package"
        suggested_qty = qty
    else:
        pricing_mode = "per_use"
        suggested_qty = qty

    if is_included or is_free:
        return {
            "unit": str(unit or "").strip(),
            "pricing_mode": pricing_mode,
            "effective_unit_price_vnd": 0.0,
            "checkout_quantity": qty,
            "checkout_line_total_vnd": 0.0,
            "suggested_stay_quantity": suggested_qty,
            "estimated_stay_total_vnd": 0.0,
            "anti_double_charge_applied": bool(is_included),
        }

    if unit_price_vnd is None:
        return {
            "unit": str(unit or "").strip(),
            "pricing_mode": pricing_mode,
            "effective_unit_price_vnd": None,
            "checkout_quantity": qty,
            "checkout_line_total_vnd": None,
            "suggested_stay_quantity": suggested_qty,
            "estimated_stay_total_vnd": None,
            "anti_double_charge_applied": False,
        }

    price = round(max(0.0, float(unit_price_vnd)), 2)
    return {
        "unit": str(unit or "").strip(),
        "pricing_mode": pricing_mode,
        "effective_unit_price_vnd": price,
        "checkout_quantity": qty,
        "checkout_line_total_vnd": round(price * qty, 2),
        "suggested_stay_quantity": suggested_qty,
        "estimated_stay_total_vnd": round(price * suggested_qty, 2),
        "anti_double_charge_applied": False,
    }


def _is_breakfast_or_parking(ten_dich_vu: str, loai_dich_vu: str) -> Tuple[bool, bool]:
    norm = _normalize_text(ten_dich_vu)
    is_breakfast = ("bua sang" in norm) or ("an sang" in norm) or ("breakfast" in norm)
    is_parking = ("dau xe" in norm) or ("do xe" in norm) or ("gui xe" in norm) or ("parking" in norm)
    return is_breakfast, is_parking


class ServiceRecommender:
    """
    Module gợi ý dịch vụ đi kèm cho khách sạn / loại phòng đã chọn.
    Thiết kế độc lập để kết nối trực tiếp với Flask API và quy trình đặt dịch vụ (`DATPHONG_DICHVU`).
    """

    def __init__(self, service_catalog: Optional[Dict[str, Any]] = None) -> None:
        self.catalog = service_catalog if service_catalog is not None else load_service_catalog_from_mysql()
        self._build_indexes()

    def _build_indexes(self) -> None:
        self.services_by_id: Dict[int, Dict[str, Any]] = {}
        for s in self.catalog.get("services", []):
            sid = _to_int_or_none(s.get("Ma_Dich_Vu"))
            if sid is not None:
                self.services_by_id[sid] = dict(s)

        self.hotel_services_by_ks: Dict[int, List[Dict[str, Any]]] = {}
        for ks_s in self.catalog.get("hotel_services", []):
            ks_id = _to_int_or_none(ks_s.get("Ma_Khach_San"))
            if ks_id is not None:
                self.hotel_services_by_ks.setdefault(ks_id, []).append(dict(ks_s))

        self.room_services_map: Dict[Tuple[int, int], Dict[str, Any]] = {}
        for lp_s in self.catalog.get("room_services", []):
            lp_id = _to_int_or_none(lp_s.get("Ma_Loai_Phong"))
            dv_id = _to_int_or_none(lp_s.get("Ma_Dich_Vu"))
            if lp_id is not None and dv_id is not None:
                self.room_services_map[(lp_id, dv_id)] = dict(lp_s)

        self.hotel_amenities: Dict[int, Set[int]] = {}
        for row in self.catalog.get("hotel_amenities", []):
            ks_id = _to_int_or_none(row.get("Ma_Khach_San"))
            am_id = _to_int_or_none(row.get("Ma_Tien_Nghi"))
            if ks_id is not None and am_id is not None:
                self.hotel_amenities.setdefault(ks_id, set()).add(am_id)

        self.room_amenities: Dict[int, Set[int]] = {}
        for row in self.catalog.get("room_amenities", []):
            lp_id = _to_int_or_none(row.get("Ma_Loai_Phong"))
            am_id = _to_int_or_none(row.get("Ma_Tien_Nghi"))
            if lp_id is not None and am_id is not None:
                self.room_amenities.setdefault(lp_id, set()).add(am_id)

        self.has_inventory_data: bool = "inventory" in self.catalog
        self.inventory_map: Dict[int, Dict[str, Tuple[int, int]]] = {}
        for inv in self.catalog.get("inventory", []):
            lp_id = _to_int_or_none(inv.get("Ma_Loai_Phong"))
            ngay = str(inv.get("Ngay_Luu_Tru") or "").strip()
            if lp_id is not None and ngay:
                raw_unstopped, dung_ban = compute_effective_raw_available(inv)
                lp_inv = self.inventory_map.setdefault(lp_id, {})
                if ngay not in lp_inv:
                    lp_inv[ngay] = (raw_unstopped, dung_ban)
                else:
                    prev_av, prev_db = lp_inv[ngay]
                    lp_inv[ngay] = (min(prev_av, raw_unstopped), max(prev_db, dung_ban))

        self.active_late_checkout_bookings: List[Dict[str, Any]] = [
            dict(row) for row in self.catalog.get("active_late_checkout_bookings", [])
            if isinstance(row, dict)
        ]

    def recommend_services(
        self,
        ma_khach_san: Any,
        ma_loai_phong: Optional[Any] = None,
        so_nguoi_lon: Any = 2,
        so_tre_em: Any = 0,
        so_dem: Any = 1,
        ngan_sach_dich_vu: Optional[Any] = None,
        loai_chuyen_di: Optional[str] = None,
        nhu_cau_dich_vu: Optional[Iterable[str]] = None,
        top_k: int = 5,
        ngay_tra: Optional[str] = None,
        so_phong: Any = 1,
        inventory_map: Optional[Dict[int, Dict[str, Tuple[int, int]]]] = None,
        exclude_booking_id: Any = 0,
        active_late_checkout_bookings: Optional[Iterable[Dict[str, Any]]] = None,
        ma_loai_phong_list: Optional[Any] = None,
        ngay_nhan: Optional[str] = None,
        cart_qty_by_lp: Optional[Dict[int, int]] = None,
    ) -> Dict[str, Any]:
        """
        Gợi ý dịch vụ phụ trợ phù hợp cho khách sạn / loại phòng đã chọn.
        Tích hợp chốt kiểm tra quỹ phòng trống luân chuyển tổng hợp (`PHONG_TON` ngày trả phòng
        trừ các đơn đang giữ `#96` cả explicit `DATPHONG_DICHVU` lẫn Suite-included `LOAI_PHONG_DICHVU`)
        cho dịch vụ `#96 Trả phòng muộn đến 15:00` đồng bộ 100% với PHP Checkout BC164 & BC180 WP7.
        """
        ks_id = _to_int_or_none(ma_khach_san)
        lp_id = _to_int_or_none(ma_loai_phong) if ma_loai_phong is not None else None
        adults = _to_int_or_none(so_nguoi_lon) or 2
        children = max(0, _to_int_or_none(so_tre_em) or 0)
        nights = max(1, _to_int_or_none(so_dem) or 1)
        rooms_req = max(1, _to_int_or_none(so_phong) or 1)
        if isinstance(cart_qty_by_lp, dict) and cart_qty_by_lp:
            cart_qty_by_lp = {
                int(k): max(1, int(v))
                for k, v in cart_qty_by_lp.items()
                if _to_int_or_none(k) is not None and int(k) > 0 and (_to_int_or_none(v) or 0) > 0
            }
        else:
            cart_qty_by_lp = _parse_cart_room_quantities(ma_loai_phong, ma_loai_phong_list, rooms_req)
        cart_lp_ids = sorted(cart_qty_by_lp.keys())
        if cart_qty_by_lp:
            rooms_req = max(rooms_req, sum(cart_qty_by_lp.values()))
            if lp_id is None:
                lp_id = cart_lp_ids[0]
        inferred_ctx = infer_situational_trip_context(
            loai_chuyen_di=loai_chuyen_di,
            so_nguoi_lon=adults,
            so_tre_em=children,
            so_dem=nights,
            so_phong=rooms_req,
            ngay_nhan=ngay_nhan,
        )
        excl_bk_id = max(0, _to_int_or_none(exclude_booking_id) or 0)
        total_guests = adults + children
        svc_budget = _to_float_or_none(ngan_sach_dich_vu) if ngan_sach_dich_vu is not None and str(ngan_sach_dich_vu).strip() != "" else None
        eff_inventory_map = inventory_map if inventory_map is not None else self.inventory_map
        eff_has_inventory = (inventory_map is not None) or self.has_inventory_data
        eff_active_lc = (
            active_late_checkout_bookings
            if active_late_checkout_bookings is not None
            else self.active_late_checkout_bookings
        )

        if ks_id is None or ks_id <= 0:
            return {
                "hop_le": False,
                "ma_loi": "invalid_hotel_id",
                "thong_bao": "Mã khách sạn không hợp lệ.",
                "goi_y_dich_vu": [],
                "dich_vu_da_bao_gom": [],
                "dich_vu_loai_bo": [],
            }

        if svc_budget is not None and svc_budget < 0:
            return {
                "hop_le": False,
                "ma_loi": "invalid_service_budget",
                "thong_bao": "Ngân sách dịch vụ không được âm.",
                "goi_y_dich_vu": [],
                "dich_vu_da_bao_gom": [],
                "dich_vu_loai_bo": [],
            }

        ks_links = self.hotel_services_by_ks.get(ks_id, [])
        if not ks_links:
            return {
                "hop_le": True,
                "ma_loi": "no_services_configured",
                "thong_bao": f"Khách sạn #{ks_id} hiện chưa có dữ liệu dịch vụ đi kèm trong CSDL.",
                "ma_khach_san": ks_id,
                "ma_loai_phong": lp_id,
                "ma_loai_phong_list": cart_lp_ids,
                "inferred_context": inferred_ctx,
                "default_selected": False,
                "goi_y_dich_vu": [],
                "dich_vu_da_bao_gom": [],
                "dich_vu_loai_bo": [],
            }

        existing_amenities = set(self.hotel_amenities.get(ks_id, set()))
        if len(cart_lp_ids) == 1:
            existing_amenities |= set(self.room_amenities.get(cart_lp_ids[0], set()))
        elif len(cart_lp_ids) > 1:
            common_room_am = set(self.room_amenities.get(cart_lp_ids[0], set()))
            for cid_am in cart_lp_ids[1:]:
                common_room_am &= set(self.room_amenities.get(cid_am, set()))
            existing_amenities |= common_room_am
        elif lp_id is not None:
            existing_amenities |= set(self.room_amenities.get(lp_id, set()))

        if isinstance(nhu_cau_dich_vu, str):
            raw_needs: Iterable[Any] = [x.strip() for x in nhu_cau_dich_vu.split(",") if x.strip()]
        else:
            raw_needs = nhu_cau_dich_vu or []
        need_tokens: List[str] = []
        for x in raw_needs:
            norm_x = _normalize_text(x)
            if not norm_x:
                continue
            spaced_x = " ".join(norm_x.replace("_", " ").replace("-", " ").split())
            if spaced_x and spaced_x not in need_tokens:
                need_tokens.append(spaced_x)
        trip_type = str(inferred_ctx["trip_type_resolved"])
        persona_id = str(inferred_ctx["persona_id"])

        included_items: List[Dict[str, Any]] = []
        rejected_items: List[Dict[str, Any]] = []
        eligible_items: List[Dict[str, Any]] = []

        for link in ks_links:
            dv_id = _to_int_or_none(link.get("Ma_Dich_Vu"))
            if dv_id is None or dv_id not in self.services_by_id:
                continue

            svc = self.services_by_id[dv_id]
            ten_dv = str(svc.get("Ten_Dich_Vu") or "").strip()
            mo_ta = str(svc.get("Mo_Ta") or "").strip()
            loai_dv = str(svc.get("Loai_Dich_Vu") or "khac").strip()
            don_vi = str(svc.get("Don_Vi_Tinh") or "").strip()

            # Kiểm tra thiếu dữ liệu tên hoặc đơn vị tính
            if not ten_dv or not don_vi:
                rejected_items.append({
                    "ma_dich_vu": dv_id,
                    "ten_dich_vu": ten_dv or f"Dịch vụ #{dv_id}",
                    "ly_do": "Thiếu tên dịch vụ hoặc đơn vị tính trong DICHVU.",
                })
                continue

            # Kiểm tra trạng thái hoạt động & xác minh danh mục (chặn tuyệt đối dịch vụ chưa xác minh / Demo)
            if _normalize_text(svc.get("Trang_Thai")) != "active" or _normalize_text(link.get("Trang_Thai")) != "active":
                rejected_items.append({
                    "ma_dich_vu": dv_id,
                    "ten_dich_vu": ten_dv,
                    "ly_do": "Dịch vụ đang tạm ngừng cung cấp (inactive).",
                })
                continue
            svc_verif = _normalize_text(svc.get("Trang_Thai_Xac_Minh")) if svc.get("Trang_Thai_Xac_Minh") is not None else ""
            link_verif = _normalize_text(link.get("Trang_Thai_Xac_Minh")) if link.get("Trang_Thai_Xac_Minh") is not None else ""
            if (svc_verif and svc_verif != "da_xac_minh") or (link_verif and link_verif != "da_xac_minh"):
                rejected_items.append({
                    "ma_dich_vu": dv_id,
                    "ten_dich_vu": ten_dv,
                    "ly_do": "Dịch vụ chưa được xác minh (chua_xac_minh).",
                })
                continue

            # Kiểm tra ghi đè ở cấp loại phòng (LOAI_PHONG_DICHVU) cho cả đơn phòng và giỏ đa phòng (BC179 multi-room cart)
            active_cart_lps = cart_lp_ids if cart_lp_ids else ([lp_id] if lp_id is not None else [])
            lp_overrides = [self.room_services_map.get((cid, dv_id)) for cid in active_cart_lps]
            lp_override = self.room_services_map.get((lp_id, dv_id)) if lp_id is not None else None
            if active_cart_lps and all(
                ov is not None and _normalize_text(ov.get("Trang_Thai")) != "active"
                for ov in lp_overrides
            ):
                rejected_items.append({
                    "ma_dich_vu": dv_id,
                    "ten_dich_vu": ten_dv,
                    "ly_do": "Dịch vụ không áp dụng cho loại phòng này (inactive).",
                })
                continue

            # Kiểm tra điều kiện số người tối thiểu
            min_guests = _to_int_or_none(link.get("Ap_Dung_Tu_So_Nguoi")) or 1
            if total_guests < min_guests:
                rejected_items.append({
                    "ma_dich_vu": dv_id,
                    "ten_dich_vu": ten_dv,
                    "ly_do": f"Chỉ áp dụng từ {min_guests} khách trở lên (hiện tại {total_guests} khách).",
                })
                continue

            # Xác định giá & trạng thái miễn phí / đã bao gồm trong giá phòng (hỗ trợ cả giỏ phòng hỗn hợp [LP#1, LP#3])
            raw_price = lp_override.get("Gia_Dich_Vu") if (lp_override and lp_override.get("Gia_Dich_Vu") is not None) else link.get("Gia_Dich_Vu")
            is_free = bool(int(lp_override.get("Mien_Phi") or 0)) if (lp_override and len(active_cart_lps) <= 1) else bool(int(link.get("Mien_Phi") or 0))
            ks_included = bool(int(link.get("Bao_Gom_Trong_Gia_Phong") or 0))

            included_room_ids: List[int] = []
            payable_room_qty_by_lp: Dict[int, int] = {}
            for cid in active_cart_lps:
                ov_c = self.room_services_map.get((cid, dv_id))
                c_qty = cart_qty_by_lp.get(cid, 1) if cart_qty_by_lp else rooms_req
                c_inc = ks_included or (
                    ov_c is not None
                    and _normalize_text(ov_c.get("Trang_Thai")) == "active"
                    and (bool(int(ov_c.get("Bao_Gom_Trong_Gia_Phong") or 0)) or bool(int(ov_c.get("Mien_Phi") or 0)))
                )
                if c_inc:
                    included_room_ids.append(cid)
                else:
                    payable_room_qty_by_lp[cid] = c_qty

            all_cart_included = ks_included or (bool(active_cart_lps) and len(included_room_ids) == len(active_cart_lps))
            partial_cart_included = (not all_cart_included) and bool(included_room_ids)
            is_included_in_room = all_cart_included
            payable_rooms_for_svc = sum(payable_room_qty_by_lp.values()) if active_cart_lps else rooms_req

            # Phân biệt rõ dịch vụ nội bộ đồ án (internal://...) vs dịch vụ đối tác xác minh bên ngoài
            # Đồng bộ 100% với PHP `classifyServiceProvenance()` (BC162)
            src_url = str(link.get("Nguon_Xac_Minh_URL") or svc.get("Nguon_Xac_Minh_URL") or "").strip() or None
            service_provenance, provenance_label, is_internal_service = classify_service_provenance(src_url)

            # Kiểm tra liên kết tiện nghi miễn phí trong KHACHSAN_TIENNGHI / LOAI_PHONG_TIENNGHI
            linked_am_id = _to_int_or_none(svc.get("Ma_Tien_Nghi_Lien_Ket"))
            already_free_amenity = (linked_am_id is not None and linked_am_id in existing_amenities)

            # Kiểm tra chốt luân chuyển phòng ngày trả phòng cho dịch vụ #96 Trả phòng muộn đến 15:00
            is_late_checkout = is_late_checkout_service(dv_id, ten_dv)
            turnover_eval: Optional[Dict[str, Any]] = None
            if is_late_checkout:
                check_targets = payable_room_qty_by_lp if (partial_cart_included and payable_room_qty_by_lp) else (
                    cart_qty_by_lp if cart_qty_by_lp else ({lp_id: rooms_req} if lp_id is not None else {})
                )
                if len(check_targets) <= 1:
                    only_lp = next(iter(check_targets.keys()), lp_id)
                    only_q = next(iter(check_targets.values()), rooms_req)
                    turnover_eval = evaluate_late_checkout_availability(
                        room_type_id=only_lp,
                        checkout_date=ngay_tra,
                        rooms_requested=only_q,
                        inventory_map=eff_inventory_map,
                        has_inventory_data=eff_has_inventory,
                        active_late_checkout_bookings=eff_active_lc,
                        exclude_booking_id=excl_bk_id,
                    )
                else:
                    per_lp_evals = [
                        evaluate_late_checkout_availability(
                            room_type_id=t_lp,
                            checkout_date=ngay_tra,
                            rooms_requested=t_qty,
                            inventory_map=eff_inventory_map,
                            has_inventory_data=eff_has_inventory,
                            active_late_checkout_bookings=eff_active_lc,
                            exclude_booking_id=excl_bk_id,
                        )
                        for t_lp, t_qty in check_targets.items()
                    ]
                    failed_ev = next((ev for ev in per_lp_evals if not ev["available"]), None)
                    turnover_eval = dict(failed_ev if failed_ev is not None else per_lp_evals[0])
                    turnover_eval["per_room_type_checks"] = per_lp_evals

            if partial_cart_included:
                inc_part_qty = sum(cart_qty_by_lp.get(cid, 1) for cid in included_room_ids)
                inc_part_pricing = calculate_service_line_price(
                    unit_price_vnd=0.0,
                    unit=don_vi,
                    quantity=1,
                    nights=nights,
                    guests=total_guests,
                    rooms=max(1, inc_part_qty),
                    is_free=True,
                    is_included=True,
                )
                included_items.append({
                    "ma_dich_vu": dv_id,
                    "ten_dich_vu": ten_dv,
                    "mo_ta": mo_ta,
                    "loai_dich_vu": loai_dv,
                    "gia_vnd": 0.0,
                    "don_vi_tinh": don_vi,
                    "la_mien_phi": True,
                    "bao_gom_trong_gia_phong": True,
                    "included_for_room_type_ids": included_room_ids,
                    "partial_cart_inclusion": True,
                    "default_selected": False,
                    "nguon_xac_minh_url": src_url,
                    "service_provenance": service_provenance,
                    "provenance_label": provenance_label,
                    "is_internal_service": is_internal_service,
                    "availability_status": "available",
                    "policy_disclosure": (LATE_CHECKOUT_POLICY_DISCLOSURE if is_late_checkout else None),
                    "turnover_check": turnover_eval,
                    "unit_pricing": inc_part_pricing,
                    "ly_do": (
                        "Đã bao gồm miễn phí cho hạng phòng cao cấp trong tổ hợp — "
                        "chỉ tính phí trên các phòng còn lại chưa bao gồm (không thu phí trùng)."
                    ),
                })

            if is_included_in_room or already_free_amenity:
                inc_pricing = calculate_service_line_price(
                    unit_price_vnd=0.0,
                    unit=don_vi,
                    quantity=1,
                    nights=nights,
                    guests=total_guests,
                    rooms=rooms_req,
                    is_free=True,
                    is_included=True,
                )
                inc_entry: Dict[str, Any] = {
                    "ma_dich_vu": dv_id,
                    "ten_dich_vu": ten_dv,
                    "mo_ta": mo_ta,
                    "loai_dich_vu": loai_dv,
                    "gia_vnd": 0.0,
                    "don_vi_tinh": don_vi,
                    "la_mien_phi": True,
                    "bao_gom_trong_gia_phong": True,
                    "default_selected": False,
                    "nguon_xac_minh_url": src_url,
                    "service_provenance": service_provenance,
                    "provenance_label": provenance_label,
                    "is_internal_service": is_internal_service,
                    "availability_status": (turnover_eval["status"] if turnover_eval is not None else "available"),
                    "policy_disclosure": (LATE_CHECKOUT_POLICY_DISCLOSURE if is_late_checkout else None),
                    "turnover_check": turnover_eval,
                    "unit_pricing": inc_pricing,
                    "ly_do": (
                        "Đã bao gồm miễn phí trong giá phòng / tiện nghi khách sạn — "
                        "không tính phí trùng khi đặt phòng."
                        + (f" ({LATE_CHECKOUT_POLICY_DISCLOSURE})" if is_late_checkout else "")
                    ),
                }
                included_items.append(inc_entry)
                continue

            if is_late_checkout and turnover_eval is not None and not turnover_eval["available"]:
                rejected_items.append({
                    "ma_dich_vu": dv_id,
                    "ten_dich_vu": ten_dv,
                    "status": "unavailable_for_dates",
                    "reason_code": turnover_eval["reason"],
                    "checkout_date": turnover_eval["checkout_date"],
                    "rooms_requested": turnover_eval["rooms_requested"],
                    "raw_turnover_rooms_available": turnover_eval["raw_turnover_rooms_available"],
                    "existing_late_checkout_rooms": turnover_eval["existing_late_checkout_rooms"],
                    "remaining_turnover_slots": turnover_eval["remaining_turnover_slots"],
                    "turnover_rooms_available": turnover_eval["turnover_rooms_available"],
                    "holding_booking_ids": turnover_eval["holding_booking_ids"],
                    "aggregate_capacity_exhausted": turnover_eval["aggregate_capacity_exhausted"],
                    "policy_disclosure": LATE_CHECKOUT_POLICY_DISCLOSURE,
                    "ly_do": turnover_eval["message"],
                })
                continue

            gia_vnd = _to_float_or_none(raw_price)
            if is_free:
                gia_vnd = 0.0
            elif gia_vnd is not None and gia_vnd < 0:
                rejected_items.append({
                    "ma_dich_vu": dv_id,
                    "ten_dich_vu": ten_dv,
                    "ly_do": "Đơn giá dịch vụ trong CSDL không hợp lệ.",
                })
                continue

            effective_free = is_free or (gia_vnd == 0.0 and gia_vnd is not None)
            unit_pricing = calculate_service_line_price(
                unit_price_vnd=gia_vnd,
                unit=don_vi,
                quantity=1,
                nights=nights,
                guests=total_guests,
                rooms=max(1, payable_rooms_for_svc),
                is_free=effective_free,
                is_included=False,
            )

            # Nếu dịch vụ thu phí vượt quá ngân sách dịch vụ quá nhiều? Không loại cứng trừ khi không hợp lệ,
            # mà giảm Price Score rõ ràng để xếp hạng thấp hơn.
            eligible_items.append({
                "ma_dich_vu": dv_id,
                "ten_dich_vu": ten_dv,
                "mo_ta": mo_ta,
                "loai_dich_vu": loai_dv,
                "gia_vnd": round(float(gia_vnd), 2) if gia_vnd is not None else None,
                "gia_xac_minh": gia_vnd is not None,
                "don_vi_tinh": don_vi,
                "la_mien_phi": effective_free,
                "bao_gom_trong_gia_phong": False,
                "partial_cart_inclusion": partial_cart_included,
                "payable_rooms_count": max(1, payable_rooms_for_svc),
                "default_selected": False,
                "ap_dung_tu_so_nguoi": min_guests,
                "nguon_xac_minh_url": src_url,
                "service_provenance": service_provenance,
                "provenance_label": provenance_label,
                "is_internal_service": is_internal_service,
                "availability_status": (turnover_eval["status"] if turnover_eval is not None else "available"),
                "policy_disclosure": (LATE_CHECKOUT_POLICY_DISCLOSURE if is_late_checkout else None),
                "turnover_check": turnover_eval,
                "unit_pricing": unit_pricing,
            })

        if not eligible_items:
            return {
                "hop_le": True,
                "ma_loi": "no_eligible_services",
                "thong_bao": (
                    "Không có dịch vụ phụ trợ tính phí phù hợp cần gợi ý thêm "
                    f"(có {len(included_items)} tiện nghi/dịch vụ đã bao gồm miễn phí trong phòng)."
                ),
                "ma_khach_san": ks_id,
                "ma_loai_phong": lp_id,
                "ma_loai_phong_list": cart_lp_ids,
                "inferred_context": inferred_ctx,
                "default_selected": False,
                "goi_y_dich_vu": [],
                "dich_vu_da_bao_gom": included_items,
                "dich_vu_loai_bo": rejected_items,
            }

        # Chấm điểm & xếp hạng các dịch vụ khả dụng
        paid_prices = [x["gia_vnd"] for x in eligible_items if x["gia_vnd"] is not None and x["gia_vnd"] > 0]
        min_p = min(paid_prices) if paid_prices else 0.0
        max_p = max(paid_prices) if paid_prices else 0.0

        scored: List[Dict[str, Any]] = []
        for item in eligible_items:
            ten_norm = _normalize_text(item["ten_dich_vu"])
            loai_dv = _normalize_text(item["loai_dich_vu"])
            gia = float(item["gia_vnd"]) if item["gia_vnd"] is not None else None
            has_verified_price = gia is not None
            is_breakfast, is_parking = _is_breakfast_or_parking(item["ten_dich_vu"], loai_dv)

            # 1. Need Score (0.40) - ưu tiên nhu cầu khách hàng (chuẩn hóa underscore/hyphen BC180 WP7), bữa sáng và chỗ đậu xe
            need_score = 0.45
            matched_needs: List[str] = []
            if need_tokens:
                mo_ta_norm = _normalize_text(item["mo_ta"])
                loai_dv_sp = " ".join(loai_dv.replace("_", " ").split())
                svc_haystack = f"{ten_norm} {mo_ta_norm} {loai_dv} {loai_dv_sp}"
                _need_synonyms = {
                    "hoi hop": ("hoi hop", "hoi nghi", "phong hop", "meeting", "conference"),
                    "hoi nghi": ("hoi nghi", "hoi hop", "phong hop", "meeting"),
                    "dua don": ("dua don", "san bay", "xe don", "airport", "shuttle", "transfer"),
                    "dua don san bay": ("dua don", "san bay", "airport", "shuttle", "transfer"),
                    "tour sinh thai": ("tour sinh thai", "sinh thai", "tour", "tham quan"),
                    "giat ui": ("giat ui", "giat la", "giat", "laundry"),
                    "giat la": ("giat la", "giat ui", "giat", "laundry"),
                }
                hits: List[str] = []
                for t in need_tokens:
                    t_under = t.replace(" ", "_")
                    if t in ("mien phi", "free"):
                        if item["la_mien_phi"] or (gia is not None and gia == 0.0):
                            hits.append(t)
                        continue
                    syns = _need_synonyms.get(t, (t, t_under))
                    if any(s in svc_haystack for s in syns) or t == loai_dv or t_under == loai_dv:
                        hits.append(t)
                if hits:
                    need_score = 0.95
                    matched_needs = hits
                else:
                    need_score = 0.30
            if is_breakfast:
                need_score = min(1.0, need_score + 0.30)
            if is_parking:
                need_score = min(1.0, need_score + 0.25)

            if trip_type == "cong_tac":
                if loai_dv == "di_chuyen":
                    need_score = min(1.0, need_score + 0.30)
                elif loai_dv == "tien_ich":
                    need_score = min(1.0, need_score + 0.22)
                elif loai_dv == "an_uong":
                    need_score = min(1.0, need_score + 0.12)
            elif trip_type == "nghi_duong":
                if loai_dv == "thu_gian":
                    need_score = min(1.0, need_score + 0.32)
                elif loai_dv == "an_uong":
                    need_score = min(1.0, need_score + 0.16)
            elif trip_type == "gia_dinh" and children > 0:
                if loai_dv == "an_uong":
                    need_score = min(1.0, need_score + 0.18)
                elif loai_dv == "di_chuyen":
                    need_score = min(1.0, need_score + 0.12)
            elif trip_type == "cap_doi":
                if loai_dv == "thu_gian":
                    need_score = min(1.0, need_score + 0.26)
                elif loai_dv == "an_uong":
                    need_score = min(1.0, need_score + 0.18)
                elif loai_dv == "tien_ich":
                    need_score = min(1.0, need_score + 0.10)
            elif trip_type == "nhom_ban":
                if loai_dv == "di_chuyen":
                    need_score = min(1.0, need_score + 0.20)
                elif loai_dv == "an_uong":
                    need_score = min(1.0, need_score + 0.18)
                elif loai_dv == "thu_gian":
                    need_score = min(1.0, need_score + 0.14)
            elif trip_type == "mot_minh":
                if loai_dv == "di_chuyen":
                    need_score = min(1.0, need_score + 0.16)
                elif loai_dv == "tien_ich":
                    need_score = min(1.0, need_score + 0.14)

            if nights >= 3 and loai_dv == "tien_ich":
                need_score = min(1.0, need_score + 0.20)
            elif nights >= 3 and loai_dv == "thu_gian":
                need_score = min(1.0, need_score + 0.10)
            elif nights == 1 and loai_dv == "di_chuyen":
                need_score = min(1.0, need_score + 0.12)

            # 2. Price Score (0.30) — BC180 WP7 SVC-DEF-03: trên service_budget==0, dịch vụ miễn phí (1.0) luôn thắng giá NULL (0.25)
            if not has_verified_price:
                if svc_budget is not None and svc_budget == 0.0:
                    price_score = 0.25
                else:
                    price_score = None
            elif item["la_mien_phi"] or gia == 0.0:
                price_score = 1.0
            elif svc_budget is not None:
                if svc_budget == 0.0:
                    price_score = 0.0
                elif gia is not None and gia <= svc_budget:
                    price_score = 1.0
                else:
                    over = ((gia or 0.0) - svc_budget) / max(svc_budget, 1.0)
                    price_score = max(0.0, 1.0 - 1.25 * over)
            else:
                if max_p > min_p:
                    price_score = 1.0 - 0.5 * (((gia or 0.0) - min_p) / (max_p - min_p))
                else:
                    price_score = 0.90

            # 3. Availability & Applicability Score (0.15)
            avail_score = 1.0 if total_guests >= item["ap_dung_tu_so_nguoi"] else 0.0

            # 4. Context Score (0.15) - phù hợp thời gian lưu trú / bữa sáng / đậu xe
            context_score = 0.65
            if "ngay" in _normalize_text(item["don_vi_tinh"]) and nights >= 1:
                context_score = 0.90
            if is_breakfast or is_parking:
                context_score = 1.0
            if nights >= 3 and loai_dv in ("tien_ich", "thu_gian"):
                context_score = min(1.0, context_score + 0.25)
            if nights == 1 and loai_dv == "di_chuyen":
                context_score = min(1.0, context_score + 0.25)
            if children > 0 and loai_dv in ("an_uong", "di_chuyen"):
                context_score = min(1.0, context_score + 0.15)

            if price_score is None:
                applied_weights = {"need": 0.55, "availability": 0.15, "context": 0.30}
                base_rule_score = 0.55 * need_score + 0.15 * avail_score + 0.30 * context_score
            else:
                applied_weights = {"need": 0.40, "price": 0.30, "availability": 0.15, "context": 0.15}
                base_rule_score = 0.40 * need_score + 0.30 * price_score + 0.15 * avail_score + 0.15 * context_score

            prior_tiebreaker, situ_chip = _compute_bounded_situational_prior(
                persona_id=persona_id,
                ten_norm=ten_norm,
                mo_ta_norm=_normalize_text(item["mo_ta"]),
                loai_dv=loai_dv,
                is_breakfast=is_breakfast,
                is_parking=is_parking,
                is_late_checkout=is_late_checkout_service(item["ma_dich_vu"], item["ten_dich_vu"]),
            )
            # AUD-BC179-08 GOV_SVC_02: prior contribution strictly capped <= 0.15!
            final_score = round(min(1.0, max(0.0, 0.85 * base_rule_score + prior_tiebreaker)), 4)

            reasons: List[str] = []
            if not has_verified_price:
                reasons.append("Giá cần khách sạn xác nhận")
            elif item["la_mien_phi"]:
                reasons.append("Dịch vụ miễn phí tại khách sạn")
            else:
                if svc_budget is not None:
                    if (gia or 0.0) <= svc_budget:
                        reasons.append(f"Phù hợp ngân sách dịch vụ ({int(round(svc_budget)):,} đ)".replace(",", "."))
                    else:
                        reasons.append(f"Vượt ngân sách dịch vụ ({int(round(svc_budget)):,} đ)".replace(",", "."))
                else:
                    reasons.append("Chi phí hợp lý cho lịch trình của bạn")

            if is_breakfast:
                reasons.append("Ưu tiên gợi ý bữa sáng tiện lợi cho lưu trú")
            if is_parking:
                reasons.append("Ưu tiên gợi ý chỗ đậu xe an toàn")
            if matched_needs:
                reasons.append(f"Khớp nhu cầu khách hàng ({', '.join(matched_needs)})")
            elif trip_type == "cong_tac" and loai_dv in ("di_chuyen", "tien_ich", "an_uong"):
                reasons.append("Phù hợp chuyến công tác")
            elif trip_type == "nghi_duong" and loai_dv in ("thu_gian", "an_uong"):
                reasons.append("Phù hợp chuyến nghỉ dưỡng")
            elif trip_type == "gia_dinh" and children > 0 and loai_dv in ("an_uong", "di_chuyen"):
                reasons.append("Thuận tiện cho gia đình có trẻ nhỏ")
            elif trip_type == "cap_doi" and loai_dv in ("thu_gian", "an_uong", "tien_ich"):
                reasons.append("Phù hợp kỳ nghỉ cặp đôi")
            elif trip_type == "nhom_ban" and loai_dv in ("di_chuyen", "an_uong", "thu_gian"):
                reasons.append("Phù hợp chuyến đi nhóm bạn")
            elif trip_type == "mot_minh" and loai_dv in ("di_chuyen", "tien_ich"):
                reasons.append("Thuận tiện cho khách đi một mình")
            if nights >= 3 and loai_dv in ("tien_ich", "thu_gian"):
                reasons.append("Hữu ích cho kỳ nghỉ từ 3 đêm")
            if situ_chip and situ_chip not in reasons:
                reasons.append(situ_chip)
            if item.get("partial_cart_inclusion"):
                reasons.append(
                    f"Chỉ tính phí cho {item.get('payable_rooms_count', 1)} phòng chưa bao gồm trong tổ hợp"
                )
            if item.get("policy_disclosure"):
                reasons.append(str(item["policy_disclosure"]))

            over_svc_budget = bool(
                svc_budget is not None
                and not item["la_mien_phi"]
                and gia is not None
                and gia > svc_budget
            )
            enriched = dict(item)
            enriched.update({
                "diem_phu_hop": final_score,
                "default_selected": False,
                "situational_highlight": bool(prior_tiebreaker >= 0.08 or is_breakfast or is_parking or bool(matched_needs)),
                "prior_tiebreaker_applied": prior_tiebreaker,
                "over_service_budget": over_svc_budget,
                "diem_thanh_phan": {
                    "need_score": round(need_score, 4),
                    "price_score": round(price_score, 4) if price_score is not None else None,
                    "availability_score": round(avail_score, 4),
                    "context_score": round(context_score, 4),
                    "prior_tiebreaker": prior_tiebreaker,
                },
                "trong_so_ap_dung": applied_weights,
                "ly_do_goi_y": "; ".join(reasons) + ".",
            })
            scored.append(enriched)

        scored.sort(key=lambda x: (-x["diem_phu_hop"], x["gia_vnd"] is None, x["gia_vnd"] if x["gia_vnd"] is not None else math.inf, x["ma_dich_vu"]))
        limit = max(1, int(top_k)) if top_k else len(scored)
        top_services = scored[:limit]
        for idx, s_item in enumerate(top_services, start=1):
            s_item["thu_hang"] = idx

        return {
            "hop_le": True,
            "ma_loi": "ok",
            "thong_bao": f"Đã gợi ý {len(top_services)} dịch vụ phù hợp cho khách sạn #{ks_id}.",
            "thuat_toan": "rule_based_service_scoring",
            "ma_khach_san": ks_id,
            "ma_loai_phong": lp_id,
            "ma_loai_phong_list": cart_lp_ids,
            "inferred_context": inferred_ctx,
            "default_selected": False,
            "goi_y_dich_vu": top_services,
            "tat_ca_dich_vu_xep_hang": scored,
            "dich_vu_da_bao_gom": included_items,
            "dich_vu_loai_bo": rejected_items,
        }

    def recommend_for_hybrid_result(
        self,
        hybrid_result: Dict[str, Any],
        so_nguoi_lon: Any = 2,
        so_tre_em: Any = 0,
        ngan_sach_dich_vu: Optional[Any] = None,
        loai_chuyen_di: Optional[str] = None,
        nhu_cau_dich_vu: Optional[Iterable[str]] = None,
        top_k_services: int = 3,
        ngay_tra: Optional[str] = None,
        so_phong: Any = 1,
        inventory_map: Optional[Dict[int, Dict[str, Tuple[int, int]]]] = None,
        exclude_booking_id: Any = 0,
        active_late_checkout_bookings: Optional[Iterable[Dict[str, Any]]] = None,
    ) -> Dict[int, Dict[str, Any]]:
        """
        Tái sử dụng trực tiếp đầu ra của `HybridRoomRecommender.recommend()` để gợi ý
        dịch vụ đi kèm cho từng loại phòng được đề xuất (đồng bộ chốt luân chuyển tổng hợp `#96` ngày trả phòng).
        """
        so_dem = max(1, _to_int_or_none(hybrid_result.get("so_dem")) or 1)
        by_room: Dict[int, Dict[str, Any]] = {}
        for room_rec in hybrid_result.get("goi_y", []):
            lp_id = int(room_rec["ma_loai_phong"])
            ks_id = int(room_rec["ma_khach_san"])
            by_room[lp_id] = self.recommend_services(
                ma_khach_san=ks_id,
                ma_loai_phong=lp_id,
                so_nguoi_lon=so_nguoi_lon,
                so_tre_em=so_tre_em,
                so_dem=so_dem,
                ngan_sach_dich_vu=ngan_sach_dich_vu,
                loai_chuyen_di=loai_chuyen_di,
                nhu_cau_dich_vu=nhu_cau_dich_vu,
                top_k=top_k_services,
                ngay_tra=ngay_tra,
                so_phong=so_phong,
                inventory_map=inventory_map,
                exclude_booking_id=exclude_booking_id,
                active_late_checkout_bookings=active_late_checkout_bookings,
            )
        return by_room


__all__ = [
    "LATE_CHECKOUT_SERVICE_ID",
    "LATE_CHECKOUT_POLICY_DISCLOSURE",
    "classify_service_provenance",
    "is_late_checkout_service",
    "count_existing_late_checkout_rooms",
    "evaluate_late_checkout_availability",
    "calculate_service_line_price",
    "invalidate_service_catalog_cache",
    "load_service_catalog_from_mysql",
    "ServiceRecommender",
]
