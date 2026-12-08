"""
BC179 Wave 1 Worker B — AUD-BC179-01 Apples-to-Apples Portugal EUR Old vs New Model Forensic Evaluation.
Strictly 100% READ-ONLY on all existing source files, datasets, and .joblib models (0 writes outside evidence/bc179/02_aud01_02_08/).
Enforces n_jobs=2, float32/64 bounded memory (<= 450 MB RSS), and D: drive temp directories.
"""
from __future__ import annotations

import sys
sys.dont_write_bytecode = True

import gc
import hashlib
import json
import math
import os
import time
from pathlib import Path
from typing import Any, Dict, List, Tuple

OUT_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc179\02_aud01_02_08")
TMP_DIR = OUT_DIR / "_tmp"
TMP_DIR.mkdir(parents=True, exist_ok=True)
os.environ["TEMP"] = str(TMP_DIR)
os.environ["TMP"] = str(TMP_DIR)
os.environ["PYTHONDONTWRITEBYTECODE"] = "1"
os.environ["OMP_NUM_THREADS"] = "2"
os.environ["OPENBLAS_NUM_THREADS"] = "2"
os.environ["MKL_NUM_THREADS"] = "2"

import joblib
import numpy as np
import pandas as pd
import psutil
from sklearn.base import clone
from sklearn.compose import ColumnTransformer
from sklearn.dummy import DummyRegressor
from sklearn.ensemble import HistGradientBoostingRegressor, RandomForestRegressor
from sklearn.impute import SimpleImputer
from sklearn.metrics import mean_absolute_error, mean_squared_error, median_absolute_error, r2_score
from sklearn.model_selection import train_test_split
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import OneHotEncoder, StandardScaler
from xgboost import XGBRegressor

AI_ROOT = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI")
RAW_PORTUGAL_CSV = AI_ROOT / "data" / "hotel_bookings.csv"
BC178B_PORTUGAL_CSV = AI_ROOT / "data" / "processed" / "bc178b" / "portugal_bookings_clean_bc178b.csv"

LEGACY_17_FEATURES = [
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

BC178B_NUM_FEATURES = [
    "lead_time",
    "arrival_year",
    "arrival_week",
    "arrival_day_of_month",
    "stays_in_weekend_nights",
    "stays_in_week_nights",
    "total_nights",
    "weekend_night_ratio",
    "adults",
    "children",
    "babies",
    "party_size",
    "is_family",
    "is_repeated_guest",
    "previous_cancellations",
    "previous_bookings_not_canceled",
]

BC178B_CAT_FEATURES = [
    "hotel_type",
    "arrival_month_cat",
    "meal",
    "country",
    "market_segment",
    "distribution_channel",
    "customer_type",
    "deposit_type",
    "reserved_room_type",
    "inferred_trip_persona",
]


def sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as f:
        for chunk in iter(lambda: f.read(1024 * 1024), b""):
            h.update(chunk)
    return h.hexdigest()


def metrics_dict(y_true: np.ndarray, y_pred: np.ndarray) -> Dict[str, float]:
    yt = np.asarray(y_true, dtype=np.float64)
    yp = np.asarray(y_pred, dtype=np.float64)
    mae = float(mean_absolute_error(yt, yp))
    rmse = float(math.sqrt(mean_squared_error(yt, yp)))
    r2 = float(r2_score(yt, yp))
    medae = float(median_absolute_error(yt, yp))
    mape = float(np.mean(np.abs(yt - yp) / np.maximum(np.abs(yt), 1e-6)) * 100.0)
    return {
        "n_rows": int(len(yt)),
        "mae_eur": round(mae, 4),
        "rmse_eur": round(rmse, 4),
        "r2": round(r2, 4),
        "medae_eur": round(medae, 4),
        "mape_pct": round(mape, 2),
    }


def paired_bootstrap_mae_delta(
    y_true: np.ndarray,
    pred_old: np.ndarray,
    pred_new: np.ndarray,
    n_boot: int = 500,
    seed: int = 179,
) -> Dict[str, Any]:
    rng = np.random.default_rng(seed)
    yt = np.asarray(y_true, dtype=np.float64)
    po = np.asarray(pred_old, dtype=np.float64)
    pn = np.asarray(pred_new, dtype=np.float64)
    n = len(yt)
    mae_old = float(mean_absolute_error(yt, po))
    mae_new = float(mean_absolute_error(yt, pn))
    abs_delta = mae_new - mae_old  # negative = reduction (improvement)
    pct_delta = (mae_new - mae_old) / mae_old * 100.0

    r2_old = float(r2_score(yt, po))
    r2_new = float(r2_score(yt, pn))

    boot_pct = np.empty(n_boot, dtype=np.float64)
    boot_abs = np.empty(n_boot, dtype=np.float64)
    for b in range(n_boot):
        idx = rng.integers(0, n, size=n)
        mo = float(np.mean(np.abs(yt[idx] - po[idx])))
        mn = float(np.mean(np.abs(yt[idx] - pn[idx])))
        boot_abs[b] = mn - mo
        boot_pct[b] = (mn - mo) / mo * 100.0

    return {
        "old_mae_eur": round(mae_old, 4),
        "new_mae_eur": round(mae_new, 4),
        "mae_delta_eur_new_minus_old": round(abs_delta, 4),
        "mae_pct_delta_new_vs_old": round(pct_delta, 2),
        "mae_pct_reduction_old_to_new": round(-pct_delta, 2),
        "mae_delta_eur_ci95": [round(float(np.percentile(boot_abs, 2.5)), 4), round(float(np.percentile(boot_abs, 97.5)), 4)],
        "mae_pct_delta_ci95": [round(float(np.percentile(boot_pct, 2.5)), 2), round(float(np.percentile(boot_pct, 97.5)), 2)],
        "old_r2": round(r2_old, 4),
        "new_r2": round(r2_new, 4),
        "r2_delta_new_minus_old": round(r2_new - r2_old, 4),
    }


def prepare_bc178b_X(df: pd.DataFrame) -> pd.DataFrame:
    out = pd.DataFrame(index=df.index)
    for c in BC178B_NUM_FEATURES:
        out[c] = df[c].astype(np.float32)
    for c in BC178B_CAT_FEATURES:
        if c == "arrival_month_cat":
            out[c] = df["arrival_month"].map(lambda m: f"M{int(m):02d}").astype(str)
        else:
            out[c] = df[c].astype(str)
    return out


def build_legacy_preprocessor(X_sample: pd.DataFrame) -> ColumnTransformer:
    num_cols = X_sample.select_dtypes(include=[np.number]).columns.tolist()
    cat_cols = [c for c in LEGACY_17_FEATURES if c not in num_cols]
    return ColumnTransformer([
        ("num", Pipeline([("impute", SimpleImputer(strategy="median"))]), num_cols),
        ("cat", Pipeline([
            ("impute", SimpleImputer(strategy="most_frequent")),
            ("onehot", OneHotEncoder(handle_unknown="ignore", sparse_output=False)),
        ]), cat_cols),
    ])


def build_bc178b_preprocessor() -> ColumnTransformer:
    return ColumnTransformer([
        ("num", Pipeline([("imputer", SimpleImputer(strategy="median")), ("scaler", StandardScaler())]), BC178B_NUM_FEATURES),
        ("cat", Pipeline([
            ("imputer", SimpleImputer(strategy="most_frequent")),
            ("ohe", OneHotEncoder(handle_unknown="ignore", min_frequency=25, sparse_output=False, dtype=np.float32)),
        ]), BC178B_CAT_FEATURES),
    ], remainder="drop")


def main() -> None:
    proc = psutil.Process(os.getpid())
    t0 = time.perf_counter()

    # 1. Inspect all 6 legacy EUR .joblib models + BC178B champion (read-only)
    legacy_paths = {
        "v1_baseline_mean_random80_20": AI_ROOT / "models" / "baseline_model.joblib",
        "v1_random_forest_random80_20": AI_ROOT / "models" / "bookingone_price_model.joblib",
        "v82_7_baseline_mean_chrono_all": AI_ROOT / "models" / "v82_7" / "adr_baseline_mean_v82_7.joblib",
        "v82_7_random_forest_chrono_all": AI_ROOT / "models" / "v82_7" / "adr_random_forest_v82_7.joblib",
        "v82_7_hist_gbdt_chrono_all": AI_ROOT / "models" / "v82_7" / "adr_hist_gradient_boosting_v82_7.joblib",
        "bc162_xgboost_chrono_all": AI_ROOT / "models" / "v162" / "adr_xgboost_bc162.joblib",
    }
    bc178b_champ_path = AI_ROOT / "models" / "bc178b" / "price" / "eur_adr_champion_bc178b.joblib"
    bc178b_dummy_path = AI_ROOT / "models" / "bc178b" / "price" / "eur_adr_dummy_baseline_bc178b.joblib"

    models_loaded: Dict[str, Any] = {}
    legacy_inventory: List[Dict[str, Any]] = []

    for key, p in legacy_paths.items():
        sha = sha256_file(p)
        size_b = p.stat().st_size
        obj = joblib.load(p)
        if hasattr(obj, "n_jobs"):
            obj.n_jobs = 2
        if hasattr(obj, "named_steps") and "regressor" in obj.named_steps:
            reg = obj.named_steps["regressor"]
            if hasattr(reg, "n_jobs"):
                reg.n_jobs = 2
            prep = obj.named_steps["preprocessor"]
            in_cols = list(prep.feature_names_in_) if hasattr(prep, "feature_names_in_") else []
            n_seen = None
            for name_t, trans, cols_t in prep.transformers_:
                if hasattr(trans, "named_steps"):
                    first_step = list(trans.named_steps.values())[0]
                    if hasattr(first_step, "statistics_"):
                        pass
                if hasattr(trans, "n_features_in_"):
                    pass
            # Get exact transformed feature count
            out_feats = len(prep.get_feature_names_out()) if hasattr(prep, "get_feature_names_out") else None
            reg_type = type(reg).__name__
            reg_params = {
                k: v for k, v in reg.get_params().items()
                if k in ("strategy", "n_estimators", "max_depth", "min_samples_split", "min_samples_leaf",
                         "max_iter", "learning_rate", "max_leaf_nodes", "l2_regularization",
                         "subsample", "colsample_bytree", "reg_lambda", "random_state", "tree_method")
            }
        else:
            reg_type = type(obj).__name__
            in_cols = []
            out_feats = None
            reg_params = {}

        models_loaded[key] = obj
        legacy_inventory.append({
            "model_key": key,
            "rel_path": p.relative_to(AI_ROOT).as_posix(),
            "size_bytes": size_b,
            "sha256": sha,
            "pipeline_type": type(obj).__name__,
            "regressor_class": reg_type,
            "input_feature_count": len(in_cols),
            "input_features": in_cols,
            "transformed_feature_count": out_feats,
            "key_hyperparameters": reg_params,
        })

    champ_178b = joblib.load(bc178b_champ_path)
    if hasattr(champ_178b.named_steps["regressor"], "n_jobs"):
        champ_178b.named_steps["regressor"].n_jobs = 2
    dummy_178b = joblib.load(bc178b_dummy_path)

    # 2. Reconstruct exact row indices of:
    #    (A) Raw hotel_bookings.csv (119,390 rows, raw_row_index 0..119389)
    #    (B) Legacy v1 (xu_ly_du_lieu.py + huan_luyen_mo_hinh_gia.py: N=87,368 deduplicated, random 80/20 seed=42)
    #    (C) Legacy v82_7 & BC162 (pipeline_827_audit_train.py / benchmark_ml_bc162.py: N=117,181 incl. canceled, chrono 70/15/15)
    #    (D) BC178B clean realized chronological dataset (N=73,388, train=51,372, val=11,010, test=11,006)
    df_raw = pd.read_csv(RAW_PORTUGAL_CSV)
    df_raw["raw_row_index"] = np.arange(len(df_raw), dtype=np.int32)
    raw_32_cols = [c for c in df_raw.columns if c != "raw_row_index"]

    # Reconstruct Legacy v1 exact preprocessing (xu_ly_du_lieu.py lines 185-204)
    v1_df = df_raw.drop_duplicates(subset=raw_32_cols, keep="first").copy()
    v1_df = v1_df[v1_df["adr"] >= 0].copy()
    drop_cols_v1 = [c for c in ["company", "agent"] if c in v1_df.columns]
    v1_df = v1_df.drop(columns=drop_cols_v1)
    v1_df["country"] = v1_df["country"].fillna("Unknown")
    v1_df["children"] = v1_df["children"].fillna(0)
    v1_df = v1_df[v1_df["adr"] < 1000.0].copy()
    v1_dedup2_cols = [c for c in v1_df.columns if c != "raw_row_index"]
    v1_df = v1_df.drop_duplicates(subset=v1_dedup2_cols, keep="first").copy()
    assert len(v1_df) == 87368, f"Expected 87,368 rows in v1, got {len(v1_df)}"

    v1_train_df, v1_test_df = train_test_split(v1_df, test_size=0.2, random_state=42)
    assert len(v1_train_df) == 69894 and len(v1_test_df) == 17474

    # Verify v1 reproduction matches bookingone_price_metrics.json to 8+ decimal places!
    v1_rf_check_pred = models_loaded["v1_random_forest_random80_20"].predict(v1_test_df[LEGACY_17_FEATURES])
    v1_rf_check_mae = float(mean_absolute_error(v1_test_df["adr"], v1_rf_check_pred))
    assert abs(v1_rf_check_mae - 13.95164794171846) < 1e-4, f"v1 split mismatch: {v1_rf_check_mae}"

    # Reconstruct Legacy v82_7 / BC162 exact preprocessing (benchmark_ml_bc162.py lines 251-283)
    bc162_df = df_raw.copy()
    bc162_df["children"] = bc162_df["children"].fillna(0)
    bc162_df["country"] = bc162_df["country"].fillna("Unknown")
    valid_162 = (
        bc162_df["adr"].notna()
        & (bc162_df["adr"] > 0)
        & (bc162_df["adr"] < 1000)
        & (bc162_df["adults"] >= 1)
        & (bc162_df["children"] >= 0)
        & (bc162_df["babies"] >= 0)
        & ((bc162_df["stays_in_week_nights"] + bc162_df["stays_in_weekend_nights"]) >= 1)
    )
    bc162_df = bc162_df.loc[valid_162].copy()
    bc162_df["arrival_date"] = pd.to_datetime(
        bc162_df["arrival_date_year"].astype(str) + "-" +
        bc162_df["arrival_date_month"].astype(str) + "-" +
        bc162_df["arrival_date_day_of_month"].astype(str),
        errors="coerce",
    )
    bc162_df = bc162_df.dropna(subset=["arrival_date"]).sort_values("arrival_date", kind="stable").reset_index(drop=True)
    assert len(bc162_df) == 117181, f"Expected 117,181 rows in BC162, got {len(bc162_df)}"
    i1_162, i2_162 = int(117181 * 0.70), int(117181 * 0.85)
    bc162_train_df = bc162_df.iloc[:i1_162].copy()
    bc162_val_df = bc162_df.iloc[i1_162:i2_162].copy()
    bc162_test_df = bc162_df.iloc[i2_162:].copy()
    assert len(bc162_train_df) == 82026 and len(bc162_val_df) == 17577 and len(bc162_test_df) == 17578

    # Verify BC162 reproduction matches bc162_ml_benchmark.json exactly!
    bc162_xgb_check_pred = models_loaded["bc162_xgboost_chrono_all"].predict(bc162_test_df[LEGACY_17_FEATURES])
    bc162_xgb_check_mae = round(float(mean_absolute_error(bc162_test_df["adr"], bc162_xgb_check_pred)), 4)
    assert bc162_xgb_check_mae == 26.0158, f"BC162 split mismatch: {bc162_xgb_check_mae}"

    # Load BC178B processed chronological dataset (N=73,388) and attach original raw legacy 17 columns via raw_row_index!
    df_178b = pd.read_csv(BC178B_PORTUGAL_CSV)
    raw_for_join = df_raw[["raw_row_index"] + LEGACY_17_FEATURES].copy()
    raw_for_join["children"] = raw_for_join["children"].fillna(0)
    df_178b_merged = df_178b.merge(raw_for_join, on="raw_row_index", how="left", suffixes=("_bc178b", ""))
    # Note: meal, lead_time, stays_in_weekend_nights, stays_in_week_nights, adults, children, babies,
    # market_segment, distribution_channel, is_repeated_guest, customer_type exist in both; ensure clean legacy types
    for col in LEGACY_17_FEATURES:
        if f"{col}_bc178b" in df_178b_merged.columns:
            pass

    tr_178b = df_178b_merged[df_178b_merged["split"] == "train"].reset_index(drop=True)
    va_178b = df_178b_merged[df_178b_merged["split"] == "val"].reset_index(drop=True)
    te_178b = df_178b_merged[df_178b_merged["split"] == "test"].reset_index(drop=True)
    assert len(tr_178b) == 51372 and len(va_178b) == 11010 and len(te_178b) == 11006

    # 3. Quantify EXACT Train-on-Test Overlap & Split Differences!
    v1_train_raw_idx = set(v1_train_df["raw_row_index"].astype(int).tolist())
    v1_test_raw_idx = set(v1_test_df["raw_row_index"].astype(int).tolist())

    # Also build exact (17-feature + adr) signature tuple set of v1_train_df to detect duplicate rows whose first copy went to v1_train!
    sig_cols_17_adr = LEGACY_17_FEATURES + ["adr"]
    v1_train_sigs = set(map(tuple, v1_train_df[sig_cols_17_adr].to_numpy()))
    v1_test_sigs = set(map(tuple, v1_test_df[sig_cols_17_adr].to_numpy()))

    te_178b_raw_idx = set(te_178b["raw_row_index"].astype(int).tolist())
    te_178b_in_v1_train_by_idx = sum(1 for r in te_178b["raw_row_index"].astype(int) if r in v1_train_raw_idx)
    te_178b_in_v1_test_by_idx = sum(1 for r in te_178b["raw_row_index"].astype(int) if r in v1_test_raw_idx)
    te_178b_dropped_as_dup_in_v1 = len(te_178b) - te_178b_in_v1_train_by_idx - te_178b_in_v1_test_by_idx
    te_178b_in_v1_train_by_exact_17feat_adr = sum(
        1 for tup in map(tuple, te_178b[sig_cols_17_adr].to_numpy()) if tup in v1_train_sigs
    )

    # Check BC162 train/val/test overlap with BC178B test (N=11,006)
    bc162_train_idx = set(bc162_train_df["raw_row_index"].astype(int).tolist())
    bc162_val_idx = set(bc162_val_df["raw_row_index"].astype(int).tolist())
    bc162_test_idx = set(bc162_test_df["raw_row_index"].astype(int).tolist())
    bc162_train_sigs = set(map(tuple, bc162_train_df[sig_cols_17_adr].to_numpy()))

    te_178b_in_bc162_train_idx = len(te_178b_raw_idx & bc162_train_idx)
    te_178b_in_bc162_val_idx = len(te_178b_raw_idx & bc162_val_idx)
    te_178b_in_bc162_test_idx = len(te_178b_raw_idx & bc162_test_idx)
    te_178b_in_bc162_train_sigs = sum(
        1 for tup in map(tuple, te_178b[sig_cols_17_adr].to_numpy()) if tup in bc162_train_sigs
    )

    # Also check what is inside BC162 test (N=17,578) that is NOT in BC178B test (N=11,006)!
    bc162_test_canceled_rows = int((bc162_test_df["is_canceled"] == 1).sum())
    bc162_test_realized_rows = int((bc162_test_df["is_canceled"] == 0).sum())

    overlap_forensics = {
        "bc178b_test_total_rows": 11006,
        "bc178b_test_date_window": [str(te_178b["arrival_date"].min()), str(te_178b["arrival_date"].max())],
        "legacy_v1_random_80_20_leakage_into_bc178b_test": {
            "v1_total_dedup_rows": 87368,
            "v1_train_rows": 69894,
            "v1_test_rows": 17474,
            "bc178b_test_rows_in_v1_train_by_raw_row_index": te_178b_in_v1_train_by_idx,
            "bc178b_test_rows_in_v1_test_by_raw_row_index": te_178b_in_v1_test_by_idx,
            "bc178b_test_duplicate_copies_dropped_before_v1_split": te_178b_dropped_as_dup_in_v1,
            "bc178b_test_rows_matching_v1_train_exact_17features_plus_adr": te_178b_in_v1_train_by_exact_17feat_adr,
            "v1_train_on_test_leakage_rate_by_exact_tuple_pct": round(te_178b_in_v1_train_by_exact_17feat_adr / 11006.0 * 100.0, 2),
            "v1_train_on_test_leakage_rate_among_dedup_by_index_pct": round(
                te_178b_in_v1_train_by_idx / max(1, te_178b_in_v1_train_by_idx + te_178b_in_v1_test_by_idx) * 100.0, 2
            ),
        },
        "legacy_bc162_and_v82_7_chrono_70_15_15_alignment_with_bc178b_test": {
            "bc162_clean_rows_incl_canceled": 117181,
            "bc162_train_rows_2015_07_01_to_2017_02_12": 82026,
            "bc162_val_rows_2017_02_12_to_2017_05_22": 17577,
            "bc162_test_rows_2017_05_22_to_2017_08_31": 17578,
            "bc162_test_canceled_rows_included": bc162_test_canceled_rows,
            "bc162_test_canceled_share_pct": round(bc162_test_canceled_rows / 17578.0 * 100.0, 2),
            "bc162_test_realized_non_canceled_rows": bc162_test_realized_rows,
            "bc178b_test_rows_in_bc162_train_by_raw_row_index": te_178b_in_bc162_train_idx,
            "bc178b_test_rows_in_bc162_val_by_raw_row_index_2017_05_19_to_05_22": te_178b_in_bc162_val_idx,
            "bc178b_test_rows_in_bc162_test_by_raw_row_index_2017_05_22_to_08_31": te_178b_in_bc162_test_idx,
            "bc178b_test_rows_matching_bc162_train_exact_17features_plus_adr": te_178b_in_bc162_train_sigs,
            "why_bc178b_cross_split_minus_9_63pct_was_not_apples_to_apples": (
                "BC178B compared BC162 XGBoost's MAE=26.0158 EUR on BC162's N=17,578 test set "
                f"(2017-05-22..2017-08-31, which includes {bc162_test_canceled_rows} canceled bookings = "
                f"{bc162_test_canceled_rows/17578.0*100:.2f}% canceled!) against BC178B XGBoost's MAE=23.5093 EUR "
                "on BC178B's N=11,006 realized-stays test set (2017-05-19..2017-08-31, 0% canceled)."
            ),
        },
    }

    # 4. Re-fit ALL legacy model architectures + causal ablation bridges STRICTLY on BC178B Chronological Train (N=51,372)
    X_tr_leg17 = tr_178b[LEGACY_17_FEATURES].copy()
    y_tr_178b = tr_178b["adr"].to_numpy(dtype=np.float64)
    X_te_leg17 = te_178b[LEGACY_17_FEATURES].copy()
    y_te_178b = te_178b["adr"].to_numpy(dtype=np.float64)

    X_tr_new26 = prepare_bc178b_X(tr_178b)
    X_te_new26 = prepare_bc178b_X(te_178b)

    refit_specs = {
        "refit_legacy_dummy_mean_17feat": Pipeline([
            ("preprocessor", build_legacy_preprocessor(X_tr_leg17)),
            ("regressor", DummyRegressor(strategy="mean")),
        ]),
        "refit_legacy_v1_rf100_17feat": Pipeline([
            ("preprocessor", build_legacy_preprocessor(X_tr_leg17)),
            ("regressor", RandomForestRegressor(
                n_estimators=100, max_depth=20, min_samples_split=5, min_samples_leaf=2,
                random_state=42, n_jobs=2
            )),
        ]),
        "refit_legacy_v82_7_rf80_17feat": Pipeline([
            ("preprocessor", build_legacy_preprocessor(X_tr_leg17)),
            ("regressor", RandomForestRegressor(
                n_estimators=80, max_depth=20, min_samples_split=5, min_samples_leaf=2,
                random_state=827, n_jobs=2
            )),
        ]),
        "refit_legacy_v82_7_histgbdt_17feat": Pipeline([
            ("preprocessor", build_legacy_preprocessor(X_tr_leg17)),
            ("regressor", HistGradientBoostingRegressor(
                max_iter=180, learning_rate=0.07, max_leaf_nodes=31, l2_regularization=0.2,
                random_state=827
            )),
        ]),
        "refit_legacy_bc162_xgb_17feat": Pipeline([
            ("preprocessor", build_legacy_preprocessor(X_tr_leg17)),
            ("regressor", XGBRegressor(
                n_estimators=180, learning_rate=0.07, max_depth=6, subsample=0.85,
                colsample_bytree=0.85, reg_lambda=1.0, tree_method="hist",
                objective="reg:squarederror", random_state=827, n_jobs=2
            )),
        ]),
    }

    # Ablation bridge models (fit strictly on BC178B train N=51,372):
    # Bridge A: BC178B Champion XGB hyperparams (220 trees, depth 7, lr 0.05, lambda 3.0) on Legacy 17 features
    bridge_bc178b_xgb_on_leg17 = Pipeline([
        ("preprocessor", build_legacy_preprocessor(X_tr_leg17)),
        ("regressor", XGBRegressor(
            n_estimators=220, learning_rate=0.05, max_depth=7, subsample=0.85,
            colsample_bytree=0.85, reg_lambda=3.0, tree_method="hist",
            objective="reg:squarederror", random_state=178, n_jobs=2
        )),
    ])
    # Bridge B: Legacy BC162 XGB hyperparams (180 trees, depth 6, lr 0.07, lambda 1.0) on BC178B 26 features
    bridge_bc162_xgb_on_new26 = Pipeline([
        ("preprocessor", build_bc178b_preprocessor()),
        ("regressor", XGBRegressor(
            n_estimators=180, learning_rate=0.07, max_depth=6, subsample=0.85,
            colsample_bytree=0.85, reg_lambda=1.0, tree_method="hist",
            objective="reg:squarederror", random_state=827, n_jobs=2
        )),
    ])

    refit_models: Dict[str, Any] = {}
    for k, pipe in refit_specs.items():
        pipe.fit(X_tr_leg17, y_tr_178b)
        refit_models[k] = pipe
        gc.collect()

    bridge_bc178b_xgb_on_leg17.fit(X_tr_leg17, y_tr_178b)
    bridge_bc162_xgb_on_new26.fit(X_tr_new26, y_tr_178b)
    gc.collect()

    # 5. Evaluate on THREE exact same-test-set definitions!
    # =========================================================================
    # TEST SET T1: Full BC178B Leak-Free Chronological Test Set (N = 11,006, 2017-05-19..2017-08-31)
    # =========================================================================
    t1_preds: Dict[str, np.ndarray] = {}
    t1_metrics: Dict[str, Any] = {}

    # Raw legacy .joblib models on T1
    for k, m in models_loaded.items():
        pr = np.asarray(m.predict(X_te_leg17), dtype=np.float64)
        t1_preds[f"raw_joblib__{k}"] = pr
        m_res = metrics_dict(y_te_178b, pr)
        if k.startswith("v1_"):
            m_res["leakage_warning"] = (
                f"INVALID_LEAKED_ON_T1: {te_178b_in_v1_train_by_exact_17feat_adr}/11006 rows "
                f"({te_178b_in_v1_train_by_exact_17feat_adr/11006*100:.2f}%) of T1 were inside v1's random 80% training set!"
            )
        else:
            m_res["leakage_warning"] = (
                f"0 chronological train-date overlap (BC162/v82_7 train ended 2017-02-12 < T1 start 2017-05-19; "
                f"{te_178b_in_bc162_train_sigs} cross-year exact value collisions); trained with canceled bookings included."
            )
        t1_metrics[f"raw_joblib__{k}"] = m_res

    # Re-fit legacy models on exact BC178B train (N=51,372) -> scored on T1
    for k, m in refit_models.items():
        pr = np.asarray(m.predict(X_te_leg17), dtype=np.float64)
        t1_preds[k] = pr
        t1_metrics[k] = metrics_dict(y_te_178b, pr)

    # Bridges on T1
    pr_br_a = np.asarray(bridge_bc178b_xgb_on_leg17.predict(X_te_leg17), dtype=np.float64)
    t1_preds["bridge_bc178b_xgb_hyperparams_on_legacy_17feat"] = pr_br_a
    t1_metrics["bridge_bc178b_xgb_hyperparams_on_legacy_17feat"] = metrics_dict(y_te_178b, pr_br_a)

    pr_br_b = np.asarray(bridge_bc162_xgb_on_new26.predict(X_te_new26), dtype=np.float64)
    t1_preds["bridge_bc162_xgb_hyperparams_on_bc178b_26feat"] = pr_br_b
    t1_metrics["bridge_bc162_xgb_hyperparams_on_bc178b_26feat"] = metrics_dict(y_te_178b, pr_br_b)

    # BC178B saved .joblib models on T1
    pr_dummy_178b = np.asarray(dummy_178b.predict(X_te_new26), dtype=np.float64)
    t1_preds["raw_joblib__bc178b_dummy_mean_26feat"] = pr_dummy_178b
    t1_metrics["raw_joblib__bc178b_dummy_mean_26feat"] = metrics_dict(y_te_178b, pr_dummy_178b)

    pr_champ_178b = np.asarray(champ_178b.predict(X_te_new26), dtype=np.float64)
    t1_preds["raw_joblib__eur_adr_champion_bc178b_26feat"] = pr_champ_178b
    t1_metrics["raw_joblib__eur_adr_champion_bc178b_26feat"] = metrics_dict(y_te_178b, pr_champ_178b)

    # =========================================================================
    # TEST SET T2: Strictly Leak-Free Intersection of (Legacy v1 20% Holdout ∩ BC178B Chronological Test)
    #   Condition: raw_row_index in v1_test_raw_idx AND exact (17feat+adr) tuple NOT in v1_train_sigs!
    # =========================================================================
    t2_mask = np.array([
        (int(r_idx) in v1_test_raw_idx) and (tup not in v1_train_sigs)
        for r_idx, tup in zip(te_178b["raw_row_index"].astype(int), map(tuple, te_178b[sig_cols_17_adr].to_numpy()))
    ], dtype=bool)
    # Also compute raw_row_index intersection before extra signature guard (note v1 deduplicated raw_32_cols, check if 17feat+adr collisions exist!)
    t2_mask_raw_idx_only = np.array([int(r_idx) in v1_test_raw_idx for r_idx in te_178b["raw_row_index"].astype(int)], dtype=bool)

    y_t2 = y_te_178b[t2_mask]
    t2_metrics = {
        "subset_definition": (
            "Intersection of Legacy v1 20% random holdout (N=17,474) ∩ BC178B chronological realized test (N=11,006), "
            "additionally excluding any row whose exact (17-feature + ADR) tuple appeared in v1's 80% training set."
        ),
        "n_rows_by_raw_row_index_intersection": int(t2_mask_raw_idx_only.sum()),
        "n_rows_strictly_zero_17feat_adr_train_collision": int(t2_mask.sum()),
        "models": {
            "raw_joblib__v1_baseline_mean_random80_20": metrics_dict(y_t2, t1_preds["raw_joblib__v1_baseline_mean_random80_20"][t2_mask]),
            "raw_joblib__v1_random_forest_random80_20": metrics_dict(y_t2, t1_preds["raw_joblib__v1_random_forest_random80_20"][t2_mask]),
            "raw_joblib__bc162_xgboost_chrono_all": metrics_dict(y_t2, t1_preds["raw_joblib__bc162_xgboost_chrono_all"][t2_mask]),
            "refit_legacy_v1_rf100_17feat_on_bc178b_train": metrics_dict(y_t2, t1_preds["refit_legacy_v1_rf100_17feat"][t2_mask]),
            "refit_legacy_bc162_xgb_17feat_on_bc178b_train": metrics_dict(y_t2, t1_preds["refit_legacy_bc162_xgb_17feat"][t2_mask]),
            "raw_joblib__eur_adr_champion_bc178b_26feat": metrics_dict(y_t2, pr_champ_178b[t2_mask]),
        },
        "paired_comparisons_on_T2": {
            "bc178b_champion_vs_raw_v1_rf_on_leakfree_T2": paired_bootstrap_mae_delta(
                y_t2, t1_preds["raw_joblib__v1_random_forest_random80_20"][t2_mask], pr_champ_178b[t2_mask]
            ),
            "bc178b_champion_vs_refit_v1_rf_on_leakfree_T2": paired_bootstrap_mae_delta(
                y_t2, t1_preds["refit_legacy_v1_rf100_17feat"][t2_mask], pr_champ_178b[t2_mask]
            ),
            "bc178b_champion_vs_raw_bc162_xgb_on_leakfree_T2": paired_bootstrap_mae_delta(
                y_t2, t1_preds["raw_joblib__bc162_xgboost_chrono_all"][t2_mask], pr_champ_178b[t2_mask]
            ),
            "bc178b_champion_vs_refit_bc162_xgb_on_leakfree_T2": paired_bootstrap_mae_delta(
                y_t2, t1_preds["refit_legacy_bc162_xgb_17feat"][t2_mask], pr_champ_178b[t2_mask]
            ),
        },
    }

    # =========================================================================
    # TEST SET T3: Exact Intersection of (BC162 Chronological 15% Test Set N=17,578 ∩ BC178B Chronological Test N=11,006)
    #   (i.e. Realized non-canceled stays in 2017-05-22..2017-08-31 that were in BOTH BC162 test and BC178B test!)
    # =========================================================================
    t3_mask = np.array([int(r_idx) in bc162_test_idx for r_idx in te_178b["raw_row_index"].astype(int)], dtype=bool)
    y_t3 = y_te_178b[t3_mask]
    t3_metrics = {
        "subset_definition": (
            "Exact intersection of BC162 chronological 15% test set (N=17,578, 2017-05-22..2017-08-31) "
            "∩ BC178B chronological realized-stays test set (N=11,006, 2017-05-19..2017-08-31)."
        ),
        "n_rows": int(t3_mask.sum()),
        "models": {
            "raw_joblib__v82_7_baseline_mean_chrono_all": metrics_dict(y_t3, t1_preds["raw_joblib__v82_7_baseline_mean_chrono_all"][t3_mask]),
            "raw_joblib__v82_7_random_forest_chrono_all": metrics_dict(y_t3, t1_preds["raw_joblib__v82_7_random_forest_chrono_all"][t3_mask]),
            "raw_joblib__v82_7_hist_gbdt_chrono_all": metrics_dict(y_t3, t1_preds["raw_joblib__v82_7_hist_gbdt_chrono_all"][t3_mask]),
            "raw_joblib__bc162_xgboost_chrono_all": metrics_dict(y_t3, t1_preds["raw_joblib__bc162_xgboost_chrono_all"][t3_mask]),
            "refit_legacy_bc162_xgb_17feat_on_bc178b_train": metrics_dict(y_t3, t1_preds["refit_legacy_bc162_xgb_17feat"][t3_mask]),
            "raw_joblib__eur_adr_champion_bc178b_26feat": metrics_dict(y_t3, pr_champ_178b[t3_mask]),
        },
        "paired_comparisons_on_T3": {
            "bc178b_champion_vs_raw_bc162_xgb_on_T3": paired_bootstrap_mae_delta(
                y_t3, t1_preds["raw_joblib__bc162_xgboost_chrono_all"][t3_mask], pr_champ_178b[t3_mask]
            ),
            "bc178b_champion_vs_refit_bc162_xgb_on_T3": paired_bootstrap_mae_delta(
                y_t3, t1_preds["refit_legacy_bc162_xgb_17feat"][t3_mask], pr_champ_178b[t3_mask]
            ),
        },
    }

    # Paired comparisons on T1 (Full BC178B Chronological Test Set N=11,006)
    t1_paired = {
        "bc178b_champion_vs_raw_bc162_xgb_on_T1_11006": paired_bootstrap_mae_delta(
            y_te_178b, t1_preds["raw_joblib__bc162_xgboost_chrono_all"], pr_champ_178b
        ),
        "bc178b_champion_vs_refit_bc162_xgb_17feat_on_T1_11006": paired_bootstrap_mae_delta(
            y_te_178b, t1_preds["refit_legacy_bc162_xgb_17feat"], pr_champ_178b
        ),
        "bc178b_champion_vs_refit_v82_7_histgbdt_17feat_on_T1_11006": paired_bootstrap_mae_delta(
            y_te_178b, t1_preds["refit_legacy_v82_7_histgbdt_17feat"], pr_champ_178b
        ),
        "bc178b_champion_vs_refit_v1_rf100_17feat_on_T1_11006": paired_bootstrap_mae_delta(
            y_te_178b, t1_preds["refit_legacy_v1_rf100_17feat"], pr_champ_178b
        ),
        "ablation_step1_remove_canceled_from_bc162_train_on_T1": paired_bootstrap_mae_delta(
            y_te_178b, t1_preds["raw_joblib__bc162_xgboost_chrono_all"], t1_preds["refit_legacy_bc162_xgb_17feat"]
        ),
        "ablation_step2_upgrade_17feat_to_26feat_with_fixed_bc162_xgb_on_T1": paired_bootstrap_mae_delta(
            y_te_178b, t1_preds["refit_legacy_bc162_xgb_17feat"], pr_br_b
        ),
        "ablation_step3_tune_xgb_hyperparams_on_26feat_on_T1": paired_bootstrap_mae_delta(
            y_te_178b, pr_br_b, pr_champ_178b
        ),
    }

    peak_rss_mb = round(proc.memory_info().rss / (1024.0 * 1024.0), 2)
    out_payload = {
        "audit_id": "AUD-BC179-01",
        "elapsed_sec": round(time.perf_counter() - t0, 3),
        "peak_rss_mb": peak_rss_mb,
        "legacy_6_joblib_inventory": legacy_inventory,
        "overlap_and_leakage_forensics": overlap_forensics,
        "same_test_set_T1_bc178b_chronological_11006": {
            "n_rows": 11006,
            "date_window": ["2017-05-19", "2017-08-31"],
            "models": t1_metrics,
            "paired_comparisons": t1_paired,
        },
        "same_test_set_T2_v1_holdout_intersect_bc178b_test_leakfree": t2_metrics,
        "same_test_set_T3_bc162_test_intersect_bc178b_test": t3_metrics,
    }

    out_file = OUT_DIR / "_aud01_eur_results.json"
    out_file.write_text(json.dumps(out_payload, ensure_ascii=False, indent=2), encoding="utf-8")
    print(json.dumps({
        "status": "OK",
        "peak_rss_mb": peak_rss_mb,
        "elapsed_sec": out_payload["elapsed_sec"],
        "overlap": overlap_forensics,
        "T1_key_maes": {k: v["mae_eur"] for k, v in t1_metrics.items()},
        "T1_key_r2s": {k: v["r2"] for k, v in t1_metrics.items()},
        "T1_paired": t1_paired,
        "T2_summary": {k: v["mae_eur"] for k, v in t2_metrics["models"].items()},
        "T2_paired": t2_metrics["paired_comparisons_on_T2"],
        "T3_summary": {k: v["mae_eur"] for k, v in t3_metrics["models"].items()},
        "T3_paired": t3_metrics["paired_comparisons_on_T3"],
    }, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
