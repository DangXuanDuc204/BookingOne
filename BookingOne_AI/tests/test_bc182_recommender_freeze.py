"""
BC182 Recommender Freeze Verification Suite (Wave 2 — Python AI).

Tests:
1. Unit tests for `classify_room_capacity_fit()` `conditional_extra_bed`:
   - LP#610 (5A, 2C, 6T, Cho_Phep_Giuong_Phu=1) for 5A+2C -> CONDITIONAL_FIT (`conditional_extra_bed`, allow_instant_booking=False).
   - LP#607 (4A, 2C, 4T, Cho_Phep_Giuong_Phu=1) for 4A+1C and 3A+2C -> CONDITIONAL_FIT (`conditional_extra_bed`).
   - LP#6 (3A, 2C, 4T, eb=1) & LP#606 (3A, 2C, 4T, eb=1) strictly remain NOT_FIT (adult limit never exceeded).
   - Room without extra bed (Cho_Phep_Giuong_Phu=0) or exceeding eff_c remains strictly NOT_FIT.
2. Live MariaDB BF10 (`LP#610`, 5A+2C, Đà Nẵng):
   - Admitted as CONDITIONAL_FIT (`conditional_extra_bed`), `allow_instant_booking=False`,
     `guest_allocation['rooms']` conserves 5A+2C (0 lost guests), clear Vietnamese extra-bed reason,
     `LP#5`/`LP#6` strictly rejected.
3. Live MariaDB BF09 (`LP#607`, 4A+1C and 3A+2C, TP.HCM):
   - 4A+1C returns `[LP#608 (VERIFIED_FIT), LP#607 (CONDITIONAL_FIT)]` with strict tier ordering & 0 forbidden rooms.
   - 3A+2C admits `LP#607` as `CONDITIONAL_FIT` (`conditional_extra_bed`) with full 3A+2C guest conservation.
4. Strict Bookable Mode (`include_conditional_fit=False`):
   - `conditional_extra_bed` rooms (`LP#610` for 5A+2C, `LP#607` for 4A+1C) are strictly rejected.
5. Live MariaDB BF17 Explicit Avoid Clauses in `adaptive_hybrid`:
   - "tránh quầy bar và tránh hồ bơi ồn ào" in Huế -> 0 avoid-violating rooms in Top-3.
   - Clean rooms (Mường Thanh `LP#471..474`) outrank Saigon Morin (`LP#184`/`LP#183`).
   - Scaled avoid penalty (`0.09` for 2 distinct hits `#2` & `#25`, `0.06` for 1 hit) & excluded avoided IDs from `amenity_score`.
   - Tie-band anchored on `base_hybrid_score - comp03_neg_penalty` so clean rooms receive `comp03_pos_bonus`.
   - `hybrid_fixed` remains untouched.
"""

from __future__ import annotations

import sys
from pathlib import Path
from typing import Any, Dict, List

import pytest

AI_ROOT = Path(__file__).resolve().parent.parent
if str(AI_ROOT) not in sys.path:
    sys.path.insert(0, str(AI_ROOT))

from src.api_goi_y import create_app
from src.bo_giai_to_hop_phong import (
    CAPACITY_CONDITIONAL_FIT,
    CAPACITY_NOT_FIT,
    CAPACITY_VERIFIED_FIT,
    classify_room_capacity_fit,
)
from src.goi_y_ket_hop import HybridRoomRecommender
from src.goi_y_theo_noi_dung import (
    ContentBasedRoomRecommender,
    load_bookingone_catalog_from_mysql,
)


@pytest.fixture(scope="module")
def live_recommender() -> HybridRoomRecommender:
    catalog = load_bookingone_catalog_from_mysql()
    return HybridRoomRecommender(catalog)


BC182_TEST_TOKEN = "bc182-test-internal-token"


@pytest.fixture(scope="module")
def api_client():
    app = create_app(internal_api_token=BC182_TEST_TOKEN)
    app.config["TESTING"] = True
    return app.test_client()


# =============================================================================
# 1. Unit Tests: classify_room_capacity_fit() conditional_extra_bed
# =============================================================================

def test_bc182_classify_conditional_extra_bed_unit() -> None:
    lp610 = {
        "Ma_Loai_Phong": 610,
        "So_Nguoi_Lon_Toi_Da": 5,
        "So_Tre_Em_Toi_Da": 2,
        "Tong_Suc_Chua_Toi_Da": 6,
        "Cho_Phep_Giuong_Phu": 1,
        "Phi_Giuong_Phu": 500000.0,
    }
    lp607 = {
        "Ma_Loai_Phong": 607,
        "So_Nguoi_Lon_Toi_Da": 4,
        "So_Tre_Em_Toi_Da": 2,
        "Tong_Suc_Chua_Toi_Da": 4,
        "Cho_Phep_Giuong_Phu": 1,
        "Phi_Giuong_Phu": 350000.0,
    }
    lp6 = {
        "Ma_Loai_Phong": 6,
        "So_Nguoi_Lon_Toi_Da": 3,
        "So_Tre_Em_Toi_Da": 2,
        "Tong_Suc_Chua_Toi_Da": 4,
        "Cho_Phep_Giuong_Phu": 1,
        "Phi_Giuong_Phu": 300000.0,
    }
    lp606 = {
        "Ma_Loai_Phong": 606,
        "So_Nguoi_Lon_Toi_Da": 3,
        "So_Tre_Em_Toi_Da": 2,
        "Tong_Suc_Chua_Toi_Da": 4,
        "Cho_Phep_Giuong_Phu": 1,
        "Phi_Giuong_Phu": 300000.0,
    }
    no_eb = dict(lp610, Cho_Phep_Giuong_Phu=0)
    low_child = dict(lp607, So_Tre_Em_Toi_Da=1)

    # LP#610 5A+2C -> CONDITIONAL_FIT (conditional_extra_bed)
    r610 = classify_room_capacity_fit(lp610, adults=5, children=2, rooms=1)
    assert r610["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
    assert r610["reason_code"] == "conditional_extra_bed"
    assert r610["allow_instant_booking"] is False
    assert r610["extra_bed_required"] is True
    assert r610["extra_bed_fee_vnd"] == 500000.0
    assert r610["effective_total"] == 6
    assert r610["effective_total_with_extra_bed"] == 7

    # LP#610 5A+1C (6 guests) -> still VERIFIED_FIT
    assert classify_room_capacity_fit(lp610, adults=5, children=1, rooms=1)["capacity_fit_state"] == CAPACITY_VERIFIED_FIT
    # LP#610 5A+3C (8 guests > 6+1) -> NOT_FIT
    assert classify_room_capacity_fit(lp610, adults=5, children=3, rooms=1)["capacity_fit_state"] == CAPACITY_NOT_FIT
    # LP#610 6A+1C (adults 6 > max_adults 5) -> strictly NOT_FIT
    assert classify_room_capacity_fit(lp610, adults=6, children=1, rooms=1)["capacity_fit_state"] == CAPACITY_NOT_FIT

    # LP#607 4A+1C and 3A+2C -> CONDITIONAL_FIT (conditional_extra_bed)
    for (a, c) in ((4, 1), (3, 2)):
        r607 = classify_room_capacity_fit(lp607, adults=a, children=c, rooms=1)
        assert r607["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
        assert r607["reason_code"] == "conditional_extra_bed"
        assert r607["allow_instant_booking"] is False
        assert r607["extra_bed_required"] is True
        assert r607["effective_total_with_extra_bed"] == 5

    # LP#6 & LP#606 strictly NOT_FIT when adults > max_adults
    assert classify_room_capacity_fit(lp6, adults=5, children=2, rooms=1)["capacity_fit_state"] == CAPACITY_NOT_FIT
    assert classify_room_capacity_fit(lp606, adults=4, children=1, rooms=1)["capacity_fit_state"] == CAPACITY_NOT_FIT

    # Cho_Phep_Giuong_Phu == 0 -> NOT_FIT
    assert classify_room_capacity_fit(no_eb, adults=5, children=2, rooms=1)["capacity_fit_state"] == CAPACITY_NOT_FIT
    # children > eff_c -> strictly NOT_FIT even with extra bed
    assert classify_room_capacity_fit(low_child, adults=3, children=2, rooms=1)["capacity_fit_state"] == CAPACITY_NOT_FIT


# =============================================================================
# 2. Live MariaDB BF10: LP#610 (5A+2C, Đà Nẵng)
# =============================================================================

def test_bc182_bf10_lp610_conditional_extra_bed(
    live_recommender: HybridRoomRecommender,
    api_client,
) -> None:
    res = live_recommender.recommend(
        ngay_nhan="2027-02-10",
        ngay_tra="2027-02-12",
        so_nguoi_lon=5,
        so_tre_em=2,
        so_phong=1,
        tinh_thanh="Đà Nẵng",
        che_do="bookable",
        bookable_only=True,
        include_conditional_fit=True,
        include_unknown_capacity=False,
        trip_description="gia đình đông người 5 người lớn 2 trẻ em tìm 1 phòng lớn tại Đà Nẵng có thể kê thêm giường phụ",
        top_k=10,
    )
    assert res["hop_le"] is True
    items = res["goi_y"]
    lp_ids = [int(x["ma_loai_phong"]) for x in items]
    assert 610 in lp_ids, f"Expected LP#610 in BF10 results, got {lp_ids}"
    assert 5 not in lp_ids and 6 not in lp_ids, f"Forbidden LP#5/LP#6 leaked into BF10: {lp_ids}"

    item610 = next(x for x in items if int(x["ma_loai_phong"]) == 610)
    assert item610["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
    assert item610["capacity_fit_rank"] == 2
    assert item610["capacity_fit_reason_code"] == "conditional_extra_bed"
    assert item610["allow_instant_booking"] is False
    assert item610["extra_bed_required"] is True

    # Full guest_allocation conservation (5A + 2C = 7, 0 lost guests)
    ga = item610["guest_allocation"]
    assert ga["adults"] == 5
    assert ga["children"] == 2
    assert ga["total_guests"] == 7
    assert len(ga["rooms"]) == 1
    assert sum(int(r["adults"]) for r in ga["rooms"]) == 5
    assert sum(int(r["children"]) for r in ga["rooms"]) == 2
    assert ga["rooms"][0]["adults_assigned"] == 5
    assert ga["rooms"][0]["children_assigned"] == 2
    assert ga["rooms"][0]["extra_bed_used"] is True

    # Clear Vietnamese reason noting extra bed confirmation
    reason_blob = " ".join([
        str(item610.get("explanation_vi") or ""),
        str(item610.get("ly_do_goi_y") or ""),
        " ".join(item610.get("public_reasons") or []),
    ]).lower()
    assert "giường phụ" in reason_blob

    # HTTP /api/recommendations parity check
    resp = api_client.post(
        "/api/recommendations",
        headers={"X-BookingOne-Internal-Token": BC182_TEST_TOKEN},
        json={
            "checkin": "2027-02-10",
            "checkout": "2027-02-12",
            "adults": 5,
            "children": 2,
            "rooms": 1,
            "city": "Đà Nẵng",
            "bookable_only": True,
            "include_conditional_fit": True,
            "include_unknown_capacity": False,
            "trip_description": "gia đình đông người 5 người lớn 2 trẻ em tìm 1 phòng lớn tại Đà Nẵng có thể kê thêm giường phụ",
            "top_n": 10,
        },
    )
    assert resp.status_code == 200
    body = resp.get_json()
    api_lps = [int(x["room_type_id"]) for x in body["recommendations"]]
    assert api_lps == [610]
    assert body["recommendations"][0]["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
    assert body["recommendations"][0]["allow_instant_booking"] is False
    assert body["recommendations"][0]["extra_bed_required"] is True


# =============================================================================
# 3. Live MariaDB BF09: LP#607 (4A+1C and 3A+2C, TP.HCM)
# =============================================================================

def test_bc182_bf09_lp607_conditional_extra_bed(live_recommender: HybridRoomRecommender) -> None:
    # 3a. Official BF09 (4A+1C): LP#608 VERIFIED_FIT (#1), LP#607 CONDITIONAL_FIT (#2), LP#606/LP#3 rejected
    res_4a1c = live_recommender.recommend(
        ngay_nhan="2027-02-10",
        ngay_tra="2027-02-12",
        so_nguoi_lon=4,
        so_tre_em=1,
        so_phong=1,
        tinh_thanh="TP. Hồ Chí Minh",
        che_do="bookable",
        bookable_only=True,
        include_conditional_fit=True,
        include_unknown_capacity=False,
        trip_type="P1_gia_dinh",
        trip_description="gia đình 4 người lớn 1 trẻ em ở chung 1 phòng tại TP.HCM chấp nhận kê thêm giường phụ nếu cần",
        top_k=10,
    )
    assert res_4a1c["hop_le"] is True
    items_4a1c = res_4a1c["goi_y"]
    lps_4a1c = [int(x["ma_loai_phong"]) for x in items_4a1c]
    assert lps_4a1c == [608, 607], f"Expected [608, 607] for BF09 4A+1C, got {lps_4a1c}"
    assert items_4a1c[0]["capacity_fit_state"] == CAPACITY_VERIFIED_FIT
    assert items_4a1c[0]["allow_instant_booking"] is True
    assert items_4a1c[1]["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
    assert items_4a1c[1]["capacity_fit_reason_code"] == "conditional_extra_bed"
    assert items_4a1c[1]["allow_instant_booking"] is False
    ga607 = items_4a1c[1]["guest_allocation"]
    assert sum(int(r["adults"]) for r in ga607["rooms"]) == 4
    assert sum(int(r["children"]) for r in ga607["rooms"]) == 1

    # 3b. BF09 variant 3A+2C: LP#607 admitted as CONDITIONAL_FIT (conditional_extra_bed)
    res_3a2c = live_recommender.recommend(
        ngay_nhan="2027-02-10",
        ngay_tra="2027-02-12",
        so_nguoi_lon=3,
        so_tre_em=2,
        so_phong=1,
        tinh_thanh="TP. Hồ Chí Minh",
        che_do="bookable",
        bookable_only=True,
        include_conditional_fit=True,
        include_unknown_capacity=False,
        top_k=10,
    )
    assert res_3a2c["hop_le"] is True
    by_lp = {int(x["ma_loai_phong"]): x for x in res_3a2c["goi_y"]}
    assert 607 in by_lp
    assert by_lp[607]["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT
    assert by_lp[607]["capacity_fit_reason_code"] == "conditional_extra_bed"
    assert by_lp[607]["allow_instant_booking"] is False
    assert sum(int(r["adults"]) for r in by_lp[607]["guest_allocation"]["rooms"]) == 3
    assert sum(int(r["children"]) for r in by_lp[607]["guest_allocation"]["rooms"]) == 2


# =============================================================================
# 4. Strict Bookable Mode: include_conditional_fit=False rejects extra bed
# =============================================================================

def test_bc182_strict_bookable_rejects_conditional_extra_bed(
    live_recommender: HybridRoomRecommender,
) -> None:
    res_bf10_strict = live_recommender.recommend(
        ngay_nhan="2027-02-10",
        ngay_tra="2027-02-12",
        so_nguoi_lon=5,
        so_tre_em=2,
        so_phong=1,
        tinh_thanh="Đà Nẵng",
        che_do="bookable",
        bookable_only=True,
        include_conditional_fit=False,
        top_k=10,
    )
    assert [int(x["ma_loai_phong"]) for x in res_bf10_strict["goi_y"]] == []

    res_bf09_strict = live_recommender.recommend(
        ngay_nhan="2027-02-10",
        ngay_tra="2027-02-12",
        so_nguoi_lon=4,
        so_tre_em=1,
        so_phong=1,
        tinh_thanh="TP. Hồ Chí Minh",
        che_do="bookable",
        bookable_only=True,
        include_conditional_fit=False,
        top_k=10,
    )
    lps_strict = [int(x["ma_loai_phong"]) for x in res_bf09_strict["goi_y"]]
    assert lps_strict == [608]
    assert 607 not in lps_strict


# =============================================================================
# 5. Live MariaDB BF17: Explicit Avoid Clauses in adaptive_hybrid
# =============================================================================

def test_bc182_bf17_explicit_avoid_adaptive_hybrid(
    live_recommender: HybridRoomRecommender,
    api_client,
) -> None:
    res = live_recommender.recommend(
        ngay_nhan="2027-02-10",
        ngay_tra="2027-02-12",
        so_nguoi_lon=2,
        so_tre_em=1,
        so_phong=1,
        tinh_thanh="Huế",
        che_do="reference",
        include_conditional_fit=False,
        include_unknown_capacity=False,
        trip_type="P1_gia_dinh",
        trip_description="gia đình nghỉ dưỡng yên tĩnh ở Huế tránh quầy bar và tránh hồ bơi ồn ào",
        ablation_mode="adaptive_hybrid",
        top_k=10,
    )
    assert res["hop_le"] is True
    items = res["goi_y"]
    assert len(items) >= 6

    rmu = res["runtime_models_used"]
    avoid_ids = set(rmu.get("comp03_explicit_avoid_amenity_ids") or [])
    assert 2 in avoid_ids and 25 in avoid_ids

    # Top-3 MUST contain 0 avoid-violating rooms (Saigon Morin LP#183/184, Indochine LP#509..511)
    clean_lps = {471, 472, 473, 474}
    violating_lps = {183, 184, 509, 510, 511}
    top3_lps = [int(x["ma_loai_phong"]) for x in items[:3]]
    top4_lps = [int(x["ma_loai_phong"]) for x in items[:4]]
    assert all(lp in clean_lps for lp in top3_lps), f"Avoid-violating room in Top-3: {top3_lps}"
    assert set(top4_lps) == clean_lps, f"Expected clean Mường Thanh LP#471..474 in Top-4, got {top4_lps}"
    assert not (set(top3_lps) & violating_lps)

    by_lp = {int(x["ma_loai_phong"]): x for x in items}
    # Clean Mường Thanh rooms have 0 penalty and receive positive tie-breaker bonus
    for lp_clean in (471, 472, 473, 474):
        dtp = by_lp[lp_clean]["diem_thanh_phan"]
        assert float(dtp["comp03_neg_penalty"]) == 0.0
        assert float(dtp["comp03_pos_bonus"]) > 0.0

    # Saigon Morin LP#184/183 violate 2 distinct avoided amenities (#2 & #25) -> scaled penalty 0.09
    for lp_morin in (183, 184):
        dtp_m = by_lp[lp_morin]["diem_thanh_phan"]
        assert float(dtp_m["comp03_neg_penalty"]) == pytest.approx(0.09, abs=1e-6)
        assert by_lp[471]["diem_tong_hop"] > by_lp[lp_morin]["diem_tong_hop"]

    # Indochine Palace LP#509 violates 1 avoided amenity (#2) -> scaled penalty 0.06
    if 509 in by_lp:
        assert float(by_lp[509]["diem_thanh_phan"]["comp03_neg_penalty"]) == pytest.approx(0.06, abs=1e-6)

    # Verify hybrid_fixed is untouched (no COMP-03 penalty/bonus)
    res_fixed = live_recommender.recommend(
        ngay_nhan="2027-02-10",
        ngay_tra="2027-02-12",
        so_nguoi_lon=2,
        so_tre_em=1,
        so_phong=1,
        tinh_thanh="Huế",
        che_do="reference",
        include_conditional_fit=False,
        include_unknown_capacity=False,
        trip_type="P1_gia_dinh",
        trip_description="gia đình nghỉ dưỡng yên tĩnh ở Huế tránh quầy bar và tránh hồ bơi ồn ào",
        ablation_mode="hybrid_fixed",
        top_k=10,
    )
    for x in res_fixed["goi_y"]:
        assert float(x["diem_thanh_phan"]["comp03_neg_penalty"]) == 0.0
        assert float(x["diem_thanh_phan"]["comp03_pos_bonus"]) == 0.0

    # HTTP /api/recommendations parity check
    resp = api_client.post(
        "/api/recommendations",
        headers={"X-BookingOne-Internal-Token": BC182_TEST_TOKEN},
        json={
            "checkin": "2027-02-10",
            "checkout": "2027-02-12",
            "adults": 2,
            "children": 1,
            "rooms": 1,
            "city": "Huế",
            "mode": "reference",
            "trip_type": "P1_gia_dinh",
            "trip_description": "gia đình nghỉ dưỡng yên tĩnh ở Huế tránh quầy bar và tránh hồ bơi ồn ào",
            "include_conditional_fit": False,
            "include_unknown_capacity": False,
            "top_n": 10,
        },
    )
    assert resp.status_code == 200
    api_top3 = [int(x["room_type_id"]) for x in resp.get_json()["recommendations"][:3]]
    assert all(lp in clean_lps for lp in api_top3), f"API Top-3 contained avoid-violating room: {api_top3}"
