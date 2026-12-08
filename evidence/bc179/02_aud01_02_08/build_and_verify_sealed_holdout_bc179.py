"""
BC179 Wave 1 (`AUD-BC179-02` & `AUD-BC179-08`) — Model-Independent Sealed Holdout Builder & Mathematical Verifier.

STRICT BLINDNESS & READ-ONLY GUARANTEES:
1. Connects to MariaDB STRICTLY as `bookingone_ai_ro@localhost` with `SET SESSION TRANSACTION READ ONLY`.
2. Imports ZERO recommender, ranking, or ML packages (`xgboost`, `sklearn`, `joblib`, `goi_y_ket_hop`,
   `bo_giai_to_hop_phong`, `goi_y_dich_vu`, `src.bc178b.*` are NEVER imported — programmatically asserted via `sys.modules`!).
3. Constructs:
   - `NH01..NH24`: 24 brand-new hotel/room/multi-room holdout scenarios across 13 provinces & 8 unseen landmarks,
     100% disjoint from `S01..S23` and `H01..H14`.
   - `NHS01..NHS14`: 14 brand-new multi-hotel ancillary service holdout scenarios across 14 verified `KHACHSAN_DICHVU`
     inventories (covering all 11 previously unscored service hotels + 3 operational safety edge cases),
     100% disjoint from BC178B's 28 `(persona_id, hotel_id, room_type_id)` dev cases.
4. Mathematically verifies every closed-world ground-truth set, tax-inclusive budget boundary, BS-07 child-supervision
   allocation, 4-state capacity classification, and service anti-double-charge rule directly against live MariaDB rows.
5. Writes `BookingOne_AI/data/manifests/bc179_independent_holdout_nh01_nh24.json` and prints its SHA-256 seal.
"""
from __future__ import annotations

import sys
sys.dont_write_bytecode = True

import configparser
import hashlib
import itertools
import json
import math
import os
from pathlib import Path
from typing import Any, Dict, List, Optional, Set, Tuple

import pymysql

REPO_ROOT = Path(r"D:\Do_An_Tot_Nghiep\BookingOne")
AI_ROOT = REPO_ROOT / "BookingOne_AI"
MANIFEST_OUT_PATH = AI_ROOT / "data" / "manifests" / "bc179_independent_holdout_nh01_nh24.json"
EVIDENCE_OUT_DIR = REPO_ROOT / "evidence" / "bc179" / "02_aud01_02_08"


def resolve_readonly_db_credentials() -> Tuple[str, str, str, str]:
    """Reads `bookingone_ai_ro` credentials directly from out-of-webroot `.env` without importing any AI recommender module."""
    env_candidates = [
        REPO_ROOT / "storage_secure_config" / "db_runtime.local.env",
        REPO_ROOT / "config_secrets" / "app_secrets.local.env",
        REPO_ROOT / "booking_khach_san" / ".env",
    ]
    kv: Dict[str, str] = {}
    for p in env_candidates:
        if p.is_file():
            for raw in p.read_text(encoding="utf-8-sig").splitlines():
                line = raw.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                k, v = line.split("=", 1)
                k = k.strip()
                if k and k not in kv:
                    kv[k] = v.strip().strip('"').strip("'")
    host = os.getenv("AI_DB_HOST") or kv.get("AI_DB_HOST") or kv.get("DB_HOST") or "127.0.0.1"
    name = os.getenv("AI_DB_NAME") or kv.get("AI_DB_NAME") or kv.get("DB_NAME") or "ql_datphongkhachsan"
    user = os.getenv("AI_DB_USER") or kv.get("AI_DB_USER") or "bookingone_ai_ro"
    pw = os.getenv("AI_DB_PASS") or kv.get("AI_DB_PASS") or ""
    assert user == "bookingone_ai_ro", f"Expected read-only user bookingone_ai_ro, got {user}"
    return host, name, user, pw


def haversine_km(lat1: float, lon1: float, lat2: float, lon2: float) -> float:
    r = 6371.0
    p1, p2 = math.radians(lat1), math.radians(lat2)
    dp, dl = math.radians(lat2 - lat1), math.radians(lon2 - lon1)
    a = math.sin(dp / 2.0) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(dl / 2.0) ** 2
    return 2.0 * r * math.asin(min(1.0, math.sqrt(a)))


def classify_single_room_4state(rm: Dict[str, Any], req_a: int, req_c: int) -> str:
    a_max = rm["So_Nguoi_Lon_Toi_Da"]
    c_max = rm["So_Tre_Em_Toi_Da"]
    t_max = rm["Tong_Suc_Chua_Toi_Da"]
    tot = req_a + req_c
    if a_max is not None:
        c_eff = 0 if c_max is None else int(c_max)
        t_eff = int(a_max) if t_max is None else int(t_max)
        if int(a_max) >= req_a and (req_c == 0 or c_eff >= req_c) and t_eff >= tot:
            return "VERIFIED_FIT"
        return "NOT_FIT"
    if t_max is not None:
        c_ok = True if req_c == 0 else (c_max is None or int(c_max) >= req_c)
        if int(t_max) >= tot and c_ok:
            return "CONDITIONAL_FIT"
        return "NOT_FIT"
    return "UNKNOWN_CAPACITY"


def room_matches_bed_tokens(bed_groups: Dict[int, List[Tuple[int, str]]], req_tokens: List[str]) -> bool:
    """Checks structured `LOAI_PHONG_GIUONG` compatibility for canonical tokens (`king`, `double`, `twin`, `single`, `queen`, `sofa_bed`, `bunk`)."""
    req_set = {t.lower() for t in req_tokens}
    all_codes = {code.lower() for grp in bed_groups.values() for _, code in grp}
    for tok in req_set:
        if tok == "twin":
            for grp in bed_groups.values():
                singles = sum(qty for qty, code in grp if code.lower() in ("single", "twin"))
                if singles >= 2:
                    return True
        elif tok in all_codes:
            return True
    return False


def can_allocate_guests_bs07(room_caps: List[Tuple[int, int, int]], req_a: int, req_c: int) -> bool:
    """
    Exact mathematical feasibility check for assigning `req_a` adults and `req_c` children across `K` rooms
    `[(A_i, C_i, T_i), ...]` such that EVERY occupied room has `a_i >= 1` (at least 1 adult per room in a K-room booking,
    and strictly `a_i >= 1` whenever `c_i > 0` per BS-07 child supervision!), `0 <= a_i <= A_i`, `0 <= c_i <= C_i`,
    and `a_i + c_i <= T_i`.
    """
    k = len(room_caps)
    if req_a < k:
        # If fewer adults than rooms, cannot put >=1 adult in every room
        return False

    def backtrack(idx: int, rem_a: int, rem_c: int) -> bool:
        if idx == k:
            return rem_a == 0 and rem_c == 0
        rem_rooms = k - idx
        if rem_a < rem_rooms:
            return False
        max_a_rem = sum(rc[0] for rc in room_caps[idx:])
        max_c_rem = sum(rc[1] for rc in room_caps[idx:])
        max_t_rem = sum(rc[2] for rc in room_caps[idx:])
        if rem_a > max_a_rem or rem_c > max_c_rem or (rem_a + rem_c) > max_t_rem:
            return False
        ai_max, ci_max, ti_max = room_caps[idx]
        a_hi = min(ai_max, rem_a - (rem_rooms - 1))
        for a_take in range(1, a_hi + 1):
            c_hi = min(ci_max, ti_max - a_take, rem_c)
            for c_take in range(c_hi, -1, -1):
                if backtrack(idx + 1, rem_a - a_take, rem_c - c_take):
                    return True
        return False

    return backtrack(0, req_a, req_c)


def format_combo_key(ks_id: int, lp_ids: Sequence[int]) -> str:
    counts: Dict[int, int] = {}
    for rt in lp_ids:
        counts[int(rt)] = counts.get(int(rt), 0) + 1
    total_q = sum(counts.values())
    if total_q == 1 and len(counts) == 1:
        return f"lp:{next(iter(counts.keys()))}"
    if len(counts) == 1:
        rt, q = next(iter(counts.items()))
        return f"combo:ks{ks_id}:lp{rt}x{q}"
    parts = [f"lp{rt}" if counts[rt] == 1 else f"lp{rt}x{counts[rt]}" for rt in sorted(counts.keys())]
    return f"combo:ks{ks_id}:" + "+".join(parts)


def main() -> None:
    db_host, db_name, db_user, db_pass = resolve_readonly_db_credentials()
    conn = pymysql.connect(
        host=db_host, user=db_user, password=db_pass, database=db_name,
        charset="utf8mb4", cursorclass=pymysql.cursors.DictCursor,
    )
    with conn:
        with conn.cursor() as cur:
            cur.execute("SET SESSION TRANSACTION READ ONLY")
            cur.execute("SELECT @@session.tx_read_only AS ro, DATABASE() AS db_name, CURRENT_USER() AS cur_user")
            sess = cur.fetchone()
            assert int(sess["ro"]) == 1

            cur.execute("""
                SELECT k.Ma_Khach_San, k.Ten_Khach_San, tt.Ten_Tinh_Thanh, k.Loai_Hinh, k.So_Sao,
                       k.Vi_Do, k.Kinh_Do, COALESCE(k.Toa_Do_Uoc_Luong, 0) AS Toa_Do_Uoc_Luong,
                       k.Trang_Thai AS KS_Trang_Thai,
                       COALESCE(dt.Ty_Le_Thue_VAT, 10.0) AS Ty_Le_Thue_VAT,
                       COALESCE(dt.Ty_Le_Phi_Dich_Vu, 0.0) AS Ty_Le_Phi_Dich_Vu
                FROM khachsan k
                JOIN tinh_thanh tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
                LEFT JOIN doitac dt ON dt.Ma_Doi_Tac = k.Ma_Doi_Tac
                WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
                  AND k.Trang_Thai IN ('active', 'reference')
                ORDER BY k.Ma_Khach_San
            """)
            hotels_rows = cur.fetchall()

            cur.execute("SELECT COUNT(*) AS cnt FROM loai_phong")
            total_lp_db = int(cur.fetchone()["cnt"])

            cur.execute("""
                SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, lp.Hang_Phong_Chuan,
                       lp.Dien_Tich_M2, lp.So_Nguoi_Lon_Toi_Da, lp.So_Tre_Em_Toi_Da, lp.Tong_Suc_Chua_Toi_Da,
                       lp.Trang_Thai_Mo_Ban, lp.Gia_Tham_Khao_VND
                FROM loai_phong lp
                JOIN khachsan k ON k.Ma_Khach_San = lp.Ma_Khach_San
                WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
                  AND k.Trang_Thai IN ('active', 'reference')
                  AND lp.Trang_Thai = 'active'
                  AND lp.Trang_Thai_Mo_Ban IN ('mo_ban', 'tham_khao')
                ORDER BY lp.Ma_Khach_San, lp.Ma_Loai_Phong
            """)
            rooms_rows = cur.fetchall()

            cur.execute("""
                SELECT lpg.Ma_Loai_Phong, lpg.Nhom_Cau_Hinh, lpg.So_Luong_Giuong, lgc.Ma_Code
                FROM loai_phong_giuong lpg
                JOIN loai_giuong_chuan lgc ON lgc.Ma_Loai_Giuong = lpg.Ma_Loai_Giuong
                ORDER BY lpg.Ma_Loai_Phong, lpg.Nhom_Cau_Hinh
            """)
            beds_rows = cur.fetchall()

            cur.execute("SELECT Ma_Tien_Nghi, Ten_Tien_Nghi, Loai_Tien_Nghi FROM tiennghi WHERE Trang_Thai='active' ORDER BY Ma_Tien_Nghi")
            am_rows = cur.fetchall()
            cur.execute("SELECT Ma_Khach_San, Ma_Tien_Nghi FROM khachsan_tiennghi")
            ks_am_rows = cur.fetchall()
            cur.execute("SELECT Ma_Loai_Phong, Ma_Tien_Nghi FROM loai_phong_tiennghi")
            lp_am_rows = cur.fetchall()

            cur.execute("SELECT Ma_Dia_Danh, Ma_Code, Ten_Dia_Danh, Vi_Do, Kinh_Do, Ma_Tinh_Thanh FROM dia_danh_du_lich WHERE Trang_Thai='active' ORDER BY Ma_Dia_Danh")
            lm_rows = cur.fetchall()

            cur.execute("""
                SELECT gp.Ma_Loai_Phong, gp.Ngay_Ap_Dung, gp.Gia_Moi_Dem, gp.Gia_Khuyen_Mai
                FROM gia_phong gp
                JOIN loai_phong lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
                WHERE lp.Trang_Thai_Mo_Ban = 'mo_ban'
                  AND gp.Trang_Thai = 'active'
                  AND gp.Ngay_Ap_Dung BETWEEN '2026-12-18' AND '2026-12-25'
                  AND COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
            """)
            gp_rows = cur.fetchall()

            cur.execute("""
                SELECT pt.Ma_Loai_Phong, pt.Ngay_Luu_Tru, pt.So_Phong_Con_Trong, pt.Dung_Ban
                FROM phong_ton pt
                JOIN loai_phong lp ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong
                WHERE lp.Trang_Thai_Mo_Ban = 'mo_ban'
                  AND pt.Ngay_Luu_Tru BETWEEN '2026-12-18' AND '2026-12-25'
                  AND COALESCE(pt.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
            """)
            pt_rows = cur.fetchall()

            cur.execute("""
                SELECT kdv.Ma_Khach_San, kdv.Ma_Dich_Vu, dv.Ten_Dich_Vu, dv.Loai_Dich_Vu, dv.Don_Vi_Tinh,
                       kdv.Gia_Dich_Vu, kdv.Mien_Phi, kdv.Bao_Gom_Trong_Gia_Phong, COALESCE(kdv.Ap_Dung_Tu_So_Nguoi, 1) AS Ap_Dung_Tu_So_Nguoi
                FROM khachsan_dichvu kdv
                JOIN dichvu dv ON dv.Ma_Dich_Vu = kdv.Ma_Dich_Vu
                JOIN khachsan k ON k.Ma_Khach_San = kdv.Ma_Khach_San
                WHERE kdv.Trang_Thai = 'active' AND dv.Trang_Thai = 'active'
                  AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
                  AND k.Trang_Thai IN ('active', 'reference')
                ORDER BY kdv.Ma_Khach_San, kdv.Ma_Dich_Vu
            """)
            kdv_rows = cur.fetchall()

            cur.execute("""
                SELECT lpdv.Ma_Loai_Phong, lpdv.Ma_Dich_Vu, lpdv.Gia_Dich_Vu, lpdv.Mien_Phi, lpdv.Bao_Gom_Trong_Gia_Phong
                FROM loai_phong_dichvu lpdv
                WHERE lpdv.Trang_Thai = 'active'
            """)
            lpdv_rows = cur.fetchall()

    # Build clean relational lookup structures
    hotels_by_id: Dict[int, Dict[str, Any]] = {int(h["Ma_Khach_San"]): dict(h) for h in hotels_rows}
    assert len(hotels_by_id) == 296, f"Expected 296 public hotels, found {len(hotels_by_id)}"
    assert len(rooms_rows) == 1050, f"Expected 1050 active mo_ban/tham_khao candidate rooms, found {len(rooms_rows)}"

    beds_by_lp: Dict[int, Dict[int, List[Tuple[int, str]]]] = {}
    for b in beds_rows:
        lpid = int(b["Ma_Loai_Phong"])
        grp = int(b["Nhom_Cau_Hinh"])
        beds_by_lp.setdefault(lpid, {}).setdefault(grp, []).append((int(b["So_Luong_Giuong"]), str(b["Ma_Code"])))

    ks_am: Dict[int, Set[int]] = {}
    for r in ks_am_rows:
        ks_am.setdefault(int(r["Ma_Khach_San"]), set()).add(int(r["Ma_Tien_Nghi"]))
    lp_am: Dict[int, Set[int]] = {}
    for r in lp_am_rows:
        lp_am.setdefault(int(r["Ma_Loai_Phong"]), set()).add(int(r["Ma_Tien_Nghi"]))
    am_name_to_id = {str(a["Ten_Tien_Nghi"]): int(a["Ma_Tien_Nghi"]) for a in am_rows}

    gp_by_lp: Dict[int, Dict[str, float]] = {}
    for r in gp_rows:
        eff = float(r["Gia_Khuyen_Mai"]) if (r["Gia_Khuyen_Mai"] and float(r["Gia_Khuyen_Mai"]) > 0) else float(r["Gia_Moi_Dem"])
        gp_by_lp.setdefault(int(r["Ma_Loai_Phong"]), {})[str(r["Ngay_Ap_Dung"])] = eff

    pt_by_lp: Dict[int, Dict[str, int]] = {}
    for r in pt_rows:
        av = 0 if int(r["Dung_Ban"] or 0) == 1 else int(r["So_Phong_Con_Trong"] or 0)
        pt_by_lp.setdefault(int(r["Ma_Loai_Phong"]), {})[str(r["Ngay_Luu_Tru"])] = av

    rooms_by_id: Dict[int, Dict[str, Any]] = {}
    rooms_by_ks: Dict[int, List[Dict[str, Any]]] = {}
    for rm in rooms_rows:
        lpid = int(rm["Ma_Loai_Phong"])
        hid = int(rm["Ma_Khach_San"])
        rc = dict(rm)
        rc["hotel"] = hotels_by_id[hid]
        rc["all_amenities"] = ks_am.get(hid, set()) | lp_am.get(lpid, set())
        rc["room_amenities"] = lp_am.get(lpid, set())
        rc["hotel_amenities"] = ks_am.get(hid, set())
        rc["bed_groups"] = beds_by_lp.get(lpid, {})
        rooms_by_id[lpid] = rc
        rooms_by_ks.setdefault(hid, []).append(rc)

    lms_by_id = {int(x["Ma_Dia_Danh"]): dict(x) for x in lm_rows}
    svcs_by_ks: Dict[int, List[Dict[str, Any]]] = {}
    for s in kdv_rows:
        svcs_by_ks.setdefault(int(s["Ma_Khach_San"]), []).append(dict(s))
    lpdv_override: Dict[Tuple[int, int], Dict[str, Any]] = {
        (int(x["Ma_Loai_Phong"]), int(x["Ma_Dich_Vu"])): dict(x) for x in lpdv_rows
    }

    # Verify helper for multi-night operational price & stock on mo_ban rooms
    def mo_ban_stay_cost_and_stock(lpid: int, stay_dates: List[str]) -> Tuple[float, float, int]:
        rm = rooms_by_id[lpid]
        assert rm["Trang_Thai_Mo_Ban"] == "mo_ban"
        hid = int(rm["Ma_Khach_San"])
        vat = float(hotels_by_id[hid]["Ty_Le_Thue_VAT"]) / 100.0
        fee = float(hotels_by_id[hid]["Ty_Le_Phi_Dich_Vu"]) / 100.0
        mult = 1.0 + vat + fee
        pre_tax = sum(gp_by_lp[lpid][d] for d in stay_dates)
        min_st = min(pt_by_lp[lpid][d] for d in stay_dates)
        return round(pre_tax, 2), round(pre_tax * mult, 2), min_st

    # Verify specific mathematical proofs before assembling scenarios
    # Proof 1: NH13 (KS #3, 3 nights 2026-12-18..20, total_stay <= 4,200,000 VND)
    d_3n = ["2026-12-18", "2026-12-19", "2026-12-20"]
    lp4_pre, lp4_tax, lp4_st = mo_ban_stay_cost_and_stock(4, d_3n)
    lp609_pre, lp609_tax, _ = mo_ban_stay_cost_and_stock(609, d_3n)
    assert lp4_pre == 3750000.0 and lp4_tax == 4125000.0 and lp4_st >= 1
    assert lp609_pre == 6300000.0 and lp609_tax == 6930000.0

    # Proof 2: NH14 (TP.HCM, 4 nights 2026-12-18..21, total_stay <= 4,500,000 VND tax trap!)
    d_4n = ["2026-12-18", "2026-12-19", "2026-12-20", "2026-12-21"]
    lp1_pre4, lp1_tax4, _ = mo_ban_stay_cost_and_stock(1, d_4n)
    lp2_pre4, lp2_tax4, _ = mo_ban_stay_cost_and_stock(2, d_4n)
    assert lp1_pre4 == 1716120.0 and lp1_tax4 == 1887732.0
    assert lp2_pre4 == 4200000.0 and lp2_tax4 == 4620000.0  # Pre-tax <= 4.5M, Tax-inclusive > 4.5M!

    # Proof 3: NH15 (TP.HCM 8A+0C, rooms=auto, per_night_total <= 2,200,000 VND -> ONLY K=4 lp:1x4 qualifies!)
    hcm_moban_ks = [1, 2]
    nh15_valid_pre: List[Tuple[str, int, float, float]] = []
    nh15_valid_tax: List[Tuple[str, int, float, float]] = []
    for hid in hcm_moban_ks:
        h_rooms = [r for r in rooms_by_ks[hid] if r["Trang_Thai_Mo_Ban"] == "mo_ban"]
        for k_try in range(1, 6):
            for combo in itertools.combinations_with_replacement(h_rooms, k_try):
                counts: Dict[int, int] = {}
                for r in combo:
                    counts[int(r["Ma_Loai_Phong"])] = counts.get(int(r["Ma_Loai_Phong"]), 0) + 1
                if any(mo_ban_stay_cost_and_stock(rt, ["2026-12-18", "2026-12-19"])[2] < q for rt, q in counts.items()):
                    continue
                caps = [(int(r["So_Nguoi_Lon_Toi_Da"]), int(r["So_Tre_Em_Toi_Da"] or 0), int(r["Tong_Suc_Chua_Toi_Da"])) for r in combo]
                if not can_allocate_guests_bs07(caps, 8, 0):
                    continue
                pre_night = sum(mo_ban_stay_cost_and_stock(int(r["Ma_Loai_Phong"]), ["2026-12-18"])[0] for r in combo)
                tax_night = sum(mo_ban_stay_cost_and_stock(int(r["Ma_Loai_Phong"]), ["2026-12-18"])[1] for r in combo)
                ck = format_combo_key(hid, [int(r["Ma_Loai_Phong"]) for r in combo])
                if pre_night <= 2100000.0:
                    nh15_valid_pre.append((ck, k_try, pre_night, tax_night))
                if tax_night <= 2100000.0:
                    nh15_valid_tax.append((ck, k_try, pre_night, tax_night))
    assert [x[0] for x in nh15_valid_pre] == ["combo:ks1:lp1x4"], f"Unexpected NH15 pre: {nh15_valid_pre}"
    assert [x[0] for x in nh15_valid_tax] == ["combo:ks1:lp1x4"], f"Unexpected NH15 tax: {nh15_valid_tax}"

    # Proof 4: NH16 (TP.HCM 3A+3C / 3R, bookable_only, per_night_total <= 3,500,000 VND)
    nh16_tax_valid: Dict[str, Tuple[float, float, int]] = {}
    nh16_pre_only_trap: List[str] = []
    for hid in hcm_moban_ks:
        h_rooms = [r for r in rooms_by_ks[hid] if r["Trang_Thai_Mo_Ban"] == "mo_ban"]
        for combo in itertools.combinations_with_replacement(h_rooms, 3):
            counts = {}
            for r in combo:
                counts[int(r["Ma_Loai_Phong"])] = counts.get(int(r["Ma_Loai_Phong"]), 0) + 1
            if any(mo_ban_stay_cost_and_stock(rt, ["2026-12-18", "2026-12-19"])[2] < q for rt, q in counts.items()):
                continue
            caps = [(int(r["So_Nguoi_Lon_Toi_Da"]), int(r["So_Tre_Em_Toi_Da"] or 0), int(r["Tong_Suc_Chua_Toi_Da"])) for r in combo]
            if not can_allocate_guests_bs07(caps, 3, 3):
                continue
            pre_night = sum(mo_ban_stay_cost_and_stock(int(r["Ma_Loai_Phong"]), ["2026-12-18"])[0] for r in combo)
            tax_night = sum(mo_ban_stay_cost_and_stock(int(r["Ma_Loai_Phong"]), ["2026-12-18"])[1] for r in combo)
            ck = format_combo_key(hid, [int(r["Ma_Loai_Phong"]) for r in combo])
            if tax_night <= 3500000.0:
                nh16_tax_valid[ck] = (pre_night, tax_night, sum(c[0] for c in caps))
            elif pre_night <= 3500000.0:
                nh16_pre_only_trap.append(ck)
    assert "combo:ks1:lp1x3" in nh16_tax_valid
    assert "combo:ks1:lp1+lp2+lp607" in nh16_pre_only_trap  # 3,429,030 pre-tax <= 3.5M, 3,771,933 tax-incl > 3.5M!

    # Proof 5: NH21 (Đà Nẵng 7A+0C / 3R, bookable_only, per_night_total <= 7,500,000 VND)
    dn_rooms = [r for r in rooms_by_ks[4] if r["Trang_Thai_Mo_Ban"] == "mo_ban"]
    nh21_tax_valid: List[str] = []
    nh21_pre_only_trap: List[str] = []
    for combo in itertools.combinations_with_replacement(dn_rooms, 3):
        counts = {}
        for r in combo:
            counts[int(r["Ma_Loai_Phong"])] = counts.get(int(r["Ma_Loai_Phong"]), 0) + 1
        if any(mo_ban_stay_cost_and_stock(rt, ["2026-12-18", "2026-12-19"])[2] < q for rt, q in counts.items()):
            continue
        caps = [(int(r["So_Nguoi_Lon_Toi_Da"]), int(r["So_Tre_Em_Toi_Da"] or 0), int(r["Tong_Suc_Chua_Toi_Da"])) for r in combo]
        if not can_allocate_guests_bs07(caps, 7, 0):
            continue
        pre_night = sum(mo_ban_stay_cost_and_stock(int(r["Ma_Loai_Phong"]), ["2026-12-18"])[0] for r in combo)
        tax_night = sum(mo_ban_stay_cost_and_stock(int(r["Ma_Loai_Phong"]), ["2026-12-18"])[1] for r in combo)
        ck = format_combo_key(4, [int(r["Ma_Loai_Phong"]) for r in combo])
        if tax_night <= 7500000.0:
            nh21_tax_valid.append(ck)
        elif pre_night <= 7500000.0:
            nh21_pre_only_trap.append(ck)
    assert nh21_tax_valid == ["combo:ks4:lp5x2+lp6"], f"Expected unique combo:ks4:lp5x2+lp6, got {nh21_tax_valid}"
    assert nh21_pre_only_trap == ["combo:ks4:lp5x2+lp610"], f"Expected tax trap combo:ks4:lp5x2+lp610, got {nh21_pre_only_trap}"

    # Verify Hạ Long NH07 (#20 Bàn làm việc in Hạ Long)
    halong_workdesk_lps = [
        int(r["Ma_Loai_Phong"])
        for h in hotels_rows if h["Ten_Tinh_Thanh"] == "Hạ Long"
        for r in rooms_by_ks.get(int(h["Ma_Khach_San"]), [])
        if 20 in r["all_amenities"] and classify_single_room_4state(r, 1, 0) == "VERIFIED_FIT"
    ]
    assert sorted(halong_workdesk_lps) == [235, 236], f"Unexpected Hạ Long workdesk rooms: {halong_workdesk_lps}"

    # Verify Vũng Tàu NH09 (LM #15 Bãi Sau <= 1.5km, VERIFIED_FIT 2A/0C, required_amenities [#12 Tủ lạnh, #20 Bàn làm việc], budget <= 1.1M)
    lm15 = lms_by_id[15]
    nh09_lps = []
    nh09_over_budget = []
    for hid, h in hotels_by_id.items():
        if h["Ten_Tinh_Thanh"] != "Vũng Tàu" or h["Vi_Do"] is None or int(h["Toa_Do_Uoc_Luong"]) == 1:
            continue
        if haversine_km(float(lm15["Vi_Do"]), float(lm15["Kinh_Do"]), float(h["Vi_Do"]), float(h["Kinh_Do"])) <= 1.5:
            for r in rooms_by_ks.get(hid, []):
                if classify_single_room_4state(r, 2, 0) == "VERIFIED_FIT" and {12, 20}.issubset(r["all_amenities"]):
                    p_ref = float(r["Gia_Tham_Khao_VND"]) if r["Gia_Tham_Khao_VND"] is not None else None
                    if p_ref is not None and p_ref <= 1100000.0:
                        nh09_lps.append(int(r["Ma_Loai_Phong"]))
                    else:
                        nh09_over_budget.append(int(r["Ma_Loai_Phong"]))
    assert sorted(nh09_lps) == [810, 811, 812], f"Unexpected NH09 rooms: {nh09_lps}"
    assert sorted(nh09_over_budget) == [813, 814, 815], f"Unexpected NH09 over-budget: {nh09_over_budget}"

    # Verify service hotels representative active room_type_ids for NHS01..NHS14
    first_room_for_service_ks: Dict[int, int] = {}
    for hid in svcs_by_ks:
        rlist = rooms_by_ks.get(hid, [])
        assert len(rlist) >= 1, f"Service hotel KS #{hid} has no public rooms!"
        first_room_for_service_ks[hid] = int(rlist[0]["Ma_Loai_Phong"])

    # Build NH16 graded map objectively from nh16_tax_valid
    nh16_relevance: Dict[str, int] = {}
    for ck, (pre_n, tax_n, sum_a) in sorted(nh16_tax_valid.items(), key=lambda kv: (kv[1][1], kv[0])):
        if tax_n <= 2200000.0 and sum_a == 6:
            nh16_relevance[ck] = 3
        elif tax_n <= 2850000.0:
            nh16_relevance[ck] = 2
        else:
            nh16_relevance[ck] = 1

    # Assemble the 24 scenarios NH01..NH24
    scenarios_nh24: List[Dict[str, Any]] = [
        {
            "id": "NH01",
            "bucket": "unseen_province_negation_and_bed",
            "name": "Huế Quiet Heritage Couple Stay + Negation ('không gần quán bar, không cần hồ bơi') + King/Double Required",
            "category": "hue_negated_bar_quiet_couple_king_double",
            "mode": "reference",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-20", "nights": 2},
            "persona_expectation": {"target_persona": "P3_nghi_duong", "trip_type_supplied": True},
            "request_params": {
                "adults": 2,
                "children": 0,
                "rooms": 1,
                "city": "Huế",
                "bed_types": ["king", "double"],
                "bed_mode": "required",
                "trip_type": "P3_nghi_duong",
                "trip_description": "phòng yên tĩnh nghỉ dưỡng tại Huế, giường King hoặc đôi, không gần quán bar, không cần hồ bơi",
                "negated_amenity_ids": [25],
                "indifferent_amenity_ids": [2],
                "mode": "reference",
                "include_conditional_fit": False,
                "include_unknown_capacity": False,
                "top_n": 10
            },
            "complete_relevant_set": ["lp:472", "lp:474", "lp:509", "lp:510", "lp:511", "lp:183"],
            "relevance_by_key": {
                "lp:474": 3,
                "lp:472": 3,
                "lp:511": 3,
                "lp:510": 3,
                "lp:509": 3,
                "lp:183": 1
            },
            "forbidden_keys": ["lp:184", "lp:471", "lp:473"],
            "expected_4state_assertions": {
                "lp:474": "VERIFIED_FIT",
                "lp:511": "VERIFIED_FIT",
                "lp:183": "VERIFIED_FIT"
            },
            "domain_grading_rationale": "Among Huế's 9 public rooms, Twin-only rooms (#184, #471, #473) fail bed_mode='required' (Grade 0). KS #280 (#472, #474) and KS #301 (#509, #510, #511) satisfy 2A/1R, King/Double bed, AND lack hotel amenity #25 Quầy bar ('không gần quán bar') (Grade 3). KS #195 (#183) satisfies hard capacity and Double bed but its hotel carries #25 Quầy bar, so soft negation demotes it to Grade 1; #2 Hồ bơi ('không cần hồ bơi') must NOT boost pool hotels over KS #280."
        },
        {
            "id": "NH02",
            "bucket": "unseen_province_family_resort",
            "name": "Hội An Family Resort Villa (3A+1C/1R, Resort + Soft Sofa Bed, Omitted trip_type)",
            "category": "hoi_an_family_resort_omitted_triptype",
            "mode": "reference",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-19", "checkout": "2026-12-21", "nights": 2},
            "persona_expectation": {"target_persona": "P1_gia_dinh", "trip_type_supplied": False},
            "request_params": {
                "adults": 3,
                "children": 1,
                "rooms": 1,
                "city": "Hội An",
                "property_type": "Resort",
                "bed_types": ["sofa_bed"],
                "bed_mode": "preferred",
                "trip_type": None,
                "trip_description": "biệt thự resort gia đình nghỉ dưỡng cuối tuần tại Hội An cho 3 người lớn 1 trẻ em có ghế sofa giường",
                "mode": "reference",
                "include_conditional_fit": False,
                "include_unknown_capacity": False,
                "top_n": 10
            },
            "complete_relevant_set": ["lp:575"],
            "relevance_by_key": {"lp:575": 3},
            "forbidden_keys": ["lp:284", "lp:285", "lp:286", "lp:287"],
            "forbidden_hotel_ids": [233],
            "expected_4state_assertions": {
                "lp:575": "VERIFIED_FIT",
                "lp:284": "NOT_FIT"
            },
            "domain_grading_rationale": "In Hội An, only KS #345 Four Seasons Resort The Nam Hai LP #575 (Resort, A=3, C=2, T=4, King + Sofa Bed) satisfies 3A+1C/1R and property_type='Resort'. KS #233 Mường Thanh Holiday Hội An (#284..#287) fails both property_type ('Khách sạn') and capacity (A=2, T=3 < 4)."
        },
        {
            "id": "NH03",
            "bucket": "unseen_province_multiroom_group",
            "name": "Nha Trang 6 Adults / 2 Rooms Group Stay + Negation ('không lấy giường tầng, không cần spa')",
            "category": "nha_trang_6a_2r_group_negated_bunk_spa",
            "mode": "reference",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-19", "checkout": "2026-12-21", "nights": 2},
            "persona_expectation": {"target_persona": "P4_di_theo_nhom", "trip_type_supplied": True},
            "request_params": {
                "adults": 6,
                "children": 0,
                "rooms": 2,
                "city": "Nha Trang",
                "property_type": "Khách sạn",
                "trip_type": "P4_di_theo_nhom",
                "trip_description": "nhóm bạn 6 người đi Nha Trang cần 2 phòng khách sạn gần biển, không lấy giường tầng, không cần spa",
                "negated_bed_types": ["bunk"],
                "indifferent_amenity_ids": [10],
                "mode": "reference",
                "include_conditional_fit": False,
                "include_unknown_capacity": False,
                "top_n": 10
            },
            "complete_relevant_set": ["combo:ks246:lp337x2", "combo:ks248:lp346x2", "combo:ks154:lp582x2"],
            "relevance_by_key": {
                "combo:ks246:lp337x2": 3,
                "combo:ks248:lp346x2": 3,
                "combo:ks154:lp582x2": 2
            },
            "forbidden_hotel_ids": [153, 170, 245, 247],
            "forbidden_keys": ["combo:ks245:lp331x2", "combo:ks247:lp339x2", "combo:ks170:lp167x2"],
            "domain_grading_rationale": "Across Nha Trang's 7 roomed hotels, only 3 rooms have A >= 3 so that 2 rooms achieve sum(A) >= 6: KS #246 LP #337 (A=3, 2x#337 = exact 6A, Grade 3), KS #248 LP #346 (A=3, 2x#346 = exact 6A, Grade 3), and KS #154 LP #582 (A=4, 2x#582 = 8A oversized, Grade 2). Hotels #153, #170, #245, #247 only have A=2 rooms (max 4A in 2 rooms) and MUST be excluded."
        },
        {
            "id": "NH04",
            "bucket": "unseen_province_hard_vs_soft_amenities",
            "name": "Phú Quốc 5-Star Private-Beach Resort (Hard: Hồ bơi + Bãi biển riêng; Soft: Spa + Đưa đón sân bay)",
            "category": "phu_quoc_hard_vs_soft_amenities_comfort",
            "mode": "reference",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-21", "nights": 3},
            "persona_expectation": {"target_persona": "P6_uu_tien_tien_nghi", "trip_type_supplied": True},
            "request_params": {
                "adults": 2,
                "children": 0,
                "rooms": 1,
                "city": "Phú Quốc",
                "property_type": "Resort",
                "bed_types": ["king"],
                "bed_mode": "required",
                "required_amenities": ["Hồ bơi", "Bãi biển riêng"],
                "preferred_amenities": ["Spa", "Đưa đón sân bay"],
                "trip_type": "P6_uu_tien_tien_nghi",
                "trip_description": "resort 5 sao Phú Quốc có bãi biển riêng và hồ bơi, giường King, ưu tiên có spa và xe đưa đón sân bay",
                "mode": "reference",
                "include_conditional_fit": False,
                "include_unknown_capacity": False,
                "top_n": 10
            },
            "complete_relevant_set": ["lp:159", "lp:160", "lp:161"],
            "relevance_by_key": {
                "lp:159": 3,
                "lp:160": 3,
                "lp:161": 3
            },
            "forbidden_hotel_ids": [226],
            "forbidden_keys": ["lp:256", "lp:257", "lp:258", "lp:259"],
            "domain_grading_rationale": "In Phú Quốc, KS #202 Salinda (#159, #160) and KS #203 La Veranda (#161) are 5-star Resorts satisfying both hard amenities (#2 Hồ bơi, #31 Bãi biển riêng), both soft amenities (#10 Spa, #24 Đưa đón sân bay), and King bed (Grade 3). KS #226 Mường Thanh Luxury Phú Quốc is 'Khách sạn' and lacks #2 and #31 (Grade 0)."
        },
        {
            "id": "NH05",
            "bucket": "unseen_landmark_4state_and_negation",
            "name": "Đà Lạt Unseen Landmark Hồ Tuyền Lâm (LM #32) + CONDITIONAL_FIT + Rack Budget <=2.0M + Negation",
            "category": "ho_tuyen_lam_conditional_fit_rack_budget_negation",
            "mode": "reference",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-20", "nights": 2},
            "persona_expectation": {"target_persona": "P3_nghi_duong", "trip_type_supplied": False},
            "request_params": {
                "adults": 2,
                "children": 0,
                "rooms": 1,
                "landmark_query": "gần Hồ Tuyền Lâm",
                "radius_km": 3.5,
                "property_type": "Resort",
                "budget": 2000000,
                "budget_scope": "per_room_night",
                "strict_budget": True,
                "trip_type": None,
                "trip_description": "phòng yên tĩnh nghỉ dưỡng gần Hồ Tuyền Lâm Đà Lạt, không gần quán bar, không cần hồ bơi",
                "negated_amenity_ids": [25],
                "indifferent_amenity_ids": [2],
                "mode": "reference",
                "include_conditional_fit": True,
                "include_unknown_capacity": False,
                "top_n": 10
            },
            "complete_relevant_set": ["lp:1016", "lp:1017", "lp:1018"],
            "relevance_by_key": {
                "lp:1016": 3,
                "lp:1017": 3,
                "lp:1018": 2
            },
            "forbidden_keys": ["lp:1019", "lp:1010", "lp:1011", "lp:1012", "lp:1013", "lp:1014", "lp:1015"],
            "expected_4state_assertions": {
                "lp:1016": "CONDITIONAL_FIT",
                "lp:1017": "CONDITIONAL_FIT",
                "lp:1018": "CONDITIONAL_FIT",
                "lp:1019": "CONDITIONAL_FIT_EXCLUDED_BY_RACK_BUDGET",
                "lp:1010": "UNKNOWN_CAPACITY_EXCLUDED"
            },
            "domain_grading_rationale": "LM #32 Hồ Tuyền Lâm is unseen in S01..S23 and H01..H14. Within 3.5km, KS #465 Sacom Resort (0.499km) has A=NULL, T=3 (CONDITIONAL_FIT) with official Gia_Tham_Khao_VND: LP #1016 (1.05M, Wifi+Bathtub, Grade 3), LP #1017 (1.49M, Lake View+Bathtub, Grade 3), LP #1018 (1.49M, Garden View, Grade 2), while LP #1019 (2.99M > 2.0M) MUST be excluded by strict_budget. KS #464 Dalat Edensee (#1010..#1015) has A=NULL, T=NULL (UNKNOWN_CAPACITY) and MUST NOT leak when include_unknown_capacity=false."
        },
        {
            "id": "NH06",
            "bucket": "unseen_province_child_supervision_multiroom",
            "name": "Sa Pa Child-Supervision Resort Multi-Room (2A+2C / 2R, BS-07 >=1 Adult per Child Room, Rejects C=0 LP #174)",
            "category": "sapa_2a_2c_2r_child_supervision_c0_trap",
            "mode": "reference",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-19", "checkout": "2026-12-21", "nights": 2},
            "persona_expectation": {"target_persona": "P1_gia_dinh", "trip_type_supplied": True},
            "request_params": {
                "adults": 2,
                "children": 2,
                "rooms": 2,
                "city": "Sa Pa",
                "property_type": "Resort",
                "trip_type": "P1_gia_dinh",
                "trip_description": "gia đình 2 người lớn 2 trẻ em đi nghỉ dưỡng resort Sa Pa cần 2 phòng, mỗi phòng có 1 người lớn đi kèm 1 bé",
                "mode": "reference",
                "include_conditional_fit": False,
                "include_unknown_capacity": False,
                "top_n": 10
            },
            "complete_relevant_set": ["combo:ks204:lp172x2", "combo:ks204:lp172+lp173", "combo:ks204:lp173x2"],
            "relevance_by_key": {
                "combo:ks204:lp172x2": 3,
                "combo:ks204:lp172+lp173": 3,
                "combo:ks204:lp173x2": 2
            },
            "forbidden_keys": ["combo:ks204:lp172+lp174", "combo:ks204:lp173+lp174", "combo:ks204:lp174x2"],
            "forbidden_hotel_ids": [151, 185, 254],
            "domain_grading_rationale": "KS #204 Silk Path Grand Sapa is the sole Resort in Sa Pa (#151, #185, #254 are Khách sạn). Its 3 rooms are LP #172 (A=2,C=1,T=3), LP #173 (A=2,C=1,T=3), and LP #174 (A=4,C=0,T=4). Under BS-07 child supervision for (2A,2C,2R), each room must hold (1A,1C); because LP #174 has C=0 and LP #172/#173 have C=1, any pair containing LP #174 can hold at most 1 child (< 2) and is NOT_FIT."
        },
        {
            "id": "NH07",
            "bucket": "unseen_province_business_negation",
            "name": "Hạ Long Business Solo Stay + Hard Work Desk + Negation ('khách sạn công tác gần trung tâm, không lấy giường tầng, không cần spa')",
            "category": "ha_long_business_workdesk_negation_omitted_triptype",
            "mode": "reference",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-21", "checkout": "2026-12-23", "nights": 2},
            "persona_expectation": {"target_persona": "P2_cong_tac", "trip_type_supplied": False},
            "request_params": {
                "adults": 1,
                "children": 0,
                "rooms": 1,
                "city": "Hạ Long",
                "required_amenities": ["Bàn làm việc"],
                "preferred_amenities": ["Wifi miễn phí", "Lễ tân 24h"],
                "trip_type": None,
                "trip_description": "khách sạn công tác gần trung tâm Hạ Long có bàn làm việc, không lấy giường tầng, không cần spa",
                "negated_bed_types": ["bunk"],
                "indifferent_amenity_ids": [10],
                "mode": "reference",
                "include_conditional_fit": False,
                "include_unknown_capacity": False,
                "top_n": 10
            },
            "complete_relevant_set": ["lp:236", "lp:235"],
            "relevance_by_key": {
                "lp:236": 3,
                "lp:235": 3
            },
            "forbidden_keys": ["lp:234", "lp:237", "lp:427", "lp:435"],
            "domain_grading_rationale": "Across all 27 candidate rooms in Hạ Long, only LP #235 (Deluxe King Ocean View, rm_am=[15,20,21]) and LP #236 (Executive Bay View Suite, rm_am=[20], tight T=2 adult-only business fit) on KS #211 Wyndham Legend Halong have verified amenity #20 Bàn làm việc, zero bunk beds, and Wifi+24h reception."
        },
        {
            "id": "NH08",
            "bucket": "unseen_province_coastal_leisure",
            "name": "Quy Nhơn Coastal Small Family (2A+1C/1R, King Required + Soft Near-Beach/Balcony/Pool)",
            "category": "quy_nhon_king_bed_soft_coastal_amenities",
            "mode": "reference",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-21", "nights": 3},
            "persona_expectation": {"target_persona": "P3_nghi_duong", "trip_type_supplied": True},
            "request_params": {
                "adults": 2,
                "children": 1,
                "rooms": 1,
                "city": "Quy Nhơn",
                "bed_types": ["king"],
                "bed_mode": "required",
                "preferred_amenities": ["Gần biển", "Ban công riêng", "Hồ bơi"],
                "trip_type": "P3_nghi_duong",
                "trip_description": "nghỉ dưỡng biển Quy Nhơn cho gia đình nhỏ 2 người lớn 1 trẻ em, cần giường King ưu tiên có ban công riêng sát biển",
                "mode": "reference",
                "include_conditional_fit": False,
                "include_unknown_capacity": False,
                "top_n": 10
            },
            "complete_relevant_set": ["lp:239", "lp:311", "lp:308"],
            "relevance_by_key": {
                "lp:239": 3,
                "lp:311": 2,
                "lp:308": 1
            },
            "forbidden_keys": ["lp:238", "lp:309"],
            "domain_grading_rationale": "In Quy Nhơn (5 candidate rooms), Twin-only LP #238 and LP #309 fail bed_mode='required' for King bed (Grade 0). KS #215 Crown Retreat LP #239 (Pine Hill Bungalow King) satisfies all 3 soft amenities (#7 Gần biển, #15 Ban công riêng, #2 Hồ bơi) -> Grade 3; KS #239 Mường Thanh LP #311 (Executive Suite, Grade 2) and LP #308 (Deluxe King, Grade 1) satisfy capacity and King bed without #2/#7/#15."
        },
        {
            "id": "NH09",
            "bucket": "unseen_landmark_per_room_night_rack_budget",
            "name": "Vũng Tàu Unseen Landmark Bãi Sau (LM #15 <=1.5km) + Official Rack per_room_night Budget <=1.1M",
            "category": "vung_tau_bai_sau_per_room_night_strict_budget",
            "mode": "reference",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-20", "nights": 2},
            "persona_expectation": {"target_persona": "P5_uu_tien_tiet_kiem", "trip_type_supplied": True},
            "request_params": {
                "adults": 2,
                "children": 0,
                "rooms": 1,
                "landmark_query": "gần Bãi Sau",
                "radius_km": 1.5,
                "required_amenities": ["Tủ lạnh", "Bàn làm việc"],
                "budget": 1100000,
                "budget_scope": "per_room_night",
                "strict_budget": True,
                "trip_type": "P5_uu_tien_tiet_kiem",
                "trip_description": "khách sạn tiết kiệm gần Bãi Sau Thùy Vân Vũng Tàu có tủ lạnh và bàn làm việc giá dưới 1.1 triệu mỗi đêm",
                "mode": "reference",
                "include_conditional_fit": False,
                "include_unknown_capacity": False,
                "top_n": 10
            },
            "complete_relevant_set": ["lp:810", "lp:811", "lp:812"],
            "relevance_by_key": {
                "lp:810": 3,
                "lp:811": 3,
                "lp:812": 2
            },
            "forbidden_keys": ["lp:813", "lp:814", "lp:815", "lp:790", "lp:791", "lp:157"],
            "domain_grading_rationale": "LM #15 Bãi Sau (Thùy Vân) is unseen in S01..S23 and H01..H14. Within 1.5km, only KS #413 Annata Beach Hotel (0.730km) has VERIFIED_FIT rooms with both #12 Tủ lạnh and #20 Bàn làm việc: LP #810 (800k, Double, Grade 3), LP #811 (900k, Double+Bathtub, Grade 3), LP #812 (900k, Twin+Bathtub, Grade 2), whereas LP #814 (1.20M), LP #813 (1.35M), and LP #815 (1.50M) exceed 1,100,000 VND per_room_night."
        },
        {
            "id": "NH10",
            "bucket": "unseen_landmark_high_capacity_villa",
            "name": "Vũng Tàu Unseen Landmark Hồ Tràm (LM #19 <=5.0km) 6A+2C/1R Resort Villa (Rejects Homestay KS #431)",
            "category": "ho_tram_6a_2c_1r_resort_vs_homestay_purity",
            "mode": "reference",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-19", "checkout": "2026-12-21", "nights": 2},
            "persona_expectation": {"target_persona": "P4_di_theo_nhom", "trip_type_supplied": False},
            "request_params": {
                "adults": 6,
                "children": 2,
                "rooms": 1,
                "landmark_query": "gần Hồ Tràm",
                "radius_km": 5.0,
                "property_type": "Resort",
                "trip_type": None,
                "trip_description": "biệt thự resort nghỉ dưỡng gần khu du lịch Hồ Tràm cho đại gia đình 6 người lớn 2 trẻ em ở chung 1 căn",
                "mode": "reference",
                "include_conditional_fit": False,
                "include_unknown_capacity": False,
                "top_n": 10
            },
            "complete_relevant_set": ["lp:208", "lp:209"],
            "relevance_by_key": {
                "lp:209": 3,
                "lp:208": 3
            },
            "forbidden_hotel_ids": [431, 193, 172, 426],
            "forbidden_keys": ["lp:887", "lp:888", "lp:585", "lp:192", "lp:193"],
            "domain_grading_rationale": "LM #19 Hồ Tràm is unseen in S01..S23 and H01..H14. Within 5.0km, only KS #194 Sanctuary Ho Tram Resort (0.456km) has VERIFIED_FIT Resort villas for 6A+2C/1R: LP #208 and LP #209 (A=6, C=2, T=8, 3xKing, Grade 3). KS #431 Sala Hồ Tràm (#887, #888) has A>=6 but is Loai_Hinh='Homestay' and MUST NOT leak under property_type='Resort'."
        },
        {
            "id": "NH11",
            "bucket": "unseen_province_comfort_amenities",
            "name": "Cần Thơ Mekong 5-Star Comfort Stay (Hard: Wifi + Nhà hàng; Soft: Hồ bơi + Bữa sáng; Omitted trip_type)",
            "category": "can_tho_mekong_comfort_hard_soft_amenities",
            "mode": "reference",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-20", "nights": 2},
            "persona_expectation": {"target_persona": "P6_uu_tien_tien_nghi", "trip_type_supplied": False},
            "request_params": {
                "adults": 2,
                "children": 0,
                "rooms": 1,
                "city": "Cần Thơ",
                "required_amenities": ["Wifi miễn phí", "Nhà hàng"],
                "preferred_amenities": ["Hồ bơi", "Bữa sáng"],
                "trip_type": None,
                "trip_description": "khách sạn 5 sao Cần Thơ view sông tiện nghi cao cấp có hồ bơi và bữa sáng, không cần thuê xe đạp",
                "indifferent_amenity_ids": [29],
                "mode": "reference",
                "include_conditional_fit": False,
                "include_unknown_capacity": False,
                "top_n": 10
            },
            "complete_relevant_set": ["lp:217", "lp:218", "lp:272", "lp:274", "lp:275"],
            "relevance_by_key": {
                "lp:218": 3,
                "lp:217": 3,
                "lp:272": 2,
                "lp:275": 2,
                "lp:274": 1
            },
            "forbidden_keys": [],
            "domain_grading_rationale": "All 5 candidate rooms across Cần Thơ's 2 5-star hotels satisfy 2A/1R and hard amenities (#1 Wifi, #4 Nhà hàng). KS #207 TTC Hotel Cần Thơ (#218 Premier Mekong Suite, #217 Deluxe River View) additionally satisfies both soft amenities (#2 Hồ bơi, #8 Bữa sáng) -> Grade 3; KS #230 Mường Thanh Luxury Cần Thơ Suites (#272, #275 -> Grade 2) and Deluxe King (#274 -> Grade 1) lack #2 and #8."
        },
        {
            "id": "NH12",
            "bucket": "unseen_landmark_child_guard_4state",
            "name": "Hà Nội Unseen Landmark Văn Miếu - Quốc Tử Giám (LM #27 <=2.0km, 2A+1C/1R, Child-Null Guard + 4-State)",
            "category": "hanoi_van_mieu_unseen_landmark_child_guard",
            "mode": "reference",
            "closed_world_ground_truth": False,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-20", "nights": 2},
            "persona_expectation": {"target_persona": "P1_gia_dinh", "trip_type_supplied": True},
            "request_params": {
                "adults": 2,
                "children": 1,
                "rooms": 1,
                "landmark_query": "gần Văn Miếu Quốc Tử Giám",
                "radius_km": 2.0,
                "property_type": "Khách sạn",
                "trip_type": "P1_gia_dinh",
                "trip_description": "khách sạn gia đình gần Văn Miếu Quốc Tử Giám Hà Nội cho 2 người lớn và 1 trẻ em",
                "mode": "reference",
                "include_conditional_fit": True,
                "include_unknown_capacity": False,
                "top_n": 15
            },
            "expected_verified_hotels_subset": ["ks:441", "ks:3"],
            "expected_conditional_hotels_subset": ["ks:455", "ks:440"],
            "forbidden_keys": ["lp:1235", "lp:1236", "lp:978", "lp:979", "lp:980", "lp:981", "lp:982"],
            "expected_4state_assertions": {
                "lp:4": "VERIFIED_FIT",
                "lp:609": "VERIFIED_FIT",
                "lp:919": "VERIFIED_FIT",
                "lp:973": "CONDITIONAL_FIT",
                "lp:1237": "CONDITIONAL_FIT",
                "lp:1235": "NOT_FIT",
                "lp:978": "NOT_FIT"
            },
            "open_world_grading_rule": "Grade 3 for VERIFIED_FIT rooms within <=2.0km of LM #27 (A>=2, C>=1, T>=3, e.g. KS #441 Apricot 1.535km, KS #3 Hanoi Lake View 1.992km); Grade 2 for CONDITIONAL_FIT rooms with A=NULL and T>=3 (e.g. KS #455 Grand Mercure 0.288km #973..#977, KS #440 Mercure La Gare 0.661km #1237..#1238); Grade 0 if T<3 (#1235, #1236, #978..#982), if C=NULL/0 promoted to VERIFIED_FIT, or if UNKNOWN_CAPACITY leaks when include_unknown_capacity=false.",
            "domain_grading_rationale": "Tests unseen LM #27 Văn Miếu, strict exclusion of T=2 rooms for 3-guest (2A+1C) family query, child-null guard on VERIFIED_FIT, and clean VERIFIED_FIT > CONDITIONAL_FIT tier separation."
        },
        {
            "id": "NH13",
            "bucket": "bookable_total_stay_tax_inclusive",
            "name": "Hà Nội Operational 3-Night total_stay Tax-Inclusive Budget <=4.2M (LP #4 4.125M w/ 10% VAT Passes; LP #609 Excluded)",
            "category": "hanoi_3night_total_stay_tax_inclusive_bookable",
            "mode": "bookable",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-21", "nights": 3},
            "persona_expectation": {"target_persona": "P5_uu_tien_tiet_kiem", "trip_type_supplied": False},
            "request_params": {
                "adults": 2,
                "children": 1,
                "rooms": 1,
                "city": "Hà Nội",
                "checkin": "2026-12-18",
                "checkout": "2026-12-21",
                "nights": 3,
                "budget": 4200000,
                "budget_scope": "total_stay",
                "strict_budget": True,
                "bookable_only": True,
                "trip_type": None,
                "trip_description": "đặt phòng khách sạn Hà Nội 3 đêm tổng chi phí cả chuyến đã gồm thuế dưới 4.2 triệu cho 2 người lớn 1 bé",
                "top_n": 10
            },
            "tax_budget_math_proof": {
                "partner_vat_pct": 10.0,
                "partner_service_fee_pct": 0.0,
                "lp:4": {"nightly_vnd": 1250000.0, "pre_tax_3nights_vnd": 3750000.0, "tax_inclusive_3nights_vnd": 4125000.0, "within_4200000": True},
                "lp:609": {"nightly_vnd": 2100000.0, "pre_tax_3nights_vnd": 6300000.0, "tax_inclusive_3nights_vnd": 6930000.0, "within_4200000": False}
            },
            "complete_relevant_set": ["lp:4"],
            "relevance_by_key": {"lp:4": 3},
            "forbidden_keys": ["lp:609"],
            "domain_grading_rationale": "On KS #3 Hanoi Lake View Hotel (DOITAC VAT=10%), 3 nights in LP #4 costs 3,750,000 VND pre-tax and 4,125,000 VND tax-inclusive (<= 4,200,000 VND, Grade 3). LP #609 costs 6,300,000 pre-tax / 6,930,000 tax-inclusive and MUST be excluded."
        },
        {
            "id": "NH14",
            "bucket": "bookable_total_stay_tax_boundary_trap",
            "name": "TP.HCM 4-Night total_stay Tax-Sensitivity Trap <=4.5M (Rejects LP #2: 4.20M Pre-Tax vs 4.62M w/ 10% VAT!)",
            "category": "hcm_4night_total_stay_vat_overrun_trap",
            "mode": "bookable",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-22", "nights": 4},
            "persona_expectation": {"target_persona": "P5_uu_tien_tiet_kiem", "trip_type_supplied": True},
            "request_params": {
                "adults": 2,
                "children": 0,
                "rooms": 1,
                "city": "TP. Hồ Chí Minh",
                "checkin": "2026-12-18",
                "checkout": "2026-12-22",
                "nights": 4,
                "budget": 4500000,
                "budget_scope": "total_stay",
                "strict_budget": True,
                "bookable_only": True,
                "trip_type": "P5_uu_tien_tiet_kiem",
                "trip_description": "phòng tiết kiệm TP.HCM ở 4 đêm tổng thanh toán cuối cùng không quá 4.5 triệu đồng",
                "top_n": 10
            },
            "tax_budget_math_proof": {
                "partner_vat_pct": 10.0,
                "partner_service_fee_pct": 0.0,
                "lp:1": {"nightly_vnd": 429030.0, "pre_tax_4nights_vnd": 1716120.0, "tax_inclusive_4nights_vnd": 1887732.0, "within_4500000_tax_inclusive": True},
                "lp:2": {"nightly_vnd": 1050000.0, "pre_tax_4nights_vnd": 4200000.0, "tax_inclusive_4nights_vnd": 4620000.0, "within_4500000_pre_tax": True, "within_4500000_tax_inclusive": False}
            },
            "complete_relevant_set": ["lp:1"],
            "relevance_by_key": {"lp:1": 3},
            "forbidden_keys": ["lp:2", "lp:605", "lp:606", "lp:607", "lp:3", "lp:608"],
            "domain_grading_rationale": "Surgical tax-sensitivity holdout test: over 4 nights on KS #1 (10% VAT at dat-phong.php checkout), LP #2 is 4,200,000 VND pre-tax (<= 4.5M) but 4,620,000 VND tax-inclusive (> 4.5M ceiling!). A checkout-aligned tax-inclusive strict_budget filter MUST reject LP #2 and return ONLY LP #1 (1,887,732 VND tax-inclusive)."
        },
        {
            "id": "NH15",
            "bucket": "bookable_multiroom_k_gt_kmin_plus_1",
            "name": "TP.HCM 8 Adults Auto-Rooms K > K_min+1 Proof (per_night_total <=2.1M: K=2 & K=3 Fail; ONLY K=4 combo:ks1:lp1x4 Passes!)",
            "category": "auto_rooms_k_gt_kmin_plus_1_budget_feasibility",
            "mode": "bookable",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-20", "nights": 2},
            "persona_expectation": {"target_persona": "P4_di_theo_nhom", "trip_type_supplied": False},
            "request_params": {
                "adults": 8,
                "children": 0,
                "rooms": None,
                "rooms_mode": "auto",
                "city": "TP. Hồ Chí Minh",
                "checkin": "2026-12-18",
                "checkout": "2026-12-20",
                "nights": 2,
                "budget": 2100000,
                "budget_scope": "per_night_total",
                "strict_budget": True,
                "bookable_only": True,
                "trip_type": None,
                "trip_description": "đoàn 8 người lớn cần tự động ghép số phòng tiết kiệm tại TP.HCM tổng tiền phòng mỗi đêm dưới 2.1 triệu",
                "top_n": 10
            },
            "tax_budget_math_proof": {
                "k_min_for_8a_in_hcm": 2,
                "k_2_cheapest_combo_ks1_lp607x2": {"pre_tax_per_night_vnd": 3900000.0, "tax_inclusive_per_night_vnd": 4290000.0, "passes": False},
                "k_3_cheapest_combo_ks1_lp1x2_plus_lp607": {"pre_tax_per_night_vnd": 2808060.0, "tax_inclusive_per_night_vnd": 3088866.0, "passes": False},
                "k_4_combo_ks1_lp1x4": {"pre_tax_per_night_vnd": 1716120.0, "tax_inclusive_per_night_vnd": 1887732.0, "stock_avail": 8, "passes": True},
                "k_5_combo_ks1_lp1x5": {"pre_tax_per_night_vnd": 2145150.0, "tax_inclusive_per_night_vnd": 2359665.0, "passes": False}
            },
            "complete_relevant_set": ["combo:ks1:lp1x4"],
            "relevance_by_key": {"combo:ks1:lp1x4": 3},
            "forbidden_keys": ["combo:ks1:lp607x2", "combo:ks1:lp1x2+lp607", "combo:ks1:lp1x3+lp2", "combo:ks1:lp1x5", "combo:ks2:lp608x2"],
            "domain_grading_rationale": "In TP.HCM bookable inventory, max_adults=4 (LP #607/#608), so K_min = ceil(8/4) = 2. Any solver capped at [K_min, K_min+1] = [2, 3] finds min cost 3.90M at K=2 and 2.808M at K=3 (both > 2.10M) and falsely returns 0 results! Expanding K to 4 unlocks 4 x LP #1 (stock=8>=4, 8A exact, 1,716,120 pre-tax / 1,887,732 tax-inclusive <= 2.10M), while K=5 (2,145,150 pre-tax / 2,359,665 tax-inclusive) exceeds 2.10M."
        },
        {
            "id": "NH16",
            "bucket": "bookable_child_supervision_3r_and_tax",
            "name": "TP.HCM 3A+3C / 3 Rooms Child Supervision + per_night_total Tax Boundary <=3.5M",
            "category": "hcm_3a_3c_3r_bs07_supervision_and_vat_boundary",
            "mode": "bookable",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-20", "nights": 2},
            "persona_expectation": {"target_persona": "P1_gia_dinh", "trip_type_supplied": True},
            "request_params": {
                "adults": 3,
                "children": 3,
                "rooms": 3,
                "city": "TP. Hồ Chí Minh",
                "checkin": "2026-12-18",
                "checkout": "2026-12-20",
                "nights": 2,
                "budget": 3500000,
                "budget_scope": "per_night_total",
                "strict_budget": True,
                "bookable_only": True,
                "trip_type": "P1_gia_dinh",
                "trip_description": "3 gia đình nhỏ gồm 3 người lớn 3 trẻ em đặt 3 phòng tại TP.HCM tổng ngân sách mỗi đêm dưới 3.5 triệu",
                "top_n": 15
            },
            "tax_budget_math_proof": {
                "combo:ks1:lp1x3": {"pre_tax_per_night_vnd": 1287090.0, "tax_inclusive_per_night_vnd": 1415799.0, "passes": True},
                "combo:ks1:lp1+lp2+lp607_tax_trap": {"pre_tax_per_night_vnd": 3429030.0, "tax_inclusive_per_night_vnd": 3771933.0, "passes_pre_tax": True, "passes_tax_inclusive": False}
            },
            "complete_relevant_set": sorted(nh16_relevance.keys()),
            "relevance_by_key": nh16_relevance,
            "forbidden_keys": ["combo:ks1:lp1+lp2+lp607", "combo:ks1:lp1x2+lp605", "combo:ks1:lp605x2+lp607", "combo:ks1:lp605x3"],
            "domain_grading_rationale": "Verifies 3-room BS-07 child supervision (3A+3C across 3R rejects any combo whose rooms cannot collectively hold 3 children with >=1 adult in every child room, e.g. lp1x2+lp605 only has sum(C)=2<3) AND 10% VAT per_night_total boundary (lp1+lp2+lp607 is 3.429M pre-tax but 3.772M tax-inclusive > 3.50M)."
        },
        {
            "id": "NH17",
            "bucket": "bookable_long_stay_6nights_negation",
            "name": "TP.HCM 6-Night Operational Long Stay (1A/1R, Double/King Required + per_room_night <=1.6M w/ VAT + Negation)",
            "category": "hcm_6night_long_stay_double_king_vat_boundary",
            "mode": "bookable",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-24", "nights": 6},
            "persona_expectation": {"target_persona": "P7_luu_tru_dai_ngay", "trip_type_supplied": True},
            "request_params": {
                "adults": 1,
                "children": 0,
                "rooms": 1,
                "city": "TP. Hồ Chí Minh",
                "checkin": "2026-12-18",
                "checkout": "2026-12-24",
                "nights": 6,
                "bed_types": ["double", "king"],
                "bed_mode": "required",
                "budget": 1600000,
                "budget_scope": "per_room_night",
                "strict_budget": True,
                "bookable_only": True,
                "trip_type": "P7_luu_tru_dai_ngay",
                "trip_description": "lưu trú dài ngày 6 đêm tại TP.HCM cần phòng giường đôi hoặc King rộng rãi, không lấy giường đơn nhỏ",
                "negated_bed_types": ["single"],
                "top_n": 10
            },
            "tax_budget_math_proof": {
                "lp:2": {"pre_tax_per_night_vnd": 1050000.0, "tax_inclusive_per_night_vnd": 1155000.0, "within_1600000": True},
                "lp:606_tax_trap": {"pre_tax_per_night_vnd": 1550000.0, "tax_inclusive_per_night_vnd": 1705000.0, "within_1600000_pre_tax": True, "within_1600000_tax_inclusive": False}
            },
            "complete_relevant_set": ["lp:2"],
            "relevance_by_key": {"lp:2": 3},
            "forbidden_keys": ["lp:1", "lp:605", "lp:606", "lp:607", "lp:3", "lp:608"],
            "domain_grading_rationale": "LP #605 (1xSingle) and LP #1 (2xSingle) fail bed_types=['double','king'] required. LP #606 (1.55M pre-tax) becomes 1,705,000 VND/night with 10% VAT (> 1.60M!), leaving LP #2 (1.05M pre-tax / 1.155M tax-inclusive, G1:1xDouble) as the unique 6-night bookable match."
        },
        {
            "id": "NH18",
            "bucket": "unseen_landmark_can_ho_long_stay",
            "name": "TP.HCM Unseen Landmark Landmark 81 (LM #4 <=2.5km) + Căn hộ Purity + 7-Night Omitted trip_type Long Stay",
            "category": "landmark_81_can_ho_purity_and_child_null_subcheck",
            "mode": "reference",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-25", "nights": 7},
            "persona_expectation": {"target_persona": "P7_luu_tru_dai_ngay", "trip_type_supplied": False},
            "request_params": {
                "adults": 2,
                "children": 0,
                "rooms": 1,
                "landmark_query": "gần Landmark 81",
                "radius_km": 2.5,
                "property_type": "Căn hộ",
                "trip_type": None,
                "trip_description": "căn hộ dịch vụ lưu trú dài ngày 7 đêm gần tòa nhà Landmark 81 cho 2 người lớn",
                "mode": "reference",
                "include_conditional_fit": True,
                "include_unknown_capacity": True,
                "top_n": 10
            },
            "complete_relevant_set": ["lp:693", "lp:694", "lp:695", "lp:696", "lp:697", "lp:698"],
            "relevance_by_key": {
                "lp:694": 3,
                "lp:696": 3,
                "lp:693": 3,
                "lp:695": 2,
                "lp:697": 1,
                "lp:698": 1
            },
            "forbidden_hotel_ids": [169, 363, 188, 372],
            "sub_checks": [
                {
                    "sub_id": "NH18b_child_null_rejection_2A1C",
                    "request_override": {"adults": 2, "children": 1},
                    "assertion": "All 6 rooms of KS #378 (LP #693..#698) have So_Nguoi_Lon_Toi_Da in {2,4} and So_Tre_Em_Toi_Da=NULL, so for children=1 they MUST be classified NOT_FIT (0 results)."
                }
            ],
            "domain_grading_rationale": "LM #4 Landmark 81 is unseen in S01..S23 and H01..H14. Within 2.5km, KS #378 KunKin Garden Aparthotel (0.838km) is the sole 'Căn hộ' (LP #693..#698, all VERIFIED_FIT for 2A+0C; exact A=2 rooms #693,#694,#696 w/ TV/Bathtub are Grade 3, T=3 Duplex #695 Grade 2, oversized A=4 #697,#698 Grade 1). Nearby 'Khách sạn' (#169, #363, #188, #372) MUST be excluded."
        },
        {
            "id": "NH19",
            "bucket": "unseen_landmark_airport_business_4state",
            "name": "TP.HCM Unseen Landmark Sân bay Tân Sơn Nhất (LM #5 <=3.2km) Business Transit + 4-State Tier Ordering",
            "category": "tan_son_nhat_business_transit_4state_tiers",
            "mode": "reference",
            "closed_world_ground_truth": False,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-21", "checkout": "2026-12-22", "nights": 1},
            "persona_expectation": {"target_persona": "P2_cong_tac", "trip_type_supplied": True},
            "request_params": {
                "adults": 1,
                "children": 0,
                "rooms": 1,
                "landmark_query": "gần Sân bay Tân Sơn Nhất",
                "radius_km": 3.2,
                "property_type": "Khách sạn",
                "preferred_amenities": ["Wifi miễn phí", "Bàn làm việc"],
                "trip_type": "P2_cong_tac",
                "trip_description": "khách sạn công tác quá cảnh 1 đêm gần sân bay Tân Sơn Nhất ưu tiên có bàn làm việc và wifi miễn phí",
                "mode": "reference",
                "include_conditional_fit": True,
                "include_unknown_capacity": True,
                "top_n": 15
            },
            "expected_verified_hotels": ["ks:380", "ks:283"],
            "expected_conditional_hotels": ["ks:383"],
            "expected_unknown_hotels": ["ks:382", "ks:381", "ks:384"],
            "expected_4state_assertions": {
                "lp:699": "VERIFIED_FIT",
                "lp:484": "VERIFIED_FIT",
                "lp:715": "CONDITIONAL_FIT",
                "lp:711": "UNKNOWN_CAPACITY",
                "lp:705": "UNKNOWN_CAPACITY",
                "lp:721": "UNKNOWN_CAPACITY"
            },
            "open_world_grading_rule": "Within <=3.2km of LM #5 Tân Sơn Nhất: VERIFIED_FIT rooms with both #1 Wifi and #20 Work Desk (KS #380 Eastin Grand #699..#704) -> Grade 3; VERIFIED_FIT rooms with #1 Wifi only (KS #283 Mường Thanh Luxury SG #483..#486, except oversized A=3 #485 Grade 1) -> Grade 2; CONDITIONAL_FIT rooms (KS #383 Ibis Airport #715..#720) -> Grade 2 (must never outrank VERIFIED_FIT tier if tier-ordered); UNKNOWN_CAPACITY rooms (KS #382, #381, #384) -> Grade 1; any wrong 4-state label or hotel >3.2km -> Grade 0.",
            "domain_grading_rationale": "LM #5 Sân bay Tân Sơn Nhất is unseen in S01..S23 and H01..H14. Tests all three non-rejected 4-state tiers simultaneously around an airport hub where closer hotels (KS #383 1.18km CONDITIONAL_FIT, KS #382 1.81km UNKNOWN_CAPACITY) lack verified adult limits while KS #283 (2.73km) and KS #380 (3.04km) have VERIFIED_FIT."
        },
        {
            "id": "NH20",
            "bucket": "unseen_landmark_resort_4state_filter",
            "name": "Đà Nẵng Unseen Landmark Ngũ Hành Sơn (LM #38 <=3.5km) Luxury Resort + Exclude UNKNOWN_CAPACITY",
            "category": "ngu_hanh_son_resort_verified_and_conditional_only",
            "mode": "reference",
            "closed_world_ground_truth": False,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-21", "nights": 3},
            "persona_expectation": {"target_persona": "P6_uu_tien_tien_nghi", "trip_type_supplied": False},
            "request_params": {
                "adults": 2,
                "children": 0,
                "rooms": 1,
                "landmark_query": "gần Ngũ Hành Sơn",
                "radius_km": 3.5,
                "property_type": "Resort",
                "preferred_amenities": ["Ban công riêng", "Bồn tắm nằm"],
                "trip_type": None,
                "trip_description": "resort nghỉ dưỡng tiện nghi cao cấp gần Ngũ Hành Sơn Đà Nẵng có ban công riêng và bồn tắm nằm, không cần phòng họp",
                "indifferent_amenity_ids": [27],
                "mode": "reference",
                "include_conditional_fit": True,
                "include_unknown_capacity": False,
                "top_n": 15
            },
            "expected_verified_hotels": ["ks:501"],
            "expected_conditional_hotels": ["ks:507"],
            "forbidden_hotel_ids": [511, 508, 510],
            "expected_4state_assertions": {
                "lp:1278": "VERIFIED_FIT",
                "lp:1294": "CONDITIONAL_FIT",
                "lp:1132": "UNKNOWN_CAPACITY_EXCLUDED",
                "lp:1299": "UNKNOWN_CAPACITY_EXCLUDED",
                "lp:1128": "UNKNOWN_CAPACITY_EXCLUDED"
            },
            "open_world_grading_rule": "Within <=3.5km of LM #38 Ngũ Hành Sơn: KS #501 Olalani Resort VERIFIED_FIT rooms with #15+#16 (e.g. LP #1278) -> Grade 3, other VERIFIED_FIT rooms on KS #501 -> Grade 2; KS #507 Danang Marriott CONDITIONAL_FIT rooms (A=NULL, T in {3,5}) -> Grade 2 (T=3) / Grade 1 (T=5); KS #511 Meliá, KS #508 Crowne Plaza, and KS #510 Tia Wellness have A=NULL, T=NULL (UNKNOWN_CAPACITY) and MUST be excluded (Grade 0).",
            "domain_grading_rationale": "LM #38 Danh thắng Ngũ Hành Sơn is unseen in S01..S23 and H01..H14. Verifies strict filtering of UNKNOWN_CAPACITY resorts (#511, #508, #510) while surfacing VERIFIED_FIT (#501) above CONDITIONAL_FIT (#507)."
        },
        {
            "id": "NH21",
            "bucket": "bookable_heterogeneous_3room_split",
            "name": "Đà Nẵng 7 Adults / 3 Rooms Non-Trivial Heterogeneous Split (combo:ks4:lp5x2+lp6 Unique w/ 10% VAT <=7.5M)",
            "category": "danang_7a_3r_heterogeneous_split_and_vat_boundary",
            "mode": "bookable",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": False,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-20", "nights": 2},
            "persona_expectation": {"target_persona": "P4_di_theo_nhom", "trip_type_supplied": True},
            "request_params": {
                "adults": 7,
                "children": 0,
                "rooms": 3,
                "city": "Đà Nẵng",
                "checkin": "2026-12-18",
                "checkout": "2026-12-20",
                "nights": 2,
                "budget": 7500000,
                "budget_scope": "per_night_total",
                "strict_budget": True,
                "bookable_only": True,
                "trip_type": "P4_di_theo_nhom",
                "trip_description": "nhóm 7 người lớn đặt 3 phòng resort Đà Nẵng tổng chi phí mỗi đêm gồm thuế không quá 7.5 triệu",
                "top_n": 10
            },
            "tax_budget_math_proof": {
                "combo:ks4:lp5x3_under_capacity": {"sum_adults": 6, "passes": False},
                "combo:ks4:lp5x2+lp6": {"sum_adults": 7, "pre_tax_per_night_vnd": 6400000.0, "tax_inclusive_per_night_vnd": 7040000.0, "passes": True},
                "combo:ks4:lp5x2+lp610_tax_trap": {"sum_adults": 9, "pre_tax_per_night_vnd": 7400000.0, "tax_inclusive_per_night_vnd": 8140000.0, "passes_pre_tax": True, "passes_tax_inclusive": False}
            },
            "complete_relevant_set": ["combo:ks4:lp5x2+lp6"],
            "relevance_by_key": {"combo:ks4:lp5x2+lp6": 3},
            "forbidden_keys": ["combo:ks4:lp5x3", "combo:ks4:lp5x2+lp610", "combo:ks4:lp5+lp6x2", "combo:ks4:lp6x3"],
            "domain_grading_rationale": "Homogeneous 3xLP #5 only holds 6 adults (< 7, NOT_FIT). Heterogeneous 2xLP #5 + 1xLP #6 holds exact 7 adults at 6.40M pre-tax / 7.04M tax-inclusive (<= 7.50M, Grade 3). Meanwhile 2xLP #5 + 1xLP #610 is 7.40M pre-tax but 8.14M tax-inclusive (> 7.50M) and MUST be rejected."
        },
        {
            "id": "NH22",
            "bucket": "zero_match_counterfactual",
            "name": "Zero-Match Counterfactual #1: Phú Quốc bookable_only=true (0 mo_ban Inventory; Must Not Leak tham_khao Resorts)",
            "category": "zero_match_phu_quoc_bookable_only_counterfactual",
            "mode": "bookable",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": True,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-20", "nights": 2},
            "request_params": {
                "adults": 2,
                "children": 1,
                "rooms": 1,
                "city": "Phú Quốc",
                "bookable_only": True,
                "trip_type": "P1_gia_dinh",
                "trip_description": "đặt phòng trực tuyến ngay tại Phú Quốc cho gia đình 2 người lớn 1 trẻ em",
                "top_n": 10
            },
            "complete_relevant_set": [],
            "relevance_by_key": {},
            "forbidden_hotel_ids": [202, 203, 226],
            "required_counterfactual_hints": ["switch_to_reference_consultation_mode_in_phu_quoc", "widen_city_to_bookable_beach_destination"],
            "domain_grading_rationale": "Phú Quốc has 3 tham_khao hotels (7 rooms) and 0 mo_ban operational bookable rooms. Must return 0 primary results (0 tham_khao leakage) and honest counterfactual guidance."
        },
        {
            "id": "NH23",
            "bucket": "zero_match_counterfactual",
            "name": "Zero-Match Counterfactual #2: TP.HCM 4A+2C / 2R, 3 Nights, total_stay <=2.4M Bookable (Min Possible = 2.8316M w/ VAT)",
            "category": "zero_match_multiroom_total_stay_budget_counterfactual",
            "mode": "bookable",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": True,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-21", "nights": 3},
            "request_params": {
                "adults": 4,
                "children": 2,
                "rooms": 2,
                "city": "TP. Hồ Chí Minh",
                "checkin": "2026-12-18",
                "checkout": "2026-12-21",
                "nights": 3,
                "budget": 2400000,
                "budget_scope": "total_stay",
                "strict_budget": True,
                "bookable_only": True,
                "trip_type": "P5_uu_tien_tiet_kiem",
                "trip_description": "gia đình 4 người lớn 2 trẻ em cần 2 phòng tại TP.HCM trong 3 đêm tổng cộng dưới 2.4 triệu",
                "top_n": 10
            },
            "complete_relevant_set": [],
            "relevance_by_key": {},
            "forbidden_keys": ["combo:ks1:lp1x2"],
            "required_counterfactual_hints": ["increase_total_stay_budget_to_at_least_2832000_vnd", "reduce_stay_nights"],
            "domain_grading_rationale": "Cheapest 2-room bookable combo for 4A+2C in TP.HCM is 2xLP #1 across 3 nights = 2,574,180 VND pre-tax / 2,831,598 VND tax-inclusive (> 2,400,000 VND). Must return 0 primary matches and suggest raising total_stay budget."
        },
        {
            "id": "NH24",
            "bucket": "zero_match_counterfactual",
            "name": "Zero-Match Counterfactual #3: Huế 5A/1R + Impossible Hard Amenities ('Bãi biển riêng', 'Trạm sạc xe điện')",
            "category": "zero_match_hue_impossible_capacity_and_hard_amenities",
            "mode": "reference",
            "closed_world_ground_truth": True,
            "is_zero_match_expected": True,
            "stay_window": {"checkin": "2026-12-18", "checkout": "2026-12-20", "nights": 2},
            "request_params": {
                "adults": 5,
                "children": 0,
                "rooms": 1,
                "city": "Huế",
                "required_amenities": ["Bãi biển riêng", "Trạm sạc xe điện"],
                "mode": "reference",
                "include_conditional_fit": True,
                "include_unknown_capacity": True,
                "top_n": 10
            },
            "complete_relevant_set": [],
            "relevance_by_key": {},
            "forbidden_hotel_ids": [195, 280, 301],
            "required_counterfactual_hints": ["increase_rooms_to_3", "relax_required_amenities"],
            "domain_grading_rationale": "Max single-room adult capacity in Huế is 2 (all 9 rooms have A=2, T=3), and 0 hotels in Huế possess amenity #31 Bãi biển riêng or #30 Trạm sạc xe điện. Must return 0 primary matches and multi-axis relaxation hints."
        }
    ]

    # Assemble the 14 independent multi-hotel service holdout scenarios NHS01..NHS14
    service_holdout_nhs14: List[Dict[str, Any]] = [
        {
            "id": "NHS01",
            "hotel_id": 143,
            "hotel_name": "Caravelle Saigon",
            "city": "TP. Hồ Chí Minh",
            "room_type_id": first_room_for_service_ks[143],
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 143,
                "room_type_id": first_room_for_service_ks[143],
                "adults": 1,
                "children": 0,
                "rooms": 1,
                "nights": 2,
                "trip_type": "P2_cong_tac",
                "service_budget": None,
                "service_needs": ["hoi_hop", "dua_don"],
                "top_k": 5
            },
            "expected_included_service_ids": [],
            "relevance_by_service_id": {"dv:71": 3, "dv:70": 3, "dv:69": 1},
            "governance_assertions": {"zero_auto_selected_paid": True, "zero_empirical_vn_prob_claim": True},
            "domain_grading_rationale": "On KS #143 Caravelle Saigon (unscored in BC178B), corporate MICE guest requesting meeting + transfer prioritizes #71 Tư vấn hội họp & sự kiện (Grade 3) and #70 Xe Limousine đưa đón (Grade 3) ahead of #69 KARA Spa (Grade 1)."
        },
        {
            "id": "NHS02",
            "hotel_id": 149,
            "hotel_name": "Furama Resort Danang",
            "city": "Đà Nẵng",
            "room_type_id": first_room_for_service_ks[149],
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 149,
                "room_type_id": first_room_for_service_ks[149],
                "adults": 2,
                "children": 1,
                "rooms": 1,
                "nights": 3,
                "trip_type": None,
                "service_budget": None,
                "service_needs": [],
                "top_k": 5
            },
            "expected_included_service_ids": [],
            "relevance_by_service_id": {"dv:76": 3, "dv:75": 2, "dv:77": 1},
            "governance_assertions": {"zero_auto_selected_paid": True, "zero_empirical_vn_prob_claim": True},
            "domain_grading_rationale": "Natural omitted-trip_type family resort stay (2A+1C, 3 nights) on KS #149 Furama Resort: #76 Đặt bàn ẩm thực (Grade 3) and #75 V-Senses Wellness & Spa (Grade 2) outrank corporate #77 Tư vấn hội họp ICP (Grade 1)."
        },
        {
            "id": "NHS03",
            "hotel_id": 155,
            "hotel_name": "The Imperial Hotel Vung Tau",
            "city": "Vũng Tàu",
            "room_type_id": first_room_for_service_ks[155],
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 155,
                "room_type_id": first_room_for_service_ks[155],
                "adults": 4,
                "children": 0,
                "rooms": 2,
                "nights": 2,
                "trip_type": "P4_di_theo_nhom",
                "service_budget": None,
                "service_needs": ["dua_don", "am_thuc"],
                "top_k": 5
            },
            "expected_included_service_ids": [],
            "relevance_by_service_id": {"dv:89": 3, "dv:90": 3, "dv:88": 1},
            "governance_assertions": {"zero_auto_selected_paid": True, "zero_empirical_vn_prob_claim": True},
            "domain_grading_rationale": "4-adult group traveling HCM–Vũng Tàu on KS #155 prioritizes #89 Xe đưa đón 2 chiều TP.HCM–Vũng Tàu (Grade 3) and #90 Đặt bàn ẩm thực & Trà chiều (Grade 3) over individual #88 Roman Spa (Grade 1)."
        },
        {
            "id": "NHS04",
            "hotel_id": 168,
            "hotel_name": "Khách sạn Sofitel Legend Métropole Hanoï",
            "city": "Hà Nội",
            "room_type_id": first_room_for_service_ks[168],
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 168,
                "room_type_id": first_room_for_service_ks[168],
                "adults": 1,
                "children": 0,
                "rooms": 1,
                "nights": 2,
                "trip_type": None,
                "service_budget": None,
                "service_needs": ["hoi_nghi"],
                "top_k": 5
            },
            "expected_included_service_ids": [],
            "relevance_by_service_id": {"dv:74": 3, "dv:73": 2, "dv:72": 1},
            "governance_assertions": {"zero_auto_selected_paid": True, "zero_empirical_vn_prob_claim": True},
            "domain_grading_rationale": "Omitted-trip_type solo executive at KS #168 Metropole requesting conference/business support prioritizes #74 Tư vấn hội nghị & Business Centre (Grade 3) and #73 Luxury Limousine Service (Grade 2) ahead of #72 Le Spa (Grade 1)."
        },
        {
            "id": "NHS05",
            "hotel_id": 195,
            "hotel_name": "Khách sạn Saigon Morin",
            "city": "Huế",
            "room_type_id": first_room_for_service_ks[195],
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 195,
                "room_type_id": first_room_for_service_ks[195],
                "adults": 2,
                "children": 0,
                "rooms": 1,
                "nights": 3,
                "trip_type": "P3_nghi_duong",
                "service_budget": None,
                "service_needs": ["tour", "am_thuc"],
                "top_k": 5
            },
            "expected_included_service_ids": [],
            "relevance_by_service_id": {"dv:83": 3, "dv:84": 3, "dv:82": 2},
            "governance_assertions": {"zero_auto_selected_paid": True, "zero_empirical_vn_prob_claim": True},
            "domain_grading_rationale": "Cultural leisure stay in Huế on KS #195 Saigon Morin with explicit tour + royal dining intent prioritizes #83 Dịch vụ Tour Desk Cố đô Huế (Grade 3) and #84 Tiệc cung đình Le Royal (Grade 3) above #82 Massage & Sauna (Grade 2)."
        },
        {
            "id": "NHS06",
            "hotel_id": 202,
            "hotel_name": "Salinda Resort Phu Quoc Island",
            "city": "Phú Quốc",
            "room_type_id": first_room_for_service_ks[202],
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 202,
                "room_type_id": first_room_for_service_ks[202],
                "adults": 2,
                "children": 0,
                "rooms": 1,
                "nights": 2,
                "trip_type": "P5_uu_tien_tiet_kiem",
                "service_budget": 0,
                "service_needs": [],
                "top_k": 5
            },
            "expected_included_service_ids": [],
            "relevance_by_service_id": {"dv:79": 3, "dv:78": 1},
            "governance_assertions": {"zero_auto_selected_paid": True, "complimentary_ranks_first_on_zero_budget": True},
            "domain_grading_rationale": "KS #202 Salinda Phú Quốc offers complimentary #79 Đưa đón sân bay PQC (Mien_Phi=1, Gia_Dich_Vu=0) alongside unpriced #78 Qi'sense Spa (Mien_Phi=0, Gia_Dich_Vu=NULL). Under P5 budget mode (service_budget=0), free #79 MUST rank #1 (Grade 3)."
        },
        {
            "id": "NHS07",
            "hotel_id": 204,
            "hotel_name": "Silk Path Grand Sapa Resort & Spa",
            "city": "Sa Pa",
            "room_type_id": first_room_for_service_ks[204],
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 204,
                "room_type_id": first_room_for_service_ks[204],
                "adults": 2,
                "children": 0,
                "rooms": 1,
                "nights": 3,
                "trip_type": "P6_uu_tien_tien_nghi",
                "service_budget": None,
                "service_needs": ["spa"],
                "top_k": 5
            },
            "expected_included_service_ids": [],
            "relevance_by_service_id": {"dv:80": 3, "dv:81": 2},
            "governance_assertions": {"zero_auto_selected_paid": True, "zero_empirical_vn_prob_claim": True},
            "domain_grading_rationale": "Comfort couple stay at KS #204 Silk Path Sapa with explicit spa request ranks #80 Chi Spa (Grade 3) ahead of #81 Đặt bàn nhà hàng Olivio / Samu (Grade 2)."
        },
        {
            "id": "NHS08",
            "hotel_id": 206,
            "hotel_name": "Emeralda Resort Ninh Bình",
            "city": "Ninh Bình",
            "room_type_id": first_room_for_service_ks[206],
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 206,
                "room_type_id": first_room_for_service_ks[206],
                "adults": 2,
                "children": 2,
                "rooms": 2,
                "nights": 2,
                "trip_type": None,
                "service_budget": None,
                "service_needs": ["tour_sinh_thai"],
                "top_k": 5
            },
            "expected_included_service_ids": [],
            "relevance_by_service_id": {"dv:86": 3, "dv:87": 3, "dv:85": 1},
            "governance_assertions": {"zero_auto_selected_paid": True, "zero_empirical_vn_prob_claim": True},
            "domain_grading_rationale": "Omitted-trip_type family stay (2A+2C, 2R) at KS #206 Emeralda Ninh Bình requesting eco-tour ranks #86 Đặt tour sinh thái Ninh Bình (Grade 3) and #87 Đặt bàn nhà hàng Sen / Organic (Grade 3) ahead of #85 La Cochinchine Spa (Grade 1)."
        },
        {
            "id": "NHS09",
            "hotel_id": 211,
            "hotel_name": "Wyndham Legend Halong",
            "city": "Hạ Long",
            "room_type_id": 236,
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 211,
                "room_type_id": 236,
                "adults": 2,
                "children": 0,
                "rooms": 1,
                "nights": 2,
                "trip_type": "P2_cong_tac",
                "service_budget": None,
                "service_needs": ["hoi_hop"],
                "top_k": 5
            },
            "expected_included_service_ids": [],
            "relevance_by_service_id": {"dv:91": 3, "dv:92": 2},
            "governance_assertions": {"zero_auto_selected_paid": True, "zero_empirical_vn_prob_claim": True},
            "domain_grading_rationale": "Corporate stay on KS #211 Wyndham Legend Halong LP #236 ranks #91 Tư vấn hội họp & sự kiện (Grade 3) above #92 Đặt bàn ẩm thực (Grade 2)."
        },
        {
            "id": "NHS10",
            "hotel_id": 239,
            "hotel_name": "Mường Thanh Quy Nhơn",
            "city": "Quy Nhơn",
            "room_type_id": 308,
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 239,
                "room_type_id": 308,
                "adults": 2,
                "children": 1,
                "rooms": 1,
                "nights": 3,
                "trip_type": None,
                "service_budget": None,
                "service_needs": ["dua_don_san_bay"],
                "top_k": 5
            },
            "expected_included_service_ids": [],
            "relevance_by_service_id": {"dv:64": 3, "dv:62": 2, "dv:63": 1},
            "governance_assertions": {"zero_auto_selected_paid": True, "zero_empirical_vn_prob_claim": True},
            "domain_grading_rationale": "Omitted-trip_type family stay (2A+1C) at KS #239 Mường Thanh Quy Nhơn requesting airport transfer ranks #64 Đưa đón sân bay (Grade 3) > #62 Nhà hàng Hoa Hướng Dương (Grade 2) > #63 Spa (Grade 1)."
        },
        {
            "id": "NHS11",
            "hotel_id": 262,
            "hotel_name": "Mường Thanh Luxury Sông Lam",
            "city": "Vinh",
            "room_type_id": first_room_for_service_ks[262],
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 262,
                "room_type_id": first_room_for_service_ks[262],
                "adults": 1,
                "children": 0,
                "rooms": 1,
                "nights": 6,
                "trip_type": None,
                "service_budget": None,
                "service_needs": [],
                "top_k": 5
            },
            "expected_included_service_ids": [],
            "relevance_by_service_id": {"dv:67": 3, "dv:68": 3, "dv:66": 2, "dv:65": 1},
            "governance_assertions": {"zero_auto_selected_paid": True, "zero_empirical_vn_prob_claim": True},
            "domain_grading_rationale": "True natural omitted-trip_type 6-night solo stay at KS #262 Mường Thanh Sông Lam (Vinh): long-stay context (nights=6 >= 5) must prioritize #67 Giặt ủi (Grade 3) and #68 Đưa đón sân bay (Grade 3) ahead of #66 Majestic Spa (Grade 2) and #65 Lobby/Piano Bar (Grade 1)."
        },
        {
            "id": "NHS12",
            "hotel_id": 4,
            "hotel_name": "Danang Beach Resort",
            "city": "Đà Nẵng",
            "room_type_id": 6,
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 4,
                "room_type_id": 6,
                "adults": 3,
                "children": 1,
                "rooms": 1,
                "nights": 3,
                "checkout_date": "2026-12-21",
                "trip_type": "P3_nghi_duong",
                "service_budget": None,
                "service_needs": [],
                "top_k": 5
            },
            "expected_included_service_ids": ["dv:96", "dv:97"],
            "forbidden_in_upsell_ranked_services": ["dv:96", "dv:97"],
            "relevance_by_service_id": {"dv:98": 3, "dv:93": 3, "dv:95": 2, "dv:94": 1},
            "governance_assertions": {"zero_double_charge_room_included": True, "zero_auto_selected_paid": True},
            "domain_grading_rationale": "BC178B only tested KS #4 on LP #5; on LP #6 Beach Suite, LOAI_PHONG_DICHVU marks #96 Trả phòng muộn đến 15:00 as Bao_Gom_Trong_Gia_Phong=1 alongside hotel-included #97 Bữa sáng Buffet. BOTH #96 and #97 MUST move to included_services (0 double-charge upsell!), leaving #98 Spa (Grade 3) and #93 Airport Transfer (Grade 3) at top of ranked_services."
        },
        {
            "id": "NHS13",
            "hotel_id": 1,
            "hotel_name": "Saigon Central Hotel",
            "city": "TP. Hồ Chí Minh",
            "room_type_id": 1,
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 1,
                "room_type_id": 1,
                "adults": 2,
                "children": 0,
                "rooms": 2,
                "nights": 2,
                "checkout_date": "2026-12-20",
                "trip_type": None,
                "service_budget": None,
                "service_needs": ["giat_ui", "mien_phi"],
                "top_k": 5
            },
            "expected_included_service_ids": ["dv:97"],
            "forbidden_in_upsell_ranked_services": ["dv:97"],
            "relevance_by_service_id": {"dv:94": 3, "dv:95": 3, "dv:96": 1, "dv:93": 1},
            "governance_assertions": {"zero_double_charge_room_included": True, "zero_auto_selected_paid": True},
            "domain_grading_rationale": "True natural UI flow (both trip_type=None AND service_budget=None — fixing BC178B's synthetic service_budget=150k leakage!) on KS #1 LP #1 Superior Twin with explicit low-cost/free service_needs=['giat_ui','mien_phi']: #94 Giặt ủi nhanh (70k, Grade 3) and #95 Nước uống chào mừng (0 VND free, Grade 3) must rank above #96 (200k) and #93 (300k)."
        },
        {
            "id": "NHS14",
            "hotel_id": 2,
            "hotel_name": "Saigon Luxury Palace",
            "city": "TP. Hồ Chí Minh",
            "room_type_id": 608,
            "unscored_in_bc178b_dev": True,
            "request_params": {
                "hotel_id": 2,
                "room_type_id": 608,
                "adults": 4,
                "children": 1,
                "rooms": 2,
                "nights": 2,
                "checkout_date": "2026-12-20",
                "trip_type": "P1_gia_dinh",
                "service_budget": None,
                "service_needs": [],
                "top_k": 5
            },
            "expected_included_service_ids": ["dv:97"],
            "forbidden_in_upsell_ranked_services": ["dv:97"],
            "relevance_by_service_id": {"dv:93": 3, "dv:94": 3, "dv:95": 2, "dv:96": 2, "dv:98": 2},
            "sub_checks": [
                {
                    "sub_id": "NHS14b_checkout_turnover_96_exhausted",
                    "fixture_mutation": "On cloned service/inventory catalog for LP #608 (2 rooms requested) on checkout_date='2026-12-20', set next-day incoming demand / #96 late-checkout holds so remaining #96 turnover capacity < 2.",
                    "assertion": "dv:96 MUST NOT appear as an available selectable item in ranked_services (either excluded to rejected_services or marked unavailable with allow_select=false), preventing #96 turnover over-allocation; all paid items MUST maintain default_selected=false."
                }
            ],
            "governance_assertions": {"zero_double_charge_room_included": True, "zero_auto_selected_paid": True, "enforce_direction1_96_turnover": True},
            "domain_grading_rationale": "BC178B only tested KS #2 on LP #3 (where #96 was room-included, never exercising paid #96 turnover on KS #2!). On LP #608 Executive Family Suite (2 rooms), #96 (300k) is paid and must obey Direction-1 checkout-date turnover capacity as well as non-auto-selection."
        }
    ]

    # Verify 100% Disjointness against S01..S23, H01..H14, and BC178B's 28 service dev tuples
    s23_data = json.loads((AI_ROOT / "tests" / "bc177_domain_rule_benchmark.json").read_text(encoding="utf-8"))
    h14_data = json.loads((REPO_ROOT / "evidence" / "bc178" / "06_arch_blueprint" / "bc178_holdout_scenarios.json").read_text(encoding="utf-8"))

    prior_ids = {s["id"] for s in s23_data["scenarios"]} | {s["id"] for s in h14_data["scenarios"]}
    new_ids = {s["id"] for s in scenarios_nh24} | {s["id"] for s in service_holdout_nhs14}
    assert len(prior_ids & new_ids) == 0

    def query_sig(p: Dict[str, Any]) -> Tuple[Any, ...]:
        return (
            int(p.get("adults") or 0),
            int(p.get("children") or 0),
            p.get("rooms"),
            str(p.get("rooms_mode") or ""),
            str(p.get("city") or ""),
            str(p.get("landmark_query") or ""),
            str(p.get("property_type") or ""),
            p.get("budget"),
            str(p.get("budget_scope") or "per_room_night"),
            tuple(sorted(p.get("bed_types") or [])),
            tuple(sorted(p.get("required_amenities") or [])),
            bool(p.get("bookable_only")),
        )

    prior_sigs = {query_sig(s.get("params") or s.get("request_params") or s) for s in s23_data["scenarios"]}
    prior_sigs |= {query_sig(s["request_params"]) for s in h14_data["scenarios"]}
    nh_sigs = [query_sig(s["request_params"]) for s in scenarios_nh24]
    assert len(set(nh_sigs)) == 24, "All 24 NH01..NH24 query signatures must be mutually distinct!"
    assert len(prior_sigs & set(nh_sigs)) == 0, f"Found signature collision with S01..S23 / H01..H14: {prior_sigs & set(nh_sigs)}"

    # BC178B 28 service dev tuples were {(P, ks, lp) for P in P1..P7 for (ks, lp) in [(1,2), (2,3), (3,4), (4,5)]}
    bc178b_dev_ks_lp = {(1, 2), (2, 3), (3, 4), (4, 5)}
    nhs_ks_lp = {(int(s["hotel_id"]), int(s["room_type_id"])) for s in service_holdout_nhs14}
    assert len(bc178b_dev_ks_lp & nhs_ks_lp) == 0, f"Collision with BC178B dev (ks, lp): {bc178b_dev_ks_lp & nhs_ks_lp}"

    # Verify required coverage dimensions across NH01..NH24
    covered_provinces = {
        s["request_params"].get("city")
        or (
            "Đà Lạt" if "Tuyền Lâm" in str(s["request_params"].get("landmark_query"))
            else "Vũng Tàu" if any(k in str(s["request_params"].get("landmark_query")) for k in ("Bãi Sau", "Hồ Tràm"))
            else "Hà Nội" if "Văn Miếu" in str(s["request_params"].get("landmark_query"))
            else "TP. Hồ Chí Minh" if any(k in str(s["request_params"].get("landmark_query")) for k in ("Landmark 81", "Tân Sơn Nhất"))
            else "Đà Nẵng" if "Ngũ Hành Sơn" in str(s["request_params"].get("landmark_query"))
            else ""
        )
        for s in scenarios_nh24
    }
    required_12_provinces = {
        "Huế", "Hội An", "Nha Trang", "Phú Quốc", "Đà Lạt", "Sa Pa",
        "Hạ Long", "Quy Nhơn", "Vũng Tàu", "Cần Thơ", "Hà Nội", "TP. Hồ Chí Minh"
    }
    assert required_12_provinces.issubset(covered_provinces), f"Missing provinces: {required_12_provinces - covered_provinces}"

    budget_scopes_covered = {s["request_params"].get("budget_scope") for s in scenarios_nh24 if s["request_params"].get("budget")}
    assert budget_scopes_covered == {"per_room_night", "per_night_total", "total_stay"}

    explicit_personas = {s["persona_expectation"]["target_persona"] for s in scenarios_nh24 if s.get("persona_expectation", {}).get("trip_type_supplied") is True}
    omitted_personas = {s["persona_expectation"]["target_persona"] for s in scenarios_nh24 if s.get("persona_expectation", {}).get("trip_type_supplied") is False}
    all_7_personas = {
        "P1_gia_dinh", "P2_cong_tac", "P3_nghi_duong", "P4_di_theo_nhom",
        "P5_uu_tien_tiet_kiem", "P6_uu_tien_tien_nghi", "P7_luu_tru_dai_ngay"
    }
    assert explicit_personas == all_7_personas, f"Missing explicit persona: {all_7_personas - explicit_personas}"
    assert omitted_personas == all_7_personas, f"Missing omitted persona: {all_7_personas - omitted_personas}"
    assert sum(1 for s in scenarios_nh24 if s["is_zero_match_expected"]) == 3

    # Verify ZERO recommender / ML modules were imported!
    forbidden_modules = [
        "xgboost", "sklearn", "joblib", "scipy",
        "src.goi_y_ket_hop", "src.bo_giai_to_hop_phong", "src.goi_y_dich_vu",
        "src.goi_y_theo_noi_dung", "src.bc178b", "src.bc178b.train_recommenders_bc178b",
    ]
    loaded_forbidden = [m for m in forbidden_modules if m in sys.modules]
    assert not loaded_forbidden, f"BLINDNESS VIOLATION — forbidden modules loaded: {loaded_forbidden}"

    manifest_payload: Dict[str, Any] = {
        "schema_version": "bc179_sealed_independent_holdout_v1",
        "benchmark_id": "BC179_INDEPENDENT_SEALED_HOLDOUT_NH01_NH24_AND_NHS01_NHS14",
        "authored_date": "2026-12-08",
        "authored_by": "bc179-w1-holdout-aud (BC179 Wave 1 Worker B — Independent Sealed Holdout Architect & Provenance Auditor)",
        "audit_ids": ["AUD-BC179-02", "AUD-BC179-08"],
        "benchmark_provenance_classification": "pre_wave2_sealed_model_independent_domain_specification_holdout (agent_authored_from_readonly_mariadb_zero_model_execution)",
        "blind_evaluation_governance": {
            "wave1_construction_blindness": "Constructed strictly from read-only MariaDB relational schema, Haversine coordinates, DOITAC VAT/service-fee rates, structured beds, and verified amenity/service links with ZERO recommender/LTR/NLP models imported or run.",
            "wave2_prohibition": "Wave 2 implementation engineers are STRICTLY PROHIBITED from training, fitting, grid-searching, or hand-tuning any feature weights, LTR hyperparameters, or service scoring weights on NH01..NH24 or NHS01..NHS14.",
            "wave3_blind_protocol": "Wave 3 verifier MUST verify the SHA-256 hash locked in evidence/bc179/02_aud01_02_08/AUD_BC179_01_02_08_REPORT.json BEFORE running blind evaluation on NH01..NH24 and NHS01..NHS14.",
            "academic_honesty_disclosure": "Internal pre-implementation sealed domain-specification holdout (0 external human judges, 0 commercial click/purchase logs); closed-world Recall@K applies strictly to scenarios with closed_world_ground_truth=true (21 of 24 room scenarios including 3 zero-match scenarios; open-world NH12, NH19, NH20 report Precision@K, NDCG@K, MRR, CSR, 4-State Accuracy, and FP)."
        },
        "live_catalog_snapshot_verified": {
            "database_name": sess["db_name"],
            "readonly_user": "bookingone_ai_ro",
            "public_hotels_count": len(hotels_by_id),
            "total_loai_phong_all_db": total_lp_db,
            "active_candidate_public_rooms_count": len(rooms_rows),
            "verified_service_hotels_count": len(svcs_by_ks),
            "verified_khachsan_dichvu_links_count": len(kdv_rows),
            "verified_loai_phong_dichvu_overrides_count": len(lpdv_rows)
        },
        "disjointness_attestation": {
            "disjoint_from_s01_s23_dev": True,
            "disjoint_from_h01_h14_bc178a_holdout": True,
            "disjoint_from_bc178b_28_persona_service_dev_tuples": True,
            "prior_s01_s23_h01_h14_count": 37,
            "nh01_nh24_count": len(scenarios_nh24),
            "nhs01_nhs14_count": len(service_holdout_nhs14),
            "query_signature_overlap_count": 0,
            "service_hotel_room_tuple_overlap_count": 0
        },
        "coverage_matrix_summary": {
            "provinces_13_covered": sorted(covered_provinces),
            "unseen_landmarks_covered": [
                "LM #4 Landmark 81 (TP.HCM)",
                "LM #5 Sân bay Quốc tế Tân Sơn Nhất (TP.HCM)",
                "LM #15 Bãi Sau Thùy Vân (Vũng Tàu)",
                "LM #19 Khu du lịch Hồ Tràm (Vũng Tàu)",
                "LM #27 Văn Miếu - Quốc Tử Giám (Hà Nội)",
                "LM #32 Hồ Tuyền Lâm (Đà Lạt)",
                "LM #38 Danh thắng Ngũ Hành Sơn (Đà Nẵng)"
            ],
            "multi_room_and_supervision_cases": [
                "NH03 (6A/2R Nha Trang group)",
                "NH06 (2A+2C/2R Sa Pa child supervision C=0 trap)",
                "NH15 (8A auto-rooms K=4 > K_min+1=3 budget feasibility proof)",
                "NH16 (3A+3C/3R TP.HCM child supervision + VAT boundary)",
                "NH21 (7A/3R Đà Nẵng heterogeneous 2xLP#5 + 1xLP#6 split)",
                "NH23 (4A+2C/2R 3-night zero-match total_stay counterfactual)"
            ],
            "budget_scopes_and_tax_traps": {
                "per_room_night": ["NH05 (<=2.0M rack)", "NH09 (<=1.1M rack)", "NH17 (<=1.6M 6-night 10% VAT trap on LP #606)"],
                "per_night_total": ["NH15 (<=2.1M K=4 auto)", "NH16 (<=3.5M 10% VAT trap on lp1+lp2+lp607)", "NH21 (<=7.5M 10% VAT trap on lp5x2+lp610)"],
                "total_stay": ["NH13 (<=4.2M 3-night Hà Nội)", "NH14 (<=4.5M 4-night TP.HCM 10% VAT trap on LP #2)", "NH23 (<=2.4M 3-night zero-match)"]
            },
            "vietnamese_negation_scenarios": ["NH01", "NH03", "NH05", "NH07", "NH11", "NH17", "NH20"],
            "personas_explicit_7_of_7": sorted(explicit_personas),
            "personas_omitted_7_of_7": sorted(omitted_personas),
            "zero_match_counterfactual_ids": ["NH22", "NH23", "NH24"],
            "service_holdout_distinct_hotels_covered": sorted({int(s["hotel_id"]) for s in service_holdout_nhs14}),
            "service_holdout_unscored_in_bc178b_hotels_covered": [143, 149, 155, 168, 195, 202, 204, 206, 211, 239, 262]
        },
        "objective_model_independent_grading_rubric": {
            "room_and_combo_scale_0_to_3": {
                "0": "Hard Constraint or Safety Violation: fails verified/4-state capacity, Tong_Suc_Chua_Toi_Da, NULL child guard, BS-07 child supervision (>=1 adult per child-occupied room), tax-inclusive strict_budget ceiling under requested budget_scope, required bed_types, property_type, landmark radius_km, required_amenities, or bookable_only isolation.",
                "1": "Acceptable Fit: satisfies 100% of hard constraints and 4-state contract, but has oversized capacity (+2 or more excess adults), outer cost/distance tier, UNKNOWN_CAPACITY tier (when explicitly enabled), or carries a soft-negated hotel aspect (e.g. bar #25 when user requested quiet away from bar).",
                "2": "Good Fit: satisfies 100% of hard constraints with moderate occupancy/cost efficiency, secondary bed/suite configuration, partial soft-amenity coverage, or CONDITIONAL_FIT tier (when explicitly enabled and properly badged).",
                "3": "Ideal Hospitality Fit: satisfies 100% of hard constraints in highest available verified tier with tight capacity efficiency, high tax-inclusive cost efficiency, exact requested bed/view/location fit, full soft-amenity match, and full respect of Vietnamese negation clauses."
            },
            "ancillary_service_scale_0_to_3": {
                "0": "Invalid / Governance Violation: unverified service outside KHACHSAN_DICHVU, room-included service (Bao_Gom_Trong_Gia_Phong=1 at hotel or room level) leaked into upsell list (double-charge!), #96 late-checkout offered when checkout-date turnover capacity < rooms, paid service with default_selected=true, or service exceeding hard guest/budget eligibility.",
                "1": "Low Contextual Fit: verified active hotel service with no safety violation, but mismatched to trip context or explicitly deprioritized (e.g. corporate MICE package for family with child, or bar/spa on solo business/long-stay).",
                "2": "Good Complementary Fit: verified active hotel service providing secondary hospitality value for the stay profile (e.g. hotel dining on business trip, welcome drink, or spa on multi-night stay).",
                "3": "Primary Contextual Fit: verified active hotel service directly matching explicit service_needs, stay-duration necessity (e.g. laundry on >=5-night stay), complimentary Mien_Phi=1 value on zero/tight budget, or airport/intercity transfer for arriving travelers."
            }
        },
        "scenarios": scenarios_nh24,
        "service_holdout_scenarios": service_holdout_nhs14
    }

    MANIFEST_OUT_PATH.parent.mkdir(parents=True, exist_ok=True)
    serialized = json.dumps(manifest_payload, ensure_ascii=False, indent=2) + "\n"
    MANIFEST_OUT_PATH.write_text(serialized, encoding="utf-8")
    raw_bytes = MANIFEST_OUT_PATH.read_bytes()
    sha256_hex = hashlib.sha256(raw_bytes).hexdigest()

    seal_summary = {
        "manifest_path": str(MANIFEST_OUT_PATH.relative_to(REPO_ROOT)).replace("\\", "/"),
        "size_bytes": len(raw_bytes),
        "sha256": sha256_hex,
        "nh_scenarios_count": len(scenarios_nh24),
        "nhs_service_scenarios_count": len(service_holdout_nhs14),
        "closed_world_nh_count": sum(1 for s in scenarios_nh24 if s["closed_world_ground_truth"]),
        "open_world_nh_count": sum(1 for s in scenarios_nh24 if not s["closed_world_ground_truth"]),
        "zero_match_nh_count": sum(1 for s in scenarios_nh24 if s["is_zero_match_expected"]),
        "zero_forbidden_ml_modules_loaded": True,
    }
    (EVIDENCE_OUT_DIR / "_holdout_seal_meta.json").write_text(json.dumps(seal_summary, indent=2), encoding="utf-8")
    print(json.dumps(seal_summary, indent=2))


if __name__ == "__main__":
    main()
