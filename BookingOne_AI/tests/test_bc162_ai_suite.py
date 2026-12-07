"""
BC162 Comprehensive Pytest Verification Suite for BookingOne_AI (`test_bc162_ai_suite.py`).

Covers all BC162 AI/ML & Timezone/Operational Sync requirements:
1. Timezone standardization (`Asia/Ho_Chi_Minh` / `+07:00`) across Python, MySQL (`SET time_zone = '+07:00'`),
   and Flask `GET /api/health` (`server_time`, `server_timezone`, `mysql_session_tz`).
2. 100% `py_compile` clean compilation of ALL `BookingOne_AI/src/*.py` (including `generate_report_828_pdf.py`).
3. Pure-clock rolling date & edge-date checks (leap year 2028-02-29, non-leap 2027-02-29 reject, year-end,
   midnight rollover via injectable `reference_today`, multi-night dynamic price changes).
4. 365-day flat internal schedule anti-inflation guard (`365 x 6 = 2,190` flat rows NEVER fake ML readiness)
   + unified Fri/Sat weekend rule parity with PHP `isWeekendStayDate()`.
5. Fair scientific ML benchmark (`benchmark_ml_bc162.py`): Dummy vs RF vs HGB vs XGBoost on `hotel_bookings.csv`
   (EUR, Portugal, chronological 70/15/15, seed 827, zero leakage, research-only).
6. BC162 Service Provenance (`internal_operational` / `commercial_verified`) & Honest Rating Scale (`Thang_Diem`)
   100% synced with Agent 04 (`catalog-service-rating`).
7. Expanded Scientific Recommendation Evaluation (`eval_bc162_scientific.py`): 4 baselines + 4 ablations +
   7 weight sensitivity presets + `<K` denominators + empty cases + p50/p95 latency + 0% bookability violations.
"""

from __future__ import annotations

import copy
import json
import math
import py_compile
import sys
from datetime import date, timedelta
from pathlib import Path
from typing import Any, Dict

import pytest

PROJECT_ROOT = Path(__file__).resolve().parents[1]
if str(PROJECT_ROOT) not in sys.path:
    sys.path.insert(0, str(PROJECT_ROOT))

from src.api_goi_y import _resolve_internal_api_token, create_app
from src.goi_y_dich_vu import (
    ServiceRecommender,
    classify_service_provenance,
    load_service_catalog_from_mysql,
)
from src.goi_y_ket_hop import DEFAULT_HYBRID_WEIGHTS, HybridRoomRecommender
from src.goi_y_theo_noi_dung import (
    BUSINESS_TZ_NAME,
    BUSINESS_TZ_OFFSET,
    ContentBasedRoomRecommender,
    get_business_now,
    get_business_today_ymd,
    load_bookingone_catalog_from_mysql,
)
from src.xay_dung_du_lieu_gia_vnd import (
    build_vnd_price_dataset,
    fetch_raw_price_sources_from_mysql,
)
from tests.mock_bookable_catalog import build_test_bookable_catalog


# =============================================================================
# 1. BC162-01 & BC162-22: Timezone (+07:00) & 100% src/*.py py_compile
# =============================================================================

def test_bc162_timezone_alignment_python_mysql_and_flask_health():
    now_dt = get_business_now()
    assert now_dt.utcoffset() == timedelta(hours=7)
    assert BUSINESS_TZ_NAME == "Asia/Ho_Chi_Minh"
    assert BUSINESS_TZ_OFFSET == "+07:00"

    cat = load_bookingone_catalog_from_mysql()
    assert cat["database_name"] == "ql_datphongkhachsan"
    assert cat["mysql_session_tz"] == "+07:00"
    assert cat["mysql_curdate"] == get_business_today_ymd()

    svc = load_service_catalog_from_mysql()
    assert svc["database_name"] == "ql_datphongkhachsan"
    assert svc["mysql_session_tz"] == "+07:00"

    raw_vnd = fetch_raw_price_sources_from_mysql()
    assert raw_vnd["mysql_session_tz"] == "+07:00"

    app = create_app()
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    resp = client.get("/api/health")
    assert resp.status_code == 200
    body = resp.get_json()
    assert body["status"] == "healthy"
    assert body["database_name"] == "ql_datphongkhachsan"
    assert body["server_timezone"] == "Asia/Ho_Chi_Minh"
    assert body["mysql_session_tz"] == "+07:00"
    assert "+07:00" in str(body["server_time"])
    assert body["server_date"] == body["mysql_curdate"]


def test_bc162_all_src_python_files_compile_cleanly():
    src_dir = PROJECT_ROOT / "src"
    py_files = sorted(src_dir.glob("*.py"))
    assert len(py_files) >= 30
    failures = []
    for f in py_files:
        try:
            py_compile.compile(str(f), doraise=True)
        except py_compile.PyCompileError as exc:
            failures.append((f.name, str(exc)))
    assert failures == [], f"src/*.py syntax failures: {failures}"


# =============================================================================
# 2. Pure-Clock Rolling Dates, Leap Years, Midnight Rollover & Multi-Night Rates
# =============================================================================

def test_bc162_edge_dates_leap_year_midnight_rollover_and_multi_night_rates():
    cat = build_test_bookable_catalog()
    cat["source_type"] = "mysql"
    # Inject changing nightly prices & stock across leap year 2028-02-28..2028-03-02 and year-end 2026-12-31..2027-01-01
    cat["room_prices"] = [
        {"Ma_Loai_Phong": 1, "Ngay_Ap_Dung": "2026-12-31", "Gia_Moi_Dem": 1200000, "Gia_Khuyen_Mai": 1000000},
        {"Ma_Loai_Phong": 1, "Ngay_Ap_Dung": "2027-01-01", "Gia_Moi_Dem": 1500000, "Gia_Khuyen_Mai": None},
        {"Ma_Loai_Phong": 1, "Ngay_Ap_Dung": "2028-02-28", "Gia_Moi_Dem": 900000, "Gia_Khuyen_Mai": None},
        {"Ma_Loai_Phong": 1, "Ngay_Ap_Dung": "2028-02-29", "Gia_Moi_Dem": 1100000, "Gia_Khuyen_Mai": None},
    ]
    cat["inventory"] = [
        {"Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2026-12-31", "So_Phong_Con_Trong": 3, "Dung_Ban": 0},
        {"Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2027-01-01", "So_Phong_Con_Trong": 3, "Dung_Ban": 0},
        {"Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2028-02-28", "So_Phong_Con_Trong": 2, "Dung_Ban": 0},
        {"Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2028-02-29", "So_Phong_Con_Trong": 2, "Dung_Ban": 0},
    ]

    rec = HybridRoomRecommender(catalog_data=cat)

    # 1. Non-leap invalid date 2027-02-29 MUST be rejected
    r_bad_leap = rec.recommend(ngay_nhan="2027-02-28", ngay_tra="2027-02-29", so_nguoi_lon=2, reference_today="2027-02-20")
    assert r_bad_leap["hop_le"] is False and r_bad_leap["ma_loi"] == "invalid_dates"

    # 2. Checkout <= checkin MUST be rejected
    r_same_day = rec.recommend(ngay_nhan="2026-12-31", ngay_tra="2026-12-31", so_nguoi_lon=2, reference_today="2026-12-30")
    assert r_same_day["hop_le"] is False and r_same_day["ma_loi"] == "invalid_dates"

    # 3. Leap-year 2028-02-28 -> 2028-03-01 = 2 nights, changing prices 900k + 1.1M = 2.0M (avg 1.0M/night)
    r_leap = rec.recommend(
        ngay_nhan="2028-02-28", ngay_tra="2028-03-01", so_nguoi_lon=2, so_phong=2,
        reference_today="2028-02-28", top_k=5,
    )
    assert r_leap["hop_le"] and r_leap["so_dem"] == 2
    assert len(r_leap["goi_y"]) == 1
    it_leap = r_leap["goi_y"][0]
    assert it_leap["ma_loai_phong"] == 1
    assert it_leap["gia_thuc_te_vnd"] == 1000000.0
    assert it_leap["tong_tien_du_kien_vnd"] == 4000000.0  # (900k + 1.1M) * 2 rooms
    assert [n["ngay"] for n in it_leap["chi_tiet_gia_tung_dem"]] == ["2028-02-28", "2028-02-29"]

    # 4. Year-end crossing 2026-12-31 -> 2027-01-02 (promo 1.0M + listed 1.5M = 2.5M)
    r_ye = rec.recommend(
        ngay_nhan="2026-12-31", ngay_tra="2027-01-02", so_nguoi_lon=2,
        reference_today="2026-12-31", top_k=5,
    )
    assert r_ye["hop_le"] and r_ye["so_dem"] == 2 and len(r_ye["goi_y"]) == 1
    assert r_ye["goi_y"][0]["tong_tien_du_kien_vnd"] == 2500000.0

    # 5. Midnight rollover: when clock advances from 2026-12-31 -> 2027-01-01, 2026-12-31 becomes past & blocked!
    r_rolled = rec.recommend(
        ngay_nhan="2026-12-31", ngay_tra="2027-01-02", so_nguoi_lon=2,
        reference_today="2027-01-01", top_k=5,
    )
    assert r_rolled["hop_le"] and len(r_rolled["goi_y"]) == 0


# =============================================================================
# 3. 365-Day Flat Schedule Anti-Inflation Guard (2,190+ Flat Rows)
# =============================================================================

def test_bc162_anti_inflation_guard_handles_365_day_flat_schedule():
    raw = fetch_raw_price_sources_from_mysql()
    sim_raw = copy.deepcopy(raw)
    base_public = [
        r for r in raw["catalog_prices"]
        if int(r.get("An_Danh_Muc_Chinh") or 0) == 0 and str(r.get("Gia_Trang_Thai")) == "active"
    ]
    seen_lp = {}
    for r in base_public:
        seen_lp[int(r["Ma_Loai_Phong"])] = r
    assert len(seen_lp) == 12  # BC176: 12 active public room types on KS #1..#4

    # Replace public catalog prices with a full 365-day flat schedule (365 x 6 = 2,190 rows)
    non_public_rows = [
        r for r in raw["catalog_prices"]
        if not (int(r.get("An_Danh_Muc_Chinh") or 0) == 0 and str(r.get("Gia_Trang_Thai")) == "active")
    ]
    flat_365_rows = []
    next_id = 100000
    today_d = get_business_now().date()
    for day_i in range(365):
        d_str = (today_d + timedelta(days=day_i)).isoformat()
        for lp_id, tmpl in seen_lp.items():
            row_copy = dict(tmpl)
            row_copy["Ma_Gia_Phong"] = next_id
            row_copy["Ngay_Ap_Dung"] = d_str
            row_copy["Nguon_Cap_Nhat"] = "admin_manual"
            flat_365_rows.append(row_copy)
            next_id += 1

    sim_raw["catalog_prices"] = non_public_rows + flat_365_rows
    df_sim, audit_sim = build_vnd_price_dataset(sim_raw)

    assert audit_sim["anti_inflation_guard_active"] is True
    assert audit_sim["real_catalog_price_rows"] == 4380  # 365 days x 12 active public room types
    assert audit_sim["real_distinct_catalog_dates"] == 365
    assert audit_sim["real_distinct_price_points"] == 12
    assert audit_sim["real_dates_with_price_variation"] == 0
    assert audit_sim["internal_flat_schedule_duplicate_rows"] == 4368
    assert audit_sim["flat_schedule_inflation_ratio"] == 365.0
    assert audit_sim["readiness"] == "CHUA_DU_DU_LIEU", "365x12=4,380 flat internal rows MUST NOT fake VND ML readiness!"

    # Verify Fri/Sat unified weekend rule parity with PHP isWeekendStayDate()
    # 2026-12-04 = Fri (1), 2026-12-05 = Sat (1), 2026-12-06 = Sun (0), 2026-12-07 = Mon (0)
    wk_check = df_sim[df_sim["nguon_du_lieu"] == "GIA_PHONG"].drop_duplicates(subset=["ngay_ap_dung"]).set_index("ngay_ap_dung")["la_cuoi_tuan"]
    for test_d, expected_wk in [("2026-12-05", 1), ("2026-12-06", 0), ("2026-12-07", 0), ("2026-12-11", 1), ("2026-12-12", 1), ("2026-12-13", 0)]:
        if test_d in wk_check.index:
            assert int(wk_check.loc[test_d]) == expected_wk, f"Weekend parity mismatch on {test_d}"


# =============================================================================
# 4. BC162 Service Provenance & Rating Scale Sync (Agent 04 #169)
# =============================================================================

def test_bc162_service_provenance_and_demo_blocking():
    assert classify_service_provenance("internal://bookingone-operational-catalog") == (
        "internal_operational", "Dịch vụ nội bộ đồ án", True
    )
    assert classify_service_provenance("https://www.caravellehotel.com/services") == (
        "commercial_verified", "Xác minh đối tác", False
    )
    assert classify_service_provenance(None) == (
        "verified_catalog", "Đã xác minh danh mục", False
    )

    mock_svc = {
        "database_name": "mock_bc162",
        "services": [
            {"Ma_Dich_Vu": 93, "Ten_Dich_Vu": "Đưa đón sân bay nội bộ", "Mo_Ta": "Xe 4 chỗ", "Loai_Dich_Vu": "di_chuyen", "Don_Vi_Tinh": "lượt", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_Dich_Vu": 96, "Ten_Dich_Vu": "Trả phòng muộn đến 15:00", "Mo_Ta": "Late checkout", "Loai_Dich_Vu": "tien_ich", "Don_Vi_Tinh": "lần", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_Dich_Vu": 97, "Ten_Dich_Vu": "Bữa sáng Buffet tiêu chuẩn", "Mo_Ta": "Buffet sáng", "Loai_Dich_Vu": "an_uong", "Don_Vi_Tinh": "suất/ngày", "Ma_Tien_Nghi_Lien_Ket": 8, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_Dich_Vu": 41, "Ten_Dich_Vu": "Bữa sáng Buffet (Demo)", "Mo_Ta": "Legacy demo", "Loai_Dich_Vu": "an_uong", "Don_Vi_Tinh": "suất", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "chua_xac_minh", "Nguon_Xac_Minh_URL": None},
        ],
        "hotel_services": [
            {"Ma_KS_Dich_Vu": 1, "Ma_Khach_San": 2, "Ma_Dich_Vu": 93, "Gia_Dich_Vu": 320000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_KS_Dich_Vu": 2, "Ma_Khach_San": 2, "Ma_Dich_Vu": 96, "Gia_Dich_Vu": 250000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_KS_Dich_Vu": 3, "Ma_Khach_San": 2, "Ma_Dich_Vu": 97, "Gia_Dich_Vu": 0, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 1, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_KS_Dich_Vu": 4, "Ma_Khach_San": 2, "Ma_Dich_Vu": 41, "Gia_Dich_Vu": 120000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "chua_xac_minh", "Nguon_Xac_Minh_URL": None},
        ],
        "room_services": [
            {"Ma_LP_Dich_Vu": 1, "Ma_Loai_Phong": 3, "Ma_Dich_Vu": 96, "Gia_Dich_Vu": 0, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 1, "Trang_Thai": "active"},
        ],
        "hotel_amenities": [],
        "room_amenities": [],
    }
    app = create_app(catalog_loader=build_test_bookable_catalog, service_catalog_loader=lambda: mock_svc)
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    resp = client.post("/api/service-recommendations", json={"hotel_id": 2, "room_type_id": 3, "adults": 2, "nights": 2})
    assert resp.status_code == 200
    body = resp.get_json()
    ranked_ids = [s["service_id"] for s in body["ranked_services"]]
    included_ids = [s["service_id"] for s in body["included_services"]]
    assert ranked_ids == [93], "Only paid add-on #93 should be in ranked_services"
    assert sorted(included_ids) == [96, 97], "#96 (LP #3 override) and #97 (included breakfast) must NOT be double-charged"
    assert 41 not in (ranked_ids + included_ids), "Unverified (Demo) service #41 must be rejected"
    assert body["ranked_services"][0]["service_provenance"] == "internal_operational"
    assert body["ranked_services"][0]["provenance_label"] == "Dịch vụ nội bộ đồ án"
    assert body["ranked_services"][0]["is_internal_service"] is True


def test_bc162_honest_rating_scale_with_thang_diem():
    # Scale 1-5 reconciled (e.g. KS #1 post-Phase-I: 5.0/5, 1 review)
    norm5, scale5, disp5, note5 = ContentBasedRoomRecommender._normalize_rating_honest({
        "_diem_danh_gia": 5.0, "_catalog_review_count": 1,
        "_verified_review_count": 1, "_verified_review_avg_5": 5.0,
        "_verified_review_scale": "1-5", "_verified_review_norm_avg": 1.0,
    })
    assert norm5 == 1.0 and scale5 == "1-5" and disp5 == 5.0 and note5 is None

    # Unrated reconciled (e.g. KS #2/#3 post-Phase-I: 0.0/0 reviews) -> neutral 0.75, ZERO fabrication
    norm0, scale0, disp0, note0 = ContentBasedRoomRecommender._normalize_rating_honest({
        "_diem_danh_gia": 0.0, "_catalog_review_count": 0,
        "_verified_review_count": 0, "_verified_review_avg_5": None,
        "_verified_review_scale": None, "_verified_review_norm_avg": None,
    })
    assert norm0 == 0.75 and scale0 == "unrated" and disp0 is None and note0 is not None

    # Mixed scale (legacy 1-5 + new 1-10) normalized cleanly via Thang_Diem
    normm, scalem, dispm, notem = ContentBasedRoomRecommender._normalize_rating_honest({
        "_diem_danh_gia": 0.0, "_catalog_review_count": 2,
        "_verified_review_count": 2, "_verified_review_avg_5": 6.5,
        "_verified_review_scale": "mixed", "_verified_review_norm_avg": 0.90,
    })
    assert math.isclose(normm, 0.90, abs_tol=1e-4) and scalem == "mixed" and dispm == 9.0


# =============================================================================
# 5. BC162 Scientific ML Benchmark (RF vs HGB vs XGBoost) & Rec Eval Artifacts
# =============================================================================

def test_bc162_ml_benchmark_artifact_fair_and_reproducible():
    bench_path = PROJECT_ROOT / "outputs" / "bc162_ml_benchmark.json"
    assert bench_path.is_file(), "outputs/bc162_ml_benchmark.json must be generated"
    data = json.loads(bench_path.read_text(encoding="utf-8"))

    assert data["scientific_scope"]["currency"] == "EUR"
    assert data["scientific_scope"]["usable_for_vnd_checkout"] is False
    assert data["scientific_scope"]["checkout_price_source"] == "mysql_gia_phong"
    assert data["protocol"]["split"] == "chronological_70_15_15"
    assert data["protocol"]["random_state"] == 827
    assert data["protocol"]["split_rows"] == {"train": 82026, "validation": 17577, "test": 17578}
    assert data["leakage_audit"]["leakage_feature_overlap_count"] == 0
    assert data["leakage_audit"]["chronological_order_verified"] is True
    assert data["leakage_audit"]["preprocessor_fitted_on_train_only"] is True
    assert data["environment"]["xgboost_available"] is True

    for model_name in ("dummy_mean", "random_forest", "hist_gradient_boosting", "xgboost"):
        assert model_name in data["models"]
        m = data["models"][model_name]
        assert m["train_seconds"] > 0
        for split in ("train", "validation", "test"):
            assert math.isfinite(m[split]["mae_eur"]) and m[split]["mae_eur"] > 0
            assert math.isfinite(m[split]["rmse_eur"]) and m[split]["rmse_eur"] >= m[split]["mae_eur"]
            assert math.isfinite(m[split]["r2"])
            assert m[split]["inference_ms_per_row"] > 0

    # All 3 tree models must decisively beat DummyRegressor on Test MAE and Test R²
    dummy_mae = data["models"]["dummy_mean"]["test"]["mae_eur"]
    for tree_model in ("random_forest", "hist_gradient_boosting", "xgboost"):
        assert data["models"][tree_model]["test"]["mae_eur"] < dummy_mae * 0.6
        assert data["models"][tree_model]["test"]["r2"] > 0.50


def test_bc162_recommendation_eval_artifact_zero_violations_and_complete():
    eval_path = PROJECT_ROOT / "outputs" / "bc162_recommendation_eval.json"
    assert eval_path.is_file(), "outputs/bc162_recommendation_eval.json must be generated"
    data = json.loads(eval_path.read_text(encoding="utf-8"))

    assert data["database_name"] == "ql_datphongkhachsan"
    assert data["mysql_session_tz"] == "+07:00"
    assert data["overall_bookability_violation_count"] == 0
    assert data["overall_bookability_violation_rate"] == 0.0
    assert data["total_queries_evaluated"] >= 40

    # Verify all 4 baselines, 4 ablations, 7 sensitivity presets, <K cases, empty cases, and p50/p95 latency
    for track_key in ("track1_bookable_baselines", "track2_reference_baselines"):
        tr = data[track_key]
        assert tr["denominator_audit"]["empty_result_queries"] >= 2
        for algo in ("Price-Sort", "Distance-Sort", "Content-Based", "Hybrid"):
            m = tr["metrics_by_method"][algo]
            assert m["bookability_violation_count"] == 0
            assert m["latency_ms"]["p50"] > 0 and m["latency_ms"]["p95"] >= m["latency_ms"]["p50"]

    assert data["track1_bookable_baselines"]["denominator_audit"]["lt_k_queries"] >= 4
    for ab_algo in ("Hybrid", "Hybrid-Drop-Budget", "Hybrid-Drop-Distance", "Hybrid-Drop-Amenity", "Hybrid-Drop-Rating"):
        assert ab_algo in data["ablation_study"]["track1_bookable"]["metrics_by_method"]
        assert ab_algo in data["ablation_study"]["track2_reference"]["metrics_by_method"]
    assert len(data["weight_sensitivity_study"]["presets"]) == 7
