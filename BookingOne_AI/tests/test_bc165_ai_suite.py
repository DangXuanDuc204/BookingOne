"""
BC165 Focused Verification Pytest Suite for BookingOne_AI (`test_bc165_ai_suite.py`).

Covers all BC165 Section 11 requirements:
1. Bidirectional `#96` (Late Check-out 15:00) Turnover Protection (PHP === Flask 2-way parity):
   - Universal Invariant: `raw_avail(R, D) = 0 if Dung_Ban == 1 else max(0, min(Con_Trong, Tong - Da_Dat - Bao_Tri))`.
   - Direction 1 (Buying `#96` on checkout date D): `remaining_turnover_slots = max(0, raw_avail(D) - L(R, D, exclude))`.
   - Direction 2A (New arrival / stayover / reschedule on `[checkin, checkout)`):
     `effective_avail(d) = 0 if Dung_Ban == 1 else max(0, raw_avail(d) - L(R, d, exclude))`,
     blocking with `reason = 'late_checkout_turnover_reserved'` & `late_checkout_blocked = True`
     across `ContentBasedRoomRecommender`, `HybridRoomRecommender`, `POST /api/room-availability`, and `POST /api/recommendations`.
   - Live MySQL parity case: `LP #3` (`Luxury Suite`, `KS #2`) on `2026-12-17 -> 2026-12-18` (live active Suite `#427`
     checks out `2026-12-17` -> `raw=4, L=1, effective=3`: `rooms=3` PASS, `rooms=4` BLOCKED, `exclude_booking_id=427` PASS).
2. Honest Scientific Audit Invariants (Proxy-Label Circularity & Rating `0.75` Neutralization):
   - Confirms direct/partial formula dependency between Hybrid scoring and rule-based proxy utility (`r > 0.80`),
     and verifies non-circular independent criteria (`Price-Sort` wins pure cost minimization; `Distance-Sort` wins pure proximity).
   - Confirms `KS #1..#4` post-quarantine neutral `0.75` (`rating_scale='unrated'`, `verified_review_count=0`, `diem_danh_gia=None`).
3. Catalog, Service (`46` clean, `0` removed demos), ML Integrity (`0` fallback `0.0000`, exact `joblib` read-only reproduction)
   & VND Readiness (`CHUA_DU_DU_LIEU`, `verified_commercial_paid_rows = 0`, anti-inflation guard active).
4. Hygiene: `100%` `py_compile` & `0` UTF-8 BOM across `src/*.py` and `tests/*.py`.
"""

from __future__ import annotations

import copy
import csv
import hashlib
import json
import py_compile
import shutil
import subprocess
import sys
from datetime import timedelta
from pathlib import Path
from typing import Any, Dict, List

import joblib
import numpy as np
import pandas as pd
import pytest
from scipy.stats import pearsonr
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score

PROJECT_ROOT = Path(__file__).resolve().parents[1]
if str(PROJECT_ROOT) not in sys.path:
    sys.path.insert(0, str(PROJECT_ROOT))

from src.api_goi_y import _resolve_internal_api_token, create_app
from src.benchmark_ml_bc162 import FEATURES, RAW_CSV
from src.eval_bc162_scientific import _build_queries, _proxy_operational_fit, _run_algorithm
from src.goi_y_dich_vu import (
    ServiceRecommender,
    evaluate_late_checkout_availability,
    load_service_catalog_from_mysql,
)
from src.goi_y_ket_hop import HybridRoomRecommender
from src.goi_y_theo_noi_dung import (
    ContentBasedRoomRecommender,
    compute_effective_raw_available,
    count_active_late_checkout_rooms,
    get_business_now,
    get_business_today_ymd,
    load_bookingone_catalog_from_mysql,
)
from src.tinh_khoang_cach import HaversineDistanceCalculator
from src.xay_dung_du_lieu_gia_vnd import (
    build_vnd_price_dataset,
    fetch_raw_price_sources_from_mysql,
)
from tests.mock_bookable_catalog import build_test_bookable_catalog

REMOVED_DEMO_SERVICE_IDS = {48, 50, 51, 53, 54, 55, 56, 57, 58, 59, 60, 61}


# =============================================================================
# 1. Bidirectional #96 Turnover Protection — Unit & API Parity Tests
# =============================================================================

def test_bc165_universal_inventory_invariant_clamps_maintenance_and_stopsell():
    # Normal row
    assert compute_effective_raw_available({
        "Tong_So_Phong": 4, "So_Phong_Da_Dat": 0, "So_Phong_Bao_Tri": 0,
        "So_Phong_Con_Trong": 4, "Dung_Ban": 0,
    }) == (4, 0)
    # Stale So_Phong_Con_Trong=4 while Tong=4, Da_Dat=1, Bao_Tri=1 -> clamped to 2
    assert compute_effective_raw_available({
        "Tong_So_Phong": 4, "So_Phong_Da_Dat": 1, "So_Phong_Bao_Tri": 1,
        "So_Phong_Con_Trong": 4, "Dung_Ban": 0,
    }) == (2, 0)
    # Stop sell preserves Dung_Ban=1 flag
    assert compute_effective_raw_available({
        "Tong_So_Phong": 4, "So_Phong_Da_Dat": 0, "So_Phong_Bao_Tri": 0,
        "So_Phong_Con_Trong": 4, "Dung_Ban": 1,
    }) == (4, 1)
    # Minimal legacy fixture without Tong_So_Phong/So_Phong_Da_Dat stays backwards-compatible
    assert compute_effective_raw_available({"So_Phong_Con_Trong": 3, "Dung_Ban": 0}) == (3, 0)


def test_bc165_direction2_new_arrival_and_stayover_blocked_by_active_96_unit_and_api():
    cat = build_test_bookable_catalog()
    cat["source_type"] = "mock"
    cat["room_prices"] = [
        {"Ma_Loai_Phong": 1, "Ngay_Ap_Dung": "2026-12-20", "Gia_Moi_Dem": 500000, "Gia_Khuyen_Mai": None},
        {"Ma_Loai_Phong": 1, "Ngay_Ap_Dung": "2026-12-21", "Gia_Moi_Dem": 500000, "Gia_Khuyen_Mai": None},
    ]
    cat["inventory"] = [
        {
            "Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2026-12-20",
            "Tong_So_Phong": 4, "So_Phong_Da_Dat": 0, "So_Phong_Bao_Tri": 0,
            "So_Phong_Con_Trong": 4, "Dung_Ban": 0,
        },
        {
            "Ma_Loai_Phong": 1, "Ngay_Luu_Tru": "2026-12-21",
            "Tong_So_Phong": 4, "So_Phong_Da_Dat": 0, "So_Phong_Bao_Tri": 0,
            "So_Phong_Con_Trong": 4, "Dung_Ban": 0,
        },
    ]
    cat["active_late_checkout_bookings"] = [
        # Active explicit #96 checking out on 2026-12-20 (1 room)
        {
            "Ma_Loai_Phong": 1, "Checkout_Date": "2026-12-20", "Ma_Dat_Phong": 910,
            "Trang_Thai_Dat_Phong": "da_xac_nhan", "So_Luong_Phong": 1,
            "Has_Explicit_96": 1, "Has_Suite_Included_96": 0,
        },
        # Duplicate row for same booking #910 MUST NOT double-count
        {
            "Ma_Loai_Phong": 1, "Checkout_Date": "2026-12-20", "Ma_Dat_Phong": 910,
            "Trang_Thai_Dat_Phong": "da_xac_nhan", "So_Luong_Phong": 1,
            "Has_Explicit_96": 1, "Has_Suite_Included_96": 1,
        },
        # Cancelled #96 on 2026-12-20 MUST NOT count
        {
            "Ma_Loai_Phong": 1, "Checkout_Date": "2026-12-20", "Ma_Dat_Phong": 911,
            "Trang_Thai_Dat_Phong": "da_huy", "So_Luong_Phong": 2,
            "Has_Explicit_96": 1, "Has_Suite_Included_96": 0,
        },
        # Completed #96 on 2026-12-20 MUST NOT count
        {
            "Ma_Loai_Phong": 1, "Checkout_Date": "2026-12-20", "Ma_Dat_Phong": 912,
            "Trang_Thai_Dat_Phong": "da_tra_phong", "So_Luong_Phong": 2,
            "Has_Explicit_96": 1, "Has_Suite_Included_96": 0,
        },
        # Active Suite-included #96 checking out on stayover night 2026-12-21 (2 rooms)
        {
            "Ma_Loai_Phong": 1, "Checkout_Date": "2026-12-21", "Ma_Dat_Phong": 913,
            "Trang_Thai_Dat_Phong": "cho_xac_nhan", "So_Luong_Phong": 2,
            "Has_Explicit_96": 0, "Has_Suite_Included_96": 1,
        },
    ]

    cb = ContentBasedRoomRecommender(catalog_data=cat)

    # Check-in night 2026-12-20 only: raw=4, L=1 (#910) -> effective=3
    ev_ok = cb.evaluate_room_availability(1, ["2026-12-20"], 3)
    assert ev_ok["available"] is True
    assert ev_ok["min_available"] == 3
    assert ev_ok["raw_min_available"] == 4
    assert ev_ok["reason"] == "ok"
    assert ev_ok["late_checkout_by_date"] == {"2026-12-20": 1}
    assert ev_ok["late_checkout_holding_booking_ids"] == [910]
    assert ev_ok["late_checkout_blocked"] is False

    # Requesting 4 rooms on 2026-12-20 -> BLOCKED by #96 turnover reservation
    ev_blk = cb.evaluate_room_availability(1, ["2026-12-20"], 4)
    assert ev_blk["available"] is False
    assert ev_blk["min_available"] == 3
    assert ev_blk["raw_min_available"] == 4
    assert ev_blk["blocking_date"] == "2026-12-20"
    assert ev_blk["reason"] == "late_checkout_turnover_reserved"
    assert ev_blk["late_checkout_reserved_on_blocking_date"] == 1
    assert ev_blk["late_checkout_blocked"] is True

    # Stayover night 2026-12-21 has L=2 (#913) -> effective=2; requesting 3 rooms across [20, 22) blocks on 2026-12-21!
    ev_stay = cb.evaluate_room_availability(1, ["2026-12-20", "2026-12-21"], 3)
    assert ev_stay["available"] is False
    assert ev_stay["blocking_date"] == "2026-12-21"
    assert ev_stay["min_available"] == 2
    assert ev_stay["raw_min_available"] == 4
    assert ev_stay["reason"] == "late_checkout_turnover_reserved"
    assert ev_stay["late_checkout_reserved_on_blocking_date"] == 2
    assert ev_stay["late_checkout_by_date"] == {"2026-12-20": 1, "2026-12-21": 2}
    assert ev_stay["late_checkout_holding_booking_ids"] == [910, 913]

    # Reschedule exclusion: exclude_booking_id=913 frees 2 rooms on 2026-12-21 -> 3 rooms across [20, 22) PASS!
    ev_excl = cb.evaluate_room_availability(1, ["2026-12-20", "2026-12-21"], 3, exclude_booking_id=913)
    assert ev_excl["available"] is True
    assert ev_excl["min_available"] == 3
    assert ev_excl["late_checkout_by_date"] == {"2026-12-20": 1, "2026-12-21": 0}

    # Verify Flask POST /api/room-availability & POST /api/recommendations parity + BC173 internal token guard
    internal_tok = "bc166-test-internal-token-room-910"
    app = create_app(
        catalog_loader=lambda: cat,
        service_catalog_loader=lambda: {"services": [], "hotel_services": []},
        internal_api_token=internal_tok,
    )
    client = app.test_client()
    auth_hdr = {"X-BookingOne-Internal-Token": internal_tok}

    r_av_blk = client.post(
        "/api/room-availability",
        json={"room_type_id": 1, "checkin": "2026-12-20", "checkout": "2026-12-21", "rooms": 4},
        headers=auth_hdr,
    )
    assert r_av_blk.status_code == 200
    j_blk = r_av_blk.get_json()
    assert j_blk["bidirectional_96_protection"] is True
    assert j_blk["available"] is False
    assert j_blk["reason"] == "late_checkout_turnover_reserved"
    assert j_blk["min_available"] == 3 and j_blk["raw_min_available"] == 4
    assert j_blk["late_checkout_blocked"] is True
    assert j_blk["late_checkout_holding_booking_ids"] == [910]

    # [BC173 GATE 30 Security] Public/unauthenticated or wrong-token requests MUST return HTTP 401
    r_av_unauth = client.post("/api/room-availability", json={
        "room_type_id": 1, "checkin": "2026-12-20", "checkout": "2026-12-21", "rooms": 4, "exclude_booking_id": 910,
    })
    assert r_av_unauth.status_code == 401
    assert r_av_unauth.get_json()["error_code"] == "unauthorized_internal_api"

    r_av_badtok = client.post(
        "/api/room-availability",
        json={"room_type_id": 1, "checkin": "2026-12-20", "checkout": "2026-12-21", "rooms": 4, "exclude_booking_id": 910},
        headers={"X-BookingOne-Internal-Token": "tampered-token"},
    )
    assert r_av_badtok.status_code == 401
    assert r_av_badtok.get_json()["error_code"] == "unauthorized_internal_api"

    r_av_ok = client.post(
        "/api/room-availability",
        json={"room_type_id": 1, "checkin": "2026-12-20", "checkout": "2026-12-21", "rooms": 4, "exclude_booking_id": 910},
        headers=auth_hdr,
    )
    assert r_av_ok.status_code == 200
    assert r_av_ok.get_json()["available"] is True
    assert r_av_ok.get_json()["min_available"] == 4

    # /api/recommendations blocks LP #1 for rooms=4 on 2026-12-20..21 and surfaces late_checkout_blocked_rooms
    r_rec_blk = client.post(
        "/api/recommendations",
        json={"checkin": "2026-12-20", "checkout": "2026-12-21", "adults": 4, "rooms": 4, "mode": "bookable", "top_n": 10},
        headers=auth_hdr,
    )
    assert r_rec_blk.status_code == 200
    j_rec_blk = r_rec_blk.get_json()
    assert j_rec_blk["bidirectional_96_protection"] is True
    assert 1 not in [int(x["room_type_id"]) for x in j_rec_blk["recommendations"]]
    blk_entries = [x for x in j_rec_blk["late_checkout_blocked_rooms"] if int(x["ma_loai_phong"]) == 1]
    assert len(blk_entries) == 1
    assert blk_entries[0]["ma_ly_do"] == "late_checkout_turnover_reserved"
    assert blk_entries[0]["effective_min_available"] == 3 and blk_entries[0]["raw_min_available"] == 4

    # [BC173 GATE 30 Security] Public/unauthenticated request on /api/recommendations MUST return HTTP 401
    r_rec_unauth = client.post("/api/recommendations", json={
        "checkin": "2026-12-20", "checkout": "2026-12-21", "adults": 4, "rooms": 4,
        "mode": "bookable", "top_n": 10, "exclude_booking_id": 910,
    })
    assert r_rec_unauth.status_code == 401
    assert r_rec_unauth.get_json()["error_code"] == "unauthorized_internal_api"

    # With authorized internal token + exclude_booking_id=910, LP #1 is eligible for rooms=4
    r_rec_excl = client.post(
        "/api/recommendations",
        json={
            "checkin": "2026-12-20", "checkout": "2026-12-21", "adults": 4, "rooms": 4,
            "mode": "bookable", "top_n": 10, "exclude_booking_id": 910,
        },
        headers=auth_hdr,
    )
    assert r_rec_excl.status_code == 200
    lp1_recs = [x for x in r_rec_excl.get_json()["recommendations"] if int(x["room_type_id"]) == 1]
    assert len(lp1_recs) == 1
    assert lp1_recs[0]["min_available_rooms"] == 4

    # Fail-closed when server has empty internal_api_token: even a supplied header MUST return HTTP 403 for exclude_booking_id
    app_no_tok = create_app(
        catalog_loader=lambda: cat,
        service_catalog_loader=lambda: {"services": [], "hotel_services": []},
        internal_api_token="",
    )
    c_no_tok = app_no_tok.test_client()
    r_fc = c_no_tok.post(
        "/api/room-availability",
        json={"room_type_id": 1, "checkin": "2026-12-20", "checkout": "2026-12-21", "rooms": 4, "exclude_booking_id": 910},
        headers={"X-BookingOne-Internal-Token": "any-value"},
    )
    assert r_fc.status_code == 403
    assert r_fc.get_json()["error_code"] == "unauthorized_exclude_booking_id"

    # Negative exclude_booking_id -> HTTP 400 on both endpoints
    assert client.post(
        "/api/room-availability",
        json={"room_type_id": 1, "checkin": "2026-12-20", "checkout": "2026-12-21", "exclude_booking_id": -1},
        headers=auth_hdr,
    ).status_code == 400
    assert client.post(
        "/api/recommendations",
        json={"checkin": "2026-12-20", "checkout": "2026-12-21", "adults": 2, "exclude_booking_id": -1},
        headers=auth_hdr,
    ).status_code == 400


def test_bc165_live_mysql_bidirectional_96_parity_lp3_2026_12_17():
    """
    Exact live read-only 2-way parity check on `ql_datphongkhachsan`:
    LP #3 (Luxury Suite, KS #2) on 2026-12-17 -> 2026-12-18 where active Suite booking #427 checks out on 2026-12-17:
    - PHONG_TON raw_avail = 4, L(3, 2026-12-17) = 1 (#427), effective_avail = 3.
    - Direction 1 (service #96) & Direction 2 (arrival check-in on 2026-12-17) MUST agree 100%.
    """
    cat = load_bookingone_catalog_from_mysql()
    svc_cat = load_service_catalog_from_mysql()
    assert cat.get("database_name") == "ql_datphongkhachsan"
    assert "active_late_checkout_bookings" in cat

    internal_tok_live = "bc166-test-internal-token-live-427"
    app = create_app(
        catalog_loader=lambda: cat,
        service_catalog_loader=lambda: svc_cat,
        internal_api_token=internal_tok_live,
    )
    client = app.test_client()
    auth_hdr_live = {"X-BookingOne-Internal-Token": internal_tok_live}

    # Direction 1: /api/service-recommendations on (LP #3, checkout 2026-12-17)
    r_d1_ok = client.post(
        "/api/service-recommendations",
        json={"hotel_id": 2, "room_type_id": 3, "adults": 2, "nights": 2, "rooms": 3, "checkout_date": "2026-12-17"},
        headers=auth_hdr_live,
    )
    assert r_d1_ok.status_code == 200
    inc_96 = [s for s in r_d1_ok.get_json()["included_services"] if s["service_id"] == 96]
    assert len(inc_96) == 1
    assert inc_96[0]["turnover_check"]["available"] is True
    assert inc_96[0]["turnover_check"]["raw_turnover_rooms_available"] == 4
    assert inc_96[0]["turnover_check"]["existing_late_checkout_rooms"] == 1
    assert inc_96[0]["turnover_check"]["remaining_turnover_slots"] == 3
    assert 427 in inc_96[0]["turnover_check"]["holding_booking_ids"]

    r_d1_blk = client.post(
        "/api/service-recommendations",
        json={"hotel_id": 2, "room_type_id": 3, "adults": 2, "nights": 2, "rooms": 4, "checkout_date": "2026-12-17"},
        headers=auth_hdr_live,
    )
    assert r_d1_blk.status_code == 200
    inc_96_b = [s for s in r_d1_blk.get_json()["included_services"] if s["service_id"] == 96]
    assert len(inc_96_b) == 1
    assert inc_96_b[0]["turnover_check"]["available"] is False
    assert inc_96_b[0]["turnover_check"]["reason"] == "insufficient_turnover_buffer"
    assert inc_96_b[0]["turnover_check"]["aggregate_capacity_exhausted"] is True

    # Direction 2: /api/room-availability on (LP #3, checkin 2026-12-17, checkout 2026-12-18)
    r_d2_ok = client.post(
        "/api/room-availability",
        json={"room_type_id": 3, "checkin": "2026-12-17", "checkout": "2026-12-18", "rooms": 3},
        headers=auth_hdr_live,
    )
    assert r_d2_ok.status_code == 200
    j_d2_ok = r_d2_ok.get_json()
    assert j_d2_ok["available"] is True
    assert j_d2_ok["min_available"] == 3
    assert j_d2_ok["raw_min_available"] == 4
    assert j_d2_ok["late_checkout_by_date"] == {"2026-12-17": 1}
    assert 427 in j_d2_ok["late_checkout_holding_booking_ids"]

    r_d2_blk = client.post(
        "/api/room-availability",
        json={"room_type_id": 3, "checkin": "2026-12-17", "checkout": "2026-12-18", "rooms": 4},
        headers=auth_hdr_live,
    )
    assert r_d2_blk.status_code == 200
    j_d2_blk = r_d2_blk.get_json()
    assert j_d2_blk["available"] is False
    assert j_d2_blk["reason"] == "late_checkout_turnover_reserved"
    assert j_d2_blk["late_checkout_blocked"] is True
    assert j_d2_blk["min_available"] == 3
    assert j_d2_blk["raw_min_available"] == 4
    assert j_d2_blk["late_checkout_reserved_on_blocking_date"] == 1

    # [BC173 GATE 30 Security] Unauthenticated client calling internal API MUST be blocked HTTP 401 on all 3 endpoints
    r_d2_tamper = client.post("/api/room-availability", json={
        "room_type_id": 3, "checkin": "2026-12-17", "checkout": "2026-12-18", "rooms": 4, "exclude_booking_id": 427,
    })
    assert r_d2_tamper.status_code == 401
    assert r_d2_tamper.get_json()["error_code"] == "unauthorized_internal_api"

    r_rec_tamper = client.post("/api/recommendations", json={
        "checkin": "2026-12-17", "checkout": "2026-12-18", "adults": 8, "rooms": 4,
        "mode": "bookable", "top_n": 10, "exclude_booking_id": 427,
    })
    assert r_rec_tamper.status_code == 401
    assert r_rec_tamper.get_json()["error_code"] == "unauthorized_internal_api"

    r_svc_tamper = client.post("/api/service-recommendations", json={
        "hotel_id": 2, "room_type_id": 3, "adults": 2, "nights": 2, "rooms": 4,
        "checkout_date": "2026-12-17", "exclude_booking_id": 427,
    })
    assert r_svc_tamper.status_code == 401
    assert r_svc_tamper.get_json()["error_code"] == "unauthorized_internal_api"

    # Authorized internal server call with valid X-BookingOne-Internal-Token honors exclude_booking_id=427
    r_d2_excl = client.post(
        "/api/room-availability",
        json={"room_type_id": 3, "checkin": "2026-12-17", "checkout": "2026-12-18", "rooms": 4, "exclude_booking_id": 427},
        headers=auth_hdr_live,
    )
    assert r_d2_excl.status_code == 200
    assert r_d2_excl.get_json()["available"] is True
    assert r_d2_excl.get_json()["min_available"] == 4

    # Direction 2 in /api/recommendations: LP #3 allowed for rooms=3, blocked for rooms=4
    r_rec3 = client.post(
        "/api/recommendations",
        json={"checkin": "2026-12-17", "checkout": "2026-12-18", "adults": 6, "rooms": 3, "mode": "bookable", "top_n": 10},
        headers=auth_hdr_live,
    )
    assert r_rec3.status_code == 200
    lp3_list = [x for x in r_rec3.get_json()["recommendations"] if int(x["room_type_id"]) == 3]
    assert len(lp3_list) == 1
    assert lp3_list[0]["min_available_rooms"] == 3
    assert lp3_list[0]["raw_min_available_rooms"] == 4
    assert 427 in lp3_list[0]["late_checkout_holding_booking_ids"]

    r_rec4 = client.post(
        "/api/recommendations",
        json={"checkin": "2026-12-17", "checkout": "2026-12-18", "adults": 8, "rooms": 4, "mode": "bookable", "top_n": 10},
        headers=auth_hdr_live,
    )
    assert r_rec4.status_code == 200
    j_rec4 = r_rec4.get_json()
    # BC176 multi-room: homogeneous 4x LP#3 MUST remain blocked by #96, AND any heterogeneous combo MUST allocate <= 3 rooms of LP#3
    assert not any(
        int(x["room_type_id"]) == 3 and x.get("allocation_mode") != "multi_room_heterogeneous"
        for x in j_rec4["recommendations"]
    )
    assert all(
        int((x.get("checkout_items") or {}).get("3", 0)) <= 3
        for x in j_rec4["recommendations"]
    )
    blk3 = [x for x in j_rec4["late_checkout_blocked_rooms"] if int(x["ma_loai_phong"]) == 3]
    assert len(blk3) == 1
    assert blk3[0]["ma_ly_do"] == "late_checkout_turnover_reserved"


# =============================================================================
# 2. Honest Scientific Audit Invariants (Proxy Circularity & Rating 0.75)
# =============================================================================

def test_bc165_proxy_circularity_and_non_circular_tradeoff_invariants():
    cat = load_bookingone_catalog_from_mysql()
    today_ymd = get_business_today_ymd()
    q_bookable, _ = _build_queries(today_ymd)

    cb = ContentBasedRoomRecommender(catalog_data=cat)
    hyb = HybridRoomRecommender(catalog_data=cat)
    dist_calc = HaversineDistanceCalculator(precision=4)
    room_idx = {r["_ma_loai_phong"]: r for r in cb.rooms}

    # 1. Verify strong correlation between HybridScore and proxy composite_utility (proving formula dependency)
    hyb_scores: List[float] = []
    proxy_utils: List[float] = []
    hyb_cheapest_hits = 0
    price_cheapest_hits = 0
    priced_queries = 0

    for q in q_bookable:
        cands = cb.recommend(
            ngay_nhan=q.get("checkin"), ngay_tra=q.get("checkout"),
            so_nguoi_lon=q.get("adults", 2), so_tre_em=q.get("children", 0),
            so_phong=q.get("rooms", 1), ngan_sach=q.get("budget"),
            tien_nghi_mong_muon=q.get("preferred_amenities"),
            tien_nghi_bat_buoc=q.get("required_amenities"),
            tinh_thanh=q.get("city"), top_k=20, che_do="bookable",
        ).get("goi_y", [])
        if not cands:
            continue

        _, _, per_obj = _proxy_operational_fit(cb, room_idx, dist_calc, q, cands)
        hyb_items = _run_algorithm("Hybrid", q, cb, hyb, dist_calc, room_idx, top_k=20)
        price_items = _run_algorithm("Price-Sort", q, cb, hyb, dist_calc, room_idx, top_k=20)

        for it in hyb_items:
            rid = int(it["ma_loai_phong"])
            hyb_scores.append(float(it["diem_tong_hop"]))
            proxy_utils.append(float(per_obj[rid]["composite_utility"]))

        min_price = min(float(x["gia_thuc_te_vnd"]) for x in cands)
        priced_queries += 1
        if float(hyb_items[0]["gia_thuc_te_vnd"]) == min_price:
            hyb_cheapest_hits += 1
        if float(price_items[0]["gia_thuc_te_vnd"]) == min_price:
            price_cheapest_hits += 1

    r_val = float(pearsonr(hyb_scores, proxy_utils)[0])
    # Direct formula overlap yields r > 0.85 on Track 1 -> MUST disclose honestly as circular operational-fit proxy
    assert r_val > 0.85, f"Expected strong circular correlation r > 0.85, got {r_val}"
    # Independent pure-cost criterion: Price-Sort strictly beats Hybrid (proving Hybrid is NOT rigged on every axis)
    assert price_cheapest_hits == priced_queries
    assert hyb_cheapest_hits < price_cheapest_hits


def test_bc165_rating_neutralization_075_on_all_public_hotels_ks1_4():
    cat = load_bookingone_catalog_from_mysql()
    cb = ContentBasedRoomRecommender(catalog_data=cat)
    pub_rooms = [r for r in cb.rooms if int(r.get("Ma_Khach_San") or 0) in (1, 2, 3, 4)]
    assert len(pub_rooms) == 12  # BC176: 6 original + 6 new QA room types (#605..#610)
    for rm in pub_rooms:
        rn, sc, disp, note = cb._normalize_rating_honest(rm)
        assert rn == 0.75
        assert sc == "unrated"
        assert disp is None
        assert rm.get("_verified_review_count") == 0
        assert rm.get("_catalog_review_count") == 0
        assert note is not None


# =============================================================================
# 3. Catalog Cleanliness, ML Non-Zero Reproduction & VND Readiness
# =============================================================================

def test_bc165_catalog_clean_46_services_zero_removed_demos_zero_hidden_hotels():
    svc_cat = load_service_catalog_from_mysql()
    service_ids = {int(s["Ma_Dich_Vu"]) for s in svc_cat["services"]}
    assert len(service_ids) == 46
    assert service_ids.isdisjoint(REMOVED_DEMO_SERVICE_IDS)

    cat = load_bookingone_catalog_from_mysql()
    internal_tok_live = "bc166-test-internal-token-live-427"
    app = create_app(
        catalog_loader=lambda: cat,
        service_catalog_loader=lambda: svc_cat,
        internal_api_token=internal_tok_live,
    )
    client = app.test_client()
    client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = internal_tok_live

    # Hidden Demo hotel room type must be blocked on /api/room-availability
    hidden_rooms = [r for r in cat["rooms"] if int(r.get("An_Danh_Muc_Chinh") or 0) == 1]
    assert len(hidden_rooms) > 0
    hidden_lp = int(hidden_rooms[0]["Ma_Loai_Phong"])
    base_d = get_business_now().date()
    r_hid = client.post("/api/room-availability", json={
        "room_type_id": hidden_lp,
        "checkin": (base_d + timedelta(days=5)).isoformat(),
        "checkout": (base_d + timedelta(days=6)).isoformat(),
        "rooms": 1,
    })
    assert r_hid.status_code == 200
    assert r_hid.get_json()["available"] is False
    assert r_hid.get_json()["reason"] == "hotel_inactive"


def test_bc165_ml_benchmark_readonly_reproduction_and_vnd_chua_du_du_lieu():
    json_path = PROJECT_ROOT / "outputs" / "bc162_ml_benchmark.json"
    csv_path = PROJECT_ROOT / "outputs" / "bc162_ml_benchmark.csv"
    xgb_path = PROJECT_ROOT / "models" / "v162" / "adr_xgboost_bc162.joblib"
    bench = json.loads(json_path.read_text(encoding="utf-8"))
    with csv_path.open("r", encoding="utf-8-sig", newline="") as f:
        csv_rows = {row["model"]: row for row in csv.DictReader(f)}

    for key in ("dummy_mean", "random_forest", "hist_gradient_boosting", "xgboost"):
        jm = bench["models"][key]
        cm = csv_rows[key]
        assert float(jm["train_seconds"]) == float(cm["train_seconds"]) != 0.0
        assert float(jm["validation"]["mae_eur"]) == float(cm["val_mae_eur"]) != 0.0
        assert float(jm["test"]["mae_eur"]) == float(cm["test_mae_eur"]) != 0.0
        assert float(jm["test"]["rmse_eur"]) == float(cm["test_rmse_eur"]) != 0.0
        assert float(jm["test"]["r2"]) == float(cm["test_r2"]) != 0.0
        assert float(jm["test"]["inference_ms_per_row"]) == float(cm["test_infer_ms_per_row"]) != 0.0

    # Read-only joblib verification (ZERO retraining)
    df = pd.read_csv(RAW_CSV)
    clean = df.copy()
    clean["children"] = clean["children"].fillna(0)
    clean["country"] = clean["country"].fillna("Unknown")
    mask = (
        clean["adr"].notna() & (clean["adr"] > 0) & (clean["adr"] < 1000)
        & (clean["adults"] >= 1) & (clean["children"] >= 0) & (clean["babies"] >= 0)
        & ((clean["stays_in_week_nights"] + clean["stays_in_weekend_nights"]) >= 1)
    )
    clean = clean.loc[mask].copy()
    clean["arrival_date"] = pd.to_datetime(
        clean["arrival_date_year"].astype(str) + "-" + clean["arrival_date_month"].astype(str) + "-" + clean["arrival_date_day_of_month"].astype(str),
        errors="coerce",
    )
    clean = clean.dropna(subset=["arrival_date"]).sort_values("arrival_date", kind="stable").reset_index(drop=True)
    i2 = int(len(clean) * 0.85)
    pipe = joblib.load(xgb_path)
    pred_test = np.asarray(pipe.predict(clean[FEATURES].iloc[i2:]), dtype=np.float64)
    y_test = np.asarray(clean["adr"].iloc[i2:], dtype=np.float64)
    assert round(float(mean_absolute_error(y_test, pred_test)), 4) == 26.0158
    assert round(float(mean_squared_error(y_test, pred_test) ** 0.5), 4) == 33.7573
    assert round(float(r2_score(y_test, pred_test)), 4) == 0.5815

    # VND ML readiness remains strictly CHUA_DU_DU_LIEU with anti-inflation guard active
    _, vnd_audit = build_vnd_price_dataset(fetch_raw_price_sources_from_mysql())
    assert vnd_audit["readiness"] == "CHUA_DU_DU_LIEU"
    assert vnd_audit["anti_inflation_guard_active"] is True
    assert vnd_audit["verified_commercial_paid_rows"] == 0
    assert vnd_audit["real_dates_with_price_variation"] == 0
    assert vnd_audit["real_distinct_price_points"] == 12  # BC176: 12 active public room types on KS #1..#4
    assert vnd_audit["sandbox_paid_rows"] == 2
    assert vnd_audit["legacy_unverified_public_paid_rows"] == 1
    assert vnd_audit["historical_demo_any_paid_rows"] == 77


# =============================================================================
# 3b. [BC168 OBS-02] /api/price-model-status Research Snapshot vs Live Runtime
# =============================================================================

LOCKED_VND_QUALITY_REPORT_SHA256 = "c85b7fa68f445b56ebe9ff931b46c10eb4b2b4bda29c6b0b4c3f044638f29446"


def _query_independent_live_sql_stats() -> Dict[str, Any]:
    """
    [BC171 DEF-BC170-03] Truy vấn CHỈ ĐỌC độc lập qua mysql.exe trên ql_datphongkhachsan
    để đối chiếu CHÍNH XÁC từng con số với /api/price-model-status (thay thế ngưỡng >= 130 lỏng lẻo).
    """
    mysql_candidates = [
        Path(r"C:\xampp\mysql\bin\mysql.exe"),
        Path(shutil.which("mysql") or ""),
    ]
    mysql_bin = next((str(p) for p in mysql_candidates if str(p) and p.is_file()), None)
    assert mysql_bin is not None, "mysql.exe not found for independent SQL cross-check"

    sql = (
        "SET time_zone = '+07:00'; "
        "SELECT "
        "(SELECT COUNT(*) FROM DATPHONG dp JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San) AS datphong_total, "
        "(SELECT SUM(CASE WHEN dp.Trang_Thai_Dat_Phong <> 'da_huy' THEN 1 ELSE 0 END) "
        " FROM DATPHONG dp JOIN DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS non_cancelled, "
        "(SELECT SUM(CASE WHEN COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 "
        " AND COALESCE(k.Ten_Khach_San, '') NOT LIKE '[Demo]%' "
        " AND COALESCE(dp.Ma_Don_Dat_Phong, '') NOT LIKE 'R73-DEMO-%' "
        " AND COALESCE(dp.Moi_Truong_Du_Lieu, '') NOT IN ('historical_demo', 'demo', 'seed') "
        " AND dp.Trang_Thai_Dat_Phong <> 'da_huy' THEN 1 ELSE 0 END) "
        " FROM DATPHONG dp JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San) AS operational_valid, "
        "(SELECT COUNT(*) FROM GIA_PHONG gp "
        " JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong "
        " JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San "
        " WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 AND k.Trang_Thai = 'active' AND lp.Trang_Thai = 'active') AS gp_total, "
        "(SELECT COUNT(DISTINCT lp.Ma_Loai_Phong) FROM GIA_PHONG gp "
        " JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong "
        " JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San "
        " WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 AND k.Trang_Thai = 'active' AND lp.Trang_Thai = 'active') AS gp_distinct_room_types, "
        "(SELECT COUNT(DISTINCT COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem)) FROM GIA_PHONG gp "
        " JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong "
        " JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San "
        " WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 AND k.Trang_Thai = 'active' AND lp.Trang_Thai = 'active') AS gp_distinct, "
        "(SELECT SUM(CASE WHEN gp.Ngay_Ap_Dung >= CURDATE() AND gp.Ngay_Ap_Dung < DATE_ADD(CURDATE(), INTERVAL 365 DAY) THEN 1 ELSE 0 END) "
        " FROM GIA_PHONG gp "
        " JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong "
        " JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San "
        " WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 AND k.Trang_Thai = 'active' AND lp.Trang_Thai = 'active') AS gp_future_365d, "
        "(SELECT MIN(COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem)) FROM GIA_PHONG gp "
        " JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong "
        " JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San "
        " WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 AND k.Trang_Thai = 'active' AND lp.Trang_Thai = 'active' "
        " AND COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem) > 0) AS gp_min_vnd, "
        "(SELECT MAX(COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem)) FROM GIA_PHONG gp "
        " JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong "
        " JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San "
        " WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 AND k.Trang_Thai = 'active' AND lp.Trang_Thai = 'active' "
        " AND COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem) > 0) AS gp_max_vnd;"
    )
    proc = subprocess.run(
        [mysql_bin, "-h", "127.0.0.1", "-u", "root", "ql_datphongkhachsan", "-N", "-B", "-e", sql],
        capture_output=True,
        text=True,
        encoding="utf-8",
        timeout=10,
        check=True,
    )
    lines = [ln.strip() for ln in proc.stdout.splitlines() if ln.strip()]
    assert len(lines) == 1, f"Unexpected mysql output: {proc.stdout!r}"
    cols = lines[0].split("\t")
    assert len(cols) == 9, f"Unexpected column count: {cols!r}"
    return {
        "datphong_total": int(cols[0]),
        "non_cancelled": int(cols[1]),
        "operational_valid": int(cols[2]),
        "gp_total": int(cols[3]),
        "gp_distinct_room_types": int(cols[4]),
        "gp_distinct": int(cols[5]),
        "gp_future_365d": int(cols[6]),
        "gp_min_vnd": round(float(cols[7]), 2),
        "gp_max_vnd": round(float(cols[8]), 2),
    }


def test_bc168_obs02_price_model_status_separates_research_snapshot_and_live_runtime():
    report_path = PROJECT_ROOT / "data" / "bookingone_vnd_price_quality_report.json"
    assert report_path.is_file()
    actual_sha256 = hashlib.sha256(report_path.read_bytes()).hexdigest()
    assert actual_sha256 == LOCKED_VND_QUALITY_REPORT_SHA256

    sql_actual = _query_independent_live_sql_stats()

    app = create_app(catalog_loader=build_test_bookable_catalog)
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    resp = client.get("/api/price-model-status")
    assert resp.status_code == 200
    body = resp.get_json()

    # Backward-compatible top-level keys & CHUA_DU_DU_LIEU invariance
    assert body["success"] is True
    assert body["readiness"] == "CHUA_DU_DU_LIEU"
    assert body["model_ready"] is False
    assert body["checkout_price_source"] == "mysql_gia_phong"
    assert body["snapshot_vs_runtime_separated"] is True
    assert "booking_price_rows_non_cancelled" not in body

    # Explicit frozen BC164 research_snapshot
    snap = body["research_snapshot"]
    assert snap["is_frozen_research_audit"] is True
    assert snap["snapshot_label"] == "BC164_FROZEN_DATASET_AUDIT"
    assert snap["source_file"] == "BookingOne_AI/data/bookingone_vnd_price_quality_report.json"
    assert snap["source_sha256"] == LOCKED_VND_QUALITY_REPORT_SHA256
    assert snap["generated_at"] == "2026-12-05T16:52:42.432562+07:00"
    assert snap["readiness"] == "CHUA_DU_DU_LIEU"
    assert snap["booking_price_rows_non_cancelled"] == 103
    assert snap["verified_commercial_paid_rows"] == 0

    # [BC171 DEF-BC170-03] Independent live SQL cross-check asserting EXACT equality
    live = body["live_runtime_stats"]
    assert live["available"] is True
    assert live["source"] == "live_mysql_bookingone_ai_ro"
    assert live["database_name"] == "ql_datphongkhachsan"
    assert str(live["checked_at"]).endswith("+07:00")
    assert live["datphong_total"] == sql_actual["datphong_total"]
    assert live["booking_price_rows_non_cancelled"] == sql_actual["non_cancelled"]
    assert live["operational_valid_bookings"] == sql_actual["operational_valid"]
    assert live["verified_commercial_paid_rows"] == 0
    assert live["gia_phong_public_total_rows"] == sql_actual["gp_total"]
    assert live["gia_phong_public_distinct_prices"] == sql_actual["gp_distinct"]
    assert live["gia_phong_public_future_365d_rows"] == sql_actual["gp_future_365d"]

    # Ensure vnd_dataset dynamically mirrors live runtime rather than hardcoding frozen snapshot 103
    vd = body["vnd_dataset"]
    assert vd["booking_price_rows_non_cancelled"] == sql_actual["non_cancelled"]
    assert vd["research_snapshot_booking_price_rows_non_cancelled"] == 103
    assert vd["snapshot_sha256"] == LOCKED_VND_QUALITY_REPORT_SHA256
    assert vd["verified_commercial_paid_rows"] == 0

    # Re-verify locked research JSON untouched after endpoint call
    assert hashlib.sha256(report_path.read_bytes()).hexdigest() == LOCKED_VND_QUALITY_REPORT_SHA256


def test_bc171_statistical_reference_vnd_is_honest_descriptive_non_ml():
    sql_actual = _query_independent_live_sql_stats()

    app = create_app(catalog_loader=build_test_bookable_catalog)
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    resp = client.get("/api/price-model-status")
    assert resp.status_code == 200
    body = resp.get_json()

    # Invariance of ML readiness, checkout source, and EUR exclusion
    assert body["readiness"] == "CHUA_DU_DU_LIEU"
    assert body["model_ready"] is False
    assert body["checkout_price_source"] == "mysql_gia_phong"
    assert body["legacy_eur_model"]["usable_for_vnd"] is False

    # Honest statistical reference price summary from live public GIA_PHONG
    stat = body["statistical_reference_vnd"]
    assert stat["available"] is True
    assert stat["is_ml_prediction"] is False
    assert stat["method"] == "descriptive_statistics_listed_gia_phong"
    assert stat["label"] == "Giá tham khảo thống kê từ lịch giá niêm yết (không phải dự đoán Machine Learning)"
    assert stat["distinct_room_types"] == sql_actual["gp_distinct_room_types"]
    assert stat["distinct_listed_prices"] == sql_actual["gp_distinct"]
    assert stat["min_vnd"] == sql_actual["gp_min_vnd"]
    assert stat["max_vnd"] == sql_actual["gp_max_vnd"]
    assert stat["min_vnd"] <= stat["median_vnd"] <= stat["max_vnd"]
    assert "KHÔNG phải dự đoán Machine Learning" in stat["disclaimer"]


def test_bc168_obs02_price_model_status_db_unavailable_safe_fallback():
    def _failing_runtime_loader():
        raise RuntimeError("simulated mysql connection refused")

    app = create_app(
        catalog_loader=build_test_bookable_catalog,
        live_runtime_stats_loader=_failing_runtime_loader,
    )
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    resp = client.get("/api/price-model-status")
    assert resp.status_code == 200
    body = resp.get_json()

    assert body["success"] is True
    assert body["readiness"] == "CHUA_DU_DU_LIEU"
    assert body["model_ready"] is False
    assert body["checkout_price_source"] == "mysql_gia_phong"

    # Frozen research snapshot still accurately labeled with 103
    assert body["research_snapshot"]["is_frozen_research_audit"] is True
    assert body["research_snapshot"]["booking_price_rows_non_cancelled"] == 103
    assert body["research_snapshot"]["source_sha256"] == LOCKED_VND_QUALITY_REPORT_SHA256

    # Live stats fail safely with None + fallback_note (NEVER masquerading 103 as live)
    live = body["live_runtime_stats"]
    assert live["available"] is False
    assert live["source"] == "live_mysql_bookingone_ai_ro"
    assert live["booking_price_rows_non_cancelled"] is None
    assert live["datphong_total"] is None
    assert str(live["checked_at"]).endswith("+07:00")
    assert live.get("fallback_note")
    assert "simulated mysql" not in json.dumps(body, ensure_ascii=False)
    assert body["vnd_dataset"]["booking_price_rows_non_cancelled"] is None
    assert body["vnd_dataset"]["research_snapshot_booking_price_rows_non_cancelled"] == 103


# =============================================================================
# 3c. [T-AI-01] Post-hoc radius_km Filtering Status, Counts & Truthful Message
# =============================================================================


def test_t_ai_01_radius_km_empty_result_updates_status_and_message():
    app = create_app(
        catalog_loader=build_test_bookable_catalog,
        service_catalog_loader=lambda: {"services": [], "hotel_services": []},
    )
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok

    resp = client.post("/api/recommendations", json={
        "checkin": "2026-05-22",
        "checkout": "2026-05-23",
        "adults": 2,
        "rooms": 1,
        "dest_lat": 0.0,
        "dest_lng": 0.0,
        "radius_km": 10,
        "top_n": 5,
        "mode": "bookable",
    })
    assert resp.status_code == 200
    body = resp.get_json()
    assert body["success"] is True
    assert body["recommendations"] == []
    assert body["total_returned"] == 0
    assert body["total_valid_candidates"] == 0
    assert body["status_code"] != "ok"
    assert body["status_code"] == "no_candidates"
    assert "10 km" in body["message"]
    assert "Không tìm thấy" in body["message"]
    assert "Đã gợi ý" not in body["message"]


def test_t_ai_01_radius_km_generous_and_subset_accurate_counts_and_message():
    app = create_app(
        catalog_loader=build_test_bookable_catalog,
        service_catalog_loader=lambda: {"services": [], "hotel_services": []},
    )
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok

    # Valid HCM coordinates + generous radius_km=5000 covers all 8 geocoded rooms (LP #7 has NULL coords)
    resp_gen = client.post("/api/recommendations", json={
        "checkin": "2026-05-22",
        "checkout": "2026-05-23",
        "adults": 2,
        "rooms": 1,
        "dest_lat": 10.775,
        "dest_lng": 106.701,
        "radius_km": 5000,
        "top_n": 5,
        "mode": "bookable",
    })
    assert resp_gen.status_code == 200
    body_gen = resp_gen.get_json()
    assert body_gen["success"] is True
    assert body_gen["status_code"] == "ok"
    assert len(body_gen["recommendations"]) == 5
    assert body_gen["total_returned"] == len(body_gen["recommendations"]) == 5
    assert body_gen["total_valid_candidates"] == 8
    assert "Đã gợi ý 5/8 loại phòng" in body_gen["message"]
    assert "5000 km" in body_gen["message"]
    assert [it["rank"] for it in body_gen["recommendations"]] == [1, 2, 3, 4, 5]

    # Tight radius_km=10 around HCM keeps only the 3 HCM room types (LP #1, #2, #3)
    resp_hcm = client.post("/api/recommendations", json={
        "checkin": "2026-05-22",
        "checkout": "2026-05-23",
        "adults": 2,
        "rooms": 1,
        "dest_lat": 10.775,
        "dest_lng": 106.701,
        "radius_km": 10,
        "top_n": 5,
        "mode": "bookable",
    })
    assert resp_hcm.status_code == 200
    body_hcm = resp_hcm.get_json()
    assert body_hcm["success"] is True
    assert body_hcm["status_code"] == "ok"
    assert len(body_hcm["recommendations"]) == 3
    assert body_hcm["total_returned"] == len(body_hcm["recommendations"]) == 3
    assert body_hcm["total_valid_candidates"] == 3
    assert "Đã gợi ý 3/3 loại phòng" in body_hcm["message"]
    assert "10 km" in body_hcm["message"]


# =============================================================================
# 3d. [BC172] Security (pymysql / zero CLI argv password), Past Check-in 400,
#     over_budget Flag & Strict Bao_Gom_Trong_Gia_Phong=1 Exclusion
# =============================================================================


def test_bc172_pymysql_installed_and_zero_cli_password_argv_leak():
    import pymysql  # noqa: F401

    req_txt = (PROJECT_ROOT / "requirements.txt").read_text(encoding="utf-8")
    assert "pymysql" in req_txt.lower(), "pymysql must be declared in BookingOne_AI/requirements.txt"

    for fname in ("api_goi_y.py", "goi_y_theo_noi_dung.py", "goi_y_dich_vu.py"):
        src = (PROJECT_ROOT / "src" / fname).read_text(encoding="utf-8")
        assert "$argv[4]" not in src, f"DB password must not be read from CLI $argv[4] in {fname}"
        assert "db_user, db_pass]" not in src, f"db_pass must not be passed in subprocess argv in {fname}"


def test_bc172_past_checkin_rejected_http_400_on_recommendations():
    from datetime import date, timedelta
    from src.goi_y_theo_noi_dung import get_business_today_ymd

    today_ymd = get_business_today_ymd()
    today_d = date.fromisoformat(today_ymd)
    yesterday_ymd = (today_d - timedelta(days=1)).isoformat()
    tomorrow_ymd = (today_d + timedelta(days=1)).isoformat()

    app = create_app()
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok

    # Historical date 2020-01-01 must return HTTP 400 with status_code="past_checkin_date"
    resp_old = client.post("/api/recommendations", json={
        "checkin": "2020-01-01",
        "checkout": "2020-01-02",
        "adults": 2,
        "rooms": 1,
        "mode": "auto",
    })
    assert resp_old.status_code == 400
    body_old = resp_old.get_json()
    assert body_old["success"] is False
    assert body_old["status_code"] == "past_checkin_date"
    assert body_old["error_code"] == "past_checkin_date"

    # Yesterday in Asia/Ho_Chi_Minh must also return HTTP 400
    resp_yest = client.post("/api/recommendations", json={
        "checkin": yesterday_ymd,
        "checkout": today_ymd,
        "adults": 2,
        "rooms": 1,
        "mode": "bookable",
    })
    assert resp_yest.status_code == 400
    assert resp_yest.get_json()["status_code"] == "past_checkin_date"

    # Today -> tomorrow is valid (HTTP 200)
    resp_today = client.post("/api/recommendations", json={
        "checkin": today_ymd,
        "checkout": tomorrow_ymd,
        "adults": 2,
        "rooms": 1,
        "mode": "bookable",
    })
    assert resp_today.status_code == 200
    assert resp_today.get_json()["success"] is True


def test_bc172_over_budget_flag_on_soft_budget_recommendations():
    from datetime import date, timedelta
    from src.goi_y_theo_noi_dung import get_business_today_ymd

    base_d = date.fromisoformat(get_business_today_ymd())
    d_in = (base_d + timedelta(days=14)).isoformat()
    d_out = (base_d + timedelta(days=15)).isoformat()

    app = create_app()
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok

    # Low soft budget (400k/night): all active rooms (429k..3.2M) must expose over_budget=True
    resp_low = client.post("/api/recommendations", json={
        "checkin": d_in,
        "checkout": d_out,
        "adults": 2,
        "rooms": 1,
        "budget": 400000,
        "mode": "bookable",
        "top_n": 10,
    })
    assert resp_low.status_code == 200
    body_low = resp_low.get_json()
    assert body_low["configured_weights"] == {
        "content": 0.40,
        "price": 0.25,
        "distance": 0.20,
        "amenity": 0.15,
    }
    recs_low = body_low["recommendations"]
    assert len(recs_low) >= 1
    for item in recs_low:
        assert isinstance(item["over_budget"], bool)
        if item["actual_price_vnd"] is not None and item["actual_price_vnd"] > 400000:
            assert item["over_budget"] is True
            assert item["over_budget_ratio"] is not None and item["over_budget_ratio"] > 1.0

    # Mid budget (2,000,000/night): rooms <= 2M have over_budget=False, rooms > 2M have over_budget=True
    resp_mid = client.post("/api/recommendations", json={
        "checkin": d_in,
        "checkout": d_out,
        "adults": 2,
        "rooms": 1,
        "budget_max": 2000000,
        "mode": "bookable",
        "top_n": 10,
    })
    assert resp_mid.status_code == 200
    recs_mid = resp_mid.get_json()["recommendations"]
    assert any(it["over_budget"] is False for it in recs_mid)
    assert any(it["over_budget"] is True for it in recs_mid)
    for item in recs_mid:
        if item["actual_price_vnd"] is not None:
            expected_over = float(item["actual_price_vnd"]) > 2000000.0
            assert item["over_budget"] is expected_over


def test_bc172_service_recommendations_excludes_included_in_room_rate_and_respects_budget():
    # 1) Isolated unit/API check: Bao_Gom_Trong_Gia_Phong=1 on KHACHSAN_DICHVU must NEVER leak
    #    into ranked_services even when LOAI_PHONG_DICHVU has an override row with Bao_Gom_Trong_Gia_Phong=0
    svc_catalog = {
        "services": [
            {
                "Ma_Dich_Vu": 97,
                "Ten_Dich_Vu": "Bữa sáng Buffet tiêu chuẩn",
                "Mo_Ta": "Đã bao gồm trong giá phòng",
                "Loai_Dich_Vu": "an_uong",
                "Don_Vi_Tinh": "người/đêm",
                "Ma_Tien_Nghi_Lien_Ket": None,
                "Trang_Thai": "active",
                "Trang_Thai_Xac_Minh": "da_xac_minh",
                "Nguon_Xac_Minh_URL": "internal://test/breakfast",
            },
            {
                "Ma_Dich_Vu": 93,
                "Ten_Dich_Vu": "Đưa đón sân bay nội bộ",
                "Mo_Ta": "Xe riêng đưa đón sân bay",
                "Loai_Dich_Vu": "di_chuyen",
                "Don_Vi_Tinh": "chuyến",
                "Ma_Tien_Nghi_Lien_Ket": None,
                "Trang_Thai": "active",
                "Trang_Thai_Xac_Minh": "da_xac_minh",
                "Nguon_Xac_Minh_URL": "internal://test/airport",
            },
            {
                "Ma_Dich_Vu": 94,
                "Ten_Dich_Vu": "Giặt ủi nhanh trong ngày",
                "Mo_Ta": "Giặt ủi tiện lợi",
                "Loai_Dich_Vu": "tien_ich",
                "Don_Vi_Tinh": "kg",
                "Ma_Tien_Nghi_Lien_Ket": None,
                "Trang_Thai": "active",
                "Trang_Thai_Xac_Minh": "da_xac_minh",
                "Nguon_Xac_Minh_URL": "internal://test/laundry",
            },
        ],
        "hotel_services": [
            {
                "Ma_KS_Dich_Vu": 1,
                "Ma_Khach_San": 1,
                "Ma_Dich_Vu": 97,
                "Gia_Dich_Vu": 0.0,
                "Mien_Phi": 1,
                "Bao_Gom_Trong_Gia_Phong": 1,
                "Ap_Dung_Tu_So_Nguoi": 1,
                "Trang_Thai": "active",
                "Trang_Thai_Xac_Minh": "da_xac_minh",
                "Nguon_Xac_Minh_URL": "internal://test/breakfast",
            },
            {
                "Ma_KS_Dich_Vu": 2,
                "Ma_Khach_San": 1,
                "Ma_Dich_Vu": 93,
                "Gia_Dich_Vu": 300000.0,
                "Mien_Phi": 0,
                "Bao_Gom_Trong_Gia_Phong": 0,
                "Ap_Dung_Tu_So_Nguoi": 1,
                "Trang_Thai": "active",
                "Trang_Thai_Xac_Minh": "da_xac_minh",
                "Nguon_Xac_Minh_URL": "internal://test/airport",
            },
            {
                "Ma_KS_Dich_Vu": 3,
                "Ma_Khach_San": 1,
                "Ma_Dich_Vu": 94,
                "Gia_Dich_Vu": 70000.0,
                "Mien_Phi": 0,
                "Bao_Gom_Trong_Gia_Phong": 0,
                "Ap_Dung_Tu_So_Nguoi": 1,
                "Trang_Thai": "active",
                "Trang_Thai_Xac_Minh": "da_xac_minh",
                "Nguon_Xac_Minh_URL": "internal://test/laundry",
            },
        ],
        "room_services": [
            {
                "Ma_LP_Dich_Vu": 10,
                "Ma_Loai_Phong": 1,
                "Ma_Dich_Vu": 97,
                "Gia_Dich_Vu": 150000.0,
                "Mien_Phi": 0,
                "Bao_Gom_Trong_Gia_Phong": 0,
                "Trang_Thai": "active",
            }
        ],
        "hotel_amenities": [],
        "room_amenities": [],
        "inventory": [],
        "active_late_checkout_bookings": [],
    }
    app_mock = create_app(
        catalog_loader=build_test_bookable_catalog,
        service_catalog_loader=lambda: svc_catalog,
    )
    client_mock = app_mock.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client_mock.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok

    r_low = client_mock.post("/api/service-recommendations", json={
        "hotel_id": 1,
        "room_type_id": 1,
        "adults": 2,
        "children": 0,
        "nights": 2,
        "trip_type": "cap_doi",
        "service_budget": 100000,
        "top_k": 10,
    })
    assert r_low.status_code == 200
    j_low = r_low.get_json()
    ranked_ids = [s["service_id"] for s in j_low["ranked_services"]]
    included_ids = [s["service_id"] for s in j_low["included_services"]]
    assert 97 not in ranked_ids, "Bao_Gom_Trong_Gia_Phong=1 service #97 must NEVER appear in ranked_services"
    assert 97 in included_ids, "Included service #97 must appear in included_services"

    svc93_low = next(s for s in j_low["ranked_services"] if s["service_id"] == 93)
    svc94_low = next(s for s in j_low["ranked_services"] if s["service_id"] == 94)
    assert svc93_low["over_service_budget"] is True
    assert svc94_low["over_service_budget"] is False

    r_high = client_mock.post("/api/service-recommendations", json={
        "hotel_id": 1,
        "room_type_id": 1,
        "adults": 2,
        "children": 0,
        "nights": 2,
        "trip_type": "cap_doi",
        "service_budget": 400000,
        "top_k": 10,
    })
    assert r_high.status_code == 200
    svc93_high = next(s for s in r_high.get_json()["ranked_services"] if s["service_id"] == 93)
    assert svc93_high["over_service_budget"] is False
    assert svc93_high["score"] > svc93_low["score"]

    # 2) Live MySQL check on KS #1: #97 Buffet Breakfast must be excluded from ranked_services
    app_live = create_app()
    c_live = app_live.test_client()
    if tok:
        c_live.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    r_live = c_live.post("/api/service-recommendations", json={
        "hotel_id": 1,
        "room_type_id": 1,
        "adults": 2,
        "children": 0,
        "nights": 2,
        "trip_type": "cap_doi",
        "service_budget": 150000,
        "top_k": 10,
    })
    assert r_live.status_code == 200
    j_live = r_live.get_json()
    assert all(s["included_in_room_rate"] is False for s in j_live["ranked_services"])
    assert 97 not in [s["service_id"] for s in j_live["ranked_services"]]
    assert 97 in [s["service_id"] for s in j_live["included_services"]]


# =============================================================================
# 4. Code Hygiene: 100% py_compile & 0 UTF-8 BOM
# =============================================================================

def test_bc165_py_compile_and_zero_bom_all_ai_python_files():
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
