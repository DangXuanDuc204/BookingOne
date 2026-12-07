#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
BC177 23-Scenario AI Quality, Expanded 1,126-Room Compatibility & Honest Benchmark Evaluation
=============================================================================================
Evaluates the BC177 Bed-Aware Multi-Room Hybrid + Deterministic Combinatorial
Solver across 23 scenarios (S01..S23) explicitly stratified into 3 distinct buckets:
  - Bucket 1 (`bucket_1_live_bookable_qa`, 13 scenarios): S01..S11, S13, S16
  - Bucket 2 (`bucket_2_controlled_fixtures_and_guards`, 4 scenarios): S12, S14, S15, S17
    (Bucket 1 + Bucket 2 = Bucket A: S01..S17)
  - Bucket 3 (`bucket_3_six_region_expanded_catalog`, 6 scenarios): S18..S23
    (Bucket B: 6-Region Expanded Official Catalog & Bookable-vs-Reference Separation)

STRICT SCIENTIFIC & HONESTY RULES (Section XVI):
1. Ranking relevance benchmark (`tests/bc177_domain_rule_benchmark.json`) is
   transparently labeled as `domain_rule_specification_benchmark (agent_authored)` —
   strictly internal OTA specification rules, NOT external human annotator
   judgments and NOT production user click/booking logs.
2. Hard constraint violation rates MUST be 0.0% across ALL 10 constraint dimensions
   (capacity incl. NULL adult/child guards, room count, required bed, strict budget,
   inventory/#96, property type, radius & verified coords, hidden demo, jargon,
   service availability).
3. Real-Photo Forensic Purity (Governance v2.3): 0 GENERATED_GRAPHIC, 0 AI_GENERATED_IMAGE,
   0 CGI_RENDER, 0 WIREFRAME, 0 illustrative_covers/ or placeholders/ URLs in ANY
   live AI response!
4. Strict Bookable-vs-Reference Separation: 0 tham_khao / zero-stock / NULL-adult
   rooms EVER leaked into bookable-only responses!
5. Exact 100% live price parity against `GIA_PHONG` (0 VND mismatch).
6. VNĐ ML readiness strictly `CHUA_DU_DU_LIEU` / `is_ml_prediction=False`, plus
   dry-run verification of the consented partner CSV validator (`W2-AI-01`).
7. Deterministic stability 3/3 across all 23 scenarios + warm latency benchmark.
"""

from __future__ import annotations

import copy
import csv
import json
import math
import os
import statistics
import sys
import tempfile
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
from src.xay_dung_du_lieu_gia_vnd import (
    build_vnd_price_dataset,
    fetch_raw_price_sources_from_mysql,
    validate_consented_partner_price_csv,
)
from tests.mock_bookable_catalog import build_test_bookable_catalog

BENCHMARK_PATH = Path(__file__).resolve().parent / "bc177_domain_rule_benchmark.json"
OUTPUT_REPORT_PATH = REPO_ROOT / "evidence" / "bc177" / "05_ai_eval" / "AI_QUALITY_EVAL_BC177.json"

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

FORBIDDEN_IMAGE_URL_SUBSTRINGS = (
    "illustrative_covers/",
    "placeholders/",
    "data:image/svg",
    "bc176_cov_",
)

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


def _item_benchmark_key(item: Dict[str, Any]) -> str:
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


def _grade_item(item: Dict[str, Any], scenario_spec: Dict[str, Any]) -> int:
    by_key = scenario_spec.get("relevance_by_key") or {}
    by_hotel = scenario_spec.get("relevance_by_hotel_id") or {}
    key = _item_benchmark_key(item)
    if key in by_key:
        return int(by_key[key])
    hid = item.get("hotel_id")
    if hid is not None and str(int(hid)) in by_hotel:
        return int(by_hotel[str(int(hid))])
    return int(scenario_spec.get("default_valid_grade", 0))


def _ideal_grades_for_scenario(scenario_spec: Dict[str, Any]) -> List[int]:
    by_key = scenario_spec.get("relevance_by_key") or {}
    by_hotel = scenario_spec.get("relevance_by_hotel_id") or {}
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


def _aggregate_metrics(rows: Sequence[Dict[str, float]]) -> Dict[str, float]:
    if not rows:
        return {
            "ranked_scenarios_count": 0,
            "mean_precision_at_3": 0.0,
            "mean_precision_at_3_adaptive": 0.0,
            "mean_precision_at_5": 0.0,
            "mean_precision_at_5_adaptive": 0.0,
            "mean_ndcg_at_3": 0.0,
            "mean_ndcg_at_5": 0.0,
            "mean_mrr": 0.0,
        }
    return {
        "ranked_scenarios_count": len(rows),
        "mean_precision_at_3": round(statistics.mean(r["precision_at_3"] for r in rows), 4),
        "mean_precision_at_3_adaptive": round(statistics.mean(r["precision_at_3_adaptive"] for r in rows), 4),
        "mean_precision_at_5": round(statistics.mean(r["precision_at_5"] for r in rows), 4),
        "mean_precision_at_5_adaptive": round(statistics.mean(r["precision_at_5_adaptive"] for r in rows), 4),
        "mean_ndcg_at_3": round(statistics.mean(r["ndcg_at_3"] for r in rows), 4),
        "mean_ndcg_at_5": round(statistics.mean(r["ndcg_at_5"] for r in rows), 4),
        "mean_mrr": round(statistics.mean(r["mrr"] for r in rows), 4),
    }


def _build_live_price_lookup(catalog: Dict[str, Any]) -> Dict[int, Dict[str, float]]:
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


def _audit_hard_constraints_and_photos(
    items: Sequence[Dict[str, Any]],
    req_payload: Dict[str, Any],
    hidden_hotel_ids: set,
    estimated_hotel_ids: set,
    hotel_service_map: Dict[int, set],
    price_lookup: Optional[Dict[int, Dict[str, float]]],
    stay_nights: List[str],
    is_bookable_live: bool,
    is_live_db: bool,
    null_child_room_ids: set,
    null_adult_room_ids: set,
    tham_khao_room_ids: set,
) -> Dict[str, Any]:
    """Audit ALL 10 hard-constraint dimensions + GIA_PHONG price parity + BC177 real-photo forensic purity."""
    counts: Dict[str, Any] = {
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
        "photos_audited": 0,
        "non_real_photo_violations": 0,
        "tham_khao_bookable_leaks": 0,
        "forensic_class_counts": {},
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
    bookable_req = bool(req_payload.get("bookable_only")) or str(req_payload.get("mode") or "").lower() == "bookable"

    def _audit_photo(url: Optional[str], cls_raw: Optional[str], label: str) -> None:
        if not is_live_db:
            return
        counts["photos_audited"] += 1
        url_s = str(url or "").strip()
        cls_s = str(cls_raw or "").strip()
        if cls_s:
            counts["forensic_class_counts"][cls_s] = counts["forensic_class_counts"].get(cls_s, 0) + 1
        if not url_s or any(bad in url_s.lower() for bad in FORBIDDEN_IMAGE_URL_SUBSTRINGS):
            counts["non_real_photo_violations"] += 1
            counts["violation_details"].append(f"forbidden_img_url:{label}={url_s}")
        if cls_s in FORBIDDEN_FORENSIC_CLASSES or (cls_s not in ALLOWED_REAL_FORENSIC_CLASSES):
            counts["non_real_photo_violations"] += 1
            counts["violation_details"].append(f"non_real_forensic_class:{label}={cls_s}")

    for it in items:
        hid = int(it.get("hotel_id") or 0)
        rt_id = it.get("room_type_id")
        is_dir_only = bool(it.get("is_directory_reference_only"))
        checkout_items = it.get("checkout_items") or {}
        alloc_rooms = it.get("rooms_allocated") or []

        # Photo forensic purity audit (item + allocated sub-rooms + reference preview rooms)
        _audit_photo(it.get("image_url"), it.get("image_forensic_class"), f"item_h{hid}_r{rt_id}")
        for ar in alloc_rooms:
            _audit_photo(ar.get("image_url"), ar.get("image_forensic_class"), f"alloc_r{ar.get('room_type_id')}")
        for prev in (it.get("reference_rooms_preview") or []):
            _audit_photo(prev.get("image_url"), prev.get("image_forensic_class"), f"preview_r{prev.get('room_type_id')}")

        # Bookable-vs-reference separation check
        if bookable_req:
            if not bool(it.get("bookable")) or is_dir_only:
                counts["tham_khao_bookable_leaks"] += 1
                counts["violation_details"].append(f"non_bookable_in_bookable_mode:h{hid}_r{rt_id}")
            if rt_id is not None and (int(rt_id) in tham_khao_room_ids or int(rt_id) in null_adult_room_ids):
                counts["tham_khao_bookable_leaks"] += 1
                counts["violation_details"].append(f"tham_khao_or_null_adult_leak:r{rt_id}")
            for ck_rt in checkout_items.keys():
                if int(ck_rt) in tham_khao_room_ids or int(ck_rt) in null_adult_room_ids:
                    counts["tham_khao_bookable_leaks"] += 1
                    counts["violation_details"].append(f"tham_khao_checkout_leak:r{ck_rt}")

        # 1. Hidden demo leak
        if hid in hidden_hotel_ids:
            counts["hidden_demo_leaks"] += 1
            counts["violation_details"].append(f"hidden_demo_leak:hotel={hid}")

        # 2. Capacity check (adults, children, total_cap, NULL adult & child guards, no child-only room)
        if not is_dir_only:
            t_a = int(it.get("total_max_adults") or it.get("max_adults") or 0)
            t_c = int(it.get("total_max_children") if it.get("total_max_children") is not None else (it.get("max_children") or 0))
            t_cap = int(it.get("total_max_capacity") or (t_a + t_c))
            if t_a < adults or t_c < children or t_cap < (adults + children):
                counts["capacity_violations"] += 1
                counts["violation_details"].append(f"cap_fail:item={_item_benchmark_key(it)} cap=({t_a},{t_c},{t_cap}) req=({adults},{children})")
            if rt_id is not None and int(rt_id) in null_adult_room_ids:
                counts["capacity_violations"] += 1
                counts["violation_details"].append(f"null_adult_room_in_scored_rooms:r{rt_id}")
            if children > 0:
                for rt_s in checkout_items.keys():
                    if int(rt_s) in null_child_room_ids:
                        ga = (it.get("guest_allocation") or {}).get("rooms") or []
                        assigned_c_here = sum(int(g.get("children") or 0) for g in ga if int(g.get("room_type_id") or 0) == int(rt_s))
                        if assigned_c_here > 0:
                            counts["capacity_violations"] += 1
                            counts["violation_details"].append(f"null_child_leak:rt={rt_s}")
            ga_per = (it.get("guest_allocation") or {}).get("rooms") or []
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
                counts["violation_details"].append(f"bed_req_fail:{_item_benchmark_key(it)} tags={item_tags} req={req_beds}")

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
                counts["violation_details"].append(f"inv_lt1:{_item_benchmark_key(it)}")
            for ar in alloc_rooms:
                ar_qty = int(ar.get("qty") or 1)
                ar_av = ar.get("min_available")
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
        if isinstance(it.get("ly_do_de_xuat"), list):
            cust_texts.extend(str(x) for x in it["ly_do_de_xuat"])
        else:
            cust_texts.append(str(it.get("ly_do_de_xuat") or ""))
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
                        f"price_parity:{_item_benchmark_key(it)} api=({got_avg},{got_stay}) db=({exp_avg},{exp_stay})"
                    )

    return counts


def _run_legacy_bc175_baseline(
    catalog: Dict[str, Any],
    req_payload: Dict[str, Any],
    ci: str,
    co: str,
) -> List[Dict[str, Any]]:
    rec = HybridRoomRecommender(catalog_data=catalog)
    rooms_req = req_payload.get("rooms")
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
        bed_types=None,
        bed_mode=None,
        rooms_mode="exact",
        landmark_query=None,
        include_directory_hotels=False,
    )
    items = []
    for it in (res.get("goi_y") or []):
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
    bc177_items: List[Dict[str, Any]],
    legacy_items: List[Dict[str, Any]],
) -> Tuple[List[Dict[str, Any]], List[Dict[str, Any]]]:
    pool = list(bc177_items) if bc177_items else list(legacy_items)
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


def _exercise_w2_ai_01_vnd_csv_dry_run() -> Dict[str, Any]:
    """Verify VNĐ ML status stays CHUA_DU_DU_LIEU / is_ml_prediction=False AND exercise W2-AI-01 CSV dry-run validator."""
    raw = fetch_raw_price_sources_from_mysql()
    _, audit = build_vnd_price_dataset(raw)

    with tempfile.NamedTemporaryFile("w", suffix=".csv", delete=False, encoding="utf-8", newline="") as tf:
        writer = csv.DictWriter(
            tf,
            fieldnames=[
                "Ma_Khach_San",
                "Ma_Loai_Phong",
                "Ngay_Ap_Dung",
                "Mua_Vu",
                "Gia_Niem_Yet_VND",
                "Gia_Thuc_Te_VND",
                "Nguon_Du_Lieu",
                "Ma_Ho_So_Dong_Y",
            ],
        )
        writer.writeheader()
        writer.writerow({
            "Ma_Khach_San": 1,
            "Ma_Loai_Phong": 1,
            "Ngay_Ap_Dung": "2026-12-20",
            "Mua_Vu": "le_tet",
            "Gia_Niem_Yet_VND": 950000,
            "Gia_Thuc_Te_VND": 850000,
            "Nguon_Du_Lieu": "partner_rate_card_consented",
            "Ma_Ho_So_Dong_Y": "CONSENT-BC177-DRYRUN-001",
        })
        tmp_ok_path = tf.name

    try:
        res_file_ok = validate_consented_partner_price_csv(tmp_ok_path)
    finally:
        if os.path.exists(tmp_ok_path):
            os.unlink(tmp_ok_path)

    res_bad = validate_consented_partner_price_csv([
        {
            "Ma_Khach_San": 0,
            "Ma_Loai_Phong": -5,
            "Ngay_Ap_Dung": "2026-99-99",
            "Mua_Vu": "fake_season",
            "Gia_Niem_Yet_VND": -100,
            "Gia_Thuc_Te_VND": 0,
            "Nguon_Du_Lieu": "unconsented_scrape",
            "Ma_Ho_So_Dong_Y": "",
        }
    ])

    return {
        "vnd_ml_readiness": audit["readiness"],
        "is_ml_prediction": audit["is_ml_prediction"],
        "consented_partner_market_rows_live": audit["consented_partner_market_rows"],
        "verified_commercial_paid_rows": audit["verified_commercial_paid_rows"],
        "w2_ai_01_valid_csv_file_dry_run": res_file_ok,
        "w2_ai_01_invalid_rows_rejected": res_bad,
        "passed": (
            audit["readiness"] == "CHUA_DU_DU_LIEU"
            and audit["is_ml_prediction"] is False
            and audit["consented_partner_market_rows"] == 0
            and res_file_ok["valid"] is True
            and res_file_ok["dry_run"] is True
            and res_bad["valid"] is False
            and res_bad["invalid_rows"] == 1
        ),
    }


def main() -> int:
    spec = json.loads(BENCHMARK_PATH.read_text(encoding="utf-8"))
    scenarios: List[Dict[str, Any]] = spec["scenarios"]
    assert len(scenarios) == 23, f"Expected exactly 23 scenarios, got {len(scenarios)}"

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
    null_adult_room_ids = {
        int(r["Ma_Loai_Phong"])
        for r in live_catalog["rooms"]
        if r.get("So_Nguoi_Lon_Toi_Da") is None
    }
    tham_khao_room_ids = {
        int(r["Ma_Loai_Phong"])
        for r in live_catalog["rooms"]
        if str(r.get("Trang_Thai_Mo_Ban") or "").strip().lower() == "tham_khao"
    }
    public_roomed_hotels = {
        int(r["Ma_Khach_San"])
        for r in live_catalog["rooms"]
        if int(r.get("An_Danh_Muc_Chinh") or 0) == 0
    }
    hotel_service_map: Dict[int, set] = {}
    for hs in (live_svc_catalog.get("hotel_services") or []):
        if int(hs.get("Hoat_Dong") if hs.get("Hoat_Dong") is not None else 1) == 1:
            hotel_service_map.setdefault(int(hs["Ma_Khach_San"]), set()).add(int(hs["Ma_Dich_Vu"]))

    internal_tok = _resolve_internal_api_token() or "bc177-eval-internal-token"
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
    agg_violations: Dict[str, Any] = {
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
        "photos_audited": 0,
        "non_real_photo_violations": 0,
        "tham_khao_bookable_leaks": 0,
    }
    agg_forensic_classes: Dict[str, int] = {}

    sys_keys = (
        "bc177_bed_aware_multi_room_hybrid",
        "baseline_1_price_only",
        "baseline_2_distance_only",
        "baseline_3_legacy_bc175_hybrid",
    )
    system_metric_buckets: Dict[str, List[Dict[str, float]]] = {k: [] for k in sys_keys}
    per_bucket_metrics: Dict[str, Dict[str, List[Dict[str, float]]]] = {
        "bucket_1_live_bookable_qa": {k: [] for k in sys_keys},
        "bucket_2_controlled_fixtures_and_guards": {k: [] for k in sys_keys},
        "bucket_3_six_region_expanded_catalog": {k: [] for k in sys_keys},
        "bucket_a_s01_s17": {k: [] for k in sys_keys},
        "bucket_b_6region_s18_s23": {k: [] for k in sys_keys},
    }
    determinism_checks: List[Dict[str, Any]] = []
    companion_checks: Dict[str, Any] = {}

    for sc in scenarios:
        sid = sc["id"]
        bucket_name = sc["bucket"]
        parent_bucket = sc["parent_bucket"]
        req_base = copy.deepcopy(sc["request_params"])
        is_zero_expected = bool(sc.get("is_zero_match_expected"))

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
            is_live_db = False
        else:
            client_use = live_client
            req_payload = dict(req_base, checkin=ci, checkout=co)
            use_cat = live_catalog
            use_ci, use_co = ci, co
            use_nights = stay_nights
            is_live_bookable = (sc.get("mode") == "bookable")
            is_live_db = True

        run_signatures: List[List[str]] = []
        body: Dict[str, Any] = {}
        t0 = time.perf_counter()
        for _ in range(3):
            resp = client_use.post("/api/recommendations", json=req_payload)
            assert resp.status_code == 200, f"{sid} HTTP {resp.status_code}: {resp.get_data(as_text=True)}"
            body = resp.get_json()
            run_signatures.append([_item_benchmark_key(x) for x in (body.get("recommendations") or [])])
        elapsed_ms = round((time.perf_counter() - t0) * 1000.0 / 3.0, 2)
        is_deterministic = (run_signatures[0] == run_signatures[1] == run_signatures[2])
        determinism_checks.append({
            "scenario_id": sid,
            "bucket": bucket_name,
            "runs": 3,
            "identical": is_deterministic,
            "top_3_keys": run_signatures[0][:3],
        })

        recs = list(body.get("recommendations") or [])

        hc = _audit_hard_constraints_and_photos(
            items=recs,
            req_payload=req_payload,
            hidden_hotel_ids=hidden_hotel_ids,
            estimated_hotel_ids=estimated_hotel_ids,
            hotel_service_map=hotel_service_map if is_live_bookable else {},
            price_lookup=price_lookup if is_live_bookable else None,
            stay_nights=use_nights,
            is_bookable_live=is_live_bookable,
            is_live_db=is_live_db,
            null_child_room_ids=null_child_room_ids,
            null_adult_room_ids=null_adult_room_ids,
            tham_khao_room_ids=tham_khao_room_ids,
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
            "photos_audited",
            "non_real_photo_violations",
            "tham_khao_bookable_leaks",
        ):
            agg_violations[k] += hc[k]
        for fcls, fcnt in hc["forensic_class_counts"].items():
            agg_forensic_classes[fcls] = agg_forensic_classes.get(fcls, 0) + fcnt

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
            and hc["non_real_photo_violations"] == 0
            and hc["tham_khao_bookable_leaks"] == 0
            and is_deterministic
        )

        extra_notes: Dict[str, Any] = {}
        if sid == "S04":
            r_10c = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "children": 10, "rooms": 1, "mode": "reference", "top_n": 10,
            })
            ok_10c = (r_10c.status_code == 200 and r_10c.get_json()["recommendations"] == [])
            extra_notes["null_child_2a_10c_rejected"] = ok_10c
            scenario_passed = scenario_passed and ok_10c and len(recs) >= 4
        elif sid == "S05":
            ok_4a = len(recs) >= 4 and all(int(x["max_adults"]) >= 4 for x in recs)
            extra_notes["single_room_4a_ids"] = [int(x["room_type_id"]) for x in recs]
            scenario_passed = scenario_passed and ok_4a
        elif sid == "S06":
            r_het = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 4, "children": 0, "rooms": 2,
                "city": "TP. Hồ Chí Minh", "bookable_only": True, "top_n": 10,
            })
            het_keys = [_item_benchmark_key(x) for x in r_het.get_json()["recommendations"]]
            has_het = ("combo:1=1,2=1" in het_keys)
            companion_checks["S06_heterogeneous_4a_2r_hcm"] = {"passed": has_het, "keys": het_keys}
            scenario_passed = scenario_passed and has_het and len(recs) >= 3
        elif sid == "S07":
            ok_tw = len(recs) >= 1 and recs[0]["checkout_items"] == {"1": 2}
            extra_notes["top_twin_combo"] = recs[0]["checkout_items"] if recs else None
            scenario_passed = scenario_passed and ok_tw
        elif sid == "S08":
            r_4a2c = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 4, "children": 2, "rooms": 2, "bookable_only": True, "top_n": 10,
            })
            j_4a2c = r_4a2c.get_json()
            hc_4a2c = _audit_hard_constraints_and_photos(
                j_4a2c["recommendations"],
                {"adults": 4, "children": 2, "rooms": 2, "bookable_only": True},
                hidden_hotel_ids, estimated_hotel_ids, hotel_service_map, price_lookup, stay_nights, True, True,
                null_child_room_ids, null_adult_room_ids, tham_khao_room_ids,
            )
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
            ok_soft = len(recs) == 7
            extra_notes["soft_preferred_retained_all_7_hcm"] = ok_soft
            scenario_passed = scenario_passed and ok_soft
        elif sid == "S10":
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
                    and all(
                        not x["is_estimated_coordinates"]
                        and float(x["distance_km"]) <= 10.0
                        and x.get("image_forensic_class") in ALLOWED_REAL_FORENSIC_CLASSES
                        for x in lm_recs
                    )
                )
                all_lm_ok = all_lm_ok and lm_ok
                lm_results.append({"query": q_txt, "slug": lm_info.get("slug"), "count": len(lm_recs), "passed": lm_ok})
            companion_checks["S11_all_6_region_landmarks"] = {"passed": all_lm_ok, "landmarks": lm_results}
            scenario_passed = scenario_passed and all_lm_ok and len(recs) >= 4
        elif sid == "S12":
            no_298 = all(int(x["hotel_id"]) != 298 for x in recs)
            r_1r = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "children": 2, "rooms": 1,
                "landmark_query": "gần chợ Đà Lạt", "radius_km": 5.0, "mode": "reference", "top_n": 10,
            })
            j_1r = r_1r.get_json()
            # In BC177, check if any newly roomed Đà Lạt room validly fits 2A+2C in 1 room OR honest 0 with 2-room relaxation
            recs_1r = j_1r["recommendations"]
            ok_1r = (
                all(int(x["hotel_id"]) != 298 for x in recs_1r)
                and (
                    (recs_1r == [] and j_1r["silent_fallback_applied"] is False and any((o.get("adjust_params") or {}).get("rooms") == 2 for o in (j_1r.get("zero_match_diagnostics") or {}).get("relaxation_suggestions", [])))
                    or all(int(x["total_max_adults"]) >= 2 and int(x["total_max_children"]) >= 2 and int(x["total_max_capacity"]) >= 4 for x in recs_1r)
                )
            )
            companion_checks["S12_dalat_null_child_and_1r_guard"] = {"no_ks298_leak": no_298, "strict_1r_valid_or_honest_zero": ok_1r, "passed": no_298 and ok_1r}
            scenario_passed = scenario_passed and no_298 and ok_1r and len(recs) >= 1
        elif sid == "S13":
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
            distinct_h = {int(x["hotel_id"]) for x in recs}
            no_392 = (392 not in distinct_h)
            lm_dn = (body.get("landmark_resolved") or {}).get("slug") == "khu-du-lich-dai-nam"
            ok_dn = no_392 and lm_dn and len(distinct_h) >= 10
            extra_notes["dai_nam_verified_hotel_count"] = len(distinct_h)
            extra_notes["excluded_can_ho_392"] = no_392
            scenario_passed = scenario_passed and ok_dn
        elif sid == "S15":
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
            got_keys = [_item_benchmark_key(x) for x in recs]
            ok_switch = ("combo:1=2" not in got_keys and "combo:1=1,2=1" in got_keys)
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
        elif sid == "S18":
            # TP.HCM District 1: expanded official rooms visible in reference, ONLY KS #1/#2 in bookable_only
            r_bk = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
                "landmark_query": "gần Chợ Bến Thành", "radius_km": 3.0, "bookable_only": True, "top_n": 20,
            })
            bk_recs = r_bk.get_json()["recommendations"]
            bk_hotels = {int(x["hotel_id"]) for x in bk_recs}
            bk_no_tham_khao = (bk_hotels == {1, 2}) and all(int(x["room_type_id"]) not in tham_khao_room_ids for x in bk_recs)
            ref_all_advisory = all(x["bookable"] is False and x["actual_price_vnd"] is None for x in recs)
            has_new167 = any(int(x["hotel_id"]) > 345 for x in recs)
            extra_notes = {"bookable_hotels": sorted(bk_hotels), "zero_tham_khao_bookable": bk_no_tham_khao, "expanded_new167_present": has_new167}
            companion_checks["S18_hcm_d1_bookable_separation"] = {"passed": bk_no_tham_khao and ref_all_advisory and has_new167, **extra_notes}
            scenario_passed = scenario_passed and bk_no_tham_khao and ref_all_advisory and has_new167 and len(recs) >= 10
        elif sid == "S19":
            # Bình Dương TDM/Đại Nam: expanded official rooms visible in reference, ZERO bookable stock in bookable_only
            r_bk = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
                "landmark_query": "gần trung tâm Thủ Dầu Một", "radius_km": 10.0, "bookable_only": True, "top_n": 20,
            })
            j_bk = r_bk.get_json()
            bk_zero = (j_bk["recommendations"] == [] and j_bk["silent_fallback_applied"] is False)
            ref_all_advisory = all(x["bookable"] is False and x["actual_price_vnd"] is None for x in recs)
            has_expanded_rooms = any(bool(x.get("has_reference_rooms")) for x in recs)
            extra_notes = {"binh_duong_bookable_zero": bk_zero, "distinct_hotels": len({int(x["hotel_id"]) for x in recs}), "has_expanded_official_rooms": has_expanded_rooms}
            companion_checks["S19_binh_duong_zero_fake_bookable"] = {"passed": bk_zero and ref_all_advisory and has_expanded_rooms, **extra_notes}
            scenario_passed = scenario_passed and bk_zero and ref_all_advisory and has_expanded_rooms and len(recs) >= 10
        elif sid == "S20":
            # Vũng Tàu / Hồ Tràm Resort: expanded Resorts visible in reference, ZERO bookable Resorts in bookable_only
            r_bk = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
                "city": "Vũng Tàu", "property_type": "Resort", "bookable_only": True, "top_n": 20,
            })
            j_bk = r_bk.get_json()
            bk_zero = (j_bk["recommendations"] == [] and j_bk["silent_fallback_applied"] is False)
            ref_all_advisory = all(x["bookable"] is False and x["actual_price_vnd"] is None and x["property_type"] == "Resort" for x in recs)
            has_new167 = any(int(x["hotel_id"]) > 345 for x in recs)
            extra_notes = {"vung_tau_resort_bookable_zero": bk_zero, "distinct_resorts": len({int(x["hotel_id"]) for x in recs}), "expanded_new167_present": has_new167}
            companion_checks["S20_vung_tau_ho_tram_resort_separation"] = {"passed": bk_zero and ref_all_advisory and has_new167, **extra_notes}
            scenario_passed = scenario_passed and bk_zero and ref_all_advisory and has_new167 and len(recs) >= 8
        elif sid == "S21":
            # Hà Nội Old Quarter / Hoàn Kiếm: expanded official rooms in reference, ONLY KS #3 in bookable_only
            r_bk = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
                "landmark_query": "gần Hồ Hoàn Kiếm", "radius_km": 3.0, "bookable_only": True, "top_n": 20,
            })
            bk_recs = r_bk.get_json()["recommendations"]
            bk_hotels = {int(x["hotel_id"]) for x in bk_recs}
            bk_only_ks3 = (bk_hotels == {3}) and all(int(x["room_type_id"]) not in tham_khao_room_ids for x in bk_recs)
            ref_all_advisory = all(x["bookable"] is False and x["actual_price_vnd"] is None for x in recs)
            has_new167 = any(int(x["hotel_id"]) > 345 for x in recs)
            extra_notes = {"bookable_hotels": sorted(bk_hotels), "only_ks3_bookable": bk_only_ks3, "expanded_new167_present": has_new167}
            companion_checks["S21_hanoi_hoan_kiem_bookable_separation"] = {"passed": bk_only_ks3 and ref_all_advisory and has_new167, **extra_notes}
            scenario_passed = scenario_passed and bk_only_ks3 and ref_all_advisory and has_new167 and len(recs) >= 10
        elif sid == "S22":
            # Đà Lạt Family / Homestay: expanded Đà Lạt hotels & Homestays in reference, 0 bookable / 0 hidden demos
            r_hs_ref = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
                "city": "Đà Lạt", "property_type": "Homestay", "mode": "reference", "include_directory_hotels": True, "top_n": 20,
            })
            hs_ref_recs = r_hs_ref.get_json()["recommendations"]
            ok_hs_ref = (
                len(hs_ref_recs) >= 5
                and all(int(x["hotel_id"]) not in hidden_hotel_ids and x["property_type"] == "Homestay" and x["bookable"] is False for x in hs_ref_recs)
                and all(x.get("image_forensic_class") in ALLOWED_REAL_FORENSIC_CLASSES for x in hs_ref_recs)
            )
            r_hs_bk = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
                "city": "Đà Lạt", "property_type": "Homestay", "bookable_only": True, "top_n": 20,
            })
            ok_hs_bk_zero = (r_hs_bk.get_json()["recommendations"] == [] and r_hs_bk.get_json()["silent_fallback_applied"] is False)
            ref_all_advisory = all(x["bookable"] is False and x["actual_price_vnd"] is None for x in recs)
            has_new167 = any(int(x["hotel_id"]) > 345 for x in recs)
            extra_notes = {"dalat_ref_homestays": len(hs_ref_recs), "dalat_bookable_homestay_zero": ok_hs_bk_zero, "expanded_new167_present": has_new167}
            companion_checks["S22_dalat_family_homestay_separation"] = {"passed": ok_hs_ref and ok_hs_bk_zero and ref_all_advisory and has_new167, **extra_notes}
            scenario_passed = scenario_passed and ok_hs_ref and ok_hs_bk_zero and ref_all_advisory and has_new167 and len(recs) >= 10
        elif sid == "S23":
            # Đà Nẵng Mỹ Khê Resort: expanded Resorts in reference, ONLY KS #4 in bookable_only
            r_bk = live_client.post("/api/recommendations", json={
                "checkin": ci, "checkout": co, "adults": 2, "rooms": 1,
                "landmark_query": "gần Biển Mỹ Khê", "property_type": "Resort", "radius_km": 10.0, "bookable_only": True, "top_n": 20,
            })
            bk_recs = r_bk.get_json()["recommendations"]
            bk_hotels = {int(x["hotel_id"]) for x in bk_recs}
            bk_only_ks4 = (bk_hotels == {4}) and all(int(x["room_type_id"]) not in tham_khao_room_ids for x in bk_recs)
            ref_all_advisory = all(x["bookable"] is False and x["actual_price_vnd"] is None and x["property_type"] == "Resort" for x in recs)
            has_new167 = any(int(x["hotel_id"]) > 345 for x in recs)
            extra_notes = {"bookable_hotels": sorted(bk_hotels), "only_ks4_bookable": bk_only_ks4, "expanded_new167_present": has_new167}
            companion_checks["S23_danang_my_khe_resort_separation"] = {"passed": bk_only_ks4 and ref_all_advisory and has_new167, **extra_notes}
            scenario_passed = scenario_passed and bk_only_ks4 and ref_all_advisory and has_new167 and len(recs) >= 8

        # Compute agent-authored domain-rule specification benchmark metrics + 3 baselines
        ranking_block: Optional[Dict[str, Any]] = None
        if not is_zero_expected:
            ideal_grades = _ideal_grades_for_scenario(sc)
            bc177_grades = [_grade_item(it, sc) for it in recs]
            legacy_items = _run_legacy_bc175_baseline(use_cat, req_payload, use_ci, use_co)
            legacy_grades = [_grade_item(it, sc) for it in legacy_items]
            price_items, dist_items = _run_naive_baselines(recs, legacy_items)
            price_grades = [_grade_item(it, sc) for it in price_items]
            dist_grades = [_grade_item(it, sc) for it in dist_items]

            m_bc177 = _compute_ranking_metrics(bc177_grades, ideal_grades)
            m_price = _compute_ranking_metrics(price_grades, ideal_grades)
            m_dist = _compute_ranking_metrics(dist_grades, ideal_grades)
            m_leg = _compute_ranking_metrics(legacy_grades, ideal_grades)

            for s_key, m_val in (
                ("bc177_bed_aware_multi_room_hybrid", m_bc177),
                ("baseline_1_price_only", m_price),
                ("baseline_2_distance_only", m_dist),
                ("baseline_3_legacy_bc175_hybrid", m_leg),
            ):
                system_metric_buckets[s_key].append(m_val)
                per_bucket_metrics[bucket_name][s_key].append(m_val)
                per_bucket_metrics[parent_bucket][s_key].append(m_val)

            ranking_block = {
                "returned_count": len(recs),
                "top_5_keys": [_item_benchmark_key(x) for x in recs[:5]],
                "top_5_grades": bc177_grades[:5],
                "bc177": m_bc177,
                "baseline_1_price_only": m_price,
                "baseline_2_distance_only": m_dist,
                "baseline_3_legacy_bc175_hybrid": m_leg,
            }

        scenario_reports.append({
            "id": sid,
            "bucket": bucket_name,
            "parent_bucket": parent_bucket,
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

    # Exercise VNĐ ML status + W2-AI-01 dry-run consented CSV validator
    vnd_ml_and_csv_audit = _exercise_w2_ai_01_vnd_csv_dry_run()

    # 100-call warm latency benchmark on the REAL default-loader production Flask runtime path
    prod_bench_app = create_app(internal_api_token=internal_tok)
    prod_bench_client = prod_bench_app.test_client()
    prod_bench_client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = internal_tok
    bench_payloads = [
        {"checkin": ci, "checkout": co, "adults": 2, "rooms": 1, "bed_types": ["twin"], "bed_mode": "required", "bookable_only": True, "top_n": 10},
        {"checkin": ci, "checkout": co, "adults": 4, "rooms": 2, "city": "TP. Hồ Chí Minh", "bookable_only": True, "top_n": 10},
        {"checkin": ci, "checkout": co, "adults": 6, "rooms": 3, "bookable_only": True, "top_n": 10},
        {"checkin": ci, "checkout": co, "adults": 2, "rooms": 1, "landmark_query": "Khách sạn gần Đại Nam", "property_type": "Khách sạn", "radius_km": 10.0, "mode": "reference", "top_n": 15},
        {"checkin": ci, "checkout": co, "adults": 2, "rooms": 1, "landmark_query": "gần Hồ Hoàn Kiếm", "radius_km": 3.0, "mode": "reference", "top_n": 15},
    ]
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

    baseline_comparison = {k: _aggregate_metrics(system_metric_buckets[k]) for k in sys_keys}
    stratified_bucket_comparison = {
        b_name: {k: _aggregate_metrics(b_map[k]) for k in sys_keys}
        for b_name, b_map in per_bucket_metrics.items()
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
    real_photo_purity_ok = (agg_violations["non_real_photo_violations"] == 0 and agg_violations["photos_audited"] > 0)
    tham_khao_separation_ok = (agg_violations["tham_khao_bookable_leaks"] == 0)

    bucket_pass_summary = {}
    for b_key in ("bucket_1_live_bookable_qa", "bucket_2_controlled_fixtures_and_guards", "bucket_3_six_region_expanded_catalog"):
        b_items = [s for s in scenario_reports if s["bucket"] == b_key]
        bucket_pass_summary[b_key] = {
            "total": len(b_items),
            "passed": sum(1 for s in b_items if s["passed"]),
            "scenario_ids": [s["id"] for s in b_items],
        }

    report = {
        "evaluation_id": "BC177_AI_QUALITY_EVAL_23_SCENARIOS",
        "generated_at": get_business_now().isoformat(timespec="seconds"),
        "benchmark_type": "domain_rule_specification_benchmark (agent_authored)",
        "benchmark_file": str(BENCHMARK_PATH.relative_to(REPO_ROOT)).replace("\\", "/"),
        "solver_name_vi": SOLVER_NAME_VI,
        "is_ml_prediction": False,
        "academic_honesty_disclaimer": (
            "Objective hard-constraint compliance (0.0% violation across 10 dimensions, live GIA_PHONG "
            "price parity, Governance v2.3 real-photo forensic purity, and bookable-vs-tham_khao separation) "
            "is reported separately from ranking metrics (Precision@K, NDCG@K, MRR). Ranking grades come "
            "from `bc177_domain_rule_benchmark.json`, explicitly labeled `domain_rule_specification_benchmark "
            "(agent_authored)` — NOT independent external human annotators and NOT production click/booking logs. "
            "The multi-room allocator is a deterministic combinatorial algorithm ('Thuật toán tối ưu tổ hợp phòng'), "
            "not Machine Learning. VNĐ ML price prediction remains strictly CHUA_DU_DU_LIEU (is_ml_prediction=false)."
        ),
        "live_catalog_snapshot_bc177": {
            "total_loai_phong": len(live_catalog["rooms"]),
            "null_adult_capacity_tham_khao_rooms": len(null_adult_room_ids),
            "tham_khao_rooms_total": len(tham_khao_room_ids),
            "public_roomed_hotels": len(public_roomed_hotels),
            "empty_directory_reference_hotels": len(live_catalog.get("directory_reference_hotels", [])),
            "remaining_estimated_coord_roomed_hotels": len(estimated_hotel_ids),
            "structured_bed_rows": len(live_catalog.get("room_beds", [])),
            "verified_landmarks": len(live_catalog.get("landmarks", [])),
            "has_bc177_image_forensics": bool(live_catalog.get("has_bc177_image_forensics")),
        },
        "summary": {
            "scenarios_total": len(scenario_reports),
            "scenarios_passed": sum(1 for s in scenario_reports if s["passed"]),
            "all_scenarios_passed": all_scenarios_passed,
            "bucket_pass_summary": bucket_pass_summary,
            "total_recommended_items_audited": agg_violations["total_items_audited"],
            "all_hard_constraint_violations_zero_pct": all_zero_violations,
            "live_gia_phong_price_parity_checked": agg_violations["price_parity_checked"],
            "live_gia_phong_price_parity_mismatches": agg_violations["price_parity_mismatches"],
            "live_gia_phong_price_parity_pass": price_parity_ok,
            "real_photo_forensic_audited_count": agg_violations["photos_audited"],
            "non_real_photo_violations": agg_violations["non_real_photo_violations"],
            "real_photo_forensic_purity_pass": real_photo_purity_ok,
            "real_photo_forensic_class_breakdown": agg_forensic_classes,
            "tham_khao_bookable_leaks": agg_violations["tham_khao_bookable_leaks"],
            "tham_khao_separation_pass": tham_khao_separation_ok,
            "determinism_3x_identical_scenarios": f"{det_passed_cnt}/{len(determinism_checks)}",
            "determinism_stability_pct": round(100.0 * det_passed_cnt / max(1, len(determinism_checks)), 2),
            "domain_rule_benchmark_precision_at_3": baseline_comparison["bc177_bed_aware_multi_room_hybrid"]["mean_precision_at_3"],
            "domain_rule_benchmark_precision_at_3_adaptive": baseline_comparison["bc177_bed_aware_multi_room_hybrid"]["mean_precision_at_3_adaptive"],
            "domain_rule_benchmark_ndcg_at_3": baseline_comparison["bc177_bed_aware_multi_room_hybrid"]["mean_ndcg_at_3"],
            "domain_rule_benchmark_ndcg_at_5": baseline_comparison["bc177_bed_aware_multi_room_hybrid"]["mean_ndcg_at_5"],
            "domain_rule_benchmark_mrr": baseline_comparison["bc177_bed_aware_multi_room_hybrid"]["mean_mrr"],
            "latency_p50_ms": latency_summary["p50_ms"],
            "latency_p95_ms": latency_summary["p95_ms"],
            "vnd_ml_and_w2_ai_01_pass": vnd_ml_and_csv_audit["passed"],
        },
        "hard_constraint_violation_rates_pct": violation_rates_pct,
        "hard_constraint_raw_counts": agg_violations,
        "four_way_baseline_comparison_overall": baseline_comparison,
        "stratified_bucket_baseline_comparison": stratified_bucket_comparison,
        "vnd_ml_status_and_w2_ai_01_dry_run": vnd_ml_and_csv_audit,
        "latency_benchmark_100_calls": latency_summary,
        "determinism_3x_audit": determinism_checks,
        "companion_checks": companion_checks,
        "scenarios": scenario_reports,
    }

    OUTPUT_REPORT_PATH.parent.mkdir(parents=True, exist_ok=True)
    OUTPUT_REPORT_PATH.write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")

    print("=== BC177 23-SCENARIO AI QUALITY EVALUATION (domain_rule_specification_benchmark [agent_authored]) ===")
    print(f"Scenarios passed: {report['summary']['scenarios_passed']}/{report['summary']['scenarios_total']}")
    for b_k, b_v in bucket_pass_summary.items():
        print(f"  {b_k:42s}: {b_v['passed']}/{b_v['total']} ({', '.join(b_v['scenario_ids'])})")
    print(f"Total items audited: {agg_violations['total_items_audited']}")
    print(f"All 10 hard-constraint violation rates == 0.0%: {all_zero_violations}")
    print(f"Live GIA_PHONG price parity: {agg_violations['price_parity_checked']} checked, {agg_violations['price_parity_mismatches']} mismatches")
    print(f"Real-photo forensic purity: {agg_violations['photos_audited']} photos audited, {agg_violations['non_real_photo_violations']} non-real violations | classes={agg_forensic_classes}")
    print(f"tham_khao bookable leaks: {agg_violations['tham_khao_bookable_leaks']}")
    print(f"VNĐ ML status & W2-AI-01 dry-run CSV validator: readiness={vnd_ml_and_csv_audit['vnd_ml_readiness']}, is_ml={vnd_ml_and_csv_audit['is_ml_prediction']}, pass={vnd_ml_and_csv_audit['passed']}")
    print(f"Determinism (3/3 identical): {det_passed_cnt}/{len(determinism_checks)}")
    print(f"Latency (100 calls): p50={latency_summary['p50_ms']}ms, p95={latency_summary['p95_ms']}ms, max={latency_summary['max_ms']}ms")
    print("--- 4-Way Domain-Rule Specification Benchmark (agent_authored) Comparison ---")
    for name, m in baseline_comparison.items():
        print(
            f"  {name:36s} | P@3={m['mean_precision_at_3']:.4f} (adapt {m['mean_precision_at_3_adaptive']:.4f}) "
            f"| NDCG@3={m['mean_ndcg_at_3']:.4f} | NDCG@5={m['mean_ndcg_at_5']:.4f} | MRR={m['mean_mrr']:.4f}"
        )
    if not (
        all_scenarios_passed
        and all_zero_violations
        and price_parity_ok
        and real_photo_purity_ok
        and tham_khao_separation_ok
        and vnd_ml_and_csv_audit["passed"]
        and det_passed_cnt == len(determinism_checks)
    ):
        print("FAILED SCENARIOS:")
        for s in scenario_reports:
            if not s["passed"]:
                print(f"  - {s['id']} ({s['name']}): violations={s['hard_constraint_audit']['violation_details']} extra={s['extra_notes']}")
        return 1
    print(f"Saved report -> {OUTPUT_REPORT_PATH}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
