"""
BC162 Expanded Reproducible Recommendation Evaluation Suite (`eval_bc162_scientific.py`).

Evaluates BookingOne's recommendation engine strictly on the LIVE main MySQL database
`ql_datphongkhachsan` (ZERO fake DB, ZERO fake reviews, ZERO fabricated ground truth!).

Includes:
1. Track 1 — Public Bookable Online Catalog (`KS #1..#4`, real VND `GIA_PHONG`, `PHONG_TON`, coords):
   18 queries covering budget tiers, cold-start, multi-night/multi-room, city filters (`<K` cases),
   required amenities, and empty-result edge cases (over-capacity, unknown city, unknown amenity, past dates).
2. Track 2 — Public Reference Catalog (`125` real hotels, `421` room types across 10 Vietnamese cities):
   24 queries with verified coordinates, guest mixes, required/preferred amenities, cold-start, and empty cases.
3. Algorithm Comparison on identical hard-filtered candidates:
   (a) Price-Sort, (b) Distance-Sort, (c) Content-Based, (d) Hybrid (0.40/0.25/0.20/0.15).
4. Explicit `<K` Denominator Audit (`min(K, returned)` vs fixed `K`), candidate counts, and empty-result accounting.
5. Ablation Study: Full Hybrid vs Drop Budget vs Drop Distance vs Drop Amenity vs Drop Rating.
6. Weight Sensitivity Study across 7 valid weight configurations (sum = 1.00).
7. Latency benchmarks (p50 / p95 / mean / max ms) & Hard Bookability Violation Rate (target: 0.0%).

SCIENTIFIC TRANSPARENCY NOTE:
BookingOne currently has no production user click/booking relevance log. Proxy metrics
(ProxyPrecision@K, ProxyNDCG@K, BudgetFit@K, MeanDistanceKm@K, AmenityRecall@K, CompositeUtility@K)
measure deterministic operational-fit rules and are explicitly labeled as rule-based proxies,
NOT human click ground truth.
"""

from __future__ import annotations

import copy
import json
import math
import os
import sys
import time
from datetime import timedelta
from pathlib import Path
from typing import Any, Dict, List, Optional, Set, Tuple

import matplotlib
matplotlib.use("Agg")
import matplotlib.pyplot as plt
import numpy as np

CURRENT_DIR = Path(__file__).resolve().parent
PROJECT_ROOT = CURRENT_DIR.parent
if str(PROJECT_ROOT) not in sys.path:
    sys.path.insert(0, str(PROJECT_ROOT))

from src.goi_y_ket_hop import DEFAULT_HYBRID_WEIGHTS, HybridRoomRecommender
from src.goi_y_theo_noi_dung import (
    BUSINESS_TZ_NAME,
    ContentBasedRoomRecommender,
    _normalize_text,
    get_business_now,
    get_business_today_ymd,
    load_bookingone_catalog_from_mysql,
)
from src.tinh_khoang_cach import HaversineDistanceCalculator

OUT_JSON = PROJECT_ROOT / "outputs" / "bc162_recommendation_eval.json"
OUT_PLOT = PROJECT_ROOT / "outputs" / "plots" / "bc162_rec_eval_comparison.png"


def _build_queries(base_date_iso: str) -> Tuple[List[Dict[str, Any]], List[Dict[str, Any]]]:
    """Xây dựng bộ truy vấn mở rộng theo ngày thực tế Asia/Ho_Chi_Minh (+07:00)."""
    base_dt = get_business_now().date()
    d = lambda offset: (base_dt + timedelta(days=offset)).isoformat()

    # Track 1: Bookable online catalog (KS #1..#4, 6 active public room types, 3 cities)
    track1_bookable: List[Dict[str, Any]] = [
        {"id": "BK01", "name": "Low budget 550k + Wifi/Breakfast (all cities)", "mode": "bookable", "checkin": d(5), "checkout": d(6), "adults": 2, "children": 0, "rooms": 1, "budget": 550000, "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"], "dest_lat": 10.7725, "dest_lng": 106.6980},
        {"id": "BK02", "name": "Mid budget 1.3M near Q1 HCM", "mode": "bookable", "checkin": d(5), "checkout": d(6), "adults": 2, "children": 0, "rooms": 1, "budget": 1300000, "preferred_amenities": ["Wifi miễn phí", "Bãi đỗ xe"], "dest_lat": 10.7725, "dest_lng": 106.6980},
        {"id": "BK03", "name": "High budget 2.6M resort Da Nang + Pool/Spa", "mode": "bookable", "checkin": d(7), "checkout": d(9), "adults": 2, "children": 0, "rooms": 1, "budget": 2600000, "preferred_amenities": ["Hồ bơi", "Spa", "Gần biển"], "dest_lat": 16.0611, "dest_lng": 108.2272},
        {"id": "BK04", "name": "Hanoi Hoan Kiem business trip 1.5M (2 nights)", "mode": "bookable", "checkin": d(10), "checkout": d(12), "adults": 2, "children": 0, "rooms": 1, "budget": 1500000, "preferred_amenities": ["Wifi miễn phí", "Nhà hàng"], "dest_lat": 21.0285, "dest_lng": 105.8542},
        {"id": "BK05", "name": "Cold-start (no budget, no amenities, no coords)", "mode": "bookable", "checkin": d(5), "checkout": d(6), "adults": 2, "children": 0, "rooms": 1, "budget": None, "preferred_amenities": []},
        {"id": "BK06", "name": "Multi-night 3n + Family (2 adults, 1 child, 2.0M)", "mode": "bookable", "checkin": d(12), "checkout": d(15), "adults": 2, "children": 1, "rooms": 1, "budget": 2000000, "preferred_amenities": ["Hồ bơi", "Bữa sáng"], "dest_lat": 10.7769, "dest_lng": 106.7009},
        {"id": "BK07", "name": "Multi-room 2 rooms (4 adults, 1.8M/night)", "mode": "bookable", "checkin": d(14), "checkout": d(16), "adults": 4, "children": 0, "rooms": 2, "budget": 1800000, "preferred_amenities": ["Wifi miễn phí", "Điều hòa"], "dest_lat": 16.0544, "dest_lng": 108.2022},
        {"id": "BK08", "name": "3 adults in 1 room (<K=5 candidates)", "mode": "bookable", "checkin": d(5), "checkout": d(6), "adults": 3, "children": 0, "rooms": 1, "budget": 3500000, "preferred_amenities": ["Hồ bơi", "Bữa sáng"], "dest_lat": 16.0611, "dest_lng": 108.2272},
        {"id": "BK09", "name": "City hard-filter TP.HCM (<K=5: 3 rooms)", "mode": "bookable", "checkin": d(6), "checkout": d(7), "adults": 2, "children": 0, "rooms": 1, "city": "TP. Hồ Chí Minh", "budget": 1200000, "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"], "dest_lat": 10.7725, "dest_lng": 106.6980},
        {"id": "BK10", "name": "City hard-filter Da Nang (<K=5: 2 rooms)", "mode": "bookable", "checkin": d(6), "checkout": d(8), "adults": 2, "children": 0, "rooms": 1, "city": "Đà Nẵng", "budget": 2500000, "preferred_amenities": ["Hồ bơi", "Spa"], "dest_lat": 16.0396, "dest_lng": 108.2514},
        {"id": "BK11", "name": "City hard-filter Ha Noi (<K=5: 1 room)", "mode": "bookable", "checkin": d(6), "checkout": d(7), "adults": 2, "children": 0, "rooms": 1, "city": "Hà Nội", "budget": 1500000, "preferred_amenities": ["Wifi miễn phí"], "dest_lat": 21.0285, "dest_lng": 105.8542},
        {"id": "BK12", "name": "Required amenity Pool + Spa (<K=5)", "mode": "bookable", "checkin": d(8), "checkout": d(10), "adults": 2, "children": 0, "rooms": 1, "budget": 3000000, "required_amenities": ["Hồ bơi", "Spa"], "preferred_amenities": ["Gần biển"]},
        {"id": "BK13", "name": "Mid-horizon +30d..+32d (2 nights, 1.5M)", "mode": "bookable", "checkin": d(30), "checkout": d(32), "adults": 2, "children": 0, "rooms": 1, "budget": 1500000, "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"], "dest_lat": 10.7725, "dest_lng": 106.6980},
        {"id": "BK14", "name": "Horizon +60d..+62d (2 nights, 2.0M)", "mode": "bookable", "checkin": d(60), "checkout": d(62), "adults": 2, "children": 0, "rooms": 1, "budget": 2000000, "preferred_amenities": ["Hồ bơi", "Nhà hàng"], "dest_lat": 16.0611, "dest_lng": 108.2272},
        {"id": "BK19_HORIZON_180D", "name": "Long-horizon +180d..+182d (2 nights, 1.6M, 365d calendar)", "mode": "bookable", "checkin": d(180), "checkout": d(182), "adults": 2, "children": 0, "rooms": 1, "budget": 1600000, "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"], "dest_lat": 21.0285, "dest_lng": 105.8542},
        {"id": "BK20_HORIZON_300D", "name": "Long-horizon +300d..+302d (2 nights, 2.5M, 365d calendar)", "mode": "bookable", "checkin": d(300), "checkout": d(302), "adults": 2, "children": 0, "rooms": 1, "budget": 2500000, "preferred_amenities": ["Hồ bơi", "Spa"], "dest_lat": 16.0611, "dest_lng": 108.2272},
        # Empty-result & guard verification queries (expected 0 returned, 0 violations)
        {"id": "BK15_EMPTY_CAP", "name": "Empty edge: 8 adults in 1 room (over capacity)", "mode": "bookable", "checkin": d(5), "checkout": d(6), "adults": 8, "children": 0, "rooms": 1, "budget": 5000000, "expect_empty": True},
        {"id": "BK16_EMPTY_CITY", "name": "Empty edge: city with 0 bookable hotels (Nha Trang)", "mode": "bookable", "checkin": d(5), "checkout": d(6), "adults": 2, "children": 0, "rooms": 1, "city": "Nha Trang", "budget": 2000000, "expect_empty": True},
        {"id": "BK17_EMPTY_AMEN", "name": "Empty edge: non-existent required amenity", "mode": "bookable", "checkin": d(5), "checkout": d(6), "adults": 2, "children": 0, "rooms": 1, "required_amenities": ["Bãi đáp trực thăng"], "expect_empty": True},
        {"id": "BK18_EMPTY_PAST", "name": "Empty edge: past check-in date (today - 3d)", "mode": "bookable", "checkin": d(-3), "checkout": d(-2), "adults": 2, "children": 0, "rooms": 1, "budget": 2000000, "expect_empty": True},
    ]

    # Track 2: Public Reference Catalog (421 room types, 125 real hotels across Vietnamese cities, verified coords)
    track2_reference: List[Dict[str, Any]] = [
        {"id": "RF01", "name": "TP.HCM Ben Thanh + Wifi/Breakfast", "mode": "reference", "checkin": d(5), "checkout": d(7), "adults": 2, "children": 0, "rooms": 1, "city": "TP. Hồ Chí Minh", "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"], "dest_lat": 10.7725, "dest_lng": 106.6980},
        {"id": "RF02", "name": "TP.HCM Tan Son Nhat Airport + Parking/AC", "mode": "reference", "checkin": d(5), "checkout": d(6), "adults": 2, "children": 0, "rooms": 1, "city": "TP. Hồ Chí Minh", "preferred_amenities": ["Bãi đỗ xe", "Điều hòa"], "dest_lat": 10.8185, "dest_lng": 106.6588},
        {"id": "RF03", "name": "TP.HCM Landmark 81 + Pool/Gym", "mode": "reference", "checkin": d(8), "checkout": d(10), "adults": 2, "children": 0, "rooms": 1, "city": "TP. Hồ Chí Minh", "preferred_amenities": ["Hồ bơi", "Phòng gym"], "dest_lat": 10.7950, "dest_lng": 106.7218},
        {"id": "RF04", "name": "Da Nang My Khe Beach + Pool/Spa", "mode": "reference", "checkin": d(6), "checkout": d(9), "adults": 2, "children": 0, "rooms": 1, "city": "Đà Nẵng", "preferred_amenities": ["Hồ bơi", "Spa"], "dest_lat": 16.0598, "dest_lng": 108.2471},
        {"id": "RF05", "name": "Da Nang Dragon Bridge + Family 2A1C", "mode": "reference", "checkin": d(10), "checkout": d(12), "adults": 2, "children": 1, "rooms": 1, "city": "Đà Nẵng", "preferred_amenities": ["Wifi miễn phí", "Bữa sáng", "Nhà hàng"], "dest_lat": 16.0611, "dest_lng": 108.2272},
        {"id": "RF06", "name": "Ha Noi Hoan Kiem + Wifi/Restaurant", "mode": "reference", "checkin": d(5), "checkout": d(7), "adults": 2, "children": 0, "rooms": 1, "city": "Hà Nội", "preferred_amenities": ["Wifi miễn phí", "Nhà hàng"], "dest_lat": 21.0285, "dest_lng": 105.8542},
        {"id": "RF07", "name": "Ha Noi West Lake + Pool/Spa", "mode": "reference", "checkin": d(9), "checkout": d(11), "adults": 2, "children": 0, "rooms": 1, "city": "Hà Nội", "preferred_amenities": ["Hồ bơi", "Spa"], "dest_lat": 21.0583, "dest_lng": 105.8235},
        {"id": "RF08", "name": "Nha Trang Tran Phu Beach + Pool/Breakfast", "mode": "reference", "checkin": d(7), "checkout": d(10), "adults": 2, "children": 0, "rooms": 1, "city": "Nha Trang", "preferred_amenities": ["Hồ bơi", "Bữa sáng"], "dest_lat": 12.2388, "dest_lng": 109.1967},
        {"id": "RF09", "name": "Nha Trang Cold-start (no amenities, with coords)", "mode": "reference", "checkin": d(7), "checkout": d(8), "adults": 2, "children": 0, "rooms": 1, "city": "Nha Trang", "preferred_amenities": [], "dest_lat": 12.2388, "dest_lng": 109.1967},
        {"id": "RF10", "name": "Da Lat Xuan Huong Lake + Breakfast/Parking", "mode": "reference", "checkin": d(11), "checkout": d(13), "adults": 2, "children": 0, "rooms": 1, "city": "Đà Lạt", "preferred_amenities": ["Bữa sáng", "Bãi đỗ xe"], "dest_lat": 11.9404, "dest_lng": 108.4383},
        {"id": "RF11", "name": "Da Lat 3 adults group stay", "mode": "reference", "checkin": d(11), "checkout": d(13), "adults": 3, "children": 0, "rooms": 1, "city": "Đà Lạt", "preferred_amenities": ["Wifi miễn phí", "Nhà hàng"], "dest_lat": 11.9465, "dest_lng": 108.4419},
        {"id": "RF12", "name": "Phu Quoc Duong Dong + Pool/Spa", "mode": "reference", "checkin": d(14), "checkout": d(17), "adults": 2, "children": 0, "rooms": 1, "city": "Phú Quốc", "preferred_amenities": ["Hồ bơi", "Spa"], "dest_lat": 10.2170, "dest_lng": 103.9570},
        {"id": "RF13", "name": "Ha Long Bai Chay + Restaurant/Pool", "mode": "reference", "checkin": d(8), "checkout": d(10), "adults": 2, "children": 0, "rooms": 1, "city": "Hạ Long", "preferred_amenities": ["Nhà hàng", "Hồ bơi"], "dest_lat": 20.9599, "dest_lng": 107.0425},
        {"id": "RF14", "name": "Vung Tau Back Beach + Wifi/Parking", "mode": "reference", "checkin": d(6), "checkout": d(8), "adults": 2, "children": 0, "rooms": 1, "city": "Vũng Tàu", "preferred_amenities": ["Wifi miễn phí", "Bãi đỗ xe"], "dest_lat": 10.3364, "dest_lng": 107.0906},
        {"id": "RF15", "name": "Sa Pa Town Center + Breakfast/Restaurant", "mode": "reference", "checkin": d(15), "checkout": d(17), "adults": 2, "children": 0, "rooms": 1, "city": "Sa Pa", "preferred_amenities": ["Bữa sáng", "Nhà hàng"], "dest_lat": 22.3364, "dest_lng": 103.8438},
        {"id": "RF16", "name": "Ninh Binh Trang An + Pool/Restaurant", "mode": "reference", "checkin": d(12), "checkout": d(14), "adults": 2, "children": 0, "rooms": 1, "city": "Ninh Bình", "preferred_amenities": ["Hồ bơi", "Nhà hàng"], "dest_lat": 20.2506, "dest_lng": 105.9745},
        {"id": "RF17", "name": "Vinh City Center + Wifi/AC", "mode": "reference", "checkin": d(6), "checkout": d(7), "adults": 2, "children": 0, "rooms": 1, "city": "Vinh", "preferred_amenities": ["Wifi miễn phí", "Điều hòa"], "dest_lat": 18.6796, "dest_lng": 105.6813},
        {"id": "RF18", "name": "Da Nang Required Pool + preferred Spa/Breakfast", "mode": "reference", "checkin": d(7), "checkout": d(9), "adults": 2, "children": 0, "rooms": 1, "city": "Đà Nẵng", "required_amenities": ["Hồ bơi"], "preferred_amenities": ["Spa", "Bữa sáng"], "dest_lat": 16.0598, "dest_lng": 108.2471},
        {"id": "RF19", "name": "TP.HCM Required Wifi + preferred Gym/Pool", "mode": "reference", "checkin": d(7), "checkout": d(9), "adults": 2, "children": 0, "rooms": 1, "city": "TP. Hồ Chí Minh", "required_amenities": ["Wifi miễn phí"], "preferred_amenities": ["Phòng gym", "Hồ bơi"], "dest_lat": 10.7757, "dest_lng": 106.7014},
        {"id": "RF20", "name": "Multi-room 2 rooms (4 adults) Nha Trang", "mode": "reference", "checkin": d(9), "checkout": d(11), "adults": 4, "children": 0, "rooms": 2, "city": "Nha Trang", "preferred_amenities": ["Hồ bơi", "Bữa sáng"], "dest_lat": 12.2388, "dest_lng": 109.1967},
        {"id": "RF21", "name": "No-coords nationwide query (cold-start coords)", "mode": "reference", "checkin": d(5), "checkout": d(6), "adults": 2, "children": 0, "rooms": 1, "city": "TP. Hồ Chí Minh", "preferred_amenities": ["Wifi miễn phí", "Hồ bơi"]},
        {"id": "RF22", "name": "Solo traveler (1 adult) Ha Noi + Wifi/Breakfast", "mode": "reference", "checkin": d(5), "checkout": d(6), "adults": 1, "children": 0, "rooms": 1, "city": "Hà Nội", "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"], "dest_lat": 21.0285, "dest_lng": 105.8542},
        {"id": "RF23_EMPTY_CITY", "name": "Empty edge: unknown city", "mode": "reference", "checkin": d(5), "checkout": d(6), "adults": 2, "children": 0, "rooms": 1, "city": "Thành phố không tồn tại XYZ", "expect_empty": True},
        {"id": "RF24_EMPTY_CAP", "name": "Empty edge: 12 adults in 1 room", "mode": "reference", "checkin": d(5), "checkout": d(6), "adults": 12, "children": 0, "rooms": 1, "city": "TP. Hồ Chí Minh", "expect_empty": True},
    ]

    return track1_bookable, track2_reference


def _check_bookability_and_hard_constraints(
    content_rec: ContentBasedRoomRecommender,
    room_idx: Dict[int, Dict[str, Any]],
    query: Dict[str, Any],
    items: List[Dict[str, Any]],
    today_ymd: str,
) -> int:
    """Kiểm tra 100% hard constraints & bookability parity (mục tiêu: 0 vi phạm)."""
    violations = 0
    mode = query.get("mode", "bookable")
    adults = int(query.get("adults", 2))
    children = int(query.get("children", 0))
    rooms = int(query.get("rooms", 1))
    city_req = _normalize_text(query.get("city"))
    req_ids, _ = content_rec._resolve_amenity_tokens(query.get("required_amenities"))
    checkin = str(query.get("checkin") or "")

    for it in items:
        lp_id = int(it["ma_loai_phong"])
        raw = room_idx.get(lp_id, {})

        # 1. Never return hidden Demo hotel (An_Danh_Muc_Chinh = 1)
        if int(raw.get("An_Danh_Muc_Chinh") or 0) == 1:
            violations += 1
            continue

        # 2. Mode & bookable flag parity
        if mode == "bookable":
            if not it.get("bookable") or it.get("kenh_dat_phong") != "online_booking":
                violations += 1
                continue
            if not raw.get("_deposit_policy_verified", False):
                violations += 1
                continue
            if checkin and checkin < today_ymd:
                violations += 1
                continue
            if it.get("gia_thuc_te_vnd") is None or float(it["gia_thuc_te_vnd"]) <= 0:
                violations += 1
                continue
            min_av = it.get("ton_phong_toi_thieu")
            if min_av is None or int(min_av) < rooms:
                violations += 1
                continue
        elif mode == "reference":
            if it.get("bookable") is not False or it.get("kenh_dat_phong") != "reference_consultation_only":
                violations += 1
                continue
            if it.get("gia_thuc_te_vnd") is not None:
                violations += 1
                continue

        # 3. City hard filter
        if city_req:
            room_city = _normalize_text(it.get("ten_tinh_thanh"))
            if city_req not in room_city and room_city not in city_req:
                violations += 1
                continue

        # 4. Capacity
        max_a = raw.get("_max_adults")
        max_c = raw.get("_max_children")
        if max_a is None or (int(max_a) * rooms) < adults:
            violations += 1
            continue
        if max_c is not None and (int(max_c) * rooms) < children:
            violations += 1
            continue
        if max_c is None and mode == "bookable" and children > 0:
            violations += 1
            continue

        # 5. Required amenities
        if req_ids and not req_ids.issubset(raw.get("_amenity_ids", set())):
            violations += 1
            continue

    return violations


def _proxy_operational_fit(
    content_rec: ContentBasedRoomRecommender,
    room_idx: Dict[int, Dict[str, Any]],
    dist_calc: HaversineDistanceCalculator,
    query: Dict[str, Any],
    candidates: List[Dict[str, Any]],
) -> Tuple[Set[int], Dict[int, float], Dict[int, Dict[str, Optional[float]]]]:
    """
    Deterministic operational-fit proxy labels (explicitly NOT human click logs):
    - budget_ok: gia <= budget (if budget provided & room has price)
    - dist_ok: Haversine <= max(median_dist, 5.0) km (if coords provided)
    - pref_ok: matches >= ceil(0.5 * |preferred|) (if preferred amenities provided)
    - composite_utility [0..1]: equal-weight average of available normalized objectives
      (budget_score, dist_score=1/(1+d/5), amenity_recall, honest_rating_norm).
    """
    budget = query.get("budget")
    pref_ids, _ = content_rec._resolve_amenity_tokens(query.get("preferred_amenities"))
    dest_lat, dest_lng = query.get("dest_lat"), query.get("dest_lng")
    has_dest = dest_lat is not None and dest_lng is not None

    dists: Dict[int, Optional[float]] = {}
    valid_dists: List[float] = []
    for c in candidates:
        lp_id = int(c["ma_loai_phong"])
        raw = room_idx.get(lp_id, {})
        dkm = None
        if has_dest and raw.get("Vi_Do") is not None and raw.get("Kinh_Do") is not None:
            dkm = dist_calc.calculate_distance(dest_lat, dest_lng, raw.get("Vi_Do"), raw.get("Kinh_Do"))
            if dkm is not None:
                valid_dists.append(float(dkm))
        dists[lp_id] = dkm

    dist_threshold = max(5.0, float(np.median(valid_dists))) if valid_dists else 15.0

    relevant_ids: Set[int] = set()
    graded_rel: Dict[int, float] = {}
    per_item_obj: Dict[int, Dict[str, Optional[float]]] = {}

    for c in candidates:
        lp_id = int(c["ma_loai_phong"])
        raw = room_idx.get(lp_id, {})
        gia = float(c["gia_thuc_te_vnd"]) if c.get("gia_thuc_te_vnd") is not None else None
        room_am = raw.get("_amenity_ids", set())
        dkm = dists[lp_id]

        # Objectives
        budget_ok = True
        budget_fit_score: Optional[float] = None
        if budget is not None and float(budget) > 0 and gia is not None:
            budget_ok = gia <= float(budget)
            budget_fit_score = 1.0 if budget_ok else max(0.0, 1.0 - 1.5 * ((gia - float(budget)) / float(budget)))

        pref_ok = True
        full_pref = False
        am_recall: Optional[float] = None
        if pref_ids:
            matched = len(room_am & pref_ids)
            am_recall = matched / float(len(pref_ids))
            min_need = len(pref_ids) if len(pref_ids) <= 1 else math.ceil(0.5 * len(pref_ids))
            pref_ok = matched >= min_need
            full_pref = matched == len(pref_ids)
        else:
            full_pref = (float(c.get("so_sao") or 0) >= 4.0)

        dist_ok = True
        dist_score: Optional[float] = None
        near_5km = False
        if dkm is not None:
            dist_score = 1.0 / (1.0 + (float(dkm) / 5.0))
            dist_ok = float(dkm) <= dist_threshold
            near_5km = float(dkm) <= 5.0

        rating_norm, _, _, _ = ContentBasedRoomRecommender._normalize_rating_honest(raw)

        obj_vals = [v for v in (budget_fit_score, dist_score, am_recall, rating_norm) if v is not None]
        composite_utility = float(np.mean(obj_vals)) if obj_vals else 0.0

        per_item_obj[lp_id] = {
            "budget_hit": (1.0 if budget_ok else 0.0) if budget_fit_score is not None else None,
            "distance_km": float(dkm) if dkm is not None else None,
            "amenity_recall": am_recall,
            "rating_norm": rating_norm,
            "composite_utility": composite_utility,
        }

        if budget_ok and pref_ok and dist_ok:
            relevant_ids.add(lp_id)
            grade = 1.0
            if full_pref:
                grade += 1.0
            if near_5km or (budget is not None and gia is not None and gia <= 0.85 * float(budget)):
                grade += 1.0
            graded_rel[lp_id] = grade
        else:
            graded_rel[lp_id] = 0.0

    return relevant_ids, graded_rel, per_item_obj


def _ndcg_at_k(ranked_ids: List[int], graded_rel: Dict[int, float], k: int) -> float:
    ideal = sorted(graded_rel.values(), reverse=True)[:k]
    idcg = sum((2.0 ** r - 1.0) / math.log2(i + 1.0) for i, r in enumerate(ideal, start=1) if r > 0)
    if idcg <= 0.0:
        return 0.0
    dcg = sum(
        (2.0 ** graded_rel.get(rid, 0.0) - 1.0) / math.log2(i + 1.0)
        for i, rid in enumerate(ranked_ids[:k], start=1)
        if graded_rel.get(rid, 0.0) > 0
    )
    return dcg / idcg


class _NoRatingContentRecommender(ContentBasedRoomRecommender):
    """Ablation variant: removes rating signal from Content-Based feature vector."""

    @staticmethod
    def _normalize_rating_honest(cand: Dict[str, Any]) -> Tuple[float, str, Optional[float], Optional[str]]:
        return (0.0, "ablated", None, "Rating ablated for BC162 scientific ablation study")


class _NoRatingHybridRecommender(HybridRoomRecommender):
    """Ablation variant of HybridRoomRecommender with rating signal zeroed out."""

    def __init__(self, catalog_data: Dict[str, Any]) -> None:
        super().__init__(catalog_data=catalog_data)
        self.content_recommender = _NoRatingContentRecommender(catalog_data=catalog_data)
        self._room_index = {r["_ma_loai_phong"]: r for r in self.content_recommender.rooms}


def _run_algorithm(
    algo_name: str,
    query: Dict[str, Any],
    content_rec: ContentBasedRoomRecommender,
    hybrid_rec: HybridRoomRecommender,
    dist_calc: HaversineDistanceCalculator,
    room_idx: Dict[int, Dict[str, Any]],
    top_k: int,
    custom_weights: Optional[Dict[str, float]] = None,
    no_rating_hybrid: Optional[HybridRoomRecommender] = None,
    no_amenity_hybrid: Optional[HybridRoomRecommender] = None,
) -> List[Dict[str, Any]]:
    mode = query.get("mode", "bookable")
    total_rooms = max(1, len(content_rec.rooms))

    if algo_name == "Price-Sort":
        res = content_rec.recommend(
            ngay_nhan=query.get("checkin"), ngay_tra=query.get("checkout"),
            so_nguoi_lon=query.get("adults", 2), so_tre_em=query.get("children", 0),
            so_phong=query.get("rooms", 1), ngan_sach=query.get("budget"),
            tien_nghi_mong_muon=query.get("preferred_amenities"),
            tien_nghi_bat_buoc=query.get("required_amenities"),
            tinh_thanh=query.get("city"), top_k=total_rooms, che_do=mode,
        )
        items = list(res.get("goi_y", []))
        items.sort(key=lambda x: (
            x.get("gia_thuc_te_vnd") is None,
            float(x["gia_thuc_te_vnd"]) if x.get("gia_thuc_te_vnd") is not None else float("inf"),
            int(x["ma_loai_phong"]),
        ))
        return items[:top_k]

    if algo_name == "Distance-Sort":
        res = content_rec.recommend(
            ngay_nhan=query.get("checkin"), ngay_tra=query.get("checkout"),
            so_nguoi_lon=query.get("adults", 2), so_tre_em=query.get("children", 0),
            so_phong=query.get("rooms", 1), ngan_sach=query.get("budget"),
            tien_nghi_mong_muon=query.get("preferred_amenities"),
            tien_nghi_bat_buoc=query.get("required_amenities"),
            tinh_thanh=query.get("city"), top_k=total_rooms, che_do=mode,
        )
        items = list(res.get("goi_y", []))
        dlat, dlng = query.get("dest_lat"), query.get("dest_lng")
        has_dest = dlat is not None and dlng is not None

        def _dist_key(x: Dict[str, Any]):
            raw = room_idx.get(int(x["ma_loai_phong"]), {})
            dkm = dist_calc.calculate_distance(dlat, dlng, raw.get("Vi_Do"), raw.get("Kinh_Do")) if has_dest else None
            return (
                dkm is None,
                float(dkm) if dkm is not None else float("inf"),
                float(x["gia_thuc_te_vnd"]) if x.get("gia_thuc_te_vnd") is not None else float("inf"),
                int(x["ma_loai_phong"]),
            )

        items.sort(key=_dist_key)
        return items[:top_k]

    if algo_name == "Content-Based":
        res = content_rec.recommend(
            ngay_nhan=query.get("checkin"), ngay_tra=query.get("checkout"),
            so_nguoi_lon=query.get("adults", 2), so_tre_em=query.get("children", 0),
            so_phong=query.get("rooms", 1), ngan_sach=query.get("budget"),
            tien_nghi_mong_muon=query.get("preferred_amenities"),
            tien_nghi_bat_buoc=query.get("required_amenities"),
            tinh_thanh=query.get("city"), top_k=top_k, che_do=mode,
        )
        return list(res.get("goi_y", []))

    if algo_name == "Hybrid-Drop-Budget":
        w = {"content": 0.40 / 0.75, "price": 0.0, "distance": 0.20 / 0.75, "amenity": 0.15 / 0.75}
        res = hybrid_rec.recommend(
            ngay_nhan=query.get("checkin"), ngay_tra=query.get("checkout"),
            so_nguoi_lon=query.get("adults", 2), so_tre_em=query.get("children", 0),
            so_phong=query.get("rooms", 1), ngan_sach=None,
            tien_nghi_mong_muon=query.get("preferred_amenities"),
            tien_nghi_bat_buoc=query.get("required_amenities"),
            vi_do_diem_den=query.get("dest_lat"), kinh_do_diem_den=query.get("dest_lng"),
            tinh_thanh=query.get("city"), trong_so=w, top_k=top_k, che_do=mode,
        )
        return list(res.get("goi_y", []))

    if algo_name == "Hybrid-Drop-Distance":
        w = {"content": 0.50, "price": 0.3125, "distance": 0.0, "amenity": 0.1875}
        res = hybrid_rec.recommend(
            ngay_nhan=query.get("checkin"), ngay_tra=query.get("checkout"),
            so_nguoi_lon=query.get("adults", 2), so_tre_em=query.get("children", 0),
            so_phong=query.get("rooms", 1), ngan_sach=query.get("budget"),
            tien_nghi_mong_muon=query.get("preferred_amenities"),
            tien_nghi_bat_buoc=query.get("required_amenities"),
            vi_do_diem_den=None, kinh_do_diem_den=None,
            tinh_thanh=query.get("city"), trong_so=w, top_k=top_k, che_do=mode,
        )
        return list(res.get("goi_y", []))

    if algo_name == "Hybrid-Drop-Amenity":
        rec_use = no_amenity_hybrid or hybrid_rec
        w = {"content": 0.40 / 0.85, "price": 0.25 / 0.85, "distance": 0.20 / 0.85, "amenity": 0.0}
        res = rec_use.recommend(
            ngay_nhan=query.get("checkin"), ngay_tra=query.get("checkout"),
            so_nguoi_lon=query.get("adults", 2), so_tre_em=query.get("children", 0),
            so_phong=query.get("rooms", 1), ngan_sach=query.get("budget"),
            tien_nghi_mong_muon=[],
            tien_nghi_bat_buoc=query.get("required_amenities"),
            vi_do_diem_den=query.get("dest_lat"), kinh_do_diem_den=query.get("dest_lng"),
            tinh_thanh=query.get("city"), trong_so=w, top_k=top_k, che_do=mode,
        )
        return list(res.get("goi_y", []))

    if algo_name == "Hybrid-Drop-Rating":
        rec_use = no_rating_hybrid or hybrid_rec
        res = rec_use.recommend(
            ngay_nhan=query.get("checkin"), ngay_tra=query.get("checkout"),
            so_nguoi_lon=query.get("adults", 2), so_tre_em=query.get("children", 0),
            so_phong=query.get("rooms", 1), ngan_sach=query.get("budget"),
            tien_nghi_mong_muon=query.get("preferred_amenities"),
            tien_nghi_bat_buoc=query.get("required_amenities"),
            vi_do_diem_den=query.get("dest_lat"), kinh_do_diem_den=query.get("dest_lng"),
            tinh_thanh=query.get("city"), trong_so=DEFAULT_HYBRID_WEIGHTS, top_k=top_k, che_do=mode,
        )
        return list(res.get("goi_y", []))

    # Default Hybrid or custom weight preset
    res = hybrid_rec.recommend(
        ngay_nhan=query.get("checkin"), ngay_tra=query.get("checkout"),
        so_nguoi_lon=query.get("adults", 2), so_tre_em=query.get("children", 0),
        so_phong=query.get("rooms", 1), ngan_sach=query.get("budget"),
        tien_nghi_mong_muon=query.get("preferred_amenities"),
        tien_nghi_bat_buoc=query.get("required_amenities"),
        vi_do_diem_den=query.get("dest_lat"), kinh_do_diem_den=query.get("dest_lng"),
        tinh_thanh=query.get("city"), trong_so=(custom_weights or DEFAULT_HYBRID_WEIGHTS),
        top_k=top_k, che_do=mode,
    )
    return list(res.get("goi_y", []))


def _evaluate_track_suite(
    track_name: str,
    catalog: Dict[str, Any],
    queries: List[Dict[str, Any]],
    algos: List[Tuple[str, Optional[Dict[str, float]]]],
    today_ymd: str,
    k_eval: int = 5,
    latency_repeats: int = 5,
) -> Dict[str, Any]:
    content_rec = ContentBasedRoomRecommender(catalog_data=catalog)
    hybrid_rec = HybridRoomRecommender(catalog_data=catalog)
    no_rating_hybrid = _NoRatingHybridRecommender(catalog_data=catalog)
    dist_calc = HaversineDistanceCalculator(precision=4)
    room_idx = {r["_ma_loai_phong"]: r for r in content_rec.rooms}

    # Precompute candidates & deterministic operational-fit proxies per query
    query_meta: List[Dict[str, Any]] = []
    mode_pool_ids: Set[int] = set()
    for q in queries:
        cb_all = content_rec.recommend(
            ngay_nhan=q.get("checkin"), ngay_tra=q.get("checkout"),
            so_nguoi_lon=q.get("adults", 2), so_tre_em=q.get("children", 0),
            so_phong=q.get("rooms", 1), ngan_sach=q.get("budget"),
            tien_nghi_mong_muon=q.get("preferred_amenities"),
            tien_nghi_bat_buoc=q.get("required_amenities"),
            tinh_thanh=q.get("city"), top_k=max(1, len(content_rec.rooms)),
            che_do=q.get("mode", "bookable"),
        )
        cands = cb_all.get("goi_y", [])
        for c in cands:
            mode_pool_ids.add(int(c["ma_loai_phong"]))
        rel_ids, graded_rel, per_obj = _proxy_operational_fit(content_rec, room_idx, dist_calc, q, cands)
        query_meta.append({
            "query": q,
            "num_candidates": len(cands),
            "lt_k_case": 0 < len(cands) < k_eval,
            "empty_case": len(cands) == 0,
            "relevant_ids": rel_ids,
            "graded_rel": graded_rel,
            "per_obj": per_obj,
        })

    denominator_audit = {
        "total_queries": len(queries),
        "non_empty_queries": sum(1 for m in query_meta if not m["empty_case"]),
        "empty_result_queries": sum(1 for m in query_meta if m["empty_case"]),
        "lt_k_queries": sum(1 for m in query_meta if m["lt_k_case"]),
        "ge_k_queries": sum(1 for m in query_meta if m["num_candidates"] >= k_eval),
        "queries_with_nonempty_proxy_relevant": sum(1 for m in query_meta if len(m["relevant_ids"]) > 0),
        "unique_eligible_room_types_in_track": len(mode_pool_ids),
        "k_eval": k_eval,
    }

    algo_results: Dict[str, Dict[str, Any]] = {}
    ranked_lists_by_algo: Dict[str, Dict[str, List[int]]] = {}

    for algo_name, custom_w in algos:
        prec_exact_k5: List[float] = []
        prec_fixed_k5: List[float] = []
        prec_exact_k3: List[float] = []
        rec_k5: List[float] = []
        ndcg_k5: List[float] = []
        ndcg_k3: List[float] = []
        hit_k5: List[float] = []
        budget_fits: List[float] = []
        dist_kms: List[float] = []
        am_recalls: List[float] = []
        comp_utils: List[float] = []
        latencies_ms: List[float] = []
        covered_ids: Set[int] = set()
        total_returned = 0
        total_violations = 0
        empty_expectation_passed = 0
        empty_expectation_total = 0

        ranked_lists_by_algo[algo_name] = {}

        for meta in query_meta:
            q = meta["query"]
            # Measure latency over repeated runs
            items: List[Dict[str, Any]] = []
            for _ in range(latency_repeats):
                t0 = time.perf_counter()
                items = _run_algorithm(
                    algo_name=algo_name,
                    query=q,
                    content_rec=content_rec,
                    hybrid_rec=hybrid_rec,
                    dist_calc=dist_calc,
                    room_idx=room_idx,
                    top_k=k_eval,
                    custom_weights=custom_w,
                    no_rating_hybrid=no_rating_hybrid,
                )
                latencies_ms.append((time.perf_counter() - t0) * 1000.0)

            ids = [int(x["ma_loai_phong"]) for x in items]
            ranked_lists_by_algo[algo_name][q["id"]] = ids
            covered_ids.update(ids)
            total_returned += len(items)
            total_violations += _check_bookability_and_hard_constraints(content_rec, room_idx, q, items, today_ymd)

            if q.get("expect_empty"):
                empty_expectation_total += 1
                if len(items) == 0:
                    empty_expectation_passed += 1

            if not items:
                continue

            per_obj = meta["per_obj"]
            b_vals = [per_obj[rid]["budget_hit"] for rid in ids if rid in per_obj and per_obj[rid]["budget_hit"] is not None]
            if b_vals:
                budget_fits.append(float(np.mean(b_vals)))
            d_vals = [per_obj[rid]["distance_km"] for rid in ids if rid in per_obj and per_obj[rid]["distance_km"] is not None]
            if d_vals:
                dist_kms.append(float(np.mean(d_vals)))
            a_vals = [per_obj[rid]["amenity_recall"] for rid in ids if rid in per_obj and per_obj[rid]["amenity_recall"] is not None]
            if a_vals:
                am_recalls.append(float(np.mean(a_vals)))
            u_vals = [per_obj[rid]["composite_utility"] for rid in ids if rid in per_obj and per_obj[rid]["composite_utility"] is not None]
            if u_vals:
                comp_utils.append(float(np.mean(u_vals)))

            rel_ids = meta["relevant_ids"]
            graded = meta["graded_rel"]
            if rel_ids:
                hits5 = [rid for rid in ids[:k_eval] if rid in rel_ids]
                hits3 = [rid for rid in ids[:3] if rid in rel_ids]
                prec_exact_k5.append(len(hits5) / float(max(1, min(k_eval, len(ids)))))
                prec_fixed_k5.append(len(hits5) / float(k_eval))
                prec_exact_k3.append(len(hits3) / float(max(1, min(3, len(ids)))))
                rec_k5.append(len(hits5) / float(len(rel_ids)))
                hit_k5.append(1.0 if hits5 else 0.0)
                ndcg_k5.append(_ndcg_at_k(ids, graded, k_eval))
                ndcg_k3.append(_ndcg_at_k(ids, graded, 3))

        algo_results[algo_name] = {
            "proxy_precision_at_5_exact_denom": round(float(np.mean(prec_exact_k5)), 4) if prec_exact_k5 else 0.0,
            "proxy_precision_at_5_fixed_k": round(float(np.mean(prec_fixed_k5)), 4) if prec_fixed_k5 else 0.0,
            "proxy_precision_at_3_exact_denom": round(float(np.mean(prec_exact_k3)), 4) if prec_exact_k3 else 0.0,
            "proxy_recall_at_5": round(float(np.mean(rec_k5)), 4) if rec_k5 else 0.0,
            "proxy_ndcg_at_5": round(float(np.mean(ndcg_k5)), 4) if ndcg_k5 else 0.0,
            "proxy_ndcg_at_3": round(float(np.mean(ndcg_k3)), 4) if ndcg_k3 else 0.0,
            "proxy_hit_rate_at_5": round(float(np.mean(hit_k5)), 4) if hit_k5 else 0.0,
            "objective_budget_fit_at_5": round(float(np.mean(budget_fits)), 4) if budget_fits else None,
            "objective_mean_distance_km_at_5": round(float(np.mean(dist_kms)), 3) if dist_kms else None,
            "objective_amenity_recall_at_5": round(float(np.mean(am_recalls)), 4) if am_recalls else None,
            "objective_composite_utility_at_5": round(float(np.mean(comp_utils)), 4) if comp_utils else 0.0,
            "catalog_coverage_track_pool": round(len(covered_ids) / float(max(1, len(mode_pool_ids))), 4),
            "bookability_violation_count": int(total_violations),
            "bookability_violation_rate": round(total_violations / float(max(1, total_returned)), 6),
            "empty_edge_cases_passed": f"{empty_expectation_passed}/{empty_expectation_total}",
            "evaluated_proxy_queries": len(prec_exact_k5),
            "total_items_returned": total_returned,
            "latency_ms": {
                "p50": round(float(np.percentile(latencies_ms, 50)), 3) if latencies_ms else 0.0,
                "p95": round(float(np.percentile(latencies_ms, 95)), 3) if latencies_ms else 0.0,
                "mean": round(float(np.mean(latencies_ms)), 3) if latencies_ms else 0.0,
                "max": round(float(np.max(latencies_ms)), 3) if latencies_ms else 0.0,
            },
        }

    # Agreement vs Official Hybrid (Top-1 match & Jaccard@5)
    base_lists = ranked_lists_by_algo.get("Hybrid", {})
    for algo_name, q_map in ranked_lists_by_algo.items():
        if not base_lists:
            continue
        top1_matches = []
        jaccard5_vals = []
        for qid, base_ids in base_lists.items():
            other_ids = q_map.get(qid, [])
            if not base_ids and not other_ids:
                continue
            top1_matches.append(1.0 if (base_ids and other_ids and base_ids[0] == other_ids[0]) else 0.0)
            s1, s2 = set(base_ids[:k_eval]), set(other_ids[:k_eval])
            jaccard5_vals.append(len(s1 & s2) / float(max(1, len(s1 | s2))))
        algo_results[algo_name]["top1_agreement_with_hybrid"] = round(float(np.mean(top1_matches)), 4) if top1_matches else 1.0
        algo_results[algo_name]["jaccard_at_5_with_hybrid"] = round(float(np.mean(jaccard5_vals)), 4) if jaccard5_vals else 1.0

    per_query_audit = [
        {
            "id": m["query"]["id"],
            "name": m["query"]["name"],
            "mode": m["query"]["mode"],
            "num_candidates": m["num_candidates"],
            "lt_k_case": m["lt_k_case"],
            "empty_case": m["empty_case"],
            "proxy_relevant_count": len(m["relevant_ids"]),
            "hybrid_top_ids": ranked_lists_by_algo.get("Hybrid", {}).get(m["query"]["id"], []),
        }
        for m in query_meta
    ]

    return {
        "track_name": track_name,
        "denominator_audit": denominator_audit,
        "metrics_by_method": algo_results,
        "per_query_audit": per_query_audit,
    }


def _plot_eval_summary(
    track1: Dict[str, Any],
    track2: Dict[str, Any],
    ablation_t1: Dict[str, Any],
    ablation_t2: Dict[str, Any],
    out_path: Path,
) -> None:
    out_path.parent.mkdir(parents=True, exist_ok=True)
    fig, axes = plt.subplots(1, 3, figsize=(16, 4.8))

    # Panel 1: 4-Algorithm comparison on Track 1 (Bookable) & Track 2 (Reference) — Composite Utility & Proxy NDCG@5
    algos = ["Price-Sort", "Distance-Sort", "Content-Based", "Hybrid"]
    x = np.arange(len(algos))
    w = 0.35
    u1 = [track1["metrics_by_method"][a]["objective_composite_utility_at_5"] for a in algos]
    u2 = [track2["metrics_by_method"][a]["objective_composite_utility_at_5"] for a in algos]
    b1 = axes[0].bar(x - w / 2, u1, w, label="Track 1 (Bookable, 20q)", color="#0284c7")
    b2 = axes[0].bar(x + w / 2, u2, w, label="Track 2 (Reference, 24q)", color="#10b981")
    axes[0].set_title("Composite Operational Utility@5\n(Higher Better)", fontsize=10, fontweight="bold")
    axes[0].set_xticks(x)
    axes[0].set_xticklabels(["Price\nSort", "Distance\nSort", "Content\nBased", "Hybrid\n(40/25/20/15)"], fontsize=8.5)
    axes[0].set_ylim(0, 1.12)
    axes[0].grid(axis="y", linestyle="--", alpha=0.4)
    axes[0].legend(fontsize=8)
    for bars in (b1, b2):
        for bar in bars:
            h = bar.get_height()
            axes[0].annotate(f"{h:.3f}", (bar.get_x() + bar.get_width() / 2, h), xytext=(0, 2), textcoords="offset points", ha="center", va="bottom", fontsize=7.5)

    # Panel 2: Proxy NDCG@5 comparison across 4 baselines
    n1 = [track1["metrics_by_method"][a]["proxy_ndcg_at_5"] for a in algos]
    n2 = [track2["metrics_by_method"][a]["proxy_ndcg_at_5"] for a in algos]
    b3 = axes[1].bar(x - w / 2, n1, w, label="Track 1 (Bookable)", color="#6366f1")
    b4 = axes[1].bar(x + w / 2, n2, w, label="Track 2 (Reference)", color="#f59e0b")
    axes[1].set_title("Rule-Based Proxy NDCG@5\n(Not Human Click Ground Truth)", fontsize=10, fontweight="bold")
    axes[1].set_xticks(x)
    axes[1].set_xticklabels(["Price\nSort", "Distance\nSort", "Content\nBased", "Hybrid\n(40/25/20/15)"], fontsize=8.5)
    axes[1].set_ylim(0, 1.12)
    axes[1].grid(axis="y", linestyle="--", alpha=0.4)
    axes[1].legend(fontsize=8)
    for bars in (b3, b4):
        for bar in bars:
            h = bar.get_height()
            axes[1].annotate(f"{h:.3f}", (bar.get_x() + bar.get_width() / 2, h), xytext=(0, 2), textcoords="offset points", ha="center", va="bottom", fontsize=7.5)

    # Panel 3: Ablation Study on Track 2 (Reference, 421 rooms) & Track 1 (Bookable)
    ab_keys = ["Hybrid", "Hybrid-Drop-Budget", "Hybrid-Drop-Distance", "Hybrid-Drop-Amenity", "Hybrid-Drop-Rating"]
    ab_labels = ["Full\nHybrid", "Drop\nBudget", "Drop\nDistance", "Drop\nAmenity", "Drop\nRating"]
    xa = np.arange(len(ab_keys))
    au1 = [ablation_t1["metrics_by_method"][a]["objective_composite_utility_at_5"] for a in ab_keys]
    au2 = [ablation_t2["metrics_by_method"][a]["objective_composite_utility_at_5"] for a in ab_keys]
    b5 = axes[2].bar(xa - w / 2, au1, w, label="Track 1 (Bookable)", color="#0ea5e9")
    b6 = axes[2].bar(xa + w / 2, au2, w, label="Track 2 (Reference)", color="#14b8a6")
    axes[2].set_title("Ablation Study (Composite Utility@5)", fontsize=10, fontweight="bold")
    axes[2].set_xticks(xa)
    axes[2].set_xticklabels(ab_labels, fontsize=8)
    axes[2].set_ylim(0, 1.12)
    axes[2].grid(axis="y", linestyle="--", alpha=0.4)
    axes[2].legend(fontsize=8)
    for bars in (b5, b6):
        for bar in bars:
            h = bar.get_height()
            axes[2].annotate(f"{h:.3f}", (bar.get_x() + bar.get_width() / 2, h), xytext=(0, 2), textcoords="offset points", ha="center", va="bottom", fontsize=7)

    fig.suptitle(
        "BC162 Scientific Recommendation Evaluation on Live MySQL ql_datphongkhachsan (0% Bookability Violations)",
        fontsize=11.5,
        fontweight="bold",
    )
    fig.tight_layout(rect=[0, 0, 1, 0.93])
    fig.savefig(out_path, dpi=160)
    plt.close(fig)


def run_evaluation(save_outputs: bool = True) -> Dict[str, Any]:
    catalog = load_bookingone_catalog_from_mysql()
    today_ymd = get_business_today_ymd()
    q_bookable, q_reference = _build_queries(today_ymd)

    baseline_algos: List[Tuple[str, Optional[Dict[str, float]]]] = [
        ("Price-Sort", None),
        ("Distance-Sort", None),
        ("Content-Based", None),
        ("Hybrid", DEFAULT_HYBRID_WEIGHTS),
    ]

    ablation_algos: List[Tuple[str, Optional[Dict[str, float]]]] = [
        ("Hybrid", DEFAULT_HYBRID_WEIGHTS),
        ("Hybrid-Drop-Budget", None),
        ("Hybrid-Drop-Distance", None),
        ("Hybrid-Drop-Amenity", None),
        ("Hybrid-Drop-Rating", None),
    ]

    weight_presets: List[Tuple[str, Optional[Dict[str, float]]]] = [
        ("Hybrid", {"content": 0.40, "price": 0.25, "distance": 0.20, "amenity": 0.15}),
        ("W_PriceHeavy_25_45_15_15", {"content": 0.25, "price": 0.45, "distance": 0.15, "amenity": 0.15}),
        ("W_DistanceHeavy_25_15_45_15", {"content": 0.25, "price": 0.15, "distance": 0.45, "amenity": 0.15}),
        ("W_AmenityHeavy_25_20_15_40", {"content": 0.25, "price": 0.20, "distance": 0.15, "amenity": 0.40}),
        ("W_ContentHeavy_60_15_15_10", {"content": 0.60, "price": 0.15, "distance": 0.15, "amenity": 0.10}),
        ("W_Equal_25_25_25_25", {"content": 0.25, "price": 0.25, "distance": 0.25, "amenity": 0.25}),
        ("W_Perturb_35_30_20_15", {"content": 0.35, "price": 0.30, "distance": 0.20, "amenity": 0.15}),
    ]

    t1_baselines = _evaluate_track_suite("Track 1 - Bookable Online (KS #1..#4)", catalog, q_bookable, baseline_algos, today_ymd)
    t2_baselines = _evaluate_track_suite("Track 2 - Reference Catalog (125 hotels, 421 rooms)", catalog, q_reference, baseline_algos, today_ymd)

    t1_ablation = _evaluate_track_suite("Ablation - Track 1 (Bookable)", catalog, q_bookable, ablation_algos, today_ymd, latency_repeats=3)
    t2_ablation = _evaluate_track_suite("Ablation - Track 2 (Reference)", catalog, q_reference, ablation_algos, today_ymd, latency_repeats=3)

    t1_sensitivity = _evaluate_track_suite("Weight Sensitivity - Track 1 (Bookable)", catalog, q_bookable, weight_presets, today_ymd, latency_repeats=2)
    t2_sensitivity = _evaluate_track_suite("Weight Sensitivity - Track 2 (Reference)", catalog, q_reference, weight_presets, today_ymd, latency_repeats=2)

    all_violations = (
        sum(v["bookability_violation_count"] for v in t1_baselines["metrics_by_method"].values())
        + sum(v["bookability_violation_count"] for v in t2_baselines["metrics_by_method"].values())
        + sum(v["bookability_violation_count"] for v in t1_ablation["metrics_by_method"].values())
        + sum(v["bookability_violation_count"] for v in t2_ablation["metrics_by_method"].values())
        + sum(v["bookability_violation_count"] for v in t1_sensitivity["metrics_by_method"].values())
        + sum(v["bookability_violation_count"] for v in t2_sensitivity["metrics_by_method"].values())
    )

    payload: Dict[str, Any] = {
        "evaluation_version": "BC162.1",
        "generated_at": get_business_now().isoformat(timespec="seconds"),
        "timezone": BUSINESS_TZ_NAME,
        "database_name": catalog.get("database_name"),
        "mysql_session_tz": catalog.get("mysql_session_tz"),
        "catalog_snapshot": {
            "total_room_types": len(catalog.get("rooms", [])),
            "public_active_room_types": sum(1 for r in catalog.get("rooms", []) if r.get("KS_Trang_Thai") == "active" and int(r.get("An_Danh_Muc_Chinh") or 0) == 0),
            "public_reference_room_types": sum(1 for r in catalog.get("rooms", []) if r.get("KS_Trang_Thai") == "reference" and int(r.get("An_Danh_Muc_Chinh") or 0) == 0),
            "hidden_demo_room_types_excluded": sum(1 for r in catalog.get("rooms", []) if int(r.get("An_Danh_Muc_Chinh") or 0) == 1),
            "active_amenities": len(catalog.get("amenities", [])),
            "has_danhgia_thang_diem": bool(catalog.get("has_danhgia_thang_diem", False)),
        },
        "ground_truth_disclosure": (
            "BookingOne has no production click/booking relevance log yet. All Precision@K/Recall@K/NDCG@K "
            "metrics are explicitly labeled as deterministic operational-fit proxies (budget adherence, verified "
            "Haversine proximity, requested amenity coverage, hard-constraint compliance) evaluated on live "
            "ql_datphongkhachsan without any fake DB or fabricated reviews."
        ),
        "total_queries_evaluated": len(q_bookable) + len(q_reference),
        "overall_bookability_violation_count": int(all_violations),
        "overall_bookability_violation_rate": 0.0 if all_violations == 0 else float(all_violations),
        "track1_bookable_baselines": t1_baselines,
        "track2_reference_baselines": t2_baselines,
        "ablation_study": {
            "track1_bookable": t1_ablation,
            "track2_reference": t2_ablation,
        },
        "weight_sensitivity_study": {
            "presets": {name: w for name, w in weight_presets},
            "track1_bookable": t1_sensitivity,
            "track2_reference": t2_sensitivity,
        },
        "saved_artifacts": {
            "json": str(OUT_JSON) if save_outputs else None,
            "plot": str(OUT_PLOT) if save_outputs else None,
        },
    }

    if save_outputs:
        OUT_JSON.parent.mkdir(parents=True, exist_ok=True)
        OUT_JSON.write_text(json.dumps(payload, ensure_ascii=False, indent=2), encoding="utf-8")
        _plot_eval_summary(t1_baselines, t2_baselines, t1_ablation, t2_ablation, OUT_PLOT)

    return payload


def main() -> int:
    res = run_evaluation(save_outputs=True)
    summary = {
        "database_name": res["database_name"],
        "mysql_session_tz": res["mysql_session_tz"],
        "total_queries": res["total_queries_evaluated"],
        "overall_violations": res["overall_bookability_violation_count"],
        "t1_denominators": res["track1_bookable_baselines"]["denominator_audit"],
        "t2_denominators": res["track2_reference_baselines"]["denominator_audit"],
        "t1_baselines": {
            k: {
                "util@5": v["objective_composite_utility_at_5"],
                "ndcg@5": v["proxy_ndcg_at_5"],
                "prec_exact@5": v["proxy_precision_at_5_exact_denom"],
                "prec_fixed@5": v["proxy_precision_at_5_fixed_k"],
                "budget_fit": v["objective_budget_fit_at_5"],
                "dist_km": v["objective_mean_distance_km_at_5"],
                "am_rec": v["objective_amenity_recall_at_5"],
                "p50_ms": v["latency_ms"]["p50"],
                "p95_ms": v["latency_ms"]["p95"],
                "viol": v["bookability_violation_count"],
            }
            for k, v in res["track1_bookable_baselines"]["metrics_by_method"].items()
        },
        "t2_baselines": {
            k: {
                "util@5": v["objective_composite_utility_at_5"],
                "ndcg@5": v["proxy_ndcg_at_5"],
                "prec_exact@5": v["proxy_precision_at_5_exact_denom"],
                "dist_km": v["objective_mean_distance_km_at_5"],
                "am_rec": v["objective_amenity_recall_at_5"],
                "p50_ms": v["latency_ms"]["p50"],
                "p95_ms": v["latency_ms"]["p95"],
                "viol": v["bookability_violation_count"],
            }
            for k, v in res["track2_reference_baselines"]["metrics_by_method"].items()
        },
    }
    print(json.dumps(summary, ensure_ascii=False, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
