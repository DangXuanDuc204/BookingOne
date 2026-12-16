"""
Flask REST API cho hệ tư vấn Hybrid Recommendation của BookingOne.

Endpoints:
- GET  /api/health                  : Kiểm tra trạng thái API, kết nối MySQL và `database_name` thực tế từ `SELECT DATABASE()`.
- POST /api/recommendations         : Gọi trực tiếp `HybridRoomRecommender` từ `goi_y_ket_hop.py`
                                      để gợi ý Top-N loại phòng theo điểm tổng hợp Hybrid (0.40/0.25/0.20/0.15),
                                      tích hợp bảo vệ tồn phòng 2 chiều `#96` (Chiều 2: trừ suất giữ trả phòng muộn 15:00).
- POST /api/room-availability       : Kiểm tra tồn phòng khả dụng 2 chiều `#96` cho từng loại phòng & khoảng ngày
                                      (đồng bộ 100% với PHP `checkRoomAvailability()` Chiều 2A).
- POST /api/service-recommendations : Xếp hạng dịch vụ phụ trợ đã xác minh của đúng một khách sạn (Rule-Based ServiceRecommender),
                                      tích hợp kiểm tra quỹ suất luân chuyển `#96` Chiều 1.
- GET  /api/price-model-status      : Báo cáo trạng thái sẵn sàng dữ liệu giá phòng VNĐ (giá Checkout luôn đọc trực tiếp từ MySQL `GIA_PHONG`).
"""

from __future__ import annotations

import hashlib
import hmac
import json
import logging
import os
import subprocess
import sys
import threading
import time
from typing import Any, Callable, Dict, List, Optional, Tuple

from flask import Flask, jsonify, request
from flask_cors import CORS
from werkzeug.exceptions import BadRequest

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(CURRENT_DIR)
if PROJECT_ROOT not in sys.path:
    sys.path.insert(0, PROJECT_ROOT)

from src.bo_giai_to_hop_phong import (
    CAPACITY_FIT_META,
    CAPACITY_UNKNOWN_CAPACITY,
    CAPACITY_VERIFIED_FIT,
    SOLVER_NAME_VI,
    _is_per_room_night_scope,
    compute_evaluated_stay_cost_vnd,
    normalize_bed_mode,
    normalize_bed_tokens,
)
from src.goi_y_dich_vu import (
    ServiceRecommender,
    invalidate_service_catalog_cache,
    load_service_catalog_from_mysql,
)
from src.goi_y_ket_hop import (
    VALID_ABLATION_MODES,
    HybridRoomRecommender,
    normalize_ablation_mode,
)
from src.bo_nap_mo_hinh_tu_van import (
    HAMOS_ATTRIBUTION,
    get_hamos_runtime_manager,
)
from src.goi_y_theo_noi_dung import (
    BUSINESS_TZ_NAME,
    BUSINESS_TZ_OFFSET,
    DEFAULT_PHP_CLI,
    ContentBasedRoomRecommender,
    _enumerate_stay_nights,
    _normalize_text,
    _parse_date,
    _resolve_db_config,
    _to_float_or_none,
    _to_int_or_none,
    get_business_now,
    get_business_today_ymd,
    get_catalog_cache_swr_sec,
    get_catalog_cache_ttl_sec,
    invalidate_bookingone_catalog_cache,
    load_bookingone_catalog_from_mysql,
    normalize_property_type,
    ping_mysql_health,
)
from src.tinh_khoang_cach import kiem_tra_toa_do


class _BusinessTzFormatter(logging.Formatter):
    """Định dạng timestamp log theo múi giờ chuẩn Asia/Ho_Chi_Minh (+07:00)."""

    def formatTime(self, record, datefmt=None):
        dt = get_business_now()
        if datefmt:
            return dt.strftime(datefmt)
        return dt.isoformat(timespec="seconds")


logger = logging.getLogger("bookingone.recommendation_api")
if not logger.handlers:
    _fmt = _BusinessTzFormatter("[%(asctime)s] %(levelname)s %(name)s: %(message)s")
    _sh = logging.StreamHandler()
    _sh.setFormatter(_fmt)
    logger.setLevel(logging.INFO)
    logger.addHandler(_sh)
    logger.propagate = False
    _log_file = os.getenv("BOOKINGONE_LOG_FILE", "").strip()
    if _log_file:
        try:
            os.makedirs(os.path.dirname(os.path.abspath(_log_file)), exist_ok=True)
            _fh = logging.FileHandler(_log_file, encoding="utf-8")
            _fh.setFormatter(_fmt)
            logger.addHandler(_fh)
        except OSError:
            pass

DEFAULT_ALLOWED_ORIGINS: List[str] = [
    "http://localhost",
    "http://127.0.0.1",
]

INTERNAL_API_TOKEN_HEADER = "X-BookingOne-Internal-Token"
INTERNAL_API_TOKEN_ENV_KEY = "BOOKINGONE_INTERNAL_API_TOKEN"
AI_INTERNAL_API_TOKEN_ENV_KEY = "BOOKINGONE_AI_INTERNAL_TOKEN"
API_VERSION = "bc173"


class DatabaseConnectionError(RuntimeError):
    """Lỗi kết nối hoặc truy vấn cơ sở dữ liệu MySQL."""


def _read_token_from_env_file(token_file: str) -> str:
    """Đọc BOOKINGONE_AI_INTERNAL_TOKEN hoặc BOOKINGONE_INTERNAL_API_TOKEN từ file .env ngoài webroot."""
    if not token_file or not os.path.isfile(token_file):
        return ""
    found: Dict[str, str] = {}
    try:
        with open(token_file, "r", encoding="utf-8-sig") as fh:
            for raw_line in fh:
                line = raw_line.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                k, v = line.split("=", 1)
                k_clean = k.strip()
                if k_clean in (AI_INTERNAL_API_TOKEN_ENV_KEY, INTERNAL_API_TOKEN_ENV_KEY):
                    v_clean = v.strip().strip('"').strip("'")
                    if v_clean:
                        found[k_clean] = v_clean
    except OSError:
        return ""
    return found.get(AI_INTERNAL_API_TOKEN_ENV_KEY) or found.get(INTERNAL_API_TOKEN_ENV_KEY) or ""


def _resolve_internal_api_token(override: Optional[str] = None) -> str:
    """
    [BC173 GATE 30] Nạp mã xác thực nội bộ server-to-server dùng cho mọi route dữ liệu/AI & cache invalidation.
    Thứ tự ưu tiên (đồng bộ 100% với PHP `config/env-loader.php::boGetAiInternalToken()`):
    1. Tham số `internal_api_token` truyền tường minh vào `create_app()` (phục vụ kiểm thử/nhúng).
    2. Biến môi trường `BOOKINGONE_AI_INTERNAL_TOKEN` hoặc `BOOKINGONE_INTERNAL_API_TOKEN`.
    3. File ngoài webroot `config_secrets/ai_internal_token.local.env` (hoặc `BOOKINGONE_AI_TOKEN_ENV_FILE` / `BOOKINGONE_SECRETS_DIR`).
    4. Fallback ngoài webroot `config_secrets/app_secrets.local.env` và `storage_secure_config/ai_internal_token.local.env`.
    """
    if override is not None:
        return str(override).strip()
    for env_key in (AI_INTERNAL_API_TOKEN_ENV_KEY, INTERNAL_API_TOKEN_ENV_KEY):
        env_tok = os.getenv(env_key, "").strip()
        if env_tok:
            return env_tok

    repo_root = os.path.dirname(PROJECT_ROOT)
    secrets_dir = os.getenv("BOOKINGONE_SECRETS_DIR", "").strip() or os.path.join(repo_root, "config_secrets")
    explicit_file = os.getenv("BOOKINGONE_AI_TOKEN_ENV_FILE", "").strip()

    candidate_files = [
        explicit_file,
        os.path.join(secrets_dir, "ai_internal_token.local.env"),
        os.path.join(repo_root, "config_secrets", "ai_internal_token.local.env"),
        os.path.join(secrets_dir, "app_secrets.local.env"),
        os.path.join(repo_root, "config_secrets", "app_secrets.local.env"),
        os.path.join(repo_root, "storage_secure_config", "ai_internal_token.local.env"),
    ]
    seen_paths = set()
    for path in candidate_files:
        if not path:
            continue
        norm_p = os.path.normcase(os.path.abspath(path))
        if norm_p in seen_paths:
            continue
        seen_paths.add(norm_p)
        tok = _read_token_from_env_file(path)
        if tok:
            return tok
    return ""


def _parse_and_authorize_exclude_booking_id(
    payload: Dict[str, Any],
    endpoint: str,
    expected_token: str,
) -> Tuple[int, Optional[Tuple[Any, int]]]:
    """
    [BC166 Security Hardening] Kiểm tra và xác thực tham số `exclude_booking_id`.
    - Bỏ qua hoặc `0`: hợp lệ cho mọi client công khai (`exclude_booking_id = 0`).
    - Không phải số nguyên hoặc `< 0`: trả HTTP 400 (`invalid_exclude_booking_id`).
    - `> 0`: CHỈ cho phép khi request nội bộ cung cấp header `X-BookingOne-Internal-Token`
      khớp constant-time (`hmac.compare_digest`) với token cấu hình phía server.
      Mọi client công khai / thiếu header / sai token / server chưa cấu hình token
      đều bị chặn fail-closed với HTTP 403 (`unauthorized_exclude_booking_id`).
    """
    raw_excl = payload.get("exclude_booking_id", 0)
    if raw_excl is None or str(raw_excl).strip() == "":
        return 0, None

    parsed_excl = _to_int_or_none(raw_excl)
    if parsed_excl is None or parsed_excl < 0:
        return 0, (
            jsonify({
                "success": False,
                "error_code": "invalid_exclude_booking_id",
                "message": "exclude_booking_id phải là số nguyên >= 0.",
            }),
            400,
        )

    if parsed_excl == 0:
        return 0, None

    provided_token = (request.headers.get(INTERNAL_API_TOKEN_HEADER) or "").strip()
    if not expected_token or not provided_token or not hmac.compare_digest(provided_token, expected_token):
        logger.warning(
            "Blocked unauthorized exclude_booking_id=%d on %s (missing/invalid %s)",
            parsed_excl,
            endpoint,
            INTERNAL_API_TOKEN_HEADER,
        )
        return 0, (
            jsonify({
                "success": False,
                "error_code": "unauthorized_exclude_booking_id",
                "message": "Tham số exclude_booking_id chỉ được phép dùng từ yêu cầu nội bộ đã xác thực quyền sở hữu đơn đặt phòng.",
            }),
            403,
        )

    return parsed_excl, None


def _resolve_allowed_origins(override: Optional[List[str]] = None) -> List[str]:
    if override is not None:
        return override
    env_val = os.getenv("BOOKINGONE_ALLOWED_ORIGINS", "").strip()
    if env_val:
        origins = [o.strip() for o in env_val.split(",") if o.strip() and o.strip() != "*"]
        if origins:
            return origins
    return list(DEFAULT_ALLOWED_ORIGINS)


def _format_service_item(svc: Dict[str, Any]) -> Dict[str, Any]:
    """Chuẩn hóa cấu trúc JSON trả về cho từng dịch vụ đi kèm."""
    is_included = bool(svc.get("bao_gom_trong_gia_phong", False))
    is_free = bool(svc.get("la_mien_phi", False))
    if is_included:
        pricing_type = "included"
    elif is_free:
        pricing_type = "free"
    elif svc.get("gia_vnd") is None:
        pricing_type = "unknown"
    else:
        pricing_type = "paid"

    score_val = svc.get("diem_phu_hop")
    return {
        "service_id": svc.get("ma_dich_vu"),
        "service_name": svc.get("ten_dich_vu"),
        "description": svc.get("mo_ta", ""),
        "service_category": svc.get("loai_dich_vu"),
        "price_vnd": svc.get("gia_vnd"),
        "unit": svc.get("don_vi_tinh"),
        "pricing_type": pricing_type,
        "is_free": is_free,
        "is_paid": (pricing_type == "paid"),
        "included_in_room_rate": is_included,
        "partial_cart_inclusion": bool(svc.get("partial_cart_inclusion", False)),
        "included_for_room_type_ids": svc.get("included_for_room_type_ids"),
        "default_selected": False,
        "situational_highlight": bool(svc.get("situational_highlight", False)),
        "prior_tiebreaker": svc.get("prior_tiebreaker_applied", 0.0),
        "over_service_budget": bool(svc.get("over_service_budget", False)),
        "score": score_val if score_val is not None else 0.0,
        "suitability_score": score_val,
        "score_components": svc.get("diem_thanh_phan"),
        "service_provenance": svc.get("service_provenance", "verified_catalog"),
        "provenance_label": svc.get("provenance_label", "Đã xác minh danh mục"),
        "is_internal_service": bool(svc.get("is_internal_service", False)),
        "verification_source_url": svc.get("nguon_xac_minh_url"),
        "availability_status": svc.get("availability_status", "available"),
        "policy_disclosure": svc.get("policy_disclosure"),
        "turnover_check": svc.get("turnover_check"),
        "unit_pricing": svc.get("unit_pricing"),
        "reason": svc.get("ly_do_goi_y", svc.get("ly_do", "")),
    }


def _format_recommendation_item(
    item: Dict[str, Any],
    service_rec: Optional[Dict[str, Any]] = None,
    budget_per_night: Optional[float] = None,
    total_stay_budget: Optional[float] = None,
    budget_scope: str = "per_room_night",
    nights_cnt: int = 1,
    budget_includes_tax: bool = False,
) -> Dict[str, Any]:
    """Chuẩn hóa cấu trúc JSON trả về cho từng phòng / tổ hợp phòng gợi ý (BC179 + tương thích ngược 100% BC175..BC178)."""
    dtp = item.get("diem_thanh_phan", {})
    svc_payload = service_rec or {}
    rec_services = [_format_service_item(s) for s in svc_payload.get("goi_y_dich_vu", [])]
    included_services = [_format_service_item(s) for s in svc_payload.get("dich_vu_da_bao_gom", [])]
    is_bookable = bool(item.get("bookable", True))
    actual_price = _to_float_or_none(item.get("gia_thuc_te_vnd"))
    est_total = _to_float_or_none(item.get("tong_tien_du_kien_vnd"))
    ref_price = _to_float_or_none(item.get("gia_tham_khao_vnd")) if not is_bookable else None
    ref_stay_total = _to_float_or_none(item.get("reference_stay_total_vnd")) if not is_bookable else None
    rooms_count = max(0, _to_int_or_none(item.get("rooms_count")) if item.get("rooms_count") is not None else 1)
    item_tax_pct = float(item.get("total_tax_fee_pct") or 0.0)

    eff_total_budget = total_stay_budget
    if budget_per_night is not None and budget_per_night > 0:
        scope_norm = _normalize_text(budget_scope or "per_room_night")
        if scope_norm in ("total stay", "total_stay"):
            eff_total_budget = round(float(budget_per_night), 2)
        elif scope_norm in ("per night total", "per_night_total"):
            eff_total_budget = round(float(budget_per_night) * max(1, int(nights_cnt)), 2)
        else:
            eff_total_budget = round(float(budget_per_night) * max(1, int(nights_cnt)) * max(1, rooms_count or 1), 2)

    over_budget = False
    over_budget_ratio: Optional[float] = None
    over_budget_amount_vnd: Optional[float] = None
    if budget_per_night is not None and budget_per_night > 0:
        if _is_per_room_night_scope(budget_scope):
            # BC181 Official FE05 Decision: per_room_night checks max individual room night price <= budget_per_night
            raw_max_rn = _to_float_or_none(item.get("max_individual_room_night_vnd"))
            if raw_max_rn is None:
                alloc_maxes = [
                    p_val
                    for p_val in (
                        _to_float_or_none(a.get("max_night_price_vnd"))
                        or _to_float_or_none(a.get("nightly_price_vnd"))
                        or _to_float_or_none(a.get("reference_price_vnd"))
                        for a in (item.get("rooms_allocated") or [])
                    )
                    if p_val is not None and p_val > 0
                ]
                if alloc_maxes:
                    raw_max_rn = max(alloc_maxes)
            if raw_max_rn is None and rooms_count <= 1:
                nb_prices = [
                    p_nb
                    for p_nb in (
                        _to_float_or_none(nb.get("gia_thuc_te"))
                        for nb in (item.get("chi_tiet_gia_tung_dem") or [])
                    )
                    if p_nb is not None and p_nb > 0
                ]
                if nb_prices:
                    raw_max_rn = max(nb_prices)
            if raw_max_rn is None:
                raw_max_rn = actual_price if actual_price is not None else ref_price
            eval_max_rn = (
                compute_evaluated_stay_cost_vnd(raw_max_rn, bool(budget_includes_tax), item_tax_pct)
                if raw_max_rn is not None and raw_max_rn > 0
                else None
            )
            if eval_max_rn is not None:
                if eval_max_rn > budget_per_night + 1e-6:
                    over_budget = True
                    over_budget_ratio = round(eval_max_rn / budget_per_night, 2)
                    over_budget_amount_vnd = round(eval_max_rn - budget_per_night, 2)
                else:
                    over_budget_amount_vnd = 0.0
        else:
            base_stay_cmp = est_total
            if base_stay_cmp is None and ref_stay_total is not None:
                base_stay_cmp = ref_stay_total
            elif base_stay_cmp is None and ref_price is not None and ref_price > 0:
                base_stay_cmp = round(ref_price * max(1, int(nights_cnt)) * max(1, rooms_count or 1), 2)
            eval_stay_cmp = (
                compute_evaluated_stay_cost_vnd(base_stay_cmp, bool(budget_includes_tax), item_tax_pct)
                if base_stay_cmp is not None
                else None
            )
            if eval_stay_cmp is not None and eff_total_budget is not None and eff_total_budget > 0:
                if eval_stay_cmp > eff_total_budget + 1e-6:
                    over_budget = True
                    over_budget_ratio = round(eval_stay_cmp / eff_total_budget, 2)
                    over_budget_amount_vnd = round(eval_stay_cmp - eff_total_budget, 2)
                else:
                    over_budget_amount_vnd = 0.0
            elif actual_price is not None:
                eval_rn = compute_evaluated_stay_cost_vnd(actual_price, bool(budget_includes_tax), item_tax_pct) or actual_price
                if eval_rn > budget_per_night + 1e-6:
                    over_budget = True
                    over_budget_ratio = round(eval_rn / budget_per_night, 2)
                    over_budget_amount_vnd = round(eval_rn - budget_per_night, 2)
                else:
                    over_budget_amount_vnd = 0.0

    bed_summary = str(item.get("bed_summary_vi") or item.get("loai_giuong") or "").strip()
    bed_details = list(item.get("bed_details") or [])
    rooms_allocated = list(item.get("rooms_allocated") or [])
    explanation_vi = str(item.get("explanation_vi") or item.get("ly_do_khach_hang") or item.get("giai_thich_ket_hop") or "").strip()

    cap_state = str(
        item.get("capacity_fit_state")
        or (CAPACITY_VERIFIED_FIT if is_bookable else CAPACITY_UNKNOWN_CAPACITY)
    )
    cap_meta = CAPACITY_FIT_META.get(cap_state, CAPACITY_FIT_META[CAPACITY_UNKNOWN_CAPACITY])
    cap_rank = int(item.get("capacity_fit_rank") or cap_meta["rank_priority"])
    cap_badge_vi = str(item.get("capacity_fit_badge_vi") or cap_meta["capacity_fit_badge_vi"])
    cap_req_confirm = bool(
        item.get("requires_adult_limit_confirmation")
        if "requires_adult_limit_confirmation" in item
        else cap_meta["requires_adult_limit_confirmation"]
    )
    cap_allow_instant = bool(is_bookable and cap_state == CAPACITY_VERIFIED_FIT)

    return {
        "rank": item.get("thu_hang"),
        "hotel_id": item.get("ma_khach_san"),
        "hotel_name": item.get("ten_khach_san"),
        "property_type": item.get("loai_hinh", "Khách sạn"),
        "city": item.get("ten_tinh_thanh"),
        "stars": item.get("so_sao"),
        "rating": item.get("diem_danh_gia"),
        "area_m2": item.get("dien_tich_m2"),
        "max_adults": item.get("suc_chua_nguoi_lon"),
        "max_children": item.get("suc_chua_tre_em"),
        "room_type_id": item.get("ma_loai_phong"),
        "room_type_name": item.get("ten_loai_phong"),
        "hotel_status": item.get("trang_thai_ks", "active"),
        "bookable": is_bookable,
        "booking_channel": item.get(
            "kenh_dat_phong",
            "online_booking" if is_bookable else "reference_consultation_only",
        ),
        "is_directory_reference_only": bool(item.get("is_directory_reference_only", False)),
        "capacity_fit_state": cap_state,
        "capacity_fit_rank": cap_rank,
        "capacity_fit_badge_vi": cap_badge_vi,
        "capacity_fit_reason_code": item.get("capacity_fit_reason_code"),
        "requires_adult_limit_confirmation": cap_req_confirm,
        "allow_instant_booking": cap_allow_instant,
        "extra_bed_required": bool(item.get("extra_bed_required", False)),
        "allocation_mode": item.get("allocation_mode", "single_room"),
        "is_multi_room_combo": bool(item.get("is_multi_room_combo", False)),
        "rooms_count": rooms_count,
        "rooms_allocated": rooms_allocated,
        "bed_type": bed_summary,
        "loai_giuong": bed_summary,
        "bed_summary_vi": bed_summary,
        "bed_tags": list(item.get("bed_tags") or []),
        "bed_match_score": item.get("bed_match_score", 1.0),
        "bed_details": bed_details,
        "bed_items": bed_details,
        "flexible_bed_options": list(item.get("flexible_bed_options") or []),
        "extra_bed_allowed": bool(item.get("extra_bed_allowed", False)),
        "extra_bed_fee_vnd": item.get("extra_bed_fee_vnd"),
        "room_category_standard": item.get("hang_phong_chuan"),
        "image_url": item.get("image_url"),
        "image_role": item.get("image_role"),
        "image_forensic_class": item.get("image_forensic_class"),
        "reference_price_vnd": ref_price,
        "reference_stay_total_vnd": ref_stay_total,
        "has_reference_rooms": bool(item.get("has_reference_rooms", item.get("ma_loai_phong") is not None)),
        "reference_room_count": _to_int_or_none(item.get("reference_room_count")),
        "reference_rooms_preview": list(item.get("reference_rooms_preview") or []),
        "total_max_adults": item.get("total_max_adults", item.get("suc_chua_nguoi_lon")),
        "total_max_children": item.get("total_max_children", item.get("suc_chua_tre_em")),
        "total_max_capacity": item.get("total_max_capacity"),
        "guest_allocation": item.get("guest_allocation"),
        "checkout_items": item.get("checkout_items", {}),
        "checkout_query_string": item.get("checkout_query_string", ""),
        "actual_price_vnd": item.get("gia_thuc_te_vnd"),
        "max_individual_room_night_vnd": item.get("max_individual_room_night_vnd"),
        "estimated_total_vnd": item.get("tong_tien_du_kien_vnd"),
        "vat_pct": item.get("vat_pct"),
        "service_fee_pct": item.get("service_fee_pct"),
        "total_tax_fee_pct": item.get("total_tax_fee_pct"),
        "tax_source": item.get("tax_source"),
        "estimated_tax_fee_vnd": item.get("estimated_tax_fee_vnd"),
        "estimated_total_payable_vnd": item.get("estimated_total_payable_vnd"),
        "over_budget": over_budget,
        "over_budget_ratio": over_budget_ratio,
        "over_budget_amount_vnd": over_budget_amount_vnd,
        "nightly_prices": item.get("chi_tiet_gia_tung_dem", []),
        "min_available_rooms": item.get("ton_phong_toi_thieu"),
        "raw_min_available_rooms": item.get("ton_phong_tho_toi_thieu"),
        "late_checkout_reserved_by_date": item.get("phong_giu_tra_muon_96_theo_ngay", {}),
        "late_checkout_reserved_max": item.get("phong_giu_tra_muon_96_toi_da", 0),
        "late_checkout_holding_booking_ids": item.get("don_giu_tra_muon_96_ids", []),
        "distance_km": item.get("khoang_cach_km"),
        "distance_type": item.get("loai_khoang_cach"),
        "distance_label": item.get("nhan_loai_khoang_cach"),
        "has_verified_coordinates": bool(item.get("co_toa_do_xac_minh")),
        "is_estimated_coordinates": bool(item.get("toa_do_uoc_luong", False)),
        "coordinate_accuracy": item.get("muc_do_chinh_xac_toa_do"),
        "rating_scale": item.get("thang_diem_danh_gia"),
        "verified_review_count": item.get("so_danh_gia_xac_thuc"),
        "catalog_review_count": item.get("so_danh_gia_danh_muc"),
        "rating_audit_note": item.get("ghi_chu_danh_gia"),
        "content_score": dtp.get("content_score"),
        "price_score": dtp.get("price_score"),
        "distance_score": dtp.get("distance_score"),
        "amenity_score": dtp.get("amenity_score"),
        "semantic_score_comp02": dtp.get("semantic_score_comp02"),
        "comp02_bonus": dtp.get("comp02_bonus"),
        "comp03_pos_bonus": dtp.get("comp03_pos_bonus"),
        "comp03_neg_penalty": dtp.get("comp03_neg_penalty"),
        "hybrid_score": item.get("diem_tong_hop"),
        "applied_weights": item.get("trong_so_ap_dung"),
        "matched_amenities": item.get("tien_nghi_khop", []),
        "public_reasons": item.get("public_reasons", []),
        "explanation_vi": explanation_vi,
        "ly_do_de_xuat": explanation_vi,
        "reason": item.get("ly_do_khach_hang") or item.get("giai_thich_ket_hop", ""),
        "debug_explanation": item.get("giai_thich_ky_thuat", ""),
        "service_status": svc_payload.get("ma_loi", "no_services_configured"),
        "service_message": svc_payload.get("thong_bao", ""),
        "recommended_services": rec_services,
        "included_services": included_services,
    }


def _compute_file_sha256(file_path: str) -> Optional[str]:
    """Tính mã băm SHA-256 (chỉ đọc) để chứng minh toàn vẹn tệp nghiên cứu bất biến."""
    if not file_path or not os.path.isfile(file_path):
        return None
    try:
        h = hashlib.sha256()
        with open(file_path, "rb") as fh:
            for chunk in iter(lambda: fh.read(65536), b""):
                h.update(chunk)
        return h.hexdigest()
    except OSError:
        return None


def _compute_weighted_median(price_counts: List[Tuple[float, int]]) -> Optional[float]:
    """Tính trung vị (median) thống kê mô tả chính xác từ danh sách cặp (giá, số_dòng) đã sắp tăng dần."""
    valid = [(float(p), int(c)) for p, c in price_counts if p is not None and float(p) > 0 and int(c) > 0]
    if not valid:
        return None
    valid.sort(key=lambda x: x[0])
    total = sum(c for _, c in valid)
    if total <= 0:
        return None
    mid1 = (total + 1) // 2
    mid2 = (total + 2) // 2
    v1: Optional[float] = None
    v2: Optional[float] = None
    acc = 0
    for price, cnt in valid:
        acc += cnt
        if v1 is None and acc >= mid1:
            v1 = price
        if v2 is None and acc >= mid2:
            v2 = price
            break
    if v1 is None or v2 is None:
        return None
    return round((v1 + v2) / 2.0, 2)


def _build_statistical_reference_vnd(live_stats: Dict[str, Any]) -> Dict[str, Any]:
    """
    [BC171] Tạo khối giá tham khảo thống kê mô tả từ lịch giá niêm yết công khai GIA_PHONG.
    Tuyệt đối KHÔNG phải dự đoán Machine Learning và KHÔNG thay thế giá Checkout theo ngày.
    """
    label = "Giá tham khảo thống kê từ lịch giá niêm yết (không phải dự đoán Machine Learning)"
    method = "descriptive_statistics_listed_gia_phong"
    if not live_stats.get("available"):
        return {
            "available": False,
            "is_ml_prediction": False,
            "method": method,
            "label": label,
            "distinct_room_types": None,
            "distinct_listed_prices": None,
            "min_vnd": None,
            "median_vnd": None,
            "max_vnd": None,
            "disclaimer": (
                "Không thể truy vấn bảng giá phòng công khai tại thời điểm kiểm tra; "
                "không suy diễn giá tham khảo thống kê và KHÔNG phải dự đoán Machine Learning."
            ),
            "customer_hint": "Giá phòng chính xác sẽ được hiển thị trực tiếp theo ngày nhận và trả phòng bạn chọn.",
        }

    min_vnd = _to_float_or_none(live_stats.get("gia_phong_public_min_vnd"))
    median_vnd = _to_float_or_none(live_stats.get("gia_phong_public_median_vnd"))
    max_vnd = _to_float_or_none(live_stats.get("gia_phong_public_max_vnd"))
    distinct_room_types = _to_int_or_none(live_stats.get("gia_phong_public_distinct_room_types"))
    distinct_listed_prices = _to_int_or_none(live_stats.get("gia_phong_public_distinct_prices"))
    has_stats = (
        min_vnd is not None
        and median_vnd is not None
        and max_vnd is not None
        and (distinct_listed_prices or 0) > 0
    )
    if not has_stats:
        return {
            "available": False,
            "is_ml_prediction": False,
            "method": method,
            "label": label,
            "distinct_room_types": distinct_room_types,
            "distinct_listed_prices": distinct_listed_prices,
            "min_vnd": None,
            "median_vnd": None,
            "max_vnd": None,
            "disclaimer": (
                "Chưa có dữ liệu giá niêm yết công khai hợp lệ để tính thống kê mô tả; "
                "KHÔNG phải dự đoán Machine Learning."
            ),
            "customer_hint": "Giá phòng chính xác sẽ được hiển thị trực tiếp theo ngày nhận và trả phòng bạn chọn.",
        }

    return {
        "available": True,
        "is_ml_prediction": False,
        "method": method,
        "label": label,
        "distinct_room_types": distinct_room_types,
        "distinct_listed_prices": distinct_listed_prices,
        "min_vnd": round(min_vnd, 2),
        "median_vnd": round(median_vnd, 2),
        "max_vnd": round(max_vnd, 2),
        "disclaimer": (
            "Đây là khoảng giá niêm yết tham khảo (thấp nhất / phổ biến / cao nhất) tổng hợp trực tiếp từ "
            "lịch giá phòng công khai, KHÔNG phải dự đoán Machine Learning và không thay thế giá đặt phòng thực tế theo ngày."
        ),
        "customer_hint": (
            "Khoảng giá niêm yết tham khảo theo đêm từ bảng giá khách sạn — giá cuối cùng được tính theo ngày nhận và trả phòng bạn chọn."
        ),
    }


def load_live_price_runtime_stats_from_mysql(
    host: Optional[str] = None,
    database: Optional[str] = None,
    user: Optional[str] = None,
    password: Optional[str] = None,
) -> Dict[str, Any]:
    """
    [BC168 OBS-02] Truy vấn CHỈ ĐỌC (`SELECT`) thống kê runtime thời gian thực từ MySQL
    thông qua tài khoản đặc quyền tối thiểu `bookingone_ai_ro` để tách bạch 100%
    giữa ảnh chụp nghiên cứu đóng băng (`research_snapshot` BC164) và trạng thái
    CSDL vận hành hiện hành (`live_runtime_stats`).
    """
    checked_at = get_business_now().isoformat(timespec="seconds")
    db_host, db_name, db_user, db_pass = _resolve_db_config(host, database, user, password)

    sql_meta = (
        "SELECT DATABASE() AS database_name, "
        "CURRENT_USER() AS db_user, "
        "@@session.time_zone AS mysql_session_tz, "
        "CURDATE() AS mysql_curdate"
    )
    sql_dp = (
        "SELECT "
        "COUNT(*) AS datphong_total, "
        "SUM(CASE WHEN COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 "
        "AND COALESCE(k.Ten_Khach_San, '') NOT LIKE '[Demo]%' "
        "AND COALESCE(dp.Ma_Don_Dat_Phong, '') NOT LIKE 'R73-DEMO-%' "
        "AND COALESCE(dp.Moi_Truong_Du_Lieu, '') NOT IN ('historical_demo', 'demo', 'seed') "
        "AND dp.Trang_Thai_Dat_Phong <> 'da_huy' THEN 1 ELSE 0 END) AS operational_valid_bookings, "
        "SUM(CASE WHEN dp.Trang_Thai_Dat_Phong <> 'da_huy' "
        "AND COALESCE(dp.Moi_Truong_Du_Lieu, '') = 'production' "
        "AND COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu, '') = 'da_xac_minh' "
        "AND EXISTS ("
        "SELECT 1 FROM THANHTOAN tt "
        "WHERE tt.Ma_Dat_Phong = dp.Ma_Dat_Phong "
        "AND tt.Trang_Thai = 'thanh_cong' "
        "AND COALESCE(tt.Moi_Truong_Du_Lieu, '') = 'production' "
        "AND COALESCE(tt.Trang_Thai_Xac_Minh_Du_Lieu, '') = 'da_xac_minh'"
        ") THEN 1 ELSE 0 END) AS verified_commercial_paid_rows "
        "FROM DATPHONG dp "
        "JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San"
    )
    sql_dpp = (
        "SELECT "
        "SUM(CASE WHEN dp.Trang_Thai_Dat_Phong <> 'da_huy' THEN 1 ELSE 0 END) "
        "AS booking_price_rows_non_cancelled "
        "FROM DATPHONG dp "
        "JOIN DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong"
    )
    sql_gp = (
        "SELECT "
        "COUNT(*) AS gia_phong_public_total_rows, "
        "COUNT(DISTINCT lp.Ma_Loai_Phong) AS gia_phong_public_distinct_room_types, "
        "COUNT(DISTINCT COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem)) AS gia_phong_public_distinct_prices, "
        "SUM(CASE WHEN gp.Ngay_Ap_Dung >= CURDATE() "
        "AND gp.Ngay_Ap_Dung < DATE_ADD(CURDATE(), INTERVAL 365 DAY) THEN 1 ELSE 0 END) "
        "AS gia_phong_public_future_365d_rows "
        "FROM GIA_PHONG gp "
        "JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong "
        "JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San "
        "WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 "
        "AND k.Trang_Thai = 'active' "
        "AND lp.Trang_Thai = 'active'"
    )
    sql_gp_prices = (
        "SELECT "
        "COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem) AS eff_price, "
        "COUNT(*) AS row_cnt "
        "FROM GIA_PHONG gp "
        "JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong "
        "JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San "
        "WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 "
        "AND k.Trang_Thai = 'active' "
        "AND lp.Trang_Thai = 'active' "
        "AND COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem) > 0 "
        "GROUP BY COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem) "
        "ORDER BY eff_price ASC"
    )
    sql_check_mkt = (
        "SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.TABLES "
        "WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'lich_su_gia_thi_truong_doi_tac'"
    )
    sql_mkt = (
        "SELECT COUNT(*) AS consented_partner_market_rows "
        "FROM LICH_SU_GIA_THI_TRUONG_DOI_TAC "
        "WHERE Trang_Thai_Xac_Minh = 'da_xac_minh' "
        "AND TRIM(COALESCE(Ma_Ho_So_Dong_Y, '')) <> ''"
    )
    sql_check_ref_price = (
        "SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS "
        "WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'loai_phong' "
        "AND LOWER(COLUMN_NAME) = 'gia_tham_khao_vnd'"
    )
    sql_listed_market = (
        "SELECT COUNT(*) AS listed_market_price_rows, "
        "COUNT(DISTINCT lp.Ma_Khach_San) AS listed_market_price_hotels, "
        "MIN(lp.Gia_Tham_Khao_VND) AS listed_market_price_min_vnd, "
        "MAX(lp.Gia_Tham_Khao_VND) AS listed_market_price_max_vnd "
        "FROM LOAI_PHONG lp "
        "JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San "
        "WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 "
        "AND lp.Trang_Thai = 'active' "
        "AND lp.Gia_Tham_Khao_VND IS NOT NULL "
        "AND lp.Gia_Tham_Khao_VND > 0"
    )

    raw_rows: Optional[Dict[str, Any]] = None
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
                cur.execute(sql_meta)
                meta_row = cur.fetchone() or {}
                cur.execute(sql_dp)
                dp_row = cur.fetchone() or {}
                cur.execute(sql_dpp)
                dpp_row = cur.fetchone() or {}
                cur.execute(sql_gp)
                gp_row = cur.fetchone() or {}
                cur.execute(sql_gp_prices)
                gp_price_rows = cur.fetchall() or []
                cur.execute(sql_check_mkt)
                has_mkt = int((cur.fetchone() or {}).get("cnt") or 0) > 0
                if has_mkt:
                    cur.execute(sql_mkt)
                    mkt_row = cur.fetchone() or {}
                else:
                    mkt_row = {"consented_partner_market_rows": 0}
                cur.execute(sql_check_ref_price)
                has_ref_price = int((cur.fetchone() or {}).get("cnt") or 0) > 0
                if has_ref_price:
                    cur.execute(sql_listed_market)
                    lm_row = cur.fetchone() or {}
                else:
                    lm_row = {"listed_market_price_rows": 0, "listed_market_price_hotels": 0}
        raw_rows = {
            "meta": meta_row,
            "dp": dp_row,
            "dpp": dpp_row,
            "gp": gp_row,
            "gp_prices": gp_price_rows,
            "mkt": mkt_row,
            "listed_market": lm_row,
        }
    except ImportError:
        php_bin = DEFAULT_PHP_CLI if os.path.exists(DEFAULT_PHP_CLI) else "php"
        php_script = (
            "$dbPass = getenv('AI_DB_PASS'); "
            "if ($dbPass === false || $dbPass === '') { $dbPass = getenv('MYSQL_PWD'); } "
            "if ($dbPass === false) { $dbPass = ''; } "
            "$pdo = new PDO('mysql:host=' . $argv[1] . ';dbname=' . $argv[2] . ';charset=utf8mb4', $argv[3], $dbPass, "
            "[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 3]);"
            "$pdo->exec(\"SET time_zone = '+07:00'\");"
            "$hasMkt = ((int)$pdo->query(" + json.dumps(sql_check_mkt) + ")->fetchColumn()) > 0;"
            "$hasRefP = ((int)$pdo->query(" + json.dumps(sql_check_ref_price) + ")->fetchColumn()) > 0;"
            "$out = ["
            "'meta' => $pdo->query(" + json.dumps(sql_meta) + ")->fetch() ?: [],"
            "'dp' => $pdo->query(" + json.dumps(sql_dp) + ")->fetch() ?: [],"
            "'dpp' => $pdo->query(" + json.dumps(sql_dpp) + ")->fetch() ?: [],"
            "'gp' => $pdo->query(" + json.dumps(sql_gp) + ")->fetch() ?: [],"
            "'gp_prices' => $pdo->query(" + json.dumps(sql_gp_prices) + ")->fetchAll() ?: [],"
            "'mkt' => $hasMkt ? ($pdo->query(" + json.dumps(sql_mkt) + ")->fetch() ?: []) : ['consented_partner_market_rows' => 0],"
            "'listed_market' => $hasRefP ? ($pdo->query(" + json.dumps(sql_listed_market) + ")->fetch() ?: []) : ['listed_market_price_rows' => 0, 'listed_market_price_hotels' => 0]"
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
                timeout=6,
                check=True,
            )
        except subprocess.CalledProcessError as exc:
            raise RuntimeError(
                f"MySQL live runtime stats bridge failed (db={db_name}, user={db_user}, exit_code={exc.returncode})"
            ) from None
        raw_rows = json.loads(proc.stdout)

    meta = (raw_rows or {}).get("meta") or {}
    dp = (raw_rows or {}).get("dp") or {}
    dpp = (raw_rows or {}).get("dpp") or {}
    gp = (raw_rows or {}).get("gp") or {}
    mkt = (raw_rows or {}).get("mkt") or {}
    lm = (raw_rows or {}).get("listed_market") or {}
    gp_prices_raw = (raw_rows or {}).get("gp_prices") or []
    price_counts: List[Tuple[float, int]] = []
    for row in gp_prices_raw:
        p_val = _to_float_or_none(row.get("eff_price"))
        c_val = _to_int_or_none(row.get("row_cnt"))
        if p_val is not None and p_val > 0 and c_val is not None and c_val > 0:
            price_counts.append((p_val, c_val))
    price_counts.sort(key=lambda x: x[0])
    gp_min_vnd = round(price_counts[0][0], 2) if price_counts else None
    gp_max_vnd = round(price_counts[-1][0], 2) if price_counts else None
    gp_median_vnd = _compute_weighted_median(price_counts)

    return {
        "available": True,
        "source": "live_mysql_bookingone_ai_ro",
        "database_name": meta.get("database_name") or db_name,
        "db_user": meta.get("db_user") or db_user,
        "mysql_session_tz": meta.get("mysql_session_tz") or BUSINESS_TZ_OFFSET,
        "mysql_curdate": str(meta.get("mysql_curdate")) if meta.get("mysql_curdate") is not None else get_business_today_ymd(),
        "checked_at": checked_at,
        "datphong_total": int(dp.get("datphong_total") or 0),
        "booking_price_rows_non_cancelled": int(dpp.get("booking_price_rows_non_cancelled") or 0),
        "operational_valid_bookings": int(dp.get("operational_valid_bookings") or 0),
        "verified_commercial_paid_rows": int(dp.get("verified_commercial_paid_rows") or 0),
        "consented_partner_market_rows": int(mkt.get("consented_partner_market_rows") or 0),
        "listed_market_price_rows": int(lm.get("listed_market_price_rows") or 0),
        "listed_market_price_hotels": int(lm.get("listed_market_price_hotels") or 0),
        "listed_market_price_min_vnd": _to_float_or_none(lm.get("listed_market_price_min_vnd")),
        "listed_market_price_max_vnd": _to_float_or_none(lm.get("listed_market_price_max_vnd")),
        "gia_phong_public_total_rows": int(gp.get("gia_phong_public_total_rows") or 0),
        "gia_phong_public_distinct_room_types": int(gp.get("gia_phong_public_distinct_room_types") or 0),
        "gia_phong_public_distinct_prices": int(gp.get("gia_phong_public_distinct_prices") or 0),
        "gia_phong_public_future_365d_rows": int(gp.get("gia_phong_public_future_365d_rows") or 0),
        "gia_phong_public_min_vnd": gp_min_vnd,
        "gia_phong_public_median_vnd": gp_median_vnd,
        "gia_phong_public_max_vnd": gp_max_vnd,
        "note": "Thống kê vận hành trực tiếp truy vấn chỉ đọc từ MySQL (bookingone_ai_ro); tách bạch hoàn toàn khỏi ảnh chụp nghiên cứu BC164.",
    }


def _build_unavailable_live_runtime_stats(reason: str = "database_unavailable") -> Dict[str, Any]:
    """Cấu trúc dự phòng an toàn khi không truy vấn được MySQL thời gian thực (không lộ thông tin nhạy cảm)."""
    return {
        "available": False,
        "source": "live_mysql_bookingone_ai_ro",
        "database_name": None,
        "mysql_session_tz": None,
        "checked_at": get_business_now().isoformat(timespec="seconds"),
        "datphong_total": None,
        "booking_price_rows_non_cancelled": None,
        "operational_valid_bookings": None,
        "verified_commercial_paid_rows": None,
        "consented_partner_market_rows": None,
        "listed_market_price_rows": None,
        "listed_market_price_hotels": None,
        "listed_market_price_min_vnd": None,
        "listed_market_price_max_vnd": None,
        "gia_phong_public_total_rows": None,
        "gia_phong_public_distinct_room_types": None,
        "gia_phong_public_distinct_prices": None,
        "gia_phong_public_future_365d_rows": None,
        "gia_phong_public_min_vnd": None,
        "gia_phong_public_median_vnd": None,
        "gia_phong_public_max_vnd": None,
        "error_code": reason,
        "fallback_note": (
            "Không thể truy vấn thống kê runtime trực tiếp từ MySQL tại thời điểm kiểm tra; "
            "chỉ trả về ảnh chụp nghiên cứu đóng băng (research_snapshot) và KHÔNG suy diễn thành số liệu runtime."
        ),
    }


def _parse_bypass_cache_flag(value: Any) -> bool:
    """Phân tích cờ tùy chọn `bypass_cache` (bool/int/str) từ query hoặc JSON payload."""
    if isinstance(value, bool):
        return value
    if isinstance(value, (int, float)):
        return value != 0
    if isinstance(value, str):
        return value.strip().lower() in ("1", "true", "yes", "on")
    return False


def create_app(
    catalog_loader: Optional[Callable[[], Dict[str, Any]]] = None,
    allowed_origins: Optional[List[str]] = None,
    service_catalog_loader: Optional[Callable[[], Dict[str, Any]]] = None,
    price_quality_loader: Optional[Callable[[], Dict[str, Any]]] = None,
    internal_api_token: Optional[str] = None,
    live_runtime_stats_loader: Optional[Callable[[], Dict[str, Any]]] = None,
    cache_custom_loaders: bool = False,
) -> Flask:
    """
    Factory khởi tạo Flask app cho Hybrid Recommendation API.
    """
    app = Flask(__name__)
    origins = _resolve_allowed_origins(allowed_origins)
    expected_internal_token = _resolve_internal_api_token(internal_api_token)

    # Giới hạn CORS theo origin website BookingOne, không mở '*' tùy tiện
    CORS(
        app,
        resources={
            r"/api/*": {
                "origins": origins,
                "methods": ["GET", "POST", "OPTIONS"],
                "allow_headers": ["Content-Type", "Authorization"],
            }
        },
    )

    using_default_catalog_loader = catalog_loader is None
    using_default_service_loader = service_catalog_loader is None
    loader = catalog_loader or load_bookingone_catalog_from_mysql
    svc_loader = service_catalog_loader or load_service_catalog_from_mysql
    runtime_stats_loader = live_runtime_stats_loader or load_live_price_runtime_stats_from_mysql

    _index_cache_lock = threading.Lock()
    _cached_hybrid_entry: Dict[str, Any] = {"catalog_ref": None, "recommender": None}
    _cached_service_entry: Dict[str, Any] = {"catalog_ref": None, "recommender": None}

    def _load_catalog_safe(bypass_cache: bool = False) -> Dict[str, Any]:
        try:
            data = (
                load_bookingone_catalog_from_mysql(bypass_cache=bypass_cache)
                if using_default_catalog_loader
                else loader()
            )
            if not isinstance(data, dict) or "rooms" not in data:
                raise DatabaseConnectionError("Cấu trúc dữ liệu danh mục không hợp lệ.")
            return data
        except DatabaseConnectionError:
            raise
        except Exception as exc:
            logger.error("MySQL catalog load failed: %s", type(exc).__name__)
            raise DatabaseConnectionError("Không thể kết nối cơ sở dữ liệu hệ thống.") from exc

    def _load_service_catalog_safe(raise_on_error: bool = False, bypass_cache: bool = False) -> Dict[str, Any]:
        empty_cat = {
            "services": [],
            "hotel_services": [],
            "room_services": [],
            "hotel_amenities": [],
            "room_amenities": [],
            "active_late_checkout_bookings": [],
        }
        try:
            data = (
                load_service_catalog_from_mysql(bypass_cache=bypass_cache)
                if using_default_service_loader
                else svc_loader()
            )
            if not isinstance(data, dict):
                return dict(empty_cat)
            return data
        except DatabaseConnectionError:
            if raise_on_error:
                raise
            return dict(empty_cat)
        except Exception as exc:
            if raise_on_error:
                logger.error("MySQL service catalog load failed: %s", type(exc).__name__)
                raise DatabaseConnectionError("Không thể kết nối cơ sở dữ liệu dịch vụ hệ thống.") from exc
            logger.warning("Service catalog load skipped (%s)", type(exc).__name__)
            return dict(empty_cat)

    def _get_hybrid_recommender(catalog: Dict[str, Any], exclude_booking_id: int = 0) -> HybridRoomRecommender:
        if exclude_booking_id > 0:
            return HybridRoomRecommender(catalog_data=dict(catalog, exclude_booking_id=exclude_booking_id))
        allow_index_cache = (using_default_catalog_loader and get_catalog_cache_ttl_sec() > 0.0) or cache_custom_loaders
        if not allow_index_cache:
            return HybridRoomRecommender(catalog_data=catalog)
        with _index_cache_lock:
            if _cached_hybrid_entry["catalog_ref"] is catalog and _cached_hybrid_entry["recommender"] is not None:
                return _cached_hybrid_entry["recommender"]
            rec = HybridRoomRecommender(catalog_data=catalog)
            _cached_hybrid_entry["catalog_ref"] = catalog
            _cached_hybrid_entry["recommender"] = rec
            return rec

    def _get_service_recommender(service_catalog: Dict[str, Any]) -> ServiceRecommender:
        allow_index_cache = (using_default_service_loader and get_catalog_cache_ttl_sec() > 0.0) or cache_custom_loaders
        if not allow_index_cache:
            return ServiceRecommender(service_catalog=service_catalog)
        with _index_cache_lock:
            if _cached_service_entry["catalog_ref"] is service_catalog and _cached_service_entry["recommender"] is not None:
                return _cached_service_entry["recommender"]
            rec = ServiceRecommender(service_catalog=service_catalog)
            _cached_service_entry["catalog_ref"] = service_catalog
            _cached_service_entry["recommender"] = rec
            return rec

    def _is_internal_token_valid() -> bool:
        if not expected_internal_token:
            return False
        provided = (request.headers.get(INTERNAL_API_TOKEN_HEADER) or "").strip()
        return bool(provided and hmac.compare_digest(provided, expected_internal_token))

    def _require_internal_auth(
        endpoint: str,
        fail_closed_when_unconfigured: bool = False,
    ) -> Optional[Tuple[Any, int]]:
        """
        [BC173 GATE 30] Bảo vệ mọi route dữ liệu/AI/cache-invalidation bằng header `X-BookingOne-Internal-Token`
        (`hmac.compare_digest`). Khi token được cấu hình (hoặc `fail_closed_when_unconfigured=True`),
        thiếu hoặc sai header sẽ bị chặn ngay với HTTP 401.
        """
        if not expected_internal_token and not fail_closed_when_unconfigured:
            return None
        if _is_internal_token_valid():
            return None
        logger.warning(
            "Blocked unauthorized internal API request on %s (missing/invalid %s)",
            endpoint,
            INTERNAL_API_TOKEN_HEADER,
        )
        return (
            jsonify({
                "success": False,
                "error_code": "unauthorized_internal_api",
                "message": "Thiếu hoặc sai mã xác thực nội bộ X-BookingOne-Internal-Token.",
            }),
            401,
        )

    def _invalidate_catalog_cache(scope: str = "all") -> List[str]:
        """Xóa ngay cả bộ đệm đọc DB lẫn chỉ mục Hybrid/Service trong ứng dụng Flask."""
        scope_clean = str(scope or "all").strip().lower()
        invalidated_targets: List[str] = []
        if scope_clean in ("all", "catalog", "rooms"):
            invalidate_bookingone_catalog_cache()
            with _index_cache_lock:
                _cached_hybrid_entry["catalog_ref"] = None
                _cached_hybrid_entry["recommender"] = None
            invalidated_targets.append("catalog")
        if scope_clean in ("all", "service", "services"):
            invalidate_service_catalog_cache()
            with _index_cache_lock:
                _cached_service_entry["catalog_ref"] = None
                _cached_service_entry["recommender"] = None
            invalidated_targets.append("service")
        return invalidated_targets

    def _warm_caches() -> Dict[str, Any]:
        """Nạp sẵn bộ đệm danh mục phòng, chỉ mục Hybrid và dịch vụ ngay khi khởi động Waitress (kèm phân tách thời gian)."""
        t0 = time.perf_counter()
        cat = _load_catalog_safe(bypass_cache=False)
        t1 = time.perf_counter()
        _get_hybrid_recommender(cat, exclude_booking_id=0)
        t2 = time.perf_counter()
        svc_cat = _load_service_catalog_safe(raise_on_error=False, bypass_cache=False)
        t3 = time.perf_counter()
        _get_service_recommender(svc_cat)
        t4 = time.perf_counter()
        return {
            "rooms_loaded": len(cat.get("rooms", [])),
            "services_loaded": len(svc_cat.get("services", [])),
            "db_catalog_load_ms": round((t1 - t0) * 1000.0, 2),
            "hybrid_index_build_ms": round((t2 - t1) * 1000.0, 2),
            "db_service_load_ms": round((t3 - t2) * 1000.0, 2),
            "service_index_build_ms": round((t4 - t3) * 1000.0, 2),
            "total_warm_ms": round((t4 - t0) * 1000.0, 2),
        }

    app.invalidate_catalog_cache = _invalidate_catalog_cache  # type: ignore[attr-defined]
    app.warm_caches = _warm_caches  # type: ignore[attr-defined]

    @app.after_request
    def _apply_security_headers(response):
        response.headers["X-Content-Type-Options"] = "nosniff"
        response.headers["Cache-Control"] = "no-store"
        response.headers["X-Frame-Options"] = "DENY"
        response.headers["Referrer-Policy"] = "no-referrer"
        return response

    @app.errorhandler(404)
    def handle_not_found(_exc):
        return jsonify({
            "success": False,
            "error_code": "not_found",
            "message": "Endpoint không tồn tại.",
        }), 404

    @app.errorhandler(405)
    def handle_method_not_allowed(_exc):
        return jsonify({
            "success": False,
            "error_code": "method_not_allowed",
            "message": "Phương thức HTTP không được hỗ trợ cho endpoint này.",
        }), 405

    @app.get("/api/health")
    def health_check():
        now_dt = get_business_now()
        is_authenticated = _is_internal_token_valid() if expected_internal_token else True
        bypass_cache = _parse_bypass_cache_flag(request.args.get("bypass_cache")) if is_authenticated else False

        # [BC173 GATE 30 + Perf] Unauthenticated /api/health: siêu nhẹ (SELECT 1, ~1-2ms), KHÔNG tiết lộ PII/DB counts/port!
        if expected_internal_token and not is_authenticated:
            try:
                if using_default_catalog_loader:
                    ping = ping_mysql_health()
                    if not ping.get("ok"):
                        raise DatabaseConnectionError("Ping MySQL thất bại.")
                else:
                    _load_catalog_safe(bypass_cache=False)
                return jsonify({
                    "status": "healthy",
                    "service": "BookingOne Hybrid Recommendation API",
                    "version": API_VERSION,
                    "authenticated": False,
                }), 200
            except DatabaseConnectionError:
                return jsonify({
                    "status": "unhealthy",
                    "service": "BookingOne Hybrid Recommendation API",
                    "version": API_VERSION,
                    "error_code": "database_unavailable",
                    "message": "Không thể kết nối cơ sở dữ liệu hệ thống. Vui lòng thử lại sau.",
                }), 503
            except Exception as exc:
                logger.error("Unexpected lightweight health check error: %s", type(exc).__name__)
                return jsonify({
                    "status": "unhealthy",
                    "service": "BookingOne Hybrid Recommendation API",
                    "version": API_VERSION,
                    "error_code": "database_unavailable",
                    "message": "Không thể kết nối cơ sở dữ liệu hệ thống. Vui lòng thử lại sau.",
                }), 503

        try:
            catalog = _load_catalog_safe(bypass_cache=bypass_cache)
            return jsonify({
                "status": "healthy",
                "service": "BookingOne Hybrid Recommendation API",
                "version": API_VERSION,
                "authenticated": True,
                "database": "connected",
                "database_name": catalog.get("database_name"),
                "server_time": now_dt.isoformat(timespec="seconds"),
                "server_date": now_dt.strftime("%Y-%m-%d"),
                "server_timezone": BUSINESS_TZ_NAME,
                "mysql_session_tz": catalog.get("mysql_session_tz"),
                "mysql_now": catalog.get("mysql_now"),
                "mysql_curdate": catalog.get("mysql_curdate"),
                "api_port": int(os.getenv("FLASK_PORT", "5000")),
                "catalog_cache_ttl_sec": get_catalog_cache_ttl_sec(),
                "catalog_cache_swr_sec": get_catalog_cache_swr_sec(),
                "total_room_types": len(catalog.get("rooms", [])),
                "total_amenities": len(catalog.get("amenities", [])),
                "bc179_runtime_models": get_hamos_runtime_manager().get_telemetry(),
            }), 200
        except DatabaseConnectionError:
            return jsonify({
                "status": "unhealthy",
                "service": "BookingOne Hybrid Recommendation API",
                "version": API_VERSION,
                "database": "unavailable",
                "database_name": None,
                "server_time": now_dt.isoformat(timespec="seconds"),
                "server_timezone": BUSINESS_TZ_NAME,
                "mysql_session_tz": None,
                "error_code": "database_unavailable",
                "message": "Không thể kết nối cơ sở dữ liệu hệ thống. Vui lòng thử lại sau.",
            }), 503
        except Exception as exc:
            logger.error("Unexpected health check error: %s", type(exc).__name__)
            return jsonify({
                "status": "unhealthy",
                "error_code": "internal_error",
                "message": "Lỗi xử lý nội bộ hệ thống.",
            }), 500

    @app.post("/api/cache/invalidate")
    @app.post("/api/internal/cache/invalidate")
    def invalidate_cache_endpoint():
        """
        [BC173 Priority 5 & 8] Xóa ngay bộ đệm danh mục phòng/dịch vụ sau khi PHP cập nhật DB
        (đặt phòng, hủy đơn, đổi giá GIA_PHONG, dừng bán PHONG_TON). Luôn yêu cầu X-BookingOne-Internal-Token.
        """
        auth_err = _require_internal_auth("/api/cache/invalidate", fail_closed_when_unconfigured=True)
        if auth_err is not None:
            return auth_err

        payload = request.get_json(force=False, silent=True)
        if payload is None:
            payload = {}
        if not isinstance(payload, dict):
            return jsonify({
                "success": False,
                "error_code": "invalid_payload",
                "message": "Body phải là JSON object.",
            }), 400

        scope = str(payload.get("scope", "all") or "all").strip().lower()
        if scope not in ("all", "catalog", "service", "rooms", "services"):
            return jsonify({
                "success": False,
                "error_code": "invalid_scope",
                "message": "scope chỉ hỗ trợ: all, catalog, service.",
            }), 400

        invalidated = _invalidate_catalog_cache(scope)

        logger.info("Cache invalidated via internal API (scope=%s, targets=%s)", scope, ",".join(invalidated))
        return jsonify({
            "success": True,
            "scope": scope,
            "invalidated": invalidated,
            "server_time": get_business_now().isoformat(timespec="seconds"),
            "checkout_price_source": "mysql_gia_phong",
            "note": "Bộ đệm AI discovery đã được làm mới; Checkout (dat-phong.php & xu-ly-dat-phong.php) luôn truy vấn trực tiếp MariaDB live.",
        }), 200

    @app.route("/api/similar-hotels", methods=["GET", "POST"])
    def get_similar_hotels_endpoint():
        """
        [BC179 COMP-02] Gợi ý "Chỗ nghỉ tương tự gần đây" bằng mô hình ngữ nghĩa song ngữ
        `COMP-02` (`TF-IDF + TruncatedSVD 64D`, `lambda*=0.25`) kết hợp khoảng cách Haversine xác minh (`<= 35 km`,
        tự động mở rộng toàn quốc khi khu vực lân cận có ít hơn `limit` cơ sở).
        """
        auth_err = _require_internal_auth("/api/similar-hotels")
        if auth_err is not None:
            return auth_err

        if request.method == "POST":
            try:
                payload = request.get_json(force=False, silent=False)
            except BadRequest:
                return jsonify({"success": False, "error_code": "invalid_json", "message": "Dữ liệu gửi lên phải là JSON hợp lệ."}), 400
            if not isinstance(payload, dict):
                return jsonify({"success": False, "error_code": "invalid_payload", "message": "Body phải là JSON object."}), 400
        else:
            payload = dict(request.args)

        hotel_id = _to_int_or_none(payload.get("hotel_id", payload.get("ma_khach_san")))
        if hotel_id is None or hotel_id <= 0:
            return jsonify({"success": False, "error_code": "invalid_hotel_id", "message": "hotel_id phải là số nguyên dương."}), 400

        raw_limit = payload.get("limit", payload.get("top_k", 4))
        limit = _to_int_or_none(raw_limit)
        if limit is None or limit < 1 or limit > 12:
            return jsonify({"success": False, "error_code": "invalid_limit", "message": "limit phải là số nguyên trong khoảng [1, 12]."}), 400

        raw_max_dist = payload.get("max_distance_km", 35.0)
        max_dist_km = _to_float_or_none(raw_max_dist)
        if max_dist_km is None or max_dist_km <= 0 or max_dist_km > 2500:
            return jsonify({"success": False, "error_code": "invalid_max_distance_km", "message": "max_distance_km phải nằm trong (0, 2500]."}), 400

        bypass_cache = _parse_bypass_cache_flag(payload.get("bypass_cache"))
        try:
            catalog = _load_catalog_safe(bypass_cache=bypass_cache)
            cb = _get_hybrid_recommender(catalog, exclude_booking_id=0).content_recommender
        except DatabaseConnectionError:
            return jsonify({
                "success": False,
                "error_code": "database_unavailable",
                "message": "Không thể kết nối cơ sở dữ liệu hệ thống. Vui lòng thử lại sau.",
            }), 503
        except Exception as exc:
            logger.error("Similar hotels load error: %s", type(exc).__name__)
            return jsonify({"success": False, "error_code": "internal_error", "message": "Lỗi hệ thống gợi ý chỗ nghỉ tương tự."}), 500

        sim_res = get_hamos_runtime_manager().recommend_similar_hotels(
            hotel_id=hotel_id,
            content_recommender=cb,
            limit=limit,
            max_distance_km=max_dist_km,
            adults=_to_int_or_none(payload.get("adults")),
            children=_to_int_or_none(payload.get("children")),
        )
        if not sim_res.get("success"):
            err_c = str(sim_res.get("error_code") or "hotel_not_found")
            return jsonify({
                "success": False,
                "error_code": err_c,
                "message": "Không tìm thấy khách sạn gốc trong danh mục công khai.",
                "hotel_id": hotel_id,
                "similar_hotels": [],
            }), 404

        return jsonify({
            "success": True,
            "hotel_id": hotel_id,
            "anchor_hotel_name": sim_res.get("anchor_hotel_name"),
            "total_returned": len(sim_res.get("similar_hotels", [])),
            "local_matches_count": sim_res.get("local_matches_count", 0),
            "nationwide_fallback_used": bool(sim_res.get("nationwide_fallback_used", False)),
            "max_distance_km": sim_res.get("max_distance_km", max_dist_km),
            "model_used": sim_res.get("model_used"),
            "lambda_lsa": sim_res.get("lambda_local"),
            "lambda_local": sim_res.get("lambda_local"),
            "lambda_nationwide": sim_res.get("lambda_nationwide"),
            "comp02_loaded": sim_res.get("comp02_loaded"),
            "fallback_active": sim_res.get("fallback_active"),
            "attribution": sim_res.get("attribution", HAMOS_ATTRIBUTION),
            "similar_hotels": sim_res.get("similar_hotels", []),
        }), 200

    @app.post("/api/service-recommendations")
    def get_service_recommendations():
        """
        Endpoint duy nhất xếp hạng dịch vụ phụ trợ đã xác minh của đúng một khách sạn,
        không chạy lại Hybrid chọn phòng. Tương thích ngược 100% với cả PHP checkout
        (`booking-request-functions.php` đọc `score` & `reason`) và JSON client đọc `suitability_score`.
        """
        auth_err = _require_internal_auth("/api/service-recommendations")
        if auth_err is not None:
            return auth_err
        try:
            payload = request.get_json(force=False, silent=False)
        except BadRequest:
            return jsonify({"success": False, "error_code": "invalid_json", "message": "Dữ liệu gửi lên phải là JSON hợp lệ."}), 400
        if not isinstance(payload, dict):
            return jsonify({"success": False, "error_code": "invalid_payload", "message": "Body phải là JSON object."}), 400

        hotel_id = _to_int_or_none(payload.get("hotel_id"))
        if hotel_id is None or hotel_id <= 0:
            return jsonify({"success": False, "error_code": "invalid_hotel_id", "message": "hotel_id không hợp lệ."}), 400

        raw_room_id = payload.get("room_type_id")
        room_type_id = None
        if raw_room_id is not None and str(raw_room_id).strip() != "":
            room_type_id = _to_int_or_none(raw_room_id)
            if room_type_id is None or room_type_id <= 0:
                return jsonify({"success": False, "error_code": "invalid_room_type_id", "message": "room_type_id phải là số nguyên dương."}), 400

        raw_room_ids = payload.get("room_type_ids")
        raw_room_qty_map = payload.get("room_type_quantities")
        if raw_room_qty_map is None:
            raw_room_qty_map = payload.get("cart_qty_by_lp")
        parsed_room_ids: Optional[Any] = None
        parsed_cart_qty_by_lp: Optional[Dict[int, int]] = None
        cart_rooms_sum = 0
        if raw_room_qty_map is not None and raw_room_qty_map != "":
            if not isinstance(raw_room_qty_map, dict):
                return jsonify({"success": False, "error_code": "invalid_room_type_quantities", "message": "room_type_quantities phải là JSON object {room_type_id: qty}."}), 400
            clean_qty_map: Dict[int, int] = {}
            for rk, rv in raw_room_qty_map.items():
                rid_k = _to_int_or_none(rk)
                qty_v = _to_int_or_none(rv)
                if rid_k is None or rid_k <= 0 or qty_v is None or qty_v <= 0:
                    return jsonify({"success": False, "error_code": "invalid_room_type_quantities", "message": "room_type_quantities phải gồm mã phòng và số lượng nguyên dương."}), 400
                clean_qty_map[rid_k] = clean_qty_map.get(rid_k, 0) + qty_v
            parsed_cart_qty_by_lp = clean_qty_map
            parsed_room_ids = clean_qty_map
            cart_rooms_sum = sum(clean_qty_map.values())
        elif raw_room_ids is not None and raw_room_ids != "":
            if isinstance(raw_room_ids, dict):
                clean_map: Dict[int, int] = {}
                for rk, rv in raw_room_ids.items():
                    rid_k = _to_int_or_none(rk)
                    qty_v = _to_int_or_none(rv)
                    if rid_k is None or rid_k <= 0 or qty_v is None or qty_v <= 0:
                        return jsonify({"success": False, "error_code": "invalid_room_type_ids", "message": "room_type_ids dict phải gồm mã phòng và số lượng nguyên dương."}), 400
                    clean_map[rid_k] = clean_map.get(rid_k, 0) + qty_v
                parsed_room_ids = clean_map
                cart_rooms_sum = sum(clean_map.values())
            elif isinstance(raw_room_ids, list):
                clean_list: List[int] = []
                for rx in raw_room_ids:
                    rid_x = _to_int_or_none(rx)
                    if rid_x is None or rid_x <= 0:
                        return jsonify({"success": False, "error_code": "invalid_room_type_ids", "message": "room_type_ids phải là mảng các số nguyên dương."}), 400
                    clean_list.append(rid_x)
                parsed_room_ids = clean_list
                cart_rooms_sum = len(clean_list)
            elif isinstance(raw_room_ids, str):
                clean_str_list: List[int] = []
                for rp in raw_room_ids.split(","):
                    if not rp.strip():
                        continue
                    rid_p = _to_int_or_none(rp.strip())
                    if rid_p is None or rid_p <= 0:
                        return jsonify({"success": False, "error_code": "invalid_room_type_ids", "message": "room_type_ids CSV phải gồm các số nguyên dương."}), 400
                    clean_str_list.append(rid_p)
                parsed_room_ids = clean_str_list
                cart_rooms_sum = len(clean_str_list)
            else:
                return jsonify({"success": False, "error_code": "invalid_room_type_ids", "message": "room_type_ids phải là mảng, chuỗi CSV hoặc object {room_type_id: qty}."}), 400

        raw_adults = payload.get("adults", 2)
        adults = _to_int_or_none(raw_adults)
        if adults is None or adults < 1:
            return jsonify({"success": False, "error_code": "invalid_adults", "message": "adults phải là số nguyên >= 1."}), 400

        raw_children = payload.get("children", 0)
        children = _to_int_or_none(raw_children)
        if children is None or children < 0:
            return jsonify({"success": False, "error_code": "invalid_children", "message": "children phải là số nguyên >= 0."}), 400

        raw_checkin_svc = payload.get("checkin_date", payload.get("checkin", payload.get("ngay_nhan_phong")))
        checkin_date_svc: Optional[str] = None
        if raw_checkin_svc is not None and str(raw_checkin_svc).strip() != "":
            checkin_date_svc = str(raw_checkin_svc).strip()
            if _parse_date(checkin_date_svc) is None:
                return jsonify({
                    "success": False,
                    "error_code": "invalid_checkin_date",
                    "message": "checkin_date phải là ngày lịch hợp lệ định dạng YYYY-MM-DD.",
                }), 400

        raw_checkout = payload.get("checkout_date")
        if raw_checkout is None:
            raw_checkout = payload.get("checkout")
        if raw_checkout is None:
            raw_checkout = payload.get("ngay_tra_phong")
        checkout_date = None
        if raw_checkout is not None and str(raw_checkout).strip() != "":
            checkout_date = str(raw_checkout).strip()
            if _parse_date(checkout_date) is None:
                return jsonify({
                    "success": False,
                    "error_code": "invalid_checkout_date",
                    "message": "checkout_date phải là ngày lịch hợp lệ định dạng YYYY-MM-DD.",
                }), 400

        if "nights" in payload and payload.get("nights") is not None and str(payload.get("nights")).strip() != "":
            nights = _to_int_or_none(payload.get("nights"))
            if nights is None or nights < 1:
                return jsonify({"success": False, "error_code": "invalid_nights", "message": "nights phải là số nguyên >= 1."}), 400
        elif checkin_date_svc and checkout_date:
            svc_nights_list, svc_date_err = _enumerate_stay_nights(checkin_date_svc, checkout_date)
            nights = len(svc_nights_list) if (not svc_date_err and svc_nights_list) else 1
        else:
            nights = 1

        default_rooms_svc = max(1, cart_rooms_sum) if ("rooms" not in payload and "so_phong" not in payload) else 1
        raw_rooms = payload.get("rooms", payload.get("so_phong", default_rooms_svc))
        rooms_req = _to_int_or_none(raw_rooms)
        if rooms_req is None or rooms_req < 1:
            return jsonify({"success": False, "error_code": "invalid_rooms", "message": "rooms phải là số nguyên >= 1."}), 400

        exclude_booking_id, excl_err = _parse_and_authorize_exclude_booking_id(
            payload, "/api/service-recommendations", expected_internal_token
        )
        if excl_err is not None:
            return excl_err

        raw_top_k = payload.get("top_k", 5)
        top_k = _to_int_or_none(raw_top_k)
        if top_k is None or top_k < 1 or top_k > 20:
            return jsonify({"success": False, "error_code": "invalid_top_k", "message": "top_k phải là số nguyên trong khoảng [1, 20]."}), 400

        service_budget = None
        raw_svc_budget = payload.get("service_budget")
        if raw_svc_budget is not None and str(raw_svc_budget).strip() != "":
            service_budget = _to_float_or_none(raw_svc_budget)
            if service_budget is None or service_budget < 0:
                return jsonify({"success": False, "error_code": "invalid_service_budget", "message": "service_budget phải là số không âm."}), 400

        trip_type = payload.get("trip_type")
        if trip_type is not None and not isinstance(trip_type, str):
            return jsonify({"success": False, "error_code": "invalid_trip_type", "message": "trip_type phải là chuỗi ký tự."}), 400

        needs_raw = payload.get("service_needs")
        if isinstance(needs_raw, str):
            needs = [x.strip() for x in needs_raw.split(",") if x.strip()]
        elif isinstance(needs_raw, list):
            needs = [str(x).strip() for x in needs_raw if str(x).strip()]
        elif needs_raw is None:
            needs = []
        else:
            return jsonify({"success": False, "error_code": "invalid_service_needs", "message": "service_needs phải là chuỗi hoặc mảng."}), 400

        bypass_cache = _parse_bypass_cache_flag(payload.get("bypass_cache"))
        try:
            catalog = _load_service_catalog_safe(raise_on_error=True, bypass_cache=bypass_cache)
            result = _get_service_recommender(catalog).recommend_services(
                ma_khach_san=hotel_id,
                ma_loai_phong=room_type_id,
                so_nguoi_lon=adults,
                so_tre_em=children,
                so_dem=nights,
                ngan_sach_dich_vu=service_budget,
                loai_chuyen_di=str(trip_type or ""),
                nhu_cau_dich_vu=needs,
                top_k=top_k,
                ngay_tra=checkout_date,
                so_phong=rooms_req,
                exclude_booking_id=exclude_booking_id,
                ma_loai_phong_list=parsed_room_ids,
                ngay_nhan=checkin_date_svc,
                cart_qty_by_lp=parsed_cart_qty_by_lp,
            )
        except DatabaseConnectionError:
            return jsonify({
                "success": False,
                "error_code": "database_unavailable",
                "message": "Không thể kết nối cơ sở dữ liệu hệ thống. Vui lòng thử lại sau.",
            }), 503
        except Exception as exc:
            logger.error("Service recommendation error: %s", type(exc).__name__)
            return jsonify({
                "success": False,
                "error_code": "internal_error",
                "message": "Lỗi hệ thống gợi ý dịch vụ.",
            }), 500

        ranked_formatted = [
            _format_service_item(x) | {
                "rank": x.get("thu_hang"),
                "score": x.get("diem_phu_hop", 0.0),
                "applied_weights": x.get("trong_so_ap_dung"),
                "default_selected": False,
            }
            for x in result.get("goi_y_dich_vu", [])
        ]
        all_scored_raw = result.get("tat_ca_dich_vu_xep_hang") or result.get("goi_y_dich_vu", [])
        all_scored_formatted = [
            _format_service_item(x) | {
                "rank": idx_all,
                "score": x.get("diem_phu_hop", 0.0),
                "applied_weights": x.get("trong_so_ap_dung"),
                "default_selected": False,
            }
            for idx_all, x in enumerate(all_scored_raw, start=1)
        ]
        included_formatted = [
            _format_service_item(x) | {"default_selected": False}
            for x in result.get("dich_vu_da_bao_gom", [])
        ]
        # Shared 3-Tier BC179 Service Contract: included / recommended (top situational highlights <= 3) / other
        recommended_tier: List[Dict[str, Any]] = []
        other_tier: List[Dict[str, Any]] = []
        for s_fmt in all_scored_formatted:
            if len(recommended_tier) < 3 and (s_fmt.get("situational_highlight") or len(recommended_tier) == 0):
                recommended_tier.append(s_fmt)
            else:
                other_tier.append(s_fmt)

        return jsonify({
            "success": bool(result.get("hop_le")),
            "status": result.get("ma_loi"),
            "message": result.get("thong_bao", ""),
            "algorithm": result.get("thuat_toan", "rule_based_service_scoring"),
            "hotel_id": hotel_id,
            "room_type_id": result.get("ma_loai_phong", room_type_id),
            "room_type_ids": result.get("ma_loai_phong_list", []),
            "default_selected": False,
            "inferred_context": result.get("inferred_context"),
            "input": {
                "adults": adults,
                "children": children,
                "nights": nights,
                "rooms": rooms_req,
                "checkin_date": checkin_date_svc,
                "checkout_date": checkout_date,
                "exclude_booking_id": exclude_booking_id,
                "service_budget": service_budget,
                "trip_type": trip_type,
                "service_needs": needs,
            },
            "eligible_service_count": len(ranked_formatted),
            "ranked_services": ranked_formatted,
            "included_services": included_formatted,
            "included": included_formatted,
            "recommended": recommended_tier,
            "other": other_tier,
            "rejected_services": result.get("dich_vu_loai_bo", []),
        }), (200 if result.get("hop_le") else 400)

    @app.post("/api/room-availability")
    def check_room_availability_endpoint():
        """
        Kiểm tra tồn phòng khả dụng 2 chiều `#96` (BC165 Chiều 2A) cho một `room_type_id` trên `[checkin, checkout)`,
        đồng bộ 100% quy tắc với PHP `includes/inventory-functions.php::checkRoomAvailability()`.
        [BC173] Mặc định `bypass_cache=True` để đảm bảo độ tươi tồn phòng trực tiếp (singleflight bảo vệ chống bão query);
        Checkout PHP (`dat-phong.php`, `xu-ly-dat-phong.php`) luôn truy vấn thẳng MariaDB với `SELECT ... FOR UPDATE`.
        """
        auth_err = _require_internal_auth("/api/room-availability")
        if auth_err is not None:
            return auth_err
        try:
            payload = request.get_json(force=False, silent=False)
        except BadRequest:
            return jsonify({"success": False, "error_code": "invalid_json", "message": "Dữ liệu gửi lên phải là JSON hợp lệ."}), 400
        if not isinstance(payload, dict):
            return jsonify({"success": False, "error_code": "invalid_payload", "message": "Body phải là JSON object."}), 400

        room_type_id = _to_int_or_none(payload.get("room_type_id", payload.get("ma_loai_phong")))
        if room_type_id is None or room_type_id <= 0:
            return jsonify({"success": False, "error_code": "invalid_room_type_id", "message": "room_type_id phải là số nguyên dương."}), 400

        checkin_raw = payload.get("checkin", payload.get("ngay_nhan"))
        checkout_raw = payload.get("checkout", payload.get("ngay_tra"))
        if checkin_raw is None or str(checkin_raw).strip() == "" or checkout_raw is None or str(checkout_raw).strip() == "":
            return jsonify({"success": False, "error_code": "missing_required_fields", "message": "Thiếu checkin hoặc checkout (YYYY-MM-DD)."}), 400

        checkin = str(checkin_raw).strip()
        checkout = str(checkout_raw).strip()
        stay_nights, date_err = _enumerate_stay_nights(checkin, checkout)
        if date_err or not stay_nights:
            return jsonify({"success": False, "error_code": "invalid_dates", "message": date_err or "Khoảng ngày không hợp lệ."}), 400

        rooms_req = _to_int_or_none(payload.get("rooms", payload.get("so_phong", 1)))
        if rooms_req is None or rooms_req < 1:
            return jsonify({"success": False, "error_code": "invalid_rooms", "message": "rooms phải là số nguyên >= 1."}), 400

        exclude_booking_id, excl_err = _parse_and_authorize_exclude_booking_id(
            payload, "/api/room-availability", expected_internal_token
        )
        if excl_err is not None:
            return excl_err

        # [BC173 Priority 5] /api/room-availability mặc định bypass_cache=True để đọc độ tươi mới nhất từ MariaDB
        # (vẫn được bảo vệ bằng singleflight coalescing; Checkout PHP luôn truy vấn MariaDB trực tiếp với FOR UPDATE).
        if "bypass_cache" in payload and payload.get("bypass_cache") is not None:
            bypass_cache = _parse_bypass_cache_flag(payload.get("bypass_cache"))
        else:
            bypass_cache = True
        try:
            catalog = _load_catalog_safe(bypass_cache=bypass_cache)
            cb = _get_hybrid_recommender(catalog, exclude_booking_id=0).content_recommender
        except DatabaseConnectionError:
            return jsonify({
                "success": False,
                "error_code": "database_unavailable",
                "message": "Không thể kết nối cơ sở dữ liệu hệ thống. Vui lòng thử lại sau.",
            }), 503
        except Exception as exc:
            logger.error("Room availability load error: %s", type(exc).__name__)
            return jsonify({"success": False, "error_code": "internal_error", "message": "Lỗi xử lý nội bộ hệ thống."}), 500

        room_row = next((r for r in cb.rooms if r["_ma_loai_phong"] == room_type_id), None)
        base_resp: Dict[str, Any] = {
            "success": True,
            "bidirectional_96_protection": True,
            "cache_mode": "live_mysql_bypass_cache" if bypass_cache else "cached_catalog",
            "checkout_freshness_note": "Checkout (dat-phong.php & xu-ly-dat-phong.php) ALWAYS queries live MariaDB directly with SELECT ... FOR UPDATE.",
            "room_type_id": room_type_id,
            "checkin": checkin,
            "checkout": checkout,
            "rooms_requested": rooms_req,
            "exclude_booking_id": exclude_booking_id,
        }

        if room_row is None:
            return jsonify(base_resp | {
                "available": False,
                "min_available": 0,
                "raw_min_available": 0,
                "blocking_date": checkin,
                "dates_checked": len(stay_nights),
                "missing_dates": [],
                "reason": "room_not_found",
                "late_checkout_reserved_on_blocking_date": 0,
                "late_checkout_by_date": {},
                "late_checkout_holding_booking_ids": [],
                "late_checkout_blocked": False,
                "message": "Không tìm thấy loại phòng.",
            }), 200

        if int(room_row.get("An_Danh_Muc_Chinh") or 0) == 1:
            return jsonify(base_resp | {
                "available": False,
                "min_available": 0,
                "raw_min_available": 0,
                "blocking_date": checkin,
                "dates_checked": len(stay_nights),
                "missing_dates": [],
                "reason": "hotel_inactive",
                "late_checkout_reserved_on_blocking_date": 0,
                "late_checkout_by_date": {},
                "late_checkout_holding_booking_ids": [],
                "late_checkout_blocked": False,
                "message": "Khách sạn Demo đã ẩn khỏi danh mục đặt phòng công khai.",
            }), 200

        ks_status = _normalize_text(room_row.get("KS_Trang_Thai") or "active")
        lp_status = _normalize_text(room_row.get("LP_Trang_Thai") or "active")
        if ks_status != "active":
            return jsonify(base_resp | {
                "available": False,
                "min_available": 0,
                "raw_min_available": 0,
                "blocking_date": checkin,
                "dates_checked": len(stay_nights),
                "missing_dates": [],
                "reason": "reference_hotel" if ks_status == "reference" else "hotel_inactive",
                "late_checkout_reserved_on_blocking_date": 0,
                "late_checkout_by_date": {},
                "late_checkout_holding_booking_ids": [],
                "late_checkout_blocked": False,
                "message": "Khách sạn không mở đặt phòng trực tuyến.",
            }), 200
        if lp_status != "active":
            return jsonify(base_resp | {
                "available": False,
                "min_available": 0,
                "raw_min_available": 0,
                "blocking_date": checkin,
                "dates_checked": len(stay_nights),
                "missing_dates": [],
                "reason": "room_inactive",
                "late_checkout_reserved_on_blocking_date": 0,
                "late_checkout_by_date": {},
                "late_checkout_holding_booking_ids": [],
                "late_checkout_blocked": False,
                "message": "Loại phòng đang tạm ngừng hoạt động.",
            }), 200

        lp_sale_status = room_row.get("_trang_thai_mo_ban") or _normalize_text(room_row.get("Trang_Thai_Mo_Ban") or "")
        if lp_sale_status and lp_sale_status != "mo_ban":
            return jsonify(base_resp | {
                "available": False,
                "min_available": 0,
                "raw_min_available": 0,
                "blocking_date": checkin,
                "dates_checked": len(stay_nights),
                "missing_dates": [],
                "reason": "reference_room_not_open",
                "late_checkout_reserved_on_blocking_date": 0,
                "late_checkout_by_date": {},
                "late_checkout_holding_booking_ids": [],
                "late_checkout_blocked": False,
                "message": "Hạng phòng hiện chỉ mang tính tham khảo và chưa mở bán trực tuyến.",
            }), 200

        today_ymd = get_business_today_ymd()
        if catalog.get("source_type") == "mysql" and checkin < today_ymd:
            return jsonify(base_resp | {
                "available": False,
                "min_available": 0,
                "raw_min_available": 0,
                "blocking_date": checkin,
                "dates_checked": len(stay_nights),
                "missing_dates": [],
                "reason": "past_checkin_date",
                "late_checkout_reserved_on_blocking_date": 0,
                "late_checkout_by_date": {},
                "late_checkout_holding_booking_ids": [],
                "late_checkout_blocked": False,
                "message": f"Ngày nhận phòng ({checkin}) nằm trong quá khứ (< {today_ymd}).",
            }), 200

        ev = cb.evaluate_room_availability(
            ma_loai_phong=room_type_id,
            stay_nights=stay_nights,
            so_phong=rooms_req,
            exclude_booking_id=exclude_booking_id,
        )
        return jsonify(base_resp | ev), 200

    @app.post("/api/recommendations")
    @app.post("/api/recommend")
    def get_recommendations():
        auth_err = _require_internal_auth("/api/recommendations")
        if auth_err is not None:
            return auth_err
        # 1. Kiểm tra JSON đầu vào
        try:
            payload = request.get_json(force=False, silent=False)
        except BadRequest:
            return jsonify({
                "success": False,
                "error_code": "invalid_json",
                "message": "Dữ liệu gửi lên phải là JSON hợp lệ (Content-Type: application/json).",
            }), 400

        if not isinstance(payload, dict):
            return jsonify({
                "success": False,
                "error_code": "invalid_payload",
                "message": "Body JSON phải là một đối tượng (JSON object).",
            }), 400

        # 2. Kiểm tra các trường bắt buộc
        required_fields = ("checkin", "checkout", "adults")
        missing_fields = [
            f for f in required_fields
            if f not in payload or payload[f] is None or str(payload[f]).strip() == ""
        ]
        if missing_fields:
            return jsonify({
                "success": False,
                "error_code": "missing_required_fields",
                "missing_fields": missing_fields,
                "message": f"Thiếu trường bắt buộc: {', '.join(missing_fields)}.",
            }), 400

        # 3. Kiểm tra & ánh xạ tham số
        checkin = str(payload["checkin"]).strip()
        checkout = str(payload["checkout"]).strip()
        adults = payload.get("adults")
        children = payload.get("children", 0)
        raw_rooms_mode = payload.get("rooms_mode", payload.get("room_mode"))
        has_rooms_key = "rooms" in payload
        rooms_raw = payload.get("rooms", 1 if not raw_rooms_mode else None)
        budget = payload.get("budget") if payload.get("budget") is not None else payload.get("budget_max")
        budget_scope_raw = str(payload.get("budget_scope") or "per_room_night").strip().lower()
        if budget_scope_raw not in ("per_room_night", "per_night_total", "total_stay"):
            budget_scope_raw = "per_room_night"
        required_amenities = payload.get("required_amenities")
        preferred_amenities = payload.get("preferred_amenities")
        dest_lat = payload.get("dest_lat")
        dest_lng = payload.get("dest_lng")
        top_n_raw = payload.get("top_n", 5)
        weights = payload.get("weights")
        city = payload.get("city")
        raw_property_type = payload.get("property_type")
        if raw_property_type is None or str(raw_property_type).strip() == "":
            raw_property_type = payload.get("loai_hinh")
        if raw_property_type is None or str(raw_property_type).strip() == "":
            raw_property_type = payload.get("category")
        if raw_property_type is not None and not isinstance(raw_property_type, str):
            return jsonify({
                "success": False,
                "error_code": "invalid_property_type",
                "message": "Tham số property_type/loai_hinh phải là chuỗi ký tự.",
            }), 400
        property_type_norm = normalize_property_type(raw_property_type)

        raw_bed_types = payload.get("bed_types")
        if raw_bed_types is None:
            raw_bed_types = payload.get("bed_preference")
        if raw_bed_types is not None and not isinstance(raw_bed_types, (list, str)):
            return jsonify({
                "success": False,
                "error_code": "invalid_bed_types",
                "message": "Tham số bed_types/bed_preference phải là mảng hoặc chuỗi phân tách dấu phẩy.",
            }), 400
        norm_bed_types, unknown_bed_types = normalize_bed_tokens(raw_bed_types)
        bed_mode_norm = normalize_bed_mode(payload.get("bed_mode"), bool(norm_bed_types or unknown_bed_types))

        landmark_id = payload.get("landmark_id")
        landmark_slug = payload.get("landmark_slug")
        landmark_query = payload.get("landmark_query")
        trip_description = payload.get("trip_description")
        include_directory_hotels = _parse_bypass_cache_flag(payload.get("include_directory_hotels"))
        include_conditional_fit = _parse_bypass_cache_flag(payload.get("include_conditional_fit"))
        include_unknown_capacity = _parse_bypass_cache_flag(payload.get("include_unknown_capacity"))

        raw_target_hotel_ids = payload.get("target_hotel_ids")
        target_hotel_ids_parsed: Optional[List[int]] = None
        if raw_target_hotel_ids is not None:
            if isinstance(raw_target_hotel_ids, int) and not isinstance(raw_target_hotel_ids, bool):
                if raw_target_hotel_ids > 0:
                    target_hotel_ids_parsed = [raw_target_hotel_ids]
            elif isinstance(raw_target_hotel_ids, list):
                parsed_th = []
                for x in raw_target_hotel_ids:
                    xi = _to_int_or_none(x)
                    if xi is None or xi <= 0:
                        return jsonify({
                            "success": False,
                            "error_code": "invalid_target_hotel_ids",
                            "message": "target_hotel_ids phải là danh sách số nguyên dương.",
                        }), 400
                    parsed_th.append(xi)
                if parsed_th:
                    target_hotel_ids_parsed = parsed_th
            else:
                return jsonify({
                    "success": False,
                    "error_code": "invalid_target_hotel_ids",
                    "message": "target_hotel_ids phải là danh sách số nguyên dương hoặc null.",
                }), 400

        raw_strict_budget = payload.get("strict_budget", payload.get("budget_strict", False))
        strict_budget = _parse_bypass_cache_flag(raw_strict_budget)
        raw_budget_inc_tax = payload.get("budget_includes_tax", payload.get("include_tax_in_budget", False))
        budget_includes_tax = _parse_bypass_cache_flag(raw_budget_inc_tax)
        soft_preferences = payload.get("soft_preferences")
        free_text_intent = payload.get("free_text_intent")
        if free_text_intent is not None and not isinstance(free_text_intent, str):
            return jsonify({
                "success": False,
                "error_code": "invalid_free_text_intent",
                "message": "Tham số free_text_intent phải là chuỗi ký tự.",
            }), 400
        raw_ablation_mode = payload.get("ablation_mode")
        if raw_ablation_mode is not None and str(raw_ablation_mode).strip() != "":
            if not isinstance(raw_ablation_mode, str) or str(raw_ablation_mode).strip().lower().replace("-", "_") not in VALID_ABLATION_MODES:
                return jsonify({
                    "success": False,
                    "error_code": "invalid_ablation_mode",
                    "message": f"ablation_mode phải thuộc {list(VALID_ABLATION_MODES)}.",
                }), 400
        eff_ablation_mode = normalize_ablation_mode(raw_ablation_mode)

        bookable_only: Optional[bool] = None
        if "bookable_only" in payload and payload.get("bookable_only") is not None and str(payload.get("bookable_only")).strip() != "":
            bookable_only = _parse_bypass_cache_flag(payload.get("bookable_only"))

        rooms_mode_norm = _normalize_text(raw_rooms_mode) if raw_rooms_mode is not None else ""
        if rooms_mode_norm == "auto" or (has_rooms_key and (rooms_raw is None or str(rooms_raw).strip().lower() in ("", "auto"))):
            rooms_mode_eff = "auto"
            rooms_parsed: Optional[int] = None
        else:
            rooms_mode_eff = "exact"
            rooms_parsed = _to_int_or_none(rooms_raw)
            if rooms_parsed is None or rooms_parsed < 1 or rooms_parsed > 20:
                return jsonify({
                    "success": False,
                    "error_code": "invalid_rooms",
                    "message": "Số phòng (rooms) phải là số nguyên trong khoảng [1, 20].",
                }), 400

        total_guests = _to_int_or_none(payload.get("total_guests"))
        guest_structure_known = bool(payload.get("guest_structure_known", True))
        service_budget_raw = payload.get("service_budget")
        trip_type = payload.get("trip_type")
        service_needs_raw = payload.get("service_needs")
        top_k_services_raw = payload.get("top_k_services", 5)

        if total_guests is not None and total_guests > 0 and not guest_structure_known:
            return jsonify({
                "success": False,
                "status_code": "needs_guest_structure",
                "error_code": "needs_guest_structure",
                "message": "Vui lòng cho biết số người lớn và trẻ em để kiểm tra sức chứa chính xác.",
                "guest_constraints": {"total_guests": total_guests, "guest_structure_known": False},
                "recommendations": [],
            }), 422

        top_n = _to_int_or_none(top_n_raw)
        # top_n là giới hạn số kết quả trả về, không phải giới hạn số ứng viên được chấm.
        # Cho phép đủ lớn để PHP yêu cầu toàn bộ tập hợp lệ hiện tại (1,126 room types BC177).
        if top_n is None or top_n < 1 or top_n > 2000:
            return jsonify({
                "success": False,
                "error_code": "invalid_top_n",
                "message": "Tham số top_n phải là số nguyên trong khoảng [1, 2000].",
            }), 400

        top_k_services = _to_int_or_none(top_k_services_raw)
        if top_k_services is None or top_k_services < 1 or top_k_services > 20:
            return jsonify({
                "success": False,
                "error_code": "invalid_top_k_services",
                "message": "Tham số top_k_services phải là số nguyên trong khoảng [1, 20].",
            }), 400

        service_budget = None
        if service_budget_raw is not None and str(service_budget_raw).strip() != "":
            service_budget = _to_float_or_none(service_budget_raw)
            if service_budget is None or service_budget < 0:
                return jsonify({
                    "success": False,
                    "error_code": "invalid_service_budget",
                    "message": "Ngân sách dịch vụ (service_budget) phải là số không âm.",
                }), 400

        if trip_type is not None and not isinstance(trip_type, str):
            return jsonify({
                "success": False,
                "error_code": "invalid_trip_type",
                "message": "Tham số trip_type phải là chuỗi ký tự.",
            }), 400

        if service_needs_raw is not None and not isinstance(service_needs_raw, (list, str)):
            return jsonify({
                "success": False,
                "error_code": "invalid_service_needs",
                "message": "Tham số service_needs phải là danh sách (array) hoặc chuỗi phân tách dấu phẩy.",
            }), 400
        if isinstance(service_needs_raw, str):
            parsed_service_needs: Optional[List[str]] = [s.strip() for s in service_needs_raw.split(",") if s.strip()]
        elif isinstance(service_needs_raw, list):
            parsed_service_needs = [str(s).strip() for s in service_needs_raw if str(s).strip()]
        else:
            parsed_service_needs = None

        for field_name, field_val in (
            ("required_amenities", required_amenities),
            ("preferred_amenities", preferred_amenities),
            ("soft_preferences", soft_preferences),
        ):
            if field_val is not None and not isinstance(field_val, (list, str)):
                return jsonify({
                    "success": False,
                    "error_code": "invalid_amenity_format",
                    "message": f"Tham số {field_name} phải là danh sách (array) hoặc chuỗi phân tách dấu phẩy.",
                }), 400

        # Kiểm tra tọa độ điểm đến nếu người dùng có truyền lên
        has_lat = dest_lat is not None and str(dest_lat).strip() != ""
        has_lng = dest_lng is not None and str(dest_lng).strip() != ""
        if has_lat or has_lng:
            coord_check = kiem_tra_toa_do(dest_lat if has_lat else None, dest_lng if has_lng else None)
            if not coord_check["hop_le"]:
                return jsonify({
                    "success": False,
                    "error_code": f"invalid_destination_{coord_check['ma_loi']}",
                    "message": f"Tọa độ điểm đến không hợp lệ: {coord_check['thong_bao']}",
                }), 400

        excl_bk_id, excl_err = _parse_and_authorize_exclude_booking_id(
            payload, "/api/recommendations", expected_internal_token
        )
        if excl_err is not None:
            return excl_err

        raw_radius = payload.get("radius_km")
        radius_km: Optional[float] = None
        if raw_radius is not None and str(raw_radius).strip() != "":
            radius_km = _to_float_or_none(raw_radius)
            if radius_km is None or radius_km <= 0:
                return jsonify({
                    "success": False,
                    "error_code": "invalid_radius_km",
                    "message": "Bán kính tìm kiếm (radius_km) phải là số lớn hơn 0.",
                }), 400
        radius_active = bool(radius_km is not None and radius_km > 0 and has_lat and has_lng)

        # 4. Nạp dữ liệu thực từ MySQL và gọi trực tiếp HybridRoomRecommender (mọi bộ lọc cứng chạy TRƯỚC xếp hạng)
        bypass_cache = _parse_bypass_cache_flag(payload.get("bypass_cache"))
        try:
            catalog = _load_catalog_safe(bypass_cache=bypass_cache)
            # [BC172 AI-P1-03] Từ chối ngày nhận phòng trong quá khứ (< hôm nay theo Asia/Ho_Chi_Minh) trên CSDL thực
            stay_nights_chk, date_err_chk = _enumerate_stay_nights(checkin, checkout)
            if not date_err_chk and stay_nights_chk and catalog.get("source_type") == "mysql":
                today_ymd = get_business_today_ymd()
                if checkin < today_ymd:
                    return jsonify({
                        "success": False,
                        "status_code": "past_checkin_date",
                        "error_code": "past_checkin_date",
                        "message": f"Ngày nhận phòng ({checkin}) nằm trong quá khứ (< {today_ymd}). Vui lòng chọn từ hôm nay trở đi.",
                        "server_date": today_ymd,
                        "server_timezone": BUSINESS_TZ_NAME,
                    }), 400

            recommender = _get_hybrid_recommender(catalog, exclude_booking_id=excl_bk_id)
            if bookable_only is True:
                req_mode = "bookable"
            else:
                req_mode = str(payload.get("mode", "auto")).strip().lower()
                if req_mode not in ("auto", "bookable", "reference"):
                    req_mode = "auto"

            # Chế độ bookable / bookable_only TUYỆT ĐỐI cấm CONDITIONAL_FIT (total_only) và UNKNOWN_CAPACITY;
            # [BC182 RCA-1] Riêng conditional_extra_bed (phòng xác minh max_adults + Cho_Phep_Giuong_Phu=1) được xét trong ContentBasedRecommender khi include_conditional_fit=True
            eff_include_conditional = bool(include_conditional_fit and bookable_only is not True and req_mode != "bookable")
            eff_include_unknown = bool(include_unknown_capacity and bookable_only is not True and req_mode != "bookable")

            result = recommender.recommend(
                ngay_nhan=checkin,
                ngay_tra=checkout,
                so_nguoi_lon=adults,
                so_tre_em=children,
                so_phong=rooms_parsed,
                ngan_sach=budget,
                tien_nghi_mong_muon=preferred_amenities,
                tien_nghi_bat_buoc=required_amenities,
                vi_do_diem_den=dest_lat if has_lat else None,
                kinh_do_diem_den=dest_lng if has_lng else None,
                tinh_thanh=city,
                trong_so=weights,
                top_k=top_n,
                che_do=req_mode,
                loai_hinh=property_type_norm,
                strict_budget=strict_budget,
                ban_kinh_km=radius_km,
                bookable_only=bookable_only,
                bed_types=raw_bed_types,
                bed_mode=bed_mode_norm,
                rooms_mode=rooms_mode_eff,
                budget_scope=budget_scope_raw,
                landmark_id=landmark_id,
                landmark_slug=landmark_slug,
                landmark_query=landmark_query,
                trip_description=trip_description,
                include_directory_hotels=include_directory_hotels,
                include_conditional_fit=bool(include_conditional_fit),
                include_unknown_capacity=eff_include_unknown,
                target_hotel_ids=target_hotel_ids_parsed,
                trip_type=trip_type,
                budget_includes_tax=budget_includes_tax,
                soft_preferences=soft_preferences,
                free_text_intent=free_text_intent,
                ablation_mode=eff_ablation_mode,
            )
        except DatabaseConnectionError:
            return jsonify({
                "success": False,
                "error_code": "database_unavailable",
                "message": "Không thể kết nối cơ sở dữ liệu hệ thống. Vui lòng thử lại sau.",
            }), 503
        except Exception as exc:
            logger.error("Unexpected recommendation error: %s", type(exc).__name__)
            return jsonify({
                "success": False,
                "error_code": "internal_error",
                "message": "Lỗi xử lý nội bộ hệ thống.",
            }), 500

        if not result.get("hop_le"):
            return jsonify({
                "success": False,
                "error_code": result.get("ma_loi", "invalid_request"),
                "message": result.get("thong_bao", "Tham số yêu cầu không hợp lệ."),
            }), 400

        rooms_cnt = rooms_parsed if rooms_parsed is not None else 1
        raw_items = list(result.get("goi_y", []))
        status_code = result.get("ma_loi", "ok")
        response_message = result.get("thong_bao", "")
        total_valid_candidates = int(result.get("so_ung_vien_hop_le", 0) or 0)
        pre_radius_count = int(result.get("pre_radius_candidate_count", total_valid_candidates) or 0)
        landmark_resolved = result.get("landmark_resolved")
        eff_radius_km = result.get("effective_radius_km")
        eff_radius_active = bool(radius_active or (eff_radius_km is not None and float(eff_radius_km) > 0))
        eff_radius_val = float(eff_radius_km) if eff_radius_km is not None else radius_km

        if eff_radius_active and eff_radius_val is not None:
            radius_label = f"{eff_radius_val:g}"
            if len(raw_items) == 0:
                status_code = "no_candidates"
                if pre_radius_count > 0:
                    response_message = (
                        f"Không tìm thấy loại phòng phù hợp trong bán kính {radius_label} km "
                        "quanh điểm đến đã chọn. Vui lòng mở rộng bán kính hoặc bỏ bộ lọc khoảng cách."
                    )
            else:
                status_code = "ok"
                has_multi_room = any(
                    bool(it.get("is_multi_room_combo")) or int(it.get("so_phong_to_hop") or 1) > 1
                    for it in raw_items
                )
                unit_label = "phương án phòng" if has_multi_room else "loại phòng"
                response_message = (
                    f"Đã gợi ý {len(raw_items)}/{total_valid_candidates} {unit_label} "
                    f"trong bán kính {radius_label} km."
                )

        service_catalog = _load_service_catalog_safe(bypass_cache=bypass_cache)
        has_any_service_data = bool(service_catalog.get("services")) and bool(service_catalog.get("hotel_services"))
        if raw_items:
            service_recommender = _get_service_recommender(service_catalog)
            # Chỉ chấm dịch vụ cho các phương án có Ma_Loai_Phong thực (bỏ qua directory_reference_only)
            roomed_result_view = dict(result)
            roomed_result_view["goi_y"] = [it for it in raw_items if it.get("ma_loai_phong") is not None]
            services_by_room = service_recommender.recommend_for_hybrid_result(
                hybrid_result=roomed_result_view,
                so_nguoi_lon=adults,
                so_tre_em=children,
                ngan_sach_dich_vu=service_budget,
                loai_chuyen_di=trip_type,
                nhu_cau_dich_vu=parsed_service_needs,
                top_k_services=top_k_services,
                ngay_tra=checkout,
                so_phong=rooms_cnt,
                inventory_map=recommender.content_recommender.inventory_map,
                exclude_booking_id=excl_bk_id,
            )
        else:
            services_by_room = {}

        nights_cnt = int(result.get("so_dem", 0) or 0)
        budget_float = _to_float_or_none(budget) if budget is not None and str(budget).strip() != "" else None
        if budget_float is not None and budget_float > 0:
            if budget_scope_raw == "total_stay":
                total_stay_budget = round(budget_float, 2)
            elif budget_scope_raw == "per_night_total":
                total_stay_budget = round(budget_float * max(1, nights_cnt), 2)
            else:
                total_stay_budget = round(budget_float * max(1, nights_cnt) * max(1, rooms_cnt), 2)
        else:
            total_stay_budget = None

        formatted_items = [
            _format_recommendation_item(
                it,
                services_by_room.get(int(it["ma_loai_phong"])) if it.get("ma_loai_phong") is not None else None,
                budget_per_night=budget_float,
                total_stay_budget=total_stay_budget,
                budget_scope=budget_scope_raw,
                nights_cnt=max(1, nights_cnt),
                budget_includes_tax=budget_includes_tax,
            )
            for it in raw_items
        ]

        late_checkout_blocked_rooms = [
            x for x in result.get("loai_bo_chi_tiet", [])
            if isinstance(x, dict) and x.get("late_checkout_blocked")
        ]

        eff_strict_budget = bool(strict_budget and budget_float is not None and budget_float > 0)
        eff_bookable_only = bool(bookable_only is True or req_mode == "bookable")
        bed_hard_applied = bool((norm_bed_types or unknown_bed_types) and bed_mode_norm == "required")
        has_any_hard_filter = bool(
            city
            or property_type_norm
            or eff_strict_budget
            or eff_radius_active
            or required_amenities
            or eff_bookable_only
            or bed_hard_applied
        )
        solver_info = result.get("solver_info") or {
            "name_vi": SOLVER_NAME_VI,
            "is_ml_prediction": False,
            "rooms_mode": rooms_mode_eff,
            "multi_room_combos_evaluated": 0,
        }

        return jsonify({
            "success": True,
            "status_code": status_code,
            "recommendation_mode": result.get("che_do_goi_y", "bookable"),
            "silent_fallback_applied": bool(result.get("silent_fallback_applied", False)),
            "bidirectional_96_protection": True,
            "exclude_booking_id": excl_bk_id,
            "late_checkout_blocked_rooms": late_checkout_blocked_rooms,
            "server_time": get_business_now().isoformat(timespec="seconds"),
            "server_date": get_business_today_ymd(),
            "server_timezone": BUSINESS_TZ_NAME,
            "service_status": "ok" if has_any_service_data else "no_services_configured",
            "message": response_message,
            "algorithm": result.get("thuat_toan", ""),
            "solver_info": solver_info,
            "landmark_resolved": landmark_resolved,
            "nights": nights_cnt,
            "budget_unit": "per_night" if budget_scope_raw != "total_stay" else "total_stay",
            "budget_scope": budget_scope_raw,
            "budget_scope_used": result.get("budget_scope_used", budget_scope_raw),
            "budget_includes_tax": budget_includes_tax,
            "tax_fee_applied": result.get("tax_fee_applied"),
            "total_stay_budget_vnd": total_stay_budget,
            "configured_weights": result.get("trong_so_cau_hinh"),
            "trip_type_profile": result.get("trip_type_profile", "default"),
            "runtime_models_used": result.get("runtime_models_used"),
            "has_valid_destination": result.get("co_diem_den_hop_le", False),
            "requested_city": city,
            "requested_property_type": property_type_norm,
            "hard_filter": {
                "destination": bool(city),
                "destination_value": city or None,
                "property_type": bool(property_type_norm),
                "property_type_value": property_type_norm,
                "strict_budget": eff_strict_budget,
                "budget_vnd": budget_float if eff_strict_budget else None,
                "budget_scope": budget_scope_raw,
                "budget_includes_tax": budget_includes_tax,
                "radius_km": eff_radius_val if eff_radius_active else None,
                "radius_applied_before_ranking": bool(eff_radius_active),
                "landmark_resolved": landmark_resolved,
                "bed_types": norm_bed_types,
                "bed_mode": bed_mode_norm,
                "bed_filter_applied": bed_hard_applied,
                "bookable_only": eff_bookable_only,
                "include_conditional_fit": eff_include_conditional,
                "include_unknown_capacity": eff_include_unknown,
                "required_amenities_applied": bool(required_amenities),
                "applied_before_ranking": has_any_hard_filter,
            },
            "guest_constraints": {
                "adults": _to_int_or_none(adults),
                "children": _to_int_or_none(children) or 0,
                "rooms": rooms_parsed if rooms_mode_eff == "exact" else None,
                "rooms_mode": rooms_mode_eff,
                "total_guests": _to_int_or_none(payload.get("total_guests")),
                "guest_structure_known": bool(payload.get("guest_structure_known", True)),
            },
            "total_initial_rooms": result.get("tong_ung_vien_ban_dau", 0),
            "total_valid_candidates": total_valid_candidates,
            "total_returned": len(formatted_items),
            "recommendations": formatted_items,
            "zero_match_diagnostics": result.get("zero_match_diagnostics"),
            "relaxation_suggestions": (result.get("zero_match_diagnostics") or {}).get("relaxation_suggestions", []),
        }), 200

    @app.get("/api/price-model-status")
    def price_model_status():
        auth_err = _require_internal_auth("/api/price-model-status")
        if auth_err is not None:
            return auth_err
        quality_path = os.path.join(PROJECT_ROOT, "data", "bookingone_vnd_price_quality_report.json")
        vnd_model_path = os.path.join(PROJECT_ROOT, "models", "bookingone_price_model_vnd.joblib")
        eur_model_path = os.path.join(PROJECT_ROOT, "models", "mo_hinh_gia_phong_bookingone.joblib")

        try:
            quality_sha256 = _compute_file_sha256(quality_path)
            if price_quality_loader is not None:
                quality = price_quality_loader()
            elif os.path.isfile(quality_path):
                with open(quality_path, "r", encoding="utf-8") as f:
                    quality = json.load(f)
                if "verified_commercial_paid_rows" not in quality:
                    try:
                        from src.xay_dung_du_lieu_gia_vnd import (
                            build_vnd_price_dataset,
                            fetch_raw_price_sources_from_mysql,
                        )
                        _, live_quality = build_vnd_price_dataset(fetch_raw_price_sources_from_mysql())
                        quality = live_quality
                    except Exception:
                        pass
            else:
                return jsonify({
                    "success": False,
                    "readiness": "CHUA_CO_BAO_CAO_DU_LIEU",
                    "model_ready": False,
                    "checkout_price_source": "mysql_gia_phong",
                    "error_code": "quality_report_missing",
                    "message": "Chưa có báo cáo chất lượng dữ liệu giá VNĐ.",
                }), 404

            try:
                live_stats = runtime_stats_loader()
                if not isinstance(live_stats, dict):
                    live_stats = _build_unavailable_live_runtime_stats("invalid_runtime_stats")
            except Exception as live_exc:
                logger.warning("Live runtime stats query failed (%s)", type(live_exc).__name__)
                live_stats = _build_unavailable_live_runtime_stats("database_unavailable")

            readiness = str(quality.get("readiness", "CHUA_DU_DU_LIEU"))
            vnd_model_exists = os.path.isfile(vnd_model_path)
            model_ready = (readiness in ("DU_DIEU_KIEN_HUAN_LUYEN", "DU_DU_LIEU")) and vnd_model_exists
            verified_comm_paid = int(quality.get("verified_commercial_paid_rows", 0))
            legacy_unverified_paid = int(quality.get("legacy_unverified_public_paid_rows", 0))
            sandbox_paid = int(quality.get("sandbox_paid_rows", 0))
            hist_demo_any_paid = int(quality.get("historical_demo_any_paid_rows", 0))
            snapshot_booking_rows_non_cancelled = int(quality.get("booking_price_rows_non_cancelled", 0))
            live_booking_rows_non_cancelled = (
                live_stats.get("booking_price_rows_non_cancelled")
                if live_stats.get("available")
                else None
            )
            paid_rows_terminology = quality.get("paid_rows_terminology") or {
                "verified_commercial_paid_rows": {
                    "count": verified_comm_paid,
                    "collected_vnd": (quality.get("payment_source_breakdown") or {}).get("commercial_verified", {}).get("collected_vnd", 0.0),
                    "booking_ids": (quality.get("payment_source_breakdown") or {}).get("commercial_verified", {}).get("booking_ids", []),
                    "eligible_for_vnd_ml_readiness": True,
                    "alias": "real_paid_booking_rows",
                    "definition": "Đơn thương mại xác minh (Moi_Truong_Du_Lieu='production' AND Trang_Thai_Xac_Minh_Du_Lieu='da_xac_minh', khớp 100% Tài chính 0 đ).",
                },
                "legacy_unverified_public_paid_rows": {
                    "count": legacy_unverified_paid,
                    "collected_vnd": (quality.get("payment_source_breakdown") or {}).get("internal_thesis_unverified", {}).get("collected_vnd", 0.0),
                    "booking_ids": (quality.get("payment_source_breakdown") or {}).get("internal_thesis_unverified", {}).get("booking_ids", []),
                    "eligible_for_vnd_ml_readiness": False,
                    "definition": "Đơn công khai nội bộ cũ chưa xác minh thương mại (VD: #2 BK002, env=NULL, chua_xac_minh); tách riêng khỏi thương mại.",
                },
                "sandbox_paid_rows": {
                    "count": sandbox_paid,
                    "collected_vnd": (quality.get("payment_source_breakdown") or {}).get("sandbox", {}).get("collected_vnd", 0.0),
                    "booking_ids": (quality.get("payment_source_breakdown") or {}).get("sandbox", {}).get("booking_ids", []),
                    "eligible_for_vnd_ml_readiness": False,
                    "definition": "Đơn đặt cọc VNPAY Sandbox staging (VD: #427 đã xác nhận, #429 chờ xác nhận); tách riêng khỏi thương mại.",
                },
                "historical_demo_any_paid_rows": {
                    "count": hist_demo_any_paid,
                    "collected_vnd": (quality.get("payment_source_breakdown") or {}).get("historical_demo", {}).get("collected_vnd", 0.0),
                    "eligible_for_vnd_ml_readiness": False,
                    "definition": "Đơn lịch sử mẫu của 46 khách sạn Demo ẩn (KS #5..#50, An_Danh_Muc_Chinh=1); loại khỏi sẵn sàng ML.",
                },
            }

            research_snapshot = {
                "is_frozen_research_audit": True,
                "snapshot_label": "BC164_FROZEN_DATASET_AUDIT",
                "audit_version": quality.get("finance_source_alignment_version", "BC164"),
                "source_file": "BookingOne_AI/data/bookingone_vnd_price_quality_report.json",
                "source_sha256": quality_sha256,
                "generated_at": quality.get("generated_at"),
                "timezone": quality.get("timezone", BUSINESS_TZ_NAME),
                "readiness": readiness,
                "booking_price_rows_non_cancelled": snapshot_booking_rows_non_cancelled,
                "catalog_price_rows": int(quality.get("catalog_price_rows", 0)),
                "real_catalog_price_rows": int(quality.get("real_catalog_price_rows", 0)),
                "real_distinct_price_points": int(quality.get("real_distinct_price_points", 0)),
                "verified_commercial_paid_rows": verified_comm_paid,
                "legacy_unverified_public_paid_rows": legacy_unverified_paid,
                "sandbox_paid_rows": sandbox_paid,
                "historical_demo_any_paid_rows": hist_demo_any_paid,
                "note": (
                    "Ảnh chụp kiểm toán dữ liệu nghiên cứu đóng băng từ BC164 (bất biến SHA-256, không sửa tệp JSON). "
                    "Số liệu lịch sử trong research_snapshot (như booking_price_rows_non_cancelled=103 trước BC167 OA-03) "
                    "KHÔNG phải trạng thái runtime hiện hành; vui lòng đọc live_runtime_stats cho số liệu MySQL trực tiếp."
                ),
            }

            statistical_reference_vnd = _build_statistical_reference_vnd(live_stats)
            three_price_targets = {
                "target_1_listed_market_price": {
                    "source": "LOAI_PHONG.Gia_Tham_Khao_VND",
                    "count": live_stats.get("listed_market_price_rows") if live_stats.get("available") else None,
                    "distinct_hotels": live_stats.get("listed_market_price_hotels") if live_stats.get("available") else None,
                    "min_vnd": live_stats.get("listed_market_price_min_vnd") if live_stats.get("available") else None,
                    "max_vnd": live_stats.get("listed_market_price_max_vnd") if live_stats.get("available") else None,
                    "transactional": False,
                    "description": "Giá niêm yết/tham khảo tĩnh công bố trên website chính thức (không phải giao dịch thực tế).",
                },
                "target_2_nightly_operational_rate": {
                    "source": "GIA_PHONG (public operational mo_ban rooms)",
                    "count": live_stats.get("gia_phong_public_distinct_room_types") if live_stats.get("available") else None,
                    "total_calendar_rows": live_stats.get("gia_phong_public_total_rows") if live_stats.get("available") else None,
                    "distinct_effective_prices": live_stats.get("gia_phong_public_distinct_prices") if live_stats.get("available") else None,
                    "transactional": False,
                    "description": "Lịch giá mở bán vận hành theo đêm (lịch giá phẳng, 0 ngày biến động mùa vụ).",
                },
                "target_3_paid_transaction_price": {
                    "source": "DATPHONG_PHONG + THANHTOAN (commercial verified) + LICH_SU_GIA_THI_TRUONG_DOI_TAC",
                    "count": live_stats.get("verified_commercial_paid_rows") if live_stats.get("available") else None,
                    "consented_partner_market_rows": live_stats.get("consented_partner_market_rows") if live_stats.get("available") else None,
                    "transactional": True,
                    "description": "Giá giao dịch thực tế đã thanh toán thương mại xác minh.",
                },
            }

            return jsonify({
                "success": True,
                "status": readiness,
                "readiness": readiness,
                "is_ml_prediction": False,
                "model_ready": model_ready,
                "checkout_price_source": "mysql_gia_phong",
                "finance_alignment_verified": "verified_commercial_paid_rows" in quality,
                "snapshot_vs_runtime_separated": True,
                "three_price_targets": three_price_targets,
                "message": (
                    "Mô hình Random Forest VNĐ đã sẵn sàng tham khảo."
                    if model_ready
                    else "Dữ liệu giá phòng VNĐ thực tế chưa đủ ngưỡng tối thiểu để huấn luyện Random Forest; giá Checkout luôn dùng bảng giá thực tế GIA_PHONG."
                ),
                "legacy_eur_model": {
                    "available": os.path.isfile(eur_model_path),
                    "currency": "EUR",
                    "usable_for_vnd": False,
                    "reason": "Huấn luyện trên dữ liệu khách sạn Bồ Đào Nha 2015-2017 (đơn vị EUR), không áp dụng cho giá VNĐ Việt Nam.",
                },
                "statistical_reference_vnd": statistical_reference_vnd,
                "research_snapshot": research_snapshot,
                "live_runtime_stats": live_stats,
                "vnd_dataset": {
                    "data_scope": "frozen_research_snapshot_bc164_with_live_booking_count",
                    "finance_source_alignment_version": quality.get("finance_source_alignment_version", "BC164"),
                    "snapshot_generated_at": quality.get("generated_at"),
                    "snapshot_sha256": quality_sha256,
                    "anti_inflation_guard_active": bool(quality.get("anti_inflation_guard_active", True)),
                    "flat_schedule_inflation_ratio": quality.get("flat_schedule_inflation_ratio", 0.0),
                    "internal_flat_schedule_duplicate_rows": quality.get("internal_flat_schedule_duplicate_rows", 0),
                    "real_dates_with_price_variation": quality.get("real_dates_with_price_variation", 0),
                    "total_rows_combined": quality.get("total_rows_combined", 0),
                    "catalog_price_rows": quality.get("catalog_price_rows", 0),
                    "real_catalog_price_rows": quality.get("real_catalog_price_rows", 0),
                    "real_distinct_hotels": quality.get("real_distinct_hotels", 0),
                    "real_distinct_room_types": quality.get("real_distinct_room_types", 0),
                    "real_distinct_price_points": quality.get("real_distinct_price_points", 0),
                    "booking_price_rows_non_cancelled": live_booking_rows_non_cancelled,
                    "research_snapshot_booking_price_rows_non_cancelled": snapshot_booking_rows_non_cancelled,
                    "paid_booking_rows": quality.get("paid_booking_rows", 0),
                    "verified_commercial_paid_rows": verified_comm_paid,
                    "real_paid_booking_rows": verified_comm_paid,
                    "sandbox_paid_rows": sandbox_paid,
                    "sandbox_confirmed_paid_rows": quality.get("sandbox_confirmed_paid_rows", 0),
                    "sandbox_pending_confirm_paid_rows": quality.get("sandbox_pending_confirm_paid_rows", 0),
                    "sandbox_fully_paid_rows": quality.get("sandbox_fully_paid_rows", 0),
                    "legacy_unverified_public_paid_rows": legacy_unverified_paid,
                    "historical_demo_paid_rows": quality.get("historical_demo_paid_rows", 0),
                    "historical_demo_deposit_paid_rows": quality.get("historical_demo_deposit_paid_rows", 0),
                    "historical_demo_any_paid_rows": hist_demo_any_paid,
                    "payment_source_breakdown": quality.get("payment_source_breakdown"),
                    "paid_rows_terminology": paid_rows_terminology,
                    "distinct_hotels": quality.get("distinct_hotels", 0),
                    "distinct_room_types": quality.get("distinct_room_types", 0),
                    "distinct_catalog_dates": quality.get("distinct_catalog_dates", 0),
                    "currency_unit": quality.get("currency_unit", "VND"),
                    "insufficiency_reasons": quality.get("insufficiency_reasons", []),
                },
            }), 200
        except Exception as exc:
            logger.error("Price model status error: %s", type(exc).__name__)
            return jsonify({
                "success": False,
                "readiness": "LOI_MO_HINH",
                "model_ready": False,
                "checkout_price_source": "mysql_gia_phong",
                "error_code": "model_status_error",
                "message": "Không thể đọc trạng thái mô hình dự đoán giá VNĐ.",
            }), 503

    @app.post("/api/research/eur-price-predict")
    def research_eur_price_predict():
        """
        BC180 WP1 (AUD-180-10) — Isolated Localhost Academic Research EUR Price Prediction API.
        Strictly localhost-only (127.0.0.1 / ::1) + internal auth token.
        Serves BOTH BC178B Chronological Random Forest and Chronological XGBoost on Portugal EUR (2015-2017).
        NEVER affects Vietnam customer ranking, GIA_PHONG, Checkout, or COMP-02/COMP-03 allowlist.
        """
        from src.du_doan_gia_tham_chieu import (
            get_isolated_eur_research_engine,
            is_strictly_localhost_request,
        )

        is_local, local_err = is_strictly_localhost_request(request.remote_addr, dict(request.headers))
        if not is_local:
            return jsonify({
                "success": False,
                "error_code": "localhost_only_research_endpoint",
                "message": f"Endpoint nghiên cứu học thuật chỉ cho phép truy cập từ Localhost (127.0.0.1 / ::1): {local_err}",
            }), 403

        auth_err = _require_internal_auth("/api/research/eur-price-predict")
        if auth_err is not None:
            return auth_err

        try:
            payload = request.get_json(force=False, silent=False)
        except BadRequest:
            return jsonify({
                "success": False,
                "error_code": "invalid_json",
                "message": "Body phải là JSON hợp lệ.",
            }), 400
        if not isinstance(payload, dict):
            return jsonify({
                "success": False,
                "error_code": "invalid_payload",
                "message": "Body phải là JSON object.",
            }), 400

        try:
            engine = get_isolated_eur_research_engine()
            resp_data = engine.predict(payload)
            return jsonify(resp_data), 200
        except ValueError as val_exc:
            return jsonify({
                "success": False,
                "error_code": "invalid_research_input",
                "message": str(val_exc),
            }), 400
        except FileNotFoundError as fnf_exc:
            logger.error("Research EUR model missing: %s", type(fnf_exc).__name__)
            return jsonify({
                "success": False,
                "error_code": "research_model_missing",
                "message": "Thiếu tệp mô hình nghiên cứu EUR cục bộ.",
            }), 503
        except Exception as exc:
            logger.error("Research EUR price prediction error: %s", type(exc).__name__)
            return jsonify({
                "success": False,
                "error_code": "research_inference_error",
                "message": "Lỗi thực thi mô hình dự đoán giá nghiên cứu EUR.",
            }), 500

    return app


app = create_app()

if __name__ == "__main__":
    host = os.getenv("FLASK_HOST", "127.0.0.1").strip() or "127.0.0.1"
    port = int(os.getenv("FLASK_PORT", "5000"))
    threads = max(1, int(os.getenv("WAITRESS_THREADS", "8")))
    if os.getenv("FLASK_USE_WERKZEUG_DEV", "0").strip() != "1":
        try:
            from waitress import serve as waitress_serve  # type: ignore

            logger.info(
                "Starting BookingOne AI production WSGI server via Waitress on %s:%d (threads=%d)",
                host,
                port,
                threads,
            )
            waitress_serve(app, host=host, port=port, threads=threads, ident="BookingOne-AI")
            sys.exit(0)
        except ImportError:
            logger.warning("waitress not installed; falling back to Flask Werkzeug server")
    app.run(host=host, port=port, debug=False)
