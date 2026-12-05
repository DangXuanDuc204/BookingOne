"""BookingOne 82.7 - reproducible audit, cleaning, EDA and ADR training.

The Hotel Booking Demand dataset has no transaction identifier. Exact duplicate
rows are therefore reported but retained; silently dropping them can merge
distinct bookings. ADR is EUR (Portugal, 2015-2017) and this model must never be
used as a VND selling-price or availability source.
"""
from __future__ import annotations

import hashlib
import json
import platform
import sys
import time
from pathlib import Path

import joblib
import matplotlib.pyplot as plt
import numpy as np
import pandas as pd
import sklearn
from sklearn.compose import ColumnTransformer
from sklearn.dummy import DummyRegressor
from sklearn.ensemble import HistGradientBoostingRegressor, RandomForestRegressor
from sklearn.impute import SimpleImputer
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import OneHotEncoder

ROOT = Path(__file__).resolve().parents[1]
RAW = ROOT / "data" / "hotel_bookings.csv"
OUT = ROOT / "outputs" / "report_82_7"
MODEL_DIR = ROOT / "models" / "v82_7"
VERSION = "82.7.0"
RANDOM_STATE = 827

FEATURES = [
    "hotel", "lead_time", "arrival_date_year", "arrival_date_month",
    "arrival_date_day_of_month", "stays_in_weekend_nights",
    "stays_in_week_nights", "adults", "children", "babies", "meal",
    "market_segment", "distribution_channel", "is_repeated_guest",
    "customer_type", "required_car_parking_spaces", "total_of_special_requests",
]
LEAKAGE_EXCLUDED = [
    "reservation_status", "reservation_status_date", "is_canceled",
    "assigned_room_type", "booking_changes", "days_in_waiting_list",
]


def sha256(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as f:
        for block in iter(lambda: f.read(1024 * 1024), b""):
            h.update(block)
    return h.hexdigest()


def metric(model, X, y, inference_sample=2000):
    start = time.perf_counter()
    pred = model.predict(X)
    inference = time.perf_counter() - start
    n = min(inference_sample, len(X))
    start = time.perf_counter()
    model.predict(X.iloc[:n])
    sample_ms = (time.perf_counter() - start) * 1000 / max(n, 1)
    return {
        "mae_eur": float(mean_absolute_error(y, pred)),
        "rmse_eur": float(mean_squared_error(y, pred) ** 0.5),
        "r2": float(r2_score(y, pred)),
        "inference_seconds_total": inference,
        "inference_ms_per_row": sample_ms,
    }, pred


def main():
    OUT.mkdir(parents=True, exist_ok=True)
    MODEL_DIR.mkdir(parents=True, exist_ok=True)
    df = pd.read_csv(RAW)
    raw_rows, raw_cols = df.shape
    missing = df.isna().sum().sort_values(ascending=False)
    exact_duplicates = int(df.duplicated(keep=False).sum())
    duplicate_rows_after_first = int(df.duplicated().sum())

    audit = {
        "version": VERSION, "raw_path": str(RAW), "raw_sha256": sha256(RAW),
        "raw_bytes": RAW.stat().st_size, "raw_rows": raw_rows, "raw_columns": raw_cols,
        "columns": list(df.columns), "dtypes": {c: str(t) for c, t in df.dtypes.items()},
        "missing_counts": {k: int(v) for k, v in missing.items() if v},
        "exact_duplicate_rows_including_all_copies": exact_duplicates,
        "rows_removed_by_legacy_drop_duplicates": duplicate_rows_after_first,
        "duplicate_policy": "retain_and_group_split_risk_documented_no_transaction_id",
        "currency_verified": "EUR",
        "source_scope": "Portugal hotel bookings, 2015-2017",
        "leakage_columns_excluded": LEAKAGE_EXCLUDED,
        "rules": [],
    }

    clean = df.copy()
    clean["children"] = clean["children"].fillna(0)
    clean["country"] = clean["country"].fillna("Unknown")
    before = len(clean)
    valid = (
        clean["adr"].notna() & (clean["adr"] > 0) & (clean["adr"] < 1000)
        & (clean["adults"] >= 1) & (clean["children"] >= 0) & (clean["babies"] >= 0)
        & ((clean["stays_in_week_nights"] + clean["stays_in_weekend_nights"]) >= 1)
    )
    reasons = {
        "adr_non_positive": int((clean["adr"] <= 0).sum()),
        "adr_ge_1000": int((clean["adr"] >= 1000).sum()),
        "no_adult": int((clean["adults"] < 1).sum()),
        "negative_child_or_baby": int(((clean["children"] < 0) | (clean["babies"] < 0)).sum()),
        "zero_nights": int(((clean["stays_in_week_nights"] + clean["stays_in_weekend_nights"]) < 1).sum()),
    }
    clean = clean.loc[valid].copy()
    clean["arrival_date"] = pd.to_datetime(
        clean["arrival_date_year"].astype(str) + "-" + clean["arrival_date_month"] + "-" + clean["arrival_date_day_of_month"].astype(str),
        errors="coerce",
    )
    invalid_dates = int(clean["arrival_date"].isna().sum())
    clean = clean.dropna(subset=["arrival_date"]).sort_values("arrival_date", kind="stable")
    audit["rules"] = [
        "retain exact duplicates because no booking ID exists",
        "fill children with 0 and country with Unknown",
        "ADR must be >0 and <1000 EUR for ADR regression",
        "at least one adult and one stay night; nonnegative children/babies",
        "exclude post-outcome/leakage fields from model features",
    ]
    audit.update({"removed_reason_counts_nonexclusive": reasons, "invalid_arrival_dates": invalid_dates,
                  "clean_rows": len(clean), "removed_rows_total": before - len(clean)})

    clean_path = OUT / "hotel_bookings_clean_v82_7.csv"
    clean.to_csv(clean_path, index=False)
    audit["clean_sha256"] = sha256(clean_path)
    (OUT / "data_quality_report_v82_7.json").write_text(json.dumps(audit, ensure_ascii=False, indent=2), encoding="utf-8")

    # EDA, generated only from the real local dataset.
    plt.style.use("seaborn-v0_8-whitegrid")
    fig, axes = plt.subplots(2, 3, figsize=(15, 8))
    clean["adr"].clip(upper=400).plot.hist(bins=50, ax=axes[0, 0], color="#0194f3", title="ADR distribution (EUR, clipped at 400)")
    (clean["stays_in_week_nights"] + clean["stays_in_weekend_nights"]).clip(upper=21).plot.hist(bins=21, ax=axes[0, 1], color="#16a34a", title="Stay nights")
    (clean["adults"] + clean["children"] + clean["babies"]).clip(upper=10).plot.hist(bins=10, ax=axes[0, 2], color="#f59e0b", title="Guests")
    clean["hotel"].value_counts().plot.bar(ax=axes[1, 0], color="#7c3aed", title="Hotel type")
    clean.groupby(clean["arrival_date"].dt.month)["adr"].median().plot(ax=axes[1, 1], marker="o", color="#dc2626", title="Median ADR by arrival month")
    (missing / raw_rows * 100).head(8).sort_values().plot.barh(ax=axes[1, 2], color="#64748b", title="Top missing rates (%)")
    fig.tight_layout(); fig.savefig(OUT / "eda_overview_v82_7.png", dpi=180); plt.close(fig)

    X, y = clean[FEATURES], clean["adr"]
    n = len(clean); i1, i2 = int(n * .70), int(n * .85)
    sets = {"train": (X.iloc[:i1], y.iloc[:i1]), "validation": (X.iloc[i1:i2], y.iloc[i1:i2]), "test": (X.iloc[i2:], y.iloc[i2:])}
    numeric = X.select_dtypes(include=np.number).columns.tolist()
    categorical = [c for c in FEATURES if c not in numeric]
    prep = ColumnTransformer([
        ("num", Pipeline([("impute", SimpleImputer(strategy="median"))]), numeric),
        ("cat", Pipeline([("impute", SimpleImputer(strategy="most_frequent")), ("onehot", OneHotEncoder(handle_unknown="ignore", sparse_output=False))]), categorical),
    ])
    models = {
        "baseline_mean": DummyRegressor(strategy="mean"),
        "random_forest": RandomForestRegressor(n_estimators=80, max_depth=20, min_samples_split=5, min_samples_leaf=2, random_state=RANDOM_STATE, n_jobs=-1),
        "hist_gradient_boosting": HistGradientBoostingRegressor(max_iter=180, learning_rate=.07, max_leaf_nodes=31, l2_regularization=.2, random_state=RANDOM_STATE),
    }
    results, predictions = {}, {}
    for name, reg in models.items():
        pipe = Pipeline([("preprocessor", prep), ("regressor", reg)])
        start = time.perf_counter(); pipe.fit(*sets["train"]); train_sec = time.perf_counter() - start
        results[name] = {"train_seconds": train_sec}
        for split, (sx, sy) in sets.items():
            results[name][split], pred = metric(pipe, sx, sy)
            if split == "test": predictions[name] = pred
        results[name]["train_test_r2_gap"] = results[name]["train"]["r2"] - results[name]["test"]["r2"]
        joblib.dump(pipe, MODEL_DIR / f"adr_{name}_v82_7.joblib")

    metrics = {
        "version": VERSION, "random_state": RANDOM_STATE, "split": "chronological_70_15_15",
        "split_rows": {k: len(v[0]) for k, v in sets.items()}, "split_dates": {
            k: [str(clean.iloc[a]["arrival_date"].date()), str(clean.iloc[b]["arrival_date"].date())]
            for k, (a, b) in {"train": (0, i1-1), "validation": (i1, i2-1), "test": (i2, n-1)}.items()
        }, "features": FEATURES, "currency": "EUR", "web_usage": "research_only_not_VND_checkout",
        "environment": {"python": sys.version, "platform": platform.platform(), "pandas": pd.__version__, "numpy": np.__version__, "scikit_learn": sklearn.__version__},
        "models": results,
    }
    (OUT / "training_metrics_v82_7.json").write_text(json.dumps(metrics, ensure_ascii=False, indent=2), encoding="utf-8")
    rows = []
    for name, values in results.items():
        rows.append({"model": name, **values["test"], "train_seconds": values["train_seconds"], "r2_gap": values["train_test_r2_gap"]})
    pd.DataFrame(rows).to_csv(OUT / "model_comparison_v82_7.csv", index=False)
    comp = pd.DataFrame(rows).set_index("model")
    fig, axes = plt.subplots(1, 3, figsize=(14, 4)); comp["mae_eur"].plot.bar(ax=axes[0], color="#0194f3", title="Test MAE (EUR)"); comp["rmse_eur"].plot.bar(ax=axes[1], color="#7c3aed", title="Test RMSE (EUR)"); comp["r2"].plot.bar(ax=axes[2], color="#16a34a", title="Test R²"); fig.tight_layout(); fig.savefig(OUT / "model_comparison_v82_7.png", dpi=180); plt.close(fig)
    print(json.dumps({"clean_rows": len(clean), "split_rows": metrics["split_rows"], "test": {k: v["test"] for k, v in results.items()}}, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
