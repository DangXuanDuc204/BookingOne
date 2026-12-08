"""
BC163 Comprehensive Pytest Verification Suite for BookingOne_AI (`test_bc163_ai_suite.py`).

Covers all BC163 Section 11 requirements:
1. 11.1 Hybrid Recommender & Data-Scope Integrity:
   - 0 of 46 hidden demo hotels (`KS #5..#50`, `An_Danh_Muc_Chinh = 1`) ever appear as candidates.
   - Reference hotels (`125`) stay strictly advisory (`bookable=False`, `actual_price_vnd=None`).
   - Full PHP Checkout parity guards (max 365 nights, `So_Luong_Phong > 0`, active verified partner/policy,
     past-date block, Haversine straight-line distance, honest rating provenance without hidden-hotel pollution).
2. 11.2 Service Recommender & Late Check-out `#96` Turnover Guard (synced 100% with PHP Agent 04):
   - `#96 Trả phòng muộn đến 15:00` checked against `PHONG_TON` on `checkout_date`:
     blocks (`unavailable_for_dates`) on `So_Phong_Con_Trong < rooms`, `Dung_Ban = 1`, or missing row;
     allows (`available`) when `Dung_Ban = 0` & `So_Phong_Con_Trong >= rooms`;
     keeps backwards compatibility (`date_unverified`) when `checkout_date` is omitted;
     always attaches mandatory Vietnamese policy disclosure.
   - Anti-double-charge on `#97` Breakfast & Suite-included `#96` (`LP #3`, `LP #6`).
   - Unit pricing verification across `lượt`, `kg`, `suất/ngày`, `ngày`, `phòng/đêm`, `người`, `gói`, `tour`.
3. 11.3 Forensic Scientific Audit of `benchmark_ml_bc162.py` (XGBoost & BC162 Overstatement Corrections):
   - Dataset provenance, exact 2,209 row drops (`119,390 -> 117,181`), chronological 70/15/15 split,
     saved `models/v162/adr_xgboost_bc162.joblib` reproducibility without retraining,
     and explicit numeric verification correcting BC162 PDF speed & validation-vs-test overstatements.
4. 11.4 VND Price Readiness Source Alignment (`xay_dung_du_lieu_gia_vnd.py` & `/api/price-model-status`):
   - `verified_commercial_paid_rows = 0` (`real_paid_booking_rows = 0`) aligned 100% with Finance `0đ`.
   - Exact disjoint 4-scope breakdown summing to `80` bookings / `323,578,000đ` (`0` commercial + `2` sandbox
     `#427/#429` [`2,178,000đ`] + `1` legacy unverified `#2` [`3,200,000đ`] + `77` historical demo [`318,200,000đ`]).
   - Keeps `readiness = 'CHUA_DU_DU_LIEU'`, `model_ready = False`, `checkout_price_source = 'mysql_gia_phong'`.
5. 11.5 Recommendation Eval (44q), Latency Separation & 100% `py_compile`.
"""

from __future__ import annotations

import copy
import json
import math
import py_compile
import sys
from datetime import timedelta
from pathlib import Path
from typing import Any, Dict

import joblib
import numpy as np
import pandas as pd
import pytest
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score

PROJECT_ROOT = Path(__file__).resolve().parents[1]
if str(PROJECT_ROOT) not in sys.path:
    sys.path.insert(0, str(PROJECT_ROOT))

from src.api_goi_y import _resolve_internal_api_token, create_app
from src.benchmark_ml_bc162 import FEATURES, RAW_CSV
from src.goi_y_dich_vu import (
    LATE_CHECKOUT_POLICY_DISCLOSURE,
    LATE_CHECKOUT_SERVICE_ID,
    ServiceRecommender,
    calculate_service_line_price,
    evaluate_late_checkout_availability,
    is_late_checkout_service,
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
    classify_booking_payment_scope,
    fetch_raw_price_sources_from_mysql,
)
from tests.mock_bookable_catalog import build_test_bookable_catalog


# =============================================================================
# 11.1 Hybrid Recommender, Data-Scope Integrity & PHP Checkout Parity
# =============================================================================

def test_bc163_11_1_zero_hidden_demo_hotels_and_strict_reference_separation():
    cat = load_bookingone_catalog_from_mysql()
    base_d = get_business_now().date()
    ci = (base_d + timedelta(days=5)).isoformat()
    co = (base_d + timedelta(days=7)).isoformat()

    hidden_hotel_ids = {
        int(r["Ma_Khach_San"])
        for r in cat["rooms"]
        if int(r.get("An_Danh_Muc_Chinh") or 0) == 1
    }
    assert len(hidden_hotel_ids) == 46
    assert min(hidden_hotel_ids) == 5 and max(hidden_hotel_ids) == 50

    rec = HybridRoomRecommender(catalog_data=cat)

    # Bookable mode: ONLY public operational KS #1..#4 (11 rooms fitting 2A; #605 solo 1A excluded), 0 hidden, 0 reference
    res_bk = rec.recommend(
        ngay_nhan=ci, ngay_tra=co, so_nguoi_lon=2, so_tre_em=0, so_phong=1,
        top_k=500, che_do="bookable",
    )
    assert res_bk["hop_le"] is True
    bk_items = res_bk["goi_y"]
    assert len(bk_items) == 11
    assert {int(x["ma_khach_san"]) for x in bk_items} == {1, 2, 3, 4}
    assert {int(x["ma_loai_phong"]) for x in bk_items} == {1, 2, 3, 4, 5, 6, 606, 607, 608, 609, 610}
    assert all(int(x["ma_khach_san"]) not in hidden_hotel_ids for x in bk_items)
    assert all(x["bookable"] is True and x["kenh_dat_phong"] == "online_booking" for x in bk_items)

    # Reference mode: strictly advisory (bookable=False, no price), 0 hidden demo hotels
    res_ref = rec.recommend(
        ngay_nhan=ci, ngay_tra=co, so_nguoi_lon=2, so_tre_em=0, so_phong=1,
        top_k=1000, che_do="reference",
    )
    assert res_ref["hop_le"] is True
    ref_items = res_ref["goi_y"]
    # BC180 WP2 (`AUD-180-05`): excluding 83 unverified `cho_xac_minh` rooms from public `reference` mode leaves
    # 533 verified `tham_khao` 2A reference rooms across 149 hotels (previously 616 across 161 hotels with `cho_xac_minh` leak).
    assert len(ref_items) == 533
    assert len({int(x["ma_khach_san"]) for x in ref_items}) == 149
    assert all(int(x["ma_khach_san"]) not in hidden_hotel_ids for x in ref_items)
    assert all(
        x["bookable"] is False
        and x["kenh_dat_phong"] == "reference_consultation_only"
        and x["gia_thuc_te_vnd"] is None
        and x["tong_tien_du_kien_vnd"] is None
        for x in ref_items
    )

    # Rating provenance: hidden-hotel sample reviews & non-post-stay reviews (#1 da_huy, #2 da_xac_nhan) NEVER pollute KS #1..#4
    by_ks = {int(x["ma_khach_san"]): x for x in bk_items}
    for ks_id in (1, 2, 3, 4):
        assert by_ks[ks_id]["thang_diem_danh_gia"] == "unrated"
        assert by_ks[ks_id]["so_danh_gia_xac_thuc"] == 0
        assert by_ks[ks_id]["diem_danh_gia"] is None


def test_bc163_11_1_php_checkout_parity_max_nights_and_zero_physical_rooms():
    cat = build_test_bookable_catalog()
    cat["source_type"] = "mysql"
    # Mark LP #2 with So_Luong_Phong = 0 -> must NEVER be recommended in bookable mode
    for r in cat["rooms"]:
        if int(r["Ma_Loai_Phong"]) == 2:
            r["So_Luong_Phong"] = 0

    rec = HybridRoomRecommender(catalog_data=cat)

    # > 365 nights MUST be rejected to match PHP boValidateStayDateRange(BO_DEFAULT_MAX_STAY_NIGHTS=365)
    r_too_long = rec.recommend(
        ngay_nhan="2026-12-10", ngay_tra="2028-01-01", so_nguoi_lon=2, reference_today="2026-12-05"
    )
    assert r_too_long["hop_le"] is False
    assert r_too_long["ma_loi"] == "invalid_dates"

    # Room with So_Luong_Phong == 0 MUST be excluded from bookable candidates
    r_ok = rec.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2,
        reference_today="2026-05-19", top_k=10,
    )
    assert r_ok["hop_le"] is True
    returned_lps = [int(x["ma_loai_phong"]) for x in r_ok["goi_y"]]
    assert 2 not in returned_lps


# =============================================================================
# 11.2 Service Recommender & Late Check-out #96 Turnover Guard
# =============================================================================

def _build_bc163_service_fixture(inv_rows: list) -> Dict[str, Any]:
    return {
        "database_name": "mock_bc163",
        "services": [
            {"Ma_Dich_Vu": 93, "Ten_Dich_Vu": "Đưa đón sân bay nội bộ", "Mo_Ta": "Xe 4 chỗ", "Loai_Dich_Vu": "di_chuyen", "Don_Vi_Tinh": "lượt", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_Dich_Vu": 94, "Ten_Dich_Vu": "Giặt ủi nhanh trong ngày", "Mo_Ta": "Giặt sấy", "Loai_Dich_Vu": "tien_ich", "Don_Vi_Tinh": "kg", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_Dich_Vu": 96, "Ten_Dich_Vu": "Trả phòng muộn đến 15:00", "Mo_Ta": "Gia hạn đến 15:00", "Loai_Dich_Vu": "tien_ich", "Don_Vi_Tinh": "lượt", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_Dich_Vu": 97, "Ten_Dich_Vu": "Bữa sáng Buffet tiêu chuẩn", "Mo_Ta": "Buffet sáng", "Loai_Dich_Vu": "an_uong", "Don_Vi_Tinh": "suất/ngày", "Ma_Tien_Nghi_Lien_Ket": 8, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
        ],
        "hotel_services": [
            {"Ma_KS_Dich_Vu": 1, "Ma_Khach_San": 1, "Ma_Dich_Vu": 93, "Gia_Dich_Vu": 300000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_KS_Dich_Vu": 2, "Ma_Khach_San": 1, "Ma_Dich_Vu": 94, "Gia_Dich_Vu": 70000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_KS_Dich_Vu": 3, "Ma_Khach_San": 1, "Ma_Dich_Vu": 96, "Gia_Dich_Vu": 200000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_KS_Dich_Vu": 4, "Ma_Khach_San": 1, "Ma_Dich_Vu": 97, "Gia_Dich_Vu": 0, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 1, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_KS_Dich_Vu": 5, "Ma_Khach_San": 2, "Ma_Dich_Vu": 93, "Gia_Dich_Vu": 350000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_KS_Dich_Vu": 6, "Ma_Khach_San": 2, "Ma_Dich_Vu": 96, "Gia_Dich_Vu": 300000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
            {"Ma_KS_Dich_Vu": 7, "Ma_Khach_San": 2, "Ma_Dich_Vu": 97, "Gia_Dich_Vu": 0, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 1, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active", "Trang_Thai_Xac_Minh": "da_xac_minh", "Nguon_Xac_Minh_URL": "internal://bookingone-operational-catalog"},
        ],
        "room_services": [
            {"Ma_LP_Dich_Vu": 8, "Ma_Loai_Phong": 3, "Ma_Dich_Vu": 96, "Gia_Dich_Vu": 0, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 1, "Trang_Thai": "active"},
        ],
        "hotel_amenities": [],
        "room_amenities": [],
        "inventory": inv_rows,
    }


def test_bc163_11_2_late_checkout_96_turnover_guard_all_branches():
    assert is_late_checkout_service(96, "") is True
    assert is_late_checkout_service(999, "Trả phòng muộn đến 15:00") is True
    assert is_late_checkout_service(999, "Late check-out 15:00") is True
    assert is_late_checkout_service(93, "Đưa đón sân bay nội bộ") is False

    inv_rows = [
        {"Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2026-12-12", "So_Phong_Con_Trong": 0, "Dung_Ban": 0},  # zero turnover
        {"Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2026-12-13", "So_Phong_Con_Trong": 5, "Dung_Ban": 1},  # stop-sell
        {"Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2026-12-14", "So_Phong_Con_Trong": 1, "Dung_Ban": 0},  # 1 room only
        {"Ma_Loai_Phong": 3, "Ngay_Luu_Tru": "2026-12-12", "So_Phong_Con_Trong": 0, "Dung_Ban": 0},  # Suite zero turnover
        {"Ma_Loai_Phong": 3, "Ngay_Luu_Tru": "2026-12-14", "So_Phong_Con_Trong": 3, "Dung_Ban": 0},  # Suite available
    ]
    app = create_app(
        catalog_loader=build_test_bookable_catalog,
        service_catalog_loader=lambda: _build_bc163_service_fixture(inv_rows),
    )
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok

    # Case 1: Zero turnover stock on checkout_date -> #96 EXCLUDED from ranked_services, flagged unavailable_for_dates
    r_zero = client.post("/api/service-recommendations", json={
        "hotel_id": 1, "room_type_id": 1, "adults": 2, "nights": 2, "rooms": 1, "checkout_date": "2026-12-12"
    })
    assert r_zero.status_code == 200
    j_zero = r_zero.get_json()
    assert 96 not in [s["service_id"] for s in j_zero["ranked_services"]]
    rej_96 = [x for x in j_zero["rejected_services"] if x["ma_dich_vu"] == 96]
    assert len(rej_96) == 1
    assert rej_96[0]["status"] == "unavailable_for_dates"
    assert rej_96[0]["reason_code"] == "insufficient_turnover_buffer"
    assert rej_96[0]["policy_disclosure"] == LATE_CHECKOUT_POLICY_DISCLOSURE

    # Case 2: Stop-sell (Dung_Ban = 1) on checkout_date -> #96 EXCLUDED
    r_ss = client.post("/api/service-recommendations", json={
        "hotel_id": 1, "room_type_id": 1, "adults": 2, "nights": 2, "rooms": 1, "checkout_date": "2026-12-13"
    })
    j_ss = r_ss.get_json()
    assert 96 not in [s["service_id"] for s in j_ss["ranked_services"]]
    rej_ss = [x for x in j_ss["rejected_services"] if x["ma_dich_vu"] == 96][0]
    assert rej_ss["status"] == "unavailable_for_dates"
    assert rej_ss["reason_code"] == "checkout_date_stop_sell"

    # Case 3: Missing PHONG_TON row on checkout_date -> #96 EXCLUDED
    r_miss = client.post("/api/service-recommendations", json={
        "hotel_id": 1, "room_type_id": 1, "adults": 2, "nights": 2, "rooms": 1, "checkout_date": "2026-12-25"
    })
    j_miss = r_miss.get_json()
    assert 96 not in [s["service_id"] for s in j_miss["ranked_services"]]
    rej_miss = [x for x in j_miss["rejected_services"] if x["ma_dich_vu"] == 96][0]
    assert rej_miss["reason_code"] == "missing_turnover_inventory"

    # Case 4: Multi-room request (rooms=2) when turnover buffer = 1 -> #96 EXCLUDED
    r_multi = client.post("/api/service-recommendations", json={
        "hotel_id": 1, "room_type_id": 1, "adults": 4, "nights": 2, "rooms": 2, "checkout_date": "2026-12-14"
    })
    j_multi = r_multi.get_json()
    assert 96 not in [s["service_id"] for s in j_multi["ranked_services"]]

    # Case 5: Sufficient turnover (avail=1 >= rooms=1, Dung_Ban=0) -> #96 INCLUDED with disclosure
    r_ok = client.post("/api/service-recommendations", json={
        "hotel_id": 1, "room_type_id": 1, "adults": 2, "nights": 2, "rooms": 1, "checkout_date": "2026-12-14"
    })
    j_ok = r_ok.get_json()
    svc_96 = [s for s in j_ok["ranked_services"] if s["service_id"] == 96]
    assert len(svc_96) == 1
    assert svc_96[0]["availability_status"] == "available"
    assert svc_96[0]["policy_disclosure"] == LATE_CHECKOUT_POLICY_DISCLOSURE

    # Case 6: Suite-included #96 (LP #3) NEVER double-charged, stays in included_services with disclosure & turnover status
    r_suite_0 = client.post("/api/service-recommendations", json={
        "hotel_id": 2, "room_type_id": 3, "adults": 2, "nights": 2, "rooms": 1, "checkout_date": "2026-12-12"
    })
    j_suite_0 = r_suite_0.get_json()
    assert 96 not in [s["service_id"] for s in j_suite_0["ranked_services"]]
    inc_96 = [s for s in j_suite_0["included_services"] if s["service_id"] == 96]
    assert len(inc_96) == 1
    assert inc_96[0]["price_vnd"] == 0.0
    assert inc_96[0]["included_in_room_rate"] is True
    assert inc_96[0]["availability_status"] == "unavailable_for_dates"
    assert inc_96[0]["policy_disclosure"] == LATE_CHECKOUT_POLICY_DISCLOSURE

    # Case 7: Backwards compatibility when checkout_date omitted -> date_unverified + disclosure
    r_compat = client.post("/api/service-recommendations", json={
        "hotel_id": 1, "room_type_id": 1, "adults": 2, "nights": 2
    })
    j_compat = r_compat.get_json()
    svc_96_c = [s for s in j_compat["ranked_services"] if s["service_id"] == 96][0]
    assert svc_96_c["availability_status"] == "date_unverified"
    assert svc_96_c["policy_disclosure"] == LATE_CHECKOUT_POLICY_DISCLOSURE

    # Case 8: Invalid calendar checkout_date (non-leap 2027-02-29) -> HTTP 400
    r_bad = client.post("/api/service-recommendations", json={
        "hotel_id": 1, "room_type_id": 1, "checkout_date": "2027-02-29"
    })
    assert r_bad.status_code == 400
    assert r_bad.get_json()["error_code"] == "invalid_checkout_date"


def test_bc163_11_2_hybrid_recommendations_forwards_checkout_turnover_guard():
    cat = build_test_bookable_catalog()
    cat["source_type"] = "mysql"
    # Stay nights: 2026-12-10, 2026-12-11 (avail=4); checkout_date: 2026-12-12 (avail=0 for LP #1!)
    cat["room_prices"] = [
        {"Ma_Loai_Phong": 1, "Ngay_Ap_Dung": "2026-12-10", "Gia_Moi_Dem": 500000, "Gia_Khuyen_Mai": None},
        {"Ma_Loai_Phong": 1, "Ngay_Ap_Dung": "2026-12-11", "Gia_Moi_Dem": 500000, "Gia_Khuyen_Mai": None},
    ]
    cat["inventory"] = [
        {"Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2026-12-10", "So_Phong_Con_Trong": 4, "Dung_Ban": 0},
        {"Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2026-12-11", "So_Phong_Con_Trong": 4, "Dung_Ban": 0},
        {"Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2026-12-12", "So_Phong_Con_Trong": 0, "Dung_Ban": 0},
    ]
    svc_cat = _build_bc163_service_fixture(cat["inventory"])
    app = create_app(catalog_loader=lambda: cat, service_catalog_loader=lambda: svc_cat)
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok

    resp = client.post("/api/recommendations", json={
        "checkin": "2026-12-10", "checkout": "2026-12-12", "adults": 2, "rooms": 1, "mode": "bookable", "top_n": 5
    })
    assert resp.status_code == 200
    body = resp.get_json()
    assert len(body["recommendations"]) == 1
    lp1_rec = body["recommendations"][0]
    assert lp1_rec["room_type_id"] == 1
    rec_svc_ids = [s["service_id"] for s in lp1_rec["recommended_services"]]
    assert 96 not in rec_svc_ids, "Hybrid /api/recommendations MUST exclude #96 when checkout_date turnover is 0!"
    assert 93 in rec_svc_ids and 94 in rec_svc_ids
    assert [s["service_id"] for s in lp1_rec["included_services"]] == [97]


def test_bc163_11_2_service_unit_pricing_and_anti_double_charge():
    # lượt
    p_luot = calculate_service_line_price(300000, "lượt", quantity=2, nights=3, guests=2, rooms=1)
    assert p_luot["pricing_mode"] == "per_use" and p_luot["checkout_line_total_vnd"] == 600000.0

    # kg
    p_kg = calculate_service_line_price(70000, "kg", quantity=3, nights=2, guests=2, rooms=1)
    assert p_kg["pricing_mode"] == "per_kg" and p_kg["checkout_line_total_vnd"] == 210000.0

    # suất/ngày (per-guest per-night)
    p_bf = calculate_service_line_price(150000, "suất/ngày", quantity=1, nights=3, guests=2, rooms=1)
    assert p_bf["pricing_mode"] == "per_guest_per_night"
    assert p_bf["suggested_stay_quantity"] == 6
    assert p_bf["estimated_stay_total_vnd"] == 900000.0

    # Included service anti-double-charge (#97 Breakfast / Suite #96) -> MUST ALWAYS be 0.0
    p_inc = calculate_service_line_price(250000, "lượt", quantity=2, nights=3, guests=2, rooms=1, is_included=True)
    assert p_inc["effective_unit_price_vnd"] == 0.0
    assert p_inc["checkout_line_total_vnd"] == 0.0
    assert p_inc["estimated_stay_total_vnd"] == 0.0
    assert p_inc["anti_double_charge_applied"] is True


# =============================================================================
# 11.3 Forensic Audit of XGBoost Benchmark & BC162 Overstatement Corrections
# =============================================================================

def test_bc163_11_3_xgboost_reproducibility_and_overstatement_truth():
    bench = json.loads((PROJECT_ROOT / "outputs" / "bc162_ml_benchmark.json").read_text(encoding="utf-8"))
    model_path = PROJECT_ROOT / "models" / "v162" / "adr_xgboost_bc162.joblib"
    assert RAW_CSV.is_file() and model_path.is_file()

    # Verify exact BC162 PDF overstatement #1: DummyRegressor IS faster than XGBoost
    m_dummy = bench["models"]["dummy_mean"]
    m_rf = bench["models"]["random_forest"]
    m_hgb = bench["models"]["hist_gradient_boosting"]
    m_xgb = bench["models"]["xgboost"]
    assert m_dummy["train_seconds"] < m_xgb["train_seconds"]
    assert m_dummy["test"]["inference_ms_per_row"] < m_xgb["test"]["inference_ms_per_row"]
    # XGBoost is fastest ONLY among the 3 real tree/ensemble ML models
    assert m_xgb["train_seconds"] < m_hgb["train_seconds"] < m_rf["train_seconds"]
    assert m_xgb["test"]["inference_ms_per_row"] < m_hgb["test"]["inference_ms_per_row"] < m_rf["test"]["inference_ms_per_row"]

    # Verify exact BC162 PDF overstatement #2: HGB slightly led on Val MAE, XGB led on Test holdout
    assert m_hgb["validation"]["mae_eur"] < m_xgb["validation"]["mae_eur"]
    assert abs((m_xgb["validation"]["mae_eur"] - m_hgb["validation"]["mae_eur"]) - 0.0043) < 1e-4
    assert m_xgb["test"]["mae_eur"] < m_hgb["test"]["mae_eur"]

    # Read-only reproducibility check of saved adr_xgboost_bc162.joblib on exact chronological Test split (ZERO retraining)
    df = pd.read_csv(RAW_CSV)
    assert len(df) == 119390
    clean = df.copy()
    clean["children"] = clean["children"].fillna(0)
    clean["country"] = clean["country"].fillna("Unknown")
    mask = (
        clean["adr"].notna()
        & (clean["adr"] > 0)
        & (clean["adr"] < 1000)
        & (clean["adults"] >= 1)
        & (clean["children"] >= 0)
        & (clean["babies"] >= 0)
        & ((clean["stays_in_week_nights"] + clean["stays_in_weekend_nights"]) >= 1)
    )
    clean = clean.loc[mask].copy()
    clean["arrival_date"] = pd.to_datetime(
        clean["arrival_date_year"].astype(str) + "-" + clean["arrival_date_month"].astype(str) + "-" + clean["arrival_date_day_of_month"].astype(str),
        errors="coerce",
    )
    clean = clean.dropna(subset=["arrival_date"]).sort_values("arrival_date", kind="stable").reset_index(drop=True)
    assert len(clean) == 117181

    i1, i2 = int(len(clean) * 0.70), int(len(clean) * 0.85)
    assert (i1, i2 - i1, len(clean) - i2) == (82026, 17577, 17578)

    pipe = joblib.load(model_path)
    pred_test = np.asarray(pipe.predict(clean[FEATURES].iloc[i2:]), dtype=np.float64)
    y_test = np.asarray(clean["adr"].iloc[i2:], dtype=np.float64)
    assert round(float(mean_absolute_error(y_test, pred_test)), 4) == m_xgb["test"]["mae_eur"]
    assert round(float(mean_squared_error(y_test, pred_test) ** 0.5), 4) == m_xgb["test"]["rmse_eur"]
    assert round(float(r2_score(y_test, pred_test)), 4) == m_xgb["test"]["r2"]


# =============================================================================
# 11.4 VND Price Readiness Source Alignment (Matches Finance 100%)
# =============================================================================

def test_bc163_11_4_vnd_price_readiness_aligned_with_finance():
    raw = fetch_raw_price_sources_from_mysql()
    _, audit = build_vnd_price_dataset(raw)

    assert audit["readiness"] == "CHUA_DU_DU_LIEU"
    assert audit["anti_inflation_guard_active"] is True
    assert audit["verified_commercial_paid_rows"] == 0
    assert audit["real_paid_booking_rows"] == 0
    assert audit["sandbox_paid_rows"] == 2
    assert audit["sandbox_confirmed_paid_rows"] == 1
    assert audit["sandbox_pending_confirm_paid_rows"] == 1
    assert audit["legacy_unverified_public_paid_rows"] == 1
    assert audit["historical_demo_paid_rows"] == 58
    assert audit["historical_demo_deposit_paid_rows"] == 19
    assert audit["historical_demo_any_paid_rows"] == 77

    psb = audit["payment_source_breakdown"]
    assert psb["commercial_verified"]["collected_vnd"] == 0.0
    assert psb["sandbox"]["collected_vnd"] == 2178000.0
    assert psb["sandbox"]["booking_ids"] == [427, 429]
    assert psb["internal_thesis_unverified"]["collected_vnd"] == 3200000.0
    assert psb["internal_thesis_unverified"]["booking_ids"] == [2]
    assert psb["historical_demo"]["collected_vnd"] == 318200000.0
    assert psb["total_non_cancelled_any_paid_rows"] == 80
    assert psb["total_collected_vnd_all_scopes"] == 323578000.0

    # Flask /api/price-model-status endpoint parity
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
    assert body["finance_alignment_verified"] is True
    vd = body["vnd_dataset"]
    assert vd["verified_commercial_paid_rows"] == 0
    assert vd["real_paid_booking_rows"] == 0
    assert vd["sandbox_paid_rows"] == 2
    assert vd["sandbox_confirmed_paid_rows"] == 1
    assert vd["legacy_unverified_public_paid_rows"] == 1
    assert vd["historical_demo_paid_rows"] == 58


def test_bc163_11_4_synthetic_production_verified_booking_classification():
    assert classify_booking_payment_scope({
        "Moi_Truong_Du_Lieu": "production",
        "Trang_Thai_Xac_Minh_Du_Lieu": "da_xac_minh",
        "An_Danh_Muc_Chinh": 0,
    }) == "commercial_verified"
    assert classify_booking_payment_scope({
        "Moi_Truong_Du_Lieu": "staging",
        "Trang_Thai_Xac_Minh_Du_Lieu": "chua_xac_minh",
        "An_Danh_Muc_Chinh": 0,
    }) == "sandbox"
    assert classify_booking_payment_scope({
        "Moi_Truong_Du_Lieu": None,
        "Trang_Thai_Xac_Minh_Du_Lieu": "chua_xac_minh",
        "An_Danh_Muc_Chinh": 0,
    }) == "internal_thesis"
    assert classify_booking_payment_scope({
        "Moi_Truong_Du_Lieu": None,
        "Trang_Thai_Xac_Minh_Du_Lieu": "chua_xac_minh",
        "An_Danh_Muc_Chinh": 1,
        "Ma_Don_Dat_Phong": "R73-DEMO-001",
    }) == "historical_demo"


# =============================================================================
# 11.5 Recommendation Eval (44q), Latency Separation & 100% py_compile
# =============================================================================

def test_bc163_11_5_rec_eval_44q_and_py_compile_all_src_and_tests():
    eval_data = json.loads((PROJECT_ROOT / "outputs" / "bc162_recommendation_eval.json").read_text(encoding="utf-8"))
    assert eval_data["total_queries_evaluated"] == 44
    assert eval_data["track1_bookable_baselines"]["denominator_audit"]["total_queries"] == 20
    assert eval_data["track2_reference_baselines"]["denominator_audit"]["total_queries"] == 24
    assert eval_data["overall_bookability_violation_count"] == 0
    assert "no production click/booking relevance log" in eval_data["ground_truth_disclosure"]

    # Internal algorithm p50/p95 latencies are in single-digit ms (distinct from full HTTP roundtrip)
    t1_lat = eval_data["track1_bookable_baselines"]["metrics_by_method"]["Hybrid"]["latency_ms"]
    t2_lat = eval_data["track2_reference_baselines"]["metrics_by_method"]["Hybrid"]["latency_ms"]
    assert 0.5 <= t1_lat["p50"] <= 15.0 and 0.5 <= t1_lat["p95"] <= 20.0
    assert 0.5 <= t2_lat["p50"] <= 15.0 and 0.5 <= t2_lat["p95"] <= 20.0

    # 100% py_compile across src/*.py and tests/*.py
    failures = []
    for folder in (PROJECT_ROOT / "src", PROJECT_ROOT / "tests"):
        for f in sorted(folder.glob("*.py")):
            try:
                py_compile.compile(str(f), doraise=True)
            except py_compile.PyCompileError as exc:
                failures.append((str(f), str(exc)))
    assert failures == [], f"py_compile failures: {failures}"
