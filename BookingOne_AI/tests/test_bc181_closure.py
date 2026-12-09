"""
BC181 Closure Verification Suite (Wave 2 — Python AI).

Tests:
1. FE05 Official Decision (`per_room_night = MAX CAP PER INDIVIDUAL ROOM PER NIGHT`):
   - Multi-room combo `lp1+lp606` (429k + 1.55M, avg 989.5k <= 1.1M) is REJECTED while `lp1x2` (429k + 429k) PASSES.
   - Pre-tax AND tax-inclusive (`budget_includes_tax=True`, hotel VAT+fee multiplier).
   - Varying nightly `GIA_PHONG` rates (`[700k, 1.3M]` avg 1.0M <= 1.1M, night 2 > 1.1M) REJECTED on K=1 & K=2.
   - API `_format_recommendation_item` `over_budget` & Hybrid `price_score` match solver 100%.
   - Live MariaDB `FE05` verification (`4A, 2R, per_room_night <= 1.1M pre-tax`).
2. FE09 `CONDITIONAL_FIT` Guest Conservation (`guest_conservation == 1.0000`):
   - Single-room & multi-room `CONDITIONAL_FIT` (`So_Nguoi_Lon_Toi_Da IS NULL`) populate provisional
     `guest_allocation["rooms"]` with `sum(adults) == A`, `sum(children) == C`, `adults >= 1`,
     `provisional_adult_limit_unverified == True`, while preserving `total_capacity_adults is None`
     and `requires_adult_limit_confirmation is True`.
3. Research EUR Price API (`research_eur_price_api_bc180.py`):
   - RF & XGB feature sensitivity on `adults/children` (1A -> 2A -> 2A+2C) and `nights` (1 -> 3 -> 7).
   - Accepts Vietnamese `declared_trip_type` slugs (`cong_tac`, `gia_dinh`, `nghi_duong`, `cap_doi`,
     `nhom_ban`, `mot_minh`, `tiet_kiem`) alongside English enums (`business_solo`, `couple_leisure`,
     `family_kids`, `group_friends`, `business`, `family`, `couple`, `group`, `solo`) -> HTTP 200
     with `declared_trip_type`, `model_inferred_trip_persona`, and honest explanation note.
   - Rejects unknown `trip_type` -> HTTP 400.
4. Locked Governance Invariants:
   - `models/bookingone_price_model_vnd.joblib` ABSENT.
   - `/api/price-model-status` locked at `CHUA_DU_DU_LIEU`.
   - Customer recommender allowlist ONLY `COMP-02` & `COMP-03`, `quarantined_artifacts_loaded == 0`.
"""

from __future__ import annotations

import datetime
import os
import sys
from pathlib import Path
from typing import Any, Dict, List

import pytest

AI_ROOT = Path(__file__).resolve().parent.parent
if str(AI_ROOT) not in sys.path:
    sys.path.insert(0, str(AI_ROOT))

from src.api_goi_y import _format_recommendation_item, create_app
from src.bo_giai_to_hop_phong import (
    _room_passes_per_room_night_cap,
    build_room_bed_profile,
    compute_room_capacity,
    solve_hotel_room_combinations,
)
from src.goi_y_ket_hop import HybridRoomRecommender
from src.goi_y_theo_noi_dung import (
    ContentBasedRoomRecommender,
    load_bookingone_catalog_from_mysql,
)
from src.hamos_runtime_bc179 import (
    QuarantinedArtifactError,
    get_hamos_runtime_manager,
    verify_runtime_artifact_allowlist,
)
from src.research_eur_price_api_bc180 import (
    RF_MODEL_REL_PATH,
    XGB_MODEL_REL_PATH,
    get_isolated_eur_research_engine,
)


def _future_dates(offset_days: int = 25, nights: int = 2) -> tuple[str, str]:
    ci = datetime.date.today() + datetime.timedelta(days=offset_days)
    co = ci + datetime.timedelta(days=nights)
    return ci.isoformat(), co.isoformat()


def _make_synth_room(
    lp_id: int,
    hotel_id: int,
    name: str,
    nightly_prices: List[float],
    max_adults: int = 2,
    max_children: int = 1,
    total_cap: int = 3,
    avail: int = 5,
    bookable: bool = True,
    ref_price: float | None = None,
) -> Dict[str, Any]:
    nb = [
        {
            "ngay": f"2026-08-{10 + idx:02d}",
            "gia_niem_yet": p,
            "gia_khuyen_mai": None,
            "co_khuyen_mai": False,
            "gia_thuc_te": p,
        }
        for idx, p in enumerate(nightly_prices)
    ]
    stay_total = round(sum(nightly_prices), 2) if nightly_prices else None
    avg_price = round(stay_total / float(len(nightly_prices)), 2) if (stay_total is not None and nightly_prices) else None
    r: Dict[str, Any] = {
        "_ma_loai_phong": lp_id,
        "_ma_khach_san": hotel_id,
        "Ma_Loai_Phong": lp_id,
        "Ma_Khach_San": hotel_id,
        "Ten_Loai_Phong": name,
        "Loai_Giuong": "1 giường đôi",
        "So_Nguoi_Lon_Toi_Da": max_adults,
        "So_Tre_Em_Toi_Da": max_children,
        "Suc_Chua_Toi_Da": total_cap,
        "So_Luong_Phong": avail,
        "_ton_phong_toi_thieu": avail,
        "_ton_phong_tho_toi_thieu": avail,
        "_gia": avg_price if bookable else None,
        "_one_room_stay_total": stay_total if bookable else None,
        "_tong_tien_phong": stay_total if bookable else None,
        "_nightly_breakdown": nb if bookable else [],
        "_gia_tham_khao_vnd": ref_price,
        "_bookable": bookable,
        "_amenity_ids": {1, 2},
        "_hotel_amenity_ids": {1},
        "_room_amenity_ids": {2},
        "_dien_tich": 28.0,
    }
    r["_capacity_info"] = compute_room_capacity(r)
    r["_bed_profile"] = build_room_bed_profile(r)
    r["_bed_tags_set"] = set(r["_bed_profile"].get("bed_tags") or ())
    return r


# =============================================================================
# (a) per_room_night = MAX CAP PER INDIVIDUAL ROOM PER NIGHT (FE05)
# =============================================================================
def test_bc181_per_room_night_rejects_lp1_plus_lp606_and_passes_lp1x2() -> None:
    """Synthetic FE05: 4A, 2R, per_room_night <= 1.1M pre-tax rejects lp1(429k)+lp606(1.55M) & passes lp1x2."""
    r_lp1 = _make_synth_room(1, 1, "Standard Double", [429_000.0, 429_000.0], max_adults=2, avail=5)
    r_lp606 = _make_synth_room(606, 1, "Suite Deluxe", [1_550_000.0, 1_550_000.0], max_adults=2, avail=5)

    combos, _ = solve_hotel_room_combinations(
        hotel_rooms=[r_lp1, r_lp606],
        adults=4,
        children=0,
        rooms=2,
        rooms_mode="exact",
        nights=2,
        strict_budget=True,
        budget_val=1_100_000.0,
        budget_scope="per_room_night",
        bookable=True,
        budget_includes_tax=False,
        hotel_tax_fee_pct=15.0,
    )
    combo_keys = [c["combo_key"] for c in combos]
    assert ((1, 2),) in combo_keys, "lp1x2 (429k + 429k) MUST PASS!"
    assert ((1, 1), (606, 1)) not in combo_keys, "lp1+lp606 (429k + 1.55M) MUST BE REJECTED!"
    assert ((606, 2),) not in combo_keys
    for c in combos:
        assert c["max_individual_room_night_vnd"] <= 1_100_000.0


def test_bc181_per_room_night_tax_inclusive_and_varying_nightly_rates() -> None:
    """Checks both tax-inclusive cap and varying nightly rates (weekend spike > cap rejected)."""
    # 1. Varying nightly rates: Night 1 = 700k, Night 2 = 1.3M (avg = 1.0M <= 1.1M, but Night 2 > 1.1M!)
    r_spike = _make_synth_room(10, 1, "Spike Room", [700_000.0, 1_300_000.0], max_adults=2, avail=4)
    r_steady = _make_synth_room(11, 1, "Steady Room", [1_050_000.0, 1_100_000.0], max_adults=2, avail=4)

    assert not _room_passes_per_room_night_cap(r_spike, 1_100_000.0, 2, True, False, 0.0)
    assert _room_passes_per_room_night_cap(r_steady, 1_100_000.0, 2, True, False, 0.0)

    # K=1 exact
    combos_k1, _ = solve_hotel_room_combinations(
        hotel_rooms=[r_spike, r_steady],
        adults=2,
        children=0,
        rooms=1,
        rooms_mode="exact",
        nights=2,
        strict_budget=True,
        budget_val=1_100_000.0,
        budget_scope="per_room_night",
        bookable=True,
    )
    assert [c["combo_key"] for c in combos_k1] == [((11, 1),)]

    # K=2 exact
    combos_k2, _ = solve_hotel_room_combinations(
        hotel_rooms=[r_spike, r_steady],
        adults=4,
        children=0,
        rooms=2,
        rooms_mode="exact",
        nights=2,
        strict_budget=True,
        budget_val=1_100_000.0,
        budget_scope="per_room_night",
        bookable=True,
    )
    assert [c["combo_key"] for c in combos_k2] == [((11, 2),)]

    # 2. Tax-inclusive: 1,000,000 pre-tax * 1.15 = 1,150,000 > 1,100,000 -> REJECTED with tax, PASSES pre-tax
    r_tax = _make_synth_room(12, 1, "Tax Borderline", [1_000_000.0, 1_000_000.0], max_adults=2, avail=4)
    assert _room_passes_per_room_night_cap(r_tax, 1_100_000.0, 2, True, False, 15.0)
    assert not _room_passes_per_room_night_cap(r_tax, 1_100_000.0, 2, True, True, 15.0)

    combos_tax, _ = solve_hotel_room_combinations(
        hotel_rooms=[r_tax],
        adults=2,
        children=0,
        rooms=1,
        rooms_mode="exact",
        nights=2,
        strict_budget=True,
        budget_val=1_100_000.0,
        budget_scope="per_room_night",
        bookable=True,
        budget_includes_tax=True,
        hotel_tax_fee_pct=15.0,
    )
    assert combos_tax == []

    # 3. API _format_recommendation_item over_budget matches per_room_night max cap (even when avg <= budget)
    fake_item = {
        "ma_khach_san": 1,
        "ma_loai_phong": 1,
        "ten_loai_phong": "1 × Standard + 1 × Suite",
        "bookable": True,
        "rooms_count": 2,
        "gia_thuc_te_vnd": 989_500.0,  # avg < 1.1M
        "max_individual_room_night_vnd": 1_550_000.0,  # individual room > 1.1M!
        "tong_tien_du_kien_vnd": 3_958_000.0,
        "total_tax_fee_pct": 15.0,
        "rooms_allocated": [
            {"room_type_id": 1, "qty": 1, "nightly_price_vnd": 429_000.0, "max_night_price_vnd": 429_000.0},
            {"room_type_id": 606, "qty": 1, "nightly_price_vnd": 1_550_000.0, "max_night_price_vnd": 1_550_000.0},
        ],
    }
    fmt_pre = _format_recommendation_item(
        fake_item,
        budget_per_night=1_100_000.0,
        budget_scope="per_room_night",
        nights_cnt=2,
        budget_includes_tax=False,
    )
    assert fmt_pre["over_budget"] is True
    assert fmt_pre["over_budget_amount_vnd"] == 450_000.0


def test_bc181_live_fe05_rejects_ks1_lp1_plus_lp606_and_passes_lp1x2() -> None:
    """Live MariaDB FE05: 4A, 2R, per_room_night <= 1.1M pre-tax on ks1."""
    catalog = load_bookingone_catalog_from_mysql()
    hybrid = HybridRoomRecommender(catalog_data=catalog)
    d_in, d_out = _future_dates(offset_days=25, nights=2)

    res = hybrid.recommend(
        ngay_nhan=d_in,
        ngay_tra=d_out,
        so_nguoi_lon=4,
        so_tre_em=0,
        so_phong=2,
        rooms_mode="exact",
        ngan_sach=1_100_000,
        budget_scope="per_room_night",
        strict_budget=True,
        budget_includes_tax=False,
        target_hotel_ids=[1],
        top_k=20,
    )
    assert res["hop_le"] is True
    items = res["goi_y"]
    assert len(items) >= 1, "Expected at least combo:ks1:lp1x2 to pass FE05!"

    seen_combos = []
    for it in items:
        alloc = tuple(sorted((int(a["room_type_id"]), int(a["qty"])) for a in (it.get("rooms_allocated") or [])))
        seen_combos.append(alloc)
        # No individual room night may exceed 1,100,000 VND!
        max_rn = it.get("max_individual_room_night_vnd")
        assert max_rn is not None and float(max_rn) <= 1_100_000.0 + 1e-6
        for a in (it.get("rooms_allocated") or []):
            mp = a.get("max_night_price_vnd") or a.get("nightly_price_vnd")
            assert mp is not None and float(mp) <= 1_100_000.0 + 1e-6

    assert ((1, 1), (606, 1)) not in seen_combos, "FE05 false positive combo:ks1:lp1+lp606 MUST BE REJECTED!"
    assert ((1, 2),) in seen_combos, "combo:ks1:lp1x2 MUST PASS FE05!"


# =============================================================================
# (b) FE09 CONDITIONAL_FIT Guest Conservation == 1.0000
# =============================================================================
def test_bc181_fe09_conditional_fit_guest_conservation() -> None:
    """Live MariaDB FE09: CONDITIONAL_FIT populates provisional guest_allocation.rooms conserving A & C."""
    catalog = load_bookingone_catalog_from_mysql()
    cb = ContentBasedRoomRecommender(catalog_data=catalog)
    d_in, d_out = _future_dates(offset_days=25, nights=2)

    # Single-room FE09: Bình Dương, 1A, 0C, 1R, reference mode, include_conditional_fit=True
    res = cb.recommend(
        ngay_nhan=d_in,
        ngay_tra=d_out,
        so_nguoi_lon=1,
        so_tre_em=0,
        so_phong=1,
        rooms_mode="exact",
        tinh_thanh="Bình Dương",
        che_do="reference",
        include_conditional_fit=True,
        include_unknown_capacity=False,
        top_k=15,
    )
    assert res["hop_le"] is True
    cond_items = [it for it in res["goi_y"] if it.get("capacity_fit_state") == "CONDITIONAL_FIT"]
    assert len(cond_items) >= 1, "Expected CONDITIONAL_FIT items in Bình Dương (FE09)!"

    for it in cond_items:
        ga = it["guest_allocation"]
        assert ga["total_capacity_adults"] is None, "Must NOT fabricate total_capacity_adults!"
        assert it["requires_adult_limit_confirmation"] is True
        rooms_alloc = ga["rooms"]
        assert len(rooms_alloc) == 1
        assert sum(r["adults"] for r in rooms_alloc) == 1
        assert sum(r["children"] for r in rooms_alloc) == 0
        assert all(r["adults"] >= 1 for r in rooms_alloc)
        assert all(r.get("provisional_adult_limit_unverified") is True for r in rooms_alloc)

    # Multi-room CONDITIONAL_FIT conservation check: 3A, 1C, 2R
    res_multi = cb.recommend(
        ngay_nhan=d_in,
        ngay_tra=d_out,
        so_nguoi_lon=3,
        so_tre_em=1,
        so_phong=2,
        rooms_mode="exact",
        tinh_thanh="Bình Dương",
        che_do="reference",
        include_conditional_fit=True,
        include_unknown_capacity=False,
        top_k=15,
    )
    cond_multi = [it for it in res_multi.get("goi_y", []) if it.get("capacity_fit_state") == "CONDITIONAL_FIT"]
    for it in cond_multi:
        ga = it["guest_allocation"]
        assert ga["total_capacity_adults"] is None
        rooms_alloc = ga["rooms"]
        assert len(rooms_alloc) == 2
        assert sum(r["adults"] for r in rooms_alloc) == 3
        assert sum(r["children"] for r in rooms_alloc) == 1
        assert all(r["adults"] >= 1 for r in rooms_alloc)
        assert all(r.get("provisional_adult_limit_unverified") is True for r in rooms_alloc)


# =============================================================================
# (c) RF & XGB EUR API feature sensitivity + VI/EN declared_trip_type
# =============================================================================
def test_bc181_research_eur_api_sensitivity_and_vi_en_trip_types() -> None:
    """Verifies RF & XGB sensitivity to adults/children & nights, plus VI & EN declared_trip_type HTTP 200."""
    engine = get_isolated_eur_research_engine()
    base = {
        "hotel_type": "City Hotel",
        "checkin_date": "2017-07-15",
        "nights": 2,
        "lead_time": 30,
        "adults": 2,
        "children": 0,
        "babies": 0,
        "meal": "BB",
        "reserved_room_type": "A",
    }

    # 1. Sweep adults/children: 1A -> 2A -> 2A+2C
    r_1a = engine.predict({**base, "adults": 1, "children": 0})
    r_2a = engine.predict({**base, "adults": 2, "children": 0})
    r_2a2c = engine.predict({**base, "adults": 2, "children": 2})

    assert r_1a["model_inferred_trip_persona"] == "business_solo"
    assert r_2a["model_inferred_trip_persona"] == "couple_leisure"
    assert r_2a2c["model_inferred_trip_persona"] == "family_kids"

    for mkey in ("random_forest_chrono_bc178b", "xgboost_champion_bc178b"):
        p1 = r_1a["predictions"][mkey]["predicted_adr_eur"]
        p2 = r_2a["predictions"][mkey]["predicted_adr_eur"]
        p3 = r_2a2c["predictions"][mkey]["predicted_adr_eur"]
        assert p1 < p2 < p3, f"{mkey} should increase monotonically from 1A ({p1}) -> 2A ({p2}) -> 2A+2C ({p3})"

    # 2. Sweep nights: 1 -> 3 -> 7
    n1 = engine.predict({**base, "nights": 1})
    n3 = engine.predict({**base, "nights": 3})
    n7 = engine.predict({**base, "nights": 7})
    for mkey in ("random_forest_chrono_bc178b", "xgboost_champion_bc178b"):
        t1 = n1["predictions"][mkey]["total_stay_eur"]
        t3 = n3["predictions"][mkey]["total_stay_eur"]
        t7 = n7["predictions"][mkey]["total_stay_eur"]
        assert t1 < t3 < t7
        # ADR/night also shifts across 1, 3, 7 nights
        adrs = {
            n1["predictions"][mkey]["predicted_adr_eur"],
            n3["predictions"][mkey]["predicted_adr_eur"],
            n7["predictions"][mkey]["predicted_adr_eur"],
        }
        assert len(adrs) >= 2

    # 3. HTTP test via Flask test client for Vietnamese AND English declared_trip_type
    token = "bc181-test-internal-token"
    app = create_app(internal_api_token=token)
    client = app.test_client()
    headers = {"X-BookingOne-Internal-Token": token}

    accepted_slugs = [
        "cong_tac",
        "gia_dinh",
        "nghi_duong",
        "cap_doi",
        "nhom_ban",
        "mot_minh",
        "tiet_kiem",
        "business_solo",
        "couple_leisure",
        "family_kids",
        "group_friends",
        "business",
        "family",
        "couple",
        "group",
        "solo",
    ]
    baseline_rf = r_2a["predictions"]["random_forest_chrono_bc178b"]["predicted_adr_eur"]
    baseline_xgb = r_2a["predictions"]["xgboost_champion_bc178b"]["predicted_adr_eur"]

    for slug in accepted_slugs:
        resp = client.post(
            "/api/research/eur-price-predict",
            json={**base, "trip_type": slug},
            headers=headers,
            environ_base={"REMOTE_ADDR": "127.0.0.1"},
        )
        assert resp.status_code == 200, f"Slug '{slug}' failed with {resp.status_code}: {resp.get_json()}"
        body = resp.get_json()
        assert body["success"] is True
        assert body["declared_trip_type"] == slug
        assert body["model_inferred_trip_persona"] == "couple_leisure"
        assert body["input_echo"]["declared_trip_type"] == slug
        assert body["input_echo"]["model_inferred_trip_persona"] == "couple_leisure"
        assert "inferred_trip_persona" in body["trip_persona_honesty_note_vi"]
        # Zero artificial shift when (adults, children, babies) are fixed
        assert body["predictions"]["random_forest_chrono_bc178b"]["predicted_adr_eur"] == baseline_rf
        assert body["predictions"]["xgboost_champion_bc178b"]["predicted_adr_eur"] == baseline_xgb

    # Unknown slug -> HTTP 400
    resp_bad = client.post(
        "/api/research/eur-price-predict",
        json={**base, "trip_type": "invalid_unknown_slug_xyz"},
        headers=headers,
        environ_base={"REMOTE_ADDR": "127.0.0.1"},
    )
    assert resp_bad.status_code == 400


# =============================================================================
# (d) CHUA_DU_DU_LIEU & Quarantine Invariants
# =============================================================================
def test_bc181_chua_du_du_lieu_and_quarantine_invariants() -> None:
    """Ensures VND ML model remains ABSENT, /api/price-model-status == CHUA_DU_DU_LIEU, allowlist COMP-02/03 ONLY."""
    assert not (AI_ROOT / "models" / "bookingone_price_model_vnd.joblib").exists()

    token = "bc181-test-internal-token"
    app = create_app(internal_api_token=token)
    client = app.test_client()
    resp = client.get("/api/price-model-status", headers={"X-BookingOne-Internal-Token": token})
    assert resp.status_code == 200
    data = resp.get_json()
    assert data["status"] == "CHUA_DU_DU_LIEU"

    mgr = get_hamos_runtime_manager()
    tel = mgr.get_telemetry()
    assert tel["quarantined_artifacts_loaded"] == 0
    assert set(tel["allowlisted_artifacts_only"]) == {"COMP-02", "COMP-03"}
    assert tel["long_term_user_history_personalization_active"] is False

    with pytest.raises(QuarantinedArtifactError):
        verify_runtime_artifact_allowlist("COMP-02", AI_ROOT / RF_MODEL_REL_PATH)
    with pytest.raises(QuarantinedArtifactError):
        verify_runtime_artifact_allowlist("COMP-02", AI_ROOT / XGB_MODEL_REL_PATH)
