"""
BC180 Final Closure Verification Suite (`WP1`, `WP2`, `WP3`, `WP7`, `WP8`).

Tests:
1. WP1 (`AUD-180-10`): Isolated localhost academic research EUR Price Prediction API (`RF + XGBoost`),
   exact `np.float32` dtype enforcement, localhost + token isolation, both relative & additive
   split-conformal 80%/90% intervals, zero VND/FX leakage, `CHUA_DU_DU_LIEU` + allowlist intact.
2. WP2 (`AUD-180-05`): `cho_xac_minh` / `tam_dung` rejected in `reference` mode (`NH03` LP#580 &
   `NH11` LP#273 0 FPs) + `PRIMARY_BED_ALTERNATIVES` OR semantics on `K == 1` & `K >= 2` (`NH17` LP#2!).
3. WP3 (`AUD-180-06`): `Adaptive Hybrid BC180` (default) + all 9 ablation modes + `extract_experiential_intent_tokens`
   + 4-way VI/EN/unaccented `COMP-03` intent classification (`indifferent=0.0`, `avoid=-0.04`,
   `soft_positive<=+0.020`, `hard_request_hints` confirmation chips ONLY).
4. WP7 (`AUD-180-07`): Unified Python Service Contract (`P1..P7` mapping, solo short-stay -> `cong_tac`,
   underscore `service_needs`, `service_budget==0` complimentary > NULL price, `cart_qty_by_lp` /
   `room_type_quantities` turnover & partial inclusion, `<= 0.15` prior cap, `default_selected=False`).
5. WP8 (`WP8-G3`): Defense-in-depth `loai_tru_toa_do_uoc_luong=True` guard in `tinh_khoang_cach.py`
   covering all 13 `Toa_Do_Uoc_Luong=1` hotel IDs (spotlight `#257` & `#265`).
"""

from __future__ import annotations

import datetime
import math
import os
import sys
from pathlib import Path

import pytest

AI_ROOT = Path(__file__).resolve().parent.parent
if str(AI_ROOT) not in sys.path:
    sys.path.insert(0, str(AI_ROOT))

from src.api_goi_y import create_app
from src.bo_giai_to_hop_phong import (
    PRIMARY_BED_ALTERNATIVES,
    evaluate_combo_bed_match,
    evaluate_single_room_bed_match,
)
from src.goi_y_dich_vu import (
    ServiceRecommender,
    infer_situational_trip_context,
    load_service_catalog_from_mysql,
)
from src.goi_y_ket_hop import (
    HybridRoomRecommender,
    normalize_ablation_mode,
)
from src.goi_y_theo_noi_dung import load_bookingone_catalog_from_mysql
from src.hamos_runtime_bc179 import (
    HamosRuntimeManager,
    QuarantinedArtifactError,
    extract_experiential_intent_tokens,
    get_hamos_runtime_manager,
    segment_vietnamese_negation_clauses,
    verify_runtime_artifact_allowlist,
)
from src.research_eur_price_api_bc180 import (
    RF_MODEL_REL_PATH,
    SCOPE_ISOLATION_STAMP,
    XGB_MODEL_REL_PATH,
    build_exact_eur_feature_frame,
    get_isolated_eur_research_engine,
)
from src.tinh_khoang_cach import (
    phan_loai_va_tinh_khoang_cach_khach_san,
    tinh_khoang_cach_danh_sach_khach_san,
)

ESTIMATED_13_HOTEL_IDS = [237, 244, 246, 249, 256, 257, 259, 265, 266, 268, 270, 272, 276]


def _future_dates(offset_days: int = 20, nights: int = 2) -> tuple[str, str]:
    ci = datetime.date.today() + datetime.timedelta(days=offset_days)
    co = ci + datetime.timedelta(days=nights)
    return ci.isoformat(), co.isoformat()


# =============================================================================
# WP1: Isolated Localhost Academic Research EUR Price Prediction (RF + XGBoost)
# =============================================================================
def test_wp1_research_eur_price_api_exact_float32_and_strict_isolation() -> None:
    assert (AI_ROOT / XGB_MODEL_REL_PATH).is_file()
    assert (AI_ROOT / RF_MODEL_REL_PATH).is_file()
    assert not (AI_ROOT / "models" / "bookingone_price_model_vnd.joblib").exists()

    # Customer recommender allowlist MUST reject both EUR research models!
    with pytest.raises(QuarantinedArtifactError):
        verify_runtime_artifact_allowlist("COMP-02", AI_ROOT / RF_MODEL_REL_PATH)
    with pytest.raises(QuarantinedArtifactError):
        verify_runtime_artifact_allowlist("COMP-02", AI_ROOT / XGB_MODEL_REL_PATH)

    # Exact float32 dtype & arrival_month_cat verification
    X_df, echo = build_exact_eur_feature_frame({
        "adults": 2,
        "children": 1,
        "nights": 3,
        "checkin_date": "2026-07-17",
        "trip_type": "couple_leisure",
        "hotel_type": "Resort Hotel",
    })
    assert echo["arrival_month_cat"] == "M07"
    assert echo["out_of_period_year_clamped"] is True
    assert echo["effective_model_arrival_year"] == 2017
    assert echo["declared_trip_type"] == "couple_leisure"
    assert echo["model_inferred_trip_persona"] == "family_kids"
    assert "lead_time" in echo["imputed_defaults_applied"]
    assert echo["imputed_defaults_applied"]["lead_time"] == 40
    for num_c in ("lead_time", "arrival_year", "total_nights", "adults", "children", "weekend_night_ratio"):
        assert str(X_df[num_c].dtype) == "float32"

    # Flask HTTP endpoint tests (localhost + internal token isolation)
    token = "bc180-test-internal-token"
    app = create_app(internal_api_token=token)
    client = app.test_client()

    payload = {
        "adults": 2,
        "children": 0,
        "nights": 3,
        "checkin_date": "2017-07-15",
        "hotel_type": "Resort Hotel",
        "reserved_room_type": "A",
        "meal": "BB",
        "trip_type": "couple_leisure",
    }

    # Non-localhost remote_addr -> 403
    r_nonlocal = client.post(
        "/api/research/eur-price-predict",
        json=payload,
        headers={"X-BookingOne-Internal-Token": token},
        environ_base={"REMOTE_ADDR": "203.0.113.42"},
    )
    assert r_nonlocal.status_code == 403
    assert r_nonlocal.get_json()["error_code"] == "localhost_only_research_endpoint"

    # External X-Forwarded-For -> 403
    r_fwd = client.post(
        "/api/research/eur-price-predict",
        json=payload,
        headers={"X-BookingOne-Internal-Token": token, "X-Forwarded-For": "198.51.100.9"},
        environ_base={"REMOTE_ADDR": "127.0.0.1"},
    )
    assert r_fwd.status_code == 403

    # Missing auth token -> 401
    r_unauth = client.post(
        "/api/research/eur-price-predict",
        json=payload,
        environ_base={"REMOTE_ADDR": "127.0.0.1"},
    )
    assert r_unauth.status_code == 401

    # Valid localhost + token -> 200 with BOTH RF & XGBoost + Relative & Additive Conformal Intervals
    r_ok = client.post(
        "/api/research/eur-price-predict",
        json=payload,
        headers={"X-BookingOne-Internal-Token": token},
        environ_base={"REMOTE_ADDR": "127.0.0.1"},
    )
    assert r_ok.status_code == 200
    body = r_ok.get_json()
    assert body["success"] is True
    assert body["scope_isolation_stamp"] == SCOPE_ISOLATION_STAMP
    assert body["currency"] == "EUR"
    assert body["usable_for_vietnam_vnd"] is False
    assert body["affects_vietnam_ranking_or_checkout"] is False
    assert "vnd_equivalent" not in body and "fx_rate" not in body
    assert "Bồ Đào Nha" in body["domain_disclaimer_vi"]
    assert body["feature_dtype_verification"]["numeric_float32_count"] == 16

    for mkey in ("xgboost_champion_bc178b", "random_forest_chrono_bc178b"):
        pred = body["predictions"][mkey]
        assert pred["predicted_adr_eur"] > 0.0
        assert math.isclose(pred["total_stay_eur"], round(pred["predicted_adr_eur"] * 3, 2), abs_tol=0.05)
        for interval_k in (
            "conformal_80pct_additive_eur",
            "conformal_90pct_additive_eur",
            "conformal_80pct_relative_eur",
            "conformal_90pct_relative_eur",
        ):
            lo, hi = pred[interval_k]
            assert 0.0 <= lo <= pred["predicted_adr_eur"] <= hi

    # Customer /api/price-model-status stays locked at CHUA_DU_DU_LIEU & allowlist untouched
    r_st = client.get("/api/price-model-status", headers={"X-BookingOne-Internal-Token": token})
    assert r_st.status_code == 200
    assert r_st.get_json()["readiness"] == "CHUA_DU_DU_LIEU"

    telem = get_hamos_runtime_manager().get_telemetry()
    assert telem["allowlisted_artifacts_only"] == ["COMP-02", "COMP-03"]
    assert telem["quarantined_artifacts_loaded"] == 0
    assert telem["long_term_user_history_personalization_active"] is False


# =============================================================================
# WP2: Close 100% of 2 FPs (`cho_xac_minh` in reference) & NH17 Bed-OR Fix
# =============================================================================
def test_wp2_primary_bed_alternatives_or_semantics_unit_and_live_nh03_nh11_nh17() -> None:
    assert {"single", "double", "queen", "king", "twin", "bunk"} == set(PRIMARY_BED_ALTERNATIVES)

    # K == 1: ['double', 'king'] -> OR semantics matches LP#2 (double primary)
    lp2_prof = {
        "bed_tags": ["double", "multi_bed", "single", "twin"],
        "primary_bed_tags": ["double"],
        "total_physical_beds": 2,
    }
    ok_or, sc_or = evaluate_single_room_bed_match(lp2_prof, ["double", "king"])
    assert ok_or is True and sc_or == 1.0

    # Structural modifier retains AND semantics: ['double', 'king', 'connecting'] MUST fail without connecting
    ok_and, sc_and = evaluate_single_room_bed_match(lp2_prof, ["double", "king", "connecting"])
    assert ok_and is False and sc_and < 1.0

    # K == 2: ['double', 'king'] satisfied when each room matches any primary alternative
    r_double = {"_bed_profile": lp2_prof}
    r_king = {"_bed_profile": {"bed_tags": ["king"], "primary_bed_tags": ["king"], "total_physical_beds": 1}}
    ok_k2_same, _ = evaluate_combo_bed_match([(r_double, 2)], ["double", "king"], 4)
    ok_k2_mix, _ = evaluate_combo_bed_match([(r_double, 1), (r_king, 1)], ["double", "king"], 4)
    assert ok_k2_same is True and ok_k2_mix is True

    # Live catalog tests for NH03 (LP#580 cho_xac_minh rejected), NH11 (LP#273 cho_xac_minh rejected), NH17 (LP#2 returned!)
    catalog = load_bookingone_catalog_from_mysql()
    rec = HybridRoomRecommender(catalog_data=catalog)

    # NH03: Nha Trang, Khách sạn, 6A, 2 rooms, reference -> LP#580 MUST NOT appear
    res_nh03 = rec.recommend(
        tinh_thanh="Nha Trang",
        loai_hinh="Khách sạn",
        so_nguoi_lon=6,
        so_tre_em=0,
        so_phong=2,
        rooms_mode="exact",
        che_do="reference",
        bookable_only=False,
        top_k=20,
    )
    assert res_nh03["hop_le"] is True
    for it in res_nh03["goi_y"]:
        alloc_ids = [int(a["room_type_id"]) for a in (it.get("rooms_allocated") or [])]
        assert 580 not in alloc_ids, f"Unverified cho_xac_minh LP#580 leaked into NH03: {it}"

    # NH11: Cần Thơ, 2A, 1 room, req Wifi+Nhà hàng, reference -> LP#273 MUST NOT appear
    res_nh11 = rec.recommend(
        tinh_thanh="Cần Thơ",
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        tien_nghi_bat_buoc=["Wifi miễn phí", "Nhà hàng"],
        tien_nghi_mong_muon=["Hồ bơi", "Bữa sáng"],
        trip_description="khách sạn 5 sao Cần Thơ view sông tiện nghi cao cấp có hồ bơi và bữa sáng, không cần thuê xe đạp",
        che_do="reference",
        bookable_only=False,
        top_k=20,
    )
    nh11_lps = [int(x["ma_loai_phong"]) for x in res_nh11["goi_y"] if x.get("ma_loai_phong")]
    assert 273 not in nh11_lps, f"Unverified cho_xac_minh LP#273 leaked into NH11: {nh11_lps}"
    assert set([218, 217, 272, 274, 275]).issubset(set(nh11_lps))

    # NH17: TP.HCM, 1A, 1 room, bed_types=['double', 'king'], bed_mode='required', budget=1.6M -> LP#2 MUST be returned!
    d_in, d_out = _future_dates(offset_days=30, nights=6)
    res_nh17 = rec.recommend(
        ngay_nhan=d_in,
        ngay_tra=d_out,
        tinh_thanh="TP. Hồ Chí Minh",
        so_nguoi_lon=1,
        so_tre_em=0,
        so_phong=1,
        bed_types=["double", "king"],
        bed_mode="required",
        ngan_sach=1600000,
        budget_scope="per_room_night",
        strict_budget=True,
        che_do="bookable",
        bookable_only=True,
        top_k=10,
    )
    nh17_lps = [int(x["ma_loai_phong"]) for x in res_nh17["goi_y"] if x.get("ma_loai_phong")]
    assert 2 in nh17_lps, f"NH17 failed to return LP#2 with bed_types=['double', 'king']: {res_nh17.get('ma_loi')}"


# =============================================================================
# WP3: Adaptive Hybrid BC180 + 9 Ablation Modes + 4-Way VI/EN/Unaccented COMP-03
# =============================================================================
def test_wp3_4way_intent_unaccented_en_and_adaptive_hybrid_9_ablation_modes() -> None:
    mgr = HamosRuntimeManager()

    # 1. Pure filter-echo NH18 & geo-shell Cam Ranh / Mũi Né -> 0 experiential tokens, 0 false NMF triggers
    exp_nh18 = extract_experiential_intent_tokens(
        "căn hộ dịch vụ lưu trú dài ngày 7 đêm gần tòa nhà Landmark 81 cho 2 người lớn"
    )
    assert exp_nh18["has_substantive_experiential_intent"] is False
    c3_geo = mgr.parse_vietnamese_soft_intent("chỗ nghỉ gần trung tâm Đà Nẵng Nha Trang Phú Quốc Cam Ranh Mũi Né")
    assert c3_geo["nmf_used"] is False
    assert c3_geo["positive_tiennghi_ids"] == []

    # 2. Rich experiential NH11 -> substantive experiential intent == True
    exp_nh11 = extract_experiential_intent_tokens(
        "khách sạn 5 sao Cần Thơ view sông tiện nghi cao cấp có hồ bơi và bữa sáng, không cần thuê xe đạp"
    )
    assert exp_nh11["has_substantive_experiential_intent"] is True

    # 3. Unaccented Vietnamese indifferent vs positive
    c3_unacc = mgr.parse_vietnamese_soft_intent("khong can ho boi, yen tinh, an sang")
    assert set(c3_unacc["indifferent_amenity_ids"]) == {2, 26}
    assert c3_unacc["explicit_avoid_amenity_ids"] == []
    assert {5, 8}.issubset(set(c3_unacc["positive_tiennghi_ids"]))
    assert 2 not in c3_unacc["positive_tiennghi_ids"]

    # 4. Unaccented Vietnamese explicit avoid ("khong muon quan bar") -> avoid #25, NEVER positive!
    c3_unacc_bar = mgr.parse_vietnamese_soft_intent("khong muon quan bar")
    assert 25 in c3_unacc_bar["explicit_avoid_amenity_ids"]
    assert 25 not in c3_unacc_bar["positive_tiennghi_ids"]

    # 5. English negation ("no bar, avoid noise") -> avoid #25, flip noise -> #5 positive!
    c3_en = mgr.parse_vietnamese_soft_intent("no bar, avoid noise")
    assert 25 in c3_en["explicit_avoid_amenity_ids"]
    assert 25 not in c3_en["positive_tiennghi_ids"]
    assert 5 in c3_en["positive_tiennghi_ids"]

    # 6. Mixed avoid + indifferent in single sentence ("không lấy spa và không cần phòng gym")
    seg_mix = segment_vietnamese_negation_clauses("không lấy spa và không cần phòng gym nhưng cần gần biển và bữa sáng")
    assert 10 in seg_mix["avoid_tiennghi_ids"]
    assert 11 in seg_mix["indifferent_tiennghi_ids"]
    assert 11 not in seg_mix["avoid_tiennghi_ids"]

    # 7. Class 4 explicit hard request hint -> confirmation chip ONLY (auto_applied_to_sql == False)
    c3_hard = mgr.parse_vietnamese_soft_intent("bắt buộc có hồ bơi và gần biển")
    assert 2 in c3_hard["explicit_hard_request_hints"]
    assert any(ch["amenity_id"] == 2 and ch["auto_applied_to_sql"] is False for ch in c3_hard["hard_requirement_confirmation_chips"])

    # 8. Default ablation mode is adaptive_hybrid + all 9 modes execute via /api/recommendations
    assert normalize_ablation_mode(None) == "adaptive_hybrid"
    nine_modes = [
        "sql_filter",
        "content_based",
        "hybrid_bc178a",
        "hybrid_bc179",
        "hybrid_fixed",
        "hybrid_plus_comp02",
        "hybrid_plus_comp03",
        "hybrid_plus_both",
        "adaptive_hybrid",
    ]
    app = create_app(internal_api_token="bc180-w3-tok")
    client = app.test_client()
    d_in, d_out = _future_dates(offset_days=22, nights=2)
    for m in nine_modes:
        resp = client.post(
            "/api/recommendations",
            json={
                "checkin": d_in,
                "checkout": d_out,
                "adults": 2,
                "rooms": 1,
                "bookable_only": True,
                "free_text_intent": "không cần hồ bơi, phòng yên tĩnh có bữa sáng",
                "ablation_mode": m,
                "top_k": 5,
            },
            headers={"X-BookingOne-Internal-Token": "bc180-w3-tok"},
        )
        assert resp.status_code == 200, f"Mode {m} failed: {resp.get_data(as_text=True)}"
        body = resp.get_json()
        assert body["runtime_models_used"]["ablation_mode"] == m
        if m == "adaptive_hybrid":
            # Indifferent "không cần hồ bơi" MUST have 0.0 penalty and 2 in indifferent_amenity_ids!
            assert 2 in body["runtime_models_used"]["comp03_indifferent_amenity_ids"]
            for rec_it in body["recommendations"]:
                assert float(rec_it["comp03_neg_penalty"]) == 0.0
                assert float(rec_it["comp02_bonus"]) + float(rec_it["comp03_pos_bonus"]) <= 0.020 + 1e-6

    # 9. Adaptive Hybrid pure filter-echo bypass (NH18 -> 0 ML noise!)
    resp_nh18 = client.post(
        "/api/recommendations",
        json={
            "checkin": d_in,
            "checkout": d_out,
            "city": "TP. Hồ Chí Minh",
            "property_type": "Căn hộ",
            "adults": 2,
            "rooms": 1,
            "mode": "reference",
            "bookable_only": False,
            "trip_description": "căn hộ dịch vụ lưu trú dài ngày 7 đêm gần tòa nhà Landmark 81 cho 2 người lớn",
            "ablation_mode": "adaptive_hybrid",
            "top_k": 5,
        },
        headers={"X-BookingOne-Internal-Token": "bc180-w3-tok"},
    )
    assert resp_nh18.status_code == 200
    body_nh18 = resp_nh18.get_json()
    assert body_nh18["runtime_models_used"]["adaptive_regime"] == "regime_a_structured_bypass"
    assert body_nh18["runtime_models_used"]["has_substantive_experiential_intent"] is False
    for rec_it in body_nh18["recommendations"]:
        assert float(rec_it["comp02_bonus"]) == 0.0
        assert float(rec_it["comp03_pos_bonus"]) == 0.0


# =============================================================================
# WP7: Unified Python Service Contract (`goi_y_dich_vu.py`)
# =============================================================================
def test_wp7_unified_service_contract_personas_needs_zero_budget_and_cart_qty() -> None:
    # 1. Canonical P1..P7 slug mapping
    assert infer_situational_trip_context("P1_gia_dinh", 2, 1, 2, 1)["trip_type_resolved"] == "gia_dinh"
    assert infer_situational_trip_context("P2_cong_tac", 1, 0, 2, 1)["trip_type_resolved"] == "cong_tac"
    assert infer_situational_trip_context("P3_cap_doi", 2, 0, 2, 1)["trip_type_resolved"] == "cap_doi"
    assert infer_situational_trip_context("P4_di_theo_nhom", 6, 0, 2, 2)["trip_type_resolved"] == "nhom_ban"
    assert infer_situational_trip_context("P5_uu_tien_tiet_kiem", 2, 0, 2, 1)["trip_type_resolved"] == "mot_minh"
    assert infer_situational_trip_context("P6_nghi_duong", 2, 0, 2, 1)["trip_type_resolved"] == "nghi_duong"
    assert infer_situational_trip_context("P7_luu_tru_dai_ngay", 2, 0, 6, 1)["trip_type_resolved"] == "luu_tru_dai_ngay"

    # 2. Solo short-stay without checkin -> cong_tac (PHP parity on NHS04!)
    solo_ctx = infer_situational_trip_context(None, so_nguoi_lon=1, so_tre_em=0, so_dem=2, so_phong=1, ngay_nhan=None)
    assert solo_ctx["persona_id"] == "P3_WEEKDAY_SHORT"
    assert solo_ctx["trip_type_resolved"] == "cong_tac"

    # 3. Live catalog checks: NHS06 (KS#202 Salinda, service_budget=0 -> complimentary #79 beats NULL-priced #78!)
    svc_cat = load_service_catalog_from_mysql()
    svc_rec = ServiceRecommender(service_catalog=svc_cat)
    res_nhs06 = svc_rec.recommend_services(
        ma_khach_san=202,
        so_nguoi_lon=2,
        so_tre_em=0,
        so_dem=2,
        ngan_sach_dich_vu=0,
        loai_chuyen_di="P5_uu_tien_tiet_kiem",
        nhu_cau_dich_vu=["dua_don_san_bay", "mien_phi"],
        top_k=5,
    )
    assert res_nhs06["hop_le"] is True
    ranked_06 = res_nhs06["goi_y_dich_vu"]
    assert len(ranked_06) >= 1
    assert int(ranked_06[0]["ma_dich_vu"]) == 79, f"Expected complimentary #79 top-1 on budget=0, got {ranked_06[0]}"
    assert ranked_06[0]["default_selected"] is False
    assert float(ranked_06[0]["prior_tiebreaker_applied"]) <= 0.15 + 1e-9

    # 4. Underscore service_needs normalization ('hoi_hop', 'giat_ui') + cart_qty_by_lp via HTTP
    res_needs = svc_rec.recommend_services(
        ma_khach_san=168,
        so_nguoi_lon=1,
        so_tre_em=0,
        so_dem=2,
        nhu_cau_dich_vu=["hoi_hop"],
        top_k=5,
    )
    assert res_needs["hop_le"] is True
    assert any(float(x["diem_thanh_phan"]["need_score"]) >= 0.95 for x in res_needs["goi_y_dich_vu"])

    # 5. room_type_quantities / cart_qty_by_lp accepted on /api/service-recommendations
    app = create_app(internal_api_token="bc180-w7-tok")
    client = app.test_client()
    r_svc = client.post(
        "/api/service-recommendations",
        json={
            "hotel_id": 1,
            "room_type_quantities": {"1": 1, "3": 1},
            "adults": 4,
            "nights": 2,
            "service_needs": ["giat_ui"],
            "top_k": 5,
        },
        headers={"X-BookingOne-Internal-Token": "bc180-w7-tok"},
    )
    assert r_svc.status_code == 200
    body_svc = r_svc.get_json()
    assert body_svc["success"] is True
    svc_items = body_svc.get("services") or body_svc.get("recommended") or []
    assert len(svc_items) >= 1
    for s_it in svc_items:
        assert s_it["default_selected"] is False


# =============================================================================
# WP8 (`WP8-G3`): Defense-in-Depth Estimated Coordinate Guard (`tinh_khoang_cach.py`)
# =============================================================================
def test_wp8_estimated_coordinate_guard_all_13_ids_including_257_and_265() -> None:
    hotels = [
        {
            "Ma_Khach_San": 1,
            "Ten_Khach_San": "Exact Verified Hotel",
            "Vi_Do": 10.7769,
            "Kinh_Do": 106.7009,
            "Toa_Do_Uoc_Luong": 0,
        }
    ]
    for est_id in ESTIMATED_13_HOTEL_IDS:
        hotels.append({
            "Ma_Khach_San": est_id,
            "Ten_Khach_San": f"Estimated Hotel #{est_id}",
            "Vi_Do": 10.7769,  # identical coords to destination -> would be 0.0 km if unguarded!
            "Kinh_Do": 106.7009,
            "Toa_Do_Uoc_Luong": 1,
        })

    # Default loai_tru_toa_do_uoc_luong=True MUST exclude ALL 13 estimated-coord hotels (#257, #265, etc.)
    valid_list = tinh_khoang_cach_danh_sach_khach_san(10.7769, 106.7009, hotels, ban_kinh_toi_da_km=10.0)
    valid_ids = [h["Ma_Khach_San"] for h in valid_list]
    assert valid_ids == [1]
    for est_id in ESTIMATED_13_HOTEL_IDS:
        assert est_id not in valid_ids

    # Detailed classification reports exact ma_loi='estimated_coordinates_excluded' for all 13
    cls_res = phan_loai_va_tinh_khoang_cach_khach_san(10.7769, 106.7009, hotels)
    assert cls_res["so_khach_san_hop_le"] == 1
    assert cls_res["so_khach_san_bo_qua"] == len(ESTIMATED_13_HOTEL_IDS)
    skipped_by_id = {h["Ma_Khach_San"]: h for h in cls_res["danh_sach_bo_qua"]}
    assert 257 in skipped_by_id and skipped_by_id[257]["ma_loi"] == "estimated_coordinates_excluded"
    assert 265 in skipped_by_id and skipped_by_id[265]["ma_loi"] == "estimated_coordinates_excluded"
