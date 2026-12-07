#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
BC176 Independent 17-Scenario AI Quality Evaluation (Section XXV)
=================================================================
Evaluates the BC176 Bed-Aware Multi-Room Hybrid + Deterministic Combinatorial
Solver against an internal agent-authored OTA domain-rule specification benchmark
(`tests/bc176_human_relevance_rubric.json` — legacy filename; NOT external human
annotators; superseded in BC177 by `tests/bc177_domain_rule_benchmark.json`) on
the live read-only MariaDB catalog (`bookingone_ai_ro`) plus controlled fixtures
for sold-out/#96/drift.

STRICT SCIENTIFIC & HONESTY RULES:
1. Hard constraint violation rates MUST be 0.0% across ALL 17 scenarios
   (capacity, room count, required bed, strict budget, inventory/#96,
   property type, radius & verified coords, hidden demo, jargon, service avail).
2. Exact live price parity check against `GIA_PHONG` (0 VND mismatch).
3. Precision@3/5, NDCG@3/5, MRR computed against the internal agent-authored
   OTA domain-rule specification benchmark (NOT external human annotators and
   NEVER generated from Hybrid scores) and compared against 3 baselines:
   Price-Only, Distance-Only, Legacy BC175 Single-Room-Type Hybrid.
4. Clearly separates test pass rate vs rubric relevance quality.
5. Measures warm latency (p50/p95/p99/max over 100 calls) & 3/3 determinism.
"""

from __future__ import annotations

import copy
import json
import math
import statistics
import sys
import time
from datetime import timedelta
from pathlib import Path
from typing import Any, Dict, List, Optional, Sequence, Tuple

PROJECT_ROOT = Path(__file__).resolve().parent.parent
REPO_ROOT = PROJECT_ROOT.parent
if str(PROJECT_ROOT) not in sys.path:
    sys.path.insert(0, str(PROJECT_ROOT))

from src.api_goi_y import (
    INTERNAL_API_TOKEN_HEADER,
    _resolve_internal_api_token,
    create_app,
)
from src.bo_giai_to_hop_phong import (
    HAVERSINE_DISTANCE_LABEL_VI,
    SOLVER_NAME_VI,
)
from src.goi_y_dich_vu import load_service_catalog_from_mysql
from src.goi_y_ket_hop import HybridRoomRecommender
from src.goi_y_theo_noi_dung import (
    get_business_now,
    invalidate_bookingone_catalog_cache,
    load_bookingone_catalog_from_mysql,
)
from tests.mock_bookable_catalog import build_test_bookable_catalog

RUBRIC_PATH = Path(__file__).resolve().parent / "bc176_human_relevance_rubric.json"
OUTPUT_REPORT_PATH = REPO_ROOT / "evidence" / "bc176" / "08_ai_eval" / "AI_QUALITY_EVAL_BC176.json"

FORBIDDEN_CUSTOMER_JARGON = (
    "Điểm Hybrid",
    "Hybrid Score",
    "Cosine",
    "Content=",
    "Price=",
    "Amenity=",
    "Distance=",
    "Haversine",
    "R=6371",
    "Toa_Do_Uoc_Luong",
    "bookingone_ai_ro",
    "GIA_PHONG",
    "PHONG_TON",
    "#96",
    "tồn thô",
    "Giá thực tế",
    "CHUA_DU_DU_LIEU",
    "is_ml_prediction",
)

SIX_REGION_LANDMARKS = [
    ("Khách sạn gần Đại Nam", "khu-du-lich-dai-nam", "Bình Dương"),
    ("gần Chợ Bến Thành", "cho-ben-thanh", "TP. Hồ Chí Minh"),
    ("gần Bãi Sau Vũng Tàu", "bai-sau-thuy-van", "Vũng Tàu"),
    ("gần Biển Mỹ Khê", "bien-my-khe", "Đà Nẵng"),
    ("gần chợ Đà Lạt", "cho-da-lat", "Đà Lạt"),
    ("gần Hồ Hoàn Kiếm", "ho-hoan-kiem", "Hà Nội"),
]


def _future_dates(offset_days: int = 15, nights: int = 2) -> Tuple[str, str]:
    base_d = get_business_now().date()
    ci = (base_d + timedelta(days=offset_days)).isoformat()
    co = (base_d + timedelta(days=offset_days + nights)).isoformat()
    return ci, co


def _stay_night_list(ci: str, co: str) -> List[str]:
    from datetime import date as _date
    d1 = _date.fromisoformat(ci)
    d2 = _date.fromisoformat(co)
    out: List[str] = []
    cur = d1
    while cur < d2:
        out.append(cur.isoformat())
        cur += timedelta(days=1)
    return out


def _item_rubric_key(item: Dict[str, Any]) -> str:
    checkout_items = item.get("checkout_items") or {}
    if isinstance(checkout_items, dict) and checkout_items:
        norm = {int(k): int(v) for k, v in checkout_items.items() if int(v) > 0}
        total_q = sum(norm.values())
        if total_q == 1 and len(norm) == 1:
            only_rt = next(iter(norm.keys()))
            return f"lp:{only_rt}"
        parts = [f"{rt}={norm[rt]}" for rt in sorted(norm.keys())]
        return "combo:" + ",".join(parts)
    if item.get("room_type_id") is not None:
        return f"lp:{int(item['room_type_id'])}"
    if item.get("hotel_id") is not None:
        return f"hotel:{int(item['hotel_id'])}"
    return "unknown"


def _grade_item(item: Dict[str, Any], scenario_rubric: Dict[str, Any]) -> int:
    by_key = scenario_rubric.get("relevance_by_key") or {}
    by_hotel = scenario_rubric.get("relevance_by_hotel_id") or {}
    key = _item_rubric_key(item)
    if key in by_key:
        return int(by_key[key])
    hid = item.get("hotel_id")
    if hid is not None and str(int(hid)) in by_hotel:
        return int(by_hotel[str(int(hid))])
    return int(scenario_rubric.get("default_valid_grade", 0))


def _ideal_grades_for_scenario(scenario_rubric: Dict[str, Any]) -> List[int]:
    by_key = scenario_rubric.get("relevance_by_key") or {}
    by_hotel = scenario_rubric.get("relevance_by_hotel_id") or {}
    vals: List[int] = []
    if by_key:
        vals = [int(v) for v in by_key.values() if int(v) > 0]
    elif by_hotel:
        vals = [int(v) for v in by_hotel.values() if int(v) > 0]
    return sorted(vals, reverse=True)


def _dcg(grades: Sequence[int], k: int) -> float:
    total = 0.0
    for idx, g in enumerate(grades[:k]):
        total += (2.0 ** int(g) - 1.0) / math.log2(idx + 2.0)
    return total


def _compute_ranking_metrics(
    ranked_grades: Sequence[int],
    ideal_grades: Sequence[int],
) -> Dict[str, float]:
    def prec(k: int, adaptive: bool = False) -> float:
        if not ranked_grades:
            return 0.0
        denom = min(k, len(ranked_grades)) if adaptive else k
        if denom <= 0:
            return 0.0
        hits = sum(1 for g in ranked_grades[:k] if int(g) >= 2)
        return round(hits / float(denom), 4)

    def ndcg(k: int) -> float:
        idcg = _dcg(ideal_grades, k)
        if idcg <= 0.0:
            return 0.0
        return round(min(1.0, _dcg(ranked_grades, k) / idcg), 4)

    mrr = 0.0
    for idx, g in enumerate(ranked_grades):
        if int(g) >= 2:
            mrr = round(1.0 / float(idx + 1), 4)
            break

    return {
        "precision_at_3": prec(3, adaptive=False),
        "precision_at_3_adaptive": prec(3, adaptive=True),
        "precision_at_5": prec(5, adaptive=False),
        "precision_at_5_adaptive": prec(5, adaptive=True),
        "ndcg_at_3": ndcg(3),
        "ndcg_at_5": ndcg(5),
        "mrr": mrr,
    }


def _build_live_price_lookup(catalog: Dict[str, Any]) -> Dict[int, Dict[str, float]]:
    """Build exact per-room-type per-date live price map directly from GIA_PHONG rows."""
    by_lp: Dict[int, Dict[str, float]] = {}
    for p in catalog.get("room_prices") or []:
        lp_id = int(p["Ma_Loai_Phong"])
        ngay = str(p["Ngay_Ap_Dung"])[:10]
        promo = p.get("Gia_Khuyen_Mai")
        base = p.get("Gia_Moi_Dem")
        eff = float(promo) if (promo is not None and float(promo) > 0) else float(base or 0.0)
        by_lp.setdefault(lp_id, {})[ngay] = round(eff, 2)
    return by_lp


def _compute_expected_live_price(
    checkout_items: Dict[str, Any],
    stay_nights: List[str],
    price_lookup: Dict[int, Dict[str, float]],
) -> Optional[Tuple[float, float]]:
    """Return (expected_avg_per_room_night_vnd, expected_stay_total_vnd) directly from GIA_PHONG."""
    if not checkout_items or not stay_nights:
        return None
    total_stay = 0.0
    total_rooms = 0
    for rt_str, qty_raw in checkout_items.items():
        rt_id = int(rt_str)
        qty = int(qty_raw)
        if qty <= 0:
            continue
        total_rooms += qty
        lp_map = price_lookup.get(rt_id, {})
        sorted_dates = sorted(lp_map.keys())
        one_room_stay = 0.0
        for night in stay_nights:
            if night in lp_map:
                one_room_stay += lp_map[night]
            else:
                elig = [d for d in sorted_dates if d <= night]
                if not elig:
                    return None
                one_room_stay += lp_map[elig[-1]]
        total_stay = round(total_stay + one_room_stay * qty, 2)
    if total_rooms <= 0:
        return None
    avg_per_room_night = round(total_stay / float(total_rooms * len(stay_nights)), 2)
    return avg_per_room_night, total_stay


def _build_fixture_s15_96_switch() -> Dict[str, Any]:
    cat = copy.deepcopy(build_test_bookable_catalog())
    cat["rooms"] = [r for r in cat["rooms"] if int(r["Ma_Khach_San"]) == 1]
    for inv in cat["inventory"]:
        if int(inv["Ma_Loai_Phong"]) in (1, 2):
            inv["Tong_So_Phong"] = 2
            inv["So_Phong_Da_Dat"] = 0
            inv["So_Phong_Con_Trong"] = 2
            inv["Dung_Ban"] = 0
    cat["active_late_checkout_bookings"] = [
        {
            "Ma_Loai_Phong": 1,
            "Checkout_Date": "2026-05-22",
            "Ma_Dat_Phong": 99101,
            "Trang_Thai_Dat_Phong": "da_xac_nhan",
            "So_Luong_Phong": 1,
            "Has_Explicit_96": 1,
            "Has_Suite_Included_96": 0,
        }
    ]
    return cat


def _build_fixture_s15_sold_out() -> Dict[str, Any]:
    cat = copy.deepcopy(build_test_bookable_catalog())
    for inv in cat["inventory"]:
        inv["So_Phong_Con_Trong"] = 0
        inv["So_Phong_Da_Dat"] = inv.get("Tong_So_Phong", 1)
    return cat


def _audit_hard_constraints_for_items(
    items: Sequence[Dict[str, Any]],
    req_payload: Dict[str, Any],
    hidden_hotel_ids: set,
    estimated_hotel_ids: set,
    hotel_service_map: Dict[int, set],
    price_lookup: Optional[Dict[int, Dict[str, float]]],
    stay_nights: List[str],
    is_bookable_live: bool,
    null_child_room_ids: set,
) -> Dict[str, Any]:
    """Audit ALL 10 hard-constraint dimensions + live GIA_PHONG price parity."""
    counts = {
        "checked_items": len(items),
        "capacity_violations": 0,
        "room_count_violations": 0,
        "bed_required_violations": 0,
        "strict_budget_violations": 0,
        "inventory_96_violations": 0,
        "property_type_violations": 0,
        "radius_est_coord_violations": 0,
        "hidden_demo_leaks": 0,
        "jargon_leaks": 0,
        "service_availability_violations": 0,
        "price_parity_checked": 0,
        "price_parity_mismatches": 0,
        "violation_details": [],
    }
    adults = int(req_payload.get("adults") or 1)
    children = int(req_payload.get("children") or 0)
    req_rooms = req_payload.get("rooms")
    req_rooms_mode = str(req_payload.get("rooms_mode") or ("auto" if req_rooms is None else "exact")).lower()
    req_beds = [str(b).strip().lower() for b in (req_payload.get("bed_types") or []) if str(b).strip()]
    req_bed_mode = str(req_payload.get("bed_mode") or "preferred").strip().lower()
    strict_budget = bool(req_payload.get("strict_budget"))
    budget_val = float(req_payload["budget"]) if req_payload.get("budget") else None
    req_prop = str(req_payload.get("property_type") or "").strip().lower()
    req_radius = float(req_payload["radius_km"]) if req_payload.get("radius_km") else None

    for it in items:
        hid = int(it.get("hotel_id") or 0)
        is_dir_only = bool(it.get("is_directory_reference_only"))
        checkout_items = it.get("checkout_items") or {}
        alloc_rooms = it.get("rooms_allocated") or []

        # 1. Hidden demo leak
        if hid in hidden_hotel_ids:
            counts["hidden_demo_leaks"] += 1
            counts["violation_details"].append(f"hidden_demo_leak:hotel={hid}")

        # 2. Capacity check (adults, children, total_cap, NULL child guard, no child-only room)
        if not is_dir_only:
            t_a = int(it.get("total_max_adults") or it.get("max_adults") or 0)
            t_c = int(it.get("total_max_children") if it.get("total_max_children") is not None else (it.get("max_children") or 0))
            t_cap = int(it.get("total_max_capacity") or (t_a + t_c))
            if t_a < adults or t_c < children or t_cap < (adults + children):
                counts["capacity_violations"] += 1
                counts["violation_details"].append(f"cap_fail:item={_item_rubric_key(it)} cap=({t_a},{t_c},{t_cap}) req=({adults},{children})")
            # Check NULL child room bypass when children > 0
            if children > 0:
                for rt_s in checkout_items.keys():
                    if int(rt_s) in null_child_room_ids:
                        # Only allowed if another room in the combo carries all children AND guest_allocation puts 0 children here
                        ga = (it.get("guest_allocation") or {}).get("per_room") or []
                        assigned_c_here = sum(int(g.get("children") or 0) for g in ga if int(g.get("room_type_id") or 0) == int(rt_s))
                        if assigned_c_here > 0:
                            counts["capacity_violations"] += 1
                            counts["violation_details"].append(f"null_child_leak:rt={rt_s}")
            # Check no child-only room in guest_allocation
            ga_per = (it.get("guest_allocation") or {}).get("per_room") or []
            if ga_per:
                if sum(int(g.get("adults") or 0) for g in ga_per) != adults or sum(int(g.get("children") or 0) for g in ga_per) != children:
                    counts["capacity_violations"] += 1
                    counts["violation_details"].append(f"guest_alloc_sum_mismatch:{ga_per}")
                for g in ga_per:
                    if int(g.get("children") or 0) > 0 and int(g.get("adults") or 0) < 1:
                        counts["capacity_violations"] += 1
                        counts["violation_details"].append(f"child_only_room:{g}")

        # 3. Room count exact check
        if not is_dir_only and req_rooms_mode == "exact" and req_rooms is not None:
            actual_rooms = sum(int(v) for v in checkout_items.values()) if checkout_items else int(it.get("rooms_count") or 1)
            if actual_rooms != int(req_rooms):
                counts["room_count_violations"] += 1
                counts["violation_details"].append(f"rooms_mismatch:{actual_rooms}!={req_rooms}")

        # 4. Required bed check
        if req_beds and req_bed_mode == "required":
            item_tags = set(str(t).lower() for t in (it.get("bed_tags") or []))
            if not set(req_beds).issubset(item_tags):
                counts["bed_required_violations"] += 1
                counts["violation_details"].append(f"bed_req_fail:{_item_rubric_key(it)} tags={item_tags} req={req_beds}")
            # Also for single required room-level tag across multi-room combo, every allocated room must carry it
            if len(req_beds) == 1 and req_beds[0] not in ("large_group", "multi_bed") and alloc_rooms:
                for ar in alloc_rooms:
                    ar_tags = set(str(t).lower() for t in (ar.get("bed_tags") or []))
                    if ar_tags and req_beds[0] not in ar_tags:
                        counts["bed_required_violations"] += 1
                        counts["violation_details"].append(f"combo_subroom_bed_fail:rt={ar.get('room_type_id')} req={req_beds[0]}")

        # 5. Strict budget check
        if strict_budget and budget_val is not None and not is_dir_only:
            ap = it.get("actual_price_vnd")
            if ap is None or float(ap) > budget_val + 0.01:
                counts["strict_budget_violations"] += 1
                counts["violation_details"].append(f"budget_fail:{ap}>{budget_val}")

        # 6. Inventory / #96 check
        if is_bookable_live and not is_dir_only:
            min_av = it.get("min_available_rooms")
            if min_av is not None and int(min_av) < 1:
                counts["inventory_96_violations"] += 1
                counts["violation_details"].append(f"inv_lt1:{_item_rubric_key(it)}")
            for ar in alloc_rooms:
                ar_qty = int(ar.get("qty") or 1)
                ar_av = ar.get("min_available_rooms")
                if ar_av is not None and int(ar_av) < ar_qty:
                    counts["inventory_96_violations"] += 1
                    counts["violation_details"].append(f"subroom_inv_fail:rt={ar.get('room_type_id')} qty={ar_qty}>av={ar_av}")

        # 7. Property type separation
        if req_prop:
            it_prop = str(it.get("property_type") or "").strip().lower()
            if it_prop != req_prop:
                counts["property_type_violations"] += 1
                counts["violation_details"].append(f"prop_fail:{it_prop}!={req_prop}")

        # 8. Radius & verified coordinates check
        if req_radius is not None:
            dkm = it.get("distance_km")
            if dkm is None or float(dkm) > req_radius + 1e-4:
                counts["radius_est_coord_violations"] += 1
                counts["violation_details"].append(f"radius_fail:hotel={hid} dist={dkm}>{req_radius}")
            if bool(it.get("is_estimated_coordinates")) or hid in estimated_hotel_ids:
                counts["radius_est_coord_violations"] += 1
                counts["violation_details"].append(f"est_coord_leak:hotel={hid}")

        # 9. Technical jargon leak check in customer-facing text
        cust_texts = [
            str(it.get("reason") or ""),
            str(it.get("explanation_vi") or ""),
        ]
        cust_texts.extend(str(x) for x in (it.get("public_reasons") or []))
        cust_texts.extend(str(x) for x in (it.get("ly_do_de_xuat") or []))
        blob = " ".join(cust_texts)
        for bad in FORBIDDEN_CUSTOMER_JARGON:
            if bad in blob:
                counts["jargon_leaks"] += 1
                counts["violation_details"].append(f"jargon_leak:{bad}")

        # 10. Service availability & zero pre-checked paid services
        valid_svcs = hotel_service_map.get(hid, set())
        for sv in (it.get("recommended_services") or []):
            sid = int(sv.get("service_id") or 0)
            if valid_svcs and sid not in valid_svcs:
                counts["service_availability_violations"] += 1
                counts["violation_details"].append(f"svc_wrong_hotel:hotel={hid} svc={sid}")
            if bool(sv.get("pre_selected")):
                counts["service_availability_violations"] += 1
                counts["violation_details"].append(f"svc_pre_selected:svc={sid}")
            s_reason = str(sv.get("reason") or "")
            if "Giá thực tế" in s_reason or "#96" in s_reason:
                counts["jargon_leaks"] += 1
                counts["violation_details"].append(f"svc_jargon:{s_reason}")

        # Live GIA_PHONG price parity check
        if is_bookable_live and price_lookup is not None and not is_dir_only and checkout_items:
            exp = _compute_expected_live_price(checkout_items, stay_nights, price_lookup)
            if exp is not None:
                exp_avg, exp_stay = exp
                counts["price_parity_checked"] += 1
                got_avg = float(it.get("actual_price_vnd") or 0.0)
                got_stay = float(it.get("estimated_total_vnd") or 0.0)
                if abs(got_avg - exp_avg) > 0.05 or abs(got_stay - exp_stay) > 0.05:
                    counts["price_parity_mismatches"] += 1
                    counts["violation_details"].append(
                        f"price_parity:{_item_rubric_key(it)} api=({got_avg},{got_stay}) db=({exp_avg},{exp_stay})"
                    )

    return counts


def _run_legacy_bc175_baseline(
    catalog: Dict[str, Any],
    req_payload: Dict[str, Any],
    ci: str,
    co: str,
) -> List[Dict[str, Any]]:
    """
    Faithful simulation of pre-BC176 Legacy Hybrid (BC175):
    - NO `loai_phong_giuong` bed filtering/scoring (`bed_types=None`)
    - NO heterogeneous multi-room combinations (only homogeneous single-room-type `K x RT`)
    - NO `dia_danh_du_lich` landmark resolution (no coords when only `landmark_query` passed)
    - NO directory OSM reference hotels (`include_directory_hotels=False`)
    """
    rec = HybridRoomRecommender(catalog_data=catalog)
    rooms_req = req_payload.get("rooms")
    # Pre-BC176 defaulted rooms=None to 1 room only!
    rooms_int = int(rooms_req) if rooms_req is not None else 1
    mode = "bookable" if req_payload.get("bookable_only") else str(req_payload.get("mode") or "bookable")
    res = rec.recommend(
        ngay_nhan=ci,
        ngay_tra=co,
        so_nguoi_lon=int(req_payload.get("adults") or 1),
        so_tre_em=int(req_payload.get("children") or 0),
        so_phong=rooms_int,
        tinh_thanh=req_payload.get("city"),
        loai_hinh=req_payload.get("property_type"),
        ngan_sach=req_payload.get("budget"),
        strict_budget=bool(req_payload.get("strict_budget")),
        che_do=mode,
        top_k=int(req_payload.get("top_n") or 10) * 3,
        # Explicitly disable BC176 capabilities to reflect BC175 faithfully:
        bed_types=None,
        bed_mode=None,
        rooms_mode="exact",
        landmark_query=None,
        include_directory_hotels=False,
    )
    items = []
    for it in (res.get("goi_y") or []):
        # Pre-BC176 could ONLY produce single_room or multi_room_homogeneous (NEVER heterogeneous!)
        if it.get("allocation_mode") == "multi_room_heterogeneous":
            continue
        items.append({
            "hotel_id": it.get("ma_khach_san"),
            "room_type_id": it.get("ma_loai_phong"),
            "checkout_items": it.get("checkout_items") or ({str(it["ma_loai_phong"]): rooms_int} if it.get("ma_loai_phong") else {}),
            "actual_price_vnd": it.get("gia_thuc_te_vnd"),
            "distance_km": it.get("khoang_cach_km"),
        })
    return items[: int(req_payload.get("top_n") or 10)]


def _run_naive_baselines(
    bc176_items: List[Dict[str, Any]],
    legacy_items: List[Dict[str, Any]],
) -> Tuple[List[Dict[str, Any]], List[Dict[str, Any]]]:
    """
    Build Baseline 1 (Price-Only Sort) and Baseline 2 (Distance-Only Sort) over
    the candidate pool (using BC176 valid candidates when available, else legacy).
    """
    pool = list(bc176_items) if bc176_items else list(legacy_items)
    price_sorted = sorted(
        pool,
        key=lambda x: (
            float(x["actual_price_vnd"]) if x.get("actual_price_vnd") is not None else 1e15,
            int(x.get("hotel_id") or 0),
            int(x.get("room_type_id") or 0),
        ),
    )
    dist_sorted = sorted(
        pool,
        key=lambda x: (
            float(x["distance_km"]) if x.get("distance_km") is not None else 1e9,
            int(x.get("hotel_id") or 0),
            int(x.get("room_type_id") or 0),
        ),
    )
    return price_sorted, dist_sorted


def main() -> int:
    rubric = json.loads(RUBRIC_PATH.read_text(encoding="utf-8"))
    scenarios: List[Dict[str, Any]] = rubric["scenarios"]
    assert len(scenarios) == 17, f"Expected exactly 17 scenarios, got {len(scenarios)}"

    invalidate_bookingone_catalog_cache()
    live_catalog = load_bookingone_catalog_from_mysql(bypass_cache=True)
    live_svc_catalog = load_service_catalog_from_mysql()
    price_lookup = _build_live_price_lookup(live_catalog)

    hidden_hotel_ids = {
        int(r["Ma_Khach_San"])
        for r in live_catalog["rooms"]
        if int(r.get("An_Danh_Muc_Chinh") or 0) == 1
    }
    estimated_hotel_ids = {
        int(r["Ma_Khach_San"])
        for r in live_catalog["rooms"]
        if int(r.get("Toa_Do_Uoc_Luong") or 0) == 1
    }
    null_child_room_ids = {
        int(r["Ma_Loai_Phong"])
        for r in live_catalog["rooms"]
        if r.get("So_Tre_Em_Toi_Da") is None
    }
    hotel_service_map: Dict[int, set] = {}
    for hs in (live_svc_catalog.get("hotel_services") or []):
        if int(hs.get("Hoat_Dong") if hs.get("Hoat_Dong") is not None else 1) == 1:
            hotel_service_map.setdefault(int(hs["Ma_Khach_San"]), set()).add(int(hs["Ma_Dich_Vu"]))

    internal_tok = _resolve_internal_api_token() or "bc176-eval-internal-token"
    live_app = create_app(
        catalog_loader=lambda: live_catalog,
        service_catalog_loader=lambda: live_svc_catalog,
        internal_api_token=internal_tok,
    )
    live_client = live_app.test_client()
    live_client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = internal_tok

    ci, co = _future_dates(15, 2)
    stay_nights = _stay_night_list(ci, co)

    scenario_reports: List[Dict[str, Any]] = []
    agg_violations = {
        "total_items_audited": 0,
        "capacity_violations": 0,
        "room_count_violations": 0,
        "bed_required_violations": 0,
        "strict_budget_violations": 0,
        "inventory_96_violations": 0,
        "property_type_violations": 0,
        "radius_est_coord_violations": 0,
        "hidden_demo_leaks": 0,
        "jargon_leaks": 0,
        "service_availability_violations": 0,
        "price_parity_checked": 0,
        "price_parity_mismatches": 0,
    }

    system_metric_buckets: Dict[str, List[Dict[str, float]]] = {
        "bc176_bed_aware_multi_room_hybrid": [],
        "baseline_1_price_only": [],
        "baseline_2_distance_only": [],
        "baseline_3_legacy_bc175_hybrid": [],
    }
    determinism_checks: List[Dict[str, Any]] = []
    companion_checks: Dict[str, Any] = {}

    for sc in scenarios:
        sid = sc["id"]
        req_base = copy.deepcopy(sc["request_params"])
        is_zero_expected = bool(sc.get("is_zero_match_expected"))

        # Choose app/client and dates for scenario (S15 uses controlled #96 fixture + live checks)
        if sid == "S15":
            cat_s15 = _build_fixture_s15_96_switch()
            app_s15 = create_app(
                catalog_loader=lambda: cat_s15,
                service_catalog_loader=lambda: {"services": [], "hotel_services": []},
                internal_api_token=internal_tok,
            )
            client_use = app_s15.test_client()
            client_use.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = internal_tok
            req_payload = dict(req_base, checkin="2026-05-22", checkout="2026-05-24")
            use_cat = cat_s15
            use_ci, use_co = "2026-05-22", "2026-05-24"
            use_nights = _stay_night_list(use_ci, use_co)
            is_live_bookable = False
        else:
            client_use = live_client
            req_payload = dict(req_base, checkin=ci, checkout=co)
            use_cat = live_catalog
            use_ci, use_co = ci, co
            use_nights = stay_nights
            is_live_bookable = (sc.get("mode") == "bookable")

        # Execute 3 runs to verify 3/3 determinism stability
        run_signatures: List[List[str]] = []
        body: Dict[str, Any] = {}
        t0 = time.perf_counter()
        for _ in range(3):
            resp = client_use.post("/api/recommendations", json=req_payload)
            assert resp.status_code == 200, f"{sid} HTTP {resp.status_code}: {resp.get_data(as_text=True)}"
            body = resp.get_json()
            run_signatures.append([_item_rubric_key(x) for x in (body.get("recommendations") or [])])
        elapsed_ms = round((time.perf_counter() - t0) * 1000.0 / 3.0, 2)
        is_deterministic = (run_signatures[0] == run_signatures[1] == run_signatures[2])
        determinism_checks.append({
            "scenario_id": sid,
            "runs": 3,
            "identical": is_deterministic,
            "top_3_keys": run_signatures[0][:3],
        })

        recs = list(body.get("recommendations") or [])

        # Audit hard constraints + live price parity
        hc = _audit_hard_constraints_for_items(
            items=recs,
            req_payload=req_payload,
            hidden_hotel_ids=hidden_hotel_ids,
            estimated_hotel_ids=estimated_hotel_ids,
            hotel_service_map=hotel_service_map if is_live_bookable else {},
            price_lookup=price_lookup if is_live_bookable else None,
            stay_nights=use_nights,
            is_bookable_live=is_live_bookable,
            null_child_room_ids=null_child_room_ids,
        )
        agg_violations["total_items_audited"] += hc["checked_items"]
        for k in (
            "capacity_violations",
            "room_count_violations",
            "bed_required_violations",
            "strict_budget_violations",
            "inventory_96_violations",
            "property_type_violations",
            "radius_est_coord_violations",
            "hidden_demo_leaks",
            "jargon_leaks",
            "service_availability_violations",
            "price_parity_checked",
            "price_parity_mismatches",
        ):
            agg_violations[k] += hc[k]

        # Scenario-specific assertion checks & companions
        scenario_passed = (
            hc["capacity_violations"] == 0
            and hc["room_count_violations"] == 0
            and hc["bed_required_violations"] == 0
            and hc["strict_budget_violations"] == 0
            and hc["inventory_96_violations"] == 0
            and hc["property_type_violations"] == 0
            and hc["radius_est_coord_violations"] == 0
            and hc["hidden_demo_leaks"] == 0
            and hc["jargon_leaks"] == 0
            and hc["service_availability_violations"] == 0
            and hc["price_parity_mismatches"] == 0
            and is_deterministic
        )

        # Scenario-specific semantic checks & companions
        extra_notes: Dict[str, Any] = {}
        if sid == "S04":
            # Verify NULL child-cap bypass rejection (2A+10C -> 0 matches!)
            r_10c = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "children": 10, "rooms": 1, "mode": "reference", "top_n": 10,
            })
            j_10c = r_10c.get_json()
            ok_10c = (r_10c.status_code == 200 and j_10c["recommendations"] == [])
            extra_notes["null_child_2a_10c_rejected"] = ok_10c
            scenario_passed = scenario_passed and ok_10c and len(recs) >= 4
        elif sid == "S05":
            # Every single returned room MUST have max_adults >= 4
            ok_4a = len(recs) >= 4 and all(int(x["max_adults"]) >= 4 for x in recs)
            extra_notes["single_room_4a_ids"] = [int(x["room_type_id"]) for x in recs]
            scenario_passed = scenario_passed and ok_4a
        elif sid == "S06":
            # Companion: unconstrained 4A/2R HCM discovers heterogeneous 1x#1 + 1x#2
            r_het = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 4, "children": 0, "rooms": 2,
                "city": "TP. Hồ Chí Minh", "bookable_only": True, "top_n": 10,
            })
            het_keys = [_item_rubric_key(x) for x in r_het.get_json()["recommendations"]]
            has_het = ("combo:1=1,2=1" in het_keys)
            companion_checks["S06_heterogeneous_4a_2r_hcm"] = {"passed": has_het, "keys": het_keys}
            scenario_passed = scenario_passed and has_het and len(recs) >= 3
        elif sid == "S07":
            ok_tw = len(recs) >= 1 and recs[0]["checkout_items"] == {"1": 2}
            extra_notes["top_twin_combo"] = recs[0]["checkout_items"] if recs else None
            scenario_passed = scenario_passed and ok_tw
        elif sid == "S08":
            # Companion A: 4A+2C/2R guest allocation (no child-only rooms)
            r_4a2c = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 4, "children": 2, "rooms": 2, "bookable_only": True, "top_n": 10,
            })
            j_4a2c = r_4a2c.get_json()
            hc_4a2c = _audit_hard_constraints_for_items(
                j_4a2c["recommendations"],
                {"adults": 4, "children": 2, "rooms": 2, "bookable_only": True},
                hidden_hotel_ids, estimated_hotel_ids, hotel_service_map, price_lookup, stay_nights, True, null_child_room_ids,
            )
            # Companion B: 10A/5R large group boundary
            r_10a = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 10, "children": 0, "rooms": 5, "bookable_only": True, "top_n": 5,
            })
            j_10a = r_10a.get_json()
            ok_10a = (r_10a.status_code == 200 and (len(j_10a["recommendations"]) >= 1 or j_10a["silent_fallback_applied"] is False))
            companion_checks["S08_4a2c_2r_and_10a_5r"] = {
                "4a2c_count": len(j_4a2c["recommendations"]),
                "4a2c_violations": hc_4a2c["capacity_violations"] + hc_4a2c["room_count_violations"],
                "10a_5r_count": len(j_10a["recommendations"]),
                "passed": len(j_4a2c["recommendations"]) >= 1 and hc_4a2c["capacity_violations"] == 0 and ok_10a,
            }
            scenario_passed = scenario_passed and companion_checks["S08_4a2c_2r_and_10a_5r"]["passed"]
        elif sid == "S09":
            # Soft king preferred MUST NOT drop non-King HCM rooms (all 7 HCM rooms kept for 1A)
            ok_soft = len(recs) == 7
            extra_notes["soft_preferred_retained_all_7_hcm"] = ok_soft
            scenario_passed = scenario_passed and ok_soft
        elif sid == "S10":
            # Companion: below-floor budget 300,000d -> 0 matches + relaxation pill
            r_low = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
                "city": "TP. Hồ Chí Minh", "budget": 300000, "strict_budget": True, "bookable_only": True, "top_n": 10,
            })
            j_low = r_low.get_json()
            ok_low = (
                j_low["recommendations"] == []
                and j_low["silent_fallback_applied"] is False
                and any(o["id"] == "relax_budget_min" for o in (j_low.get("zero_match_diagnostics") or {}).get("relaxation_suggestions", []))
            )
            companion_checks["S10_below_floor_counterfactual"] = {"passed": ok_low}
            scenario_passed = scenario_passed and ok_low and len(recs) == 2
        elif sid == "S11":
            # Verify ALL 6 regional landmarks resolve accurately with <=10km Haversine and 0 estimated leaks
            lm_results = []
            all_lm_ok = True
            for q_txt, exp_slug, exp_city in SIX_REGION_LANDMARKS:
                r_lm = live_client.post("/api/recommendations", json={
                    "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
                    "landmark_query": q_txt, "radius_km": 10.0, "mode": "reference", "top_n": 10,
                })
                j_lm = r_lm.get_json()
                lm_info = j_lm.get("landmark_resolved") or {}
                lm_recs = j_lm.get("recommendations") or []
                lm_ok = (
                    lm_info.get("slug") == exp_slug
                    and lm_info.get("city") == exp_city
                    and lm_info.get("distance_method") == HAVERSINE_DISTANCE_LABEL_VI
                    and len(lm_recs) >= 1
                    and all(not x["is_estimated_coordinates"] and float(x["distance_km"]) <= 10.0 for x in lm_recs)
                )
                all_lm_ok = all_lm_ok and lm_ok
                lm_results.append({"query": q_txt, "slug": lm_info.get("slug"), "count": len(lm_recs), "passed": lm_ok})
            companion_checks["S11_all_6_region_landmarks"] = {"passed": all_lm_ok, "landmarks": lm_results}
            scenario_passed = scenario_passed and all_lm_ok and len(recs) >= 4
        elif sid == "S12":
            # Verify KS #298 (NULL child cap) is excluded AND strict 1-room returns honest 0 + 2-room relaxation
            no_298 = all(int(x["hotel_id"]) != 298 for x in recs)
            r_1r = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "children": 2, "rooms": 1,
                "landmark_query": "gần chợ Đà Lạt", "radius_km": 5.0, "mode": "reference", "top_n": 10,
            })
            j_1r = r_1r.get_json()
            ok_1r = (
                j_1r["recommendations"] == []
                and j_1r["silent_fallback_applied"] is False
                and any((o.get("adjust_params") or {}).get("rooms") == 2 for o in (j_1r.get("zero_match_diagnostics") or {}).get("relaxation_suggestions", []))
            )
            companion_checks["S12_dalat_null_child_and_1r_relax"] = {"no_ks298_leak": no_298, "strict_1r_zero_with_2r_relax": ok_1r, "passed": no_298 and ok_1r}
            scenario_passed = scenario_passed and no_298 and ok_1r and len(recs) >= 1
        elif sid == "S13":
            # Companion: Homestay & Villa strict separation + 0 hidden demo leaks
            r_hs = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
                "property_type": "Homestay", "bookable_only": True, "top_n": 10,
            })
            r_vl = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
                "property_type": "Biệt thự", "bookable_only": True, "top_n": 10,
            })
            ok_sep = (r_hs.get_json()["recommendations"] == [] and r_vl.get_json()["recommendations"] == [])
            companion_checks["S13_homestay_villa_strict_separation"] = {"passed": ok_sep}
            scenario_passed = scenario_passed and ok_sep and len(recs) == 3
        elif sid == "S14":
            # Verify Căn hộ #392 excluded and >=10 verified OSM hotels within 10km of Đại Nam
            no_392 = all(int(x["hotel_id"]) != 392 for x in recs)
            lm_dn = (body.get("landmark_resolved") or {}).get("slug") == "khu-du-lich-dai-nam"
            ok_dn = no_392 and lm_dn and len(recs) >= 10
            extra_notes["dai_nam_verified_hotel_count"] = len(recs)
            extra_notes["excluded_can_ho_392"] = no_392
            scenario_passed = scenario_passed and ok_dn
        elif sid == "S15":
            # Part A: Sold-out fixture -> []
            cat_so = _build_fixture_s15_sold_out()
            app_so = create_app(
                catalog_loader=lambda: cat_so,
                service_catalog_loader=lambda: {"services": [], "hotel_services": []},
                internal_api_token=internal_tok,
            )
            cl_so = app_so.test_client()
            cl_so.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = internal_tok
            r_so = cl_so.post("/api/recommendations", json={
                "checkin": "2026-05-22", "checkout": "2026-05-24", "adults": 2, "rooms": 1, "bookable_only": True, "top_n": 10,
            })
            ok_so = (r_so.get_json()["recommendations"] == [] and r_so.get_json()["silent_fallback_applied"] is False)
            # Part B: #96 combo switch excluded 2xLP#1 and surfaced 1xLP#1+1xLP#2
            got_keys = [_item_rubric_key(x) for x in recs]
            ok_switch = ("combo:1=2" not in got_keys and "combo:1=1,2=1" in got_keys)
            # Part C: Live MariaDB 2026-12-17 8A/4R -> 0 homogeneous 4x#3, all combos LP#3 qty <= 3
            r_live96 = live_client.post("/api/recommendations", json={
                "checkin": "2026-12-17", "checkout": "2026-12-18", "adults": 8, "rooms": 4, "bookable_only": True, "top_n": 15,
            })
            j_live96 = r_live96.get_json()
            ok_live96 = (
                all(int((x.get("checkout_items") or {}).get("3", 0)) <= 3 for x in j_live96["recommendations"])
                and any(int(b["ma_loai_phong"]) == 3 for b in j_live96["late_checkout_blocked_rooms"])
            )
            companion_checks["S15_sold_out_and_96_switch_and_live_427"] = {
                "sold_out_empty": ok_so,
                "fixture_96_switched_to_1x1_1x2": ok_switch,
                "live_lp3_2026_12_17_parity": ok_live96,
                "passed": ok_so and ok_switch and ok_live96,
            }
            scenario_passed = scenario_passed and ok_so and ok_switch and ok_live96
        elif sid == "S16":
            # Must return [] with silent_fallback=False and working counterfactual relaxation
            diag = body.get("zero_match_diagnostics") or {}
            relax = diag.get("relaxation_suggestions") or []
            bed_rel = next((o for o in relax if o["id"] in ("switch_bed_mode_preferred", "clear_bed_types")), None)
            ok_rel_exec = False
            if bed_rel:
                rel_payload = dict(req_payload)
                for ak, av in (bed_rel.get("adjust_params") or {}).items():
                    if av is None:
                        rel_payload.pop(ak, None)
                    else:
                        rel_payload[ak] = av
                r_rel = live_client.post("/api/recommendations", json=rel_payload)
                ok_rel_exec = (len(r_rel.get_json()["recommendations"]) >= 4)
            ok_s16 = (
                recs == []
                and body.get("silent_fallback_applied") is False
                and any(fc["filter"] == "bed_type" for fc in (diag.get("failed_constraints") or []))
                and ok_rel_exec
            )
            extra_notes["zero_match_verified"] = ok_s16
            extra_notes["counterfactual_relaxation_verified"] = ok_rel_exec
            scenario_passed = scenario_passed and ok_s16
        elif sid == "S17":
            # Part A: Price/stock drift after recommendation
            cat_dr = _build_fixture_s15_96_switch()
            state_dr = {"cat": cat_dr}
            app_dr = create_app(
                catalog_loader=lambda: state_dr["cat"],
                service_catalog_loader=lambda: {"services": [], "hotel_services": []},
                internal_api_token=internal_tok,
            )
            cl_dr = app_dr.test_client()
            cl_dr.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = internal_tok
            pre_rec = cl_dr.post("/api/recommendations", json={
                "checkin": "2026-05-22", "checkout": "2026-05-24", "adults": 4, "rooms": 2,
                "budget": 1200000, "strict_budget": True, "bookable_only": True,
            }).get_json()["recommendations"]
            # Mutate stock & price after initial recommendation
            for inv in state_dr["cat"]["inventory"]:
                if int(inv["Ma_Loai_Phong"]) == 1 and inv["Ngay_Luu_Tru"] == "2026-05-22":
                    inv["So_Phong_Con_Trong"] = 0
                    inv["So_Phong_Da_Dat"] = 2
            for pr in state_dr["cat"]["room_prices"]:
                if int(pr["Ma_Loai_Phong"]) == 2:
                    pr["Gia_Moi_Dem"] = 1800000.0
            av_after = cl_dr.post("/api/room-availability", json={
                "room_type_id": 1, "checkin": "2026-05-22", "checkout": "2026-05-24", "rooms": 1,
            }).get_json()
            post_rec = cl_dr.post("/api/recommendations", json={
                "checkin": "2026-05-22", "checkout": "2026-05-24", "adults": 4, "rooms": 2,
                "budget": 1200000, "strict_budget": True, "bookable_only": True,
            }).get_json()["recommendations"]
            ok_drift = (len(pre_rec) >= 1 and av_after["available"] is False and post_rec == [])
            # Part B: Soft bed_mode=preferred king boosts King room to #1 without dropping non-King (all 11 kept)
            ok_pref = (len(recs) == 11 and "king" in (recs[0].get("bed_tags") or []))
            companion_checks["S17_price_stock_drift_and_soft_king"] = {
                "pre_drift_count": len(pre_rec),
                "post_drift_lp1_available": av_after["available"],
                "post_drift_overbudget_count": len(post_rec),
                "soft_king_top1_is_king": "king" in (recs[0].get("bed_tags") or []) if recs else False,
                "soft_king_kept_all_11": len(recs) == 11,
                "passed": ok_drift and ok_pref,
            }
            scenario_passed = scenario_passed and ok_drift and ok_pref

        # Compute internal agent-authored domain-rule benchmark ranking metrics + 3 baselines for ranked scenarios
        ranking_block: Optional[Dict[str, Any]] = None
        if not is_zero_expected:
            ideal_grades = _ideal_grades_for_scenario(sc)
            bc176_grades = [_grade_item(it, sc) for it in recs]
            legacy_items = _run_legacy_bc175_baseline(use_cat, req_payload, use_ci, use_co)
            legacy_grades = [_grade_item(it, sc) for it in legacy_items]
            price_items, dist_items = _run_naive_baselines(recs, legacy_items)
            price_grades = [_grade_item(it, sc) for it in price_items]
            dist_grades = [_grade_item(it, sc) for it in dist_items]

            m_bc176 = _compute_ranking_metrics(bc176_grades, ideal_grades)
            m_price = _compute_ranking_metrics(price_grades, ideal_grades)
            m_dist = _compute_ranking_metrics(dist_grades, ideal_grades)
            m_leg = _compute_ranking_metrics(legacy_grades, ideal_grades)

            system_metric_buckets["bc176_bed_aware_multi_room_hybrid"].append(m_bc176)
            system_metric_buckets["baseline_1_price_only"].append(m_price)
            system_metric_buckets["baseline_2_distance_only"].append(m_dist)
            system_metric_buckets["baseline_3_legacy_bc175_hybrid"].append(m_leg)

            ranking_block = {
                "returned_count": len(recs),
                "top_5_keys": [_item_rubric_key(x) for x in recs[:5]],
                "top_5_grades": bc176_grades[:5],
                "bc176": m_bc176,
                "baseline_1_price_only": m_price,
                "baseline_2_distance_only": m_dist,
                "baseline_3_legacy_bc175_hybrid": m_leg,
            }

        scenario_reports.append({
            "id": sid,
            "name": sc["name"],
            "category": sc["category"],
            "mode": sc["mode"],
            "passed": scenario_passed,
            "avg_latency_ms": elapsed_ms,
            "deterministic_3_of_3": is_deterministic,
            "returned_count": len(recs),
            "solver_info": body.get("solver_info"),
            "landmark_resolved": body.get("landmark_resolved"),
            "hard_constraint_audit": hc,
            "ranking_metrics": ranking_block,
            "extra_notes": extra_notes,
        })

    # 100-call warm latency benchmark on the REAL default-loader production Flask runtime path
    # (exercises real MySQL catalog TTL cache + recommender index cache exactly like Waitress :5000)
    prod_bench_app = create_app(internal_api_token=internal_tok)
    prod_bench_client = prod_bench_app.test_client()
    prod_bench_client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = internal_tok
    bench_payloads = [
        {"checkin": ci, "checkout": co, "adults": 2, "rooms": 1, "bed_types": ["twin"], "bed_mode": "required", "bookable_only": True, "top_n": 10},
        {"checkin": ci, "checkout": co, "adults": 4, "rooms": 2, "city": "TP. Hồ Chí Minh", "bookable_only": True, "top_n": 10},
        {"checkin": ci, "checkout": co, "adults": 6, "rooms": 3, "bookable_only": True, "top_n": 10},
        {"checkin": ci, "checkout": co, "adults": 2, "rooms": 1, "landmark_query": "Khách sạn gần Đại Nam", "property_type": "Khách sạn", "radius_km": 10.0, "mode": "reference", "top_n": 10},
        {"checkin": ci, "checkout": co, "adults": 2, "children": 2, "rooms_mode": "auto", "landmark_query": "gần chợ Đà Lạt", "radius_km": 5.0, "mode": "reference", "top_n": 10},
    ]
    # Warm-up 5 calls
    for p in bench_payloads:
        r_w = prod_bench_client.post("/api/recommendations", json=p)
        assert r_w.status_code == 200
    latencies_ms: List[float] = []
    for i in range(100):
        p = bench_payloads[i % len(bench_payloads)]
        t_s = time.perf_counter()
        r_b = prod_bench_client.post("/api/recommendations", json=p)
        assert r_b.status_code == 200
        latencies_ms.append((time.perf_counter() - t_s) * 1000.0)
    lat_sorted = sorted(latencies_ms)

    def _pct(vals: List[float], q: float) -> float:
        idx = min(len(vals) - 1, max(0, int(math.ceil(q * len(vals))) - 1))
        return round(vals[idx], 2)

    latency_summary = {
        "iterations": len(latencies_ms),
        "p50_ms": _pct(lat_sorted, 0.50),
        "p95_ms": _pct(lat_sorted, 0.95),
        "p99_ms": _pct(lat_sorted, 0.99),
        "mean_ms": round(statistics.mean(latencies_ms), 2),
        "max_ms": round(max(latencies_ms), 2),
        "target_p95_lt_100ms_pass": _pct(lat_sorted, 0.95) < 100.0,
    }

    # Aggregate 4-way baseline comparison
    baseline_comparison: Dict[str, Dict[str, float]] = {}
    for sys_name, rows in system_metric_buckets.items():
        if not rows:
            continue
        baseline_comparison[sys_name] = {
            "ranked_scenarios_count": len(rows),
            "mean_precision_at_3": round(statistics.mean(r["precision_at_3"] for r in rows), 4),
            "mean_precision_at_3_adaptive": round(statistics.mean(r["precision_at_3_adaptive"] for r in rows), 4),
            "mean_precision_at_5": round(statistics.mean(r["precision_at_5"] for r in rows), 4),
            "mean_precision_at_5_adaptive": round(statistics.mean(r["precision_at_5_adaptive"] for r in rows), 4),
            "mean_ndcg_at_3": round(statistics.mean(r["ndcg_at_3"] for r in rows), 4),
            "mean_ndcg_at_5": round(statistics.mean(r["ndcg_at_5"] for r in rows), 4),
            "mean_mrr": round(statistics.mean(r["mrr"] for r in rows), 4),
        }

    total_audited = max(1, agg_violations["total_items_audited"])
    violation_rates_pct = {
        "capacity_violation_rate_pct": round(100.0 * agg_violations["capacity_violations"] / total_audited, 4),
        "room_count_violation_rate_pct": round(100.0 * agg_violations["room_count_violations"] / total_audited, 4),
        "bed_constraint_violation_rate_required_mode_pct": round(100.0 * agg_violations["bed_required_violations"] / total_audited, 4),
        "strict_budget_violation_rate_pct": round(100.0 * agg_violations["strict_budget_violations"] / total_audited, 4),
        "inventory_and_late_checkout_96_violation_rate_pct": round(100.0 * agg_violations["inventory_96_violations"] / total_audited, 4),
        "property_type_violation_rate_pct": round(100.0 * agg_violations["property_type_violations"] / total_audited, 4),
        "radius_and_estimated_coord_violation_rate_pct": round(100.0 * agg_violations["radius_est_coord_violations"] / total_audited, 4),
        "hidden_demo_leak_rate_pct": round(100.0 * agg_violations["hidden_demo_leaks"] / total_audited, 4),
        "technical_jargon_leak_rate_pct": round(100.0 * agg_violations["jargon_leaks"] / total_audited, 4),
        "service_availability_violation_rate_pct": round(100.0 * agg_violations["service_availability_violations"] / total_audited, 4),
    }

    all_zero_violations = all(v == 0.0 for v in violation_rates_pct.values())
    all_scenarios_passed = all(s["passed"] for s in scenario_reports)
    det_passed_cnt = sum(1 for d in determinism_checks if d["identical"])
    price_parity_ok = (agg_violations["price_parity_mismatches"] == 0 and agg_violations["price_parity_checked"] > 0)

    report = {
        "evaluation_id": "BC176_AI_QUALITY_EVAL_17_SCENARIOS",
        "generated_at": get_business_now().isoformat(timespec="seconds"),
        "solver_name_vi": SOLVER_NAME_VI,
        "is_ml_prediction": False,
        "rubric_file": str(RUBRIC_PATH.relative_to(REPO_ROOT)).replace("\\", "/"),
        "academic_honesty_disclaimer": (
            "Unit/scenario pass rate (objective hard-constraint compliance) and ranking quality "
            "(Precision@K, NDCG@K, MRR against an internal agent-authored OTA domain-rule specification "
            "benchmark on the live read-only MariaDB catalog — NOT external human annotators and NOT "
            "production click logs) are reported separately. "
            "The multi-room allocator is a deterministic combinatorial algorithm ('Thuật toán tối ưu tổ hợp phòng'), "
            "not Machine Learning. VND ML price prediction remains strictly CHUA_DU_DU_LIEU (is_ml_prediction=false)."
        ),
        "summary": {
            "scenarios_total": len(scenario_reports),
            "scenarios_passed": sum(1 for s in scenario_reports if s["passed"]),
            "all_scenarios_passed": all_scenarios_passed,
            "total_recommended_items_audited": agg_violations["total_items_audited"],
            "all_hard_constraint_violations_zero_pct": all_zero_violations,
            "live_gia_phong_price_parity_checked": agg_violations["price_parity_checked"],
            "live_gia_phong_price_parity_mismatches": agg_violations["price_parity_mismatches"],
            "live_gia_phong_price_parity_pass": price_parity_ok,
            "determinism_3x_identical_scenarios": f"{det_passed_cnt}/{len(determinism_checks)}",
            "determinism_stability_pct": round(100.0 * det_passed_cnt / max(1, len(determinism_checks)), 2),
            "bc176_rubric_precision_at_3": baseline_comparison["bc176_bed_aware_multi_room_hybrid"]["mean_precision_at_3"],
            "bc176_rubric_precision_at_3_adaptive": baseline_comparison["bc176_bed_aware_multi_room_hybrid"]["mean_precision_at_3_adaptive"],
            "bc176_rubric_ndcg_at_3": baseline_comparison["bc176_bed_aware_multi_room_hybrid"]["mean_ndcg_at_3"],
            "bc176_rubric_ndcg_at_5": baseline_comparison["bc176_bed_aware_multi_room_hybrid"]["mean_ndcg_at_5"],
            "bc176_rubric_mrr": baseline_comparison["bc176_bed_aware_multi_room_hybrid"]["mean_mrr"],
            "latency_p50_ms": latency_summary["p50_ms"],
            "latency_p95_ms": latency_summary["p95_ms"],
        },
        "hard_constraint_violation_rates_pct": violation_rates_pct,
        "hard_constraint_raw_counts": agg_violations,
        "four_way_baseline_comparison": baseline_comparison,
        "latency_benchmark_100_calls": latency_summary,
        "determinism_3x_audit": determinism_checks,
        "companion_checks": companion_checks,
        "scenarios": scenario_reports,
    }

    OUTPUT_REPORT_PATH.parent.mkdir(parents=True, exist_ok=True)
    OUTPUT_REPORT_PATH.write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")

    print("=== BC176 17-SCENARIO AI QUALITY EVALUATION ===")
    print(f"Scenarios passed: {report['summary']['scenarios_passed']}/{report['summary']['scenarios_total']}")
    print(f"Total items audited: {agg_violations['total_items_audited']}")
    print(f"All hard-constraint violation rates == 0.0%: {all_zero_violations}")
    print(f"Live GIA_PHONG price parity: {agg_violations['price_parity_checked']} checked, {agg_violations['price_parity_mismatches']} mismatches")
    print(f"Determinism (3/3 identical): {det_passed_cnt}/{len(determinism_checks)}")
    print(f"Latency (100 calls): p50={latency_summary['p50_ms']}ms, p95={latency_summary['p95_ms']}ms, max={latency_summary['max_ms']}ms")
    print("--- 4-Way Domain-Rule Specification Benchmark (agent_authored) Comparison ---")
    for name, m in baseline_comparison.items():
        print(
            f"  {name:36s} | P@3={m['mean_precision_at_3']:.4f} (adapt {m['mean_precision_at_3_adaptive']:.4f}) "
            f"| NDCG@3={m['mean_ndcg_at_3']:.4f} | NDCG@5={m['mean_ndcg_at_5']:.4f} | MRR={m['mean_mrr']:.4f}"
        )
    if not (all_scenarios_passed and all_zero_violations and price_parity_ok and det_passed_cnt == len(determinism_checks)):
        print("FAILED SCENARIOS:")
        for s in scenario_reports:
            if not s["passed"]:
                print(f"  - {s['id']} ({s['name']}): violations={s['hard_constraint_audit']['violation_details']} extra={s['extra_notes']}")
        return 1
    print(f"Saved report -> {OUTPUT_REPORT_PATH}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
