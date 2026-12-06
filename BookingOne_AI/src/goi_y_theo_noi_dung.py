"""
Module gợi ý phòng khách sạn theo nội dung (Content-Based Recommendation) cho BookingOne.

Chức năng chính:
1. Kết nối và đọc dữ liệu thực từ MySQL `QL_DatPhongKhachSan`:
   `KHACHSAN`, `TINH_THANH`, `LOAI_PHONG`, `GIA_PHONG`, `TIENNGHI`,
   `KHACHSAN_TIENNGHI`, `LOAI_PHONG_TIENNGHI`, `PHONG_TON`.
2. Lọc ứng viên theo điều kiện bắt buộc (Hard Constraints):
   - Khách sạn và loại phòng đang hoạt động (`Trang_Thai = 'active'`).
   - Có giá phòng hợp lệ (`> 0`).
   - Có thông tin sức chứa hợp lệ và đủ cho `(so_nguoi_lon, so_tre_em)` theo `so_phong`.
   - Đủ tồn phòng trong TẤT CẢ các đêm từ `ngay_nhan` đến trước `ngay_tra` (`Dung_Ban = 0`,
     `So_Phong_Con_Trong >= so_phong`, không thiếu ngày trong `PHONG_TON`).
   - Đáp ứng toàn bộ các tiện nghi bắt buộc (`tien_nghi_bat_buoc`).
3. Xây dựng vector đặc trưng (giá so với ngân sách, sức chứa, diện tích, hạng sao,
   điểm đánh giá, vector multi-hot tiện nghi) và tính **Cosine Similarity** bằng
   `sklearn.metrics.pairwise.cosine_similarity`.
4. Trả về danh sách loại phòng xếp hạng giảm dần theo `diem_tuong_dong`, kèm
   `ma_khach_san`, `ma_loai_phong`, `gia_thuc_te_vnd`, `diem_tuong_dong` và `ly_do_goi_y`.
5. Thiết kế độc lập, dễ tái sử dụng cho Hybrid Recommendation và Flask API.
"""

from __future__ import annotations

import json
import math
import os
import subprocess
import threading
import time
import unicodedata
from datetime import datetime, timedelta, timezone, tzinfo
from typing import Any, Dict, Iterable, List, Optional, Sequence, Set, Tuple
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

BUSINESS_TZ_NAME = "Asia/Ho_Chi_Minh"
BUSINESS_TZ_OFFSET = "+07:00"


def get_business_tz() -> tzinfo:
    """Trả về múi giờ nghiệp vụ chuẩn Việt Nam (Asia/Ho_Chi_Minh / UTC+07:00)."""
    tz_name = os.getenv("BOOKINGONE_TIMEZONE", BUSINESS_TZ_NAME).strip() or BUSINESS_TZ_NAME
    try:
        return ZoneInfo(tz_name)
    except (ZoneInfoNotFoundError, KeyError, ValueError):
        return timezone(timedelta(hours=7))


def get_business_now() -> datetime:
    """Trả về thời điểm hiện tại có nhận biết múi giờ (+07:00, Asia/Ho_Chi_Minh)."""
    return datetime.now(get_business_tz())


def get_business_today_ymd() -> str:
    """Trả về ngày hiện tại YYYY-MM-DD theo múi giờ nghiệp vụ Asia/Ho_Chi_Minh (+07:00)."""
    return get_business_now().strftime("%Y-%m-%d")

import numpy as np
from sklearn.metrics.pairwise import cosine_similarity

_DB_ENV_SOURCE: str = "process_env"


def _parse_env_file(env_path: str) -> Dict[str, str]:
    parsed: Dict[str, str] = {}
    if not env_path or not os.path.isfile(env_path):
        return parsed
    try:
        with open(env_path, "r", encoding="utf-8-sig") as f:
            for raw in f:
                line = raw.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                k, v = line.split("=", 1)
                k = k.strip()
                v = v.strip().strip('"').strip("'")
                if k:
                    parsed[k] = v
    except OSError:
        pass
    return parsed


def _load_bookingone_env() -> None:
    """
    Nạp biến môi trường kết nối CSDL cho AI (ưu tiên tài khoản chỉ đọc `AI_DB_USER`/`AI_DB_PASS`):
    1. Biến môi trường tiến trình đã đặt sẵn (không bị ghi đè).
    2. File bảo mật ngoài webroot `storage_secure_config/db_runtime.local.env` (hoặc `BOOKINGONE_DB_ENV_FILE`).
    3. Fallback an toàn sang `booking_khach_san/.env`.
    """
    global _DB_ENV_SOURCE
    project_root = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
    override_path = os.getenv("BOOKINGONE_DB_ENV_FILE", "").strip()
    secure_path = override_path or os.path.join(project_root, "storage_secure_config", "db_runtime.local.env")
    fallback_path = os.path.join(project_root, "booking_khach_san", ".env")

    had_explicit_user = bool(os.getenv("AI_DB_USER", "").strip() or os.getenv("DB_USER", "").strip())

    # 1. File bảo mật ngoài webroot (ưu tiên AI_DB_* và DB_HOST/DB_NAME)
    secure_vars = _parse_env_file(secure_path)
    if secure_vars:
        ai_keys = ("AI_DB_HOST", "AI_DB_NAME", "AI_DB_USER", "AI_DB_PASS", "DB_HOST", "DB_NAME")
        loaded_ai = False
        for k in ai_keys:
            if k in secure_vars and k not in os.environ:
                os.environ[k] = secure_vars[k]
                if k == "AI_DB_USER" and secure_vars[k]:
                    loaded_ai = True
        # Chỉ fallback DB_USER/DB_PASS từ file ngoài webroot nếu AI_DB_USER không được khai báo
        if not os.getenv("AI_DB_USER", "").strip():
            for k in ("DB_USER", "DB_PASS"):
                if k in secure_vars and k not in os.environ:
                    os.environ[k] = secure_vars[k]
        if not had_explicit_user and (loaded_ai or secure_vars.get("DB_USER")):
            _DB_ENV_SOURCE = "secure_outside_webroot"

    # 2. Fallback an toàn sang booking_khach_san/.env (nếu chưa có AI_DB_USER và DB_USER)
    if not os.getenv("AI_DB_USER", "").strip() and not os.getenv("DB_USER", "").strip():
        fallback_vars = _parse_env_file(fallback_path)
        for k in ("AI_DB_HOST", "AI_DB_NAME", "AI_DB_USER", "AI_DB_PASS", "DB_HOST", "DB_NAME", "DB_USER", "DB_PASS"):
            if k in fallback_vars and k not in os.environ:
                os.environ[k] = fallback_vars[k]
        if fallback_vars.get("AI_DB_USER") or fallback_vars.get("DB_USER"):
            _DB_ENV_SOURCE = "webroot_env_fallback"


_load_bookingone_env()

DEFAULT_PHP_CLI = r"C:\xampp\php\php.exe"


def _resolve_db_config(
    host: Optional[str] = None,
    database: Optional[str] = None,
    user: Optional[str] = None,
    password: Optional[str] = None,
) -> Tuple[str, str, str, str]:
    """
    Đọc cấu hình MySQL cho BookingOne_AI (chỉ đọc):
    - Ưu tiên tham số truyền vào, sau đó `AI_DB_USER`/`AI_DB_PASS` (tài khoản chỉ đọc `bookingone_ai_ro`),
      và chỉ fallback sang `DB_USER`/`DB_PASS` khi `AI_DB_USER` chưa được cấu hình.
    """
    resolved_host = (
        host
        if host is not None
        else (os.getenv("AI_DB_HOST", "").strip() or os.getenv("DB_HOST", "").strip() or "127.0.0.1")
    )
    resolved_db = (
        database
        if database is not None
        else (os.getenv("AI_DB_NAME", "").strip() or os.getenv("DB_NAME", "").strip() or "ql_datphongkhachsan")
    )
    ai_user = os.getenv("AI_DB_USER", "").strip()
    if user is not None:
        resolved_user = user
        if password is not None:
            resolved_pass = password
        elif ai_user and user == ai_user:
            resolved_pass = os.getenv("AI_DB_PASS", "")
        else:
            resolved_pass = os.getenv("DB_PASS", "")
    elif ai_user:
        resolved_user = ai_user
        resolved_pass = password if password is not None else os.getenv("AI_DB_PASS", "")
    else:
        resolved_user = os.getenv("DB_USER", "").strip() or "bookingone_ai_ro"
        resolved_pass = password if password is not None else os.getenv("DB_PASS", "")
    return (resolved_host, resolved_db, resolved_user, resolved_pass)


DEFAULT_DB_HOST, DEFAULT_DB_NAME, DEFAULT_DB_USER, DEFAULT_DB_PASS = _resolve_db_config()


def get_db_runtime_identity() -> Dict[str, Any]:
    """Trả về siêu dữ liệu kết nối DB đã che mật khẩu (không bao giờ trả mật khẩu)."""
    db_host, db_name, db_user, db_pass = _resolve_db_config()
    return {
        "db_host": db_host,
        "db_name": db_name,
        "db_user": db_user,
        "password_configured": bool(db_pass),
        "env_source": _DB_ENV_SOURCE,
    }


def _parse_date(date_str: Optional[str]) -> Optional[datetime]:
    """Chuyển chuỗi YYYY-MM-DD thành đối tượng datetime."""
    if not date_str or not isinstance(date_str, str):
        return None
    text = date_str.strip()
    if not text:
        return None
    try:
        return datetime.strptime(text, "%Y-%m-%d")
    except ValueError:
        return None


def _enumerate_stay_nights(ngay_nhan: Optional[str], ngay_tra: Optional[str]) -> Tuple[List[str], Optional[str]]:
    """
    Liệt kê danh sách các đêm lưu trú [ngay_nhan, ngay_tra).
    Trả về (danh_sach_ngay, thong_bao_loi).
    """
    if (ngay_nhan is None or str(ngay_nhan).strip() == "") and (ngay_tra is None or str(ngay_tra).strip() == ""):
        return [], None

    d_in = _parse_date(ngay_nhan)
    d_out = _parse_date(ngay_tra)
    if d_in is None or d_out is None:
        return [], "Định dạng ngày nhận/trả phòng không hợp lệ (yêu cầu YYYY-MM-DD)."
    if d_out <= d_in:
        return [], "Ngày trả phòng phải sau ngày nhận phòng ít nhất 1 đêm."
    if (d_out - d_in).days > 365:
        return [], "Số đêm lưu trú vượt quá giới hạn tối đa 365 đêm cho một đơn đặt phòng."

    nights: List[str] = []
    cur = d_in
    while cur < d_out:
        nights.append(cur.strftime("%Y-%m-%d"))
        cur += timedelta(days=1)
    return nights, None


def _to_float_or_none(val: Any) -> Optional[float]:
    if val is None or isinstance(val, bool):
        return None
    try:
        f = float(val)
        if math.isnan(f) or math.isinf(f):
            return None
        return f
    except (TypeError, ValueError):
        return None


def _to_int_or_none(val: Any) -> Optional[int]:
    if val is None or isinstance(val, bool):
        return None
    try:
        return int(float(val))
    except (TypeError, ValueError):
        return None


def _normalize_text(text: Any) -> str:
    if text is None:
        return ""
    value = unicodedata.normalize("NFD", str(text).strip().lower())
    value = "".join(ch for ch in value if unicodedata.category(ch) != "Mn")
    return value.replace("đ", "d")


SQL_ACTIVE_LATE_CHECKOUT_BOOKINGS = """
    SELECT dpp.Ma_Loai_Phong,
           DATE_FORMAT(dp.Ngay_Tra_Phong, '%Y-%m-%d') AS Checkout_Date,
           dp.Ma_Dat_Phong,
           dp.Trang_Thai_Dat_Phong,
           GREATEST(1, COALESCE(dpp.So_Luong_Phong, 1)) AS So_Luong_Phong,
           CASE
               WHEN EXISTS (
                   SELECT 1
                   FROM   DATPHONG_DICHVU dpdv
                   LEFT JOIN DICHVU dv ON dv.Ma_Dich_Vu = dpdv.Ma_Dich_Vu
                   WHERE  dpdv.Ma_Dat_Phong = dp.Ma_Dat_Phong
                     AND  (
                         dpdv.Ma_Dich_Vu = 96
                         OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%trả phòng muộn%'
                         OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%tra phong muon%'
                         OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%late check%'
                     )
               ) THEN 1 ELSE 0
           END AS Has_Explicit_96,
           CASE
               WHEN EXISTS (
                   SELECT 1
                   FROM   LOAI_PHONG_DICHVU lpdv
                   LEFT JOIN DICHVU dv ON dv.Ma_Dich_Vu = lpdv.Ma_Dich_Vu
                   WHERE  lpdv.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                     AND  lpdv.Bao_Gom_Trong_Gia_Phong = 1
                     AND  lpdv.Trang_Thai = 'active'
                     AND  (
                         lpdv.Ma_Dich_Vu = 96
                         OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%trả phòng muộn%'
                         OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%tra phong muon%'
                         OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%late check%'
                     )
               ) THEN 1 ELSE 0
           END AS Has_Suite_Included_96
    FROM   DATPHONG dp
    JOIN   DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong
    WHERE  dp.Trang_Thai_Dat_Phong NOT IN ('da_huy', 'da_tra_phong')
      AND  (
          EXISTS (
              SELECT 1
              FROM   DATPHONG_DICHVU dpdv
              LEFT JOIN DICHVU dv ON dv.Ma_Dich_Vu = dpdv.Ma_Dich_Vu
              WHERE  dpdv.Ma_Dat_Phong = dp.Ma_Dat_Phong
                AND  (
                    dpdv.Ma_Dich_Vu = 96
                    OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%trả phòng muộn%'
                    OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%tra phong muon%'
                    OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%late check%'
                )
          )
          OR EXISTS (
              SELECT 1
              FROM   LOAI_PHONG_DICHVU lpdv
              LEFT JOIN DICHVU dv ON dv.Ma_Dich_Vu = lpdv.Ma_Dich_Vu
              WHERE  lpdv.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                AND  lpdv.Bao_Gom_Trong_Gia_Phong = 1
                AND  lpdv.Trang_Thai = 'active'
                AND  (
                    lpdv.Ma_Dich_Vu = 96
                    OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%trả phòng muộn%'
                    OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%tra phong muon%'
                    OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%late check%'
                )
          )
      )
    ORDER  BY dpp.Ma_Loai_Phong ASC, dp.Ngay_Tra_Phong ASC, dp.Ma_Dat_Phong ASC
"""


def compute_effective_raw_available(inv_row: Dict[str, Any]) -> Tuple[int, int]:
    """
    Tính tồn thô hợp lệ theo bất biến phổ quát (Universal Invariant, BC165 — đồng bộ 100% PHP `inventory-functions.php`):
    - Khi `Tong_So_Phong` và `So_Phong_Da_Dat` có mặt:
      `raw_unstopped = max(0, min(So_Phong_Con_Trong, Tong_So_Phong - So_Phong_Da_Dat - COALESCE(So_Phong_Bao_Tri, 0)))`
    - Khi fixture tối giản chỉ cung cấp `So_Phong_Con_Trong`: `raw_unstopped = max(0, So_Phong_Con_Trong)` (hoặc `-1` nếu NULL).
    Trả về `(raw_unstopped, dung_ban)`. Khi `dung_ban == 1`, tồn khả dụng thực tế luôn là `0`.
    """
    raw_con_trong = _to_int_or_none(inv_row.get("So_Phong_Con_Trong"))
    dung_ban = 1 if (_to_int_or_none(inv_row.get("Dung_Ban")) or 0) == 1 else 0
    if raw_con_trong is None:
        return -1, dung_ban
    con_trong = max(0, raw_con_trong)
    tong = _to_int_or_none(inv_row.get("Tong_So_Phong"))
    da_dat = _to_int_or_none(inv_row.get("So_Phong_Da_Dat"))
    if tong is not None and da_dat is not None:
        bao_tri = max(0, _to_int_or_none(inv_row.get("So_Phong_Bao_Tri")) or 0)
        raw_unstopped = max(0, min(con_trong, max(0, tong) - max(0, da_dat) - bao_tri))
    else:
        raw_unstopped = con_trong
    return raw_unstopped, dung_ban


def count_active_late_checkout_rooms(
    room_type_id: Optional[int],
    target_date: Optional[str],
    active_late_checkout_bookings: Optional[Iterable[Dict[str, Any]]] = None,
    late_checkout_usage_map: Optional[Dict[Any, Any]] = None,
    exclude_booking_id: int = 0,
) -> Tuple[int, List[int], int, int]:
    """
    Đếm `L(R, D, exclude_booking_id)` — tổng số phòng từ các đơn đặt phòng còn hiệu lực
    (`Trang_Thai_Dat_Phong NOT IN ('da_huy', 'da_tra_phong')`, loại trừ `exclude_booking_id`)
    đang giữ dịch vụ Trả phòng muộn 15:00 (`#96`) với `Ngay_Tra_Phong = target_date` trên `Ma_Loai_Phong = room_type_id`
    (bao gồm cả `DATPHONG_DICHVU` tường minh lẫn Suite `LOAI_PHONG_DICHVU`, khử trùng theo `(Ma_Dat_Phong, Ma_Loai_Phong)`).

    Dùng chung cho cả Chiều 1 (`goi_y_dich_vu.py`) và Chiều 2 (`goi_y_theo_noi_dung.py`) để bảo đảm
    đồng bộ tuyệt đối 100% giữa PHP và Flask AI.
    Trả về `(total_existing_rooms, holding_booking_ids, explicit_rooms, suite_included_rooms)`.
    """
    rid = _to_int_or_none(room_type_id)
    co_clean = str(target_date or "").strip()
    excl = max(0, _to_int_or_none(exclude_booking_id) or 0)
    if rid is None or rid <= 0 or not co_clean:
        return 0, [], 0, 0

    if active_late_checkout_bookings is not None:
        total_rooms = 0
        explicit_rooms = 0
        suite_rooms = 0
        holding_ids: List[int] = []
        seen_booking_room: Set[Tuple[int, int]] = set()

        for row in active_late_checkout_bookings:
            row_lp = _to_int_or_none(row.get("Ma_Loai_Phong", row.get("room_type_id")))
            row_co = str(row.get("Checkout_Date") or row.get("Ngay_Tra_Phong") or row.get("checkout_date") or "").strip()[:10]
            if row_lp != rid or row_co != co_clean:
                continue

            status_norm = _normalize_text(row.get("Trang_Thai_Dat_Phong", row.get("status", "")))
            if status_norm in ("da_huy", "da_tra_phong"):
                continue

            bk_id = _to_int_or_none(row.get("Ma_Dat_Phong", row.get("booking_id"))) or 0
            if excl > 0 and bk_id == excl:
                continue

            if bk_id > 0:
                dedup_key = (bk_id, row_lp)
                if dedup_key in seen_booking_room:
                    continue
                seen_booking_room.add(dedup_key)

            rooms_held = max(1, _to_int_or_none(row.get("So_Luong_Phong", row.get("rooms", 1))) or 1)
            total_rooms += rooms_held
            if bk_id > 0:
                holding_ids.append(bk_id)

            has_explicit = bool(int(row.get("Has_Explicit_96") or 0))
            has_suite = bool(int(row.get("Has_Suite_Included_96") or 0))
            if has_explicit:
                explicit_rooms += rooms_held
            if has_suite and not has_explicit:
                suite_rooms += rooms_held

        return total_rooms, sorted(holding_ids), explicit_rooms, suite_rooms

    if late_checkout_usage_map is not None:
        if (rid, co_clean) in late_checkout_usage_map:
            cnt = max(0, _to_int_or_none(late_checkout_usage_map[(rid, co_clean)]) or 0)
            return cnt, [], cnt, 0
        by_date = late_checkout_usage_map.get(rid)
        if isinstance(by_date, dict) and co_clean in by_date:
            cnt = max(0, _to_int_or_none(by_date[co_clean]) or 0)
            return cnt, [], cnt, 0

    return 0, [], 0, 0


DEFAULT_AI_CATALOG_TTL_SEC: float = 20.0
DEFAULT_AI_CATALOG_SWR_SEC: float = 60.0
_CATALOG_CACHE_LOCK = threading.Lock()
_CATALOG_CACHE: Dict[Tuple[str, str, str], Tuple[float, Dict[str, Any]]] = {}
_CATALOG_INFLIGHT: Dict[Tuple[str, str, str], Dict[str, Any]] = {}
_CATALOG_CACHE_EPOCH: int = 0


def get_catalog_cache_ttl_sec() -> float:
    """
    Trả về thời gian sống (TTL, giây) của bộ đệm danh mục chỉ đọc trong bộ nhớ.
    Cấu hình qua biến môi trường `BOOKINGONE_AI_CATALOG_TTL_SEC` (mặc định 20 giây; `0` để tắt bộ đệm).
    """
    raw = os.getenv("BOOKINGONE_AI_CATALOG_TTL_SEC", "").strip()
    if raw == "":
        return DEFAULT_AI_CATALOG_TTL_SEC
    try:
        val = float(raw)
        if math.isnan(val) or math.isinf(val):
            return DEFAULT_AI_CATALOG_TTL_SEC
        return max(0.0, val)
    except ValueError:
        return DEFAULT_AI_CATALOG_TTL_SEC


def get_catalog_cache_swr_sec() -> float:
    """
    Trả về cửa sổ Stale-While-Revalidate (giây) để phục vụ nhanh trong khi 1 luồng nền làm mới danh mục.
    Cấu hình qua `BOOKINGONE_AI_CATALOG_SWR_SEC` (mặc định 60 giây; `0` để tắt SWR).
    """
    raw = os.getenv("BOOKINGONE_AI_CATALOG_SWR_SEC", "").strip()
    if raw == "":
        return DEFAULT_AI_CATALOG_SWR_SEC
    try:
        val = float(raw)
        if math.isnan(val) or math.isinf(val):
            return DEFAULT_AI_CATALOG_SWR_SEC
        return max(0.0, val)
    except ValueError:
        return DEFAULT_AI_CATALOG_SWR_SEC


def invalidate_bookingone_catalog_cache() -> None:
    """Xóa ngay bộ đệm danh mục phòng trong bộ nhớ & tăng epoch để hủy tái sử dụng fetch cũ (an toàn đa luồng)."""
    global _CATALOG_CACHE_EPOCH
    with _CATALOG_CACHE_LOCK:
        _CATALOG_CACHE_EPOCH += 1
        _CATALOG_CACHE.clear()


def ping_mysql_health(
    host: Optional[str] = None,
    database: Optional[str] = None,
    user: Optional[str] = None,
    password: Optional[str] = None,
) -> Dict[str, Any]:
    """
    Kiểm tra kết nối MySQL siêu nhẹ (`SELECT 1`) phục vụ `/api/health` mà KHÔNG nạp toàn bộ danh mục 28k dòng.
    """
    db_host, db_name, db_user, db_pass = _resolve_db_config(host, database, user, password)
    try:
        import pymysql  # type: ignore

        conn = pymysql.connect(
            host=db_host,
            user=db_user,
            password=db_pass,
            database=db_name,
            charset="utf8mb4",
            cursorclass=pymysql.cursors.DictCursor,
            connect_timeout=2,
            read_timeout=3,
        )
        with conn:
            with conn.cursor() as cur:
                cur.execute(f"SET time_zone = '{BUSINESS_TZ_OFFSET}'")
                cur.execute(
                    "SELECT 1 AS ok, DATABASE() AS db_name, @@session.time_zone AS session_tz, "
                    "DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s') AS mysql_now, "
                    "DATE_FORMAT(CURDATE(), '%Y-%m-%d') AS mysql_curdate"
                )
                row = cur.fetchone() or {}
        return {
            "ok": bool(row.get("ok") == 1),
            "database_name": row.get("db_name") or db_name,
            "mysql_session_tz": row.get("session_tz") or BUSINESS_TZ_OFFSET,
            "mysql_now": row.get("mysql_now"),
            "mysql_curdate": row.get("mysql_curdate"),
        }
    except ImportError:
        pass

    php_bin = DEFAULT_PHP_CLI if os.path.exists(DEFAULT_PHP_CLI) else "php"
    php_script = (
        "$dbPass = getenv('AI_DB_PASS'); "
        "if ($dbPass === false || $dbPass === '') { $dbPass = getenv('MYSQL_PWD'); } "
        "if ($dbPass === false) { $dbPass = ''; } "
        "$pdo = new PDO('mysql:host=' . $argv[1] . ';dbname=' . $argv[2] . ';charset=utf8mb4', $argv[3], $dbPass, "
        "[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2]);"
        "$pdo->exec(\"SET time_zone = '+07:00'\");"
        "$r = $pdo->query(\"SELECT 1 AS ok, DATABASE() AS db_name, @@session.time_zone AS session_tz, "
        "DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s') AS mysql_now, DATE_FORMAT(CURDATE(), '%Y-%m-%d') AS mysql_curdate\")->fetch(PDO::FETCH_ASSOC);"
        "echo json_encode($r ?: [], JSON_UNESCAPED_UNICODE);"
    )
    bridge_env = os.environ.copy()
    bridge_env["AI_DB_PASS"] = db_pass
    bridge_env["MYSQL_PWD"] = db_pass
    proc = subprocess.run(
        [php_bin, "-r", php_script, db_host, db_name, db_user],
        capture_output=True,
        text=True,
        encoding="utf-8",
        env=bridge_env,
        timeout=5,
        check=True,
    )
    row = json.loads(proc.stdout or "{}")
    return {
        "ok": bool(int(row.get("ok") or 0) == 1),
        "database_name": row.get("db_name") or db_name,
        "mysql_session_tz": row.get("session_tz") or BUSINESS_TZ_OFFSET,
        "mysql_now": row.get("mysql_now"),
        "mysql_curdate": row.get("mysql_curdate"),
    }


def _fetch_bookingone_catalog_from_mysql(
    db_host: str,
    db_name: str,
    db_user: str,
    db_pass: str,
) -> Dict[str, Any]:
    """Thực thi truy vấn SELECT trực tiếp đọc danh mục phòng/giá/tồn kho từ MySQL."""

    sql_rooms = """
        SELECT
            lp.Ma_Loai_Phong,
            lp.Ma_Khach_San,
            lp.Ten_Loai_Phong,
            lp.Dien_Tich_M2,
            lp.So_Nguoi_Lon_Toi_Da,
            lp.So_Tre_Em_Toi_Da,
            lp.Loai_Giuong,
            lp.So_Luong_Phong,
            lp.Trang_Thai AS LP_Trang_Thai,
            k.Ten_Khach_San,
            k.Ma_Tinh_Thanh,
            tt.Ten_Tinh_Thanh,
            k.Loai_Hinh,
            k.So_Sao,
            k.Diem_Danh_Gia,
            k.So_Luong_Danh_Gia,
            k.Vi_Do,
            k.Kinh_Do,
            __GEO_ACC_EXPR__
            k.Trang_Thai AS KS_Trang_Thai,
            COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
            CASE
                WHEN k.Trang_Thai = 'active'
                 AND COALESCE(cs.Loai_Chinh_Sach_Thanh_Toan, 'unverified') <> 'unverified'
                 AND COALESCE(cs.Trang_Thai_Xac_Minh_Chinh_Sach, 'chua_xac_minh') = 'da_xac_minh'
                 AND (
                     (
                         COALESCE(dt.Trang_Thai, '') = 'active'
                         AND COALESCE(dt.Trang_Thai_Xac_Minh, '') = 'da_xac_minh'
                         AND COALESCE(dt.Duoc_Phep_Nhan_Booking, 0) = 1
                         AND (dt.Hieu_Luc_Tu IS NULL OR dt.Hieu_Luc_Tu <= CURDATE())
                         AND (dt.Hieu_Luc_Den IS NULL OR dt.Hieu_Luc_Den >= CURDATE())
                     )
                     OR COALESCE(k.An_Danh_Muc_Chinh, 0) = 1
                 )
                 AND (cs.Loai_Chinh_Sach_Thanh_Toan <> 'deposit_percent' OR (cs.Ty_Le_Coc IS NOT NULL AND cs.Ty_Le_Coc > 0 AND cs.Ty_Le_Coc < 100))
                 AND (cs.Loai_Chinh_Sach_Thanh_Toan <> 'deposit_fixed' OR (cs.So_Tien_Coc_Co_Dinh IS NOT NULL AND cs.So_Tien_Coc_Co_Dinh > 0))
                THEN 1 ELSE 0
            END AS Deposit_Policy_Verified,
            (
                SELECT COUNT(*)
                FROM   DANHGIA dg
                LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
                WHERE  dg.Ma_Khach_San = k.Ma_Khach_San
                  AND  dg.Trang_Thai = 'active'
                  AND  (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
            ) AS Verified_Review_Count,
            (
                SELECT ROUND(AVG(dg.So_Diem), 2)
                FROM   DANHGIA dg
                LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
                WHERE  dg.Ma_Khach_San = k.Ma_Khach_San
                  AND  dg.Trang_Thai = 'active'
                  AND  (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
            ) AS Verified_Review_Avg_5,
            (
                SELECT MAX(dg.So_Diem)
                FROM   DANHGIA dg
                LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
                WHERE  dg.Ma_Khach_San = k.Ma_Khach_San
                  AND  dg.Trang_Thai = 'active'
                  AND  (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
            ) AS Verified_Review_Max_Score,
            __THANG_DIEM_EXPR__
            (
                SELECT COALESCE(
                    CASE
                        WHEN gp.Gia_Khuyen_Mai IS NOT NULL
                         AND gp.Gia_Khuyen_Mai > 0
                         AND gp.Gia_Khuyen_Mai < gp.Gia_Moi_Dem
                        THEN gp.Gia_Khuyen_Mai
                        ELSE NULL
                    END,
                    gp.Gia_Moi_Dem
                )
                FROM   GIA_PHONG gp
                WHERE  gp.Ma_Loai_Phong = lp.Ma_Loai_Phong
                  AND  gp.Trang_Thai = 'active'
                  AND  gp.Gia_Moi_Dem > 0
                  AND  (COALESCE(k.An_Danh_Muc_Chinh, 0) = 1 OR COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed')
                ORDER  BY gp.Ngay_Ap_Dung DESC
                LIMIT  1
            ) AS Gia_Hien_Tai
        FROM LOAI_PHONG lp
        JOIN KHACHSAN k    ON k.Ma_Khach_San   = lp.Ma_Khach_San
        JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac   = k.Ma_Doi_Tac
        LEFT JOIN CHINHSACH_KHACHSAN cs ON cs.Ma_Khach_San = k.Ma_Khach_San
        ORDER BY lp.Ma_Loai_Phong ASC
    """
    sql_amenities = """
        SELECT Ma_Tien_Nghi, Ten_Tien_Nghi, Loai_Tien_Nghi, Trang_Thai
        FROM   TIENNGHI
        WHERE  Trang_Thai = 'active'
        ORDER  BY Ma_Tien_Nghi ASC
    """
    sql_hotel_amenities = "SELECT Ma_Khach_San, Ma_Tien_Nghi FROM KHACHSAN_TIENNGHI"
    sql_room_amenities = "SELECT Ma_Loai_Phong, Ma_Tien_Nghi FROM LOAI_PHONG_TIENNGHI"
    sql_inventory = """
        SELECT pt.Ma_Loai_Phong, pt.Ngay_Luu_Tru, pt.Tong_So_Phong, pt.So_Phong_Da_Dat,
               COALESCE(pt.So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
               pt.So_Phong_Con_Trong, pt.Dung_Ban
        FROM   PHONG_TON pt
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong
        JOIN   KHACHSAN k    ON k.Ma_Khach_San   = lp.Ma_Khach_San
        WHERE  (COALESCE(k.An_Danh_Muc_Chinh, 0) = 1 OR COALESCE(pt.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed')
        ORDER  BY pt.Ma_Loai_Phong ASC, pt.Ngay_Luu_Tru ASC
    """
    sql_room_prices = """
        SELECT gp.Ma_Loai_Phong, gp.Ngay_Ap_Dung, gp.Gia_Moi_Dem, gp.Gia_Khuyen_Mai
        FROM   GIA_PHONG gp
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
        JOIN   KHACHSAN k    ON k.Ma_Khach_San   = lp.Ma_Khach_San
        WHERE  gp.Trang_Thai = 'active'
          AND  gp.Gia_Moi_Dem > 0
          AND  (COALESCE(k.An_Danh_Muc_Chinh, 0) = 1 OR COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed')
        ORDER  BY gp.Ma_Loai_Phong ASC, gp.Ngay_Ap_Dung ASC
    """

    thang_diem_expr_present = """
            (
                SELECT CASE
                    WHEN COUNT(*) = 0 THEN NULL
                    WHEN MAX(COALESCE(dg.Thang_Diem, 5)) <= 5 THEN '1-5'
                    WHEN MIN(COALESCE(dg.Thang_Diem, 5)) >= 10 THEN '1-10'
                    ELSE 'mixed'
                END
                FROM   DANHGIA dg
                LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
                WHERE  dg.Ma_Khach_San = k.Ma_Khach_San
                  AND  dg.Trang_Thai = 'active'
                  AND  (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
            ) AS Verified_Review_Scale,
            (
                SELECT ROUND(AVG(
                    CASE
                        WHEN COALESCE(dg.Thang_Diem, 5) >= 10 THEN dg.So_Diem / 10.0
                        ELSE dg.So_Diem / 5.0
                    END
                ), 4)
                FROM   DANHGIA dg
                LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
                WHERE  dg.Ma_Khach_San = k.Ma_Khach_San
                  AND  dg.Trang_Thai = 'active'
                  AND  (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
            ) AS Verified_Review_Norm_Avg,
    """
    thang_diem_expr_fallback = """
            NULL AS Verified_Review_Scale,
            NULL AS Verified_Review_Norm_Avg,
    """

    sql_check_thang_diem = """
        SELECT COUNT(*) AS cnt
        FROM   INFORMATION_SCHEMA.COLUMNS
        WHERE  TABLE_SCHEMA = DATABASE()
          AND  TABLE_NAME = 'DANHGIA'
          AND  COLUMN_NAME = 'Thang_Diem'
    """
    sql_check_geo_cols = """
        SELECT COUNT(*) AS cnt
        FROM   INFORMATION_SCHEMA.COLUMNS
        WHERE  TABLE_SCHEMA = DATABASE()
          AND  TABLE_NAME = 'KHACHSAN'
          AND  COLUMN_NAME IN ('Toa_Do_Uoc_Luong', 'Muc_Do_Chinh_Xac_Toa_Do')
    """
    geo_acc_expr_present = """
            COALESCE(k.Toa_Do_Uoc_Luong, 0) AS Toa_Do_Uoc_Luong,
            COALESCE(k.Muc_Do_Chinh_Xac_Toa_Do, 'chua_xac_minh') AS Muc_Do_Chinh_Xac_Toa_Do,
    """
    geo_acc_expr_fallback = """
            0 AS Toa_Do_Uoc_Luong,
            'chua_xac_minh' AS Muc_Do_Chinh_Xac_Toa_Do,
    """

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
                cur.execute(
                    "SELECT DATABASE() AS db_name, @@session.time_zone AS session_tz, "
                    "DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s') AS mysql_now, "
                    "DATE_FORMAT(CURDATE(), '%Y-%m-%d') AS mysql_curdate, "
                    "DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s') AS mysql_utc"
                )
                db_row = cur.fetchone() or {}
                live_db_name = db_row.get("db_name")
                mysql_session_tz = db_row.get("session_tz")
                mysql_now = db_row.get("mysql_now")
                mysql_curdate = db_row.get("mysql_curdate")
                mysql_utc = db_row.get("mysql_utc")
                cur.execute(sql_check_thang_diem)
                has_thang_diem = int((cur.fetchone() or {}).get("cnt") or 0) > 0
                cur.execute(sql_check_geo_cols)
                has_geo_cols = int((cur.fetchone() or {}).get("cnt") or 0) >= 2
                sql_rooms_exec = (
                    sql_rooms
                    .replace("__THANG_DIEM_EXPR__", thang_diem_expr_present if has_thang_diem else thang_diem_expr_fallback)
                    .replace("__GEO_ACC_EXPR__", geo_acc_expr_present if has_geo_cols else geo_acc_expr_fallback)
                )
                cur.execute(sql_rooms_exec)
                rooms = list(cur.fetchall())
                cur.execute(sql_amenities)
                amenities = list(cur.fetchall())
                cur.execute(sql_hotel_amenities)
                hotel_am = list(cur.fetchall())
                cur.execute(sql_room_amenities)
                room_am = list(cur.fetchall())
                cur.execute(sql_inventory)
                inventory = list(cur.fetchall())
                cur.execute(sql_room_prices)
                room_prices = list(cur.fetchall())
                cur.execute(SQL_ACTIVE_LATE_CHECKOUT_BOOKINGS)
                active_late_checkout = list(cur.fetchall())
        return {
            "source_type": "mysql",
            "database_name": live_db_name,
            "mysql_session_tz": mysql_session_tz,
            "mysql_now": mysql_now,
            "mysql_curdate": mysql_curdate,
            "mysql_utc": mysql_utc,
            "has_danhgia_thang_diem": has_thang_diem,
            "has_khachsan_geo_accuracy": has_geo_cols,
            "rooms": rooms,
            "amenities": amenities,
            "hotel_amenities": hotel_am,
            "room_amenities": room_am,
            "inventory": inventory,
            "room_prices": room_prices,
            "active_late_checkout_bookings": active_late_checkout,
        }
    except ImportError:
        pass

    sql_rooms_with_td_geo = " ".join(sql_rooms.replace("__THANG_DIEM_EXPR__", thang_diem_expr_present).replace("__GEO_ACC_EXPR__", geo_acc_expr_present).split())
    sql_rooms_no_td_geo = " ".join(sql_rooms.replace("__THANG_DIEM_EXPR__", thang_diem_expr_fallback).replace("__GEO_ACC_EXPR__", geo_acc_expr_present).split())
    sql_rooms_with_td_nogeo = " ".join(sql_rooms.replace("__THANG_DIEM_EXPR__", thang_diem_expr_present).replace("__GEO_ACC_EXPR__", geo_acc_expr_fallback).split())
    sql_rooms_no_td_nogeo = " ".join(sql_rooms.replace("__THANG_DIEM_EXPR__", thang_diem_expr_fallback).replace("__GEO_ACC_EXPR__", geo_acc_expr_fallback).split())
    php_bin = DEFAULT_PHP_CLI if os.path.exists(DEFAULT_PHP_CLI) else "php"
    php_script = (
        "$dbPass = getenv('AI_DB_PASS'); "
        "if ($dbPass === false || $dbPass === '') { $dbPass = getenv('MYSQL_PWD'); } "
        "if ($dbPass === false) { $dbPass = ''; } "
        "$pdo = new PDO('mysql:host=' . $argv[1] . ';dbname=' . $argv[2] . ';charset=utf8mb4', $argv[3], $dbPass, "
        "[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);"
        "$pdo->exec(\"SET time_zone = '+07:00'\");"
        "$meta = $pdo->query(\"SELECT DATABASE() AS db_name, @@session.time_zone AS session_tz, "
        "DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s') AS mysql_now, "
        "DATE_FORMAT(CURDATE(), '%Y-%m-%d') AS mysql_curdate, "
        "DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s') AS mysql_utc\")->fetch(PDO::FETCH_ASSOC);"
        "$hasTd = ((int)$pdo->query(" + json.dumps(" ".join(sql_check_thang_diem.split())) + ")->fetchColumn()) > 0;"
        "$hasGeo = ((int)$pdo->query(" + json.dumps(" ".join(sql_check_geo_cols.split())) + ")->fetchColumn()) >= 2;"
        "$sqlRooms = $hasGeo ? ($hasTd ? " + json.dumps(sql_rooms_with_td_geo) + " : " + json.dumps(sql_rooms_no_td_geo) + ") : ($hasTd ? " + json.dumps(sql_rooms_with_td_nogeo) + " : " + json.dumps(sql_rooms_no_td_nogeo) + ");"
        "$out = ["
        "'source_type' => 'mysql',"
        "'database_name' => $meta['db_name'] ?? null,"
        "'mysql_session_tz' => $meta['session_tz'] ?? null,"
        "'mysql_now' => $meta['mysql_now'] ?? null,"
        "'mysql_curdate' => $meta['mysql_curdate'] ?? null,"
        "'mysql_utc' => $meta['mysql_utc'] ?? null,"
        "'has_danhgia_thang_diem' => $hasTd,"
        "'has_khachsan_geo_accuracy' => $hasGeo,"
        "'rooms' => $pdo->query($sqlRooms)->fetchAll(PDO::FETCH_ASSOC),"
        "'amenities' => $pdo->query(" + json.dumps(" ".join(sql_amenities.split())) + ")->fetchAll(PDO::FETCH_ASSOC),"
        "'hotel_amenities' => $pdo->query(" + json.dumps(sql_hotel_amenities) + ")->fetchAll(PDO::FETCH_ASSOC),"
        "'room_amenities' => $pdo->query(" + json.dumps(sql_room_amenities) + ")->fetchAll(PDO::FETCH_ASSOC),"
        "'inventory' => $pdo->query(" + json.dumps(" ".join(sql_inventory.split())) + ")->fetchAll(PDO::FETCH_ASSOC),"
        "'room_prices' => $pdo->query(" + json.dumps(" ".join(sql_room_prices.split())) + ")->fetchAll(PDO::FETCH_ASSOC),"
        "'active_late_checkout_bookings' => $pdo->query(" + json.dumps(" ".join(SQL_ACTIVE_LATE_CHECKOUT_BOOKINGS.split())) + ")->fetchAll(PDO::FETCH_ASSOC)"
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
            f"MySQL catalog bridge failed (db={db_name}, user={db_user}, exit_code={exc.returncode})"
        ) from None
    return json.loads(proc.stdout)


def _run_catalog_singleflight_fetch(
    cache_key: Tuple[str, str, str],
    db_host: str,
    db_name: str,
    db_user: str,
    db_pass: str,
    inflight: Dict[str, Any],
    ttl_sec: float,
) -> Dict[str, Any]:
    """Chạy đúng 1 truy vấn MySQL cho nhóm request singleflight, cập nhật cache nếu epoch không đổi và đánh thức mọi waiter."""
    start_epoch = int(inflight["epoch"])
    try:
        fresh_data = _fetch_bookingone_catalog_from_mysql(db_host, db_name, db_user, db_pass)
        inflight["result"] = fresh_data
        with _CATALOG_CACHE_LOCK:
            if ttl_sec > 0.0 and _CATALOG_CACHE_EPOCH == start_epoch:
                _CATALOG_CACHE[cache_key] = (time.monotonic(), fresh_data)
            if _CATALOG_INFLIGHT.get(cache_key) is inflight:
                _CATALOG_INFLIGHT.pop(cache_key, None)
        return fresh_data
    except Exception as exc:
        inflight["error"] = exc
        with _CATALOG_CACHE_LOCK:
            if _CATALOG_INFLIGHT.get(cache_key) is inflight:
                _CATALOG_INFLIGHT.pop(cache_key, None)
        raise
    finally:
        inflight["event"].set()


def load_bookingone_catalog_from_mysql(
    host: Optional[str] = None,
    database: Optional[str] = None,
    user: Optional[str] = None,
    password: Optional[str] = None,
    bypass_cache: bool = False,
) -> Dict[str, Any]:
    """
    Đọc dữ liệu thực tế từ MySQL `QL_DatPhongKhachSan` (chỉ đọc SELECT, không thay đổi DB).
    Đồng bộ quy tắc đặt phòng với PHP (`dat-phong.php`, `price-functions.php`, `inventory-functions.php`,
    `deposit-policy-functions.php`): loại bỏ `legacy_seed` đối với khách sạn công khai, kiểm tra
    chính sách đối tác/đặt cọc xác minh, và trả về `database_name` trực tiếp từ `SELECT DATABASE()`.
    [BC173 Performance] Hỗ trợ:
    - Bộ đệm TTL ngắn (`BOOKINGONE_AI_CATALOG_TTL_SEC`, mặc định 20s; `0` để tắt).
    - Per-key Singleflight coalescing (kể cả khi cold-miss hoặc `bypass_cache=True` đồng thời -> chỉ 1 truy vấn DB).
    - Stale-While-Revalidate (`BOOKINGONE_AI_CATALOG_SWR_SEC`, mặc định 60s) tránh tụt hiệu năng khi TTL hết hạn.
    """
    db_host, db_name, db_user, db_pass = _resolve_db_config(host, database, user, password)
    ttl_sec = get_catalog_cache_ttl_sec()
    swr_sec = get_catalog_cache_swr_sec()
    cache_key = (db_host, db_name, db_user)

    waiter_inflight: Optional[Dict[str, Any]] = None
    leader_inflight: Optional[Dict[str, Any]] = None
    bg_refresh_inflight: Optional[Dict[str, Any]] = None
    stale_to_serve: Optional[Dict[str, Any]] = None

    with _CATALOG_CACHE_LOCK:
        now_mono = time.monotonic()
        current_epoch = _CATALOG_CACHE_EPOCH
        entry = _CATALOG_CACHE.get(cache_key)

        if not bypass_cache and ttl_sec > 0.0 and entry is not None:
            age = now_mono - entry[0]
            if age < ttl_sec:
                return entry[1]
            if swr_sec > 0.0 and age < (ttl_sec + swr_sec):
                # Phục vụ dữ liệu vừa hết hạn ngay lập tức và chỉ khởi chạy tối đa 1 luồng nền làm mới
                stale_to_serve = entry[1]
                existing_bg = _CATALOG_INFLIGHT.get(cache_key)
                if existing_bg is None or existing_bg["epoch"] != current_epoch:
                    bg_refresh_inflight = {
                        "event": threading.Event(),
                        "result": None,
                        "error": None,
                        "epoch": current_epoch,
                    }
                    _CATALOG_INFLIGHT[cache_key] = bg_refresh_inflight

        if stale_to_serve is None:
            existing = _CATALOG_INFLIGHT.get(cache_key)
            if existing is not None and existing["epoch"] == current_epoch:
                waiter_inflight = existing
            else:
                leader_inflight = {
                    "event": threading.Event(),
                    "result": None,
                    "error": None,
                    "epoch": current_epoch,
                }
                _CATALOG_INFLIGHT[cache_key] = leader_inflight

    if stale_to_serve is not None:
        if bg_refresh_inflight is not None:
            def _bg_worker(infl: Dict[str, Any]) -> None:
                try:
                    _run_catalog_singleflight_fetch(cache_key, db_host, db_name, db_user, db_pass, infl, ttl_sec)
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
    return _run_catalog_singleflight_fetch(cache_key, db_host, db_name, db_user, db_pass, leader_inflight, ttl_sec)


class ContentBasedRoomRecommender:
    """
    Hệ tư vấn gợi ý loại phòng theo nội dung (Content-Based Filtering + Cosine Similarity).

    Thiết kế độc lập để dễ dàng tích hợp vào:
      - Hybrid Recommendation (kết hợp với Haversine Distance Score hoặc Collaborative Filtering).
      - Flask API (nhận JSON tiêu chí khách hàng và trả về Top-N phòng gợi ý).
    """

    def __init__(
        self,
        catalog_data: Optional[Dict[str, Any]] = None,
        feature_weights: Optional[Dict[str, float]] = None,
    ) -> None:
        self.catalog_data = catalog_data if catalog_data is not None else load_bookingone_catalog_from_mysql()
        self.weights = feature_weights or {
            "price": 1.6,
            "amenity": 1.8,
            "capacity": 1.0,
            "quality": 0.9,
            "area": 0.5,
        }
        self._prepare_catalog_indexes()

    def _prepare_catalog_indexes(self) -> None:
        """Chuẩn hóa dữ liệu danh mục phòng, tiện nghi và tồn kho thành các chỉ mục tra cứu nhanh."""
        self.amenities_by_id: Dict[int, str] = {}
        self.amenity_id_by_name: Dict[str, int] = {}
        for am in self.catalog_data.get("amenities", []):
            am_id = _to_int_or_none(am.get("Ma_Tien_Nghi"))
            am_name = str(am.get("Ten_Tien_Nghi") or "").strip()
            if am_id is not None and am_name:
                self.amenities_by_id[am_id] = am_name
                self.amenity_id_by_name[_normalize_text(am_name)] = am_id

        self.all_amenity_ids: List[int] = sorted(self.amenities_by_id.keys())

        hotel_am_map: Dict[int, Set[int]] = {}
        for row in self.catalog_data.get("hotel_amenities", []):
            ks_id = _to_int_or_none(row.get("Ma_Khach_San"))
            am_id = _to_int_or_none(row.get("Ma_Tien_Nghi"))
            if ks_id is not None and am_id is not None and am_id in self.amenities_by_id:
                hotel_am_map.setdefault(ks_id, set()).add(am_id)

        room_am_map: Dict[int, Set[int]] = {}
        for row in self.catalog_data.get("room_amenities", []):
            lp_id = _to_int_or_none(row.get("Ma_Loai_Phong"))
            am_id = _to_int_or_none(row.get("Ma_Tien_Nghi"))
            if lp_id is not None and am_id is not None and am_id in self.amenities_by_id:
                room_am_map.setdefault(lp_id, set()).add(am_id)

        # Chỉ mục tồn phòng: inventory_map[ma_loai_phong][ngay_luu_tru] = (raw_avail_unstopped, dung_ban)
        self.inventory_map: Dict[int, Dict[str, Tuple[int, int]]] = {}
        for inv in self.catalog_data.get("inventory", []):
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

        # Chỉ mục các đơn đang giữ dịch vụ Trả phòng muộn 15:00 (#96) cho bảo vệ 2 chiều (BC165 Chiều 2)
        self.active_late_checkout_bookings: List[Dict[str, Any]] = [
            dict(row) for row in self.catalog_data.get("active_late_checkout_bookings", [])
            if isinstance(row, dict)
        ]
        self.default_exclude_booking_id: int = max(0, _to_int_or_none(self.catalog_data.get("exclude_booking_id")) or 0)

        # Chỉ mục lịch giá từng đêm từ GIA_PHONG: room_prices_map[lp_id][ngay] = {...}
        self.has_dated_price_schedule = "room_prices" in self.catalog_data
        self.room_prices_map: Dict[int, Dict[str, Dict[str, Any]]] = {}
        for pr in self.catalog_data.get("room_prices", []):
            lp_id = _to_int_or_none(pr.get("Ma_Loai_Phong"))
            ngay = str(pr.get("Ngay_Ap_Dung") or "").strip()
            listed = _to_float_or_none(pr.get("Gia_Moi_Dem"))
            promo = _to_float_or_none(pr.get("Gia_Khuyen_Mai"))
            if lp_id is None or not ngay or listed is None or listed <= 0:
                continue
            has_promo = promo is not None and promo > 0 and promo < listed
            actual = promo if has_promo else listed
            self.room_prices_map.setdefault(lp_id, {})[ngay] = {
                "ngay": ngay,
                "gia_niem_yet": round(listed, 2),
                "gia_khuyen_mai": round(promo, 2) if has_promo else None,
                "co_khuyen_mai": has_promo,
                "gia_thuc_te": round(actual, 2),
            }

        self.rooms: List[Dict[str, Any]] = []
        for r in self.catalog_data.get("rooms", []):
            lp_id = _to_int_or_none(r.get("Ma_Loai_Phong"))
            ks_id = _to_int_or_none(r.get("Ma_Khach_San"))
            if lp_id is None or ks_id is None:
                continue

            hotel_am_ids = set(hotel_am_map.get(ks_id, set()))
            room_am_ids = set(room_am_map.get(lp_id, set()))
            # Hỗ trợ trường hợp dữ liệu truyền vào có sẵn danh sách tien_nghi_ids
            if isinstance(r.get("tien_nghi_ids"), (list, tuple, set)):
                for x in r["tien_nghi_ids"]:
                    xi = _to_int_or_none(x)
                    if xi is not None:
                        room_am_ids.add(xi)

            combined_am_ids = hotel_am_ids | room_am_ids

            room_norm = dict(r)
            room_norm["_ma_loai_phong"] = lp_id
            room_norm["_ma_khach_san"] = ks_id
            room_norm["_gia"] = _to_float_or_none(r.get("Gia_Hien_Tai"))
            room_norm["_dien_tich"] = _to_float_or_none(r.get("Dien_Tich_M2"))
            room_norm["_max_adults"] = _to_int_or_none(r.get("So_Nguoi_Lon_Toi_Da"))
            room_norm["_max_children"] = _to_int_or_none(r.get("So_Tre_Em_Toi_Da"))
            room_norm["_so_sao"] = _to_float_or_none(r.get("So_Sao"))
            room_norm["_diem_danh_gia"] = _to_float_or_none(r.get("Diem_Danh_Gia"))
            room_norm["_catalog_review_count"] = _to_int_or_none(r.get("So_Luong_Danh_Gia")) or 0
            room_norm["_verified_review_count"] = (
                _to_int_or_none(r.get("Verified_Review_Count"))
                if "Verified_Review_Count" in r
                else None
            )
            room_norm["_verified_review_avg_5"] = (
                _to_float_or_none(r.get("Verified_Review_Avg_5"))
                if "Verified_Review_Avg_5" in r
                else None
            )
            room_norm["_verified_review_max_score"] = (
                _to_float_or_none(r.get("Verified_Review_Max_Score"))
                if "Verified_Review_Max_Score" in r
                else None
            )
            room_norm["_verified_review_scale"] = (
                str(r.get("Verified_Review_Scale")).strip()
                if r.get("Verified_Review_Scale") is not None and str(r.get("Verified_Review_Scale")).strip() != ""
                else None
            )
            room_norm["_verified_review_norm_avg"] = (
                _to_float_or_none(r.get("Verified_Review_Norm_Avg"))
                if "Verified_Review_Norm_Avg" in r
                else None
            )
            # Parity với PHP deposit-policy-functions.php: chỉ đánh dấu bookable khi chính sách đã xác minh
            # (giữ mặc định True nếu fixture test in-memory không cung cấp cột này).
            room_norm["_deposit_policy_verified"] = (
                bool(int(r.get("Deposit_Policy_Verified") or 0))
                if "Deposit_Policy_Verified" in r
                else True
            )
            # [BC173 Priority 6 Geo Honesty] Nhận diện tọa độ ước lượng tâm tỉnh/thành (Toa_Do_Uoc_Luong = 1)
            room_norm["_toa_do_uoc_luong"] = bool(int(r.get("Toa_Do_Uoc_Luong") or 0))
            room_norm["_muc_do_chinh_xac_toa_do"] = str(
                r.get("Muc_Do_Chinh_Xac_Toa_Do")
                or ("tinh_thanh" if room_norm["_toa_do_uoc_luong"] else "chua_xac_minh")
            ).strip()
            room_norm["_hotel_amenity_ids"] = hotel_am_ids
            room_norm["_room_amenity_ids"] = room_am_ids
            room_norm["_amenity_ids"] = combined_am_ids
            self.rooms.append(room_norm)

    @staticmethod
    def _normalize_rating_honest(cand: Dict[str, Any]) -> Tuple[float, str, Optional[float], Optional[str]]:
        """
        Chuẩn hóa điểm đánh giá trung thực theo thang đo thực tế (1-5 vs 1-10 vs chưa có đánh giá),
        tuyệt đối không bịa thêm đánh giá hoặc nhân đôi bản ghi DANHGIA.
        Trả về (rating_norm [0..1], rating_scale, display_rating, rating_audit_note).
        """
        raw_rating = cand.get("_diem_danh_gia")
        ver_cnt = cand.get("_verified_review_count")
        ver_avg = cand.get("_verified_review_avg_5")
        ver_max = cand.get("_verified_review_max_score")
        ver_scale = cand.get("_verified_review_scale")
        ver_norm_avg = cand.get("_verified_review_norm_avg")
        cat_cnt = int(cand.get("_catalog_review_count") or 0)

        # BC164 Post-Stay Review Eligibility Guard (đồng bộ 100% với PHP includes/rating-functions.php):
        # Khi đã truy vấn trực tiếp DANHGIA (ver_cnt is not None) và có 0 đánh giá hợp lệ sau lưu trú
        # (`Trang_Thai = 'active'` AND `(Ma_Dat_Phong IS NULL OR Trang_Thai_Dat_Phong = 'da_tra_phong')`),
        # luôn trả về trạng thái `unrated` trung tính 0.75 và bỏ qua mọi bộ đệm KHACHSAN cũ chưa đồng bộ.
        if ver_cnt is not None and ver_cnt == 0:
            if raw_rating is not None and raw_rating > 0:
                return (
                    0.75,
                    "unrated",
                    None,
                    (
                        f"Khách sạn chưa có đánh giá hợp lệ sau lưu trú trong DANHGIA "
                        f"(bộ đệm KHACHSAN {float(raw_rating):.1f} / {cat_cnt} lượt bị bỏ qua; dùng giá trị trung tính 0.75)."
                    ),
                )
            return (
                0.75,
                "unrated",
                None,
                "Khách sạn chưa có đánh giá hợp lệ sau lưu trú trong DANHGIA (dùng giá trị trung tính 0.75 trong vector đặc trưng).",
            )

        if raw_rating is None or raw_rating <= 0:
            if ver_cnt and ver_cnt > 0 and ver_avg is not None and ver_avg > 0:
                if ver_scale == "mixed" and ver_norm_avg is not None:
                    return (
                        min(1.0, max(0.0, float(ver_norm_avg))),
                        "mixed",
                        round(float(ver_norm_avg) * 10.0, 2),
                        "DANHGIA chứa cả đánh giá thang 1-5 và 1-10; chuẩn hóa trung thực về [0..1] không nhân đôi bản ghi gốc.",
                    )
                is_scale_10 = (ver_scale == "1-10") or (ver_avg > 5.0) or (ver_max is not None and ver_max > 5.0)
                denom = 10.0 if is_scale_10 else 5.0
                scale_label = "1-10" if is_scale_10 else "1-5"
                return (
                    min(1.0, max(0.0, float(ver_avg) / denom)),
                    scale_label,
                    round(float(ver_avg), 2),
                    None,
                )
            return (0.75, "unrated", None, "Khách sạn chưa có đánh giá hợp lệ sau lưu trú trong DANHGIA (dùng giá trị trung tính 0.75 trong vector đặc trưng).")

        val = float(raw_rating)
        # Nếu DANHGIA có cột Thang_Diem đã xác định rõ thang đo (1-5 vs 1-10 vs mixed) và số lượng khớp
        if ver_scale == "mixed" and ver_norm_avg is not None and ver_cnt is not None and cat_cnt == ver_cnt:
            return (
                min(1.0, max(0.0, float(ver_norm_avg))),
                "mixed",
                round(float(ver_norm_avg) * 10.0, 2),
                "DANHGIA gồm đánh giá thang 1-5 và 1-10 (chuẩn hóa trung thực theo Thang_Diem).",
            )
        if ver_scale == "1-10" and ver_cnt is not None and cat_cnt == ver_cnt:
            return (min(1.0, max(0.0, val / 10.0)), "1-10", round(val, 2), None)

        # Nhận diện thang 1-5 (ví dụ 4.5..5.0 từ bảng DANHGIA) tránh chia nhầm cho 10
        if val <= 5.0:
            note = None
            if ver_cnt is not None and cat_cnt != ver_cnt:
                note = f"Số lượt đánh giá lưu trong KHACHSAN ({cat_cnt}) chưa khớp {ver_cnt} bản ghi DANHGIA (thang 1-5)."
            return (min(1.0, max(0.0, val / 5.0)), "1-5", round(val, 2), note)

        # Thang 1-10 (lưu trong KHACHSAN.Diem_Danh_Gia)
        note = None
        if ver_cnt is not None and cat_cnt != ver_cnt:
            note = (
                f"Điểm danh mục {val:.1f}/10 ({cat_cnt} lượt lưu trong KHACHSAN) lệch với "
                f"{ver_cnt} bản ghi thực tế trong DANHGIA (thang 1-5); không tự sinh thêm đánh giá."
            )
        return (min(1.0, max(0.0, val / 10.0)), "1-10", round(val, 2), note)

    def _resolve_amenity_tokens(self, tokens: Optional[Any]) -> Tuple[Set[int], List[str]]:
        """
        Chuyển danh sách ID hoặc tên tiện nghi về tập Ma_Tien_Nghi hợp lệ.
        Hỗ trợ list/tuple/set hoặc chuỗi phân tách bởi dấu phẩy.
        Trả về (tap_id_hop_le, danh_sach_token_khong_ton_tai).
        """
        resolved: Set[int] = set()
        unknown: List[str] = []
        if not tokens:
            return resolved, unknown

        if isinstance(tokens, str):
            token_list: Iterable[Any] = [p.strip() for p in tokens.split(",") if p.strip()]
        elif isinstance(tokens, int) and not isinstance(tokens, bool):
            token_list = [tokens]
        else:
            token_list = tokens

        for item in token_list:
            if item is None or isinstance(item, bool):
                continue
            as_int = _to_int_or_none(item)
            if as_int is not None and str(item).strip().lstrip("-").isdigit():
                if as_int in self.amenities_by_id:
                    resolved.add(as_int)
                else:
                    unknown.append(str(item))
                continue

            norm_name = _normalize_text(item)
            if not norm_name:
                continue
            if norm_name in self.amenity_id_by_name:
                resolved.add(self.amenity_id_by_name[norm_name])
            else:
                # Khớp chuỗi con (ví dụ: "wifi" -> "Wifi miễn phí", "hồ bơi" -> "Hồ bơi")
                matched_id = None
                for k_name, k_id in self.amenity_id_by_name.items():
                    if norm_name in k_name or k_name in norm_name:
                        matched_id = k_id
                        break
                if matched_id is not None:
                    resolved.add(matched_id)
                else:
                    unknown.append(str(item))

        return resolved, unknown

    def evaluate_room_availability(
        self,
        ma_loai_phong: int,
        stay_nights: List[str],
        so_phong: int,
        exclude_booking_id: Optional[int] = None,
    ) -> Dict[str, Any]:
        """
        Kiểm tra tồn phòng khả dụng 2 chiều (BC165 Chiều 2A — đồng bộ 100% với PHP `checkRoomAvailability()`):
        - Trên MỌI đêm lưu trú `d` trong `[checkin, checkout)`:
          * `raw_avail(d) = 0 if Dung_Ban == 1 else max(0, min(So_Phong_Con_Trong, Tong - Da_Dat - Bao_Tri))`
          * `lc_reserved(d) = L(ma_loai_phong, d, exclude_booking_id)` (các đơn còn hiệu lực trả phòng muộn 15:00 `#96` ngày `d`,
            gồm cả `DATPHONG_DICHVU` tường minh lẫn Suite `LOAI_PHONG_DICHVU`, khử trùng theo `(Ma_Dat_Phong, Ma_Loai_Phong)`).
          * `effective_avail(d) = 0 if Dung_Ban == 1 else max(0, raw_avail(d) - lc_reserved(d))`
        - Chỉ khả dụng khi TẤT CẢ các đêm đều có bản ghi `PHONG_TON`, `Dung_Ban == 0` và `effective_avail(d) >= so_phong`.
        - Mã lý do đồng bộ PHP: `'ok' | 'missing_data' | 'stop_sell' | 'out_of_stock' | 'insufficient_rooms' | 'late_checkout_turnover_reserved'`.
        """
        eff_excl = (
            max(0, _to_int_or_none(exclude_booking_id) or 0)
            if exclude_booking_id is not None
            else self.default_exclude_booking_id
        )
        req_rooms = max(1, int(so_phong or 1))

        if not stay_nights:
            return {
                "available": True,
                "min_available": None,
                "raw_min_available": None,
                "blocking_date": None,
                "dates_checked": 0,
                "missing_dates": [],
                "reason": "ok",
                "late_checkout_reserved_on_blocking_date": 0,
                "late_checkout_by_date": {},
                "late_checkout_holding_booking_ids": [],
                "late_checkout_blocked": False,
                "message": "Không lọc theo ngày lưu trú",
            }

        room_inv = self.inventory_map.get(ma_loai_phong, {})
        if not room_inv:
            return {
                "available": False,
                "min_available": 0,
                "raw_min_available": 0,
                "blocking_date": stay_nights[0],
                "dates_checked": len(stay_nights),
                "missing_dates": list(stay_nights),
                "reason": "missing_data",
                "late_checkout_reserved_on_blocking_date": 0,
                "late_checkout_by_date": {},
                "late_checkout_holding_booking_ids": [],
                "late_checkout_blocked": False,
                "message": "Thiếu dữ liệu tồn phòng trong PHONG_TON",
            }

        min_avail: Optional[int] = None
        raw_min_avail: Optional[int] = None
        blocking_date: Optional[str] = None
        missing_dates: List[str] = []
        late_checkout_by_date: Dict[str, int] = {}
        holding_ids_set: Set[int] = set()
        available = True
        reason = "ok"
        lc_on_blocking = 0
        msg = ""

        for night in stay_nights:
            if night not in room_inv:
                available = False
                min_avail = 0
                raw_min_avail = 0
                missing_dates.append(night)
                if blocking_date is None:
                    blocking_date = night
                    reason = "missing_data"
                    msg = f"Thiếu dữ liệu tồn phòng đêm {night}"
                continue

            raw_unstopped, dung_ban = room_inv[night]
            is_stop_sell = (int(dung_ban) == 1)
            raw_avail = 0 if is_stop_sell else max(0, int(raw_unstopped))
            lc_reserved, lc_ids, _, _ = count_active_late_checkout_rooms(
                room_type_id=ma_loai_phong,
                target_date=night,
                active_late_checkout_bookings=self.active_late_checkout_bookings,
                exclude_booking_id=eff_excl,
            )
            effective_avail = 0 if is_stop_sell else max(0, raw_avail - lc_reserved)

            late_checkout_by_date[night] = lc_reserved
            holding_ids_set.update(lc_ids)
            raw_min_avail = raw_avail if raw_min_avail is None else min(raw_min_avail, raw_avail)
            min_avail = effective_avail if min_avail is None else min(min_avail, effective_avail)

            if is_stop_sell:
                available = False
                if blocking_date is None:
                    blocking_date = night
                    reason = "stop_sell"
                    lc_on_blocking = lc_reserved
                    msg = f"Đêm {night} đang dừng bán (Dung_Ban = 1)"
            elif raw_avail < req_rooms:
                available = False
                if blocking_date is None:
                    blocking_date = night
                    reason = "out_of_stock" if raw_avail == 0 else "insufficient_rooms"
                    lc_on_blocking = lc_reserved
                    msg = f"Đêm {night} chỉ còn {raw_avail} phòng (< {req_rooms})"
            elif effective_avail < req_rooms:
                available = False
                if blocking_date is None:
                    blocking_date = night
                    reason = "late_checkout_turnover_reserved"
                    lc_on_blocking = lc_reserved
                    msg = (
                        f"Đêm {night} có {raw_avail} phòng trống nhưng đã có {lc_reserved} phòng giữ "
                        f"trả phòng muộn 15:00 (#96), chỉ còn {effective_avail} phòng khả dụng cho nhận phòng 14:00 "
                        f"(< {req_rooms})."
                    )

        if min_avail is None:
            min_avail = 0
        if raw_min_avail is None:
            raw_min_avail = 0

        if available:
            max_lc = max(late_checkout_by_date.values(), default=0)
            msg = (
                f"Còn đủ phòng trong tất cả các đêm (khả dụng tối thiểu {min_avail} phòng; "
                f"tồn thô {raw_min_avail}, đã trừ tối đa {max_lc} phòng giữ #96)"
                if max_lc > 0
                else "Còn đủ phòng trong tất cả các đêm"
            )

        return {
            "available": available,
            "min_available": min_avail,
            "raw_min_available": raw_min_avail,
            "blocking_date": blocking_date,
            "dates_checked": len(stay_nights),
            "missing_dates": missing_dates,
            "reason": "ok" if available else reason,
            "late_checkout_reserved_on_blocking_date": lc_on_blocking,
            "late_checkout_by_date": late_checkout_by_date,
            "late_checkout_holding_booking_ids": sorted(holding_ids_set),
            "late_checkout_blocked": (not available and reason == "late_checkout_turnover_reserved"),
            "message": msg,
        }

    def _check_room_inventory(
        self,
        ma_loai_phong: int,
        stay_nights: List[str],
        so_phong: int,
        exclude_booking_id: Optional[int] = None,
    ) -> Tuple[bool, Optional[int], str]:
        """
        Kiểm tra tồn phòng trong TẤT CẢ các đêm lưu trú từ check-in đến trước check-out,
        tích hợp bảo vệ 2 chiều `#96` (trừ số phòng đang giữ trả phòng muộn 15:00 trên mỗi đêm lưu trú).
        Không tự gán tồn phòng mặc định nếu thiếu dữ liệu ngày trong `PHONG_TON`.
        """
        ev = self.evaluate_room_availability(
            ma_loai_phong=ma_loai_phong,
            stay_nights=stay_nights,
            so_phong=so_phong,
            exclude_booking_id=exclude_booking_id,
        )
        return bool(ev["available"]), ev["min_available"], str(ev["message"])

    def _check_room_prices(
        self,
        ma_loai_phong: int,
        stay_nights: List[str],
        so_phong: int,
        fallback_gia: Optional[float],
    ) -> Tuple[bool, float, float, List[Dict[str, Any]], str]:
        """
        Kiểm tra đủ quy tắc giá cho TẤT CẢ các đêm trong [checkin, checkout)
        và tính tổng tiền phòng theo từng đêm × số phòng.
        """
        if not stay_nights:
            if fallback_gia is None or fallback_gia <= 0:
                return False, 0.0, 0.0, [], "Thiếu giá phòng hợp lệ"
            unit_gia = round(float(fallback_gia), 2)
            return True, unit_gia, round(unit_gia * so_phong, 2), [], "OK"

        if not self.has_dated_price_schedule:
            if fallback_gia is None or fallback_gia <= 0:
                return False, 0.0, 0.0, [], "Thiếu giá phòng hợp lệ"
            one_room_total = round(float(fallback_gia) * len(stay_nights), 2)
            room_total = round(one_room_total * so_phong, 2)
            breakdown = [
                {
                    "ngay": n,
                    "gia_niem_yet": round(float(fallback_gia), 2),
                    "gia_khuyen_mai": None,
                    "co_khuyen_mai": False,
                    "gia_thuc_te": round(float(fallback_gia), 2),
                }
                for n in stay_nights
            ]
            return True, round(float(fallback_gia), 2), room_total, breakdown, "OK"

        lp_prices = self.room_prices_map.get(ma_loai_phong, {})
        sorted_eff_dates = sorted(lp_prices.keys())
        one_room_total = 0.0
        breakdown: List[Dict[str, Any]] = []
        for night in stay_nights:
            if night in lp_prices:
                entry = lp_prices[night]
            else:
                # Áp dụng bảng giá có Ngay_Ap_Dung gần nhất <= đêm lưu trú (chỉ khi phòng còn giá hiện tại hợp lệ)
                if fallback_gia is None or fallback_gia <= 0:
                    return False, 0.0, 0.0, [], "Thiếu giá phòng hiện tại hợp lệ"
                eligible = [d for d in sorted_eff_dates if d <= night]
                if not eligible:
                    return False, 0.0, 0.0, [], f"Thiếu bảng giá GIA_PHONG cho đêm {night}"
                entry = lp_prices[eligible[-1]]
            actual = float(entry["gia_thuc_te"])
            if actual <= 0:
                return False, 0.0, 0.0, [], f"Giá phòng đêm {night} không hợp lệ"
            one_room_total = round(one_room_total + actual, 2)
            row_entry = dict(entry)
            row_entry["ngay"] = night
            breakdown.append(row_entry)

        avg_nightly = round(one_room_total / max(1, len(stay_nights)), 2)
        room_total = round(one_room_total * so_phong, 2)
        return True, avg_nightly, room_total, breakdown, "OK"

    def _filter_candidates(
        self,
        stay_nights: List[str],
        so_nguoi_lon: int,
        so_tre_em: int,
        so_phong: int,
        required_amenity_ids: Set[int],
        unknown_required_amenities: List[str],
        tinh_thanh: Optional[str] = None,
        che_do: str = "bookable",
        reference_today: Optional[str] = None,
        exclude_booking_id: Optional[int] = None,
    ) -> Tuple[List[Dict[str, Any]], List[Dict[str, Any]]]:
        """Lọc ứng viên đáp ứng đủ điều kiện hoạt động, giá, sức chứa, tồn phòng và tiện nghi bắt buộc."""
        candidates: List[Dict[str, Any]] = []
        rejected: List[Dict[str, Any]] = []

        if unknown_required_amenities:
            return [], [
                {
                    "ma_loai_phong": None,
                    "ly_do_loai": f"Tiện nghi bắt buộc không tồn tại trong hệ thống: {', '.join(unknown_required_amenities)}",
                }
            ]

        city_filter = _normalize_text(tinh_thanh)

        target_ks_status = "reference" if che_do == "reference" else "active"
        is_live_mysql = (self.catalog_data.get("source_type") == "mysql")
        today_ymd = reference_today.strip() if (reference_today and str(reference_today).strip()) else get_business_today_ymd()

        if che_do != "reference" and is_live_mysql and stay_nights and stay_nights[0] < today_ymd:
            return [], [
                {
                    "ma_loai_phong": None,
                    "ly_do_loai": f"Ngày nhận phòng ({stay_nights[0]}) nằm trong quá khứ (< {today_ymd}); đồng bộ quy tắc dat-phong.php không cho đặt trực tuyến.",
                }
            ]

        for r in self.rooms:
            lp_id = r["_ma_loai_phong"]
            ks_status = _normalize_text(r.get("KS_Trang_Thai") or "active")
            lp_status = _normalize_text(r.get("LP_Trang_Thai") or "active")
            if int(r.get("An_Danh_Muc_Chinh") or 0) == 1:
                rejected.append({"ma_loai_phong": lp_id, "ly_do_loai": "Khách sạn Demo đã ẩn khỏi danh mục công khai"})
                continue
            if ks_status != target_ks_status or lp_status != "active":
                rejected.append({"ma_loai_phong": lp_id, "ly_do_loai": "Khách sạn hoặc loại phòng không thuộc chế độ gợi ý"})
                continue
            if che_do != "reference" and not r.get("_deposit_policy_verified", True):
                rejected.append({
                    "ma_loai_phong": lp_id,
                    "ly_do_loai": "Khách sạn chưa xác minh chính sách đặt cọc/đối tác (đồng bộ dat-phong.php không mở đặt trực tuyến)",
                })
                continue
            if che_do != "reference" and r.get("So_Luong_Phong") is not None:
                slp_val = _to_int_or_none(r.get("So_Luong_Phong"))
                if slp_val is None or slp_val <= 0:
                    rejected.append({
                        "ma_loai_phong": lp_id,
                        "ly_do_loai": "Loại phòng không có số lượng phòng vật lý hợp lệ (So_Luong_Phong <= 0)",
                    })
                    continue

            if city_filter:
                room_city = _normalize_text(r.get("Ten_Tinh_Thanh"))
                if city_filter not in room_city and room_city not in city_filter:
                    rejected.append({"ma_loai_phong": lp_id, "ly_do_loai": "Không thuộc tỉnh/thành phố yêu cầu"})
                    continue

            if che_do == "reference":
                avg_gia, room_total, nightly_breakdown = None, None, []
            else:
                price_ok, avg_gia, room_total, nightly_breakdown, price_msg = self._check_room_prices(
                    lp_id, stay_nights, so_phong, r["_gia"]
                )
                if not price_ok:
                    rejected.append({"ma_loai_phong": lp_id, "ly_do_loai": price_msg})
                    continue

            max_adults = r["_max_adults"]
            max_children = r["_max_children"]
            if max_adults is None or max_adults <= 0 or (max_children is not None and max_children < 0):
                rejected.append({"ma_loai_phong": lp_id, "ly_do_loai": "Thiếu dữ liệu sức chứa hợp lệ"})
                continue

            if max_children is None:
                # Chính sách trẻ em chưa xác minh (NULL): ở chế độ đặt trực tiếp (bookable) chỉ cho phép khi so_tre_em == 0; ở chế độ reference giữ để khách gửi yêu cầu xác nhận
                if che_do != "reference" and so_tre_em > 0:
                    rejected.append({"ma_loai_phong": lp_id, "ly_do_loai": "Chính sách trẻ em chưa xác minh cho đặt phòng trực tiếp"})
                    continue
                if (max_adults * so_phong) < so_nguoi_lon:
                    rejected.append({"ma_loai_phong": lp_id, "ly_do_loai": f"Không đủ sức chứa ({max_adults * so_phong} người lớn)"})
                    continue
            else:
                if (max_adults * so_phong) < so_nguoi_lon or (max_children * so_phong) < so_tre_em:
                    rejected.append({
                        "ma_loai_phong": lp_id,
                        "ly_do_loai": f"Không đủ sức chứa ({max_adults * so_phong} người lớn, {max_children * so_phong} trẻ em)",
                    })
                    continue

            if che_do == "reference":
                min_avail = None
                raw_min_avail = None
                lc_by_date: Dict[str, int] = {}
                lc_holding_ids: List[int] = []
            else:
                inv_eval = self.evaluate_room_availability(
                    lp_id,
                    stay_nights,
                    so_phong,
                    exclude_booking_id=exclude_booking_id,
                )
                if not inv_eval["available"]:
                    rejected.append({
                        "ma_loai_phong": lp_id,
                        "ly_do_loai": inv_eval["message"],
                        "ma_ly_do": inv_eval["reason"],
                        "ngay_chan": inv_eval["blocking_date"],
                        "raw_min_available": inv_eval["raw_min_available"],
                        "effective_min_available": inv_eval["min_available"],
                        "late_checkout_reserved_on_blocking_date": inv_eval["late_checkout_reserved_on_blocking_date"],
                        "late_checkout_blocked": inv_eval["late_checkout_blocked"],
                        "late_checkout_holding_booking_ids": inv_eval["late_checkout_holding_booking_ids"],
                    })
                    continue
                min_avail = inv_eval["min_available"]
                raw_min_avail = inv_eval["raw_min_available"]
                lc_by_date = inv_eval["late_checkout_by_date"]
                lc_holding_ids = inv_eval["late_checkout_holding_booking_ids"]

            if required_amenity_ids and not required_amenity_ids.issubset(r["_amenity_ids"]):
                missing = [self.amenities_by_id[aid] for aid in sorted(required_amenity_ids - r["_amenity_ids"])]
                rejected.append({
                    "ma_loai_phong": lp_id,
                    "ly_do_loai": f"Thiếu tiện nghi bắt buộc: {', '.join(missing)}",
                })
                continue

            cand = dict(r)
            cand["_gia"] = avg_gia
            cand["_tong_tien_phong"] = room_total
            cand["_nightly_breakdown"] = nightly_breakdown
            cand["_ton_phong_toi_thieu"] = min_avail
            cand["_ton_phong_tho_toi_thieu"] = raw_min_avail
            cand["_late_checkout_by_date"] = lc_by_date
            cand["_late_checkout_reserved_max"] = max(lc_by_date.values(), default=0) if lc_by_date else 0
            cand["_late_checkout_holding_booking_ids"] = lc_holding_ids
            cand["_trang_thai_ks"] = ks_status
            cand["_bookable"] = (che_do != "reference")
            candidates.append(cand)

        return candidates, rejected

    def _build_feature_vectors(
        self,
        candidates: List[Dict[str, Any]],
        so_nguoi_lon: int,
        so_tre_em: int,
        so_phong: int,
        ngan_sach: Optional[float],
        desired_amenity_ids: Set[int],
    ) -> Tuple[np.ndarray, np.ndarray]:
        """
        Xây dựng vector đặc trưng cho nhu cầu khách hàng (`user_vector`) và ma trận đặc trưng
        cho các loại phòng ứng viên (`room_matrix`).
        """
        prices = [float(c["_gia"]) for c in candidates if c.get("_gia") is not None]
        areas = [float(c["_dien_tich"]) for c in candidates if c["_dien_tich"] is not None and c["_dien_tich"] > 0]
        max_area = max(areas) if areas else 50.0
        median_area = float(np.median(areas)) if areas else 30.0

        has_budget = ngan_sach is not None and ngan_sach > 0
        budget_val = float(ngan_sach) if has_budget else (float(np.median(prices)) if prices else 0.0)

        req_adults_per_room = so_nguoi_lon / float(so_phong)
        req_children_per_room = so_tre_em / float(so_phong)

        # Vector nhu cầu khách hàng:
        # [price_fit, capacity_fit, area_norm, star_norm, rating_norm, amenity_1..M]
        w_price = float(self.weights["price"])
        w_cap = float(self.weights["capacity"])
        w_area = float(self.weights["area"])
        w_qual = float(self.weights["quality"])
        w_amen = float(self.weights["amenity"])

        if has_budget:
            # Ngân sách thấp ưu tiên giá sát/dưới ngân sách; ngân sách cao kỳ vọng tiện nghi/diện tích tốt hơn
            target_area_norm = 0.85 if budget_val >= 1800000 else (0.65 if budget_val >= 900000 else 0.45)
        else:
            target_area_norm = 0.65

        user_base = [
            1.0 * w_price,               # price_fit lý tưởng
            1.0 * w_cap,                 # capacity_fit vừa vặn
            target_area_norm * w_area,   # kỳ vọng diện tích
            0.9 * w_qual,                # kỳ vọng hạng sao (4.5/5)
            0.9 * w_qual,                # kỳ vọng điểm đánh giá (9.0/10)
        ]

        # Nếu khách hàng không chọn tiện nghi mong muốn (người dùng mới), đặt trọng số vector tiện nghi = 0
        # để tránh làm loãng Cosine Similarity.
        am_scale = (w_amen / math.sqrt(max(1, len(desired_amenity_ids)))) if desired_amenity_ids else 0.0
        user_am = [(1.0 * am_scale if aid in desired_amenity_ids else 0.0) for aid in self.all_amenity_ids]
        user_vec = np.array([user_base + user_am], dtype=np.float64)

        room_rows: List[List[float]] = []
        for c in candidates:
            if c.get("_gia") is None:
                price_fit = 0.5
            else:
                gia = float(c["_gia"])
                if has_budget:
                    if gia <= budget_val:
                        # Đáp ứng tốt ngân sách; phòng quá rẻ so với ngân sách cao giảm nhẹ điểm khớp phân khúc
                        ratio = gia / budget_val
                        price_fit = 0.85 + 0.15 * min(1.0, ratio)
                    else:
                        # Vượt ngân sách -> giảm mạnh độ phù hợp giá
                        over_ratio = (gia - budget_val) / max(budget_val, 1.0)
                        price_fit = max(0.0, 1.0 - 1.25 * over_ratio)
                else:
                    # Người dùng mới chưa nhập ngân sách: giá càng hợp lý càng có điểm ổn định
                    min_p, max_p = min(prices), max(prices)
                    price_fit = 1.0 - 0.35 * ((gia - min_p) / (max_p - min_p)) if max_p > min_p else 1.0

            max_adults_val = float(c["_max_adults"]) if c.get("_max_adults") is not None else float(req_adults_per_room)
            max_children_val = float(c["_max_children"]) if c.get("_max_children") is not None else 0.0
            excess_adults = max(0.0, max_adults_val - req_adults_per_room)
            excess_children = max(0.0, max_children_val - req_children_per_room)
            capacity_fit = 1.0 / (1.0 + 0.2 * (excess_adults + 0.5 * excess_children))

            area_val = float(c["_dien_tich"]) if (c["_dien_tich"] is not None and c["_dien_tich"] > 0) else median_area
            area_norm = min(1.0, area_val / max_area)

            star_val = float(c["_so_sao"]) if (c["_so_sao"] is not None and c["_so_sao"] > 0) else 3.0
            star_norm = min(1.0, star_val / 5.0)

            rating_norm, _, _, _ = self._normalize_rating_honest(c)

            r_base = [
                price_fit * w_price,
                capacity_fit * w_cap,
                area_norm * w_area,
                star_norm * w_qual,
                rating_norm * w_qual,
            ]
            r_am = [(1.0 * am_scale if aid in c["_amenity_ids"] else 0.0) for aid in self.all_amenity_ids]
            room_rows.append(r_base + r_am)

        room_matrix = np.array(room_rows, dtype=np.float64)
        return user_vec, room_matrix

    @staticmethod
    def _build_explanation(
        cand: Dict[str, Any],
        ngan_sach: Optional[float],
        required_matched: List[str],
        desired_matched: List[str],
        desired_missing: List[str],
        so_nguoi_lon: int,
        so_tre_em: int,
        so_phong: int,
    ) -> str:
        """Tạo lý do gợi ý dựa trên dữ liệu thực tế của loại phòng và tiêu chí khách hàng."""
        reasons: List[str] = []
        if cand.get("_gia") is None:
            reasons.append("Khách sạn tham khảo — chỉ hỗ trợ gửi yêu cầu tư vấn / xác nhận phòng (không đặt trực tuyến)")
        else:
            gia = float(cand["_gia"])
            if ngan_sach is not None and ngan_sach > 0:
                if gia <= ngan_sach:
                    reasons.append(f"Giá {int(round(gia)):,} đ/đêm phù hợp ngân sách ({int(round(ngan_sach)):,} đ/đêm)".replace(",", "."))
                else:
                    vuot = gia - ngan_sach
                    reasons.append(f"Giá {int(round(gia)):,} đ/đêm (cao hơn ngân sách {int(round(vuot)):,} đ/đêm)".replace(",", "."))
            else:
                reasons.append(f"Giá thực tế {int(round(gia)):,} đ/đêm".replace(",", "."))

        if required_matched:
            reasons.append(f"Đáp ứng 100% tiện nghi bắt buộc ({', '.join(required_matched)})")

        if desired_matched and not desired_missing:
            reasons.append(f"Có đủ tiện nghi mong muốn ({', '.join(desired_matched)})")
        elif desired_matched and desired_missing:
            reasons.append(
                f"Có {len(desired_matched)}/{len(desired_matched) + len(desired_missing)} tiện nghi mong muốn "
                f"({', '.join(desired_matched)}; chưa có: {', '.join(desired_missing)})"
            )
        elif desired_missing:
            reasons.append(f"Chưa có tiện nghi mong muốn ({', '.join(desired_missing)})")

        reasons.append(
            f"Đáp ứng sức chứa {so_nguoi_lon} người lớn"
            + (f", {so_tre_em} trẻ em" if so_tre_em > 0 else "")
            + f" với {so_phong} phòng"
        )

        if cand.get("_ton_phong_toi_thieu") is not None:
            eff_min = cand["_ton_phong_toi_thieu"]
            raw_min = cand.get("_ton_phong_tho_toi_thieu")
            lc_max = int(cand.get("_late_checkout_reserved_max") or 0)
            if lc_max > 0 and raw_min is not None:
                reasons.append(
                    f"Còn tối thiểu {eff_min} phòng khả dụng trong suốt kỳ lưu trú "
                    f"(tồn thô {raw_min}, đã trừ tối đa {lc_max} phòng giữ trả phòng muộn 15:00 #96)"
                )
            else:
                reasons.append(f"Còn tối thiểu {eff_min} phòng trống trong suốt kỳ lưu trú")

        star = cand.get("_so_sao")
        _, rating_scale, display_rating, _ = ContentBasedRoomRecommender._normalize_rating_honest(cand)
        if star and display_rating is not None:
            scale_denom = "5" if rating_scale == "1-5" else "10"
            reasons.append(f"Khách sạn {int(star)} sao, đánh giá {float(display_rating):.1f}/{scale_denom}")
        elif star:
            reasons.append(f"Khách sạn {int(star)} sao (chưa có điểm đánh giá xác thực)")

        return "; ".join(reasons) + "."

    def recommend(
        self,
        ngay_nhan: Optional[str] = None,
        ngay_tra: Optional[str] = None,
        so_nguoi_lon: Any = 2,
        so_tre_em: Any = 0,
        so_phong: Any = 1,
        ngan_sach: Optional[Any] = None,
        tien_nghi_mong_muon: Optional[Iterable[Any]] = None,
        tien_nghi_bat_buoc: Optional[Iterable[Any]] = None,
        tinh_thanh: Optional[str] = None,
        top_k: int = 5,
        che_do: str = "bookable",
        reference_today: Optional[str] = None,
        exclude_booking_id: Optional[int] = None,
    ) -> Dict[str, Any]:
        """
        Gợi ý danh sách loại phòng phù hợp nhất bằng Content-Based Filtering & Cosine Similarity.
        """
        adults = _to_int_or_none(so_nguoi_lon)
        children = _to_int_or_none(so_tre_em)
        rooms_req = _to_int_or_none(so_phong)
        budget = _to_float_or_none(ngan_sach) if ngan_sach is not None and str(ngan_sach).strip() != "" else None

        if adults is None or adults < 1 or children is None or children < 0 or rooms_req is None or rooms_req < 1:
            return {
                "hop_le": False,
                "ma_loi": "invalid_guest_or_room_params",
                "thong_bao": "Số người lớn (>=1), trẻ em (>=0) và số phòng (>=1) không hợp lệ.",
                "goi_y": [],
                "tong_ung_vien_ban_dau": len(self.rooms),
                "so_ung_vien_hop_le": 0,
            }

        if budget is not None and budget <= 0:
            return {
                "hop_le": False,
                "ma_loi": "invalid_budget",
                "thong_bao": "Ngân sách phải lớn hơn 0 VNĐ/đêm (hoặc để trống nếu chưa xác định).",
                "goi_y": [],
                "tong_ung_vien_ban_dau": len(self.rooms),
                "so_ung_vien_hop_le": 0,
            }

        stay_nights, date_err = _enumerate_stay_nights(ngay_nhan, ngay_tra)
        if date_err:
            return {
                "hop_le": False,
                "ma_loi": "invalid_dates",
                "thong_bao": date_err,
                "goi_y": [],
                "tong_ung_vien_ban_dau": len(self.rooms),
                "so_ung_vien_hop_le": 0,
            }

        req_am_ids, unknown_req_am = self._resolve_amenity_tokens(tien_nghi_bat_buoc)
        des_am_ids, _ = self._resolve_amenity_tokens(tien_nghi_mong_muon)
        all_target_am_ids = req_am_ids | des_am_ids

        req_mode = _normalize_text(che_do or "bookable")
        if req_mode not in ("bookable", "reference", "auto"):
            req_mode = "bookable"
        eff_mode = "reference" if req_mode == "reference" else "bookable"

        candidates, rejected = self._filter_candidates(
            stay_nights=stay_nights,
            so_nguoi_lon=adults,
            so_tre_em=children,
            so_phong=rooms_req,
            required_amenity_ids=req_am_ids,
            unknown_required_amenities=unknown_req_am,
            tinh_thanh=tinh_thanh,
            che_do=eff_mode,
            reference_today=reference_today,
            exclude_booking_id=exclude_booking_id,
        )
        if not candidates and req_mode == "auto":
            eff_mode = "reference"
            candidates, rejected = self._filter_candidates(
                stay_nights=stay_nights,
                so_nguoi_lon=adults,
                so_tre_em=children,
                so_phong=rooms_req,
                required_amenity_ids=req_am_ids,
                unknown_required_amenities=unknown_req_am,
                tinh_thanh=tinh_thanh,
                che_do="reference",
                reference_today=reference_today,
                exclude_booking_id=exclude_booking_id,
            )

        if not candidates:
            return {
                "hop_le": True,
                "ma_loi": "no_candidates",
                "thong_bao": "Không tìm thấy loại phòng nào đáp ứng đầy đủ điều kiện sức chứa, tồn phòng và tiện nghi bắt buộc.",
                "thuat_toan": "Content-Based Filtering (Cosine Similarity - Scikit-learn)",
                "so_dem": len(stay_nights),
                "tong_ung_vien_ban_dau": len(self.rooms),
                "so_ung_vien_hop_le": 0,
                "goi_y": [],
                "loai_bo_chi_tiet": rejected,
            }

        user_vec, room_matrix = self._build_feature_vectors(
            candidates=candidates,
            so_nguoi_lon=adults,
            so_tre_em=children,
            so_phong=rooms_req,
            ngan_sach=budget,
            desired_amenity_ids=all_target_am_ids,
        )

        # Tính Cosine Similarity bằng Scikit-learn
        sim_scores = cosine_similarity(user_vec, room_matrix)[0]

        scored_items: List[Dict[str, Any]] = []
        so_dem_calc = max(1, len(stay_nights))
        for idx, cand in enumerate(candidates):
            score = float(sim_scores[idx])
            matched_am_names = [
                self.amenities_by_id[aid]
                for aid in sorted(all_target_am_ids & cand["_amenity_ids"])
                if aid in self.amenities_by_id
            ]
            required_matched_names = [
                self.amenities_by_id[aid]
                for aid in sorted(req_am_ids & cand["_amenity_ids"])
                if aid in self.amenities_by_id
            ]
            desired_matched_names = [
                self.amenities_by_id[aid]
                for aid in sorted(des_am_ids & cand["_amenity_ids"])
                if aid in self.amenities_by_id
            ]
            desired_missing_names = [
                self.amenities_by_id[aid]
                for aid in sorted(des_am_ids - cand["_amenity_ids"])
                if aid in self.amenities_by_id
            ]
            hotel_am_names = [
                self.amenities_by_id[aid]
                for aid in sorted(cand["_hotel_amenity_ids"])
                if aid in self.amenities_by_id
            ]
            room_am_names = [
                self.amenities_by_id[aid]
                for aid in sorted(cand["_room_amenity_ids"])
                if aid in self.amenities_by_id
            ]
            all_room_am_names = [
                self.amenities_by_id[aid]
                for aid in sorted(cand["_amenity_ids"])
                if aid in self.amenities_by_id
            ]
            gia_vnd = round(float(cand["_gia"]), 2) if cand.get("_gia") is not None else None
            tong_tien_phong = (
                round(float(cand.get("_tong_tien_phong") or round(gia_vnd * rooms_req * so_dem_calc, 2)), 2)
                if gia_vnd is not None else None
            )
            _, rating_scale, display_rating, rating_audit_note = self._normalize_rating_honest(cand)
            scored_items.append({
                "ma_khach_san": cand["_ma_khach_san"],
                "ten_khach_san": cand.get("Ten_Khach_San", ""),
                "ten_tinh_thanh": cand.get("Ten_Tinh_Thanh", ""),
                "ma_loai_phong": cand["_ma_loai_phong"],
                "ten_loai_phong": cand.get("Ten_Loai_Phong", ""),
                "trang_thai_ks": cand.get("_trang_thai_ks", "active"),
                "bookable": bool(cand.get("_bookable", True)),
                "che_do_goi_y": eff_mode,
                "kenh_dat_phong": "online_booking" if cand.get("_bookable", True) else "reference_consultation_only",
                "gia_thuc_te_vnd": gia_vnd,
                "tong_tien_du_kien_vnd": tong_tien_phong,
                "chi_tiet_gia_tung_dem": cand.get("_nightly_breakdown", []),
                "diem_tuong_dong": round(score, 4),
                "so_sao": int(cand["_so_sao"]) if cand["_so_sao"] is not None else None,
                "diem_danh_gia": (
                    None
                    if rating_scale == "unrated"
                    else (display_rating if display_rating is not None else (float(cand["_diem_danh_gia"]) if cand["_diem_danh_gia"] is not None else None))
                ),
                "thang_diem_danh_gia": rating_scale,
                "so_danh_gia_xac_thuc": cand.get("_verified_review_count"),
                "so_danh_gia_danh_muc": cand.get("_catalog_review_count"),
                "ghi_chu_danh_gia": rating_audit_note,
                "dien_tich_m2": cand["_dien_tich"],
                "suc_chua_nguoi_lon": cand["_max_adults"],
                "suc_chua_tre_em": cand["_max_children"],
                "ton_phong_toi_thieu": cand.get("_ton_phong_toi_thieu"),
                "ton_phong_tho_toi_thieu": cand.get("_ton_phong_tho_toi_thieu"),
                "phong_giu_tra_muon_96_theo_ngay": cand.get("_late_checkout_by_date", {}),
                "phong_giu_tra_muon_96_toi_da": cand.get("_late_checkout_reserved_max", 0),
                "don_giu_tra_muon_96_ids": cand.get("_late_checkout_holding_booking_ids", []),
                "tien_nghi_bat_buoc_dat": req_am_ids.issubset(cand["_amenity_ids"]),
                "tien_nghi_khop": matched_am_names,
                "tien_nghi_mong_muon_khop": desired_matched_names,
                "tien_nghi_mong_muon_thieu": desired_missing_names,
                "tien_nghi_khach_san": hotel_am_names,
                "tien_nghi_loai_phong": room_am_names,
                "tat_ca_tien_nghi": all_room_am_names,
                "ly_do_goi_y": self._build_explanation(
                    cand=cand,
                    ngan_sach=budget,
                    required_matched=required_matched_names,
                    desired_matched=desired_matched_names,
                    desired_missing=desired_missing_names,
                    so_nguoi_lon=adults,
                    so_tre_em=children,
                    so_phong=rooms_req,
                ),
            })

        # Xếp hạng giảm dần theo điểm tương đồng; nếu bằng điểm ưu tiên giá thấp hơn
        scored_items.sort(
            key=lambda x: (-x["diem_tuong_dong"], x["gia_thuc_te_vnd"] if x["gia_thuc_te_vnd"] is not None else float("inf"), x["ma_loai_phong"])
        )

        limit = max(1, int(top_k)) if top_k else len(scored_items)
        top_items = scored_items[:limit]
        for rank, item in enumerate(top_items, start=1):
            item["thu_hang"] = rank

        return {
            "hop_le": True,
            "ma_loi": "ok",
            "che_do_goi_y": eff_mode,
            "thong_bao": f"Đã gợi ý {len(top_items)}/{len(candidates)} loại phòng phù hợp ({'đặt theo yêu cầu' if eff_mode == 'reference' else 'đặt trực tuyến'}).",
            "thuat_toan": "Content-Based Filtering (Cosine Similarity - Scikit-learn)",
            "so_dem": len(stay_nights),
            "tien_nghi_bat_buoc": [self.amenities_by_id[aid] for aid in sorted(req_am_ids)],
            "tien_nghi_mong_muon": [self.amenities_by_id[aid] for aid in sorted(des_am_ids)],
            "tong_ung_vien_ban_dau": len(self.rooms),
            "so_ung_vien_hop_le": len(candidates),
            "goi_y": top_items,
            "loai_bo_chi_tiet": rejected,
        }


def goi_y_phong_theo_noi_dung(
    ngay_nhan: Optional[str] = None,
    ngay_tra: Optional[str] = None,
    so_nguoi_lon: Any = 2,
    so_tre_em: Any = 0,
    so_phong: Any = 1,
    ngan_sach: Optional[Any] = None,
    tien_nghi_mong_muon: Optional[Iterable[Any]] = None,
    tien_nghi_bat_buoc: Optional[Iterable[Any]] = None,
    tinh_thanh: Optional[str] = None,
    top_k: int = 5,
    catalog_data: Optional[Dict[str, Any]] = None,
    reference_today: Optional[str] = None,
) -> Dict[str, Any]:
    """Hàm tiện ích gọi nhanh ContentBasedRoomRecommender."""
    recommender = ContentBasedRoomRecommender(catalog_data=catalog_data)
    return recommender.recommend(
        ngay_nhan=ngay_nhan,
        ngay_tra=ngay_tra,
        so_nguoi_lon=so_nguoi_lon,
        so_tre_em=so_tre_em,
        so_phong=so_phong,
        ngan_sach=ngan_sach,
        tien_nghi_mong_muon=tien_nghi_mong_muon,
        tien_nghi_bat_buoc=tien_nghi_bat_buoc,
        tinh_thanh=tinh_thanh,
        top_k=top_k,
        reference_today=reference_today,
    )


__all__ = [
    "BUSINESS_TZ_NAME",
    "BUSINESS_TZ_OFFSET",
    "DEFAULT_AI_CATALOG_TTL_SEC",
    "DEFAULT_AI_CATALOG_SWR_SEC",
    "SQL_ACTIVE_LATE_CHECKOUT_BOOKINGS",
    "get_business_tz",
    "get_business_now",
    "get_business_today_ymd",
    "get_catalog_cache_ttl_sec",
    "get_catalog_cache_swr_sec",
    "invalidate_bookingone_catalog_cache",
    "ping_mysql_health",
    "compute_effective_raw_available",
    "count_active_late_checkout_rooms",
    "load_bookingone_catalog_from_mysql",
    "ContentBasedRoomRecommender",
    "goi_y_phong_theo_noi_dung",
]
