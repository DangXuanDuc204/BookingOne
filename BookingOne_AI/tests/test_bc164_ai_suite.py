"""
BC164 Focused Verification Pytest Suite for BookingOne_AI (`test_bc164_ai_suite.py`).

Covers all BC164 Section 11 requirements:
1. Verified ML Benchmark Table Extraction (`bc162_ml_benchmark.json` & `.csv` parity, ZERO silent 0.0000
   fallback, exact BC162 numbers, honest Dummy-speed & HGB-Val-MAE ordering).
2. `#96` Aggregate Turnover Capacity (`goi_y_dich_vu.py` & `api_goi_y.py`, synced 100% with PHP
   `boEvaluateLateCheckoutAvailability()` & `boAssertLateCheckoutCapacityWithLock()`):
   - Subtracts active bookings holding `#96` (both explicit `DATPHONG_DICHVU` & Suite-included
     `LOAI_PHONG_DICHVU` without double-counting) from `PHONG_TON.So_Phong_Con_Trong`.
   - Ignores cancelled (`da_huy`) / completed (`da_tra_phong`) bookings; respects `exclude_booking_id`.
   - Verifies live Suite booking `#427` on `(LP #3, 2026-12-17)` is counted in live MySQL catalog.
3. Post-Stay Review Eligibility (`goi_y_theo_noi_dung.py`, synced 100% with PHP `includes/rating-functions.php`
   & `mig_bc164_02`):
   - Strictly excludes non-`active` OR uncompleted-booking (`Trang_Thai_Dat_Phong != 'da_tra_phong'`) reviews.
   - Ensures all 4 public hotels `KS #1..#4` cleanly show `rating_scale='unrated'`, `verified_review_count=0`,
     `diem_danh_gia=None`, and neutral `0.75` feature weight.
4. VND ML Terminology Consistency (`xay_dung_du_lieu_gia_vnd.py` & `/api/price-model-status`):
   - Consistently distinguishes `verified_commercial_paid_rows = 0` (`0đ`) vs
     `legacy_unverified_public_paid_rows = 1` (`#2`) vs `sandbox_paid_rows = 2` (`#427/#429`),
     keeping `CHUA_DU_DU_LIEU`, `model_ready=False`, `checkout_price_source='mysql_gia_phong'`.
5. Code Hygiene: 100% `py_compile` & 0 UTF-8 BOM across `src/*.py` and `tests/*.py`.
"""

from __future__ import annotations

import csv
import json
import py_compile
import sys
from datetime import timedelta
from pathlib import Path
from typing import Any, Dict, List

import pytest

PROJECT_ROOT = Path(__file__).resolve().parents[1]
if str(PROJECT_ROOT) not in sys.path:
    sys.path.insert(0, str(PROJECT_ROOT))

from src.api_goi_y import _resolve_internal_api_token, create_app
from src.goi_y_dich_vu import (
    LATE_CHECKOUT_POLICY_DISCLOSURE,
    ServiceRecommender,
    count_existing_late_checkout_rooms,
    evaluate_late_checkout_availability,
    load_service_catalog_from_mysql,
)
from src.goi_y_ket_hop import HybridRoomRecommender
from src.goi_y_theo_noi_dung import (
    ContentBasedRoomRecommender,
    get_business_now,
    load_bookingone_catalog_from_mysql,
)
from src.xay_dung_du_lieu_gia_vnd import (
    build_vnd_price_dataset,
    fetch_raw_price_sources_from_mysql,
)
from tests.mock_bookable_catalog import build_test_bookable_catalog


# =============================================================================
# 1. Verified ML Benchmark Table Extraction (Fixes BC163 0.0000 Root Cause)
# =============================================================================

def test_bc164_ml_benchmark_json_csv_exact_non_zero_extraction():
    json_path = PROJECT_ROOT / "outputs" / "bc162_ml_benchmark.json"
    csv_path = PROJECT_ROOT / "outputs" / "bc162_ml_benchmark.csv"
    assert json_path.is_file() and csv_path.is_file()

    bench = json.loads(json_path.read_text(encoding="utf-8"))
    with csv_path.open("r", encoding="utf-8-sig", newline="") as f:
        csv_rows = {row["model"]: row for row in csv.DictReader(f)}

    expected = {
        "dummy_mean": (30.4775, 51.4849, 69.6898, -0.7834),
        "random_forest": (20.1468, 26.9498, 34.9871, 0.5505),
        "hist_gradient_boosting": (19.2659, 26.4039, 34.1783, 0.5710),
        "xgboost": (19.2702, 26.0158, 33.7573, 0.5815),
    }

    for key, (exp_val_mae, exp_test_mae, exp_test_rmse, exp_test_r2) in expected.items():
        jm = bench["models"][key]
        cm = csv_rows[key]

        # Exact schema keys verified non-null & non-zero
        train_s = float(jm["train_seconds"])
        val_mae = float(jm["validation"]["mae_eur"])
        test_mae = float(jm["test"]["mae_eur"])
        test_rmse = float(jm["test"]["rmse_eur"])
        test_r2 = float(jm["test"]["r2"])
        infer_ms = float(jm["test"]["inference_ms_per_row"])
        r2_gap = float(jm["train_test_r2_gap"])

        for val in (train_s, val_mae, test_mae, test_rmse, test_r2, infer_ms, r2_gap):
            assert val != 0.0

        # Exact BC162 values
        assert val_mae == exp_val_mae
        assert test_mae == exp_test_mae
        assert test_rmse == exp_test_rmse
        assert test_r2 == exp_test_r2

        # Exact JSON vs CSV parity
        assert abs(train_s - float(cm["train_seconds"])) < 1e-9
        assert abs(val_mae - float(cm["val_mae_eur"])) < 1e-9
        assert abs(test_mae - float(cm["test_mae_eur"])) < 1e-9
        assert abs(test_rmse - float(cm["test_rmse_eur"])) < 1e-9
        assert abs(test_r2 - float(cm["test_r2"])) < 1e-9
        assert abs(infer_ms - float(cm["test_infer_ms_per_row"])) < 1e-9
        assert abs(r2_gap - float(cm["train_test_r2_gap"])) < 1e-9

    # Honest scientific notes verified numerically
    m = bench["models"]
    assert m["dummy_mean"]["train_seconds"] < m["xgboost"]["train_seconds"]
    assert m["dummy_mean"]["test"]["inference_ms_per_row"] < m["xgboost"]["test"]["inference_ms_per_row"]
    assert m["xgboost"]["train_seconds"] < m["hist_gradient_boosting"]["train_seconds"] < m["random_forest"]["train_seconds"]
    assert m["hist_gradient_boosting"]["validation"]["mae_eur"] < m["xgboost"]["validation"]["mae_eur"]
    assert m["xgboost"]["test"]["mae_eur"] < m["hist_gradient_boosting"]["test"]["mae_eur"]


# =============================================================================
# 2. #96 Aggregate Turnover Capacity (goi_y_dich_vu.py & api_goi_y.py)
# =============================================================================

def _build_bc164_service_fixture(
    inv_rows: List[Dict[str, Any]],
    active_lc_rows: List[Dict[str, Any]],
) -> Dict[str, Any]:
    return {
        "database_name": "mock_bc164",
        "services": [
            {"Ma_Dich_Vu": 93, "Ten_Dich_Vu": "Đưa đón sân bay nội bộ", "Mo_Ta": "Xe 4 chỗ", "Loai_Dich_Vu": "di_chuyen", "Don_Vi_Tinh": "lượt", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_Dich_Vu": 96, "Ten_Dich_Vu": "Trả phòng muộn đến 15:00", "Mo_Ta": "Gia hạn đến 15:00", "Loai_Dich_Vu": "tien_ich", "Don_Vi_Tinh": "lượt", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_Dich_Vu": 97, "Ten_Dich_Vu": "Bữa sáng Buffet tiêu chuẩn", "Mo_Ta": "Buffet sáng", "Loai_Dich_Vu": "an_uong", "Don_Vi_Tinh": "suất/ngày", "Ma_Tien_Nghi_Lien_Ket": 8, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
        ],
        "hotel_services": [
            {"Ma_KS_Dich_Vu": 1, "Ma_Khach_San": 1, "Ma_Dich_Vu": 93, "Gia_Dich_Vu": 300000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_KS_Dich_Vu": 2, "Ma_Khach_San": 1, "Ma_Dich_Vu": 96, "Gia_Dich_Vu": 200000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_KS_Dich_Vu": 3, "Ma_Khach_San": 1, "Ma_Dich_Vu": 97, "Gia_Dich_Vu": 0, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 1, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_KS_Dich_Vu": 4, "Ma_Khach_San": 2, "Ma_Dich_Vu": 96, "Gia_Dich_Vu": 300000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
        ],
        "room_services": [
            {"Ma_LP_Dich_Vu": 8, "Ma_Loai_Phong": 3, "Ma_Dich_Vu": 96, "Gia_Dich_Vu": 0, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 1, "Trang_Thai": "active"},
        ],
        "hotel_amenities": [],
        "room_amenities": [],
        "inventory": inv_rows,
        "active_late_checkout_bookings": active_lc_rows,
    }


def test_bc164_96_aggregate_turnover_unit_logic_and_no_double_counting():
    inv_map = {
        1: {"2026-12-20": (2, 0)},  # 2 raw turnover rooms available
        3: {"2026-12-20": (2, 0)},  # Suite LP #3 with 2 raw rooms available
    }
    active_rows = [
        # Explicit paid #96 booking holding 1 room on LP #1
        {"Ma_Loai_Phong": 1, "Checkout_Date": "2026-12-20", "Ma_Dat_Phong": 701, "Trang_Thai_Dat_Phong": "da_xac_nhan", "So_Luong_Phong": 1, "Has_Explicit_96": 1, "Has_Suite_Included_96": 0},
        # Cancelled booking on LP #1 MUST NOT count
        {"Ma_Loai_Phong": 1, "Checkout_Date": "2026-12-20", "Ma_Dat_Phong": 702, "Trang_Thai_Dat_Phong": "da_huy", "So_Luong_Phong": 2, "Has_Explicit_96": 1, "Has_Suite_Included_96": 0},
        # Already checked-out booking on LP #1 MUST NOT count
        {"Ma_Loai_Phong": 1, "Checkout_Date": "2026-12-20", "Ma_Dat_Phong": 703, "Trang_Thai_Dat_Phong": "da_tra_phong", "So_Luong_Phong": 2, "Has_Explicit_96": 1, "Has_Suite_Included_96": 0},
        # Second active explicit #96 booking holding 1 room on LP #1 -> aggregate becomes 2/2 (0 remaining)
        {"Ma_Loai_Phong": 1, "Checkout_Date": "2026-12-20", "Ma_Dat_Phong": 704, "Trang_Thai_Dat_Phong": "cho_xac_nhan", "So_Luong_Phong": 1, "Has_Explicit_96": 1, "Has_Suite_Included_96": 0},
        # Suite booking with BOTH explicit + suite-included flags AND duplicated row -> MUST count ONCE (1 room, NOT 2)
        {"Ma_Loai_Phong": 3, "Checkout_Date": "2026-12-20", "Ma_Dat_Phong": 801, "Trang_Thai_Dat_Phong": "da_xac_nhan", "So_Luong_Phong": 1, "Has_Explicit_96": 1, "Has_Suite_Included_96": 1},
        {"Ma_Loai_Phong": 3, "Checkout_Date": "2026-12-20", "Ma_Dat_Phong": 801, "Trang_Thai_Dat_Phong": "da_xac_nhan", "So_Luong_Phong": 1, "Has_Explicit_96": 1, "Has_Suite_Included_96": 1},
    ]

    # LP #1: raw=2, existing=2 (#701 + #704) -> remaining=0 -> 3rd guest requesting 1 room MUST BE REJECTED
    res_full = evaluate_late_checkout_availability(
        room_type_id=1, checkout_date="2026-12-20", rooms_requested=1,
        inventory_map=inv_map, active_late_checkout_bookings=active_rows,
    )
    assert res_full["available"] is False
    assert res_full["status"] == "unavailable_for_dates"
    assert res_full["reason"] == "insufficient_turnover_buffer"
    assert res_full["raw_turnover_rooms_available"] == 2
    assert res_full["available_turnover_rooms"] == 2
    assert res_full["existing_late_checkout_rooms"] == 2
    assert res_full["remaining_turnover_slots"] == 0
    assert res_full["holding_booking_ids"] == [701, 704]
    assert res_full["aggregate_capacity_exhausted"] is True

    # Excluding booking #704 (e.g., rescheduling #704 itself) frees 1 slot -> remaining=1 -> ALLOWED
    res_excl = evaluate_late_checkout_availability(
        room_type_id=1, checkout_date="2026-12-20", rooms_requested=1,
        inventory_map=inv_map, active_late_checkout_bookings=active_rows,
        exclude_booking_id=704,
    )
    assert res_excl["available"] is True
    assert res_excl["existing_late_checkout_rooms"] == 1
    assert res_excl["remaining_turnover_slots"] == 1
    assert res_excl["holding_booking_ids"] == [701]

    # Suite LP #3: booking #801 counted ONCE (1 room, NOT 2) -> remaining = 2 - 1 = 1
    tot, ids, exp_r, suite_r = count_existing_late_checkout_rooms(3, "2026-12-20", active_rows)
    assert tot == 1 and ids == [801]
    res_suite_1 = evaluate_late_checkout_availability(
        room_type_id=3, checkout_date="2026-12-20", rooms_requested=1,
        inventory_map=inv_map, active_late_checkout_bookings=active_rows,
    )
    assert res_suite_1["available"] is True and res_suite_1["remaining_turnover_slots"] == 1
    res_suite_2 = evaluate_late_checkout_availability(
        room_type_id=3, checkout_date="2026-12-20", rooms_requested=2,
        inventory_map=inv_map, active_late_checkout_bookings=active_rows,
    )
    assert res_suite_2["available"] is False and res_suite_2["aggregate_capacity_exhausted"] is True


def test_bc164_96_api_service_and_hybrid_aggregate_exhaustion_and_exclude():
    inv_rows = [
        {"Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2026-12-18", "So_Phong_Con_Trong": 5, "Dung_Ban": 0},
        {"Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2026-12-19", "So_Phong_Con_Trong": 5, "Dung_Ban": 0},
        {"Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2026-12-20", "So_Phong_Con_Trong": 2, "Dung_Ban": 0},  # checkout_date raw=2
    ]
    active_lc = [
        {"Ma_Loai_Phong": 1, "Checkout_Date": "2026-12-20", "Ma_Dat_Phong": 901, "Trang_Thai_Dat_Phong": "da_xac_nhan", "So_Luong_Phong": 2, "Has_Explicit_96": 1, "Has_Suite_Included_96": 0},
    ]
    cat = build_test_bookable_catalog()
    cat["source_type"] = "mysql"
    cat["room_prices"] = [
        {"Ma_Loai_Phong": 1, "Ngay_Ap_Dung": "2026-12-18", "Gia_Moi_Dem": 500000, "Gia_Khuyen_Mai": None},
        {"Ma_Loai_Phong": 1, "Ngay_Ap_Dung": "2026-12-19", "Gia_Moi_Dem": 500000, "Gia_Khuyen_Mai": None},
    ]
    cat["inventory"] = inv_rows
    svc_cat = _build_bc164_service_fixture(inv_rows, active_lc)

    internal_tok = "bc166-test-internal-token-svc-901"
    app = create_app(
        catalog_loader=lambda: cat,
        service_catalog_loader=lambda: svc_cat,
        internal_api_token=internal_tok,
    )
    client = app.test_client()
    auth_hdr = {"X-BookingOne-Internal-Token": internal_tok}

    # 1. /api/service-recommendations MUST reject #96 when raw=2 is exhausted by active booking #901 (2 rooms)
    r_svc = client.post(
        "/api/service-recommendations",
        json={"hotel_id": 1, "room_type_id": 1, "adults": 2, "nights": 2, "rooms": 1, "checkout_date": "2026-12-20"},
        headers=auth_hdr,
    )
    assert r_svc.status_code == 200
    j_svc = r_svc.get_json()
    assert 96 not in [s["service_id"] for s in j_svc["ranked_services"]]
    rej_96 = [x for x in j_svc["rejected_services"] if x["ma_dich_vu"] == 96][0]
    assert rej_96["raw_turnover_rooms_available"] == 2
    assert rej_96["existing_late_checkout_rooms"] == 2
    assert rej_96["remaining_turnover_slots"] == 0
    assert rej_96["holding_booking_ids"] == [901]
    assert rej_96["aggregate_capacity_exhausted"] is True

    # 2a. [BC173 GATE 30 Security] Unauthenticated or wrong-token requests MUST be rejected HTTP 401
    r_unauth = client.post("/api/service-recommendations", json={
        "hotel_id": 1, "room_type_id": 1, "adults": 2, "nights": 2, "rooms": 1,
        "checkout_date": "2026-12-20", "exclude_booking_id": 901,
    })
    assert r_unauth.status_code == 401
    assert r_unauth.get_json()["error_code"] == "unauthorized_internal_api"

    r_wrong_tok = client.post(
        "/api/service-recommendations",
        json={
            "hotel_id": 1, "room_type_id": 1, "adults": 2, "nights": 2, "rooms": 1,
            "checkout_date": "2026-12-20", "exclude_booking_id": 901,
        },
        headers={"X-BookingOne-Internal-Token": "wrong-token"},
    )
    assert r_wrong_tok.status_code == 401
    assert r_wrong_tok.get_json()["error_code"] == "unauthorized_internal_api"

    # 2b. Authorized internal caller passing X-BookingOne-Internal-Token + exclude_booking_id=901 restores 2 slots
    r_excl = client.post(
        "/api/service-recommendations",
        json={
            "hotel_id": 1, "room_type_id": 1, "adults": 2, "nights": 2, "rooms": 1,
            "checkout_date": "2026-12-20", "exclude_booking_id": 901,
        },
        headers=auth_hdr,
    )
    assert r_excl.status_code == 200
    j_excl = r_excl.get_json()
    svc_96 = [s for s in j_excl["ranked_services"] if s["service_id"] == 96]
    assert len(svc_96) == 1
    assert svc_96[0]["turnover_check"]["remaining_turnover_slots"] == 2
    assert svc_96[0]["turnover_check"]["existing_late_checkout_rooms"] == 0

    # 3. Negative exclude_booking_id -> HTTP 400
    r_bad_excl = client.post(
        "/api/service-recommendations",
        json={"hotel_id": 1, "room_type_id": 1, "checkout_date": "2026-12-20", "exclude_booking_id": -5},
        headers=auth_hdr,
    )
    assert r_bad_excl.status_code == 400
    assert r_bad_excl.get_json()["error_code"] == "invalid_exclude_booking_id"

    # 4. /api/recommendations (Hybrid) MUST also exclude #96 when aggregate capacity on checkout_date is exhausted
    r_hyb = client.post(
        "/api/recommendations",
        json={"checkin": "2026-12-18", "checkout": "2026-12-20", "adults": 2, "rooms": 1, "mode": "bookable", "top_n": 5},
        headers=auth_hdr,
    )
    assert r_hyb.status_code == 200
    lp1 = r_hyb.get_json()["recommendations"][0]
    assert 96 not in [s["service_id"] for s in lp1["recommended_services"]]


def test_bc164_96_live_mysql_counts_active_suite_booking_427():
    svc_cat = load_service_catalog_from_mysql()
    assert "active_late_checkout_bookings" in svc_cat
    rec = ServiceRecommender(service_catalog=svc_cat)

    # Protected active Suite booking #427 checks out on 2026-12-17 on LP #3 (Suite includes #96 via LOAI_PHONG_DICHVU)
    ev = evaluate_late_checkout_availability(
        room_type_id=3,
        checkout_date="2026-12-17",
        rooms_requested=1,
        inventory_map=rec.inventory_map,
        has_inventory_data=rec.has_inventory_data,
        active_late_checkout_bookings=rec.active_late_checkout_bookings,
    )
    assert 427 in ev["holding_booking_ids"]
    assert ev["existing_late_checkout_rooms"] >= 1
    assert ev["remaining_turnover_slots"] == max(0, ev["raw_turnover_rooms_available"] - ev["existing_late_checkout_rooms"])

    # Excluding #427 reduces existing_late_checkout_rooms by at least 1
    ev_excl = evaluate_late_checkout_availability(
        room_type_id=3,
        checkout_date="2026-12-17",
        rooms_requested=1,
        inventory_map=rec.inventory_map,
        has_inventory_data=rec.has_inventory_data,
        active_late_checkout_bookings=rec.active_late_checkout_bookings,
        exclude_booking_id=427,
    )
    assert 427 not in ev_excl["holding_booking_ids"]
    assert ev_excl["existing_late_checkout_rooms"] == ev["existing_late_checkout_rooms"] - 1


# =============================================================================
# 3. Post-Stay Review Eligibility Sync (goi_y_theo_noi_dung.py)
# =============================================================================

def test_bc164_post_stay_review_eligibility_all_public_hotels_unrated():
    # Unit guard: stale KHACHSAN cache (5.0 / 1) MUST be ignored when Verified_Review_Count == 0
    norm, scale, disp, note = ContentBasedRoomRecommender._normalize_rating_honest({
        "_diem_danh_gia": 5.0,
        "_catalog_review_count": 1,
        "_verified_review_count": 0,
        "_verified_review_avg_5": None,
        "_verified_review_scale": None,
        "_verified_review_norm_avg": None,
    })
    assert norm == 0.75 and scale == "unrated" and disp is None and note is not None

    # Live MySQL catalog: DANHGIA #1 (DP #1 da_huy) & #2 (DP #2 da_xac_nhan) excluded -> KS #1..#4 all unrated
    cat = load_bookingone_catalog_from_mysql()
    base_d = get_business_now().date()
    ci = (base_d + timedelta(days=5)).isoformat()
    co = (base_d + timedelta(days=7)).isoformat()

    app = create_app(catalog_loader=lambda: cat, service_catalog_loader=load_service_catalog_from_mysql)
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    resp = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "children": 0, "rooms": 1, "mode": "bookable", "top_n": 20,
    })
    assert resp.status_code == 200
    recs = resp.get_json()["recommendations"]
    assert len(recs) == 11  # BC176: 12 active public rooms minus #605 Solo Single (max 1A)
    assert {int(r["hotel_id"]) for r in recs} == {1, 2, 3, 4}
    for r in recs:
        assert r["rating_scale"] == "unrated"
        assert r["verified_review_count"] == 0
        assert r["rating_audit_note"] is not None

    # Verify neutral 0.75 feature weight directly on all 4 public hotels
    cb = ContentBasedRoomRecommender(catalog_data=cat)
    public_rooms = [rm for rm in cb.rooms if int(rm.get("Ma_Khach_San") or 0) in (1, 2, 3, 4)]
    assert len(public_rooms) == 12  # BC176: 6 original + 6 new QA room types (#605..#610)
    for rm in public_rooms:
        rn, sc, dp_val, _ = cb._normalize_rating_honest(rm)
        assert rn == 0.75 and sc == "unrated" and dp_val is None


# =============================================================================
# 4. VND ML Terminology Consistency (/api/price-model-status & xay_dung_du_lieu_gia_vnd.py)
# =============================================================================

def test_bc164_vnd_ml_terminology_consistency():
    raw = fetch_raw_price_sources_from_mysql()
    _, audit = build_vnd_price_dataset(raw)

    assert audit["readiness"] == "CHUA_DU_DU_LIEU"
    assert audit["finance_source_alignment_version"] == "BC164"
    assert audit["verified_commercial_paid_rows"] == 0
    assert audit["real_paid_booking_rows"] == 0
    assert audit["legacy_unverified_public_paid_rows"] == 1
    assert audit["sandbox_paid_rows"] == 2
    assert audit["sandbox_confirmed_paid_rows"] == 1
    assert audit["sandbox_pending_confirm_paid_rows"] == 1
    assert audit["historical_demo_any_paid_rows"] == 77

    term = audit["paid_rows_terminology"]
    assert term["verified_commercial_paid_rows"]["count"] == 0
    assert term["verified_commercial_paid_rows"]["collected_vnd"] == 0.0
    assert term["verified_commercial_paid_rows"]["eligible_for_vnd_ml_readiness"] is True
    assert term["legacy_unverified_public_paid_rows"]["count"] == 1
    assert term["legacy_unverified_public_paid_rows"]["booking_ids"] == [2]
    assert term["legacy_unverified_public_paid_rows"]["eligible_for_vnd_ml_readiness"] is False
    assert term["sandbox_paid_rows"]["count"] == 2
    assert term["sandbox_paid_rows"]["booking_ids"] == [427, 429]
    assert term["sandbox_paid_rows"]["eligible_for_vnd_ml_readiness"] is False

    app = create_app(catalog_loader=build_test_bookable_catalog, price_quality_loader=lambda: audit)
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    resp = client.get("/api/price-model-status")
    assert resp.status_code == 200
    body = resp.get_json()
    assert body["readiness"] == "CHUA_DU_DU_LIEU"
    assert body["model_ready"] is False
    assert body["checkout_price_source"] == "mysql_gia_phong"
    vd = body["vnd_dataset"]
    assert vd["finance_source_alignment_version"] == "BC164"
    assert vd["verified_commercial_paid_rows"] == 0
    assert vd["real_paid_booking_rows"] == 0
    assert vd["legacy_unverified_public_paid_rows"] == 1
    assert vd["sandbox_paid_rows"] == 2
    assert vd["paid_rows_terminology"]["verified_commercial_paid_rows"]["count"] == 0
    assert vd["paid_rows_terminology"]["legacy_unverified_public_paid_rows"]["booking_ids"] == [2]
    assert vd["paid_rows_terminology"]["sandbox_paid_rows"]["booking_ids"] == [427, 429]


# =============================================================================
# 5. Hygiene: 100% py_compile & 0 UTF-8 BOM across src/*.py and tests/*.py
# =============================================================================

def test_bc164_py_compile_and_zero_bom_all_ai_python_files():
    failures = []
    bom_files = []
    for folder in (PROJECT_ROOT / "src", PROJECT_ROOT / "tests"):
        for f in sorted(folder.glob("*.py")):
            try:
                py_compile.compile(str(f), doraise=True)
            except py_compile.PyCompileError as exc:
                failures.append((str(f), str(exc)))
            if f.read_bytes().startswith(b"\xef\xbb\xbf"):
                bom_files.append(str(f))
    assert failures == [], f"py_compile failures: {failures}"
    assert bom_files == [], f"UTF-8 BOM detected in: {bom_files}"
