"""
BC175 Section XVI — 13 Comprehensive OTA AI Recommendation & Hard-Filter Test Scenarios (AI-BC175-01..13).

Covers:
- AI-BC175-01: Property type hard filter (Hotel-only, Resort-only, city/category zero-match + relaxation pill)
- AI-BC175-02: Homestay / Biệt thự zero-match & zero hidden Demo leak (An_Danh_Muc_Chinh=1)
- AI-BC175-03: Strict budget hard filter below market floor (0 silent over-budget leaks + min price relaxation)
- AI-BC175-04: Strict budget mid-tier cutoff enforcement
- AI-BC175-05: Family with children & multi-room group capacity hard filter + room-count relaxation pill + rooms<=20 cap
- AI-BC175-06: Bookable-only honesty (zero silent fallback to reference) + sold-out & no-verified-price hard exclusion
- AI-BC175-07: Pre-ranking verified-coordinate radius filter & estimated-centroid (Toa_Do_Uoc_Luong=1) rejection
- AI-BC175-08: Multi-constraint zero-match diagnostics, required amenities hard filter & counterfactual relaxation verify
- AI-BC175-09: Zero technical/developer jargon leak gate across API JSON & PHP SSR HTML (all states)
- AI-BC175-10: Always-visible core inputs + primary CTA outside collapsible drawer + ambiguous guest structure notice + 4:3 card lock
- AI-BC175-11: Explicit opt-in add-on services (0 pre-checked by default, included services separate, zero AI % badges)
- AI-BC175-12: 6-step seamless checkout handoff URLs & criteria edit/relaxation parameter preservation
- AI-BC175-13: Flask outage customer-safe fallback (zero technical error leaks) & full criteria preservation to tim-kiem.php
"""

from __future__ import annotations

import copy
import html as html_lib
import json
import os
import re
import socket
import subprocess
import sys
import threading
from datetime import date, timedelta
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple
from urllib.parse import parse_qs, urlparse

import pytest
from werkzeug.serving import make_server

PROJECT_ROOT = Path(__file__).resolve().parents[1]
REPO_ROOT = PROJECT_ROOT.parent
WEB_ROOT = REPO_ROOT / "booking_khach_san"
if str(PROJECT_ROOT) not in sys.path:
    sys.path.insert(0, str(PROJECT_ROOT))

from src.api_goi_y import (
    INTERNAL_API_TOKEN_HEADER,
    _resolve_internal_api_token,
    create_app,
)
from src.goi_y_theo_noi_dung import (
    DEFAULT_PHP_CLI,
    get_business_today_ymd,
    invalidate_bookingone_catalog_cache,
    load_bookingone_catalog_from_mysql,
)
from tests.mock_bookable_catalog import build_test_bookable_catalog


class _EphemeralWsgiServer:
    """Runs Flask app on an ephemeral localhost port for real PHP->Flask integration tests."""

    def __init__(self, app) -> None:
        self.server = make_server("127.0.0.1", 0, app)
        self.port = self.server.server_port
        self.base_url = f"http://127.0.0.1:{self.port}"
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)

    def __enter__(self) -> "_EphemeralWsgiServer":
        self.thread.start()
        return self

    def __exit__(self, exc_type, exc, tb) -> None:
        self.server.shutdown()
        self.thread.join(timeout=5)


def _get_php_cli() -> str:
    return DEFAULT_PHP_CLI if os.path.exists(DEFAULT_PHP_CLI) else "php"


def _future_dates(offset_days: int = 10, nights: int = 2) -> Tuple[str, str]:
    base_d = date.fromisoformat(get_business_today_ymd())
    d_in = (base_d + timedelta(days=offset_days)).isoformat()
    d_out = (base_d + timedelta(days=offset_days + nights)).isoformat()
    return d_in, d_out


def _make_live_client():
    tok = _resolve_internal_api_token()
    app = create_app()
    client = app.test_client()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    return app, client, tok


def _render_goi_y_php(query_params: Dict[str, Any], flask_url_override: str) -> str:
    """Renders booking_khach_san/goi-y-khach-san.php via PHP CLI pointing to a specific Flask base URL."""
    php_bin = _get_php_cli()
    params_json = json.dumps(query_params, ensure_ascii=False)
    web_root_str = str(WEB_ROOT).replace("\\", "/")
    runner = (
        f"define('FLASK_RECOMMENDATION_API_URL', {json.dumps(flask_url_override)}); "
        f"$_SERVER['REQUEST_METHOD'] = 'GET'; "
        f"$_SERVER['HTTP_HOST'] = 'localhost'; "
        f"$_SERVER['SCRIPT_NAME'] = '/booking_khach_san/goi-y-khach-san.php'; "
        f"$_SERVER['REQUEST_URI'] = '/booking_khach_san/goi-y-khach-san.php'; "
        f"$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; "
        f"$_GET = json_decode($argv[1], true) ?: []; "
        f"chdir({json.dumps(web_root_str)}); "
        f"ob_start(); "
        f"include {json.dumps(web_root_str + '/goi-y-khach-san.php')}; "
        f"echo ob_get_clean();"
    )
    proc = subprocess.run(
        [php_bin, "-r", runner, params_json],
        capture_output=True,
        text=True,
        encoding="utf-8",
        timeout=25,
        check=True,
    )
    return proc.stdout


def _strip_html_visible_text(rendered_html: str) -> str:
    """Extracts visible customer text from rendered HTML (strips <script>, <style>, HTML comments, tags)."""
    s = re.sub(r"<script\b[^>]*>.*?</script>", " ", rendered_html, flags=re.IGNORECASE | re.DOTALL)
    s = re.sub(r"<style\b[^>]*>.*?</style>", " ", s, flags=re.IGNORECASE | re.DOTALL)
    s = re.sub(r"<!--.*?-->", " ", s, flags=re.DOTALL)
    s = re.sub(r"<[^>]+>", " ", s)
    s = html_lib.unescape(s)
    return re.sub(r"\s+", " ", s).strip()


def _find_closed_local_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return int(s.getsockname()[1])


# =============================================================================
# AI-BC175-01: Property Type Hard Filter (Resort-only, Hotel-only, Zero-Match)
# =============================================================================

def test_ai_bc175_01_property_type_hard_filter_hotel_and_resort():
    _, client, _ = _make_live_client()
    ci, co = _future_dates(12, 2)

    # Case A: Đà Nẵng + Resort -> ONLY Danang Beach Resort (2 room types)
    r_resort = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "city": "Đà Nẵng", "property_type": "Resort", "bookable_only": True, "top_n": 10,
    })
    assert r_resort.status_code == 200
    j_res = r_resort.get_json()
    assert j_res["success"] is True
    assert j_res["hard_filter"]["property_type"] is True
    assert j_res["hard_filter"]["property_type_value"] == "Resort"
    assert j_res["hard_filter"]["applied_before_ranking"] is True
    assert len(j_res["recommendations"]) == 3  # BC176: KS#4 Resort has LP#5, #6, #610
    assert all(it["property_type"] == "Resort" and int(it["hotel_id"]) == 4 for it in j_res["recommendations"])

    # Case B: Nationwide Hotel-only -> MUST NEVER rank Danang Beach Resort (KS#4)
    r_hotel = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "loai_hinh": "Khách sạn", "bookable_only": True, "top_n": 10,
    })
    assert r_hotel.status_code == 200
    j_hot = r_hotel.get_json()
    assert len(j_hot["recommendations"]) >= 3
    assert all(it["property_type"] == "Khách sạn" for it in j_hot["recommendations"])
    assert all(int(it["hotel_id"]) != 4 for it in j_hot["recommendations"])

    # Case C: TP. Hồ Chí Minh + Resort -> 0 matches + diagnostics + relaxation pill to Khách sạn (3 rooms)
    r_mismatch = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "city": "TP. Hồ Chí Minh", "property_type": "Resort", "bookable_only": True, "top_n": 10,
    })
    assert r_mismatch.status_code == 200
    j_mis = r_mismatch.get_json()
    assert j_mis["recommendations"] == []
    assert j_mis["total_valid_candidates"] == 0
    assert j_mis["silent_fallback_applied"] is False
    diag = j_mis["zero_match_diagnostics"]
    assert diag is not None
    assert any(fc["filter"] == "property_type" for fc in diag["failed_constraints"])
    relax = diag["relaxation_suggestions"]
    assert any(
        "Khách sạn" in opt["label"] and int(opt["preview_match_count"]) == 6
        and opt["adjust_params"].get("property_type") == "Khách sạn"
        for opt in relax
    )


# =============================================================================
# AI-BC175-02: Homestay / Biệt thự Zero-Match & Zero Hidden Demo Leak
# =============================================================================

def test_ai_bc175_02_homestay_and_villa_zero_match_and_zero_hidden_demo_leak():
    _, client, _ = _make_live_client()
    ci, co = _future_dates(12, 2)

    # Homestay (0 public, 7 hidden Demo KS #5..#50) -> MUST return 0 and NEVER leak demos
    r_hs = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "property_type": "Homestay", "bookable_only": True, "top_n": 10,
    })
    assert r_hs.status_code == 200
    j_hs = r_hs.get_json()
    assert j_hs["recommendations"] == []
    assert j_hs["total_valid_candidates"] == 0
    diag_hs = j_hs["zero_match_diagnostics"]
    assert any(fc["filter"] == "property_type" for fc in diag_hs["failed_constraints"])
    assert any(opt["id"] == "clear_property_type" and opt["preview_match_count"] >= 4 for opt in diag_hs["relaxation_suggestions"])
    # BC177: Public reference Homestay (#431 Sala Ho Tram) now has 5 verified official tham_khao rooms (0 bookable, 0 hidden demos!)
    ref_hs_opt = next((opt for opt in diag_hs["relaxation_suggestions"] if opt["id"] == "include_reference_consultation"), None)
    assert ref_hs_opt is not None and int(ref_hs_opt["preview_match_count"]) == 5
    r_hs_ref = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "property_type": "Homestay", "mode": "reference", "top_n": 20,
    })
    assert r_hs_ref.status_code == 200
    hs_ref_items = r_hs_ref.get_json()["recommendations"]
    assert len(hs_ref_items) == 5
    assert all(int(x["hotel_id"]) == 431 and x["bookable"] is False for x in hs_ref_items)

    # Biệt thự / Villa alias -> 0 bookable, offers BOTH all bookable AND 1 public reference Villa (#182)
    r_villa = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "property_type": "Villa", "bookable_only": True, "top_n": 10,
    })
    assert r_villa.status_code == 200
    j_v = r_villa.get_json()
    assert j_v["requested_property_type"] == "Biệt thự"
    assert j_v["recommendations"] == []
    diag_v = j_v["zero_match_diagnostics"]
    assert any(opt["id"] == "clear_property_type" for opt in diag_v["relaxation_suggestions"])
    assert any(
        opt["id"] == "include_reference_consultation"
        and "Biệt thự" in opt["label"]
        and int(opt["preview_match_count"]) >= 1
        for opt in diag_v["relaxation_suggestions"]
    )


# =============================================================================
# AI-BC175-03: Strict Budget Hard Filter Below Market Floor
# =============================================================================

def test_ai_bc175_03_strict_budget_below_market_floor_zero_silent_leaks():
    _, client, _ = _make_live_client()
    ci, co = _future_dates(12, 1)

    resp = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "city": "TP. Hồ Chí Minh", "budget": 300000, "strict_budget": True, "mode": "bookable", "top_n": 10,
    })
    assert resp.status_code == 200
    body = resp.get_json()
    assert body["recommendations"] == []
    assert body["total_valid_candidates"] == 0
    assert body["hard_filter"]["strict_budget"] is True
    diag = body["zero_match_diagnostics"]
    budget_fc = next((fc for fc in diag["failed_constraints"] if fc["filter"] == "budget"), None)
    assert budget_fc is not None
    assert budget_fc["eliminated_count"] == 6  # BC176: 6 HCM rooms fitting 2A (#1,#2,#3,#606,#607,#608)
    assert float(budget_fc["min_available_price_vnd"]) == pytest.approx(429030.0, rel=1e-2)
    relax = diag["relaxation_suggestions"]
    assert any(
        opt["id"] == "relax_budget_min"
        and int(opt["adjust_params"]["budget"]) == 500000
        and int(opt["preview_match_count"]) == 1
        for opt in relax
    )
    assert any(
        opt["id"] == "clear_budget" and int(opt["preview_match_count"]) == 6
        for opt in relax
    )


# =============================================================================
# AI-BC175-04: Strict Budget Mid-Tier Cutoff Enforcement
# =============================================================================

def test_ai_bc175_04_strict_budget_mid_tier_cutoff_enforcement():
    _, client, _ = _make_live_client()
    ci, co = _future_dates(12, 1)

    resp = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "city": "TP. Hồ Chí Minh", "budget": 1100000, "strict_budget": True, "mode": "bookable", "top_n": 10,
    })
    assert resp.status_code == 200
    body = resp.get_json()
    recs = body["recommendations"]
    room_ids = sorted(int(it["room_type_id"]) for it in recs)
    assert room_ids == [1, 2], f"Expected only LP#1 & LP#2 <= 1.1M, got {room_ids}"
    assert all(float(it["actual_price_vnd"]) <= 1100000.0 and it["over_budget"] is False for it in recs)


# =============================================================================
# AI-BC175-05: Family w/ Children, Multi-Room Group & Room-Count Relaxation
# =============================================================================

def test_ai_bc175_05_family_children_multi_room_capacity_and_room_count_relaxation():
    _, client, _ = _make_live_client()
    ci, co = _future_dates(12, 2)

    # Family w/ 2 adults + 1 child (1 room) -> succeeds with rooms allowing >=1 child
    r_fam = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "children": 1, "rooms": 1,
        "city": "TP. Hồ Chí Minh", "bookable_only": True, "top_n": 10,
    })
    assert r_fam.status_code == 200
    assert len(r_fam.get_json()["recommendations"]) == 6  # BC176: 6 HCM rooms allowing >=1 child
    assert all(int(it["max_children"]) >= 1 for it in r_fam.get_json()["recommendations"])

    # Multi-room Case A: 5 adults, 2 children, 2 rooms -> BC176 includes homogeneous (#3, #607, #608) & heterogeneous combos
    r_2rm = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 5, "children": 2, "rooms": 2,
        "city": "TP. Hồ Chí Minh", "mode": "bookable", "top_n": 10,
    })
    assert r_2rm.status_code == 200
    recs_2 = r_2rm.get_json()["recommendations"]
    assert len(recs_2) >= 1
    assert any(int(it["room_type_id"]) == 3 for it in recs_2)
    assert all(
        int(it["total_max_adults"]) >= 5
        and int(it["total_max_children"]) >= 2
        and int(it["total_max_capacity"]) >= 7
        for it in recs_2
    )

    # Multi-room Case B: 5 adults, 2 children, 1 room -> 0 matches + relaxation pill to 2 rooms
    r_1rm = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 5, "children": 2, "rooms": 1,
        "city": "TP. Hồ Chí Minh", "mode": "bookable", "top_n": 10,
    })
    assert r_1rm.status_code == 200
    b_1rm = r_1rm.get_json()
    assert b_1rm["recommendations"] == []
    diag = b_1rm["zero_match_diagnostics"]
    assert any(fc["filter"] == "capacity" for fc in diag["failed_constraints"])
    assert any(
        opt["adjust_params"].get("rooms") == 2 and int(opt["preview_match_count"]) >= 1
        for opt in diag["relaxation_suggestions"]
    )

    # Room cap > 20 -> HTTP 400 invalid_rooms
    r_cap = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 25, "mode": "bookable",
    })
    assert r_cap.status_code == 400
    assert r_cap.get_json()["error_code"] == "invalid_rooms"


# =============================================================================
# AI-BC175-06: Bookable-Only Honesty, Sold-Out & No-Verified-Price Rejection
# =============================================================================

def test_ai_bc175_06_bookable_only_honesty_sold_out_and_no_verified_price():
    _, client, _ = _make_live_client()
    ci, co = _future_dates(12, 2)

    # Part A (Live MySQL Nha Trang): 0 online-bookable -> MUST NOT silently fall back to reference!
    r_nt = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "city": "Nha Trang", "bookable_only": True, "top_n": 10,
    })
    assert r_nt.status_code == 200
    j_nt = r_nt.get_json()
    assert j_nt["recommendations"] == []
    assert j_nt["silent_fallback_applied"] is False
    diag_nt = j_nt["zero_match_diagnostics"]
    assert any(fc["filter"] == "bookable_only" for fc in diag_nt["failed_constraints"])
    ref_opt = next((o for o in diag_nt["relaxation_suggestions"] if o["id"] == "include_reference_consultation"), None)
    assert ref_opt is not None
    assert "Nha Trang" in ref_opt["label"]
    # BC180 WP2 (`AUD-180-05`): Nha Trang has 20 verified `tham_khao` 2A rooms (16 unverified `cho_xac_minh` rooms excluded)
    assert int(ref_opt["preview_match_count"]) >= 20

    # Part B (Sold-out + No-verified-price fixture): strictly rejected before ranking
    cat = copy.deepcopy(build_test_bookable_catalog())
    # Keep only HCM rooms (LP#1, LP#2, LP#3): make LP#1 sold-out, LP#2 stop-sell, LP#3 no verified price
    cat["rooms"] = [r for r in cat["rooms"] if int(r["Ma_Loai_Phong"]) in (1, 2, 3)]
    for inv in cat["inventory"]:
        if int(inv["Ma_Loai_Phong"]) == 1 and inv["Ngay_Luu_Tru"] == "2026-05-22":
            inv["So_Phong_Con_Trong"] = 0
        if int(inv["Ma_Loai_Phong"]) == 2 and inv["Ngay_Luu_Tru"] == "2026-05-22":
            inv["Dung_Ban"] = 1
    cat["room_prices"] = [p for p in cat["room_prices"] if int(p["Ma_Loai_Phong"]) != 3]
    for r in cat["rooms"]:
        if int(r["Ma_Loai_Phong"]) == 3:
            r["Gia_Hien_Tai"] = None

    app_fix = create_app(
        catalog_loader=lambda: cat,
        service_catalog_loader=lambda: {"services": [], "hotel_services": []},
        internal_api_token="bc175-test-tok",
    )
    c_fix = app_fix.test_client()
    r_zero = c_fix.post(
        "/api/recommendations",
        json={"checkin": "2026-05-22", "checkout": "2026-05-23", "adults": 2, "rooms": 1, "bookable_only": True},
        headers={INTERNAL_API_TOKEN_HEADER: "bc175-test-tok"},
    )
    assert r_zero.status_code == 200
    j_z = r_zero.get_json()
    assert j_z["recommendations"] == []
    fc_keys = {fc["filter"] for fc in j_z["zero_match_diagnostics"]["failed_constraints"]}
    assert "inventory" in fc_keys
    assert "price_missing" in fc_keys


# =============================================================================
# AI-BC175-07: Pre-Ranking Verified-Coordinate Radius & Estimated-Centroid Rejection
# =============================================================================

def test_ai_bc175_07_pre_ranking_verified_radius_and_estimated_coord_exclusion():
    invalidate_bookingone_catalog_cache()
    cat = load_bookingone_catalog_from_mysql(bypass_cache=True)
    tok = _resolve_internal_api_token()
    app = create_app(catalog_loader=lambda: cat, service_catalog_loader=lambda: {"services": [], "hotel_services": []})
    client = app.test_client()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    ci, co = _future_dates(12, 1)

    # Case A: Pin at KS#1 (10.775659, 106.701424) with radius_km=1.0 -> ONLY KS#1 (<=1km), excludes KS#2 (~2.1km)
    r_rad = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "dest_lat": 10.775659, "dest_lng": 106.701424, "radius_km": 1.0,
        "mode": "bookable", "top_n": 10,
    })
    assert r_rad.status_code == 200
    j_rad = r_rad.get_json()
    assert j_rad["hard_filter"]["radius_applied_before_ranking"] is True
    assert j_rad["hard_filter"]["radius_km"] == 1.0
    assert len(j_rad["recommendations"]) == 4  # BC176: KS#1 has 4 rooms fitting 2A (#1,#2,#606,#607)
    assert all(int(it["hotel_id"]) == 1 and float(it["distance_km"]) <= 1.0 for it in j_rad["recommendations"])

    # Case B: Pin placed directly on an estimated-centroid hotel (Toa_Do_Uoc_Luong=1) with radius_km=5.0 -> MUST exclude all 21 estimated hotels!
    est_rooms = [r for r in cat["rooms"] if int(r.get("Toa_Do_Uoc_Luong") or 0) == 1 and r.get("Vi_Do") and r.get("Kinh_Do")]
    assert len(est_rooms) >= 1
    est_hotel_ids = {int(r["Ma_Khach_San"]) for r in est_rooms}
    sample_est = est_rooms[0]
    r_est = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "city": sample_est["Ten_Tinh_Thanh"],
        "dest_lat": float(sample_est["Vi_Do"]), "dest_lng": float(sample_est["Kinh_Do"]),
        "radius_km": 5.0, "mode": "reference", "top_n": 20,
    })
    assert r_est.status_code == 200
    j_est = r_est.get_json()
    returned_hids = {int(it["hotel_id"]) for it in j_est["recommendations"]}
    assert returned_hids.isdisjoint(est_hotel_ids), "Estimated-centroid hotels MUST NEVER pass strict radius_km!"
    if not j_est["recommendations"]:
        diag_est = j_est["zero_match_diagnostics"]
        assert any(fc["filter"] == "radius" for fc in diag_est["failed_constraints"])
        assert any(opt["id"] == "clear_radius" for opt in diag_est["relaxation_suggestions"])


# =============================================================================
# AI-BC175-08: Multi-Constraint Diagnostics, Required Amenities & Counterfactual Verify
# =============================================================================

def test_ai_bc175_08_multi_constraint_zero_match_and_required_amenities_relaxation():
    _, client, _ = _make_live_client()
    ci, co = _future_dates(12, 2)

    # Multi-constraint zero-match: Đà Nẵng + Resort + strict budget 1M + required Hồ bơi
    r0 = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "city": "Đà Nẵng", "property_type": "Resort", "budget": 1000000, "strict_budget": True,
        "required_amenities": ["Hồ bơi"], "bookable_only": True, "top_n": 10,
    })
    assert r0.status_code == 200
    j0 = r0.get_json()
    assert j0["recommendations"] == []
    diag = j0["zero_match_diagnostics"]
    budget_fc = next((fc for fc in diag["failed_constraints"] if fc["filter"] == "budget"), None)
    assert budget_fc is not None
    assert budget_fc["eliminated_count"] == 3  # BC176: KS#4 Resort has 3 rooms (#5,#6,#610)
    assert float(budget_fc["min_available_price_vnd"]) == pytest.approx(1600000.0, rel=1e-2)

    step_opt = next((o for o in diag["relaxation_suggestions"] if o["id"] == "relax_budget_min"), None)
    assert step_opt is not None
    assert int(step_opt["adjust_params"]["budget"]) == 1700000
    assert int(step_opt["preview_match_count"]) == 1

    # Applying the exact suggested relaxation MUST yield >= 1 real Resort match!
    r1 = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "city": "Đà Nẵng", "property_type": "Resort",
        "budget": step_opt["adjust_params"]["budget"], "strict_budget": True,
        "required_amenities": ["Hồ bơi"], "bookable_only": True, "top_n": 10,
    })
    assert r1.status_code == 200
    j1 = r1.get_json()
    assert len(j1["recommendations"]) == 1
    assert int(j1["recommendations"][0]["room_type_id"]) == 5
    assert j1["recommendations"][0]["property_type"] == "Resort"
    assert float(j1["recommendations"][0]["actual_price_vnd"]) <= 1700000.0


# =============================================================================
# AI-BC175-09: Zero Technical/Developer Jargon Leak Gate (API + PHP SSR)
# =============================================================================

def test_ai_bc175_09_zero_technical_jargon_leak_api_and_php_ssr():
    app, client, _ = _make_live_client()
    ci, co = _future_dates(12, 2)

    # 1. /api/price-model-status: statistical_reference_vnd.disclaimer must NOT expose bookingone_ai_ro or GIA_PHONG
    r_pm = client.get("/api/price-model-status")
    assert r_pm.status_code == 200
    pm_body = r_pm.get_json()
    assert pm_body["model_ready"] is False
    assert pm_body["checkout_price_source"] == "mysql_gia_phong"
    stat = pm_body["statistical_reference_vnd"]
    assert stat["is_ml_prediction"] is False
    assert "bookingone_ai_ro" not in stat["disclaimer"]
    assert "GIA_PHONG" not in stat["disclaimer"]
    assert "mô hình EUR" not in stat["disclaimer"]

    # 2. /api/recommendations public reasons & service reasons must have 0 debug jargon or repeated Giá thực tế
    r_rec = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "bookable_only": True, "top_n": 6,
    })
    assert r_rec.status_code == 200
    recs = r_rec.get_json()["recommendations"]
    assert len(recs) >= 4
    api_forbidden = (
        "Điểm Hybrid", "Hybrid Score", "Content=", "Price=", "Amenity=", "Distance=",
        "Haversine", "R=6371", "Toa_Do_Uoc_Luong", "bookingone_ai_ro", "GIA_PHONG",
        "PHONG_TON", "#96", "tồn thô", "Giá thực tế",
    )
    for it in recs:
        blob = " ".join([str(it.get("reason") or "")] + [str(x) for x in (it.get("public_reasons") or [])])
        for bad in api_forbidden:
            assert bad not in blob, f"Forbidden token '{bad}' leaked in item reason: {blob}"
        for sv in (it.get("recommended_services") or []):
            s_reason = str(sv.get("reason") or "")
            assert "Giá thực tế" not in s_reason, f"Repeated 'Giá thực tế' in service reason: {s_reason}"

    # 3. PHP SSR HTML gate across populated AND zero-match states
    dom_forbidden = (
        "Hybrid Score", "Cosine", "Haversine", "Flask", "MySQL", "MariaDB",
        "PHONG_TON", "GIA_PHONG", "bookingone_ai_ro", "CHUA_DU_DU_LIEU",
        "is_ml_prediction", "model_ready", "Top-N", "Content:", "Price:",
        "Amenity:", "Distance:", "Mã KS #", "Mã loại phòng #", "Toa_Do_Uoc_Luong",
        "#96", "thực thi SQL", "AI Service Recommender", "Giá thực tế", "Median",
    )
    with _EphemeralWsgiServer(app) as srv:
        html_pop = _render_goi_y_php({"checkin": ci, "checkout": co, "adults": "2", "rooms": "1"}, srv.base_url)
        vis_pop = _strip_html_visible_text(html_pop)
        assert "Saigon Central Hotel" in vis_pop
        for bad in dom_forbidden:
            assert bad.lower() not in vis_pop.lower(), f"Populated page leaked '{bad}'"
        assert not re.search(r"Phù hợp\s+\d+(?:[.,]\d+)?%", vis_pop), "Uncalibrated match % leaked!"
        assert not re.search(r"AI\s+(?:phù hợp|gợi ý)\s+\d+(?:[.,]\d+)?%", vis_pop), "Uncalibrated service % leaked!"

        html_zero = _render_goi_y_php({
            "checkin": ci, "checkout": co, "adults": "2", "rooms": "1",
            "city": "TP. Hồ Chí Minh", "loai_hinh": "Resort", "bookable_only": "1",
        }, srv.base_url)
        vis_zero = _strip_html_visible_text(html_zero)
        assert "aiZeroMatchDiagnostics" in html_zero
        assert "aiRelaxationPills" in html_zero
        for bad in dom_forbidden:
            assert bad.lower() not in vis_zero.lower(), f"Zero-match page leaked '{bad}'"


# =============================================================================
# AI-BC175-10: Always-Visible Core Inputs, Primary CTA, Ambiguous Guests & 4:3 Media
# =============================================================================

def test_ai_bc175_10_always_visible_core_inputs_cta_and_ambiguous_guests():
    app, _, _ = _make_live_client()
    ci, co = _future_dates(12, 2)
    with _EphemeralWsgiServer(app) as srv:
        html_out = _render_goi_y_php({
            "trip_description": "Gia đình 4 người đi Đà Nẵng 2 đêm thích hồ bơi",
            "checkin": ci,
            "checkout": co,
        }, srv.base_url)

    # Extract collapsible <details id="aiAdvancedDrawer">...</details> and verify core controls are OUTSIDE it
    m_det = re.search(r'<details[^>]*id="aiAdvancedDrawer"[^>]*>.*?</details>', html_out, flags=re.DOTALL)
    assert m_det is not None
    outside_drawer = html_out[:m_det.start()] + html_out[m_det.end():]
    for ctrl_id in ("ai_city", "ai_checkin", "ai_checkout", "ai_adults", "ai_children", "ai_rooms", "aiSubmitBtn"):
        assert f'id="{ctrl_id}"' in outside_drawer, f"Core control #{ctrl_id} MUST be outside collapsible <details>!"
    assert 'id="aiGuestConfirmBanner"' in html_out, "Ambiguous '4 người' must render guest confirmation notice!"
    # Also verify locked 4:3 card media container when results render
    with _EphemeralWsgiServer(app) as srv:
        html_cards = _render_goi_y_php({"checkin": ci, "checkout": co, "adults": "2", "rooms": "1"}, srv.base_url)
    assert 'class="bo-ai-card__media"' in html_cards


# =============================================================================
# AI-BC175-11: Explicit Opt-In Services (0 Pre-Checked) & Separate Included Services
# =============================================================================

def test_ai_bc175_11_explicit_opt_in_services_zero_prechecked():
    app, _, _ = _make_live_client()
    ci, co = _future_dates(12, 2)
    with _EphemeralWsgiServer(app) as srv:
        for svc_budget in ("0", "500000"):
            html_out = _render_goi_y_php({
                "checkin": ci, "checkout": co, "adults": "2", "rooms": "1",
                "city": "TP. Hồ Chí Minh", "service_budget": svc_budget,
            }, srv.base_url)
            cb_tags = re.findall(r'<input[^>]*class="ai-card-svc-cb"[^>]*>', html_out)
            assert len(cb_tags) >= 1, f"Expected optional add-on service checkboxes for KS#1 (budget={svc_budget})"
            for tag in cb_tags:
                assert "checked" not in tag.lower(), f"Paid/optional service checkbox MUST NOT be pre-checked: {tag}"
            # Initial checkout CTA href MUST NOT contain ai_svc[] or ai_svc_confirmed before user clicks
            cta_hrefs = re.findall(r'href="([^"]*dat-phong\.php[^"]*)"', html_out)
            assert len(cta_hrefs) >= 1
            for href in cta_hrefs:
                assert "ai_svc" not in href, f"Initial checkout CTA must not pre-attach ai_svc: {href}"
            # Included services box must NOT contain any checkbox input
            inc_blocks = re.findall(r'<div[^>]*ai-included-services-box[^>]*>.*?</div>\s*<!--', html_out, flags=re.DOTALL)
            for blk in inc_blocks:
                assert 'type="checkbox"' not in blk


# =============================================================================
# AI-BC175-12: 6-Step Seamless Checkout Handoff & Criteria Edit Preservation
# =============================================================================

def test_ai_bc175_12_six_step_checkout_handoff_and_criteria_edit():
    app, _, _ = _make_live_client()
    ci, co = _future_dates(12, 2)
    with _EphemeralWsgiServer(app) as srv:
        html_out = _render_goi_y_php({
            "checkin": ci, "checkout": co, "adults": "2", "children": "1", "rooms": "1",
            "city": "TP. Hồ Chí Minh", "trip_type": "gia_dinh", "service_budget": "400000",
            "dest_lat": "10.775659", "dest_lng": "106.701424", "dest_place": "Quận 1", "dest_source": "map_pin",
        }, srv.base_url)

    m_book = re.search(r'href="([^"]*dat-phong\.php\?[^"]*)"[^>]*class="[^"]*ai-card-book-link', html_out)
    assert m_book is not None, "Expected dat-phong.php checkout CTA link"
    qs = parse_qs(urlparse(html_lib.unescape(m_book.group(1))).query)
    assert qs.get("checkin") == [ci]
    assert qs.get("checkout") == [co]
    assert qs.get("adults") == ["2"]
    assert qs.get("children") == ["1"]
    assert qs.get("rooms") == ["1"]
    assert qs.get("trip_type") == ["gia_dinh"]
    assert qs.get("service_budget") == ["400000"]
    assert qs.get("dest_lat") == ["10.775659"]
    assert qs.get("dest_lng") == ["106.701424"]

    # Criteria edit strip must expose 1-click removal links preserving dates/guests/rooms
    assert "bo-ai-active-bar" in html_out
    m_clear_city = re.search(r'href="([^"]*goi-y-khach-san\.php\?[^"]*)"[^>]*aria-label="Bỏ lọc tỉnh thành"', html_out)
    assert m_clear_city is not None
    qs_cc = parse_qs(urlparse(html_lib.unescape(m_clear_city.group(1))).query)
    assert "city" not in qs_cc
    assert qs_cc.get("checkin") == [ci]
    assert qs_cc.get("adults") == ["2"]
    assert qs_cc.get("children") == ["1"]


# =============================================================================
# AI-BC175-13: Flask Outage Customer-Safe Fallback & Full Criteria Preservation
# =============================================================================

def test_ai_bc175_13_flask_outage_customer_safe_fallback_and_full_criteria_preservation():
    closed_port = _find_closed_local_port()
    dead_url = f"http://127.0.0.1:{closed_port}"
    ci, co = _future_dates(12, 2)

    html_out = _render_goi_y_php({
        "checkin": ci, "checkout": co, "adults": "2", "children": "1", "rooms": "1",
        "city": "Đà Nẵng", "loai_hinh": "Resort", "budget": "2000000",
        "dest_lat": "16.059400", "dest_lng": "108.246200", "dest_place": "Biển Mỹ Khê",
        "dest_source": "map_pin", "radius_km": "5",
    }, dead_url)

    assert 'id="aiApiErrorAlert"' in html_out
    vis = _strip_html_visible_text(html_out)
    for forbidden in ("Flask", "MariaDB", "MySQL", "HTTP 0", "flask_connection_failed", "127.0.0.1", "cURL"):
        assert forbidden.lower() not in vis.lower(), f"Outage fallback leaked '{forbidden}' in visible text!"

    m_fb = re.search(r'href="([^"]*tim-kiem\.php\?[^"]*)"[^>]*id="aiFallbackSearchCta"', html_out)
    assert m_fb is not None, "Expected #aiFallbackSearchCta link to tim-kiem.php"
    qs = parse_qs(urlparse(html_lib.unescape(m_fb.group(1))).query)
    assert qs.get("keyword") == ["Đà Nẵng"]
    assert qs.get("loai_hinh") == ["Resort"]
    assert qs.get("max_price") == ["2000000"]
    assert qs.get("checkin") == [ci]
    assert qs.get("checkout") == [co]
    assert qs.get("adults") == ["2"]
    assert qs.get("children") == ["1"]
    assert qs.get("rooms") == ["1"]
    assert qs.get("dest_lat") == ["16.0594"] or qs.get("dest_lat") == ["16.059400"]
    assert qs.get("radius_km") == ["5"]
