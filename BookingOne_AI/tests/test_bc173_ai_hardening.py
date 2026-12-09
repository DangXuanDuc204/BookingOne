"""
BC173 Stage 2B AI Backend Hardening, Internal Auth (GATE 30), Cold-Cache Singleflight,
Cache Invalidation, Stale-While-Revalidate & Estimated Coordinate Honesty Pytest Suite.
"""

from __future__ import annotations

import copy
import py_compile
import sys
import threading
import time
from concurrent.futures import ThreadPoolExecutor
from datetime import timedelta
from pathlib import Path
from typing import Any, Dict

import pytest

PROJECT_ROOT = Path(__file__).resolve().parents[1]
if str(PROJECT_ROOT) not in sys.path:
    sys.path.insert(0, str(PROJECT_ROOT))

import src.goi_y_dich_vu as svc_mod
import src.goi_y_theo_noi_dung as cb_mod
from src.api_goi_y import (
    INTERNAL_API_TOKEN_HEADER,
    _resolve_internal_api_token,
    create_app,
)
from src.goi_y_ket_hop import HybridRoomRecommender
from src.goi_y_theo_noi_dung import (
    get_business_now,
    invalidate_bookingone_catalog_cache,
    load_bookingone_catalog_from_mysql,
)
from tests.mock_bookable_catalog import build_test_bookable_catalog


# =============================================================================
# 1. GATE 30 Internal Auth: 401 on Data/AI/Invalidate & Lightweight /api/health
# =============================================================================

def test_bc173_internal_token_loads_from_config_secrets():
    tok = _resolve_internal_api_token()
    assert isinstance(tok, str) and len(tok) == 64
    assert all(c in "0123456789abcdefABCDEF" for c in tok)


def test_bc173_unauthorized_401_across_all_data_and_invalidation_routes():
    test_tok = "bc173-test-secret-token-64hex-00001111222233334444555566667777"
    app = create_app(
        catalog_loader=build_test_bookable_catalog,
        service_catalog_loader=lambda: {"services": [], "hotel_services": [], "room_services": [], "hotel_amenities": [], "room_amenities": []},
        internal_api_token=test_tok,
    )
    client = app.test_client()

    routes_to_check = [
        ("POST", "/api/recommendations", {"checkin": "2026-12-20", "checkout": "2026-12-21", "adults": 2}),
        ("POST", "/api/service-recommendations", {"hotel_id": 1, "adults": 2, "nights": 1}),
        ("POST", "/api/room-availability", {"room_type_id": 1, "checkin": "2026-12-20", "checkout": "2026-12-21", "rooms": 1}),
        ("GET", "/api/price-model-status", None),
        ("POST", "/api/cache/invalidate", {"scope": "all"}),
        ("POST", "/api/internal/cache/invalidate", {"scope": "all"}),
    ]

    for method, path, payload in routes_to_check:
        # Missing token -> 401
        if method == "GET":
            r_miss = client.get(path)
            r_bad = client.get(path, headers={INTERNAL_API_TOKEN_HEADER: "wrong-token"})
        else:
            r_miss = client.post(path, json=payload)
            r_bad = client.post(path, json=payload, headers={INTERNAL_API_TOKEN_HEADER: "wrong-token"})

        assert r_miss.status_code == 401, f"{method} {path} without token must return 401"
        assert r_miss.get_json()["error_code"] == "unauthorized_internal_api"
        assert r_bad.status_code == 401, f"{method} {path} with wrong token must return 401"
        assert r_bad.get_json()["error_code"] == "unauthorized_internal_api"
        # Verify security headers are set even on 401 responses
        assert r_miss.headers.get("X-Content-Type-Options") == "nosniff"
        assert r_miss.headers.get("Cache-Control") == "no-store"

    # Unauthenticated /api/health -> 200 lightweight payload with ZERO DB counts/names/PII
    r_h_unauth = client.get("/api/health")
    assert r_h_unauth.status_code == 200
    j_unauth = r_h_unauth.get_json()
    assert j_unauth["status"] == "healthy"
    assert j_unauth["service"] == "BookingOne Hybrid Recommendation API"
    assert j_unauth["version"] == "bc173"
    assert j_unauth["authenticated"] is False
    for forbidden_key in ("database_name", "total_room_types", "total_amenities", "api_port", "mysql_now"):
        assert forbidden_key not in j_unauth, f"Unauthenticated /api/health leaked {forbidden_key}"

    # Authenticated /api/health -> 200 full operational stats
    r_h_auth = client.get("/api/health", headers={INTERNAL_API_TOKEN_HEADER: test_tok})
    assert r_h_auth.status_code == 200
    j_auth = r_h_auth.get_json()
    assert j_auth["status"] == "healthy"
    assert j_auth["authenticated"] is True
    assert j_auth["database"] == "connected"
    assert "total_room_types" in j_auth
    assert "total_amenities" in j_auth


# =============================================================================
# 2. Cache Invalidation Endpoint & /api/room-availability Live Freshness
# =============================================================================

def test_bc173_cache_invalidate_endpoint_and_fail_closed_behavior(monkeypatch):
    test_tok = "bc173-cache-inv-tok-1234567890"
    app = create_app(
        catalog_loader=build_test_bookable_catalog,
        service_catalog_loader=lambda: {"services": [], "hotel_services": []},
        internal_api_token=test_tok,
    )
    client = app.test_client()

    # Populate module caches artificially to verify endpoint flushes them
    with cb_mod._CATALOG_CACHE_LOCK:
        cb_mod._CATALOG_CACHE[("dummy", "dummy", "dummy")] = (time.monotonic(), {"rooms": []})
    with svc_mod._SERVICE_CATALOG_CACHE_LOCK:
        svc_mod._SERVICE_CATALOG_CACHE[("dummy", "dummy", "dummy")] = (time.monotonic(), {"services": []})

    r_ok = client.post(
        "/api/cache/invalidate",
        json={"scope": "all"},
        headers={INTERNAL_API_TOKEN_HEADER: test_tok},
    )
    assert r_ok.status_code == 200
    j_ok = r_ok.get_json()
    assert j_ok["success"] is True
    assert set(j_ok["invalidated"]) == {"catalog", "service"}
    assert j_ok["checkout_price_source"] == "mysql_gia_phong"

    with cb_mod._CATALOG_CACHE_LOCK:
        assert ("dummy", "dummy", "dummy") not in cb_mod._CATALOG_CACHE
    with svc_mod._SERVICE_CATALOG_CACHE_LOCK:
        assert ("dummy", "dummy", "dummy") not in svc_mod._SERVICE_CATALOG_CACHE

    # Fail-closed even when internal_api_token is empty
    app_no_tok = create_app(catalog_loader=build_test_bookable_catalog, internal_api_token="")
    r_fc = app_no_tok.test_client().post("/api/cache/invalidate", json={"scope": "all"})
    assert r_fc.status_code == 401


def test_bc173_room_availability_defaults_to_live_freshness_mode():
    test_tok = "bc173-avail-tok-1234567890"
    app = create_app(
        catalog_loader=build_test_bookable_catalog,
        internal_api_token=test_tok,
    )
    client = app.test_client()
    r = client.post(
        "/api/room-availability",
        json={"room_type_id": 1, "checkin": "2026-05-22", "checkout": "2026-05-23", "rooms": 1},
        headers={INTERNAL_API_TOKEN_HEADER: test_tok},
    )
    assert r.status_code == 200
    j = r.get_json()
    assert j["cache_mode"] == "live_mysql_bypass_cache"
    assert "MariaDB" in j["checkout_freshness_note"]


# =============================================================================
# 3. Cold-Cache Singleflight Coalescing & Stale-While-Revalidate (SWR)
# =============================================================================

def test_bc173_cold_cache_singleflight_coalesces_16_concurrent_requests(monkeypatch):
    """
    Simulates 16 concurrent cold requests (and 16 concurrent bypass_cache=True bursts)
    against a slow 120ms MySQL loader. Singleflight MUST execute ONLY 1 DB query per burst
    instead of 16 parallel queries (fixing the 4,007ms cold-cache thundering herd).
    """
    call_counter = {"count": 0}
    counter_lock = threading.Lock()

    def _slow_fetch(db_host, db_name, db_user, db_pass):
        time.sleep(0.12)
        with counter_lock:
            call_counter["count"] += 1
            n = call_counter["count"]
        return {"source_type": "mock", "fetch_seq": n, "rooms": [], "amenities": []}

    monkeypatch.setattr(cb_mod, "_fetch_bookingone_catalog_from_mysql", _slow_fetch)
    monkeypatch.setenv("BOOKINGONE_AI_CATALOG_TTL_SEC", "20")
    monkeypatch.setenv("BOOKINGONE_AI_CATALOG_SWR_SEC", "60")
    invalidate_bookingone_catalog_cache()

    # Burst 1: 16 concurrent cold misses (bypass_cache=False)
    t0 = time.monotonic()
    with ThreadPoolExecutor(max_workers=16) as pool:
        results = list(pool.map(lambda _: load_bookingone_catalog_from_mysql(bypass_cache=False), range(16)))
    elapsed_cold = time.monotonic() - t0
    assert call_counter["count"] == 1, f"Expected 1 singleflight DB fetch, got {call_counter['count']}"
    assert all(r["fetch_seq"] == 1 for r in results)
    assert elapsed_cold < 0.8

    # Burst 2: 16 concurrent bypass_cache=True calls MUST ALSO coalesce into 1 singleflight DB fetch
    with ThreadPoolExecutor(max_workers=16) as pool:
        results_bypass = list(pool.map(lambda _: load_bookingone_catalog_from_mysql(bypass_cache=True), range(16)))
    assert call_counter["count"] == 2, f"Expected 2 total fetches (1 per burst), got {call_counter['count']}"
    assert all(r["fetch_seq"] == 2 for r in results_bypass)

    # SWR test: force cached entry age past TTL (20s) but inside SWR grace (+60s)
    cache_key = cb_mod._resolve_db_config()[:3]
    with cb_mod._CATALOG_CACHE_LOCK:
        old_data = cb_mod._CATALOG_CACHE[cache_key][1]
        cb_mod._CATALOG_CACHE[cache_key] = (time.monotonic() - 25.0, old_data)

    t_swr = time.monotonic()
    swr_res = load_bookingone_catalog_from_mysql(bypass_cache=False)
    swr_ms = (time.monotonic() - t_swr) * 1000.0
    assert swr_res["fetch_seq"] == 2
    assert swr_ms < 50.0, f"SWR hit should serve immediately (<50ms), took {swr_ms:.1f}ms"

    # Wait briefly for background SWR refresh thread to finish and verify fetch_seq updated to 3
    time.sleep(0.25)
    warm_after_swr = load_bookingone_catalog_from_mysql(bypass_cache=False)
    assert warm_after_swr["fetch_seq"] == 3
    invalidate_bookingone_catalog_cache()


# =============================================================================
# 4. Priority 6 Estimated Coordinates Honesty (`Toa_Do_Uoc_Luong = 1`)
# =============================================================================

def test_bc173_estimated_coordinates_never_emit_0km_or_pass_radius_filter():
    cat = copy.deepcopy(build_test_bookable_catalog())
    # Mark LP #1 / KS #1 as province-centroid estimated coordinate right on the search pin (10.775659, 106.701424)
    for r in cat["rooms"]:
        if int(r["Ma_Khach_San"]) == 1:
            r["Vi_Do"] = 10.775659
            r["Kinh_Do"] = 106.701424
            r["Toa_Do_Uoc_Luong"] = 1
            r["Muc_Do_Chinh_Xac_Toa_Do"] = "tinh_thanh"
        else:
            r["Toa_Do_Uoc_Luong"] = 0
            r["Muc_Do_Chinh_Xac_Toa_Do"] = "quan_huyen"

    # Unit check on HybridRoomRecommender
    hyb = HybridRoomRecommender(catalog_data=cat)
    res = hyb.recommend(
        ngay_nhan="2026-05-22",
        ngay_tra="2026-05-23",
        so_nguoi_lon=2,
        so_phong=1,
        vi_do_diem_den=10.775659,
        kinh_do_diem_den=106.701424,
        top_k=10,
        che_do="bookable",
    )
    assert res["hop_le"] is True
    ks1_items = [it for it in res["goi_y"] if int(it["ma_khach_san"]) == 1]
    assert len(ks1_items) >= 1
    for it in ks1_items:
        assert it["khoang_cach_km"] is None, "Toa_Do_Uoc_Luong=1 MUST NEVER emit 0.0 km!"
        assert it["diem_thanh_phan"]["distance_score"] is None
        assert it["co_toa_do_xac_minh"] is False
        assert it["toa_do_uoc_luong"] is True
        assert it["muc_do_chinh_xac_toa_do"] == "tinh_thanh"
        assert it["trong_so_ap_dung"]["distance"] == 0.0
        assert abs(sum(it["trong_so_ap_dung"].values()) - 1.0) < 1e-4

    # API check with radius_km=10: estimated KS #1 MUST NOT appear as exact-pin proximity match!
    test_tok = "bc173-geo-honesty-tok"
    app = create_app(
        catalog_loader=lambda: cat,
        service_catalog_loader=lambda: {"services": [], "hotel_services": []},
        internal_api_token=test_tok,
    )
    client = app.test_client()
    resp_rad = client.post(
        "/api/recommendations",
        json={
            "checkin": "2026-05-22",
            "checkout": "2026-05-23",
            "adults": 2,
            "rooms": 1,
            "dest_lat": 10.775659,
            "dest_lng": 106.701424,
            "radius_km": 10,
            "top_n": 10,
            "mode": "bookable",
        },
        headers={INTERNAL_API_TOKEN_HEADER: test_tok},
    )
    assert resp_rad.status_code == 200
    rec_hotel_ids = [int(it["hotel_id"]) for it in resp_rad.get_json()["recommendations"]]
    assert 1 not in rec_hotel_ids, "Estimated province-centroid hotel MUST be excluded from strict radius_km filter!"


def test_bc173_live_mysql_54_centroid_hotels_have_null_distance_and_unverified_coords():
    """Live read-only verification after BC174 OSM upgrade: 21 remaining estimated + 33 OSM-verified hotels."""
    invalidate_bookingone_catalog_cache()
    cat = load_bookingone_catalog_from_mysql(bypass_cache=True)
    assert cat.get("has_khachsan_geo_accuracy") is True
    flagged_hotels = {
        int(r["Ma_Khach_San"])
        for r in cat["rooms"]
        if int(r.get("Toa_Do_Uoc_Luong") or 0) == 1
    }
    osm_verified_hotels = {
        int(r["Ma_Khach_San"])
        for r in cat["rooms"]
        if int(r.get("Toa_Do_Uoc_Luong") or 0) == 0
        and str(r.get("Muc_Do_Chinh_Xac_Toa_Do") or "").strip().lower() == "chinh_xac"
    }
    assert len(flagged_hotels) == 2  # BC181: +11 verified exact coords -> 2 remaining estimated (#237, #268)
    assert len({h for h in osm_verified_hotels if h <= 345}) == 52  # BC181: 41 + 11 verified exact OSM hotels = 52
    assert len(osm_verified_hotels) == 184  # BC181: 163 + 11 verified coords + 10 newly roomed exact OSM hotels = 184
    assert flagged_hotels.isdisjoint(osm_verified_hotels)
    for r in cat["rooms"]:
        if int(r["Ma_Khach_San"]) in osm_verified_hotels:
            assert int(r.get("Toa_Do_Uoc_Luong") or 0) == 0

    tok = _resolve_internal_api_token()
    app = create_app(catalog_loader=lambda: cat, service_catalog_loader=lambda: {"services": [], "hotel_services": []})
    client = app.test_client()
    base_d = get_business_now().date()
    ci = (base_d + timedelta(days=5)).isoformat()
    co = (base_d + timedelta(days=6)).isoformat()

    resp = client.post(
        "/api/recommendations",
        json={
            "checkin": ci,
            "checkout": co,
            "adults": 2,
            "rooms": 1,
            "city": "Điện Biên Phủ",  # BC181: Vinh upgraded to exact coords; #237 in Điện Biên Phủ remains estimated
            "dest_lat": 21.3860,
            "dest_lng": 103.0230,
            "mode": "reference",
            "top_n": 20,
        },
        headers={INTERNAL_API_TOKEN_HEADER: tok},
    )
    assert resp.status_code == 200
    recs = resp.get_json()["recommendations"]
    flagged_recs = [it for it in recs if int(it["hotel_id"]) in flagged_hotels]
    assert len(flagged_recs) >= 1
    for it in flagged_recs:
        assert it["is_estimated_coordinates"] is True
        assert it["has_verified_coordinates"] is False
        assert it["distance_km"] is None
        assert it["distance_score"] is None

    # Verify BC174 OSM-verified hotels emit has_verified_coordinates=True & numeric distance_km
    resp_osm = client.post(
        "/api/recommendations",
        json={
            "checkin": ci,
            "checkout": co,
            "adults": 2,
            "rooms": 1,
            "dest_lat": 21.282202,
            "dest_lng": 106.203075,
            "radius_km": 5,
            "mode": "reference",
            "top_n": 10,
        },
        headers={INTERNAL_API_TOKEN_HEADER: tok},
    )
    assert resp_osm.status_code == 200
    osm_recs = [it for it in resp_osm.get_json()["recommendations"] if int(it["hotel_id"]) in osm_verified_hotels]
    assert len(osm_recs) >= 1
    assert any(int(it["hotel_id"]) == 227 for it in osm_recs)
    for it in osm_recs:
        assert it["has_verified_coordinates"] is True
        assert it["is_estimated_coordinates"] is False
        assert it["distance_km"] is not None and float(it["distance_km"]) <= 5.0

    # Verify all 144 BC177 roomed exact OSM-verified hotels (43 legacy + 101 newly roomed) resolve as verified (co_toa_do_xac_minh=True)
    engine = HybridRoomRecommender(catalog_data=cat)
    res_all = engine.recommend(
        ngay_nhan=ci,
        ngay_tra=co,
        so_nguoi_lon=2,
        so_phong=1,
        vi_do_diem_den=16.0544,
        kinh_do_diem_den=108.2022,
        top_k=len(cat["rooms"]) + len(cat.get("directory_reference_hotels", [])),
        che_do="reference",
        include_directory_hotels=True,
    )
    assert res_all["hop_le"] is True
    verified_emitted = {
        int(it["ma_khach_san"])
        for it in res_all["goi_y"]
        if int(it["ma_khach_san"]) in osm_verified_hotels
        and it["co_toa_do_xac_minh"] is True
        and it["toa_do_uoc_luong"] is False
        and it["khoang_cach_km"] is not None
    }
    assert verified_emitted == osm_verified_hotels


# =============================================================================
# 5. WSGI & Hygiene Verification (py_compile + zero UTF-8 BOM)
# =============================================================================

def test_bc173_wsgi_and_all_python_files_clean_zero_bom():
    files_to_check = [PROJECT_ROOT / "wsgi.py"] + sorted((PROJECT_ROOT / "src").glob("*.py")) + sorted((PROJECT_ROOT / "tests").glob("*.py"))
    for f in files_to_check:
        py_compile.compile(str(f), doraise=True)
        assert not f.read_bytes().startswith(b"\xef\xbb\xbf"), f"UTF-8 BOM found in {f}"
