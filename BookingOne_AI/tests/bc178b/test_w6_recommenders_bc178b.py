#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
Automated Unit & Scientific Integrity Test Suite for Wave 6 Recommenders (BC178B).
Verifies leak-free training, <= 450 MB RAM compliance, 0% hard-constraint violations,
BS-07 child-supervision fix, FINDING-P3/BS-06 savings-monotonic combo protection,
CF quarantine stamping, and 100% protected-baseline SHA-256 non-interference.
"""

from __future__ import annotations

import json
import sys
from pathlib import Path

import joblib
import numpy as np
import pandas as pd
import pytest

TESTS_DIR = Path(__file__).resolve().parent
BOOKINGONE_AI_ROOT = TESTS_DIR.parents[1]
REPO_ROOT = BOOKINGONE_AI_ROOT.parent
if str(BOOKINGONE_AI_ROOT) not in sys.path:
    sys.path.insert(0, str(BOOKINGONE_AI_ROOT))

from src.bc178b.train_recommenders_bc178b import (
    EVIDENCE_DIR,
    LTR_FEATURE_NAMES,
    MODEL_DIR,
    OUTPUT_DIR,
    OUT_OF_DOMAIN_CF_STAMP,
    RAM_GUARDRAIL_MB,
    _compute_savings_monotonic_s_price,
    classify_combo_capacity_fit_bc178b,
    resolve_context_profile_bc178b,
    select_diverse_hotel_combos_price_protected,
    sha256_file,
    verify_protected_baseline,
)
from src.bo_giai_to_hop_phong import CAPACITY_NOT_FIT, CAPACITY_VERIFIED_FIT

EVIDENCE_JSON = EVIDENCE_DIR / "W6_HOTEL_ROOM_REC_EXPERIMENTS_BC178B.json"


@pytest.fixture(scope="module")
def evidence_data():
    assert EVIDENCE_JSON.is_file(), f"Missing Wave 6 evidence JSON: {EVIDENCE_JSON}"
    return json.loads(EVIDENCE_JSON.read_text(encoding="utf-8"))


def test_01_protected_baseline_and_ram_guardrails(evidence_data):
    guard = verify_protected_baseline()
    assert guard["all_untouched"] is True, f"Protected baseline modified: {guard}"
    assert guard["core_mismatches"] == []
    assert guard["pre_existing_235_mismatches"] == []
    assert guard["root_vnd_model_absent"] is True

    res_att = evidence_data["resource_and_safety_attestation"]
    assert res_att["peak_rss_mb"] <= RAM_GUARDRAIL_MB
    assert res_att["within_ram_guardrail"] is True
    assert res_att["tensorflow_imported"] is False
    assert "tensorflow" not in sys.modules


def test_02_all_mandatory_artifacts_exist_and_sha256_match(evidence_data):
    expected_files = [
        MODEL_DIR / "tfidf_lsa64_hospitality_bc178b.joblib",
        MODEL_DIR / "xgbranker_s01_s23_research_bc178b.joblib",
        MODEL_DIR / "cf_item_knn_svd_uci_quarantine_bc178b.joblib",
        OUTPUT_DIR / "MODEL_CARD_RECOMMENDERS_BC178B.md",
        OUTPUT_DIR / "fig05_cb_and_hybrid_holdout_comparison.png",
        OUTPUT_DIR / "fig06_cf_uci_quarantine_5models.png",
        OUTPUT_DIR / "fig07_ltr_feature_importance_and_savings.png",
        OUTPUT_DIR / "rec_samples_holdout_h01_h14_bc178b.csv",
        OUTPUT_DIR / "similar_rooms_hotels_top5_samples_bc178b.csv",
        OUTPUT_DIR / "cf_uci_quarantine_samples_bc178b.csv",
        OUTPUT_DIR / "recommenders_metrics_summary_bc178b.json",
    ]
    for fp in expected_files:
        assert fp.is_file() and fp.stat().st_size > 100, f"Missing or empty artifact: {fp}"

    for entry in evidence_data["generated_artifacts_manifest"]:
        p = REPO_ROOT / entry["relative_path"]
        assert p.is_file()
        assert sha256_file(p) == entry["sha256"]


def test_03_exp6_1_content_based_tfidf_lsa64_and_251_similar_hotels(evidence_data):
    tfidf_obj = joblib.load(MODEL_DIR / "tfidf_lsa64_hospitality_bc178b.joblib")
    stats = tfidf_obj["pretrain_stats"]
    assert stats["hamos_train_reviews_count"] == 6156
    assert stats["hamos_train_vi_captions_count"] == 4395
    assert stats["bookingone_public_rooms_count"] == 1050
    assert stats["total_pretrain_docs"] == 11601
    assert stats["hamos_dev_test_docs_used"] == 0
    assert stats["supervised_preference_labels_used"] == 0
    assert tfidf_obj["svd64"].n_components == 64
    assert tfidf_obj["X_rooms_lsa64"].dtype == np.float32
    assert tfidf_obj["X_rooms_lsa64"].shape == (1050, 64)

    i2i_h = evidence_data["experiment_6_1_content_based_and_similar_retrieval"]["item_to_item_similarity_benchmarks"]["hotels_251_top5_benchmark"]
    assert len(i2i_h) == 5
    for m_name, metrics in i2i_h.items():
        assert 0.50 <= metrics["same_property_type_at_5"] <= 1.0
        assert 0.0 < metrics["catalog_coverage_pct"] <= 100.0
        assert metrics["query_latency_ms_per_hotel"] < 10.0


def test_04_exp6_2_cf_native_insufficiency_and_uci_quarantine(evidence_data):
    exp62 = evidence_data["experiment_6_2_collaborative_filtering"]
    nat = exp62["native_bookingone_hotel_cf_insufficiency_proof"]
    assert nat["verdict"] == "INSUFFICIENT_DATA"
    assert nat["fake_ratings_or_users_created"] == 0
    assert nat["native_interaction_census"]["danhgia_active_on_public_296_hotels"] == 0

    uci = exp62["quarantined_uci_online_retail_cf_benchmark"]
    assert uci["domain_stamp"] == OUT_OF_DOMAIN_CF_STAMP
    assert uci["dataset_summary"]["n_users"] == 4080
    assert uci["dataset_summary"]["n_items"] == 3661
    assert uci["dataset_summary"]["split_counts"] == {"train": 186273, "val": 39965, "test": 39965}

    te_5 = uci["test_benchmark_5models"]
    assert len(te_5) == 5
    for m_k, m_v in te_5.items():
        assert m_v["domain_stamp"] == OUT_OF_DOMAIN_CF_STAMP
        assert 0.0 < m_v["ndcg_at_10"] < 1.0
        assert 0.0 < m_v["item_coverage_pct"] <= 100.0
    # Personalized CF (Item-KNN & TruncatedSVD) must beat non-personalized MostPopular on test NDCG@10
    assert te_5["Item-Based Cosine KNN"]["ndcg_at_10"] > te_5["MostPopular Baseline"]["ndcg_at_10"]
    assert te_5["TruncatedSVD / svds MF"]["ndcg_at_10"] > te_5["MostPopular Baseline"]["ndcg_at_10"]
    assert uci["cold_start_and_sparsity_analysis"]["strict_zero_history_user_max_cf_score"] == 0.0

    cf_art = joblib.load(MODEL_DIR / "cf_item_knn_svd_uci_quarantine_bc178b.joblib")
    assert cf_art["domain_stamp"] == OUT_OF_DOMAIN_CF_STAMP
    cf_samples_df = pd.read_csv(OUTPUT_DIR / "cf_uci_quarantine_samples_bc178b.csv")
    assert (cf_samples_df["domain_stamp"] == OUT_OF_DOMAIN_CF_STAMP).all()


def test_05_bs07_finding_p3_bs06_and_context_unit_invariants():
    # 1. BS-07: [Room A (2A, 0C, T=2), Room B (2A, 2C, T=2)] for 2A + 2C CANNOT place 2 adults in A and 2 unsupervised children in B!
    r_no_child = {"Ma_Loai_Phong": 901, "Ten_Loai_Phong": "Adult Couple", "So_Nguoi_Lon_Toi_Da": 2, "So_Tre_Em_Toi_Da": 0, "Tong_Suc_Chua_Toi_Da": 2}
    r_tight_t2 = {"Ma_Loai_Phong": 902, "Ten_Loai_Phong": "Tight T2", "So_Nguoi_Lon_Toi_Da": 2, "So_Tre_Em_Toi_Da": 2, "Tong_Suc_Chua_Toi_Da": 2}
    res_bad = classify_combo_capacity_fit_bc178b([(r_no_child, 1), (r_tight_t2, 1)], adults=2, children=2)
    assert res_bad["capacity_fit_state"] == CAPACITY_NOT_FIT

    # Valid supervised 2A + 2C across 2 rooms where each room has T=3 (1A+1C per room) MUST pass as VERIFIED_FIT
    r_fam3 = {"Ma_Loai_Phong": 903, "Ten_Loai_Phong": "Deluxe T3", "So_Nguoi_Lon_Toi_Da": 2, "So_Tre_Em_Toi_Da": 1, "Tong_Suc_Chua_Toi_Da": 3}
    res_ok = classify_combo_capacity_fit_bc178b([(r_fam3, 2)], adults=2, children=2)
    assert res_ok["capacity_fit_state"] == CAPACITY_VERIFIED_FIT
    assert all(s["adults"] >= 1 for s in res_ok["allocation_plan"] if s["children"] > 0)

    # 2. FINDING-P3: Savings-monotonic S_price within budget
    s_cheap = _compute_savings_monotonic_s_price(stay_price=1_716_120.0, stay_budget=8_000_000.0, min_stay_price=1_716_120.0, max_stay_price=7_800_000.0)
    s_mid = _compute_savings_monotonic_s_price(stay_price=4_200_000.0, stay_budget=8_000_000.0, min_stay_price=1_716_120.0, max_stay_price=7_800_000.0)
    s_cap = _compute_savings_monotonic_s_price(stay_price=8_000_000.0, stay_budget=8_000_000.0, min_stay_price=1_716_120.0, max_stay_price=7_800_000.0)
    assert s_cheap > s_mid > s_cap >= 0.80

    # 3. BS-06: Cheapest valid combo slot protection under max_per_hotel=3
    synthetic_combos = [
        {"ma_khach_san": 1, "allocation_mode": "homogeneous_multi_room", "bed_summary_vi": "A", "tong_tien_du_kien_vnd": 7800000, "gia_thuc_te_vnd": 1950000, "tag": "expensive_1"},
        {"ma_khach_san": 1, "allocation_mode": "heterogeneous_multi_room", "bed_summary_vi": "B", "tong_tien_du_kien_vnd": 6000000, "gia_thuc_te_vnd": 1500000, "tag": "expensive_2"},
        {"ma_khach_san": 1, "allocation_mode": "heterogeneous_multi_room", "bed_summary_vi": "C", "tong_tien_du_kien_vnd": 5000000, "gia_thuc_te_vnd": 1250000, "tag": "expensive_3"},
        {"ma_khach_san": 1, "allocation_mode": "homogeneous_multi_room", "bed_summary_vi": "D", "tong_tien_du_kien_vnd": 1716120, "gia_thuc_te_vnd": 429030, "tag": "cheapest_twin"},
    ]
    kept = select_diverse_hotel_combos_price_protected(synthetic_combos, max_per_hotel=3, rooms_mode="exact", requested_rooms=2)
    assert len(kept) == 3
    assert any(x["tag"] == "cheapest_twin" for x in kept)

    # 4. Context weights sum strictly to 1.0 and differentiate trip types
    k1, w1 = resolve_context_profile_bc178b({"trip_type": "cong_tac"})
    k2, w2 = resolve_context_profile_bc178b({"trip_type": "nghi_duong"})
    assert k1 == "cong_tac" and k2 == "nghi_duong" and w1 != w2
    assert abs(sum(w1.values()) - 1.0) < 1e-6 and abs(sum(w2.values()) - 1.0) < 1e-6


def test_06_exp6_3_ltr_leak_free_and_holdout_h01_h14_superiority(evidence_data):
    ltr_art = joblib.load(MODEL_DIR / "xgbranker_s01_s23_research_bc178b.joblib")
    assert ltr_art["external_human_annotators"] == 0
    assert ltr_art["feature_names"] == LTR_FEATURE_NAMES
    assert all("hybrid" not in fn.lower() for fn in LTR_FEATURE_NAMES)
    assert ltr_art["train_dataset_stats"]["query_groups_count"] == 21
    assert ltr_art["train_dataset_stats"]["holdout_h01_h14_rows_used_in_training_or_tuning"] == 0

    exp63 = evidence_data["experiment_6_3_ltr_and_improved_hybrid"]
    assert exp63["bs07_child_supervision_defect_remediation_proof"]["bc178b_unsupervised_child_only_pairs"] == 0

    h_tbl = exp63["unified_evaluation_11_systems"]["h01_h14_holdout_summary_11systems"]
    assert len(h_tbl) == 11

    # Verify exact 4-decimal parity of Hybrid-AS-IS against Phase A baseline specification
    asis = h_tbl["Hybrid-AS-IS (BC178A)"]
    assert asis["P@10_Variant_A_ge1_adaptive"] == 1.0000
    assert asis["P@10_Variant_B_ge2_adaptive"] == 0.9424
    assert asis["P@10_Variant_C_ge1_fixed10"] == 0.4727
    assert asis["P@10_Variant_D_ge2_fixed10"] == 0.4273
    assert asis["P@10_Variant_E_eq3_ideal_adaptive"] == 0.7848
    assert asis["NDCG@5_N11_AllRanked"] == 0.9811
    assert asis["NDCG@5_N9_StaticRubric"] == 0.9769
    assert asis["NDCG@5_N7_ClosedWorld"] == 0.9702

    # Every single one of the 11 systems must have 0.0% hard constraint violations & CSR == 1.0
    for sn, m in h_tbl.items():
        assert m["CSR"] == 1.0000, f"{sn} CSR != 1.0: {m}"
        assert m["Hard_Constraint_Violation_Rate_Pct"] == 0.0, f"{sn} had hard violations: {m}"
        assert m["Zero_Result_Accuracy_H06_H07"] == 1.0000

    # Improved Hybrid-BC178B must achieve >= AS-IS on strict NDCG@5, MRR(grade==3), P@10 Variant B, AND deliver substantial multi-room savings!
    imp = h_tbl["Hybrid-BC178B-Improved"]
    assert imp["NDCG@5_N9_StaticRubric"] >= asis["NDCG@5_N9_StaticRubric"]
    assert imp["MRR_grade_eq_3_N9_StaticRubric"] >= asis["MRR_grade_eq_3_N9_StaticRubric"]
    assert imp["P@10_Variant_B_ge2_adaptive"] >= asis["P@10_Variant_B_ge2_adaptive"]
    assert imp["Mean_Top1_Combo_Savings_MultiRoomBudget5_Pct"] > 40.0

    # Verify 5x H14 deterministic stability
    det = exp63["unified_evaluation_11_systems"]["h14_5x_determinism_hybrid_bc178b"]
    assert det["min_jaccard_at_10"] == 1.0
    assert det["min_kendall_tau"] == 1.0


def test_07_notebook_nbformat_and_cells_valid():
    nb_path = BOOKINGONE_AI_ROOT / "notebooks" / "bc178b" / "02_BC178B_Recommender_Systems_Experiments.ipynb"
    assert nb_path.is_file()
    nb = json.loads(nb_path.read_text(encoding="utf-8"))
    assert nb["nbformat"] == 4
    assert len(nb["cells"]) >= 8
    code_cells = [c for c in nb["cells"] if c["cell_type"] == "code"]
    md_cells = [c for c in nb["cells"] if c["cell_type"] == "markdown"]
    assert len(code_cells) >= 4 and len(md_cells) >= 4

