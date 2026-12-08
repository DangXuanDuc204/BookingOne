import os
import re
import sys
import gc
import json
import math
import hashlib
from pathlib import Path
from datetime import datetime, timezone, timedelta

sys.dont_write_bytecode = True
os.environ["OMP_NUM_THREADS"] = "2"
os.environ["OPENBLAS_NUM_THREADS"] = "2"
os.environ["MKL_NUM_THREADS"] = "2"
os.environ["NUMEXPR_NUM_THREADS"] = "2"

OUT_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc180\02_wp1_wp8_thesis_price_geo")
AI_ROOT = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI")
WEB_ROOT = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san")
BO_ROOT = Path(r"D:\Do_An_Tot_Nghiep\BookingOne")

import numpy as np
import pandas as pd
import joblib
import pymysql
from sklearn.compose import ColumnTransformer
from sklearn.impute import SimpleImputer
from sklearn.preprocessing import OneHotEncoder, StandardScaler
from sklearn.pipeline import Pipeline
from sklearn.ensemble import RandomForestRegressor
from sklearn.metrics import mean_absolute_error, mean_squared_error, median_absolute_error, r2_score

VN_TZ = timezone(timedelta(hours=7))

def haversine_km(lat1, lon1, lat2, lon2):
    R = 6371.0
    p1, p2 = math.radians(lat1), math.radians(lat2)
    dp = math.radians(lat2 - lat1)
    dl = math.radians(lon2 - lon1)
    a = math.sin(dp / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(dl / 2) ** 2
    return 2 * R * math.atan2(math.sqrt(a), math.sqrt(1 - a))

# ==============================================================================
# PART 1: THESIS VERBATIM AUDIT (4_DangXuanDuc.docx, .pdf, 01_Chuc_Nang_He_Thong.docx)
# ==============================================================================
with open(OUT_DIR / "_tmp_thesis_dump.json", "r", encoding="utf-8") as f:
    thesis_dump = json.load(f)

# Extract exact sections 3, 4.1, 4.2, 5.1, 5.2, 6 from 4_DangXuanDuc.docx
docx_paras = thesis_dump["4_DangXuanDuc.docx"]["paragraphs"]
pdf_pages = thesis_dump["4_DangXuanDuc.pdf"]["pages"]
cn_paras = thesis_dump["01_Chuc_Nang_He_Thong.docx"]["paragraphs"]

# Map paragraphs to sections
section_map = {}
cur_sec = "header"
for p in docx_paras:
    t = p["text"]
    m = re.match(r"^(1|2|3|4|4\.1|4\.2|5|5\.1|5\.2|6)\.\s+", t)
    if m and (p["style"].startswith("Heading") or len(t) < 80):
        cur_sec = m.group(1)
    section_map.setdefault(cur_sec, []).append(p)

# Also find PDF page for each paragraph in 4_DangXuanDuc.docx
def find_pdf_pages(text_snippet):
    norm_snip = re.sub(r"\s+", " ", text_snippet).strip()[:55]
    found = []
    for pg in pdf_pages:
        norm_pg = re.sub(r"\s+", " ", pg["text"])
        if norm_snip and norm_snip in norm_pg:
            found.append(pg["page"])
    return found

# Extract AI/Map/Price/Distance/Service paragraphs from 01_Chuc_Nang_He_Thong.docx
cn_keywords = re.compile(
    r"(ai|gợi ý|tư vấn|dự đoán|giá|bản đồ|google maps|khoảng cách|haversine|random forest|xgboost|cosine|content-based|dịch vụ|bữa sáng|ăn sáng|đậu xe|đỗ xe|api|flask|python|localhost|hotel booking)",
    re.IGNORECASE,
)
cn_matches = []
cur_cn_heading = ""
for p in cn_paras:
    t = p["text"]
    if re.match(r"^([IVX]+\.|[0-9]+\.|[0-9]+\.[0-9]+|PHẦN|CHƯƠNG|NHÓM)", t) and len(t) < 120:
        cur_cn_heading = t
    if cn_keywords.search(t):
        cn_matches.append({"idx": p["idx"], "heading": cur_cn_heading, "text": t})

print(f"[PART 1] 4_DangXuanDuc sections: {list(section_map.keys())}")
print(f"[PART 1] 01_Chuc_Nang_He_Thong keyword matches: {len(cn_matches)}")

# ==============================================================================
# PART 2: WP1 — ML PRICE PREDICTION + SPLIT CONFORMAL + FEATURE DEFAULTS + VND SCAN
# ==============================================================================
print("\n[PART 2] Loading Portugal dataset & eur_adr_champion_bc178b.joblib...")
raw_hb_path = AI_ROOT / "data" / "hotel_bookings.csv"
clean_pt_path = AI_ROOT / "data" / "processed" / "bc178b" / "portugal_bookings_clean_bc178b.csv"
champ_path = AI_ROOT / "models" / "bc178b" / "price" / "eur_adr_champion_bc178b.joblib"

sys.path.insert(0, str(AI_ROOT))
from src.bc178b.train_price_models_bc178b import prepare_eur_features

raw_hb = pd.read_csv(raw_hb_path, usecols=["hotel", "is_canceled", "adr", "arrival_date_year", "arrival_date_month"])
df = pd.read_csv(clean_pt_path)
X_all_prepared, EUR_NUMERIC_FEATURES, EUR_CATEGORICAL_FEATURES = prepare_eur_features(df)
ALL_26_FEATURES = EUR_NUMERIC_FEATURES + EUR_CATEGORICAL_FEATURES
print("Raw hotel_bookings.csv rows:", len(raw_hb), "| Clean portugal_bookings_clean_bc178b.csv rows:", len(df))
print("Split counts:", df["split"].value_counts().to_dict())

tr_mask = (df["split"] == "train").to_numpy()
va_mask = (df["split"] == "val").to_numpy()
te_mask = (df["split"] == "test").to_numpy()

train_df = df.loc[tr_mask].copy()
val_df = df.loc[va_mask].copy()
test_df = df.loc[te_mask].copy()
test_df["arrival_month_cat"] = X_all_prepared.loc[te_mask, "arrival_month_cat"].to_numpy()

X_train = X_all_prepared.loc[tr_mask]
y_train = train_df["adr"].astype(np.float32).to_numpy()
X_val = X_all_prepared.loc[va_mask]
y_val = val_df["adr"].astype(np.float32).to_numpy()
X_test = X_all_prepared.loc[te_mask]
y_test = test_df["adr"].astype(np.float32).to_numpy()

# Inspect eur_adr_champion_bc178b.joblib
champ_obj = joblib.load(champ_path)
print("Champion type:", type(champ_obj))
if isinstance(champ_obj, dict):
    print("Champion dict keys:", list(champ_obj.keys()))
    xgb_pipe = champ_obj.get("pipeline") or champ_obj.get("model")
else:
    xgb_pipe = champ_obj
print("XGB pipeline steps:", getattr(xgb_pipe, "steps", None))

xgb_val_pred = np.asarray(xgb_pipe.predict(X_val), dtype=np.float64)
xgb_test_pred = np.asarray(xgb_pipe.predict(X_test), dtype=np.float64)

# Fit exact BC178B Chronological Random Forest in memory (read-only, zero model writes)
preproc = ColumnTransformer(
    transformers=[
        ("num", Pipeline([
            ("imputer", SimpleImputer(strategy="median")),
            ("scaler", StandardScaler()),
        ]), EUR_NUMERIC_FEATURES),
        ("cat", Pipeline([
            ("imputer", SimpleImputer(strategy="most_frequent")),
            ("ohe", OneHotEncoder(handle_unknown="ignore", min_frequency=25, sparse_output=False, dtype=np.float32)),
        ]), EUR_CATEGORICAL_FEATURES),
    ],
    remainder="drop",
    sparse_threshold=0.0,
)
rf_pipe = Pipeline([
    ("preprocessor", preproc),
    ("regressor", RandomForestRegressor(
        n_estimators=100, max_depth=16, min_samples_leaf=3, random_state=178, n_jobs=2
    )),
])
print("Fitting BC178B Chronological RF in-memory (read-only)...")
rf_pipe.fit(X_train, y_train)
rf_val_pred = np.asarray(rf_pipe.predict(X_val), dtype=np.float64)
rf_test_pred = np.asarray(rf_pipe.predict(X_test), dtype=np.float64)

def reg_metrics(y_true, y_pred):
    mae = float(mean_absolute_error(y_true, y_pred))
    rmse = float(math.sqrt(mean_squared_error(y_true, y_pred)))
    r2 = float(r2_score(y_true, y_pred))
    medae = float(median_absolute_error(y_true, y_pred))
    mape = float(np.mean(np.abs((y_true - y_pred) / np.maximum(np.abs(y_true), 1e-6))) * 100.0)
    return {"mae_eur": round(mae, 4), "rmse_eur": round(rmse, 4), "r2": round(r2, 4), "medae_eur": round(medae, 4), "mape_pct": round(mape, 2)}

def conformal_analysis(y_cal, pred_cal, y_eval, pred_eval, eval_df):
    n_cal = len(y_cal)
    abs_res_cal = np.abs(y_cal - pred_cal)
    rel_res_cal = abs_res_cal / np.maximum(pred_cal, 1.0)
    abs_res_eval = np.abs(y_eval - pred_eval)
    rel_res_eval = abs_res_eval / np.maximum(pred_eval, 1.0)

    out = {"calibration_n": int(n_cal), "evaluation_n": int(len(y_eval)), "levels": {}}
    # Also compute season & hotel masks on test
    months = eval_df["arrival_month_cat"].astype(str).to_numpy()
    hotels = eval_df["hotel_type"].astype(str).to_numpy()
    peak_mask = np.isin(months, ["M07", "M08"])
    shoulder_mask = ~peak_mask
    city_mask = hotels == "City Hotel"
    resort_mask = hotels == "Resort Hotel"

    for alpha, label in [(0.20, "80pct"), (0.10, "90pct")]:
        # Exact finite-sample split-conformal quantile: k = ceil((n + 1) * (1 - alpha))
        k = int(math.ceil((n_cal + 1) * (1.0 - alpha)))
        k_idx = min(max(k - 1, 0), n_cal - 1)
        q_abs = float(np.sort(abs_res_cal)[k_idx])
        q_rel = float(np.sort(rel_res_cal)[k_idx])

        # Standard split-conformal coverage
        cov_abs_all = float(np.mean(abs_res_eval <= q_abs))
        cov_abs_shoulder = float(np.mean(abs_res_eval[shoulder_mask] <= q_abs))
        cov_abs_peak = float(np.mean(abs_res_eval[peak_mask] <= q_abs))
        cov_abs_city = float(np.mean(abs_res_eval[city_mask] <= q_abs))
        cov_abs_resort = float(np.mean(abs_res_eval[resort_mask] <= q_abs))

        # Multiplicative (scale-adaptive) split-conformal coverage
        cov_rel_all = float(np.mean(rel_res_eval <= q_rel))
        cov_rel_shoulder = float(np.mean(rel_res_eval[shoulder_mask] <= q_rel))
        cov_rel_peak = float(np.mean(rel_res_eval[peak_mask] <= q_rel))
        cov_rel_city = float(np.mean(rel_res_eval[city_mask] <= q_rel))
        cov_rel_resort = float(np.mean(rel_res_eval[resort_mask] <= q_rel))

        # Mean interval width on test (clipped at 0 lower bound)
        lo_abs = np.maximum(0.0, pred_eval - q_abs)
        hi_abs = pred_eval + q_abs
        lo_rel = np.maximum(0.0, pred_eval * (1.0 - q_rel))
        hi_rel = pred_eval * (1.0 + q_rel)

        # Also check calibration-set empirical coverage (sanity check >= 1-alpha)
        cov_cal_abs = float(np.mean(abs_res_cal <= q_abs))
        cov_cal_rel = float(np.mean(rel_res_cal <= q_rel))

        out["levels"][label] = {
            "nominal_coverage": round(1.0 - alpha, 2),
            "conformal_order_statistic_k": k,
            "absolute_conformal": {
                "q_halfwidth_eur": round(q_abs, 4),
                "val_calibration_coverage": round(cov_cal_abs, 4),
                "test_empirical_coverage_overall": round(cov_abs_all, 4),
                "test_empirical_coverage_shoulder_may_jun": round(cov_abs_shoulder, 4),
                "test_empirical_coverage_peak_jul_aug": round(cov_abs_peak, 4),
                "test_empirical_coverage_city_hotel": round(cov_abs_city, 4),
                "test_empirical_coverage_resort_hotel": round(cov_abs_resort, 4),
                "test_mean_interval_width_eur": round(float(np.mean(hi_abs - lo_abs)), 4),
            },
            "relative_scale_adaptive_conformal": {
                "q_relative_multiplier": round(q_rel, 4),
                "val_calibration_coverage": round(cov_cal_rel, 4),
                "test_empirical_coverage_overall": round(cov_rel_all, 4),
                "test_empirical_coverage_shoulder_may_jun": round(cov_rel_shoulder, 4),
                "test_empirical_coverage_peak_jul_aug": round(cov_rel_peak, 4),
                "test_empirical_coverage_city_hotel": round(cov_rel_city, 4),
                "test_empirical_coverage_resort_hotel": round(cov_rel_resort, 4),
                "test_mean_interval_width_eur": round(float(np.mean(hi_rel - lo_rel)), 4),
            },
        }
    return out

xgb_val_m = reg_metrics(y_val, xgb_val_pred)
xgb_test_m = reg_metrics(y_test, xgb_test_pred)
rf_val_m = reg_metrics(y_val, rf_val_pred)
rf_test_m = reg_metrics(y_test, rf_test_pred)

xgb_conf = conformal_analysis(y_val, xgb_val_pred, y_test, xgb_test_pred, test_df)
rf_conf = conformal_analysis(y_val, rf_val_pred, y_test, rf_test_pred, test_df)

print("XGB val:", xgb_val_m, "| test:", xgb_test_m)
print("RF  val:", rf_val_m, "| test:", rf_test_m)
print("XGB conformal 80/90:", json.dumps(xgb_conf["levels"], indent=2))
print("RF  conformal 80/90:", json.dumps(rf_conf["levels"], indent=2))

# Compute exact train-split defaults (median / mode) and category lists
train_defaults = {"numeric_medians": {}, "categorical_modes": {}, "categorical_top_values": {}}
for col in EUR_NUMERIC_FEATURES:
    train_defaults["numeric_medians"][col] = round(float(X_train[col].median()), 4)
for col in EUR_CATEGORICAL_FEATURES:
    vc = X_train[col].astype(str).value_counts()
    train_defaults["categorical_modes"][col] = str(vc.index[0])
    train_defaults["categorical_top_values"][col] = {str(k): int(v) for k, v in vc.head(15).items()}

# Free RF memory
del rf_pipe
gc.collect()

# Scan D:\Do_An_Tot_Nghiep\BookingOne for datasets (excluding backups)
data_files = []
for root_dir, dirs, files in os.walk(BO_ROOT):
    # skip backup / node_modules / vendor / __pycache__
    dirs[:] = [d for d in dirs if d not in ("backups", "__pycache__", ".git", "vendor", "node_modules")]
    for fn in files:
        ext = Path(fn).suffix.lower()
        if ext in (".csv", ".xlsx", ".xls", ".parquet", ".jsonl"):
            fp = Path(root_dir) / fn
            data_files.append({
                "rel_path": str(fp.relative_to(BO_ROOT)),
                "size_bytes": fp.stat().st_size,
            })

# Also check top-level D:\Do_An_Tot_Nghiep for any csv/xlsx/parquet files outside BookingOne
top_data_files = []
for fn in os.listdir(r"D:\Do_An_Tot_Nghiep"):
    fp = Path(r"D:\Do_An_Tot_Nghiep") / fn
    if fp.is_file() and fp.suffix.lower() in (".csv", ".xlsx", ".xls", ".parquet", ".jsonl"):
        top_data_files.append({"name": fn, "size_bytes": fp.stat().st_size})

print(f"\n[PART 2] Data files found inside BookingOne (excl backups): {len(data_files)}")
for dfi in data_files:
    if "evidence" not in dfi["rel_path"] and "outputs" not in dfi["rel_path"]:
        print("  DATA:", dfi["rel_path"], dfi["size_bytes"])

# ==============================================================================
# PART 3: WP8 — LIVE MARIADB RO QUERY + CODEBASE GUARD AUDIT
# ==============================================================================
def parse_env(path):
    res = {}
    if Path(path).is_file():
        for line in Path(path).read_text(encoding="utf-8-sig").splitlines():
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            k, v = line.split("=", 1)
            res[k.strip()] = v.strip().strip('"').strip("'")
    return res

env_cfg = parse_env(BO_ROOT / "storage_secure_config" / "db_runtime.local.env")
db_host = env_cfg.get("AI_DB_HOST") or env_cfg.get("DB_HOST") or "localhost"
db_name = env_cfg.get("AI_DB_NAME") or env_cfg.get("DB_NAME") or "QL_DatPhongKhachSan"
db_user = env_cfg.get("AI_DB_USER") or "bookingone_ai_ro"
db_pass = env_cfg.get("AI_DB_PASS") or ""

print(f"\n[PART 3] Connecting MariaDB RO as {db_user}@{db_host}/{db_name}...")
conn = pymysql.connect(
    host=db_host, user=db_user, password=db_pass, database=db_name,
    charset="utf8mb4", cursorclass=pymysql.cursors.DictCursor, connect_timeout=5, read_timeout=10
)

db_report = {}
with conn:
    with conn.cursor() as cur:
        cur.execute("SET SESSION TRANSACTION READ ONLY")
        cur.execute("SELECT @@session.tx_read_only AS tx_ro, CURRENT_USER() AS cur_user, DATABASE() AS db_name")
        db_report["session_check"] = cur.fetchone()
        print("DB Session:", db_report["session_check"])

        # Inspect KHACHSAN & TINH_THANH columns
        cur.execute("DESCRIBE KHACHSAN")
        ks_cols = [r["Field"] for r in cur.fetchall()]
        db_report["khachsan_columns"] = ks_cols
        cur.execute("DESCRIBE TINH_THANH")
        tt_cols = [r["Field"] for r in cur.fetchall()]
        db_report["tinh_thanh_columns"] = tt_cols
        tinh_fk = "Ma_Tinh_Thanh" if "Ma_Tinh_Thanh" in ks_cols else ("Ma_Tinh" if "Ma_Tinh" in ks_cols else None)
        tinh_pk = "Ma_Tinh_Thanh" if "Ma_Tinh_Thanh" in tt_cols else ("Ma_Tinh" if "Ma_Tinh" in tt_cols else tt_cols[0])
        tinh_name_col = "Ten_Tinh_Thanh" if "Ten_Tinh_Thanh" in tt_cols else ("Ten_Tinh" if "Ten_Tinh" in tt_cols else tt_cols[1])
        tinh_lat_sql = "t.Vi_Do AS Tinh_Vi_Do, t.Kinh_Do AS Tinh_Kinh_Do," if ("Vi_Do" in tt_cols and "Kinh_Do" in tt_cols) else "NULL AS Tinh_Vi_Do, NULL AS Tinh_Kinh_Do,"

        # Summary of Toa_Do_Uoc_Luong across all KHACHSAN (public vs hidden)
        cur.execute("""
            SELECT
                COUNT(*) AS total_hotels,
                SUM(CASE WHEN COALESCE(An_Danh_Muc_Chinh,0)=0 THEN 1 ELSE 0 END) AS public_hotels,
                SUM(CASE WHEN COALESCE(An_Danh_Muc_Chinh,0)=0 AND Trang_Thai IN ('active','reference') THEN 1 ELSE 0 END) AS public_active_or_ref_hotels,
                SUM(CASE WHEN COALESCE(An_Danh_Muc_Chinh,0)=0 AND Trang_Thai='active' THEN 1 ELSE 0 END) AS public_active_hotels,
                SUM(CASE WHEN COALESCE(An_Danh_Muc_Chinh,0)=0 AND COALESCE(Toa_Do_Uoc_Luong,0)=1 THEN 1 ELSE 0 END) AS public_estimated_coord_hotels,
                SUM(CASE WHEN COALESCE(An_Danh_Muc_Chinh,0)=0 AND COALESCE(Toa_Do_Uoc_Luong,0)=0 AND Vi_Do IS NOT NULL AND Kinh_Do IS NOT NULL THEN 1 ELSE 0 END) AS public_accurate_coord_hotels,
                SUM(CASE WHEN COALESCE(Toa_Do_Uoc_Luong,0)=1 THEN 1 ELSE 0 END) AS all_estimated_coord_hotels
            FROM KHACHSAN
        """)
        db_report["hotel_coord_summary"] = cur.fetchone()
        print("Hotel coord summary:", db_report["hotel_coord_summary"])

        # Query ALL hotels with Toa_Do_Uoc_Luong = 1
        extra_cols = [c for c in ["Muc_Do_Chinh_Xac_Toa_Do", "Do_Chinh_Xac_Toa_Do", "Nguon_Toa_Do", "Ghi_Chu_Toa_Do", "Nhan_Khoang_Cach", "An_Danh_Muc_Chinh", "Trang_Thai", "Trang_Thai_Kiem_Duyet", "So_Sao", "Loai_Hinh", "Quan_Huyen", "Phuong_Xa"] if c in ks_cols]
        extra_sql = (", " + ", ".join(f"k.{c}" for c in extra_cols)) if extra_cols else ""
        cur.execute(f"""
            SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, k.{tinh_fk} AS Ma_Tinh_Thanh,
                   t.{tinh_name_col} AS Ten_Tinh_Thanh, {tinh_lat_sql}
                   k.Vi_Do, k.Kinh_Do, k.Toa_Do_Uoc_Luong {extra_sql}
            FROM KHACHSAN k
            LEFT JOIN TINH_THANH t ON t.{tinh_pk} = k.{tinh_fk}
            WHERE COALESCE(k.Toa_Do_Uoc_Luong, 0) = 1
            ORDER BY k.Ma_Khach_San ASC
        """)
        est_hotels = cur.fetchall()

        # Check landmarks table name
        cur.execute("SHOW TABLES")
        all_tables = [list(r.values())[0] for r in cur.fetchall()]
        db_report["all_tables"] = all_tables
        lm_tables = [t for t in all_tables if "dia_diem" in t.lower() or "dia_danh" in t.lower() or "landmark" in t.lower() or "tinh" in t.lower()]
        db_report["geo_tables"] = lm_tables

        landmarks_by_tinh = {}
        lm_table = next((t for t in all_tables if t.lower() in ("dia_danh", "dia_diem_noi_bat", "dia_diem")), None)
        if not lm_table:
            lm_table = next((t for t in all_tables if "dia_danh" in t.lower() or "dia_diem" in t.lower()), None)
        if lm_table:
            cur.execute(f"DESCRIBE `{lm_table}`")
            lm_cols = [r["Field"] for r in cur.fetchall()]
            db_report["landmark_table"] = {"name": lm_table, "columns": lm_cols}
            cur.execute(f"SELECT * FROM `{lm_table}`")
            for row in cur.fetchall():
                mt = row.get("Ma_Tinh_Thanh") or row.get("Ma_Tinh")
                landmarks_by_tinh.setdefault(mt, []).append(row)

        # Also check rooms & active/mo_ban status of these 13 estimated hotels
        est_ids = [h["Ma_Khach_San"] for h in est_hotels]
        rooms_by_ks = {}
        if est_ids:
            id_list = ",".join(str(int(x)) for x in est_ids)
            cur.execute(f"""
                SELECT lp.Ma_Khach_San,
                       COUNT(*) AS total_room_types,
                       SUM(CASE WHEN lp.Trang_Thai='active' THEN 1 ELSE 0 END) AS active_room_types,
                       SUM(CASE WHEN gp.Gia_Phong IS NOT NULL AND gp.Gia_Phong > 0 THEN 1 ELSE 0 END) AS priced_gp_rows,
                       SUM(CASE WHEN lp.Gia_Tham_Khao_VND IS NOT NULL AND lp.Gia_Tham_Khao_VND > 0 THEN 1 ELSE 0 END) AS ref_priced_rooms
                FROM LOAI_PHONG lp
                LEFT JOIN (
                    SELECT Ma_Loai_Phong, MIN(Gia_Phong) AS Gia_Phong
                    FROM GIA_PHONG WHERE Gia_Phong > 0
                    GROUP BY Ma_Loai_Phong
                ) gp ON gp.Ma_Loai_Phong = lp.Ma_Loai_Phong
                WHERE lp.Ma_Khach_San IN ({id_list})
                GROUP BY lp.Ma_Khach_San
            """)
            for r in cur.fetchall():
                rooms_by_ks[r["Ma_Khach_San"]] = r

        # Also compute median coordinates of VERIFIED (Toa_Do_Uoc_Luong=0) hotels per province as proxy city center if TINH_THANH has no lat/lng
        cur.execute(f"""
            SELECT {tinh_fk} AS Ma_Tinh_Thanh, AVG(Vi_Do) AS avg_lat, AVG(Kinh_Do) AS avg_lng, COUNT(*) AS cnt
            FROM KHACHSAN
            WHERE COALESCE(Toa_Do_Uoc_Luong, 0) = 0 AND Vi_Do IS NOT NULL AND Kinh_Do IS NOT NULL AND COALESCE(An_Danh_Muc_Chinh,0)=0
            GROUP BY {tinh_fk}
        """)
        prov_verified_centroid = {r["Ma_Tinh_Thanh"]: r for r in cur.fetchall()}

        # Enrich each estimated hotel with distances to province center & province landmarks
        enriched_est = []
        for h in est_hotels:
            lat = float(h["Vi_Do"]) if h["Vi_Do"] is not None else None
            lng = float(h["Kinh_Do"]) if h["Kinh_Do"] is not None else None
            tlat = float(h["Tinh_Vi_Do"]) if h.get("Tinh_Vi_Do") is not None else None
            tlng = float(h["Tinh_Kinh_Do"]) if h.get("Tinh_Kinh_Do") is not None else None
            if (tlat is None or tlng is None) and h["Ma_Tinh_Thanh"] in prov_verified_centroid:
                pc = prov_verified_centroid[h["Ma_Tinh_Thanh"]]
                tlat, tlng = float(pc["avg_lat"]), float(pc["avg_lng"])
            dist_tinh = round(haversine_km(lat, lng, tlat, tlng), 3) if (lat and lng and tlat and tlng) else None

            lms = []
            for lm in landmarks_by_tinh.get(h["Ma_Tinh_Thanh"], []):
                llat = lm.get("Vi_Do")
                llng = lm.get("Kinh_Do")
                if lat and lng and llat is not None and llng is not None:
                    d = round(haversine_km(lat, lng, float(llat), float(llng)), 3)
                    lms.append({
                        "landmark_name": lm.get("Ten_Dia_Danh") or lm.get("Ten_Dia_Diem") or lm.get("Ten") or str(lm.get("Ma_Dia_Danh")),
                        "landmark_lat": float(llat),
                        "landmark_lng": float(llng),
                        "haversine_km": d,
                    })
            lms.sort(key=lambda x: x["haversine_km"])
            entry = {k: (float(v) if hasattr(v, "quantize") else v) for k, v in h.items()}
            entry["dist_to_province_center_km"] = dist_tinh
            entry["nearest_province_landmarks"] = lms[:5]
            entry["room_summary"] = {k: int(v or 0) for k, v in rooms_by_ks.get(h["Ma_Khach_San"], {}).items()}
            enriched_est.append(entry)

        db_report["estimated_coord_hotels_all"] = enriched_est
        print(f"Estimated coord hotels count: {len(enriched_est)}")
        for e in enriched_est:
            lm0 = e["nearest_province_landmarks"][0] if e["nearest_province_landmarks"] else None
            lm_str = f"{lm0['landmark_name']}={lm0['haversine_km']}km" if lm0 else "none"
            print(f"  KS#{e['Ma_Khach_San']:3d} | {e['Ten_Khach_San']} | {e['Ten_Tinh_Thanh']} | ({e['Vi_Do']}, {e['Kinh_Do']}) | dist_center={e['dist_to_province_center_km']}km | near_lm={lm_str} | lvl={e.get('Muc_Do_Chinh_Xac_Toa_Do')} | status={e.get('Trang_Thai')} | rooms={e['room_summary']}")

        # Live verification of VNĐ priced rooms (74 priced rooms / 17 hotels)
        cur.execute("""
            SELECT COUNT(DISTINCT lp.Ma_Loai_Phong) AS gp_priced_rooms,
                   COUNT(DISTINCT lp.Ma_Khach_San) AS gp_priced_hotels
            FROM LOAI_PHONG lp
            JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
            JOIN GIA_PHONG gp ON gp.Ma_Loai_Phong = lp.Ma_Loai_Phong AND gp.Gia_Phong > 0
            WHERE COALESCE(k.An_Danh_Muc_Chinh,0)=0 AND k.Trang_Thai='active' AND lp.Trang_Thai='active'
        """)
        gp_live = cur.fetchone()
        cur.execute("""
            SELECT COUNT(DISTINCT lp.Ma_Loai_Phong) AS ref_priced_rooms,
                   COUNT(DISTINCT lp.Ma_Khach_San) AS ref_priced_hotels
            FROM LOAI_PHONG lp
            JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
            WHERE COALESCE(k.An_Danh_Muc_Chinh,0)=0 AND k.Trang_Thai='active' AND lp.Trang_Thai='active'
              AND lp.Gia_Tham_Khao_VND IS NOT NULL AND lp.Gia_Tham_Khao_VND > 0
        """)
        ref_live = cur.fetchone()
        cur.execute("""
            SELECT COUNT(DISTINCT lp.Ma_Loai_Phong) AS union_priced_rooms,
                   COUNT(DISTINCT lp.Ma_Khach_San) AS union_priced_hotels
            FROM LOAI_PHONG lp
            JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
            LEFT JOIN (SELECT DISTINCT Ma_Loai_Phong FROM GIA_PHONG WHERE Gia_Phong > 0) gp ON gp.Ma_Loai_Phong = lp.Ma_Loai_Phong
            WHERE COALESCE(k.An_Danh_Muc_Chinh,0)=0 AND k.Trang_Thai='active' AND lp.Trang_Thai='active'
              AND (gp.Ma_Loai_Phong IS NOT NULL OR (lp.Gia_Tham_Khao_VND IS NOT NULL AND lp.Gia_Tham_Khao_VND > 0))
        """)
        union_live = cur.fetchone()
        db_report["vnd_live_room_counts"] = {
            "gia_phong_active_public": gp_live,
            "gia_tham_khao_active_public": ref_live,
            "union_active_public": union_live,
        }
        print("Live VNĐ priced room counts:", db_report["vnd_live_room_counts"])

# ==============================================================================
# PART 4: CODEBASE AUDIT FOR Toa_Do_Uoc_Luong & DISTANCE/RADIUS GUARDS
# ==============================================================================
def scan_code(root_path, patterns, exts=(".py", ".php")):
    hits = {}
    for fp in sorted(root_path.rglob("*")):
        if not fp.is_file() or fp.suffix.lower() not in exts:
            continue
        if any(p in fp.parts for p in ("__pycache__", "vendor", "node_modules", "backups")):
            continue
        try:
            lines = fp.read_text(encoding="utf-8", errors="replace").splitlines()
        except Exception:
            continue
        rel = str(fp.relative_to(BO_ROOT))
        for idx, line in enumerate(lines, 1):
            for pname, preg in patterns.items():
                if preg.search(line):
                    hits.setdefault(pname, []).append({"file": rel, "line": idx, "code": line.strip()[:180]})
    return hits

py_hits = scan_code(
    AI_ROOT / "src",
    {
        "Toa_Do_Uoc_Luong": re.compile(r"Toa_Do_Uoc_Luong|toa_do_uoc_luong", re.I),
        "radius_filter": re.compile(r"ban_kinh|radius_km|max_distance", re.I),
        "haversine_call": re.compile(r"tinh_khoang_cach_haversine|khoang_cach_km", re.I),
        "google_maps_ref": re.compile(r"maps\.googleapis|distancematrix|google.*distance", re.I),
    },
    exts=(".py",),
)
php_hits = scan_code(
    WEB_ROOT,
    {
        "Toa_Do_Uoc_Luong": re.compile(r"Toa_Do_Uoc_Luong|isEstimatedCoord|isEstCoord", re.I),
        "radius_filter": re.compile(r"ban_kinh|radius_km|ai_radius_km", re.I),
        "haversine_sql_or_fn": re.compile(r"haversine|6371|acos\s*\(", re.I),
        "google_maps_ref": re.compile(r"maps\.googleapis|distancematrix|maps/dir|maps\.google", re.I),
        "maplibre_ref": re.compile(r"maplibre", re.I),
        "distance_callers": re.compile(r"attachAndSortHotelsByDistance|filterHotelsByRadius|calculateGoogleRoutesDistances", re.I),
    },
    exts=(".php",),
)

print("\n[PART 4] Python geo scan counts:", {k: len(v) for k, v in py_hits.items()})
for h in py_hits.get("Toa_Do_Uoc_Luong", []):
    print("  PY Toa_Do_Uoc_Luong:", h["file"], h["line"], h["code"])
print("PHP geo scan counts:", {k: len(v) for k, v in php_hits.items()})
for h in php_hits.get("Toa_Do_Uoc_Luong", [])[:25]:
    print("  PHP Toa_Do_Uoc_Luong:", h["file"], h["line"], h["code"])

# Save intermediate comprehensive forensics dump
forensics = {
    "generated_at": datetime.now(VN_TZ).isoformat(),
    "thesis_sections_docx": {k: [{"idx": p["idx"], "text": p["text"], "pdf_pages": find_pdf_pages(p["text"])} for p in v] for k, v in section_map.items()},
    "thesis_pdf_pages": pdf_pages,
    "cn_matches_count": len(cn_matches),
    "cn_matches": cn_matches,
    "wp1_portugal_live_eval": {
        "raw_hotel_bookings_rows": int(len(raw_hb)),
        "clean_bc178b_rows": int(len(df)),
        "split_counts": {k: int(v) for k, v in df["split"].value_counts().items()},
        "xgb_champion_val": xgb_val_m,
        "xgb_champion_test": xgb_test_m,
        "rf_chrono_bc178b_val": rf_val_m,
        "rf_chrono_bc178b_test": rf_test_m,
        "xgb_split_conformal": xgb_conf,
        "rf_split_conformal": rf_conf,
        "train_feature_defaults": train_defaults,
    },
    "workspace_data_files_excl_backups": data_files,
    "top_level_data_files": top_data_files,
    "wp8_db_report": db_report,
    "wp8_py_code_hits": py_hits,
    "wp8_php_code_hits": php_hits,
}
with open(OUT_DIR / "_tmp_forensics_results.json", "w", encoding="utf-8") as f:
    json.dump(forensics, f, ensure_ascii=False, indent=2, default=str)
print("\nDONE! Saved _tmp_forensics_results.json")
