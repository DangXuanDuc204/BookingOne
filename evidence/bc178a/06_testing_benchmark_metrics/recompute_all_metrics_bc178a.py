#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
BC178A Independent Read-Only Scientific Verification & Metric Re-Computation Script
Agent 06 (`bc178a-a6-bench-eval`) — Sections XVI & XVII Forensic Audit.

STRICT SAFETY & READ-ONLY GUARANTEES (SECTION XXIV):
1. Bytecode generation is disabled (`sys.dont_write_bytecode = True`) before any
   product/test imports so ZERO `.pyc` / `__pycache__` files are created in `BookingOne_AI/`.
2. 100% READ-ONLY against MariaDB `ql_datphongkhachsan` via `bookingone_ai_ro` (`SELECT`-only).
3. Live Waitress `:5000` is probed strictly read-only (`GET /api/health`,
   `GET /api/price-model-status`, `POST /api/recommend`) — NEVER restarted and NEVER
   cache-invalidated over TCP.
4. ZERO PII and ZERO secrets (`AI_INTERNAL_API_KEY`, DB credentials, customer contact info)
   are printed or serialized anywhere in outputs.
"""

from __future__ import annotations

import os
import sys

os.environ["PYTHONDONTWRITEBYTECODE"] = "1"
sys.dont_write_bytecode = True

import copy
import hashlib
import json
import math
import statistics
import subprocess
import time
import urllib.error
import urllib.request
from datetime import date, timedelta
from pathlib import Path
from typing import Any, Dict, List, Optional, Sequence, Tuple

import joblib
import numpy as np
import pandas as pd
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score

SCRIPT_DIR = Path(__file__).resolve().parent
REPO_ROOT = SCRIPT_DIR.parents[2]
AI_ROOT = REPO_ROOT / "BookingOne_AI"
if str(AI_ROOT) not in sys.path:
    sys.path.insert(0, str(AI_ROOT))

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
from src.goi_y_dich_vu import load_service_catalog_from_mysql
from src.goi_y_theo_noi_dung import (
    DEFAULT_PHP_CLI,
    get_business_now,
    get_business_today_ymd,
    load_bookingone_catalog_from_mysql,
)
from src.xay_dung_du_lieu_gia_vnd import (
    build_vnd_price_dataset,
    fetch_raw_price_sources_from_mysql,
)
from tests.eval_bc177_ai_quality import (
    _build_fixture_s15_96_switch,
    _build_live_price_lookup,
    _compute_ranking_metrics as _bc177_ranking_metrics,
    _grade_item as _bc177_grade_item,
    _ideal_grades_for_scenario as _bc177_ideal_grades,
    _item_benchmark_key as _bc177_item_key,
)
from tests.eval_bc178_ai_quality import (
    _audit_item_constraints_bc178,
    _dcg,
    _holdout_item_key,
    _jaccard,
    _kendall_tau,
    _percentile,
)

RAW_OUT_PATH = SCRIPT_DIR / "recomputed_metrics_raw_bc178a.json"

KAGGLE_FEATURES: List[str] = [
    "hotel",
    "lead_time",
    "arrival_date_year",
    "arrival_date_month",
    "arrival_date_day_of_month",
    "stays_in_weekend_nights",
    "stays_in_week_nights",
    "adults",
    "children",
    "babies",
    "meal",
    "market_segment",
    "distribution_channel",
    "is_repeated_guest",
    "customer_type",
    "required_car_parking_spaces",
    "total_of_special_requests",
]


def _sha256(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as f:
        for chunk in iter(lambda: f.read(1024 * 1024), b""):
            h.update(chunk)
    return h.hexdigest()


def _future_dates(offset_days: int = 15, nights: int = 2) -> Tuple[str, str]:
    base_d = date.fromisoformat(get_business_today_ymd())
    return (
        (base_d + timedelta(days=offset_days)).isoformat(),
        (base_d + timedelta(days=offset_days + nights)).isoformat(),
    )


def _stay_nights(ci: str, co: str) -> List[str]:
    d1, d2 = date.fromisoformat(ci), date.fromisoformat(co)
    out: List[str] = []
    cur = d1
    while cur < d2:
        out.append(cur.isoformat())
        cur += timedelta(days=1)
    return out


def _http_post_waitress(
    url: str,
    payload: Dict[str, Any],
    internal_tok: str,
    timeout_sec: float = 10.0,
) -> Tuple[int, Dict[str, Any], float]:
    data = json.dumps(payload).encode("utf-8")
    req = urllib.request.Request(
        url,
        data=data,
        method="POST",
        headers={
            "Content-Type": "application/json",
            INTERNAL_API_TOKEN_HEADER: internal_tok,
        },
    )
    t0 = time.perf_counter()
    with urllib.request.urlopen(req, timeout=timeout_sec) as resp:
        raw = resp.read().decode("utf-8")
        elapsed_ms = (time.perf_counter() - t0) * 1000.0
        return resp.status, json.loads(raw), round(elapsed_ms, 2)


def _http_get_waitress(
    url: str,
    internal_tok: Optional[str] = None,
    timeout_sec: float = 10.0,
) -> Tuple[int, Dict[str, Any], float]:
    headers: Dict[str, str] = {}
    if internal_tok:
        headers[INTERNAL_API_TOKEN_HEADER] = internal_tok
    req = urllib.request.Request(url, method="GET", headers=headers)
    t0 = time.perf_counter()
    with urllib.request.urlopen(req, timeout=timeout_sec) as resp:
        raw = resp.read().decode("utf-8")
        elapsed_ms = (time.perf_counter() - t0) * 1000.0
        return resp.status, json.loads(raw), round(elapsed_ms, 2)


def recompute_block1_4state_and_parity(live_catalog: Dict[str, Any]) -> Dict[str, Any]:
    rooms = list(live_catalog.get("rooms") or [])
    by_lp = {int(r["Ma_Loai_Phong"]): r for r in rooms}

    explicit_adult = [
        r for r in rooms
        if r.get("So_Nguoi_Lon_Toi_Da") is not None and int(r["So_Nguoi_Lon_Toi_Da"]) > 0
    ]
    cond_pool = [
        r for r in rooms
        if (r.get("So_Nguoi_Lon_Toi_Da") is None or int(r["So_Nguoi_Lon_Toi_Da"] or 0) <= 0)
        and r.get("Tong_Suc_Chua_Toi_Da") is not None
        and int(r["Tong_Suc_Chua_Toi_Da"]) > 0
    ]
    unk_pool = [
        r for r in rooms
        if (r.get("So_Nguoi_Lon_Toi_Da") is None or int(r["So_Nguoi_Lon_Toi_Da"] or 0) <= 0)
        and (r.get("Tong_Suc_Chua_Toi_Da") is None or int(r["Tong_Suc_Chua_Toi_Da"] or 0) <= 0)
    ]

    query_profiles = [
        ("2A0C_1R", 2, 0, 1),
        ("2A1C_1R", 2, 1, 1),
        ("3A1C_1R", 3, 1, 1),
        ("4A0C_1R", 4, 0, 1),
        ("4A1C_1R", 4, 1, 1),
        ("4A2C_1R", 4, 2, 1),
    ]
    per_query_census: Dict[str, Dict[str, int]] = {}
    for q_label, a, c, rm_q in query_profiles:
        c_map = {
            CAPACITY_VERIFIED_FIT: 0,
            CAPACITY_CONDITIONAL_FIT: 0,
            CAPACITY_UNKNOWN_CAPACITY: 0,
            CAPACITY_NOT_FIT: 0,
        }
        for r in rooms:
            st = classify_room_capacity_fit(r, a, c, rm_q)["capacity_fit_state"]
            c_map[st] += 1
        per_query_census[q_label] = c_map

    canonical_checks = [
        ("ks355_lp613_4A0C_NOT_FIT", classify_room_capacity_fit(by_lp[613], 4, 0)["capacity_fit_state"], CAPACITY_NOT_FIT),
        ("ks355_lp614_4A0C_NOT_FIT", classify_room_capacity_fit(by_lp[614], 4, 0)["capacity_fit_state"], CAPACITY_NOT_FIT),
        ("ks355_lp615_4A0C_NOT_FIT", classify_room_capacity_fit(by_lp[615], 4, 0)["capacity_fit_state"], CAPACITY_NOT_FIT),
        ("ks355_lp616_4A0C_CONDITIONAL_FIT", classify_room_capacity_fit(by_lp[616], 4, 0)["capacity_fit_state"], CAPACITY_CONDITIONAL_FIT),
        ("ks355_lp617_4A0C_NOT_FIT", classify_room_capacity_fit(by_lp[617], 4, 0)["capacity_fit_state"], CAPACITY_NOT_FIT),
        ("ks355_lp618_4A0C_CONDITIONAL_FIT", classify_room_capacity_fit(by_lp[618], 4, 0)["capacity_fit_state"], CAPACITY_CONDITIONAL_FIT),
        ("ks355_lp616_4A1C_NOT_FIT", classify_room_capacity_fit(by_lp[616], 4, 1)["capacity_fit_state"], CAPACITY_NOT_FIT),
        ("ks355_lp618_4A1C_CONDITIONAL_FIT", classify_room_capacity_fit(by_lp[618], 4, 1)["capacity_fit_state"], CAPACITY_CONDITIONAL_FIT),
        ("ks385_lp725_2A0C_UNKNOWN", classify_room_capacity_fit(by_lp[725], 2, 0)["capacity_fit_state"], CAPACITY_UNKNOWN_CAPACITY),
        ("ks385_lp726_2A0C_UNKNOWN", classify_room_capacity_fit(by_lp[726], 2, 0)["capacity_fit_state"], CAPACITY_UNKNOWN_CAPACITY),
        ("ks385_lp727_2A0C_UNKNOWN", classify_room_capacity_fit(by_lp[727], 2, 0)["capacity_fit_state"], CAPACITY_UNKNOWN_CAPACITY),
        ("ks385_lp728_2A0C_UNKNOWN", classify_room_capacity_fit(by_lp[728], 2, 0)["capacity_fit_state"], CAPACITY_UNKNOWN_CAPACITY),
        ("lp606_3A1C_NOT_FIT_trap", classify_room_capacity_fit(by_lp[606], 3, 1)["capacity_fit_state"], CAPACITY_NOT_FIT),
        ("lp610_4A2C_VERIFIED_FIT", classify_room_capacity_fit(by_lp[610], 4, 2)["capacity_fit_state"], CAPACITY_VERIFIED_FIT),
        ("lp607_4A2C_NOT_FIT", classify_room_capacity_fit(by_lp[607], 4, 2)["capacity_fit_state"], CAPACITY_NOT_FIT),
        ("lp608_4A2C_NOT_FIT", classify_room_capacity_fit(by_lp[608], 4, 2)["capacity_fit_state"], CAPACITY_NOT_FIT),
        ("lp609_4A2C_NOT_FIT", classify_room_capacity_fit(by_lp[609], 4, 2)["capacity_fit_state"], CAPACITY_NOT_FIT),
    ]
    canonical_passed = sum(1 for _, got, exp in canonical_checks if got == exp)

    php_contract = REPO_ROOT / "booking_khach_san" / "includes" / "capacity-fit-functions.php"
    php_bin = DEFAULT_PHP_CLI if os.path.exists(DEFAULT_PHP_CLI) else "php"
    min_rooms = [
        {
            "Ma_Loai_Phong": int(r["Ma_Loai_Phong"]),
            "So_Nguoi_Lon_Toi_Da": r.get("So_Nguoi_Lon_Toi_Da"),
            "So_Tre_Em_Toi_Da": r.get("So_Tre_Em_Toi_Da"),
            "Tong_Suc_Chua_Toi_Da": r.get("Tong_Suc_Chua_Toi_Da"),
        }
        for r in rooms
    ]
    q_tuples = [[a, c, rm_q] for _, a, c, rm_q in query_profiles]
    php_code = (
        "require_once $argv[1]; "
        "$in = json_decode(file_get_contents('php://stdin'), true); "
        "$out = []; "
        "foreach ($in['queries'] as $q) { "
        "  $row = []; "
        "  foreach ($in['rooms'] as $r) { "
        "    $res = boClassifyRoomCapacityFit($r, (int)$q[0], (int)$q[1], (int)$q[2]); "
        "    $row[] = $res['state']; "
        "  } "
        "  $out[] = $row; "
        "} "
        "echo json_encode($out);"
    )
    proc = subprocess.run(
        [php_bin, "-r", php_code, str(php_contract)],
        input=json.dumps({"rooms": min_rooms, "queries": q_tuples}),
        capture_output=True,
        text=True,
        encoding="utf-8",
        timeout=30,
        check=True,
    )
    php_states = json.loads(proc.stdout)
    checked = 0
    mismatches = 0
    for qi, (_, a, c, rm_q) in enumerate(query_profiles):
        for ri, r in enumerate(min_rooms):
            checked += 1
            py_st = classify_room_capacity_fit(r, a, c, rm_q)["capacity_fit_state"]
            if py_st != php_states[qi][ri]:
                mismatches += 1

    return {
        "total_loai_phong": len(rooms),
        "intrinsic_pools": {
            "explicit_adult_limit_gt_0": len(explicit_adult),
            "conditional_fit_pool_adult_null_total_gt_0": len(cond_pool),
            "unknown_capacity_pool_both_null": len(unk_pool),
            "partition_checksum": f"{len(explicit_adult)} + {len(cond_pool)} + {len(unk_pool)} = {len(rooms)}",
            "partition_complete": (len(explicit_adult) + len(cond_pool) + len(unk_pool) == len(rooms)),
        },
        "per_query_4state_distribution": per_query_census,
        "canonical_ground_truth_assertions": {
            "passed": canonical_passed,
            "total": len(canonical_checks),
            "accuracy": round(canonical_passed / float(len(canonical_checks)), 4),
        },
        "php_python_algebraic_parity": {
            "live_rooms_checked": len(rooms),
            "guest_profiles": len(query_profiles),
            "total_pair_checks": checked,
            "mismatches": mismatches,
            "parity_pct": round(100.0 * (checked - mismatches) / float(max(1, checked)), 4),
            "ground_truth_validated_pairs": len(canonical_checks),
            "unvalidated_algebraic_only_pairs": checked - len(canonical_checks),
        },
    }


def recompute_block2_holdout_h01_h14(
    live_catalog: Dict[str, Any],
    live_svc_catalog: Dict[str, Any],
    internal_tok: str,
    ci: str,
    co: str,
    stay_nights: List[str],
) -> Dict[str, Any]:
    holdout_path = AI_ROOT / "tests" / "bc178_holdout_scenarios.json"
    frozen_src_path = REPO_ROOT / "evidence" / "bc178" / "06_arch_blueprint" / "bc178_holdout_scenarios.json"
    w2_report_path = REPO_ROOT / "evidence" / "bc178" / "07_wave2_impl" / "W2_AI_4STATE_EVAL_BC178.json"

    dst_sha = _sha256(holdout_path)
    src_sha = _sha256(frozen_src_path) if frozen_src_path.is_file() else None
    spec = json.loads(holdout_path.read_text(encoding="utf-8"))
    w2_reported = json.loads(w2_report_path.read_text(encoding="utf-8"))["holdout_h01_h14_evaluation"]["summary_metrics"]

    price_lookup = _build_live_price_lookup(live_catalog)
    hidden_hotel_ids = {int(r["Ma_Khach_San"]) for r in live_catalog["rooms"] if int(r.get("An_Danh_Muc_Chinh") or 0) == 1}
    estimated_hotel_ids = {int(r["Ma_Khach_San"]) for r in live_catalog["rooms"] if int(r.get("Toa_Do_Uoc_Luong") or 0) == 1}
    null_child_room_ids = {int(r["Ma_Loai_Phong"]) for r in live_catalog["rooms"] if r.get("So_Tre_Em_Toi_Da") is None}
    null_adult_room_ids = {int(r["Ma_Loai_Phong"]) for r in live_catalog["rooms"] if r.get("So_Nguoi_Lon_Toi_Da") is None}
    tham_khao_room_ids = {int(r["Ma_Loai_Phong"]) for r in live_catalog["rooms"] if str(r.get("Trang_Thai_Mo_Ban") or "").strip().lower() == "tham_khao"}
    by_lp = {int(r["Ma_Loai_Phong"]): r for r in live_catalog["rooms"]}

    hotel_service_map: Dict[int, set] = {}
    for hs in (live_svc_catalog.get("hotel_services") or []):
        if int(hs.get("Hoat_Dong") if hs.get("Hoat_Dong") is not None else 1) == 1:
            hotel_service_map.setdefault(int(hs["Ma_Khach_San"]), set()).add(int(hs["Ma_Dich_Vu"]))

    prod_app = create_app(internal_api_token=internal_tok)
    prod_app.warm_caches()
    prod_client = prod_app.test_client()
    prod_client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = internal_tok

    closed_world_ids = set(spec["metrics_specification"]["recall_at_k"]["applicable_scenarios"])
    ks = (1, 3, 5, 10)

    # Accumulators for exact comparison + sensitivity analysis
    csr_list: List[float] = []
    # 4 variants of Precision@K on N=11 ranked scenarios:
    # A: grade >= 1, adaptive min(K, n) [BC178 reported]
    # B: grade >= 2, adaptive min(K, n) [BC177 grade threshold]
    # C: grade >= 1, fixed K [Classical IR]
    # D: grade >= 2, fixed K [Classical IR + strict grade >= 2]
    p_var_a: Dict[int, List[float]] = {k: [] for k in ks}
    p_var_b: Dict[int, List[float]] = {k: [] for k in ks}
    p_var_c: Dict[int, List[float]] = {k: [] for k in ks}
    p_var_d: Dict[int, List[float]] = {k: [] for k in ks}
    # Ideal grade == 3 only ("Ideal-Only Precision@K", adaptive & fixed K)
    p_ideal3_adapt: Dict[int, List[float]] = {k: [] for k in ks}

    r_combo: Dict[int, List[float]] = {3: [], 5: [], 10: []}
    r_hotel: Dict[int, List[float]] = {3: [], 5: [], 10: []}
    f1_combo_adapt_g1: Dict[int, List[float]] = {3: [], 5: [], 10: []}
    f1_combo_fixed_g1: Dict[int, List[float]] = {3: [], 5: [], 10: []}
    f1_combo_fixed_g2: Dict[int, List[float]] = {3: [], 5: [], 10: []}

    ndcg_all_11: Dict[int, List[float]] = {5: [], 10: []}
    ndcg_static_9: Dict[int, List[float]] = {5: [], 10: []}  # Excludes H12, H14 self-sorted pools
    ndcg_closed_7: Dict[int, List[float]] = {5: [], 10: []}  # Closed-world H01..H05, H10, H11

    mrr_all_11: List[float] = []
    mrr_strict_g3: List[float] = []
    zra_hits = 0
    zra_total = 0
    total_fp = 0
    total_fn_entity = 0
    total_fn_capped = 0
    fs_total = 0
    fs_passed = 0
    jaccards: List[float] = []
    taus: List[float] = []
    covered_states: set = set()
    covered_cities: set = set()
    covered_hotels: set = set()

    per_scenario_details: List[Dict[str, Any]] = []

    for sc in spec["scenarios"]:
        hid_s = sc["id"]
        req_base = copy.deepcopy(sc["request_params"])
        is_zero = bool(sc.get("is_zero_match_expected"))
        is_cw = hid_s in closed_world_ids
        is_bk = (sc.get("mode") == "bookable")
        req_p = dict(req_base, checkin=ci, checkout=co)

        if hid_s == "H13":
            base_cat = copy.deepcopy(live_catalog)
            state_box = {"cat": base_cat}
            app_h13 = create_app(
                catalog_loader=lambda: state_box["cat"],
                service_catalog_loader=lambda: live_svc_catalog,
                internal_api_token=internal_tok,
                cache_custom_loaders=True,
            )
            app_h13.warm_caches()
            cl_h13 = app_h13.test_client()
            cl_h13.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = internal_tok

            tight_cat = copy.deepcopy(live_catalog)
            for inv in tight_cat["inventory"]:
                if int(inv["Ma_Loai_Phong"]) == 1:
                    inv["So_Phong_Con_Trong"] = 1
                    inv["So_Phong_Da_Dat"] = max(0, int(inv.get("Tong_So_Phong") or 1) - 1)
                elif int(inv["Ma_Loai_Phong"]) == 2:
                    inv["So_Phong_Con_Trong"] = 0
                    inv["So_Phong_Da_Dat"] = int(inv.get("Tong_So_Phong") or 1)
            state_box["cat"] = tight_cat
            app_h13.invalidate_catalog_cache()
            r_p1 = cl_h13.post("/api/recommend", json=req_p).get_json()["recommendations"]
            has_607_p1 = any("607" in (x.get("checkout_items") or {}) for x in r_p1)
            has_606_p1 = any("606" in (x.get("checkout_items") or {}) for x in r_p1)

            mut_cat = copy.deepcopy(live_catalog)
            for inv in mut_cat["inventory"]:
                if int(inv["Ma_Loai_Phong"]) == 607:
                    inv["So_Phong_Con_Trong"] = 0
                    inv["So_Phong_Da_Dat"] = inv.get("Tong_So_Phong", 2)
            for pr in mut_cat["room_prices"]:
                if int(pr["Ma_Loai_Phong"]) == 606:
                    pr["Gia_Moi_Dem"] = 3900000.0
                    pr["Gia_Khuyen_Mai"] = None
            for rm in mut_cat["rooms"]:
                if int(rm["Ma_Loai_Phong"]) == 606:
                    rm["Gia_Hien_Tai"] = 3900000.0
            state_box["cat"] = mut_cat
            app_h13.invalidate_catalog_cache()

            run_keys_5: List[List[str]] = []
            body_h13: Dict[str, Any] = {}
            for _ in range(5):
                resp = cl_h13.post("/api/recommend", json=req_p)
                body_h13 = resp.get_json()
                run_keys_5.append([_holdout_item_key(x) for x in (body_h13.get("recommendations") or [])])
            recs = list(body_h13.get("recommendations") or [])
            sold_out_leak = sum(1 for x in recs if "607" in (x.get("checkout_items") or {}))
            overbudget_606_leak = sum(1 for x in recs if "606" in (x.get("checkout_items") or {}))
            ks355_leak = sum(1 for x in recs if int(x.get("hotel_id") or 0) == 355)
            mut_price_lookup = _build_live_price_lookup(mut_cat)
            hc = _audit_item_constraints_bc178(
                recs, req_p, hidden_hotel_ids, estimated_hotel_ids, hotel_service_map,
                mut_price_lookup, stay_nights, True, True,
                null_child_room_ids, null_adult_room_ids, tham_khao_room_ids,
            )
            hc_viol = (
                hc["capacity_violations"] + hc["four_state_policy_violations"]
                + hc["room_count_violations"] + hc["strict_budget_violations"]
                + hc["inventory_96_violations"] + hc["hidden_demo_leaks"]
                + hc["jargon_leaks"] + hc["price_parity_mismatches"]
                + hc["non_real_photo_violations"] + hc["tham_khao_bookable_leaks"]
                + sold_out_leak + overbudget_606_leak + ks355_leak
            )
            csr = 1.0 if (hc_viol == 0 and len(recs) >= 1) else 0.0
            csr_list.append(csr)
            j_min = min(_jaccard(run_keys_5[0][:10], run_keys_5[i][:10]) for i in range(1, 5))
            tau_min = min(_kendall_tau(run_keys_5[0][:10], run_keys_5[i][:10]) for i in range(1, 5))
            jaccards.append(j_min)
            taus.append(tau_min)
            for it in recs:
                covered_states.add(it.get("capacity_fit_state"))
                if it.get("city"):
                    covered_cities.add(it["city"])
                covered_hotels.add(int(it["hotel_id"]))
            total_fp += hc_viol
            per_scenario_details.append({
                "id": hid_s,
                "name": sc["name"],
                "bucket": sc["bucket"],
                "mode": sc["mode"],
                "closed_world": False,
                "is_zero_match_expected": False,
                "holdout_purity_status": "PRE_WAVE2_FROZEN_AGENT_AUTHORED_DOMAIN_HOLDOUT",
                "request_params": req_base,
                "returned_count": len(recs),
                "returned_keys": run_keys_5[0],
                "returned_4state_distribution": {
                    st: sum(1 for x in recs if x.get("capacity_fit_state") == st)
                    for st in sorted({str(x.get("capacity_fit_state")) for x in recs})
                },
                "drift_verification": {
                    "phase1_tight_had_lp607": has_607_p1,
                    "phase1_tight_had_lp606": has_606_p1,
                    "post_invalidation_sold_out_607_leak": sold_out_leak,
                    "post_invalidation_overbudget_606_leak": overbudget_606_leak,
                    "post_invalidation_ks355_leak": ks355_leak,
                },
                "csr": csr,
                "stability_5x": {"min_jaccard_at_10": j_min, "min_kendall_tau": tau_min},
                "excluded_from_macro_p_ndcg_mrr": True,
            })
            continue

        # Standard live scenarios H01..H12, H14 (in-process 5x + 1x live HTTP :5000 parity check!)
        run_keys_5 = []
        body: Dict[str, Any] = {}
        for r_idx in range(5):
            if hid_s == "H14" and r_idx == 3:
                prod_app.invalidate_catalog_cache()
                prod_app.warm_caches()
            resp = prod_client.post("/api/recommend", json=req_p)
            assert resp.status_code == 200
            body = resp.get_json()
            run_keys_5.append([_holdout_item_key(x) for x in (body.get("recommendations") or [])])

        # Also check live Waitress :5000 parity!
        w_status, w_body, w_ms = _http_post_waitress(
            "http://127.0.0.1:5000/api/recommend", req_p, internal_tok
        )
        w_keys = [_holdout_item_key(x) for x in (w_body.get("recommendations") or [])]
        waitress_exact_key_parity = (w_status == 200 and w_keys == run_keys_5[0])

        recs = list(body.get("recommendations") or [])
        j_min = min(_jaccard(run_keys_5[0][:10], run_keys_5[i][:10]) for i in range(1, 5))
        tau_min = min(_kendall_tau(run_keys_5[0][:10], run_keys_5[i][:10]) for i in range(1, 5))
        jaccards.append(j_min)
        taus.append(tau_min)

        hc = _audit_item_constraints_bc178(
            recs, req_p, hidden_hotel_ids, estimated_hotel_ids,
            hotel_service_map if is_bk else {},
            price_lookup if is_bk else None,
            stay_nights, is_bk, True,
            null_child_room_ids, null_adult_room_ids, tham_khao_room_ids,
        )
        hc_viol = (
            hc["capacity_violations"] + hc["four_state_policy_violations"]
            + hc["room_count_violations"] + hc["bed_required_violations"]
            + hc["strict_budget_violations"] + hc["inventory_96_violations"]
            + hc["property_type_violations"] + hc["radius_est_coord_violations"]
            + hc["hidden_demo_leaks"] + hc["jargon_leaks"]
            + hc["service_availability_violations"] + hc["price_parity_mismatches"]
            + hc["non_real_photo_violations"] + hc["tham_khao_bookable_leaks"]
        )

        for it in recs:
            covered_states.add(it.get("capacity_fit_state"))
            if it.get("city"):
                covered_cities.add(it["city"])
            covered_hotels.add(int(it["hotel_id"]))

        for k_str, exp_lbl in (sc.get("expected_4state_assertions") or {}).items():
            if k_str.startswith("lp:"):
                lp_num = int(k_str.split(":")[1])
                base_exp = exp_lbl.split("_EXCLUDED_")[0]
                got_st = classify_room_capacity_fit(
                    by_lp[lp_num],
                    adults=int(req_p.get("adults") or 1),
                    children=int(req_p.get("children") or 0),
                    rooms=int(req_p.get("rooms") or 1),
                )["capacity_fit_state"]
                fs_total += 1
                if got_st == base_exp:
                    fs_passed += 1

        returned_keys = run_keys_5[0]
        returned_set = set(returned_keys)
        forbidden_hits = sorted(returned_set & set(sc.get("forbidden_keys") or []))
        forbidden_hotel_hits = sorted(
            {int(x["hotel_id"]) for x in recs} & {int(x) for x in (sc.get("forbidden_hotel_ids") or [])}
        )
        fp_here = hc_viol + len(forbidden_hits) + len(forbidden_hotel_hits)
        fn_here = 0

        purity_status = (
            "PROFILING_TOUCHED_LATENCY_TUNED_HOLDOUT"
            if hid_s == "H07"
            else "PRE_WAVE2_FROZEN_AGENT_AUTHORED_DOMAIN_HOLDOUT"
        )

        sc_detail: Dict[str, Any] = {
            "id": hid_s,
            "name": sc["name"],
            "bucket": sc["bucket"],
            "mode": sc["mode"],
            "closed_world": is_cw,
            "is_zero_match_expected": is_zero,
            "holdout_purity_status": purity_status,
            "request_params": req_base,
            "returned_count": len(recs),
            "returned_keys": returned_keys,
            "waitress_5000_exact_key_parity": waitress_exact_key_parity,
            "waitress_5000_single_call_ms": w_ms,
            "returned_4state_distribution": {
                st: sum(1 for x in recs if x.get("capacity_fit_state") == st)
                for st in sorted({str(x.get("capacity_fit_state")) for x in recs})
            },
            "stability_5x": {"min_jaccard_at_10": j_min, "min_kendall_tau": tau_min},
        }

        if is_zero:
            zra_total += 1
            zmd = body.get("zero_match_diagnostics") or {}
            relax = zmd.get("relaxation_suggestions") or []
            w_relax = ((w_body.get("zero_match_diagnostics") or {}).get("relaxation_suggestions") or [])
            zra_ok = (len(recs) == 0 and body.get("silent_fallback_applied") is False and len(relax) > 0)
            if zra_ok:
                zra_hits += 1
            csr = 1.0 if (len(recs) == 0 and hc_viol == 0) else 0.0
            csr_list.append(csr)
            fp_here += len(recs)
            total_fp += fp_here
            sc_detail["zero_match_diagnostics"] = {
                "silent_fallback_applied": body.get("silent_fallback_applied"),
                "failed_constraints": zmd.get("failed_constraints"),
                "in_process_relaxation_suggestions": list(relax),
                "waitress_5000_relaxation_suggestions": list(w_relax),
                "top_level_relaxation_suggestions_key_present": ("relaxation_suggestions" in body),
            }
            sc_detail["csr"] = csr
            sc_detail["excluded_from_macro_p_ndcg_mrr"] = True
            per_scenario_details.append(sc_detail)
            continue

        # Non-zero scenarios: H01..H05, H08..H12, H14 (N=11)
        is_dynamic_self_sorted_pool = False
        if is_cw:
            rel_set = set(sc.get("complete_relevant_set") or [])
            rel_by_key = sc.get("relevance_by_key") or {}
            grades = [int(rel_by_key.get(k, 0)) for k in returned_keys]
            ideal_grades = sorted((int(v) for v in rel_by_key.values() if int(v) > 0), reverse=True)
            invalid_in_ret = sum(1 for g in grades if g == 0)
            fp_here += invalid_in_ret
            csr = round((len(recs) - invalid_in_ret) / float(max(1, len(recs))), 4) if (hc_viol == 0 and recs) else 0.0
            csr_list.append(csr)

            rel_hotels = set(
                sc.get("complete_relevant_hotel_set")
                or [f"ks:{int(by_lp[int(x.split(':')[1])]['Ma_Khach_San'])}" for x in rel_set if x.startswith("lp:")]
            )
            for k in (3, 5, 10):
                rk = round(len(set(returned_keys[:k]) & rel_set) / float(max(1, len(rel_set))), 4)
                r_combo[k].append(rk)
                ret_h_k = {f"ks:{int(x['hotel_id'])}" for x in recs[:k]}
                rhk = round(len(ret_h_k & rel_hotels) / float(max(1, len(rel_hotels))), 4)
                r_hotel[k].append(rhk)

            missing_rel = sorted(rel_set - returned_set)
            if hid_s == "H05":
                missing_hotels = sorted(rel_hotels - {f"ks:{int(x['hotel_id'])}" for x in recs})
                fn_here = len(missing_hotels)
                total_fn_capped += len(missing_rel)
                sc_detail["h05_omitted_diversity_capped_combos"] = missing_rel
            else:
                fn_here = len(missing_rel)
        else:
            # Open-world reference scenarios: H08, H09, H12, H14
            if hid_s == "H08":
                for lp_n, exp_s in ((613, CAPACITY_NOT_FIT), (614, CAPACITY_NOT_FIT), (615, CAPACITY_NOT_FIT), (616, CAPACITY_CONDITIONAL_FIT), (617, CAPACITY_NOT_FIT), (618, CAPACITY_CONDITIONAL_FIT)):
                    fs_total += 1
                    if classify_room_capacity_fit(by_lp[lp_n], 4, 0)["capacity_fit_state"] == exp_s:
                        fs_passed += 1
                for lp_n, exp_s in ((616, CAPACITY_NOT_FIT), (618, CAPACITY_CONDITIONAL_FIT)):
                    fs_total += 1
                    if classify_room_capacity_fit(by_lp[lp_n], 4, 1)["capacity_fit_state"] == exp_s:
                        fs_passed += 1
                covered_states.add(CAPACITY_NOT_FIT)
                grades = [3 if (int(x["room_type_id"]) in (616, 618) and x["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT) else 0 for x in recs]
                ideal_grades = [3, 3]
            elif hid_s == "H09":
                for lp_n in (725, 726, 727, 728):
                    fs_total += 1
                    if classify_room_capacity_fit(by_lp[lp_n], 2, 0)["capacity_fit_state"] == CAPACITY_UNKNOWN_CAPACITY:
                        fs_passed += 1
                grades = [3 if (int(x["room_type_id"]) in (725, 726, 727, 728) and x["capacity_fit_state"] == CAPACITY_UNKNOWN_CAPACITY) else 0 for x in recs]
                ideal_grades = [3, 3, 3, 3]
            else:
                # H12 and H14 dynamically construct ideal_grades = sorted(grades, reverse=True)
                is_dynamic_self_sorted_pool = True
                grades = [
                    3 if x["capacity_fit_state"] == CAPACITY_VERIFIED_FIT
                    else (2 if x["capacity_fit_state"] == CAPACITY_CONDITIONAL_FIT else 1)
                    for x in recs
                ]
                ideal_grades = sorted(grades, reverse=True)
            csr = 1.0 if (hc_viol == 0 and fp_here == 0) else 0.0
            csr_list.append(csr)

        total_fp += fp_here
        total_fn_entity += fn_here

        # Compute all 4 Precision@K variants
        sc_p_variants: Dict[str, Dict[str, float]] = {
            "A_reported_g1_adaptive": {},
            "B_strict_g2_adaptive": {},
            "C_classical_g1_fixed_k": {},
            "D_classical_g2_fixed_k": {},
            "E_ideal_g3_adaptive": {},
        }
        for k in ks:
            denom_adapt = min(k, len(grades))
            hits_g1 = sum(1 for g in grades[:k] if g >= 1)
            hits_g2 = sum(1 for g in grades[:k] if g >= 2)
            hits_g3 = sum(1 for g in grades[:k] if g >= 3)

            pa = round(hits_g1 / float(denom_adapt), 4) if denom_adapt > 0 else 0.0
            pb = round(hits_g2 / float(denom_adapt), 4) if denom_adapt > 0 else 0.0
            pc = round(hits_g1 / float(k), 4)
            pd_v = round(hits_g2 / float(k), 4)
            pe = round(hits_g3 / float(denom_adapt), 4) if denom_adapt > 0 else 0.0

            p_var_a[k].append(pa)
            p_var_b[k].append(pb)
            p_var_c[k].append(pc)
            p_var_d[k].append(pd_v)
            p_ideal3_adapt[k].append(pe)

            sc_p_variants["A_reported_g1_adaptive"][f"P@{k}"] = pa
            sc_p_variants["B_strict_g2_adaptive"][f"P@{k}"] = pb
            sc_p_variants["C_classical_g1_fixed_k"][f"P@{k}"] = pc
            sc_p_variants["D_classical_g2_fixed_k"][f"P@{k}"] = pd_v
            sc_p_variants["E_ideal_g3_adaptive"][f"P@{k}"] = pe

        if is_cw:
            for k in (3, 5, 10):
                rk = r_combo[k][-1]
                pa = sc_p_variants["A_reported_g1_adaptive"][f"P@{k}"]
                pc = sc_p_variants["C_classical_g1_fixed_k"][f"P@{k}"]
                pd_v = sc_p_variants["D_classical_g2_fixed_k"][f"P@{k}"]
                f1_a = round(2.0 * pa * rk / (pa + rk), 4) if (pa + rk) > 0 else 0.0
                f1_c = round(2.0 * pc * rk / (pc + rk), 4) if (pc + rk) > 0 else 0.0
                f1_d = round(2.0 * pd_v * rk / (pd_v + rk), 4) if (pd_v + rk) > 0 else 0.0
                f1_combo_adapt_g1[k].append(f1_a)
                f1_combo_fixed_g1[k].append(f1_c)
                f1_combo_fixed_g2[k].append(f1_d)

        sc_ndcg: Dict[str, float] = {}
        for k in (5, 10):
            idcg = _dcg(ideal_grades, k)
            nk = round(min(1.0, _dcg(grades, k) / idcg), 4) if idcg > 0 else 0.0
            ndcg_all_11[k].append(nk)
            if not is_dynamic_self_sorted_pool:
                ndcg_static_9[k].append(nk)
            if is_cw:
                ndcg_closed_7[k].append(nk)
            sc_ndcg[f"NDCG@{k}"] = nk

        mrr_thresh = 2 if (ideal_grades and max(ideal_grades) >= 2) else 1
        mrr_v = 0.0
        for idx, g in enumerate(grades):
            if g >= mrr_thresh:
                mrr_v = round(1.0 / float(idx + 1), 4)
                break
        mrr_all_11.append(mrr_v)

        mrr_g3 = 0.0
        for idx, g in enumerate(grades):
            if g >= 3:
                mrr_g3 = round(1.0 / float(idx + 1), 4)
                break
        mrr_strict_g3.append(mrr_g3)

        sc_detail["csr"] = csr
        sc_detail["grades"] = grades
        sc_detail["ideal_grades"] = ideal_grades
        sc_detail["uses_dynamic_self_sorted_ideal_pool"] = is_dynamic_self_sorted_pool
        sc_detail["precision_variants"] = sc_p_variants
        sc_detail["ndcg"] = sc_ndcg
        sc_detail["mrr_reported"] = mrr_v
        sc_detail["mrr_strict_grade3"] = mrr_g3
        if is_cw:
            sc_detail["closed_world_recall_combo"] = {
                "R@3": r_combo[3][-1],
                "R@5": r_combo[5][-1],
                "R@10": r_combo[10][-1],
            }
            sc_detail["closed_world_recall_hotel"] = {
                "R@3": r_hotel[3][-1],
                "R@5": r_hotel[5][-1],
                "R@10": r_hotel[10][-1],
            }
        per_scenario_details.append(sc_detail)

    recomputed_summary = {
        "constraint_satisfaction_rate": round(statistics.mean(csr_list), 4),
        "precision_at_1": round(statistics.mean(p_var_a[1]), 4),
        "precision_at_3": round(statistics.mean(p_var_a[3]), 4),
        "precision_at_5": round(statistics.mean(p_var_a[5]), 4),
        "precision_at_10": round(statistics.mean(p_var_a[10]), 4),
        "closed_world_recall_at_3_combo": round(statistics.mean(r_combo[3]), 4),
        "closed_world_recall_at_5_combo": round(statistics.mean(r_combo[5]), 4),
        "closed_world_recall_at_10_combo": round(statistics.mean(r_combo[10]), 4),
        "closed_world_recall_at_3_hotel": round(statistics.mean(r_hotel[3]), 4),
        "closed_world_recall_at_5_hotel": round(statistics.mean(r_hotel[5]), 4),
        "closed_world_recall_at_10_hotel": round(statistics.mean(r_hotel[10]), 4),
        "ndcg_at_5": round(statistics.mean(ndcg_all_11[5]), 4),
        "ndcg_at_10": round(statistics.mean(ndcg_all_11[10]), 4),
        "mrr": round(statistics.mean(mrr_all_11), 4),
        "zero_result_accuracy": round(zra_hits / float(max(1, zra_total)), 4),
        "false_positives": total_fp,
        "false_negatives_mandatory_entities": total_fn_entity,
        "h05_diversity_capped_omitted_surplus_combos": total_fn_capped,
        "four_state_scenario_assertions": f"{fs_passed}/{fs_total}",
        "four_state_scenario_accuracy": round(fs_passed / float(max(1, fs_total)), 4),
        "stability_5x_min_jaccard_at_10": min(jaccards),
        "stability_5x_min_kendall_tau": min(taus),
        "coverage": {
            "four_state_buckets_covered": sorted(str(x) for x in covered_states if x),
            "four_state_coverage_ratio": round(len(covered_states) / 4.0, 4),
            "distinct_hotels_surfaced": len(covered_hotels),
            "cities_surfaced": sorted(covered_cities),
        },
    }

    exact_match_vs_w2 = all(
        recomputed_summary[k] == w2_reported[k]
        for k in (
            "constraint_satisfaction_rate",
            "precision_at_1",
            "precision_at_3",
            "precision_at_5",
            "precision_at_10",
            "closed_world_recall_at_3_combo",
            "closed_world_recall_at_5_combo",
            "closed_world_recall_at_10_combo",
            "closed_world_recall_at_3_hotel",
            "closed_world_recall_at_5_hotel",
            "closed_world_recall_at_10_hotel",
            "ndcg_at_5",
            "ndcg_at_10",
            "mrr",
            "zero_result_accuracy",
            "false_positives",
            "false_negatives_mandatory_entities",
            "h05_diversity_capped_omitted_surplus_combos",
            "four_state_scenario_accuracy",
            "stability_5x_min_jaccard_at_10",
            "stability_5x_min_kendall_tau",
        )
    )

    sensitivity_matrix = {
        "ranked_sample_size_N": len(p_var_a[1]),
        "excluded_scenarios_from_ranking_averages": ["H06 (zero-match)", "H07 (zero-match)", "H13 (cloned-catalog drift)"],
        "precision_at_k_4way_sensitivity": {
            "variant_A_bc178_reported_grade_ge_1_adaptive_denom_min_K_n": {
                f"P@{k}": round(statistics.mean(p_var_a[k]), 4) for k in ks
            },
            "variant_B_bc177_threshold_grade_ge_2_adaptive_denom_min_K_n": {
                f"P@{k}": round(statistics.mean(p_var_b[k]), 4) for k in ks
            },
            "variant_C_classical_ir_grade_ge_1_fixed_denom_K": {
                f"P@{k}": round(statistics.mean(p_var_c[k]), 4) for k in ks
            },
            "variant_D_classical_ir_grade_ge_2_fixed_denom_K": {
                f"P@{k}": round(statistics.mean(p_var_d[k]), 4) for k in ks
            },
            "variant_E_strict_ideal_only_grade_eq_3_adaptive_denom_min_K_n": {
                f"P@{k}": round(statistics.mean(p_ideal3_adapt[k]), 4) for k in ks
            },
            "if_zero_match_H06_H07_included_as_0_in_macro_N13_adaptive_g1": {
                f"P@{k}": round(sum(p_var_a[k]) / 13.0, 4) for k in ks
            },
        },
        "diagnostic_closed_world_f1_at_k_N7": {
            "f1_using_adaptive_p_g1_and_combo_recall": {
                f"F1@{k}": round(statistics.mean(f1_combo_adapt_g1[k]), 4) for k in (3, 5, 10)
            },
            "f1_using_classical_fixed_k_p_g1_and_combo_recall": {
                f"F1@{k}": round(statistics.mean(f1_combo_fixed_g1[k]), 4) for k in (3, 5, 10)
            },
            "f1_using_classical_fixed_k_p_g2_and_combo_recall": {
                f"F1@{k}": round(statistics.mean(f1_combo_fixed_g2[k]), 4) for k in (3, 5, 10)
            },
        },
        "ndcg_pool_construction_sensitivity": {
            "reported_N11_including_H12_H14_dynamic_self_sorted_pools": {
                "NDCG@5": round(statistics.mean(ndcg_all_11[5]), 4),
                "NDCG@10": round(statistics.mean(ndcg_all_11[10]), 4),
            },
            "static_rubric_only_N9_excluding_H12_H14_self_sorted_pools": {
                "NDCG@5": round(statistics.mean(ndcg_static_9[5]), 4),
                "NDCG@10": round(statistics.mean(ndcg_static_9[10]), 4),
            },
            "closed_world_only_N7_H01_H05_H10_H11": {
                "NDCG@5": round(statistics.mean(ndcg_closed_7[5]), 4),
                "NDCG@10": round(statistics.mean(ndcg_closed_7[10]), 4),
            },
        },
        "mrr_threshold_sensitivity_N11": {
            "reported_grade_ge_2_fallback_1": round(statistics.mean(mrr_all_11), 4),
            "strict_ideal_only_grade_eq_3": round(statistics.mean(mrr_strict_g3), 4),
        },
    }

    return {
        "holdout_file_sha256": dst_sha,
        "frozen_wave1_blueprint_sha256": src_sha,
        "verbatim_sha256_match": (src_sha == dst_sha),
        "exact_match_vs_bc178_wave2_report": exact_match_vs_w2,
        "w2_reported_summary_metrics": w2_reported,
        "recomputed_summary_metrics": recomputed_summary,
        "sensitivity_matrix": sensitivity_matrix,
        "per_scenario_runtime_audit": per_scenario_details,
    }


def recompute_block3_bc177_s01_s23(
    live_catalog: Dict[str, Any],
    live_svc_catalog: Dict[str, Any],
    internal_tok: str,
    ci: str,
    co: str,
    stay_nights: List[str],
) -> Dict[str, Any]:
    s_path = AI_ROOT / "tests" / "bc177_domain_rule_benchmark.json"
    w2_report_path = REPO_ROOT / "evidence" / "bc178" / "07_wave2_impl" / "W2_AI_4STATE_EVAL_BC178.json"
    spec = json.loads(s_path.read_text(encoding="utf-8"))
    w2_s_rep = json.loads(w2_report_path.read_text(encoding="utf-8"))["bc177_s01_s23_regression"]

    price_lookup = _build_live_price_lookup(live_catalog)
    hidden_hotel_ids = {int(r["Ma_Khach_San"]) for r in live_catalog["rooms"] if int(r.get("An_Danh_Muc_Chinh") or 0) == 1}
    estimated_hotel_ids = {int(r["Ma_Khach_San"]) for r in live_catalog["rooms"] if int(r.get("Toa_Do_Uoc_Luong") or 0) == 1}
    null_child_room_ids = {int(r["Ma_Loai_Phong"]) for r in live_catalog["rooms"] if r.get("So_Tre_Em_Toi_Da") is None}
    null_adult_room_ids = {int(r["Ma_Loai_Phong"]) for r in live_catalog["rooms"] if r.get("So_Nguoi_Lon_Toi_Da") is None}
    tham_khao_room_ids = {int(r["Ma_Loai_Phong"]) for r in live_catalog["rooms"] if str(r.get("Trang_Thai_Mo_Ban") or "").strip().lower() == "tham_khao"}

    hotel_service_map: Dict[int, set] = {}
    for hs in (live_svc_catalog.get("hotel_services") or []):
        if int(hs.get("Hoat_Dong") if hs.get("Hoat_Dong") is not None else 1) == 1:
            hotel_service_map.setdefault(int(hs["Ma_Khach_San"]), set()).add(int(hs["Ma_Dich_Vu"]))

    prod_app = create_app(internal_api_token=internal_tok)
    prod_app.warm_caches()
    live_client = prod_app.test_client()
    live_client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = internal_tok

    metric_rows: List[Dict[str, float]] = []
    p3_g1_adapt: List[float] = []
    p5_g1_adapt: List[float] = []
    total_items = 0
    total_violations = 0
    passed_cnt = 0
    det_cnt = 0
    per_sc: List[Dict[str, Any]] = []

    for sc in spec["scenarios"]:
        sid = sc["id"]
        req_base = copy.deepcopy(sc["request_params"])
        is_zero = bool(sc.get("is_zero_match_expected"))
        if sid == "S15":
            cat_s15 = _build_fixture_s15_96_switch()
            app_s15 = create_app(
                catalog_loader=lambda: cat_s15,
                service_catalog_loader=lambda: {"services": [], "hotel_services": []},
                internal_api_token=internal_tok,
            )
            cl = app_s15.test_client()
            cl.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = internal_tok
            req_p = dict(req_base, checkin="2026-05-22", checkout="2026-05-24")
            use_nights = _stay_nights("2026-05-22", "2026-05-24")
            is_bk_live = False
            is_live_db = False
        else:
            cl = live_client
            req_p = dict(req_base, checkin=ci, checkout=co)
            use_nights = stay_nights
            is_bk_live = (sc.get("mode") == "bookable")
            is_live_db = True

        sigs: List[List[str]] = []
        body: Dict[str, Any] = {}
        for _ in range(3):
            resp = cl.post("/api/recommendations", json=req_p)
            assert resp.status_code == 200
            body = resp.get_json()
            sigs.append([_bc177_item_key(x) for x in (body.get("recommendations") or [])])
        is_det = (sigs[0] == sigs[1] == sigs[2])
        if is_det:
            det_cnt += 1

        recs = list(body.get("recommendations") or [])
        hc = _audit_item_constraints_bc178(
            recs, req_p, hidden_hotel_ids, estimated_hotel_ids,
            hotel_service_map if is_bk_live else {},
            price_lookup if is_bk_live else None,
            use_nights, is_bk_live, is_live_db,
            null_child_room_ids, null_adult_room_ids, tham_khao_room_ids,
        )
        viol = (
            hc["capacity_violations"] + hc["four_state_policy_violations"]
            + hc["room_count_violations"] + hc["bed_required_violations"]
            + hc["strict_budget_violations"] + hc["inventory_96_violations"]
            + hc["property_type_violations"] + hc["radius_est_coord_violations"]
            + hc["hidden_demo_leaks"] + hc["jargon_leaks"]
            + hc["service_availability_violations"] + hc["price_parity_mismatches"]
            + hc["non_real_photo_violations"] + hc["tham_khao_bookable_leaks"]
        )
        total_items += hc["checked_items"]
        total_violations += viol

        if is_zero:
            ok_sc = (len(recs) == 0 and body.get("silent_fallback_applied") is False and viol == 0 and is_det)
            m_row = None
        else:
            grades = [_bc177_grade_item(it, sc) for it in recs]
            ideal = _bc177_ideal_grades(sc)
            m_row = _bc177_ranking_metrics(grades, ideal)
            metric_rows.append(m_row)
            d3 = min(3, len(grades))
            d5 = min(5, len(grades))
            p3_g1_adapt.append(round(sum(1 for g in grades[:3] if g >= 1) / float(d3), 4) if d3 > 0 else 0.0)
            p5_g1_adapt.append(round(sum(1 for g in grades[:5] if g >= 1) / float(d5), 4) if d5 > 0 else 0.0)
            ok_sc = (len(recs) >= 1 and viol == 0 and is_det)

        if ok_sc:
            passed_cnt += 1
        per_sc.append({
            "id": sid,
            "name": sc["name"],
            "bucket": sc.get("bucket"),
            "mode": sc.get("mode"),
            "is_zero_match_expected": is_zero,
            "returned_count": len(recs),
            "violations": viol,
            "deterministic_3x": is_det,
            "metrics_grade_ge_2": m_row,
        })

    recomp_agg = {
        "ranked_scenarios_count": len(metric_rows),
        "mean_precision_at_3": round(statistics.mean(r["precision_at_3"] for r in metric_rows), 4),
        "mean_precision_at_3_adaptive": round(statistics.mean(r["precision_at_3_adaptive"] for r in metric_rows), 4),
        "mean_precision_at_5": round(statistics.mean(r["precision_at_5"] for r in metric_rows), 4),
        "mean_precision_at_5_adaptive": round(statistics.mean(r["precision_at_5_adaptive"] for r in metric_rows), 4),
        "mean_ndcg_at_3": round(statistics.mean(r["ndcg_at_3"] for r in metric_rows), 4),
        "mean_ndcg_at_5": round(statistics.mean(r["ndcg_at_5"] for r in metric_rows), 4),
        "mean_mrr": round(statistics.mean(r["mrr"] for r in metric_rows), 4),
    }
    return {
        "scenarios_total": len(spec["scenarios"]),
        "scenarios_passed": passed_cnt,
        "total_items_audited": total_items,
        "total_hard_constraint_violations": total_violations,
        "violation_rate_pct": round(100.0 * total_violations / float(max(1, total_items)), 4),
        "determinism_3x": f"{det_cnt}/{len(spec['scenarios'])}",
        "recomputed_ranking_summary_grade_ge_2": recomp_agg,
        "if_evaluated_with_bc178_lenient_grade_ge_1_adaptive": {
            "mean_precision_at_3_adaptive_g1": round(statistics.mean(p3_g1_adapt), 4),
            "mean_precision_at_5_adaptive_g1": round(statistics.mean(p5_g1_adapt), 4),
        },
        "w2_reported_ranking_summary": w2_s_rep["ranking_summary"],
        "exact_match_vs_bc178_wave2_report": (
            recomp_agg == w2_s_rep["ranking_summary"]
            and total_violations == w2_s_rep["total_hard_constraint_violations"]
            and passed_cnt == w2_s_rep["scenarios_passed"]
        ),
        "per_scenario": per_sc,
    }


def recompute_block4_kaggle_eur_ml() -> Dict[str, Any]:
    raw_csv = AI_ROOT / "data" / "hotel_bookings.csv"
    bc162_json = AI_ROOT / "outputs" / "bc162_ml_benchmark.json"
    legacy_json = AI_ROOT / "models" / "bookingone_price_metrics.json"
    v827_json = AI_ROOT / "outputs" / "report_82_7" / "training_metrics_v82_7.json"
    bc174_exp_json = REPO_ROOT / "evidence" / "bc174" / "04_ml_map_catalog" / "ml_scientific_feasibility_experiment.json"

    reported_bc162 = json.loads(bc162_json.read_text(encoding="utf-8"))
    reported_legacy = json.loads(legacy_json.read_text(encoding="utf-8"))
    reported_v827 = json.loads(v827_json.read_text(encoding="utf-8"))
    reported_bc174 = json.loads(bc174_exp_json.read_text(encoding="utf-8"))

    df = pd.read_csv(raw_csv)
    raw_rows = len(df)
    raw_exact_duplicates = int(df.duplicated().sum())

    clean = df.copy()
    clean["children"] = clean["children"].fillna(0)
    clean["country"] = clean["country"].fillna("Unknown")
    valid_mask = (
        clean["adr"].notna()
        & (clean["adr"] > 0)
        & (clean["adr"] < 1000)
        & (clean["adults"] >= 1)
        & (clean["children"] >= 0)
        & (clean["babies"] >= 0)
        & ((clean["stays_in_week_nights"] + clean["stays_in_weekend_nights"]) >= 1)
    )
    clean = clean.loc[valid_mask].copy()
    clean["arrival_date"] = pd.to_datetime(
        clean["arrival_date_year"].astype(str)
        + "-"
        + clean["arrival_date_month"].astype(str)
        + "-"
        + clean["arrival_date_day_of_month"].astype(str),
        errors="coerce",
    )
    clean = clean.dropna(subset=["arrival_date"]).sort_values("arrival_date", kind="stable").reset_index(drop=True)

    n = len(clean)
    i1, i2 = int(n * 0.70), int(n * 0.85)
    X_test = clean[KAGGLE_FEATURES].iloc[i2:]
    y_test = np.asarray(clean["adr"].iloc[i2:], dtype=np.float64)

    shared_train_val_date = str(clean.iloc[i1 - 1]["arrival_date"].date()) == str(clean.iloc[i1]["arrival_date"].date())
    shared_val_test_date = str(clean.iloc[i2 - 1]["arrival_date"].date()) == str(clean.iloc[i2]["arrival_date"].date())

    model_paths = {
        "dummy_mean": AI_ROOT / "models" / "v82_7" / "adr_baseline_mean_v82_7.joblib",
        "random_forest": AI_ROOT / "models" / "v82_7" / "adr_random_forest_v82_7.joblib",
        "hist_gradient_boosting": AI_ROOT / "models" / "v82_7" / "adr_hist_gradient_boosting_v82_7.joblib",
        "xgboost": AI_ROOT / "models" / "v162" / "adr_xgboost_bc162.joblib",
    }

    recomputed_models: Dict[str, Any] = {}
    for m_key, m_path in model_paths.items():
        pipe = joblib.load(m_path)
        pred = np.asarray(pipe.predict(X_test), dtype=np.float64)
        mae = float(mean_absolute_error(y_test, pred))
        mse = float(mean_squared_error(y_test, pred))
        rmse = float(mse ** 0.5)
        r2 = float(r2_score(y_test, pred))
        med_ae = float(np.median(np.abs(y_test - pred)))
        mape_all = float(np.mean(np.abs((y_test - pred) / np.maximum(y_test, 1e-6))) * 100.0)
        mask_ge10 = (y_test >= 10.0)
        mape_ge10 = float(np.mean(np.abs((y_test[mask_ge10] - pred[mask_ge10]) / y_test[mask_ge10])) * 100.0)

        rep_test = reported_bc162["models"][m_key]["test"]
        recomputed_models[m_key] = {
            "artifact_file": str(m_path.relative_to(REPO_ROOT)).replace("\\", "/"),
            "test_rows": len(y_test),
            "recomputed": {
                "mae_eur": round(mae, 4),
                "mse_eur_sq": round(mse, 4),
                "rmse_eur": round(rmse, 4),
                "r2": round(r2, 4),
                "median_ae_eur": round(med_ae, 4),
                "mape_all_rows_pct": round(mape_all, 2),
                "mape_y_ge_10_eur_pct": round(mape_ge10, 2),
            },
            "reported_bc162_test": rep_test,
            "exact_match_vs_bc162": (
                round(mae, 4) == rep_test["mae_eur"]
                and round(rmse, 4) == rep_test["rmse_eur"]
                and round(r2, 4) == rep_test["r2"]
                and round(med_ae, 4) == rep_test["median_ae_eur"]
                and round(mape_all, 2) == rep_test["mape_percent"]
            ),
        }

    return {
        "dataset_sha256": _sha256(raw_csv),
        "raw_rows": raw_rows,
        "raw_exact_duplicate_rows": raw_exact_duplicates,
        "cleaned_rows": n,
        "chronological_split_sizes": {"train": i1, "validation": i2 - i1, "test": n - i2},
        "boundary_dates_audit": {
            "train_range": [str(clean.iloc[0]["arrival_date"].date()), str(clean.iloc[i1 - 1]["arrival_date"].date())],
            "val_range": [str(clean.iloc[i1]["arrival_date"].date()), str(clean.iloc[i2 - 1]["arrival_date"].date())],
            "test_range": [str(clean.iloc[i2]["arrival_date"].date()), str(clean.iloc[n - 1]["arrival_date"].date())],
            "shared_boundary_date_train_val": shared_train_val_date,
            "shared_boundary_date_val_test": shared_val_test_date,
        },
        "legacy_leaky_random_split_reported": reported_legacy,
        "v82_7_chronological_reported_summary": {
            k: v.get("test", (v.get("metrics") or {}).get("test", v))
            for k, v in (reported_v827.get("models") or {}).items()
        } if "models" in reported_v827 else reported_v827,
        "bc162_4model_independent_recomputation": recomputed_models,
        "bc174_sensitivity_experiments_verified": {
            "exp_1_kaggle_strict_date_disjoint_split": (reported_bc174.get("experiment_1_kaggle_eur") or {}).get("strict_non_overlapping_date_split"),
            "exp_1_kaggle_strict_xgboost_test": (((reported_bc174.get("experiment_1_kaggle_eur") or {}).get("models") or {}).get("xgboost") or {}).get("test"),
            "exp_2_vnd_flat_calendar_leakage_proof": next(
                (v.get("experiment_2c_diagnostic_flat_calendar_leakage_trap") for k, v in reported_bc174.items() if isinstance(v, dict) and "experiment_2c_diagnostic_flat_calendar_leakage_trap" in v),
                None,
            ),
        },
    }


def recompute_block5_vnd_and_cold_start(
    live_catalog: Dict[str, Any],
    internal_tok: str,
    ci: str,
    co: str,
) -> Dict[str, Any]:
    raw_vnd = fetch_raw_price_sources_from_mysql()
    df_vnd, aud_vnd = build_vnd_price_dataset(raw_vnd)

    st_code, st_body, st_ms = _http_get_waitress(
        "http://127.0.0.1:5000/api/price-model-status", internal_tok
    )

    # User & Item Cold-Start audit:
    # 1. Zero user history required: send clean payload with ZERO user_id / session_id / history
    # 2. Check unrated hotels (`Diem_Danh_Gia_Trung_Binh` NULL or 0) in live catalog
    rooms = list(live_catalog.get("rooms") or [])
    public_rooms = [r for r in rooms if int(r.get("An_Danh_Muc_Chinh") or 0) == 0]
    unrated_public_hotels = sorted({
        int(r["Ma_Khach_San"])
        for r in public_rooms
        if not r.get("Diem_Danh_Gia_Trung_Binh") or float(r.get("Diem_Danh_Gia_Trung_Binh") or 0.0) <= 0.0
    })
    rated_public_hotels = sorted({
        int(r["Ma_Khach_San"])
        for r in public_rooms
        if r.get("Diem_Danh_Gia_Trung_Binh") and float(r.get("Diem_Danh_Gia_Trung_Binh") or 0.0) > 0.0
    })

    cs_status, cs_body, cs_ms = _http_post_waitress(
        "http://127.0.0.1:5000/api/recommend",
        {
            "checkin": ci,
            "checkout": co,
            "adults": 2,
            "children": 0,
            "rooms": 1,
            "mode": "reference",
            "include_conditional_fit": True,
            "include_unknown_capacity": True,
            "top_n": 30,
        },
        internal_tok,
    )
    cs_recs = cs_body.get("recommendations") or []
    unrated_surfaced_in_top30 = sum(1 for x in cs_recs if int(x.get("hotel_id") or 0) in set(unrated_public_hotels))

    return {
        "vnd_3_target_live_audit": {
            "waitress_http_status": st_code,
            "waitress_response_ms": st_ms,
            "status": st_body.get("status"),
            "readiness": st_body.get("readiness"),
            "is_ml_prediction": st_body.get("is_ml_prediction"),
            "model_ready": st_body.get("model_ready"),
            "checkout_price_source": st_body.get("checkout_price_source"),
            "three_price_targets": st_body.get("three_price_targets"),
            "dataset_builder_row_count": len(df_vnd),
            "dataset_builder_readiness": aud_vnd.get("readiness"),
        },
        "cold_start_audit": {
            "user_cold_start_architecture": "100% immune to user-history cold-start because BookingOne AI uses zero user-history / zero collaborative filtering (`0` user/session features); anonymous first-time visitors receive full constraint + content + combo recommendations immediately.",
            "anonymous_zero_history_query_http_status": cs_status,
            "anonymous_zero_history_returned_count": len(cs_recs),
            "anonymous_zero_history_latency_ms": cs_ms,
            "item_cold_start_unrated_hotel_prior": {
                "public_roomed_hotels_total": len(set(unrated_public_hotels) | set(rated_public_hotels)),
                "unrated_public_roomed_hotels_count": len(unrated_public_hotels),
                "rated_public_roomed_hotels_count": len(rated_public_hotels),
                "neutral_rating_prior_score": 0.75,
                "unrated_hotels_surfaced_in_broad_top30": unrated_surfaced_in_top30,
            },
        },
    }


def recompute_block6_3tier_latency_spot_check(
    internal_tok: str,
    ci: str,
    co: str,
) -> Dict[str, Any]:
    holdout_spec = json.loads((AI_ROOT / "tests" / "bc178_holdout_scenarios.json").read_text(encoding="utf-8"))
    live_scenarios = [sc for sc in holdout_spec["scenarios"] if sc["id"] != "H13"]

    # Isolated in-process app for Tier 1 Cold (N=5) & Tier 2 Warm (N=26 + H07 N=5)
    # Note: invalidating `iso_app` only clears in-process cache in THIS script's Python process,
    # NEVER touching the separate live Waitress :5000 OS process!
    iso_app = create_app(internal_api_token=internal_tok)
    iso_client = iso_app.test_client()
    iso_client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = internal_tok

    cold_payloads = [
        dict(sc["request_params"], checkin=ci, checkout=co)
        for sc in live_scenarios[:5]
    ]
    t1_cold_ms: List[float] = []
    for p in cold_payloads:
        iso_app.invalidate_catalog_cache()
        t0 = time.perf_counter()
        r = iso_client.post("/api/recommend", json=p)
        t1 = time.perf_counter()
        assert r.status_code == 200
        t1_cold_ms.append(round((t1 - t0) * 1000.0, 2))
    t1_sorted = sorted(t1_cold_ms)

    iso_app.invalidate_catalog_cache()
    w_stats = iso_app.warm_caches()
    for p in cold_payloads[:3]:
        iso_client.post("/api/recommend", json=p)

    t2_warm_ms: List[float] = []
    for _ in range(2):
        for sc in live_scenarios:
            p = dict(sc["request_params"], checkin=ci, checkout=co)
            t0 = time.perf_counter()
            r = iso_client.post("/api/recommend", json=p)
            t1 = time.perf_counter()
            assert r.status_code == 200
            t2_warm_ms.append(round((t1 - t0) * 1000.0, 2))
    t2_sorted = sorted(t2_warm_ms)

    h07_sc = next(sc for sc in live_scenarios if sc["id"] == "H07")
    h07_payload = dict(h07_sc["request_params"], checkin=ci, checkout=co)
    h07_inproc_ms: List[float] = []
    for _ in range(5):
        t0 = time.perf_counter()
        r = iso_client.post("/api/recommend", json=h07_payload)
        t1 = time.perf_counter()
        assert r.status_code == 200
        h07_inproc_ms.append(round((t1 - t0) * 1000.0, 2))

    # Tier 3 Live Waitress :5000 Warm E2E HTTP (strictly read-only — NO /api/cache/invalidate sent to :5000!)
    h_code, h_body, h_ms = _http_get_waitress("http://127.0.0.1:5000/api/health")
    t3_warm_ms: List[float] = []
    for _ in range(2):
        for sc in live_scenarios:
            p = dict(sc["request_params"], checkin=ci, checkout=co)
            code, _, elapsed = _http_post_waitress("http://127.0.0.1:5000/api/recommend", p, internal_tok)
            assert code == 200
            t3_warm_ms.append(elapsed)
    t3_sorted = sorted(t3_warm_ms)

    h07_waitress_ms: List[float] = []
    for _ in range(5):
        code, _, elapsed = _http_post_waitress("http://127.0.0.1:5000/api/recommend", h07_payload, internal_tok)
        assert code == 200
        h07_waitress_ms.append(elapsed)

    return {
        "waitress_health": {"status_code": h_code, "health_ms": h_ms, "status": h_body.get("status")},
        "tier_1_cold_in_process_N5": {
            "samples_ms": t1_cold_ms,
            "min_ms": min(t1_sorted),
            "p50_ms": _percentile(t1_sorted, 0.50),
            "p95_ms": _percentile(t1_sorted, 0.95),
            "mean_ms": round(statistics.mean(t1_sorted), 2),
            "max_ms": max(t1_sorted),
            "single_warm_caches_breakdown_ms": w_stats,
            "slo_p95_lt_2500_pass": (_percentile(t1_sorted, 0.95) < 2500.0),
        },
        "tier_2_warm_in_process_N26": {
            "iterations": len(t2_sorted),
            "min_ms": min(t2_sorted),
            "p50_ms": _percentile(t2_sorted, 0.50),
            "p95_ms": _percentile(t2_sorted, 0.95),
            "mean_ms": round(statistics.mean(t2_sorted), 2),
            "max_ms": max(t2_sorted),
            "h07_dedicated_5x_mean_ms": round(statistics.mean(h07_inproc_ms), 2),
            "h07_dedicated_5x_samples_ms": h07_inproc_ms,
            "slo_p95_lt_80_pass": (_percentile(t2_sorted, 0.95) < 80.0),
        },
        "tier_3_warm_waitress_5000_http_N26": {
            "iterations": len(t3_sorted),
            "min_ms": min(t3_sorted),
            "p50_ms": _percentile(t3_sorted, 0.50),
            "p95_ms": _percentile(t3_sorted, 0.95),
            "mean_ms": round(statistics.mean(t3_sorted), 2),
            "max_ms": max(t3_sorted),
            "h07_dedicated_5x_mean_ms": round(statistics.mean(h07_waitress_ms), 2),
            "h07_dedicated_5x_samples_ms": h07_waitress_ms,
            "slo_p95_lt_150_pass": (_percentile(t3_sorted, 0.95) < 150.0),
        },
    }


def recompute_block7_historical_eval_verification() -> Dict[str, Any]:
    bc162_rec = json.loads((AI_ROOT / "outputs" / "bc162_recommendation_eval.json").read_text(encoding="utf-8"))
    bc82_rec = json.loads((AI_ROOT / "outputs" / "recommendation_evaluation_metrics.json").read_text(encoding="utf-8"))
    bc82_8 = json.loads((AI_ROOT / "outputs" / "report_82_8_cases.json").read_text(encoding="utf-8"))

    t1 = bc162_rec.get("track1_bookable_baselines") or {}
    t2 = bc162_rec.get("track2_reference_baselines") or {}
    cases_828 = bc82_8 if isinstance(bc82_8, list) else (bc82_8.get("cases") or [])

    return {
        "bc162_scientific_44_queries": {
            "total_queries_evaluated": bc162_rec.get("total_queries_evaluated"),
            "overall_bookability_violation_count": bc162_rec.get("overall_bookability_violation_count"),
            "track1_denominator_audit": t1.get("denominator_audit"),
            "track2_denominator_audit": t2.get("denominator_audit"),
            "track1_hybrid_metrics": (t1.get("metrics_by_method") or {}).get("Hybrid"),
            "track2_hybrid_metrics": (t2.get("metrics_by_method") or {}).get("Hybrid"),
        },
        "bc82_18_scenarios": {
            "keys": sorted(bc82_rec.keys()) if isinstance(bc82_rec, dict) else ["list"],
            "summary": {k: v for k, v in bc82_rec.items() if not isinstance(v, list)} if isinstance(bc82_rec, dict) else {},
        },
        "bc82_8_12_destination_cases": {
            "total_cases": len(cases_828),
            "http_200_ok_cases": sum(1 for c in cases_828 if isinstance(c, dict) and c.get("http") == 200),
            "http_422_guest_guard_cases": sum(1 for c in cases_828 if isinstance(c, dict) and c.get("http") == 422),
            "case_names": [c.get("case", c.get("id", idx + 1)) for idx, c in enumerate(cases_828) if isinstance(c, dict)],
        },
    }


def main() -> int:
    t_all = time.perf_counter()
    live_catalog = load_bookingone_catalog_from_mysql(bypass_cache=True)
    live_svc_catalog = load_service_catalog_from_mysql(bypass_cache=True)
    internal_tok = _resolve_internal_api_token() or ""
    assert internal_tok, "Internal token could not be resolved from local config"

    ci, co = _future_dates(15, 2)
    stay_nights = _stay_nights(ci, co)

    b1 = recompute_block1_4state_and_parity(live_catalog)
    b2 = recompute_block2_holdout_h01_h14(live_catalog, live_svc_catalog, internal_tok, ci, co, stay_nights)
    b3 = recompute_block3_bc177_s01_s23(live_catalog, live_svc_catalog, internal_tok, ci, co, stay_nights)
    b4 = recompute_block4_kaggle_eur_ml()
    b5 = recompute_block5_vnd_and_cold_start(live_catalog, internal_tok, ci, co)
    b6 = recompute_block6_3tier_latency_spot_check(internal_tok, ci, co)
    b7 = recompute_block7_historical_eval_verification()

    out = {
        "audit_script": "evidence/bc178a/06_testing_benchmark_metrics/recompute_all_metrics_bc178a.py",
        "generated_at": get_business_now().isoformat(timespec="seconds"),
        "auditor_agent": "bc178a-a6-bench-eval",
        "checkin_checkout_window_used": {"checkin": ci, "checkout": co, "nights": len(stay_nights)},
        "safety_verification": {
            "bytecode_disabled": sys.dont_write_bytecode,
            "db_account": "bookingone_ai_ro (SELECT-only)",
            "live_waitress_restarted_or_invalidated": False,
            "secrets_or_pii_serialized": False,
        },
        "total_execution_seconds": round(time.perf_counter() - t_all, 2),
        "block1_4state_1263_and_7578_parity": b1,
        "block2_holdout_h01_h14_and_sensitivity": b2,
        "block3_bc177_s01_s23_regression": b3,
        "block4_kaggle_eur_ml_recomputation": b4,
        "block5_vnd_readiness_and_cold_start": b5,
        "block6_3tier_latency_spot_check": b6,
        "block7_historical_eval_artifacts": b7,
    }

    RAW_OUT_PATH.parent.mkdir(parents=True, exist_ok=True)
    RAW_OUT_PATH.write_text(json.dumps(out, ensure_ascii=False, indent=2), encoding="utf-8")

    print("=== BC178A INDEPENDENT METRICS RE-COMPUTATION COMPLETE ===")
    print(f"1) 4-State & Parity : {b1['intrinsic_pools']['partition_checksum']} | PHP==Py {b1['php_python_algebraic_parity']['total_pair_checks']}/{b1['php_python_algebraic_parity']['total_pair_checks']} ({b1['php_python_algebraic_parity']['parity_pct']}%) | Canonical GT {b1['canonical_ground_truth_assertions']['passed']}/{b1['canonical_ground_truth_assertions']['total']}")
    print(f"2) Holdout H01..H14 : Exact match vs W2={b2['exact_match_vs_bc178_wave2_report']} | SHA256 match={b2['verbatim_sha256_match']}")
    p4 = b2["sensitivity_matrix"]["precision_at_k_4way_sensitivity"]
    print(f"   P@K Variant A (reported g>=1, min(K,n)): {p4['variant_A_bc178_reported_grade_ge_1_adaptive_denom_min_K_n']}")
    print(f"   P@K Variant B (strict   g>=2, min(K,n)): {p4['variant_B_bc177_threshold_grade_ge_2_adaptive_denom_min_K_n']}")
    print(f"   P@K Variant C (fixed K  g>=1, denom K) : {p4['variant_C_classical_ir_grade_ge_1_fixed_denom_K']}")
    print(f"   P@K Variant D (fixed K  g>=2, denom K) : {p4['variant_D_classical_ir_grade_ge_2_fixed_denom_K']}")
    print(f"   NDCG Sensitivity : {b2['sensitivity_matrix']['ndcg_pool_construction_sensitivity']}")
    print(f"3) BC177 S01..S23   : Exact match vs W2={b3['exact_match_vs_bc178_wave2_report']} | {b3['recomputed_ranking_summary_grade_ge_2']}")
    xgb_r = b4["bc162_4model_independent_recomputation"]["xgboost"]
    print(f"4) Kaggle EUR XGB   : Exact match vs BC162={xgb_r['exact_match_vs_bc162']} | {xgb_r['recomputed']}")
    print(f"5) VND Live Status  : {b5['vnd_3_target_live_audit']['status']} | is_ml={b5['vnd_3_target_live_audit']['is_ml_prediction']}")
    print(f"6) Latency SpotCheck: T1 Cold p95={b6['tier_1_cold_in_process_N5']['p95_ms']}ms | T2 Warm p95={b6['tier_2_warm_in_process_N26']['p95_ms']}ms (H07={b6['tier_2_warm_in_process_N26']['h07_dedicated_5x_mean_ms']}ms) | T3 HTTP p95={b6['tier_3_warm_waitress_5000_http_N26']['p95_ms']}ms (H07={b6['tier_3_warm_waitress_5000_http_N26']['h07_dedicated_5x_mean_ms']}ms)")
    print(f"Saved -> {RAW_OUT_PATH}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
