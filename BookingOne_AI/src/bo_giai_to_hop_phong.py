"""
Thuật toán tối ưu tổ hợp phòng (Deterministic Multi-Room Combinatorial Solver),
chuẩn hóa cấu hình giường (`loai_giuong_chuan` / `loai_phong_giuong`) và phân giải
địa danh du lịch (`dia_danh_du_lich`) cho BookingOne AI (BC176).

Nguyên tắc trung thực học thuật bắt buộc:
- Nhãn thuật toán chính thức: "Thuật toán tối ưu tổ hợp phòng"
  (Deterministic Bounded Branch-and-Bound cho K=2..6, Greedy-DP cho K=7..20) —
  TUYỆT ĐỐI KHÔNG gọi là Machine Learning hay Deep Learning.
- Khoảng cách địa danh sử dụng công thức Haversine trên tọa độ xác minh
  (`Toa_Do_Uoc_Luong = 0`), gắn nhãn tường minh:
  "Khoảng cách đường chim bay (Haversine)".
- Không bao giờ coi `So_Tre_Em_Toi_Da IS NULL` là sức chứa trẻ em vô hạn
  (NULL được xử lý an toàn là 0 trẻ em và luôn tôn trọng `Tong_Suc_Chua_Toi_Da`).
- Không tự tạo tồn phòng giả, giá giả, hay giường giả; mọi giải thích tiếng Việt
  bám sát 100% dữ liệu thực từ `loai_phong_giuong` và `LOAI_PHONG`.
"""

from __future__ import annotations

import math
import re
import unicodedata
from typing import Any, Dict, Iterable, List, Optional, Sequence, Set, Tuple
from urllib.parse import urlencode

SOLVER_NAME_VI = "Thuật toán tối ưu tổ hợp phòng"
SOLVER_ALGORITHM_LABEL = (
    "Thuật toán tối ưu tổ hợp phòng "
    "(Deterministic Bounded Branch-and-Bound / DP — không phải Machine Learning)"
)
HAVERSINE_DISTANCE_LABEL_VI = "Khoảng cách đường chim bay (Haversine)"
HAVERSINE_DISTANCE_DISCLAIMER_VI = (
    "Khoảng cách đường chim bay (Haversine) — không phải quãng đường di chuyển đường bộ"
)

# Frozen BC178 Unified 4-State Capacity Contract (100% parity with PHP includes/capacity-fit-functions.php)
CAPACITY_VERIFIED_FIT = "VERIFIED_FIT"
CAPACITY_CONDITIONAL_FIT = "CONDITIONAL_FIT"
CAPACITY_UNKNOWN_CAPACITY = "UNKNOWN_CAPACITY"
CAPACITY_NOT_FIT = "NOT_FIT"

CAPACITY_FIT_STATES: Tuple[str, ...] = (
    CAPACITY_VERIFIED_FIT,
    CAPACITY_CONDITIONAL_FIT,
    CAPACITY_UNKNOWN_CAPACITY,
    CAPACITY_NOT_FIT,
)

CAPACITY_FIT_META: Dict[str, Dict[str, Any]] = {
    CAPACITY_VERIFIED_FIT: {
        "rank_priority": 1,
        "allow_instant_booking": True,
        "allow_strict_bookable_ai": True,
        "requires_adult_limit_confirmation": False,
        "capacity_fit_badge_vi": "Đáp ứng xác thực sức chứa",
        "badge_tone": "emerald",
    },
    CAPACITY_CONDITIONAL_FIT: {
        "rank_priority": 2,
        "allow_instant_booking": False,
        "allow_strict_bookable_ai": False,
        "requires_adult_limit_confirmation": True,
        "capacity_fit_badge_vi": "Phù hợp có điều kiện — cần xác nhận giới hạn người lớn",
        "badge_tone": "amber",
    },
    CAPACITY_UNKNOWN_CAPACITY: {
        "rank_priority": 3,
        "allow_instant_booking": False,
        "allow_strict_bookable_ai": False,
        "requires_adult_limit_confirmation": True,
        "capacity_fit_badge_vi": "Chưa công bố sức chứa",
        "badge_tone": "slate",
    },
    CAPACITY_NOT_FIT: {
        "rank_priority": 4,
        "allow_instant_booking": False,
        "allow_strict_bookable_ai": False,
        "requires_adult_limit_confirmation": False,
        "capacity_fit_badge_vi": "Không đủ sức chứa",
        "badge_tone": "rose",
    },
}

CANONICAL_BED_CODES: Tuple[str, ...] = (
    "single",
    "double",
    "queen",
    "king",
    "bunk",
    "sofa_bed",
    "extra_bed",
)

CANONICAL_BED_NAMES_VI: Dict[str, str] = {
    "single": "giường đơn",
    "double": "giường đôi",
    "queen": "giường Queen",
    "king": "giường King",
    "bunk": "giường tầng",
    "sofa_bed": "sofa giường",
    "extra_bed": "giường phụ",
}

CANONICAL_BED_ADVISORY_SLEEP: Dict[str, int] = {
    "single": 1,
    "double": 2,
    "queen": 2,
    "king": 2,
    "bunk": 2,
    "sofa_bed": 1,
    "extra_bed": 1,
}

CANONICAL_BED_FILTER_TOKENS: Tuple[str, ...] = (
    "double",
    "twin",
    "king",
    "queen",
    "single",
    "bunk",
    "sofa_bed",
    "family",
    "multi_bed",
    "connecting",
    "extra_bed",
    "large_group",
)

BED_FILTER_LABELS_VI: Dict[str, str] = {
    "double": "Giường đôi",
    "twin": "Hai giường đơn",
    "king": "Giường King",
    "queen": "Giường Queen",
    "single": "Giường đơn",
    "bunk": "Giường tầng",
    "sofa_bed": "Sofa giường",
    "family": "Phòng gia đình",
    "multi_bed": "Phòng nhiều giường",
    "connecting": "Phòng thông nhau",
    "extra_bed": "Có giường phụ",
    "large_group": "Nhóm đông khách",
}

_BED_FILTER_ALIASES: Dict[str, str] = {
    "double": "double",
    "double bed": "double",
    "giuong doi": "double",
    "giuong lon": "double",
    "giuong doi lon": "double",
    "twin": "twin",
    "twin beds": "twin",
    "2 single": "twin",
    "two single": "twin",
    "2 giuong don": "twin",
    "hai giuong don": "twin",
    "tach giuong": "twin",
    "giuong rieng": "twin",
    "separate beds": "twin",
    "separate bed": "twin",
    "king": "king",
    "king bed": "king",
    "giuong king": "king",
    "queen": "queen",
    "queen bed": "queen",
    "giuong queen": "queen",
    "single": "single",
    "single bed": "single",
    "giuong don": "single",
    "1 giuong don": "single",
    "bunk": "bunk",
    "bunk bed": "bunk",
    "giuong tang": "bunk",
    "sofa bed": "sofa_bed",
    "sofa_bed": "sofa_bed",
    "sofa giuong": "sofa_bed",
    "giuong sofa": "sofa_bed",
    "family": "family",
    "family room": "family",
    "family suite": "family",
    "phong gia dinh": "family",
    "gia dinh": "family",
    "multi bed": "multi_bed",
    "multi_bed": "multi_bed",
    "nhieu giuong": "multi_bed",
    "phong nhieu giuong": "multi_bed",
    "connecting": "connecting",
    "connecting room": "connecting",
    "phong thong nhau": "connecting",
    "thong nhau": "connecting",
    "extra bed": "extra_bed",
    "extra_bed": "extra_bed",
    "giuong phu": "extra_bed",
    "co giuong phu": "extra_bed",
    "rollaway": "extra_bed",
    "large group": "large_group",
    "large_group": "large_group",
    "nhom dong": "large_group",
    "nhom dong khach": "large_group",
    "phu hop nhom dong": "large_group",
}

_FAMILY_STANDARD_TIERS: Set[str] = {
    "family room",
    "family suite",
    "quadruple",
    "villa",
    "apartment",
}

_GENERIC_CITY_ALIASES_SKIP_IN_FREE_TEXT: Set[str] = {
    "binh duong",
    "tp ho chi minh",
    "ho chi minh",
    "hcm",
    "sai gon",
    "ha noi",
    "hanoi",
    "da nang",
    "danang",
    "da lat",
    "dalat",
    "vung tau",
    "vungtau",
    "thuan an",
    "di an",
    "xuyen moc",
    "nha trang",
    "phu quoc",
    "hue",
    "hoi an",
}

_LANDMARK_PREFIX_RE = re.compile(
    r"^(?:khach san|resort|homestay|biet thu|villa|can ho|hostel|phong|cho nghi|luu tru)?\s*"
    r"(?:o\s+)?(?:gan khu vuc|khu vuc|gan|quanh|canh|sat|ngay|near|close to|around)\s+",
    flags=re.IGNORECASE,
)


def _norm(text: Any) -> str:
    if text is None:
        return ""
    s = unicodedata.normalize("NFD", str(text).strip().lower())
    s = "".join(ch for ch in s if unicodedata.category(ch) != "Mn")
    s = s.replace("đ", "d")
    return " ".join(s.replace("_", " ").replace("-", " ").split())


def _to_int(val: Any) -> Optional[int]:
    if val is None or isinstance(val, bool):
        return None
    try:
        return int(float(val))
    except (TypeError, ValueError):
        return None


def _to_float(val: Any) -> Optional[float]:
    if val is None or isinstance(val, bool):
        return None
    try:
        f = float(val)
        if math.isnan(f) or math.isinf(f):
            return None
        return f
    except (TypeError, ValueError):
        return None


def normalize_bed_tokens(raw_tokens: Any) -> Tuple[List[str], List[str]]:
    """
    Chuẩn hóa danh sách bộ lọc giường/loại phòng về tập mã chuẩn BC176.
    Trả về `(valid_tokens_ordered_unique, unknown_tokens)`.
    """
    if raw_tokens is None:
        return [], []
    if isinstance(raw_tokens, str):
        parts: Iterable[Any] = [p.strip() for p in re.split(r"[,;|]+", raw_tokens) if p.strip()]
    elif isinstance(raw_tokens, (list, tuple, set)):
        parts = raw_tokens
    else:
        return [], [str(raw_tokens)]

    valid: List[str] = []
    unknown: List[str] = []
    seen: Set[str] = set()
    for item in parts:
        if item is None or isinstance(item, bool):
            continue
        raw_s = str(item).strip()
        if not raw_s:
            continue
        raw_lower = raw_s.lower().strip()
        norm_s = _norm(raw_s)
        tok = _BED_FILTER_ALIASES.get(raw_lower) or _BED_FILTER_ALIASES.get(norm_s)
        if tok:
            if tok not in seen:
                seen.add(tok)
                valid.append(tok)
        else:
            unknown.append(raw_s)
    return valid, unknown


def normalize_bed_mode(raw_mode: Any, has_bed_tokens: bool) -> Optional[str]:
    """Chuẩn hóa chế độ lọc giường: `'required'` | `'preferred'` | `None`."""
    if raw_mode is None or str(raw_mode).strip() == "":
        return "required" if has_bed_tokens else None
    m = _norm(raw_mode)
    if m in ("required", "bat buoc", "hard", "strict", "must"):
        return "required"
    if m in ("preferred", "uu tien", "soft", "prefer", "boost"):
        return "preferred"
    return "required" if has_bed_tokens else None


def compute_room_capacity(room_row: Dict[str, Any]) -> Dict[str, Any]:
    """
    Tính sức chứa phòng an toàn, nhất quán 100% giữa Search / AI / Checkout (fix AI-03):
    - `So_Tre_Em_Toi_Da IS NULL` TUYỆT ĐỐI KHÔNG được coi là vô hạn -> chuẩn hóa an toàn về `0`.
    - Tôn trọng tường minh `Tong_Suc_Chua_Toi_Da` nếu có; nếu NULL thì bằng `max_adults + eff_max_children`.
    """
    max_adults = _to_int(room_row.get("So_Nguoi_Lon_Toi_Da"))
    raw_max_children = _to_int(room_row.get("So_Tre_Em_Toi_Da"))
    max_children_verified = raw_max_children is not None and raw_max_children >= 0
    eff_max_children = raw_max_children if max_children_verified else 0

    raw_total_cap = _to_int(room_row.get("Tong_Suc_Chua_Toi_Da"))
    if max_adults is None or max_adults <= 0:
        return {
            "valid": False,
            "max_adults": max_adults,
            "raw_max_children": raw_max_children,
            "eff_max_children": eff_max_children,
            "max_children_verified": max_children_verified,
            "eff_total_cap": 0,
        }

    if raw_max_children is not None and raw_max_children < 0:
        return {
            "valid": False,
            "max_adults": max_adults,
            "raw_max_children": raw_max_children,
            "eff_max_children": 0,
            "max_children_verified": False,
            "eff_total_cap": 0,
        }

    if raw_total_cap is not None and raw_total_cap > 0:
        eff_total_cap = raw_total_cap
    else:
        eff_total_cap = max_adults + eff_max_children

    return {
        "valid": True,
        "max_adults": max_adults,
        "raw_max_children": raw_max_children,
        "eff_max_children": eff_max_children,
        "max_children_verified": max_children_verified,
        "eff_total_cap": eff_total_cap,
    }


def _extract_room_capacity_bounds(
    room: Dict[str, Any],
) -> Tuple[Optional[int], Optional[int], Optional[int]]:
    """
    Chuẩn hóa thông số sức chứa theo hợp đồng 4 trạng thái BC178
    (đồng bộ 100% với PHP `boClassifyRoomCapacityFit`):
    - `max_adults`:   int > 0 nếu `So_Nguoi_Lon_Toi_Da` IS NOT NULL và > 0, ngược lại `None`.
    - `max_children`: int >= 0 nếu `So_Tre_Em_Toi_Da` IS NOT NULL và >= 0, ngược lại `None`.
    - `max_total`:    int > 0 nếu `Tong_Suc_Chua_Toi_Da` IS NOT NULL và > 0, ngược lại `None`.
    """
    if not isinstance(room, dict):
        return None, None, None
    raw_a = (
        _to_int(room["So_Nguoi_Lon_Toi_Da"])
        if "So_Nguoi_Lon_Toi_Da" in room
        else _to_int(room.get("max_adults"))
    )
    raw_c = (
        _to_int(room["So_Tre_Em_Toi_Da"])
        if "So_Tre_Em_Toi_Da" in room
        else _to_int(room.get("max_children"))
    )
    raw_t = (
        _to_int(room["Tong_Suc_Chua_Toi_Da"])
        if "Tong_Suc_Chua_Toi_Da" in room
        else _to_int(room.get("max_total"))
    )
    max_adults = raw_a if (raw_a is not None and raw_a > 0) else None
    max_children = raw_c if (raw_c is not None and raw_c >= 0) else None
    max_total = raw_t if (raw_t is not None and raw_t > 0) else None
    return max_adults, max_children, max_total


def _build_capacity_fit_payload(
    state: str,
    max_adults: Optional[int],
    max_children: Optional[int],
    effective_children: int,
    max_total: Optional[int],
    effective_total: Optional[int],
    reason_code: str,
    min_rooms_verified: Optional[int] = None,
    min_rooms_conditional: Optional[int] = None,
    extra: Optional[Dict[str, Any]] = None,
) -> Dict[str, Any]:
    meta = CAPACITY_FIT_META[state]
    out: Dict[str, Any] = {
        "capacity_fit_state": state,
        "state": state,
        "rank_priority": int(meta["rank_priority"]),
        "is_verified_fit": (state == CAPACITY_VERIFIED_FIT),
        "is_conditional_fit": (state == CAPACITY_CONDITIONAL_FIT),
        "is_unknown_capacity": (state == CAPACITY_UNKNOWN_CAPACITY),
        "is_not_fit": (state == CAPACITY_NOT_FIT),
        "allow_instant_booking": bool(meta["allow_instant_booking"]),
        "requires_adult_limit_confirmation": bool(meta["requires_adult_limit_confirmation"]),
        "max_adults": max_adults,
        "max_children": max_children,
        "effective_children": int(effective_children),
        "max_total": max_total,
        "effective_total": effective_total,
        "min_rooms_verified": min_rooms_verified,
        "min_rooms_conditional": min_rooms_conditional,
        "reason_code": reason_code,
        "capacity_fit_badge_vi": str(meta["capacity_fit_badge_vi"]),
        "badge_vi": str(meta["capacity_fit_badge_vi"]),
        "badge_tone": str(meta["badge_tone"]),
    }
    if extra:
        out.update(extra)
    return out


def classify_room_capacity_fit(
    room: Dict[str, Any],
    adults: int,
    children: int = 0,
    rooms: int = 1,
) -> Dict[str, Any]:
    """
    Phân loại sức chứa 4 trạng thái chuẩn BC178 (đồng bộ 100% với PHP `boClassifyRoomCapacityFit`):
    1. `VERIFIED_FIT`: `max_adults IS NOT NULL` và đủ `(adults, children, adults+children)` qua `rooms` phòng
       với `effective_children = COALESCE(max_children, 0)` và `effective_total = COALESCE(max_total, max_adults + effective_children)`.
    2. `CONDITIONAL_FIT`: `max_adults IS NULL AND max_total IS NOT NULL` và đủ tổng sức chứa `max_total`
       (cùng `max_children IS NULL OR max_children >= children`). Tuyệt đối KHÔNG tự thăng hạng thành `VERIFIED_FIT`.
    3. `UNKNOWN_CAPACITY`: `max_adults IS NULL AND max_total IS NULL`. Không bao giờ gán mặc định 1 hay 2 người lớn.
    4. `NOT_FIT`: mọi trường hợp còn lại (vượt giới hạn người lớn, trẻ em hoặc tổng sức chứa).
    """
    a_parsed = _to_int(adults)
    c_parsed = _to_int(children)
    r_parsed = _to_int(rooms)
    req_a = max(1, a_parsed if a_parsed is not None else 1)
    req_c = max(0, c_parsed if c_parsed is not None else 0)
    req_r = max(1, r_parsed if r_parsed is not None else 1)
    req_t = req_a + req_c

    max_adults, max_children, max_total = _extract_room_capacity_bounds(room)

    # Trạng thái 3: Cả giới hạn người lớn và tổng sức chứa đều NULL -> UNKNOWN_CAPACITY
    if max_adults is None and max_total is None:
        eff_c = max_children if max_children is not None else 0
        return _build_capacity_fit_payload(
            state=CAPACITY_UNKNOWN_CAPACITY,
            max_adults=None,
            max_children=max_children,
            effective_children=eff_c,
            max_total=None,
            effective_total=None,
            reason_code="unknown_both_null",
            min_rooms_verified=None,
            min_rooms_conditional=None,
        )

    # Nhánh có So_Nguoi_Lon_Toi_Da tường minh -> chỉ có thể là VERIFIED_FIT hoặc NOT_FIT
    if max_adults is not None:
        eff_c = max_children if max_children is not None else 0
        eff_t = max_total if max_total is not None else (max_adults + eff_c)
        per_room_a = min(max_adults, eff_t)
        per_room_c = min(eff_c, eff_t)
        per_room_t = eff_t

        min_rooms_v: Optional[int] = None
        if req_c == 0 or per_room_c > 0:
            r_a = math.ceil(req_a / float(max(1, per_room_a)))
            r_c = math.ceil(req_c / float(max(1, per_room_c))) if req_c > 0 else 1
            r_t = math.ceil(req_t / float(max(1, per_room_t)))
            min_rooms_v = max(1, r_a, r_c, r_t)

        if (
            per_room_a * req_r >= req_a
            and per_room_c * req_r >= req_c
            and per_room_t * req_r >= req_t
        ):
            return _build_capacity_fit_payload(
                state=CAPACITY_VERIFIED_FIT,
                max_adults=max_adults,
                max_children=max_children,
                effective_children=eff_c,
                max_total=max_total,
                effective_total=eff_t,
                reason_code="verified_fit",
                min_rooms_verified=min_rooms_v,
                min_rooms_conditional=None,
            )
        if max_adults * req_r < req_a:
            reason = "adult_limit_exceeded"
        elif eff_c * req_r < req_c:
            reason = "child_limit_exceeded"
        else:
            reason = "total_limit_exceeded"
        return _build_capacity_fit_payload(
            state=CAPACITY_NOT_FIT,
            max_adults=max_adults,
            max_children=max_children,
            effective_children=eff_c,
            max_total=max_total,
            effective_total=eff_t,
            reason_code=reason,
            min_rooms_verified=min_rooms_v,
            min_rooms_conditional=None,
        )

    # Nhánh max_adults IS NULL AND max_total IS NOT NULL -> CONDITIONAL_FIT hoặc NOT_FIT
    assert max_total is not None
    eff_c = max_children if max_children is not None else 0
    eff_t = max_total
    child_ok = (max_children is None) or (min(max_children, max_total) * req_r >= req_c)

    min_rooms_c: Optional[int] = None
    if req_c == 0 or max_children is None or max_children > 0:
        r_t = math.ceil(req_t / float(max(1, max_total)))
        r_c = (
            math.ceil(req_c / float(max(1, min(max_children, max_total))))
            if (req_c > 0 and max_children is not None)
            else 1
        )
        min_rooms_c = max(1, r_t, r_c)

    if max_total * req_r >= req_t and child_ok:
        return _build_capacity_fit_payload(
            state=CAPACITY_CONDITIONAL_FIT,
            max_adults=None,
            max_children=max_children,
            effective_children=eff_c,
            max_total=max_total,
            effective_total=eff_t,
            reason_code="conditional_total_only",
            min_rooms_verified=None,
            min_rooms_conditional=min_rooms_c,
        )
    reason = "total_limit_exceeded" if (max_total * req_r < req_t) else "child_limit_exceeded"
    return _build_capacity_fit_payload(
        state=CAPACITY_NOT_FIT,
        max_adults=None,
        max_children=max_children,
        effective_children=eff_c,
        max_total=max_total,
        effective_total=eff_t,
        reason_code=reason,
        min_rooms_verified=None,
        min_rooms_conditional=min_rooms_c,
    )


def classify_combo_capacity_fit(
    combo_rooms: Sequence[Any],
    adults: int,
    children: int = 0,
) -> Dict[str, Any]:
    """
    Phân loại sức chứa 4 trạng thái cho tổ hợp nhiều phòng (`combo_rooms`) theo đúng
    4 quy tắc bảo thủ BC178 (đồng bộ 100% với PHP `boClassifyComboCapacityFit`):
    - Chấp nhận phần tử dạng `{'room': dict, 'qty': int}`, `(dict, int)` hoặc `dict` phòng trực tiếp.
    - Bất kỳ phòng thành viên nào có `max_adults IS NULL AND max_total IS NULL` -> `UNKNOWN_CAPACITY`
      (không bao giờ thăng hạng thành `VERIFIED_FIT` hoặc `CONDITIONAL_FIT`).
    - Mọi phòng đều có `max_adults IS NOT NULL` và phân bổ được `(adults, children)` -> `VERIFIED_FIT`.
    - Không có phòng `UNKNOWN_CAPACITY`, có ít nhất 1 phòng `max_adults IS NULL AND max_total IS NOT NULL`
      và phân bổ được `(adults, children)` -> `CONDITIONAL_FIT` (không bao giờ `VERIFIED_FIT`).
    - Ngược lại -> `NOT_FIT`.
    """
    a_parsed = _to_int(adults)
    c_parsed = _to_int(children)
    req_a = max(1, a_parsed if a_parsed is not None else 1)
    req_c = max(0, c_parsed if c_parsed is not None else 0)
    req_t = req_a + req_c

    normalized_items: List[Tuple[Dict[str, Any], int]] = []
    for entry in (combo_rooms or []):
        if isinstance(entry, (tuple, list)) and len(entry) == 2 and isinstance(entry[0], dict):
            q_val = _to_int(entry[1]) or 0
            if q_val > 0:
                normalized_items.append((entry[0], q_val))
        elif isinstance(entry, dict) and isinstance(entry.get("room"), dict):
            q_val = _to_int(entry.get("qty", 1))
            q_int = q_val if q_val is not None else 1
            if q_int > 0:
                normalized_items.append((entry["room"], q_int))
        elif isinstance(entry, dict):
            q_val = _to_int(entry.get("qty", 1)) if "qty" in entry else 1
            q_int = q_val if q_val is not None else 1
            if q_int > 0:
                normalized_items.append((entry, q_int))

    if not normalized_items:
        return _build_capacity_fit_payload(
            state=CAPACITY_NOT_FIT,
            max_adults=0,
            max_children=0,
            effective_children=0,
            max_total=0,
            effective_total=0,
            reason_code="empty_combo",
            extra={"per_room_states": [], "allocation_plan": []},
        )

    per_room_states: List[Dict[str, Any]] = []
    any_unknown = False
    any_conditional = False
    all_have_explicit_children = True
    all_have_explicit_total = True
    sum_max_adults = 0
    sum_max_children = 0
    sum_eff_children = 0
    sum_max_total = 0
    sum_eff_total = 0
    slots: List[Dict[str, Any]] = []

    for room_row, qty in normalized_items:
        max_a, max_c, max_t = _extract_room_capacity_bounds(room_row)
        rt_id = _to_int(room_row.get("Ma_Loai_Phong") or room_row.get("_ma_loai_phong") or room_row.get("room_type_id")) or 0
        rt_name = str(room_row.get("Ten_Loai_Phong") or room_row.get("room_type_name") or "")

        if max_a is None and max_t is None:
            any_unknown = True
            room_kind = CAPACITY_UNKNOWN_CAPACITY
            eff_c = max_c if max_c is not None else 0
            eff_t = None
            if max_c is None:
                all_have_explicit_children = False
            else:
                sum_max_children += max_c * qty
            all_have_explicit_total = False
            sum_eff_children += eff_c * qty
        elif max_a is not None:
            room_kind = CAPACITY_VERIFIED_FIT
            eff_c = max_c if max_c is not None else 0
            eff_t = max_t if max_t is not None else (max_a + eff_c)
            sum_max_adults += max_a * qty
            if max_c is None:
                all_have_explicit_children = False
            else:
                sum_max_children += max_c * qty
            if max_t is None:
                all_have_explicit_total = False
            else:
                sum_max_total += max_t * qty
            sum_eff_children += eff_c * qty
            sum_eff_total += eff_t * qty
            for _ in range(qty):
                slots.append({
                    "room_type_id": rt_id,
                    "room_type_name": rt_name,
                    "max_adults": max_a,
                    "eff_max_children": eff_c,
                    "eff_total_cap": eff_t,
                })
        else:
            assert max_t is not None
            any_conditional = True
            room_kind = CAPACITY_CONDITIONAL_FIT
            eff_c = max_c if max_c is not None else 0
            eff_t = max_t
            if max_c is None:
                all_have_explicit_children = False
            else:
                sum_max_children += max_c * qty
            sum_max_total += max_t * qty
            sum_eff_children += eff_c * qty
            sum_eff_total += eff_t * qty
            slot_c_bound = max_c if max_c is not None else max_t
            for _ in range(qty):
                slots.append({
                    "room_type_id": rt_id,
                    "room_type_name": rt_name,
                    "max_adults": max_t,
                    "eff_max_children": slot_c_bound,
                    "eff_total_cap": max_t,
                })

        per_room_states.append({
            "room_type_id": rt_id,
            "room_type_name": rt_name,
            "qty": qty,
            "room_capacity_tier": room_kind,
            "max_adults": max_a,
            "max_children": max_c,
            "max_total": max_t,
        })

    agg_max_a = sum_max_adults if (not any_unknown and not any_conditional) else None
    agg_max_c = sum_max_children if all_have_explicit_children else None
    agg_max_t = sum_max_total if all_have_explicit_total else None
    agg_eff_t = None if any_unknown else sum_eff_total

    if any_unknown:
        if all_have_explicit_children and sum_max_children < req_c:
            return _build_capacity_fit_payload(
                state=CAPACITY_NOT_FIT,
                max_adults=None,
                max_children=agg_max_c,
                effective_children=sum_eff_children,
                max_total=None,
                effective_total=None,
                reason_code="child_limit_exceeded",
                extra={"per_room_states": per_room_states, "allocation_plan": []},
            )
        return _build_capacity_fit_payload(
            state=CAPACITY_UNKNOWN_CAPACITY,
            max_adults=None,
            max_children=agg_max_c,
            effective_children=sum_eff_children,
            max_total=None,
            effective_total=None,
            reason_code="unknown_member_room",
            extra={"per_room_states": per_room_states, "allocation_plan": []},
        )

    # Thuật toán gán nguyên lồi từng đoạn (100% đồng bộ PHP boClassifyComboCapacityFit):
    # Với mỗi phòng i có (A_i, C_i, T_i) chuẩn hóa A_i <= T_i, C_i <= T_i:
    # F_i = min(A_i, T_i - C_i) là số chỗ người lớn không làm giảm chỗ trẻ em.
    norm_slots: List[Dict[str, Any]] = []
    sum_cap_a = 0
    sum_cap_c = 0
    sum_cap_t = 0
    sum_free_a = 0
    for idx_s, s in enumerate(slots, start=1):
        cap_t = int(s["eff_total_cap"])
        cap_a = min(int(s["max_adults"]), cap_t)
        cap_c = min(int(s["eff_max_children"]), cap_t)
        free_a = max(0, min(cap_a, cap_t - cap_c))
        shared_a = max(0, cap_a - free_a)
        norm_slots.append({
            "slot_no": idx_s,
            "room_type_id": s["room_type_id"],
            "room_type_name": s["room_type_name"],
            "cap_a": cap_a,
            "cap_c": cap_c,
            "cap_t": cap_t,
            "free_a": free_a,
            "shared_a": shared_a,
            "alloc_a": 0,
            "alloc_c": 0,
        })
        sum_cap_a += cap_a
        sum_cap_c += cap_c
        sum_cap_t += cap_t
        sum_free_a += free_a

    max_children_given_adults = sum_cap_c - max(0, req_a - sum_free_a)
    feasible = (
        sum_cap_a >= req_a
        and sum_cap_c >= req_c
        and sum_cap_t >= req_t
        and max_children_given_adults >= req_c
    )

    if feasible:
        rem_a = req_a
        for ns in norm_slots:
            if rem_a <= 0:
                break
            take = min(ns["free_a"], rem_a)
            ns["alloc_a"] += take
            rem_a -= take
        for ns in norm_slots:
            if rem_a <= 0:
                break
            take = min(ns["shared_a"], rem_a)
            ns["alloc_a"] += take
            rem_a -= take
        rem_c = req_c
        for ns in norm_slots:
            if rem_c <= 0:
                break
            rem_cap_c = min(ns["cap_c"], ns["cap_t"] - ns["alloc_a"])
            take = min(max(0, rem_cap_c), rem_c)
            ns["alloc_c"] += take
            rem_c -= take

        alloc_plan = [
            {
                "slot_no": ns["slot_no"],
                "room_type_id": ns["room_type_id"],
                "room_type_name": ns["room_type_name"],
                "adults": ns["alloc_a"],
                "children": ns["alloc_c"],
                "total": ns["alloc_a"] + ns["alloc_c"],
            }
            for ns in norm_slots
        ]
        if any_conditional:
            return _build_capacity_fit_payload(
                state=CAPACITY_CONDITIONAL_FIT,
                max_adults=None,
                max_children=agg_max_c,
                effective_children=sum_eff_children,
                max_total=agg_max_t,
                effective_total=agg_eff_t,
                reason_code="conditional_combo_total_only",
                extra={"per_room_states": per_room_states, "allocation_plan": alloc_plan},
            )
        return _build_capacity_fit_payload(
            state=CAPACITY_VERIFIED_FIT,
            max_adults=agg_max_a,
            max_children=agg_max_c,
            effective_children=sum_eff_children,
            max_total=agg_max_t,
            effective_total=agg_eff_t,
            reason_code="verified_combo_fit",
            extra={"per_room_states": per_room_states, "allocation_plan": alloc_plan},
        )

    if sum_cap_a < req_a:
        reason = "adult_limit_exceeded"
    elif sum_cap_c < req_c:
        reason = "child_limit_exceeded"
    else:
        reason = "total_limit_exceeded"

    return _build_capacity_fit_payload(
        state=CAPACITY_NOT_FIT,
        max_adults=agg_max_a,
        max_children=agg_max_c,
        effective_children=sum_eff_children,
        max_total=agg_max_t,
        effective_total=agg_eff_t,
        reason_code=reason,
        extra={"per_room_states": per_room_states, "allocation_plan": []},
    )


def _parse_single_bed_segment(segment: str) -> List[Dict[str, Any]]:
    """Phân tích fallback một vế mô tả `Loai_Giuong` (dùng cho fixture không có `loai_phong_giuong`)."""
    seg_norm = _norm(segment)
    if not seg_norm:
        return []
    parts = [p.strip() for p in re.split(r"\s*(?:\+|,|&|\bva\b|\band\b)\s*", seg_norm) if p.strip()]
    beds: List[Dict[str, Any]] = []
    patterns = [
        ("sofa_bed", r"(?:sofa\s*giuong|giuong\s*sofa|sofa\s*bed)"),
        ("extra_bed", r"(?:giuong\s*phu|extra\s*bed|rollaway)"),
        ("bunk", r"(?:giuong\s*tang|bunk(?:\s*bed)?)"),
        ("king", r"(?:giuong\s*king|king(?:\s*bed)?)"),
        ("queen", r"(?:giuong\s*queen|queen(?:\s*bed)?)"),
        ("single", r"(?:giuong\s*don|single(?:\s*bed)?|twin(?:\s*bed)?)"),
        ("double", r"(?:giuong\s*doi(?:\s*lon)?|giuong\s*lon|double(?:\s*bed)?)"),
    ]
    for p in parts:
        qty_m = re.search(r"\b(\d+)\b", p)
        qty = int(qty_m.group(1)) if qty_m else (2 if "twin" in p or "hai " in p else 1)
        qty = max(1, min(20, qty))
        matched_code = None
        for code, pat in patterns:
            if re.search(pat, p):
                matched_code = code
                break
        if matched_code:
            beds.append({
                "bed_code": matched_code,
                "bed_name_vi": CANONICAL_BED_NAMES_VI[matched_code],
                "qty": qty,
                "bedroom_zone": "",
                "note": None,
            })
    return beds


def _format_bed_group_summary_vi(beds: List[Dict[str, Any]]) -> str:
    if not beds:
        return ""
    # Hợp nhất theo mã giường giữ thứ tự xuất hiện để hiển thị gọn đẹp
    agg: Dict[str, int] = {}
    order: List[str] = []
    for b in beds:
        code = str(b.get("bed_code") or "")
        qty = max(1, int(b.get("qty") or 1))
        if not code:
            continue
        if code not in agg:
            agg[code] = 0
            order.append(code)
        agg[code] += qty
    parts = [
        f"{agg[c]} {CANONICAL_BED_NAMES_VI.get(c, c)}"
        for c in order
    ]
    return " + ".join(parts)


def _extract_group_tags(
    counts_by_code: Dict[str, int],
    hang_chuan_norm: str,
    raw_bed_norm: str,
) -> Set[str]:
    tags: Set[str] = set()
    total_beds = sum(counts_by_code.values())
    if counts_by_code.get("double", 0) >= 1 or counts_by_code.get("queen", 0) >= 1 or counts_by_code.get("king", 0) >= 1:
        tags.add("double")
    if counts_by_code.get("king", 0) >= 1:
        tags.add("king")
    if counts_by_code.get("queen", 0) >= 1:
        tags.add("queen")
    if counts_by_code.get("single", 0) >= 1:
        tags.add("single")
    if counts_by_code.get("single", 0) >= 2 or hang_chuan_norm == "twin" or "2 giuong don" in raw_bed_norm or "twin" in raw_bed_norm:
        # Chỉ gắn 'twin' khi nhóm này có >= 2 giường đơn (hoặc fallback không có bảng giường)
        if counts_by_code.get("single", 0) >= 2 or (not counts_by_code and (hang_chuan_norm == "twin" or "2 giuong don" in raw_bed_norm)):
            tags.add("twin")
    if counts_by_code.get("bunk", 0) >= 1:
        tags.add("bunk")
    if counts_by_code.get("sofa_bed", 0) >= 1:
        tags.add("sofa_bed")
    if counts_by_code.get("extra_bed", 0) >= 1:
        tags.add("extra_bed")
    if total_beds >= 2:
        tags.add("multi_bed")
    return tags


def build_room_bed_profile(
    room_row: Dict[str, Any],
    bed_rows: Optional[List[Dict[str, Any]]] = None,
    bed_catalog_by_id: Optional[Dict[int, Dict[str, Any]]] = None,
) -> Dict[str, Any]:
    """
    Xây dựng hồ sơ giường có cấu trúc cho 1 `LOAI_PHONG` từ `loai_phong_giuong` + `loai_giuong_chuan`
    (hỗ trợ đầy đủ `Nhom_Cau_Hinh >= 2` cho phòng linh hoạt như `1 Giường đôi hoặc 2 Giường đơn`).
    Tự động fallback phân tích `Loai_Giuong` khi chạy với fixture kiểm thử không có bảng `loai_phong_giuong`.
    """
    bed_catalog_by_id = bed_catalog_by_id or {}
    raw_bed_text = str(room_row.get("Loai_Giuong") or "").strip()
    raw_bed_norm = _norm(raw_bed_text)
    hang_chuan = str(room_row.get("Hang_Phong_Chuan") or "").strip()
    hang_chuan_norm = _norm(hang_chuan)
    room_name_norm = _norm(room_row.get("Ten_Loai_Phong") or "")
    cap = compute_room_capacity(room_row)
    max_adults = cap["max_adults"] or 0
    eff_max_children = cap["eff_max_children"]
    eff_total_cap = cap["eff_total_cap"]

    grouped: Dict[int, List[Dict[str, Any]]] = {}
    has_db_rows = bool(bed_rows)
    if bed_rows:
        for br in bed_rows:
            gid = max(1, _to_int(br.get("Nhom_Cau_Hinh")) or 1)
            qty = max(1, _to_int(br.get("So_Luong_Giuong")) or 1)
            code = str(br.get("Ma_Code") or "").strip().lower()
            name_vi = str(br.get("Ten_Tieng_Viet") or "").strip()
            if not code:
                lg_id = _to_int(br.get("Ma_Loai_Giuong"))
                if lg_id is not None and lg_id in bed_catalog_by_id:
                    code = str(bed_catalog_by_id[lg_id].get("Ma_Code") or "").strip().lower()
                    name_vi = name_vi or str(bed_catalog_by_id[lg_id].get("Ten_Tieng_Viet") or "").strip()
            if not code:
                continue
            grouped.setdefault(gid, []).append({
                "bed_code": code,
                "bed_name_vi": CANONICAL_BED_NAMES_VI.get(code, name_vi.lower() if name_vi else code),
                "qty": qty,
                "bedroom_zone": str(br.get("Vi_Tri_Phong_Ngu") or "").strip(),
                "note": str(br.get("Ghi_Chu") or "").strip() or None,
            })
    elif raw_bed_text:
        alt_segments = [s.strip() for s in re.split(r"\s*(?:\bhoặc\b|\bhoac\b|\bor\b|/)\s*", raw_bed_text, flags=re.IGNORECASE) if s.strip()]
        for idx, seg in enumerate(alt_segments, start=1):
            parsed = _parse_single_bed_segment(seg)
            if parsed:
                grouped[idx] = parsed

    option_groups: List[Dict[str, Any]] = []
    all_tags: Set[str] = set()
    primary_tags: Set[str] = set()
    max_physical_beds = 0
    max_single_beds = 0
    max_separate_surfaces = 0

    for gid in sorted(grouped.keys()):
        beds = grouped[gid]
        counts: Dict[str, int] = {}
        for b in beds:
            counts[b["bed_code"]] = counts.get(b["bed_code"], 0) + int(b["qty"])
        tot_beds = sum(counts.values())
        sep_surfaces = sum(
            (int(q) * 2 if code == "bunk" else int(q))
            for code, q in counts.items()
        )
        g_tags = _extract_group_tags(counts, hang_chuan_norm if gid == 1 else "", raw_bed_norm if not has_db_rows else "")
        summary = _format_bed_group_summary_vi(beds)
        option_groups.append({
            "group_id": gid,
            "beds": beds,
            "counts_by_code": counts,
            "total_beds": tot_beds,
            "separate_sleep_surfaces": sep_surfaces,
            "summary_vi": summary,
            "tags": sorted(g_tags),
        })
        all_tags.update(g_tags)
        if gid == 1:
            primary_tags.update(g_tags)
        max_physical_beds = max(max_physical_beds, tot_beds)
        max_single_beds = max(max_single_beds, counts.get("single", 0))
        max_separate_surfaces = max(max_separate_surfaces, sep_surfaces)

    # Thuộc tính cấp phòng (family, connecting, extra_bed, large_group)
    is_family = (
        hang_chuan_norm in _FAMILY_STANDARD_TIERS
        or "family" in room_name_norm
        or "gia dinh" in room_name_norm
        or max_adults >= 4
        or (max_adults >= 2 and eff_max_children >= 2 and max_physical_beds >= 2)
    )
    if is_family:
        all_tags.add("family")
        primary_tags.add("family")

    is_connecting = (
        bool(_to_int(room_row.get("Co_Phong_Thong_Nhau")) or 0)
        or hang_chuan_norm == "connecting room"
        or "connecting" in room_name_norm
        or "thong nhau" in room_name_norm
    )
    if is_connecting:
        all_tags.add("connecting")
        primary_tags.add("connecting")

    extra_bed_allowed = bool(_to_int(room_row.get("Cho_Phep_Giuong_Phu")) or 0) or ("extra_bed" in all_tags)
    if extra_bed_allowed:
        all_tags.add("extra_bed")
        primary_tags.add("extra_bed")

    if eff_total_cap >= 5:
        all_tags.add("large_group")
        primary_tags.add("large_group")

    if option_groups:
        bed_summary_vi = " hoặc ".join(g["summary_vi"] for g in option_groups if g["summary_vi"])
    else:
        bed_summary_vi = raw_bed_text

    is_flexible = bool(len(option_groups) >= 2 or (_to_int(room_row.get("Cau_Hinh_Giuong_Linh_Hoat")) or 0) == 1)
    primary_beds = option_groups[0]["beds"] if option_groups else []

    return {
        "has_structured_db_beds": has_db_rows,
        "option_groups": option_groups,
        "primary_beds": primary_beds,
        "is_flexible": is_flexible,
        "bed_summary_vi": bed_summary_vi,
        "raw_loai_giuong": raw_bed_text,
        "bed_tags": sorted(all_tags),
        "primary_bed_tags": sorted(primary_tags),
        "total_physical_beds": max_physical_beds,
        "single_beds_max": max_single_beds,
        "separate_sleep_surfaces": max_separate_surfaces,
        "extra_bed_allowed": extra_bed_allowed,
        "extra_bed_fee_vnd": _to_float(room_row.get("Phi_Giuong_Phu")),
        "is_connecting": is_connecting,
        "hang_phong_chuan": hang_chuan or None,
    }


def evaluate_single_room_bed_match(
    bed_profile: Dict[str, Any],
    requested_tags: Sequence[str],
) -> Tuple[bool, float]:
    """
    Đánh giá mức khớp giường cho 1 phòng đơn lẻ so với `requested_tags`.
    Trả về `(required_ok, bed_match_score [0.0..1.0])`.
    Ưu tiên nhẹ (trong khoảng [0.92..1.0]) cho phòng khớp ngay ở `Nhom_Cau_Hinh=1` so với phòng linh hoạt nhóm 2.
    """
    if not requested_tags:
        return True, 1.0
    tags_set = set(bed_profile.get("bed_tags") or [])
    primary_set = set(bed_profile.get("primary_bed_tags") or [])
    req_list = list(requested_tags)
    matched = [t for t in req_list if t in tags_set]
    required_ok = (len(matched) == len(req_list))
    if not matched:
        return False, 0.0
    base_ratio = len(matched) / float(len(req_list))
    primary_matched = sum(1 for t in matched if t in primary_set)
    primary_ratio = primary_matched / float(len(req_list))
    # Khớp đầy đủ ở cấu hình chính = 1.0; khớp nhờ cấu hình linh hoạt nhóm 2 = 0.92
    score = base_ratio * (0.92 + 0.08 * (primary_ratio / max(base_ratio, 1e-9)))
    return required_ok, round(min(1.0, max(0.0, score)), 4)


def evaluate_combo_bed_match(
    room_entries: Sequence[Tuple[Dict[str, Any], int]],
    requested_tags: Sequence[str],
    combo_total_capacity: int,
) -> Tuple[bool, float]:
    """
    Đánh giá mức khớp giường cho tổ hợp `K` phòng (`room_entries = [(room_dict, qty), ...]`).
    Quy tắc Section X:
    - `K == 1`: phòng đơn phải đáp ứng TẤT CẢ `requested_tags`.
    - `K >= 2`:
      * Nhãn cấp tổ hợp (`large_group`: tổng sức chứa >= 6 hoặc có phòng large_group; `multi_bed`: tổng số giường >= 2).
      * Với 1 nhãn cấp phòng (VD: `['twin']` hoặc `['double']`): MỌI phòng trong tổ hợp phải khớp nhãn đó!
      * Với >= 2 nhãn cấp phòng (VD: `['double', 'twin']`): MỌI nhãn yêu cầu phải được phủ bởi >= 1 phòng
        VÀ MỌI phòng trong tổ hợp phải khớp >= 1 nhãn yêu cầu!
    """
    if not requested_tags:
        return True, 1.0

    total_rooms = sum(int(q) for _, q in room_entries)
    if total_rooms <= 1 and len(room_entries) == 1:
        prof = room_entries[0][0].get("_bed_profile") or {}
        return evaluate_single_room_bed_match(prof, requested_tags)

    combo_level_tags = {"large_group", "multi_bed"}
    req_combo = [t for t in requested_tags if t in combo_level_tags]
    req_room = [t for t in requested_tags if t not in combo_level_tags]

    total_beds_combo = sum(
        int(q) * int((r.get("_bed_profile") or {}).get("total_physical_beds") or 0)
        for r, q in room_entries
    )
    combo_ok_cnt = 0
    for t in req_combo:
        if t == "large_group":
            if combo_total_capacity >= 6 or any("large_group" in (r.get("_bed_profile") or {}).get("bed_tags", []) for r, _ in room_entries):
                combo_ok_cnt += 1
        elif t == "multi_bed":
            if total_beds_combo >= 2:
                combo_ok_cnt += 1

    combo_part_ok = (combo_ok_cnt == len(req_combo))

    if not req_room:
        ratio = combo_ok_cnt / float(max(1, len(req_combo)))
        return combo_part_ok, round(ratio, 4)

    if len(req_room) == 1:
        target_tag = req_room[0]
        matched_rooms = 0
        primary_matched_rooms = 0
        for r, q in room_entries:
            prof = r.get("_bed_profile") or {}
            t_set = set(prof.get("bed_tags") or [])
            p_set = set(prof.get("primary_bed_tags") or [])
            if target_tag in t_set:
                matched_rooms += int(q)
                if target_tag in p_set:
                    primary_matched_rooms += int(q)
        room_part_ok = (matched_rooms == total_rooms)
        room_ratio = matched_rooms / float(max(1, total_rooms))
        prim_bonus = (primary_matched_rooms / float(max(1, total_rooms)))
        room_score = room_ratio * (0.92 + 0.08 * (prim_bonus / max(room_ratio, 1e-9))) if room_ratio > 0 else 0.0
    else:
        req_room_set = set(req_room)
        covered_tags: Set[str] = set()
        covered_primary: Set[str] = set()
        rooms_matching_any = 0
        rooms_matching_primary = 0
        for r, q in room_entries:
            prof = r.get("_bed_profile") or {}
            t_set = set(prof.get("bed_tags") or [])
            p_set = set(prof.get("primary_bed_tags") or [])
            inter = req_room_set & t_set
            if inter:
                covered_tags.update(inter)
                rooms_matching_any += int(q)
                p_inter = req_room_set & p_set
                if p_inter:
                    covered_primary.update(p_inter)
                    rooms_matching_primary += int(q)
        room_part_ok = (covered_tags == req_room_set) and (rooms_matching_any == total_rooms)
        cov_ratio = len(covered_tags) / float(len(req_room_set))
        rm_ratio = rooms_matching_any / float(max(1, total_rooms))
        prim_ratio = rooms_matching_primary / float(max(1, total_rooms))
        base_r = 0.6 * cov_ratio + 0.4 * rm_ratio
        room_score = base_r * (0.92 + 0.08 * min(1.0, prim_ratio / max(rm_ratio, 1e-9))) if base_r > 0 else 0.0

    total_reqs = len(requested_tags)
    combo_weight = len(req_combo) / float(total_reqs)
    room_weight = len(req_room) / float(total_reqs)
    final_score = combo_weight * (combo_ok_cnt / float(max(1, len(req_combo))) if req_combo else 1.0) + room_weight * room_score
    return (combo_part_ok and room_part_ok), round(min(1.0, max(0.0, final_score)), 4)


def assign_guests_to_combo(
    adults: int,
    children: int,
    room_slots: Sequence[Dict[str, Any]],
) -> Tuple[bool, List[Dict[str, Any]]]:
    """
    Phân bổ chính xác `(adults, children)` vào `K` phòng sao cho:
    1. `SUM(slot.adults) == adults` và `SUM(slot.children) == children`.
    2. Mọi phòng thỏa: `0 <= slot.adults <= max_adults`, `0 <= slot.children <= eff_max_children`,
       `slot.adults + slot.children <= eff_total_cap`.
    3. Không bao giờ tạo phòng chỉ có trẻ em (`slot.children > 0 => slot.adults >= 1`),
       và khi `adults >= K` mọi phòng đều có ít nhất 1 người lớn (`slot.adults >= 1`).

    Thuật toán tối ưu chính xác: ưu tiên đặt trẻ em vào phòng có `max_total - c > max_adults`
    (tổn thất chỗ người lớn = 0) trước phòng có tổn thất = 1, sau đó phân bổ đều phần người lớn còn lại.
    """
    k = len(room_slots)
    if k <= 0 or adults < 1 or children < 0:
        return False, []

    max_a = [_to_int(s.get("max_adults")) or 0 for s in room_slots]
    max_c = [_to_int(s.get("eff_max_children")) or 0 for s in room_slots]
    max_t = [_to_int(s.get("eff_total_cap")) or 0 for s in room_slots]

    if any(a <= 0 or t <= 0 for a, t in zip(max_a, max_t)):
        return False, []
    if sum(max_a) < adults or sum(max_c) < children or sum(max_t) < (adults + children):
        return False, []

    alloc_a = [0] * k
    alloc_c = [0] * k

    # Bước 1: Gán tối thiểu 1 người lớn cho mỗi phòng (hoặc cho `adults` phòng tốt nhất cho trẻ em nếu adults < K)
    if adults >= k:
        for i in range(k):
            alloc_a[i] = 1
    else:
        # Ưu tiên phòng chứa được trẻ em khi ít người lớn hơn số phòng
        order = sorted(range(k), key=lambda i: (-max_c[i], -max_t[i], -max_a[i], i))
        for i in order[:adults]:
            alloc_a[i] = 1

    rem_adults = adults - sum(alloc_a)
    if rem_adults < 0:
        return False, []

    # Bước 2: Gán lần lượt từng trẻ em, tối thiểu hóa tổn thất sức chứa người lớn còn lại
    for _ in range(children):
        best_idx = -1
        best_key: Optional[Tuple[int, int, int, int]] = None
        for i in range(k):
            if alloc_a[i] < 1:
                continue
            if alloc_c[i] >= max_c[i]:
                continue
            if alloc_a[i] + alloc_c[i] >= max_t[i]:
                continue
            cur_a_cap = min(max_a[i], max_t[i] - alloc_c[i])
            nxt_a_cap = min(max_a[i], max_t[i] - (alloc_c[i] + 1))
            if nxt_a_cap < alloc_a[i]:
                continue
            adult_cap_loss = cur_a_cap - nxt_a_cap  # 0 hoặc 1
            spare_total = max_t[i] - (alloc_a[i] + alloc_c[i])
            cand_key = (adult_cap_loss, alloc_c[i], -spare_total, i)
            if best_key is None or cand_key < best_key:
                best_key = cand_key
                best_idx = i
        if best_idx < 0:
            return False, []
        alloc_c[best_idx] += 1

    # Kiểm tra tổng sức chứa người lớn còn lại sau khi đặt trẻ em
    rem_a_cap = [min(max_a[i], max_t[i] - alloc_c[i]) - alloc_a[i] for i in range(k)]
    if any(x < 0 for x in rem_a_cap) or sum(rem_a_cap) < rem_adults:
        return False, []

    # Bước 3: Phân bổ đều số người lớn còn lại
    for _ in range(rem_adults):
        best_idx = -1
        best_key2: Optional[Tuple[int, int, int]] = None
        for i in range(k):
            if alloc_a[i] < min(max_a[i], max_t[i] - alloc_c[i]):
                occ = alloc_a[i] + alloc_c[i]
                spare_a = min(max_a[i], max_t[i] - alloc_c[i]) - alloc_a[i]
                key2 = (occ, -spare_a, i)
                if best_key2 is None or key2 < best_key2:
                    best_key2 = key2
                    best_idx = i
        if best_idx < 0:
            return False, []
        alloc_a[best_idx] += 1

    # Bước 4: Xác nhận bất biến tuyệt đối
    if sum(alloc_a) != adults or sum(alloc_c) != children:
        return False, []
    result: List[Dict[str, Any]] = []
    for i, slot in enumerate(room_slots):
        if alloc_a[i] > max_a[i] or alloc_c[i] > max_c[i] or (alloc_a[i] + alloc_c[i]) > max_t[i]:
            return False, []
        if alloc_c[i] > 0 and alloc_a[i] < 1:
            return False, []
        result.append({
            "room_index": i + 1,
            "room_type_id": int(slot["room_type_id"]),
            "room_type_name": str(slot["room_type_name"]),
            "adults": alloc_a[i],
            "children": alloc_c[i],
        })
    return True, result


def _format_combo_bed_summary_vi(
    room_entries: Sequence[Tuple[Dict[str, Any], int]],
    total_rooms: int,
) -> str:
    """Tạo chuỗi mô tả giường tiếng Việt chuẩn xác 100% từ `loai_phong_giuong` cho đơn phòng hoặc tổ hợp."""
    if total_rooms <= 1 and len(room_entries) == 1:
        prof = room_entries[0][0].get("_bed_profile") or {}
        return str(prof.get("bed_summary_vi") or room_entries[0][0].get("Loai_Giuong") or "").strip()

    if len(room_entries) == 1:
        r, qty = room_entries[0]
        prof = r.get("_bed_profile") or {}
        per_room = str(prof.get("bed_summary_vi") or r.get("Loai_Giuong") or "").strip()
        groups = prof.get("option_groups") or []
        if len(groups) == 1 and groups[0].get("counts_by_code"):
            tot_parts = [
                f"{int(cnt) * int(qty)} {CANONICAL_BED_NAMES_VI.get(code, code)}"
                for code, cnt in groups[0]["counts_by_code"].items()
            ]
            tot_txt = " + ".join(tot_parts)
            return f"Tổng {tot_txt} ({qty} phòng · mỗi phòng {per_room})"
        if per_room:
            return f"{qty} phòng (mỗi phòng {per_room})"
        return f"{qty} phòng"

    parts: List[str] = []
    for r, qty in room_entries:
        prof = r.get("_bed_profile") or {}
        bed_txt = str(prof.get("bed_summary_vi") or r.get("Loai_Giuong") or "").strip()
        r_name = str(r.get("Ten_Loai_Phong") or "").strip()
        if bed_txt:
            parts.append(f"{qty}× {r_name} ({bed_txt})")
        else:
            parts.append(f"{qty}× {r_name}")
    return " + ".join(parts)


def build_checkout_query_string(
    hotel_id: int,
    checkout_items: Dict[str, int],
    checkin: Optional[str] = None,
    checkout: Optional[str] = None,
    adults: int = 2,
    children: int = 0,
) -> str:
    """Sinh query string `dat-phong.php?hotel_id=H&items[rt1]=q1&items[rt2]=q2...` khớp BC173 multi-room checkout."""
    params: List[Tuple[str, Any]] = [("hotel_id", int(hotel_id))]
    for rt_id_str in sorted(checkout_items.keys(), key=lambda x: int(x)):
        qty = int(checkout_items[rt_id_str])
        if qty > 0:
            params.append((f"items[{rt_id_str}]", qty))
    total_rooms_q = sum(max(0, int(v)) for v in checkout_items.values())
    if checkin:
        params.append(("checkin", checkin))
    if checkout:
        params.append(("checkout", checkout))
    params.append(("adults", int(adults)))
    params.append(("children", int(children)))
    if total_rooms_q > 0:
        params.append(("rooms", int(total_rooms_q)))
    return "dat-phong.php?" + urlencode(params)


def _build_combo_explanation_vi(
    allocation_mode: str,
    room_entries: Sequence[Tuple[Dict[str, Any], int]],
    total_rooms: int,
    adults: int,
    children: int,
    total_max_capacity: int,
) -> str:
    """Tạo câu giải thích tổ hợp phòng tiếng Việt tự nhiên, hoàn toàn không chứa thuật ngữ kỹ thuật."""
    child_part = f", {children} trẻ em" if children > 0 else ""
    if allocation_mode == "single_room" and len(room_entries) == 1:
        r, _ = room_entries[0]
        prof = r.get("_bed_profile") or {}
        bed_txt = str(prof.get("bed_summary_vi") or r.get("Loai_Giuong") or "").strip()
        bed_seg = f" ({bed_txt})" if bed_txt else ""
        return f"1 phòng {r.get('Ten_Loai_Phong', '')}{bed_seg} · phù hợp {adults} người lớn{child_part}"

    if allocation_mode == "multi_room_homogeneous" and len(room_entries) == 1:
        r, qty = room_entries[0]
        prof = r.get("_bed_profile") or {}
        per_bed = str(prof.get("bed_summary_vi") or r.get("Loai_Giuong") or "").strip()
        groups = prof.get("option_groups") or []
        if (
            len(groups) == 1
            and groups[0].get("counts_by_code") == {"single": 2}
        ):
            total_singles = 2 * int(qty)
            return (
                f"{qty} phòng {r.get('Ten_Loai_Phong', '')} "
                f"(tổng {total_singles} giường đơn) · phù hợp {adults} người lớn{child_part}"
            )
        bed_seg = f" (mỗi phòng {per_bed})" if per_bed else ""
        return (
            f"{qty} phòng {r.get('Ten_Loai_Phong', '')}{bed_seg} · "
            f"tổng sức chứa {total_max_capacity} khách"
        )

    segs: List[str] = []
    for r, qty in room_entries:
        prof = r.get("_bed_profile") or {}
        bed_txt = str(prof.get("bed_summary_vi") or r.get("Loai_Giuong") or "").strip()
        bed_seg = f" ({bed_txt})" if bed_txt else ""
        segs.append(f"{qty} phòng {r.get('Ten_Loai_Phong', '')}{bed_seg}")
    return f"{' + '.join(segs)} · tổng sức chứa {total_max_capacity} khách"


def _strict_budget_limit_total_stay(
    budget_val: Optional[float],
    budget_scope: str,
    rooms_count: int,
    nights: int,
) -> Optional[float]:
    if budget_val is None or budget_val <= 0:
        return None
    scope = _norm(budget_scope or "per_room_night")
    if scope in ("total stay", "total_stay", "tong chuyen di"):
        return round(float(budget_val), 2)
    if scope in ("per night total", "per_night_total", "moi dem tong"):
        return round(float(budget_val) * max(1, int(nights)), 2)
    # Mặc định tương thích BC175: per_room_night
    return round(float(budget_val) * max(1, int(rooms_count)) * max(1, int(nights)), 2)


def _assemble_combo_record(
    room_entries: List[Tuple[Dict[str, Any], int]],
    adults: int,
    children: int,
    nights: int,
    requested_bed_types: Sequence[str],
    bed_mode: Optional[str],
    checkin: Optional[str],
    checkout: Optional[str],
    bookable: bool,
) -> Optional[Dict[str, Any]]:
    """Đóng gói 1 phương án phòng (K=1 hoặc tổ hợp K>=2) thành bản ghi đầy đủ dữ liệu giường & phân bổ khách."""
    total_rooms = sum(int(q) for _, q in room_entries)
    if total_rooms <= 0:
        return None

    # Sắp xếp ổn định theo Ma_Loai_Phong tăng dần
    ordered_entries = sorted(room_entries, key=lambda rq: int(rq[0]["_ma_loai_phong"]))

    room_slots: List[Dict[str, Any]] = []
    total_max_adults = 0
    total_max_children = 0
    total_max_capacity = 0
    any_unverified_children = False

    for r, qty in ordered_entries:
        cap = r.get("_capacity_info") or compute_room_capacity(r)
        if not cap["valid"]:
            return None
        cap_max_a = _to_int(cap.get("max_adults")) or 0
        cap_max_c = _to_int(cap.get("eff_max_children")) or 0
        cap_max_t = _to_int(cap.get("eff_total_cap")) or 0
        if cap_max_a <= 0 or cap_max_t <= 0:
            return None
        for _ in range(int(qty)):
            room_slots.append({
                "room_type_id": int(r["_ma_loai_phong"]),
                "room_type_name": str(r.get("Ten_Loai_Phong") or ""),
                "max_adults": cap_max_a,
                "eff_max_children": cap_max_c,
                "eff_total_cap": cap_max_t,
            })
        total_max_adults += cap_max_a * int(qty)
        total_max_children += cap_max_c * int(qty)
        total_max_capacity += cap_max_t * int(qty)
        if not cap["max_children_verified"]:
            any_unverified_children = True

    feasible, guest_alloc_slots = assign_guests_to_combo(adults, children, room_slots)
    if not feasible:
        return None

    bed_req_ok, bed_match_score = evaluate_combo_bed_match(
        ordered_entries, requested_bed_types, total_max_capacity
    )
    if requested_bed_types and bed_mode == "required" and not bed_req_ok:
        return None

    # Giá & tồn phòng tổng hợp
    if bookable:
        stay_total_vnd = 0.0
        nightly_total_vnd = 0.0
        for r, qty in ordered_entries:
            one_stay = _to_float(r.get("_one_room_stay_total"))
            one_nightly = _to_float(r.get("_gia"))
            if one_stay is None or one_stay <= 0 or one_nightly is None or one_nightly <= 0:
                return None
            stay_total_vnd += one_stay * int(qty)
            nightly_total_vnd += one_nightly * int(qty)
        stay_total_vnd = round(stay_total_vnd, 2)
        avg_per_room_night = round(nightly_total_vnd / float(total_rooms), 2)
        per_night_total = round(nightly_total_vnd, 2)
    else:
        stay_total_vnd = None
        avg_per_room_night = None
        per_night_total = None

    if total_rooms == 1:
        allocation_mode = "single_room"
    elif len(ordered_entries) == 1:
        allocation_mode = "multi_room_homogeneous"
    else:
        allocation_mode = "multi_room_heterogeneous"

    primary_room = ordered_entries[0][0]
    hotel_id = int(primary_room["_ma_khach_san"])
    checkout_items: Dict[str, int] = {
        str(int(r["_ma_loai_phong"])): int(qty) for r, qty in ordered_entries
    }
    checkout_qs = build_checkout_query_string(
        hotel_id=hotel_id,
        checkout_items=checkout_items,
        checkin=checkin,
        checkout=checkout,
        adults=adults,
        children=children,
    )

    rooms_allocated: List[Dict[str, Any]] = []
    bed_details: List[Dict[str, Any]] = []
    combo_bed_tags_set: Set[str] = set()
    min_avail_bottleneck: Optional[int] = None
    raw_min_avail_bottleneck: Optional[int] = None
    lc_reserved_max = 0
    lc_holding_ids: Set[int] = set()
    lc_by_date_merged: Dict[str, int] = {}

    for r, qty in ordered_entries:
        lp_id = int(r["_ma_loai_phong"])
        prof = r.get("_bed_profile") or {}
        cap = r.get("_capacity_info") or compute_room_capacity(r)
        combo_bed_tags_set.update(prof.get("bed_tags") or [])
        r_nightly = round(float(r["_gia"]), 2) if (bookable and r.get("_gia") is not None) else None
        r_one_stay = round(float(r["_one_room_stay_total"]), 2) if (bookable and r.get("_one_room_stay_total") is not None) else None
        r_sub_stay = round(r_one_stay * int(qty), 2) if r_one_stay is not None else None
        r_min_avail = r.get("_ton_phong_toi_thieu")
        r_raw_min_avail = r.get("_ton_phong_tho_toi_thieu")
        if r_min_avail is not None:
            min_avail_bottleneck = int(r_min_avail) if min_avail_bottleneck is None else min(min_avail_bottleneck, int(r_min_avail))
        if r_raw_min_avail is not None:
            raw_min_avail_bottleneck = int(r_raw_min_avail) if raw_min_avail_bottleneck is None else min(raw_min_avail_bottleneck, int(r_raw_min_avail))
        lc_reserved_max = max(lc_reserved_max, int(r.get("_late_checkout_reserved_max") or 0))
        lc_holding_ids.update(r.get("_late_checkout_holding_booking_ids") or [])
        for d_k, d_v in (r.get("_late_checkout_by_date") or {}).items():
            lc_by_date_merged[d_k] = max(lc_by_date_merged.get(d_k, 0), int(d_v or 0))

        alloc_entry = {
            "room_type_id": lp_id,
            "room_type_name": str(r.get("Ten_Loai_Phong") or ""),
            "room_name": str(r.get("Ten_Loai_Phong") or ""),
            "qty": int(qty),
            "bed_summary_vi": str(prof.get("bed_summary_vi") or r.get("Loai_Giuong") or ""),
            "bed_details": prof.get("primary_beds") or [],
            "flexible_bed_options": prof.get("option_groups") or [],
            "is_flexible_bed": bool(prof.get("is_flexible", False)),
            "room_category_standard": prof.get("hang_phong_chuan"),
            "max_adults": _to_int(cap.get("max_adults")) or 0,
            "max_children": cap["raw_max_children"] if cap["max_children_verified"] else 0,
            "total_cap": _to_int(cap.get("eff_total_cap")) or 0,
            "extra_bed_allowed": bool(prof.get("extra_bed_allowed", False)),
            "extra_bed_fee_vnd": prof.get("extra_bed_fee_vnd"),
            "min_available": r_min_avail,
            "nightly_price": r_nightly,
            "nightly_price_vnd": r_nightly,
            "subtotal_price": r_sub_stay,
            "stay_total_vnd": r_sub_stay,
            "reference_price_vnd": _to_float(r.get("_gia_tham_khao_vnd")) if not bookable else None,
            "image_url": r.get("_image_url"),
            "image_role": r.get("_image_role"),
            "image_forensic_class": r.get("_image_forensic_class"),
        }
        rooms_allocated.append(alloc_entry)
        bed_details.append({
            "room_type_id": lp_id,
            "room_type_name": str(r.get("Ten_Loai_Phong") or ""),
            "qty": int(qty),
            "beds": prof.get("primary_beds") or [],
            "flexible_bed_options": prof.get("option_groups") or [],
            "bed_summary_vi": alloc_entry["bed_summary_vi"],
            "max_adults": _to_int(cap.get("max_adults")) or 0,
            "max_children": cap["raw_max_children"] if cap["max_children_verified"] else 0,
            "total_cap": _to_int(cap.get("eff_total_cap")) or 0,
            "min_available": r_min_avail,
            "nightly_price_vnd": r_nightly,
            "stay_total_vnd": r_sub_stay,
        })

    if total_max_capacity >= 6:
        combo_bed_tags_set.add("large_group")
    if sum(int(q) * int((r.get("_bed_profile") or {}).get("total_physical_beds") or 0) for r, q in ordered_entries) >= 2:
        combo_bed_tags_set.add("multi_bed")

    bed_summary_vi = _format_combo_bed_summary_vi(ordered_entries, total_rooms)
    if allocation_mode == "single_room":
        combo_room_name = str(primary_room.get("Ten_Loai_Phong") or "")
    elif allocation_mode == "multi_room_homogeneous":
        combo_room_name = f"{total_rooms} × {primary_room.get('Ten_Loai_Phong', '')}"
    else:
        combo_room_name = " + ".join(f"{int(qty)} × {r.get('Ten_Loai_Phong', '')}" for r, qty in ordered_entries)

    explanation_vi = _build_combo_explanation_vi(
        allocation_mode=allocation_mode,
        room_entries=ordered_entries,
        total_rooms=total_rooms,
        adults=adults,
        children=children,
        total_max_capacity=total_max_capacity,
    )

    # Hợp nhất tập tiện nghi chung (mọi phòng đều có) cho tiện nghi bắt buộc & union cho preferred
    common_am_ids: Set[int] = set(ordered_entries[0][0].get("_amenity_ids") or set())
    union_am_ids: Set[int] = set()
    hotel_am_ids: Set[int] = set(primary_room.get("_hotel_amenity_ids") or set())
    room_am_union: Set[int] = set()
    for r, _ in ordered_entries:
        r_am = set(r.get("_amenity_ids") or set())
        common_am_ids &= r_am
        union_am_ids |= r_am
        room_am_union |= set(r.get("_room_amenity_ids") or set())

    # Tương thích ngược với nightly_breakdown cho đơn phòng / đồng nhất
    if len(ordered_entries) == 1:
        nightly_breakdown = list(primary_room.get("_nightly_breakdown") or [])
    else:
        # Cộng giá từng đêm qua các loại phòng trong tổ hợp không đồng nhất
        by_date: Dict[str, float] = {}
        by_date_listed: Dict[str, float] = {}
        date_order: List[str] = []
        for r, qty in ordered_entries:
            for nb in (r.get("_nightly_breakdown") or []):
                d = str(nb.get("ngay") or "")
                if not d:
                    continue
                if d not in by_date:
                    by_date[d] = 0.0
                    by_date_listed[d] = 0.0
                    date_order.append(d)
                by_date[d] += float(nb.get("gia_thuc_te") or 0.0) * int(qty)
                by_date_listed[d] += float(nb.get("gia_niem_yet") or nb.get("gia_thuc_te") or 0.0) * int(qty)
        nightly_breakdown = [
            {
                "ngay": d,
                "gia_niem_yet": round(by_date_listed[d], 2),
                "gia_khuyen_mai": round(by_date[d], 2) if by_date[d] < by_date_listed[d] else None,
                "co_khuyen_mai": by_date[d] < by_date_listed[d],
                "gia_thuc_te": round(by_date[d], 2),
            }
            for d in date_order
        ]

    # Tính weighted average diện tích (an toàn với NULL / chuỗi rỗng / NaN)
    area_vals: List[Tuple[float, int]] = []
    for r, qty in ordered_entries:
        a_f = _to_float(r.get("_dien_tich"))
        if a_f is not None and a_f > 0:
            area_vals.append((a_f * int(qty), int(qty)))
    total_area_m2 = round(sum(a for a, _ in area_vals), 2) if area_vals else _to_float(primary_room.get("_dien_tich"))

    return {
        "hotel_id": hotel_id,
        "primary_room": primary_room,
        "room_entries": ordered_entries,
        "combo_key": tuple((int(r["_ma_loai_phong"]), int(q)) for r, q in ordered_entries),
        "allocation_mode": allocation_mode,
        "is_multi_room_combo": (total_rooms > 1),
        "rooms_count": total_rooms,
        "room_type_id": int(primary_room["_ma_loai_phong"]),
        "room_type_name": combo_room_name,
        "rooms_allocated": rooms_allocated,
        "bed_details": bed_details,
        "bed_summary_vi": bed_summary_vi,
        "bed_tags": sorted(combo_bed_tags_set),
        "bed_match_score": bed_match_score,
        "bed_required_satisfied": bed_req_ok,
        "total_max_adults": total_max_adults,
        "total_max_children": None if (any_unverified_children and total_max_children == 0) else total_max_children,
        "total_max_capacity": total_max_capacity,
        "guest_allocation": {
            "adults": int(adults),
            "children": int(children),
            "total_guests": int(adults + children),
            "total_capacity_adults": total_max_adults,
            "total_capacity_children": total_max_children,
            "total_capacity_total": total_max_capacity,
            "rooms": guest_alloc_slots,
        },
        "guest_allocation_slots": guest_alloc_slots,
        "checkout_items": checkout_items,
        "checkout_query_string": checkout_qs,
        "explanation_vi": explanation_vi,
        "avg_per_room_night_vnd": avg_per_room_night,
        "per_night_total_vnd": per_night_total,
        "stay_total_vnd": stay_total_vnd,
        "nightly_breakdown": nightly_breakdown,
        "min_available": min_avail_bottleneck,
        "raw_min_available": raw_min_avail_bottleneck,
        "late_checkout_by_date": lc_by_date_merged,
        "late_checkout_reserved_max": lc_reserved_max,
        "late_checkout_holding_booking_ids": sorted(lc_holding_ids),
        "common_amenity_ids": common_am_ids,
        "union_amenity_ids": union_am_ids,
        "hotel_amenity_ids": hotel_am_ids,
        "room_amenity_ids": room_am_union,
        "area_m2": total_area_m2,
        "bookable": bookable,
    }


def _solve_exact_k_branch_and_bound(
    hotel_rooms: List[Dict[str, Any]],
    k_rooms: int,
    adults: int,
    children: int,
    nights: int,
    requested_bed_types: Sequence[str],
    bed_mode: Optional[str],
    strict_budget: bool,
    budget_val: Optional[float],
    budget_scope: str,
    checkin: Optional[str],
    checkout: Optional[str],
    bookable: bool,
    max_states: int = 2000,
) -> Tuple[List[Dict[str, Any]], int]:
    """
    Nhánh cận có giới hạn (Bounded Branch-and-Bound) cho K in [2..6]:
    Tìm đầy đủ tổ hợp đồng nhất (homogeneous) VÀ không đồng nhất (heterogeneous)
    tôn trọng tồn kho thực tế `PHONG_TON` trên mọi đêm lưu trú và ngân sách cứng.
    """
    m = len(hotel_rooms)
    if m == 0 or k_rooms < 1:
        return [], 0

    # Sắp xếp phòng theo giá tăng dần, sức chứa giảm dần, Ma_Loai_Phong tăng dần để tối ưu cắt tỉa
    ordered = sorted(
        hotel_rooms,
        key=lambda r: (
            float(r["_one_room_stay_total"]) if (bookable and r.get("_one_room_stay_total") is not None) else 0.0,
            -int((r.get("_capacity_info") or compute_room_capacity(r))["max_adults"] or 0),
            int(r["_ma_loai_phong"]),
        ),
    )

    # Sức chứa & giới hạn khả dụng từng loại phòng
    caps = [r.get("_capacity_info") or compute_room_capacity(r) for r in ordered]
    max_avails = [
        min(k_rooms, max(0, int(r.get("_ton_phong_toi_thieu") or 0))) if bookable else k_rooms
        for r in ordered
    ]
    if sum(max_avails) < k_rooms:
        return [], 0

    one_costs = [
        float(r["_one_room_stay_total"]) if (bookable and r.get("_one_room_stay_total") is not None) else 0.0
        for r in ordered
    ]

    strict_limit = (
        _strict_budget_limit_total_stay(budget_val, budget_scope, k_rooms, nights)
        if (strict_budget and bookable)
        else None
    )

    # Precompute hậu tố để cắt tỉa O(1)
    suf_max_a = [0] * (m + 1)
    suf_max_c = [0] * (m + 1)
    suf_max_t = [0] * (m + 1)
    suf_min_cost = [float("inf")] * (m + 1)
    suf_avail = [0] * (m + 1)
    for i in range(m - 1, -1, -1):
        suf_max_a[i] = max(suf_max_a[i + 1], int(caps[i]["max_adults"] or 0) if max_avails[i] > 0 else 0)
        suf_max_c[i] = max(suf_max_c[i + 1], int(caps[i]["eff_max_children"] or 0) if max_avails[i] > 0 else 0)
        suf_max_t[i] = max(suf_max_t[i + 1], int(caps[i]["eff_total_cap"] or 0) if max_avails[i] > 0 else 0)
        suf_min_cost[i] = min(suf_min_cost[i + 1], one_costs[i] if max_avails[i] > 0 else float("inf"))
        suf_avail[i] = suf_avail[i + 1] + max_avails[i]

    # Nếu chỉ có đúng 1 nhãn giường bắt buộc (cấp phòng), lọc trước danh sách phòng cho nhánh cận siêu nhanh
    combo_level_tags = {"large_group", "multi_bed"}
    req_room_tags = [t for t in requested_bed_types if t not in combo_level_tags]
    if bed_mode == "required" and len(req_room_tags) == 1:
        t0 = req_room_tags[0]
        for i, r in enumerate(ordered):
            if t0 not in (r.get("_bed_profile") or {}).get("bed_tags", []):
                max_avails[i] = 0
        # Recompute suffix after bed pruning
        for i in range(m - 1, -1, -1):
            suf_max_a[i] = max(suf_max_a[i + 1], int(caps[i]["max_adults"] or 0) if max_avails[i] > 0 else 0)
            suf_max_c[i] = max(suf_max_c[i + 1], int(caps[i]["eff_max_children"] or 0) if max_avails[i] > 0 else 0)
            suf_max_t[i] = max(suf_max_t[i + 1], int(caps[i]["eff_total_cap"] or 0) if max_avails[i] > 0 else 0)
            suf_min_cost[i] = min(suf_min_cost[i + 1], one_costs[i] if max_avails[i] > 0 else float("inf"))
            suf_avail[i] = suf_avail[i + 1] + max_avails[i]
        if suf_avail[0] < k_rooms:
            return [], 0

    results: List[Dict[str, Any]] = []
    chosen: List[Tuple[Dict[str, Any], int]] = []
    states_visited = 0

    def _dfs(
        idx: int,
        rem_slots: int,
        cur_a: int,
        cur_c: int,
        cur_t: int,
        cur_cost: float,
    ) -> None:
        nonlocal states_visited
        if states_visited >= max_states:
            return
        states_visited += 1

        if rem_slots == 0:
            if cur_a < adults or cur_c < children or cur_t < (adults + children):
                return
            if strict_limit is not None and cur_cost > strict_limit + 1e-6:
                return
            rec = _assemble_combo_record(
                room_entries=list(chosen),
                adults=adults,
                children=children,
                nights=nights,
                requested_bed_types=requested_bed_types,
                bed_mode=bed_mode,
                checkin=checkin,
                checkout=checkout,
                bookable=bookable,
            )
            if rec is not None:
                results.append(rec)
            return

        if idx >= m:
            return
        if suf_avail[idx] < rem_slots:
            return
        if cur_a + rem_slots * suf_max_a[idx] < adults:
            return
        if cur_c + rem_slots * suf_max_c[idx] < children:
            return
        if cur_t + rem_slots * suf_max_t[idx] < (adults + children):
            return
        if strict_limit is not None and suf_min_cost[idx] < float("inf"):
            if cur_cost + rem_slots * suf_min_cost[idx] > strict_limit + 1e-6:
                return

        lim_q = min(rem_slots, max_avails[idx])
        r_a = int(caps[idx]["max_adults"] or 0)
        r_c = int(caps[idx]["eff_max_children"] or 0)
        r_t = int(caps[idx]["eff_total_cap"] or 0)
        r_cost = one_costs[idx]

        # Thử từ q = lim_q giảm dần về 0 để ưu tiên phương án ít tách loại phòng & giá tốt trước
        for q in range(lim_q, -1, -1):
            next_cost = cur_cost + q * r_cost
            if strict_limit is not None and next_cost > strict_limit + 1e-6:
                continue
            if q > 0:
                chosen.append((ordered[idx], q))
            _dfs(
                idx + 1,
                rem_slots - q,
                cur_a + q * r_a,
                cur_c + q * r_c,
                cur_t + q * r_t,
                next_cost,
            )
            if q > 0:
                chosen.pop()
            if states_visited >= max_states:
                return

    _dfs(0, k_rooms, 0, 0, 0, 0.0)
    return results, states_visited


def _solve_large_k_greedy_dp(
    hotel_rooms: List[Dict[str, Any]],
    k_rooms: int,
    adults: int,
    children: int,
    nights: int,
    requested_bed_types: Sequence[str],
    bed_mode: Optional[str],
    strict_budget: bool,
    budget_val: Optional[float],
    budget_scope: str,
    checkin: Optional[str],
    checkout: Optional[str],
    bookable: bool,
) -> Tuple[List[Dict[str, Any]], int]:
    """
    Đóng gói tham lam tất định (Deterministic Greedy-DP) cho đoàn đông K in [7..20] trong O(m * K).
    """
    if not hotel_rooms or k_rooms < 1:
        return [], 0

    strict_limit = (
        _strict_budget_limit_total_stay(budget_val, budget_scope, k_rooms, nights)
        if (strict_budget and bookable)
        else None
    )

    combo_level_tags = {"large_group", "multi_bed"}
    req_room_tags = [t for t in requested_bed_types if t not in combo_level_tags]

    pool: List[Dict[str, Any]] = []
    for r in hotel_rooms:
        avail = int(r.get("_ton_phong_toi_thieu") or 0) if bookable else k_rooms
        if avail <= 0:
            continue
        if bed_mode == "required" and len(req_room_tags) == 1:
            if req_room_tags[0] not in (r.get("_bed_profile") or {}).get("bed_tags", []):
                continue
        pool.append(r)

    if not pool:
        return [], 0
    total_avail = sum((int(r.get("_ton_phong_toi_thieu") or 0) if bookable else k_rooms) for r in pool)
    if total_avail < k_rooms:
        return [], 0

    # Thử 2 chiến lược tham lam tất định: (1) ưu tiên sức chứa / giá, (2) ưu tiên sức chứa tối đa (phục vụ nhóm rất đông)
    strategies = [
        lambda r: (
            -evaluate_single_room_bed_match(r.get("_bed_profile") or {}, requested_bed_types)[1],
            (float(r["_one_room_stay_total"]) / max(1, int((r.get("_capacity_info") or compute_room_capacity(r))["eff_total_cap"] or 1)))
            if (bookable and r.get("_one_room_stay_total"))
            else 0.0,
            -int((r.get("_capacity_info") or compute_room_capacity(r))["max_adults"] or 0),
            int(r["_ma_loai_phong"]),
        ),
        lambda r: (
            -evaluate_single_room_bed_match(r.get("_bed_profile") or {}, requested_bed_types)[1],
            -int((r.get("_capacity_info") or compute_room_capacity(r))["eff_total_cap"] or 0),
            -int((r.get("_capacity_info") or compute_room_capacity(r))["max_adults"] or 0),
            float(r["_one_room_stay_total"]) if (bookable and r.get("_one_room_stay_total")) else 0.0,
            int(r["_ma_loai_phong"]),
        ),
    ]

    found: Dict[Tuple[Tuple[int, int], ...], Dict[str, Any]] = {}
    states = 0
    for key_fn in strategies:
        ranked = sorted(pool, key=key_fn)
        rem = k_rooms
        counts: Dict[int, int] = {}
        room_by_id = {int(r["_ma_loai_phong"]): r for r in ranked}
        for r in ranked:
            if rem <= 0:
                break
            avail = int(r.get("_ton_phong_toi_thieu") or 0) if bookable else k_rooms
            take = min(rem, avail)
            if take > 0:
                counts[int(r["_ma_loai_phong"])] = take
                rem -= take
                states += 1
        if rem != 0:
            continue
        entries = [(room_by_id[rid], q) for rid, q in counts.items() if q > 0]
        rec = _assemble_combo_record(
            room_entries=entries,
            adults=adults,
            children=children,
            nights=nights,
            requested_bed_types=requested_bed_types,
            bed_mode=bed_mode,
            checkin=checkin,
            checkout=checkout,
            bookable=bookable,
        )
        if rec is not None:
            if strict_limit is None or (rec["stay_total_vnd"] is not None and rec["stay_total_vnd"] <= strict_limit + 1e-6):
                found[rec["combo_key"]] = rec

    return list(found.values()), states


def solve_hotel_room_combinations(
    hotel_rooms: List[Dict[str, Any]],
    adults: int,
    children: int = 0,
    rooms: Optional[int] = 1,
    rooms_mode: str = "exact",
    nights: int = 1,
    requested_bed_types: Sequence[str] = (),
    bed_mode: Optional[str] = None,
    strict_budget: bool = False,
    budget_val: Optional[float] = None,
    budget_scope: str = "per_room_night",
    checkin: Optional[str] = None,
    checkout: Optional[str] = None,
    bookable: bool = True,
    max_states_per_hotel: int = 2000,
) -> Tuple[List[Dict[str, Any]], int]:
    """
    Giải toàn bộ phương án đơn phòng (`K=1`) và tổ hợp đa phòng (`K=2..20`, `rooms_mode='exact'|'auto'`)
    cho một khách sạn H.
    Trả về `(valid_combos, states_evaluated)`.
    """
    if not hotel_rooms or adults < 1 or children < 0:
        return [], 0

    mode_norm = _norm(rooms_mode or "exact")
    if rooms is None or mode_norm == "auto":
        mode_norm = "auto"
    else:
        mode_norm = "exact"

    target_ks: List[int] = []
    if mode_norm == "exact":
        k_req = max(1, int(rooms or 1))
        target_ks = [k_req]
    else:
        # Chế độ tự động: đánh giá K=1 trước, sau đó đánh giá thêm tổ hợp nhiều phòng tối thiểu (min_K .. min_K+1)
        target_ks.append(1)
        max_single_a = max(
            (int((r.get("_capacity_info") or compute_room_capacity(r))["max_adults"] or 1) for r in hotel_rooms),
            default=2,
        )
        max_single_t = max(
            (int((r.get("_capacity_info") or compute_room_capacity(r))["eff_total_cap"] or 2) for r in hotel_rooms),
            default=2,
        )
        total_avail = sum(
            (int(r.get("_ton_phong_toi_thieu") or 0) if bookable else 6)
            for r in hotel_rooms
        )
        # Tính số phòng nhỏ nhất cần thiết nếu ghép nhiều phòng tiêu chuẩn
        min_k_cap = max(
            2,
            math.ceil(adults / float(max(1, max_single_a))),
            math.ceil((adults + children) / float(max(1, max_single_t))),
        )
        # Khi nhóm >= 3 người lớn hoặc >= 4 khách hoặc muốn tách giường -> luôn cân nhắc thêm tổ hợp 2..min_k+1 phòng
        if adults >= 3 or (adults + children) >= 4 or ("twin" in requested_bed_types):
            for cand_k in (min_k_cap, min_k_cap + 1):
                if 2 <= cand_k <= min(6, max(2, total_avail)) and cand_k not in target_ks:
                    target_ks.append(cand_k)

    all_combos: List[Dict[str, Any]] = []
    seen_keys: Set[Tuple[Tuple[int, int], ...]] = set()
    total_states = 0

    for k in target_ks:
        if k == 1:
            strict_limit = (
                _strict_budget_limit_total_stay(budget_val, budget_scope, 1, nights)
                if (strict_budget and bookable)
                else None
            )
            for r in hotel_rooms:
                total_states += 1
                if bookable and int(r.get("_ton_phong_toi_thieu") or 0) < 1:
                    continue
                if strict_limit is not None:
                    one_stay = _to_float(r.get("_one_room_stay_total"))
                    if one_stay is None or one_stay > strict_limit + 1e-6:
                        continue
                rec = _assemble_combo_record(
                    room_entries=[(r, 1)],
                    adults=adults,
                    children=children,
                    nights=nights,
                    requested_bed_types=requested_bed_types,
                    bed_mode=bed_mode,
                    checkin=checkin,
                    checkout=checkout,
                    bookable=bookable,
                )
                if rec is not None and rec["combo_key"] not in seen_keys:
                    seen_keys.add(rec["combo_key"])
                    all_combos.append(rec)
        elif 2 <= k <= 6:
            k_combos, k_states = _solve_exact_k_branch_and_bound(
                hotel_rooms=hotel_rooms,
                k_rooms=k,
                adults=adults,
                children=children,
                nights=nights,
                requested_bed_types=requested_bed_types,
                bed_mode=bed_mode,
                strict_budget=strict_budget,
                budget_val=budget_val,
                budget_scope=budget_scope,
                checkin=checkin,
                checkout=checkout,
                bookable=bookable,
                max_states=max_states_per_hotel,
            )
            total_states += k_states
            for rec in k_combos:
                if rec["combo_key"] not in seen_keys:
                    seen_keys.add(rec["combo_key"])
                    all_combos.append(rec)
            # Ở chế độ auto, nếu đã có tổ hợp ở min_k_cap và không thiếu lựa chọn cho giường, không cần mở rộng quá nhiều tầng
            if mode_norm == "auto" and k_combos and k >= 3:
                break
        else:
            k_combos, k_states = _solve_large_k_greedy_dp(
                hotel_rooms=hotel_rooms,
                k_rooms=k,
                adults=adults,
                children=children,
                nights=nights,
                requested_bed_types=requested_bed_types,
                bed_mode=bed_mode,
                strict_budget=strict_budget,
                budget_val=budget_val,
                budget_scope=budget_scope,
                checkin=checkin,
                checkout=checkout,
                bookable=bookable,
            )
            total_states += k_states
            for rec in k_combos:
                if rec["combo_key"] not in seen_keys:
                    seen_keys.add(rec["combo_key"])
                    all_combos.append(rec)

    # Nếu ở chế độ auto mà K=1 trống và trước đó chưa thử K>=2 (VD: 2A+2C khi mọi phòng max 1C -> cần 2 phòng)
    if mode_norm == "auto" and not all_combos:
        total_avail = sum(
            (int(r.get("_ton_phong_toi_thieu") or 0) if bookable else 6)
            for r in hotel_rooms
        )
        for cand_k in range(2, min(7, total_avail + 1)):
            if cand_k in target_ks:
                continue
            k_combos, k_states = _solve_exact_k_branch_and_bound(
                hotel_rooms=hotel_rooms,
                k_rooms=cand_k,
                adults=adults,
                children=children,
                nights=nights,
                requested_bed_types=requested_bed_types,
                bed_mode=bed_mode,
                strict_budget=strict_budget,
                budget_val=budget_val,
                budget_scope=budget_scope,
                checkin=checkin,
                checkout=checkout,
                bookable=bookable,
                max_states=max_states_per_hotel,
            )
            total_states += k_states
            if k_combos:
                for rec in k_combos:
                    if rec["combo_key"] not in seen_keys:
                        seen_keys.add(rec["combo_key"])
                        all_combos.append(rec)
                break

    return all_combos, total_states


def select_diverse_hotel_combos(
    scored_combos: List[Dict[str, Any]],
    max_per_hotel: int = 3,
    rooms_mode: str = "exact",
    requested_rooms: Optional[int] = 1,
) -> List[Dict[str, Any]]:
    """
    Ngăn một khách sạn có quá nhiều tổ hợp làm ngập Top-K:
    - Với `rooms_mode == 'exact'` và `requested_rooms == 1`: giữ toàn bộ phòng đơn hợp lệ
      (tương thích ngược 100% với bộ test BC161..BC175).
    - Với tổ hợp đa phòng (`K >= 2`) hoặc `rooms_mode == 'auto'`: giữ tối đa `max_per_hotel`
      phương án đại diện đa dạng nhất mỗi khách sạn (ưu tiên: tốt nhất tổng thể + tốt nhất
      khác `allocation_mode` [VD: homogeneous vs heterogeneous hoặc single vs multi] + biến thể giường/giá tốt).
    """
    if rooms_mode == "exact" and requested_rooms == 1:
        return list(scored_combos)

    by_hotel: Dict[int, List[Dict[str, Any]]] = {}
    for item in scored_combos:
        hid = int(item.get("ma_khach_san") or item.get("hotel_id") or 0)
        by_hotel.setdefault(hid, []).append(item)

    selected: List[Dict[str, Any]] = []
    for hid, items in by_hotel.items():
        if len(items) <= max_per_hotel:
            selected.extend(items)
            continue
        picked: List[Dict[str, Any]] = []
        seen_modes: Set[str] = set()
        seen_beds: Set[str] = set()
        picked_ids: Set[int] = set()

        # Lượt 1: lấy phương án đứng đầu của mỗi allocation_mode khác nhau (single, homogeneous, heterogeneous)
        for idx, it in enumerate(items):
            amode = str(it.get("allocation_mode") or "single_room")
            if amode not in seen_modes:
                picked.append(it)
                picked_ids.add(idx)
                seen_modes.add(amode)
                seen_beds.add(str(it.get("bed_summary_vi") or ""))
                if len(picked) >= max_per_hotel:
                    break

        # Lượt 2: ưu tiên phương án có cấu hình giường khác biệt
        if len(picked) < max_per_hotel:
            for idx, it in enumerate(items):
                if idx in picked_ids:
                    continue
                bs = str(it.get("bed_summary_vi") or "")
                if bs not in seen_beds:
                    picked.append(it)
                    picked_ids.add(idx)
                    seen_beds.add(bs)
                    if len(picked) >= max_per_hotel:
                        break

        # Lượt 3: điền đủ tới max_per_hotel theo thứ hạng điểm
        if len(picked) < max_per_hotel:
            for idx, it in enumerate(items):
                if idx in picked_ids:
                    continue
                picked.append(it)
                picked_ids.add(idx)
                if len(picked) >= max_per_hotel:
                    break

        selected.extend(picked)

    return selected


def _build_landmark_payload(lm: Dict[str, Any], applied_radius_km: Optional[float] = None) -> Dict[str, Any]:
    default_rad = _to_float(lm.get("Ban_Kinh_Mac_Dinh_Km")) or 5.0
    lat = _to_float(lm.get("Vi_Do"))
    lng = _to_float(lm.get("Kinh_Do"))
    return {
        "landmark_id": _to_int(lm.get("Ma_Dia_Danh")),
        "code": str(lm.get("Ma_Code") or ""),
        "slug": str(lm.get("Slug") or ""),
        "name": str(lm.get("Ten_Dia_Danh") or ""),
        "name_en": str(lm.get("Ten_Tieng_Anh") or "") or None,
        "city": str(lm.get("Khu_Vuc_Du_Lich") or lm.get("Ten_Tinh_Thanh") or ""),
        "tinh_thanh_id": _to_int(lm.get("Ma_Tinh_Thanh")),
        "category": str(lm.get("Loai_Dia_Danh") or ""),
        "lat": round(lat, 7) if lat is not None else None,
        "lng": round(lng, 7) if lng is not None else None,
        "default_radius_km": round(default_rad, 2),
        "applied_radius_km": round(float(applied_radius_km), 2) if applied_radius_km is not None else round(default_rad, 2),
        "source": str(lm.get("Nguon_Du_Lieu") or "OpenStreetMap / Wikidata (ODbL)"),
        "osm_ref": lm.get("Osm_Ref"),
        "wikidata_qid": lm.get("Wikidata_Qid"),
        "distance_method": HAVERSINE_DISTANCE_LABEL_VI,
        "distance_disclaimer": HAVERSINE_DISTANCE_DISCLAIMER_VI,
    }


def resolve_landmark(
    landmarks: Sequence[Dict[str, Any]],
    landmark_id: Optional[Any] = None,
    landmark_slug: Optional[str] = None,
    landmark_query: Optional[str] = None,
    trip_description: Optional[str] = None,
    city_text: Optional[str] = None,
    explicit_radius_km: Optional[float] = None,
) -> Optional[Dict[str, Any]]:
    """
    Phân giải địa danh xác minh từ `dia_danh_du_lich` theo thứ tự ưu tiên:
    1. `landmark_id` (`Ma_Dia_Danh`)
    2. `landmark_slug` (`Slug` hoặc `Ma_Code`)
    3. `landmark_query` (VD: `"Khách sạn gần Đại Nam"`, `"gần chợ Đà Lạt"`, `"gần Bãi Sau Vũng Tàu"`)
    4. `trip_description` hoặc `city_text` có cụm địa danh cụ thể (VD: `"gần Hồ Hoàn Kiếm"`, `"gần Bến Thành"`).
    Tránh khớp nhầm tên tỉnh/thành phố chung chung (`"Bình Dương"`, `"Đà Lạt"`, `"Vũng Tàu"`...).
    """
    if not landmarks:
        return None

    active_lms = [
        lm for lm in landmarks
        if _norm(lm.get("Trang_Thai") or "active") == "active"
        and _to_float(lm.get("Vi_Do")) is not None
        and _to_float(lm.get("Kinh_Do")) is not None
    ]
    if not active_lms:
        return None

    # 1. Tra cứu trực tiếp theo Ma_Dia_Danh
    lid = _to_int(landmark_id)
    if lid is not None and lid > 0:
        for lm in active_lms:
            if _to_int(lm.get("Ma_Dia_Danh")) == lid:
                return _build_landmark_payload(lm, explicit_radius_km)

    # 2. Tra cứu trực tiếp theo Slug / Ma_Code
    if landmark_slug and str(landmark_slug).strip():
        slug_raw = str(landmark_slug).strip().lower()
        slug_norm = _norm(slug_raw)
        for lm in active_lms:
            lm_slug = str(lm.get("Slug") or "").strip().lower()
            lm_code = str(lm.get("Ma_Code") or "").strip().lower()
            if slug_raw == lm_slug or slug_raw == lm_code or slug_norm == _norm(lm_slug) or slug_norm == _norm(lm_code):
                return _build_landmark_payload(lm, explicit_radius_km)

    # Chuẩn bị danh sách khóa/alias đã chuẩn hóa cho từng địa danh
    def _aliases_for(lm: Dict[str, Any], allow_short: bool = False) -> List[str]:
        raw_list: List[str] = [
            str(lm.get("Ten_Dia_Danh") or ""),
            str(lm.get("Ten_Khong_Dau") or ""),
            str(lm.get("Ten_Tieng_Anh") or ""),
            str(lm.get("Slug") or "").replace("-", " "),
        ]
        kw = str(lm.get("Tu_Khoa_Tim_Kiem") or "")
        if kw:
            raw_list.extend(p.strip() for p in kw.split(",") if p.strip())
        cleaned: List[str] = []
        seen: Set[str] = set()
        for item in raw_list:
            n = _norm(item)
            if not n:
                continue
            # Bỏ tiền tố "gan " trong alias lưu DB để khớp linh hoạt
            n_stripped = _LANDMARK_PREFIX_RE.sub("", n).strip()
            for cand in (n, n_stripped):
                if not cand or cand in seen:
                    continue
                if cand in _GENERIC_CITY_ALIASES_SKIP_IN_FREE_TEXT:
                    continue
                if not allow_short and len(cand) < 5:
                    continue
                seen.add(cand)
                cleaned.append(cand)
        return cleaned

    def _match_text(text: str, is_explicit_landmark_query: bool) -> Optional[Dict[str, Any]]:
        norm_full = _norm(text)
        if not norm_full:
            return None
        # Bỏ qua nếu người dùng chỉ truyền tên tỉnh/thành phố thuần túy (VD: city="Bình Dương")
        if not is_explicit_landmark_query and norm_full in _GENERIC_CITY_ALIASES_SKIP_IN_FREE_TEXT:
            return None

        stripped = _LANDMARK_PREFIX_RE.sub("", norm_full).strip()
        if not stripped:
            stripped = norm_full

        # Lượt A: Khớp chính xác hoàn toàn (exact match) với tên hoặc alias
        best_exact: Optional[Tuple[int, int, Dict[str, Any]]] = None
        for lm in active_lms:
            aliases = _aliases_for(lm, allow_short=is_explicit_landmark_query)
            for al in aliases:
                if stripped == al or norm_full == al:
                    prio = _to_int(lm.get("Uu_Tien_Hien_Thi")) or 100
                    cand_score = (len(al), -prio)
                    if best_exact is None or cand_score > (best_exact[0], best_exact[1]):
                        best_exact = (cand_score[0], cand_score[1], lm)
        if best_exact is not None:
            return _build_landmark_payload(best_exact[2], explicit_radius_km)

        # Lượt B: Khớp alias dài nhất theo ranh giới từ (word boundary)
        best_sub: Optional[Tuple[int, int, Dict[str, Any]]] = None
        padded_full = f" {norm_full} "
        padded_strip = f" {stripped} "
        for lm in active_lms:
            aliases = _aliases_for(lm, allow_short=False)
            for al in aliases:
                needle = f" {al} "
                if needle in padded_strip or needle in padded_full:
                    prio = _to_int(lm.get("Uu_Tien_Hien_Thi")) or 100
                    cand_score = (len(al), -prio)
                    if best_sub is None or cand_score > (best_sub[0], best_sub[1]):
                        best_sub = (cand_score[0], cand_score[1], lm)
        if best_sub is not None:
            return _build_landmark_payload(best_sub[2], explicit_radius_km)
        return None

    # 3. `landmark_query` tường minh
    if landmark_query and str(landmark_query).strip():
        hit = _match_text(str(landmark_query), is_explicit_landmark_query=True)
        if hit is not None:
            return hit

    # 4. `trip_description` (VD: "Gia đình 4 người gần chợ Đà Lạt", "gần Đại Nam")
    if trip_description and str(trip_description).strip():
        hit = _match_text(str(trip_description), is_explicit_landmark_query=False)
        if hit is not None:
            return hit

    # 5. `city_text` chứa cụm "gần ..." hoặc địa danh cụ thể (VD: "Khách sạn gần Đại Nam")
    if city_text and str(city_text).strip():
        city_norm = _norm(city_text)
        if city_norm not in _GENERIC_CITY_ALIASES_SKIP_IN_FREE_TEXT:
            hit = _match_text(str(city_text), is_explicit_landmark_query=False)
            if hit is not None:
                return hit

    return None


__all__ = [
    "SOLVER_NAME_VI",
    "SOLVER_ALGORITHM_LABEL",
    "HAVERSINE_DISTANCE_LABEL_VI",
    "HAVERSINE_DISTANCE_DISCLAIMER_VI",
    "CAPACITY_VERIFIED_FIT",
    "CAPACITY_CONDITIONAL_FIT",
    "CAPACITY_UNKNOWN_CAPACITY",
    "CAPACITY_NOT_FIT",
    "CAPACITY_FIT_STATES",
    "CAPACITY_FIT_META",
    "CANONICAL_BED_CODES",
    "CANONICAL_BED_NAMES_VI",
    "CANONICAL_BED_FILTER_TOKENS",
    "BED_FILTER_LABELS_VI",
    "normalize_bed_tokens",
    "normalize_bed_mode",
    "compute_room_capacity",
    "classify_room_capacity_fit",
    "classify_combo_capacity_fit",
    "build_room_bed_profile",
    "evaluate_single_room_bed_match",
    "evaluate_combo_bed_match",
    "assign_guests_to_combo",
    "build_checkout_query_string",
    "solve_hotel_room_combinations",
    "select_diverse_hotel_combos",
    "resolve_landmark",
]
