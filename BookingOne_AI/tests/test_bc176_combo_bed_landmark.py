"""
BC176 Wave 2B Comprehensive Unit & Integration Test Suite (`test_bc176_combo_bed_landmark.py`).

Covers:
1. Multi-bed & flexible Nhom_Cau_Hinh bed parsing from live `loai_giuong_chuan` & `loai_phong_giuong`.
2. CRITICAL Wave 1 Defect AI-03 fix: NULL `So_Tre_Em_Toi_Da` rejection (`2A + 10C -> 0`) & `Tong_Suc_Chua_Toi_Da` enforcement.
3. Defect AI-08 fix: `xay_dung_du_lieu_gia_vnd.py` NULL int cast guard, read-only `LICH_SU_GIA_THI_TRUONG_DOI_TAC` query & dry-run CSV validator.
4. `4A / 1R` strict single-room guard vs `4A / 2R` homogeneous + heterogeneous combos & `rooms_mode='auto'`.
5. `bed_mode='required'` (0% violations) vs `bed_mode='preferred'` (soft boost) + zero-match counterfactual diagnostics.
6. 6-Region verified landmarks (`dia_danh_du_lich`: Đại Nam, Chợ Bến Thành, Bãi Sau, Biển Mỹ Khê, Chợ Đà Lạt, Hồ Hoàn Kiếm) + Haversine honesty.
7. Budget/stock hard constraints, `#96` late-checkout 2-way combo switch, large group `K=7..20` greedy-DP & stale-stock/price drift handling.
8. Honest solver metadata (`Thuật toán tối ưu tổ hợp phòng`, `is_ml_prediction=False`) & zero customer-facing jargon leak.
"""

from __future__ import annotations

import copy
import sys
from datetime import date, timedelta
from pathlib import Path
from typing import Any, Dict, List, Tuple

import pytest

PROJECT_ROOT = Path(__file__).resolve().parents[1]
if str(PROJECT_ROOT) not in sys.path:
    sys.path.insert(0, str(PROJECT_ROOT))

from src.api_goi_y import INTERNAL_API_TOKEN_HEADER, _resolve_internal_api_token, create_app
from src.bo_giai_to_hop_phong import (
    HAVERSINE_DISTANCE_LABEL_VI,
    SOLVER_NAME_VI,
    assign_guests_to_combo,
    build_room_bed_profile,
    compute_room_capacity,
    normalize_bed_tokens,
    resolve_landmark,
    solve_hotel_room_combinations,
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
# 1. Live DB Bed Schema, Multi-Bed & Flexible Nhom_Cau_Hinh Parsing
# =============================================================================

def test_bc176_01_live_catalog_loads_beds_landmarks_and_flexible_groups():
    invalidate_bookingone_catalog_cache()
    cat = load_bookingone_catalog_from_mysql(bypass_cache=True)
    assert cat.get("has_bc176_bed_schema") is True
    assert cat.get("has_bc176_landmarks") is True
    assert len(cat.get("rooms", [])) == 1313  # BC181: 1,263 -> 1,313 room types (+50 verified official)
    assert len(cat.get("bed_types", [])) == 7
    assert len(cat.get("room_beds", [])) >= 1577  # BC181: 1,527 -> 1,577 structured bed rows
    assert len(cat.get("landmarks", [])) == 41
    assert len(cat.get("directory_reference_hotels", [])) == 35  # BC181: 45 -> 35 honestly empty directory hotels (+10 newly roomed)

    cb = ContentBasedRoomRecommender(catalog_data=cat)
    by_lp = {r["_ma_loai_phong"]: r for r in cb.rooms}

    # LP #2: Flexible group (Nhom_Cau_Hinh=1: 1 Double, Nhom_Cau_Hinh=2: 2 Single)
    lp2 = by_lp[2]
    prof2 = lp2["_bed_profile"]
    assert prof2["is_flexible"] is True
    assert len(prof2["option_groups"]) == 2
    assert "double" in prof2["bed_tags"]
    assert "twin" in prof2["bed_tags"]
    assert "hoặc" in prof2["bed_summary_vi"].lower()

    # LP #607: Family Quad (2 double beds, 4A/2C/Total 4)
    lp607 = by_lp[607]
    assert "2 giường đôi" in lp607["_bed_profile"]["bed_summary_vi"].lower()
    assert "family" in lp607["_bed_profile"]["bed_tags"]
    assert lp607["_capacity_info"]["max_adults"] == 4
    assert lp607["_capacity_info"]["eff_total_cap"] == 4

    # LP #608: Executive Family Suite (2 single + 1 king, 4A/2C/Total 5)
    lp608 = by_lp[608]
    assert "king" in lp608["_bed_profile"]["bed_tags"]
    assert "twin" in lp608["_bed_profile"]["bed_tags"]
    assert "family" in lp608["_bed_profile"]["bed_tags"]

    # LP #610: 2BR Beach Family Suite (1 Queen + 1 King + 1 Sofa Bed, 5A/2C/Total 6)
    lp610 = by_lp[610]
    assert {"queen", "king", "sofa_bed", "family", "large_group"}.issubset(set(lp610["_bed_profile"]["bed_tags"]))
    assert lp610["_image_url"] is not None
    assert lp610["_image_role"] == "shared_room_illustration"


# =============================================================================
# 2. CRITICAL Defect AI-03 Fix: NULL max_children Rejection & Total Cap Guard
# =============================================================================

def test_bc176_02_null_max_children_never_treated_as_infinite_and_total_cap_enforced():
    # Live DB reference mode: 2A + 10C in 1 room MUST return 0 (previously matched 62 NULL-child rooms!)
    cat = load_bookingone_catalog_from_mysql()
    rec = HybridRoomRecommender(catalog_data=cat)
    ci, co = _future_dates(15, 2)

    res_ref = rec.recommend(
        ngay_nhan=ci, ngay_tra=co, so_nguoi_lon=2, so_tre_em=10, so_phong=1,
        che_do="reference", top_k=500,
    )
    assert res_ref["hop_le"] is True
    assert res_ref["goi_y"] == [], "NULL So_Tre_Em_Toi_Da MUST NEVER allow 2A+10C in 1 room!"

    res_bk = rec.recommend(
        ngay_nhan=ci, ngay_tra=co, so_nguoi_lon=2, so_tre_em=10, so_phong=1,
        che_do="bookable", top_k=500,
    )
    assert res_bk["hop_le"] is True
    assert res_bk["goi_y"] == []

    # Unit check: compute_room_capacity treats NULL So_Tre_Em_Toi_Da safely as 0
    cap_null = compute_room_capacity({"So_Nguoi_Lon_Toi_Da": 2, "So_Tre_Em_Toi_Da": None, "Tong_Suc_Chua_Toi_Da": None})
    assert cap_null["valid"] is True
    assert cap_null["eff_max_children"] == 0
    assert cap_null["eff_total_cap"] == 2

    # Tong_Suc_Chua_Toi_Da strict cap: LP #606 (3A, 1C, Tong=3) rejects 3A+1C (4 > 3), allows 3A+0C
    res_3a1c = rec.recommend(
        ngay_nhan=ci, ngay_tra=co, so_nguoi_lon=3, so_tre_em=1, so_phong=1,
        tinh_thanh="TP. Hồ Chí Minh", che_do="bookable", top_k=20,
    )
    lp_ids_3a1c = {int(x["ma_loai_phong"]) for x in res_3a1c["goi_y"]}
    assert 606 not in lp_ids_3a1c, "LP #606 Tong_Suc_Chua_Toi_Da=3 must NOT accept 3A+1C=4!"
    assert {3, 607, 608}.issubset(lp_ids_3a1c)


# =============================================================================
# 3. Defect AI-08 Fix: VND Dataset NULL Guard, Market Table & Dry-Run Validator
# =============================================================================

def test_bc176_03_vnd_price_builder_null_safe_market_table_and_csv_validator():
    raw = fetch_raw_price_sources_from_mysql()
    assert "consented_partner_market_prices" in raw
    assert len(raw["consented_partner_market_prices"]) == 0

    # Inject synthetic NULL fields into a copy of raw rows -> MUST NOT crash with TypeError!
    null_sim = copy.deepcopy(raw)
    if null_sim["catalog_prices"]:
        bad_row = dict(null_sim["catalog_prices"][0])
        bad_row["Ma_Gia_Phong"] = 999999
        bad_row["So_Tre_Em_Toi_Da"] = None
        bad_row["So_Luong_Phong"] = None
        bad_row["So_Sao"] = None
        null_sim["catalog_prices"].append(bad_row)
    if null_sim["booking_prices"]:
        bad_bk = dict(null_sim["booking_prices"][0])
        bad_bk["Ma_Dat_Phong"] = 999999
        bad_bk["So_Tre_Em_Toi_Da"] = None
        bad_bk["Tong_Phong_Loai"] = None
        bad_bk["So_Tre_Em"] = None
        null_sim["booking_prices"].append(bad_bk)

    df, audit = build_vnd_price_dataset(null_sim)
    assert not df.empty
    assert "loai_giuong" in df.columns
    assert "hang_phong_chuan" in df.columns
    assert audit["readiness"] == "CHUA_DU_DU_LIEU"
    assert audit["is_ml_prediction"] is False
    assert audit["consented_partner_market_rows"] == 0

    # Dry-run consented partner CSV validator
    ok_val = validate_consented_partner_price_csv([
        {
            "Ma_Khach_San": 1,
            "Ma_Loai_Phong": 1,
            "Ngay_Ap_Dung": "2026-12-15",
            "Mua_Vu": "le_tet",
            "Gia_Niem_Yet_VND": 950000,
            "Gia_Thuc_Te_VND": 850000,
            "Nguon_Du_Lieu": "partner_rate_card_consented",
            "Ma_Ho_So_Dong_Y": "CONSENT-2026-001",
        }
    ])
    assert ok_val["valid"] is True and ok_val["dry_run"] is True and ok_val["valid_rows"] == 1

    bad_val = validate_consented_partner_price_csv([
        {
            "Ma_Khach_San": 1,
            "Ma_Loai_Phong": 1,
            "Ngay_Ap_Dung": "2026-13-40",
            "Mua_Vu": "invalid_season",
            "Gia_Niem_Yet_VND": -500,
            "Gia_Thuc_Te_VND": 0,
            "Nguon_Du_Lieu": "scraped_ota",
            "Ma_Ho_So_Dong_Y": "",
        }
    ])
    assert bad_val["valid"] is False and bad_val["invalid_rows"] == 1 and len(bad_val["errors"]) == 1

    # /api/price-model-status exposes consented_partner_market_rows=0 & stays CHUA_DU_DU_LIEU
    _, _, client, _ = _make_live_client()
    r_pm = client.get("/api/price-model-status")
    assert r_pm.status_code == 200
    body = r_pm.get_json()
    assert body["readiness"] == "CHUA_DU_DU_LIEU"
    assert body["model_ready"] is False
    assert body["live_runtime_stats"]["consented_partner_market_rows"] == 0


# =============================================================================
# 4. 4A/1R Guard vs 4A/2R Homogeneous & Heterogeneous Combos + Auto Mode
# =============================================================================

def test_bc176_04_4a_1r_vs_4a_2r_mixed_combos_and_auto_mode():
    _, _, client, _ = _make_live_client()
    ci, co = _future_dates(15, 2)

    # 4A / 1R: ONLY single rooms with max_adults >= 4 (#607, #608, #609, #610)
    r_4a1r = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 4, "children": 0, "rooms": 1,
        "bookable_only": True, "top_n": 20,
    })
    assert r_4a1r.status_code == 200
    j_4a1r = r_4a1r.get_json()
    assert j_4a1r["solver_info"]["name_vi"] == SOLVER_NAME_VI
    assert j_4a1r["solver_info"]["is_ml_prediction"] is False
    recs_4a1r = j_4a1r["recommendations"]
    assert {int(it["room_type_id"]) for it in recs_4a1r} == {607, 608, 609, 610}
    for it in recs_4a1r:
        assert it["allocation_mode"] == "single_room"
        assert int(it["total_max_adults"]) >= 4
        assert int(it["rooms_count"]) == 1
        assert it["bed_summary_vi"] != ""

    # 4A / 2R in TP.HCM: surfaces BOTH homogeneous (2xTwin, 2xDouble) AND heterogeneous (1xTwin + 1xDouble) at Hotel #1
    r_4a2r = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 4, "children": 0, "rooms": 2,
        "city": "TP. Hồ Chí Minh", "bookable_only": True, "top_n": 20,
    })
    assert r_4a2r.status_code == 200
    j_4a2r = r_4a2r.get_json()
    recs_4a2r = j_4a2r["recommendations"]
    assert len(recs_4a2r) >= 2
    alloc_modes = {it["allocation_mode"] for it in recs_4a2r}
    assert "multi_room_homogeneous" in alloc_modes
    assert "multi_room_heterogeneous" in alloc_modes

    for it in recs_4a2r:
        assert it["is_multi_room_combo"] is True
        assert int(it["rooms_count"]) == 2
        assert sum(int(q) for q in it["checkout_items"].values()) == 2
        assert it["checkout_query_string"].startswith(f"dat-phong.php?hotel_id={it['hotel_id']}&items")
        ga = it["guest_allocation"]
        assert ga["adults"] == 4 and ga["children"] == 0
        assert sum(r["adults"] for r in ga["rooms"]) == 4
        assert all(r["adults"] >= 1 for r in ga["rooms"])

    # Auto mode (`rooms_mode='auto'`, `rooms=None`) for 4A in TP.HCM -> includes BOTH single-room Family AND 2-room combos!
    r_auto = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 4, "children": 0, "rooms": None, "rooms_mode": "auto",
        "city": "TP. Hồ Chí Minh", "bookable_only": True, "top_n": 20,
    })
    assert r_auto.status_code == 200
    j_auto = r_auto.get_json()
    assert j_auto["solver_info"]["rooms_mode"] == "auto"
    auto_modes = {it["allocation_mode"] for it in j_auto["recommendations"]}
    assert "single_room" in auto_modes
    assert ("multi_room_homogeneous" in auto_modes or "multi_room_heterogeneous" in auto_modes)


# =============================================================================
# 5. Bed Mode Required vs Preferred & Zero-Match Counterfactual Diagnostics
# =============================================================================

def test_bc176_05_bed_mode_required_vs_preferred_and_zero_match_honesty():
    _, _, client, _ = _make_live_client()
    ci, co = _future_dates(15, 2)

    # Double required (2A/1R): 0 Twin-only leaks (LP #1 excluded)
    r_dbl = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "bed_types": ["double"], "bed_mode": "required", "bookable_only": True, "top_n": 20,
    })
    assert r_dbl.status_code == 200
    dbl_recs = r_dbl.get_json()["recommendations"]
    # BC180 AUD-180-08: strict canonical 'double' separates true double rooms (4 bookable) from king/queen (PHP==Python parity)
    assert len(dbl_recs) >= 4
    assert 1 not in {int(x["room_type_id"]) for x in dbl_recs}
    assert all("double" in x["bed_tags"] for x in dbl_recs)

    # Twin required (2A/1R): 100% items have twin tag (>=2 single beds), 0 Double-only leaks (#4, #5, #607 excluded)
    r_tw = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "bed_types": ["twin"], "bed_mode": "required", "bookable_only": True, "top_n": 20,
    })
    assert r_tw.status_code == 200
    tw_recs = r_tw.get_json()["recommendations"]
    assert len(tw_recs) >= 2
    tw_ids = {int(x["room_type_id"]) for x in tw_recs}
    assert {4, 5, 607}.isdisjoint(tw_ids)
    assert all("twin" in x["bed_tags"] for x in tw_recs)

    # 4A / 2R Twin required: 2x Superior Twin (4 single beds) ranked #1, 0 non-Twin leaks
    r_4tw = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 4, "rooms": 2,
        "bed_types": ["twin"], "bed_mode": "required", "bookable_only": True, "top_n": 10,
    })
    assert r_4tw.status_code == 200
    recs_4tw = r_4tw.get_json()["recommendations"]
    assert len(recs_4tw) >= 1
    assert recs_4tw[0]["checkout_items"] == {"1": 2}
    assert "4 giường đơn" in recs_4tw[0]["bed_summary_vi"].lower()

    # Connecting required (4A/1R, bookable_only=True): 0 silent fallback + counterfactual bed relaxation
    r_conn = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 4, "rooms": 1,
        "bed_types": ["connecting"], "bed_mode": "required", "bookable_only": True, "top_n": 10,
    })
    assert r_conn.status_code == 200
    j_conn = r_conn.get_json()
    assert j_conn["recommendations"] == []
    assert j_conn["silent_fallback_applied"] is False
    diag = j_conn["zero_match_diagnostics"]
    assert any(fc["filter"] == "bed_type" for fc in diag["failed_constraints"])
    assert any(
        o["id"] in ("switch_bed_mode_preferred", "clear_bed_types") and int(o["preview_match_count"]) >= 4
        for o in diag["relaxation_suggestions"]
    )

    # Preferred mode (`bed_mode='preferred'`, `bed_types=['king']`): boosts King without dropping non-King
    r_pref = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "bed_types": ["king"], "bed_mode": "preferred", "bookable_only": True, "top_n": 20,
    })
    assert r_pref.status_code == 200
    pref_recs = r_pref.get_json()["recommendations"]
    assert len(pref_recs) == 11  # Does NOT drop non-King rooms!
    assert "king" in pref_recs[0]["bed_tags"]


# =============================================================================
# 6. 6-Region Landmarks (Đại Nam, Chợ Đà Lạt, Bãi Sau, Mỹ Khê, Hoàn Kiếm, Bến Thành)
# =============================================================================

@pytest.mark.parametrize(
    "query_text,expected_slug,expected_city",
    [
        ("Khách sạn gần Đại Nam", "khu-du-lich-dai-nam", "Bình Dương"),
        ("gan dai nam", "khu-du-lich-dai-nam", "Bình Dương"),
        ("gần Chợ Bến Thành", "cho-ben-thanh", "TP. Hồ Chí Minh"),
        ("gần Bãi Sau Vũng Tàu", "bai-sau-thuy-van", "Vũng Tàu"),
        ("gần Biển Mỹ Khê", "bien-my-khe", "Đà Nẵng"),
        ("gần chợ Đà Lạt", "cho-da-lat", "Đà Lạt"),
        ("gần Hồ Hoàn Kiếm", "ho-hoan-kiem", "Hà Nội"),
    ],
)
def test_bc176_06_six_region_landmarks_resolution_and_haversine_honesty(query_text, expected_slug, expected_city):
    _, _, client, _ = _make_live_client()
    ci, co = _future_dates(15, 2)

    resp = client.post("/api/recommendations", json={
        "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
        "landmark_query": query_text, "radius_km": 10.0, "mode": "reference", "top_n": 10,
    })
    assert resp.status_code == 200
    body = resp.get_json()
    lm = body["landmark_resolved"]
    assert lm is not None, f"Expected landmark resolution for '{query_text}'"
    assert lm["slug"] == expected_slug
    assert lm["city"] == expected_city
    assert lm["distance_method"] == HAVERSINE_DISTANCE_LABEL_VI
    recs = body["recommendations"]
    assert len(recs) >= 1, f"Expected >= 1 verified OSM hotel within 10km of {expected_slug}"
    for it in recs:
        assert it["is_estimated_coordinates"] is False
        assert it["has_verified_coordinates"] is True
        assert it["distance_km"] is not None and float(it["distance_km"]) <= 10.0
        assert it["distance_label"] == HAVERSINE_DISTANCE_LABEL_VI
        # Ensure zero technical jargon in customer-facing reason/public_reasons
        cust_blob = " ".join([str(it.get("reason") or "")] + [str(x) for x in (it.get("public_reasons") or [])])
        assert "Haversine" not in cust_blob
        assert "bookingone_ai_ro" not in cust_blob
        assert "#96" not in cust_blob


# =============================================================================
# 7. #96 Late-Checkout 2-Way Combo Switch, Strict Budget & Stale-Stock Drift
# =============================================================================

def test_bc176_07_late_checkout_96_combo_switch_budget_and_stock_drift():
    # Build controlled fixture where Hotel #1 has LP #1 (Twin, 2A, stock=2) and LP #2 (Double, 2A, stock=2)
    cat = copy.deepcopy(build_test_bookable_catalog())
    cat["rooms"] = [r for r in cat["rooms"] if int(r["Ma_Khach_San"]) == 1]
    for inv in cat["inventory"]:
        if int(inv["Ma_Loai_Phong"]) in (1, 2):
            inv["Tong_So_Phong"] = 2
            inv["So_Phong_Da_Dat"] = 0
            inv["So_Phong_Con_Trong"] = 2
    # Add an active #96 late-checkout booking on 2026-05-22 holding 1 room of LP #1 -> effective stock LP #1 = 1!
    cat["active_late_checkout_bookings"] = [
        {
            "Ma_Loai_Phong": 1,
            "Checkout_Date": "2026-05-22",
            "Ma_Dat_Phong": 77701,
            "Trang_Thai_Dat_Phong": "da_xac_nhan",
            "So_Luong_Phong": 1,
            "Has_Explicit_96": 1,
            "Has_Suite_Included_96": 0,
        }
    ]
    rec = HybridRoomRecommender(catalog_data=cat)
    res = rec.recommend(
        ngay_nhan="2026-05-22", ngay_tra="2026-05-24",
        so_nguoi_lon=4, so_tre_em=0, so_phong=2, che_do="bookable", top_k=10,
    )
    assert res["hop_le"] is True
    combos = res["goi_y"]
    checkout_sets = [c["checkout_items"] for c in combos]
    # 2x LP #1 MUST be excluded because #96 reduced LP #1 effective availability to 1!
    assert {"1": 2} not in checkout_sets
    # Heterogeneous 1x LP #1 + 1x LP #2 MUST be automatically surfaced!
    assert {"1": 1, "2": 1} in checkout_sets

    # BC181 Official FE05 Decision (`per_room_night = MAX CAP PER INDIVIDUAL ROOM PER NIGHT`):
    # budget=900,000/room/night -> 1x429k + 1x1.05M is REJECTED because LP #2 (1.05M) > 900k (never combo average!)
    res_b_strict = rec.recommend(
        ngay_nhan="2026-05-22", ngay_tra="2026-05-24",
        so_nguoi_lon=4, so_tre_em=0, so_phong=2,
        ngan_sach=900000, strict_budget=True, che_do="bookable", top_k=10,
    )
    assert len(res_b_strict["goi_y"]) == 0

    # At budget=1,100,000/room/night -> both LP #1 (429k) and LP #2 (1.05M) <= 1.1M, so {"1": 1, "2": 1} PASSES!
    res_b = rec.recommend(
        ngay_nhan="2026-05-22", ngay_tra="2026-05-24",
        so_nguoi_lon=4, so_tre_em=0, so_phong=2,
        ngan_sach=1100000, strict_budget=True, che_do="bookable", top_k=10,
    )
    assert len(res_b["goi_y"]) >= 1
    assert any(c["checkout_items"] == {"1": 1, "2": 1} for c in res_b["goi_y"])
    assert all(float(c["max_individual_room_night_vnd"]) <= 1100000.0 for c in res_b["goi_y"])

    # Stale-stock / price drift simulation: after recommendation, LP #1 sells out & LP #2 doubles price
    state = {"cat": copy.deepcopy(cat)}
    app = create_app(
        catalog_loader=lambda: state["cat"],
        service_catalog_loader=lambda: {"services": [], "hotel_services": []},
        internal_api_token="bc176-drift-tok",
    )
    client = app.test_client()
    hdrs = {INTERNAL_API_TOKEN_HEADER: "bc176-drift-tok"}

    r1 = client.post("/api/room-availability", json={
        "room_type_id": 1, "checkin": "2026-05-22", "checkout": "2026-05-24", "rooms": 1,
    }, headers=hdrs)
    assert r1.get_json()["available"] is True

    # Simulate stock sold out on LP #1 and price drift on LP #2
    for inv in state["cat"]["inventory"]:
        if int(inv["Ma_Loai_Phong"]) == 1 and inv["Ngay_Luu_Tru"] == "2026-05-22":
            inv["So_Phong_Con_Trong"] = 0
            inv["So_Phong_Da_Dat"] = 2
    for pr in state["cat"]["room_prices"]:
        if int(pr["Ma_Loai_Phong"]) == 2:
            pr["Gia_Moi_Dem"] = 1800000.0

    r2 = client.post("/api/room-availability", json={
        "room_type_id": 1, "checkin": "2026-05-22", "checkout": "2026-05-24", "rooms": 1,
    }, headers=hdrs)
    assert r2.get_json()["available"] is False

    r3 = client.post("/api/recommendations", json={
        "checkin": "2026-05-22", "checkout": "2026-05-24", "adults": 4, "rooms": 2,
        "budget": 1200000, "strict_budget": True, "bookable_only": True,
    }, headers=hdrs)
    assert r3.get_json()["recommendations"] == [], "Drifted price (1.8M > 1.2M) + sold-out LP#1 must yield 0 matches!"


# =============================================================================
# 8. Exact Guest Allocation Invariants (Child-Only Prevention & Tight Total Cap)
# =============================================================================

def test_bc176_08_exact_guest_allocation_invariants_and_large_group_dp():
    # Tricky tight total_cap: 5A + 2C into LP#607 (4A, 2C, total=4) + LP#1 (2A, 1C, total=3)
    # Naive greedy putting 4A in LP#607 fails; exact solver MUST find (3A+1C, 2A+1C)
    ok, alloc = assign_guests_to_combo(
        adults=5,
        children=2,
        room_slots=[
            {"room_type_id": 607, "room_type_name": "Family Quad", "max_adults": 4, "eff_max_children": 2, "eff_total_cap": 4},
            {"room_type_id": 1, "room_type_name": "Superior Twin", "max_adults": 2, "eff_max_children": 1, "eff_total_cap": 3},
        ],
    )
    assert ok is True
    assert sum(x["adults"] for x in alloc) == 5
    assert sum(x["children"] for x in alloc) == 2
    assert all(x["adults"] >= 1 for x in alloc)
    assert alloc[0]["adults"] + alloc[0]["children"] <= 4
    assert alloc[1]["adults"] + alloc[1]["children"] <= 3

    # Large group K=8 rooms (Greedy-DP path)
    cat = load_bookingone_catalog_from_mysql()
    rec = HybridRoomRecommender(catalog_data=cat)
    ci, co = _future_dates(15, 2)
    res_lg = rec.recommend(
        ngay_nhan=ci, ngay_tra=co, so_nguoi_lon=16, so_tre_em=0, so_phong=8,
        tinh_thanh="TP. Hồ Chí Minh", che_do="bookable", top_k=5,
    )
    assert res_lg["hop_le"] is True
    assert len(res_lg["goi_y"]) >= 1
    top_lg = res_lg["goi_y"][0]
    assert top_lg["rooms_count"] == 8
    assert sum(int(q) for q in top_lg["checkout_items"].values()) == 8
    assert top_lg["total_max_adults"] >= 16
