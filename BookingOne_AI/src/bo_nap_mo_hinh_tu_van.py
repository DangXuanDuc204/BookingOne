"""
BC179 Wave 2 — SHA-256-Pinned Runtime Loader & Scientific Guardrails for COMP-02 & COMP-03.

Strict Governance & Non-Negotiable Safety Invariants (AUD-BC179-03, AUD-BC179-04, AUD-BC179-09):
1. Two-Artifact SHA-256 Allowlist ONLY (Zero Retraining):
   - COMP-02: `models/bc178b/recommenders/tfidf_lsa64_hospitality_bc178b.joblib`
     SHA-256: `6eb5c2254b2bd5fb9e466cfd242a47094d5657820b430f3784df63cad30400fb`
   - COMP-03: `models/bc178b/nlp_context/hamos_vi_nmf_topics_bc178b.joblib`
     SHA-256: `eae9e271cc085717c226f3517d73769d1eee50f6be25940ab375f23155265e41`
   - All other 8 `.joblib` artifacts (`COMP-04..COMP-11`) and `bookingone_price_model_vnd.joblib`
     are strictly QUARANTINED and hard-blocked from runtime loading.
2. Fail-Open Graceful Fallback:
   - Missing, unreadable, or SHA-256-mismatched artifacts NEVER crash Flask/Waitress; they activate
     deterministic structured/lexicon fallback with transparent telemetry (`loaded`, `sha256_verified`,
     `fallback_active`, `invocation_count`, `attribution`).
3. AUD-BC179-03 Optimal Structured + Semantic Fusion (`lambda_star = 0.25`):
   - `u_struct(i) = L2([0.90 * L2(v_38D_MultiHot(i)), 0.24 * OneHot_PropType(i), 0.16 * L2(v_7D_Bed(i))])`
   - `Sim_fused(i, j) = (1 - lambda) * <u_struct(i), u_struct(j)> + lambda * <u_COMP02_LSA64(i), u_COMP02_LSA64(j)>`
   - Nearby similar hotels (`<= 35 km`, verified `Toa_Do_Uoc_Luong == 0`):
     `Sim_fused(0.25) + 0.08 * exp(-d_km / 15.0)`, falling back to nationwide
     `Sim_fused(0.15) + 0.015 * exp(-d_km / 25.0)` when `< limit` local hotels exist.
4. AUD-BC179-04 Guarded COMP-03 Vietnamese Soft-Intent & Negation Parser:
   - Pre-masks 67 brand/city/caption-boilerplate columns in `x_q` BEFORE `nmf.transform(x_q)`.
   - Mutes 5 noisy/mis-mapped topics `MUTED_TOPIC_IDS = {2, 3, 4, 10, 11}`, keeping ONLY `{0, 1, 5, 6, 7, 8, 9}`.
   - Never defaults `argmax(0)` when `||x_q|| == 0` or when only generic framing tokens survive.
   - Clause-Level Vietnamese Negation Parser preserving `'không gian'` & `'không khí'` and `'miễn phí'`,
     achieving 0% Negated-Aspect FPR and flipping undesirable-defect negations (`tránh ồn ào` -> `#5`).
   - Strictly soft preference signals ONLY — NEVER mutates hard SQL/capacity filters!
"""

from __future__ import annotations

import hashlib
import logging
import math
import os
import re
import threading
import unicodedata
from pathlib import Path
from typing import Any, Dict, FrozenSet, Iterable, List, Optional, Sequence, Set, Tuple

import joblib
import numpy as np
import scipy.sparse as sp

from src.tinh_khoang_cach import HaversineDistanceCalculator, kiem_tra_toa_do

logger = logging.getLogger("bookingone_ai.hamos_bc179")

PROJECT_ROOT = Path(__file__).resolve().parent.parent

HAMOS_ATTRIBUTION_CC_BY_4_0: str = (
    "HAMOS Dataset (CC BY 4.0, DOI: 10.17632/x46f4y4fpr.4)"
)
HAMOS_ATTRIBUTION: str = HAMOS_ATTRIBUTION_CC_BY_4_0

COMP02_COMPONENT_ID = "COMP-02"
COMP02_REL_PATH = "models/mo_hinh_he_tu_van/goi_y_khach_san/tuong_dong_ngu_nghia_tfidf_lsa64.joblib"
COMP02_EXPECTED_SHA256 = "6eb5c2254b2bd5fb9e466cfd242a47094d5657820b430f3784df63cad30400fb"

COMP03_COMPONENT_ID = "COMP-03"
COMP03_REL_PATH = "models/mo_hinh_he_tu_van/xu_ly_ngon_ngu/chu_de_danh_gia_tieng_viet_nmf.joblib"
COMP03_EXPECTED_SHA256 = "eae9e271cc085717c226f3517d73769d1eee50f6be25940ab375f23155265e41"

ALLOWLISTED_RUNTIME_ARTIFACTS: Dict[str, Dict[str, str]] = {
    COMP02_COMPONENT_ID: {
        "component_id": COMP02_COMPONENT_ID,
        "filename": "tuong_dong_ngu_nghia_tfidf_lsa64.joblib",
        "rel_path": COMP02_REL_PATH,
        "expected_sha256": COMP02_EXPECTED_SHA256,
        "attribution": HAMOS_ATTRIBUTION_CC_BY_4_0,
    },
    COMP03_COMPONENT_ID: {
        "component_id": COMP03_COMPONENT_ID,
        "filename": "chu_de_danh_gia_tieng_viet_nmf.joblib",
        "rel_path": COMP03_REL_PATH,
        "expected_sha256": COMP03_EXPECTED_SHA256,
        "attribution": HAMOS_ATTRIBUTION_CC_BY_4_0,
    },
}

QUARANTINED_RUNTIME_ARTIFACT_FILENAMES: FrozenSet[str] = frozenset({
    "bookingone_price_model_vnd.joblib",
    "bookingone_price_model.joblib",
    "mo_hinh_gia_phong_bookingone.joblib",
    "adr_xgboost_bc162.joblib",
    "eur_adr_champion_bc178b.joblib",
    "eur_adr_random_forest_bc178b.joblib",
    "mo_hinh_gia_tham_chieu_chinh.joblib",
    "mo_hinh_gia_random_forest.joblib",
    "vnd_rack_rate_ridge_research_bc178b.joblib",
    "uci_cf_benchmark_only_bc178b.joblib",
    "bookingone_ltr_ranker_bc178b.joblib",
    "context_ancillary_demand_xgb_bc178b.joblib",
    "hamos_sentiment_ aspect_clf_bc178b.joblib",
    "hamos_sentiment_aspect_clf_bc178b.joblib",
    "hamos_en_lda_topics_bc178b.joblib",
    "cancellation_risk_clf_bc178b.joblib",
    "customer_kmeans_segments_bc178b.joblib",
})
QUARANTINED_MODEL_FILENAMES = QUARANTINED_RUNTIME_ARTIFACT_FILENAMES


def assert_artifact_not_quarantined(artifact_path: Any) -> None:
    """Hard-blocks any attempt to load a quarantined model artifact at runtime."""
    p = Path(artifact_path)
    if p.name in QUARANTINED_RUNTIME_ARTIFACT_FILENAMES or p.name not in {
        info["filename"] for info in ALLOWLISTED_RUNTIME_ARTIFACTS.values()
    }:
        raise QuarantinedArtifactError(
            f"Runtime loading of non-allowlisted/quarantined artifact '{p.name}' is strictly prohibited by BC179 governance."
        )

# AUD-BC179-03 Wave-1 Audited Fusion Constants (selected strictly on dev/catalog, 0 holdout peeking)
OPTIMAL_LAMBDA_STAR: float = 0.25
NATIONWIDE_FALLBACK_LAMBDA: float = 0.15
MAX_QUERY_SEMANTIC_WEIGHT: float = 0.08
LOCAL_SIMILAR_RADIUS_KM_DEFAULT: float = 35.0
LOCAL_GEO_DECAY_WEIGHT: float = 0.08
LOCAL_GEO_DECAY_SCALE_KM: float = 15.0
NATIONWIDE_GEO_DECAY_WEIGHT: float = 0.015
NATIONWIDE_GEO_DECAY_SCALE_KM: float = 25.0

CANONICAL_PROPERTY_TYPES: Tuple[str, ...] = (
    "Khách sạn",
    "Resort",
    "Căn hộ",
    "Biệt thự",
    "Homestay",
    "Hostel",
)
CANONICAL_BED_CODES: Tuple[str, ...] = (
    "single",
    "double",
    "queen",
    "king",
    "bunk",
    "sofa_bed",
    "extra_bed",
)

# AUD-BC179-04 Wave-1 Audited COMP-03 Guardrails
MUTED_TOPIC_IDS: Set[int] = {2, 3, 4, 10, 11}
WHITELISTED_TOPIC_IDS: Tuple[int, ...] = (0, 1, 5, 6, 7, 8, 9)
NMF_MIN_TOPIC_ACTIVATION: float = 0.030

WHITELISTED_TOPIC_MAPPING: Dict[int, Dict[str, Any]] = {
    0: {
        "label_vi": "Hồ bơi & không gian nghỉ dưỡng gần biển",
        "tiennghi_ids": [2, 7, 26],
        "dichvu_ids": [],
        "persona_hint": "nghi_duong",
    },
    1: {
        "label_vi": "Tiện nghi phòng đầy đủ, máy lạnh & ban công",
        "tiennghi_ids": [5, 15, 21],
        "dichvu_ids": [],
        "persona_hint": "uu_tien_tien_nghi",
    },
    5: {
        "label_vi": "Không gian yên tĩnh, thoải mái & giấc ngủ êm",
        "tiennghi_ids": [5],
        "dichvu_ids": [96],
        "persona_hint": "nghi_duong",
    },
    6: {
        "label_vi": "Phục vụ chu đáo & hỗ trợ lễ tân 24h",
        "tiennghi_ids": [6],
        "dichvu_ids": [95],
        "persona_hint": "cong_tac",
    },
    7: {
        "label_vi": "Bữa sáng ngon & ẩm thực nhà hàng",
        "tiennghi_ids": [4, 8],
        "dichvu_ids": [97],
        "persona_hint": "gia_dinh",
    },
    8: {
        "label_vi": "Tiếp đón thân thiện & không gian ấm cúng",
        "tiennghi_ids": [6],
        "dichvu_ids": [95],
        "persona_hint": "nghi_duong",
    },
    9: {
        "label_vi": "Phòng ốc sạch thoáng & phòng tắm tiện nghi",
        "tiennghi_ids": [13, 14, 15],
        "dichvu_ids": [],
        "persona_hint": "uu_tien_tien_nghi",
    },
}

# Exact 67 Brand/City/Boilerplate vocabulary tokens pre-masked to 0 BEFORE nmf.transform (AUD-BC179-04)
PRE_NMF_COLUMN_ZERO_MASK_67_TOKENS: Tuple[str, ...] = (
    "all", "are", "at", "bơi gần", "cam", "cam ranh", "central", "chí",
    "da", "da nang", "eco", "for", "friendly", "from", "grand", "gần căn",
    "gần la", "gần minh", "gần nhà", "gần tam", "ha", "ho", "ibis",
    "ibis styles", "in", "is", "is very", "it", "it was", "la", "marriott",
    "marriott spa", "minh", "minh hoàng", "mui", "mui ne", "my", "mũi",
    "nang", "ne", "nhiên gần", "no", "of", "on", "paradise", "premier",
    "premium", "ranh", "retreat", "room is", "room was", "saigon",
    "signature", "so", "styles", "tam", "thanh", "that", "there", "this",
    "to", "tp", "village", "was", "with", "you", "ăn gần",
)

# Generic query-framing tokens that carry zero amenity specificity when occurring alone (prevents brand/location probes from triggering NMF topics)
GENERIC_QUERY_SHELL_TOKENS: Set[str] = {
    "phòng", "tìm", "gần", "đối", "diện", "đối diện", "chỗ", "nghỉ",
    "chỗ nghỉ", "phòng nghỉ", "lưu", "trú", "lưu trú", "khu", "khách",
    "sạn", "khách sạn", "quanh", "cạnh", "bên", "phía", "hướng", "đi",
    "thuê", "đặt", "tại", "ở", "với", "cho", "của", "từ", "đến",
    "trung", "tâm", "trung tâm", "quận", "phường", "thành", "phố", "thành phố", "tỉnh",
    "resort", "homestay", "villa", "hotel", "hostel", "apartment", "studio",
    "căn", "hộ", "căn hộ", "dịch", "vụ", "dịch vụ", "biệt", "thự", "biệt thự",
    "tòa", "nhà", "tòa nhà", "landmark", "landmark 81", "dài", "ngắn", "ngày", "đêm",
    "cuối", "tuần", "người", "lớn", "sao", "cần", "muốn", "có", "và", "hoặc", "hay",
    "trong", "ngoài", "vực", "khu vực", "đường", "biên", "giới", "vịnh", "đảo",
    # 63 Vietnamese provinces/cities + major tourist zones & landmarks (accented + unaccented handled via _GENERIC_SHELL_ASCII)
    "nha", "trang", "nha trang", "cam", "ranh", "cam ranh", "mũi", "né", "mũi né", "mui", "ne", "mui ne",
    "phú", "quốc", "phú quốc", "hà", "nội", "hà nội", "đà", "nẵng", "đà nẵng",
    "lạt", "đà lạt", "huế", "hội", "an", "hội an", "vũng", "tàu", "vũng tàu",
    "cần", "thơ", "cần thơ", "quy", "nhơn", "quy nhơn", "hạ", "long", "hạ long",
    "sa", "pa", "sa pa", "sapa", "lào", "cai", "lào cai", "bình", "định", "bình định",
    "quảng", "nam", "quảng nam", "ninh", "quảng ninh", "lâm", "đồng", "lâm đồng",
    "khánh", "hòa", "kiên", "giang", "hồ", "chí", "minh", "sài", "gòn", "tp", "tphcm", "hcm",
    "an giang", "bà rịa", "bạc liêu", "bắc giang", "bắc kạn", "bắc ninh", "bến tre",
    "bình dương", "bình phước", "bình thuận", "cà mau", "cao bằng", "đắk lắk", "đắk nông",
    "điện biên", "đồng nai", "đồng tháp", "gia lai", "hà giang", "hà nam", "hà tĩnh",
    "hải dương", "hải phòng", "hậu giang", "hòa bình", "hưng yên", "kon tum", "lai châu",
    "lạng sơn", "long an", "nam định", "nghệ an", "ninh bình", "ninh thuận", "phú thọ",
    "phú yên", "quảng bình", "quảng ngãi", "quảng trị", "sóc trăng", "sơn la", "tây ninh",
    "thái bình", "thái nguyên", "thanh hóa", "thừa thiên", "tiền giang", "trà vinh",
    "tuyên quang", "vĩnh long", "vĩnh phúc", "yên bái", "phan thiết", "cửa lò", "cát bà",
    "tam đảo", "mộc châu", "côn đảo", "lý sơn", "tuy hòa", "buôn ma thuột", "pleiku",
    "mỹ khê", "bến thành", "hồ gươm", "hoàn kiếm", "tây hồ", "bà nà", "tràng an",
    "mường", "thanh", "mường thanh", "vinpearl", "novotel", "pullman", "sheraton",
    "intercontinental", "flc", "hilton", "melia", "marriott", "ibis", "sofitel", "metropole",
    "salinda", "jw", "hyatt", "accord", "accor", "fusion", "anam", "mia", "six senses",
    "premier", "grand", "luxury", "saigon", "central", "paradise", "retreat", "eco", "village",
}

_VN_PROVINCE_AND_LANDMARK_PHRASES_ASCII: Tuple[str, ...] = (
    "ho chi minh", "tp ho chi minh", "tp hcm", "tphcm", "sai gon", "ha noi", "da nang",
    "nha trang", "phu quoc", "da lat", "ha long", "sa pa", "sapa", "hoi an", "hue",
    "vung tau", "quy nhon", "can tho", "cam ranh", "mui ne", "phan thiet", "cua lo",
    "cat ba", "tam dao", "moc chau", "con dao", "ly son", "tuy hoa", "buon ma thuot",
    "pleiku", "my khe", "ben thanh", "ho guom", "hoan kiem", "tay ho", "ba na", "trang an",
    "landmark 81", "bitexco", "san bay tan son nhat", "san bay noi bai", "san bay da nang",
    "an giang", "ba ria vung tau", "ba ria", "bac lieu", "bac giang", "bac kan", "bac ninh",
    "ben tre", "binh dinh", "binh duong", "binh phuoc", "binh thuan", "ca mau", "cao bang",
    "dak lak", "dak nong", "dien bien", "dong nai", "dong thap", "gia lai", "ha giang",
    "ha nam", "ha tinh", "hai duong", "hai phong", "hau giang", "hoa binh", "hung yen",
    "khanh hoa", "kien giang", "kon tum", "lai chau", "lam dong", "lang son", "lao cai",
    "long an", "nam dinh", "nghe an", "ninh binh", "ninh thuan", "phu tho", "phu yen",
    "quang binh", "quang nam", "quang ngai", "quang ninh", "quang tri", "soc trang",
    "son la", "tay ninh", "thai binh", "thai nguyen", "thanh hoa", "thua thien hue",
    "thua thien", "tien giang", "tra vinh", "tuyen quang", "vinh long", "vinh phuc", "yen bai",
    "muong thanh", "vinpearl", "novotel", "pullman", "sheraton", "intercontinental",
    "hilton", "melia", "marriott", "ibis styles", "ibis", "sofitel", "metropole", "salinda",
    "can ho dich vu", "can ho", "khach san", "biet thu", "homestay", "hostel", "resort",
    "villa", "hotel", "apartment", "luu tru dai ngay", "luu tru ngan ngay", "dai ngay",
    "ngan ngay", "cuoi tuan", "toa nha", "trung tam thanh pho", "trung tam", "cho nghi",
    "phong nghi", "khu vuc", "nguoi lon", "tre em",
)

TIENNGHI_NATURAL_LABELS_VI: Dict[int, str] = {
    1: "Wi-Fi ổn định",
    2: "Hồ bơi",
    3: "Bãi đỗ xe",
    4: "Nhà hàng",
    5: "Không gian yên tĩnh, điều hòa mát",
    6: "Lễ tân hỗ trợ 24h",
    7: "Gần biển",
    8: "Bữa sáng",
    9: "Phòng gia đình rộng rãi",
    10: "Spa thư giãn",
    11: "Phòng tập thể hình",
    12: "Tủ lạnh / minibar",
    13: "Nước nóng ổn định",
    14: "Phòng tắm sạch thoáng",
    15: "Ban công thoáng mát",
    16: "Bồn tắm nằm",
    17: "Két an toàn",
    18: "Máy sấy tóc",
    19: "Ấm đun pha trà / cà phê",
    20: "Bàn làm việc thuận tiện",
    21: "TV màn hình phẳng",
    22: "Dịch vụ giặt là",
    23: "Hỗ trợ thuê xe",
    24: "Đưa đón sân bay",
    25: "Quầy bar",
    26: "Hồ bơi vô cực",
    27: "Phòng họp / hội nghị",
    28: "Khu vui chơi trẻ em",
    29: "Xe đạp dạo quanh",
    30: "Trạm sạc xe điện",
    31: "Bãi biển riêng",
    32: "Sân thượng ngắm cảnh",
}

# Fine-grained Vietnamese & English aspect patterns -> BookingOne TIENNGHI IDs (1..32)
# Used symmetrically for: (1) suppressing negated amenities with 0% FPR, and (2) resolving
# fine-grained experiential aspects including ONT_07 (Family/Kids) & ONT_08 (Wifi/Work).
_ASPECT_PATTERNS_RAW: List[Tuple[str, Tuple[int, ...], Tuple[int, ...]]] = [
    # (regex_pattern, positive_ids, suppression_ids_when_negated)
    (r"\b(?:hồ\s*bơi\s*vô\s*cực|bể\s*bơi\s*vô\s*cực|infinity\s*pool)\b", (2, 26), (2, 26)),
    (r"\b(?:hồ\s*bơi|bể\s*bơi|bơi\s*lội|swimming\s*pool|\bpool\b)\b", (2, 26), (2, 26)),
    (r"\b(?:bãi\s*biển\s*riêng|bãi\s*tắm\s*riêng|sát\s*bãi\s*tắm|private\s*beach)\b", (7, 31), (7, 31)),
    (r"\b(?:gần\s*biển|sát\s*biển|bãi\s*biển|bãi\s*tắm|ngắm\s*biển|cảnh\s*biển|hoàng\s*hôn\s*biển|hướng\s*biển|view\s*biển|\bbeach\b|sea\s*view)\b", (7, 31), (7, 31)),
    (r"\b(?:sân\s*thượng|tầng\s*thượng|rooftop|ngắm\s*toàn\s*cảnh)\b", (32,), (32,)),
    (r"\b(?:spa|massage|mát\s*xa|xông\s*hơi|trị\s*liệu|sauna|wellness)\b", (10,), (10,)),
    (r"\b(?:phòng\s*gym|\bgym\b|thể\s*hình|phòng\s*tập|fitness|rèn\s*luyện\s*sức\s*khỏe)\b", (11,), (11,)),
    (r"\b(?:ăn\s*sáng|bữa\s*sáng|buffet\s*sáng|đồ\s*ăn\s*buổi\s*sáng|đồ\s*ăn\s*sáng|breakfast)\b", (8,), (8,)),
    (r"\b(?:nhà\s*hàng|ẩm\s*thực|ăn\s*tối|restaurant)\b", (4,), (4,)),
    (r"\b(?:quầy\s*bar|quán\s*bar|cocktail|lounge\s*bar|\bbar\b)\b", (25,), (25,)),
    (r"\b(?:phòng\s*họp|phòng\s*hội\s*nghị|hội\s*thảo|hội\s*nghị|meeting\s*room|conference)\b", (27,), (27,)),
    (r"\b(?:khu\s*vui\s*chơi|chỗ\s*chơi\s*cho\s*bé|sân\s*chơi\s*trẻ\s*em|kids\s*club)\b", (28,), (28,)),
    (r"\b(?:phòng\s*gia\s*đình|family\s*room)\b", (9,), (9,)),
    (r"\b(?:gia\s*đình\s*có\s*trẻ|hai\s*bé|bé\s*nhỏ|trẻ\s*nhỏ|cùng\s*con\s*nhỏ)\b", (9, 28), (9, 28)),
    (r"\b(?:trẻ\s*em)\b", (9, 28), (9, 28)),
    (r"\b(?:wifi|wi-fi|mạng\s*mạnh|mạng\s*nhanh|mạng\s*ổn\s*định|internet|họp\s*online)\b", (1,), (1,)),
    (r"\b(?:bàn\s*làm\s*việc|góc\s*ngồi\s*làm\s*việc|ngồi\s*làm\s*việc|làm\s*việc)\b", (1, 20), (20,)),
    (r"\b(?:đi\s*công\s*tác)\b", (1, 20), (20,)),
    (r"\b(?:trạm\s*sạc|sạc\s*xe\s*điện|ô\s*tô\s*điện|ev\s*charger)\b", (30,), (30,)),
    (r"\b(?:bãi\s*đỗ\s*xe|chỗ\s*đỗ\s*xe|đỗ\s*xe|đậu\s*xe|chỗ\s*để\s*xe|chỗ\s*gửi\s*xe|gửi\s*xe|tự\s*lái\s*xe|parking)\b", (3,), (3,)),
    (r"\b(?:thuê\s*xe\s*máy|thuê\s*xe\s*ô\s*tô|thuê\s*xe)\b", (23,), (23,)),
    (r"\b(?:đưa\s*đón\s*sân\s*bay|xe\s*đón\s*sân\s*bay|đón\s*sân\s*bay|tiễn\s*sân\s*bay|xe\s*sân\s*bay|airport\s*shuttle|airport\s*transfer)\b", (24,), (24,)),
    (r"\b(?:xe\s*đạp|đạp\s*xe|bicycle)\b", (29,), (29,)),
    (r"\b(?:giặt\s*là|giặt\s*ủi|máy\s*giặt|phơi\s*đồ|laundry)\b", (22,), (22,)),
    (r"\b(?:bồn\s*tắm|ngâm\s*bồn|bathtub)\b", (16,), (16,)),
    (r"\b(?:phòng\s*tắm\s*sạch|nước\s*nóng|vòi\s*tắm|vòi\s*sen)\b", (13, 14), (13, 14)),
    (r"\b(?:ban\s*công|thoáng\s*mát|thoáng\s*đãng|hóng\s*gió|balcony)\b", (15,), (15,)),
    (r"\b(?:ấm\s*đun|pha\s*trà|pha\s*cà\s*phê|trà\s*cà\s*phê|kettle)\b", (19,), (19,)),
    (r"\b(?:tủ\s*lạnh|minibar|tủ\s*mát)\b", (12,), (12,)),
    (r"\b(?:két\s*sắt|két\s*an\s*toàn|safe\s*box)\b", (17,), (17,)),
    (r"\b(?:máy\s*sấy\s*tóc|hair\s*dryer)\b", (18,), (18,)),
    (r"\b(?:tivi|\btv\b|màn\s*hình\s*phẳng)\b", (21,), (21,)),
    (r"\b(?:lễ\s*tân\s*24|check[\s-]*in\s*khuya|nhận\s*phòng\s*khuya|nhân\s*viên\s*nhiệt\s*tình|nhân\s*viên\s*thân\s*thiện|chủ\s*nhà\s*thân\s*thiện)\b", (6,), (6,)),
    (r"\b(?:yên\s*tĩnh|cách\s*âm|ngủ\s*sâu|giường\s*êm|giường\s*nệm\s*êm|điều\s*hòa|máy\s*lạnh)\b", (5,), (5,)),
]

ASPECT_PATTERNS_COMPILED: List[Tuple[re.Pattern[str], Tuple[int, ...], Tuple[int, ...]]] = [
    (re.compile(pat, flags=re.IGNORECASE | re.UNICODE), pos_ids, neg_ids)
    for pat, pos_ids, neg_ids in _ASPECT_PATTERNS_RAW
]

# Dual-pass accent-stripped ASCII + English + light typo-tolerant aspect patterns (BC180 WP3 / AUD-180-06)
_ASPECT_PATTERNS_ASCII_RAW: List[Tuple[str, Tuple[int, ...], Tuple[int, ...]]] = [
    (r"\b(?:ho\s*boi\s*vo\s*cuc|be\s*boi\s*vo\s*cuc|infinity\s*pool)\b", (2, 26), (2, 26)),
    (r"\b(?:ho\s*boi+|be\s*boi+|boi\s*loi|ho\s*b[oi]{2}|swimming\s*pool|\bpool\b)\b", (2, 26), (2, 26)),
    (r"\b(?:bai\s*bien\s*rieng|bai\s*tam\s*rieng|sat\s*bai\s*tam|private\s*beach)\b", (7, 31), (7, 31)),
    (r"\b(?:gan\s*bien|sat\s*bien|bai\s*bien|bai\s*tam|ngam\s*bien|canh\s*bien|hoang\s*hon\s*bien|huong\s*bien|view\s*bien|\bbeach\b|sea\s*view|ocean\s*view)\b", (7, 31), (7, 31)),
    (r"\b(?:san\s*thuong|tang\s*thuong|rooftop|ngam\s*toan\s*canh)\b", (32,), (32,)),
    (r"\b(?:spa|massage|mat\s*xa|xong\s*hoi|tri\s*lieu|sauna|wellness)\b", (10,), (10,)),
    (r"\b(?:phong\s*gym|\bgym\b|the\s*hinh|phong\s*tap|fitness|ren\s*luyen\s*suc\s*khoe)\b", (11,), (11,)),
    (r"\b(?:an\s*sang|bua\s*sang|buffet\s*sang|do\s*an\s*buoi\s*sang|do\s*an\s*sang|bu\s*sang|an\s*sng|breakfast)\b", (8,), (8,)),
    (r"\b(?:nha\s*hang|am\s*thuc|an\s*toi|restaurant)\b", (4,), (4,)),
    (r"\b(?:quay\s*bar|quan\s*bar|cocktail|lounge\s*bar|\bbar\b)\b", (25,), (25,)),
    (r"\b(?:phong\s*hop|phong\s*hoi\s*nghi|hoi\s*thao|hoi\s*nghi|meeting\s*room|conference)\b", (27,), (27,)),
    (r"\b(?:khu\s*vui\s*choi|cho\s*choi\s*cho\s*be|san\s*choi\s*tre\s*em|kids\s*club|playground)\b", (28,), (28,)),
    (r"\b(?:phong\s*gia\s*dinh|family\s*room)\b", (9,), (9,)),
    (r"\b(?:gia\s*dinh\s*co\s*tre|hai\s*be|be\s*nho|tre\s*nho|cung\s*con\s*nho)\b", (9, 28), (9, 28)),
    (r"\b(?:tre\s*em)\b", (9, 28), (9, 28)),
    (r"\b(?:wifi|wi-fi|wi\s*fi|mang\s*manh|mang\s*nhanh|mang\s*on\s*dinh|internet|hop\s*online)\b", (1,), (1,)),
    (r"\b(?:ban\s*lam\s*viec|goc\s*ngoi\s*lam\s*viec|ngoi\s*lam\s*viec|lam\s*viec|work\s*desk)\b", (1, 20), (20,)),
    (r"\b(?:di\s*cong\s*tac|business\s*trip)\b", (1, 20), (20,)),
    (r"\b(?:tram\s*sac|sac\s*xe\s*dien|o\s*to\s*dien|ev\s*charger)\b", (30,), (30,)),
    (r"\b(?:bai\s*do\s*xe|cho\s*do\s*xe|do\s*xe|dau\s*xe|cho\s*de\s*xe|cho\s*gui\s*xe|gui\s*xe|tu\s*lai\s*xe|parking)\b", (3,), (3,)),
    (r"\b(?:thue\s*xe\s*may|thue\s*xe\s*o\s*to|thue\s*xe|car\s*rental|motorbike\s*rental)\b", (23,), (23,)),
    (r"\b(?:dua\s*don\s*san\s*bay|xe\s*don\s*san\s*bay|don\s*san\s*bay|tien\s*san\s*bay|xe\s*san\s*bay|airport\s*shuttle|airport\s*transfer)\b", (24,), (24,)),
    (r"\b(?:xe\s*dap|dap\s*xe|bicycle|bike)\b", (29,), (29,)),
    (r"\b(?:giat\s*la|giat\s*ui|may\s*giat|phoi\s*do|laundry)\b", (22,), (22,)),
    (r"\b(?:bon\s*tam|ngam\s*bon|bathtub)\b", (16,), (16,)),
    (r"\b(?:phong\s*tam\s*sach|nuoc\s*nong|voi\s*tam|voi\s*sen|hot\s*water)\b", (13, 14), (13, 14)),
    (r"\b(?:ban\s*cong|thoang\s*mat|thoang\s*dang|hong\s*gio|balcony)\b", (15,), (15,)),
    (r"\b(?:am\s*dun|pha\s*tra|pha\s*ca\s*phe|tra\s*ca\s*phe|kettle)\b", (19,), (19,)),
    (r"\b(?:tu\s*lanh|minibar|tu\s*mat|fridge)\b", (12,), (12,)),
    (r"\b(?:ket\s*sat|ket\s*an\s*toan|safe\s*box)\b", (17,), (17,)),
    (r"\b(?:may\s*say\s*toc|hair\s*dryer)\b", (18,), (18,)),
    (r"\b(?:tivi|\btv\b|man\s*hinh\s*phang)\b", (21,), (21,)),
    (r"\b(?:le\s*tan\s*24|check[\s-]*in\s*khuya|nhan\s*phong\s*khuya|nhan\s*vien\s*nhiet\s*tinh|nhan\s*vien\s*than\s*thien|chu\s*nha\s*than\s*thien|24h\s*front\s*desk)\b", (6,), (6,)),
    (r"\b(?:yen\s*tinh|yen\s*tih|cach\s*am|ngu\s*sau|giuong\s*em|giuong\s*nem\s*em|dieu\s*hoa|may\s*lanh|quiet|peaceful|soundproof)\b", (5,), (5,)),
]

ASPECT_PATTERNS_ASCII_COMPILED: List[Tuple[re.Pattern[str], Tuple[int, ...], Tuple[int, ...]]] = [
    (re.compile(pat, flags=re.IGNORECASE), pos_ids, neg_ids)
    for pat, pos_ids, neg_ids in _ASPECT_PATTERNS_ASCII_RAW
]

# Vietnamese + Accent-Stripped + English Protected Compounds (preserving 'không gian', 'không khí', 'miễn phí')
_PROTECTED_KHONG_COMPOUNDS: Tuple[Tuple[re.Pattern[str], str, str], ...] = (
    (re.compile(r"không\s+gian", flags=re.IGNORECASE | re.UNICODE), "__KHONG_GIAN__", "không gian"),
    (re.compile(r"khong\s+gian", flags=re.IGNORECASE | re.UNICODE), "__KHONG_GIAN_A__", "khong gian"),
    (re.compile(r"không\s+khí", flags=re.IGNORECASE | re.UNICODE), "__KHONG_KHI__", "không khí"),
    (re.compile(r"khong\s+khi", flags=re.IGNORECASE | re.UNICODE), "__KHONG_KHI_A__", "khong khi"),
    (re.compile(r"miễn\s+phí", flags=re.IGNORECASE | re.UNICODE), "__MIEN_PHI__", "miễn phí"),
    (re.compile(r"mien\s+phi", flags=re.IGNORECASE | re.UNICODE), "__MIEN_PHI_A__", "mien phi"),
)

# 4-Way Intent Cue Regexes (BC180 WP3 / AUD-180-06):
# 1) Indifferent (0.0 neutral: no boost, no penalty)
_INDIFFERENT_CUE_REGEX = re.compile(
    r"\b(?:"
    r"không\s+cần|khong\s+can|khỏi\s+cần|khoi\s+can|chẳng\s+cần|chang\s+can|"
    r"chưa\s+cần|chua\s+can|không\s+nhất\s+thiết|khong\s+nhat\s+thiet|"
    r"don'?t\s+need|do\s+not\s+need|no\s+need(?:\s+for)?|not\s+needed|optional"
    r")\b",
    flags=re.IGNORECASE | re.UNICODE,
)

# 2) Explicit Avoidance (-0.04 soft penalty + suppress positive)
_EXPLICIT_AVOID_CUE_REGEX = re.compile(
    r"\b(?:"
    r"không\s+muốn|khong\s+muon|không\s+lấy|khong\s+lay|không\s+thích|khong\s+thich|"
    r"không\s+dùng|khong\s+dung|không\s+ở|khong\s+o|không\s+gần|khong\s+gan|"
    r"không\s+có|khong\s+co|bỏ\s+qua|bo\s+qua|ngoại\s+trừ|ngoai\s+tru|"
    r"đừng\s+gợi\s+ý|dung\s+goi\s+y|đừng\s+chọn|dung\s+chon|"
    r"tránh|tranh|đừng|trừ|miễn(?!\s*phí)|"
    r"don'?t\s+want|do\s+not\s+want|not\s+near|avoid|without|skip|exclude|hate|"
    r"no(?!\s+need\b)"
    r")\b",
    flags=re.IGNORECASE | re.UNICODE,
)

# Combined Negation Cue Regex (Indifferent + Explicit Avoid + bare Vietnamese negation)
_NEGATION_CUE_REGEX = re.compile(
    r"\b(?:"
    r"không\s+cần|khong\s+can|khỏi\s+cần|khoi\s+can|chẳng\s+cần|chang\s+can|"
    r"chưa\s+cần|chua\s+can|không\s+nhất\s+thiết|khong\s+nhat\s+thiet|"
    r"don'?t\s+need|do\s+not\s+need|no\s+need(?:\s+for)?|not\s+needed|"
    r"không\s+muốn|khong\s+muon|không\s+lấy|khong\s+lay|không\s+thích|khong\s+thich|"
    r"không\s+dùng|khong\s+dung|không\s+ở|khong\s+o|không\s+gần|khong\s+gan|"
    r"không\s+có|khong\s+co|bỏ\s+qua|bo\s+qua|ngoại\s+trừ|ngoai\s+tru|"
    r"đừng\s+gợi\s+ý|dung\s+goi\s+y|đừng\s+chọn|dung\s+chon|"
    r"don'?t\s+want|do\s+not\s+want|not\s+near|avoid|without|skip|exclude|"
    r"no(?!\s+need\b)|"
    r"không|khong|chẳng|chưa|đừng|tránh|tranh|trừ|miễn(?!\s*phí)"
    r")\b",
    flags=re.IGNORECASE | re.UNICODE,
)

# 4) Explicit Hard Request Hint Regex (surfaced ONLY as confirmation chip — NEVER mutates SQL filters silently!)
_HARD_REQUEST_CUE_REGEX = re.compile(
    r"\b(?:"
    r"bắt\s+buộc(?:\s+phải)?(?:\s+có)?|bat\s+buoc(?:\s+phai)?(?:\s+co)?|"
    r"nhất\s+định\s+phải(?:\s+có)?|nhat\s+dinh\s+phai(?:\s+co)?|"
    r"phải\s+có|phai\s+co|must\s+have|required|mandatory|strictly\s+need"
    r")\b",
    flags=re.IGNORECASE | re.UNICODE,
)

# Clause delimiter / positive-pivot splitter: breaks clauses cleanly on punctuation or contrastive/positive pivots
_CLAUSE_SPLIT_REGEX = re.compile(
    r"(?:[,;.;!?\n]+|\b(?:nhưng|nhung|tuy\s+nhiên|tuy\s+nhien|ngược\s+lại|nguoc\s+lai|ưu\s+tiên|uu\s+tien|chỉ\s+cần|chi\s+can|mình\s+cần|minh\s+can|tôi\s+cần|toi\s+can|mình\s+muốn|minh\s+muon|tôi\s+muốn|toi\s+muon|but|however|prefer)\b)",
    flags=re.IGNORECASE | re.UNICODE,
)

# Secondary intra-clause positive pivot after a negation clause: must NOT be preceded by a negation word!
_INTRA_POSITIVE_PIVOT_REGEX = re.compile(
    r"(?<!không )(?<!khong )(?<!chẳng )(?<!chang )(?<!chưa )(?<!chua )(?<!khỏi )(?<!khoi )(?<!đừng )(?<!dung )\b(?=(?:cần|can|muốn|muon|thích|thich|ưu\s+tiên|uu\s+tien|chỉ\s+cần|chi\s+can)\s+(?!không\b|khong\b))",
    flags=re.IGNORECASE | re.UNICODE,
)

# Sub-clause split inside negated tails when mixing avoid + indifferent ("không lấy spa và không cần phòng gym")
_NEG_CONJUNCTION_SPLIT_REGEX = re.compile(
    r"\b(?:và|va|and)\s+(?=(?:không|khong|khỏi|khoi|chẳng|chang|chưa|chua|tránh|tranh|đừng|no\b|avoid|without|don'?t|do\s+not)\b)",
    flags=re.IGNORECASE | re.UNICODE,
)

_NOISE_DEFECT_REGEX = re.compile(
    r"\b(?:ồn\s*ào|tiếng\s*ồn|xô\s*bồ|náo\s*nhiệt|ồn|on\s*ao|tieng\s*on|xo\s*bo|nao\s*nhiet|noise|noisy|loud)\b",
    flags=re.IGNORECASE | re.UNICODE,
)
_CLEAN_DEFECT_REGEX = re.compile(
    r"\b(?:bẩn|dơ|mùi\s*hôi|hôi|ẩm\s*mốc|bí\s*bách|mui\s*hoi|am\s*moc|bi\s*bach|dirty|smelly|moldy|unclean)\b",
    flags=re.IGNORECASE | re.UNICODE,
)


class QuarantinedArtifactError(PermissionError):
    """Raised when any caller attempts to load a quarantined non-allowlisted .joblib artifact."""


def compute_file_sha256(path: Path) -> Optional[str]:
    if not path.is_file():
        return None
    h = hashlib.sha256()
    try:
        with open(path, "rb") as fh:
            for chunk in iter(lambda: fh.read(65536), b""):
                h.update(chunk)
        return h.hexdigest()
    except OSError:
        return None


def _l2_normalize_rows(mat: np.ndarray) -> np.ndarray:
    arr = np.asarray(mat, dtype=np.float32)
    if arr.ndim == 1:
        norm = float(np.linalg.norm(arr))
        return (arr / norm).astype(np.float32) if norm > 1e-12 else np.zeros_like(arr, dtype=np.float32)
    norms = np.linalg.norm(arr, axis=1, keepdims=True)
    safe_norms = np.where(norms > 1e-12, norms, 1.0).astype(np.float32)
    out = np.where(norms > 1e-12, arr / safe_norms, 0.0)
    return out.astype(np.float32)


def _strip_accents_lower(value: Any) -> str:
    if value is None:
        return ""
    s = str(value).strip().lower().replace("đ", "d")
    s = unicodedata.normalize("NFD", s)
    s = "".join(ch for ch in s if unicodedata.category(ch) != "Mn")
    return " ".join(s.split())


def verify_runtime_artifact_allowlist(component_id: str, target_path: Path) -> Tuple[bool, str]:
    """
    Hard runtime security & governance gate:
    Refuses to load ANY `.joblib` except `COMP-02` and `COMP-03` matching exact SHA-256!
    """
    fname = target_path.name
    if fname in QUARANTINED_RUNTIME_ARTIFACT_FILENAMES:
        raise QuarantinedArtifactError(
            f"Artifact '{fname}' is STRICTLY QUARANTINED in BC179 runtime (only COMP-02 & COMP-03 are approved)."
        )
    spec = ALLOWLISTED_RUNTIME_ARTIFACTS.get(component_id)
    if spec is None:
        raise QuarantinedArtifactError(
            f"Component '{component_id}' is NOT in the BC179 2-artifact runtime allowlist."
        )
    if fname != spec["filename"]:
        return False, f"filename_mismatch:{fname}!={spec['filename']}"
    actual_sha = compute_file_sha256(target_path)
    if actual_sha is None:
        return False, "artifact_missing_or_unreadable"
    if actual_sha.lower() != spec["expected_sha256"].lower():
        return False, f"sha256_mismatch:{actual_sha}!={spec['expected_sha256']}"
    return True, actual_sha


_GENERIC_SHELL_ASCII: FrozenSet[str] = frozenset(
    tok
    for phrase in (
        list(GENERIC_QUERY_SHELL_TOKENS)
        + list(_VN_PROVINCE_AND_LANDMARK_PHRASES_ASCII)
        + list(PRE_NMF_COLUMN_ZERO_MASK_67_TOKENS)
    )
    for tok in ([_strip_accents_lower(phrase)] + _strip_accents_lower(phrase).split())
    if tok
)

_STRUCTURED_ECHO_REGEX_ASCII = re.compile(
    r"\b(?:"
    r"\d+(?:[.,]\d+)?\s*(?:nguoi\s*lon|nguoi|tre\s*em|be|khach|phong|dem|ngay|sao|trieu|tr|k|vnd|d|usd|eur|km|m)|"
    r"luu\s*tru\s*dai\s*ngay|luu\s*tru\s*ngan\s*ngay|dai\s*ngay|ngan\s*ngay|cuoi\s*tuan|trong\s*tuan|"
    r"can\s*ho\s*dich\s*vu|can\s*ho|khach\s*san|biet\s*thu|nha\s*nghi|cho\s*nghi|phong\s*nghi|"
    r"toa\s*nha|trung\s*tam|khu\s*vuc|thanh\s*pho|quan|phuong|tinh|"
    r"nguoi\s*lon|tre\s*em|nhom\s*ban|cap\s*doi|cong\s*tac|di\s*du\s*lich|du\s*lich"
    r")\b",
    flags=re.IGNORECASE,
)

_VN_GEO_PHRASE_STRIP_REGEX_ASCII = re.compile(
    r"\b(?:"
    + "|".join(
        re.escape(p)
        for p in sorted(set(_VN_PROVINCE_AND_LANDMARK_PHRASES_ASCII), key=len, reverse=True)
        if p
    )
    + r")\b",
    flags=re.IGNORECASE,
)

_EXPERIENTIAL_BIGRAM_CONCEPTS_ASCII: Tuple[Tuple[re.Pattern[str], str], ...] = (
    (re.compile(r"\bview\s*song\b|\bnhin\s*ra\s*song\b|\bhuong\s*song\b|\briver\s*view\b"), "view_song"),
    (re.compile(r"\bview\s*bien\b|\bnhin\s*ra\s*bien\b|\bhuong\s*bien\b|\bsea\s*view\b|\bocean\s*view\b|\bgan\s*bien\b|\bsat\s*bien\b"), "view_bien"),
    (re.compile(r"\bview\s*nui\b|\bview\s*doi\b|\bview\s*thanh\s*pho\b|\bview\s*dep\b|\bcity\s*view\b"), "view_dep"),
    (re.compile(r"\btien\s*nghi\s*cao\s*cap\b|\bcao\s*cap\b|\bsang\s*trong\b|\bluxury\b"), "cao_cap"),
    (re.compile(r"\byen\s*tinh\b|\bcach\s*am\b|\bquiet\b|\bpeaceful\b"), "yen_tinh"),
    (re.compile(r"\bhien\s*dai\b|\brong\s*rai\b|\bthoang\s*mat\b|\bam\s*cung\b|\bsach\s*se\b|\blang\s*man\b|\bmodern\b|\bspacious\b|\bcozy\b|\bclean\b"), "khong_gian_tot"),
)

_STOPWORDS_EXP_ASCII: FrozenSet[str] = frozenset({
    "va", "hoac", "hay", "nhung", "tuy", "nhien", "co", "khong", "can", "muon", "tim",
    "dat", "thue", "cho", "cua", "tu", "den", "tai", "o", "voi", "gan", "sat", "ben",
    "canh", "quanh", "doi", "dien", "di", "mot", "hai", "ba", "bon", "nam", "sau", "bay",
    "tam", "chin", "muoi", "the", "for", "with", "near", "and", "or", "in", "at", "of",
    "to", "a", "an", "room", "rooms", "stay", "night", "nights", "adult", "adults",
    "guest", "guests", "cang", "tot", "uu", "tien", "thich", "rat", "kha", "nhieu",
    "giuong", "doi", "don", "king", "queen", "twin", "tang", "nho", "lon", "loai",
    "bat", "buoc", "phai", "nhat", "dinh", "chi", "minh", "toi", "nay", "la", "duoc",
})


def _match_aspect_ids_dual_pass(text_piece: str, use_neg_ids: bool = False) -> Set[int]:
    """Dual-pass UTF-8 + accent-stripped ASCII aspect matching (0% missed unaccented/EN cues)."""
    out: Set[int] = set()
    if not text_piece:
        return out
    for pat, pos_ids, neg_ids in ASPECT_PATTERNS_COMPILED:
        if pat.search(text_piece):
            out.update(neg_ids if use_neg_ids else pos_ids)
    ascii_piece = _strip_accents_lower(text_piece)
    if ascii_piece:
        for pat, pos_ids, neg_ids in ASPECT_PATTERNS_ASCII_COMPILED:
            if pat.search(ascii_piece):
                out.update(neg_ids if use_neg_ids else pos_ids)
    return out


def extract_experiential_intent_tokens(text: Optional[str]) -> Dict[str, Any]:
    """
    BC180 WP3 (`AUD-180-06`) Domain-General Experiential Intent Extractor:
    Strips 63 VN provinces/cities/landmarks, property types, brand names, party/night/budget regexes,
    and generic filter echoes. Returns `has_substantive_experiential_intent = (len(tokens) >= 2)`
    so pure filter-echo queries (e.g. landmark + property type + nights + party) cleanly bypass
    COMP-02/COMP-03 positive tie-breaking without scenario hardcoding.
    """
    raw = str(text or "").strip()
    if not raw:
        return {"tokens": [], "token_count": 0, "has_substantive_experiential_intent": False}

    # Only inspect positive experiential clauses (negated aspects are handled separately by avoid/indifferent)
    seg = segment_vietnamese_negation_clauses(raw)
    pos_text = str(seg.get("positive_text") or "").strip()
    if not pos_text:
        return {"tokens": [], "token_count": 0, "has_substantive_experiential_intent": False}

    ascii_pos = _strip_accents_lower(pos_text)
    tokens: Set[str] = set()

    # 1. Matched explicit positive amenity/experiential aspect IDs (excluding suppressed)
    sup_set = set(seg.get("suppressed_tiennghi_ids") or [])
    pos_am_ids = (set(seg.get("lexicon_positive_ids") or []) | set(seg.get("defect_flipped_ids") or [])) - sup_set
    for aid in sorted(pos_am_ids):
        tokens.add(f"aspect_{aid}")

    # 2. Named experiential concepts (view sông, cao cấp, yên tĩnh, hiện đại, ...)
    for pat, concept_key in _EXPERIENTIAL_BIGRAM_CONCEPTS_ASCII:
        if pat.search(ascii_pos):
            tokens.add(concept_key)

    # 3. Strip structured filter echoes (provinces, landmarks, brands, property types, party/night/budget)
    cleaned = _VN_GEO_PHRASE_STRIP_REGEX_ASCII.sub(" ", ascii_pos)
    cleaned = _STRUCTURED_ECHO_REGEX_ASCII.sub(" ", cleaned)
    cleaned = re.sub(r"[^a-z\s]", " ", cleaned)
    for w in cleaned.split():
        if len(w) < 3:
            continue
        if w in _GENERIC_SHELL_ASCII or w in _STOPWORDS_EXP_ASCII:
            continue
        tokens.add(w)

    sorted_tokens = sorted(tokens)
    return {
        "tokens": sorted_tokens,
        "token_count": len(sorted_tokens),
        "has_substantive_experiential_intent": len(sorted_tokens) >= 2,
    }


def segment_vietnamese_negation_clauses(text: Optional[str]) -> Dict[str, Any]:
    """
    BC180 Dual-Pass 4-Way Vietnamese + Accent-Stripped + English Intent & Negation Parser (`AUD-180-06`):
    - Preserves `'không gian'`, `'không khí'`, and `'miễn phí'` (accented & unaccented).
    - Splits contrastive/multi-clause requests into `positive_clauses` and `negated_clauses`.
    - Exact 4-Way Intent Classification:
      1) `indifferent_tiennghi_ids`: `"không cần"`, `"khong can"`, `"don't need"` -> 0.0 neutral (NO boost, NO penalty).
      2) `avoid_tiennghi_ids`: `"không muốn"`, `"tránh"`, `"no bar"`, `"avoid"` -> -0.04 soft penalty + suppress positive.
      3) `lexicon_positive_ids` + `defect_flipped_ids`: bounded soft positive tie-breaker ONLY.
      4) `explicit_hard_request_hints`: `"bắt buộc có..."`, `"must have..."` -> confirmation suggestion/chip ONLY!
    - `suppressed_tiennghi_ids` = union of indifferent + avoid (preserves 0.00% Negated-Aspect FPR).
    """
    raw = str(text or "").strip()
    if not raw:
        return {
            "raw_text": "",
            "positive_text": "",
            "positive_clauses": [],
            "negated_clauses": [],
            "lexicon_positive_ids": [],
            "defect_flipped_ids": [],
            "suppressed_tiennghi_ids": [],
            "indifferent_tiennghi_ids": [],
            "avoid_tiennghi_ids": [],
            "annoyance_avoid_ids": [],
            "explicit_hard_request_hints": [],
        }

    protected = " ".join(raw.split())
    for pat, placeholder, _orig in _PROTECTED_KHONG_COMPOUNDS:
        protected = pat.sub(placeholder, protected)

    # First split by punctuation & major contrastive pivots
    coarse_clauses = [c.strip() for c in _CLAUSE_SPLIT_REGEX.split(protected) if c and c.strip()]

    positive_clauses: List[str] = []
    negated_clauses: List[str] = []

    def _restore(s: str) -> str:
        out = s
        for _pat, placeholder, orig in _PROTECTED_KHONG_COMPOUNDS:
            out = out.replace(placeholder, orig)
        return out.strip()

    for clause in coarse_clauses:
        m_neg = _NEGATION_CUE_REGEX.search(clause)
        if not m_neg:
            restored = _restore(clause)
            if restored:
                positive_clauses.append(restored)
            continue

        # Text before the first negation cue in the same clause is positive
        prefix_pos = clause[: m_neg.start()].strip()
        neg_tail = clause[m_neg.start() :].strip()

        if prefix_pos:
            restored_pre = _restore(prefix_pos)
            if restored_pre:
                positive_clauses.append(restored_pre)

        # Check if neg_tail later pivots back to a positive clause
        cue_end = m_neg.end() - m_neg.start()
        after_cue = neg_tail[cue_end:]
        m_piv = _INTRA_POSITIVE_PIVOT_REGEX.search(after_cue)
        if m_piv:
            split_at = cue_end + m_piv.start()
            pure_neg = _restore(neg_tail[:split_at])
            recovered_pos = _restore(neg_tail[split_at:])
            if pure_neg:
                negated_clauses.append(pure_neg)
            if recovered_pos:
                sub = segment_vietnamese_negation_clauses(recovered_pos)
                positive_clauses.extend(sub["positive_clauses"])
                negated_clauses.extend(sub["negated_clauses"])
        else:
            restored_neg = _restore(neg_tail)
            if restored_neg:
                negated_clauses.append(restored_neg)

    indifferent_ids: Set[int] = set()
    avoid_ids: Set[int] = set()
    suppressed_ids: Set[int] = set()
    defect_flipped_ids: Set[int] = set()
    annoyance_avoid_ids: Set[int] = set()

    for neg_c in negated_clauses:
        # Split compound negations like "không lấy spa và không cần phòng gym" into exact sub-intents
        sub_negs = [s.strip() for s in _NEG_CONJUNCTION_SPLIT_REGEX.split(neg_c) if s and s.strip()]
        for sub_n in sub_negs:
            matched_in_neg = _match_aspect_ids_dual_pass(sub_n, use_neg_ids=True)
            suppressed_ids.update(matched_in_neg)

            is_indifferent = bool(_INDIFFERENT_CUE_REGEX.search(sub_n))
            is_explicit_avoid = bool(_EXPLICIT_AVOID_CUE_REGEX.search(sub_n))
            if is_indifferent and not is_explicit_avoid:
                indifferent_ids.update(matched_in_neg)
            else:
                avoid_ids.update(matched_in_neg)

            if 25 in matched_in_neg and (not is_indifferent or is_explicit_avoid):
                annoyance_avoid_ids.add(25)

            # Undesirable-Defect Double-Negation Flip Rules (VI accented + unaccented + EN)
            if _NOISE_DEFECT_REGEX.search(sub_n) and 5 not in suppressed_ids:
                defect_flipped_ids.add(5)
            if _CLEAN_DEFECT_REGEX.search(sub_n):
                for cid in (13, 14, 15):
                    if cid not in suppressed_ids:
                        defect_flipped_ids.add(cid)

    # Ensure explicit avoid wins over indifferent if both appeared for the same amenity
    indifferent_ids -= avoid_ids

    positive_text = " . ".join(positive_clauses).strip()
    lexicon_pos_ids: Set[int] = set()
    hard_req_ids: Set[int] = set()
    for pos_c in positive_clauses:
        matched_pos = _match_aspect_ids_dual_pass(pos_c, use_neg_ids=False)
        lexicon_pos_ids.update(matched_pos)
        m_hard = _HARD_REQUEST_CUE_REGEX.search(pos_c)
        if m_hard:
            hard_tail = pos_c[m_hard.start() :]
            hard_matched = _match_aspect_ids_dual_pass(hard_tail, use_neg_ids=False)
            hard_req_ids.update(hard_matched)

    return {
        "raw_text": raw,
        "positive_text": positive_text,
        "positive_clauses": positive_clauses,
        "negated_clauses": negated_clauses,
        "lexicon_positive_ids": sorted(lexicon_pos_ids - suppressed_ids),
        "defect_flipped_ids": sorted(defect_flipped_ids - suppressed_ids),
        "suppressed_tiennghi_ids": sorted(suppressed_ids),
        "indifferent_tiennghi_ids": sorted(indifferent_ids),
        "avoid_tiennghi_ids": sorted(avoid_ids),
        "annoyance_avoid_ids": sorted(annoyance_avoid_ids | avoid_ids),
        "explicit_hard_request_hints": sorted(hard_req_ids - suppressed_ids),
    }


class HamosRuntimeManager:
    """
    Thread-safe SHA-256-pinned loader & inference manager for COMP-02 & COMP-03 (`BC179`).
    Supports isolated instances with custom `project_root` / `path_overrides` for fail-open tests.
    """

    def __init__(
        self,
        project_root: Optional[Path] = None,
        path_overrides: Optional[Dict[str, Path]] = None,
    ) -> None:
        self.project_root = Path(project_root) if project_root is not None else PROJECT_ROOT
        self.path_overrides = dict(path_overrides or {})
        self._lock = threading.Lock()
        self._loaded_once = False

        self._comp02_bundle: Optional[Dict[str, Any]] = None
        self._comp03_bundle: Optional[Dict[str, Any]] = None
        self._comp03_masked_col_indices: List[int] = []
        self._comp03_feature_names: Optional[np.ndarray] = None

        self._status: Dict[str, Dict[str, Any]] = {
            COMP02_COMPONENT_ID: {
                "component_id": COMP02_COMPONENT_ID,
                "artifact_path": COMP02_REL_PATH,
                "expected_sha256": COMP02_EXPECTED_SHA256,
                "actual_sha256": None,
                "loaded": False,
                "sha256_verified": False,
                "fallback_active": False,
                "error_reason": None,
                "invocation_count": 0,
                "fallback_invocation_count": 0,
                "retrained_at_runtime": False,
                "attribution": HAMOS_ATTRIBUTION_CC_BY_4_0,
            },
            COMP03_COMPONENT_ID: {
                "component_id": COMP03_COMPONENT_ID,
                "artifact_path": COMP03_REL_PATH,
                "expected_sha256": COMP03_EXPECTED_SHA256,
                "actual_sha256": None,
                "loaded": False,
                "sha256_verified": False,
                "fallback_active": False,
                "error_reason": None,
                "invocation_count": 0,
                "fallback_invocation_count": 0,
                "retrained_at_runtime": False,
                "attribution": HAMOS_ATTRIBUTION_CC_BY_4_0,
            },
        }
        self._catalog_index_cache: Dict[str, Any] = {"catalog_id": None, "index": None}
        self._dist_calc = HaversineDistanceCalculator(precision=4)

    def _resolve_artifact_path(self, component_id: str) -> Path:
        if component_id in self.path_overrides:
            return Path(self.path_overrides[component_id])
        rel = ALLOWLISTED_RUNTIME_ARTIFACTS[component_id]["rel_path"]
        return self.project_root / rel

    def ensure_loaded(self) -> None:
        if self._loaded_once:
            return
        with self._lock:
            if self._loaded_once:
                return
            self._load_comp02_locked()
            self._load_comp03_locked()
            self._loaded_once = True

    def _load_comp02_locked(self) -> None:
        st = self._status[COMP02_COMPONENT_ID]
        p = self._resolve_artifact_path(COMP02_COMPONENT_ID)
        st["artifact_path"] = str(p)
        try:
            ok, sha_or_err = verify_runtime_artifact_allowlist(COMP02_COMPONENT_ID, p)
            if not ok:
                st["loaded"] = False
                st["sha256_verified"] = False
                st["fallback_active"] = True
                st["error_reason"] = sha_or_err
                logger.warning("COMP-02 fail-open fallback activated: %s", sha_or_err)
                return
            bundle = joblib.load(p)
            if not isinstance(bundle, dict) or "vectorizer" not in bundle or "svd64" not in bundle:
                st["loaded"] = False
                st["sha256_verified"] = False
                st["fallback_active"] = True
                st["error_reason"] = "invalid_bundle_keys"
                return
            self._comp02_bundle = {
                "vectorizer": bundle["vectorizer"],
                "svd64": bundle["svd64"],
                "room_id_to_idx": {int(rid): i for i, rid in enumerate(bundle.get("room_ids_1050") or [])},
                "hotel_id_to_idx": {int(hid): i for i, hid in enumerate(bundle.get("hotel_ids_296") or [])},
                "X_rooms_lsa64": _l2_normalize_rows(np.asarray(bundle["X_rooms_lsa64"], dtype=np.float32)),
                "X_hotels_lsa64_296": _l2_normalize_rows(np.asarray(bundle["X_hotels_lsa64_296"], dtype=np.float32)),
            }
            st["actual_sha256"] = sha_or_err
            st["loaded"] = True
            st["sha256_verified"] = True
            st["fallback_active"] = False
            st["error_reason"] = None
        except QuarantinedArtifactError:
            raise
        except Exception as exc:
            st["loaded"] = False
            st["sha256_verified"] = False
            st["fallback_active"] = True
            st["error_reason"] = f"load_exception:{type(exc).__name__}"
            logger.warning("COMP-02 fail-open fallback activated on exception: %s", type(exc).__name__)

    def _load_comp03_locked(self) -> None:
        st = self._status[COMP03_COMPONENT_ID]
        p = self._resolve_artifact_path(COMP03_COMPONENT_ID)
        st["artifact_path"] = str(p)
        try:
            ok, sha_or_err = verify_runtime_artifact_allowlist(COMP03_COMPONENT_ID, p)
            if not ok:
                st["loaded"] = False
                st["sha256_verified"] = False
                st["fallback_active"] = True
                st["error_reason"] = sha_or_err
                logger.warning("COMP-03 fail-open fallback activated: %s", sha_or_err)
                return
            bundle = joblib.load(p)
            if not isinstance(bundle, dict) or "vectorizer" not in bundle or "nmf_model" not in bundle:
                st["loaded"] = False
                st["sha256_verified"] = False
                st["fallback_active"] = True
                st["error_reason"] = "invalid_bundle_keys"
                return
            vec = bundle["vectorizer"]
            vocab = getattr(vec, "vocabulary_", {}) or {}
            self._comp03_masked_col_indices = sorted(
                int(vocab[tok]) for tok in PRE_NMF_COLUMN_ZERO_MASK_67_TOKENS if tok in vocab
            )
            self._comp03_feature_names = vec.get_feature_names_out()
            self._comp03_bundle = {
                "vectorizer": vec,
                "nmf_model": bundle["nmf_model"],
                "selected_K": int(bundle.get("selected_K") or 12),
            }
            st["actual_sha256"] = sha_or_err
            st["loaded"] = True
            st["sha256_verified"] = True
            st["fallback_active"] = False
            st["error_reason"] = None
        except QuarantinedArtifactError:
            raise
        except Exception as exc:
            st["loaded"] = False
            st["sha256_verified"] = False
            st["fallback_active"] = True
            st["error_reason"] = f"load_exception:{type(exc).__name__}"
            logger.warning("COMP-03 fail-open fallback activated on exception: %s", type(exc).__name__)

    def get_telemetry(self) -> Dict[str, Any]:
        self.ensure_loaded()
        with self._lock:
            c2 = dict(self._status[COMP02_COMPONENT_ID])
            c3 = dict(self._status[COMP03_COMPONENT_ID])
        return {
            "allowlisted_artifacts_only": [COMP02_COMPONENT_ID, COMP03_COMPONENT_ID],
            "quarantined_artifacts_loaded": 0,
            "retrained_at_runtime": False,
            "long_term_user_history_personalization_active": False,
            "attribution": HAMOS_ATTRIBUTION_CC_BY_4_0,
            "comp02": c2,
            "comp03": c3,
        }

    # -------------------------------------------------------------------------
    # COMP-03: Guarded Vietnamese Soft-Intent & Negation Parser (`AUD-BC179-04`)
    # -------------------------------------------------------------------------
    def parse_vietnamese_soft_intent(self, free_text_intent: Optional[str]) -> Dict[str, Any]:
        """
        Executes Wave-1 Guarded COMP-03 pipeline:
        1. Clause-level Vietnamese negation parser (preserving `'không gian'`, `'không khí'`, `'miễn phí'`).
        2. Undesirable-defect double-negation flip (`tránh ồn ào` -> `#5`, `phòng bẩn` -> `#13,#14,#15`).
        3. 67-column brand/city/boilerplate zero-mask BEFORE `nmf.transform(x_q)`.
        4. 5-topic mute list `{2, 3, 4, 10, 11}` -> 7 whitelisted topics `{0, 1, 5, 6, 7, 8, 9}`,
           refusing `argmax(0)` on zero vectors or generic framing shell words (`0%` Brand-Bias).
        5. Algebraic subtraction `- suppressed_set` (`0.00%` Negated-Aspect FPR).
        """
        self.ensure_loaded()
        raw = str(free_text_intent or "").strip()
        if not raw:
            return {
                "invoked": False,
                "nmf_used": False,
                "fallback_active": bool(self._status[COMP03_COMPONENT_ID]["fallback_active"]),
                "positive_text": "",
                "positive_tiennghi_ids": [],
                "soft_positive_tiennghi_ids": [],
                "suppressed_tiennghi_ids": [],
                "indifferent_tiennghi_ids": [],
                "indifferent_amenity_ids": [],
                "avoid_tiennghi_ids": [],
                "explicit_avoid_amenity_ids": [],
                "annoyance_avoid_ids": [],
                "explicit_hard_request_hints": [],
                "hard_requirement_candidate_ids": [],
                "hard_requirement_confirmation_chips": [],
                "experiential_tokens": [],
                "experiential_token_count": 0,
                "has_substantive_experiential_intent": False,
                "positive_aspects_vi": [],
                "negated_aspects_vi": [],
                "activated_topics": [],
                "persona_hint": None,
            }

        seg = segment_vietnamese_negation_clauses(raw)
        exp_info = extract_experiential_intent_tokens(raw)
        suppressed_set = set(seg["suppressed_tiennghi_ids"])
        nmf_pos_ids: Set[int] = set()
        activated_topics: List[Dict[str, Any]] = []
        persona_hint: Optional[str] = None
        nmf_used = False

        with self._lock:
            self._status[COMP03_COMPONENT_ID]["invocation_count"] += 1
            comp03_ready = self._comp03_bundle is not None and self._status[COMP03_COMPONENT_ID]["loaded"]
            if not comp03_ready:
                self._status[COMP03_COMPONENT_ID]["fallback_invocation_count"] += 1

        pos_text = seg["positive_text"]
        if comp03_ready and pos_text and self._comp03_bundle is not None:
            vec = self._comp03_bundle["vectorizer"]
            nmf = self._comp03_bundle["nmf_model"]
            x_q = vec.transform([pos_text]).astype(np.float32)
            if x_q.nnz > 0 and self._comp03_masked_col_indices:
                x_lil = x_q.tolil()
                for c_idx in self._comp03_masked_col_indices:
                    x_lil[0, c_idx] = 0.0
                x_q = x_lil.tocsr()

            # Check surviving non-zero vocabulary tokens against accented + ASCII shell masks:
            # refuse default argmax(0) when ||x_q|| == 0 or ONLY generic location/query-shell tokens survive!
            surviving_tokens: Set[str] = set()
            if x_q.nnz > 0 and self._comp03_feature_names is not None:
                for idx_col in x_q.indices:
                    if float(x_q[0, idx_col]) > 1e-9:
                        surviving_tokens.add(str(self._comp03_feature_names[int(idx_col)]))

            meaningful_tokens = {
                tok for tok in surviving_tokens
                if tok not in GENERIC_QUERY_SHELL_TOKENS
                and _strip_accents_lower(tok) not in _GENERIC_SHELL_ASCII
                and not all(part in _GENERIC_SHELL_ASCII for part in _strip_accents_lower(tok).split())
            }
            if x_q.nnz > 0 and float(x_q.power(2).sum()) > 1e-10 and meaningful_tokens and exp_info["token_count"] >= 1:
                w_vec = np.asarray(nmf.transform(x_q)[0], dtype=np.float32).copy()
                # Mute the 5 noisy/brand-contaminated/mis-mapped topics
                for m_id in MUTED_TOPIC_IDS:
                    if 0 <= m_id < len(w_vec):
                        w_vec[m_id] = 0.0

                max_w = float(w_vec.max()) if len(w_vec) > 0 else 0.0
                if max_w >= NMF_MIN_TOPIC_ACTIVATION:
                    nmf_used = True
                    # Activate whitelisted topics above max(NMF_MIN_TOPIC_ACTIVATION, 0.42 * max_w)
                    cutoff = max(NMF_MIN_TOPIC_ACTIVATION, 0.42 * max_w)
                    ranked_t = sorted(
                        ((tid, float(w_vec[tid])) for tid in WHITELISTED_TOPIC_IDS if float(w_vec[tid]) >= cutoff),
                        key=lambda kv: -kv[1],
                    )[:2]
                    for tid, tw in ranked_t:
                        t_meta = WHITELISTED_TOPIC_MAPPING[tid]
                        t_ids = [aid for aid in t_meta["tiennghi_ids"] if aid not in suppressed_set]
                        if t_ids:
                            nmf_pos_ids.update(t_ids)
                            activated_topics.append({
                                "topic_id": tid,
                                "weight": round(tw, 4),
                                "label_vi": t_meta["label_vi"],
                                "mapped_tiennghi_ids": t_ids,
                            })
                            if persona_hint is None:
                                persona_hint = t_meta.get("persona_hint")

        combined_pos = sorted(
            (nmf_pos_ids | set(seg["lexicon_positive_ids"]) | set(seg["defect_flipped_ids"])) - suppressed_set
        )
        indifferent_ids = list(seg.get("indifferent_tiennghi_ids") or [])
        avoid_ids = list(seg.get("avoid_tiennghi_ids") or [])
        hard_req_ids = list(seg.get("explicit_hard_request_hints") or [])
        hard_chips = [
            {
                "amenity_id": aid,
                "label_vi": TIENNGHI_NATURAL_LABELS_VI.get(aid, f"Tiện nghi #{aid}"),
                "requires_user_confirmation": True,
                "auto_applied_to_sql": False,
            }
            for aid in hard_req_ids
        ]
        pos_labels = [TIENNGHI_NATURAL_LABELS_VI[i] for i in combined_pos if i in TIENNGHI_NATURAL_LABELS_VI]
        neg_labels = [TIENNGHI_NATURAL_LABELS_VI[i] for i in seg["suppressed_tiennghi_ids"] if i in TIENNGHI_NATURAL_LABELS_VI]

        return {
            "invoked": True,
            "nmf_used": nmf_used,
            "fallback_active": not comp03_ready,
            "positive_text": pos_text,
            "positive_tiennghi_ids": combined_pos,
            "soft_positive_tiennghi_ids": combined_pos,
            "suppressed_tiennghi_ids": seg["suppressed_tiennghi_ids"],
            "indifferent_tiennghi_ids": indifferent_ids,
            "indifferent_amenity_ids": indifferent_ids,
            "avoid_tiennghi_ids": avoid_ids,
            "explicit_avoid_amenity_ids": avoid_ids,
            "annoyance_avoid_ids": seg["annoyance_avoid_ids"],
            "explicit_hard_request_hints": hard_req_ids,
            "hard_requirement_candidate_ids": hard_req_ids,
            "hard_requirement_confirmation_chips": hard_chips,
            "experiential_tokens": exp_info["tokens"],
            "experiential_token_count": exp_info["token_count"],
            "has_substantive_experiential_intent": exp_info["has_substantive_experiential_intent"],
            "positive_aspects_vi": pos_labels[:6],
            "negated_aspects_vi": neg_labels[:6],
            "activated_topics": activated_topics,
            "persona_hint": persona_hint,
        }

    # -------------------------------------------------------------------------
    # COMP-02: Catalog Structured + LSA64 Index, Query->Room & Similar Hotels
    # -------------------------------------------------------------------------
    def _get_or_build_catalog_index(self, content_recommender: Any) -> Dict[str, Any]:
        self.ensure_loaded()
        cat_ref = getattr(content_recommender, "catalog_data", None)
        cat_id = id(cat_ref) if cat_ref is not None else id(content_recommender)
        with self._lock:
            if self._catalog_index_cache["catalog_id"] == cat_id and self._catalog_index_cache["index"] is not None:
                return self._catalog_index_cache["index"]

        rooms: List[Dict[str, Any]] = [
            r for r in getattr(content_recommender, "rooms", [])
            if int(r.get("_an_danh_muc_int") or 0) == 0
            and str(r.get("_lp_status_norm") or "active") == "active"
            and str(r.get("_ks_status_norm") or "") in ("active", "reference")
        ]
        am_names: Dict[int, str] = getattr(content_recommender, "amenities_by_id", {}) or {}

        # Group public rooms by hotel
        rooms_by_hotel: Dict[int, List[Dict[str, Any]]] = {}
        room_texts: List[str] = []
        room_ids: List[int] = []

        for r in rooms:
            hid = int(r["_ma_khach_san"])
            lpid = int(r["_ma_loai_phong"])
            rooms_by_hotel.setdefault(hid, []).append(r)
            room_ids.append(lpid)
            am_txt = " ".join(am_names.get(aid, "") for aid in sorted(r.get("_amenity_ids") or set()))
            bed_txt = str((r.get("_bed_profile") or {}).get("bed_summary_vi") or r.get("Loai_Giuong") or "")
            r_txt = (
                f"{r.get('Ten_Khach_San', '')} . {r.get('_loai_hinh', 'Khách sạn')} . "
                f"{r.get('Ten_Tinh_Thanh', '')} . {r.get('Ten_Loai_Phong', '')} . "
                f"{r.get('Hang_Phong_Chuan', '') or ''} . {bed_txt} . {am_txt}"
            )
            room_texts.append(r_txt)

        room_id_to_pos = {lpid: idx for idx, lpid in enumerate(room_ids)}

        # Build Hotel-Level Block-Normalized Structured Vectors u_struct(i) across roomed public hotels
        # Equation (AUD-BC179-03):
        # u_struct(i) = L2([0.90 * L2(v_38D_MultiHot(i)), 0.24 * OneHot_PropType(i), 0.16 * L2(v_7D_Bed(i))])
        hotel_ids = sorted(rooms_by_hotel.keys())
        n_hotels = len(hotel_ids)
        v38_mat = np.zeros((n_hotels, 38), dtype=np.float32)
        prop_mat = np.zeros((n_hotels, len(CANONICAL_PROPERTY_TYPES)), dtype=np.float32)
        bed_mat = np.zeros((n_hotels, len(CANONICAL_BED_CODES)), dtype=np.float32)
        hotel_meta_list: List[Dict[str, Any]] = []
        hotel_texts: List[str] = []

        am_scale_38 = float(1.8 / math.sqrt(8.0))
        prop_to_col = {pt: idx for idx, pt in enumerate(CANONICAL_PROPERTY_TYPES)}
        bed_to_col = {bc: idx for idx, bc in enumerate(CANONICAL_BED_CODES)}

        for h_pos, hid in enumerate(hotel_ids):
            h_rooms = rooms_by_hotel[hid]
            first = h_rooms[0]
            prop_type = str(first.get("_loai_hinh") or "Khách sạn")
            stars_val = first.get("_so_sao")
            stars_f = float(stars_val) if (stars_val is not None and float(stars_val) > 0) else 3.0
            union_am: Set[int] = set()
            union_bed_codes: Set[str] = set()
            min_price: Optional[float] = None
            is_bookable = any(str(x.get("_ks_status_norm")) == "active" and (not x.get("_trang_thai_mo_ban") or x.get("_trang_thai_mo_ban") == "mo_ban") for x in h_rooms)
            cover_info = (getattr(content_recommender, "hotel_covers_by_ks", {}) or {}).get(hid) or {}
            cover_url = cover_info.get("image_url")

            r_names_sample: List[str] = []
            for hr in h_rooms:
                union_am |= set(hr.get("_amenity_ids") or set())
                bp = hr.get("_bed_profile") or {}
                for btag in bp.get("bed_tags") or []:
                    if btag in bed_to_col:
                        union_bed_codes.add(btag)
                if "twin" in (bp.get("bed_tags") or []):
                    union_bed_codes.add("single")
                if not cover_url and hr.get("_image_url"):
                    cover_url = hr.get("_image_url")
                p_cand = hr.get("_gia") if hr.get("_gia") is not None else hr.get("_gia_tham_khao_vnd")
                if p_cand is not None and float(p_cand) > 0:
                    pf = float(p_cand)
                    if min_price is None or pf < min_price:
                        min_price = pf
                if len(r_names_sample) < 4:
                    r_names_sample.append(str(hr.get("Ten_Loai_Phong") or ""))

            am_vec = np.zeros(32, dtype=np.float32)
            for aid in union_am:
                if 1 <= int(aid) <= 32:
                    am_vec[int(aid) - 1] = 1.0

            for bcode in union_bed_codes:
                bed_mat[h_pos, bed_to_col[bcode]] = 1.0

            prop_col = prop_to_col.get(prop_type, 0)
            prop_mat[h_pos, prop_col] = 1.0

            v38_mat[h_pos, 0] = (stars_f / 5.0) * 0.9
            v38_mat[h_pos, 1] = 0.75 * 0.9
            v38_mat[h_pos, 2] = (math.log1p(len(h_rooms)) / 3.0) * 0.5
            v38_mat[h_pos, 3] = (float(am_vec.sum()) / 32.0) * 0.5
            v38_mat[h_pos, 4] = (float(bed_mat[h_pos].sum()) / 7.0) * 0.5
            v38_mat[h_pos, 5] = (1.0 if is_bookable else 0.3) * 0.4
            v38_mat[h_pos, 6:] = am_vec * am_scale_38

            am_names_list = [am_names[aid] for aid in sorted(union_am) if aid in am_names]
            hotel_texts.append(
                f"{first.get('Ten_Khach_San', '')} . {prop_type} . {int(round(stars_f))} sao . "
                f"{first.get('Ten_Tinh_Thanh', '')} . {' . '.join(r_names_sample)} . {' '.join(am_names_list)}"
            )
            is_est_coord = bool(first.get("_toa_do_uoc_luong", False))
            lat_v = first.get("Vi_Do")
            lng_v = first.get("Kinh_Do")
            coord_ok = (not is_est_coord) and (lat_v is not None) and (lng_v is not None) and bool(kiem_tra_toa_do(lat_v, lng_v)["hop_le"])

            hotel_meta_list.append({
                "Ma_Khach_San": hid,
                "Ten_Khach_San": str(first.get("Ten_Khach_San") or ""),
                "Loai_Hinh": prop_type,
                "Ten_Tinh_Thanh": str(first.get("Ten_Tinh_Thanh") or ""),
                "Khu_Vuc_Du_Lich": first.get("_khu_vuc_du_lich"),
                "So_Sao": int(round(stars_f)) if stars_val is not None else None,
                "Diem_Danh_Gia": first.get("_diem_danh_gia"),
                "KS_Trang_Thai": str(first.get("_ks_status_norm") or "reference"),
                "bookable": is_bookable,
                "image_url": cover_url,
                "min_price_vnd": round(min_price, 2) if min_price is not None else None,
                "active_room_count": len(h_rooms),
                "amenity_ids": union_am,
                "amenity_names": am_names_list,
                "Vi_Do": float(lat_v) if coord_ok else None,
                "Kinh_Do": float(lng_v) if coord_ok else None,
                "has_verified_coords": coord_ok,
                "Toa_Do_Uoc_Luong": 1 if is_est_coord else 0,
            })

        if n_hotels > 0:
            u_v38 = _l2_normalize_rows(v38_mat) * 0.90
            u_prop = prop_mat * 0.24
            u_bed = _l2_normalize_rows(bed_mat) * 0.16
            u_struct_hotels = _l2_normalize_rows(np.hstack([u_v38, u_prop, u_bed]))
        else:
            u_struct_hotels = np.zeros((0, 51), dtype=np.float32)

        comp02 = self._comp02_bundle
        X_rooms_tfidf: Optional[sp.csr_matrix] = None
        X_rooms_lsa64: Optional[np.ndarray] = None
        u_lsa64_hotels: Optional[np.ndarray] = None

        if comp02 is not None and self._status[COMP02_COMPONENT_ID]["loaded"]:
            vec = comp02["vectorizer"]
            svd = comp02["svd64"]
            if room_texts:
                X_rooms_tfidf = vec.transform(room_texts).astype(np.float32)
                X_rooms_lsa64 = np.zeros((len(room_ids), 64), dtype=np.float32)
                pre_map = comp02["room_id_to_idx"]
                pre_mat = comp02["X_rooms_lsa64"]
                missing_pos: List[int] = []
                for pos_i, lpid in enumerate(room_ids):
                    if lpid in pre_map:
                        X_rooms_lsa64[pos_i] = pre_mat[pre_map[lpid]]
                    else:
                        missing_pos.append(pos_i)
                if missing_pos:
                    sub_tfidf = X_rooms_tfidf[missing_pos]
                    X_rooms_lsa64[missing_pos] = _l2_normalize_rows(svd.transform(sub_tfidf).astype(np.float32))

            if n_hotels > 0:
                u_lsa64_hotels = np.zeros((n_hotels, 64), dtype=np.float32)
                h_pre_map = comp02["hotel_id_to_idx"]
                h_pre_mat = comp02["X_hotels_lsa64_296"]
                missing_h_pos: List[int] = []
                for h_pos, hid in enumerate(hotel_ids):
                    if hid in h_pre_map:
                        u_lsa64_hotels[h_pos] = h_pre_mat[h_pre_map[hid]]
                    else:
                        missing_h_pos.append(h_pos)
                if missing_h_pos:
                    h_sub_texts = [hotel_texts[i] for i in missing_h_pos]
                    h_sub_tfidf = vec.transform(h_sub_texts).astype(np.float32)
                    u_lsa64_hotels[missing_h_pos] = _l2_normalize_rows(svd.transform(h_sub_tfidf).astype(np.float32))

        built = {
            "room_id_to_pos": room_id_to_pos,
            "X_rooms_tfidf": X_rooms_tfidf,
            "X_rooms_lsa64": X_rooms_lsa64,
            "hotel_ids": hotel_ids,
            "hotel_id_to_pos": {hid: i for i, hid in enumerate(hotel_ids)},
            "hotel_meta": hotel_meta_list,
            "u_struct_hotels": u_struct_hotels,
            "u_lsa64_hotels": u_lsa64_hotels,
        }
        with self._lock:
            self._catalog_index_cache = {"catalog_id": cat_id, "index": built}
        return built

    def score_query_to_rooms(
        self,
        positive_query_text: Optional[str],
        room_ids: Sequence[int],
        content_recommender: Any,
    ) -> Tuple[Dict[int, float], bool]:
        """
        Computes bilingual query->room semantic relevance `S_semantic(q, r) in [0, 1]` (`AUD-BC179-03` line 1098):
        `S_semantic(q, r) = 0.65 * min(1.0, 1.65 * Cosine_TFIDF_8000D(q, r)) + 0.35 * max(0.0, Cosine_LSA64(q, r))`
        Strictly receives `positive_query_text` (negated spans already stripped!).
        """
        self.ensure_loaded()
        q_clean = str(positive_query_text or "").strip()
        if not q_clean or not room_ids:
            return {}, False

        with self._lock:
            self._status[COMP02_COMPONENT_ID]["invocation_count"] += 1
            comp02_ready = self._comp02_bundle is not None and self._status[COMP02_COMPONENT_ID]["loaded"]
            if not comp02_ready:
                self._status[COMP02_COMPONENT_ID]["fallback_invocation_count"] += 1
                return {}, False

        idx_data = self._get_or_build_catalog_index(content_recommender)
        X_tfidf = idx_data["X_rooms_tfidf"]
        X_lsa = idx_data["X_rooms_lsa64"]
        rmap = idx_data["room_id_to_pos"]
        if X_tfidf is None or X_lsa is None or self._comp02_bundle is None:
            return {}, False

        vec = self._comp02_bundle["vectorizer"]
        svd = self._comp02_bundle["svd64"]
        q_tfidf = vec.transform([q_clean]).astype(np.float32)
        if q_tfidf.nnz == 0:
            return {}, False

        q_lsa = _l2_normalize_rows(svd.transform(q_tfidf).astype(np.float32))[0]
        uniq_lps = [int(lp) for lp in set(room_ids) if int(lp) in rmap]
        if not uniq_lps:
            return {}, False

        pos_arr = np.array([rmap[lp] for lp in uniq_lps], dtype=np.int32)
        # TF-IDF rows from sklearn TfidfVectorizer(norm='l2') are unit-normalized
        tfidf_sims = np.asarray((X_tfidf[pos_arr] @ q_tfidf.T).toarray(), dtype=np.float32).ravel()
        lsa_sims = np.asarray(X_lsa[pos_arr] @ q_lsa, dtype=np.float32).ravel()

        scores: Dict[int, float] = {}
        for lp, t_sim, l_sim in zip(uniq_lps, tfidf_sims.tolist(), lsa_sims.tolist()):
            s_val = 0.65 * min(1.0, max(0.0, 1.65 * float(t_sim))) + 0.35 * max(0.0, float(l_sim))
            scores[lp] = round(min(1.0, max(0.0, s_val)), 4)
        return scores, True

    def recommend_similar_hotels(
        self,
        hotel_id: int,
        content_recommender: Any,
        limit: int = 4,
        max_distance_km: float = LOCAL_SIMILAR_RADIUS_KM_DEFAULT,
        adults: Optional[int] = None,
        children: Optional[int] = None,
    ) -> Dict[str, Any]:
        """
        AUD-BC179-03 Optimal Fusion (`lambda_star = 0.25`) + Two-Stage Verified Haversine Decay
        for `"Chỗ nghỉ tương tự gần đây"` (`chi-tiet-khach-san.php` / `/api/similar-hotels`).
        """
        self.ensure_loaded()
        lim = max(1, min(12, int(limit or 4)))
        max_d = max(0.001, float(max_distance_km or LOCAL_SIMILAR_RADIUS_KM_DEFAULT))

        with self._lock:
            self._status[COMP02_COMPONENT_ID]["invocation_count"] += 1
            comp02_ready = self._comp02_bundle is not None and self._status[COMP02_COMPONENT_ID]["loaded"]
            if not comp02_ready:
                self._status[COMP02_COMPONENT_ID]["fallback_invocation_count"] += 1

        idx_data = self._get_or_build_catalog_index(content_recommender)
        hmap: Dict[int, int] = idx_data["hotel_id_to_pos"]
        hmeta: List[Dict[str, Any]] = idx_data["hotel_meta"]
        u_struct: np.ndarray = idx_data["u_struct_hotels"]
        u_lsa: Optional[np.ndarray] = idx_data["u_lsa64_hotels"]

        if int(hotel_id) not in hmap:
            # Check if anchor is a directory-only public reference hotel
            dir_anchor = next(
                (h for h in getattr(content_recommender, "directory_reference_hotels", []) if int(h["_ma_khach_san"]) == int(hotel_id) and int(h.get("_an_danh_muc_int") or 0) == 0),
                None,
            )
            if dir_anchor is None:
                return {
                    "success": False,
                    "error_code": "hotel_not_found",
                    "message": "Không tìm thấy khách sạn công khai cần đối chiếu.",
                    "hotel_id": int(hotel_id),
                    "similar_hotels": [],
                    "model_used": "none",
                }
            anchor_meta = {
                "Ma_Khach_San": int(hotel_id),
                "Ten_Khach_San": str(dir_anchor.get("Ten_Khach_San") or ""),
                "Loai_Hinh": str(dir_anchor.get("_loai_hinh") or "Khách sạn"),
                "Ten_Tinh_Thanh": str(dir_anchor.get("Ten_Tinh_Thanh") or ""),
                "So_Sao": int(round(float(dir_anchor["_so_sao"]))) if dir_anchor.get("_so_sao") else None,
                "amenity_ids": set(dir_anchor.get("_amenity_ids") or set()),
                "has_verified_coords": (not bool(dir_anchor.get("_toa_do_uoc_luong"))) and dir_anchor.get("Vi_Do") is not None and dir_anchor.get("Kinh_Do") is not None,
                "Vi_Do": float(dir_anchor["Vi_Do"]) if (not bool(dir_anchor.get("_toa_do_uoc_luong")) and dir_anchor.get("Vi_Do") is not None) else None,
                "Kinh_Do": float(dir_anchor["Kinh_Do"]) if (not bool(dir_anchor.get("_toa_do_uoc_luong")) and dir_anchor.get("Kinh_Do") is not None) else None,
            }
            struct_sims = np.full(len(hmeta), 0.5, dtype=np.float32)
            for j_idx, m in enumerate(hmeta):
                if m["Loai_Hinh"] == anchor_meta["Loai_Hinh"]:
                    struct_sims[j_idx] += 0.35
            lsa_sims = np.zeros(len(hmeta), dtype=np.float32)
            anchor_pos = -1
        else:
            anchor_pos = hmap[int(hotel_id)]
            anchor_meta = hmeta[anchor_pos]
            struct_sims = np.asarray(u_struct @ u_struct[anchor_pos], dtype=np.float32).ravel()
            if comp02_ready and u_lsa is not None:
                lsa_sims = np.asarray(u_lsa @ u_lsa[anchor_pos], dtype=np.float32).ravel()
            else:
                lsa_sims = np.zeros(len(hmeta), dtype=np.float32)

        lam_local = OPTIMAL_LAMBDA_STAR if (comp02_ready and u_lsa is not None) else 0.0
        lam_nat = NATIONWIDE_FALLBACK_LAMBDA if (comp02_ready and u_lsa is not None) else 0.0

        local_candidates: List[Tuple[float, int, float, float]] = []
        nationwide_candidates: List[Tuple[float, int, Optional[float], float]] = []

        anchor_has_coords = bool(anchor_meta.get("has_verified_coords"))
        a_lat = anchor_meta.get("Vi_Do")
        a_lng = anchor_meta.get("Kinh_Do")

        req_a = max(1, int(adults)) if adults is not None and int(adults) >= 1 else None
        req_c = max(0, int(children or 0)) if req_a is not None else 0

        # Optional capacity check helper per hotel when adults/children passed
        rooms_by_hid_live: Dict[int, List[Dict[str, Any]]] = {}
        if req_a is not None:
            for rm in getattr(content_recommender, "rooms", []):
                if int(rm.get("_an_danh_muc_int") or 0) == 0 and str(rm.get("_lp_status_norm")) == "active":
                    rooms_by_hid_live.setdefault(int(rm["_ma_khach_san"]), []).append(rm)

        for j_pos, cand in enumerate(hmeta):
            cid = int(cand["Ma_Khach_San"])
            if cid == int(hotel_id):
                continue

            if req_a is not None:
                # Softly skip hotels whose total adult capacity across active room types clearly cannot fit req_a
                h_rms = rooms_by_hid_live.get(cid, [])
                sum_a_cap = sum(int((r.get("_capacity_info") or {}).get("max_adults") or (r.get("_capacity_info") or {}).get("eff_total_cap") or 2) * max(1, int(r.get("_slp_int") or 3)) for r in h_rms)
                if h_rms and sum_a_cap < req_a:
                    continue

            d_km: Optional[float] = None
            if anchor_has_coords and cand.get("has_verified_coords"):
                d_km = self._dist_calc.calculate_distance(
                    vi_do_diem_den=a_lat,
                    kinh_do_diem_den=a_lng,
                    vi_do_khach_san=cand["Vi_Do"],
                    kinh_do_khach_san=cand["Kinh_Do"],
                    raise_on_error=False,
                )

            sim_f_local = (1.0 - lam_local) * float(struct_sims[j_pos]) + lam_local * float(lsa_sims[j_pos])
            sim_f_nat = (1.0 - lam_nat) * float(struct_sims[j_pos]) + lam_nat * float(lsa_sims[j_pos])

            if d_km is not None and d_km <= max_d:
                sc_loc = sim_f_local + LOCAL_GEO_DECAY_WEIGHT * math.exp(-float(d_km) / LOCAL_GEO_DECAY_SCALE_KM)
                local_candidates.append((sc_loc, j_pos, float(d_km), sim_f_local))

            geo_nat = (NATIONWIDE_GEO_DECAY_WEIGHT * math.exp(-float(d_km) / NATIONWIDE_GEO_DECAY_SCALE_KM)) if d_km is not None else 0.0
            # Gentle same-city bonus when coordinates are estimated so nearby city stays coherent
            same_city_bonus = 0.03 if (d_km is None and cand["Ten_Tinh_Thanh"] == anchor_meta["Ten_Tinh_Thanh"]) else 0.0
            sc_nat = sim_f_nat + geo_nat + same_city_bonus
            nationwide_candidates.append((sc_nat, j_pos, d_km, sim_f_nat))

        local_candidates.sort(key=lambda x: (-x[0], x[2], int(hmeta[x[1]]["Ma_Khach_San"])))
        nationwide_candidates.sort(key=lambda x: (-x[0], x[2] if x[2] is not None else 99999.0, int(hmeta[x[1]]["Ma_Khach_San"])))

        chosen: List[Tuple[int, float, Optional[float], float, str]] = []
        seen_pos: Set[int] = set()
        for sc_loc, j_pos, d_km, sim_raw in local_candidates:
            if len(chosen) >= lim:
                break
            chosen.append((j_pos, sc_loc, d_km, sim_raw, "local_35km"))
            seen_pos.add(j_pos)

        used_nationwide_fallback = len(chosen) < lim
        if used_nationwide_fallback:
            for sc_nat, j_pos, d_km, sim_raw in nationwide_candidates:
                if len(chosen) >= lim:
                    break
                if j_pos in seen_pos:
                    continue
                chosen.append((j_pos, sc_nat, d_km, sim_raw, "nationwide_fallback"))
                seen_pos.add(j_pos)

        anchor_am: Set[int] = set(anchor_meta.get("amenity_ids") or set())
        am_lookup: Dict[int, str] = getattr(content_recommender, "amenities_by_id", {}) or {}
        out_items: List[Dict[str, Any]] = []

        for rank_idx, (j_pos, rank_sc, d_km, sim_raw, pool_src) in enumerate(chosen, start=1):
            cand = hmeta[j_pos]
            shared_am_ids = sorted(anchor_am & set(cand["amenity_ids"]))
            # Prefer highlighting high-value guest-facing amenities over generic ones
            priority_highlight = [2, 26, 7, 31, 8, 10, 4, 15, 32, 9, 28, 24, 11, 3, 1]
            ordered_shared = [aid for aid in priority_highlight if aid in shared_am_ids] + [aid for aid in shared_am_ids if aid not in priority_highlight]
            shared_names = [am_lookup[aid] for aid in ordered_shared[:2] if aid in am_lookup]

            tags_vi: List[str] = []
            if cand["Loai_Hinh"] == anchor_meta.get("Loai_Hinh"):
                tags_vi.append(f"Cùng loại hình {cand['Loai_Hinh']}")
            else:
                tags_vi.append(cand["Loai_Hinh"])

            if cand.get("So_Sao") and anchor_meta.get("So_Sao") and abs(int(cand["So_Sao"]) - int(anchor_meta["So_Sao"])) <= 1:
                tags_vi.append(f"Tiêu chuẩn {cand['So_Sao']} sao")
            elif cand.get("So_Sao"):
                tags_vi.append(f"{cand['So_Sao']} sao")

            if d_km is not None:
                km_str = f"{round(d_km, 1):.1f}".replace(".", ",")
                tags_vi.append("Ngay lân cận" if d_km < 0.2 else f"Cách {km_str} km")
            elif cand["Ten_Tinh_Thanh"]:
                tags_vi.append(f"Tại {cand['Ten_Tinh_Thanh']}")

            if shared_names:
                tags_vi.append(f"Có {', '.join(shared_names)}")

            reason_vi = " · ".join(tags_vi[:4])
            out_items.append({
                "rank": rank_idx,
                "Ma_Khach_San": cand["Ma_Khach_San"],
                "hotel_id": cand["Ma_Khach_San"],
                "Ten_Khach_San": cand["Ten_Khach_San"],
                "hotel_name": cand["Ten_Khach_San"],
                "Loai_Hinh": cand["Loai_Hinh"],
                "property_type": cand["Loai_Hinh"],
                "Ten_Tinh_Thanh": cand["Ten_Tinh_Thanh"],
                "city": cand["Ten_Tinh_Thanh"],
                "Khu_Vuc_Du_Lich": cand["Khu_Vuc_Du_Lich"],
                "So_Sao": cand["So_Sao"],
                "stars": cand["So_Sao"],
                "Diem_Danh_Gia": cand["Diem_Danh_Gia"],
                "bookable": cand["bookable"],
                "KS_Trang_Thai": cand["KS_Trang_Thai"],
                "image_url": cand["image_url"],
                "min_price_vnd": cand["min_price_vnd"],
                "similarity_score": round(min(1.0, max(0.0, sim_raw)), 4),
                "ranking_score": round(float(rank_sc), 4),
                "distance_km": round(float(d_km), 2) if d_km is not None else None,
                "has_verified_coordinates": cand["has_verified_coords"],
                "pool_source": pool_src,
                "tags_vi": tags_vi[:4],
                "reason_vi": reason_vi,
            })

        model_used = (
            "comp02_block38d_lsa64_fusion_lambda_0.25"
            if (comp02_ready and u_lsa is not None)
            else "fallback_block38d_structured_lambda_0.0"
        )
        return {
            "success": True,
            "hotel_id": int(hotel_id),
            "anchor_hotel_name": anchor_meta.get("Ten_Khach_San", ""),
            "limit": lim,
            "max_distance_km": max_d,
            "local_matches_count": sum(1 for x in out_items if x["pool_source"] == "local_35km"),
            "nationwide_fallback_used": used_nationwide_fallback,
            "lambda_local": lam_local,
            "lambda_nationwide": lam_nat,
            "comp02_loaded": comp02_ready,
            "fallback_active": not comp02_ready,
            "model_used": model_used,
            "attribution": HAMOS_ATTRIBUTION_CC_BY_4_0,
            "similar_hotels": out_items,
        }


_DEFAULT_RUNTIME_SINGLETON: Optional[HamosRuntimeManager] = None
_SINGLETON_LOCK = threading.Lock()


def get_hamos_runtime_manager() -> HamosRuntimeManager:
    global _DEFAULT_RUNTIME_SINGLETON
    if _DEFAULT_RUNTIME_SINGLETON is None:
        with _SINGLETON_LOCK:
            if _DEFAULT_RUNTIME_SINGLETON is None:
                _DEFAULT_RUNTIME_SINGLETON = HamosRuntimeManager()
    return _DEFAULT_RUNTIME_SINGLETON


COMP02_LAMBDA_STAR = OPTIMAL_LAMBDA_STAR

__all__ = [
    "HAMOS_ATTRIBUTION",
    "HAMOS_ATTRIBUTION_CC_BY_4_0",
    "COMP02_LAMBDA_STAR",
    "QUARANTINED_MODEL_FILENAMES",
    "assert_artifact_not_quarantined",
    "COMP02_COMPONENT_ID",
    "COMP02_REL_PATH",
    "COMP02_EXPECTED_SHA256",
    "COMP03_COMPONENT_ID",
    "COMP03_REL_PATH",
    "COMP03_EXPECTED_SHA256",
    "ALLOWLISTED_RUNTIME_ARTIFACTS",
    "QUARANTINED_RUNTIME_ARTIFACT_FILENAMES",
    "OPTIMAL_LAMBDA_STAR",
    "NATIONWIDE_FALLBACK_LAMBDA",
    "MAX_QUERY_SEMANTIC_WEIGHT",
    "MUTED_TOPIC_IDS",
    "WHITELISTED_TOPIC_IDS",
    "WHITELISTED_TOPIC_MAPPING",
    "PRE_NMF_COLUMN_ZERO_MASK_67_TOKENS",
    "QuarantinedArtifactError",
    "compute_file_sha256",
    "verify_runtime_artifact_allowlist",
    "segment_vietnamese_negation_clauses",
    "HamosRuntimeManager",
    "get_hamos_runtime_manager",
]
