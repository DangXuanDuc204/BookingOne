"""
BC180 WP1 (AUD-180-10) — Strictly Isolated Localhost Academic Research EUR Price Prediction Engine.

GOVERNANCE & STRICT ISOLATION INVARIANTS:
1. LOCALHOST-ONLY ACADEMIC RESEARCH DEMO:
   - Strictly gated to `127.0.0.1` / `::1` (with zero non-local proxy headers) + internal API token.
   - Serves BOTH BC178B Chronological Random Forest (`eur_adr_random_forest_bc178b.joblib`)
     and BC178B Chronological XGBoost Champion (`eur_adr_champion_bc178b.joblib`) trained on
     Portugal Hotel Booking Demand (2015-2017, train N=51,372, val N=11,010, test N=11,006).
2. ZERO CUSTOMER RUNTIME CONTAMINATION:
   - NEVER imported or invoked by `/api/recommendations`, `/api/similar-hotels`,
     `/api/service-recommendations`, `/api/price-model-status`, or customer Checkout (`GIA_PHONG`).
   - Does NOT touch `HamosRuntimeManager` (customer recommender allowlist remains strictly
     `COMP-02` & `COMP-03` ONLY; `quarantined_artifacts_loaded == 0`).
   - `models/bookingone_price_model_vnd.joblib` remains ABSENT and `/api/price-model-status`
     remains locked at `CHUA_DU_DU_LIEU`.
3. ZERO EUR->VND FX CONVERSION & ZERO FABRICATED INPUTS:
   - Strictly `currency = "EUR"`, `usable_for_vietnam_vnd = False`.
   - Enforces exact `prepare_eur_features()` `np.float32` numeric + `str` categorical dtypes
     (`arrival_month_cat = f"M{m:02d}"`), eliminating the float64 XGBoost inference drift bug.
   - Reports both Scale-Adaptive Relative and Additive Split-Conformal 80% / 90% intervals
     calibrated strictly on chronological `val (N=11,010)`.
   - Transparently lists every omitted optional feature filled with `train (N=51,372)` defaults.
"""

from __future__ import annotations

import hashlib
import threading
from datetime import date, datetime, timedelta
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

import joblib
import numpy as np
import pandas as pd

PROJECT_ROOT = Path(__file__).resolve().parent.parent

XGB_MODEL_REL_PATH = "models/mo_hinh_he_tu_van/du_doan_gia/mo_hinh_gia_tham_chieu_chinh.joblib"
RF_MODEL_REL_PATH = "models/mo_hinh_he_tu_van/du_doan_gia/mo_hinh_gia_random_forest.joblib"

SCOPE_ISOLATION_STAMP = (
    "LOCALHOST_ACADEMIC_RESEARCH_DEMO_ONLY__PORTUGAL_EUR_2015_2017__NEVER_FOR_VIETNAM_VND"
)

DOMAIN_DISCLAIMER_VI = (
    "Mô hình học máy dự đoán ADR (EUR/đêm) huấn luyện trên bộ dữ liệu Hotel Booking Demand "
    "(Bồ Đào Nha, 2015–2017, N=73.388). Chỉ dùng cho thực nghiệm học thuật cục bộ trên Localhost; "
    "tuyệt đối không quy đổi sang VNĐ và không can thiệp vào bảng giá GIA_PHONG hay xếp hạng khách sạn Việt Nam."
)

EUR_NUMERIC_FEATURES: Tuple[str, ...] = (
    "lead_time",
    "arrival_year",
    "arrival_week",
    "arrival_day_of_month",
    "stays_in_weekend_nights",
    "stays_in_week_nights",
    "total_nights",
    "weekend_night_ratio",
    "adults",
    "children",
    "babies",
    "party_size",
    "is_family",
    "is_repeated_guest",
    "previous_cancellations",
    "previous_bookings_not_canceled",
)

EUR_CATEGORICAL_FEATURES: Tuple[str, ...] = (
    "hotel_type",
    "arrival_month_cat",
    "meal",
    "country",
    "market_segment",
    "distribution_channel",
    "customer_type",
    "deposit_type",
    "reserved_room_type",
    "inferred_trip_persona",
)

# Exact training-split (N=51,372) defaults — never fabricated from test or user guesses
TRAIN_N51372_DEFAULTS: Dict[str, Any] = {
    "hotel_type": "City Hotel",
    "reserved_room_type": "A",
    "meal": "BB",
    "lead_time": 40,
    "country": "PRT",
    "market_segment": "Online TA",
    "distribution_channel": "TA/TO",
    "customer_type": "Transient",
    "deposit_type": "No Deposit",
    "is_repeated_guest": 0,
    "previous_cancellations": 0,
    "previous_bookings_not_canceled": 0,
}

VALID_HOTEL_TYPES = {"City Hotel", "Resort Hotel"}
VALID_ROOM_TYPES = {"A", "B", "C", "D", "E", "F", "G", "H", "L", "P"}
VALID_MEALS = {"BB", "HB", "SC", "FB", "Undefined"}
CANONICAL_PORTUGAL_TRIP_PERSONAS = {
    "business_solo",
    "couple_leisure",
    "family_kids",
    "group_friends",
}
DECLARED_TRIP_TYPE_TO_PERSONA_HINT: Dict[str, str] = {
    # 4 canonical Portugal enums
    "business_solo": "business_solo",
    "couple_leisure": "couple_leisure",
    "family_kids": "family_kids",
    "group_friends": "group_friends",
    # Short English aliases
    "business": "business_solo",
    "solo": "business_solo",
    "couple": "couple_leisure",
    "leisure": "couple_leisure",
    "family": "family_kids",
    "group": "group_friends",
    # Vietnamese BookingOne slugs
    "cong_tac": "business_solo",
    "mot_minh": "business_solo",
    "tiet_kiem": "business_solo",
    "luu_tru_dai_ngay": "business_solo",
    "cap_doi": "couple_leisure",
    "nghi_duong": "couple_leisure",
    "gia_dinh": "family_kids",
    "nhom_ban": "group_friends",
}
VALID_TRIP_TYPES = set(DECLARED_TRIP_TYPE_TO_PERSONA_HINT.keys())

TRIP_PERSONA_HONESTY_NOTE_VI = (
    "Đặc trưng `inferred_trip_persona` đưa vào mô hình RF/XGBoost được suy luận tất định từ cấu trúc "
    "(adults, children, babies) theo đúng lược đồ dữ liệu Hotel Booking Demand (Bồ Đào Nha, không có cột "
    "loại chuyến đi tự khai báo): children+babies > 0 -> family_kids; adults == 1 -> business_solo; "
    "adults == 2 -> couple_leisure; adults >= 3 -> group_friends. Tham số `declared_trip_type` (hỗ trợ cả "
    "slug tiếng Việt và tiếng Anh) được ghi nhận để minh bạch giao diện và không tự ý làm lệch đầu vào mô hình "
    "khi số lượng khách không thay đổi."
)

# Split-Conformal quantiles calibrated strictly on chronological val (N=11,010)
CONFORMAL_CALIBRATION_BC180: Dict[str, Dict[str, Any]] = {
    "xgboost_champion_bc178b": {
        "q_80_additive_eur": 26.3246,
        "q_90_additive_eur": 36.5303,
        "r_80_relative": 0.3067,
        "r_90_relative": 0.4033,
        "offline_benchmarks": {
            "val_mae_eur": 16.4395,
            "val_r2": 0.6638,
            "test_mae_eur": 23.5093,
            "test_rmse_eur": 29.9931,
            "test_r2": 0.6667,
            "test_coverage_relative_80_90": [0.8005, 0.9204],
            "test_coverage_additive_80_90": [0.6239, 0.7940],
        },
    },
    "random_forest_chrono_bc178b": {
        "q_80_additive_eur": 27.8028,
        "q_90_additive_eur": 38.9810,
        "r_80_relative": 0.3158,
        "r_90_relative": 0.4415,
        "offline_benchmarks": {
            "val_mae_eur": 17.0730,
            "val_r2": 0.6263,
            "test_mae_eur": 24.5004,
            "test_rmse_eur": 31.7988,
            "test_r2": 0.6254,
            "test_coverage_relative_80_90": [0.8001, 0.9317],
            "test_coverage_additive_80_90": [0.6480, 0.8033],
        },
    },
}

_LOCALHOST_ADDRS = frozenset({"127.0.0.1", "::1", "localhost"})


def is_strictly_localhost_request(
    remote_addr: Optional[str],
    headers: Optional[Dict[str, Any]] = None,
) -> Tuple[bool, str]:
    """Enforces strict localhost-only execution (127.0.0.1 / ::1 and no external proxy forwarding)."""
    addr = str(remote_addr or "").strip()
    if addr not in _LOCALHOST_ADDRS:
        return False, f"remote_addr '{addr}' is not localhost (127.0.0.1 / ::1)."
    hdrs = headers or {}
    for hk in ("X-Forwarded-For", "x-forwarded-for", "X-Real-IP", "x-real-ip", "Forwarded", "forwarded"):
        val = hdrs.get(hk)
        if val is not None and str(val).strip():
            # Allow only if every forwarded hop is strictly localhost
            hops = [h.strip() for h in str(val).split(",") if h.strip()]
            if any(h not in _LOCALHOST_ADDRS for h in hops):
                return False, f"Non-local forwarding header '{hk}' is prohibited on localhost-only research API."
    return True, "ok"


def _parse_iso_date(raw: Any) -> Optional[date]:
    if raw is None:
        return None
    s = str(raw).strip()
    if not s:
        return None
    try:
        return datetime.strptime(s, "%Y-%m-%d").date()
    except ValueError:
        return None


def _count_weekend_and_week_nights(checkin: date, total_nights: int) -> Tuple[int, int]:
    """Counts Friday/Saturday nights as weekend nights and Sun..Thu as week nights."""
    wknd = 0
    wk = 0
    for offset in range(total_nights):
        d = checkin + timedelta(days=offset)
        # weekday(): Mon=0..Thu=3, Fri=4, Sat=5, Sun=6
        if d.weekday() in (4, 5):
            wknd += 1
        else:
            wk += 1
    return wknd, wk


def infer_portugal_trip_persona(adults: int, children: int, babies: int) -> str:
    """Deterministic structural persona rule matching Portugal BC178B dataset schema."""
    if (children + babies) > 0:
        return "family_kids"
    if adults == 1:
        return "business_solo"
    if adults == 2:
        return "couple_leisure"
    return "group_friends"


def build_exact_eur_feature_frame(payload: Dict[str, Any]) -> Tuple[pd.DataFrame, Dict[str, Any]]:
    """
    Validates request payload and builds a 1-row DataFrame matching exact
    `prepare_eur_features()` `np.float32` numeric + `str` categorical dtypes (0 drift!).
    Returns `(X_df, echo_metadata)`. Raises `ValueError` on invalid required inputs.
    """
    if not isinstance(payload, dict):
        raise ValueError("Request body must be a JSON object.")

    def _req_int(key: str, min_v: int, max_v: int, default: Optional[int] = None) -> Tuple[int, bool]:
        raw = payload.get(key)
        if raw is None or (isinstance(raw, str) and raw.strip() == ""):
            if default is not None:
                return int(default), True
            raise ValueError(f"Thiếu tham số bắt buộc '{key}'.")
        if isinstance(raw, bool):
            raise ValueError(f"Tham số '{key}' phải là số nguyên.")
        try:
            iv = int(raw)
        except (TypeError, ValueError) as exc:
            raise ValueError(f"Tham số '{key}' phải là số nguyên hợp lệ.") from exc
        if iv < min_v or iv > max_v:
            raise ValueError(f"Tham số '{key}' phải nằm trong khoảng [{min_v}, {max_v}].")
        return iv, False

    adults, _ = _req_int("adults", 1, 10)
    children, _ = _req_int("children", 0, 10, default=0)
    babies, _ = _req_int("babies", 0, 5, default=0)

    checkin_dt = _parse_iso_date(payload.get("checkin_date") or payload.get("checkin"))
    if checkin_dt is None:
        raise ValueError("checkin_date là bắt buộc và phải có định dạng YYYY-MM-DD.")

    checkout_raw = payload.get("checkout_date") or payload.get("checkout")
    nights_raw = payload.get("nights")
    if nights_raw is not None and str(nights_raw).strip() != "":
        total_nights, _ = _req_int("nights", 1, 30)
    elif checkout_raw is not None and str(checkout_raw).strip() != "":
        checkout_dt = _parse_iso_date(checkout_raw)
        if checkout_dt is None:
            raise ValueError("checkout_date phải có định dạng YYYY-MM-DD.")
        delta_days = (checkout_dt - checkin_dt).days
        if delta_days < 1 or delta_days > 30:
            raise ValueError("Số đêm (checkout_date - checkin_date) phải nằm trong khoảng [1, 30].")
        total_nights = delta_days
    else:
        raise ValueError("Cần cung cấp 'nights' (1..30) hoặc 'checkout_date'.")

    # Optional features with explicit train(N=51,372) default tracking
    imputed_defaults_applied: Dict[str, Any] = {}

    def _opt_str(key: str, allowed: Optional[set] = None) -> str:
        raw = payload.get(key)
        if raw is None or str(raw).strip() == "":
            val = str(TRAIN_N51372_DEFAULTS[key])
            imputed_defaults_applied[key] = val
            return val
        val = str(raw).strip()
        if allowed is not None and val not in allowed:
            raise ValueError(f"Tham số '{key}'='{val}' không thuộc tập hợp lệ {sorted(allowed)}.")
        return val

    hotel_type = _opt_str("hotel_type", VALID_HOTEL_TYPES)
    reserved_room_type = _opt_str("reserved_room_type", VALID_ROOM_TYPES)
    meal = _opt_str("meal", VALID_MEALS)
    country = _opt_str("country").upper()[:3]
    market_segment = _opt_str("market_segment")
    distribution_channel = _opt_str("distribution_channel")
    customer_type = _opt_str("customer_type")
    deposit_type = _opt_str("deposit_type")

    lead_time, lt_imp = _req_int("lead_time", 0, 730, default=int(TRAIN_N51372_DEFAULTS["lead_time"]))
    if lt_imp:
        imputed_defaults_applied["lead_time"] = lead_time

    is_repeated_guest, rep_imp = _req_int("is_repeated_guest", 0, 1, default=0)
    if rep_imp:
        imputed_defaults_applied["is_repeated_guest"] = 0
    previous_cancellations, pc_imp = _req_int("previous_cancellations", 0, 50, default=0)
    if pc_imp:
        imputed_defaults_applied["previous_cancellations"] = 0
    previous_bookings_not_canceled, pbn_imp = _req_int("previous_bookings_not_canceled", 0, 100, default=0)
    if pbn_imp:
        imputed_defaults_applied["previous_bookings_not_canceled"] = 0

    declared_trip_type_raw = payload.get("trip_type")
    if declared_trip_type_raw is None or str(declared_trip_type_raw).strip() == "":
        declared_trip_type_raw = payload.get("declared_trip_type")
    declared_trip_type: Optional[str] = None
    if declared_trip_type_raw is not None and str(declared_trip_type_raw).strip() != "":
        declared_trip_type = str(declared_trip_type_raw).strip().lower().replace("-", "_").replace(" ", "_")
        if declared_trip_type not in VALID_TRIP_TYPES:
            raise ValueError(f"trip_type phải thuộc {sorted(VALID_TRIP_TYPES)}.")

    model_inferred_trip_persona = infer_portugal_trip_persona(adults, children, babies)

    # Arrival calendar features + explicit out-of-period year clamp warning (Portugal dataset covers 2015..2017)
    raw_year = checkin_dt.year
    out_of_period_year_clamped = False
    if raw_year > 2017:
        eff_year = 2017
        out_of_period_year_clamped = True
    elif raw_year < 2015:
        eff_year = 2015
        out_of_period_year_clamped = True
    else:
        eff_year = raw_year

    arrival_week = int(checkin_dt.isocalendar().week)
    arrival_day_of_month = int(checkin_dt.day)
    arrival_month_cat = f"M{checkin_dt.month:02d}"
    wknd_nights, wk_nights = _count_weekend_and_week_nights(checkin_dt, total_nights)
    weekend_night_ratio = float(wknd_nights) / float(max(1, total_nights))
    party_size = adults + children + babies
    is_family = 1 if (children + babies) > 0 else 0

    row_num = {
        "lead_time": lead_time,
        "arrival_year": eff_year,
        "arrival_week": arrival_week,
        "arrival_day_of_month": arrival_day_of_month,
        "stays_in_weekend_nights": wknd_nights,
        "stays_in_week_nights": wk_nights,
        "total_nights": total_nights,
        "weekend_night_ratio": weekend_night_ratio,
        "adults": adults,
        "children": children,
        "babies": babies,
        "party_size": party_size,
        "is_family": is_family,
        "is_repeated_guest": is_repeated_guest,
        "previous_cancellations": previous_cancellations,
        "previous_bookings_not_canceled": previous_bookings_not_canceled,
    }
    row_cat = {
        "hotel_type": hotel_type,
        "arrival_month_cat": arrival_month_cat,
        "meal": meal,
        "country": country,
        "market_segment": market_segment,
        "distribution_channel": distribution_channel,
        "customer_type": customer_type,
        "deposit_type": deposit_type,
        "reserved_room_type": reserved_room_type,
        "inferred_trip_persona": model_inferred_trip_persona,
    }

    # Exact prepare_eur_features() column ordering & strict np.float32 / str dtypes!
    df = pd.DataFrame(index=[0])
    for c in EUR_NUMERIC_FEATURES:
        df[c] = pd.Series([row_num[c]], dtype=np.float32)
    for c in EUR_CATEGORICAL_FEATURES:
        df[c] = pd.Series([str(row_cat[c])], dtype="object")

    echo = {
        "checkin_date": checkin_dt.isoformat(),
        "total_nights": total_nights,
        "stays_in_weekend_nights": wknd_nights,
        "stays_in_week_nights": wk_nights,
        "adults": adults,
        "children": children,
        "babies": babies,
        "hotel_type": hotel_type,
        "reserved_room_type": reserved_room_type,
        "meal": meal,
        "arrival_month_cat": arrival_month_cat,
        "requested_arrival_year": raw_year,
        "effective_model_arrival_year": eff_year,
        "out_of_period_year_clamped": out_of_period_year_clamped,
        "out_of_period_warning": out_of_period_year_clamped,
        "declared_trip_type": declared_trip_type,
        "declared_trip_type_reference_persona": (
            DECLARED_TRIP_TYPE_TO_PERSONA_HINT.get(declared_trip_type)
            if declared_trip_type is not None
            else None
        ),
        "model_inferred_trip_persona": model_inferred_trip_persona,
        "trip_persona_honesty_note_vi": TRIP_PERSONA_HONESTY_NOTE_VI,
        "imputed_defaults_source": "portugal_bookings_clean_bc178b.csv (split=='train', N=51,372)",
        "imputed_defaults_applied": imputed_defaults_applied,
    }
    return df, echo


def _format_model_prediction(model_key: str, y_hat: float, total_nights: int) -> Dict[str, Any]:
    cal = CONFORMAL_CALIBRATION_BC180[model_key]
    pred_adr = round(max(0.0, float(y_hat)), 2)
    q80 = float(cal["q_80_additive_eur"])
    q90 = float(cal["q_90_additive_eur"])
    r80 = float(cal["r_80_relative"])
    r90 = float(cal["r_90_relative"])

    return {
        "predicted_adr_eur": pred_adr,
        "estimated_total_stay_eur": round(pred_adr * total_nights, 2),
        "total_stay_eur": round(pred_adr * total_nights, 2),
        "conformal_80pct_additive_eur": [round(max(0.0, pred_adr - q80), 2), round(pred_adr + q80, 2)],
        "conformal_90pct_additive_eur": [round(max(0.0, pred_adr - q90), 2), round(pred_adr + q90, 2)],
        "conformal_80pct_relative_eur": [
            round(max(0.0, pred_adr * (1.0 - r80)), 2),
            round(pred_adr * (1.0 + r80), 2),
        ],
        "conformal_90pct_relative_eur": [
            round(max(0.0, pred_adr * (1.0 - r90)), 2),
            round(pred_adr * (1.0 + r90), 2),
        ],
        "conformal_quantiles_val_n11010": {
            "additive_q80_eur": q80,
            "additive_q90_eur": q90,
            "relative_r80_pct": round(r80 * 100.0, 2),
            "relative_r90_pct": round(r90 * 100.0, 2),
        },
        "offline_benchmarks": dict(cal["offline_benchmarks"]),
    }


class IsolatedEurResearchPriceEngine:
    """Lazy, read-only loader for isolated localhost academic research EUR models (RF + XGBoost)."""

    def __init__(self, project_root: Optional[Path] = None) -> None:
        self.project_root = Path(project_root) if project_root is not None else PROJECT_ROOT
        self._lock = threading.Lock()
        self._xgb_pipe: Any = None
        self._rf_pipe: Any = None
        self._xgb_sha256: Optional[str] = None
        self._rf_sha256: Optional[str] = None

    @staticmethod
    def _sha256(path: Path) -> str:
        h = hashlib.sha256()
        with path.open("rb") as fh:
            for chunk in iter(lambda: fh.read(65536), b""):
                h.update(chunk)
        return h.hexdigest()

    def _ensure_loaded(self) -> None:
        if self._xgb_pipe is not None and self._rf_pipe is not None:
            return
        with self._lock:
            if self._xgb_pipe is None:
                p_xgb = self.project_root / XGB_MODEL_REL_PATH
                if not p_xgb.is_file():
                    raise FileNotFoundError(f"Missing research XGBoost artifact: {p_xgb}")
                self._xgb_sha256 = self._sha256(p_xgb)
                self._xgb_pipe = joblib.load(p_xgb)
            if self._rf_pipe is None:
                p_rf = self.project_root / RF_MODEL_REL_PATH
                if not p_rf.is_file():
                    raise FileNotFoundError(f"Missing research RF artifact: {p_rf}")
                self._rf_sha256 = self._sha256(p_rf)
                self._rf_pipe = joblib.load(p_rf)

    def predict(self, payload: Dict[str, Any]) -> Dict[str, Any]:
        X_df, echo = build_exact_eur_feature_frame(payload)
        self._ensure_loaded()

        y_xgb = float(self._xgb_pipe.predict(X_df)[0])
        y_rf = float(self._rf_pipe.predict(X_df)[0])
        nights = int(echo["total_nights"])

        xgb_res = _format_model_prediction("xgboost_champion_bc178b", y_xgb, nights)
        rf_res = _format_model_prediction("random_forest_chrono_bc178b", y_rf, nights)

        return {
            "success": True,
            "scope_isolation_stamp": SCOPE_ISOLATION_STAMP,
            "currency": "EUR",
            "usable_for_vietnam_vnd": False,
            "affects_vietnam_ranking_or_checkout": False,
            "domain_disclaimer_vi": DOMAIN_DISCLAIMER_VI,
            "dataset_scope": {
                "dataset": "Hotel Booking Demand (Portugal, Antonio et al., 2019)",
                "clean_rows": 73388,
                "train_rows": 51372,
                "val_rows": 11010,
                "test_rows": 11006,
                "period": "2015-07-01..2017-08-31",
                "conformal_calibration_split": "chronological_val_N11010",
            },
            "artifacts_loaded_isolated_research_only": {
                "xgboost_champion_bc178b": {
                    "rel_path": XGB_MODEL_REL_PATH,
                    "sha256": self._xgb_sha256,
                },
                "random_forest_chrono_bc178b": {
                    "rel_path": RF_MODEL_REL_PATH,
                    "sha256": self._rf_sha256,
                },
            },
            "feature_dtype_verification": {
                "numeric_float32_count": sum(1 for c in EUR_NUMERIC_FEATURES if str(X_df[c].dtype) == "float32"),
                "numeric_total_count": len(EUR_NUMERIC_FEATURES),
                "categorical_total_count": len(EUR_CATEGORICAL_FEATURES),
            },
            "input_echo": echo,
            "declared_trip_type": echo["declared_trip_type"],
            "model_inferred_trip_persona": echo["model_inferred_trip_persona"],
            "trip_persona_honesty_note_vi": TRIP_PERSONA_HONESTY_NOTE_VI,
            "predictions": {
                "xgboost_champion_bc178b": xgb_res,
                "random_forest_chrono_bc178b": rf_res,
            },
            "model_comparison_summary": {
                "delta_xgb_minus_rf_adr_eur": round(xgb_res["predicted_adr_eur"] - rf_res["predicted_adr_eur"], 2),
                "recommended_uncertainty_interval": "conformal_80pct_relative_eur / conformal_90pct_relative_eur (scale-adaptive relative split-conformal achieves ~80.0% / ~92-93% empirical coverage on blind Summer 2017 test despite +47% seasonal ADR shift).",
            },
        }


_DEFAULT_ENGINE_LOCK = threading.Lock()
_DEFAULT_ENGINE: Optional[IsolatedEurResearchPriceEngine] = None


def get_isolated_eur_research_engine() -> IsolatedEurResearchPriceEngine:
    global _DEFAULT_ENGINE
    if _DEFAULT_ENGINE is None:
        with _DEFAULT_ENGINE_LOCK:
            if _DEFAULT_ENGINE is None:
                _DEFAULT_ENGINE = IsolatedEurResearchPriceEngine()
    return _DEFAULT_ENGINE
