"""
BC178 Unified 4-State Capacity Contract, PHP/Python Parity, Cache Controls,
3-Target VNĐ ML Honesty & Holdout Scenarios (H01..H14) Verification Suite.

Strictly READ-ONLY against live MariaDB (`bookingone_ai_ro`). Never mutates DB.
"""

from __future__ import annotations

import copy
import hashlib
import json
import os
import subprocess
import sys
from datetime import date, timedelta
from pathlib import Path
from typing import Any, Dict, List, Tuple

import pytest

CURRENT_DIR = Path(__file__).resolve().parent
PROJECT_ROOT = CURRENT_DIR.parent
REPO_ROOT = PROJECT_ROOT.parent
if str(PROJECT_ROOT) not in sys.path:
    sys.path.insert(0, str(PROJECT_ROOT))

from src.api_goi_y import (
    INTERNAL_API_TOKEN_HEADER,
    _resolve_internal_api_token,
    create_app,
)
from src.bo_giai_to_hop_phong import (
    CAPACITY_CONDITIONAL_FIT,
    CAPACITY_FIT_META,
    CAPACITY_NOT_FIT,
    CAPACITY_UNKNOWN_CAPACITY,
    CAPACITY_VERIFIED_FIT,
    classify_combo_capacity_fit,
    classify_room_capacity_fit,
)
from src.goi_y_theo_noi_dung import (
    DEFAULT_PHP_CLI,
    get_business_today_ymd,
    invalidate_bookingone_catalog_cache,
    load_bookingone_catalog_from_mysql,
)
from src.xay_dung_du_lieu_gia_vnd import (
    build_vnd_price_dataset,
    fetch_raw_price_sources_from_mysql,
    validate_consented_partner_price_csv,
)


def _future_dates(offset_days: int = 15, nights: int = 2) -> Tuple[str, str]:
    base_d = date.fromisoformat(get_business_today_ymd())
    return (
        (base_d + timedelta(days=offset_days)).isoformat(),
        (base_d + timedelta(days=offset_days + nights)).isoformat(),
    )


def _make_live_client(cache_custom: bool = False):
    invalidate_bookingone_catalog_cache()
    cat = load_bookingone_catalog_from_mysql(bypass_cache=True)
    tok = _resolve_internal_api_token()
    app = create_app(
        catalog_loader=lambda: cat,
        service_catalog_loader=lambda: {"services": [], "hotel_services": [], "room_services": []},
        cache_custom_loaders=cache_custom,
    )
    client = app.test_client()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    return cat, app, client, tok


# =============================================================================
# 1. Frozen 4-State Constants, Edge Cases & Combo Aggregation Rules
# =============================================================================

def test_bc178_01_four_state_constants_and_edge_cases():
    assert CAPACITY_VERIFIED_FIT == "VERIFIED_FIT"
    assert CAPACITY_CONDITIONAL_FIT == "CONDITIONAL_FIT"
    assert CAPACITY_UNKNOWN_CAPACITY == "UNKNOWN_CAPACITY"
    assert CAPACITY_NOT_FIT == "NOT_FIT"

    # VERIFIED_FIT exact boundary (LP #610: A=5, C=2, T=6 -> 4A+2C fits!)
    lp610 = {"Ma_Loai_Phong": 610, "So_Nguoi_Lon_Toi_Da": 5, "So_Tre_Em_Toi_Da": 2, "Tong_Suc_Chua_Toi_Da": 6}
    r610 = classify_room_capacity_fit(lp610, adults=4, children=2, rooms=1)
    assert r610["capacity_fit_state"] == CAPACITY_VERIFIED_FIT
    assert r610["rank_priority"] == 1
    assert r610["allow_instant_booking"] is True
    assert r610["requires_adult_limit_confirmation"] is False
    assert r610["capacity_fit_badge_vi"] == "Đáp ứng xác thực sức chứa"

    # NOT_FIT total cap trap (LP #606: A=3, C=1, T=3 -> 3A+1C MUST BE NOT_FIT!)
    lp606 = {"Ma_Loai_Phong": 606, "So_Nguoi_Lon_Toi_Da": 3, "So_Tre_Em_Toi_Da": 1, "Tong_Suc_Chua_Toi_Da": 3}
    r606 = classify_room_capacity_fit(lp606, adults=3, children=1, rooms=1)
    assert r606["capacity_fit_state"] == CAPACITY_NOT_FIT
    assert r606["reason_code"] == "total_limit_exceeded"
    assert r606["allow_instant_booking"] is False

    # NULL So_Tre_Em_Toi_Da when max_adults IS NOT NULL -> effective_children=0 (NEVER infinite, NEVER 2!)
    r_null_c = classify_room_capacity_fit(
        {"So_Nguoi_Lon_Toi_Da": 4, "So_Tre_Em_Toi_Da": None, "Tong_Suc_Chua_Toi_Da": 4},
        adults=2, children=1, rooms=1,
    )
    assert r_null_c["capacity_fit_state"] == CAPACITY_NOT_FIT
    assert r_null_c["effective_children"] == 0
    assert r_null_c["reason_code"] == "child_limit_exceeded"

    # CONDITIONAL_FIT: max_adults IS NULL, max_total=4, max_children=NULL -> 4A+0C is CONDITIONAL_FIT, 4A+1C is NOT_FIT
    lp616 = {"Ma_Loai_Phong": 616, "So_Nguoi_Lon_Toi_Da": None, "So_Tre_Em_Toi_Da": None, "Tong_Suc_Chua_Toi_Da": 4}
    r616_4a = classify_room_capacity_fit(lp616, adults=4, children=0, rooms=1)
    assert r616_4a["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
    assert r616_4a["rank_priority"] == 2
    assert r616_4a["allow_instant_booking"] is False
    assert r616_4a["requires_adult_limit_confirmation"] is True
    assert r616_4a["capacity_fit_badge_vi"] == "Phù hợp có điều kiện — cần xác nhận giới hạn người lớn"
    r616_4a1c = classify_room_capacity_fit(lp616, adults=4, children=1, rooms=1)
    assert r616_4a1c["capacity_fit_state"] == CAPACITY_NOT_FIT

    # CONDITIONAL_FIT with explicit max_children=1 (like KS #399 LP #762): 2A+1C fits conditionally, 2A+2C is NOT_FIT!
    lp762 = {"Ma_Loai_Phong": 762, "So_Nguoi_Lon_Toi_Da": None, "So_Tre_Em_Toi_Da": 1, "Tong_Suc_Chua_Toi_Da": 4}
    assert classify_room_capacity_fit(lp762, adults=2, children=1)["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
    assert classify_room_capacity_fit(lp762, adults=2, children=2)["capacity_fit_state"] == CAPACITY_NOT_FIT

    # UNKNOWN_CAPACITY: both NULL (and zero/negative normalization)
    for bad_row in (
        {"So_Nguoi_Lon_Toi_Da": None, "So_Tre_Em_Toi_Da": None, "Tong_Suc_Chua_Toi_Da": None},
        {"So_Nguoi_Lon_Toi_Da": 0, "So_Tre_Em_Toi_Da": -1, "Tong_Suc_Chua_Toi_Da": 0},
        {"So_Nguoi_Lon_Toi_Da": -3, "So_Tre_Em_Toi_Da": "", "Tong_Suc_Chua_Toi_Da": -5},
    ):
        ru = classify_room_capacity_fit(bad_row, adults=2, children=0, rooms=1)
        assert ru["capacity_fit_state"] == CAPACITY_UNKNOWN_CAPACITY
        assert ru["rank_priority"] == 3
        assert ru["allow_instant_booking"] is False
        assert ru["requires_adult_limit_confirmation"] is True
        assert ru["capacity_fit_badge_vi"] == "Chưa công bố sức chứa"

    # Combo aggregation rules
    r_ver = {"Ma_Loai_Phong": 1, "So_Nguoi_Lon_Toi_Da": 2, "So_Tre_Em_Toi_Da": 1, "Tong_Suc_Chua_Toi_Da": 3}
    r_cond = {"Ma_Loai_Phong": 616, "So_Nguoi_Lon_Toi_Da": None, "So_Tre_Em_Toi_Da": None, "Tong_Suc_Chua_Toi_Da": 4}
    r_unk = {"Ma_Loai_Phong": 725, "So_Nguoi_Lon_Toi_Da": None, "So_Tre_Em_Toi_Da": None, "Tong_Suc_Chua_Toi_Da": None}

    c_ver = classify_combo_capacity_fit([{"room": r_ver, "qty": 2}], adults=4, children=2)
    assert c_ver["capacity_fit_state"] == CAPACITY_VERIFIED_FIT
    assert c_ver["allow_instant_booking"] is True
    assert len(c_ver["allocation_plan"]) == 2

    c_mixed_cond = classify_combo_capacity_fit([{"room": r_ver, "qty": 1}, {"room": r_cond, "qty": 1}], adults=5, children=1)
    assert c_mixed_cond["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
    assert c_mixed_cond["allow_instant_booking"] is False
    assert c_mixed_cond["requires_adult_limit_confirmation"] is True

    c_mixed_unk = classify_combo_capacity_fit([{"room": r_ver, "qty": 1}, {"room": r_unk, "qty": 1}], adults=4, children=0)
    assert c_mixed_unk["capacity_fit_state"] == CAPACITY_UNKNOWN_CAPACITY
    assert c_mixed_unk["allow_instant_booking"] is False

    c_not_fit = classify_combo_capacity_fit([{"room": r_ver, "qty": 2}], adults=5, children=0)
    assert c_not_fit["capacity_fit_state"] == CAPACITY_NOT_FIT


# =============================================================================
# 2. 100% Live 1,263-Room Census & Exact PHP/Python Formula Parity
# =============================================================================

def test_bc178_02_live_1263_room_census_and_php_python_exact_parity():
    invalidate_bookingone_catalog_cache()
    cat = load_bookingone_catalog_from_mysql(bypass_cache=True)
    rooms = cat["rooms"]
    assert len(rooms) == 1313

    # Verify mutually exclusive & collectively exhaustive 3 intrinsic pools across ALL 1,313 live rooms
    explicit_cnt = sum(1 for r in rooms if r.get("So_Nguoi_Lon_Toi_Da") is not None and int(r["So_Nguoi_Lon_Toi_Da"]) > 0)
    cond_pool_cnt = sum(
        1 for r in rooms
        if (r.get("So_Nguoi_Lon_Toi_Da") is None or int(r["So_Nguoi_Lon_Toi_Da"]) <= 0)
        and r.get("Tong_Suc_Chua_Toi_Da") is not None and int(r["Tong_Suc_Chua_Toi_Da"]) > 0
    )
    unk_pool_cnt = sum(
        1 for r in rooms
        if (r.get("So_Nguoi_Lon_Toi_Da") is None or int(r["So_Nguoi_Lon_Toi_Da"]) <= 0)
        and (r.get("Tong_Suc_Chua_Toi_Da") is None or int(r["Tong_Suc_Chua_Toi_Da"]) <= 0)
    )
    assert explicit_cnt == 808
    assert cond_pool_cnt == 247
    assert unk_pool_cnt == 258
    assert explicit_cnt + cond_pool_cnt + unk_pool_cnt == 1313

    # Canonical live rooms check
    by_lp = {int(r["Ma_Loai_Phong"]): r for r in rooms}
    assert classify_room_capacity_fit(by_lp[613], 4, 0)["capacity_fit_state"] == CAPACITY_NOT_FIT
    assert classify_room_capacity_fit(by_lp[614], 4, 0)["capacity_fit_state"] == CAPACITY_NOT_FIT
    assert classify_room_capacity_fit(by_lp[615], 4, 0)["capacity_fit_state"] == CAPACITY_NOT_FIT
    assert classify_room_capacity_fit(by_lp[616], 4, 0)["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
    assert classify_room_capacity_fit(by_lp[617], 4, 0)["capacity_fit_state"] == CAPACITY_NOT_FIT
    assert classify_room_capacity_fit(by_lp[618], 4, 0)["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
    assert classify_room_capacity_fit(by_lp[616], 4, 1)["capacity_fit_state"] == CAPACITY_NOT_FIT
    assert classify_room_capacity_fit(by_lp[618], 4, 1)["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
    for unk_lp in (725, 726, 727, 728):
        assert classify_room_capacity_fit(by_lp[unk_lp], 2, 0)["capacity_fit_state"] == CAPACITY_UNKNOWN_CAPACITY
    # [BC182 RCA-1] Rooms with Cho_Phep_Giuong_Phu=1 (+1 extra bed) reaching eff_t+1 classify as CONDITIONAL_FIT (`conditional_extra_bed`)
    r606_3a1c = classify_room_capacity_fit(by_lp[606], 3, 1)
    assert r606_3a1c["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
    assert r606_3a1c["reason_code"] == "conditional_extra_bed"
    assert r606_3a1c["allow_instant_booking"] is False
    assert classify_room_capacity_fit(by_lp[606], 4, 1)["capacity_fit_state"] == CAPACITY_NOT_FIT
    assert classify_room_capacity_fit(by_lp[610], 4, 2)["capacity_fit_state"] == CAPACITY_VERIFIED_FIT
    for tight_lp in (607, 609):
        assert classify_room_capacity_fit(by_lp[tight_lp], 4, 2)["capacity_fit_state"] == CAPACITY_NOT_FIT
    r608_4a2c = classify_room_capacity_fit(by_lp[608], 4, 2)
    assert r608_4a2c["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
    assert r608_4a2c["reason_code"] == "conditional_extra_bed"
    assert r608_4a2c["allow_instant_booking"] is False

    # Exact PHP vs Python cross-language parity across ALL 1,263 live rooms + synthetic edge cases!
    php_contract = REPO_ROOT / "booking_khach_san" / "includes" / "capacity-fit-functions.php"
    php_bin = DEFAULT_PHP_CLI if os.path.exists(DEFAULT_PHP_CLI) else "php"
    assert php_contract.is_file(), f"Missing frozen PHP contract: {php_contract}"

    edge_rooms = [
        {"Ma_Loai_Phong": -1, "So_Nguoi_Lon_Toi_Da": None, "So_Tre_Em_Toi_Da": None, "Tong_Suc_Chua_Toi_Da": None},
        {"Ma_Loai_Phong": -2, "So_Nguoi_Lon_Toi_Da": 0, "So_Tre_Em_Toi_Da": 0, "Tong_Suc_Chua_Toi_Da": 0},
        {"Ma_Loai_Phong": -3, "So_Nguoi_Lon_Toi_Da": -2, "So_Tre_Em_Toi_Da": -1, "Tong_Suc_Chua_Toi_Da": -4},
        {"Ma_Loai_Phong": -4, "So_Nguoi_Lon_Toi_Da": 4, "So_Tre_Em_Toi_Da": 2, "Tong_Suc_Chua_Toi_Da": 3},
        {"Ma_Loai_Phong": -5, "So_Nguoi_Lon_Toi_Da": None, "So_Tre_Em_Toi_Da": 0, "Tong_Suc_Chua_Toi_Da": 4},
        {"Ma_Loai_Phong": -6, "So_Nguoi_Lon_Toi_Da": 3, "So_Tre_Em_Toi_Da": None, "Tong_Suc_Chua_Toi_Da": None},
    ]
    all_test_rooms = [
        {
            "Ma_Loai_Phong": int(r["Ma_Loai_Phong"]),
            "So_Nguoi_Lon_Toi_Da": r.get("So_Nguoi_Lon_Toi_Da"),
            "So_Tre_Em_Toi_Da": r.get("So_Tre_Em_Toi_Da"),
            "Tong_Suc_Chua_Toi_Da": r.get("Tong_Suc_Chua_Toi_Da"),
            "Cho_Phep_Giuong_Phu": r.get("Cho_Phep_Giuong_Phu"),
        }
        for r in rooms
    ] + edge_rooms

    queries = [(2, 0, 1), (3, 1, 1), (4, 0, 1), (4, 2, 1), (2, 2, 1), (6, 0, 2)]
    combos_spec = [
        {"items": [{"room": by_lp[1], "qty": 1}, {"room": by_lp[607], "qty": 1}], "adults": 6, "children": 0},
        {"items": [{"room": by_lp[1], "qty": 1}, {"room": by_lp[616], "qty": 1}], "adults": 5, "children": 1},
        {"items": [{"room": by_lp[1], "qty": 1}, {"room": by_lp[725], "qty": 1}], "adults": 4, "children": 0},
        {"items": [{"room": by_lp[606], "qty": 1}, {"room": by_lp[607], "qty": 1}], "adults": 6, "children": 2},
        {"items": [{"room": by_lp[613], "qty": 1}, {"room": by_lp[618], "qty": 1}], "adults": 6, "children": 1},
        {"items": [{"room": by_lp[1], "qty": 2}], "adults": 5, "children": 0},
    ]
    payload_for_php = {
        "rooms": all_test_rooms,
        "queries": queries,
        "combos": [
            {
                "items": [
                    {
                        "room": {
                            "Ma_Loai_Phong": int(x["room"]["Ma_Loai_Phong"]),
                            "So_Nguoi_Lon_Toi_Da": x["room"].get("So_Nguoi_Lon_Toi_Da"),
                            "So_Tre_Em_Toi_Da": x["room"].get("So_Tre_Em_Toi_Da"),
                            "Tong_Suc_Chua_Toi_Da": x["room"].get("Tong_Suc_Chua_Toi_Da"),
                        },
                        "qty": x["qty"],
                    }
                    for x in cs["items"]
                ],
                "adults": cs["adults"],
                "children": cs["children"],
            }
            for cs in combos_spec
        ],
    }
    php_code = (
        "require_once $argv[1]; "
        "$in = json_decode(file_get_contents('php://stdin'), true); "
        "$singleOut = []; "
        "foreach ($in['queries'] as $qi => $q) { "
        "  $rowStates = []; "
        "  foreach ($in['rooms'] as $r) { "
        "    $res = boClassifyRoomCapacityFit($r, (int)$q[0], (int)$q[1], (int)$q[2]); "
        "    $rowStates[] = [$res['state'], $res['allow_instant_booking'], $res['requires_adult_limit_confirmation'], $res['rank_priority']]; "
        "  } "
        "  $singleOut[] = $rowStates; "
        "} "
        "$comboOut = []; "
        "foreach ($in['combos'] as $c) { "
        "  $res = boClassifyComboCapacityFit($c['items'], (int)$c['adults'], (int)$c['children']); "
        "  $comboOut[] = [$res['state'], $res['allow_instant_booking'], $res['requires_adult_limit_confirmation'], $res['rank_priority']]; "
        "} "
        "echo json_encode(['single' => $singleOut, 'combos' => $comboOut]);"
    )
    proc = subprocess.run(
        [php_bin, "-r", php_code, str(php_contract)],
        input=json.dumps(payload_for_php),
        capture_output=True,
        text=True,
        encoding="utf-8",
        timeout=30,
        check=True,
    )
    php_out = json.loads(proc.stdout)

    mismatches: List[str] = []
    for qi, (a, c, rm_q) in enumerate(queries):
        for ri, room_d in enumerate(all_test_rooms):
            py_res = classify_room_capacity_fit(room_d, a, c, rm_q)
            py_tuple = [
                py_res["capacity_fit_state"],
                py_res["allow_instant_booking"],
                py_res["requires_adult_limit_confirmation"],
                py_res["rank_priority"],
            ]
            if py_tuple != php_out["single"][qi][ri]:
                mismatches.append(f"q=({a},{c},{rm_q}) lp={room_d['Ma_Loai_Phong']} py={py_tuple} php={php_out['single'][qi][ri]}")

    for ci_idx, cs in enumerate(combos_spec):
        py_c = classify_combo_capacity_fit(cs["items"], cs["adults"], cs["children"])
        py_ct = [
            py_c["capacity_fit_state"],
            py_c["allow_instant_booking"],
            py_c["requires_adult_limit_confirmation"],
            py_c["rank_priority"],
        ]
        if py_ct != php_out["combos"][ci_idx]:
            mismatches.append(f"combo#{ci_idx} py={py_ct} php={php_out['combos'][ci_idx]}")

    assert mismatches == [], f"PHP/Python 4-state parity mismatches ({len(mismatches)}): {mismatches[:5]}"


# =============================================================================
# 3. API 4-State Enforcement, Strict Rank Ordering & /api/recommend Alias
# =============================================================================

def test_bc178_03_api_four_state_fields_strict_bookable_and_tier_ordering():
    _, _, client, _ = _make_live_client()
    ci, co = _future_dates(15, 2)

    # 3a. Strict bookable_only MUST NEVER leak CONDITIONAL_FIT or UNKNOWN_CAPACITY even if flags passed!
    for ep in ("/api/recommendations", "/api/recommend"):
        r_bk = client.post(ep, json={
            "checkin": ci, "checkout": co, "adults": 4, "children": 0, "rooms": 1,
            "city": "TP. Hồ Chí Minh", "budget": 2500000, "strict_budget": True,
            "bookable_only": True, "include_conditional_fit": True, "include_unknown_capacity": True,
            "top_n": 20,
        })
        assert r_bk.status_code == 200
        body_bk = r_bk.get_json()
        recs_bk = body_bk["recommendations"]
        assert [int(x["room_type_id"]) for x in recs_bk] == [607]
        assert recs_bk[0]["capacity_fit_state"] == CAPACITY_VERIFIED_FIT
        assert recs_bk[0]["allow_instant_booking"] is True
        assert recs_bk[0]["requires_adult_limit_confirmation"] is False
        assert recs_bk[0]["capacity_fit_badge_vi"] == "Đáp ứng xác thực sức chứa"
        assert body_bk["hard_filter"]["include_conditional_fit"] is False
        assert body_bk["hard_filter"]["include_unknown_capacity"] is False

    # 3b. H08 KS #355 Sunrise Central: 4A/1R -> ONLY LP #616 & #618 as CONDITIONAL_FIT; #613/#614/#615/#617 excluded!
    r_355 = client.post("/api/recommend", json={
        "checkin": ci, "checkout": co, "adults": 4, "children": 0, "rooms": 1,
        "landmark_query": "gần Chợ Bến Thành", "radius_km": 2.0,
        "mode": "reference", "include_conditional_fit": True, "target_hotel_ids": [355], "top_n": 20,
    })
    assert r_355.status_code == 200
    recs_355 = r_355.get_json()["recommendations"]
    assert {int(x["room_type_id"]) for x in recs_355} == {616, 618}
    for it in recs_355:
        assert it["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
        assert it["requires_adult_limit_confirmation"] is True
        assert it["allow_instant_booking"] is False
        assert it["capacity_fit_badge_vi"] == "Phù hợp có điều kiện — cần xác nhận giới hạn người lớn"
        assert it["max_adults"] is None

    # 3c. H08c KS #355 4A+1C/1R -> ONLY LP #618 (T=5) CONDITIONAL_FIT; LP #616 (T=4) excluded!
    r_355_5 = client.post("/api/recommend", json={
        "checkin": ci, "checkout": co, "adults": 4, "children": 1, "rooms": 1,
        "landmark_query": "gần Chợ Bến Thành", "radius_km": 2.0,
        "mode": "reference", "include_conditional_fit": True, "target_hotel_ids": [355], "top_n": 20,
    })
    assert r_355_5.status_code == 200
    assert [int(x["room_type_id"]) for x in r_355_5.get_json()["recommendations"]] == [618]

    # 3d. H09 KS #385 Becamex: UNKNOWN_CAPACITY preserved with slate badge
    r_385 = client.post("/api/recommend", json={
        "checkin": ci, "checkout": co, "adults": 2, "children": 0, "rooms": 1,
        "landmark_query": "gần trung tâm Thủ Dầu Một", "radius_km": 5.0,
        "mode": "reference", "include_unknown_capacity": True, "target_hotel_ids": [385], "top_n": 25,
    })
    assert r_385.status_code == 200
    recs_385 = r_385.get_json()["recommendations"]
    assert {int(x["room_type_id"]) for x in recs_385} == {725, 726, 727, 728}
    for it in recs_385:
        assert it["capacity_fit_state"] == CAPACITY_UNKNOWN_CAPACITY
        assert it["capacity_fit_badge_vi"] == "Chưa công bố sức chứa"
        assert it["allow_instant_booking"] is False
        assert it["requires_adult_limit_confirmation"] is True
        assert it["max_adults"] is None

    # 3e. H12 Ho Tay Can Ho: strict monotonic tier ordering VERIFIED_FIT (1) -> CONDITIONAL_FIT (2) -> UNKNOWN_CAPACITY (3)
    r_h12 = client.post("/api/recommend", json={
        "checkin": ci, "checkout": co, "adults": 2, "children": 0, "rooms": 1,
        "landmark_query": "gần Hồ Tây", "radius_km": 3.0, "property_type": "Căn hộ",
        "mode": "reference", "include_conditional_fit": True, "include_unknown_capacity": True, "top_n": 20,
    })
    assert r_h12.status_code == 200
    recs_h12 = r_h12.get_json()["recommendations"]
    assert len(recs_h12) == 12
    ranks_seq = [int(x["capacity_fit_rank"]) for x in recs_h12]
    assert ranks_seq == sorted(ranks_seq), f"Non-monotonic 4-state rank ordering: {ranks_seq}"
    assert set(ranks_seq) == {1, 2, 3}
    ver_hotels = {int(x["hotel_id"]) for x in recs_h12 if x["capacity_fit_state"] == CAPACITY_VERIFIED_FIT}
    non_ver_hotels = {int(x["hotel_id"]) for x in recs_h12 if x["capacity_fit_state"] != CAPACITY_VERIFIED_FIT}
    assert ver_hotels == {449}
    assert 450 in non_ver_hotels
    assert all(x["property_type"] == "Căn hộ" for x in recs_h12)


# =============================================================================
# 4. Cache Control (invalidate_catalog_cache & warm_caches) + H13 Drift Guard
# =============================================================================

def test_bc178_04_cache_controls_and_h13_drift_invalidation():
    cat = copy.deepcopy(load_bookingone_catalog_from_mysql(bypass_cache=True))
    tok = _resolve_internal_api_token() or "bc178-test-token"
    state = {"cat": cat}
    app = create_app(
        catalog_loader=lambda: state["cat"],
        service_catalog_loader=lambda: {"services": [], "hotel_services": [], "room_services": []},
        internal_api_token=tok,
        cache_custom_loaders=True,
    )
    assert callable(getattr(app, "invalidate_catalog_cache", None))
    assert callable(getattr(app, "warm_caches", None))

    warm_info = app.warm_caches()
    assert warm_info["rooms_loaded"] == 1313
    assert warm_info["total_warm_ms"] >= 0.0

    client = app.test_client()
    client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    ci, co = _future_dates(15, 2)
    req = {
        "checkin": ci, "checkout": co, "adults": 4, "children": 1, "rooms": 2,
        "city": "TP. Hồ Chí Minh", "budget": 2000000, "strict_budget": True,
        "bookable_only": True, "top_n": 15,
    }

    # Phase 1a (full cloned catalog): LP #607 is available & recommended in 4A/1R; 4A+1C/2R returns valid VERIFIED_FIT combos
    av_before = client.post("/api/room-availability", json={
        "room_type_id": 607, "checkin": ci, "checkout": co, "rooms": 1, "bypass_cache": False,
    }).get_json()
    assert av_before["available"] is True
    r1_4a1r = client.post("/api/recommend", json={
        "checkin": ci, "checkout": co, "adults": 4, "children": 0, "rooms": 1,
        "city": "TP. Hồ Chí Minh", "budget": 2500000, "strict_budget": True,
        "bookable_only": True, "top_n": 10,
    }).get_json()["recommendations"]
    assert [int(x["room_type_id"]) for x in r1_4a1r] == [607]

    # Phase 1b (tight-stock fixture where LP #1 has 1 room, LP #2 sold out -> LP #607+LP #1 and LP #606+LP #1 are top results)
    tight_cat = copy.deepcopy(cat)
    for inv in tight_cat["inventory"]:
        if int(inv["Ma_Loai_Phong"]) == 1:
            inv["So_Phong_Con_Trong"] = 1
            inv["So_Phong_Da_Dat"] = max(0, int(inv.get("Tong_So_Phong") or 1) - 1)
        elif int(inv["Ma_Loai_Phong"]) == 2:
            inv["So_Phong_Con_Trong"] = 0
            inv["So_Phong_Da_Dat"] = int(inv.get("Tong_So_Phong") or 1)
    state["cat"] = tight_cat
    app.invalidate_catalog_cache()
    r1_tight = client.post("/api/recommend", json=req).get_json()["recommendations"]
    assert any("607" in (x.get("checkout_items") or {}) for x in r1_tight)
    assert any("606" in (x.get("checkout_items") or {}) for x in r1_tight)

    # Phase 2 mutation (in-place on tight_cat AND cloned full cat): sell out LP #607 and hike LP #606 to 3,900,000 VND
    for target_cat in (tight_cat, cat):
        for inv in target_cat["inventory"]:
            if int(inv["Ma_Loai_Phong"]) == 607:
                inv["So_Phong_Con_Trong"] = 0
                inv["So_Phong_Da_Dat"] = inv.get("Tong_So_Phong", 2)
        for pr in target_cat["room_prices"]:
            if int(pr["Ma_Loai_Phong"]) == 606:
                pr["Gia_Moi_Dem"] = 3900000.0
                pr["Gia_Khuyen_Mai"] = None
        for rm in target_cat["rooms"]:
            if int(rm["Ma_Loai_Phong"]) == 606:
                rm["Gia_Hien_Tai"] = 3900000.0

    # Phase 3a: invalidate on in-place mutated tight_cat -> BOTH LP #607 and over-budget LP #606 combos disappear!
    cleared = app.invalidate_catalog_cache()
    assert "catalog" in cleared
    r2_tight = client.post("/api/recommend", json=req).get_json()["recommendations"]
    assert r2_tight == []

    # Phase 3b: switch to mutated full catalog + invalidate -> LP #1/#2 fallback combos succeed, 0 LP #607 / 0 LP #606 / 0 KS #355!
    state["cat"] = cat
    app.invalidate_catalog_cache()
    av_after = client.post("/api/room-availability", json={
        "room_type_id": 607, "checkin": ci, "checkout": co, "rooms": 1, "bypass_cache": False,
    }).get_json()
    assert av_after["available"] is False
    r2_full = client.post("/api/recommend", json=req).get_json()["recommendations"]
    assert len(r2_full) >= 1
    for it in r2_full:
        ck = it.get("checkout_items") or {}
        assert "607" not in ck, "Sold-out LP #607 leaked after cache invalidation!"
        assert "606" not in ck, "Over-budget LP #606 leaked after cache invalidation!"
        assert int(it["hotel_id"]) != 355
        assert it["capacity_fit_state"] == CAPACITY_VERIFIED_FIT
        assert float(it["actual_price_vnd"]) <= 2000000.0 + 0.01


# =============================================================================
# 5. ML VNĐ 3-Target Honesty & Verbatim Frozen Holdout File Check
# =============================================================================

def test_bc178_05_ml_vnd_three_targets_honesty_and_holdout_verbatim():
    _, _, client, _ = _make_live_client()
    r = client.get("/api/price-model-status")
    assert r.status_code == 200
    j = r.get_json()
    assert j["status"] == "CHUA_DU_DU_LIEU"
    assert j["readiness"] == "CHUA_DU_DU_LIEU"
    assert j["is_ml_prediction"] is False
    assert j["model_ready"] is False
    assert j["checkout_price_source"] == "mysql_gia_phong"

    t3 = j["three_price_targets"]
    assert t3["target_1_listed_market_price"]["count"] == 62
    assert t3["target_2_nightly_operational_rate"]["count"] == 12
    assert t3["target_3_paid_transaction_price"]["count"] == 0
    assert t3["target_3_paid_transaction_price"]["consented_partner_market_rows"] == 0

    raw = fetch_raw_price_sources_from_mysql()
    _, aud = build_vnd_price_dataset(raw)
    assert aud["readiness"] == "CHUA_DU_DU_LIEU"
    assert aud["is_ml_prediction"] is False
    assert aud["listed_market_price_rows"] == 62
    assert aud["three_price_targets"] == {
        "listed_market_price": 62,
        "nightly_operational_rate": 12,
        "paid_transaction_price": 0,
    }

    # Verify W2-AI-01 dry-run CSV validator
    res_ok = validate_consented_partner_price_csv([{
        "Ma_Khach_San": 1, "Ma_Loai_Phong": 1, "Ngay_Ap_Dung": "2026-12-20",
        "Mua_Vu": "le_tet", "Gia_Niem_Yet_VND": 950000, "Gia_Thuc_Te_VND": 850000,
        "Nguon_Du_Lieu": "partner_rate_card_consented", "Ma_Ho_So_Dong_Y": "CONSENT-BC178-001",
    }])
    assert res_ok["valid"] is True and res_ok["dry_run"] is True and res_ok["is_ml_prediction"] is False

    # Verify holdout JSON is a verbatim byte-for-byte copy of Wave 1 frozen spec
    src_holdout = REPO_ROOT / "evidence" / "bc178" / "06_arch_blueprint" / "bc178_holdout_scenarios.json"
    dst_holdout = CURRENT_DIR / "bc178_holdout_scenarios.json"
    assert src_holdout.is_file() and dst_holdout.is_file()
    h_src = hashlib.sha256(src_holdout.read_bytes()).hexdigest()
    h_dst = hashlib.sha256(dst_holdout.read_bytes()).hexdigest()
    assert h_src == h_dst, "BookingOne_AI/tests/bc178_holdout_scenarios.json must be a verbatim copy!"

    spec = json.loads(dst_holdout.read_text(encoding="utf-8"))
    assert len(spec["scenarios"]) == 14
    assert [s["id"] for s in spec["scenarios"]] == [f"H{i:02d}" for i in range(1, 15)]


# =============================================================================
# 6. Impossible Zero-Result Holdout Scenarios H06 & H07 Counterfactual Accuracy
# =============================================================================

def test_bc178_06_zero_result_holdout_h06_and_h07_counterfactuals():
    _, _, client, _ = _make_live_client()
    ci, co = _future_dates(15, 2)

    # H06: 8A / 1R bookable_only -> 0 primary matches + counterfactual suggesting >=2 rooms
    r6 = client.post("/api/recommend", json={
        "checkin": ci, "checkout": co, "adults": 8, "children": 0, "rooms": 1,
        "bookable_only": True, "top_n": 10,
    }).get_json()
    assert r6["recommendations"] == []
    assert r6["silent_fallback_applied"] is False
    rel6 = (r6.get("zero_match_diagnostics") or {}).get("relaxation_suggestions") or []
    assert any((o.get("adjust_params") or {}).get("rooms", 0) >= 2 for o in rel6)

    # H07: 4A+2C / 1R + TP.HCM + bunk required bookable_only -> 0 primary matches + multi-axis counterfactuals
    r7 = client.post("/api/recommend", json={
        "checkin": ci, "checkout": co, "adults": 4, "children": 2, "rooms": 1,
        "city": "TP. Hồ Chí Minh", "bed_types": ["bunk"], "bed_mode": "required",
        "bookable_only": True, "top_n": 10,
    }).get_json()
    assert r7["recommendations"] == []
    assert r7["silent_fallback_applied"] is False
    rel7 = (r7.get("zero_match_diagnostics") or {}).get("relaxation_suggestions") or []
    assert len(rel7) >= 2, f"Expected multi-axis counterfactuals for H07, got {rel7}"
    assert any((o.get("adjust_params") or {}).get("rooms") == 2 for o in rel7)
    assert any("bed_types" in (o.get("adjust_params") or {}) for o in rel7)
    assert any("city" in (o.get("adjust_params") or {}) for o in rel7)
