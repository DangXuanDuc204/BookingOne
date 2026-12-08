"""
Automated Pytest Suite for BookingOne BC178B Wave 5 — Machine Learning Price Prediction Experiments.

Run with:
    python -B -m pytest -p no:cacheprovider BookingOne_AI/tests/bc178b/test_w5_price_models_bc178b.py
"""

from __future__ import annotations

import json
from pathlib import Path

import joblib
import numpy as np
import pandas as pd
from sklearn.pipeline import Pipeline

from src.bc178b.train_price_models_bc178b import (
    AI_ROOT,
    EVIDENCE_W5_DIR,
    MODELS_PRICE_DIR,
    NOTEBOOKS_DIR,
    OUTPUTS_PRICE_DIR,
    PORTUGAL_CLEAN_CSV,
    VND_DEDUP_74_CSV,
    prepare_eur_features,
    prepare_vnd_features,
    sha256_file,
    verify_protected_baseline_w5,
)


def _load_evidence() -> dict:
    ev_path = EVIDENCE_W5_DIR / "W5_PRICE_ML_EXPERIMENTS_BC178B.json"
    assert ev_path.is_file(), f"Missing Wave 5 evidence JSON: {ev_path}"
    return json.loads(ev_path.read_text(encoding="utf-8"))


def test_protected_baseline_and_vnd_sentinel_untouched() -> None:
    check = verify_protected_baseline_w5()
    assert check["status"] == "100%_UNTOUCHED_VERIFIED"
    assert check["core_20_protected_files_verified"] == "20/20"
    assert check["companion_metrics_json_verified"] == "1/1"
    assert check["all_235_pre_existing_bookingone_ai_files_verified"] == "235/235"
    assert check["sentinel_bookingone_price_model_vnd_joblib_absent"] is True
    assert check["new_files_strictly_confined_to_bc178b_namespaces"] is True


def test_resource_and_ram_guardrail_compliance() -> None:
    ev = _load_evidence()
    assert ev["deterministic_seed"] == 178
    rg = ev["resource_and_isolation_guardrails"]
    assert rg["peak_rss_mb"] <= 450.0, f"Peak RSS {rg['peak_rss_mb']} MB exceeded 450 MB guardrail!"
    assert rg["within_450mb_rss_guardrail"] is True
    assert rg["n_jobs_cap"] == 2
    assert rg["float32_enforced"] is True
    assert rg["tensorflow_imported"] is False
    assert rg["mariadb_touched"] is False


def test_track_a_eur_anti_leakage_and_7_models_benchmark() -> None:
    ev = _load_evidence()
    ta = ev["track_a_portugal_eur_experiments"]

    assert ta["currency"] == "EUR"
    assert ta["usable_for_vietnam_vnd"] is False
    assert ta["split_windows"]["train"]["rows"] == 51372
    assert ta["split_windows"]["val"]["rows"] == 11010
    assert ta["split_windows"]["test"]["rows"] == 11006
    assert ta["split_windows"]["train"]["end"] < ta["split_windows"]["val"]["start"]
    assert ta["split_windows"]["val"]["end"] < ta["split_windows"]["test"]["start"]

    al = ta["anti_leakage_audit"]
    assert al["boundary_date_overlap_count"] == 0
    assert al["column_transformer_fit_split"] == "train_only_51372"
    assert al["hyperparameter_selection_split"] == "val_only_11010"
    assert al["test_touched_during_tuning"] is False

    m7 = ta["models_7_benchmark"]
    expected_7 = {
        "dummy_mean",
        "dummy_median",
        "ridge",
        "elastic_net",
        "random_forest",
        "hist_gradient_boosting",
        "xgboost",
    }
    assert set(m7.keys()) == expected_7

    champ_key = ta["champion_model_key"]
    assert champ_key in expected_7
    # Champion must strictly be the lowest val MAE winner
    best_val_mae = min(m7[k]["val"]["mae_eur"] for k in expected_7)
    assert m7[champ_key]["val"]["mae_eur"] == best_val_mae
    # Champion must significantly beat Dummy and Linear models on frozen test
    assert m7[champ_key]["test"]["mae_eur"] < m7["dummy_mean"]["test"]["mae_eur"]
    assert m7[champ_key]["test"]["mae_eur"] < m7["ridge"]["test"]["mae_eur"]
    assert m7[champ_key]["test"]["r2"] > 0.55

    # Deduplication ablation & disaggregated 4-way error analysis present
    dd = ta["deduplication_ablation_59904"]
    assert dd["split_sizes_dedup"] == {
        "train": 41298,
        "val": 9120,
        "test": 9486,
        "total_dedup": 59904,
        "exact_duplicates_removed_total": 13484,
    }
    seg = ta["disaggregated_test_error_analysis"]
    assert set(seg["by_hotel_type"].keys()) == {"City Hotel", "Resort Hotel"}
    assert set(seg["by_season"].keys()) == {"Peak Summer (Jul-Aug)", "Shoulder (May-Jun)"}
    assert len(seg["by_reserved_room_type"]) >= 6
    assert {"Solo", "Couple", "Family"}.issubset(set(seg["by_party_type"].keys()))


def test_track_b_vietnam_vnd_hotel_disjoint_groupkfold_and_readiness_lock() -> None:
    ev = _load_evidence()
    tb = ev["track_b_vietnam_vnd_experiments"]

    assert tb["currency"] == "VND"
    assert tb["eur_to_vnd_conversion_used"] is False
    assert tb["flat_calendar_clones_included"] == 0
    assert tb["hidden_synthetic_demo_rows_included"] == 0

    b1 = tb["setting_b1_all74_17hotels"]
    b2 = tb["setting_b2_official_rack62_13hotels"]
    assert b1["n_rooms"] == 74 and b1["n_distinct_hotels"] == 17
    assert b2["n_rooms"] == 62 and b2["n_distinct_hotels"] == 13
    assert b1["verified_zero_hotel_overlap_all_folds"] is True
    assert b2["verified_zero_hotel_overlap_all_folds"] is True

    expected_vnd_models = {
        "dummy_mean",
        "dummy_median",
        "ridge_vnd",
        "ridge_log1p_vnd",
        "random_forest",
        "hist_gradient_boosting",
        "xgboost",
    }
    assert set(b1["models"].keys()) == expected_vnd_models
    assert set(b2["models"].keys()) == expected_vnd_models
    assert len(tb["per_hotel_oof_error_breakdown_17_hotels"]) == 17

    # Verify BC174 N=6 comparison & quantitative readiness lock
    cmp174 = tb["comparison_vs_bc174_n6_loo_hotel"]["bc174_n6_loo_hotel_4_active_hotels"]
    assert cmp174["n_samples"] == 6
    assert cmp174["random_forest_oof"]["r2"] == -0.6321

    verdict = tb["quantitative_sufficiency_verdict"]
    assert verdict["verdict_code"] == "CHUA_DU_DU_LIEU"
    assert verdict["governance_stamp"] == "RESEARCH_ONLY_INSUFFICIENT_FOR_RUNTIME"
    assert verdict["keep_runtime_vnd_ml_locked"] is True
    assert verdict["gates_passed_count"] == 0
    assert verdict["gates_total_count"] == 4


def test_saved_joblib_pipelines_deserialization_inference_and_governance_stamps() -> None:
    champ_eur = joblib.load(MODELS_PRICE_DIR / "eur_adr_champion_bc178b.joblib")
    dummy_eur = joblib.load(MODELS_PRICE_DIR / "eur_adr_dummy_baseline_bc178b.joblib")
    vnd_diag = joblib.load(MODELS_PRICE_DIR / "vnd_diagnostic_groupkfold_bc178b.joblib")

    assert isinstance(champ_eur, Pipeline)
    assert isinstance(dummy_eur, Pipeline)
    assert isinstance(vnd_diag, Pipeline)

    assert champ_eur.bc178b_metadata_["usable_for_vietnam_vnd_runtime"] is False
    assert champ_eur.bc178b_metadata_["train_rows"] == 51372
    assert dummy_eur.bc178b_metadata_["usable_for_vietnam_vnd_runtime"] is False

    assert vnd_diag.bc178b_metadata_["governance_stamp"] == "RESEARCH_ONLY_INSUFFICIENT_FOR_RUNTIME"
    assert vnd_diag.bc178b_metadata_["runtime_readiness_verdict"] == "CHUA_DU_DU_LIEU"
    assert vnd_diag.bc178b_metadata_["do_not_load_in_production_runtime"] is True

    # Smoke-test inference on frozen test/diagnostic rows
    df_pt_sample = pd.read_csv(PORTUGAL_CLEAN_CSV).tail(5)
    X_pt_s, _, _ = prepare_eur_features(df_pt_sample, include_hotel_type=True)
    preds_eur = champ_eur.predict(X_pt_s)
    assert preds_eur.shape == (5,)
    assert np.all(np.isfinite(preds_eur)) and np.all(preds_eur > 0)

    df_vnd_sample = pd.read_csv(VND_DEDUP_74_CSV).head(5)
    X_vnd_s, _, _ = prepare_vnd_features(df_vnd_sample)
    preds_vnd = vnd_diag.predict(X_vnd_s)
    assert preds_vnd.shape == (5,)
    assert np.all(np.isfinite(preds_vnd)) and np.all(preds_vnd > 100000.0)


def test_section_xv_charts_model_card_samples_notebook_and_sha256_manifest() -> None:
    ev = _load_evidence()
    manifest = ev["generated_artifacts_sha256_manifest"]

    required_figs = [
        "fig01_price_distributions_eur_and_vnd",
        "fig02_eur_7models_comparison_val_test",
        "fig03_eur_learning_curve_and_feature_importance",
        "fig04_vnd_74rooms_groupkfold_pred_vs_actual",
    ]
    for fk in required_figs:
        fp = OUTPUTS_PRICE_DIR / f"{fk}.png"
        assert fp.is_file(), f"Missing PNG chart: {fp}"
        raw_bytes = fp.read_bytes()
        assert raw_bytes[:8] == b"\x89PNG\r\n\x1a\n"
        assert len(raw_bytes) > 30000
        assert sha256_file(fp) == manifest[fk]["sha256"]

    mc_path = OUTPUTS_PRICE_DIR / "MODEL_CARD_PRICE_BC178B.md"
    assert mc_path.is_file() and sha256_file(mc_path) == manifest["model_card_md"]["sha256"]
    mc_text = mc_path.read_text(encoding="utf-8")
    assert "CHUA_DU_DU_LIEU" in mc_text and "RESEARCH_ONLY_INSUFFICIENT_FOR_RUNTIME" in mc_text

    ps_path = OUTPUTS_PRICE_DIR / "prediction_samples_price_bc178b.csv"
    assert ps_path.is_file() and sha256_file(ps_path) == manifest["prediction_samples_csv"]["sha256"]
    ps_df = pd.read_csv(ps_path)
    assert len(ps_df) == 134
    assert int((ps_df["currency"] == "VND").sum()) == 74
    assert int((ps_df["currency"] == "EUR").sum()) == 60

    pm_path = OUTPUTS_PRICE_DIR / "price_metrics_bc178b.json"
    assert pm_path.is_file() and sha256_file(pm_path) == manifest["price_metrics_json"]["sha256"]

    nb_path = NOTEBOOKS_DIR / "01_BC178B_Price_Prediction_Experiments.ipynb"
    assert nb_path.is_file() and sha256_file(nb_path) == manifest["jupyter_notebook_ipynb"]["sha256"]
    nb_json = json.loads(nb_path.read_text(encoding="utf-8"))
    assert nb_json["nbformat"] == 4
    assert len(nb_json["cells"]) >= 6
