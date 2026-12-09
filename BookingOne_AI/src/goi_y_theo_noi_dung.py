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
from bisect import bisect_right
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

from src.bo_giai_to_hop_phong import (
    BED_FILTER_LABELS_VI,
    CAPACITY_CONDITIONAL_FIT,
    CAPACITY_FIT_META,
    CAPACITY_NOT_FIT,
    CAPACITY_UNKNOWN_CAPACITY,
    CAPACITY_VERIFIED_FIT,
    HAVERSINE_DISTANCE_LABEL_VI,
    PRIMARY_BED_ALTERNATIVES,
    SOLVER_NAME_VI,
    _is_per_room_night_scope,
    _room_max_night_pre_tax,
    _room_passes_per_room_night_cap,
    _strict_budget_limit_total_stay,
    build_checkout_query_string,
    build_room_bed_profile,
    classify_combo_capacity_fit,
    classify_room_capacity_fit,
    compute_evaluated_stay_cost_vnd,
    compute_room_capacity,
    evaluate_combo_bed_match,
    evaluate_single_room_bed_match,
    normalize_bed_mode,
    normalize_bed_tokens,
    resolve_landmark,
    select_diverse_hotel_combos,
    solve_hotel_room_combinations,
)
from src.tinh_khoang_cach import kiem_tra_toa_do, tinh_khoang_cach_haversine

_SYSTEM_TAX_POLICY_FALLBACK: Dict[str, Any] = {
    "default_vat_pct": float("1" + "0.0"),
    "default_service_fee_pct": 0.0,
    "tax_base_policy": "room_subtotal_only",
}


def get_system_tax_fee_config() -> Dict[str, Any]:
    """
    Đọc cấu hình thuế VAT & phí dịch vụ mặc định của hệ thống từ biến môi trường hoặc tệp cấu hình
    (`BOOKINGONE_DEFAULT_VAT_PCT`, `BOOKINGONE_DEFAULT_SERVICE_FEE_PCT`, `BOOKINGONE_TAX_BASE_POLICY`),
    đồng bộ với `boGetSystemTaxConfig()` bên PHP (`AUD-BC179-05`, không hardcode rải rác).
    """
    cfg_source = "system_policy_default"
    file_cfg: Dict[str, Any] = {}
    repo_root = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
    json_cfg_path = os.getenv(
        "BOOKINGONE_FINANCIAL_POLICY_PATH",
        os.path.join(repo_root, "storage_secure_config", "financial_policy.json"),
    )
    if json_cfg_path and os.path.isfile(json_cfg_path):
        try:
            with open(json_cfg_path, "r", encoding="utf-8-sig") as jf:
                loaded_j = json.load(jf)
                if isinstance(loaded_j, dict):
                    file_cfg = loaded_j
                    cfg_source = "financial_policy_json"
        except (OSError, ValueError):
            file_cfg = {}

    raw_vat = os.getenv("BOOKINGONE_DEFAULT_VAT_PCT")
    raw_svc = os.getenv("BOOKINGONE_DEFAULT_SERVICE_FEE_PCT")
    raw_pol = os.getenv("BOOKINGONE_TAX_BASE_POLICY")
    if raw_vat is not None or raw_svc is not None or raw_pol is not None:
        cfg_source = "environment"

    try:
        vat_pct = float(
            raw_vat
            if (raw_vat is not None and str(raw_vat).strip() != "")
            else file_cfg.get("default_vat_pct", _SYSTEM_TAX_POLICY_FALLBACK["default_vat_pct"])
        )
    except (TypeError, ValueError):
        vat_pct = float(_SYSTEM_TAX_POLICY_FALLBACK["default_vat_pct"])

    try:
        svc_pct = float(
            raw_svc
            if (raw_svc is not None and str(raw_svc).strip() != "")
            else file_cfg.get("default_service_fee_pct", _SYSTEM_TAX_POLICY_FALLBACK["default_service_fee_pct"])
        )
    except (TypeError, ValueError):
        svc_pct = float(_SYSTEM_TAX_POLICY_FALLBACK["default_service_fee_pct"])

    vat_pct = round(max(0.0, min(50.0, vat_pct)), 4)
    svc_pct = round(max(0.0, min(50.0, svc_pct)), 4)
    tax_policy = str(
        raw_pol
        if (raw_pol is not None and str(raw_pol).strip() != "")
        else file_cfg.get("tax_base_policy", _SYSTEM_TAX_POLICY_FALLBACK["tax_base_policy"])
    ).strip() or "room_subtotal_only"

    return {
        "default_vat_pct": vat_pct,
        "default_service_fee_pct": svc_pct,
        "default_total_tax_fee_pct": round(vat_pct + svc_pct, 4),
        "tax_base_policy": tax_policy,
        "source": cfg_source,
    }


def resolve_hotel_tax_fee_rates(
    row: Dict[str, Any],
    sys_cfg: Optional[Dict[str, Any]] = None,
) -> Dict[str, Any]:
    """
    Xác định tỷ lệ thuế VAT & phí dịch vụ áp dụng cho một khách sạn:
    ưu tiên hợp đồng đối tác `DOITAC.(Ty_Le_Thue_VAT, Ty_Le_Phi_Dich_Vu)` khi có,
    ngược lại sử dụng cấu hình mặc định hệ thống `get_system_tax_fee_config()`.
    """
    cfg = sys_cfg or get_system_tax_fee_config()
    dt_id = row.get("Ma_Doi_Tac")
    raw_dt_vat = row.get("DT_Ty_Le_Thue_VAT", row.get("Ty_Le_Thue_VAT"))
    raw_dt_svc = row.get("DT_Ty_Le_Phi_Dich_Vu", row.get("Ty_Le_Phi_Dich_Vu"))
    has_partner = dt_id is not None and str(dt_id).strip() not in ("", "0", "None")
    if has_partner and (raw_dt_vat is not None or raw_dt_svc is not None):
        try:
            vat_p = round(max(0.0, float(raw_dt_vat if raw_dt_vat is not None else cfg["default_vat_pct"])), 4)
        except (TypeError, ValueError):
            vat_p = float(cfg["default_vat_pct"])
        try:
            svc_p = round(max(0.0, float(raw_dt_svc if raw_dt_svc is not None else 0.0)), 4)
        except (TypeError, ValueError):
            svc_p = float(cfg["default_service_fee_pct"])
        src = "doitac_contract"
    else:
        vat_p = float(cfg["default_vat_pct"])
        svc_p = float(cfg["default_service_fee_pct"])
        src = str(cfg.get("source") or "system_policy_default")
    return {
        "vat_pct": vat_p,
        "service_fee_pct": svc_p,
        "total_tax_fee_pct": round(vat_p + svc_p, 4),
        "source": src,
    }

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


CANONICAL_PROPERTY_TYPES: Tuple[str, ...] = (
    "Khách sạn",
    "Resort",
    "Homestay",
    "Biệt thự",
    "Căn hộ",
    "Hostel",
)

_PROPERTY_TYPE_ALIASES: Dict[str, Optional[str]] = {
    "": None,
    "all": None,
    "any": None,
    "tat ca": None,
    "khach san": "Khách sạn",
    "hotel": "Khách sạn",
    "ks": "Khách sạn",
    "boutique": "Khách sạn",
    "boutique hotel": "Khách sạn",
    "khach san boutique": "Khách sạn",
    "resort": "Resort",
    "khu nghi duong": "Resort",
    "nghi duong": "Resort",
    "homestay": "Homestay",
    "home stay": "Homestay",
    "nha dan": "Homestay",
    "biet thu": "Biệt thự",
    "villa": "Biệt thự",
    "pool villa": "Biệt thự",
    "biet thu nghi duong": "Biệt thự",
    "can ho": "Căn hộ",
    "apartment": "Căn hộ",
    "can ho dich vu": "Căn hộ",
    "serviced apartment": "Căn hộ",
    "condotel": "Căn hộ",
    "hostel": "Hostel",
    "nha nghi": "Hostel",
}


def normalize_property_type(value: Any) -> Optional[str]:
    """Chuẩn hóa loại hình lưu trú về danh mục chuẩn (Khách sạn / Resort / Homestay / Biệt thự / Căn hộ)."""
    if value is None:
        return None
    raw = str(value).strip()
    if not raw:
        return None
    norm = " ".join(_normalize_text(raw).replace("_", " ").replace("-", " ").split())
    if norm in _PROPERTY_TYPE_ALIASES:
        return _PROPERTY_TYPE_ALIASES[norm]
    return raw


def _format_vnd_vi(amount: Optional[float]) -> str:
    """Định dạng số tiền VNĐ chuẩn tiếng Việt (VD: 1.500.000 đ)."""
    if amount is None:
        return ""
    return f"{int(round(float(amount))):,} đ".replace(",", ".")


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
_LANDMARK_CACHE_MISS = object()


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
            __LP_BC176_EXPR__
            lp.Dien_Tich_M2,
            lp.So_Nguoi_Lon_Toi_Da,
            lp.So_Tre_Em_Toi_Da,
            lp.Loai_Giuong,
            lp.So_Luong_Phong,
            lp.Trang_Thai AS LP_Trang_Thai,
            k.Ten_Khach_San,
            k.Ma_Tinh_Thanh,
            __KS_BC176_EXPR__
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
            k.Ma_Doi_Tac,
            dt.Ty_Le_Thue_VAT AS DT_Ty_Le_Thue_VAT,
            dt.Ty_Le_Phi_Dich_Vu AS DT_Ty_Le_Phi_Dich_Vu,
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
    sql_bed_types = """
        SELECT Ma_Loai_Giuong, Ma_Code, Ten_Tieng_Viet, Ten_Tieng_Anh,
               Kich_Thuoc_Tham_Khao, Goi_Y_Suc_Chua_Nguoi, La_Giuong_Phu, Thu_Tu_Hien_Thi
        FROM   loai_giuong_chuan
        WHERE  Trang_Thai = 'active'
        ORDER  BY Thu_Tu_Hien_Thi ASC, Ma_Loai_Giuong ASC
    """
    sql_room_beds = """
        SELECT lpg.Ma_Cau_Hinh_Giuong, lpg.Ma_Loai_Phong, lpg.Nhom_Cau_Hinh,
               lpg.Ma_Loai_Giuong, lpg.So_Luong_Giuong, lpg.Vi_Tri_Phong_Ngu, lpg.Ghi_Chu,
               lgc.Ma_Code, lgc.Ten_Tieng_Viet
        FROM   loai_phong_giuong lpg
        JOIN   loai_giuong_chuan lgc ON lgc.Ma_Loai_Giuong = lpg.Ma_Loai_Giuong
        ORDER  BY lpg.Ma_Loai_Phong ASC, lpg.Nhom_Cau_Hinh ASC, lgc.Thu_Tu_Hien_Thi ASC
    """
    sql_landmarks = """
        SELECT d.Ma_Dia_Danh, d.Ma_Code, d.Ma_Tinh_Thanh, d.Ma_DVHC,
               d.Ten_Dia_Danh, d.Ten_Tieng_Anh, d.Slug, d.Ten_Khong_Dau,
               d.Tu_Khoa_Tim_Kiem, d.Loai_Dia_Danh, d.Khu_Vuc_Du_Lich,
               tt.Ten_Tinh_Thanh, d.Vi_Do, d.Kinh_Do, d.Ban_Kinh_Mac_Dinh_Km,
               d.Nguon_Du_Lieu, d.Osm_Ref, d.Wikidata_Qid, d.Uu_Tien_Hien_Thi, d.Trang_Thai
        FROM   dia_danh_du_lich d
        LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = d.Ma_Tinh_Thanh
        WHERE  d.Trang_Thai = 'active'
        ORDER  BY d.Uu_Tien_Hien_Thi ASC, d.Ma_Dia_Danh ASC
    """
    sql_room_images = """
        SELECT alp.Ma_Loai_Phong, alp.Duong_Dan_Anh, __IMG_ROLE_EXPR__, __IMG_FORENSIC_EXPR__
        FROM   ANH_LOAI_PHONG alp
        __IMG_JOIN_EXPR__
        ORDER  BY alp.Ma_Loai_Phong ASC, alp.La_Anh_Chinh DESC, alp.Thu_Tu_Hien_Thi ASC, alp.Ma_Anh ASC
    """
    sql_hotel_covers = """
        SELECT aks.Ma_Khach_San, aks.Duong_Dan_Anh, __IMG_ROLE_EXPR__, __IMG_FORENSIC_EXPR__
        FROM   ANH_KHACHSAN aks
        __IMG_JOIN_EXPR__
        ORDER  BY aks.Ma_Khach_San ASC, aks.La_Anh_Chinh DESC, aks.Thu_Tu_Hien_Thi ASC, aks.Ma_Anh ASC
    """
    sql_directory_ref_hotels = """
        SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Ma_Tinh_Thanh, __KS_BC176_EXPR__
               tt.Ten_Tinh_Thanh, k.Dia_Chi, k.Loai_Hinh, k.So_Sao,
               k.Diem_Danh_Gia, k.So_Luong_Danh_Gia, k.Vi_Do, k.Kinh_Do,
                __GEO_ACC_EXPR__
                k.Trang_Thai AS KS_Trang_Thai,
                COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
                k.Ma_Doi_Tac,
                dt.Ty_Le_Thue_VAT AS DT_Ty_Le_Thue_VAT,
                dt.Ty_Le_Phi_Dich_Vu AS DT_Ty_Le_Phi_Dich_Vu,
                (
                    SELECT aks.Duong_Dan_Anh
                    FROM   ANH_KHACHSAN aks
                    WHERE  aks.Ma_Khach_San = k.Ma_Khach_San
                    ORDER  BY aks.La_Anh_Chinh DESC, aks.Thu_Tu_Hien_Thi ASC, aks.Ma_Anh ASC
                    LIMIT  1
                ) AS Cover_Image_Url
        FROM   KHACHSAN k
        JOIN   TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = k.Ma_Doi_Tac
        WHERE  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
          AND  k.Trang_Thai = 'reference'
          AND  NOT EXISTS (
              SELECT 1 FROM LOAI_PHONG lp
              WHERE  lp.Ma_Khach_San = k.Ma_Khach_San
                AND  lp.Trang_Thai = 'active'
          )
        ORDER  BY k.Ma_Khach_San ASC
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
          AND  LOWER(TABLE_NAME) = 'danhgia'
          AND  LOWER(COLUMN_NAME) = 'thang_diem'
    """
    sql_check_geo_cols = """
        SELECT COUNT(*) AS cnt
        FROM   INFORMATION_SCHEMA.COLUMNS
        WHERE  TABLE_SCHEMA = DATABASE()
          AND  LOWER(TABLE_NAME) = 'khachsan'
          AND  LOWER(COLUMN_NAME) IN ('toa_do_uoc_luong', 'muc_do_chinh_xac_toa_do')
    """
    sql_check_lp_bc176 = """
        SELECT LOWER(COLUMN_NAME) AS col_name
        FROM   INFORMATION_SCHEMA.COLUMNS
        WHERE  TABLE_SCHEMA = DATABASE()
          AND  LOWER(TABLE_NAME) = 'loai_phong'
          AND  LOWER(COLUMN_NAME) IN (
              'hang_phong_chuan', 'tong_suc_chua_toi_da', 'chinh_sach_tuoi_tre_em',
              'cho_phep_giuong_phu', 'phi_giuong_phu', 'cau_hinh_giuong_linh_hoat',
              'nguon_xac_minh_du_lieu', 'trang_thai_mo_ban', 'co_phong_thong_nhau',
              'gia_tham_khao_vnd', 'url_nguon_thong_so', 'ngay_xac_minh_thong_so'
          )
    """
    sql_check_ks_khu_vuc = """
        SELECT COUNT(*) AS cnt
        FROM   INFORMATION_SCHEMA.COLUMNS
        WHERE  TABLE_SCHEMA = DATABASE()
          AND  LOWER(TABLE_NAME) = 'khachsan'
          AND  LOWER(COLUMN_NAME) = 'khu_vuc_du_lich'
    """
    sql_check_bc176_tables = """
        SELECT LOWER(TABLE_NAME) AS tbl_name
        FROM   INFORMATION_SCHEMA.TABLES
        WHERE  TABLE_SCHEMA = DATABASE()
          AND  LOWER(TABLE_NAME) IN (
              'loai_giuong_chuan', 'loai_phong_giuong', 'dia_danh_du_lich',
              'anh_loai_phong', 'anh_khachsan', 'quan_tri_ban_quyen_anh'
          )
    """
    sql_check_img_gov_cols = """
        SELECT LOWER(COLUMN_NAME) AS col_name
        FROM   INFORMATION_SCHEMA.COLUMNS
        WHERE  TABLE_SCHEMA = DATABASE()
          AND  LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh'
          AND  LOWER(COLUMN_NAME) IN ('vai_tro_anh', 'phan_loai_phap_y')
    """
    geo_acc_expr_present = """
            COALESCE(k.Toa_Do_Uoc_Luong, 0) AS Toa_Do_Uoc_Luong,
            COALESCE(k.Muc_Do_Chinh_Xac_Toa_Do, 'chua_xac_minh') AS Muc_Do_Chinh_Xac_Toa_Do,
    """
    geo_acc_expr_fallback = """
            0 AS Toa_Do_Uoc_Luong,
            'chua_xac_minh' AS Muc_Do_Chinh_Xac_Toa_Do,
    """

    def _build_lp_bc176_expr(present_cols: Set[str]) -> str:
        parts = [
            "lp.Hang_Phong_Chuan," if "hang_phong_chuan" in present_cols else "NULL AS Hang_Phong_Chuan,",
            "lp.Tong_Suc_Chua_Toi_Da," if "tong_suc_chua_toi_da" in present_cols else "NULL AS Tong_Suc_Chua_Toi_Da,",
            "lp.Chinh_Sach_Tuoi_Tre_Em," if "chinh_sach_tuoi_tre_em" in present_cols else "NULL AS Chinh_Sach_Tuoi_Tre_Em,",
            "COALESCE(lp.Cho_Phep_Giuong_Phu, 0) AS Cho_Phep_Giuong_Phu," if "cho_phep_giuong_phu" in present_cols else "0 AS Cho_Phep_Giuong_Phu,",
            "lp.Phi_Giuong_Phu," if "phi_giuong_phu" in present_cols else "NULL AS Phi_Giuong_Phu,",
            "COALESCE(lp.Cau_Hinh_Giuong_Linh_Hoat, 0) AS Cau_Hinh_Giuong_Linh_Hoat," if "cau_hinh_giuong_linh_hoat" in present_cols else "0 AS Cau_Hinh_Giuong_Linh_Hoat,",
            "lp.Nguon_Xac_Minh_Du_Lieu," if "nguon_xac_minh_du_lieu" in present_cols else "NULL AS Nguon_Xac_Minh_Du_Lieu,",
            "lp.Trang_Thai_Mo_Ban," if "trang_thai_mo_ban" in present_cols else "NULL AS Trang_Thai_Mo_Ban,",
            "COALESCE(lp.Co_Phong_Thong_Nhau, 0) AS Co_Phong_Thong_Nhau," if "co_phong_thong_nhau" in present_cols else "0 AS Co_Phong_Thong_Nhau,",
            "lp.Gia_Tham_Khao_VND," if "gia_tham_khao_vnd" in present_cols else "NULL AS Gia_Tham_Khao_VND,",
            "lp.Url_Nguon_Thong_So," if "url_nguon_thong_so" in present_cols else "NULL AS Url_Nguon_Thong_So,",
            "lp.Ngay_Xac_Minh_Thong_So," if "ngay_xac_minh_thong_so" in present_cols else "NULL AS Ngay_Xac_Minh_Thong_So,",
        ]
        return "\n            ".join(parts)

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
                cur.execute(sql_check_lp_bc176)
                lp_bc176_cols = {str(r["col_name"]).lower() for r in cur.fetchall() if r.get("col_name")}
                cur.execute(sql_check_ks_khu_vuc)
                has_ks_khu_vuc = int((cur.fetchone() or {}).get("cnt") or 0) > 0
                cur.execute(sql_check_bc176_tables)
                bc176_tables = {str(r["tbl_name"]).lower() for r in cur.fetchall() if r.get("tbl_name")}
                has_vai_tro_anh = False
                has_phan_loai_phap_y = False
                if "quan_tri_ban_quyen_anh" in bc176_tables:
                    cur.execute(sql_check_img_gov_cols)
                    img_gov_cols = {str(r["col_name"]).lower() for r in cur.fetchall() if r.get("col_name")}
                    has_vai_tro_anh = "vai_tro_anh" in img_gov_cols
                    has_phan_loai_phap_y = "phan_loai_phap_y" in img_gov_cols

                lp_expr = _build_lp_bc176_expr(lp_bc176_cols)
                ks_expr = "k.Khu_Vuc_Du_Lich," if has_ks_khu_vuc else "NULL AS Khu_Vuc_Du_Lich,"
                geo_expr = geo_acc_expr_present if has_geo_cols else geo_acc_expr_fallback
                sql_rooms_exec = (
                    sql_rooms
                    .replace("__LP_BC176_EXPR__", lp_expr)
                    .replace("__KS_BC176_EXPR__", ks_expr)
                    .replace("__THANG_DIEM_EXPR__", thang_diem_expr_present if has_thang_diem else thang_diem_expr_fallback)
                    .replace("__GEO_ACC_EXPR__", geo_expr)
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

                bed_types: List[Dict[str, Any]] = []
                room_beds: List[Dict[str, Any]] = []
                landmarks: List[Dict[str, Any]] = []
                room_images: List[Dict[str, Any]] = []
                hotel_covers: List[Dict[str, Any]] = []
                directory_ref_hotels: List[Dict[str, Any]] = []

                if "loai_giuong_chuan" in bc176_tables:
                    cur.execute(sql_bed_types)
                    bed_types = list(cur.fetchall())
                if "loai_giuong_chuan" in bc176_tables and "loai_phong_giuong" in bc176_tables:
                    cur.execute(sql_room_beds)
                    room_beds = list(cur.fetchall())
                if "dia_danh_du_lich" in bc176_tables:
                    cur.execute(sql_landmarks)
                    landmarks = list(cur.fetchall())
                has_any_img_gov = has_vai_tro_anh or has_phan_loai_phap_y
                img_role_expr = "q.Vai_Tro_Anh" if has_vai_tro_anh else "NULL AS Vai_Tro_Anh"
                img_forensic_expr = "q.Phan_Loai_Phap_Y" if has_phan_loai_phap_y else "NULL AS Phan_Loai_Phap_Y"
                if "anh_loai_phong" in bc176_tables:
                    sql_img_exec = (
                        sql_room_images
                        .replace("__IMG_ROLE_EXPR__", img_role_expr)
                        .replace("__IMG_FORENSIC_EXPR__", img_forensic_expr)
                        .replace(
                            "__IMG_JOIN_EXPR__",
                            "LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q ON q.Duong_Dan_Anh = alp.Duong_Dan_Anh"
                            if has_any_img_gov
                            else "",
                        )
                    )
                    cur.execute(sql_img_exec)
                    room_images = list(cur.fetchall())
                if "anh_khachsan" in bc176_tables:
                    sql_cov_exec = (
                        sql_hotel_covers
                        .replace("__IMG_ROLE_EXPR__", img_role_expr)
                        .replace("__IMG_FORENSIC_EXPR__", img_forensic_expr)
                        .replace(
                            "__IMG_JOIN_EXPR__",
                            "LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q ON q.Duong_Dan_Anh = aks.Duong_Dan_Anh"
                            if has_any_img_gov
                            else "",
                        )
                    )
                    cur.execute(sql_cov_exec)
                    hotel_covers = list(cur.fetchall())
                sql_dir_exec = (
                    sql_directory_ref_hotels
                    .replace("__KS_BC176_EXPR__", ks_expr)
                    .replace("__GEO_ACC_EXPR__", geo_expr)
                )
                cur.execute(sql_dir_exec)
                directory_ref_hotels = list(cur.fetchall())
        return {
            "source_type": "mysql",
            "database_name": live_db_name,
            "mysql_session_tz": mysql_session_tz,
            "mysql_now": mysql_now,
            "mysql_curdate": mysql_curdate,
            "mysql_utc": mysql_utc,
            "has_danhgia_thang_diem": has_thang_diem,
            "has_khachsan_geo_accuracy": has_geo_cols,
            "has_bc176_bed_schema": ("loai_giuong_chuan" in bc176_tables and "loai_phong_giuong" in bc176_tables),
            "has_bc176_landmarks": ("dia_danh_du_lich" in bc176_tables),
            "has_bc177_image_forensics": has_phan_loai_phap_y,
            "rooms": rooms,
            "amenities": amenities,
            "hotel_amenities": hotel_am,
            "room_amenities": room_am,
            "inventory": inventory,
            "room_prices": room_prices,
            "active_late_checkout_bookings": active_late_checkout,
            "bed_types": bed_types,
            "room_beds": room_beds,
            "landmarks": landmarks,
            "room_images": room_images,
            "hotel_covers": hotel_covers,
            "directory_reference_hotels": directory_ref_hotels,
        }
    except ImportError:
        pass

    lp_fallback_expr = _build_lp_bc176_expr(set())
    ks_fallback_expr = "NULL AS Khu_Vuc_Du_Lich,"
    sql_rooms_base = sql_rooms.replace("__LP_BC176_EXPR__", lp_fallback_expr).replace("__KS_BC176_EXPR__", ks_fallback_expr)
    sql_rooms_with_td_geo = " ".join(sql_rooms_base.replace("__THANG_DIEM_EXPR__", thang_diem_expr_present).replace("__GEO_ACC_EXPR__", geo_acc_expr_present).split())
    sql_rooms_no_td_geo = " ".join(sql_rooms_base.replace("__THANG_DIEM_EXPR__", thang_diem_expr_fallback).replace("__GEO_ACC_EXPR__", geo_acc_expr_present).split())
    sql_rooms_with_td_nogeo = " ".join(sql_rooms_base.replace("__THANG_DIEM_EXPR__", thang_diem_expr_present).replace("__GEO_ACC_EXPR__", geo_acc_expr_fallback).split())
    sql_rooms_no_td_nogeo = " ".join(sql_rooms_base.replace("__THANG_DIEM_EXPR__", thang_diem_expr_fallback).replace("__GEO_ACC_EXPR__", geo_acc_expr_fallback).split())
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
        self._late_checkout_by_lp_date: Dict[Tuple[int, str], List[Dict[str, Any]]] = {}
        for lc_row in self.active_late_checkout_bookings:
            lc_lp = _to_int_or_none(lc_row.get("Ma_Loai_Phong", lc_row.get("room_type_id")))
            lc_co = str(lc_row.get("Checkout_Date") or lc_row.get("Ngay_Tra_Phong") or lc_row.get("checkout_date") or "").strip()[:10]
            if lc_lp is not None and lc_lp > 0 and lc_co:
                self._late_checkout_by_lp_date.setdefault((lc_lp, lc_co), []).append(lc_row)
        self._late_checkout_index_src_len: int = len(self.active_late_checkout_bookings)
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
        self._room_price_sorted_dates: Dict[int, List[str]] = {
            lp_id: sorted(price_by_date.keys())
            for lp_id, price_by_date in self.room_prices_map.items()
        }

        # Chỉ mục bảng giường chuẩn (loai_giuong_chuan) & giường từng loại phòng (loai_phong_giuong) [BC176]
        self.bed_catalog_by_id: Dict[int, Dict[str, Any]] = {}
        for bt in self.catalog_data.get("bed_types", []):
            bt_id = _to_int_or_none(bt.get("Ma_Loai_Giuong"))
            if bt_id is not None:
                self.bed_catalog_by_id[bt_id] = dict(bt)

        self.room_beds_by_lp: Dict[int, List[Dict[str, Any]]] = {}
        for rb in self.catalog_data.get("room_beds", []):
            lp_id = _to_int_or_none(rb.get("Ma_Loai_Phong"))
            if lp_id is not None:
                self.room_beds_by_lp.setdefault(lp_id, []).append(dict(rb))

        # Chỉ mục ảnh chính theo loại phòng (ANH_LOAI_PHONG + QUAN_TRI_BAN_QUYEN_ANH.Vai_Tro_Anh & Phan_Loai_Phap_Y)
        self.room_images_by_lp: Dict[int, Dict[str, Optional[str]]] = {}
        for img in self.catalog_data.get("room_images", []):
            lp_id = _to_int_or_none(img.get("Ma_Loai_Phong"))
            url = str(img.get("Duong_Dan_Anh") or "").strip()
            if lp_id is not None and url and lp_id not in self.room_images_by_lp:
                self.room_images_by_lp[lp_id] = {
                    "image_url": url,
                    "image_role": str(img.get("Vai_Tro_Anh") or "").strip() or None,
                    "image_forensic_class": str(img.get("Phan_Loai_Phap_Y") or "").strip() or None,
                }

        # Chỉ mục ảnh bìa chính theo khách sạn (ANH_KHACHSAN + QUAN_TRI_BAN_QUYEN_ANH.Vai_Tro_Anh & Phan_Loai_Phap_Y) [BC177]
        self.hotel_covers_by_ks: Dict[int, Dict[str, Optional[str]]] = {}
        for cov in self.catalog_data.get("hotel_covers", []):
            ks_id = _to_int_or_none(cov.get("Ma_Khach_San"))
            url = str(cov.get("Duong_Dan_Anh") or "").strip()
            if ks_id is not None and url and ks_id not in self.hotel_covers_by_ks:
                self.hotel_covers_by_ks[ks_id] = {
                    "image_url": url,
                    "image_role": str(cov.get("Vai_Tro_Anh") or "").strip() or None,
                    "image_forensic_class": str(cov.get("Phan_Loai_Phap_Y") or "").strip() or None,
                }

        # Danh mục địa danh du lịch xác minh (dia_danh_du_lich) [BC176]
        self.landmarks: List[Dict[str, Any]] = [
            dict(lm) for lm in self.catalog_data.get("landmarks", [])
            if isinstance(lm, dict)
        ]

        self.system_tax_config: Dict[str, Any] = get_system_tax_fee_config()
        # Cơ sở lưu trú tham khảo danh mục OSM xác minh chưa có LOAI_PHONG (66 KS trung thực chưa có phòng chính thức BC177, 0 phòng giả)
        self.directory_reference_hotels: List[Dict[str, Any]] = []
        for dh in self.catalog_data.get("directory_reference_hotels", []):
            ks_id = _to_int_or_none(dh.get("Ma_Khach_San"))
            if ks_id is None:
                continue
            dh_norm = dict(dh)
            dh_tax = resolve_hotel_tax_fee_rates(dh, self.system_tax_config)
            dh_norm["_vat_pct"] = dh_tax["vat_pct"]
            dh_norm["_service_fee_pct"] = dh_tax["service_fee_pct"]
            dh_norm["_total_tax_fee_pct"] = dh_tax["total_tax_fee_pct"]
            dh_norm["_tax_source"] = dh_tax["source"]
            dh_norm["_ma_khach_san"] = ks_id
            dh_norm["_ma_loai_phong"] = None
            dh_norm["_loai_hinh_raw"] = str(dh.get("Loai_Hinh") or "Khách sạn").strip() or "Khách sạn"
            dh_norm["_loai_hinh"] = normalize_property_type(dh.get("Loai_Hinh")) or "Khách sạn"
            dh_norm["_so_sao"] = _to_float_or_none(dh.get("So_Sao"))
            dh_norm["_diem_danh_gia"] = _to_float_or_none(dh.get("Diem_Danh_Gia"))
            dh_norm["_catalog_review_count"] = _to_int_or_none(dh.get("So_Luong_Danh_Gia")) or 0
            dh_norm["_verified_review_count"] = 0
            dh_norm["_verified_review_avg_5"] = None
            dh_norm["_verified_review_max_score"] = None
            dh_norm["_verified_review_scale"] = None
            dh_norm["_verified_review_norm_avg"] = None
            dh_norm["_toa_do_uoc_luong"] = bool(_to_int_or_none(dh.get("Toa_Do_Uoc_Luong")) or 0)
            dh_norm["_muc_do_chinh_xac_toa_do"] = str(
                dh.get("Muc_Do_Chinh_Xac_Toa_Do")
                or ("tinh_thanh" if dh_norm["_toa_do_uoc_luong"] else "chua_xac_minh")
            ).strip()
            dh_norm["_khu_vuc_du_lich"] = str(dh.get("Khu_Vuc_Du_Lich") or "").strip() or None
            dh_norm["_hotel_amenity_ids"] = set(hotel_am_map.get(ks_id, set()))
            dh_norm["_room_amenity_ids"] = set()
            dh_norm["_amenity_ids"] = set(hotel_am_map.get(ks_id, set()))
            cov_info = self.hotel_covers_by_ks.get(ks_id) or {}
            dh_norm["_image_url"] = cov_info.get("image_url") or (str(dh.get("Cover_Image_Url") or "").strip() or None)
            dh_norm["_image_role"] = cov_info.get("image_role") or "illustrative_hotel_cover"
            dh_norm["_image_forensic_class"] = cov_info.get("image_forensic_class") or (str(dh.get("Phan_Loai_Phap_Y") or "").strip() or None)
            dh_norm["_has_reference_rooms"] = False
            dh_norm["_reference_room_count"] = 0
            dh_norm["_reference_rooms_preview"] = []
            dh_norm["_gia_tham_khao_vnd"] = None
            dh_norm["_an_danh_muc_int"] = _to_int_or_none(dh.get("An_Danh_Muc_Chinh")) or 0
            dh_norm["_ks_status_norm"] = _normalize_text(dh.get("KS_Trang_Thai") or "")
            dh_norm["_city_norm"] = _normalize_text(dh.get("Ten_Tinh_Thanh"))
            dh_norm["_region_norm"] = _normalize_text(dh_norm["_khu_vuc_du_lich"])
            dh_norm["_loai_hinh_norm"] = _normalize_text(dh_norm["_loai_hinh"])
            self.directory_reference_hotels.append(dh_norm)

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
            rm_tax = resolve_hotel_tax_fee_rates(r, self.system_tax_config)
            room_norm["_vat_pct"] = rm_tax["vat_pct"]
            room_norm["_service_fee_pct"] = rm_tax["service_fee_pct"]
            room_norm["_total_tax_fee_pct"] = rm_tax["total_tax_fee_pct"]
            room_norm["_tax_source"] = rm_tax["source"]
            room_norm["_ma_loai_phong"] = lp_id
            room_norm["_ma_khach_san"] = ks_id
            room_norm["_loai_hinh_raw"] = str(r.get("Loai_Hinh") or "Khách sạn").strip() or "Khách sạn"
            room_norm["_loai_hinh"] = normalize_property_type(r.get("Loai_Hinh")) or "Khách sạn"
            room_norm["_khu_vuc_du_lich"] = str(r.get("Khu_Vuc_Du_Lich") or "").strip() or None
            room_norm["_gia"] = _to_float_or_none(r.get("Gia_Hien_Tai"))
            room_norm["_gia_tham_khao_vnd"] = _to_float_or_none(r.get("Gia_Tham_Khao_VND"))
            room_norm["_url_nguon_thong_so"] = str(r.get("Url_Nguon_Thong_So") or "").strip() or None
            room_norm["_trang_thai_mo_ban"] = _normalize_text(r.get("Trang_Thai_Mo_Ban") or "") or None
            room_norm["_dien_tich"] = _to_float_or_none(r.get("Dien_Tich_M2"))
            cap_info = compute_room_capacity(r)
            room_norm["_capacity_info"] = cap_info
            room_norm["_max_adults"] = cap_info["max_adults"]
            room_norm["_max_children"] = cap_info["raw_max_children"]
            room_norm["_eff_max_children"] = cap_info["eff_max_children"]
            room_norm["_max_children_verified"] = cap_info["max_children_verified"]
            room_norm["_eff_total_cap"] = cap_info["eff_total_cap"]
            room_norm["_bed_profile"] = build_room_bed_profile(
                r,
                bed_rows=self.room_beds_by_lp.get(lp_id),
                bed_catalog_by_id=self.bed_catalog_by_id,
            )
            img_info = self.room_images_by_lp.get(lp_id) or {}
            room_norm["_image_url"] = img_info.get("image_url") or (str(r.get("Image_Url") or "").strip() or None)
            room_norm["_image_role"] = img_info.get("image_role") or (str(r.get("Vai_Tro_Anh") or "").strip() or None)
            room_norm["_image_forensic_class"] = img_info.get("image_forensic_class") or (str(r.get("Phan_Loai_Phap_Y") or "").strip() or None)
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
                bool(_to_int_or_none(r.get("Deposit_Policy_Verified")) or 0)
                if "Deposit_Policy_Verified" in r
                else True
            )
            # [BC173 Priority 6 Geo Honesty] Nhận diện tọa độ ước lượng tâm tỉnh/thành (Toa_Do_Uoc_Luong = 1)
            room_norm["_toa_do_uoc_luong"] = bool(_to_int_or_none(r.get("Toa_Do_Uoc_Luong")) or 0)
            room_norm["_muc_do_chinh_xac_toa_do"] = str(
                r.get("Muc_Do_Chinh_Xac_Toa_Do")
                or ("tinh_thanh" if room_norm["_toa_do_uoc_luong"] else "chua_xac_minh")
            ).strip()
            room_norm["_hotel_amenity_ids"] = hotel_am_ids
            room_norm["_room_amenity_ids"] = room_am_ids
            room_norm["_amenity_ids"] = combined_am_ids
            # [BC178 W3-PERF-01] Tiền chuẩn hóa thuộc tính tĩnh để tránh lặp lại hàng chục nghìn lần _normalize_text()
            room_norm["_an_danh_muc_int"] = _to_int_or_none(r.get("An_Danh_Muc_Chinh")) or 0
            room_norm["_ks_status_norm"] = _normalize_text(r.get("KS_Trang_Thai") or "active")
            room_norm["_lp_status_norm"] = _normalize_text(r.get("LP_Trang_Thai") or "active")
            room_norm["_slp_int"] = _to_int_or_none(r.get("So_Luong_Phong"))
            room_norm["_city_norm"] = _normalize_text(r.get("Ten_Tinh_Thanh"))
            room_norm["_region_norm"] = _normalize_text(room_norm["_khu_vuc_du_lich"])
            room_norm["_loai_hinh_norm"] = _normalize_text(room_norm["_loai_hinh"])
            room_norm["_bed_tags_set"] = frozenset((room_norm["_bed_profile"] or {}).get("bed_tags") or ())
            self.rooms.append(room_norm)

        # [BC178 W3-PERF-01] Phân vùng sẵn tập phòng công khai đang hoạt động theo chế độ để tăng tốc counterfactual probe
        self._bookable_active_rooms: List[Dict[str, Any]] = []
        self._reference_active_rooms: List[Dict[str, Any]] = []
        self._reference_verified_cap_rooms: List[Dict[str, Any]] = []
        for rm in self.rooms:
            if rm["_an_danh_muc_int"] == 1 or rm["_lp_status_norm"] != "active":
                continue
            if rm["_ks_status_norm"] == "active":
                lp_sale = rm.get("_trang_thai_mo_ban")
                if (not lp_sale or lp_sale == "mo_ban") and rm.get("_deposit_policy_verified", True):
                    if rm.get("So_Luong_Phong") is None or (rm["_slp_int"] is not None and rm["_slp_int"] > 0):
                        self._bookable_active_rooms.append(rm)
            elif rm["_ks_status_norm"] == "reference":
                lp_sale_ref = rm.get("_trang_thai_mo_ban")
                if lp_sale_ref in ("cho_xac_minh", "tam_dung"):
                    continue
                self._reference_active_rooms.append(rm)
                if (rm.get("_capacity_info") or {}).get("valid"):
                    self._reference_verified_cap_rooms.append(rm)

        # [BC177] Khách sạn tham khảo công khai có hạng phòng chính thức nhưng TẤT CẢ đều chưa công bố So_Nguoi_Lon_Toi_Da (NULL):
        # tuyệt đối KHÔNG lọt vào chế độ bookable, và chỉ hiển thị mức tham khảo danh mục khi duyệt reference phù hợp.
        self.unverified_capacity_reference_hotels: List[Dict[str, Any]] = []
        ref_rooms_by_hotel: Dict[int, List[Dict[str, Any]]] = {}
        for rm in self.rooms:
            if (_to_int_or_none(rm.get("An_Danh_Muc_Chinh")) or 0) == 1:
                continue
            if _normalize_text(rm.get("KS_Trang_Thai") or "") != "reference":
                continue
            if _normalize_text(rm.get("LP_Trang_Thai") or "") != "active":
                continue
            if rm.get("_trang_thai_mo_ban") in ("cho_xac_minh", "tam_dung"):
                continue
            ref_rooms_by_hotel.setdefault(rm["_ma_khach_san"], []).append(rm)

        existing_dir_ids = {h["_ma_khach_san"] for h in self.directory_reference_hotels}
        for ks_id in sorted(ref_rooms_by_hotel.keys()):
            if ks_id in existing_dir_ids:
                continue
            h_rms = ref_rooms_by_hotel[ks_id]
            if any((rm.get("_capacity_info") or {}).get("valid") for rm in h_rms):
                continue
            if not all((rm.get("_capacity_info") or {}).get("max_adults") is None for rm in h_rms):
                continue
            first_rm = h_rms[0]
            union_am = set(first_rm.get("_hotel_amenity_ids") or set())
            room_am_union: Set[int] = set()
            ref_prices: List[float] = []
            preview_list: List[Dict[str, Any]] = []
            for rm in h_rms:
                union_am |= set(rm.get("_amenity_ids") or set())
                room_am_union |= set(rm.get("_room_amenity_ids") or set())
                rp_v = _to_float_or_none(rm.get("_gia_tham_khao_vnd"))
                if rp_v is not None and rp_v > 0:
                    ref_prices.append(rp_v)
                if len(preview_list) < 6:
                    prof = rm.get("_bed_profile") or {}
                    preview_list.append({
                        "room_type_id": rm["_ma_loai_phong"],
                        "room_type_name": str(rm.get("Ten_Loai_Phong") or ""),
                        "room_category_standard": prof.get("hang_phong_chuan"),
                        "area_m2": rm.get("_dien_tich"),
                        "bed_summary_vi": str(prof.get("bed_summary_vi") or rm.get("Loai_Giuong") or "").strip(),
                        "max_adults": None,
                        "reference_price_vnd": rp_v,
                        "sale_status": rm.get("_trang_thai_mo_ban") or "tham_khao",
                        "image_url": rm.get("_image_url"),
                        "image_role": rm.get("_image_role"),
                        "image_forensic_class": rm.get("_image_forensic_class"),
                    })
            cov_info = self.hotel_covers_by_ks.get(ks_id) or {}
            entry = {
                "Ma_Khach_San": ks_id,
                "Ten_Khach_San": first_rm.get("Ten_Khach_San", ""),
                "Ma_Tinh_Thanh": first_rm.get("Ma_Tinh_Thanh"),
                "Ten_Tinh_Thanh": first_rm.get("Ten_Tinh_Thanh", ""),
                "Khu_Vuc_Du_Lich": first_rm.get("Khu_Vuc_Du_Lich"),
                "Loai_Hinh": first_rm.get("Loai_Hinh", "Khách sạn"),
                "So_Sao": first_rm.get("So_Sao"),
                "Diem_Danh_Gia": first_rm.get("Diem_Danh_Gia"),
                "So_Luong_Danh_Gia": first_rm.get("So_Luong_Danh_Gia"),
                "Vi_Do": first_rm.get("Vi_Do"),
                "Kinh_Do": first_rm.get("Kinh_Do"),
                "Toa_Do_Uoc_Luong": first_rm.get("Toa_Do_Uoc_Luong", 0),
                "Muc_Do_Chinh_Xac_Toa_Do": first_rm.get("Muc_Do_Chinh_Xac_Toa_Do"),
                "KS_Trang_Thai": "reference",
                "An_Danh_Muc_Chinh": 0,
                "_ma_khach_san": ks_id,
                "_ma_loai_phong": None,
                "_loai_hinh_raw": first_rm["_loai_hinh_raw"],
                "_loai_hinh": first_rm["_loai_hinh"],
                "_so_sao": first_rm["_so_sao"],
                "_diem_danh_gia": first_rm["_diem_danh_gia"],
                "_catalog_review_count": first_rm["_catalog_review_count"],
                "_verified_review_count": first_rm["_verified_review_count"],
                "_verified_review_avg_5": first_rm["_verified_review_avg_5"],
                "_verified_review_max_score": first_rm["_verified_review_max_score"],
                "_verified_review_scale": first_rm["_verified_review_scale"],
                "_verified_review_norm_avg": first_rm["_verified_review_norm_avg"],
                "_toa_do_uoc_luong": first_rm["_toa_do_uoc_luong"],
                "_muc_do_chinh_xac_toa_do": first_rm["_muc_do_chinh_xac_toa_do"],
                "_khu_vuc_du_lich": first_rm["_khu_vuc_du_lich"],
                "_hotel_amenity_ids": set(first_rm.get("_hotel_amenity_ids") or set()),
                "_room_amenity_ids": room_am_union,
                "_amenity_ids": union_am,
                "_image_url": cov_info.get("image_url") or first_rm.get("_image_url"),
                "_image_role": cov_info.get("image_role") or first_rm.get("_image_role") or "illustrative_hotel_cover",
                "_image_forensic_class": cov_info.get("image_forensic_class") or first_rm.get("_image_forensic_class"),
                "_has_reference_rooms": True,
                "_reference_room_count": len(h_rms),
                "_reference_rooms_preview": preview_list,
                "_gia_tham_khao_vnd": round(min(ref_prices), 2) if ref_prices else None,
                "_an_danh_muc_int": 0,
                "_ks_status_norm": "reference",
                "_city_norm": first_rm["_city_norm"],
                "_region_norm": first_rm["_region_norm"],
                "_loai_hinh_norm": first_rm["_loai_hinh_norm"],
            }
            self.unverified_capacity_reference_hotels.append(entry)

        self._last_solver_states_evaluated: int = 0
        self._landmark_cache: Dict[Tuple[Any, ...], Optional[Dict[str, Any]]] = {}
        self._landmark_cache_lock = threading.Lock()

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
            if self._late_checkout_index_src_len == len(self.active_late_checkout_bookings):
                lc_subset = self._late_checkout_by_lp_date.get((ma_loai_phong, night))
                if lc_subset:
                    lc_reserved, lc_ids, _, _ = count_active_late_checkout_rooms(
                        room_type_id=ma_loai_phong,
                        target_date=night,
                        active_late_checkout_bookings=lc_subset,
                        exclude_booking_id=eff_excl,
                    )
                else:
                    lc_reserved, lc_ids = 0, []
            else:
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
        sorted_eff_dates = self._room_price_sorted_dates.get(ma_loai_phong)
        if sorted_eff_dates is None or len(sorted_eff_dates) != len(lp_prices):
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
                pos = bisect_right(sorted_eff_dates, night) - 1
                if pos < 0:
                    return False, 0.0, 0.0, [], f"Thiếu bảng giá GIA_PHONG cho đêm {night}"
                entry = lp_prices[sorted_eff_dates[pos]]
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
        so_phong: Optional[int],
        required_amenity_ids: Set[int],
        unknown_required_amenities: List[str],
        tinh_thanh: Optional[str] = None,
        che_do: str = "bookable",
        reference_today: Optional[str] = None,
        exclude_booking_id: Optional[int] = None,
        loai_hinh: Optional[str] = None,
        ngan_sach: Optional[float] = None,
        strict_budget: bool = False,
        vi_do_diem_den: Any = None,
        kinh_do_diem_den: Any = None,
        ban_kinh_km: Optional[float] = None,
        bed_types: Optional[Sequence[str]] = None,
        bed_mode: Optional[str] = None,
        rooms_mode: str = "exact",
        budget_scope: str = "per_room_night",
        checkin: Optional[str] = None,
        checkout: Optional[str] = None,
        unknown_bed_types: Optional[Sequence[str]] = None,
        include_conditional_fit: bool = False,
        include_unknown_capacity: bool = False,
        include_conditional_extra_bed: Optional[bool] = None,
        target_hotel_ids: Optional[Set[int]] = None,
        collect_rejections: bool = True,
        price_cache: Optional[Dict[int, Tuple[bool, float, float, List[Dict[str, Any]], str]]] = None,
        availability_cache: Optional[Dict[Tuple[int, int, int], Dict[str, Any]]] = None,
        distance_cache: Optional[Dict[Tuple[int, float, float], Optional[float]]] = None,
        budget_includes_tax: bool = False,
    ) -> Tuple[List[Dict[str, Any]], List[Dict[str, Any]]]:
        """
        Lọc ứng viên đáp ứng đủ điều kiện cứng (trước xếp hạng): hoạt động, loại hình,
        giá/ngân sách, sức chứa (fix AI-03: NULL So_Tre_Em_Toi_Da = 0, tôn trọng Tong_Suc_Chua_Toi_Da),
        cấu hình giường bắt buộc (`bed_mode='required'`), tồn phòng 2 chiều `#96` trên mọi đêm,
        tiện nghi bắt buộc, bán kính tọa độ xác minh và giải tổ hợp phòng đồng nhất / không đồng nhất.
        """
        candidates: List[Dict[str, Any]] = []
        rejected: List[Dict[str, Any]] = []
        self._last_solver_states_evaluated = 0

        if unknown_required_amenities:
            return [], [
                {
                    "ma_loai_phong": None,
                    "filter_key": "required_amenities",
                    "unknown_amenities": list(unknown_required_amenities),
                    "ly_do_loai": f"Tiện nghi bắt buộc không tồn tại trong hệ thống: {', '.join(unknown_required_amenities)}",
                }
            ]

        req_bed_list = list(bed_types or [])
        eff_bed_mode = normalize_bed_mode(bed_mode, bool(req_bed_list))
        if unknown_bed_types and eff_bed_mode == "required":
            return [], [
                {
                    "ma_loai_phong": None,
                    "filter_key": "bed_type",
                    "unknown_bed_types": list(unknown_bed_types),
                    "ly_do_loai": f"Loại giường yêu cầu chưa có trong danh mục chuẩn: {', '.join(unknown_bed_types)}",
                }
            ]

        eff_rooms_mode = "auto" if (so_phong is None or _normalize_text(rooms_mode) == "auto") else "exact"
        eff_rooms_int = max(1, int(so_phong or 1))
        is_multi_or_auto = (eff_rooms_mode == "auto" or eff_rooms_int > 1)

        city_filter = _normalize_text(tinh_thanh)
        prop_filter = normalize_property_type(loai_hinh)
        prop_filter_norm = _normalize_text(prop_filter) if prop_filter else ""

        radius_val = _to_float_or_none(ban_kinh_km) if ban_kinh_km is not None and str(ban_kinh_km).strip() != "" else None
        dest_lat_f: Optional[float] = None
        dest_lng_f: Optional[float] = None
        radius_active = False
        if radius_val is not None and radius_val > 0 and vi_do_diem_den is not None and kinh_do_diem_den is not None:
            dest_chk = kiem_tra_toa_do(vi_do_diem_den, kinh_do_diem_den)
            if dest_chk["hop_le"]:
                dest_lat_f = float(dest_chk["vi_do"])
                dest_lng_f = float(dest_chk["kinh_do"])
                radius_active = True

        target_ks_status = "reference" if che_do == "reference" else "active"
        is_live_mysql = (self.catalog_data.get("source_type") == "mysql")
        today_ymd = reference_today.strip() if (reference_today and str(reference_today).strip()) else get_business_today_ymd()

        if che_do != "reference" and is_live_mysql and stay_nights and stay_nights[0] < today_ymd:
            return [], [
                {
                    "ma_loai_phong": None,
                    "filter_key": "dates",
                    "ly_do_loai": f"Ngày nhận phòng ({stay_nights[0]}) nằm trong quá khứ (< {today_ymd}); không hỗ trợ đặt phòng trực tuyến.",
                }
            ]

        eff_checkin = checkin or (stay_nights[0] if stay_nights else None)
        eff_checkout = checkout
        if not eff_checkout and stay_nights:
            d_last = _parse_date(stay_nights[-1])
            if d_last is not None:
                eff_checkout = (d_last + timedelta(days=1)).strftime("%Y-%m-%d")
        nights_cnt = max(1, len(stay_nights))
        bookable_flag = (che_do != "reference")
        # Hợp đồng BC178: chế độ đặt trực tuyến (bookable) TUYỆT ĐỐI không bật conditional_total_only hoặc unknown_capacity
        # [BC182 RCA-1] Riêng conditional_extra_bed (phòng đã xác minh max_adults + Cho_Phep_Giuong_Phu=1) chỉ bật khi include_conditional_fit=True
        eff_include_conditional = bool(include_conditional_fit and not bookable_flag)
        eff_include_cond_extra_bed = bool(
            include_conditional_extra_bed
            if include_conditional_extra_bed is not None
            else include_conditional_fit
        )
        eff_include_unknown = bool(include_unknown_capacity and not bookable_flag)

        # Giai đoạn 1: Lọc ở cấp khách sạn & mức sẵn sàng cơ bản của từng loại phòng
        hotel_eligible_rooms: Dict[int, List[Dict[str, Any]]] = {}
        eff_excl_cache = (
            max(0, _to_int_or_none(exclude_booking_id) or 0)
            if exclude_booking_id is not None
            else self.default_exclude_booking_id
        )
        if not collect_rejections:
            if bookable_flag:
                room_pool = self._bookable_active_rooms
            elif not eff_include_conditional and not eff_include_unknown:
                room_pool = self._reference_verified_cap_rooms
            else:
                room_pool = self._reference_active_rooms
        else:
            room_pool = self.rooms

        for r in room_pool:
            lp_id = r["_ma_loai_phong"]
            ks_id_row = int(r["_ma_khach_san"])
            if target_hotel_ids is not None and ks_id_row not in target_hotel_ids:
                continue
            ks_status = r["_ks_status_norm"]
            if collect_rejections:
                lp_status = r["_lp_status_norm"]
                if r["_an_danh_muc_int"] == 1:
                    rejected.append({"ma_loai_phong": lp_id, "filter_key": "hidden_demo", "ly_do_loai": "Cơ sở lưu trú đã ẩn khỏi danh mục công khai"})
                    continue
                if ks_status != target_ks_status or lp_status != "active":
                    rejected.append({"ma_loai_phong": lp_id, "filter_key": "mode_status", "ly_do_loai": "Cơ sở lưu trú hoặc loại phòng không thuộc chế độ tìm kiếm hiện tại"})
                    continue
                lp_sale_status = r.get("_trang_thai_mo_ban")
                if bookable_flag and lp_sale_status and lp_sale_status != "mo_ban":
                    rejected.append({
                        "ma_loai_phong": lp_id,
                        "filter_key": "sale_status",
                        "ly_do_loai": f"Loại phòng chỉ mang tính tham khảo / chưa mở bán trực tuyến ({lp_sale_status})",
                    })
                    continue
                if (not bookable_flag) and lp_sale_status in ("cho_xac_minh", "tam_dung"):
                    rejected.append({
                        "ma_loai_phong": lp_id,
                        "filter_key": "sale_status",
                        "ly_do_loai": f"Loại phòng đang chờ xác minh hoặc tạm dừng, không hiển thị công khai ({lp_sale_status})",
                    })
                    continue
                if bookable_flag and not r.get("_deposit_policy_verified", True):
                    rejected.append({
                        "ma_loai_phong": lp_id,
                        "filter_key": "deposit_policy",
                        "ly_do_loai": "Cơ sở lưu trú chưa mở đặt phòng trực tuyến",
                    })
                    continue
                if bookable_flag and r.get("So_Luong_Phong") is not None:
                    slp_val = r["_slp_int"]
                    if slp_val is None or slp_val <= 0:
                        rejected.append({
                            "ma_loai_phong": lp_id,
                            "filter_key": "room_count_invalid",
                            "ly_do_loai": "Loại phòng không có số lượng phòng hoạt động hợp lệ",
                        })
                        continue

            if city_filter:
                room_city = r["_city_norm"]
                room_region = r["_region_norm"]
                city_ok = (city_filter in room_city or room_city in city_filter) or (
                    bool(room_region) and (city_filter in room_region or room_region in city_filter)
                )
                if not city_ok:
                    if collect_rejections:
                        rejected.append({"ma_loai_phong": lp_id, "filter_key": "city", "ly_do_loai": "Không thuộc tỉnh/thành phố yêu cầu"})
                    continue

            if prop_filter_norm:
                if r["_loai_hinh_norm"] != prop_filter_norm:
                    if collect_rejections:
                        room_prop = r.get("_loai_hinh") or "Khách sạn"
                        rejected.append({
                            "ma_loai_phong": lp_id,
                            "filter_key": "property_type",
                            "room_property_type": room_prop,
                            "ly_do_loai": f"Loại hình ({room_prop}) không khớp yêu cầu ({prop_filter})",
                        })
                    continue

            # Kiểm tra bán kính tọa độ xác minh (Toa_Do_Uoc_Luong = 0) TRƯỚC xếp hạng & trước giải tổ hợp
            pre_dist_km: Optional[float] = None
            if radius_active and dest_lat_f is not None and dest_lng_f is not None and radius_val is not None:
                if r.get("_toa_do_uoc_luong"):
                    if collect_rejections:
                        rejected.append({
                            "ma_loai_phong": lp_id,
                            "filter_key": "radius",
                            "ma_ly_do": "estimated_coordinates_excluded",
                            "is_estimated_coords": True,
                            "ly_do_loai": "Chỗ nghỉ chỉ có vị trí ước lượng theo khu vực, không tính trong lọc bán kính chính xác",
                        })
                    continue
                if distance_cache is not None:
                    d_key = (ks_id_row, dest_lat_f, dest_lng_f)
                    if d_key in distance_cache:
                        pre_dist_km = distance_cache[d_key]
                    else:
                        pre_dist_km = tinh_khoang_cach_haversine(
                            vi_do_diem_den=dest_lat_f,
                            kinh_do_diem_den=dest_lng_f,
                            vi_do_khach_san=r.get("Vi_Do"),
                            kinh_do_khach_san=r.get("Kinh_Do"),
                            so_chu_so_thap_phan=4,
                            raise_on_error=False,
                        )
                        distance_cache[d_key] = pre_dist_km
                else:
                    pre_dist_km = tinh_khoang_cach_haversine(
                        vi_do_diem_den=dest_lat_f,
                        kinh_do_diem_den=dest_lng_f,
                        vi_do_khach_san=r.get("Vi_Do"),
                        kinh_do_khach_san=r.get("Kinh_Do"),
                        so_chu_so_thap_phan=4,
                        raise_on_error=False,
                    )
                if pre_dist_km is None:
                    if collect_rejections:
                        rejected.append({
                            "ma_loai_phong": lp_id,
                            "filter_key": "radius",
                            "ma_ly_do": "missing_coordinates",
                            "ly_do_loai": "Chỗ nghỉ chưa có tọa độ chính xác để tính bán kính",
                        })
                    continue
                if pre_dist_km > radius_val:
                    if collect_rejections:
                        rejected.append({
                            "ma_loai_phong": lp_id,
                            "filter_key": "radius",
                            "ma_ly_do": "radius_exceeded",
                            "distance_km": round(pre_dist_km, 2),
                            "ly_do_loai": f"Cách điểm đã chọn {round(pre_dist_km, 2)} km (vượt bán kính {radius_val:g} km)",
                        })
                    continue

            # Kiểm tra giá 1 phòng qua mọi đêm lưu trú (tái sử dụng bộ nhớ đệm trong cùng request)
            if not bookable_flag:
                avg_gia, one_room_stay_total, nightly_breakdown = None, None, []
            else:
                if price_cache is not None and lp_id in price_cache:
                    price_ok, avg_gia, one_room_stay_total, nightly_breakdown, price_msg = price_cache[lp_id]
                else:
                    price_res = self._check_room_prices(lp_id, stay_nights, 1, r["_gia"])
                    if price_cache is not None:
                        price_cache[lp_id] = price_res
                    price_ok, avg_gia, one_room_stay_total, nightly_breakdown, price_msg = price_res
                if not price_ok:
                    if collect_rejections:
                        rejected.append({"ma_loai_phong": lp_id, "filter_key": "price_missing", "ly_do_loai": price_msg})
                    continue

            # Kiểm tra sức chứa 4 trạng thái chuẩn BC178 (VERIFIED_FIT / CONDITIONAL_FIT / UNKNOWN_CAPACITY / NOT_FIT)
            # AI-03 & BC178: NULL So_Tre_Em_Toi_Da = 0 khi max_adults != NULL; KHÔNG BAO GIỜ đưa CONDITIONAL_FIT/UNKNOWN_CAPACITY vào bookable!
            cap_info = r.get("_capacity_info") or compute_room_capacity(r)
            if not cap_info["valid"]:
                cap_fit = classify_room_capacity_fit(
                    r,
                    adults=so_nguoi_lon,
                    children=so_tre_em,
                    rooms=eff_rooms_int if eff_rooms_mode == "exact" else 1,
                )
                cap_state = cap_fit["capacity_fit_state"]
                if bookable_flag:
                    rejected.append({
                        "ma_loai_phong": lp_id,
                        "ma_khach_san": int(r["_ma_khach_san"]),
                        "filter_key": "capacity_unverified" if cap_state != CAPACITY_NOT_FIT else "capacity",
                        "capacity_fit_state": cap_state,
                        "reason_code": cap_fit["reason_code"],
                        "ly_do_loai": (
                            "Chưa công bố giới hạn người lớn từ nguồn chính thức (không cho phép đặt trực tuyến ngay)"
                            if cap_state != CAPACITY_NOT_FIT
                            else "Không đủ sức chứa theo tổng sức chứa tối đa"
                        ),
                    })
                    continue

                # Chế độ reference: kiểm tra tiện nghi bắt buộc & giường bắt buộc trước khi giữ CONDITIONAL_FIT / UNKNOWN_CAPACITY
                if required_amenity_ids and not required_amenity_ids.issubset(r["_amenity_ids"]):
                    missing = [self.amenities_by_id[aid] for aid in sorted(required_amenity_ids - r["_amenity_ids"])]
                    rejected.append({
                        "ma_loai_phong": lp_id,
                        "filter_key": "required_amenities",
                        "missing_amenities": missing,
                        "ly_do_loai": f"Thiếu tiện nghi bắt buộc: {', '.join(missing)}",
                    })
                    continue

                bed_ok_nv, bed_score_nv = evaluate_single_room_bed_match(r.get("_bed_profile") or {}, req_bed_list)
                if req_bed_list and eff_bed_mode == "required" and not bed_ok_nv:
                    rejected.append({
                        "ma_loai_phong": lp_id,
                        "filter_key": "bed_type",
                        "room_bed_tags": (r.get("_bed_profile") or {}).get("bed_tags", []),
                        "ly_do_loai": f"Cấu hình giường ({(r.get('_bed_profile') or {}).get('bed_summary_vi') or 'chưa rõ'}) không khớp yêu cầu",
                    })
                    continue

                # [BC179 S12 + W3B] Under strict_budget=True & max_price > 0, exclude null/non-positive or over-budget reference rooms
                if strict_budget and ngan_sach is not None and ngan_sach > 0:
                    g_ref_nv = _to_float_or_none(r.get("_gia_tham_khao_vnd"))
                    if g_ref_nv is None or g_ref_nv <= 0:
                        if collect_rejections:
                            rejected.append({
                                "ma_loai_phong": lp_id,
                                "ma_khach_san": int(r["_ma_khach_san"]),
                                "filter_key": "budget",
                                "avg_price_vnd": None,
                                "ly_do_loai": f"Chưa có giá xác minh/tham chiếu để đối chiếu ngân sách tối đa ({_format_vnd_vi(ngan_sach)})",
                            })
                        continue
                    h_tax_nv = float(r.get("_total_tax_fee_pct") or 0.0)
                    if _is_per_room_night_scope(budget_scope):
                        p_ref_eval_nv = compute_evaluated_stay_cost_vnd(
                            float(g_ref_nv),
                            bool(budget_includes_tax),
                            h_tax_nv,
                        )
                        over_b_nv = (p_ref_eval_nv is None or p_ref_eval_nv > float(ngan_sach) + 1e-6)
                    else:
                        b_lim_nv = _strict_budget_limit_total_stay(ngan_sach, budget_scope, eff_rooms_int, nights_cnt)
                        p_ref_stay_nv = float(g_ref_nv) * max(1, eff_rooms_int) * nights_cnt
                        p_ref_eval_nv = compute_evaluated_stay_cost_vnd(
                            p_ref_stay_nv,
                            bool(budget_includes_tax),
                            h_tax_nv,
                        )
                        over_b_nv = (b_lim_nv is not None and (p_ref_eval_nv is None or p_ref_eval_nv > b_lim_nv + 1e-6))
                    if over_b_nv:
                        if collect_rejections:
                            rejected.append({
                                "ma_loai_phong": lp_id,
                                "ma_khach_san": int(r["_ma_khach_san"]),
                                "filter_key": "budget",
                                "avg_price_vnd": float(g_ref_nv),
                                "ly_do_loai": f"Giá tham chiếu vượt ngân sách tối đa ({_format_vnd_vi(ngan_sach)})",
                            })
                        continue

                if cap_state == CAPACITY_CONDITIONAL_FIT and eff_include_conditional:
                    cand_nv = dict(r)
                    cand_nv["_combo"] = None
                    cand_nv["_cap_fit"] = cap_fit
                    cand_nv["_capacity_fit_state"] = CAPACITY_CONDITIONAL_FIT
                    cand_nv["_capacity_fit_rank"] = 2
                    cand_nv["_capacity_fit_badge_vi"] = CAPACITY_FIT_META[CAPACITY_CONDITIONAL_FIT]["capacity_fit_badge_vi"]
                    cand_nv["_requires_adult_limit_confirmation"] = True
                    cand_nv["_allow_instant_booking"] = False
                    cand_nv["_allocation_mode"] = "single_room" if eff_rooms_int == 1 else "multi_room_homogeneous"
                    cand_nv["_is_multi_room_combo"] = (eff_rooms_int > 1)
                    cand_nv["_rooms_count"] = eff_rooms_int
                    cand_nv["_gia"] = None
                    cand_nv["_per_night_total_vnd"] = None
                    cand_nv["_tong_tien_phong"] = None
                    cand_nv["_nightly_breakdown"] = []
                    cand_nv["_ton_phong_toi_thieu"] = None
                    cand_nv["_ton_phong_tho_toi_thieu"] = None
                    cand_nv["_late_checkout_by_date"] = {}
                    cand_nv["_late_checkout_reserved_max"] = 0
                    cand_nv["_late_checkout_holding_booking_ids"] = []
                    cand_nv["_trang_thai_ks"] = ks_status
                    cand_nv["_bookable"] = False
                    cand_nv["_precomputed_distance_km"] = pre_dist_km
                    cand_nv["_bed_match_score"] = bed_score_nv
                    cand_nv["_is_directory_reference_only"] = False
                    candidates.append(cand_nv)
                    continue

                if cap_state == CAPACITY_UNKNOWN_CAPACITY and eff_include_unknown:
                    cand_nv = dict(r)
                    cand_nv["_combo"] = None
                    cand_nv["_cap_fit"] = cap_fit
                    cand_nv["_capacity_fit_state"] = CAPACITY_UNKNOWN_CAPACITY
                    cand_nv["_capacity_fit_rank"] = 3
                    cand_nv["_capacity_fit_badge_vi"] = CAPACITY_FIT_META[CAPACITY_UNKNOWN_CAPACITY]["capacity_fit_badge_vi"]
                    cand_nv["_requires_adult_limit_confirmation"] = True
                    cand_nv["_allow_instant_booking"] = False
                    cand_nv["_allocation_mode"] = "single_room" if eff_rooms_int == 1 else "multi_room_homogeneous"
                    cand_nv["_is_multi_room_combo"] = (eff_rooms_int > 1)
                    cand_nv["_rooms_count"] = eff_rooms_int
                    cand_nv["_gia"] = None
                    cand_nv["_per_night_total_vnd"] = None
                    cand_nv["_tong_tien_phong"] = None
                    cand_nv["_nightly_breakdown"] = []
                    cand_nv["_ton_phong_toi_thieu"] = None
                    cand_nv["_ton_phong_tho_toi_thieu"] = None
                    cand_nv["_late_checkout_by_date"] = {}
                    cand_nv["_late_checkout_reserved_max"] = 0
                    cand_nv["_late_checkout_holding_booking_ids"] = []
                    cand_nv["_trang_thai_ks"] = ks_status
                    cand_nv["_bookable"] = False
                    cand_nv["_precomputed_distance_km"] = pre_dist_km
                    cand_nv["_bed_match_score"] = bed_score_nv
                    cand_nv["_is_directory_reference_only"] = False
                    candidates.append(cand_nv)
                    continue

                if cap_state == CAPACITY_NOT_FIT:
                    rejected.append({
                        "ma_loai_phong": lp_id,
                        "ma_khach_san": int(r["_ma_khach_san"]),
                        "filter_key": "capacity",
                        "capacity_fit_state": CAPACITY_NOT_FIT,
                        "reason_code": cap_fit["reason_code"],
                        "ly_do_loai": f"Không đủ sức chứa (tổng tối đa {cap_fit['effective_total']} khách)",
                    })
                else:
                    rejected.append({
                        "ma_loai_phong": lp_id,
                        "ma_khach_san": int(r["_ma_khach_san"]),
                        "filter_key": "capacity_unverified",
                        "capacity_fit_state": cap_state,
                        "reason_code": cap_fit["reason_code"],
                        "ly_do_loai": (
                            "Phù hợp có điều kiện — cần xác nhận giới hạn người lớn (chưa bật include_conditional_fit)"
                            if cap_state == CAPACITY_CONDITIONAL_FIT
                            else "Chưa công bố sức chứa từ nguồn chính thức (chỉ tham khảo)"
                        ),
                    })
                continue

            # Kiểm tra tiện nghi bắt buộc
            if required_amenity_ids and not required_amenity_ids.issubset(r["_amenity_ids"]):
                missing = [self.amenities_by_id[aid] for aid in sorted(required_amenity_ids - r["_amenity_ids"])]
                rejected.append({
                    "ma_loai_phong": lp_id,
                    "filter_key": "required_amenities",
                    "missing_amenities": missing,
                    "ly_do_loai": f"Thiếu tiện nghi bắt buộc: {', '.join(missing)}",
                })
                continue

            # Kiểm tra tồn phòng cơ bản (>= 1 phòng khả dụng trên MỌI đêm đã trừ #96)
            if not bookable_flag:
                min_avail = None
                raw_min_avail = None
                lc_by_date: Dict[str, int] = {}
                lc_holding_ids: List[int] = []
                inv_eval = None
            else:
                if availability_cache is not None:
                    av_key = (lp_id, 1, eff_excl_cache)
                    inv_eval = availability_cache.get(av_key)
                    if inv_eval is None:
                        inv_eval = self.evaluate_room_availability(
                            lp_id,
                            stay_nights,
                            1,
                            exclude_booking_id=exclude_booking_id,
                        )
                        availability_cache[av_key] = inv_eval
                else:
                    inv_eval = self.evaluate_room_availability(
                        lp_id,
                        stay_nights,
                        1,
                        exclude_booking_id=exclude_booking_id,
                    )
                if not inv_eval["available"]:
                    if collect_rejections:
                        rejected.append({
                            "ma_loai_phong": lp_id,
                            "filter_key": "inventory",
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
                # Khi stay_nights rỗng (không truyền ngày) -> dùng So_Luong_Phong làm giới hạn tồn phòng hợp lý cho bộ giải tổ hợp
                if min_avail is None:
                    slp_cap = _to_int_or_none(r.get("So_Luong_Phong"))
                    min_avail = max(1, slp_cap) if slp_cap is not None and slp_cap > 0 else 20

            # Nhánh K == 1 tường minh (rooms_mode='exact', so_phong=1): giữ chi tiết từng lý do loại bỏ chính xác 100%
            if not is_multi_or_auto:
                if strict_budget and ngan_sach is not None and ngan_sach > 0:
                    b_lim_k1 = _strict_budget_limit_total_stay(ngan_sach, budget_scope, 1, nights_cnt)
                    h_tax_k1 = float(r.get("_total_tax_fee_pct") or 0.0)
                    if _is_per_room_night_scope(budget_scope):
                        # BC181 Official FE05 Decision: per_room_night = MAX CAP PER INDIVIDUAL ROOM PER NIGHT (never stay average!)
                        if bookable_flag:
                            probe_r = {
                                "_nightly_breakdown": nightly_breakdown,
                                "_gia": avg_gia,
                                "_one_room_stay_total": one_room_stay_total,
                            }
                            over_b = not _room_passes_per_room_night_cap(
                                probe_r,
                                float(ngan_sach),
                                nights_cnt,
                                True,
                                bool(budget_includes_tax),
                                h_tax_k1,
                            )
                            rej_avg_k1 = _room_max_night_pre_tax(probe_r, nights_cnt, True) or avg_gia
                        else:
                            g_ref_k1 = _to_float_or_none(r.get("_gia_tham_khao_vnd"))
                            if g_ref_k1 is not None and g_ref_k1 > 0:
                                p_eval_rn = compute_evaluated_stay_cost_vnd(
                                    float(g_ref_k1), bool(budget_includes_tax), h_tax_k1
                                )
                                over_b = (p_eval_rn is None or p_eval_rn > float(ngan_sach) + 1e-6)
                                rej_avg_k1 = float(g_ref_k1)
                            else:
                                over_b = True
                                rej_avg_k1 = None
                    elif bookable_flag:
                        p_eval_k1 = compute_evaluated_stay_cost_vnd(
                            one_room_stay_total, bool(budget_includes_tax), h_tax_k1
                        )
                        over_b = (b_lim_k1 is not None and (p_eval_k1 is None or p_eval_k1 > b_lim_k1 + 1e-6))
                        rej_avg_k1 = avg_gia
                    else:
                        # [BC179 S12 + W3B] Under strict_budget=True & max_price > 0, reference rooms MUST have positive price <= ceiling
                        g_ref_k1 = _to_float_or_none(r.get("_gia_tham_khao_vnd"))
                        if g_ref_k1 is not None and g_ref_k1 > 0 and b_lim_k1 is not None:
                            p_eval_k1 = compute_evaluated_stay_cost_vnd(
                                float(g_ref_k1) * nights_cnt, bool(budget_includes_tax), h_tax_k1
                            )
                            over_b = (p_eval_k1 is None or p_eval_k1 > b_lim_k1 + 1e-6)
                            rej_avg_k1 = float(g_ref_k1)
                        else:
                            over_b = True
                            rej_avg_k1 = None
                    if over_b:
                        if collect_rejections:
                            rejected.append({
                                "ma_loai_phong": lp_id,
                                "ma_khach_san": int(r["_ma_khach_san"]),
                                "filter_key": "budget",
                                "avg_price_vnd": rej_avg_k1,
                                "ly_do_loai": f"Giá phòng vượt ngân sách tối đa ({_format_vnd_vi(ngan_sach)}/đêm)",
                            })
                        continue

                max_adults = _to_int_or_none(cap_info.get("max_adults")) or 0
                eff_max_children = _to_int_or_none(cap_info.get("eff_max_children")) or 0
                eff_total_cap = _to_int_or_none(cap_info.get("eff_total_cap")) or 0
                if (
                    max_adults < so_nguoi_lon
                    or eff_max_children < so_tre_em
                    or eff_total_cap < (so_nguoi_lon + so_tre_em)
                ):
                    eb_cap_fit: Optional[Dict[str, Any]] = None
                    if (
                        eff_include_cond_extra_bed
                        and bool(_to_int_or_none(r.get("Cho_Phep_Giuong_Phu")) or 0)
                        and max_adults >= so_nguoi_lon
                        and eff_max_children >= so_tre_em
                    ):
                        cand_eb_fit = classify_room_capacity_fit(
                            r,
                            adults=so_nguoi_lon,
                            children=so_tre_em,
                            rooms=1,
                        )
                        if (
                            cand_eb_fit.get("capacity_fit_state") == CAPACITY_CONDITIONAL_FIT
                            and cand_eb_fit.get("reason_code") == "conditional_extra_bed"
                        ):
                            eb_cap_fit = cand_eb_fit

                    if eb_cap_fit is not None:
                        bed_ok_eb, bed_score_eb = evaluate_single_room_bed_match(r.get("_bed_profile") or {}, req_bed_list)
                        if req_bed_list and eff_bed_mode == "required" and not bed_ok_eb:
                            rejected.append({
                                "ma_loai_phong": lp_id,
                                "filter_key": "bed_type",
                                "room_bed_tags": (r.get("_bed_profile") or {}).get("bed_tags", []),
                                "ly_do_loai": f"Cấu hình giường ({(r.get('_bed_profile') or {}).get('bed_summary_vi') or 'chưa rõ'}) không khớp yêu cầu",
                            })
                            continue
                        cand_eb = dict(r)
                        cand_eb["_combo"] = None
                        cand_eb["_cap_fit"] = eb_cap_fit
                        cand_eb["_capacity_fit_state"] = CAPACITY_CONDITIONAL_FIT
                        cand_eb["_capacity_fit_rank"] = 2
                        cand_eb["_capacity_fit_badge_vi"] = CAPACITY_FIT_META[CAPACITY_CONDITIONAL_FIT]["capacity_fit_badge_vi"]
                        cand_eb["_requires_adult_limit_confirmation"] = False
                        cand_eb["_allow_instant_booking"] = False
                        cand_eb["_extra_bed_required"] = True
                        cand_eb["_extra_bed_fee_vnd"] = eb_cap_fit.get("extra_bed_fee_vnd")
                        cand_eb["_effective_total_with_extra_bed"] = eb_cap_fit.get("effective_total_with_extra_bed")
                        cand_eb["_allocation_mode"] = "single_room"
                        cand_eb["_is_multi_room_combo"] = False
                        cand_eb["_rooms_count"] = 1
                        cand_eb["_gia"] = avg_gia
                        cand_eb["_one_room_stay_total"] = one_room_stay_total
                        cand_eb["_per_night_total_vnd"] = avg_gia
                        cand_eb["_tong_tien_phong"] = one_room_stay_total
                        cand_eb["_nightly_breakdown"] = nightly_breakdown
                        cand_eb["_ton_phong_toi_thieu"] = min_avail if (stay_nights or not bookable_flag) else None
                        cand_eb["_ton_phong_tho_toi_thieu"] = raw_min_avail
                        cand_eb["_late_checkout_by_date"] = lc_by_date
                        cand_eb["_late_checkout_reserved_max"] = max(lc_by_date.values(), default=0) if lc_by_date else 0
                        cand_eb["_late_checkout_holding_booking_ids"] = lc_holding_ids
                        cand_eb["_trang_thai_ks"] = ks_status
                        cand_eb["_bookable"] = bookable_flag
                        cand_eb["_precomputed_distance_km"] = pre_dist_km
                        cand_eb["_bed_match_score"] = bed_score_eb
                        cand_eb["_is_directory_reference_only"] = False
                        candidates.append(cand_eb)
                        continue

                    rejected.append({
                        "ma_loai_phong": lp_id,
                        "filter_key": "capacity",
                        "max_adults": max_adults,
                        "max_children": cap_info["raw_max_children"],
                        "eff_max_children": eff_max_children,
                        "eff_total_cap": eff_total_cap,
                        "ly_do_loai": (
                            f"Không đủ sức chứa ({max_adults} người lớn, {eff_max_children} trẻ em, "
                            f"tổng tối đa {eff_total_cap} khách)"
                        ),
                    })
                    continue

                bed_ok, bed_score = evaluate_single_room_bed_match(r.get("_bed_profile") or {}, req_bed_list)
                if req_bed_list and eff_bed_mode == "required" and not bed_ok:
                    rejected.append({
                        "ma_loai_phong": lp_id,
                        "filter_key": "bed_type",
                        "room_bed_tags": (r.get("_bed_profile") or {}).get("bed_tags", []),
                        "ly_do_loai": f"Cấu hình giường ({(r.get('_bed_profile') or {}).get('bed_summary_vi') or 'chưa rõ'}) không khớp yêu cầu",
                    })
                    continue

            room_ready = dict(r)
            room_ready["_gia"] = avg_gia
            room_ready["_one_room_stay_total"] = one_room_stay_total
            room_ready["_tong_tien_phong"] = one_room_stay_total
            room_ready["_nightly_breakdown"] = nightly_breakdown
            room_ready["_ton_phong_toi_thieu"] = min_avail if (stay_nights or not bookable_flag) else (None if not is_multi_or_auto else min_avail)
            room_ready["_ton_phong_tho_toi_thieu"] = raw_min_avail
            room_ready["_late_checkout_by_date"] = lc_by_date
            room_ready["_late_checkout_reserved_max"] = max(lc_by_date.values(), default=0) if lc_by_date else 0
            room_ready["_late_checkout_holding_booking_ids"] = lc_holding_ids
            room_ready["_trang_thai_ks"] = ks_status
            room_ready["_bookable"] = bookable_flag
            room_ready["_precomputed_distance_km"] = pre_dist_km
            hotel_eligible_rooms.setdefault(int(r["_ma_khach_san"]), []).append(room_ready)

        # Giai đoạn 2: Chạy Thuật toán tối ưu tổ hợp phòng (K=1, K=2..6 Branch-and-Bound, K=7..20 Greedy-DP, auto)
        total_solver_states = 0
        req_room_bed_set: Set[str] = (
            {t for t in req_bed_list if t not in ("large_group", "multi_bed")}
            if (req_bed_list and eff_bed_mode == "required")
            else set()
        )
        for ks_id in sorted(hotel_eligible_rooms.keys()):
            h_rooms = hotel_eligible_rooms[ks_id]
            lc_recorded_lp_ids: Set[int] = set()
            if collect_rejections and bookable_flag and stay_nights and eff_rooms_mode == "exact" and eff_rooms_int >= 2:
                # Ghi nhận minh bạch từng loại phòng bị chặn bởi #96 khi khách yêu cầu đúng K phòng cùng loại
                for hr in h_rooms:
                    hr_lp_id = int(hr["_ma_loai_phong"])
                    if availability_cache is not None:
                        av_req_key = (hr_lp_id, eff_rooms_int, eff_excl_cache)
                        ev_req = availability_cache.get(av_req_key)
                        if ev_req is None:
                            ev_req = self.evaluate_room_availability(
                                hr_lp_id,
                                stay_nights,
                                eff_rooms_int,
                                exclude_booking_id=exclude_booking_id,
                            )
                            availability_cache[av_req_key] = ev_req
                    else:
                        ev_req = self.evaluate_room_availability(
                            hr_lp_id,
                            stay_nights,
                            eff_rooms_int,
                            exclude_booking_id=exclude_booking_id,
                        )
                    if ev_req["late_checkout_blocked"]:
                        lc_recorded_lp_ids.add(hr_lp_id)
                        rejected.append({
                            "ma_loai_phong": hr_lp_id,
                            "ma_khach_san": ks_id,
                            "filter_key": "inventory",
                            "ly_do_loai": ev_req["message"],
                            "ma_ly_do": ev_req["reason"],
                            "ngay_chan": ev_req["blocking_date"],
                            "raw_min_available": ev_req["raw_min_available"],
                            "effective_min_available": ev_req["min_available"],
                            "late_checkout_reserved_on_blocking_date": ev_req["late_checkout_reserved_on_blocking_date"],
                            "late_checkout_blocked": True,
                            "late_checkout_holding_booking_ids": ev_req["late_checkout_holding_booking_ids"],
                        })

            # [BC178 W3-PERF-01 + BC180 WP2] Rút gọn trước phòng theo nhãn giường bắt buộc (PRIMARY_BED_ALTERNATIVES = OR, structural = AND)
            h_rooms_for_solver = h_rooms
            if req_room_bed_set:
                req_primary_beds = req_room_bed_set & PRIMARY_BED_ALTERNATIVES
                req_struct_beds = req_room_bed_set - PRIMARY_BED_ALTERNATIVES
                if req_primary_beds:
                    h_rooms_for_solver = [
                        hr for hr in h_rooms
                        if hr["_bed_tags_set"] & req_primary_beds
                    ]
                else:
                    h_rooms_for_solver = [
                        hr for hr in h_rooms
                        if hr["_bed_tags_set"] & req_struct_beds
                    ]
                if h_rooms_for_solver:
                    union_bed_tags: Set[str] = set()
                    for hr in h_rooms_for_solver:
                        union_bed_tags.update(hr["_bed_tags_set"])
                    if req_primary_beds and not (union_bed_tags & req_primary_beds):
                        h_rooms_for_solver = []
                    elif req_struct_beds and not req_struct_beds.issubset(union_bed_tags):
                        h_rooms_for_solver = []

            h_tax_pct = float(h_rooms[0].get("_total_tax_fee_pct") or 0.0) if h_rooms else 0.0
            if h_rooms_for_solver:
                combos, states = solve_hotel_room_combinations(
                    hotel_rooms=h_rooms_for_solver,
                    adults=so_nguoi_lon,
                    children=so_tre_em,
                    rooms=None if eff_rooms_mode == "auto" else eff_rooms_int,
                    rooms_mode=eff_rooms_mode,
                    nights=nights_cnt,
                    requested_bed_types=req_bed_list,
                    bed_mode=eff_bed_mode,
                    strict_budget=bool(strict_budget),
                    budget_val=ngan_sach,
                    budget_scope=budget_scope,
                    checkin=eff_checkin,
                    checkout=eff_checkout,
                    bookable=bookable_flag,
                    max_states_per_hotel=2000,
                    budget_includes_tax=bool(budget_includes_tax),
                    hotel_tax_fee_pct=h_tax_pct,
                )
            else:
                combos, states = [], 0
            total_solver_states += states

            if combos:
                for combo in combos:
                    prim = combo["primary_room"]
                    cand = dict(prim)
                    cand["_combo"] = combo
                    cand["_allocation_mode"] = combo["allocation_mode"]
                    cand["_is_multi_room_combo"] = combo["is_multi_room_combo"]
                    cand["_rooms_count"] = combo["rooms_count"]
                    cand["_gia"] = combo["avg_per_room_night_vnd"]
                    cand["_max_individual_room_night_vnd"] = combo.get("max_individual_room_night_vnd")
                    cand["_per_night_total_vnd"] = combo["per_night_total_vnd"]
                    cand["_tong_tien_phong"] = combo["stay_total_vnd"]
                    cand["_reference_stay_total_vnd"] = combo.get("reference_stay_total_vnd")
                    cand["_reference_avg_per_room_night_vnd"] = combo.get("reference_avg_per_room_night_vnd")
                    cand["_nightly_breakdown"] = combo["nightly_breakdown"]
                    cand["_ton_phong_toi_thieu"] = combo["min_available"] if (stay_nights or not bookable_flag) else None
                    cand["_ton_phong_tho_toi_thieu"] = combo["raw_min_available"]
                    cand["_late_checkout_by_date"] = combo["late_checkout_by_date"]
                    cand["_late_checkout_reserved_max"] = combo["late_checkout_reserved_max"]
                    cand["_late_checkout_holding_booking_ids"] = combo["late_checkout_holding_booking_ids"]
                    cand["_amenity_ids"] = combo["union_amenity_ids"]
                    cand["_common_amenity_ids"] = combo["common_amenity_ids"]
                    cand["_hotel_amenity_ids"] = combo["hotel_amenity_ids"]
                    cand["_room_amenity_ids"] = combo["room_amenity_ids"]
                    cand["_bed_match_score"] = combo["bed_match_score"]
                    cand["_dien_tich"] = combo["area_m2"]
                    cand["_is_directory_reference_only"] = False
                    cand["_capacity_fit_state"] = CAPACITY_VERIFIED_FIT
                    cand["_capacity_fit_rank"] = 1
                    cand["_capacity_fit_badge_vi"] = CAPACITY_FIT_META[CAPACITY_VERIFIED_FIT]["capacity_fit_badge_vi"]
                    cand["_requires_adult_limit_confirmation"] = False
                    cand["_allow_instant_booking"] = bool(bookable_flag)
                    candidates.append(cand)
            elif collect_rejections and is_multi_or_auto:
                # Ghi nhận lý do loại bỏ chính xác ở cấp khách sạn cho tổ hợp đa phòng (phục vụ zero_match_diagnostics)
                total_h_avail = sum(int(r.get("_ton_phong_toi_thieu") or 0) for r in h_rooms) if bookable_flag else eff_rooms_int
                if bookable_flag and eff_rooms_mode == "exact" and total_h_avail < eff_rooms_int:
                    first_lp = int(h_rooms[0]["_ma_loai_phong"])
                    if first_lp not in lc_recorded_lp_ids:
                        any_lc_blocked = any(
                            int(r.get("_late_checkout_reserved_max") or 0) > 0
                            and int(r.get("_ton_phong_tho_toi_thieu") or 0) > int(r.get("_ton_phong_toi_thieu") or 0)
                            for r in h_rooms
                        )
                        rejected.append({
                            "ma_loai_phong": first_lp,
                            "ma_khach_san": ks_id,
                            "filter_key": "inventory",
                            "ma_ly_do": "late_checkout_turnover_reserved" if any_lc_blocked else "insufficient_rooms",
                            "raw_min_available": sum(int(r.get("_ton_phong_tho_toi_thieu") or 0) for r in h_rooms),
                            "effective_min_available": total_h_avail,
                            "late_checkout_blocked": any_lc_blocked,
                            "ly_do_loai": f"Khách sạn chỉ còn tổng {total_h_avail} phòng trống (< {eff_rooms_int} phòng yêu cầu)",
                        })
                else:
                    # Kiểm tra xem có phải do giường bắt buộc hay ngân sách cứng hay sức chứa không
                    combos_no_budget, _ = (
                        solve_hotel_room_combinations(
                            hotel_rooms=h_rooms,
                            adults=so_nguoi_lon,
                            children=so_tre_em,
                            rooms=None if eff_rooms_mode == "auto" else eff_rooms_int,
                            rooms_mode=eff_rooms_mode,
                            nights=nights_cnt,
                            requested_bed_types=req_bed_list,
                            bed_mode=eff_bed_mode,
                            strict_budget=False,
                            budget_val=None,
                            budget_scope=budget_scope,
                            checkin=eff_checkin,
                            checkout=eff_checkout,
                            bookable=bookable_flag,
                            max_states_per_hotel=500,
                        )
                        if (strict_budget and ngan_sach is not None and ngan_sach > 0)
                        else ([], 0)
                    )
                    if combos_no_budget:
                        cand_prices_nb = [
                            float(
                                c["avg_per_room_night_vnd"]
                                if c.get("avg_per_room_night_vnd") is not None
                                else (c.get("reference_avg_per_room_night_vnd") or 0.0)
                            )
                            for c in combos_no_budget
                            if (c.get("avg_per_room_night_vnd") is not None or c.get("reference_avg_per_room_night_vnd") is not None)
                        ]
                        min_avg = min(cand_prices_nb) if cand_prices_nb else None
                        rejected.append({
                            "ma_loai_phong": int(h_rooms[0]["_ma_loai_phong"]),
                            "ma_khach_san": ks_id,
                            "filter_key": "budget",
                            "avg_price_vnd": min_avg,
                            "ly_do_loai": f"Tổ hợp phòng phù hợp vượt ngân sách tối đa ({_format_vnd_vi(ngan_sach)}/đêm)",
                        })
                    else:
                        combos_no_bed, _ = (
                            solve_hotel_room_combinations(
                                hotel_rooms=h_rooms,
                                adults=so_nguoi_lon,
                                children=so_tre_em,
                                rooms=None if eff_rooms_mode == "auto" else eff_rooms_int,
                                rooms_mode=eff_rooms_mode,
                                nights=nights_cnt,
                                requested_bed_types=[],
                                bed_mode=None,
                                strict_budget=bool(strict_budget),
                                budget_val=ngan_sach,
                                budget_scope=budget_scope,
                                checkin=eff_checkin,
                                checkout=eff_checkout,
                                bookable=bookable_flag,
                                max_states_per_hotel=500,
                                budget_includes_tax=bool(budget_includes_tax),
                                hotel_tax_fee_pct=h_tax_pct,
                            )
                            if (req_bed_list and eff_bed_mode == "required")
                            else ([], 0)
                        )
                        if combos_no_bed:
                            rejected.append({
                                "ma_loai_phong": int(h_rooms[0]["_ma_loai_phong"]),
                                "ma_khach_san": ks_id,
                                "filter_key": "bed_type",
                                "ly_do_loai": "Khách sạn chưa có tổ hợp phòng đáp ứng đúng loại giường bắt buộc",
                            })
                        else:
                            rejected.append({
                                "ma_loai_phong": int(h_rooms[0]["_ma_loai_phong"]),
                                "ma_khach_san": ks_id,
                                "filter_key": "capacity",
                                "ly_do_loai": f"Tổng sức chứa hoặc tồn phòng của khách sạn chưa đáp ứng {so_nguoi_lon} người lớn, {so_tre_em} trẻ em trong {eff_rooms_int} phòng",
                            })

        self._last_solver_states_evaluated = total_solver_states
        return candidates, rejected

    def _filter_directory_reference_hotels(
        self,
        tinh_thanh: Optional[str] = None,
        loai_hinh: Optional[str] = None,
        required_amenity_ids: Optional[Set[int]] = None,
        vi_do_diem_den: Any = None,
        kinh_do_diem_den: Any = None,
        ban_kinh_km: Optional[float] = None,
        exclude_hotel_ids: Optional[Set[int]] = None,
        target_hotel_ids: Optional[Set[int]] = None,
        include_unverified_roomed_hotels: bool = True,
        ngan_sach: Optional[float] = None,
        strict_budget: bool = False,
        budget_scope: str = "per_room_night",
        budget_includes_tax: bool = False,
        nights_cnt: int = 1,
        rooms_cnt: int = 1,
    ) -> List[Dict[str, Any]]:
        """
        Lọc các cơ sở lưu trú tham khảo danh mục OSM đã xác minh (`Trang_Thai='reference'`,
        `An_Danh_Muc_Chinh=0`): gồm các KS chưa có `LOAI_PHONG` VÀ các KS có phòng tham khảo
        chính thức nhưng `So_Nguoi_Lon_Toi_Da IS NULL` (tuyệt đối 0 tồn kho giả / 0 giá đặt phòng giả).
        CHỈ được dùng ở chế độ `reference` khi không có ràng buộc giường bắt buộc (`bed_mode != 'required'`).
        """
        combined_dir = (
            list(self.unverified_capacity_reference_hotels) + list(self.directory_reference_hotels)
            if include_unverified_roomed_hotels
            else list(self.directory_reference_hotels)
        )
        if not combined_dir:
            return []
        excl_ids = set(exclude_hotel_ids or set())
        req_am = required_amenity_ids or set()
        city_filter = _normalize_text(tinh_thanh)
        prop_filter = normalize_property_type(loai_hinh)
        prop_filter_norm = _normalize_text(prop_filter) if prop_filter else ""
        radius_val = _to_float_or_none(ban_kinh_km) if ban_kinh_km is not None and str(ban_kinh_km).strip() != "" else None
        dest_lat_f: Optional[float] = None
        dest_lng_f: Optional[float] = None
        radius_active = False
        if radius_val is not None and radius_val > 0 and vi_do_diem_den is not None and kinh_do_diem_den is not None:
            dest_chk = kiem_tra_toa_do(vi_do_diem_den, kinh_do_diem_den)
            if dest_chk["hop_le"]:
                dest_lat_f = float(dest_chk["vi_do"])
                dest_lng_f = float(dest_chk["kinh_do"])
                radius_active = True

        matched: List[Dict[str, Any]] = []
        seen_ks: Set[int] = set()
        for dh in combined_dir:
            dh_ks = _to_int_or_none(dh.get("_ma_khach_san"))
            if dh_ks is None or dh_ks in excl_ids or dh_ks in seen_ks:
                continue
            if target_hotel_ids is not None and dh_ks not in target_hotel_ids:
                continue
            if dh["_an_danh_muc_int"] == 1:
                continue
            if dh["_ks_status_norm"] != "reference":
                continue
            if city_filter:
                h_city = dh["_city_norm"]
                h_reg = dh["_region_norm"]
                if not ((city_filter in h_city or h_city in city_filter) or (h_reg and (city_filter in h_reg or h_reg in city_filter))):
                    continue
            if prop_filter_norm and dh["_loai_hinh_norm"] != prop_filter_norm:
                continue
            if req_am and not req_am.issubset(dh.get("_amenity_ids") or set()):
                continue
            # [BC179 S12 + W3B] Exclude null/non-positive or over-budget directory reference hotels under strict_budget=True
            if strict_budget and ngan_sach is not None and ngan_sach > 0:
                dh_ref_p = _to_float_or_none(dh.get("_gia_tham_khao_vnd"))
                if dh_ref_p is None or dh_ref_p <= 0:
                    continue
                dh_tax = float(dh.get("_total_tax_fee_pct") or 0.0)
                if _is_per_room_night_scope(budget_scope):
                    p_eval_dh = compute_evaluated_stay_cost_vnd(float(dh_ref_p), bool(budget_includes_tax), dh_tax)
                    if p_eval_dh is None or p_eval_dh > float(ngan_sach) + 1e-6:
                        continue
                else:
                    b_lim_dh = _strict_budget_limit_total_stay(ngan_sach, budget_scope, max(1, rooms_cnt), max(1, nights_cnt))
                    p_eval_dh = compute_evaluated_stay_cost_vnd(
                        float(dh_ref_p) * max(1, rooms_cnt) * max(1, nights_cnt),
                        bool(budget_includes_tax),
                        dh_tax,
                    )
                    if b_lim_dh is not None and (p_eval_dh is None or p_eval_dh > b_lim_dh + 1e-6):
                        continue
            pre_dist: Optional[float] = None
            if radius_active and dest_lat_f is not None and dest_lng_f is not None and radius_val is not None:
                if dh.get("_toa_do_uoc_luong"):
                    continue
                pre_dist = tinh_khoang_cach_haversine(
                    vi_do_diem_den=dest_lat_f,
                    kinh_do_diem_den=dest_lng_f,
                    vi_do_khach_san=dh.get("Vi_Do"),
                    kinh_do_khach_san=dh.get("Kinh_Do"),
                    so_chu_so_thap_phan=4,
                    raise_on_error=False,
                )
                if pre_dist is None or pre_dist > radius_val:
                    continue

            seen_ks.add(dh_ks)
            cand = dict(dh)
            cand["_gia"] = None
            cand["_tong_tien_phong"] = None
            cand["_nightly_breakdown"] = []
            cand["_ton_phong_toi_thieu"] = None
            cand["_ton_phong_tho_toi_thieu"] = None
            cand["_late_checkout_by_date"] = {}
            cand["_late_checkout_reserved_max"] = 0
            cand["_late_checkout_holding_booking_ids"] = []
            cand["_trang_thai_ks"] = "reference"
            cand["_bookable"] = False
            cand["_precomputed_distance_km"] = pre_dist
            cand["_is_directory_reference_only"] = True
            cand["_allocation_mode"] = "directory_reference"
            cand["_is_multi_room_combo"] = False
            cand["_rooms_count"] = 0
            cand["_bed_match_score"] = 0.0
            cand["_dien_tich"] = None
            cand["_max_adults"] = None
            cand["_max_children"] = None
            cand["_eff_max_children"] = 0
            cand["_combo"] = None
            cand["_capacity_fit_state"] = CAPACITY_UNKNOWN_CAPACITY
            cand["_capacity_fit_rank"] = 3
            cand["_capacity_fit_badge_vi"] = CAPACITY_FIT_META[CAPACITY_UNKNOWN_CAPACITY]["capacity_fit_badge_vi"]
            cand["_requires_adult_limit_confirmation"] = True
            cand["_allow_instant_booking"] = False
            matched.append(cand)
        return matched

    @staticmethod
    def _budget_scope_unit_vi(budget_scope: str = "per_room_night", budget_includes_tax: bool = False) -> str:
        sc = _normalize_text(budget_scope or "per_room_night")
        tax_seg = " (gồm thuế/phí)" if budget_includes_tax else ""
        if sc in ("total stay", "total_stay", "tong chuyen di"):
            return f" cho cả kỳ nghỉ{tax_seg}"
        if sc in ("per night total", "per_night_total", "moi dem tong"):
            return f"/đêm (tổng các phòng){tax_seg}"
        return f"/phòng/đêm{tax_seg}" if budget_includes_tax else "/đêm"

    @staticmethod
    def _candidate_evaluated_stay_vnd(
        cand: Dict[str, Any],
        so_phong_fallback: int,
        nights_cnt: int,
        budget_includes_tax: bool,
    ) -> Tuple[Optional[float], int]:
        combo = cand.get("_combo")
        k_cand = max(1, int(combo["rooms_count"]) if combo else max(1, int(cand.get("_rooms_count") or so_phong_fallback or 1)))
        eff_n = max(1, int(nights_cnt))
        raw_stay = _to_float_or_none(cand.get("_tong_tien_phong"))
        if raw_stay is None and cand.get("_gia") is not None:
            raw_stay = round(float(cand["_gia"]) * k_cand * eff_n, 2)
        if raw_stay is None:
            raw_stay = _to_float_or_none(cand.get("_reference_stay_total_vnd"))
        if raw_stay is None and cand.get("_gia_tham_khao_vnd") is not None:
            g_ref = _to_float_or_none(cand.get("_gia_tham_khao_vnd"))
            if g_ref is not None and g_ref > 0:
                raw_stay = round(float(g_ref) * k_cand * eff_n, 2)
        if raw_stay is None or raw_stay <= 0:
            return None, k_cand
        tax_pct = float(cand.get("_total_tax_fee_pct") or 0.0)
        p_eval = compute_evaluated_stay_cost_vnd(raw_stay, bool(budget_includes_tax), tax_pct)
        return p_eval, k_cand

    @classmethod
    def _project_stay_cost_to_scope_vnd(
        cls,
        cand: Dict[str, Any],
        so_phong_fallback: int,
        nights_cnt: int,
        budget_scope: str,
        budget_includes_tax: bool,
    ) -> Optional[float]:
        p_eval, k_cand = cls._candidate_evaluated_stay_vnd(cand, so_phong_fallback, nights_cnt, budget_includes_tax)
        if p_eval is None:
            return None
        eff_n = max(1, int(nights_cnt))
        sc = _normalize_text(budget_scope or "per_room_night")
        if sc in ("total stay", "total_stay", "tong chuyen di"):
            return round(p_eval, 2)
        if sc in ("per night total", "per_night_total", "moi dem tong"):
            return round(p_eval / float(eff_n), 2)
        return round(p_eval / float(max(1, k_cand * eff_n)), 2)

    def _build_feature_vectors(
        self,
        candidates: List[Dict[str, Any]],
        so_nguoi_lon: int,
        so_tre_em: int,
        so_phong: int,
        ngan_sach: Optional[float],
        desired_amenity_ids: Set[int],
        requested_bed_types: Optional[Sequence[str]] = None,
        nights_cnt: int = 1,
        budget_scope: str = "per_room_night",
        budget_includes_tax: bool = False,
        ablation_mode: str = "adaptive_hybrid",
    ) -> Tuple[np.ndarray, np.ndarray]:
        """
        Xây dựng vector đặc trưng cho nhu cầu khách hàng (`user_vector`) và ma trận đặc trưng
        cho các phương án phòng / tổ hợp phòng ứng viên (`room_matrix`), tích hợp đặc trưng giường (AI-05)
        và sửa lỗi đạo hàm ngân sách `FINDING-P3` / `DEF-178A-02` trong chế độ BC179/BC180.
        """
        is_legacy = (
            _normalize_text(ablation_mode) in ("legacy_as_is", "hybrid_bc178a")
            or ablation_mode in ("legacy_as_is", "hybrid_bc178a")
        )
        prices = [p for p in (_to_float_or_none(c.get("_gia")) for c in candidates) if p is not None]
        unit_eval_prices: List[float] = []
        if not is_legacy:
            for c_it in candidates:
                pe_it, kc_it = self._candidate_evaluated_stay_vnd(c_it, so_phong, nights_cnt, budget_includes_tax)
                if pe_it is not None:
                    unit_eval_prices.append(pe_it / float(max(1, kc_it * max(1, nights_cnt))))

        areas = [a for a in (_to_float_or_none(c.get("_dien_tich")) for c in candidates) if a is not None and a > 0]
        max_area = max(areas) if areas else 50.0
        median_area = float(np.median(areas)) if areas else 30.0

        has_budget = ngan_sach is not None and ngan_sach > 0
        budget_val = float(ngan_sach) if has_budget else (float(np.median(prices)) if prices else 0.0)
        has_bed_pref = bool(requested_bed_types)

        # Vector nhu cầu khách hàng:
        # [price_fit, capacity_fit, area_norm, star_norm, rating_norm, bed_fit, amenity_1..M]
        w_price = float(self.weights["price"])
        w_cap = float(self.weights["capacity"])
        w_area = float(self.weights["area"])
        w_qual = float(self.weights["quality"])
        w_amen = float(self.weights["amenity"])
        w_bed = 1.4 if has_bed_pref else 0.35

        if has_budget:
            ref_rn_b = budget_val
            sc_n = _normalize_text(budget_scope or "per_room_night")
            if sc_n in ("total stay", "total_stay"):
                ref_rn_b = budget_val / float(max(1, max(1, int(so_phong or 1)) * max(1, int(nights_cnt))))
            elif sc_n in ("per night total", "per_night_total"):
                ref_rn_b = budget_val / float(max(1, int(so_phong or 1)))
            target_area_norm = 0.85 if ref_rn_b >= 1800000 else (0.65 if ref_rn_b >= 900000 else 0.45)
        elif so_nguoi_lon == 1 and so_tre_em == 0:
            # Khách đi một mình ưu tiên phòng gọn hợp lý thay vì suite quá lớn
            target_area_norm = 0.45
        else:
            target_area_norm = 0.65

        user_base = [
            1.0 * w_price,               # price_fit lý tưởng
            1.0 * w_cap,                 # capacity_fit vừa vặn
            target_area_norm * w_area,   # kỳ vọng diện tích
            0.9 * w_qual,                # kỳ vọng hạng sao (4.5/5)
            0.9 * w_qual,                # kỳ vọng điểm đánh giá (9.0/10)
            1.0 * w_bed,                 # kỳ vọng mức khớp cấu hình giường
        ]

        am_scale = (w_amen / math.sqrt(max(1, len(desired_amenity_ids)))) if desired_amenity_ids else 0.0
        user_am = [(1.0 * am_scale if aid in desired_amenity_ids else 0.0) for aid in self.all_amenity_ids]
        user_vec = np.array([user_base + user_am], dtype=np.float64)

        room_rows: List[List[float]] = []
        for c in candidates:
            combo = c.get("_combo")
            k_cand = max(1, int(combo["rooms_count"]) if combo else max(1, int(so_phong or 1)))
            req_adults_per_room = so_nguoi_lon / float(k_cand)
            req_children_per_room = so_tre_em / float(k_cand)

            if is_legacy:
                if c.get("_gia") is None:
                    price_fit = 0.5
                else:
                    gia = float(c["_gia"])
                    if has_budget:
                        if gia <= budget_val:
                            ratio = gia / budget_val
                            price_fit = 0.85 + 0.15 * min(1.0, ratio)
                        else:
                            over_ratio = (gia - budget_val) / max(budget_val, 1.0)
                            price_fit = max(0.0, 1.0 - 1.25 * over_ratio)
                    else:
                        min_p, max_p = min(prices), max(prices)
                        price_fit = 1.0 - 0.35 * ((gia - min_p) / (max_p - min_p)) if max_p > min_p else 1.0
            else:
                p_eval_c, _ = self._candidate_evaluated_stay_vnd(c, k_cand, nights_cnt, budget_includes_tax)
                if p_eval_c is None:
                    # FINDING-P3 fix: neutral alignment (1.0) on unpriced reference candidates eliminates Cosine angle penalty
                    price_fit = 1.0
                elif has_budget:
                    b_stay_lim = _strict_budget_limit_total_stay(budget_val, budget_scope, k_cand, nights_cnt) or 1.0
                    over_per_rn = False
                    over_ratio = 0.0
                    if _is_per_room_night_scope(budget_scope):
                        raw_max_rn_c = _to_float_or_none(c.get("_max_individual_room_night_vnd"))
                        if raw_max_rn_c is None:
                            raw_max_rn_c = _room_max_night_pre_tax(c, nights_cnt, bool(c.get("_bookable", True)))
                        if raw_max_rn_c is not None and raw_max_rn_c > 0:
                            eval_max_rn_c = compute_evaluated_stay_cost_vnd(
                                raw_max_rn_c,
                                bool(budget_includes_tax),
                                float(c.get("_total_tax_fee_pct") or 0.0),
                            )
                            if eval_max_rn_c is not None and eval_max_rn_c > budget_val + 1e-6:
                                over_per_rn = True
                                over_ratio = (eval_max_rn_c - budget_val) / max(budget_val, 1.0)
                    if over_per_rn:
                        price_fit = max(0.0, 0.85 * math.exp(-2.0 * over_ratio))
                    elif p_eval_c <= b_stay_lim + 1e-6:
                        ratio = min(1.0, max(0.0, p_eval_c / max(b_stay_lim, 1.0)))
                        price_fit = 1.0 - 0.15 * ratio
                    else:
                        over_ratio = (p_eval_c - b_stay_lim) / max(b_stay_lim, 1.0)
                        price_fit = max(0.0, 0.85 * math.exp(-2.0 * over_ratio))
                else:
                    p_unit_c = p_eval_c / float(max(1, k_cand * max(1, int(nights_cnt))))
                    if unit_eval_prices and max(unit_eval_prices) > min(unit_eval_prices):
                        min_u, max_u = min(unit_eval_prices), max(unit_eval_prices)
                        price_fit = 1.0 - 0.30 * ((p_unit_c - min_u) / (max_u - min_u))
                    else:
                        price_fit = 1.0

            if combo is not None:
                max_adults_val = float(combo["total_max_adults"]) / float(k_cand)
                max_children_val = float(combo["guest_allocation"]["total_capacity_children"]) / float(k_cand)
                excess_adults = max(0.0, max_adults_val - req_adults_per_room)
                excess_children = max(0.0, max_children_val - req_children_per_room)
                capacity_fit = 1.0 / (1.0 + 0.2 * (excess_adults + 0.5 * excess_children))
            elif c.get("_capacity_fit_state") == CAPACITY_CONDITIONAL_FIT:
                eff_tot = float((c.get("_cap_fit") or {}).get("effective_total") or (so_nguoi_lon + so_tre_em))
                excess_t = max(0.0, eff_tot - ((so_nguoi_lon + so_tre_em) / float(k_cand)))
                capacity_fit = 0.85 / (1.0 + 0.2 * excess_t)
            elif c.get("_capacity_fit_state") == CAPACITY_UNKNOWN_CAPACITY:
                capacity_fit = 0.5
            else:
                max_adults_val = float(c["_max_adults"]) if c.get("_max_adults") is not None else float(req_adults_per_room)
                max_children_val = float(c.get("_eff_max_children") or 0.0)
                excess_adults = max(0.0, max_adults_val - req_adults_per_room)
                excess_children = max(0.0, max_children_val - req_children_per_room)
                capacity_fit = 1.0 / (1.0 + 0.2 * (excess_adults + 0.5 * excess_children))

            area_f = _to_float_or_none(c.get("_dien_tich"))
            if area_f is not None and area_f > 0:
                area_val = area_f / float(k_cand)
            else:
                area_val = median_area
            area_norm = min(1.0, area_val / max_area)

            star_f = _to_float_or_none(c.get("_so_sao"))
            star_val = star_f if (star_f is not None and star_f > 0) else 3.0
            star_norm = min(1.0, star_val / 5.0)

            rating_norm, _, _, _ = self._normalize_rating_honest(c)

            if c.get("_is_directory_reference_only"):
                bed_fit = 0.5
            elif has_bed_pref:
                bed_fit = float(c.get("_bed_match_score") if c.get("_bed_match_score") is not None else 0.0)
            else:
                # Không có bộ lọc giường: đánh giá mức hợp lý giữa số giường vật lý & số khách
                if combo is not None:
                    total_beds = sum(
                        int(q) * int((r.get("_bed_profile") or {}).get("total_physical_beds") or 1)
                        for r, q in combo["room_entries"]
                    )
                else:
                    total_beds = int((c.get("_bed_profile") or {}).get("total_physical_beds") or 1)
                ideal_beds = max(1, math.ceil((so_nguoi_lon + 0.5 * so_tre_em) / 2.0))
                if total_beds >= ideal_beds:
                    bed_fit = 1.0 / (1.0 + 0.12 * max(0, total_beds - ideal_beds))
                else:
                    bed_fit = max(0.35, float(total_beds) / float(ideal_beds))

            r_base = [
                price_fit * w_price,
                capacity_fit * w_cap,
                area_norm * w_area,
                star_norm * w_qual,
                rating_norm * w_qual,
                bed_fit * w_bed,
            ]
            r_am = [(1.0 * am_scale if aid in (c.get("_amenity_ids") or set()) else 0.0) for aid in self.all_amenity_ids]
            room_rows.append(r_base + r_am)

        room_matrix = np.array(room_rows, dtype=np.float64)
        return user_vec, room_matrix

    @classmethod
    def _build_public_reasons(
        cls,
        cand: Dict[str, Any],
        ngan_sach: Optional[float],
        required_matched: List[str],
        desired_matched: List[str],
        so_nguoi_lon: int,
        so_tre_em: int,
        so_phong: int,
        requested_property_type: Optional[str] = None,
        requested_bed_types: Optional[Sequence[str]] = None,
        bed_mode: Optional[str] = None,
        nights_cnt: int = 1,
        budget_scope: str = "per_room_night",
        budget_includes_tax: bool = False,
    ) -> List[str]:
        """Tạo danh sách 2–5 lý do tiếng Việt tự nhiên, dựa 100% trên dữ liệu thực (không lặp giá, không thuật ngữ kỹ thuật)."""
        reasons: List[str] = []
        prop_type = str(cand.get("_loai_hinh") or "Khách sạn")
        if requested_property_type:
            reasons.append(f"Đáp ứng loại hình {prop_type}")

        combo = cand.get("_combo")
        is_dir_only = bool(cand.get("_is_directory_reference_only", False))
        cap_state = str(cand.get("_capacity_fit_state") or CAPACITY_VERIFIED_FIT)
        if is_dir_only:
            reasons.append("Cơ sở lưu trú xác minh vị trí · liên hệ trực tiếp để kiểm tra phòng trống")
        elif combo is not None:
            bed_txt = str(combo.get("bed_summary_vi") or "").strip()
            k_rm = int(combo.get("rooms_count") or so_phong or 1)
            if k_rm > 1:
                reasons.append(str(combo.get("explanation_vi") or f"Tổ hợp {k_rm} phòng phù hợp {so_nguoi_lon} người lớn"))
            else:
                guest_str = f"Phù hợp {so_nguoi_lon} người lớn" + (f", {so_tre_em} trẻ em" if so_tre_em > 0 else "")
                if bed_txt:
                    guest_str += f" · {bed_txt}"
                reasons.append(guest_str)
            if requested_bed_types and bed_mode == "preferred" and float(combo.get("bed_match_score") or 0.0) >= 0.8:
                reasons.append("Đúng cấu hình giường ưu tiên")
        elif cap_state == CAPACITY_CONDITIONAL_FIT:
            cap_fit_pub = cand.get("_cap_fit") or {}
            if cap_fit_pub.get("reason_code") == "conditional_extra_bed":
                eb_tot_pub = cap_fit_pub.get("effective_total_with_extra_bed") or (
                    (cap_fit_pub.get("effective_total") or (so_nguoi_lon + so_tre_em - 1)) + 1
                )
                eb_fee_pub = _to_float_or_none(cap_fit_pub.get("extra_bed_fee_vnd"))
                fee_seg_pub = f", phụ phí {_format_vnd_vi(eb_fee_pub)}/đêm" if eb_fee_pub is not None and eb_fee_pub > 0 else ""
                reasons.append(
                    f"Phù hợp có điều kiện khi kê thêm 1 giường phụ (tối đa {int(eb_tot_pub)} khách{fee_seg_pub}) — cần xác nhận giường phụ trước khi đặt"
                )
            else:
                eff_tot = cap_fit_pub.get("effective_total")
                tot_seg = f" (tổng tối đa {int(eff_tot) * max(1, so_phong)} khách)" if eff_tot else ""
                reasons.append(f"{CAPACITY_FIT_META[CAPACITY_CONDITIONAL_FIT]['capacity_fit_badge_vi']}{tot_seg}")
        elif cap_state == CAPACITY_UNKNOWN_CAPACITY:
            reasons.append(f"{CAPACITY_FIT_META[CAPACITY_UNKNOWN_CAPACITY]['capacity_fit_badge_vi']} · liên hệ xác nhận số khách phù hợp")
        else:
            bed_txt = str((cand.get("_bed_profile") or {}).get("bed_summary_vi") or cand.get("Loai_Giuong") or "").strip()
            guest_str = f"Phù hợp {so_nguoi_lon} người lớn" + (f", {so_tre_em} trẻ em" if so_tre_em > 0 else "")
            if so_phong > 1:
                guest_str += f" ({so_phong} phòng)"
            if bed_txt:
                guest_str += f" · {bed_txt}"
            reasons.append(guest_str)

        p_scope_pub = cls._project_stay_cost_to_scope_vnd(cand, so_phong, nights_cnt, budget_scope, budget_includes_tax)
        unit_lbl_pub = cls._budget_scope_unit_vi(budget_scope, budget_includes_tax)
        if cand.get("_gia") is None and p_scope_pub is None:
            if not is_dir_only:
                reasons.append("Hỗ trợ gửi yêu cầu báo giá và xác nhận phòng trực tiếp")
        elif p_scope_pub is not None:
            if ngan_sach is not None and ngan_sach > 0:
                if p_scope_pub <= float(ngan_sach) + 1e-6:
                    reasons.append(f"Trong ngân sách {_format_vnd_vi(ngan_sach)}{unit_lbl_pub}")
                else:
                    vuot = p_scope_pub - float(ngan_sach)
                    reasons.append(f"Cao hơn ngân sách {_format_vnd_vi(vuot)}{unit_lbl_pub}")
            elif cand.get("_gia") is not None:
                reasons.append("Mức giá phù hợp so với các lựa chọn cùng khu vực")
            elif not is_dir_only:
                reasons.append("Hỗ trợ gửi yêu cầu báo giá và xác nhận phòng trực tiếp")

        matched_all: List[str] = []
        for am in required_matched + desired_matched:
            if am not in matched_all:
                matched_all.append(am)
        if matched_all:
            shown = matched_all[:3]
            extra = len(matched_all) - len(shown)
            am_text = ", ".join(shown) + (f" (+{extra})" if extra > 0 else "")
            reasons.append(f"Có {am_text}")

        if cand.get("_ton_phong_toi_thieu") is not None:
            eff_min = int(cand["_ton_phong_toi_thieu"])
            reasons.append(f"Còn {eff_min} phòng trống cho ngày đã chọn")

        return reasons

    @classmethod
    def _build_explanation(
        cls,
        cand: Dict[str, Any],
        ngan_sach: Optional[float],
        required_matched: List[str],
        desired_matched: List[str],
        desired_missing: List[str],
        so_nguoi_lon: int,
        so_tre_em: int,
        so_phong: int,
        requested_property_type: Optional[str] = None,
        requested_bed_types: Optional[Sequence[str]] = None,
        bed_mode: Optional[str] = None,
        nights_cnt: int = 1,
        budget_scope: str = "per_room_night",
        budget_includes_tax: bool = False,
    ) -> str:
        """Tạo lý do gợi ý tiếng Việt tự nhiên dựa trên dữ liệu thực tế (không lặp Giá thực tế, không rò rỉ #96 / tồn thô)."""
        reasons: List[str] = []
        prop_type = str(cand.get("_loai_hinh") or "Khách sạn")
        if requested_property_type:
            reasons.append(f"Đáp ứng loại hình {prop_type}")

        combo = cand.get("_combo")
        is_dir_only = bool(cand.get("_is_directory_reference_only", False))
        cap_state = str(cand.get("_capacity_fit_state") or CAPACITY_VERIFIED_FIT)
        if is_dir_only:
            reasons.append("Cơ sở lưu trú đã xác minh vị trí, chưa mở đặt phòng trực tuyến — vui lòng liên hệ trực tiếp")
        elif combo is not None and combo.get("explanation_vi"):
            reasons.append(str(combo["explanation_vi"]))
            if requested_bed_types and bed_mode == "preferred" and float(combo.get("bed_match_score") or 0.0) >= 0.8:
                reasons.append("Đúng cấu hình giường ưu tiên")
        elif cap_state == CAPACITY_CONDITIONAL_FIT:
            cap_fit_exp = cand.get("_cap_fit") or {}
            if cap_fit_exp.get("reason_code") == "conditional_extra_bed":
                eb_tot_exp = cap_fit_exp.get("effective_total_with_extra_bed") or (
                    (cap_fit_exp.get("effective_total") or (so_nguoi_lon + so_tre_em - 1)) + 1
                )
                eb_fee_exp = _to_float_or_none(cap_fit_exp.get("extra_bed_fee_vnd"))
                fee_seg_exp = f", phụ phí dự kiến {_format_vnd_vi(eb_fee_exp)}/đêm" if eb_fee_exp is not None and eb_fee_exp > 0 else ""
                reasons.append(
                    f"Phù hợp có điều kiện khi kê thêm 1 giường phụ (tối đa {int(eb_tot_exp)} khách{fee_seg_exp}) — cần xác nhận giường phụ trước khi đặt"
                )
            else:
                eff_tot = cap_fit_exp.get("effective_total")
                tot_seg = f" (tổng sức chứa tối đa {int(eff_tot) * max(1, so_phong)} khách)" if eff_tot else ""
                reasons.append(f"{CAPACITY_FIT_META[CAPACITY_CONDITIONAL_FIT]['capacity_fit_badge_vi']}{tot_seg}")
        elif cap_state == CAPACITY_UNKNOWN_CAPACITY:
            reasons.append(f"{CAPACITY_FIT_META[CAPACITY_UNKNOWN_CAPACITY]['capacity_fit_badge_vi']} — vui lòng liên hệ cơ sở lưu trú xác nhận sức chứa")
        else:
            bed_txt = str((cand.get("_bed_profile") or {}).get("bed_summary_vi") or cand.get("Loai_Giuong") or "").strip()
            base_g = (
                f"Phù hợp {so_nguoi_lon} người lớn"
                + (f", {so_tre_em} trẻ em" if so_tre_em > 0 else "")
                + (f" ({so_phong} phòng)" if so_phong > 1 else "")
            )
            if bed_txt:
                base_g += f" ({bed_txt})"
            reasons.append(base_g)

        p_scope_exp = cls._project_stay_cost_to_scope_vnd(cand, so_phong, nights_cnt, budget_scope, budget_includes_tax)
        unit_lbl_exp = cls._budget_scope_unit_vi(budget_scope, budget_includes_tax)
        if cand.get("_gia") is None and p_scope_exp is None:
            if not is_dir_only:
                reasons.append("Cơ sở lưu trú hỗ trợ gửi yêu cầu báo giá và xác nhận phòng")
        elif p_scope_exp is not None:
            if ngan_sach is not None and ngan_sach > 0:
                if p_scope_exp <= float(ngan_sach) + 1e-6:
                    reasons.append(f"Trong ngân sách {_format_vnd_vi(ngan_sach)}{unit_lbl_exp}")
                else:
                    vuot = p_scope_exp - float(ngan_sach)
                    reasons.append(f"Cao hơn ngân sách {_format_vnd_vi(vuot)}{unit_lbl_exp}")
            elif cand.get("_gia") is not None:
                reasons.append("Mức giá phù hợp so với các lựa chọn cùng khu vực")
            elif not is_dir_only:
                reasons.append("Cơ sở lưu trú hỗ trợ gửi yêu cầu báo giá và xác nhận phòng")

        if required_matched:
            reasons.append(f"Có đầy đủ tiện nghi bắt buộc ({', '.join(required_matched)})")

        if desired_matched and not desired_missing:
            reasons.append(f"Có đủ tiện nghi ưu tiên ({', '.join(desired_matched)})")
        elif desired_matched and desired_missing:
            reasons.append(
                f"Có {len(desired_matched)}/{len(desired_matched) + len(desired_missing)} tiện nghi ưu tiên "
                f"({', '.join(desired_matched)})"
            )

        if cand.get("_ton_phong_toi_thieu") is not None:
            eff_min = int(cand["_ton_phong_toi_thieu"])
            reasons.append(f"Còn {eff_min} phòng trống cho suốt kỳ lưu trú")

        star = cand.get("_so_sao")
        _, rating_scale, display_rating, _ = ContentBasedRoomRecommender._normalize_rating_honest(cand)
        if star and display_rating is not None:
            scale_denom = "5" if rating_scale == "1-5" else "10"
            reasons.append(f"{prop_type} {int(star)} sao, đánh giá {float(display_rating):.1f}/{scale_denom}")
        elif star:
            reasons.append(f"{prop_type} {int(star)} sao")

        return "; ".join(reasons) + "."

    def _build_zero_match_diagnostics(
        self,
        stay_nights: List[str],
        so_nguoi_lon: int,
        so_tre_em: int,
        so_phong: Optional[int],
        ngan_sach: Optional[float],
        strict_budget: bool,
        required_amenity_ids: Set[int],
        unknown_required_amenities: List[str],
        tinh_thanh: Optional[str],
        loai_hinh: Optional[str],
        vi_do_diem_den: Any,
        kinh_do_diem_den: Any,
        ban_kinh_km: Optional[float],
        che_do: str,
        bookable_only: bool,
        reference_today: Optional[str],
        exclude_booking_id: Optional[int],
        rejected: List[Dict[str, Any]],
        bed_types: Optional[Sequence[str]] = None,
        bed_mode: Optional[str] = None,
        rooms_mode: str = "exact",
        budget_scope: str = "per_room_night",
        unknown_bed_types: Optional[Sequence[str]] = None,
        price_cache: Optional[Dict[int, Tuple[bool, float, float, List[Dict[str, Any]], str]]] = None,
        availability_cache: Optional[Dict[Tuple[int, int, int], Dict[str, Any]]] = None,
        distance_cache: Optional[Dict[Tuple[int, float, float], Optional[float]]] = None,
        budget_includes_tax: bool = False,
    ) -> Dict[str, Any]:
        """
        Phân tích minh bạch nguyên nhân 0 kết quả và sinh gợi ý nới lỏng có đối chứng số lượng thật
        (tuyệt đối KHÔNG tự ý bỏ bộ lọc hay rò rỉ khách sạn ẩn An_Danh_Muc_Chinh=1).
        """
        prop_filter = normalize_property_type(loai_hinh)
        req_bed_list = list(bed_types or [])
        eff_bed_mode = normalize_bed_mode(bed_mode, bool(req_bed_list))
        eff_rooms_int = max(1, int(so_phong or 1))
        radius_val = _to_float_or_none(ban_kinh_km) if ban_kinh_km is not None and str(ban_kinh_km).strip() != "" else None
        has_valid_dest = False
        if vi_do_diem_den is not None and kinh_do_diem_den is not None:
            has_valid_dest = bool(kiem_tra_toa_do(vi_do_diem_den, kinh_do_diem_den)["hop_le"])
        radius_active = bool(radius_val is not None and radius_val > 0 and has_valid_dest)
        city_suffix = f" tại {tinh_thanh}" if tinh_thanh else ""
        is_group_request = bool((so_nguoi_lon + so_tre_em) >= 10 or eff_rooms_int >= 5)

        shared_price_cache = price_cache if price_cache is not None else {}
        shared_avail_cache = availability_cache if availability_cache is not None else {}
        shared_dist_cache = distance_cache if distance_cache is not None else {}

        base_kwargs: Dict[str, Any] = {
            "stay_nights": stay_nights,
            "so_nguoi_lon": so_nguoi_lon,
            "so_tre_em": so_tre_em,
            "so_phong": so_phong,
            "required_amenity_ids": required_amenity_ids,
            "unknown_required_amenities": unknown_required_amenities,
            "tinh_thanh": tinh_thanh,
            "che_do": che_do,
            "reference_today": reference_today,
            "exclude_booking_id": exclude_booking_id,
            "loai_hinh": prop_filter,
            "ngan_sach": ngan_sach,
            "strict_budget": strict_budget,
            "vi_do_diem_den": vi_do_diem_den,
            "kinh_do_diem_den": kinh_do_diem_den,
            "ban_kinh_km": radius_val if radius_active else None,
            "bed_types": req_bed_list,
            "bed_mode": eff_bed_mode,
            "rooms_mode": rooms_mode,
            "budget_scope": budget_scope,
            "unknown_bed_types": list(unknown_bed_types or []),
            "collect_rejections": False,
            "price_cache": shared_price_cache,
            "availability_cache": shared_avail_cache,
            "distance_cache": shared_dist_cache,
            "budget_includes_tax": bool(budget_includes_tax),
        }

        def _probe(**overrides: Any) -> Tuple[List[Dict[str, Any]], List[Dict[str, Any]]]:
            kw = dict(base_kwargs)
            kw.update(overrides)
            return self._filter_candidates(**kw)

        failed_constraints: List[Dict[str, Any]] = []
        relaxations: List[Dict[str, Any]] = []
        seen_relax_ids: Set[str] = set()

        def _add_relax(opt: Dict[str, Any]) -> None:
            rid = str(opt.get("id") or "")
            if rid and rid not in seen_relax_ids and int(opt.get("preview_match_count") or 0) > 0:
                seen_relax_ids.add(rid)
                relaxations.append(opt)

        # 0. Cấu hình giường bắt buộc (bed_types + bed_mode='required')
        if (req_bed_list or unknown_bed_types) and eff_bed_mode == "required":
            c_pref_bed, _ = _probe(bed_mode="preferred", unknown_bed_types=[])
            c_no_bed, _ = _probe(bed_types=[], bed_mode=None, unknown_bed_types=[])
            bed_rejs = [r for r in rejected if r.get("filter_key") == "bed_type"]
            elim_bed = len(c_no_bed) if c_no_bed else len(bed_rejs)
            if elim_bed > 0 or unknown_bed_types:
                bed_labels = [BED_FILTER_LABELS_VI.get(t, t) for t in req_bed_list] + list(unknown_bed_types or [])
                failed_constraints.append({
                    "filter": "bed_type",
                    "label": "Cấu hình giường bắt buộc",
                    "requested_value": req_bed_list or list(unknown_bed_types or []),
                    "eliminated_count": elim_bed,
                    "explanation": (
                        f"Hiện chưa có phương án phòng nào đáp ứng bắt buộc tiêu chí giường ({', '.join(bed_labels)})"
                        f"{city_suffix}."
                    ),
                })
                if c_pref_bed and req_bed_list:
                    _add_relax({
                        "id": "switch_bed_mode_preferred",
                        "filter": "bed_type",
                        "label": f"Đổi tiêu chí giường sang Ưu tiên ({len(c_pref_bed)} lựa chọn)",
                        "adjust_params": {"bed_types": req_bed_list, "bed_mode": "preferred"},
                        "preview_match_count": len(c_pref_bed),
                    })
                if c_no_bed:
                    _add_relax({
                        "id": "clear_bed_types",
                        "filter": "bed_type",
                        "label": f"Bỏ lọc cấu hình giường ({len(c_no_bed)} lựa chọn)",
                        "adjust_params": {"bed_types": [], "bed_mode": None},
                        "preview_match_count": len(c_no_bed),
                    })

        # 1. Tiện nghi bắt buộc không tồn tại hoặc quá chặt
        if unknown_required_amenities:
            failed_constraints.append({
                "filter": "required_amenities",
                "label": "Tiện nghi bắt buộc",
                "requested_value": list(unknown_required_amenities),
                "eliminated_count": len(self.rooms),
                "explanation": f"Một số tiện nghi yêu cầu chưa có trong danh mục ({', '.join(unknown_required_amenities)}).",
            })
            c_no_am, _ = _probe(required_amenity_ids=set(), unknown_required_amenities=[])
            if c_no_am:
                _add_relax({
                    "id": "clear_required_amenities",
                    "filter": "required_amenities",
                    "label": f"Bỏ lọc tiện nghi bắt buộc ({len(c_no_am)} hạng phòng)",
                    "adjust_params": {"required_amenities": []},
                    "preview_match_count": len(c_no_am),
                })

        # 2. Ngân sách cứng (strict_budget — BC179 S11 + S12 multi-scope & tax-aware projection)
        if strict_budget and ngan_sach is not None and ngan_sach > 0:
            c_no_budget, _ = _probe(strict_budget=False, ngan_sach=None)
            budget_rejs = [r for r in rejected if r.get("filter_key") == "budget"]
            elim_cnt = len(c_no_budget) if c_no_budget else len(budget_rejs)
            if elim_cnt > 0:
                eff_n_diag = max(1, len(stay_nights))
                unit_lbl_diag = self._budget_scope_unit_vi(budget_scope, budget_includes_tax)
                avail_prices_scope: List[float] = []
                for c_nb in c_no_budget:
                    p_sc = self._project_stay_cost_to_scope_vnd(
                        c_nb, eff_rooms_int, eff_n_diag, budget_scope, budget_includes_tax
                    )
                    if p_sc is not None and p_sc > 0:
                        avail_prices_scope.append(float(p_sc))
                avail_prices_scope.sort()
                if not avail_prices_scope:
                    sc_diag = _normalize_text(budget_scope or "per_room_night")
                    mult_diag = (
                        float(max(1, eff_rooms_int) * eff_n_diag)
                        if sc_diag in ("total stay", "total_stay")
                        else (float(max(1, eff_rooms_int)) if sc_diag in ("per night total", "per_night_total") else 1.0)
                    )
                    avail_prices_scope = sorted(
                        float(r["avg_price_vnd"]) * mult_diag
                        for r in budget_rejs
                        if r.get("avg_price_vnd") is not None
                    )
                min_p = avail_prices_scope[0] if avail_prices_scope else None
                min_p_txt = f" (mức thấp nhất hiện có: {_format_vnd_vi(min_p)}{unit_lbl_diag})" if min_p is not None else ""
                failed_constraints.append({
                    "filter": "budget",
                    "label": "Ngân sách tối đa",
                    "requested_value": round(float(ngan_sach), 2),
                    "budget_scope": budget_scope,
                    "budget_includes_tax": bool(budget_includes_tax),
                    "eliminated_count": elim_cnt,
                    "min_available_price_vnd": round(min_p, 2) if min_p is not None else None,
                    "explanation": (
                        f"Có {elim_cnt} lựa chọn phù hợp các tiêu chí khác nhưng cao hơn mức ngân sách "
                        f"{_format_vnd_vi(ngan_sach)}{unit_lbl_diag}{min_p_txt}."
                    ),
                })
                if min_p is not None and c_no_budget:
                    step_budget = ((int(min_p) // 100000) + 1) * 100000
                    if step_budget <= int(ngan_sach):
                        step_budget = ((int(ngan_sach) // 100000) + 1) * 100000
                    c_step, _ = _probe(ngan_sach=float(step_budget), strict_budget=True)
                    if not c_step:
                        step_budget += 100000
                        c_step, _ = _probe(ngan_sach=float(step_budget), strict_budget=True)
                    if c_step:
                        _add_relax({
                            "id": "relax_budget_min",
                            "filter": "budget",
                            "label": f"Nới ngân sách lên {_format_vnd_vi(step_budget)}{unit_lbl_diag} ({len(c_step)} lựa chọn)",
                            "adjust_params": {
                                "budget": step_budget,
                                "strict_budget": True,
                                "budget_scope": budget_scope,
                                "budget_includes_tax": bool(budget_includes_tax),
                            },
                            "preview_match_count": len(c_step),
                        })
                    _add_relax({
                        "id": "clear_budget",
                        "filter": "budget",
                        "label": f"Bỏ giới hạn ngân sách ({len(c_no_budget)} lựa chọn)",
                        "adjust_params": {"budget": None, "strict_budget": False},
                        "preview_match_count": len(c_no_budget),
                    })

        # 3. Loại hình lưu trú (property_type / loai_hinh)
        if prop_filter:
            c_no_prop, _ = _probe(loai_hinh=None)
            prop_rejs = [r for r in rejected if r.get("filter_key") == "property_type"]
            type_counts: Dict[str, int] = {}
            for c in c_no_prop:
                pt = str(c.get("_loai_hinh") or "Khách sạn")
                type_counts[pt] = type_counts.get(pt, 0) + 1
            mode_txt = " đặt trực tuyến" if che_do == "bookable" else ""
            failed_constraints.append({
                "filter": "property_type",
                "label": "Loại hình lưu trú",
                "requested_value": prop_filter,
                "eliminated_count": len(c_no_prop) if c_no_prop else len(prop_rejs),
                "available_property_types": type_counts,
                "explanation": f"Hiện chưa có {prop_filter}{mode_txt} phù hợp{city_suffix} với tiêu chí đã chọn.",
            })
            sorted_types = sorted(type_counts.items(), key=lambda kv: (-kv[1], kv[0]))
            if len(sorted_types) == 1 and tinh_thanh:
                pt_name, pt_cnt = sorted_types[0]
                _add_relax({
                    "id": f"switch_property_type_{_normalize_text(pt_name).replace(' ', '_')}",
                    "filter": "property_type",
                    "label": f"Xem {pt_name}{city_suffix} ({pt_cnt} hạng phòng)",
                    "adjust_params": {"property_type": pt_name},
                    "preview_match_count": pt_cnt,
                })
            elif sorted_types:
                _add_relax({
                    "id": "clear_property_type",
                    "filter": "property_type",
                    "label": f"Xem tất cả loại hình{mode_txt}{city_suffix} ({len(c_no_prop)} hạng phòng)",
                    "adjust_params": {"property_type": None},
                    "preview_match_count": len(c_no_prop),
                })
                for pt_name, pt_cnt in sorted_types[:2]:
                    _add_relax({
                        "id": f"switch_property_type_{_normalize_text(pt_name).replace(' ', '_')}",
                        "filter": "property_type",
                        "label": f"Xem {pt_name}{city_suffix} ({pt_cnt} hạng phòng)",
                        "adjust_params": {"property_type": pt_name},
                        "preview_match_count": pt_cnt,
                    })

        # 4. Sức chứa (adults + children vs rooms)
        cap_rejs = [r for r in rejected if r.get("filter_key") == "capacity"]
        room_relax_found = False
        if cap_rejs:
            for try_rooms in range(eff_rooms_int + 1, min(20, eff_rooms_int + 6) + 1):
                c_more, _ = _probe(so_phong=try_rooms, rooms_mode="exact")
                if c_more:
                    room_relax_found = True
                    failed_constraints.append({
                        "filter": "capacity",
                        "label": "Sức chứa phòng",
                        "requested_value": {"adults": so_nguoi_lon, "children": so_tre_em, "rooms": eff_rooms_int},
                        "eliminated_count": len(cap_rejs),
                        "suggested_rooms": try_rooms,
                        "explanation": (
                            f"Không có hạng phòng nào chứa đủ {so_nguoi_lon} người lớn"
                            + (f" và {so_tre_em} trẻ em" if so_tre_em > 0 else "")
                            + f" trong {eff_rooms_int} phòng."
                        ),
                    })
                    _add_relax({
                        "id": f"increase_rooms_{try_rooms}",
                        "filter": "capacity",
                        "label": f"Thử đổi sang {try_rooms} phòng ({len(c_more)} phương án phù hợp)",
                        "adjust_params": {"rooms": try_rooms, "rooms_mode": "exact"},
                        "preview_match_count": len(c_more),
                    })
                    break
            if not room_relax_found:
                failed_constraints.append({
                    "filter": "capacity",
                    "label": "Sức chứa phòng",
                    "requested_value": {"adults": so_nguoi_lon, "children": so_tre_em, "rooms": eff_rooms_int},
                    "eliminated_count": len(cap_rejs),
                    "explanation": (
                        f"Số lượng khách ({so_nguoi_lon} người lớn"
                        + (f", {so_tre_em} trẻ em" if so_tre_em > 0 else "")
                        + f") vượt quá sức chứa tối đa của {eff_rooms_int} phòng hiện có."
                    ),
                })

        # 5. Bán kính theo tọa độ xác minh (radius_km)
        if radius_active and radius_val is not None:
            c_no_rad, _ = _probe(ban_kinh_km=None)
            rad_rejs = [r for r in rejected if r.get("filter_key") == "radius"]
            est_excl_cnt = sum(1 for r in rad_rejs if r.get("ma_ly_do") == "estimated_coordinates_excluded")
            elim_rad = len(c_no_rad) if c_no_rad else len(rad_rejs)
            if elim_rad > 0 or est_excl_cnt > 0:
                est_note = (
                    f" ({est_excl_cnt} chỗ nghỉ chỉ có vị trí ước lượng theo khu vực nên không tính vào lọc bán kính chính xác.)"
                    if est_excl_cnt > 0
                    else ""
                )
                failed_constraints.append({
                    "filter": "radius",
                    "label": "Bán kính quanh điểm đến",
                    "requested_value": radius_val,
                    "eliminated_count": elim_rad,
                    "estimated_excluded_count": est_excl_cnt,
                    "explanation": f"Không tìm thấy chỗ nghỉ có tọa độ chính xác trong bán kính {radius_val:g} km quanh điểm đã chọn.{est_note}",
                })
                added_radius_steps = 0
                for step_km in (2.0, 5.0, 10.0, 25.0, 50.0):
                    if step_km <= radius_val:
                        continue
                    c_exp, _ = _probe(ban_kinh_km=step_km)
                    if c_exp:
                        _add_relax({
                            "id": f"expand_radius_{int(step_km)}km",
                            "filter": "radius",
                            "label": f"Mở rộng bán kính lên {step_km:g} km ({len(c_exp)} hạng phòng)",
                            "adjust_params": {"radius_km": step_km},
                            "preview_match_count": len(c_exp),
                        })
                        added_radius_steps += 1
                        if added_radius_steps >= 2:
                            break
                if c_no_rad:
                    _add_relax({
                        "id": "clear_radius",
                        "filter": "radius",
                        "label": f"Bỏ giới hạn bán kính ({len(c_no_rad)} hạng phòng)",
                        "adjust_params": {"radius_km": None},
                        "preview_match_count": len(c_no_rad),
                    })

        # 6. Tiện nghi bắt buộc (khi tiện nghi hợp lệ nhưng không có phòng nào có đủ đồng thời)
        if required_amenity_ids and not unknown_required_amenities:
            c_no_req_am, _ = _probe(required_amenity_ids=set(), unknown_required_amenities=[])
            req_am_rejs = [r for r in rejected if r.get("filter_key") == "required_amenities"]
            if c_no_req_am or req_am_rejs:
                req_names = [self.amenities_by_id[a] for a in sorted(required_amenity_ids) if a in self.amenities_by_id]
                failed_constraints.append({
                    "filter": "required_amenities",
                    "label": "Tiện nghi bắt buộc",
                    "requested_value": req_names,
                    "eliminated_count": len(c_no_req_am) if c_no_req_am else len(req_am_rejs),
                    "explanation": f"Chưa có hạng phòng nào có đồng thời tất cả tiện nghi bắt buộc ({', '.join(req_names)}).",
                })
                if c_no_req_am:
                    _add_relax({
                        "id": "clear_required_amenities",
                        "filter": "required_amenities",
                        "label": f"Bỏ lọc tiện nghi bắt buộc ({len(c_no_req_am)} hạng phòng)",
                        "adjust_params": {"required_amenities": []},
                        "preview_match_count": len(c_no_req_am),
                    })

        # 7. Tồn phòng theo ngày / Thiếu lịch giá mở bán
        inv_rejs = [r for r in rejected if r.get("filter_key") == "inventory"]
        if inv_rejs:
            failed_constraints.append({
                "filter": "inventory",
                "label": "Tình trạng phòng trống theo ngày",
                "requested_value": {"checkin": stay_nights[0] if stay_nights else None, "rooms": eff_rooms_int},
                "eliminated_count": len(inv_rejs),
                "explanation": "Các hạng phòng phù hợp đã hết phòng hoặc tạm đóng bán trong khoảng ngày bạn chọn.",
            })
            if eff_rooms_int > 1:
                for try_less in range(eff_rooms_int - 1, 0, -1):
                    c_less, _ = _probe(so_phong=try_less, rooms_mode="exact")
                    if c_less:
                        _add_relax({
                            "id": f"reduce_rooms_{try_less}",
                            "filter": "inventory",
                            "label": f"Giảm xuống {try_less} phòng ({len(c_less)} phương án còn trống)",
                            "adjust_params": {"rooms": try_less, "rooms_mode": "exact"},
                            "preview_match_count": len(c_less),
                        })
                        break

        price_rejs = [r for r in rejected if r.get("filter_key") == "price_missing"]
        if price_rejs:
            failed_constraints.append({
                "filter": "price_missing",
                "label": "Bảng giá theo ngày lưu trú",
                "requested_value": stay_nights[0] if stay_nights else None,
                "eliminated_count": len(price_rejs),
                "explanation": "Các hạng phòng trong khu vực chưa cập nhật giá mở bán trực tuyến cho khoảng ngày đã chọn.",
            })

        # 8. Kênh đặt trực tuyến (bookable_only) -> gợi ý rõ số cơ sở nhận yêu cầu tư vấn (KHÔNG tự động fallback im lặng!)
        if che_do == "bookable":
            c_ref, _ = _probe(che_do="reference", strict_budget=False, ngan_sach=None)
            if c_ref:
                if not failed_constraints:
                    failed_constraints.append({
                        "filter": "bookable_only",
                        "label": "Chỉ phòng đặt trực tuyến ngay",
                        "requested_value": True,
                        "eliminated_count": len(c_ref),
                        "explanation": (
                            f"Hiện chưa có phòng mở đặt trực tuyến ngay{city_suffix} cho tiêu chí này "
                            f"(hiện có {len(c_ref)} hạng phòng nhận gửi yêu cầu tư vấn)."
                        ),
                    })
                ref_label = (
                    f"Xem {len(c_ref)} {prop_filter} nhận yêu cầu tư vấn{city_suffix}"
                    if prop_filter
                    else f"Xem {len(c_ref)} hạng phòng gửi yêu cầu tư vấn{city_suffix}"
                )
                _add_relax({
                    "id": "include_reference_consultation",
                    "filter": "bookable_only",
                    "label": ref_label,
                    "adjust_params": {"bookable_only": False, "mode": "reference"},
                    "preview_match_count": len(c_ref),
                })

        # 9. Điểm đến / Tỉnh thành phố (nếu chưa có phương án nới nào khác hoặc khu vực đó trống)
        if tinh_thanh:
            c_no_city, _ = _probe(tinh_thanh=None)
            if c_no_city and not any(r["filter"] in ("budget", "property_type", "capacity", "radius", "bed_type") for r in relaxations):
                _add_relax({
                    "id": "clear_city",
                    "filter": "city",
                    "label": f"Mở rộng tìm kiếm trên toàn quốc ({len(c_no_city)} hạng phòng)",
                    "adjust_params": {"city": None},
                    "preview_match_count": len(c_no_city),
                })

        # 10. Gợi ý đối chứng đa trục (multi-axis counterfactual) khi giao đồng thời >=2 ràng buộc cứng
        # làm cho mọi phép nới đơn lẻ vẫn bằng 0 (VD: 4A+2C/1R + TP.HCM + giường tầng bắt buộc).
        if not relaxations:
            has_req_bed = bool((req_bed_list or unknown_bed_types) and eff_bed_mode == "required")
            try_more_rooms = min(20, eff_rooms_int + 1)
            multi_probes: List[Tuple[str, str, str, Dict[str, Any], Dict[str, Any]]] = []
            if has_req_bed and cap_rejs:
                multi_probes.append((
                    f"increase_rooms_{try_more_rooms}_and_clear_bed_types",
                    "multi_axis_capacity_bed",
                    f"Đổi sang {try_more_rooms} phòng và bỏ lọc cấu hình giường{city_suffix}",
                    {"so_phong": try_more_rooms, "rooms_mode": "exact", "bed_types": [], "bed_mode": None, "unknown_bed_types": []},
                    {"rooms": try_more_rooms, "rooms_mode": "exact", "bed_types": [], "bed_mode": None},
                ))
            if cap_rejs and tinh_thanh:
                multi_probes.append((
                    f"increase_rooms_{try_more_rooms}_and_clear_city",
                    "multi_axis_capacity_city",
                    f"Đổi sang {try_more_rooms} phòng và mở rộng toàn quốc",
                    {"so_phong": try_more_rooms, "rooms_mode": "exact", "tinh_thanh": None},
                    {"rooms": try_more_rooms, "rooms_mode": "exact", "city": None},
                ))
            if has_req_bed and tinh_thanh:
                multi_probes.append((
                    "clear_bed_types_and_clear_city",
                    "multi_axis_bed_city",
                    "Bỏ lọc cấu hình giường và mở rộng toàn quốc",
                    {"bed_types": [], "bed_mode": None, "unknown_bed_types": [], "tinh_thanh": None},
                    {"bed_types": [], "bed_mode": None, "city": None},
                ))
            if strict_budget and ngan_sach is not None and ngan_sach > 0 and tinh_thanh:
                multi_probes.append((
                    "clear_budget_and_clear_city",
                    "multi_axis_budget_city",
                    "Bỏ giới hạn ngân sách và mở rộng toàn quốc",
                    {"strict_budget": False, "ngan_sach": None, "tinh_thanh": None},
                    {"budget": None, "strict_budget": False, "city": None},
                ))
            for mp_id, mp_filter, mp_lbl, mp_ov, mp_adj in multi_probes:
                c_mp, _ = _probe(**mp_ov)
                if c_mp:
                    _add_relax({
                        "id": mp_id,
                        "filter": mp_filter,
                        "label": f"{mp_lbl} ({len(c_mp)} phương án phù hợp)",
                        "adjust_params": mp_adj,
                        "preview_match_count": len(c_mp),
                    })
            if not relaxations and (has_req_bed or tinh_thanh or (strict_budget and ngan_sach)):
                c_all_rel, _ = _probe(
                    so_phong=try_more_rooms,
                    rooms_mode="exact",
                    bed_types=[],
                    bed_mode=None,
                    unknown_bed_types=[],
                    tinh_thanh=None,
                    strict_budget=False,
                    ngan_sach=None,
                )
                if c_all_rel:
                    _add_relax({
                        "id": f"multi_axis_increase_rooms_{try_more_rooms}_relax_filters",
                        "filter": "multi_axis",
                        "label": f"Đổi sang {try_more_rooms} phòng và nới lỏng khu vực/giường ({len(c_all_rel)} phương án)",
                        "adjust_params": {
                            "rooms": try_more_rooms,
                            "rooms_mode": "exact",
                            "bed_types": [],
                            "bed_mode": None,
                            "city": None,
                            "budget": None,
                            "strict_budget": False,
                        },
                        "preview_match_count": len(c_all_rel),
                    })

        if not failed_constraints:
            failed_constraints.append({
                "filter": "combined",
                "label": "Tổ hợp tiêu chí hiện tại",
                "requested_value": None,
                "eliminated_count": 0,
                "explanation": "Hiện chưa có hạng phòng nào đáp ứng đồng thời tất cả tiêu chí bạn đã chọn.",
            })

        group_guidance = None
        if is_group_request:
            group_guidance = {
                "is_group_request": True,
                "cta_url": "yeu-cau-dat-phong.php",
                "message_vi": (
                    f"Đoàn đông ({so_nguoi_lon} người lớn"
                    + (f", {so_tre_em} trẻ em" if so_tre_em > 0 else "")
                    + f", {eff_rooms_int} phòng) vượt quá quỹ phòng mở bán tức thì tại một cơ sở. "
                    "Quý khách có thể gửi yêu cầu tư vấn đặt phòng theo đoàn để khách sạn sắp xếp tổ hợp phòng phù hợp."
                ),
            }

        return {
            "active_hard_filters": {
                "city": tinh_thanh or None,
                "property_type": prop_filter,
                "budget_per_night_vnd": round(float(ngan_sach), 2) if (ngan_sach is not None and ngan_sach > 0) else None,
                "budget_scope": budget_scope,
                "strict_budget": bool(strict_budget),
                "adults": so_nguoi_lon,
                "children": so_tre_em,
                "rooms": None if rooms_mode == "auto" else eff_rooms_int,
                "rooms_mode": rooms_mode,
                "bed_types": req_bed_list,
                "bed_mode": eff_bed_mode,
                "required_amenities": [self.amenities_by_id[a] for a in sorted(required_amenity_ids) if a in self.amenities_by_id],
                "radius_km": radius_val if radius_active else None,
                "bookable_only": bool(bookable_only),
                "checkin": stay_nights[0] if stay_nights else None,
                "nights": len(stay_nights),
            },
            "is_group_request": is_group_request,
            "group_consultation_guidance": group_guidance,
            "failed_constraints": failed_constraints,
            "relaxation_suggestions": relaxations,
            "relaxation_options": relaxations,
        }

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
        loai_hinh: Optional[str] = None,
        strict_budget: bool = False,
        vi_do_diem_den: Any = None,
        kinh_do_diem_den: Any = None,
        ban_kinh_km: Optional[float] = None,
        bookable_only: Optional[bool] = None,
        bed_types: Optional[Any] = None,
        bed_mode: Optional[str] = None,
        rooms_mode: str = "exact",
        budget_scope: str = "per_room_night",
        landmark_id: Optional[Any] = None,
        landmark_slug: Optional[str] = None,
        landmark_query: Optional[str] = None,
        trip_description: Optional[str] = None,
        include_directory_hotels: bool = False,
        include_conditional_fit: bool = False,
        include_unknown_capacity: bool = False,
        include_conditional_extra_bed: Optional[bool] = None,
        target_hotel_ids: Optional[Sequence[Any]] = None,
        budget_includes_tax: bool = False,
        skip_diversity_pruning: bool = False,
        ablation_mode: str = "adaptive_hybrid",
    ) -> Dict[str, Any]:
        """
        Gợi ý danh sách phòng / tổ hợp phòng phù hợp nhất bằng Content-Based Filtering (Cosine Similarity)
        kết hợp Thuật toán tối ưu tổ hợp phòng (Deterministic Bounded Branch-and-Bound / DP),
        thực thi toàn bộ điều kiện cứng TRƯỚC khi chấm điểm.
        """
        adults = _to_int_or_none(so_nguoi_lon)
        children = _to_int_or_none(so_tre_em)
        raw_rooms_str = str(so_phong).strip().lower() if so_phong is not None else ""
        if so_phong is None or raw_rooms_str in ("", "auto") or _normalize_text(rooms_mode) == "auto":
            eff_rooms_mode = "auto"
            rooms_req: Optional[int] = None
        else:
            eff_rooms_mode = "exact"
            rooms_req = _to_int_or_none(so_phong)

        budget = _to_float_or_none(ngan_sach) if ngan_sach is not None and str(ngan_sach).strip() != "" else None

        if (
            adults is None
            or adults < 1
            or children is None
            or children < 0
            or (eff_rooms_mode == "exact" and (rooms_req is None or rooms_req < 1))
        ):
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

        norm_bed_types, unknown_beds = normalize_bed_tokens(bed_types)
        eff_bed_mode = normalize_bed_mode(bed_mode, bool(norm_bed_types or unknown_beds))

        prop_filter = normalize_property_type(loai_hinh)
        radius_val = _to_float_or_none(ban_kinh_km) if ban_kinh_km is not None and str(ban_kinh_km).strip() != "" else None

        # Phân giải địa danh du lịch xác minh (`dia_danh_du_lich`) với bộ nhớ đệm theo danh mục bất biến
        lm_cache_key = (
            str(landmark_id) if landmark_id is not None else None,
            str(landmark_slug) if landmark_slug is not None else None,
            str(landmark_query) if landmark_query is not None else None,
            str(trip_description) if trip_description is not None else None,
            str(tinh_thanh) if tinh_thanh is not None else None,
            radius_val,
        )
        with self._landmark_cache_lock:
            lm_cached = self._landmark_cache.get(lm_cache_key, _LANDMARK_CACHE_MISS)
        if lm_cached is _LANDMARK_CACHE_MISS:
            landmark_resolved_raw = resolve_landmark(
                landmarks=self.landmarks,
                landmark_id=landmark_id,
                landmark_slug=landmark_slug,
                landmark_query=landmark_query,
                trip_description=trip_description,
                city_text=tinh_thanh,
                explicit_radius_km=radius_val,
            )
            with self._landmark_cache_lock:
                if len(self._landmark_cache) >= 512:
                    self._landmark_cache.clear()
                self._landmark_cache[lm_cache_key] = landmark_resolved_raw
            landmark_resolved = dict(landmark_resolved_raw) if landmark_resolved_raw is not None else None
        else:
            landmark_resolved = dict(lm_cached) if lm_cached is not None else None
        eff_dest_lat = vi_do_diem_den
        eff_dest_lng = kinh_do_diem_den
        eff_city = tinh_thanh
        if landmark_resolved is not None:
            has_explicit_coords = (
                eff_dest_lat is not None and str(eff_dest_lat).strip() != ""
                and eff_dest_lng is not None and str(eff_dest_lng).strip() != ""
            )
            if not has_explicit_coords:
                eff_dest_lat = landmark_resolved["lat"]
                eff_dest_lng = landmark_resolved["lng"]
            if radius_val is None:
                radius_val = float(landmark_resolved.get("default_radius_km") or 5.0)
                landmark_resolved["applied_radius_km"] = round(radius_val, 2)
            # Nếu người dùng truyền cụm tìm kiếm địa danh vào ô `city` (VD: "Khách sạn gần Đại Nam"),
            # không giữ nguyên chuỗi tự nhiên làm bộ lọc tên tỉnh mà dùng tọa độ + bán kính địa danh!
            if eff_city and _normalize_text(eff_city) != _normalize_text(landmark_resolved.get("city")):
                lm_hit_from_city = resolve_landmark(
                    landmarks=self.landmarks,
                    city_text=eff_city,
                    explicit_radius_km=radius_val,
                )
                if lm_hit_from_city is not None and lm_hit_from_city["landmark_id"] == landmark_resolved["landmark_id"]:
                    eff_city = None

        has_valid_dest = False
        if eff_dest_lat is not None and eff_dest_lng is not None:
            has_valid_dest = bool(kiem_tra_toa_do(eff_dest_lat, eff_dest_lng)["hop_le"])
        radius_active = bool(radius_val is not None and radius_val > 0 and has_valid_dest)

        req_mode = _normalize_text(che_do or "bookable")
        if req_mode not in ("bookable", "reference", "auto"):
            req_mode = "bookable"
        if bookable_only is True:
            req_mode = "bookable"
        eff_mode = "reference" if req_mode == "reference" else "bookable"
        silent_fallback_applied = False

        parsed_target_hotels: Optional[Set[int]] = None
        if target_hotel_ids is not None:
            th_set = {
                int(x)
                for x in (target_hotel_ids if isinstance(target_hotel_ids, (list, tuple, set)) else [target_hotel_ids])
                if _to_int_or_none(x) is not None and int(_to_int_or_none(x) or 0) > 0
            }
            if th_set:
                parsed_target_hotels = th_set

        # Chế độ bookable / bookable_only TUYỆT ĐỐI không bật conditional_total_only hoặc unknown capacity;
        # Riêng conditional_extra_bed (phòng đã xác minh max_adults + Cho_Phep_Giuong_Phu=1) chỉ bật khi include_conditional_fit=True
        eff_inc_cond = bool(include_conditional_fit and bookable_only is not True and req_mode != "bookable")
        eff_inc_cond_extra_bed = bool(include_conditional_fit)
        eff_inc_unk = bool(include_unknown_capacity and bookable_only is not True and req_mode != "bookable")

        # [BC178 W3-PERF-01] Bộ nhớ đệm tồn phòng, giá và khoảng cách theo từng request (dùng chung cho lọc chính & mọi counterfactual probe)
        req_price_cache: Dict[int, Tuple[bool, float, float, List[Dict[str, Any]], str]] = {}
        req_avail_cache: Dict[Tuple[int, int, int], Dict[str, Any]] = {}
        req_dist_cache: Dict[Tuple[int, float, float], Optional[float]] = {}

        candidates, rejected = self._filter_candidates(
            stay_nights=stay_nights,
            so_nguoi_lon=adults,
            so_tre_em=children,
            so_phong=rooms_req,
            required_amenity_ids=req_am_ids,
            unknown_required_amenities=unknown_req_am,
            tinh_thanh=eff_city,
            che_do=eff_mode,
            reference_today=reference_today,
            exclude_booking_id=exclude_booking_id,
            loai_hinh=prop_filter,
            ngan_sach=budget,
            strict_budget=bool(strict_budget),
            vi_do_diem_den=eff_dest_lat,
            kinh_do_diem_den=eff_dest_lng,
            ban_kinh_km=radius_val if radius_active else None,
            bed_types=norm_bed_types,
            bed_mode=eff_bed_mode,
            rooms_mode=eff_rooms_mode,
            budget_scope=budget_scope,
            checkin=ngay_nhan,
            checkout=ngay_tra,
            unknown_bed_types=unknown_beds,
            include_conditional_fit=eff_inc_cond,
            include_unknown_capacity=eff_inc_unk,
            include_conditional_extra_bed=eff_inc_cond_extra_bed,
            target_hotel_ids=parsed_target_hotels,
            price_cache=req_price_cache,
            availability_cache=req_avail_cache,
            distance_cache=req_dist_cache,
            budget_includes_tax=bool(budget_includes_tax),
        )
        solver_states_evaluated = self._last_solver_states_evaluated

        if not candidates and req_mode == "auto" and bookable_only is not True:
            ref_candidates, ref_rejected = self._filter_candidates(
                stay_nights=stay_nights,
                so_nguoi_lon=adults,
                so_tre_em=children,
                so_phong=rooms_req,
                required_amenity_ids=req_am_ids,
                unknown_required_amenities=unknown_req_am,
                tinh_thanh=eff_city,
                che_do="reference",
                reference_today=reference_today,
                exclude_booking_id=exclude_booking_id,
                loai_hinh=prop_filter,
                ngan_sach=budget,
                strict_budget=bool(strict_budget),
                vi_do_diem_den=eff_dest_lat,
                kinh_do_diem_den=eff_dest_lng,
                ban_kinh_km=radius_val if radius_active else None,
                bed_types=norm_bed_types,
                bed_mode=eff_bed_mode,
                rooms_mode=eff_rooms_mode,
                budget_scope=budget_scope,
                checkin=ngay_nhan,
                checkout=ngay_tra,
                unknown_bed_types=unknown_beds,
                include_conditional_fit=eff_inc_cond,
                include_unknown_capacity=eff_inc_unk,
                include_conditional_extra_bed=eff_inc_cond_extra_bed,
                target_hotel_ids=parsed_target_hotels,
                price_cache=req_price_cache,
                availability_cache=req_avail_cache,
                distance_cache=req_dist_cache,
                budget_includes_tax=bool(budget_includes_tax),
            )
            solver_states_evaluated += self._last_solver_states_evaluated
            if ref_candidates:
                eff_mode = "reference"
                candidates = ref_candidates
                rejected = ref_rejected
                silent_fallback_applied = True

        # Bổ sung cơ sở lưu trú tham khảo danh mục OSM xác minh (KS chưa có phòng + KS có phòng tham khảo NULL sức chứa)
        # CHỈ ở chế độ reference/auto (không phải bookable_only), KHÔNG có bộ lọc giường bắt buộc,
        # và KHÔNG bao giờ bỏ qua lỗi sức chứa (VD: trẻ em > 0, >2 người lớn, hoặc phòng thực tại khu vực bị loại vì capacity)!
        explicit_4state_flags = bool(eff_inc_cond or eff_inc_unk)
        no_unverified_cap_bypass = (
            bool(include_directory_hotels)
            or (
                not explicit_4state_flags
                and children == 0
                and adults <= 2
                and not any(r.get("filter_key") == "capacity" for r in rejected)
            )
        )
        allow_dir_ref = (
            bookable_only is not True
            and eff_bed_mode != "required"
            and no_unverified_cap_bypass
            and not unknown_req_am
            and not unknown_beds
            and (
                (eff_mode == "reference" and (landmark_resolved is not None or include_directory_hotels or (len(candidates) == 0 and (eff_city or prop_filter or radius_active))))
                or (req_mode == "auto" and len(candidates) == 0 and (landmark_resolved is not None or include_directory_hotels or eff_city or prop_filter))
            )
        )
        if allow_dir_ref:
            existing_cand_hotel_ids = {int(c["_ma_khach_san"]) for c in candidates if c.get("_ma_khach_san") is not None}
            dir_cands = self._filter_directory_reference_hotels(
                tinh_thanh=eff_city,
                loai_hinh=prop_filter,
                required_amenity_ids=req_am_ids,
                vi_do_diem_den=eff_dest_lat,
                kinh_do_diem_den=eff_dest_lng,
                ban_kinh_km=radius_val if radius_active else None,
                exclude_hotel_ids=existing_cand_hotel_ids,
                target_hotel_ids=parsed_target_hotels,
                include_unverified_roomed_hotels=(not explicit_4state_flags),
                ngan_sach=budget,
                strict_budget=bool(strict_budget),
                budget_scope=budget_scope,
                budget_includes_tax=bool(budget_includes_tax),
                nights_cnt=max(1, len(stay_nights)),
                rooms_cnt=max(1, int(rooms_req or 1)),
            )
            if dir_cands:
                if eff_mode != "reference":
                    eff_mode = "reference"
                    silent_fallback_applied = True
                candidates.extend(dir_cands)

        pre_radius_count = len(candidates) + sum(1 for r in rejected if r.get("filter_key") == "radius")

        if not candidates:
            diag = self._build_zero_match_diagnostics(
                stay_nights=stay_nights,
                so_nguoi_lon=adults,
                so_tre_em=children,
                so_phong=rooms_req,
                ngan_sach=budget,
                strict_budget=bool(strict_budget),
                required_amenity_ids=req_am_ids,
                unknown_required_amenities=unknown_req_am,
                tinh_thanh=eff_city,
                loai_hinh=prop_filter,
                vi_do_diem_den=eff_dest_lat,
                kinh_do_diem_den=eff_dest_lng,
                ban_kinh_km=radius_val if radius_active else None,
                che_do=eff_mode,
                bookable_only=(eff_mode == "bookable"),
                reference_today=reference_today,
                exclude_booking_id=exclude_booking_id,
                rejected=rejected,
                bed_types=norm_bed_types,
                bed_mode=eff_bed_mode,
                rooms_mode=eff_rooms_mode,
                budget_scope=budget_scope,
                unknown_bed_types=unknown_beds,
                price_cache=req_price_cache,
                availability_cache=req_avail_cache,
                distance_cache=req_dist_cache,
                budget_includes_tax=bool(budget_includes_tax),
            )
            if radius_active and radius_val is not None and pre_radius_count > 0:
                no_msg = (
                    f"Không tìm thấy loại phòng phù hợp trong bán kính {radius_val:g} km "
                    "quanh điểm đến đã chọn. Vui lòng mở rộng bán kính hoặc bỏ bộ lọc khoảng cách."
                )
            elif diag["failed_constraints"]:
                no_msg = str(diag["failed_constraints"][0].get("explanation") or "Không tìm thấy loại phòng phù hợp với tiêu chí đã chọn.")
            else:
                no_msg = "Không tìm thấy loại phòng phù hợp với tất cả tiêu chí đã chọn."
            return {
                "hop_le": True,
                "ma_loi": "no_candidates",
                "che_do_goi_y": eff_mode,
                "silent_fallback_applied": False,
                "pre_radius_candidate_count": pre_radius_count,
                "thong_bao": no_msg,
                "thuat_toan": "Content-Based Filtering (Cosine Similarity - Scikit-learn)",
                "solver_info": {
                    "name_vi": SOLVER_NAME_VI,
                    "is_ml_prediction": False,
                    "rooms_mode": eff_rooms_mode,
                    "multi_room_combos_evaluated": solver_states_evaluated,
                },
                "landmark_resolved": landmark_resolved,
                "effective_dest_lat": eff_dest_lat,
                "effective_dest_lng": eff_dest_lng,
                "effective_radius_km": radius_val if radius_active else None,
                "so_dem": len(stay_nights),
                "tong_ung_vien_ban_dau": len(self.rooms),
                "so_ung_vien_hop_le": 0,
                "goi_y": [],
                "loai_bo_chi_tiet": rejected,
                "zero_match_diagnostics": diag,
                "budget_scope_used": budget_scope,
                "budget_includes_tax": bool(budget_includes_tax),
                "tax_fee_applied": dict(self.system_tax_config),
            }

        user_vec, room_matrix = self._build_feature_vectors(
            candidates=candidates,
            so_nguoi_lon=adults,
            so_tre_em=children,
            so_phong=rooms_req or 1,
            ngan_sach=budget,
            desired_amenity_ids=all_target_am_ids,
            requested_bed_types=norm_bed_types,
            nights_cnt=max(1, len(stay_nights)),
            budget_scope=budget_scope,
            budget_includes_tax=bool(budget_includes_tax),
            ablation_mode=ablation_mode,
        )

        # Tính Cosine Similarity bằng Scikit-learn
        sim_scores = cosine_similarity(user_vec, room_matrix)[0]

        scored_items: List[Dict[str, Any]] = []
        so_dem_calc = max(1, len(stay_nights))
        for idx, cand in enumerate(candidates):
            raw_score = float(sim_scores[idx])
            combo = cand.get("_combo")
            is_dir_only = bool(cand.get("_is_directory_reference_only", False))

            # Áp dụng hệ số vừa vặn sức chứa cho tổ hợp đa phòng & thưởng nhẹ giường ưu tiên (Section XI)
            adj_score = raw_score
            if combo is not None and combo["is_multi_room_combo"]:
                excess_a = max(0, int(combo["total_max_adults"]) - adults)
                tightness = 1.0 / (1.0 + 0.12 * excess_a)
                adj_score = raw_score * (0.85 + 0.15 * tightness)
            if norm_bed_types and eff_bed_mode == "preferred" and not is_dir_only:
                bed_m = float(cand.get("_bed_match_score") or 0.0)
                adj_score = min(1.0, adj_score + 0.10 * bed_m)
            elif is_dir_only:
                # Cơ sở chỉ có hồ sơ tham khảo chưa có dữ liệu phòng xếp nhẹ sau cơ sở đã có danh mục phòng
                adj_score = adj_score * 0.92
            score = round(min(1.0, max(0.0, adj_score)), 4)

            cand_am = cand.get("_amenity_ids") or set()
            matched_am_names = [
                self.amenities_by_id[aid]
                for aid in sorted(all_target_am_ids & cand_am)
                if aid in self.amenities_by_id
            ]
            required_matched_names = [
                self.amenities_by_id[aid]
                for aid in sorted(req_am_ids & cand_am)
                if aid in self.amenities_by_id
            ]
            desired_matched_names = [
                self.amenities_by_id[aid]
                for aid in sorted(des_am_ids & cand_am)
                if aid in self.amenities_by_id
            ]
            desired_missing_names = [
                self.amenities_by_id[aid]
                for aid in sorted(des_am_ids - cand_am)
                if aid in self.amenities_by_id
            ]
            hotel_am_names = [
                self.amenities_by_id[aid]
                for aid in sorted(cand.get("_hotel_amenity_ids") or set())
                if aid in self.amenities_by_id
            ]
            room_am_names = [
                self.amenities_by_id[aid]
                for aid in sorted(cand.get("_room_amenity_ids") or set())
                if aid in self.amenities_by_id
            ]
            all_room_am_names = [
                self.amenities_by_id[aid]
                for aid in sorted(cand_am)
                if aid in self.amenities_by_id
            ]

            rooms_used = int(combo["rooms_count"]) if combo is not None else (0 if is_dir_only else (rooms_req or 1))
            gia_vnd = round(float(cand["_gia"]), 2) if cand.get("_gia") is not None else None
            tong_tien_phong = (
                round(float(cand.get("_tong_tien_phong") or round(gia_vnd * max(1, rooms_used) * so_dem_calc, 2)), 2)
                if gia_vnd is not None
                else None
            )
            _, rating_scale, display_rating, rating_audit_note = self._normalize_rating_honest(cand)

            if is_dir_only:
                alloc_mode = "directory_reference"
                ref_rm_cnt = int(cand.get("_reference_room_count") or 0)
                has_ref_rms = bool(cand.get("_has_reference_rooms") and ref_rm_cnt > 0)
                ref_preview = list(cand.get("_reference_rooms_preview") or [])
                if has_ref_rms:
                    bed_summaries = [str(x.get("bed_summary_vi") or "").strip() for x in ref_preview if str(x.get("bed_summary_vi") or "").strip()]
                    bed_summary = bed_summaries[0] if bed_summaries else f"Tham khảo {ref_rm_cnt} hạng phòng chính thức — liên hệ xác nhận"
                    exp_vi = f"Cơ sở lưu trú xác minh vị trí · có {ref_rm_cnt} hạng phòng tham khảo chính thức (liên hệ trực tiếp để xác nhận sức chứa và báo giá)"
                    room_type_name_out = f"Tham khảo {ref_rm_cnt} hạng phòng chính thức — liên hệ xác nhận"
                else:
                    bed_summary = "Chưa có dữ liệu hạng phòng chi tiết — liên hệ cơ sở lưu trú"
                    exp_vi = "Cơ sở lưu trú xác minh vị trí — liên hệ trực tiếp để kiểm tra hạng phòng"
                    room_type_name_out = "Liên hệ cơ sở lưu trú để xác nhận hạng phòng"
                bed_tags: List[str] = []
                bed_details: List[Dict[str, Any]] = []
                rooms_allocated: List[Dict[str, Any]] = []
                guest_alloc = {
                    "adults": adults,
                    "children": children,
                    "total_guests": adults + children,
                    "total_capacity_adults": None,
                    "total_capacity_children": None,
                    "total_capacity_total": None,
                    "rooms": [],
                }
                checkout_items: Dict[str, int] = {}
                checkout_qs = ""
                room_type_id_out = None
                tot_max_a = None
                tot_max_c = None
                tot_max_cap = None
                bed_match_val = 0.0
                flex_opts: List[Dict[str, Any]] = []
                extra_bed_ok = False
                extra_bed_fee = None
                hang_chuan = None
            elif combo is None:
                # Phòng tham khảo thuộc CONDITIONAL_FIT hoặc UNKNOWN_CAPACITY (có Ma_Loai_Phong thực, không tự suy diễn max_adults)
                lp_id_nv = int(cand["_ma_loai_phong"])
                prof_nv = cand.get("_bed_profile") or {}
                cap_fit_nv = cand.get("_cap_fit") or {}
                cap_state_nv = str(cand.get("_capacity_fit_state") or CAPACITY_UNKNOWN_CAPACITY)
                k_rm_nv = max(1, int(cand.get("_rooms_count") or rooms_req or 1))
                alloc_mode = "single_room" if k_rm_nv == 1 else "multi_room_homogeneous"
                bed_summary = str(prof_nv.get("bed_summary_vi") or cand.get("Loai_Giuong") or "").strip()
                bed_tags = list(prof_nv.get("bed_tags") or [])
                room_type_id_out = lp_id_nv
                raw_rt_name = str(cand.get("Ten_Loai_Phong") or "")
                room_type_name_out = raw_rt_name if k_rm_nv == 1 else f"{k_rm_nv} × {raw_rt_name}"
                raw_ma_nv = cap_fit_nv.get("max_adults")
                tot_max_a = (int(raw_ma_nv) * k_rm_nv) if raw_ma_nv is not None else None
                raw_mc_nv = cap_fit_nv.get("max_children")
                tot_max_c = (int(raw_mc_nv) * k_rm_nv) if raw_mc_nv is not None else None
                is_eb_cond = (cap_fit_nv.get("reason_code") == "conditional_extra_bed")
                raw_mt_nv = (
                    cap_fit_nv.get("effective_total_with_extra_bed")
                    if is_eb_cond and cap_fit_nv.get("effective_total_with_extra_bed") is not None
                    else cap_fit_nv.get("effective_total")
                )
                tot_max_cap = (int(raw_mt_nv) * k_rm_nv) if raw_mt_nv is not None else None
                bed_match_val = float(cand.get("_bed_match_score") if cand.get("_bed_match_score") is not None else 1.0)
                flex_opts = prof_nv.get("option_groups") or []
                extra_bed_ok = bool(prof_nv.get("extra_bed_allowed", False) or is_eb_cond)
                extra_bed_fee = (
                    cap_fit_nv.get("extra_bed_fee_vnd")
                    if is_eb_cond and cap_fit_nv.get("extra_bed_fee_vnd") is not None
                    else prof_nv.get("extra_bed_fee_vnd")
                )
                hang_chuan = prof_nv.get("hang_phong_chuan")
                gia_nv_night = _to_float_or_none(cand.get("_gia"))
                gia_nv_stay = _to_float_or_none(cand.get("_tong_tien_phong"))
                rooms_allocated = [{
                    "room_type_id": lp_id_nv,
                    "room_type_name": raw_rt_name,
                    "room_name": raw_rt_name,
                    "qty": k_rm_nv,
                    "bed_summary_vi": bed_summary,
                    "bed_details": prof_nv.get("primary_beds") or [],
                    "flexible_bed_options": flex_opts,
                    "is_flexible_bed": bool(prof_nv.get("is_flexible", False)),
                    "room_category_standard": hang_chuan,
                    "max_adults": raw_ma_nv,
                    "max_children": raw_mc_nv,
                    "total_cap": raw_mt_nv,
                    "extra_bed_allowed": extra_bed_ok,
                    "extra_bed_required": is_eb_cond,
                    "extra_bed_fee_vnd": extra_bed_fee,
                    "min_available": cand.get("_ton_phong_toi_thieu"),
                    "nightly_price": gia_nv_night,
                    "nightly_price_vnd": gia_nv_night,
                    "subtotal_price": gia_nv_stay,
                    "stay_total_vnd": gia_nv_stay,
                    "reference_price_vnd": _to_float_or_none(cand.get("_gia_tham_khao_vnd")) if not cand.get("_bookable", False) else None,
                    "image_url": cand.get("_image_url"),
                    "image_role": cand.get("_image_role"),
                    "image_forensic_class": cand.get("_image_forensic_class"),
                    "capacity_fit_state": cap_state_nv,
                }]
                bed_details = [{
                    "room_type_id": lp_id_nv,
                    "room_type_name": raw_rt_name,
                    "qty": k_rm_nv,
                    "beds": prof_nv.get("primary_beds") or [],
                    "flexible_bed_options": flex_opts,
                    "bed_summary_vi": bed_summary,
                    "max_adults": raw_ma_nv,
                    "max_children": raw_mc_nv,
                    "total_cap": raw_mt_nv,
                    "min_available": cand.get("_ton_phong_toi_thieu"),
                    "nightly_price_vnd": gia_nv_night,
                    "stay_total_vnd": gia_nv_stay,
                }]
                provisional_rooms_nv: List[Dict[str, Any]] = []
                if cap_state_nv == CAPACITY_CONDITIONAL_FIT and k_rm_nv >= 1 and int(adults) >= k_rm_nv:
                    if k_rm_nv == 1:
                        provisional_rooms_nv = [{
                            "room_index": 1,
                            "room_type_id": lp_id_nv,
                            "room_type_name": raw_rt_name,
                            "adults": int(adults),
                            "children": int(children),
                            "adults_assigned": int(adults),
                            "children_assigned": int(children),
                            "extra_bed_used": is_eb_cond,
                            "provisional_adult_limit_unverified": (not is_eb_cond),
                        }]
                    else:
                        base_a, rem_a = divmod(int(adults), k_rm_nv)
                        a_slots = [base_a + (1 if idx_r < rem_a else 0) for idx_r in range(k_rm_nv)]
                        c_slots = [0] * k_rm_nv
                        rem_c = int(children)
                        for idx_r in range(k_rm_nv):
                            if rem_c <= 0:
                                break
                            cap_c_room = rem_c
                            if raw_mc_nv is not None:
                                cap_c_room = min(cap_c_room, max(0, int(raw_mc_nv)))
                            if raw_mt_nv is not None:
                                cap_c_room = min(cap_c_room, max(0, int(raw_mt_nv) - a_slots[idx_r]))
                            c_slots[idx_r] = cap_c_room
                            rem_c -= cap_c_room
                        idx_c = 0
                        while rem_c > 0:
                            c_slots[idx_c % k_rm_nv] += 1
                            rem_c -= 1
                            idx_c += 1
                        provisional_rooms_nv = [
                            {
                                "room_index": idx_r + 1,
                                "room_type_id": lp_id_nv,
                                "room_type_name": raw_rt_name,
                                "adults": a_slots[idx_r],
                                "children": c_slots[idx_r],
                                "adults_assigned": a_slots[idx_r],
                                "children_assigned": c_slots[idx_r],
                                "extra_bed_used": is_eb_cond,
                                "provisional_adult_limit_unverified": (not is_eb_cond),
                            }
                            for idx_r in range(k_rm_nv)
                        ]
                guest_alloc = {
                    "adults": adults,
                    "children": children,
                    "total_guests": adults + children,
                    "total_capacity_adults": tot_max_a,
                    "total_capacity_children": tot_max_c,
                    "total_capacity_total": tot_max_cap,
                    "extra_bed_used": is_eb_cond,
                    "rooms": provisional_rooms_nv,
                }
                checkout_items = {}
                checkout_qs = ""
                bed_seg_nv = f" ({bed_summary})" if bed_summary else ""
                if cap_state_nv == CAPACITY_CONDITIONAL_FIT:
                    if is_eb_cond:
                        eb_fee_f = _to_float_or_none(extra_bed_fee)
                        fee_seg_nv = f", phụ phí dự kiến {_format_vnd_vi(eb_fee_f)}/đêm" if eb_fee_f is not None and eb_fee_f > 0 else ""
                        std_cap_nv = cap_fit_nv.get("effective_total")
                        exp_vi = (
                            f"{room_type_name_out}{bed_seg_nv} · sức chứa tiêu chuẩn {std_cap_nv} khách, "
                            f"phù hợp {adults} người lớn" + (f", {children} trẻ em" if children > 0 else "") +
                            f" khi kê thêm 1 giường phụ (tối đa {tot_max_cap} khách{fee_seg_nv}) — cần xác nhận giường phụ trước khi đặt"
                        )
                    else:
                        exp_vi = (
                            f"{room_type_name_out}{bed_seg_nv} · tổng sức chứa tối đa {tot_max_cap} khách · "
                            f"{CAPACITY_FIT_META[CAPACITY_CONDITIONAL_FIT]['capacity_fit_badge_vi']}"
                        )
                else:
                    exp_vi = (
                        f"{room_type_name_out}{bed_seg_nv} · "
                        f"{CAPACITY_FIT_META[CAPACITY_UNKNOWN_CAPACITY]['capacity_fit_badge_vi']} — vui lòng liên hệ xác nhận"
                    )
            else:
                assert combo is not None
                alloc_mode = combo["allocation_mode"]
                bed_summary = combo["bed_summary_vi"]
                bed_tags = combo["bed_tags"]
                bed_details = combo["bed_details"]
                rooms_allocated = combo["rooms_allocated"]
                guest_alloc = combo["guest_allocation"]
                checkout_items = combo["checkout_items"]
                checkout_qs = combo["checkout_query_string"]
                exp_vi = combo["explanation_vi"]
                room_type_id_out = combo["room_type_id"]
                room_type_name_out = combo["room_type_name"]
                tot_max_a = combo["total_max_adults"]
                tot_max_c = combo["total_max_children"]
                tot_max_cap = combo["total_max_capacity"]
                bed_match_val = combo["bed_match_score"]
                prim_prof = combo["primary_room"].get("_bed_profile") or {}
                flex_opts = prim_prof.get("option_groups") or []
                extra_bed_ok = bool(any((r.get("_bed_profile") or {}).get("extra_bed_allowed") for r, _ in combo["room_entries"]))
                extra_bed_fee = prim_prof.get("extra_bed_fee_vnd")
                hang_chuan = prim_prof.get("hang_phong_chuan")

            pub_reasons = self._build_public_reasons(
                cand=cand,
                ngan_sach=budget,
                required_matched=required_matched_names,
                desired_matched=desired_matched_names,
                so_nguoi_lon=adults,
                so_tre_em=children,
                so_phong=max(1, rooms_used),
                requested_property_type=prop_filter,
                requested_bed_types=norm_bed_types,
                bed_mode=eff_bed_mode,
                nights_cnt=so_dem_calc,
                budget_scope=budget_scope,
                budget_includes_tax=bool(budget_includes_tax),
            )
            ly_do_text = self._build_explanation(
                cand=cand,
                ngan_sach=budget,
                required_matched=required_matched_names,
                desired_matched=desired_matched_names,
                desired_missing=desired_missing_names,
                so_nguoi_lon=adults,
                so_tre_em=children,
                so_phong=max(1, rooms_used),
                requested_property_type=prop_filter,
                requested_bed_types=norm_bed_types,
                bed_mode=eff_bed_mode,
                nights_cnt=so_dem_calc,
                budget_scope=budget_scope,
                budget_includes_tax=bool(budget_includes_tax),
            )

            cap_state_out = str(
                cand.get("_capacity_fit_state")
                or (CAPACITY_UNKNOWN_CAPACITY if is_dir_only else CAPACITY_VERIFIED_FIT)
            )
            cap_meta_out = CAPACITY_FIT_META.get(cap_state_out, CAPACITY_FIT_META[CAPACITY_UNKNOWN_CAPACITY])
            cap_rank_out = int(cand.get("_capacity_fit_rank") or cap_meta_out["rank_priority"])
            cap_badge_out = str(cand.get("_capacity_fit_badge_vi") or cap_meta_out["capacity_fit_badge_vi"])
            cap_req_confirm_out = bool(
                cand.get("_requires_adult_limit_confirmation")
                if "_requires_adult_limit_confirmation" in cand
                else cap_meta_out["requires_adult_limit_confirmation"]
            )
            cap_allow_instant_out = bool(cand.get("_bookable", True) and cap_state_out == CAPACITY_VERIFIED_FIT)

            vat_pct_item = float(cand.get("_vat_pct") if cand.get("_vat_pct") is not None else self.system_tax_config["default_vat_pct"])
            svc_pct_item = float(cand.get("_service_fee_pct") if cand.get("_service_fee_pct") is not None else self.system_tax_config["default_service_fee_pct"])
            tot_tax_pct_item = round(vat_pct_item + svc_pct_item, 4)
            est_tax_vnd = (
                float(round(tong_tien_phong * (tot_tax_pct_item / 100.0)))
                if tong_tien_phong is not None
                else None
            )
            est_payable_vnd = (
                round(tong_tien_phong + est_tax_vnd, 2)
                if (tong_tien_phong is not None and est_tax_vnd is not None)
                else None
            )
            ref_stay_out = _to_float_or_none(cand.get("_reference_stay_total_vnd"))
            if ref_stay_out is None and not cand.get("_bookable", True):
                g_ref_out = _to_float_or_none(cand.get("_gia_tham_khao_vnd"))
                if g_ref_out is not None and g_ref_out > 0 and rooms_used > 0:
                    ref_stay_out = round(float(g_ref_out) * rooms_used * so_dem_calc, 2)

            scored_items.append({
                "ma_khach_san": cand["_ma_khach_san"],
                "ten_khach_san": cand.get("Ten_Khach_San", ""),
                "loai_hinh": cand.get("_loai_hinh", "Khách sạn"),
                "ten_tinh_thanh": cand.get("Ten_Tinh_Thanh", ""),
                "ma_loai_phong": room_type_id_out,
                "ten_loai_phong": room_type_name_out,
                "trang_thai_ks": cand.get("_trang_thai_ks", "active"),
                "bookable": bool(cand.get("_bookable", True)),
                "che_do_goi_y": eff_mode,
                "kenh_dat_phong": "online_booking" if cand.get("_bookable", True) else "reference_consultation_only",
                "is_directory_reference_only": is_dir_only,
                "capacity_fit_state": cap_state_out,
                "capacity_fit_rank": cap_rank_out,
                "capacity_fit_badge_vi": cap_badge_out,
                "capacity_fit_reason_code": (cand.get("_cap_fit") or {}).get("reason_code"),
                "requires_adult_limit_confirmation": cap_req_confirm_out,
                "allow_instant_booking": cap_allow_instant_out,
                "extra_bed_required": bool(cand.get("_extra_bed_required", False)),
                "allocation_mode": alloc_mode,
                "is_multi_room_combo": bool(rooms_used > 1),
                "rooms_count": rooms_used,
                "rooms_allocated": rooms_allocated,
                "loai_giuong": bed_summary,
                "bed_summary_vi": bed_summary,
                "bed_tags": bed_tags,
                "bed_match_score": bed_match_val,
                "bed_details": bed_details,
                "flexible_bed_options": flex_opts,
                "extra_bed_allowed": extra_bed_ok,
                "extra_bed_fee_vnd": extra_bed_fee,
                "hang_phong_chuan": hang_chuan,
                "image_url": cand.get("_image_url"),
                "image_role": cand.get("_image_role"),
                "image_forensic_class": cand.get("_image_forensic_class"),
                "gia_tham_khao_vnd": _to_float_or_none(cand.get("_gia_tham_khao_vnd")) if not cand.get("_bookable", True) else None,
                "reference_stay_total_vnd": ref_stay_out,
                "vat_pct": vat_pct_item,
                "service_fee_pct": svc_pct_item,
                "total_tax_fee_pct": tot_tax_pct_item,
                "tax_source": cand.get("_tax_source") or self.system_tax_config.get("source"),
                "estimated_tax_fee_vnd": est_tax_vnd,
                "estimated_total_payable_vnd": est_payable_vnd,
                "has_reference_rooms": bool(cand.get("_has_reference_rooms", not is_dir_only)),
                "reference_room_count": int(cand.get("_reference_room_count") or (1 if not is_dir_only else 0)),
                "reference_rooms_preview": list(cand.get("_reference_rooms_preview") or []),
                "total_max_adults": tot_max_a,
                "total_max_children": tot_max_c,
                "total_max_capacity": tot_max_cap,
                "guest_allocation": guest_alloc,
                "checkout_items": checkout_items,
                "checkout_query_string": checkout_qs,
                "explanation_vi": exp_vi,
                "ly_do_de_xuat": exp_vi,
                "gia_thuc_te_vnd": gia_vnd,
                "max_individual_room_night_vnd": (
                    _to_float_or_none(cand.get("_max_individual_room_night_vnd"))
                    or _room_max_night_pre_tax(cand, so_dem_calc, bool(cand.get("_bookable", True)))
                ),
                "tong_tien_du_kien_vnd": tong_tien_phong,
                "chi_tiet_gia_tung_dem": cand.get("_nightly_breakdown", []),
                "diem_tuong_dong": score,
                "so_sao": _to_int_or_none(cand.get("_so_sao")),
                "diem_danh_gia": (
                    None
                    if rating_scale == "unrated"
                    else (display_rating if display_rating is not None else _to_float_or_none(cand.get("_diem_danh_gia")))
                ),
                "thang_diem_danh_gia": rating_scale,
                "so_danh_gia_xac_thuc": cand.get("_verified_review_count"),
                "so_danh_gia_danh_muc": cand.get("_catalog_review_count"),
                "ghi_chu_danh_gia": rating_audit_note,
                "dien_tich_m2": cand.get("_dien_tich"),
                "suc_chua_nguoi_lon": tot_max_a if (rooms_used > 1) else cand.get("_max_adults"),
                "suc_chua_tre_em": tot_max_c if (rooms_used > 1) else (cand.get("_eff_max_children") if cand.get("_max_children_verified") else cand.get("_max_children")),
                "ton_phong_toi_thieu": cand.get("_ton_phong_toi_thieu"),
                "ton_phong_tho_toi_thieu": cand.get("_ton_phong_tho_toi_thieu"),
                "phong_giu_tra_muon_96_theo_ngay": cand.get("_late_checkout_by_date", {}),
                "phong_giu_tra_muon_96_toi_da": cand.get("_late_checkout_reserved_max", 0),
                "don_giu_tra_muon_96_ids": cand.get("_late_checkout_holding_booking_ids", []),
                "tien_nghi_bat_buoc_dat": req_am_ids.issubset(cand_am),
                "tien_nghi_khop": matched_am_names,
                "tien_nghi_mong_muon_khop": desired_matched_names,
                "tien_nghi_mong_muon_thieu": desired_missing_names,
                "tien_nghi_khach_san": hotel_am_names,
                "tien_nghi_loai_phong": room_am_names,
                "tat_ca_tien_nghi": all_room_am_names,
                "public_reasons": pub_reasons,
                "ly_do_goi_y": ly_do_text,
                "_vi_do": cand.get("Vi_Do"),
                "_kinh_do": cand.get("Kinh_Do"),
                "_toa_do_uoc_luong": bool(cand.get("_toa_do_uoc_luong", False)),
                "_muc_do_chinh_xac_toa_do": cand.get("_muc_do_chinh_xac_toa_do"),
            })

        # Xếp hạng theo thứ tự tầng 4 trạng thái (VERIFIED_FIT=1 > CONDITIONAL_FIT=2 > UNKNOWN_CAPACITY=3),
        # trong từng tầng xếp giảm dần theo điểm tương đồng, ưu tiên giá thấp hơn và mã ổn định
        scored_items.sort(
            key=lambda x: (
                int(x.get("capacity_fit_rank") or 1),
                -x["diem_tuong_dong"],
                x["gia_thuc_te_vnd"] if x["gia_thuc_te_vnd"] is not None else float("inf"),
                int(x["ma_khach_san"]),
                int(x["ma_loai_phong"] or 0),
                x["allocation_mode"],
            )
        )

        # Với tổ hợp nhiều phòng / chế độ auto, giữ đa dạng tối đa 3 tổ hợp đại diện / khách sạn
        # (khi skip_diversity_pruning=True, HybridRoomRecommender sẽ thực hiện pruning SAU khi chấm điểm Hybrid để tránh BS-06!)
        if skip_diversity_pruning:
            diversified = list(scored_items)
        else:
            diversified = select_diverse_hotel_combos(
                scored_items,
                max_per_hotel=3,
                rooms_mode=eff_rooms_mode,
                requested_rooms=rooms_req,
            )
            diversified.sort(
                key=lambda x: (
                    int(x.get("capacity_fit_rank") or 1),
                    -x["diem_tuong_dong"],
                    x["gia_thuc_te_vnd"] if x["gia_thuc_te_vnd"] is not None else float("inf"),
                    int(x["ma_khach_san"]),
                    int(x["ma_loai_phong"] or 0),
                    x["allocation_mode"],
                )
            )

        limit = max(1, int(top_k)) if top_k else len(diversified)
        top_items = diversified[:limit]
        for rank, item in enumerate(top_items, start=1):
            item["thu_hang"] = rank

        return {
            "hop_le": True,
            "ma_loi": "ok",
            "che_do_goi_y": eff_mode,
            "silent_fallback_applied": silent_fallback_applied,
            "pre_radius_candidate_count": pre_radius_count,
            "thong_bao": f"Đã gợi ý {len(top_items)}/{len(diversified)} phương án phòng phù hợp ({'đặt theo yêu cầu' if eff_mode == 'reference' else 'đặt trực tuyến'}).",
            "thuat_toan": "Content-Based Filtering (Cosine Similarity - Scikit-learn)",
            "solver_info": {
                "name_vi": SOLVER_NAME_VI,
                "is_ml_prediction": False,
                "rooms_mode": eff_rooms_mode,
                "multi_room_combos_evaluated": solver_states_evaluated,
            },
            "landmark_resolved": landmark_resolved,
            "effective_dest_lat": eff_dest_lat,
            "effective_dest_lng": eff_dest_lng,
            "effective_radius_km": radius_val if radius_active else None,
            "so_dem": len(stay_nights),
            "tien_nghi_bat_buoc": [self.amenities_by_id[aid] for aid in sorted(req_am_ids)],
            "tien_nghi_mong_muon": [self.amenities_by_id[aid] for aid in sorted(des_am_ids)],
            "tong_ung_vien_ban_dau": len(self.rooms),
            "so_ung_vien_hop_le": len(diversified),
            "goi_y": top_items,
            "loai_bo_chi_tiet": rejected,
            "zero_match_diagnostics": None,
            "budget_scope_used": budget_scope,
            "budget_includes_tax": bool(budget_includes_tax),
            "tax_fee_applied": dict(self.system_tax_config),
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
    "CANONICAL_PROPERTY_TYPES",
    "DEFAULT_AI_CATALOG_TTL_SEC",
    "DEFAULT_AI_CATALOG_SWR_SEC",
    "SQL_ACTIVE_LATE_CHECKOUT_BOOKINGS",
    "normalize_property_type",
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
