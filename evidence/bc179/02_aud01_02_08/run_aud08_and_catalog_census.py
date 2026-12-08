"""
BC179 Wave 1 Worker B — AUD-BC179-08 Forensic Audit of Service Labels, 29 Association Rules & 7-Persona Benchmark
+ Read-Only Live MariaDB Catalog Census (`bookingone_ai_ro@localhost`, `SET SESSION TRANSACTION READ ONLY`)
for designing Sealed Independent Holdout `NH01..NH24` and `NHS01..NHS14`.

Strictly 100% READ-ONLY on all existing files and MariaDB. Writes ONLY inside evidence/bc179/02_aud01_02_08/.
"""
from __future__ import annotations

import sys
sys.dont_write_bytecode = True

import json
import math
import os
from pathlib import Path
from typing import Any, Dict, List, Set, Tuple

OUT_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc179\02_aud01_02_08")
TMP_DIR = OUT_DIR / "_tmp"
TMP_DIR.mkdir(parents=True, exist_ok=True)
os.environ["TEMP"] = str(TMP_DIR)
os.environ["TMP"] = str(TMP_DIR)
os.environ["PYTHONDONTWRITEBYTECODE"] = "1"

AI_ROOT = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI")
if str(AI_ROOT) not in sys.path:
    sys.path.insert(0, str(AI_ROOT))

import joblib
import numpy as np
import pandas as pd
import pymysql
from scipy.stats import chi2_contingency, fisher_exact

from src.goi_y_dich_vu import ServiceRecommender, load_service_catalog_from_mysql
from src.goi_y_theo_noi_dung import _normalize_text, _resolve_db_config

W7_W8_JSON = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc178b\06_service_context_nlp\W7_W8_SERVICE_CONTEXT_REVIEW_NLP_BC178B.json")


def ndcg_at_k_binary(ranked_ids: List[int], ideal_set: Set[int], k: int = 2) -> float:
    rels = [1.0 if item_id in ideal_set else 0.0 for item_id in ranked_ids[:k]]
    dcg = sum(rel / math.log2(idx + 2.0) for idx, rel in enumerate(rels))
    ideal_len = min(k, len(ideal_set))
    if ideal_len == 0:
        return 1.0
    idcg = sum(1.0 / math.log2(idx + 2.0) for idx in range(ideal_len))
    return dcg / idcg if idcg > 0 else 0.0


def expected_random_ndcg_at_2(n_eligible: int, n_ideal: int) -> float:
    """Exact analytical expectation of binary NDCG@2 under uniform random permutation of n_eligible items."""
    if n_eligible <= 0 or n_ideal <= 0:
        return 1.0
    if n_eligible == 1:
        return 1.0 if n_ideal >= 1 else 0.0
    idcg = 1.0 + (1.0 / math.log2(3.0) if min(2, n_ideal) == 2 else 0.0)
    total = 0.0
    count = 0
    items = [1] * n_ideal + [0] * (n_eligible - n_ideal)
    for i in range(n_eligible):
        for j in range(n_eligible):
            if i == j:
                continue
            dcg = items[i] / math.log2(2.0) + items[j] / math.log2(3.0)
            total += dcg / idcg
            count += 1
    return total / max(1, count)


def audit_29_rules(w7_data: Dict[str, Any]) -> Dict[str, Any]:
    rules = w7_data["wave_7b_association_rules_and_7persona_service_room_eval"]["all_association_rules"]
    assert len(rules) == 29, f"Expected 29 rules, got {len(rules)}"

    audited_rules: List[Dict[str, Any]] = []
    counts_by_verdict: Dict[str, int] = {}

    for idx, r in enumerate(rules, start=1):
        src = r["source_dataset"]
        n_total = 51372 if src == "portugal_train_51372" else 6156
        a_cnt = int(r["antecedent_count"])
        ac_cnt = int(r["co_occurrence_count"])
        c_base = float(r["consequent_base_rate"])
        c_cnt = int(round(c_base * n_total))

        # 2x2 contingency table: [[ac, a_not_c], [not_a_c, not_a_not_c]]
        a_not_c = max(0, a_cnt - ac_cnt)
        not_a_c = max(0, c_cnt - ac_cnt)
        not_a_not_c = max(0, n_total - a_cnt - not_a_c)
        table = np.array([[ac_cnt, a_not_c], [not_a_c, not_a_not_c]], dtype=np.int64)

        _, p_fisher = fisher_exact(table)
        chi2, p_chi2, _, _ = chi2_contingency(table)

        lift = float(r["lift"])
        supp = float(r["support"])
        conf = float(r["confidence"])
        ant_label = r["persona_or_antecedent"]
        cons_label = r["consequent"]

        # Diagnose methodological & Vietnam domain-transfer validity
        issues: List[str] = []
        if lift < 1.0:
            issues.append(f"NEGATIVE_ASSOCIATION_LIFT_LT_1 (lift={lift:.4f} < 1.0: persona actually lowers consequent rate vs base rate {c_base:.4f})")
        elif lift <= 1.05 or p_fisher >= 0.01:
            issues.append(f"NULL_OR_WEAK_LIFT (lift={lift:.4f}, p_fisher={p_fisher:.4g}: near statistical independence)")

        if supp < 0.01:
            issues.append(f"ULTRA_LOW_SUPPORT (support={supp:.4f} < 1.0%, co_occurrence={ac_cnt}/{n_total})")

        if src == "hamos_train_6156":
            if "4. Đi theo nhóm" in ant_label:
                issues.append(
                    "REVIEW_LENGTH_CONFOUNDER: code line 2230 defines antecedent as (word_count >= 40) & (aspect_location > 0), "
                    "NOT actual group bookings; longer reviews mention staff more often regardless of party size, and aspect_service_staff "
                    "is general reception praise rather than DICHVU #93 airport shuttle purchase."
                )
            elif "7. Lưu trú dài ngày" in ant_label:
                issues.append(
                    "PROXY_ANTECEDENT_CONFOUNDER: code line 2233 defines antecedent as (mapped_dichvu_count > 0), "
                    "NOT verified stay length >= 5 nights; aspect_room_bed > 0 reflects room description mentions rather than paid laundry purchase."
                )
            elif "aspect_noise_sleep" in cons_label:
                issues.append(
                    "COMPLAINT_ASPECT_NOT_PAID_SERVICE: aspect_noise_sleep > 0 (13/105 reviews) reflects noise/soundproofing complaints "
                    "in reviews, relevant to room quietness filtering (TIENNGHI) rather than paid ancillary service add-ons."
                )
            else:
                issues.append(
                    "REVIEW_MENTION_COOCCURRENCE_NOT_PURCHASE_LOG: measures aspect co-mention in HAMOS review text, not paid checkout conversion."
                )

        if src == "portugal_train_51372":
            if cons_label == "target_parking_needed":
                issues.append(
                    "DOMAIN_SHIFT_PORTUGAL_CAR_VS_VN_MOTORBIKE_TAXI: European drive-to-resort car parking (Algarve/Lisbon 2015-2017) "
                    "differs structurally from Vietnamese domestic OTA guests (airport transfer/Grab/motorbike) and maps to free TIENNGHI #3 "
                    "rather than a paid KHACHSAN_DICHVU item on most BookingOne hotels."
                )
            elif cons_label == "target_meal_upgrade":
                issues.append(
                    "BREAKFAST_ALREADY_INCLUDED_ON_PARTNER_HOTELS: Portugal HB/FB half/full-board upgrade differs from BookingOne "
                    "where DICHVU #97 Bữa sáng Buffet is already room-included (Bao_Gom_Trong_Gia_Phong=1) on KS#1..#4."
                )
            elif cons_label == "target_special_requests":
                issues.append(
                    "GENERIC_REQUEST_PROXY: Portugal total_of_special_requests > 0 (base rate 48.52%) aggregates free high-floor/twin-bed notes, "
                    "not paid Late Check-out (#96) purchase probability."
                )

        if lift < 1.05 or p_fisher >= 0.01:
            transfer_class = "REJECT_NEGATIVE_OR_NULL_LIFT"
        elif any("CONFOUNDER" in x for x in issues):
            transfer_class = "REJECT_CONFOUNDED_PROXY_RULE"
        elif supp < 0.005:
            transfer_class = "LOW_SUPPORT_ROOM_AMENITY_HINT_ONLY"
        else:
            transfer_class = "SOFT_TIE_BREAKER_PRIOR_ONLY_NEVER_EMPIRICAL_VN_PROBABILITY"

        counts_by_verdict[transfer_class] = counts_by_verdict.get(transfer_class, 0) + 1
        audited_rules.append({
            "rule_index": idx,
            "source_dataset": src,
            "n_dataset_rows": n_total,
            "persona_or_antecedent": ant_label,
            "consequent": cons_label,
            "bookingone_mapping": r["bookingone_mapping"],
            "antecedent_count": a_cnt,
            "co_occurrence_count": ac_cnt,
            "antecedent_support": r["antecedent_support"],
            "consequent_base_rate": c_base,
            "support": supp,
            "confidence": conf,
            "lift": lift,
            "leverage": r["leverage"],
            "chi2_stat": round(float(chi2), 4),
            "p_value_fisher_exact": float(f"{p_fisher:.4e}"),
            "governance_transfer_classification": transfer_class,
            "forensic_notes": issues,
        })

    lifts = [float(r["lift"]) for r in rules]
    supps = [float(r["support"]) for r in rules]
    confs = [float(r["confidence"]) for r in rules]
    return {
        "total_rules_audited": 29,
        "portugal_rules_count": sum(1 for r in rules if r["source_dataset"] == "portugal_train_51372"),
        "hamos_rules_count": sum(1 for r in rules if r["source_dataset"] == "hamos_train_6156"),
        "summary_statistics": {
            "support_min_median_max": [round(min(supps), 4), round(float(np.median(supps)), 4), round(max(supps), 4)],
            "confidence_min_median_max": [round(min(confs), 4), round(float(np.median(confs)), 4), round(max(confs), 4)],
            "lift_min_median_max": [round(min(lifts), 4), round(float(np.median(lifts)), 4), round(max(lifts), 4)],
            "rules_with_lift_lt_1_negative_association": sum(1 for x in lifts if x < 1.0),
            "rules_with_lift_le_1_05_negative_or_null": sum(1 for x in lifts if x <= 1.05),
            "rules_with_support_lt_0_01": sum(1 for x in supps if x < 0.01),
            "classification_breakdown": counts_by_verdict,
        },
        "audited_29_rules": audited_rules,
    }


def audit_7persona_ndcg1_and_db_census() -> Dict[str, Any]:
    # Read-only MariaDB connection enforcing bookingone_ai_ro & SET SESSION TRANSACTION READ ONLY
    db_host, db_name, db_user, db_pass = _resolve_db_config()
    assert db_user == "bookingone_ai_ro", f"Expected bookingone_ai_ro, got {db_user}"

    conn = pymysql.connect(
        host=db_host, user=db_user, password=db_pass, database=db_name,
        charset="utf8mb4", cursorclass=pymysql.cursors.DictCursor,
    )
    with conn:
        with conn.cursor() as cur:
            cur.execute("SET SESSION TRANSACTION READ ONLY")
            cur.execute("SELECT CURRENT_USER() AS cu, @@session.tx_read_only AS ro")
            ro_check = cur.fetchone()
            assert int(ro_check["ro"]) == 1

            # Check real Vietnamese service purchase logs in DATPHONG_DICHVU
            cur.execute("""
                SELECT COUNT(*) AS total_rows,
                       SUM(CASE WHEN COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 THEN 1 ELSE 0 END) AS public_hotel_rows,
                       COUNT(DISTINCT dp.Ma_Nguoi_Dung) AS distinct_users
                FROM datphong_dichvu dpdv
                JOIN datphong dp ON dp.Ma_Dat_Phong = dpdv.Ma_Dat_Phong
                LEFT JOIN khachsan k ON k.Ma_Khach_San = dp.Ma_Khach_San
            """)
            dp_dv_stats = cur.fetchone()

            # Check all 15 hotels with verified KHACHSAN_DICHVU links (53 links)
            cur.execute("""
                SELECT kd.Ma_Khach_San, k.Ten_Khach_San, tt.Ten_Tinh_Thanh, k.Loai_Hinh, k.Trang_Thai AS KS_Trang_Thai,
                       kd.Ma_Dich_Vu, dv.Ten_Dich_Vu, dv.Loai_Dich_Vu, dv.Don_Vi_Tinh,
                       kd.Gia_Dich_Vu, kd.Mien_Phi, kd.Bao_Gom_Trong_Gia_Phong, kd.Ap_Dung_Tu_So_Nguoi
                FROM khachsan_dichvu kd
                JOIN dichvu dv ON dv.Ma_Dich_Vu = kd.Ma_Dich_Vu
                JOIN khachsan k ON k.Ma_Khach_San = kd.Ma_Khach_San
                JOIN tinh_thanh tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
                WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
                  AND kd.Trang_Thai = 'active' AND kd.Trang_Thai_Xac_Minh = 'da_xac_minh'
                  AND dv.Trang_Thai = 'active' AND dv.Trang_Thai_Xac_Minh = 'da_xac_minh'
                ORDER BY kd.Ma_Khach_San ASC, kd.Ma_Dich_Vu ASC
            """)
            ks_dv_53 = cur.fetchall()

            # Province & Landmark & Room census for NH01..NH24 design
            cur.execute("""
                SELECT tt.Ma_Tinh_Thanh, tt.Ten_Tinh_Thanh,
                       COUNT(DISTINCT k.Ma_Khach_San) AS public_hotels,
                       COUNT(DISTINCT CASE WHEN lp.Trang_Thai = 'active' AND lp.Trang_Thai_Mo_Ban IN ('mo_ban','tham_khao') THEN k.Ma_Khach_San END) AS roomed_hotels,
                       COUNT(CASE WHEN lp.Trang_Thai = 'active' AND lp.Trang_Thai_Mo_Ban = 'mo_ban' THEN 1 END) AS mo_ban_rooms,
                       COUNT(CASE WHEN lp.Trang_Thai = 'active' AND lp.Trang_Thai_Mo_Ban = 'tham_khao' THEN 1 END) AS tham_khao_rooms,
                       COUNT(CASE WHEN lp.Trang_Thai = 'active' THEN 1 END) AS all_active_public_rooms
                FROM khachsan k
                JOIN tinh_thanh tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
                LEFT JOIN loai_phong lp ON lp.Ma_Khach_San = k.Ma_Khach_San
                WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
                  AND k.Trang_Thai IN ('active', 'reference')
                GROUP BY tt.Ma_Tinh_Thanh, tt.Ten_Tinh_Thanh
                ORDER BY public_hotels DESC, tt.Ma_Tinh_Thanh ASC
            """)
            provinces_summary = cur.fetchall()

            # Total LOAI_PHONG count across entire DB vs public 296
            cur.execute("""
                SELECT
                    COUNT(*) AS total_loai_phong_all_db,
                    SUM(CASE WHEN COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 AND k.Trang_Thai IN ('active','reference') THEN 1 ELSE 0 END) AS public_296_loai_phong,
                    SUM(CASE WHEN COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 AND k.Trang_Thai IN ('active','reference') AND lp.Trang_Thai = 'active' THEN 1 ELSE 0 END) AS public_296_active_lp,
                    SUM(CASE WHEN COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 AND k.Trang_Thai IN ('active','reference') AND lp.Trang_Thai = 'active' AND lp.Trang_Thai_Mo_Ban IN ('mo_ban','tham_khao') THEN 1 ELSE 0 END) AS public_1050_candidate_lp
                FROM loai_phong lp
                JOIN khachsan k ON k.Ma_Khach_San = lp.Ma_Khach_San
            """)
            lp_totals = cur.fetchone()

            # All 41 active landmarks
            cur.execute("""
                SELECT d.Ma_Dia_Danh, d.Ma_Code, d.Ten_Dia_Danh, tt.Ten_Tinh_Thanh, d.Vi_Do, d.Kinh_Do
                FROM dia_danh_du_lich d
                JOIN tinh_thanh tt ON tt.Ma_Tinh_Thanh = d.Ma_Tinh_Thanh
                WHERE d.Trang_Thai = 'active'
                ORDER BY d.Ma_Dia_Danh ASC
            """)
            landmarks_41 = cur.fetchall()

            # All priced public rooms (74 rooms across 17 hotels + mo_ban inventory)
            cur.execute("""
                SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, k.Ten_Khach_San, tt.Ten_Tinh_Thanh, k.Loai_Hinh, k.So_Sao,
                       lp.Ten_Loai_Phong, lp.Hang_Phong_Chuan, lp.Dien_Tich_M2,
                       lp.So_Nguoi_Lon_Toi_Da, lp.So_Tre_Em_Toi_Da, lp.Tong_Suc_Chua_Toi_Da,
                       lp.Loai_Giuong, lp.Trang_Thai_Mo_Ban, lp.Gia_Tham_Khao_VND,
                       (SELECT MIN(gp.Gia_Moi_Dem) FROM gia_phong gp
                        WHERE gp.Ma_Loai_Phong = lp.Ma_Loai_Phong AND gp.Trang_Thai='active'
                          AND COALESCE(gp.Nguon_Cap_Nhat,'legacy_seed') <> 'legacy_seed') AS Min_Gia_Moi_Dem,
                       (SELECT MIN(COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem)) FROM gia_phong gp
                        WHERE gp.Ma_Loai_Phong = lp.Ma_Loai_Phong AND gp.Trang_Thai='active'
                          AND COALESCE(gp.Nguon_Cap_Nhat,'legacy_seed') <> 'legacy_seed') AS Min_Effective_Gia_Phong,
                       (SELECT MAX(pt.So_Phong_Con_Trong) FROM phong_ton pt
                        WHERE pt.Ma_Loai_Phong = lp.Ma_Loai_Phong AND pt.Dung_Ban = 0
                          AND COALESCE(pt.Nguon_Cap_Nhat,'legacy_seed') <> 'legacy_seed') AS Max_Stock
                FROM loai_phong lp
                JOIN khachsan k ON k.Ma_Khach_San = lp.Ma_Khach_San
                JOIN tinh_thanh tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
                WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
                  AND k.Trang_Thai IN ('active','reference')
                  AND lp.Trang_Thai = 'active'
                  AND (lp.Trang_Thai_Mo_Ban = 'mo_ban' OR lp.Gia_Tham_Khao_VND IS NOT NULL)
                ORDER BY lp.Ma_Khach_San ASC, lp.Ma_Loai_Phong ASC
            """)
            priced_rooms = cur.fetchall()

    # Ablation proof on 7-Persona Service NDCG@2 = 1.0000
    from src.bc178b.train_review_nlp_and_context_bc178b import (
        ContextAwarePersonaServiceAndRoomScorer,
        PERSONAS_7_META,
    )
    catalog = load_service_catalog_from_mysql()
    base_rec = ServiceRecommender(service_catalog=catalog)
    xgb_bundle = joblib.load(AI_ROOT / "models" / "bc178b" / "nlp_context" / "context_ancillary_demand_xgb_bc178b.joblib")
    rooms_df = pd.read_csv(AI_ROOT / "data" / "processed" / "bc178b" / "bookingone_public_rooms_cb_features.csv")
    scorer = ContextAwarePersonaServiceAndRoomScorer(base_rec, xgb_bundle, rooms_df)

    ks_1_to_4_default_lp = {1: 2, 2: 3, 3: 4, 4: 5}
    test_inv_avail = {lp: {"2026-12-20": (3, 0)} for lp in [1, 2, 3, 4, 5, 6]}

    ndcg_full_exp: List[float] = []
    ndcg_zero_ml_exp: List[float] = []
    ndcg_random_expected: List[float] = []
    ndcg_truly_natural_no_svc_budget: List[float] = []
    case_diagnostics: List[Dict[str, Any]] = []

    # Monkey-patch helper to test zero-ML ablation (w_ctx = 0, pure hand-coded p_need + p_price!)
    for p in PERSONAS_7_META:
        for ks_id in [1, 2, 3, 4]:
            lp_id = ks_1_to_4_default_lp[ks_id]
            res_full = scorer.recommend_services_context_aware(
                ma_khach_san=ks_id, ma_loai_phong=lp_id,
                so_nguoi_lon=p["adults"], so_tre_em=p["children"], so_dem=p["nights"],
                ngan_sach_dich_vu=p["service_budget_vnd"], loai_chuyen_di=p["trip_type_param"],
                top_k=5, ngay_tra="2026-12-20", so_phong=p["rooms"], inventory_map=test_inv_avail,
            )
            eligible_items = res_full["goi_y_dich_vu"]
            eligible_ids = {int(x["ma_dich_vu"]) for x in eligible_items}
            ideal_avail = eligible_ids & set(p["ideal_service_ids"])
            if not ideal_avail and eligible_ids:
                ideal_avail = {min(eligible_ids)}

            n_full = ndcg_at_k_binary([int(x["ma_dich_vu"]) for x in eligible_items], ideal_avail, k=2)
            ndcg_full_exp.append(n_full)

            # Random permutation analytical baseline on this tiny pool!
            e_rand = expected_random_ndcg_at_2(len(eligible_ids), len(ideal_avail))
            ndcg_random_expected.append(e_rand)

            # Zero-ML ablation: rank strictly by deterministic p_need (from lines 2411-2487) + p_price, ZERO XGBoost prior!
            # We temporarily replace _predict_ml_ancillary_priors with constant zeros
            orig_fn = scorer._predict_ml_ancillary_priors
            scorer._predict_ml_ancillary_priors = lambda *a, **kw: {
                "target_special_requests": 0.0,
                "target_meal_upgrade": 0.0,
                "target_parking_needed": 0.0,
            }
            res_noml = scorer.recommend_services_context_aware(
                ma_khach_san=ks_id, ma_loai_phong=lp_id,
                so_nguoi_lon=p["adults"], so_tre_em=p["children"], so_dem=p["nights"],
                ngan_sach_dich_vu=p["service_budget_vnd"], loai_chuyen_di=p["trip_type_param"],
                top_k=5, ngay_tra="2026-12-20", so_phong=p["rooms"], inventory_map=test_inv_avail,
            )
            scorer._predict_ml_ancillary_priors = orig_fn
            n_noml = ndcg_at_k_binary([int(x["ma_dich_vu"]) for x in res_noml["goi_y_dich_vu"]], ideal_avail, k=2)
            ndcg_zero_ml_exp.append(n_noml)

            # Truly natural UI flow ablation: both loai_chuyen_di=None AND ngan_sach_dich_vu=None!
            # (In real BookingOne Search -> Detail -> Checkout, there is NO service_budget input field on Search/Detail!)
            res_true_nat = scorer.recommend_services_context_aware(
                ma_khach_san=ks_id, ma_loai_phong=lp_id,
                so_nguoi_lon=p["adults"], so_tre_em=p["children"], so_dem=p["nights"],
                ngan_sach_dich_vu=None, loai_chuyen_di=None,
                top_k=5, ngay_tra="2026-12-20", so_phong=p["rooms"], inventory_map=test_inv_avail,
            )
            n_true_nat = ndcg_at_k_binary([int(x["ma_dich_vu"]) for x in res_true_nat["goi_y_dich_vu"]], ideal_avail, k=2)
            ndcg_truly_natural_no_svc_budget.append(n_true_nat)

            case_diagnostics.append({
                "persona_id": p["persona_id"],
                "ma_khach_san": ks_id,
                "ma_loai_phong": lp_id,
                "eligible_count": len(eligible_ids),
                "ideal_avail_count": len(ideal_avail),
                "ideal_density_pct": round(len(ideal_avail) / max(1, len(eligible_ids)) * 100.0, 1),
                "eligible_ids": sorted(eligible_ids),
                "ideal_avail_ids": sorted(ideal_avail),
                "expected_random_ndcg_at_2": round(e_rand, 4),
                "bc178b_full_ndcg_at_2": round(n_full, 4),
                "bc178b_zero_ml_rules_only_ndcg_at_2": round(n_noml, 4),
                "bc178b_true_natural_no_svc_budget_ndcg_at_2": round(n_true_nat, 4),
                "true_natural_inferred_persona": res_true_nat.get("resolved_persona_id"),
            })

    # Group verified hotel services by hotel for NHS01..NHS14 design
    services_by_hotel: Dict[int, Dict[str, Any]] = {}
    for row in ks_dv_53:
        hid = int(row["Ma_Khach_San"])
        if hid not in services_by_hotel:
            services_by_hotel[hid] = {
                "Ma_Khach_San": hid,
                "Ten_Khach_San": row["Ten_Khach_San"],
                "Ten_Tinh_Thanh": row["Ten_Tinh_Thanh"],
                "Loai_Hinh": row["Loai_Hinh"],
                "KS_Trang_Thai": row["KS_Trang_Thai"],
                "services": [],
            }
        services_by_hotel[hid]["services"].append({
            "Ma_Dich_Vu": int(row["Ma_Dich_Vu"]),
            "Ten_Dich_Vu": row["Ten_Dich_Vu"],
            "Loai_Dich_Vu": row["Loai_Dich_Vu"],
            "Don_Vi_Tinh": row["Don_Vi_Tinh"],
            "Gia_Dich_Vu": float(row["Gia_Dich_Vu"]) if row["Gia_Dich_Vu"] is not None else None,
            "Mien_Phi": int(row["Mien_Phi"] or 0),
            "Bao_Gom_Trong_Gia_Phong": int(row["Bao_Gom_Trong_Gia_Phong"] or 0),
            "Ap_Dung_Tu_So_Nguoi": int(row["Ap_Dung_Tu_So_Nguoi"] or 1),
        })

    return {
        "real_vn_service_purchase_census_datphong_dichvu": {
            "total_rows_all_db": int(dp_dv_stats["total_rows"] or 0),
            "public_hotel_qa_rows": int(dp_dv_stats["public_hotel_rows"] or 0),
            "distinct_qa_users": int(dp_dv_stats["distinct_users"] or 0),
            "real_commercial_vietnamese_guest_purchases": 0,
        },
        "self_referential_ndcg1_proof": {
            "evaluated_cases_count": len(case_diagnostics),
            "only_4_hotels_evaluated_in_bc178b_ndcg": [1, 2, 3, 4],
            "unscored_verified_service_hotels_count": len(services_by_hotel) - 4,
            "mean_eligible_services_per_case": round(float(np.mean([c["eligible_count"] for c in case_diagnostics])), 2),
            "mean_ideal_services_per_case": round(float(np.mean([c["ideal_avail_count"] for c in case_diagnostics])), 2),
            "mean_ideal_density_pct": round(float(np.mean([c["ideal_density_pct"] for c in case_diagnostics])), 2),
            "uniform_random_baseline_expected_ndcg_at_2": round(float(np.mean(ndcg_random_expected)), 4),
            "bc178b_reported_full_ndcg_at_2": round(float(np.mean(ndcg_full_exp)), 4),
            "ablation_zero_ml_priors_handcoded_rules_only_ndcg_at_2": round(float(np.mean(ndcg_zero_ml_exp)), 4),
            "ml_prior_marginal_contribution_to_ndcg_at_2": round(
                float(np.mean(ndcg_full_exp)) - float(np.mean(ndcg_zero_ml_exp)), 4
            ),
            "ablation_true_natural_ui_flow_omitted_triptype_AND_omitted_service_budget_ndcg_at_2": round(
                float(np.mean(ndcg_truly_natural_no_svc_budget)), 4
            ),
            "per_case_diagnostics_28": case_diagnostics,
        },
        "verified_15_service_hotels_inventory": list(services_by_hotel.values()),
        "catalog_census_for_nh01_nh24": {
            "lp_totals": {k: int(v or 0) for k, v in lp_totals.items()},
            "provinces_summary": provinces_summary,
            "landmarks_41": [
                {
                    "Ma_Dia_Danh": int(x["Ma_Dia_Danh"]),
                    "Ma_Code": x["Ma_Code"],
                    "Ten_Dia_Danh": x["Ten_Dia_Danh"],
                    "Ten_Tinh_Thanh": x["Ten_Tinh_Thanh"],
                    "Vi_Do": float(x["Vi_Do"]) if x["Vi_Do"] is not None else None,
                    "Kinh_Do": float(x["Kinh_Do"]) if x["Kinh_Do"] is not None else None,
                }
                for x in landmarks_41
            ],
            "priced_rooms_count": len(priced_rooms),
            "priced_rooms": [
                {
                    k: (float(v) if v is not None and ("Gia" in k or k in ("So_Sao", "Dien_Tich_M2")) else v)
                    for k, v in r.items()
                }
                for r in priced_rooms
            ],
        },
    }


def main() -> None:
    w7_data = json.loads(W7_W8_JSON.read_text(encoding="utf-8"))
    rules_audit = audit_29_rules(w7_data)
    persona_and_db = audit_7persona_ndcg1_and_db_census()

    # Convert any Decimal objects for JSON serialization
    def default_ser(o: Any) -> Any:
        from decimal import Decimal
        if isinstance(o, Decimal):
            return float(o)
        raise TypeError(f"Unserializable: {type(o)}")

    out_payload = {
        "rules_29_forensic_audit": rules_audit,
        "persona_7_and_db_census": persona_and_db,
    }
    out_path = OUT_DIR / "_aud08_and_db_census.json"
    out_path.write_text(json.dumps(out_payload, ensure_ascii=False, indent=2, default=default_ser), encoding="utf-8")

    print(json.dumps({
        "status": "OK",
        "rules_summary": rules_audit["summary_statistics"],
        "ndcg1_proof_summary": {
            k: v for k, v in persona_and_db["self_referential_ndcg1_proof"].items()
            if k != "per_case_diagnostics_28"
        },
        "lp_totals": persona_and_db["catalog_census_for_nh01_nh24"]["lp_totals"],
        "provinces_count": len(persona_and_db["catalog_census_for_nh01_nh24"]["provinces_summary"]),
        "provinces": persona_and_db["catalog_census_for_nh01_nh24"]["provinces_summary"],
        "verified_service_hotels_count": len(persona_and_db["verified_15_service_hotels_inventory"]),
    }, ensure_ascii=False, indent=2, default=default_ser))


if __name__ == "__main__":
    main()
