"""
BC177 AI Engine, Expanded 1,126-Room Compatibility, Governance v2.3 Real-Photo
Forensic Purity, 11 Remaining Estimated Coords Honesty & 6-Region Benchmark Tests.

Strictly READ-ONLY against live MariaDB (`bookingone_ai_ro`) + synthetic NULL-cast
stress fixtures. Never mutates database rows or production files.
"""

from __future__ import annotations

import copy
import csv
import json
import os
import sys
import tempfile
from datetime import date, timedelta
from pathlib import Path
from typing import Any, Dict, Tuple

import pytest

CURRENT_DIR = Path(__file__).resolve().parent
PROJECT_ROOT = CURRENT_DIR.parent
if str(PROJECT_ROOT) not in sys.path:
    sys.path.insert(0, str(PROJECT_ROOT))

from src.api_goi_y import (
    INTERNAL_API_TOKEN_HEADER,
    _resolve_internal_api_token,
    create_app,
)
from src.bo_giai_to_hop_phong import (
    HAVERSINE_DISTANCE_LABEL_VI,
    assign_guests_to_combo,
    build_room_bed_profile,
    compute_room_capacity,
)
from src.goi_y_ket_hop import HybridRoomRecommender
from src.goi_y_theo_noi_dung import (
    ContentBasedRoomRecommender,
    get_business_today_ymd,
    invalidate_bookingone_catalog_cache,
    load_bookingone_catalog_from_mysql,
)
from src.xay_dung_du_lieu_gia_vnd import (
    build_vnd_price_dataset,
    fetch_raw_price_sources_from_mysql,
    validate_consented_partner_price_csv,
)
from tests.mock_bookable_catalog import build_test_bookable_catalog

ALLOWED_REAL_FORENSIC_CLASSES = {
    "REAL_PROPERTY_PHOTO",
    "REAL_ROOM_PHOTO",
    "REAL_GENERIC_ROOM_PHOTO",
    "REAL_GENERIC_HOTEL_PHOTO",
}

FORBIDDEN_FORENSIC_CLASSES = {
    "GENERATED_GRAPHIC",
    "AI_GENERATED_IMAGE",
    "CGI_RENDER",
    "WIREFRAME",
    "WRONG_PROPERTY",
    "WRONG_ROOM_CONFIGURATION",
    "BRAND_MISMATCH",
    "DESTINATION_PHOTO",
}


def _future_dates(offset_days: int = 15, nights: int = 2) -> Tuple[str, str]:
    base_d = date.fromisoformat(get_business_today_ymd())
    return (base_d + timedelta(days=offset_days)).isoformat(), (base_d + timedelta(days=offset_days + nights)).isoformat()


def _make_live_client():
    invalidate_bookingone_catalog_cache()
    cat = load_bookingone_catalog_from_mysql(bypass_cache=True)
    tok = _resolve_internal_api_token()
    app = create_app(
        catalog_loader=lambda: cat,
        service_catalog_loader=lambda: {"services": [], "hotel_services": [], "room_services": []},
    )
    client = app.test_client()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    return cat, app, client, tok


# =============================================================================
# 1. NULL Adult Capacity Safety on 1,126 Rooms & tham_khao Bookable Isolation
# =============================================================================

def test_bc177_01_null_adult_capacity_1126_rooms_never_crash_and_never_leak_bookable():
    cat, _, client, _ = _make_live_client()
    rooms = cat["rooms"]
    assert len(rooms) == 1313  # BC181: 1,263 -> 1,313 room types (+50 verified official)
    null_adult_rooms = [r for r in rooms if r.get("So_Nguoi_Lon_Toi_Da") is None]
    assert len(null_adult_rooms) == 505  # BC178/BC181: 505 NULL max_adults tham_khao rooms
    assert all(str(r.get("Trang_Thai_Mo_Ban") or "").strip().lower() == "tham_khao" for r in null_adult_rooms)

    public_roomed_hotels = {
        int(r["Ma_Khach_San"])
        for r in rooms
        if int(r.get("An_Danh_Muc_Chinh") or 0) == 0
    }
    assert len(public_roomed_hotels) == 261  # BC181: 251 -> 261 public roomed hotels (+10 newly roomed)
    assert len(cat.get("directory_reference_hotels", [])) == 35  # BC181: 45 -> 35 honestly empty directory hotels
    assert len(cat.get("room_beds", [])) == 1577  # BC181: 1,527 -> 1,577 structured bed rows

    # Stress-test NULL / empty / malformed numeric casts across ALL capacity & combo helpers
    bad_room: Dict[str, Any] = {
        "Ma_Loai_Phong": 999901,
        "Ma_Khach_San": 1,
        "Ten_Loai_Phong": "Malformed Null Capacity Room",
        "So_Nguoi_Lon_Toi_Da": None,
        "So_Tre_Em_Toi_Da": "",
        "Tong_Suc_Chua_Toi_Da": "NaN",
        "Dien_Tich_M2": "",
        "Gia_Tham_Khao_VND": "invalid",
        "So_Sao": None,
        "Co_Phong_Thong_Nhau": None,
        "Cho_Phep_Giuong_Phu": "",
        "Cau_Hinh_Giuong_Linh_Hoat": None,
        "KS_Trang_Thai": "active",
        "LP_Trang_Thai": "active",
        "Trang_Thai_Mo_Ban": "tham_khao",
    }
    cap = compute_room_capacity(bad_room)
    assert cap["valid"] is False and cap["max_adults"] is None and cap["eff_total_cap"] == 0
    prof = build_room_bed_profile(bad_room)
    assert isinstance(prof, dict)
    ok_alloc, slots = assign_guests_to_combo(
        adults=2,
        children=0,
        room_slots=[{"room_type_id": 999901, "room_type_name": "NullRoom", "max_adults": None, "eff_max_children": None, "eff_total_cap": None}],
    )
    assert ok_alloc is False and slots == []

    # Inject bad_room AND a tham_khao room with valid capacity into synthetic bookable catalog -> MUST NEVER appear!
    sim_cat = copy.deepcopy(build_test_bookable_catalog())
    sim_cat["rooms"].append(bad_room)
    tham_khao_with_cap = copy.deepcopy(sim_cat["rooms"][0])
    tham_khao_with_cap["Ma_Loai_Phong"] = 999902
    tham_khao_with_cap["Trang_Thai_Mo_Ban"] = "tham_khao"
    sim_cat["rooms"].append(tham_khao_with_cap)
    sim_rec = HybridRoomRecommender(catalog_data=sim_cat)
    sim_res = sim_rec.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-22", so_nguoi_lon=2, so_tre_em=0, so_phong=1, che_do="bookable", top_k=50
    )
    assert sim_res["hop_le"] is True
    sim_ids = {int(x["ma_loai_phong"]) for x in sim_res["goi_y"]}
    assert 999901 not in sim_ids and 999902 not in sim_ids

    # Live /api/room-availability on a tham_khao NULL-adult room MUST report available=False
    sample_null_lp = int(null_adult_rooms[0]["Ma_Loai_Phong"])
    ci, co = _future_dates(15, 2)
    r_av = client.post("/api/room-availability", json={
        "room_type_id": sample_null_lp, "checkin": ci, "checkout": co, "rooms": 1,
    })
    assert r_av.status_code == 200
    j_av = r_av.get_json()
    assert j_av["available"] is False


# =============================================================================
# 2. Zero Reference / tham_khao Rooms Leaking Into Bookable-Only Across 6 Regions
# =============================================================================

@pytest.mark.parametrize(
    "city,expected_bookable_hotels",
    [
        ("TP. Hồ Chí Minh", {1, 2}),
        ("Hà Nội", {3}),
        ("Đà Nẵng", {4}),
        ("Bình Dương", set()),
        ("Vũng Tàu", set()),
        ("Đà Lạt", set()),
    ],
)
def test_bc177_02_zero_reference_or_tham_khao_rooms_leak_into_bookable_across_6_regions(city, expected_bookable_hotels):
    cat, _, client, _ = _make_live_client()
    ci, co = _future_dates(15, 2)
    tham_khao_ids = {
        int(r["Ma_Loai_Phong"])
        for r in cat["rooms"]
        if str(r.get("Trang_Thai_Mo_Ban") or "").strip().lower() == "tham_khao"
    }
    hidden_ids = {
        int(r["Ma_Khach_San"])
        for r in cat["rooms"]
        if int(r.get("An_Danh_Muc_Chinh") or 0) == 1
    }

    r_bk = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "city": city, "bookable_only": True, "top_n": 100,
    })
    assert r_bk.status_code == 200
    j_bk = r_bk.get_json()
    recs = j_bk["recommendations"]
    assert {int(x["hotel_id"]) for x in recs} == expected_bookable_hotels
    assert j_bk["silent_fallback_applied"] is False
    for it in recs:
        assert it["bookable"] is True
        assert int(it["hotel_id"]) not in hidden_ids
        assert int(it["room_type_id"]) not in tham_khao_ids

    # Meanwhile reference mode in the same city cleanly returns advisory results (bookable=False, no checkout price)
    r_ref = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "city": city, "mode": "reference", "include_directory_hotels": True, "top_n": 50,
    })
    assert r_ref.status_code == 200
    ref_recs = r_ref.get_json()["recommendations"]
    assert len(ref_recs) >= 5, f"Expected >= 5 reference options in {city}"
    for it in ref_recs:
        assert it["bookable"] is False
        assert it["booking_channel"] == "reference_consultation_only"
        assert it["actual_price_vnd"] is None
        assert it["estimated_total_vnd"] is None
        assert int(it["hotel_id"]) not in hidden_ids


# =============================================================================
# 3. Zero Drawn / AI / CGI Image Paths or Forensic Classes in AI Output
# =============================================================================

def test_bc177_03_zero_drawn_or_ai_or_cgi_image_paths_in_ai_responses():
    cat, _, client, _ = _make_live_client()
    assert cat.get("has_bc177_image_forensics") is True
    ci, co = _future_dates(15, 2)

    all_checked = 0
    seen_classes = set()

    def _assert_clean_photo(url: Any, cls: Any, ctx: str, allow_unphotographed_ref: bool = False) -> None:
        nonlocal all_checked
        all_checked += 1
        url_s = str(url or "").strip()
        cls_s = str(cls or "").strip()
        if allow_unphotographed_ref and url_s == "" and cls_s == "":
            # BC181: 50 newly inserted official tham_khao rooms without photo table edits (0 AI/CGI/fake photos)
            return
        assert url_s != "", f"Missing image_url for {ctx}"
        for bad_sub in ("illustrative_covers/", "placeholders/", "data:image/svg", "bc176_cov_"):
            assert bad_sub not in url_s.lower(), f"Forbidden graphic URL '{url_s}' on {ctx}"
        assert cls_s not in FORBIDDEN_FORENSIC_CLASSES, f"Forbidden forensic class '{cls_s}' on {ctx}"
        assert cls_s in ALLOWED_REAL_FORENSIC_CLASSES, f"Unexpected forensic class '{cls_s}' on {ctx}"
        seen_classes.add(cls_s)

    # 1. All bookable rooms (single & multi-room)
    for payload in (
        {"checkin": ci, "checkout": co, "adults": 1, "rooms": 1, "bookable_only": True, "top_n": 50},
        {"checkin": ci, "checkout": co, "adults": 4, "rooms": 2, "bookable_only": True, "top_n": 30},
        {"checkin": ci, "checkout": co, "adults": 2, "rooms": 1, "mode": "reference", "include_directory_hotels": True, "top_n": 1000},
    ):
        resp = client.post("/api/recommendations", json=payload)
        assert resp.status_code == 200
        recs = resp.get_json()["recommendations"]
        assert len(recs) >= 10
        is_ref_q = payload.get("mode") == "reference"
        for it in recs:
            _assert_clean_photo(it.get("image_url"), it.get("image_forensic_class"), f"h{it['hotel_id']}_r{it['room_type_id']}", allow_unphotographed_ref=is_ref_q)
            for ar in (it.get("rooms_allocated") or []):
                _assert_clean_photo(ar.get("image_url"), ar.get("image_forensic_class"), f"alloc_r{ar.get('room_type_id')}", allow_unphotographed_ref=is_ref_q)
            for pv in (it.get("reference_rooms_preview") or []):
                _assert_clean_photo(pv.get("image_url"), pv.get("image_forensic_class"), f"prev_r{pv.get('room_type_id')}", allow_unphotographed_ref=is_ref_q)

    assert all_checked >= 600
    assert seen_classes.issubset(ALLOWED_REAL_FORENSIC_CLASSES)
    assert {"REAL_ROOM_PHOTO", "REAL_GENERIC_ROOM_PHOTO", "REAL_PROPERTY_PHOTO", "REAL_GENERIC_HOTEL_PHOTO"}.issubset(seen_classes)


# =============================================================================
# 4. 11 Remaining Estimated Coordinates Honesty (20 -> 11)
# =============================================================================

def test_bc177_04_eleven_remaining_estimated_coords_honesty():
    cat, _, client, _ = _make_live_client()
    est_roomed_hotels = {
        int(r["Ma_Khach_San"])
        for r in cat["rooms"]
        if int(r.get("Toa_Do_Uoc_Luong") or 0) == 1
    }
    est_dir_hotels = {
        int(h["Ma_Khach_San"])
        for h in cat.get("directory_reference_hotels", [])
        if int(h.get("Toa_Do_Uoc_Luong") or 0) == 1
    }
    assert len(est_roomed_hotels) == 2  # BC181: +11 verified exact coords -> 2 remaining estimated (#237, #268)
    assert len(est_dir_hotels) == 0

    ci, co = _future_dates(15, 2)
    # Query nationwide with a destination coordinate -> every one of the 11 estimated hotels MUST emit null distance
    r_all = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "dest_lat": 18.6796, "dest_lng": 105.6813,
        "mode": "reference", "top_n": 1000,
    })
    assert r_all.status_code == 200
    recs = r_all.get_json()["recommendations"]
    seen_est = set()
    for it in recs:
        hid = int(it["hotel_id"])
        if hid in est_roomed_hotels:
            seen_est.add(hid)
            assert it["is_estimated_coordinates"] is True
            assert it["has_verified_coordinates"] is False
            assert it["distance_km"] is None
            assert it["distance_score"] is None
    assert seen_est == est_roomed_hotels

    # Query with strict radius_km -> ZERO of the 11 estimated hotels may pass
    r_rad = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "dest_lat": 18.6796, "dest_lng": 105.6813, "radius_km": 50.0,
        "mode": "reference", "top_n": 500,
    })
    assert r_rad.status_code == 200
    for it in r_rad.get_json()["recommendations"]:
        assert int(it["hotel_id"]) not in est_roomed_hotels
        assert it["is_estimated_coordinates"] is False
        assert it["distance_km"] is not None and float(it["distance_km"]) <= 50.0


# =============================================================================
# 5. 6-Region Landmark Resolution & Expanded Official Catalog Verification
# =============================================================================

@pytest.mark.parametrize(
    "query_text,expected_slug,expected_city,radius_km,min_hotels",
    [
        ("gần Chợ Bến Thành", "cho-ben-thanh", "TP. Hồ Chí Minh", 3.0, 12),
        ("Khách sạn gần Đại Nam", "khu-du-lich-dai-nam", "Bình Dương", 10.0, 12),
        ("gần trung tâm Thủ Dầu Một", "trung-tam-thu-dau-mot-nga-sau-thu-dau-mot", "Bình Dương", 10.0, 12),
        ("gần Bãi Sau Vũng Tàu", "bai-sau-thuy-van", "Vũng Tàu", 5.0, 5),
        ("gần Hồ Hoàn Kiếm", "ho-hoan-kiem", "Hà Nội", 3.0, 12),
        ("gần chợ Đà Lạt", "cho-da-lat", "Đà Lạt", 5.0, 15),
        ("gần Biển Mỹ Khê", "bien-my-khe", "Đà Nẵng", 10.0, 15),
    ],
)
def test_bc177_05_six_region_landmark_resolution_and_expanded_catalog(
    query_text, expected_slug, expected_city, radius_km, min_hotels
):
    _, _, client, _ = _make_live_client()
    ci, co = _future_dates(15, 2)
    resp = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "landmark_query": query_text, "radius_km": radius_km,
        "mode": "reference", "top_n": 60,
    })
    assert resp.status_code == 200
    body = resp.get_json()
    lm = body["landmark_resolved"]
    assert lm is not None
    assert lm["slug"] == expected_slug
    assert lm["city"] == expected_city
    assert lm["distance_method"] == HAVERSINE_DISTANCE_LABEL_VI
    recs = body["recommendations"]
    distinct_hotels = {int(x["hotel_id"]) for x in recs}
    assert len(distinct_hotels) >= min_hotels
    assert any(h > 345 for h in distinct_hotels), f"Expected expanded BC176/BC177 hotels (>345) near {expected_slug}"
    for it in recs:
        assert it["bookable"] is False
        assert it["is_estimated_coordinates"] is False
        assert it["distance_km"] is not None and float(it["distance_km"]) <= radius_km
        if it["image_forensic_class"] is not None:
            assert it["image_forensic_class"] in ALLOWED_REAL_FORENSIC_CLASSES


# =============================================================================
# 6. VNĐ ML Status Strictly CHUA_DU_DU_LIEU & W2-AI-01 Dry-Run CSV Validator
# =============================================================================

def test_bc177_06_vnd_ml_chua_du_du_lieu_and_w2_ai_01_csv_file_dry_run():
    _, _, client, _ = _make_live_client()
    r_pm = client.get("/api/price-model-status")
    assert r_pm.status_code == 200
    j_pm = r_pm.get_json()
    assert j_pm["readiness"] == "CHUA_DU_DU_LIEU"
    assert j_pm["model_ready"] is False
    assert j_pm["statistical_reference_vnd"]["is_ml_prediction"] is False
    assert j_pm["live_runtime_stats"]["consented_partner_market_rows"] == 0
    assert j_pm["live_runtime_stats"]["verified_commercial_paid_rows"] == 0

    raw = fetch_raw_price_sources_from_mysql()
    _, aud = build_vnd_price_dataset(raw)
    assert aud["readiness"] == "CHUA_DU_DU_LIEU"
    assert aud["is_ml_prediction"] is False
    assert aud["consented_partner_market_rows"] == 0

    # Exercise W2-AI-01 dry-run CSV validator on real disk CSV files (valid + malformed + missing file)
    cols = [
        "Ma_Khach_San", "Ma_Loai_Phong", "Ngay_Ap_Dung", "Mua_Vu",
        "Gia_Niem_Yet_VND", "Gia_Thuc_Te_VND", "Nguon_Du_Lieu", "Ma_Ho_So_Dong_Y",
    ]
    with tempfile.NamedTemporaryFile("w", suffix=".csv", delete=False, encoding="utf-8", newline="") as tf:
        w = csv.DictWriter(tf, fieldnames=cols)
        w.writeheader()
        w.writerow({
            "Ma_Khach_San": 1, "Ma_Loai_Phong": 1, "Ngay_Ap_Dung": "2026-12-20", "Mua_Vu": "le_tet",
            "Gia_Niem_Yet_VND": 950000, "Gia_Thuc_Te_VND": 850000,
            "Nguon_Du_Lieu": "partner_rate_card_consented", "Ma_Ho_So_Dong_Y": "CONSENT-BC177-01",
        })
        w.writerow({
            "Ma_Khach_San": 4, "Ma_Loai_Phong": "", "Ngay_Ap_Dung": "2026-07-15", "Mua_Vu": "cao_diem_he",
            "Gia_Niem_Yet_VND": 1800000, "Gia_Thuc_Te_VND": 1600000,
            "Nguon_Du_Lieu": "production_gia_phong", "Ma_Ho_So_Dong_Y": "CONSENT-BC177-02",
        })
        ok_csv_path = tf.name

    with tempfile.NamedTemporaryFile("w", suffix=".csv", delete=False, encoding="utf-8", newline="") as tf2:
        w2 = csv.DictWriter(tf2, fieldnames=["Ma_Khach_San", "Ngay_Ap_Dung"])
        w2.writeheader()
        w2.writerow({"Ma_Khach_San": 1, "Ngay_Ap_Dung": "2026-12-20"})
        missing_col_csv = tf2.name

    try:
        res_ok = validate_consented_partner_price_csv(ok_csv_path)
        assert res_ok["valid"] is True
        assert res_ok["dry_run"] is True
        assert res_ok["is_ml_prediction"] is False
        assert res_ok["valid_rows"] == 2
        assert res_ok["invalid_rows"] == 0

        res_miss = validate_consented_partner_price_csv(missing_col_csv)
        assert res_miss["valid"] is False
        assert "Ma_Ho_So_Dong_Y" in res_miss["missing_columns"]

        res_not_found = validate_consented_partner_price_csv(ok_csv_path + ".does_not_exist.csv")
        assert res_not_found["valid"] is False
    finally:
        for p in (ok_csv_path, missing_col_csv):
            if os.path.exists(p):
                os.unlink(p)


# =============================================================================
# 7. Honest Benchmark Provenance & Zero External-Human Misrepresentation
# =============================================================================

def test_bc177_07_honest_benchmark_provenance_and_3_bucket_stratification():
    bc177_path = CURRENT_DIR / "bc177_domain_rule_benchmark.json"
    bc176_path = CURRENT_DIR / "bc176_human_relevance_rubric.json"
    assert bc177_path.is_file()
    assert bc176_path.is_file()

    bc177 = json.loads(bc177_path.read_text(encoding="utf-8"))
    assert bc177["benchmark_type"] == "domain_rule_specification_benchmark (agent_authored)"
    assert len(bc177["scenarios"]) == 23
    buckets = bc177["stratification_buckets"]
    assert set(buckets.keys()) == {
        "bucket_1_live_bookable_qa",
        "bucket_2_controlled_fixtures_and_guards",
        "bucket_3_six_region_expanded_catalog",
    }
    all_bucket_ids = (
        buckets["bucket_1_live_bookable_qa"]["scenario_ids"]
        + buckets["bucket_2_controlled_fixtures_and_guards"]["scenario_ids"]
        + buckets["bucket_3_six_region_expanded_catalog"]["scenario_ids"]
    )
    assert len(all_bucket_ids) == 23
    assert len(set(all_bucket_ids)) == 23
    assert set(all_bucket_ids) == {f"S{i:02d}" for i in range(1, 24)}

    bc176 = json.loads(bc176_path.read_text(encoding="utf-8"))
    assert bc176.get("provenance_status") == "CORRECTED_IN_BC177_AGENT_AUTHORED_DOMAIN_RULE_BENCHMARK"
    assert bc176.get("benchmark_type") == "domain_rule_specification_benchmark (agent_authored)"
    assert "NOT by independent external human annotators" in bc176.get("honest_provenance_banner", "")

    # Ensure zero misleading 'con người thực tế' or unnegated 'Independent human-authored' strings remain
    for p in (bc177_path, bc176_path, CURRENT_DIR / "eval_bc177_ai_quality.py", CURRENT_DIR / "eval_bc176_ai_quality.py"):
        txt = p.read_text(encoding="utf-8")
        assert "con người thực tế" not in txt.lower(), f"Misleading phrase in {p.name}"
        assert "Independent human-authored" not in txt, f"Misleading phrase in {p.name}"
        assert "INDEPENDENT human-authored" not in txt, f"Misleading phrase in {p.name}"
