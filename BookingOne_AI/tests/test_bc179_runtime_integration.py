"""
BC179 Wave 2 Runtime Integration Test Suite (`BookingOne_AI/tests/test_bc179_runtime_integration.py`).

Covers all audited Wave-1 -> Wave-2 contracts without touching or peeking at any holdout scenario:
1. `COMP-02` & `COMP-03` SHA-256-pinned runtime loader, `COMP-04..11` + VND model quarantine, and fail-open fallback.
2. `COMP-03` clause-level Vietnamese negation parser (`0%` Negated-FPR, idiom preservation, defect double-negation flip) & `0%` brand/city bias.
3. `GET/POST /api/similar-hotels` (`COMP-02` `lambda*=0.25` + `<=35 km` verified Haversine pool + nationwide fallback + `0` ML jargon).
4. `K_min..K_max` Pareto-B&B multi-room solver (`KS #1/#4` `8A -> K*=4`, `10A+2C -> K*=5`) & Theorem-1 supervised guest allocation (`0` child-only rooms).
5. Bijective multi-scope budget (`per_room_night`, `per_night_total`, `total_stay`) + configurable partner/system tax & fee + `S11` & `S12` fixes.
6. `W(trip_type)` simplex adaptive weights & 6-way `ablation_mode` execution via `/api/recommendations`.
7. `/api/service-recommendations` multi-room cart (`room_type_ids`), situational inference when `trip_type` is omitted, `default_selected=False`, `<=0.15` prior cap, `/api/health` telemetry, and `/api/price-model-status` `CHUA_DU_DU_LIEU` lock.
"""

from __future__ import annotations

import copy
import math
import os
import re
import sys
from datetime import date, timedelta
from pathlib import Path
from typing import Any, Dict

import pytest

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(CURRENT_DIR)
if PROJECT_ROOT not in sys.path:
    sys.path.insert(0, PROJECT_ROOT)

from src.api_goi_y import INTERNAL_API_TOKEN_HEADER, create_app
from src.bo_giai_to_hop_phong import (
    assign_guests_to_combo,
    compute_room_capacity,
    solve_hotel_room_combinations,
)
from src.goi_y_dich_vu import MAX_INTERNATIONAL_PRIOR_TIEBREAKER
from src.goi_y_ket_hop import (
    TRIP_TYPE_WEIGHT_PROFILES_BC179,
    VALID_ABLATION_MODES,
    HybridRoomRecommender,
)
from src.goi_y_theo_noi_dung import (
    ContentBasedRoomRecommender,
    get_system_tax_fee_config,
    load_bookingone_catalog_from_mysql,
    resolve_hotel_tax_fee_rates,
)
from src.hamos_runtime_bc179 import (
    COMP02_EXPECTED_SHA256,
    COMP02_LAMBDA_STAR,
    COMP03_EXPECTED_SHA256,
    HAMOS_ATTRIBUTION,
    MUTED_TOPIC_IDS,
    QUARANTINED_MODEL_FILENAMES,
    WHITELISTED_TOPIC_IDS,
    HamosRuntimeManager,
    QuarantinedArtifactError,
    assert_artifact_not_quarantined,
    get_hamos_runtime_manager,
)

TEST_INTERNAL_TOKEN = "bc179-pytest-internal-token"
FORBIDDEN_CUSTOMER_JARGON_RE = re.compile(
    r"\b(?:AI\s+gợi\s+ý|Hybrid|TF-IDF|NMF|Cosine|SVD|LSA|XGBoost)\b",
    flags=re.IGNORECASE,
)


def _future_stay_dates(offset_days: int = 10, nights: int = 2) -> tuple[str, str]:
    d_in = date.today() + timedelta(days=offset_days)
    d_out = d_in + timedelta(days=nights)
    return d_in.isoformat(), d_out.isoformat()


def _auth_headers() -> Dict[str, str]:
    return {INTERNAL_API_TOKEN_HEADER: TEST_INTERNAL_TOKEN}


def test_bc179_01_hamos_comp02_comp03_sha256_pinning_quarantine_and_fail_open(tmp_path: Path) -> None:
    mgr = get_hamos_runtime_manager()
    mgr.ensure_loaded()

    telem = mgr.get_telemetry()
    assert telem["attribution"] == HAMOS_ATTRIBUTION
    assert telem["retrained_at_runtime"] is False
    assert telem["comp02"]["loaded"] is True
    assert telem["comp02"]["sha256_verified"] is True
    assert telem["comp02"]["actual_sha256"] == COMP02_EXPECTED_SHA256
    assert telem["comp02"]["fallback_active"] is False
    assert telem["comp03"]["loaded"] is True
    assert telem["comp03"]["sha256_verified"] is True
    assert telem["comp03"]["actual_sha256"] == COMP03_EXPECTED_SHA256
    assert telem["comp03"]["fallback_active"] is False
    assert set(MUTED_TOPIC_IDS) == {2, 3, 4, 10, 11}
    assert set(WHITELISTED_TOPIC_IDS) == {0, 1, 5, 6, 7, 8, 9}

    # Root VND price ML model MUST remain strictly absent
    vnd_model_path = Path(PROJECT_ROOT) / "models" / "bookingone_price_model_vnd.joblib"
    assert not vnd_model_path.exists()

    # All quarantined COMP-04..COMP-11 & price/sentiment/retail CF models MUST be blocked
    assert len(QUARANTINED_MODEL_FILENAMES) >= 10
    for q_name in QUARANTINED_MODEL_FILENAMES:
        with pytest.raises(QuarantinedArtifactError):
            assert_artifact_not_quarantined(Path(PROJECT_ROOT) / "models" / "bc178b" / q_name)

    # Corrupt/mismatched SHA-256 or missing artifact MUST fail-open without crashing
    corrupt_c2 = tmp_path / "tfidf_lsa64_hospitality_bc178b.joblib"
    corrupt_c2.write_bytes(b"corrupted-payload-not-matching-sha256")
    missing_c3 = tmp_path / "hamos_vi_nmf_topics_bc178b.joblib"

    fb_mgr = HamosRuntimeManager(path_overrides={"COMP-02": corrupt_c2, "COMP-03": missing_c3})
    fb_mgr.ensure_loaded()
    fb_telem = fb_mgr.get_telemetry()
    assert fb_telem["comp02"]["loaded"] is False
    assert fb_telem["comp02"]["fallback_active"] is True
    assert fb_telem["comp03"]["loaded"] is False
    assert fb_telem["comp03"]["fallback_active"] is True

    fb_intent = fb_mgr.parse_vietnamese_soft_intent("Phòng yên tĩnh có ban công, không cần hồ bơi")
    assert 15 in fb_intent["positive_tiennghi_ids"] or 5 in fb_intent["positive_tiennghi_ids"]
    assert 2 not in fb_intent["positive_tiennghi_ids"]
    assert 2 in fb_intent["suppressed_tiennghi_ids"]


def test_bc179_02_comp03_negation_zero_fpr_and_zero_brand_bias() -> None:
    mgr = get_hamos_runtime_manager()

    # 1. Clause-level negation: 0% negated amenities leaked into positive_tiennghi_ids
    # Live MariaDB TIENNGHI IDs: #1 Wi-Fi, #2/#26 Hồ bơi, #8 Bữa sáng, #9 Phòng gia đình,
    # #10 Spa, #11 Gym, #15 Ban công, #16 Bồn tắm, #20 Bàn làm việc, #25 Quầy bar, #28 Khu vui chơi trẻ em
    neg_cases = [
        (
            "Phòng có ban công đẹp và ăn sáng ngon, không cần hồ bơi và không muốn bồn tắm",
            {8, 15},
            {2, 16},
        ),
        (
            "Cần wifi mạnh và bàn làm việc, bỏ qua spa, tránh gần quầy bar ồn và không cần phòng gym",
            {1, 20},
            {10, 11, 25},
        ),
        (
            "Đi gia đình cần khu vui chơi trẻ em và phòng gia đình rộng, miễn hồ bơi, ngoại trừ massage spa",
            {9, 28},
            {2, 10},
        ),
    ]
    for text, must_pos, must_neg in neg_cases:
        parsed = mgr.parse_vietnamese_soft_intent(text)
        pos_set = set(parsed["positive_tiennghi_ids"])
        sup_set = set(parsed["suppressed_tiennghi_ids"])
        assert must_pos.issubset(pos_set), f"Missing positive amenities for '{text}': got {pos_set}"
        assert pos_set.isdisjoint(must_neg), f"Negated FPR leak on '{text}': leaked {pos_set & must_neg}"
        assert must_neg.issubset(sup_set), f"Missing suppressed amenities on '{text}': got {sup_set}"

    # 2. Preserved Vietnamese idioms ('không gian', 'không khí', 'miễn phí') MUST NOT trigger false negation
    idiom_res = mgr.parse_vietnamese_soft_intent(
        "Thích không gian rộng rãi, không khí trong lành, có hồ bơi và wifi miễn phí"
    )
    assert {1, 2}.issubset(set(idiom_res["positive_tiennghi_ids"]))
    assert idiom_res["suppressed_tiennghi_ids"] == []

    # 3. Double-negation defect flip ('tránh ồn ào', 'không ồn') -> soundproofing (#5)
    quiet_res = mgr.parse_vietnamese_soft_intent("Muốn chỗ nghỉ tránh ồn ào, không ồn ban đêm")
    assert 5 in quiet_res["positive_tiennghi_ids"]
    assert 5 not in quiet_res["suppressed_tiennghi_ids"]

    # 4. Brand/city/boilerplate queries MUST produce 0% spurious topic triggers
    brand_probes = [
        "Khách sạn Mường Thanh Hà Nội",
        "Vinpearl Resort Phú Quốc",
        "Novotel Đà Nẵng Premier Han River",
        "FLC Quy Nhơn Bình Định",
        "Pullman Vũng Tàu",
        "InterContinental Nha Trang",
        "Tìm khách sạn tại Thành phố Hồ Chí Minh",
        "Chỗ nghỉ ở Đà Lạt Lâm Đồng",
        "Khách sạn trung tâm Sa Pa Lào Cai",
        "Đặt phòng khách sạn Hội An Quảng Nam",
        "Khách sạn Hạ Long Quảng Ninh",
        "Sheraton Saigon Quận 1",
    ]
    for probe in brand_probes:
        b_res = mgr.parse_vietnamese_soft_intent(probe)
        assert b_res["activated_topics"] == [], f"Brand/city probe triggered NMF topic on '{probe}': {b_res}"
        assert b_res["positive_tiennghi_ids"] == [], f"Brand/city probe triggered amenities on '{probe}': {b_res}"


def test_bc179_03_similar_hotels_endpoint_comp02_lambda_025_and_zero_jargon() -> None:
    app = create_app(internal_api_token=TEST_INTERNAL_TOKEN)
    client = app.test_client()

    # Unauthorized request must be blocked when internal token is configured
    unauth = client.get("/api/similar-hotels?hotel_id=1")
    assert unauth.status_code == 401

    resp_get = client.get("/api/similar-hotels?hotel_id=1&limit=4&max_distance_km=35", headers=_auth_headers())
    assert resp_get.status_code == 200
    body = resp_get.get_json()
    assert body["success"] is True
    assert body["hotel_id"] == 1
    assert "comp02" in str(body["model_used"]).lower()
    assert math.isclose(float(body["lambda_lsa"]), COMP02_LAMBDA_STAR, abs_tol=1e-6)
    assert body["attribution"] == HAMOS_ATTRIBUTION
    sims = body["similar_hotels"]
    assert 1 <= len(sims) <= 4
    for sh in sims:
        ks_id = int(sh["Ma_Khach_San"])
        assert ks_id != 1
        assert not (5 <= ks_id <= 50), f"Hidden demo hotel #{ks_id} leaked!"
        if not body["nationwide_fallback_used"] and sh["distance_km"] is not None:
            assert float(sh["distance_km"]) <= 35.0
        assert not FORBIDDEN_CUSTOMER_JARGON_RE.search(str(sh.get("reason_vi") or ""))
        for tag in sh.get("tags_vi", []):
            assert not FORBIDDEN_CUSTOMER_JARGON_RE.search(str(tag))

    # Tiny radius forces nationwide fallback cleanly
    resp_fb = client.post(
        "/api/similar-hotels",
        json={"hotel_id": 4, "limit": 4, "max_distance_km": 0.01},
        headers=_auth_headers(),
    )
    assert resp_fb.status_code == 200
    body_fb = resp_fb.get_json()
    assert body_fb["success"] is True
    assert body_fb["nationwide_fallback_used"] is True
    assert len(body_fb["similar_hotels"]) == 4


def test_bc179_04_pareto_bnb_solver_kmin_to_kmax_and_theorem1_zero_child_only_rooms() -> None:
    catalog = load_bookingone_catalog_from_mysql()
    cb = ContentBasedRoomRecommender(catalog_data=catalog)
    d_in, d_out = _future_stay_dates(offset_days=12, nights=1)

    by_hotel: Dict[int, list[Dict[str, Any]]] = {}
    for r in cb.rooms:
        ks = int(r["_ma_khach_san"])
        if ks not in (1, 4):
            continue
        ok, avg_g, stay_t, nb, _ = cb._check_room_prices(int(r["_ma_loai_phong"]), [d_in], 1, r["_gia"])
        assert ok is True
        av = cb.evaluate_room_availability(int(r["_ma_loai_phong"]), [d_in], 1)
        if not av["available"]:
            continue
        rc = dict(r)
        rc["_gia"] = avg_g
        rc["_one_room_stay_total"] = stay_t
        rc["_ton_phong_toi_thieu"] = av["min_available"]
        by_hotel.setdefault(ks, []).append(rc)

    # AUD-BC179-06 exact oracle targets: KS #1 & KS #4 for 8A (K*=4) and 10A+2C (K*=5)
    oracle_cases = [
        (1, 8, 0, 1716120.0, 4),
        (4, 8, 0, 6400000.0, 4),
        (1, 10, 2, 2145150.0, 5),
        (4, 10, 2, 8000000.0, 5),
    ]
    for ks_id, adults, children, expected_min_1n, expected_k in oracle_cases:
        combos, _ = solve_hotel_room_combinations(
            hotel_rooms=by_hotel[ks_id],
            adults=adults,
            children=children,
            rooms=None,
            rooms_mode="auto",
            nights=1,
            bookable=True,
        )
        assert len(combos) >= 1
        cheapest = min(combos, key=lambda x: float(x["stay_total_vnd"]))
        assert abs(float(cheapest["stay_total_vnd"]) - expected_min_1n) < 1.0
        assert int(cheapest["rooms_count"]) == expected_k
        # Theorem 1: 0 unsupervised child-only rooms
        slots = cheapest["guest_allocation"]["rooms"]
        assert len(slots) == expected_k
        assert sum(int(s["adults"]) for s in slots) == adults
        assert sum(int(s["children"]) for s in slots) == children
        assert all(int(s["adults"]) >= 1 for s in slots)

    # Direct Theorem-1 guard: K > adults (e.g. 2 adults + 2 children across 3 rooms) MUST be rejected!
    ok_bad, slots_bad = assign_guests_to_combo(
        adults=2,
        children=2,
        room_slots=[
            {"room_type_id": 1, "room_type_name": "Standard", "max_adults": 2, "eff_max_children": 1, "eff_total_cap": 3},
            {"room_type_id": 1, "room_type_name": "Standard", "max_adults": 2, "eff_max_children": 1, "eff_total_cap": 3},
            {"room_type_id": 1, "room_type_name": "Standard", "max_adults": 2, "eff_max_children": 1, "eff_total_cap": 3},
        ],
    )
    assert ok_bad is False and slots_bad == []

    # Across all verified-capacity rooms in catalog, 2 adults + 2 children in 2 rooms NEVER yields a 0-adult room
    verified_rooms = [r for r in cb.rooms if compute_room_capacity(r)["valid"]][:40]
    for r in verified_rooms:
        c_info = compute_room_capacity(r)
        slot = {
            "room_type_id": int(r["_ma_loai_phong"]),
            "room_type_name": str(r.get("Ten_Loai_Phong") or ""),
            "max_adults": int(c_info["max_adults"] or 0),
            "eff_max_children": int(c_info["eff_max_children"] or 0),
            "eff_total_cap": int(c_info["eff_total_cap"] or 0),
        }
        ok_2r, alloc_2r = assign_guests_to_combo(2, 2, [slot, slot])
        if ok_2r:
            assert all(s["adults"] >= 1 for s in alloc_2r)
            assert sum(s["children"] for s in alloc_2r) == 2


def test_bc179_05_multi_scope_budget_configurable_tax_s11_and_s12(monkeypatch: pytest.MonkeyPatch) -> None:
    catalog = load_bookingone_catalog_from_mysql()
    rec = HybridRoomRecommender(catalog_data=catalog)
    d_in, d_out = _future_stay_dates(offset_days=14, nights=2)

    # 1. Partner DOITAC VAT boundary trap on LP#1 (429,030 VND/night pre-tax; +10% VAT = 471,933 VND/night)
    res_pre_tax = rec.recommend(
        ngay_nhan=d_in,
        ngay_tra=d_out,
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=430000,
        strict_budget=True,
        budget_scope="per_room_night",
        budget_includes_tax=False,
        che_do="bookable",
        bookable_only=True,
    )
    assert len(res_pre_tax["goi_y"]) >= 1
    assert any(int(x["ma_loai_phong"]) == 1 for x in res_pre_tax["goi_y"])

    res_inc_tax = rec.recommend(
        ngay_nhan=d_in,
        ngay_tra=d_out,
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=430000,
        strict_budget=True,
        budget_scope="per_room_night",
        budget_includes_tax=True,
        che_do="bookable",
        bookable_only=True,
    )
    assert res_inc_tax["goi_y"] == []

    # 2. S11 Multi-scope zero-match relaxation in `total_stay` + `budget_includes_tax=True`
    res_s11 = rec.recommend(
        ngay_nhan=d_in,
        ngay_tra=d_out,
        so_nguoi_lon=4,
        so_tre_em=0,
        so_phong=2,
        rooms_mode="exact",
        ngan_sach=1500000,  # 2 rooms * 2 nights * 429,030 * 1.10 = 1,887,732 VND > 1,500,000 VND
        strict_budget=True,
        budget_scope="total_stay",
        budget_includes_tax=True,
        che_do="bookable",
        bookable_only=True,
    )
    assert res_s11["goi_y"] == []
    diag = res_s11["zero_match_diagnostics"]
    assert diag is not None
    relax_opts = diag["relaxation_suggestions"]
    budget_relax = next((r for r in relax_opts if r["id"] == "relax_budget_min"), None)
    assert budget_relax is not None
    step_b = float(budget_relax["adjust_params"]["budget"])
    assert step_b >= 1887732.0
    assert int(budget_relax["preview_match_count"]) >= 1

    # 3. Bijective equivalence across all 3 scopes for 2 rooms x 2 nights at 500,000 VND/room/night pre-tax
    ids_rn = [
        (x["ma_khach_san"], x["ma_loai_phong"], x["rooms_count"])
        for x in rec.recommend(
            ngay_nhan=d_in, ngay_tra=d_out, so_nguoi_lon=4, so_phong=2, rooms_mode="exact",
            ngan_sach=500000, strict_budget=True, budget_scope="per_room_night", che_do="bookable", bookable_only=True,
        )["goi_y"]
    ]
    ids_pnt = [
        (x["ma_khach_san"], x["ma_loai_phong"], x["rooms_count"])
        for x in rec.recommend(
            ngay_nhan=d_in, ngay_tra=d_out, so_nguoi_lon=4, so_phong=2, rooms_mode="exact",
            ngan_sach=1000000, strict_budget=True, budget_scope="per_night_total", che_do="bookable", bookable_only=True,
        )["goi_y"]
    ]
    ids_ts = [
        (x["ma_khach_san"], x["ma_loai_phong"], x["rooms_count"])
        for x in rec.recommend(
            ngay_nhan=d_in, ngay_tra=d_out, so_nguoi_lon=4, so_phong=2, rooms_mode="exact",
            ngan_sach=2000000, strict_budget=True, budget_scope="total_stay", che_do="bookable", bookable_only=True,
        )["goi_y"]
    ]
    assert len(ids_rn) >= 1 and ids_rn == ids_pnt == ids_ts

    # 4. S12 Reference-mode strict budget: priced reference rooms (Gia_Tham_Khao_VND > 0) exceeding ceiling MUST be filtered
    res_s12 = rec.recommend(
        ngay_nhan=d_in,
        ngay_tra=d_out,
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=900000,
        strict_budget=True,
        budget_scope="per_room_night",
        che_do="reference",
        include_conditional_fit=True,
        top_k=500,
    )
    for item in res_s12["goi_y"]:
        if item.get("gia_tham_khao_vnd") is not None:
            assert float(item["gia_tham_khao_vnd"]) <= 900000.0 + 1e-6

    # 5. Configurable system tax/fee via env (proving zero hardcoded 10% tax assumption!)
    monkeypatch.setenv("BOOKINGONE_DEFAULT_VAT_PCT", "8.0")
    monkeypatch.setenv("BOOKINGONE_DEFAULT_SERVICE_FEE_PCT", "5.0")
    sys_cfg = get_system_tax_fee_config()
    assert sys_cfg["default_vat_pct"] == 8.0
    assert sys_cfg["default_service_fee_pct"] == 5.0
    assert sys_cfg["default_total_tax_fee_pct"] == 13.0
    non_partner_rates = resolve_hotel_tax_fee_rates({"Ma_Doi_Tac": None}, sys_cfg)
    assert non_partner_rates["total_tax_fee_pct"] == 13.0


def test_bc179_06_trip_type_simplex_weights_and_6way_ablation_modes() -> None:
    for p_name, w_map in TRIP_TYPE_WEIGHT_PROFILES_BC179.items():
        assert set(w_map.keys()) == {"content", "price", "distance", "amenity"}
        assert math.isclose(sum(w_map.values()), 1.0, abs_tol=1e-6), f"Profile {p_name} does not sum to 1.0"
        assert all(v >= 0.0 for v in w_map.values())

    app = create_app(internal_api_token=TEST_INTERNAL_TOKEN)
    client = app.test_client()
    d_in, d_out = _future_stay_dates(offset_days=15, nights=2)

    # Differentiate trip_type profiles
    r_biz = client.post(
        "/api/recommendations",
        json={"checkin": d_in, "checkout": d_out, "adults": 2, "trip_type": "cong_tac", "dest_lat": 10.7725, "dest_lng": 106.6980},
        headers=_auth_headers(),
    ).get_json()
    r_sav = client.post(
        "/api/recommendations",
        json={"checkin": d_in, "checkout": d_out, "adults": 2, "trip_type": "tiet_kiem", "dest_lat": 10.7725, "dest_lng": 106.6980},
        headers=_auth_headers(),
    ).get_json()
    assert r_biz["configured_weights"]["distance"] > r_sav["configured_weights"]["distance"]
    assert r_sav["configured_weights"]["price"] > r_biz["configured_weights"]["price"]

    # Execute all 6 ablation_mode branches through the exact same production endpoint
    for mode_name in VALID_ABLATION_MODES:
        resp = client.post(
            "/api/recommendations",
            json={
                "checkin": d_in,
                "checkout": d_out,
                "adults": 2,
                "children": 0,
                "rooms_mode": "auto",
                "trip_type": "nghi_duong",
                "budget": 3000000,
                "budget_scope": "per_night_total",
                "budget_includes_tax": True,
                "soft_preferences": ["Ban công / view đẹp"],
                "free_text_intent": "Phòng yên tĩnh nghỉ dưỡng có ban công thoáng, không cần phòng gym",
                "ablation_mode": mode_name,
            },
            headers=_auth_headers(),
        )
        assert resp.status_code == 200, f"ablation_mode={mode_name} failed: {resp.get_data(as_text=True)}"
        payload = resp.get_json()
        assert payload["success"] is True
        assert payload["budget_scope_used"] == "per_night_total"
        assert payload["budget_includes_tax"] is True
        assert isinstance(payload["tax_fee_applied"], dict)
        rmu = payload["runtime_models_used"]
        assert rmu["ablation_mode"] == mode_name
        assert len(payload["recommendations"]) >= 1
        for rec_item in payload["recommendations"]:
            assert rec_item["vat_pct"] is not None
            assert rec_item["estimated_total_payable_vnd"] is not None
            assert not FORBIDDEN_CUSTOMER_JARGON_RE.search(str(rec_item.get("explanation_vi") or ""))
            for chip in rec_item.get("public_reasons", []):
                assert not FORBIDDEN_CUSTOMER_JARGON_RE.search(str(chip))


def test_bc179_07_service_recommendations_multiroom_cart_situational_inference_and_locks() -> None:
    app = create_app(internal_api_token=TEST_INTERNAL_TOKEN)
    client = app.test_client()
    d_in, d_out = _future_stay_dates(offset_days=18, nights=1)

    # 1. Suite LP#3 single-room cart: #96 Late Checkout is 100% included free (0 VND, 0 double-charge)
    r_suite = client.post(
        "/api/service-recommendations",
        json={"hotel_id": 1, "room_type_ids": [3], "adults": 2, "checkin": d_in, "checkout": d_out},
        headers=_auth_headers(),
    ).get_json()
    assert r_suite["success"] is True
    assert r_suite["default_selected"] is False
    inc_ids_suite = [int(s["service_id"]) for s in r_suite["included"]]
    rec_ids_suite = [int(s["service_id"]) for s in r_suite["ranked_services"]]
    assert 96 in inc_ids_suite
    assert 96 not in rec_ids_suite

    # 2. Mixed multi-room cart [1, 3] (1 Deluxe + 1 Suite = 2 rooms):
    # LP#3's #96 is disclosed in `included` at 0 VND, while any paid #96 option bills ONLY 1 payable room (LP#1)!
    r_mixed = client.post(
        "/api/service-recommendations",
        json={"hotel_id": 1, "room_type_ids": [1, 3], "adults": 4, "checkin": d_in, "checkout": d_out},
        headers=_auth_headers(),
    ).get_json()
    assert r_mixed["success"] is True
    assert r_mixed["default_selected"] is False
    assert any(int(s["service_id"]) == 96 and s["price_vnd"] == 0.0 for s in r_mixed["included"])
    paid_96 = [s for s in r_mixed["ranked_services"] if int(s["service_id"]) == 96]
    for s96 in paid_96:
        assert s96["default_selected"] is False
        # Unit for #96 is per_room; payable rooms must be 1 (only LP#1), NEVER 2!
        assert int(s96["unit_pricing"]["suggested_stay_quantity"]) == 1

    # Same anti-double-charge guarantee on KS #4 mixed cart [5, 6] (LP#6 includes #96)
    r_mixed_ks4 = client.post(
        "/api/service-recommendations",
        json={"hotel_id": 4, "room_type_ids": [5, 6], "adults": 4, "checkin": d_in, "checkout": d_out},
        headers=_auth_headers(),
    ).get_json()
    assert r_mixed_ks4["success"] is True
    assert any(int(s["service_id"]) == 96 and s["price_vnd"] == 0.0 for s in r_mixed_ks4["included"])

    # 3. Situational inference when trip_type is omitted + prior cap <= 0.15 + default_selected == False
    r_fam = client.post(
        "/api/service-recommendations",
        json={"hotel_id": 1, "room_type_id": 1, "adults": 2, "children": 2, "nights": 2},
        headers=_auth_headers(),
    ).get_json()
    assert r_fam["inferred_context"]["persona_id"] == "P1_FAMILY_KIDS"
    assert r_fam["inferred_context"]["auto_inferred"] is True

    r_long = client.post(
        "/api/service-recommendations",
        json={"hotel_id": 1, "room_type_id": 1, "adults": 2, "children": 0, "nights": 4},
        headers=_auth_headers(),
    ).get_json()
    assert r_long["inferred_context"]["persona_id"] == "P2_LONG_STAY"

    for item in r_long["ranked_services"] + r_long["recommended"] + r_long["other"] + r_long["included"]:
        assert item["default_selected"] is False
        assert float(item.get("prior_tiebreaker") or 0.0) <= MAX_INTERNATIONAL_PRIOR_TIEBREAKER + 1e-9

    # 4. Authenticated /api/health exposes bc179_runtime_models & /api/price-model-status stays CHUA_DU_DU_LIEU
    h_resp = client.get("/api/health", headers=_auth_headers()).get_json()
    assert h_resp["status"] == "healthy"
    assert "bc179_runtime_models" in h_resp
    assert h_resp["bc179_runtime_models"]["comp02"]["sha256_verified"] is True
    assert h_resp["bc179_runtime_models"]["comp03"]["sha256_verified"] is True

    pm_resp = client.get("/api/price-model-status", headers=_auth_headers()).get_json()
    assert pm_resp["readiness"] == "CHUA_DU_DU_LIEU"
    assert pm_resp["model_ready"] is False


def test_bc179_08_w3b_bounded_comp02_comp03_tiebreakers_and_s12_null_price_guard() -> None:
    """
    Wave 3B regression guards:
    1. COMP-03 NMF-inferred positive amenities are NEVER appended into explicit tien_nghi_mong_muon / S_amenity.
    2. COMP-03 positive tie-breaker is strictly <= +0.025 (and <= +0.010 under strict_budget=True or multi-room combo).
    3. COMP-03 negation suppression remains 100% active (0% Negated-FPR + -0.040 soft penalty on negated aspects).
    4. COMP-02 query-to-room semantic bonus is strictly <= +0.025.
    5. S12 strict_budget=True & max_price > 0 excludes null/non-positive price reference/directory hotels (e.g. ks:406).
    """
    catalog = load_bookingone_catalog_from_mysql()
    rec = HybridRoomRecommender(catalog_data=catalog)
    d_in, d_out = _future_stay_dates(offset_days=16, nights=2)

    # 1. Explicit S_amenity isolation: hybrid_fixed vs hybrid_plus_comp03 with rich narrative free_text_intent
    res_fixed = rec.recommend(
        ngay_nhan=d_in,
        ngay_tra=d_out,
        so_nguoi_lon=6,
        so_tre_em=0,
        so_phong=None,
        rooms_mode="auto",
        ngan_sach=1000000,
        strict_budget=True,
        budget_scope="per_room_night",
        free_text_intent="Đi nhóm bạn thích hồ bơi đẹp, spa thư giãn, bữa sáng ngon, không cần phòng gym",
        ablation_mode="hybrid_fixed",
        che_do="bookable",
        bookable_only=True,
        top_k=10,
    )
    res_c3 = rec.recommend(
        ngay_nhan=d_in,
        ngay_tra=d_out,
        so_nguoi_lon=6,
        so_tre_em=0,
        so_phong=None,
        rooms_mode="auto",
        ngan_sach=1000000,
        strict_budget=True,
        budget_scope="per_room_night",
        free_text_intent="Đi nhóm bạn thích hồ bơi đẹp, spa thư giãn, bữa sáng ngon, không cần phòng gym",
        ablation_mode="hybrid_plus_comp03",
        che_do="bookable",
        bookable_only=True,
        top_k=10,
    )
    assert len(res_fixed["goi_y"]) >= 1 and len(res_c3["goi_y"]) >= 1
    fixed_am_by_key = {
        (x["ma_khach_san"], x["ma_loai_phong"], x["rooms_count"]): x["diem_thanh_phan"]["amenity_score"]
        for x in res_fixed["goi_y"]
    }
    for x in res_c3["goi_y"]:
        k = (x["ma_khach_san"], x["ma_loai_phong"], x["rooms_count"])
        dtp = x["diem_thanh_phan"]
        if k in fixed_am_by_key:
            assert math.isclose(dtp["amenity_score"], fixed_am_by_key[k], abs_tol=1e-6), (
                f"COMP-03 leaked into S_amenity on {k}: {dtp['amenity_score']} vs {fixed_am_by_key[k]}"
            )
        # Under strict_budget=True / multi-room combo, COMP-03 positive bonus MUST be <= 0.010
        assert 0.0 <= float(dtp["comp03_pos_bonus"]) <= 0.010 + 1e-9
        assert float(dtp["comp03_neg_penalty"]) in (0.0, 0.04)

    # 2. Single-room non-strict-budget COMP-02 + COMP-03 caps (<= +0.025 each) & 0% Negated-FPR
    res_full = rec.recommend(
        ngay_nhan=d_in,
        ngay_tra=d_out,
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        rooms_mode="exact",
        free_text_intent="Phòng có ban công và ăn sáng ngon, không cần hồ bơi và không gần quầy bar",
        ablation_mode="context_aware_hybrid",
        che_do="bookable",
        bookable_only=True,
        top_k=10,
    )
    rmu_full = res_full["runtime_models_used"]
    assert 2 in rmu_full["comp03_suppressed_amenity_ids"]
    assert 25 in rmu_full["comp03_suppressed_amenity_ids"]
    assert 2 not in rmu_full["comp03_positive_amenity_ids"]
    assert 25 not in rmu_full["comp03_positive_amenity_ids"]
    for x in res_full["goi_y"]:
        dtp = x["diem_thanh_phan"]
        assert 0.0 <= float(dtp["comp02_bonus"]) <= 0.025 + 1e-9
        assert 0.0 <= float(dtp["comp03_pos_bonus"]) <= 0.025 + 1e-9

    # 3. S12 null-price reference/directory hotel guard under strict_budget=True & max_price > 0
    res_s12_strict = rec.recommend(
        ngay_nhan=d_in,
        ngay_tra=d_out,
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=1200000,
        strict_budget=True,
        budget_scope="per_room_night",
        che_do="reference",
        include_directory_hotels=True,
        include_conditional_fit=True,
        include_unknown_capacity=True,
        top_k=500,
    )
    for item in res_s12_strict["goi_y"]:
        assert int(item.get("ma_khach_san") or 0) != 406, "Null-price directory hotel ks:406 leaked under strict_budget=True!"
        eff_p = (
            item.get("gia_thuc_te_vnd")
            if item.get("gia_thuc_te_vnd") is not None
            else item.get("gia_tham_khao_vnd")
        )
        assert eff_p is not None and float(eff_p) > 0.0, f"Null/non-positive price item leaked: {item.get('ma_khach_san')}"
        assert float(eff_p) <= 1200000.0 + 1e-6
