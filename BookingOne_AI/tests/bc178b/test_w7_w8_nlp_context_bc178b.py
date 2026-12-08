"""
Automated Verification & Regression Suite for BC178B Waves 7 & 8 (`bc178b-w6-svc-nlp-ctx`):
- Wave 8A: TripAdvisor Binary (vs `sentiment.py`), 3-Class Sentiment & 1–5 Star Rating ML
- Wave 8B: HAMOS Vietnamese & English Hospitality Topic Modeling + Section XI Entity Audit
- Wave 7A: Pre-Booking Context -> Ancillary Service/Amenity Demand ML (`portugal_bookings_clean_bc178b.csv`)
- Wave 7B: 7-Persona Association Rules & BookingOne Context-Aware Service + Room Scorer Invariants
- Section XV & XIX: All artifacts, PNG figures, Model Card, Notebook, RAM <= 450 MB, Protected Baseline 100% Untouched
"""

from __future__ import annotations

import json
import sys
import time
from pathlib import Path

import joblib
import pandas as pd
import pytest

REPO_ROOT = Path(r"D:\Do_An_Tot_Nghiep\BookingOne")
AI_ROOT = REPO_ROOT / "BookingOne_AI"
MODEL_DIR = AI_ROOT / "models" / "bc178b" / "nlp_context"
OUT_DIR = AI_ROOT / "outputs" / "bc178b" / "nlp_context"
NB_PATH = AI_ROOT / "notebooks" / "bc178b" / "03_BC178B_Review_NLP_Service_Context_Experiments.ipynb"
EVIDENCE_JSON = REPO_ROOT / "evidence" / "bc178b" / "06_service_context_nlp" / "W7_W8_SERVICE_CONTEXT_REVIEW_NLP_BC178B.json"

if str(AI_ROOT) not in sys.path:
    sys.path.insert(0, str(AI_ROOT))

from src.bc178b.train_review_nlp_and_context_bc178b import (
    ContextAwarePersonaServiceAndRoomScorer,
    PREBOOKING_ALL_12_COLS,
    infer_vi_topics,
    predict_context_ancillary_demand,
    predict_rating_5star,
    predict_sentiment_3class,
    verify_protected_baseline_untouched,
)
from src.goi_y_dich_vu import ServiceRecommender, load_service_catalog_from_mysql


@pytest.fixture(scope="module")
def evidence_payload() -> dict:
    assert EVIDENCE_JSON.exists(), f"Missing evidence JSON: {EVIDENCE_JSON}"
    return json.loads(EVIDENCE_JSON.read_text(encoding="utf-8"))


def test_01_resource_and_environment_guardrails(evidence_payload: dict) -> None:
    assert evidence_payload["peak_rss_mb"] <= 450.0
    assert evidence_payload["n_jobs"] == 2
    env = evidence_payload["environment_and_guardrails"]
    assert env["tensorflow_imported"] is False
    assert env["nltk_download_called"] is False
    assert env["nltk_word_tokenize_or_vader_called"] is False
    assert env["all_files_on_drive_D"] is True


def test_02_protected_baseline_and_section_xi_zero_review_import(evidence_payload: dict) -> None:
    chk = verify_protected_baseline_untouched()
    assert chk["status"] == "100%_UNTOUCHED"
    assert chk["core_files_verified_count"] == 21
    assert chk["all_235_pre_existing_files_verified"] == 235
    assert chk["mismatches_count"] == 0
    assert chk["forbidden_root_vnd_model_exists"] is False

    sec_xi = (
        evidence_payload["wave_8b_vietnamese_and_multilingual_hospitality_topics"]
        ["entity_matching_audit_section_xi"]
        ["section_xi_hard_compliance_attestation"]
    )
    assert sec_xi["external_reviews_imported_or_copied_to_danhgia"] == 0
    assert sec_xi["cross_hotel_borrowed_ratings"] == 0
    assert sec_xi["fake_customer_reviews_created"] == 0


def test_03_wave_8a_anti_leakage_and_improvement_over_student_sentiment_py(evidence_payload: dict) -> None:
    w8a = evidence_payload["wave_8a_tripadvisor_sentiment_and_5star_rating"]
    ds = w8a["dataset_summary"]
    assert (ds["train_rows"], ds["val_rows"], ds["test_rows"]) == (14343, 3074, 3074)
    assert ds["cross_split_exact_text_overlap"] == 0
    assert ds["tfidf_fit_strictly_on"] == "train_split_only"

    models_8a1 = {m["model_id"]: m for m in w8a["subtask_8a1_binary_vs_student_sentiment_py"]["models"]}
    student_nb = models_8a1["8A1_Student_Baseline_MultinomialNB"]["test"]
    lr_aspect = models_8a1["8A1_LogisticRegression_1_2gram_Aspects"]["test"]
    cal_svc = models_8a1["8A1_Calibrated_LinearSVC_1_2gram_Aspects"]["test"]

    # Negation-aware 1-2 gram + aspect ML models must significantly beat student's unigram MultinomialNB on Macro-F1 & Neg-F1
    assert lr_aspect["macro_f1"] > student_nb["macro_f1"] + 0.05
    assert lr_aspect["neg_f1"] > student_nb["neg_f1"] + 0.10
    assert cal_svc["roc_auc"] > 0.96

    # 8A-2 3-Class Sentiment must retain 3-star neutral reviews with meaningful Neutral recall/F1
    champ_3_id = w8a["subtask_8a2_3class_sentiment"]["champion_model_id"]
    champ_3 = next(m for m in w8a["subtask_8a2_3class_sentiment"]["models"] if m["model_id"] == champ_3_id)
    assert champ_3["test"]["macro_f1"] > 0.65
    assert champ_3["test"]["per_class"]["neu_3_star"]["recall"] > 0.35

    # 8A-3 5-Star Rating must achieve strong QWK & Within-+-1-Star Accuracy
    champ_5_id = w8a["subtask_8a3_5star_rating"]["champion_model_id"]
    champ_5 = next(m for m in w8a["subtask_8a3_5star_rating"]["models"] if m["model_id"] == champ_5_id)
    assert champ_5["test"]["qwk"] > 0.75
    assert champ_5["test"]["within_pm1_star_accuracy"] > 0.92


def test_04_wave_8a_saved_joblib_pipelines_live_inference() -> None:
    sent3_bundle = joblib.load(MODEL_DIR / "tripadvisor_sentiment_3class_bc178b.joblib")
    rat5_bundle = joblib.load(MODEL_DIR / "tripadvisor_rating_5star_bc178b.joblib")

    sample_reviews = [
        "horrible filthy dirty room terrible smell rude staff worst hotel ever noisy all night",
        "decent average stay location was fine but room was small and breakfast was mediocre nothing special",
        "wonderful luxury hotel spotless spacious room comfortable king bed delicious breakfast buffet friendly staff",
    ]
    t0 = time.perf_counter()
    res3 = predict_sentiment_3class(sent3_bundle, sample_reviews)
    res5 = predict_rating_5star(rat5_bundle, sample_reviews)
    elapsed_ms = (time.perf_counter() - t0) * 1000.0

    assert elapsed_ms < 150.0
    assert res3["pred_class_id"][0] == 0  # Negative
    assert res3["pred_class_id"][2] == 2  # Positive
    assert 1 <= res5["pred_stars"][0] <= 2
    assert 4 <= res5["pred_stars"][2] <= 5
    assert all(1 <= s <= 5 for s in res5["pred_stars"])


def test_05_wave_8b_vietnamese_nmf_topics_and_ontology_mapping(evidence_payload: dict) -> None:
    w8b = evidence_payload["wave_8b_vietnamese_and_multilingual_hospitality_topics"]
    assert w8b["corpus_summary"]["hotel_disjoint_cross_split_overlap"] == 0
    assert w8b["bookingone_ontology_coverage"]["tiennghi_covered_count"] == 32

    vi_bundle = joblib.load(MODEL_DIR / "hamos_vi_nmf_topics_bc178b.joblib")
    vi_samples = [
        "bữa sáng buffet nhà hàng món ăn rất ngon cà phê tuyệt vời",
        "hồ bơi vô cực sát bãi biển riêng spa thư giãn tuyệt đẹp",
        "phòng tắm sạch sẽ bồn tắm nằm nước nóng vòi tắm đứng khăn sạch",
    ]
    inferred = infer_vi_topics(vi_bundle, vi_samples)
    assert len(inferred) == 3
    for item in inferred:
        assert len(item["mapped_tiennghi_ids"]) >= 1
        assert len(item["mapped_dichvu_ids"]) >= 1
        assert len(item["mapped_personas"]) >= 1


def test_06_wave_7a_context_ancillary_demand_anti_leakage_and_auc(evidence_payload: dict) -> None:
    w7a = evidence_payload["wave_7a_prebooking_context_ancillary_demand_ml"]
    assert len(PREBOOKING_ALL_12_COLS) == 12
    forbidden_leak_cols = {
        "meal", "adr", "required_car_parking_spaces", "total_of_special_requests",
        "assigned_room_type", "is_canceled", "reservation_status", "booking_changes",
    }
    assert len(set(PREBOOKING_ALL_12_COLS) & forbidden_leak_cols) == 0

    for t_name in ["target_parking_needed", "target_special_requests", "target_meal_upgrade"]:
        models = {m["model_id"]: m for m in w7a["targets"][t_name]["models"]}
        dum = models["Dummy_Prior"]["test"]
        xgb = models["XGBClassifier_Hist"]["test"]
        assert xgb["roc_auc"] > dum["roc_auc"] + 0.15
        assert xgb["pr_auc"] > dum["pr_auc"] + 0.10
        if t_name in ("target_parking_needed", "target_meal_upgrade"):
            assert xgb["pr_auc"] > dum["pr_auc"] * 3.0
        assert xgb["brier_score"] < dum["brier_score"]

    ctx_bundle = joblib.load(MODEL_DIR / "context_ancillary_demand_xgb_bc178b.joblib")
    sample_ctx = pd.DataFrame([{
        "adults": 2, "children": 1, "babies": 0, "total_nights": 4,
        "stays_in_weekend_nights": 2, "lead_time": 35, "arrival_month": 8,
        "is_repeated_guest": 0, "hotel_type": "Resort Hotel",
        "market_segment": "Online TA", "distribution_channel": "TA/TO",
        "reserved_room_type": "D",
    }])
    preds = predict_context_ancillary_demand(ctx_bundle, sample_ctx)
    for t_name in ["target_parking_needed", "target_special_requests", "target_meal_upgrade"]:
        p_val = preds[t_name][0]["probability"]
        assert 0.0 < p_val < 1.0


def test_07_wave_7b_7persona_service_and_room_safety_invariants(evidence_payload: dict) -> None:
    w7b = evidence_payload["wave_7b_association_rules_and_7persona_service_room_eval"]
    bench = w7b["bookingone_7persona_benchmark"]
    inv = bench["hard_safety_and_privacy_invariants"]

    assert bench["evaluated_personas_count"] == 7
    assert bench["swept_verified_khachsan_dichvu_links_total"] == 53
    assert inv["anti_double_charge_violations"] == 0
    assert inv["late_checkout_96_turnover_guard_violations"] == 0
    assert inv["unverified_demo_service_leaks"] == 0
    assert inv["auto_checked_into_cart_count"] == 0
    assert inv["secret_clickstream_tracking_used"] == 0

    # Context-Aware Scorer must outperform AS-IS on both explicit & omitted trip_type flows
    assert (
        bench["service_ndcg_at_2_explicit_triptype"]["bc178b_context_aware_scorer"]
        > bench["service_ndcg_at_2_explicit_triptype"]["as_is_service_recommender"]
    )
    assert (
        bench["service_ndcg_at_2_omitted_triptype_natural_flow_DEF_178A_07"]["bc178b_context_aware_scorer"]
        > bench["service_ndcg_at_2_omitted_triptype_natural_flow_DEF_178A_07"]["as_is_service_recommender"]
    )
    assert bench["distinct_top1_rooms_across_7_personas"] >= 3

    # Direct live runtime check of BS-07 child supervision & Suite LP#3 anti-double-charge on #96
    catalog = load_service_catalog_from_mysql()
    base_rec = ServiceRecommender(service_catalog=catalog)
    rooms_df = pd.read_csv(AI_ROOT / "data" / "processed" / "bc178b" / "bookingone_public_rooms_cb_features.csv")
    ctx_bundle = joblib.load(MODEL_DIR / "context_ancillary_demand_xgb_bc178b.joblib")
    scorer = ContextAwarePersonaServiceAndRoomScorer(base_rec, ctx_bundle, rooms_df)

    # BS-07: unsupervised children (0 adults, 2 children) must return 0 rooms
    assert scorer.rank_rooms_for_persona("P1_gia_dinh", adults=0, children=2) == []

    # Suite LP#3 on KS#2 includes #96 for free -> must be in dich_vu_da_bao_gom, NEVER in goi_y_dich_vu
    res_suite = scorer.recommend_services_context_aware(
        ma_khach_san=2, ma_loai_phong=3, so_nguoi_lon=2, so_tre_em=0, so_dem=2,
        ngay_tra="2026-12-20", inventory_map={3: {"2026-12-20": (3, 0)}},
    )
    paid_ids = {int(x["ma_dich_vu"]) for x in res_suite["goi_y_dich_vu"]}
    inc_ids = {int(x["ma_dich_vu"]) for x in res_suite["dich_vu_da_bao_gom"]}
    assert 96 in inc_ids and 96 not in paid_ids
    assert 97 in inc_ids and 97 not in paid_ids


def test_08_mandatory_section_xv_files_and_notebook_valid() -> None:
    expected_files = [
        MODEL_DIR / "tripadvisor_sentiment_3class_bc178b.joblib",
        MODEL_DIR / "tripadvisor_rating_5star_bc178b.joblib",
        MODEL_DIR / "hamos_vi_nmf_topics_bc178b.joblib",
        MODEL_DIR / "context_ancillary_demand_xgb_bc178b.joblib",
        OUT_DIR / "MODEL_CARD_NLP_CONTEXT_BC178B.md",
        OUT_DIR / "fig08_tripadvisor_sentiment_rating_comparison.png",
        OUT_DIR / "fig09_sentiment_confusion_matrix_3class.png",
        OUT_DIR / "fig10_hamos_vietnamese_topics_heatmap.png",
        OUT_DIR / "fig11_context_ancillary_roc_pr_curves.png",
        OUT_DIR / "prediction_samples_tripadvisor_nlp_bc178b.csv",
        OUT_DIR / "hamos_topics_and_bookingone_mapping_bc178b.csv",
        OUT_DIR / "context_association_rules_and_7persona_eval_bc178b.csv",
        NB_PATH,
        EVIDENCE_JSON,
    ]
    for p in expected_files:
        assert p.exists() and p.stat().st_size > 100, f"Missing or empty mandatory artifact: {p}"

    nb_json = json.loads(NB_PATH.read_text(encoding="utf-8"))
    assert nb_json.get("nbformat") == 4
    assert len(nb_json.get("cells", [])) >= 8
