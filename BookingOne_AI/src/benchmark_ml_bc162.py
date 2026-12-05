"""
BC162 Scientific ML Price Benchmark — Fair Side-by-Side Comparison:
DummyRegressor vs RandomForestRegressor vs HistGradientBoostingRegressor vs XGBRegressor
on Kaggle Hotel Booking Demand (`data/hotel_bookings.csv`, Portugal 2015–2017, ADR in EUR).

STRICT SCIENTIFIC & OPERATIONAL GUARANTEES:
1. Original dataset (`data/hotel_bookings.csv`) and legacy models (`models/bookingone_price_model.joblib`,
   `models/v82_7/*`) are NEVER modified or overwritten.
2. Exact same chronological 70/15/15 split, exact same 17 pre-booking features, exact same
   preprocessing (`ColumnTransformer` fitted STRICTLY on `train` only), exact same target `adr` (EUR),
   fixed seed (`RANDOM_STATE = 827`), and zero post-outcome data leakage.
3. Explicitly labeled RESEARCH-ONLY (EUR, Portugal 2015–2017) — NEVER used for BookingOne VND
   production checkout pricing (`checkout_price_source = 'mysql_gia_phong'`).
4. Reports MAE, RMSE, R², train/inference time, overfitting gap (`train_r2 - test_r2`),
   95% bootstrap confidence intervals on Test, segmented error (City vs Resort), and leakage audit.
"""

from __future__ import annotations

import hashlib
import json
import os
import platform
import sys
import time
from pathlib import Path
from typing import Any, Dict, List, Tuple

import joblib
import matplotlib
matplotlib.use("Agg")
import matplotlib.pyplot as plt
import numpy as np
import pandas as pd
import sklearn
from sklearn.base import clone
from sklearn.compose import ColumnTransformer
from sklearn.dummy import DummyRegressor
from sklearn.ensemble import HistGradientBoostingRegressor, RandomForestRegressor
from sklearn.impute import SimpleImputer
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import OneHotEncoder

try:
    import xgboost as xgb
    from xgboost import XGBRegressor
    XGBOOST_AVAILABLE = True
    XGBOOST_VERSION = getattr(xgb, "__version__", "unknown")
except Exception:
    XGBOOST_AVAILABLE = False
    XGBOOST_VERSION = None

CURRENT_DIR = Path(__file__).resolve().parent
PROJECT_ROOT = CURRENT_DIR.parent
if str(PROJECT_ROOT) not in sys.path:
    sys.path.insert(0, str(PROJECT_ROOT))

from src.goi_y_theo_noi_dung import BUSINESS_TZ_NAME, get_business_now

RAW_CSV = PROJECT_ROOT / "data" / "hotel_bookings.csv"
OUT_JSON = PROJECT_ROOT / "outputs" / "bc162_ml_benchmark.json"
OUT_CSV = PROJECT_ROOT / "outputs" / "bc162_ml_benchmark.csv"
OUT_PLOT = PROJECT_ROOT / "outputs" / "plots" / "bc162_ml_benchmark_comparison.png"
MODEL_DIR_BC162 = PROJECT_ROOT / "models" / "v162"

RANDOM_STATE = 827
BENCHMARK_VERSION = "BC162.1"

# Exact same 17 pre-booking features as pipeline_827_audit_train.py
FEATURES: List[str] = [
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

# Post-outcome or operational-leakage columns strictly excluded from FEATURES
LEAKAGE_EXCLUDED: List[str] = [
    "reservation_status",
    "reservation_status_date",
    "is_canceled",
    "assigned_room_type",
    "booking_changes",
    "days_in_waiting_list",
]


def _sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as f:
        for chunk in iter(lambda: f.read(1024 * 1024), b""):
            h.update(chunk)
    return h.hexdigest()


def _evaluate_split(
    pipe: Pipeline,
    X: pd.DataFrame,
    y: pd.Series,
    inference_sample: int = 2000,
) -> Tuple[Dict[str, float], np.ndarray]:
    t0 = time.perf_counter()
    pred = np.asarray(pipe.predict(X), dtype=np.float64)
    infer_total_sec = time.perf_counter() - t0

    n_sample = min(inference_sample, len(X))
    t1 = time.perf_counter()
    _ = pipe.predict(X.iloc[:n_sample])
    infer_ms_per_row = (time.perf_counter() - t1) * 1000.0 / max(1, n_sample)

    y_arr = np.asarray(y, dtype=np.float64)
    mae = float(mean_absolute_error(y_arr, pred))
    rmse = float(mean_squared_error(y_arr, pred) ** 0.5)
    r2 = float(r2_score(y_arr, pred))
    mape_pct = float(np.mean(np.abs((y_arr - pred) / np.maximum(y_arr, 1e-6))) * 100.0)
    median_ae = float(np.median(np.abs(y_arr - pred)))

    return {
        "mae_eur": round(mae, 4),
        "rmse_eur": round(rmse, 4),
        "r2": round(r2, 4),
        "median_ae_eur": round(median_ae, 4),
        "mape_percent": round(mape_pct, 2),
        "inference_seconds_total": round(infer_total_sec, 4),
        "inference_ms_per_row": round(infer_ms_per_row, 6),
    }, pred


def _bootstrap_ci_test(
    y_true: np.ndarray,
    y_pred: np.ndarray,
    n_boot: int = 200,
    seed: int = RANDOM_STATE,
) -> Dict[str, List[float]]:
    rng = np.random.default_rng(seed)
    n = len(y_true)
    maes = np.empty(n_boot, dtype=np.float64)
    rmses = np.empty(n_boot, dtype=np.float64)
    r2s = np.empty(n_boot, dtype=np.float64)
    for b in range(n_boot):
        idx = rng.integers(0, n, size=n)
        yt = y_true[idx]
        yp = y_pred[idx]
        diff = yt - yp
        maes[b] = float(np.mean(np.abs(diff)))
        rmses[b] = float(np.sqrt(np.mean(diff * diff)))
        ss_res = float(np.sum(diff * diff))
        ss_tot = float(np.sum((yt - np.mean(yt)) ** 2))
        r2s[b] = 1.0 - (ss_res / ss_tot) if ss_tot > 0 else 0.0
    return {
        "mae_eur_ci95": [round(float(np.percentile(maes, 2.5)), 4), round(float(np.percentile(maes, 97.5)), 4)],
        "rmse_eur_ci95": [round(float(np.percentile(rmses, 2.5)), 4), round(float(np.percentile(rmses, 97.5)), 4)],
        "r2_ci95": [round(float(np.percentile(r2s, 2.5)), 4), round(float(np.percentile(r2s, 97.5)), 4)],
    }


def _segmented_test_metrics(
    test_df: pd.DataFrame,
    y_true: np.ndarray,
    y_pred: np.ndarray,
) -> Dict[str, Dict[str, Any]]:
    segments: Dict[str, Dict[str, Any]] = {}
    for hotel_type in sorted(test_df["hotel"].dropna().unique().tolist()):
        mask = (test_df["hotel"].values == hotel_type)
        if int(mask.sum()) == 0:
            continue
        yt = y_true[mask]
        yp = y_pred[mask]
        segments[str(hotel_type)] = {
            "rows": int(mask.sum()),
            "mae_eur": round(float(mean_absolute_error(yt, yp)), 4),
            "rmse_eur": round(float(mean_squared_error(yt, yp) ** 0.5), 4),
            "r2": round(float(r2_score(yt, yp)), 4),
        }
    return segments


def _plot_benchmark(results: Dict[str, Dict[str, Any]], out_path: Path) -> None:
    out_path.parent.mkdir(parents=True, exist_ok=True)
    order = [k for k in ("dummy_mean", "random_forest", "hist_gradient_boosting", "xgboost") if k in results]
    labels = {
        "dummy_mean": "Dummy\n(Mean)",
        "random_forest": "Random Forest\n(80 trees)",
        "hist_gradient_boosting": "HistGradient\nBoosting",
        "xgboost": "XGBoost\n(hist, 180)",
    }
    colors = ["#94a3b8", "#3b82f6", "#10b981", "#f59e0b"][: len(order)]

    x = np.arange(len(order))
    fig, axes = plt.subplots(1, 4, figsize=(16, 4.4))

    specs = [
        ("Test MAE (EUR, lower better)", [results[m]["test"]["mae_eur"] for m in order], "{:.2f}"),
        ("Test RMSE (EUR, lower better)", [results[m]["test"]["rmse_eur"] for m in order], "{:.2f}"),
        ("Test R² (higher better)", [results[m]["test"]["r2"] for m in order], "{:.3f}"),
        ("Train Time (seconds)", [results[m]["train_seconds"] for m in order], "{:.2f}s"),
    ]

    for ax, (title, vals, fmt) in zip(axes, specs):
        bars = ax.bar(x, vals, color=colors, width=0.6)
        ax.set_title(title, fontsize=10.5, fontweight="bold")
        ax.set_xticks(x)
        ax.set_xticklabels([labels[m] for m in order], fontsize=8.5)
        ax.grid(axis="y", linestyle="--", alpha=0.4)
        for b, v in zip(bars, vals):
            y_pos = v if v >= 0 else 0
            ax.annotate(
                fmt.format(v),
                xy=(b.get_x() + b.get_width() / 2.0, y_pos),
                xytext=(0, 3),
                textcoords="offset points",
                ha="center",
                va="bottom",
                fontsize=8.5,
                fontweight="bold",
            )

    fig.suptitle(
        "BC162 Fair ML Benchmark on Kaggle Hotel Bookings (EUR, Portugal 2015–2017, Chronological 70/15/15, Seed=827)",
        fontsize=11.5,
        fontweight="bold",
    )
    fig.tight_layout(rect=[0, 0, 1, 0.94])
    fig.savefig(out_path, dpi=160)
    plt.close(fig)


def run_benchmark(save_outputs: bool = True) -> Dict[str, Any]:
    if not RAW_CSV.is_file():
        raise FileNotFoundError(f"Missing original Kaggle dataset: {RAW_CSV}")

    df = pd.read_csv(RAW_CSV)
    raw_rows, raw_cols = df.shape
    raw_sha256 = _sha256_file(RAW_CSV)

    # Exact same deterministic cleaning rules as pipeline_827_audit_train.py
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
    X_all, y_all = clean[FEATURES], clean["adr"]

    splits: Dict[str, Tuple[pd.DataFrame, pd.Series]] = {
        "train": (X_all.iloc[:i1], y_all.iloc[:i1]),
        "validation": (X_all.iloc[i1:i2], y_all.iloc[i1:i2]),
        "test": (X_all.iloc[i2:], y_all.iloc[i2:]),
    }

    split_dates = {
        "train": [str(clean.iloc[0]["arrival_date"].date()), str(clean.iloc[i1 - 1]["arrival_date"].date())],
        "validation": [str(clean.iloc[i1]["arrival_date"].date()), str(clean.iloc[i2 - 1]["arrival_date"].date())],
        "test": [str(clean.iloc[i2]["arrival_date"].date()), str(clean.iloc[n - 1]["arrival_date"].date())],
    }

    # Explicit data leakage & temporal ordering audit
    leakage_overlap = sorted(set(FEATURES) & set(LEAKAGE_EXCLUDED))
    chronological_order_ok = (
        clean.iloc[i1 - 1]["arrival_date"] <= clean.iloc[i1]["arrival_date"]
        and clean.iloc[i2 - 1]["arrival_date"] <= clean.iloc[i2]["arrival_date"]
    )
    boundary_date_shared_train_val = str(clean.iloc[i1 - 1]["arrival_date"].date()) == str(clean.iloc[i1]["arrival_date"].date())
    boundary_date_shared_val_test = str(clean.iloc[i2 - 1]["arrival_date"].date()) == str(clean.iloc[i2]["arrival_date"].date())

    numeric_cols = X_all.select_dtypes(include=np.number).columns.tolist()
    categorical_cols = [c for c in FEATURES if c not in numeric_cols]

    base_preprocessor = ColumnTransformer([
        ("num", Pipeline([("impute", SimpleImputer(strategy="median"))]), numeric_cols),
        (
            "cat",
            Pipeline([
                ("impute", SimpleImputer(strategy="most_frequent")),
                ("onehot", OneHotEncoder(handle_unknown="ignore", sparse_output=False)),
            ]),
            categorical_cols,
        ),
    ])

    model_specs: List[Tuple[str, Any, Dict[str, Any]]] = [
        (
            "dummy_mean",
            DummyRegressor(strategy="mean"),
            {"strategy": "mean"},
        ),
        (
            "random_forest",
            RandomForestRegressor(
                n_estimators=80,
                max_depth=20,
                min_samples_split=5,
                min_samples_leaf=2,
                random_state=RANDOM_STATE,
                n_jobs=-1,
            ),
            {
                "n_estimators": 80,
                "max_depth": 20,
                "min_samples_split": 5,
                "min_samples_leaf": 2,
                "random_state": RANDOM_STATE,
            },
        ),
        (
            "hist_gradient_boosting",
            HistGradientBoostingRegressor(
                max_iter=180,
                learning_rate=0.07,
                max_leaf_nodes=31,
                l2_regularization=0.2,
                random_state=RANDOM_STATE,
            ),
            {
                "max_iter": 180,
                "learning_rate": 0.07,
                "max_leaf_nodes": 31,
                "l2_regularization": 0.2,
                "random_state": RANDOM_STATE,
            },
        ),
    ]

    if XGBOOST_AVAILABLE:
        model_specs.append((
            "xgboost",
            XGBRegressor(
                n_estimators=180,
                learning_rate=0.07,
                max_depth=6,
                subsample=0.85,
                colsample_bytree=0.85,
                reg_lambda=1.0,
                tree_method="hist",
                objective="reg:squarederror",
                random_state=RANDOM_STATE,
                n_jobs=-1,
            ),
            {
                "n_estimators": 180,
                "learning_rate": 0.07,
                "max_depth": 6,
                "subsample": 0.85,
                "colsample_bytree": 0.85,
                "reg_lambda": 1.0,
                "tree_method": "hist",
                "objective": "reg:squarederror",
                "random_state": RANDOM_STATE,
            },
        ))

    results: Dict[str, Dict[str, Any]] = {}
    test_df = clean.iloc[i2:]
    y_test_arr = np.asarray(splits["test"][1], dtype=np.float64)

    MODEL_DIR_BC162.mkdir(parents=True, exist_ok=True)
    saved_models: Dict[str, str] = {}

    for name, regressor, hyperparams in model_specs:
        pipe = Pipeline([
            ("preprocessor", clone(base_preprocessor)),
            ("regressor", regressor),
        ])
        t_fit0 = time.perf_counter()
        pipe.fit(*splits["train"])
        train_sec = round(time.perf_counter() - t_fit0, 4)

        model_entry: Dict[str, Any] = {
            "hyperparameters": hyperparams,
            "train_seconds": train_sec,
        }
        test_pred = None
        for split_name, (sx, sy) in splits.items():
            metrics_dict, pred = _evaluate_split(pipe, sx, sy)
            model_entry[split_name] = metrics_dict
            if split_name == "test":
                test_pred = pred

        assert test_pred is not None
        model_entry["train_test_r2_gap"] = round(model_entry["train"]["r2"] - model_entry["test"]["r2"], 4)
        model_entry["val_test_mae_shift_eur"] = round(model_entry["test"]["mae_eur"] - model_entry["validation"]["mae_eur"], 4)
        model_entry["test_bootstrap_ci95"] = _bootstrap_ci_test(y_test_arr, test_pred, n_boot=200, seed=RANDOM_STATE)
        model_entry["test_by_hotel_type"] = _segmented_test_metrics(test_df, y_test_arr, test_pred)

        # Save only new BC162 XGBoost artifact separately; never overwrite legacy or v82.7 models
        if save_outputs and name == "xgboost":
            model_path = MODEL_DIR_BC162 / "adr_xgboost_bc162.joblib"
            joblib.dump(pipe, model_path)
            saved_models[name] = str(model_path)

        results[name] = model_entry

    # Determine honest winner by Test MAE and Validation MAE (strictly among evaluated models)
    ranked_by_test_mae = sorted(results.keys(), key=lambda m: results[m]["test"]["mae_eur"])
    ranked_by_val_mae = sorted(results.keys(), key=lambda m: results[m]["validation"]["mae_eur"])
    ranked_by_test_rmse = sorted(results.keys(), key=lambda m: results[m]["test"]["rmse_eur"])
    ranked_by_test_r2 = sorted(results.keys(), key=lambda m: -results[m]["test"]["r2"])

    payload: Dict[str, Any] = {
        "benchmark_version": BENCHMARK_VERSION,
        "generated_at": get_business_now().isoformat(timespec="seconds"),
        "timezone": BUSINESS_TZ_NAME,
        "scientific_scope": {
            "dataset": "Kaggle Hotel Booking Demand (Portugal, 2015-2017)",
            "raw_path": str(RAW_CSV),
            "raw_sha256": raw_sha256,
            "raw_rows": raw_rows,
            "raw_columns": raw_cols,
            "clean_rows": n,
            "target": "adr",
            "currency": "EUR",
            "usable_for_vnd_checkout": False,
            "checkout_price_source": "mysql_gia_phong",
            "policy_note": (
                "All EUR ADR regression models are strictly academic/research benchmarks on Portugal 2015-2017 data "
                "and are NEVER used to quote or override BookingOne VND selling prices."
            ),
        },
        "protocol": {
            "split": "chronological_70_15_15",
            "split_rows": {k: int(len(v[0])) for k, v in splits.items()},
            "split_dates": split_dates,
            "random_state": RANDOM_STATE,
            "features": FEATURES,
            "numeric_features": numeric_cols,
            "categorical_features": categorical_cols,
            "preprocessing": "ColumnTransformer(median numeric + most_frequent/OneHotEncoder categorical) fit strictly on train split only",
        },
        "leakage_audit": {
            "excluded_post_outcome_columns": LEAKAGE_EXCLUDED,
            "leakage_feature_overlap_count": len(leakage_overlap),
            "chronological_order_verified": bool(chronological_order_ok),
            "boundary_date_shared_train_val": bool(boundary_date_shared_train_val),
            "boundary_date_shared_val_test": bool(boundary_date_shared_val_test),
            "exact_duplicate_rows_in_raw": int(df.duplicated(keep=False).sum()),
            "duplicate_policy": "Retained because dataset has no booking_id; documented honestly as known Kaggle dataset caveat.",
            "preprocessor_fitted_on_train_only": True,
        },
        "environment": {
            "python": sys.version,
            "platform": platform.platform(),
            "pandas": pd.__version__,
            "numpy": np.__version__,
            "scikit_learn": sklearn.__version__,
            "xgboost_available": XGBOOST_AVAILABLE,
            "xgboost_version": XGBOOST_VERSION,
        },
        "models": results,
        "summary_ranking": {
            "by_validation_mae_asc": ranked_by_val_mae,
            "by_test_mae_asc": ranked_by_test_mae,
            "by_test_rmse_asc": ranked_by_test_rmse,
            "by_test_r2_desc": ranked_by_test_r2,
            "best_test_mae_model": ranked_by_test_mae[0],
            "best_test_r2_model": ranked_by_test_r2[0],
        },
        "saved_artifacts": {
            "json": str(OUT_JSON) if save_outputs else None,
            "csv": str(OUT_CSV) if save_outputs else None,
            "plot": str(OUT_PLOT) if save_outputs else None,
            "models_bc162": saved_models,
        },
    }

    if save_outputs:
        OUT_JSON.parent.mkdir(parents=True, exist_ok=True)
        OUT_JSON.write_text(json.dumps(payload, ensure_ascii=False, indent=2), encoding="utf-8")

        rows = []
        for m_name in results:
            m = results[m_name]
            rows.append({
                "model": m_name,
                "train_seconds": m["train_seconds"],
                "val_mae_eur": m["validation"]["mae_eur"],
                "val_rmse_eur": m["validation"]["rmse_eur"],
                "val_r2": m["validation"]["r2"],
                "test_mae_eur": m["test"]["mae_eur"],
                "test_rmse_eur": m["test"]["rmse_eur"],
                "test_r2": m["test"]["r2"],
                "test_median_ae_eur": m["test"]["median_ae_eur"],
                "test_mape_percent": m["test"]["mape_percent"],
                "test_infer_ms_per_row": m["test"]["inference_ms_per_row"],
                "train_test_r2_gap": m["train_test_r2_gap"],
                "test_mae_ci95_low": m["test_bootstrap_ci95"]["mae_eur_ci95"][0],
                "test_mae_ci95_high": m["test_bootstrap_ci95"]["mae_eur_ci95"][1],
            })
        pd.DataFrame(rows).to_csv(OUT_CSV, index=False, encoding="utf-8-sig")
        _plot_benchmark(results, OUT_PLOT)

    return payload


def main() -> int:
    payload = run_benchmark(save_outputs=True)
    compact = {
        "xgboost_version": payload["environment"]["xgboost_version"],
        "clean_rows": payload["scientific_scope"]["clean_rows"],
        "split_rows": payload["protocol"]["split_rows"],
        "summary_ranking": payload["summary_ranking"],
        "models_test": {
            k: {
                "train_s": v["train_seconds"],
                "val_mae": v["validation"]["mae_eur"],
                "val_r2": v["validation"]["r2"],
                "test_mae": v["test"]["mae_eur"],
                "test_rmse": v["test"]["rmse_eur"],
                "test_r2": v["test"]["r2"],
                "infer_ms_row": v["test"]["inference_ms_per_row"],
                "r2_gap": v["train_test_r2_gap"],
            }
            for k, v in payload["models"].items()
        },
    }
    print(json.dumps(compact, ensure_ascii=False, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
