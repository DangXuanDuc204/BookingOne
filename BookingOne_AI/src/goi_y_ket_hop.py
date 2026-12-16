"""
Module gợi ý phòng khách sạn kết hợp (Hybrid Recommendation) cho BookingOne — BC179 Runtime Upgraded.

Kiến trúc tái sử dụng & nâng cấp BC179:
- Tái sử dụng `BookingOne_AI/src/goi_y_theo_noi_dung.py` (`ContentBasedRoomRecommender`,
  `load_bookingone_catalog_from_mysql`) để lọc điều kiện bắt buộc, giải tổ hợp phòng `K_min..K_max`
  Pareto-B&B (`Theorem 1`), ngân sách đa phạm vi + thuế/phí đối tác cấu hình, và tính Content-Based
  Cosine Similarity (Scikit-learn) trên dữ liệu thực MySQL `QL_DatPhongKhachSan`.
- Tái sử dụng `BookingOne_AI/src/tinh_khoang_cach.py` (`HaversineDistanceCalculator`,
  `kiem_tra_toa_do`) để tính khoảng cách đường chim bay (km) từ điểm đến khách hàng đến khách sạn.
- Tích hợp `COMP-01` (`W(trip_type)` trọng số thích ứng trên đơn hình tổng 1.0), `COMP-02`
  (`TF-IDF + TruncatedSVD 64D`, `<= 0.08` soft semantic relevance), `COMP-03` (Guarded Vietnamese
  NMF + Clause-Level Negation Parser `0% FPR`), bảo vệ phương án hợp lệ rẻ nhất sau chấm điểm Hybrid
  (`BS-06`), và tham số `ablation_mode` 6 chế độ phục vụ kiểm chứng khoa học trên cùng mã nguồn.
"""

from __future__ import annotations

import math
import re
from typing import Any, Dict, Iterable, List, Optional, Sequence, Set, Tuple

from src.bo_giai_to_hop_phong import (
    HAVERSINE_DISTANCE_LABEL_VI,
    SOLVER_NAME_VI,
    _is_per_room_night_scope,
    _strict_budget_limit_total_stay,
    compute_evaluated_stay_cost_vnd,
    select_diverse_hotel_combos,
)
from src.goi_y_theo_noi_dung import (
    ContentBasedRoomRecommender,
    _normalize_text,
    _to_float_or_none,
    _to_int_or_none,
    load_bookingone_catalog_from_mysql,
)
from src.bo_nap_mo_hinh_tu_van import (
    HAMOS_ATTRIBUTION,
    extract_experiential_intent_tokens,
    get_hamos_runtime_manager,
)
from src.tinh_khoang_cach import HaversineDistanceCalculator, kiem_tra_toa_do

DEFAULT_HYBRID_WEIGHTS: Dict[str, float] = {
    "content": 0.40,
    "price": 0.25,
    "distance": 0.20,
    "amenity": 0.15,
}

DEFAULT_DISTANCE_SCALE_KM: float = 5.0
COMP02_QUERY_SOFT_WEIGHT_CAP: float = 0.025
COMP03_POS_TIEBREAKER_CAP: float = 0.025
COMP03_POS_TIEBREAKER_STRICT_CAP: float = 0.010
COMP03_NEGATED_PENALTY: float = 0.040

# BC180 WP3 Adaptive Hybrid Guardrails (AUD-180-06)
ADAPTIVE_ML_POSITIVE_TOTAL_CAP: float = 0.020
ADAPTIVE_COMP02_CAP: float = 0.020
ADAPTIVE_COMP03_POS_CAP: float = 0.015
ADAPTIVE_BASE_BAND_EPS: float = 0.025
ADAPTIVE_PRICE_BAND_EPS: float = 0.050
ADAPTIVE_COMP02_MIN_SEM: float = 0.30
ADAPTIVE_COMP02_MIN_SPREAD: float = 0.020

VALID_ABLATION_MODES: Tuple[str, ...] = (
    "sql_filter",
    "content_based",
    "legacy_as_is",
    "hybrid_bc178a",
    "hybrid_bc179",
    "context_aware_hybrid",
    "hybrid_fixed",
    "hybrid_bc180_fixed",
    "hybrid_plus_comp02",
    "hybrid_plus_comp03",
    "hybrid_plus_comp02_comp03",
    "hybrid_plus_both",
    "adaptive_hybrid",
)

# COMP-01: Audited simplex weight profiles W(trip_type) (every profile sums strictly to 1.000000)
TRIP_TYPE_WEIGHT_PROFILES_BC179: Dict[str, Dict[str, float]] = {
    "default": {"content": 0.40, "price": 0.25, "distance": 0.20, "amenity": 0.15},
    "cong_tac": {"content": 0.34, "price": 0.20, "distance": 0.30, "amenity": 0.16},
    "nghi_duong": {"content": 0.44, "price": 0.14, "distance": 0.14, "amenity": 0.28},
    "gia_dinh": {"content": 0.44, "price": 0.22, "distance": 0.14, "amenity": 0.20},
    "cap_doi": {"content": 0.46, "price": 0.14, "distance": 0.16, "amenity": 0.24},
    "nhom_ban": {"content": 0.36, "price": 0.30, "distance": 0.16, "amenity": 0.18},
    "tiet_kiem": {"content": 0.28, "price": 0.46, "distance": 0.14, "amenity": 0.12},
    "luu_tru_dai_ngay": {"content": 0.36, "price": 0.32, "distance": 0.12, "amenity": 0.20},
}

_TRIP_TYPE_ALIASES: Dict[str, str] = {
    "cong tac": "cong_tac",
    "cong_tac": "cong_tac",
    "business": "cong_tac",
    "work": "cong_tac",
    "hoi nghi": "cong_tac",
    "nghi duong": "nghi_duong",
    "nghi_duong": "nghi_duong",
    "leisure": "nghi_duong",
    "vacation": "nghi_duong",
    "resort": "nghi_duong",
    "thu gian": "nghi_duong",
    "gia dinh": "gia_dinh",
    "gia_dinh": "gia_dinh",
    "family": "gia_dinh",
    "cap doi": "cap_doi",
    "cap_doi": "cap_doi",
    "couple": "cap_doi",
    "honeymoon": "cap_doi",
    "trang mat": "cap_doi",
    "nhom ban": "nhom_ban",
    "nhom_ban": "nhom_ban",
    "friends": "nhom_ban",
    "group": "nhom_ban",
    "doan": "nhom_ban",
    "tiet kiem": "tiet_kiem",
    "tiet_kiem": "tiet_kiem",
    "budget": "tiet_kiem",
    "economy": "tiet_kiem",
    "gia re": "tiet_kiem",
    "backpacker": "tiet_kiem",
    "mot minh": "tiet_kiem",
    "mot_minh": "tiet_kiem",
    "solo": "tiet_kiem",
    "luu tru dai ngay": "luu_tru_dai_ngay",
    "luu_tru_dai_ngay": "luu_tru_dai_ngay",
    "dai ngay": "luu_tru_dai_ngay",
    "long stay": "luu_tru_dai_ngay",
    "long_stay": "luu_tru_dai_ngay",
    # Canonical P1..P7 BC178/BC180 persona slugs
    "p1 gia dinh": "gia_dinh",
    "p1_gia_dinh": "gia_dinh",
    "p2 cong tac": "cong_tac",
    "p2_cong_tac": "cong_tac",
    "p3 cap doi": "cap_doi",
    "p3_cap_doi": "cap_doi",
    "p4 di theo nhom": "nhom_ban",
    "p4_di_theo_nhom": "nhom_ban",
    "p4 nhom ban": "nhom_ban",
    "p4_nhom_ban": "nhom_ban",
    "p5 uu tien tiet kiem": "tiet_kiem",
    "p5_uu_tien_tiet_kiem": "tiet_kiem",
    "p5 tiet kiem": "tiet_kiem",
    "p5_tiet_kiem": "tiet_kiem",
    "p6 nghi duong": "nghi_duong",
    "p6_nghi_duong": "nghi_duong",
    "p7 luu tru dai ngay": "luu_tru_dai_ngay",
    "p7_luu_tru_dai_ngay": "luu_tru_dai_ngay",
}

# Soft implicit amenity preferences by trip_type (exact live MariaDB TIENNGHI IDs 1..32; never hard filters!)
TRIP_TYPE_IMPLICIT_AMENITY_IDS: Dict[str, Tuple[int, ...]] = {
    "cong_tac": (1, 20, 22, 24, 27),
    "nghi_duong": (2, 7, 8, 10, 15, 26),
    "gia_dinh": (2, 8, 9, 28),
    "cap_doi": (10, 15, 16, 25, 32),
    "nhom_ban": (1, 2, 4, 25),
    "tiet_kiem": (1, 3, 6),
    "luu_tru_dai_ngay": (1, 12, 20, 22),
}

_JARGON_CLEAN_REGEX = re.compile(
    r"\b(?:AI\s+gợi\s+ý|Hybrid|TF-IDF|NMF|Cosine|SVD|LSA|Score)\b",
    flags=re.IGNORECASE,
)


def resolve_trip_type_profile(trip_type: Optional[str]) -> str:
    """Chuẩn hóa `trip_type` sang khóa cấu hình trọng số `TRIP_TYPE_WEIGHT_PROFILES_BC179`."""
    if not trip_type or not str(trip_type).strip():
        return "default"
    norm = _normalize_text(trip_type).replace("-", " ").strip()
    if norm in _TRIP_TYPE_ALIASES:
        return _TRIP_TYPE_ALIASES[norm]
    underscored = norm.replace(" ", "_")
    if underscored in TRIP_TYPE_WEIGHT_PROFILES_BC179:
        return underscored
    return "default"


def normalize_ablation_mode(ablation_mode: Optional[str]) -> str:
    """Chuẩn hóa chế độ thực thi/đối chứng 9 nhánh BC180 (mặc định `adaptive_hybrid`)."""
    if not ablation_mode or not str(ablation_mode).strip():
        return "adaptive_hybrid"
    cleaned = str(ablation_mode).strip().lower().replace("-", "_")
    if cleaned in VALID_ABLATION_MODES:
        return cleaned
    return "adaptive_hybrid"


def validate_and_normalize_weights(trong_so: Optional[Dict[str, Any]] = None) -> Tuple[bool, Dict[str, float], str]:
    """
    Kiểm tra và chuẩn hóa trọng số 4 tiêu chí (content, price, distance, amenity).
    Chấp nhận tổng bằng 1.0 (tỷ lệ thập phân) hoặc 100.0 (phần trăm); từ chối nếu sai tổng hoặc âm.
    """
    if trong_so is None:
        return True, dict(DEFAULT_HYBRID_WEIGHTS), "ok"

    if not isinstance(trong_so, dict):
        return False, {}, "Trọng số phải là dictionary gồm 4 khóa: content, price, distance, amenity."

    required_keys = ("content", "price", "distance", "amenity")
    parsed: Dict[str, float] = {}
    for k in required_keys:
        if k not in trong_so:
            return False, {}, f"Thiếu trọng số '{k}' trong cấu hình trọng số."
        val = _to_float_or_none(trong_so[k])
        if val is None or val < 0.0:
            return False, {}, f"Trọng số '{k}' không hợp lệ (phải là số >= 0)."
        parsed[k] = float(val)

    total = sum(parsed.values())
    if math.isclose(total, 1.0, abs_tol=1e-6):
        return True, {k: round(v, 6) for k, v in parsed.items()}, "ok"
    if math.isclose(total, 100.0, abs_tol=1e-4):
        return True, {k: round(v / 100.0, 6) for k, v in parsed.items()}, "ok"

    return False, {}, f"Tổng trọng số phải bằng 100% (1.0 hoặc 100), hiện tại đang là {total}."


def _compute_price_score(gia_vnd: float, ngan_sach: Optional[float], min_price: float, max_price: float) -> float:
    """
    Tính Price Score trong [0, 1] dựa trên giá bán thực tế VNĐ từ bảng GIA_PHONG (tương thích ngược BC161..BC178).
    """
    if ngan_sach is not None and ngan_sach > 0:
        if gia_vnd <= ngan_sach:
            return 1.0
        over_ratio = (gia_vnd - ngan_sach) / max(ngan_sach, 1.0)
        return round(max(0.0, 1.0 - 1.5 * over_ratio), 4)

    # Người dùng mới chưa nhập ngân sách: chuẩn hóa min-max trên giá thực tế
    if max_price > min_price:
        score = 1.0 - 0.5 * ((gia_vnd - min_price) / (max_price - min_price))
        return round(min(1.0, max(0.0, score)), 4)
    return 1.0


def _compute_price_score_bc179(
    eval_stay_vnd: float,
    stay_budget_limit: Optional[float],
    min_eval_stay: float,
    max_eval_stay: float,
    savings_sensitive: bool = False,
) -> float:
    """
    BC179 Price Score (`AUD-BC179-05` / `DEF-178A-02`):
    - Khi không có ngân sách: chuẩn hóa tuyến tính đơn điệu giảm theo chi phí kỳ nghỉ.
    - Khi có ngân sách:
      * Với persona nhạy cảm chi phí (`tiet_kiem`, `luu_tru_dai_ngay`, `nhom_ban` hoặc đa phòng),
        thưởng đơn điệu khoản tiết kiệm bên dưới trần ngân sách (`1.0` tại `min_eval_stay` -> `0.84` tại trần).
      * Với cấu hình cân bằng mặc định, giữ `1.0` trong trần ngân sách (tương thích TC04) trong khi
        `ContentBased._build_feature_vectors` đã phân biệt đơn điệu khoản tiết kiệm, và phạt mũ mượt khi vượt trần.
    """
    if stay_budget_limit is not None and stay_budget_limit > 0:
        if eval_stay_vnd <= stay_budget_limit + 1e-6:
            if savings_sensitive and stay_budget_limit > min_eval_stay + 1.0:
                span = max(1.0, min(stay_budget_limit, max_eval_stay) - min_eval_stay)
                rel = min(1.0, max(0.0, (eval_stay_vnd - min_eval_stay) / span))
                return round(1.0 - 0.16 * rel, 4)
            return 1.0
        over_ratio = (eval_stay_vnd - stay_budget_limit) / max(stay_budget_limit, 1.0)
        return round(max(0.0, math.exp(-1.6 * over_ratio)), 4)

    if max_eval_stay > min_eval_stay:
        score = 1.0 - 0.5 * ((eval_stay_vnd - min_eval_stay) / (max_eval_stay - min_eval_stay))
        return round(min(1.0, max(0.0, score)), 4)
    return 1.0


def _compute_distance_score(distance_km: Optional[float], scale_km: float = DEFAULT_DISTANCE_SCALE_KM) -> Optional[float]:
    """
    Chuyển khoảng cách Haversine (km) thành Distance Score trong (0, 1].
    Trả về None nếu không có khoảng cách hợp lệ (tuyệt đối không tạo điểm giả).
    """
    if distance_km is None or distance_km < 0:
        return None
    score = 1.0 / (1.0 + (float(distance_km) / max(0.1, float(scale_km))))
    return round(min(1.0, max(0.0, score)), 4)


def _compute_amenity_score(
    room_amenity_ids: set,
    target_amenity_ids: set,
    total_active_amenities: int,
) -> float:
    """
    Tính Amenity Score trong [0, 1].
    - Khi có tiện nghi mong muốn/bắt buộc: tỷ lệ tiện nghi đáp ứng trên tổng tiện nghi yêu cầu.
    - Khi người dùng mới chưa chọn tiện nghi: chuẩn hóa theo mức độ phong phú tiện nghi của phòng.
    """
    if target_amenity_ids:
        matched = len(room_amenity_ids & target_amenity_ids)
        return round(min(1.0, max(0.0, matched / len(target_amenity_ids))), 4)

    if total_active_amenities > 0:
        return round(min(1.0, max(0.0, len(room_amenity_ids) / total_active_amenities)), 4)
    return 0.0


def _redistribute_weights_without_distance(weights: Dict[str, float]) -> Dict[str, float]:
    """
    Phân bổ lại trọng số Distance theo tỷ lệ cho Content, Price và Amenity
    khi thiếu Distance Score, đảm bảo tổng trọng số áp dụng vẫn bằng 1.0 (100%).
    """
    avail_sum = weights["content"] + weights["price"] + weights["amenity"]
    if avail_sum <= 0:
        return {"content": 0.40 / 0.80, "price": 0.25 / 0.80, "distance": 0.0, "amenity": 0.15 / 0.80}

    return {
        "content": round(weights["content"] / avail_sum, 6),
        "price": round(weights["price"] / avail_sum, 6),
        "distance": 0.0,
        "amenity": round(weights["amenity"] / avail_sum, 6),
    }


def _merge_amenity_token_lists(*sources: Optional[Iterable[Any]]) -> List[Any]:
    out: List[Any] = []
    for src in sources:
        if src is None:
            continue
        if isinstance(src, str):
            parts = [p.strip() for p in src.split(",") if p.strip()]
            out.extend(parts)
        elif isinstance(src, (list, tuple, set)):
            for x in src:
                if x is not None and str(x).strip() != "":
                    out.append(x)
    return out


class HybridRoomRecommender:
    """
    Hệ tư vấn gợi ý phòng kết hợp (Hybrid Recommendation) cho BookingOne.
    Kết hợp 4 tiêu chí chính (Content, Price, Distance, Amenity) cùng trọng số ngữ cảnh `W(trip_type)`
    và tín hiệu ngữ nghĩa mềm `COMP-02` / `COMP-03` có kiểm chứng SHA-256.
    """

    def __init__(
        self,
        catalog_data: Optional[Dict[str, Any]] = None,
        distance_scale_km: float = DEFAULT_DISTANCE_SCALE_KM,
    ) -> None:
        self.catalog_data = catalog_data if catalog_data is not None else load_bookingone_catalog_from_mysql()
        self.content_recommender = ContentBasedRoomRecommender(catalog_data=self.catalog_data)
        self.distance_calculator = HaversineDistanceCalculator(precision=4)
        self.distance_scale_km = float(distance_scale_km)

        # Ánh xạ nhanh tọa độ & tập ID tiện nghi theo Ma_Loai_Phong / Ma_Khach_San từ ContentBasedRoomRecommender
        self._room_index: Dict[int, Dict[str, Any]] = {
            r["_ma_loai_phong"]: r for r in self.content_recommender.rooms
        }
        self._dir_hotel_index: Dict[int, Dict[str, Any]] = {
            h["_ma_khach_san"]: h for h in self.content_recommender.directory_reference_hotels
        }
        for h in getattr(self.content_recommender, "unverified_capacity_reference_hotels", []):
            self._dir_hotel_index.setdefault(h["_ma_khach_san"], h)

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
        vi_do_diem_den: Any = None,
        kinh_do_diem_den: Any = None,
        tinh_thanh: Optional[str] = None,
        trong_so: Optional[Dict[str, Any]] = None,
        top_k: int = 5,
        che_do: str = "bookable",
        reference_today: Optional[str] = None,
        loai_hinh: Optional[str] = None,
        strict_budget: bool = False,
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
        target_hotel_ids: Optional[Any] = None,
        trip_type: Optional[str] = None,
        budget_includes_tax: bool = False,
        soft_preferences: Optional[Iterable[Any]] = None,
        free_text_intent: Optional[str] = None,
        ablation_mode: str = "adaptive_hybrid",
    ) -> Dict[str, Any]:
        """
        Gợi ý Top-N phương án phòng / tổ hợp phòng theo điểm tổng hợp Hybrid giảm dần,
        tích hợp Thuật toán tối ưu tổ hợp phòng `K_min..K_max`, ngân sách đa phạm vi + thuế/phí,
        trọng số thích ứng `W(trip_type)` và tín hiệu ngữ nghĩa mềm `COMP-02` / `COMP-03` (Adaptive Hybrid BC180).
        """
        eff_ablation = normalize_ablation_mode(ablation_mode)
        is_sql_only_mode = (eff_ablation == "sql_filter")
        is_content_only_mode = (eff_ablation == "content_based")
        is_legacy_mode = eff_ablation in ("legacy_as_is", "hybrid_bc178a")
        is_adaptive_mode = (eff_ablation == "adaptive_hybrid")
        use_trip_profile = eff_ablation in ("adaptive_hybrid", "context_aware_hybrid", "hybrid_bc179")
        use_comp02 = eff_ablation in (
            "hybrid_plus_comp02",
            "hybrid_plus_comp02_comp03",
            "hybrid_plus_both",
            "context_aware_hybrid",
            "hybrid_bc179",
            "adaptive_hybrid",
        )
        use_comp03 = eff_ablation in (
            "hybrid_plus_comp03",
            "hybrid_plus_comp02_comp03",
            "hybrid_plus_both",
            "context_aware_hybrid",
            "hybrid_bc179",
            "adaptive_hybrid",
        )
        profile_key = resolve_trip_type_profile(trip_type) if use_trip_profile else "default"

        if trong_so is not None:
            w_ok, base_weights, w_err = validate_and_normalize_weights(trong_so)
            if not w_ok:
                return {
                    "hop_le": False,
                    "ma_loi": "invalid_weights",
                    "thong_bao": w_err,
                    "goi_y": [],
                    "tong_ung_vien_ban_dau": len(self.content_recommender.rooms),
                    "so_ung_vien_hop_le": 0,
                }
        else:
            base_weights = dict(TRIP_TYPE_WEIGHT_PROFILES_BC179.get(profile_key, DEFAULT_HYBRID_WEIGHTS))

        # Kiểm tra tọa độ điểm đến (cho phép để trống cả hai; từ chối nếu nhập sai định dạng/vượt biên)
        dest_has_input = (
            (vi_do_diem_den is not None and str(vi_do_diem_den).strip() != "")
            or (kinh_do_diem_den is not None and str(kinh_do_diem_den).strip() != "")
        )
        dest_valid = False
        dest_warning = None
        if dest_has_input:
            dest_check = kiem_tra_toa_do(vi_do_diem_den, kinh_do_diem_den)
            if not dest_check["hop_le"]:
                dest_warning = f"Tọa độ điểm đến không hợp lệ ({dest_check['thong_bao']}); bỏ qua tiêu chí khoảng cách."
            else:
                dest_valid = True

        # Ghép văn bản mô tả ý định tự do (free_text_intent + trip_description) cho COMP-03 & COMP-02
        text_parts = [
            str(x).strip()
            for x in (free_text_intent, trip_description)
            if x is not None and str(x).strip() != ""
        ]
        combined_intent_text = ". ".join(text_parts)

        hamos_mgr = get_hamos_runtime_manager()
        comp03_invoked = False
        comp03_pos_ids: Set[int] = set()
        comp03_sup_ids: Set[int] = set()
        comp03_indifferent_ids: Set[int] = set()
        comp03_avoid_ids: Set[int] = set()
        comp03_hard_req_hints: List[int] = []
        comp03_hard_req_chips: List[Dict[str, Any]] = []
        comp03_pos_labels: List[str] = []
        comp03_neg_labels: List[str] = []
        comp02_query_text = combined_intent_text
        exp_info = extract_experiential_intent_tokens(combined_intent_text) if combined_intent_text else {
            "tokens": [],
            "token_count": 0,
            "has_substantive_experiential_intent": False,
        }
        has_substantive_exp = bool(exp_info.get("has_substantive_experiential_intent", False))

        if use_comp03 and combined_intent_text:
            c3_res = hamos_mgr.parse_vietnamese_soft_intent(combined_intent_text)
            comp03_invoked = bool(
                c3_res.get("invoked")
                and (
                    c3_res.get("nmf_used")
                    or c3_res.get("positive_tiennghi_ids")
                    or c3_res.get("suppressed_tiennghi_ids")
                    or c3_res.get("avoid_tiennghi_ids")
                )
            )
            valid_am_set = set(self.content_recommender.amenities_by_id.keys())
            comp03_pos_ids = {int(a) for a in c3_res.get("positive_tiennghi_ids", []) if int(a) in valid_am_set}
            comp03_sup_ids = {int(a) for a in c3_res.get("suppressed_tiennghi_ids", []) if int(a) in valid_am_set}
            comp03_indifferent_ids = {int(a) for a in c3_res.get("indifferent_tiennghi_ids", []) if int(a) in valid_am_set}
            comp03_avoid_ids = {int(a) for a in c3_res.get("avoid_tiennghi_ids", []) if int(a) in valid_am_set}
            comp03_hard_req_hints = [int(a) for a in c3_res.get("explicit_hard_request_hints", []) if int(a) in valid_am_set]
            comp03_hard_req_chips = list(c3_res.get("hard_requirement_confirmation_chips") or [])
            comp03_pos_labels = list(c3_res.get("positive_aspects_vi") or [])
            comp03_neg_labels = list(c3_res.get("negated_aspects_vi") or [])
            pos_q = str(c3_res.get("positive_text") or "").strip()
            comp02_query_text = pos_q
            if "has_substantive_experiential_intent" in c3_res:
                has_substantive_exp = bool(c3_res["has_substantive_experiential_intent"])

        # [BC179 W3B + BC180 WP3] 4-Way Intent Separation:
        # 1) indifferent_amenity_ids -> 0.0 neutral (excluded from positive boost ONLY, NEVER penalized!)
        # 2) explicit_avoid_amenity_ids -> -0.04 soft penalty + excluded from positive boost!
        # 3) soft_positive_tiennghi_ids -> bounded tie-breaker ONLY (gated by adaptive_hybrid)
        # 4) explicit_hard_request_hints -> surfaced as confirmation chips ONLY (NEVER mutates SQL filters!)
        explicit_soft_tokens = _merge_amenity_token_lists(tien_nghi_mong_muon, soft_preferences)
        explicit_des_ids, _ = self.content_recommender._resolve_amenity_tokens(explicit_soft_tokens)
        comp03_pos_eff_ids: Set[int] = comp03_pos_ids - comp03_sup_ids
        comp03_negated_ids: Set[int] = set(comp03_avoid_ids)

        effective_des_ids = explicit_des_ids - comp03_sup_ids
        effective_soft_names = [
            self.content_recommender.amenities_by_id[aid]
            for aid in sorted(effective_des_ids)
            if aid in self.content_recommender.amenities_by_id
        ]

        # Bước 1 & 2: Tái sử dụng ContentBasedRoomRecommender để lọc điều kiện cứng + giải tổ hợp + phân giải địa danh TRƯỚC xếp hạng
        total_rooms_cap = max(1000, len(self.content_recommender.rooms) * 4)
        cb_res = self.content_recommender.recommend(
            ngay_nhan=ngay_nhan,
            ngay_tra=ngay_tra,
            so_nguoi_lon=so_nguoi_lon,
            so_tre_em=so_tre_em,
            so_phong=so_phong,
            ngan_sach=ngan_sach,
            tien_nghi_mong_muon=effective_soft_names if not is_legacy_mode else tien_nghi_mong_muon,
            tien_nghi_bat_buoc=tien_nghi_bat_buoc,
            tinh_thanh=tinh_thanh,
            top_k=total_rooms_cap,
            che_do=che_do,
            reference_today=reference_today,
            loai_hinh=loai_hinh,
            strict_budget=strict_budget,
            vi_do_diem_den=vi_do_diem_den if dest_valid else None,
            kinh_do_diem_den=kinh_do_diem_den if dest_valid else None,
            ban_kinh_km=ban_kinh_km,
            bookable_only=bookable_only,
            bed_types=bed_types,
            bed_mode=bed_mode,
            rooms_mode=rooms_mode,
            budget_scope=budget_scope,
            landmark_id=landmark_id,
            landmark_slug=landmark_slug,
            landmark_query=landmark_query,
            trip_description=trip_description,
            include_directory_hotels=include_directory_hotels,
            include_conditional_fit=include_conditional_fit,
            include_unknown_capacity=include_unknown_capacity,
            target_hotel_ids=target_hotel_ids,
            budget_includes_tax=bool(budget_includes_tax) and (not is_legacy_mode),
            skip_diversity_pruning=(not is_legacy_mode),
            ablation_mode=eff_ablation,
        )

        if not cb_res.get("hop_le"):
            return cb_res

        landmark_resolved = cb_res.get("landmark_resolved")
        eff_dest_lat = vi_do_diem_den if dest_valid else cb_res.get("effective_dest_lat")
        eff_dest_lng = kinh_do_diem_den if dest_valid else cb_res.get("effective_dest_lng")
        if not dest_valid and eff_dest_lat is not None and eff_dest_lng is not None:
            lm_chk = kiem_tra_toa_do(eff_dest_lat, eff_dest_lng)
            if lm_chk["hop_le"]:
                dest_valid = True

        solver_info = cb_res.get("solver_info") or {
            "name_vi": SOLVER_NAME_VI,
            "is_ml_prediction": False,
            "rooms_mode": rooms_mode,
            "multi_room_combos_evaluated": 0,
        }

        adaptive_regime = (
            "regime_b_experiential_tiebreaker"
            if (is_adaptive_mode and (has_substantive_exp or bool(comp03_avoid_ids)))
            else ("regime_a_structured_bypass" if is_adaptive_mode else eff_ablation)
        )
        runtime_models_used: Dict[str, Any] = {
            "ablation_mode": eff_ablation,
            "adaptive_regime": adaptive_regime,
            "has_substantive_experiential_intent": has_substantive_exp,
            "experiential_token_count": int(exp_info.get("token_count") or 0),
            "experiential_tokens": list(exp_info.get("tokens") or []),
            "trip_type_requested": str(trip_type).strip() if (trip_type and str(trip_type).strip()) else None,
            "trip_type_profile": profile_key,
            "comp02_enabled": use_comp02,
            "comp02_invoked": False,
            "comp02_bonus_cap": ADAPTIVE_COMP02_CAP if is_adaptive_mode else COMP02_QUERY_SOFT_WEIGHT_CAP,
            "comp03_enabled": use_comp03,
            "comp03_invoked": comp03_invoked,
            "comp03_positive_aspects": comp03_pos_labels,
            "comp03_positive_amenity_ids": sorted(comp03_pos_eff_ids),
            "comp03_negated_aspects": comp03_neg_labels,
            "comp03_suppressed_amenity_ids": sorted(comp03_sup_ids),
            "comp03_indifferent_amenity_ids": sorted(comp03_indifferent_ids),
            "comp03_explicit_avoid_amenity_ids": sorted(comp03_avoid_ids),
            "comp03_explicit_hard_request_hints": comp03_hard_req_hints,
            "comp03_hard_request_confirmation_chips": comp03_hard_req_chips,
            "comp03_pos_tiebreaker_cap": ADAPTIVE_COMP03_POS_CAP if is_adaptive_mode else COMP03_POS_TIEBREAKER_CAP,
            "comp03_pos_tiebreaker_strict_cap": COMP03_POS_TIEBREAKER_STRICT_CAP,
            "comp03_negated_penalty": COMP03_NEGATED_PENALTY,
            "adaptive_combined_ml_positive_cap": ADAPTIVE_ML_POSITIVE_TOTAL_CAP if is_adaptive_mode else None,
            "attribution": HAMOS_ATTRIBUTION,
        }

        cb_items = cb_res.get("goi_y", [])
        if not cb_items:
            diag_zero = cb_res.get("zero_match_diagnostics")
            return {
                "hop_le": True,
                "ma_loi": "no_candidates",
                "che_do_goi_y": cb_res.get("che_do_goi_y", che_do),
                "silent_fallback_applied": bool(cb_res.get("silent_fallback_applied", False)),
                "pre_radius_candidate_count": int(cb_res.get("pre_radius_candidate_count", 0) or 0),
                "thong_bao": cb_res.get("thong_bao", "Không có phòng phù hợp."),
                "thuat_toan": "Hybrid Recommendation (Content-Based + Price + Haversine Distance + Amenity)",
                "solver_info": solver_info,
                "landmark_resolved": landmark_resolved,
                "effective_dest_lat": eff_dest_lat,
                "effective_dest_lng": eff_dest_lng,
                "effective_radius_km": cb_res.get("effective_radius_km"),
                "trong_so_cau_hinh": base_weights,
                "trip_type_profile": profile_key,
                "runtime_models_used": runtime_models_used,
                "budget_scope_used": cb_res.get("budget_scope_used", budget_scope),
                "budget_includes_tax": bool(budget_includes_tax),
                "tax_fee_applied": cb_res.get("tax_fee_applied"),
                "co_diem_den_hop_le": dest_valid,
                "canh_bao_toa_do": dest_warning,
                "so_dem": cb_res.get("so_dem", 0),
                "tong_ung_vien_ban_dau": cb_res.get("tong_ung_vien_ban_dau", 0),
                "so_ung_vien_hop_le": 0,
                "goi_y": [],
                "loai_bo_chi_tiet": cb_res.get("loai_bo_chi_tiet", []),
                "zero_match_diagnostics": diag_zero,
            }

        # Tính tín hiệu ngữ nghĩa mềm COMP-02 khi có văn bản mô tả dương tính
        # (trong adaptive_hybrid chỉ kích hoạt khi có ý định trải nghiệm thực sự >= 2 token)
        comp02_room_scores: Dict[int, float] = {}
        comp02_active_weight = 0.0
        comp02_should_run = use_comp02 and bool(comp02_query_text) and ((not is_adaptive_mode) or has_substantive_exp)
        if comp02_should_run:
            cand_lp_ids: Set[int] = set()
            for c_it in cb_items:
                c_lp = _to_int_or_none(c_it.get("ma_loai_phong"))
                if c_lp is not None and c_lp > 0:
                    cand_lp_ids.add(c_lp)
                for al_it in (c_it.get("rooms_allocated") or []):
                    a_lp = _to_int_or_none(al_it.get("room_type_id"))
                    if a_lp is not None and a_lp > 0:
                        cand_lp_ids.add(a_lp)
            comp02_room_scores, c2_used = hamos_mgr.score_query_to_rooms(
                positive_query_text=comp02_query_text,
                room_ids=sorted(cand_lp_ids),
                content_recommender=self.content_recommender,
            )
            max_c2 = max(comp02_room_scores.values(), default=0.0)
            if c2_used and max_c2 > 0.02:
                comp02_active_weight = ADAPTIVE_COMP02_CAP if is_adaptive_mode else COMP02_QUERY_SOFT_WEIGHT_CAP
                runtime_models_used["comp02_invoked"] = True

        budget_val = _to_float_or_none(ngan_sach) if ngan_sach is not None and str(ngan_sach).strip() != "" else None
        so_dem_stay = max(1, _to_int_or_none(cb_res.get("so_dem")) or 1)
        scope_norm = _normalize_text(budget_scope or "per_room_night")
        eff_tax_flag = bool(budget_includes_tax) and (not is_legacy_mode)
        savings_sensitive = (not is_legacy_mode) and (
            profile_key in ("tiet_kiem", "luu_tru_dai_ngay", "nhom_ban")
            or _normalize_text(rooms_mode) == "auto"
            or (_to_int_or_none(so_phong) or 1) >= 2
        )

        def _item_eval_stay_cost(item_row: Dict[str, Any]) -> Optional[float]:
            if is_legacy_mode:
                if item_row.get("gia_thuc_te_vnd") is None:
                    return None
                return float(item_row.get("tong_tien_du_kien_vnd") or item_row["gia_thuc_te_vnd"])
            raw_st = _to_float_or_none(item_row.get("tong_tien_du_kien_vnd"))
            if raw_st is None and item_row.get("gia_thuc_te_vnd") is not None:
                raw_st = float(item_row["gia_thuc_te_vnd"])
            if raw_st is None:
                raw_st = _to_float_or_none(item_row.get("reference_stay_total_vnd"))
            if raw_st is None or raw_st <= 0:
                return None
            return compute_evaluated_stay_cost_vnd(
                raw_st,
                eff_tax_flag,
                float(item_row.get("total_tax_fee_pct") or 0.0),
            )

        stay_totals = [p for p in (_item_eval_stay_cost(it) for it in cb_items) if p is not None]
        min_stay_price = min(stay_totals) if stay_totals else 0.0
        max_stay_price = max(stay_totals) if stay_totals else 0.0

        req_ids, _ = self.content_recommender._resolve_amenity_tokens(tien_nghi_bat_buoc)
        if is_legacy_mode:
            des_ids, _ = self.content_recommender._resolve_amenity_tokens(tien_nghi_mong_muon)
            target_am_ids = req_ids | des_ids
        else:
            target_am_ids = req_ids | effective_des_ids
        total_active_am = len(self.content_recommender.all_amenity_ids)

        weights_no_dist = _redistribute_weights_without_distance(base_weights)

        hybrid_items: List[Dict[str, Any]] = []
        for it in cb_items:
            lp_id = _to_int_or_none(it.get("ma_loai_phong"))
            ks_id = _to_int_or_none(it.get("ma_khach_san")) or 0
            if lp_id is not None and lp_id in self._room_index:
                room_raw = self._room_index[lp_id]
            else:
                room_raw = self._dir_hotel_index.get(ks_id, {})

            content_score = round(min(1.0, max(0.0, float(it["diem_tuong_dong"]))), 4)
            item_rooms_cnt = max(1, _to_int_or_none(it.get("rooms_count")) or (_to_int_or_none(so_phong) or 1))
            if budget_val is not None and budget_val > 0:
                item_stay_budget = _strict_budget_limit_total_stay(budget_val, scope_norm, item_rooms_cnt, so_dem_stay)
            else:
                item_stay_budget = None

            item_eval_stay = _item_eval_stay_cost(it)
            if item_eval_stay is None:
                price_score = None
            elif is_legacy_mode:
                price_score = _compute_price_score(item_eval_stay, item_stay_budget, min_stay_price, max_stay_price)
            else:
                # BC181 Official FE05 Rule: under per_room_night, evaluate over-budget compliance against
                # max_individual_room_night_eval_vnd (max across all rooms and nights) <= B, while retaining
                # stay_total savings comparison among compliant combos.
                over_per_rn_eval: Optional[float] = None
                if budget_val is not None and budget_val > 0 and _is_per_room_night_scope(scope_norm):
                    raw_max_rn = _to_float_or_none(it.get("max_individual_room_night_vnd"))
                    if raw_max_rn is None:
                        alloc_maxes = [
                            p_val
                            for p_val in (
                                _to_float_or_none(a.get("max_night_price_vnd"))
                                or _to_float_or_none(a.get("nightly_price_vnd"))
                                or _to_float_or_none(a.get("reference_price_vnd"))
                                for a in (it.get("rooms_allocated") or [])
                            )
                            if p_val is not None and p_val > 0
                        ]
                        raw_max_rn = max(alloc_maxes) if alloc_maxes else (
                            _to_float_or_none(it.get("gia_thuc_te_vnd"))
                            or _to_float_or_none(it.get("gia_tham_khao_vnd"))
                        )
                    if raw_max_rn is not None and raw_max_rn > 0:
                        eval_max_rn = compute_evaluated_stay_cost_vnd(
                            raw_max_rn,
                            eff_tax_flag,
                            float(it.get("total_tax_fee_pct") or 0.0),
                        )
                        if eval_max_rn is not None and eval_max_rn > budget_val + 1e-6:
                            over_per_rn_eval = eval_max_rn
                if over_per_rn_eval is not None and budget_val is not None:
                    price_score = _compute_price_score_bc179(
                        over_per_rn_eval,
                        budget_val,
                        min_stay_price,
                        max_stay_price,
                        savings_sensitive=False,
                    )
                else:
                    price_score = _compute_price_score_bc179(
                        item_eval_stay,
                        item_stay_budget,
                        min_stay_price,
                        max_stay_price,
                        savings_sensitive=savings_sensitive or (item_rooms_cnt >= 2),
                    )

            # Đối với tổ hợp nhiều phòng, tập tiện nghi được tính từ union phòng trong tổ hợp (hoặc phòng đơn)
            if it.get("rooms_allocated") and len(it["rooms_allocated"]) > 1:
                combo_am_ids = set()
                for alloc in it["rooms_allocated"]:
                    a_rid = _to_int_or_none(alloc.get("room_type_id"))
                    if a_rid is not None and a_rid in self._room_index:
                        combo_am_ids |= self._room_index[a_rid].get("_amenity_ids", set())
                room_am_ids = combo_am_ids if combo_am_ids else room_raw.get("_amenity_ids", set())
            else:
                room_am_ids = room_raw.get("_amenity_ids", set())
            # [BC182 RCA-2] Exclude explicitly avoided amenities from amenity_score so avoided amenities never inflate S_amenity
            clean_room_am_ids = (
                room_am_ids - comp03_negated_ids
                if (use_comp03 and comp03_negated_ids)
                else room_am_ids
            )
            amenity_score = _compute_amenity_score(clean_room_am_ids, target_am_ids, total_active_am)

            # [BC173 Priority 6 Geo Honesty] Không tính khoảng cách Haversine giả 0.0 km cho khách sạn có tọa độ ước lượng tâm tỉnh/thành (Toa_Do_Uoc_Luong = 1)
            is_estimated_coords = bool(
                it.get("_toa_do_uoc_luong")
                or room_raw.get("_toa_do_uoc_luong")
                or (_to_int_or_none(room_raw.get("Toa_Do_Uoc_Luong")) or 0) == 1
            )
            coord_accuracy = str(
                it.get("_muc_do_chinh_xac_toa_do")
                or room_raw.get("_muc_do_chinh_xac_toa_do")
                or room_raw.get("Muc_Do_Chinh_Xac_Toa_Do")
                or ("tinh_thanh" if is_estimated_coords else "chua_xac_minh")
            ).strip()

            hotel_lat = it.get("_vi_do") if it.get("_vi_do") is not None else room_raw.get("Vi_Do")
            hotel_lng = it.get("_kinh_do") if it.get("_kinh_do") is not None else room_raw.get("Kinh_Do")

            # Tính khoảng cách Haversine từ module tinh_khoang_cach.py (chỉ khi đủ tọa độ xác minh và KHÔNG phải tọa độ ước lượng)
            dist_km: Optional[float] = None
            distance_score: Optional[float] = None
            if dest_valid and not is_estimated_coords:
                dist_km = self.distance_calculator.calculate_distance(
                    vi_do_diem_den=eff_dest_lat,
                    kinh_do_diem_den=eff_dest_lng,
                    vi_do_khach_san=hotel_lat,
                    kinh_do_khach_san=hotel_lng,
                    raise_on_error=False,
                )
                if dist_km is not None:
                    distance_score = _compute_distance_score(dist_km, self.distance_scale_km)

            # Chọn trọng số áp dụng: phân bổ lại trọng số của thành phần thiếu (Distance và/hoặc Price), KHÔNG thưởng điểm giả
            scores_avail = {"content": content_score, "amenity": amenity_score}
            if price_score is not None:
                scores_avail["price"] = price_score
            if distance_score is not None:
                scores_avail["distance"] = distance_score

            if price_score is not None and distance_score is not None:
                eff_weights = dict(base_weights)
                dist_note = f"Cách điểm đến {round(dist_km, 2)} km theo đường chim bay (Haversine, R=6371 km từ tọa độ tham chiếu; Distance Score={distance_score:.4f})"
            elif price_score is not None and distance_score is None:
                eff_weights = dict(weights_no_dist)
                if is_estimated_coords:
                    dist_note = "Khách sạn chỉ có tọa độ ước lượng theo khu vực/tỉnh thành (Toa_Do_Uoc_Luong=1; không tính khoảng cách Haversine giả, đã phân bổ lại trọng số)"
                elif not dest_valid:
                    dist_note = "Chưa có tọa độ điểm đến hợp lệ (đã phân bổ lại trọng số Distance cho Content/Price/Amenity)"
                else:
                    dist_note = "Khách sạn chưa có tọa độ tham chiếu (không tính điểm khoảng cách giả, đã phân bổ lại trọng số)"
            else:
                avail_sum = sum(base_weights[k] for k in scores_avail)
                eff_weights = {k: (round(base_weights[k] / avail_sum, 6) if (k in scores_avail and avail_sum > 0) else 0.0) for k in base_weights}
                if distance_score is not None:
                    dist_note = f"Cách điểm đến {round(dist_km, 2)} km theo đường chim bay (Haversine, R=6371 km từ tọa độ tham chiếu; Distance Score={distance_score:.4f})"
                elif is_estimated_coords:
                    dist_note = "Khách sạn tham khảo có tọa độ ước lượng theo khu vực/tỉnh thành (Toa_Do_Uoc_Luong=1; không tính khoảng cách 0.0 km giả, đã phân bổ lại trọng số cho Content/Amenity)"
                else:
                    dist_note = "Khách sạn tham khảo — chỉ gửi yêu cầu tư vấn/xác nhận, chưa có giá cố định hoặc tọa độ điểm đến (đã phân bổ lại trọng số cho Content/Amenity)"

            if is_sql_only_mode:
                base_hybrid_score = 1.0
            elif is_content_only_mode:
                base_hybrid_score = content_score
            else:
                base_hybrid_score = sum(eff_weights[k] * scores_avail[k] for k in scores_avail)

            # [BC179 W3B + BC180 WP3] Bounded secondary tie-breakers:
            # - COMP-02 / COMP-03 positive tie-breakers (in adaptive_hybrid, deferred to post-band pass below!)
            # - COMP-03 explicit avoidance ALWAYS active (-0.040); indifferent ALWAYS neutral (0.000)
            comp02_sem_val: Optional[float] = None
            comp02_bonus: float = 0.0
            if comp02_active_weight > 0.0:
                if it.get("rooms_allocated"):
                    sem_vals = [
                        comp02_room_scores.get(_to_int_or_none(al.get("room_type_id")) or -1, 0.0)
                        for al in it["rooms_allocated"]
                    ]
                    comp02_sem_val = round(sum(sem_vals) / float(max(1, len(sem_vals))), 4) if sem_vals else 0.0
                elif lp_id is not None:
                    comp02_sem_val = round(float(comp02_room_scores.get(lp_id, 0.0)), 4)
                else:
                    comp02_sem_val = 0.0
                if not is_adaptive_mode:
                    comp02_bonus = round(
                        min(COMP02_QUERY_SOFT_WEIGHT_CAP, comp02_active_weight * max(0.0, min(1.0, comp02_sem_val))),
                        6,
                    )

            comp03_pos_bonus: float = 0.0
            comp03_pos_raw: float = 0.0
            comp03_neg_penalty: float = 0.0
            if use_comp03 and combined_intent_text:
                if comp03_pos_eff_ids:
                    pos_hits = room_am_ids & comp03_pos_eff_ids
                    if pos_hits:
                        pos_ratio = len(pos_hits) / float(len(comp03_pos_eff_ids))
                        is_strict_or_multi = (
                            bool(strict_budget)
                            or (item_rooms_cnt >= 2)
                            or bool(it.get("is_multi_room_combo"))
                        )
                        c3_pos_cap = (
                            COMP03_POS_TIEBREAKER_STRICT_CAP
                            if is_strict_or_multi
                            else (ADAPTIVE_COMP03_POS_CAP if is_adaptive_mode else COMP03_POS_TIEBREAKER_CAP)
                        )
                        comp03_pos_raw = round(min(c3_pos_cap, c3_pos_cap * pos_ratio), 6)
                        if not is_adaptive_mode:
                            comp03_pos_bonus = comp03_pos_raw
                if comp03_negated_ids:
                    avoid_hits = len(room_am_ids & comp03_negated_ids)
                    if avoid_hits >= 1:
                        # [BC182 RCA-2] Scale explicit-avoid penalty by distinct avoided hits: 1->0.06, 2->0.09, 3+->0.12
                        comp03_neg_penalty = round(min(0.12, 0.06 + 0.03 * (avoid_hits - 1)), 4)

            final_score = base_hybrid_score + comp02_bonus + comp03_pos_bonus - comp03_neg_penalty
            final_score = round(min(1.0, max(0.0, final_score)), 4)

            price_str = f"{price_score:.4f}" if price_score is not None else "N/A"
            c2_dbg = f", COMP02={comp02_sem_val:.4f}(+{comp02_bonus:.4f})" if comp02_sem_val is not None else ""
            c3_dbg = (
                f", COMP03=+{comp03_pos_bonus:.4f}/-{comp03_neg_penalty:.4f}"
                if (comp03_pos_bonus > 0.0 or comp03_neg_penalty > 0.0)
                else ""
            )
            giai_thich_ky_thuat = (
                f"{it['ly_do_goi_y']} "
                f"Điểm Hybrid={final_score:.4f} "
                f"[Mode={eff_ablation}, Profile={profile_key}, Content={content_score:.4f} (w={eff_weights['content']:.2f}), "
                f"Price={price_str} (w={eff_weights['price']:.2f}), "
                f"Distance={f'{distance_score:.4f}' if distance_score is not None else 'N/A'} (w={eff_weights['distance']:.2f}), "
                f"Amenity={amenity_score:.4f} (w={eff_weights['amenity']:.2f}){c2_dbg}{c3_dbg}]. "
                f"{dist_note}."
            )

            public_reasons: List[str] = list(it.get("public_reasons") or [])
            if use_comp03 and comp03_pos_eff_ids and (room_am_ids & comp03_pos_eff_ids) and ((not is_adaptive_mode) or has_substantive_exp):
                matched_pos_names = [
                    self.content_recommender.amenities_by_id[aid]
                    for aid in sorted(room_am_ids & comp03_pos_eff_ids)
                    if aid in self.content_recommender.amenities_by_id
                ][:2]
                if matched_pos_names:
                    public_reasons.append(f"Đáp ứng mong muốn: {', '.join(matched_pos_names)}")
            if dist_km is not None and not is_estimated_coords:
                km_round = round(float(dist_km), 1)
                lm_name = str(landmark_resolved.get("name") or "") if isinstance(landmark_resolved, dict) else ""
                dest_lbl = lm_name if lm_name else "điểm chọn"
                km_txt = f"Ngay gần {dest_lbl}" if km_round <= 0.1 else f"Cách {dest_lbl} {f'{km_round:.1f}'.replace('.', ',')} km"
                public_reasons.append(km_txt)
            dedup_reasons: List[str] = []
            for r_txt in public_reasons:
                r_clean = _JARGON_CLEAN_REGEX.sub("", str(r_txt)).strip().rstrip(".")
                if r_clean and r_clean not in dedup_reasons:
                    dedup_reasons.append(r_clean)
            dedup_reasons = dedup_reasons[:5]
            ly_do_khach_hang = " · ".join(dedup_reasons) if dedup_reasons else _JARGON_CLEAN_REGEX.sub("", str(it.get("ly_do_goi_y") or "")).strip()

            enriched = dict(it)
            for internal_k in ("_vi_do", "_kinh_do", "_toa_do_uoc_luong", "_muc_do_chinh_xac_toa_do"):
                enriched.pop(internal_k, None)
            enriched.update({
                "_adaptive_base_score": base_hybrid_score,
                "_adaptive_tie_base": base_hybrid_score - comp03_neg_penalty,
                "_adaptive_comp03_pos_raw": comp03_pos_raw,
                "diem_tong_hop": final_score,
                "diem_thanh_phan": {
                    "content_score": content_score,
                    "price_score": price_score,
                    "distance_score": distance_score,
                    "amenity_score": amenity_score,
                    "semantic_score_comp02": comp02_sem_val,
                    "comp02_bonus": comp02_bonus,
                    "comp03_pos_bonus": comp03_pos_bonus,
                    "comp03_neg_penalty": comp03_neg_penalty,
                },
                "trong_so_ap_dung": eff_weights,
                "khoang_cach_km": round(dist_km, 2) if dist_km is not None else None,
                "loai_khoang_cach": "haversine_straight_line" if dist_km is not None else None,
                "nhan_loai_khoang_cach": HAVERSINE_DISTANCE_LABEL_VI if dist_km is not None else None,
                "co_toa_do_xac_minh": (distance_score is not None) and (not is_estimated_coords),
                "toa_do_uoc_luong": is_estimated_coords,
                "muc_do_chinh_xac_toa_do": coord_accuracy,
                "public_reasons": dedup_reasons,
                "ly_do_khach_hang": ly_do_khach_hang,
                "giai_thich_ket_hop": ly_do_khach_hang,
                "giai_thich_ky_thuat": giai_thich_ky_thuat,
            })
            hybrid_items.append(enriched)

        # [BC180 WP3 Adaptive Hybrid Tie-Band Pass]
        # Apply bounded COMP-02 / COMP-03 positive tie-breaker (total <= +0.020) ONLY when:
        # 1) has_substantive_experiential_intent == True
        # 2) Candidate sits within equal hard/price tie-band (|Δbase| <= 0.025, |Δprice| <= 0.05)
        # 3) For COMP-02: max_sem >= 0.30 AND spread >= 0.020 across the band
        if is_adaptive_mode and hybrid_items:
            if has_substantive_exp:
                tier_groups: Dict[Tuple[int, bool], List[Dict[str, Any]]] = {}
                for item in hybrid_items:
                    tk = (int(item.get("capacity_fit_rank") or 1), bool(item.get("co_the_dat_ngay")))
                    tier_groups.setdefault(tk, []).append(item)

                for _tk, grp in tier_groups.items():
                    # [BC182 RCA-2] Anchor tie-band on post-penalty score (base_hybrid_score - comp03_neg_penalty)
                    # so avoid-violating rooms NEVER hijack the tie-band anchor and starve clean rooms of positive tie-breakers
                    anchor_item = max(grp, key=lambda x: float(x["_adaptive_tie_base"]))
                    anchor_base = float(anchor_item["_adaptive_tie_base"])
                    anchor_price = anchor_item["diem_thanh_phan"].get("price_score")

                    in_band: List[Dict[str, Any]] = []
                    for item in grp:
                        b_val = float(item["_adaptive_tie_base"])
                        p_val = item["diem_thanh_phan"].get("price_score")
                        base_ok = (anchor_base - b_val) <= ADAPTIVE_BASE_BAND_EPS + 1e-9
                        price_ok = (
                            p_val is None
                            or anchor_price is None
                            or (float(anchor_price) - float(p_val)) <= ADAPTIVE_PRICE_BAND_EPS + 1e-9
                        )
                        if base_ok and price_ok:
                            in_band.append(item)

                    band_sems = [
                        float(x["diem_thanh_phan"]["semantic_score_comp02"])
                        for x in in_band
                        if x["diem_thanh_phan"].get("semantic_score_comp02") is not None
                    ]
                    max_sem = max(band_sems) if band_sems else 0.0
                    min_sem = min(band_sems) if band_sems else 0.0
                    sem_spread = max_sem - min_sem
                    comp02_band_ok = (
                        comp02_active_weight > 0.0
                        and len(band_sems) >= 1
                        and max_sem >= ADAPTIVE_COMP02_MIN_SEM
                        and sem_spread >= ADAPTIVE_COMP02_MIN_SPREAD
                    )
                    if not comp02_band_ok:
                        runtime_models_used["comp02_invoked"] = False

                    for item in in_band:
                        dtp = item["diem_thanh_phan"]
                        b_val = float(item["_adaptive_base_score"])
                        c2_b = 0.0
                        if comp02_band_ok and dtp.get("semantic_score_comp02") is not None:
                            s_val = max(0.0, min(1.0, float(dtp["semantic_score_comp02"])))
                            c2_b = round(min(ADAPTIVE_COMP02_CAP, ADAPTIVE_COMP02_CAP * s_val), 6)
                        c3_b = float(item["_adaptive_comp03_pos_raw"])
                        total_pos = c2_b + c3_b
                        if total_pos > ADAPTIVE_ML_POSITIVE_TOTAL_CAP:
                            scale = ADAPTIVE_ML_POSITIVE_TOTAL_CAP / total_pos
                            c2_b = round(c2_b * scale, 6)
                            c3_b = round(c3_b * scale, 6)
                        dtp["comp02_bonus"] = c2_b
                        dtp["comp03_pos_bonus"] = c3_b
                        neg_p = float(dtp["comp03_neg_penalty"])
                        item["diem_tong_hop"] = round(min(1.0, max(0.0, b_val + c2_b + c3_b - neg_p)), 4)
            else:
                runtime_models_used["comp02_invoked"] = False

        for item in hybrid_items:
            item.pop("_adaptive_base_score", None)
            item.pop("_adaptive_tie_base", None)
            item.pop("_adaptive_comp03_pos_raw", None)

        def _hybrid_sort_key(x: Dict[str, Any]) -> Tuple[Any, ...]:
            stay_tie = (
                x.get("tong_tien_du_kien_vnd")
                if x.get("tong_tien_du_kien_vnd") is not None
                else x.get("gia_thuc_te_vnd")
            )
            return (
                int(x.get("capacity_fit_rank") or 1),
                -x["diem_tong_hop"],
                float(stay_tie) if stay_tie is not None else float("inf"),
                x["khoang_cach_km"] if x["khoang_cach_km"] is not None else float("inf"),
                _to_int_or_none(x.get("ma_khach_san")) or 0,
                _to_int_or_none(x.get("ma_loai_phong")) or 0,
                str(x.get("allocation_mode") or ""),
            )

        hybrid_items.sort(key=_hybrid_sort_key)

        eff_rooms_mode = str(solver_info.get("rooms_mode") or rooms_mode or "exact")
        req_rooms_int = _to_int_or_none(so_phong) if eff_rooms_mode == "exact" else None
        hybrid_items = select_diverse_hotel_combos(
            hybrid_items,
            max_per_hotel=3,
            rooms_mode=eff_rooms_mode,
            requested_rooms=req_rooms_int,
        )
        hybrid_items.sort(key=_hybrid_sort_key)

        limit = max(1, int(top_k)) if top_k else len(hybrid_items)
        top_items = hybrid_items[:limit]
        for rank, item in enumerate(top_items, start=1):
            item["thu_hang"] = rank

        return {
            "hop_le": True,
            "ma_loi": "ok",
            "che_do_goi_y": cb_res.get("che_do_goi_y", che_do),
            "silent_fallback_applied": bool(cb_res.get("silent_fallback_applied", False)),
            "pre_radius_candidate_count": int(cb_res.get("pre_radius_candidate_count", len(hybrid_items)) or len(hybrid_items)),
            "thong_bao": f"Đã gợi ý {len(top_items)}/{len(hybrid_items)} phương án phòng phù hợp nhất cho lịch trình của bạn.",
            "thuat_toan": "Hybrid Recommendation (Content-Based + Price + Haversine Distance + Amenity)",
            "solver_info": solver_info,
            "landmark_resolved": landmark_resolved,
            "effective_dest_lat": eff_dest_lat,
            "effective_dest_lng": eff_dest_lng,
            "effective_radius_km": cb_res.get("effective_radius_km"),
            "trong_so_cau_hinh": base_weights,
            "trip_type_profile": profile_key,
            "runtime_models_used": runtime_models_used,
            "budget_scope_used": cb_res.get("budget_scope_used", budget_scope),
            "budget_includes_tax": bool(budget_includes_tax),
            "tax_fee_applied": cb_res.get("tax_fee_applied"),
            "co_diem_den_hop_le": dest_valid,
            "canh_bao_toa_do": dest_warning,
            "so_dem": cb_res.get("so_dem", 0),
            "tong_ung_vien_ban_dau": cb_res.get("tong_ung_vien_ban_dau", 0),
            "so_ung_vien_hop_le": len(hybrid_items),
            "goi_y": top_items,
            "loai_bo_chi_tiet": cb_res.get("loai_bo_chi_tiet", []),
            "zero_match_diagnostics": None,
        }


def goi_y_phong_ket_hop(
    ngay_nhan: Optional[str] = None,
    ngay_tra: Optional[str] = None,
    so_nguoi_lon: Any = 2,
    so_tre_em: Any = 0,
    so_phong: Any = 1,
    ngan_sach: Optional[Any] = None,
    tien_nghi_mong_muon: Optional[Iterable[Any]] = None,
    tien_nghi_bat_buoc: Optional[Iterable[Any]] = None,
    vi_do_diem_den: Any = None,
    kinh_do_diem_den: Any = None,
    tinh_thanh: Optional[str] = None,
    trong_so: Optional[Dict[str, Any]] = None,
    top_k: int = 5,
    catalog_data: Optional[Dict[str, Any]] = None,
    reference_today: Optional[str] = None,
    loai_hinh: Optional[str] = None,
    strict_budget: bool = False,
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
    target_hotel_ids: Optional[Any] = None,
    trip_type: Optional[str] = None,
    budget_includes_tax: bool = False,
    soft_preferences: Optional[Iterable[Any]] = None,
    free_text_intent: Optional[str] = None,
    ablation_mode: str = "adaptive_hybrid",
) -> Dict[str, Any]:
    """Hàm tiện ích gọi nhanh HybridRoomRecommender."""
    recommender = HybridRoomRecommender(catalog_data=catalog_data)
    return recommender.recommend(
        ngay_nhan=ngay_nhan,
        ngay_tra=ngay_tra,
        so_nguoi_lon=so_nguoi_lon,
        so_tre_em=so_tre_em,
        so_phong=so_phong,
        ngan_sach=ngan_sach,
        tien_nghi_mong_muon=tien_nghi_mong_muon,
        tien_nghi_bat_buoc=tien_nghi_bat_buoc,
        vi_do_diem_den=vi_do_diem_den,
        kinh_do_diem_den=kinh_do_diem_den,
        tinh_thanh=tinh_thanh,
        trong_so=trong_so,
        top_k=top_k,
        reference_today=reference_today,
        loai_hinh=loai_hinh,
        strict_budget=strict_budget,
        ban_kinh_km=ban_kinh_km,
        bookable_only=bookable_only,
        bed_types=bed_types,
        bed_mode=bed_mode,
        rooms_mode=rooms_mode,
        budget_scope=budget_scope,
        landmark_id=landmark_id,
        landmark_slug=landmark_slug,
        landmark_query=landmark_query,
        trip_description=trip_description,
        include_directory_hotels=include_directory_hotels,
        include_conditional_fit=include_conditional_fit,
        include_unknown_capacity=include_unknown_capacity,
        target_hotel_ids=target_hotel_ids,
        trip_type=trip_type,
        budget_includes_tax=budget_includes_tax,
        soft_preferences=soft_preferences,
        free_text_intent=free_text_intent,
        ablation_mode=ablation_mode,
    )


__all__ = [
    "DEFAULT_HYBRID_WEIGHTS",
    "DEFAULT_DISTANCE_SCALE_KM",
    "COMP02_QUERY_SOFT_WEIGHT_CAP",
    "COMP03_POS_TIEBREAKER_CAP",
    "COMP03_POS_TIEBREAKER_STRICT_CAP",
    "COMP03_NEGATED_PENALTY",
    "VALID_ABLATION_MODES",
    "TRIP_TYPE_WEIGHT_PROFILES_BC179",
    "resolve_trip_type_profile",
    "normalize_ablation_mode",
    "validate_and_normalize_weights",
    "HybridRoomRecommender",
    "goi_y_phong_ket_hop",
]
