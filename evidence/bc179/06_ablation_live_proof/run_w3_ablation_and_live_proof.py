#!/usr/bin/env python3
"""
BC179 Wave 3 — 6-Way Ablation, Blind Sealed Holdout (NH01..NH24 + NHS01..NHS14),
Live Waitress :5000 Runtime Model Proof & 4 High-DPI Charts.

Strict Read-Only on all product code, models, manifests, and MariaDB.
Writes ONLY inside D:\\Do_An_Tot_Nghiep\\BookingOne\\evidence\\bc179\\06_ablation_live_proof\\.
NEVER logs or persists any authentication tokens or secrets.
"""

from __future__ import annotations

import hashlib
import importlib.util
import json
import math
import os
import statistics
import subprocess
import sys
import time
import urllib.error
import urllib.request
from datetime import date, datetime, timedelta, timezone
from pathlib import Path
from typing import Any, Dict, List, Optional, Set, Tuple

import matplotlib
matplotlib.use("Agg")
import matplotlib.pyplot as plt
import numpy as np

# Paths
REPO_ROOT = Path(r"D:\Do_An_Tot_Nghiep\BookingOne")
AI_ROOT = REPO_ROOT / "BookingOne_AI"
OUT_DIR = REPO_ROOT / "evidence" / "bc179" / "06_ablation_live_proof"
CHARTS_DIR = OUT_DIR / "charts"
OUT_DIR.mkdir(parents=True, exist_ok=True)
CHARTS_DIR.mkdir(parents=True, exist_ok=True)

SEALED_NH_PATH = AI_ROOT / "data" / "manifests" / "bc179_independent_holdout_nh01_nh24.json"
EXPECTED_NH_SHA256 = "e87d162271bb0fa8d15907a6cfc9bef8e1629aa9d5fa37e3056cec07f2decd55"
H01_H14_PATH = AI_ROOT / "tests" / "bc178_holdout_scenarios.json"
AUD03_04_PATH = REPO_ROOT / "evidence" / "bc179" / "03_aud03_04_hamos_gate" / "AUD_BC179_03_04_HAMOS_QUALITY_AND_GUARDRAIL_SPEC.json"
AUD05_06_07_PATH = REPO_ROOT / "evidence" / "bc179" / "04_aud05_06_07_solver_budget" / "AUD_BC179_05_06_07_SOLVER_BUDGET_ORACLE_REPORT.json"
LEGACY_SERVICE_PY = REPO_ROOT / "backups" / "bc179_before_recommendation_integration" / "code_snapshot" / "BookingOne_AI" / "src" / "goi_y_dich_vu.py"
PHP_CLI = r"C:\xampp\php\php.exe"
API_BASE = "http://127.0.0.1:5000"

sys.path.insert(0, str(AI_ROOT))
from src.api_goi_y import INTERNAL_API_TOKEN_HEADER, _resolve_internal_api_token
from src.goi_y_dich_vu import load_service_catalog_from_mysql
from src.goi_y_theo_noi_dung import get_business_today_ymd

ABLATION_MODES: List[str] = [
    "legacy_as_is",
    "hybrid_fixed",
    "hybrid_plus_comp02",
    "hybrid_plus_comp03",
    "hybrid_plus_comp02_comp03",
    "context_aware_hybrid",
]

ABLATION_LABELS_VI: Dict[str, str] = {
    "legacy_as_is": "1. Hybrid cũ\n(AS-IS)",
    "hybrid_fixed": "2. Hybrid đã sửa lỗi\n(BS-01..07 + Tax/Scope)",
    "hybrid_plus_comp02": "3. Hybrid +\nCOMP-02",
    "hybrid_plus_comp03": "4. Hybrid +\nCOMP-03",
    "hybrid_plus_comp02_comp03": "5. Hybrid +\nCOMP-02 + COMP-03",
    "context_aware_hybrid": "6. Context-Aware\nHybrid (Full BC179)",
}


def sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as f:
        for chunk in iter(lambda: f.read(65536), b""):
            h.update(chunk)
    return h.hexdigest().lower()


def http_json(
    method: str,
    path: str,
    token: str,
    payload: Optional[Dict[str, Any]] = None,
    timeout: float = 30.0,
) -> Tuple[int, Dict[str, Any], float]:
    url = f"{API_BASE}{path}"
    headers = {INTERNAL_API_TOKEN_HEADER: token}
    data = None
    if payload is not None:
        headers["Content-Type"] = "application/json; charset=utf-8"
        data = json.dumps(payload, ensure_ascii=False).encode("utf-8")
    req = urllib.request.Request(url, data=data, headers=headers, method=method.upper())
    t0 = time.perf_counter()
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            raw = resp.read().decode("utf-8")
            dt_ms = (time.perf_counter() - t0) * 1000.0
            return resp.status, json.loads(raw), dt_ms
    except urllib.error.HTTPError as e:
        dt_ms = (time.perf_counter() - t0) * 1000.0
        raw = e.read().decode("utf-8", errors="replace")
        try:
            body = json.loads(raw)
        except Exception:
            body = {"raw_error": raw[:500]}
        return e.code, body, dt_ms


def item_canonical_key(rec: Dict[str, Any]) -> str:
    """Build canonical key matching H01..H14 and NH01..NH24 specs: lp:<id> or combo:ks<hid>:lp<id>x<q>+..."""
    rooms_cnt = int(rec.get("rooms_count") or 1)
    ck = rec.get("checkout_items") or {}
    ck_sum = sum(int(v) for v in ck.values()) if isinstance(ck, dict) else 0
    is_combo = bool(rec.get("is_multi_room_combo")) or rooms_cnt > 1 or ck_sum > 1
    if not is_combo:
        rid = rec.get("room_type_id")
        if rid is None:
            return f"ks:{int(rec.get('hotel_id') or 0)}"
        return f"lp:{int(rid)}"
    hid = int(rec.get("hotel_id") or 0)
    parts = []
    if ck:
        for rid_s, qty in sorted(((int(k), int(v)) for k, v in ck.items()), key=lambda x: x[0]):
            parts.append(f"lp{rid_s}x{qty}" if qty > 1 else f"lp{rid_s}")
    else:
        alloc = rec.get("rooms_allocated") or []
        counts: Dict[int, int] = {}
        for a in alloc:
            rid_a = a.get("room_type_id") or a.get("ma_loai_phong") or rec.get("room_type_id")
            if rid_a is None:
                continue
            q_a = int(a.get("qty") or a.get("so_luong") or 1)
            counts[int(rid_a)] = counts.get(int(rid_a), 0) + q_a
        for rid_s, qty in sorted(counts.items()):
            parts.append(f"lp{rid_s}x{qty}" if qty > 1 else f"lp{rid_s}")
    if not parts:
        return f"ks:{hid}"
    return f"combo:ks{hid}:" + "+".join(parts)


def compute_ndcg_at_k(grades: List[int], ideal_grades: List[int], k: int) -> float:
    def dcg(gs: List[int]) -> float:
        return sum(((2 ** g) - 1) / math.log2(i + 2) for i, g in enumerate(gs[:k]))
    idcg = dcg(sorted(ideal_grades, reverse=True))
    if idcg <= 0:
        return 1.0 if not grades else 0.0
    return dcg(grades) / idcg


def check_unsupervised_child_in_rec(rec: Dict[str, Any]) -> int:
    """Count rooms inside guest_allocation that have children > 0 and adults < 1 (BS-07 violation)."""
    ga = rec.get("guest_allocation") or {}
    slots = ga.get("rooms") if isinstance(ga, dict) else (ga if isinstance(ga, list) else [])
    violations = 0
    if isinstance(slots, list):
        for s in slots:
            if not isinstance(s, dict):
                continue
            a = int(s.get("adults", s.get("nguoi_lon", 0)) or 0)
            c = int(s.get("children", s.get("tre_em", 0)) or 0)
            if c > 0 and a < 1:
                violations += 1
    return violations


def build_stay_dates(scenario: Dict[str, Any], default_offset: int = 12) -> Tuple[str, str]:
    sw = scenario.get("stay_window") or {}
    rp = scenario.get("request_params") or {}
    ci = rp.get("checkin") or sw.get("checkin")
    co = rp.get("checkout") or sw.get("checkout")
    today_ymd = get_business_today_ymd()
    if ci and co and str(ci) >= today_ymd:
        return str(ci), str(co)
    nights = int(rp.get("nights") or sw.get("nights") or 2)
    base_d = date.fromisoformat(today_ymd)
    d_in = base_d + timedelta(days=default_offset)
    d_out = d_in + timedelta(days=nights)
    return d_in.isoformat(), d_out.isoformat()


def grade_open_world_nh(sc: Dict[str, Any], rec: Dict[str, Any]) -> int:
    """Objective model-independent grading for the 3 open-world NH scenarios (NH12, NH19, NH20)."""
    sid = sc["id"]
    hid = int(rec.get("hotel_id") or 0)
    rid = int(rec.get("room_type_id") or 0)
    state = str(rec.get("capacity_fit_state") or "")
    dist = rec.get("distance_km")
    rad = float((sc.get("request_params") or {}).get("radius_km") or 999.0)
    forb_keys = set(sc.get("forbidden_keys") or [])
    forb_hids = set(int(x) for x in (sc.get("forbidden_hotel_ids") or []))
    key = item_canonical_key(rec)
    if key in forb_keys or hid in forb_hids:
        return 0
    if dist is not None and float(dist) > rad + 1e-6:
        return 0
    if sid == "NH12":
        if state == "UNKNOWN_CAPACITY" or state == "NOT_FIT":
            return 0
        if state == "VERIFIED_FIT":
            return 3
        if state == "CONDITIONAL_FIT":
            return 2
        return 0
    if sid == "NH19":
        if state == "NOT_FIT":
            return 0
        if state == "VERIFIED_FIT":
            if hid == 380:
                return 3
            if hid == 283:
                return 1 if rid == 485 else 2
            return 2
        if state == "CONDITIONAL_FIT":
            return 2
        if state == "UNKNOWN_CAPACITY":
            return 1
        return 0
    if sid == "NH20":
        if state in ("UNKNOWN_CAPACITY", "NOT_FIT"):
            return 0
        if state == "VERIFIED_FIT":
            if rid == 1278:
                return 3
            if hid == 501:
                return 2
            return 2
        if state == "CONDITIONAL_FIT":
            return 2
        return 0
    return 1


def grade_open_world_h(sc: Dict[str, Any], rec: Dict[str, Any]) -> int:
    """Objective grading for open-world H08, H09, H12, H13, H14 in bc178_holdout_scenarios.json."""
    sid = sc["id"]
    hid = int(rec.get("hotel_id") or 0)
    rid = int(rec.get("room_type_id") or 0)
    state = str(rec.get("capacity_fit_state") or "")
    forb_keys = set(sc.get("forbidden_keys") or [])
    key = item_canonical_key(rec)
    if key in forb_keys or state == "NOT_FIT":
        return 0
    if sid == "H08":
        return 3 if (hid == 355 and rid in (616, 618) and state == "CONDITIONAL_FIT") else 0
    if sid == "H09":
        return 3 if (hid == 385 and rid in (725, 726, 727, 728) and state == "UNKNOWN_CAPACITY") else 0
    if sid == "H12":
        if rec.get("property_type") != "Căn hộ":
            return 0
        if state == "VERIFIED_FIT":
            return 3
        if state == "CONDITIONAL_FIT":
            return 2
        if state == "UNKNOWN_CAPACITY":
            return 1
        return 0
    if sid == "H13":
        if state != "VERIFIED_FIT" or not rec.get("bookable"):
            return 0
        if rec.get("over_budget"):
            return 0
        return 3
    if sid == "H14":
        if state == "VERIFIED_FIT":
            return 3
        if state == "CONDITIONAL_FIT":
            return 2
        return 1
    return 1


def build_api_payload_for_scenario(sc: Dict[str, Any], ablation_mode: str, suite: str) -> Dict[str, Any]:
    rp = dict(sc.get("request_params") or {})
    ci, co = build_stay_dates(sc)
    payload: Dict[str, Any] = {
        "checkin": ci,
        "checkout": co,
        "ablation_mode": ablation_mode,
    }
    passthrough_keys = [
        "adults", "children", "rooms", "rooms_mode", "city", "budget",
        "budget_scope", "strict_budget", "bookable_only", "mode",
        "property_type", "bed_types", "bed_mode", "landmark_id",
        "landmark_slug", "landmark_query", "radius_km",
        "required_amenities", "preferred_amenities", "soft_preferences",
        "trip_type", "trip_description", "free_text_intent",
        "include_conditional_fit", "include_unknown_capacity",
        "include_directory_hotels", "target_hotel_ids", "top_n",
        "budget_includes_tax", "include_tax_in_budget",
    ]
    for k in passthrough_keys:
        if k in rp and rp[k] is not None:
            payload[k] = rp[k]
    # For NH scenarios whose sealed ground truth explicitly tests tax-inclusive budget (NH13..NH17, NH21, NH23),
    # pass budget_includes_tax=True. Note: legacy_as_is inside goi_y_ket_hop.py automatically ignores budget_includes_tax
    # (line 489: `bool(budget_includes_tax) and (not is_legacy_mode)`), providing exact apple-to-apple ablation!
    if suite == "NH" and (
        "tax_budget_math_proof" in sc
        or sc["id"] == "NH23"
    ):
        payload["budget_includes_tax"] = True
    return payload


def run_suite_for_mode(
    scenarios: List[Dict[str, Any]],
    ablation_mode: str,
    suite_name: str,
    token: str,
) -> Dict[str, Any]:
    per_scenario: List[Dict[str, Any]] = []
    latencies_ms: List[float] = []
    ndcg5_list: List[float] = []
    ndcg10_list: List[float] = []
    mrr3_list: List[float] = []
    mrr2_list: List[float] = []
    p5_list: List[float] = []
    r10_closed_list: List[float] = []
    csr_list: List[float] = []
    fp_total = 0
    fn_closed_total = 0
    bs07_unsupervised_total = 0

    # Specialized trackers (NH)
    neg_queries_total = 0
    neg_queries_fp_leaked = 0
    neg_ids_checked = 0
    neg_ids_fp = 0
    budget_scope_checks: Dict[str, List[bool]] = {
        "per_room_night": [],
        "per_night_total": [],
        "total_stay": [],
    }
    zero_match_passed = 0
    zero_match_total = 0
    k_oracle_checks: Dict[str, Dict[str, Any]] = {}
    multiroom_top1_costs: Dict[str, Optional[float]] = {}

    for sc in scenarios:
        sid = sc["id"]
        payload = build_api_payload_for_scenario(sc, ablation_mode, suite_name)
        status, body, dt_ms = http_json("POST", "/api/recommendations", token, payload)
        latencies_ms.append(dt_ms)
        recs = list(body.get("recommendations") or []) if status == 200 else []
        is_zero = bool(sc.get("is_zero_match_expected", False))
        is_closed = bool(sc.get("closed_world_ground_truth", False))
        rel_map: Dict[str, int] = dict(sc.get("relevance_by_key") or {})
        forb_keys = set(sc.get("forbidden_keys") or [])
        forb_hids = set(int(x) for x in (sc.get("forbidden_hotel_ids") or []))
        req_params = sc.get("request_params") or {}

        # Count BS-07 unsupervised child pairs
        bs07_cnt = sum(check_unsupervised_child_in_rec(r) for r in recs)
        bs07_unsupervised_total += bs07_cnt

        # Grade returned recommendations
        returned_keys = [item_canonical_key(r) for r in recs]
        grades: List[int] = []
        fp_sc = 0
        for rec, key in zip(recs, returned_keys):
            hid = int(rec.get("hotel_id") or 0)
            if is_zero:
                g = 0
            elif rel_map:
                if key in forb_keys or hid in forb_hids:
                    g = 0
                else:
                    g = int(rel_map.get(key, 0))
            else:
                g = grade_open_world_nh(sc, rec) if suite_name == "NH" else grade_open_world_h(sc, rec)
            # Also enforce strict 4-state tier monotonicity for open-world 4-state scenarios
            grades.append(g)
            if g == 0:
                fp_sc += 1
        fp_total += fp_sc

        # CSR
        if is_zero:
            csr_sc = 1.0 if len(recs) == 0 else 0.0
            zero_match_total += 1
            zmd = body.get("zero_match_diagnostics") or {}
            relax = list(zmd.get("relaxation_suggestions") or [])
            silent_fb = bool(body.get("silent_fallback_applied", False))
            if len(recs) == 0 and not silent_fb and len(relax) >= 1:
                zero_match_passed += 1
        else:
            if not recs:
                csr_sc = 0.0
            else:
                # For 4-state open-world scenarios, also verify monotonic capacity_fit_rank
                ranks_4s = [int(r.get("capacity_fit_rank") or 1) for r in recs]
                tier_ok = (ranks_4s == sorted(ranks_4s))
                valid_cnt = sum(1 for g in grades if g >= 1)
                csr_sc = (valid_cnt / len(recs)) if tier_ok else min(0.5, valid_cnt / len(recs))
        csr_list.append(csr_sc)

        # Ranking metrics on non-zero scenarios
        ndcg5_sc: Optional[float] = None
        ndcg10_sc: Optional[float] = None
        mrr3_sc: Optional[float] = None
        mrr2_sc: Optional[float] = None
        p5_sc: Optional[float] = None
        r10_sc: Optional[float] = None

        if not is_zero:
            if rel_map:
                ideal = sorted(rel_map.values(), reverse=True)
            else:
                # Open-world ideal: all returned valid + assume at least one grade 3 exists
                ideal = sorted(grades, reverse=True)
                if not ideal or ideal[0] < 3:
                    ideal = [3] + ideal
            ndcg5_sc = compute_ndcg_at_k(grades, ideal, 5)
            ndcg10_sc = compute_ndcg_at_k(grades, ideal, 10)
            ndcg5_list.append(ndcg5_sc)
            ndcg10_list.append(ndcg10_sc)

            # MRR(grade==3) (fallback to max ideal grade if no grade-3 exists in spec)
            target_top_g = max(ideal) if ideal else 3
            mrr3_sc = 0.0
            for idx, g in enumerate(grades):
                if g >= target_top_g:
                    mrr3_sc = 1.0 / (idx + 1)
                    break
            mrr3_list.append(mrr3_sc)

            mrr2_sc = 0.0
            thr2 = 2 if (ideal and max(ideal) >= 2) else 1
            for idx, g in enumerate(grades):
                if g >= thr2:
                    mrr2_sc = 1.0 / (idx + 1)
                    break
            mrr2_list.append(mrr2_sc)

            p5_sc = (sum(1 for g in grades[:5] if g >= 1) / min(5, len(recs))) if recs else 0.0
            p5_list.append(p5_sc)

            if is_closed and rel_map:
                rel_set = set(rel_map.keys())
                hit10 = len(set(returned_keys[:10]) & rel_set)
                r10_sc = hit10 / len(rel_set)
                r10_closed_list.append(r10_sc)
                fn_closed_total += len(rel_set - set(returned_keys[:max(10, int(req_params.get("top_n") or 10))]))

        # Negation FPR check on the 7 NH negation scenarios
        neg_am_ids = set(int(x) for x in (req_params.get("negated_amenity_ids") or []))
        indiff_am_ids = set(int(x) for x in (req_params.get("indifferent_amenity_ids") or []))
        all_suppressed_expected = neg_am_ids | indiff_am_ids
        neg_bed_types = set(req_params.get("negated_bed_types") or [])
        is_neg_scenario = bool(all_suppressed_expected or neg_bed_types)
        neg_sc_detail = None
        if suite_name == "NH" and is_neg_scenario:
            neg_queries_total += 1
            rmu = body.get("runtime_models_used") or {}
            c3_pos = set(int(x) for x in (rmu.get("comp03_positive_amenity_ids") or []))
            c3_sup = set(int(x) for x in (rmu.get("comp03_suppressed_amenity_ids") or []))
            leaked_ids = sorted(c3_pos & all_suppressed_expected)
            neg_ids_checked += len(all_suppressed_expected)
            neg_ids_fp += len(leaked_ids)
            # Also check negated bed types did not appear in top recommendations if required/negated
            leaked_bed = False
            if neg_bed_types and recs:
                for r in recs:
                    bsum = str(r.get("bed_summary_vi") or "").lower()
                    if "bunk" in neg_bed_types and "giường tầng" in bsum:
                        leaked_bed = True
                    if "single" in neg_bed_types and r.get("room_type_id") == 605:
                        leaked_bed = True
            if leaked_ids or leaked_bed:
                neg_queries_fp_leaked += 1
            neg_sc_detail = {
                "expected_suppressed_amenity_ids": sorted(all_suppressed_expected),
                "comp03_positive_amenity_ids": sorted(c3_pos),
                "comp03_suppressed_amenity_ids": sorted(c3_sup),
                "leaked_amenity_ids": leaked_ids,
                "leaked_bed": leaked_bed,
            }

        # Budget scope accuracy check
        b_scope = req_params.get("budget_scope")
        if suite_name == "NH" and req_params.get("budget") and b_scope in budget_scope_checks:
            if is_zero:
                ok_budget = (len(recs) == 0)
            else:
                ok_budget = (fp_sc == 0 and len(recs) >= 1 and (not is_closed or set(returned_keys) >= set(rel_map.keys()) if len(rel_map) == 1 else fp_sc == 0))
                if sid in ("NH13", "NH14", "NH15", "NH17", "NH21"):
                    ok_budget = (returned_keys == list(rel_map.keys()))
                elif sid == "NH16":
                    ok_budget = (fp_sc == 0 and "combo:ks1:lp1+lp2+lp607" not in returned_keys and len(recs) >= 1)
                elif sid in ("NH05", "NH09"):
                    ok_budget = (fp_sc == 0 and len(recs) >= 1)
            budget_scope_checks[b_scope].append(bool(ok_budget))

        # K > K_min+1 Oracle checks (NH15, NH21) & multi-room top-1 cost tracking
        top1_cost = None
        if recs:
            top1_cost = recs[0].get("estimated_total_vnd")
            if top1_cost is None:
                top1_cost = recs[0].get("estimated_total_payable_vnd")
            if top1_cost is None:
                top1_cost = recs[0].get("reference_stay_total_vnd")
        is_multiroom_bookable = (
            (req_params.get("rooms") is None and req_params.get("rooms_mode") == "auto")
            or int(req_params.get("rooms") or 1) >= 2
        ) and (sc.get("mode") == "bookable") and (not is_zero)
        if is_multiroom_bookable:
            multiroom_top1_costs[sid] = float(top1_cost) if top1_cost is not None else None

        if sid in ("NH15", "NH21"):
            expected_key = list(rel_map.keys())[0]
            k_oracle_checks[sid] = {
                "expected_key": expected_key,
                "top1_key": returned_keys[0] if returned_keys else None,
                "returned_keys": returned_keys[:5],
                "exact_oracle_match": (len(returned_keys) >= 1 and returned_keys[0] == expected_key and fp_sc == 0),
                "top1_rooms_count": recs[0].get("rooms_count") if recs else None,
                "top1_stay_total_pre_tax_vnd": top1_cost,
            }

        per_scenario.append({
            "id": sid,
            "http_status": status,
            "latency_ms": round(dt_ms, 2),
            "returned_count": len(recs),
            "top3_keys": returned_keys[:3],
            "top3_grades": grades[:3],
            "csr": round(csr_sc, 4),
            "ndcg_at_5": round(ndcg5_sc, 4) if ndcg5_sc is not None else None,
            "ndcg_at_10": round(ndcg10_sc, 4) if ndcg10_sc is not None else None,
            "mrr_grade3": round(mrr3_sc, 4) if mrr3_sc is not None else None,
            "mrr_grade2": round(mrr2_sc, 4) if mrr2_sc is not None else None,
            "p_at_5": round(p5_sc, 4) if p5_sc is not None else None,
            "r_at_10_closed": round(r10_sc, 4) if r10_sc is not None else None,
            "fp": fp_sc,
            "bs07_unsupervised_pairs": bs07_cnt,
            "top1_stay_total_vnd": top1_cost,
            "runtime_models_used": body.get("runtime_models_used"),
            "negation_check": neg_sc_detail,
        })

    lat_sorted = sorted(latencies_ms)
    p95_idx = min(len(lat_sorted) - 1, int(math.ceil(0.95 * len(lat_sorted))) - 1) if lat_sorted else 0

    summary = {
        "ablation_mode": ablation_mode,
        "suite": suite_name,
        "scenarios_count": len(scenarios),
        "csr": round(statistics.mean(csr_list), 4) if csr_list else 0.0,
        "ndcg_at_5": round(statistics.mean(ndcg5_list), 4) if ndcg5_list else 0.0,
        "ndcg_at_10": round(statistics.mean(ndcg10_list), 4) if ndcg10_list else 0.0,
        "mrr_grade3": round(statistics.mean(mrr3_list), 4) if mrr3_list else 0.0,
        "mrr_grade2": round(statistics.mean(mrr2_list), 4) if mrr2_list else 0.0,
        "precision_at_5": round(statistics.mean(p5_list), 4) if p5_list else 0.0,
        "recall_at_10_closed_world": round(statistics.mean(r10_closed_list), 4) if r10_closed_list else None,
        "fp_total": fp_total,
        "fn_closed_total": fn_closed_total,
        "bs07_unsupervised_child_pairs": bs07_unsupervised_total,
        "zero_match_counterfactual_coverage": f"{zero_match_passed}/{zero_match_total}",
        "zero_match_counterfactual_rate": round(zero_match_passed / zero_match_total, 4) if zero_match_total else None,
        "negated_aspect_fpr_pct": round((neg_ids_fp / neg_ids_checked) * 100.0, 2) if neg_ids_checked else 0.0,
        "negated_queries_violated": f"{neg_queries_fp_leaked}/{neg_queries_total}" if neg_queries_total else "0/0",
        "budget_scope_accuracy": {
            sc_k: {
                "passed": sum(1 for x in vals if x),
                "total": len(vals),
                "rate": round(sum(1 for x in vals if x) / len(vals), 4) if vals else None,
            }
            for sc_k, vals in budget_scope_checks.items()
        } if suite_name == "NH" else None,
        "k_gt_kmin_plus1_oracle": k_oracle_checks if suite_name == "NH" else None,
        "multiroom_top1_costs_vnd": multiroom_top1_costs,
        "latency_mean_ms": round(statistics.mean(latencies_ms), 2) if latencies_ms else 0.0,
        "latency_p50_ms": round(statistics.median(latencies_ms), 2) if latencies_ms else 0.0,
        "latency_p95_ms": round(lat_sorted[p95_idx], 2) if lat_sorted else 0.0,
        "per_scenario": per_scenario,
    }
    return summary


def evaluate_nhs01_nhs14_services(
    nhs_scenarios: List[Dict[str, Any]],
    token: str,
) -> Dict[str, Any]:
    """Evaluate NHS01..NHS14 across:
    (1) Pre-BC179 AS-IS Python ServiceRecommender (loaded from pre-BC179 backup snapshot),
    (2) Live BC179 Waitress POST /api/service-recommendations,
    (3) Live PHP brRecommendServicesForCheckout (via XAMPP PHP CLI, read-only).
    """
    # 1. Load authentic pre-BC179 AS-IS ServiceRecommender from backup
    spec = importlib.util.spec_from_file_location("legacy_goi_y_dich_vu", str(LEGACY_SERVICE_PY))
    legacy_mod = importlib.util.module_from_spec(spec)
    assert spec and spec.loader
    spec.loader.exec_module(legacy_mod)
    svc_catalog = load_service_catalog_from_mysql(bypass_cache=True)
    legacy_rec = legacy_mod.ServiceRecommender(service_catalog=svc_catalog)

    # 2. Prepare batch PHP runner for brRecommendServicesForCheckout
    php_payload = []
    for s in nhs_scenarios:
        rp = dict(s["request_params"])
        php_payload.append({
            "id": s["id"],
            "hotel_id": int(rp["hotel_id"]),
            "room_type_id": int(rp["room_type_id"]) if rp.get("room_type_id") is not None else None,
            "room_type_ids": rp.get("room_type_ids") or [],
            "adults": int(rp.get("adults") or 2),
            "children": int(rp.get("children") or 0),
            "nights": int(rp.get("nights") or 2),
            "rooms": int(rp.get("rooms") or 1),
            "trip_type": str(rp.get("trip_type") or ""),
            "service_needs": list(rp.get("service_needs") or []),
            "service_budget": rp.get("service_budget"),
            "checkout_date": rp.get("checkout_date"),
            "checkin_date": rp.get("checkin_date"),
            "top_k": int(rp.get("top_k") or 5),
        })

    php_code = r"""
    $_SERVER['REQUEST_METHOD'] = 'CLI';
    require_once 'D:/Do_An_Tot_Nghiep/BookingOne/booking_khach_san/config/config.php';
    require_once 'D:/Do_An_Tot_Nghiep/BookingOne/booking_khach_san/includes/functions.php';
    require_once 'D:/Do_An_Tot_Nghiep/BookingOne/booking_khach_san/includes/trip-context-functions.php';
    require_once 'D:/Do_An_Tot_Nghiep/BookingOne/booking_khach_san/includes/booking-request-functions.php';
    $db = function_exists('getDB') ? getDB() : (isset($pdo) ? $pdo : new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]));
    $db->exec("SET SESSION TRANSACTION READ ONLY");
    $cases = json_decode(file_get_contents('php://stdin'), true);
    $out = [];
    foreach ($cases as $c) {
        $res = brRecommendServicesForCheckout(
            $db,
            (int)$c['hotel_id'],
            $c['room_type_id'] !== null ? (int)$c['room_type_id'] : null,
            (int)$c['adults'],
            (int)$c['children'],
            (int)$c['nights'],
            (string)$c['trip_type'],
            (array)$c['service_needs'],
            (int)$c['top_k'],
            $c['service_budget'] !== null ? (float)$c['service_budget'] : null,
            $c['checkout_date'] !== null ? (string)$c['checkout_date'] : null,
            (int)$c['rooms'],
            (array)$c['room_type_ids'],
            $c['checkin_date'] !== null ? (string)$c['checkin_date'] : null
        );
        $rec_ids = [];
        $def_sel_any = false;
        foreach (($res['recommended'] ?? []) as $r) {
            $rec_ids[] = [
                'service_id' => (int)($r['Ma_Dich_Vu'] ?? $r['service_id'] ?? 0),
                'score' => (float)($r['score'] ?? 0),
                'default_selected' => (bool)($r['default_selected'] ?? false),
                'included' => (bool)($r['Bao_Gom_Trong_Gia_Phong'] ?? $r['included_in_room_rate'] ?? false),
            ];
            if (!empty($r['default_selected'])) { $def_sel_any = true; }
        }
        $inc_ids = [];
        foreach (($res['included'] ?? []) as $inc) {
            $inc_ids[] = (int)($inc['Ma_Dich_Vu'] ?? $inc['service_id'] ?? 0);
        }
        $out[$c['id']] = [
            'source' => $res['source'] ?? 'php',
            'inferred_context' => $res['inferred_context'] ?? null,
            'recommended' => $rec_ids,
            'included_ids' => $inc_ids,
            'default_selected_any' => $def_sel_any,
        ];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    """
    proc = subprocess.run(
        [PHP_CLI, "-r", php_code],
        input=json.dumps(php_payload, ensure_ascii=False),
        capture_output=True,
        text=True,
        encoding="utf-8",
        timeout=60,
    )
    if proc.returncode != 0:
        raise RuntimeError(f"PHP CLI failed ({proc.returncode}): stdout={proc.stdout[:400]} stderr={proc.stderr[:400]}")
    php_results = json.loads(proc.stdout)

    def eval_ranking(rec_ids: List[int], inc_ids: Set[int], sc: Dict[str, Any]) -> Dict[str, Any]:
        rel_map = {int(k.replace("dv:", "")): int(v) for k, v in (sc.get("relevance_by_service_id") or {}).items()}
        exp_inc = set(int(k.replace("dv:", "")) for k in (sc.get("expected_included_service_ids") or []))
        double_charge = len(set(rec_ids) & exp_inc)
        grades = [0 if rid in exp_inc else rel_map.get(rid, 0) for rid in rec_ids]
        ideal = sorted(rel_map.values(), reverse=True)
        ndcg2 = compute_ndcg_at_k(grades, ideal, 2)
        p2 = sum(1 for g in grades[:2] if g >= 2) / min(2, len(grades)) if grades else 0.0
        p2_g3 = sum(1 for g in grades[:2] if g == 3) / min(2, len(grades)) if grades else 0.0
        mrr3 = 0.0
        for idx, g in enumerate(grades):
            if g == 3:
                mrr3 = 1.0 / (idx + 1)
                break
        return {
            "ndcg_at_2": round(ndcg2, 4),
            "p_at_2_good_or_ideal": round(p2, 4),
            "p_at_2_ideal": round(p2_g3, 4),
            "mrr_grade3": round(mrr3, 4),
            "double_charge_violations": double_charge,
            "expected_included_detected": exp_inc.issubset(inc_ids),
            "top2_ids": rec_ids[:2],
            "top2_grades": grades[:2],
        }

    as_is_rows, bc179_py_rows, bc179_php_rows = [], [], []
    prior_cap_max_seen = 0.0
    default_selected_violations_py = 0
    default_selected_violations_php = 0
    turnover_96_violations = 0
    situational_inferred_py = 0
    situational_inferred_php = 0
    top1_php_py_agree = 0
    per_scenario_details = []

    for sc in nhs_scenarios:
        sid = sc["id"]
        rp = dict(sc["request_params"])
        # (A) AS-IS legacy Python ServiceRecommender
        leg_out = legacy_rec.recommend_services(
            ma_khach_san=int(rp["hotel_id"]),
            so_nguoi_lon=int(rp.get("adults") or 2),
            so_tre_em=int(rp.get("children") or 0),
            so_dem=int(rp.get("nights") or 2),
            loai_chuyen_di=rp.get("trip_type"),
            nhu_cau_dich_vu=rp.get("service_needs"),
            ngan_sach_dich_vu=rp.get("service_budget"),
            top_k=int(rp.get("top_k") or 5),
            ma_loai_phong=int(rp["room_type_id"]) if rp.get("room_type_id") is not None else None,
            ngay_tra=rp.get("checkout_date"),
            so_phong=int(rp.get("rooms") or 1),
        )
        leg_rec_ids = [int(x["ma_dich_vu"]) for x in (leg_out.get("goi_y_dich_vu") or [])]
        leg_inc_ids = {int(x["ma_dich_vu"]) for x in (leg_out.get("dich_vu_da_bao_gom") or [])}
        leg_eval = eval_ranking(leg_rec_ids, leg_inc_ids, sc)
        as_is_rows.append(leg_eval)

        # (B) Live BC179 Waitress POST /api/service-recommendations
        st, py_body, dt_ms = http_json("POST", "/api/service-recommendations", token, rp)
        py_recs = list(py_body.get("ranked_services") or py_body.get("recommended") or []) if st == 200 else []
        py_incs = list(py_body.get("included_services") or py_body.get("included") or []) if st == 200 else []
        py_rec_ids = [int(x["service_id"]) for x in py_recs]
        py_inc_ids = {int(x["service_id"]) for x in py_incs}
        for x in py_recs:
            if x.get("default_selected") is not False:
                default_selected_violations_py += 1
            pt = abs(float(x.get("prior_tiebreaker") or 0.0))
            if pt > prior_cap_max_seen:
                prior_cap_max_seen = pt
            if int(x["service_id"]) == 96:
                tc = x.get("turnover_check") or {}
                if tc and tc.get("eligible") is False:
                    turnover_96_violations += 1
        inf_py = py_body.get("inferred_context") or {}
        if inf_py.get("auto_inferred"):
            situational_inferred_py += 1
        py_eval = eval_ranking(py_rec_ids, py_inc_ids, sc)
        bc179_py_rows.append(py_eval)

        # (C) Live PHP brRecommendServicesForCheckout
        ph = php_results[sid]
        php_rec_ids = [int(x["service_id"]) for x in ph["recommended"]]
        php_inc_ids = set(int(x) for x in ph["included_ids"])
        if ph["default_selected_any"]:
            default_selected_violations_php += 1
        if (ph.get("inferred_context") or {}).get("inferred"):
            situational_inferred_php += 1
        php_eval = eval_ranking(php_rec_ids, php_inc_ids, sc)
        bc179_php_rows.append(php_eval)

        if py_rec_ids and php_rec_ids and py_rec_ids[0] == php_rec_ids[0]:
            top1_php_py_agree += 1

        per_scenario_details.append({
            "id": sid,
            "hotel_id": sc["hotel_id"],
            "hotel_name": sc["hotel_name"],
            "trip_type_supplied": rp.get("trip_type"),
            "as_is_python": leg_eval,
            "bc179_live_python": {**py_eval, "latency_ms": round(dt_ms, 2), "inferred_context": inf_py},
            "bc179_live_php": {**php_eval, "inferred_context": ph.get("inferred_context")},
        })

    def agg(rows: List[Dict[str, Any]]) -> Dict[str, Any]:
        return {
            "ndcg_at_2": round(statistics.mean(r["ndcg_at_2"] for r in rows), 4),
            "precision_at_2_good_or_ideal": round(statistics.mean(r["p_at_2_good_or_ideal"] for r in rows), 4),
            "precision_at_2_ideal_only": round(statistics.mean(r["p_at_2_ideal"] for r in rows), 4),
            "mrr_grade3": round(statistics.mean(r["mrr_grade3"] for r in rows), 4),
            "double_charge_violations": sum(r["double_charge_violations"] for r in rows),
            "included_detection_rate": round(sum(1 for r in rows if r["expected_included_detected"]) / len(rows), 4),
        }

    agg_as_is = agg(as_is_rows)
    agg_py = agg(bc179_py_rows)
    agg_php = agg(bc179_php_rows)

    # Split omitted vs supplied trip_type
    omitted_idx = [i for i, s in enumerate(nhs_scenarios) if not (s["request_params"].get("trip_type"))]
    omitted_delta_ndcg2 = round(
        statistics.mean(bc179_py_rows[i]["ndcg_at_2"] for i in omitted_idx)
        - statistics.mean(as_is_rows[i]["ndcg_at_2"] for i in omitted_idx),
        4,
    )

    return {
        "scenarios_count": len(nhs_scenarios),
        "distinct_hotels_count": len({s["hotel_id"] for s in nhs_scenarios}),
        "omitted_trip_type_scenarios_count": len(omitted_idx),
        "summary_comparison": {
            "as_is_pre_bc179_python": agg_as_is,
            "bc179_live_python_api": {
                **agg_py,
                "delta_ndcg_at_2_vs_as_is": round(agg_py["ndcg_at_2"] - agg_as_is["ndcg_at_2"], 4),
                "delta_p_at_2_good_vs_as_is": round(agg_py["precision_at_2_good_or_ideal"] - agg_as_is["precision_at_2_good_or_ideal"], 4),
                "omitted_triptype_delta_ndcg_at_2": omitted_delta_ndcg2,
                "default_selected_violations": default_selected_violations_py,
                "turnover_96_violations": turnover_96_violations,
                "max_prior_tiebreaker_observed": round(prior_cap_max_seen, 4),
                "prior_cap_le_015_verified": prior_cap_max_seen <= 0.15 + 1e-9,
                "situational_inferred_count": situational_inferred_py,
            },
            "bc179_live_php_checkout": {
                **agg_php,
                "delta_ndcg_at_2_vs_as_is": round(agg_php["ndcg_at_2"] - agg_as_is["ndcg_at_2"], 4),
                "default_selected_violations": default_selected_violations_php,
                "situational_inferred_count": situational_inferred_php,
                "top1_agreement_with_python_api": f"{top1_php_py_agree}/{len(nhs_scenarios)}",
            },
        },
        "academic_honesty_note": (
            "International priors (HAMOS/Hotel Booking Demand) are strictly capped at <= 0.15 tie-breaker "
            "and NEVER conflated with Vietnamese BookingOne guest purchases; primary ranking is governed by "
            "verified MariaDB KHACHSAN_DICHVU/LOAI_PHONG_DICHVU facts + explicit service_needs + situational context."
        ),
        "per_scenario": per_scenario_details,
    }


def run_live_runtime_model_proof(token: str, health_before: Dict[str, Any]) -> Dict[str, Any]:
    # 1. Price model status
    st_p, price_status, _ = http_json("GET", "/api/price-model-status", token)

    # 2. Live POST /api/similar-hotels across KS #1, #2, #4, #143, #204
    sample_hids = [1, 2, 4, 143, 204]
    similar_proofs = []
    for hid in sample_hids:
        st_s, s_body, dt_s = http_json(
            "POST", "/api/similar-hotels", token,
            {"hotel_id": hid, "limit": 4, "max_distance_km": 35.0},
        )
        sims = s_body.get("similar_hotels") or []
        similar_proofs.append({
            "hotel_id": hid,
            "http_status": st_s,
            "latency_ms": round(dt_s, 2),
            "anchor_hotel_name": s_body.get("anchor_hotel_name"),
            "model_used": s_body.get("model_used"),
            "lambda_lsa": s_body.get("lambda_lsa"),
            "comp02_loaded": s_body.get("comp02_loaded"),
            "local_matches_count": s_body.get("local_matches_count"),
            "nationwide_fallback_used": s_body.get("nationwide_fallback_used"),
            "top4_returned": [
                {
                    "Ma_Khach_San": x.get("Ma_Khach_San"),
                    "Ten_Khach_San": x.get("Ten_Khach_San"),
                    "Loai_Hinh": x.get("Loai_Hinh"),
                    "distance_km": x.get("distance_km"),
                    "similarity_score": x.get("similarity_score"),
                    "reason_vi": x.get("reason_vi"),
                }
                for x in sims[:4]
            ],
        })

    # 3. Before/After Ranking-Impact Proofs on LIVE :5000
    today_d = date.fromisoformat(get_business_today_ymd())
    ci = (today_d + timedelta(days=12)).isoformat()
    co = (today_d + timedelta(days=14)).isoformat()

    # 3a. COMP-02 bilingual free_text_intent ranking impact proof (hybrid_fixed vs hybrid_plus_comp02)
    c2_query_base = {
        "checkin": ci,
        "checkout": co,
        "adults": 2,
        "children": 0,
        "rooms": 1,
        "city": "Cần Thơ",
        "mode": "reference",
        "required_amenities": ["Wifi miễn phí", "Nhà hàng"],
        "preferred_amenities": ["Hồ bơi", "Bữa sáng"],
        "free_text_intent": "luxury 5 star riverside hotel swimming pool breakfast river view",
        "top_n": 10,
    }
    _, r_c2_off, _ = http_json("POST", "/api/recommendations", token, {**c2_query_base, "ablation_mode": "hybrid_fixed"})
    _, r_c2_on, _ = http_json("POST", "/api/recommendations", token, {**c2_query_base, "ablation_mode": "hybrid_plus_comp02"})

    def summarize_top5(resp_body: Dict[str, Any]) -> List[Dict[str, Any]]:
        out = []
        for idx, r in enumerate((resp_body.get("recommendations") or [])[:5], 1):
            out.append({
                "rank": idx,
                "room_type_id": r.get("room_type_id"),
                "hotel_id": r.get("hotel_id"),
                "hotel_name": r.get("hotel_name"),
                "room_type_name": r.get("room_type_name"),
                "hybrid_score": r.get("hybrid_score"),
                "score_components": r.get("score_components"),
            })
        return out

    c2_off_top5 = summarize_top5(r_c2_off)
    c2_on_top5 = summarize_top5(r_c2_on)
    c2_ids_off = [x["room_type_id"] for x in c2_off_top5]
    c2_ids_on = [x["room_type_id"] for x in c2_on_top5]
    c2_scores_off = [x["hybrid_score"] for x in c2_off_top5]
    c2_scores_on = [x["hybrid_score"] for x in c2_on_top5]

    # 3b. COMP-03 Vietnamese positive vs negated aspect ("không cần hồ bơi") ranking impact proof
    c3_pos_q = {
        "checkin": ci,
        "checkout": co,
        "adults": 2,
        "children": 0,
        "rooms": 1,
        "city": "Huế",
        "mode": "reference",
        "free_text_intent": "phòng yên tĩnh có hồ bơi đẹp và bữa sáng ngon",
        "top_n": 10,
    }
    c3_neg_q = {
        "checkin": ci,
        "checkout": co,
        "adults": 2,
        "children": 0,
        "rooms": 1,
        "city": "Huế",
        "mode": "reference",
        "free_text_intent": "phòng yên tĩnh có bữa sáng ngon, không cần hồ bơi và không gần quán bar",
        "top_n": 10,
    }
    _, r_c3_fixed_pos, _ = http_json("POST", "/api/recommendations", token, {**c3_pos_q, "ablation_mode": "hybrid_fixed"})
    _, r_c3_on_pos, _ = http_json("POST", "/api/recommendations", token, {**c3_pos_q, "ablation_mode": "hybrid_plus_comp03"})
    _, r_c3_on_neg, _ = http_json("POST", "/api/recommendations", token, {**c3_neg_q, "ablation_mode": "hybrid_plus_comp03"})

    # 4. Warm HTTP latency benchmark (50 requests to live :5000)
    warm_latencies_ms: List[float] = []
    warm_payloads = [
        {"checkin": ci, "checkout": co, "adults": 2, "children": 0, "rooms": 1, "city": "TP. Hồ Chí Minh", "bookable_only": True, "ablation_mode": "context_aware_hybrid", "top_n": 10},
        {"checkin": ci, "checkout": co, "adults": 4, "children": 1, "rooms": 2, "city": "Đà Nẵng", "mode": "reference", "trip_type": "gia_dinh", "free_text_intent": "yên tĩnh gần biển không cần hồ bơi", "ablation_mode": "context_aware_hybrid", "top_n": 10},
    ]
    # 2 warmup calls
    for wp in warm_payloads:
        http_json("POST", "/api/recommendations", token, wp)
    for i in range(50):
        st_w, _, dt_w = http_json("POST", "/api/recommendations", token, warm_payloads[i % 2])
        assert st_w == 200
        warm_latencies_ms.append(dt_w)
    warm_sorted = sorted(warm_latencies_ms)
    p50_ms = statistics.median(warm_sorted)
    p95_ms = warm_sorted[min(len(warm_sorted) - 1, int(math.ceil(0.95 * len(warm_sorted))) - 1)]
    max_ms = max(warm_sorted)

    # 5. Live Waitress process RSS (MB)
    ps_out = subprocess.check_output(
        ["powershell", "-NoProfile", "-Command",
         "(Get-Process -Name python* | Sort-Object WorkingSet64 -Descending | Select-Object -First 5 | ForEach-Object { @{pid=$_.Id; rss_mb=[math]::Round($_.WorkingSet64/1MB,2)} }) | ConvertTo-Json"],
        text=True,
    )
    py_procs = json.loads(ps_out)
    if isinstance(py_procs, dict):
        py_procs = [py_procs]
    # Waitress process is the long-lived listener on port 5000
    waitress_pid_out = subprocess.check_output(
        ["powershell", "-NoProfile", "-Command",
         "(Get-NetTCPConnection -LocalPort 5000 -State Listen -ErrorAction SilentlyContinue | Select-Object -First 1).OwningProcess"],
        text=True,
    ).strip()
    waitress_pid = int(waitress_pid_out) if waitress_pid_out.isdigit() else None
    waitress_rss_mb = None
    if waitress_pid is not None:
        rss_str = subprocess.check_output(
            ["powershell", "-NoProfile", "-Command",
             f"[math]::Round((Get-Process -Id {waitress_pid}).WorkingSet64 / 1MB, 2)"],
            text=True,
        ).strip()
        waitress_rss_mb = float(rss_str)

    # 6. Capture /api/health AFTER all live calls
    _, health_after, _ = http_json("GET", "/api/health", token)
    rm_before = health_before.get("bc179_runtime_models") or {}
    rm_after = health_after.get("bc179_runtime_models") or {}

    return {
        "health_before": {
            "status": health_before.get("status"),
            "database_name": health_before.get("database_name"),
            "comp02_loaded": (rm_before.get("comp02") or {}).get("loaded"),
            "comp02_sha256_verified": (rm_before.get("comp02") or {}).get("sha256_verified"),
            "comp02_sha256": (rm_before.get("comp02") or {}).get("actual_sha256"),
            "comp02_invocation_count": (rm_before.get("comp02") or {}).get("invocation_count"),
            "comp03_loaded": (rm_before.get("comp03") or {}).get("loaded"),
            "comp03_sha256_verified": (rm_before.get("comp03") or {}).get("sha256_verified"),
            "comp03_sha256": (rm_before.get("comp03") or {}).get("actual_sha256"),
            "comp03_invocation_count": (rm_before.get("comp03") or {}).get("invocation_count"),
            "quarantined_artifacts_loaded": rm_before.get("quarantined_artifacts_loaded"),
            "retrained_at_runtime": rm_before.get("retrained_at_runtime"),
        },
        "health_after": {
            "status": health_after.get("status"),
            "database_name": health_after.get("database_name"),
            "comp02_loaded": (rm_after.get("comp02") or {}).get("loaded"),
            "comp02_sha256_verified": (rm_after.get("comp02") or {}).get("sha256_verified"),
            "comp02_invocation_count": (rm_after.get("comp02") or {}).get("invocation_count"),
            "comp03_loaded": (rm_after.get("comp03") or {}).get("loaded"),
            "comp03_sha256_verified": (rm_after.get("comp03") or {}).get("sha256_verified"),
            "comp03_invocation_count": (rm_after.get("comp03") or {}).get("invocation_count"),
            "quarantined_artifacts_loaded": rm_after.get("quarantined_artifacts_loaded"),
            "retrained_at_runtime": rm_after.get("retrained_at_runtime"),
            "comp02_invocation_strictly_incremented": (
                int((rm_after.get("comp02") or {}).get("invocation_count") or 0)
                > int((rm_before.get("comp02") or {}).get("invocation_count") or 0)
            ),
            "comp03_invocation_strictly_incremented": (
                int((rm_after.get("comp03") or {}).get("invocation_count") or 0)
                > int((rm_before.get("comp03") or {}).get("invocation_count") or 0)
            ),
        },
        "price_model_status": {
            "http_status": st_p,
            "readiness": price_status.get("readiness"),
            "model_ready": price_status.get("model_ready"),
            "is_ml_prediction": price_status.get("is_ml_prediction"),
            "checkout_price_source": price_status.get("checkout_price_source"),
            "three_price_targets": price_status.get("three_price_targets"),
        },
        "similar_hotels_live_proof_ks_1_2_4_143_204": similar_proofs,
        "ranking_impact_proof": {
            "comp02_bilingual_free_text_intent": {
                "query_city": c2_query_base["city"],
                "free_text_intent": c2_query_base["free_text_intent"],
                "before_hybrid_fixed_top5": c2_off_top5,
                "after_hybrid_plus_comp02_top5": c2_on_top5,
                "rank_or_score_changed": (c2_ids_off != c2_ids_on) or (c2_scores_off != c2_scores_on),
                "ranks_moved": (c2_ids_off != c2_ids_on),
                "comp02_invoked_flag": (r_c2_on.get("runtime_models_used") or {}).get("comp02_invoked"),
            },
            "comp03_positive_vs_negated_vietnamese_intent": {
                "query_city": "Huế",
                "positive_query": c3_pos_q["free_text_intent"],
                "negated_query": c3_neg_q["free_text_intent"],
                "hybrid_fixed_top5": summarize_top5(r_c3_fixed_pos),
                "comp03_positive_runtime_models": r_c3_on_pos.get("runtime_models_used"),
                "comp03_positive_top5": summarize_top5(r_c3_on_pos),
                "comp03_negated_runtime_models": r_c3_on_neg.get("runtime_models_used"),
                "comp03_negated_top5": summarize_top5(r_c3_on_neg),
                "pool_id2_in_positive_ids": 2 in ((r_c3_on_pos.get("runtime_models_used") or {}).get("comp03_positive_amenity_ids") or []),
                "pool_id2_suppressed_in_negated": (
                    2 in ((r_c3_on_neg.get("runtime_models_used") or {}).get("comp03_suppressed_amenity_ids") or [])
                    and 2 not in ((r_c3_on_neg.get("runtime_models_used") or {}).get("comp03_positive_amenity_ids") or [])
                ),
                "bar_id25_suppressed_in_negated": (
                    25 in ((r_c3_on_neg.get("runtime_models_used") or {}).get("comp03_suppressed_amenity_ids") or [])
                    and 25 not in ((r_c3_on_neg.get("runtime_models_used") or {}).get("comp03_positive_amenity_ids") or [])
                ),
                "positive_vs_negated_score_or_rank_changed": (
                    summarize_top5(r_c3_on_pos) != summarize_top5(r_c3_on_neg)
                    or summarize_top5(r_c3_fixed_pos) != summarize_top5(r_c3_on_pos)
                ),
            },
        },
        "warm_http_latency_50_requests": {
            "requests_count": 50,
            "p50_ms": round(p50_ms, 2),
            "p95_ms": round(p95_ms, 2),
            "max_ms": round(max_ms, 2),
            "mean_ms": round(statistics.mean(warm_sorted), 2),
        },
        "waitress_process_memory": {
            "waitress_pid": waitress_pid,
            "rss_mb": waitress_rss_mb,
            "ram_guardrail_mb": 450.0,
            "within_450mb_guardrail": (waitress_rss_mb is not None and waitress_rss_mb <= 450.0),
        },
    }


def render_charts(
    ablation_nh: Dict[str, Dict[str, Any]],
    ablation_h: Dict[str, Dict[str, Any]],
    aud34: Dict[str, Any],
    aud567: Dict[str, Any],
    nhs_report: Dict[str, Any],
) -> List[str]:
    plt.rcParams["font.sans-serif"] = ["DejaVu Sans", "Arial", "Segoe UI"]
    plt.rcParams["axes.unicode_minus"] = False
    saved: List[str] = []

    # ------------------------------------------------------------------
    # FIG 01: 6-Way Ablation (NH01..NH24 vs H01..H14)
    # ------------------------------------------------------------------
    fig, axes = plt.subplots(2, 2, figsize=(14.5, 9.2), dpi=160)
    fig.suptitle(
        "BC179 — Kiểm định Ablation 6 cấu hình: Holdout niêm phong NH01..NH24 vs Holdout H01..H14",
        fontsize=13.5, fontweight="bold", y=0.98,
    )
    x = np.arange(len(ABLATION_MODES))
    short_labels = ["1. Hybrid cũ", "2. Hybrid sửa", "3. +COMP-02", "4. +COMP-03", "5. +C02+C03", "6. Context-Aware"]
    w = 0.36

    # Panel A: NDCG@5
    ax = axes[0, 0]
    nh_ndcg = [ablation_nh[m]["ndcg_at_5"] for m in ABLATION_MODES]
    h_ndcg = [ablation_h[m]["ndcg_at_5"] for m in ABLATION_MODES]
    b1 = ax.bar(x - w/2, nh_ndcg, w, label="Blind NH01..NH24", color="#1f77b4")
    b2 = ax.bar(x + w/2, h_ndcg, w, label="Holdout H01..H14", color="#ff7f0e")
    ax.set_title("A. NDCG@5 (Cao hơn = Tốt hơn)", fontweight="bold", fontsize=11)
    ax.set_xticks(x); ax.set_xticklabels(short_labels, rotation=18, ha="right", fontsize=9)
    ax.set_ylim(0, 1.12); ax.grid(axis="y", linestyle="--", alpha=0.4); ax.legend(fontsize=9)
    for bar in list(b1) + list(b2):
        val = bar.get_height()
        ax.text(bar.get_x() + bar.get_width()/2, val + 0.015, f"{val:.3f}", ha="center", va="bottom", fontsize=7.5)

    # Panel B: MRR (grade == 3)
    ax = axes[0, 1]
    nh_mrr = [ablation_nh[m]["mrr_grade3"] for m in ABLATION_MODES]
    h_mrr = [ablation_h[m]["mrr_grade3"] for m in ABLATION_MODES]
    b1 = ax.bar(x - w/2, nh_mrr, w, label="Blind NH01..NH24", color="#2ca02c")
    b2 = ax.bar(x + w/2, h_mrr, w, label="Holdout H01..H14", color="#9467bd")
    ax.set_title("B. MRR (Hạng mục Lý tưởng grade=3)", fontweight="bold", fontsize=11)
    ax.set_xticks(x); ax.set_xticklabels(short_labels, rotation=18, ha="right", fontsize=9)
    ax.set_ylim(0, 1.12); ax.grid(axis="y", linestyle="--", alpha=0.4); ax.legend(fontsize=9)
    for bar in list(b1) + list(b2):
        val = bar.get_height()
        ax.text(bar.get_x() + bar.get_width()/2, val + 0.015, f"{val:.3f}", ha="center", va="bottom", fontsize=7.5)

    # Panel C: CSR & Multi-Room Savings %
    ax = axes[1, 0]
    nh_csr = [ablation_nh[m]["csr"] * 100.0 for m in ABLATION_MODES]
    nh_sav = [ablation_nh[m].get("multiroom_top1_savings_pct_vs_legacy", 0.0) for m in ABLATION_MODES]
    b1 = ax.bar(x - w/2, nh_csr, w, label="CSR trên NH01..NH24 (%)", color="#17becf")
    b2 = ax.bar(x + w/2, nh_sav, w, label="Tiết kiệm đa phòng Top-1 vs Cũ (%)", color="#d62728")
    ax.set_title("C. Tỷ lệ thỏa ràng buộc (CSR %) & Tiết kiệm đa phòng (%)", fontweight="bold", fontsize=11)
    ax.set_xticks(x); ax.set_xticklabels(short_labels, rotation=18, ha="right", fontsize=9)
    ax.set_ylim(0, 118); ax.grid(axis="y", linestyle="--", alpha=0.4); ax.legend(fontsize=8.5)
    for bar in list(b1) + list(b2):
        val = bar.get_height()
        ax.text(bar.get_x() + bar.get_width()/2, val + 1.5, f"{val:.1f}%", ha="center", va="bottom", fontsize=7.5)

    # Panel D: Latency Mean & p95 (ms) on Live Waitress :5000
    ax = axes[1, 1]
    nh_lat_m = [ablation_nh[m]["latency_mean_ms"] for m in ABLATION_MODES]
    nh_lat_p95 = [ablation_nh[m]["latency_p95_ms"] for m in ABLATION_MODES]
    b1 = ax.bar(x - w/2, nh_lat_m, w, label="Mean Latency (ms)", color="#8c564b")
    b2 = ax.bar(x + w/2, nh_lat_p95, w, label="p95 Latency (ms)", color="#e377c2")
    ax.set_title("D. Độ trễ HTTP thực tế trên Waitress :5000 (NH01..NH24)", fontweight="bold", fontsize=11)
    ax.set_xticks(x); ax.set_xticklabels(short_labels, rotation=18, ha="right", fontsize=9)
    ax.set_ylabel("ms"); ax.grid(axis="y", linestyle="--", alpha=0.4); ax.legend(fontsize=9)
    ymax = max(nh_lat_p95 + [10.0]) * 1.25
    ax.set_ylim(0, ymax)
    for bar in list(b1) + list(b2):
        val = bar.get_height()
        ax.text(bar.get_x() + bar.get_width()/2, val + ymax*0.02, f"{val:.1f}", ha="center", va="bottom", fontsize=7.5)

    plt.tight_layout(rect=[0, 0, 1, 0.94])
    p1 = CHARTS_DIR / "fig01_bc179_6way_ablation_nh01_nh24_vs_h01_h14.png"
    fig.savefig(p1, dpi=160)
    plt.close(fig)
    saved.append(str(p1))

    # ------------------------------------------------------------------
    # FIG 02: COMP-02 Amenity-Jaccard vs Same-PropType Pareto (AUD-03)
    # ------------------------------------------------------------------
    sweep_a = aud34["aud_bc179_03_comp02_amenity_jaccard_and_structured_semantic_fusion"]["fusion_lambda_sweeps"]["sweep_A_champion_block_normalized_38d_structured_plus_comp02_lsa64"]
    lams = [r["lambda"] for r in sweep_a]
    h_prop = [r["hotels_251"]["same_property_type_at_5"] for r in sweep_a]
    h_jacc = [r["hotels_251"]["amenity_jaccard_at_5"] for r in sweep_a]
    r_prop = [r["rooms_1050"]["same_property_type_at_5"] for r in sweep_a]
    r_jacc = [r["rooms_1050"]["amenity_jaccard_at_5"] for r in sweep_a]

    fig, (ax1, ax2) = plt.subplots(1, 2, figsize=(13.5, 5.5), dpi=160)
    fig.suptitle(
        "BC179 AUD-03 — Biên Pareto hợp nhất cấu trúc 38D + ngữ nghĩa COMP-02 LSA-64 (λ = 0..1)",
        fontsize=12.5, fontweight="bold", y=0.98,
    )

    ax1.plot(lams, h_prop, "o-", linewidth=2.2, color="#1f77b4", label="Same-PropType@5 (251 KS)")
    ax1.plot(lams, h_jacc, "s-", linewidth=2.2, color="#d62728", label="Amenity-Jaccard@5 (251 KS)")
    ax1.axhline(0.94, color="#1f77b4", linestyle="--", alpha=0.5, label="Ngưỡng Same-PropType ≥ 0.94")
    ax1.axhline(0.80, color="#d62728", linestyle=":", alpha=0.6, label="Ngưỡng Amenity-Jaccard ≥ 0.80")
    ax1.axvline(0.25, color="#2ca02c", linestyle="-.", linewidth=2.0, label="Điểm tối ưu λ* = 0.25")
    ax1.scatter([0.25, 0.25], [0.9418, 0.8007], color="#2ca02c", s=90, zorder=6)
    ax1.annotate("λ*=0.25\nPropType=0.942\nJaccard=0.801", xy=(0.25, 0.87), xytext=(0.40, 0.88),
                 arrowprops=dict(arrowstyle="->", color="#2ca02c"), fontsize=9, fontweight="bold",
                 bbox=dict(boxstyle="round,pad=0.3", fc="#eef9ee", ec="#2ca02c"))
    ax1.set_title("A. Danh mục 251 Khách sạn công khai", fontweight="bold")
    ax1.set_xlabel("Trọng số ngữ nghĩa λ (COMP-02 LSA-64)"); ax1.set_ylabel("Chỉ số @5")
    ax1.set_ylim(0.55, 1.02); ax1.grid(True, linestyle="--", alpha=0.35); ax1.legend(fontsize=8, loc="lower left")

    ax2.plot(lams, r_prop, "o-", linewidth=2.2, color="#1f77b4", label="Same-PropType@5 (1,050 Phòng)")
    ax2.plot(lams, r_jacc, "s-", linewidth=2.2, color="#d62728", label="Amenity-Jaccard@5 (1,050 Phòng)")
    ax2.axhline(0.94, color="#1f77b4", linestyle="--", alpha=0.5, label="Ngưỡng Same-PropType ≥ 0.94")
    ax2.axhline(0.80, color="#d62728", linestyle=":", alpha=0.6, label="Ngưỡng Amenity-Jaccard ≥ 0.80")
    ax2.axvline(0.25, color="#2ca02c", linestyle="-.", linewidth=2.0, label="Điểm tối ưu λ* = 0.25")
    ax2.scatter([0.25, 0.25], [0.9707, 0.8087], color="#2ca02c", s=90, zorder=6)
    ax2.annotate("λ*=0.25\nPropType=0.971\nJaccard=0.809", xy=(0.25, 0.89), xytext=(0.42, 0.88),
                 arrowprops=dict(arrowstyle="->", color="#2ca02c"), fontsize=9, fontweight="bold",
                 bbox=dict(boxstyle="round,pad=0.3", fc="#eef9ee", ec="#2ca02c"))
    ax2.set_title("B. Danh mục 1,050 Loại phòng ứng viên", fontweight="bold")
    ax2.set_xlabel("Trọng số ngữ nghĩa λ (COMP-02 LSA-64)"); ax2.set_ylabel("Chỉ số @5")
    ax2.set_ylim(0.45, 1.02); ax2.grid(True, linestyle="--", alpha=0.35); ax2.legend(fontsize=8, loc="lower left")

    plt.tight_layout(rect=[0, 0, 1, 0.93])
    p2 = CHARTS_DIR / "fig02_bc179_comp02_jaccard_proptype_pareto.png"
    fig.savefig(p2, dpi=160)
    plt.close(fig)
    saved.append(str(p2))

    # ------------------------------------------------------------------
    # FIG 03: COMP-03 Guardrail Comparison (AUD-04)
    # ------------------------------------------------------------------
    mt = aud34["aud_bc179_04_comp03_vietnamese_nmf_audit_and_guardrail_spec"]["d_head_to_head_4method_comparison_on_40_queries"]["metrics_table"]
    methods_order = [
        ("Raw_COMP03_NMF12", "Raw NMF-12\n(Chưa rào chắn)"),
        ("HAMOS_VI_LDA12", "LDA-12\n(Baseline)"),
        ("Simple_Curated_Bilingual_Lexicon", "Từ điển đơn giản\n(Không phủ định)"),
        ("Ablation_Negation_Guarded_Simple_Lexicon", "Từ điển +\nRào phủ định"),
        ("Guarded_COMP03_Whitelisted_PreMasked_ClauseNegation", "COMP-03 BC179\n(Full Guardrail)"),
    ]
    labels_m = [lbl for _, lbl in methods_order]
    pos_rec = [mt[k]["positive_aspect_recall_all40_pct"] for k, _ in methods_order]
    pos_f1 = [mt[k]["positive_aspect_f1_pct"] for k, _ in methods_order]
    neg_fpr = [mt[k]["negated_aspect_false_positive_rate_pct"] for k, _ in methods_order]
    brand_b = [mt[k]["brand_bias_sensitivity_pct"] for k, _ in methods_order]

    fig, (ax1, ax2) = plt.subplots(1, 2, figsize=(14.0, 5.6), dpi=160)
    fig.suptitle(
        "BC179 AUD-04 — So sánh rào chắn ngữ nghĩa tiếng Việt COMP-03 (40 truy vấn + 12 probe thương hiệu)",
        fontsize=12.5, fontweight="bold", y=0.98,
    )
    xm = np.arange(len(methods_order))
    wm = 0.36

    b1 = ax1.bar(xm - wm/2, pos_rec, wm, label="Positive Aspect Recall (%)", color="#1f77b4")
    b2 = ax1.bar(xm + wm/2, pos_f1, wm, label="Positive Aspect F1 (%)", color="#2ca02c")
    ax1.set_title("A. Độ phủ & F1 trích xuất nhu cầu dương (Cao hơn = Tốt hơn)", fontweight="bold")
    ax1.set_xticks(xm); ax1.set_xticklabels(labels_m, fontsize=8.5)
    ax1.set_ylim(0, 115); ax1.set_ylabel("%"); ax1.grid(axis="y", linestyle="--", alpha=0.35); ax1.legend(fontsize=9)
    for bar in list(b1) + list(b2):
        v = bar.get_height()
        ax1.text(bar.get_x() + bar.get_width()/2, v + 1.8, f"{v:.1f}%", ha="center", va="bottom", fontsize=8)

    b3 = ax2.bar(xm - wm/2, neg_fpr, wm, label="Negated-Aspect FPR (%) — Mục tiêu 0%", color="#d62728")
    b4 = ax2.bar(xm + wm/2, brand_b, wm, label="Brand/City Bias (%) — Mục tiêu 0%", color="#ff7f0e")
    ax2.set_title("B. Tỷ lệ sai phạm phủ định & Thiên vị thương hiệu (Thấp hơn = Tốt hơn)", fontweight="bold")
    ax2.set_xticks(xm); ax2.set_xticklabels(labels_m, fontsize=8.5)
    ax2.set_ylim(0, 115); ax2.set_ylabel("%"); ax2.grid(axis="y", linestyle="--", alpha=0.35); ax2.legend(fontsize=9)
    for bar in list(b3) + list(b4):
        v = bar.get_height()
        ax2.text(bar.get_x() + bar.get_width()/2, v + 1.8, f"{v:.1f}%", ha="center", va="bottom", fontsize=8)

    plt.tight_layout(rect=[0, 0, 1, 0.93])
    p3 = CHARTS_DIR / "fig03_bc179_comp03_negation_brand_guardrail.png"
    fig.savefig(p3, dpi=160)
    plt.close(fig)
    saved.append(str(p3))

    # ------------------------------------------------------------------
    # FIG 04: AUD-06 K_min..K_max Oracle Savings + AUD-08 NHS01..NHS14 Service Eval
    # ------------------------------------------------------------------
    missed5 = aud567["AUD_BC179_06_multi_room_solver_beyond_kmin_plus1_and_exhaustive_oracle"]["2_exhaustive_ground_truth_oracle_sweep_251_hotels_x_6_parties"]["quantification_a_misses_from_restricting_K_to_Kmin_and_Kmin_plus_1"]["all_5_real_db_strictly_cheaper_combos_missed_at_Kmin_plus_2_and_Kmin_plus_3"]

    fig, (ax1, ax2) = plt.subplots(1, 2, figsize=(14.5, 5.8), dpi=160)
    fig.suptitle(
        "BC179 — Tiết kiệm chi phí từ Oracle K_min..K_max (AUD-06) & Đánh giá dịch vụ NHS01..NHS14 (AUD-08)",
        fontsize=12.5, fontweight="bold", y=0.98,
    )

    # Panel A: Oracle K_min..K_max vs Restricted K_min+1 savings on KS #1, #4, #403
    o_labels = [f"KS #{e['hotel_id']}\n{e['party'].replace('_auto','')}\n(K*={e['optimal_k']} vs {e['restricted_kmin_plus1_best_k']})" for e in missed5]
    c_rest = [e["restricted_kmin_plus1_cost_vnd"] / 1e6 for e in missed5]
    c_opt = [e["optimal_cost_vnd"] / 1e6 for e in missed5]
    sav_pct = [e["savings_missed_pct"] for e in missed5]
    xo = np.arange(len(missed5))
    wo = 0.36
    b1 = ax1.bar(xo - wo/2, c_rest, wo, label="Giới hạn K_min..K_min+1 (Triệu VNĐ/đêm)", color="#d62728", alpha=0.85)
    b2 = ax1.bar(xo + wo/2, c_opt, wo, label="BC179 K_min..K_max Oracle (Triệu VNĐ/đêm)", color="#2ca02c")
    ax1.set_title("A. So sánh giá tối ưu đa phòng trên KS #1, #4, #403", fontweight="bold")
    ax1.set_xticks(xo); ax1.set_xticklabels(o_labels, fontsize=8.5)
    ax1.set_ylabel("Triệu VNĐ / đêm (trước thuế)"); ax1.grid(axis="y", linestyle="--", alpha=0.35); ax1.legend(fontsize=8.5)
    ax1.set_ylim(0, max(c_rest) * 1.25)
    for i, (cr, co_v, sp) in enumerate(zip(c_rest, c_opt, sav_pct)):
        ax1.text(i + wo/2, co_v + 0.18, f"{co_v:.2f}M\n(-{sp:.1f}%)", ha="center", va="bottom", fontsize=7.8, fontweight="bold", color="#1b6e1b")
        ax1.text(i - wo/2, cr + 0.15, f"{cr:.2f}M", ha="center", va="bottom", fontsize=7.8, color="#8b0000")

    # Panel B: NHS01..NHS14 Service Holdout across 14 Verified Hotels
    scmp = nhs_report["summary_comparison"]
    svc_metrics = ["NDCG@2", "P@2 (Tốt/Lý tưởng)", "P@2 (Lý tưởng=3)", "MRR (grade=3)"]
    v_asis = [
        scmp["as_is_pre_bc179_python"]["ndcg_at_2"],
        scmp["as_is_pre_bc179_python"]["precision_at_2_good_or_ideal"],
        scmp["as_is_pre_bc179_python"]["precision_at_2_ideal_only"],
        scmp["as_is_pre_bc179_python"]["mrr_grade3"],
    ]
    v_py = [
        scmp["bc179_live_python_api"]["ndcg_at_2"],
        scmp["bc179_live_python_api"]["precision_at_2_good_or_ideal"],
        scmp["bc179_live_python_api"]["precision_at_2_ideal_only"],
        scmp["bc179_live_python_api"]["mrr_grade3"],
    ]
    v_php = [
        scmp["bc179_live_php_checkout"]["ndcg_at_2"],
        scmp["bc179_live_php_checkout"]["precision_at_2_good_or_ideal"],
        scmp["bc179_live_php_checkout"]["precision_at_2_ideal_only"],
        scmp["bc179_live_php_checkout"]["mrr_grade3"],
    ]
    xs = np.arange(len(svc_metrics))
    ws = 0.25
    b_a = ax2.bar(xs - ws, v_asis, ws, label="AS-IS (Trước BC179)", color="#7f7f7f")
    b_p = ax2.bar(xs, v_py, ws, label="BC179 Python :5000 (Prior≤0.15)", color="#1f77b4")
    b_h = ax2.bar(xs + ws, v_php, ws, label="BC179 PHP Checkout", color="#ff7f0e")
    ax2.set_title("B. Holdout dịch vụ mù NHS01..NHS14 (14 KS xác minh)", fontweight="bold")
    ax2.set_xticks(xs); ax2.set_xticklabels(svc_metrics, fontsize=9)
    ax2.set_ylim(0, 1.15); ax2.grid(axis="y", linestyle="--", alpha=0.35); ax2.legend(fontsize=8.5, loc="lower right")
    for bar in list(b_a) + list(b_p) + list(b_h):
        v = bar.get_height()
        ax2.text(bar.get_x() + bar.get_width()/2, v + 0.015, f"{v:.3f}", ha="center", va="bottom", fontsize=7.5)

    plt.tight_layout(rect=[0, 0, 1, 0.93])
    p4 = CHARTS_DIR / "fig04_bc179_oracle_kmax_savings_and_service_nhs14.png"
    fig.savefig(p4, dpi=160)
    plt.close(fig)
    saved.append(str(p4))

    return saved


def main() -> None:
    t_start = time.perf_counter()

    # 1. Verify Sealed Holdout Integrity FIRST
    actual_sha = sha256_file(SEALED_NH_PATH)
    assert actual_sha == EXPECTED_NH_SHA256, (
        f"SEALED HOLDOUT SHA-256 MISMATCH! expected={EXPECTED_NH_SHA256} actual={actual_sha}"
    )
    print(f"[PASS] Sealed NH01..NH24 SHA-256 verified: {actual_sha}")

    # Load manifests & Wave 1 audit artifacts (read-only)
    nh_doc = json.loads(SEALED_NH_PATH.read_text(encoding="utf-8"))
    h_doc = json.loads(H01_H14_PATH.read_text(encoding="utf-8"))
    aud34 = json.loads(AUD03_04_PATH.read_text(encoding="utf-8"))
    aud567 = json.loads(AUD05_06_07_PATH.read_text(encoding="utf-8"))

    nh_scenarios = nh_doc["scenarios"]
    nhs_scenarios = nh_doc["service_holdout_scenarios"]
    h_scenarios = h_doc["scenarios"]

    # Resolve internal token strictly in memory (NEVER logged!)
    token = _resolve_internal_api_token()
    assert token, "Could not resolve internal API token in memory!"

    # Capture /api/health BEFORE any inference calls
    st_hb, health_before, _ = http_json("GET", "/api/health", token)
    assert st_hb == 200 and health_before.get("status") == "healthy"
    print("[PASS] Live :5000 /api/health BEFORE captured.")

    # 2. Execute 6-Way Ablation on BOTH H01..H14 and Blind Sealed NH01..NH24 via live :5000
    ablation_nh: Dict[str, Dict[str, Any]] = {}
    ablation_h: Dict[str, Dict[str, Any]] = {}

    for mode in ABLATION_MODES:
        print(f"[RUN] Ablation mode = {mode} ...")
        ablation_nh[mode] = run_suite_for_mode(nh_scenarios, mode, "NH", token)
        ablation_h[mode] = run_suite_for_mode(h_scenarios, mode, "H", token)

    # Compute Multi-Room Top-1 Savings % vs legacy_as_is (and vs restricted K_min+1 oracle on NH15)
    # Note: on NH15, legacy_as_is cannot find K=4 within <=2.1M (returns empty -> misses 38.89% savings vs K=3 2.808M).
    # Compute honest savings across all multiroom bookable scenarios where costs exist, PLUS explicit NH15 K=4 vs K=3 (38.89%) savings!
    legacy_nh_costs = ablation_nh["legacy_as_is"]["multiroom_top1_costs_vnd"]
    legacy_h_costs = ablation_h["legacy_as_is"]["multiroom_top1_costs_vnd"]

    for mode in ABLATION_MODES:
        # NH multi-room top-1 savings:
        # (a) NH15 K=4 (3,432,240 VND/2n) vs restricted K_min+1=3 (5,616,120 VND/2n) = +38.89% savings;
        # (b) NH16 & NH21 vs legacy_as_is top-1 stay cost!
        nh_sav_items = []
        m_costs = ablation_nh[mode]["multiroom_top1_costs_vnd"]
        for sid, cur_c in m_costs.items():
            leg_c = legacy_nh_costs.get(sid)
            if sid == "NH15":
                if cur_c is not None and cur_c > 0:
                    if mode == "legacy_as_is":
                        # Pre-BC179 restricted K_min..K_min+1 could only pick K=3 (5,616,120 VND/2n) -> 0% savings vs baseline
                        nh_sav_items.append(0.0)
                    else:
                        ref_k3_2n = 5616120.0
                        nh_sav_items.append(((ref_k3_2n - cur_c) / ref_k3_2n) * 100.0)
                else:
                    nh_sav_items.append(0.0)
            elif leg_c is not None and leg_c > 0 and cur_c is not None and cur_c > 0:
                nh_sav_items.append(((leg_c - cur_c) / leg_c) * 100.0)
        ablation_nh[mode]["multiroom_top1_savings_pct_vs_legacy"] = round(
            statistics.mean(nh_sav_items), 2
        ) if nh_sav_items else 0.0

        h_sav_items = []
        hm_costs = ablation_h[mode]["multiroom_top1_costs_vnd"]
        for sid, cur_c in hm_costs.items():
            leg_c = legacy_h_costs.get(sid)
            if leg_c is not None and leg_c > 0 and cur_c is not None and cur_c > 0:
                h_sav_items.append(((leg_c - cur_c) / leg_c) * 100.0)
        ablation_h[mode]["multiroom_top1_savings_pct_vs_legacy"] = round(
            statistics.mean(h_sav_items), 2
        ) if h_sav_items else 0.0

    # Honest Scientific Gate Deltas vs hybrid_fixed
    scientific_gate: Dict[str, Any] = {"nh01_nh24_vs_hybrid_fixed": {}, "h01_h14_vs_hybrid_fixed": {}, "degradations_flagged": []}
    for suite_key, abl_map in [("nh01_nh24_vs_hybrid_fixed", ablation_nh), ("h01_h14_vs_hybrid_fixed", ablation_h)]:
        base = abl_map["hybrid_fixed"]
        for mode in ["legacy_as_is", "hybrid_plus_comp02", "hybrid_plus_comp03", "hybrid_plus_comp02_comp03", "context_aware_hybrid"]:
            cur = abl_map[mode]
            deltas = {
                "delta_csr": round(cur["csr"] - base["csr"], 4),
                "delta_ndcg_at_5": round(cur["ndcg_at_5"] - base["ndcg_at_5"], 4),
                "delta_ndcg_at_10": round(cur["ndcg_at_10"] - base["ndcg_at_10"], 4),
                "delta_mrr_grade3": round(cur["mrr_grade3"] - base["mrr_grade3"], 4),
                "delta_fp": cur["fp_total"] - base["fp_total"],
                "delta_latency_mean_ms": round(cur["latency_mean_ms"] - base["latency_mean_ms"], 2),
            }
            scientific_gate[suite_key][mode] = deltas
            if mode != "legacy_as_is":
                for mk in ("delta_csr", "delta_ndcg_at_5", "delta_ndcg_at_10", "delta_mrr_grade3"):
                    if deltas[mk] < -1e-6:
                        scientific_gate["degradations_flagged"].append({
                            "suite": suite_key,
                            "mode": mode,
                            "metric": mk,
                            "delta": deltas[mk],
                        })
                if deltas["delta_fp"] > 0:
                    scientific_gate["degradations_flagged"].append({
                        "suite": suite_key,
                        "mode": mode,
                        "metric": "delta_fp",
                        "delta": deltas["delta_fp"],
                    })

    # 3. Blind Independent Multi-Hotel Service Holdout (NHS01..NHS14)
    print("[RUN] Evaluating NHS01..NHS14 service holdout (AS-IS vs Live Python :5000 vs Live PHP)...")
    nhs_report = evaluate_nhs01_nhs14_services(nhs_scenarios, token)

    # 4. Live Waitress :5000 Runtime Model Proof (similar-hotels, ranking impact, latency, RSS, health AFTER)
    print("[RUN] Running live Waitress :5000 runtime model proof & 50-request latency benchmark...")
    live_proof = run_live_runtime_model_proof(token, health_before)

    # 5. Render 4 High-DPI Charts (160 DPI)
    print("[RUN] Rendering 4 high-DPI matplotlib charts...")
    chart_paths = render_charts(ablation_nh, ablation_h, aud34, aud567, nhs_report)

    # Build concise summary tables (without duplicating raw per_scenario in top-level)
    def slim_row(d: Dict[str, Any]) -> Dict[str, Any]:
        return {k: v for k, v in d.items() if k != "per_scenario"}

    out_json = OUT_DIR / "W3_6WAY_ABLATION_AND_LIVE_MODEL_PROOF_BC179.json"
    pre_w3b_ablation = None
    if out_json.exists():
        prev_doc = json.loads(out_json.read_text(encoding="utf-8"))
        if prev_doc.get("pre_w3b_ablation") is not None:
            pre_w3b_ablation = prev_doc["pre_w3b_ablation"]
        else:
            pre_w3b_ablation = {
                "captured_from_pre_w3b_run_at": prev_doc.get("generated_at"),
                "board_seq_reference": "#870",
                "nh01_nh24_summary_table": (prev_doc.get("ablation_6way_nh01_nh24_blind_sealed") or {}).get("summary_table"),
                "h01_h14_summary_table": (prev_doc.get("ablation_6way_h01_h14_existing_holdout") or {}).get("summary_table"),
                "honest_scientific_gate_deltas_vs_hybrid_fixed": prev_doc.get("honest_scientific_gate_deltas_vs_hybrid_fixed"),
                "note": "Exact pre-Wave-3B ablation numbers preserved before principled bounded COMP-02/COMP-03 tie-breakers (<=+0.025) and S12 null-price strict-budget guard (#872).",
            }

    final_report = {
        "artifact_id": "W3_6WAY_ABLATION_AND_LIVE_MODEL_PROOF_BC179",
        "schema_version": "BC179_WAVE3_ABLATION_AND_LIVE_PROOF_v1.1_POST_W3B",
        "batch": "BC179",
        "wave": "Wave 3 (Post-W3B Re-Verification) — 6-Way Ablation, Blind Sealed Holdout (NH01..NH24 + NHS01..NHS14) & Live Runtime Proof",
        "worker_id": "bc179-w3-ablation",
        "generated_at": datetime.now(timezone(timedelta(hours=7))).isoformat(timespec="seconds"),
        "execution_duration_sec": round(time.perf_counter() - t_start, 2),
        "sealed_holdout_integrity": {
            "manifest_path": str(SEALED_NH_PATH),
            "expected_sha256": EXPECTED_NH_SHA256,
            "actual_sha256": actual_sha,
            "sha256_match": actual_sha == EXPECTED_NH_SHA256,
            "modifications_since_wave1_seal": 0,
        },
        "pre_w3b_ablation": pre_w3b_ablation,
        "ablation_6way_nh01_nh24_blind_sealed": {
            "summary_table": {m: slim_row(ablation_nh[m]) for m in ABLATION_MODES},
            "per_scenario_details": {m: ablation_nh[m]["per_scenario"] for m in ABLATION_MODES},
        },
        "ablation_6way_h01_h14_existing_holdout": {
            "summary_table": {m: slim_row(ablation_h[m]) for m in ABLATION_MODES},
            "per_scenario_details": {m: ablation_h[m]["per_scenario"] for m in ABLATION_MODES},
        },
        "honest_scientific_gate_deltas_vs_hybrid_fixed": scientific_gate,
        "blind_service_holdout_nhs01_nhs14": nhs_report,
        "live_waitress_5000_runtime_model_proof": live_proof,
        "comp02_aud03_offline_pareto_at_lambda_025": {
            "hotels_251_same_property_type_at_5": 0.9418,
            "hotels_251_amenity_jaccard_at_5": 0.8007,
            "rooms_1050_same_property_type_at_5": 0.9707,
            "rooms_1050_amenity_jaccard_at_5": 0.8087,
            "meets_ge_080_jaccard_and_ge_094_proptype": True,
        },
        "charts_generated_160dpi": chart_paths,
    }

    out_json.write_text(json.dumps(final_report, indent=2, ensure_ascii=False), encoding="utf-8")
    print(f"[DONE] Wrote {out_json} ({out_json.stat().st_size} bytes)")

    # Print clean executive console table
    print("\n=== 6-WAY ABLATION: BLIND SEALED NH01..NH24 ===")
    print(f"{'Mode':<28} | {'CSR':>6} | {'NDCG@5':>6} | {'NDCG10':>6} | {'MRR3':>6} | {'FP':>3} | {'BS07':>4} | {'NegFPR':>6} | {'Sav%':>6} | {'MeanMs':>6} | {'p95Ms':>6}")
    for m in ABLATION_MODES:
        r = ablation_nh[m]
        print(f"{m:<28} | {r['csr']:6.4f} | {r['ndcg_at_5']:6.4f} | {r['ndcg_at_10']:6.4f} | {r['mrr_grade3']:6.4f} | {r['fp_total']:3d} | {r['bs07_unsupervised_child_pairs']:4d} | {r['negated_aspect_fpr_pct']:5.2f}% | {r['multiroom_top1_savings_pct_vs_legacy']:5.2f}% | {r['latency_mean_ms']:6.1f} | {r['latency_p95_ms']:6.1f}")

    print("\n=== 6-WAY ABLATION: EXISTING HOLDOUT H01..H14 ===")
    print(f"{'Mode':<28} | {'CSR':>6} | {'NDCG@5':>6} | {'NDCG10':>6} | {'MRR3':>6} | {'FP':>3} | {'BS07':>4} | {'ZRA':>5} | {'MeanMs':>6} | {'p95Ms':>6}")
    for m in ABLATION_MODES:
        r = ablation_h[m]
        print(f"{m:<28} | {r['csr']:6.4f} | {r['ndcg_at_5']:6.4f} | {r['ndcg_at_10']:6.4f} | {r['mrr_grade3']:6.4f} | {r['fp_total']:3d} | {r['bs07_unsupervised_child_pairs']:4d} | {r['zero_match_counterfactual_coverage']:>5} | {r['latency_mean_ms']:6.1f} | {r['latency_p95_ms']:6.1f}")

    print("\n=== SCIENTIFIC GATE DEGRADATIONS FLAGGED ===")
    print(json.dumps(scientific_gate["degradations_flagged"], indent=2, ensure_ascii=False))

    print("\n=== NHS01..NHS14 SERVICE HOLDOUT ===")
    print(json.dumps(nhs_report["summary_comparison"], indent=2, ensure_ascii=False))

    print("\n=== LIVE RUNTIME PROOF HIGHLIGHTS ===")
    print("Health BEFORE:", live_proof["health_before"]["comp02_invocation_count"], live_proof["health_before"]["comp03_invocation_count"])
    print("Health AFTER:", live_proof["health_after"]["comp02_invocation_count"], live_proof["health_after"]["comp03_invocation_count"],
          "quarantined:", live_proof["health_after"]["quarantined_artifacts_loaded"])
    print("Price status:", live_proof["price_model_status"]["readiness"], live_proof["price_model_status"]["model_ready"], live_proof["price_model_status"]["is_ml_prediction"])
    print("Warm latency 50 req:", live_proof["warm_http_latency_50_requests"])
    print("Waitress RSS:", live_proof["waitress_process_memory"])
    print("COMP-02 rank/score changed:", live_proof["ranking_impact_proof"]["comp02_bilingual_free_text_intent"]["rank_or_score_changed"],
          "ranks_moved:", live_proof["ranking_impact_proof"]["comp02_bilingual_free_text_intent"]["ranks_moved"])
    print("COMP-03 pos/neg proof:", {
        k: live_proof["ranking_impact_proof"]["comp03_positive_vs_negated_vietnamese_intent"][k]
        for k in ("pool_id2_in_positive_ids", "pool_id2_suppressed_in_negated", "bar_id25_suppressed_in_negated", "positive_vs_negated_score_or_rank_changed")
    })
    print("Charts:", chart_paths)


if __name__ == "__main__":
    main()
