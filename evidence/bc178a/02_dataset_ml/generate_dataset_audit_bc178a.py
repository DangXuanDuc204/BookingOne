"""
BC178A — Agent 02 (bc178a-a2-dataset-ml): Dataset & Data Sources Forensic Audit Builder.
Strictly READ-ONLY on all product source code, models, datasets, and MariaDB (SELECT-only via bookingone_ai_ro).
Writes ONLY D:\\Do_An_Tot_Nghiep\\BookingOne\\evidence\\bc178a\\02_dataset_ml\\DATASET_AND_DATA_SOURCES_AUDIT_BC178A.json.
Zero PII and zero secrets.
"""

import glob
import hashlib
import json
import os
from datetime import datetime, timedelta, timezone

import pandas as pd
import pymysql

TZ = timezone(timedelta(hours=7))
ROOT = r"D:\Do_An_Tot_Nghiep\BookingOne"
OUT_PATH = os.path.join(
    ROOT,
    "evidence",
    "bc178a",
    "02_dataset_ml",
    "DATASET_AND_DATA_SOURCES_AUDIT_BC178A.json",
)


def load_ro_db_connection():
    import sys
    ai_root = os.path.join(ROOT, "BookingOne_AI")
    if ai_root not in sys.path:
        sys.path.insert(0, ai_root)
    import src.goi_y_theo_noi_dung  # noqa: F401 - triggers _load_bookingone_env()
    return pymysql.connect(
        host=os.environ.get("AI_DB_HOST") or os.environ.get("DB_HOST") or "127.0.0.1",
        port=int(os.environ.get("AI_DB_PORT") or os.environ.get("DB_PORT") or 3306),
        user=os.environ.get("AI_DB_USER") or os.environ.get("DB_USER") or "bookingone_ai_ro",
        password=os.environ.get("AI_DB_PASS") or os.environ.get("DB_PASS") or "",
        database=os.environ.get("AI_DB_NAME") or os.environ.get("DB_NAME") or "ql_datphongkhachsan",
        charset="utf8mb4",
        cursorclass=pymysql.cursors.DictCursor,
    )


def sha256_file(path: str) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(1048576), b""):
            h.update(chunk)
    return h.hexdigest()


def inspect_file_stats(rel_path: str):
    p = os.path.join(ROOT, rel_path)
    st = os.stat(p)
    digest = sha256_file(p)
    mtime_iso = datetime.fromtimestamp(st.st_mtime, TZ).isoformat(timespec="seconds")
    ext = os.path.splitext(p)[1].lower()
    if ext == ".csv":
        df = pd.read_csv(p, low_memory=False)
        schema = {c: str(t) for c, t in df.dtypes.items()}
        miss = {c: int(v) for c, v in df.isna().sum().items() if int(v) > 0}
        dups = {
            "exact_duplicate_rows_after_first": int(df.duplicated().sum()),
            "exact_duplicate_rows_all_copies": int(df.duplicated(keep=False).sum()),
        }
        return p, digest, st.st_size, mtime_iso, int(len(df)), int(len(df.columns)), schema, miss, dups
    if ext == ".jsonl":
        rows = []
        with open(p, "r", encoding="utf-8") as f:
            for line in f:
                if line.strip():
                    rows.append(json.loads(line))
        df = pd.DataFrame(rows)
        schema = {c: str(t) for c, t in df.dtypes.items()}
        miss = {}
        for c in df.columns:
            null_or_blank = int(
                df[c].isna().sum()
                + df[c].apply(lambda x: isinstance(x, str) and x.strip() == "").sum()
            )
            if null_or_blank > 0:
                miss[c] = null_or_blank
        s_rows = [json.dumps(r, sort_keys=True, ensure_ascii=False) for r in rows]
        dup_cnt = len(s_rows) - len(set(s_rows))
        return p, digest, st.st_size, mtime_iso, int(len(df)), int(len(df.columns)), schema, miss, {"exact_duplicate_json_lines": int(dup_cnt)}

    with open(p, "r", encoding="utf-8") as f:
        obj = json.load(f)
    if isinstance(obj, list):
        if len(obj) == 0:
            return p, digest, st.st_size, mtime_iso, 0, 0, {}, {}, {"exact_duplicate_items": 0}
        df = pd.DataFrame(obj)
        schema = {c: str(t) for c, t in df.dtypes.items()}
        miss = {c: int(v) for c, v in df.isna().sum().items() if int(v) > 0}
        s_rows = [json.dumps(r, sort_keys=True, ensure_ascii=False) for r in obj]
        return p, digest, st.st_size, mtime_iso, int(len(obj)), int(len(df.columns)), schema, miss, {"exact_duplicate_items": int(len(s_rows) - len(set(s_rows)))}

    keys = list(obj.keys())
    schema = {k: type(obj[k]).__name__ for k in keys}
    if "scenarios" in obj and isinstance(obj["scenarios"], list):
        row_cnt = len(obj["scenarios"])
    elif "test_cases" in obj and isinstance(obj["test_cases"], list):
        row_cnt = len(obj["test_cases"])
    elif "images" in obj and isinstance(obj["images"], (list, dict)):
        row_cnt = len(obj["images"])
    else:
        row_cnt = 1
    miss = {k: 1 for k in keys if obj[k] is None}
    return p, digest, st.st_size, mtime_iso, int(row_cnt), int(len(keys)), schema, miss, {"exact_duplicate_top_level_keys": 0}


def main():
    ALL_DB_TABLES = [
        "KHACHSAN", "DANHGIA", "ANH_KHACHSAN", "ANH_LOAI_PHONG", "quan_tri_ban_quyen_anh",
        "LOAI_PHONG", "loai_phong_giuong", "loai_giuong_chuan",
        "TIENNGHI", "KHACHSAN_TIENNGHI", "LOAI_PHONG_TIENNGHI",
        "DICHVU", "KHACHSAN_DICHVU", "LOAI_PHONG_DICHVU", "DATPHONG_DICHVU",
        "dia_danh_du_lich", "tinh_thanh",
        "GIA_PHONG", "PHONG_TON", "LICH_SU_GIA_THI_TRUONG_DOI_TAC",
        "DATPHONG", "DATPHONG_PHONG", "DATPHONG_GIA_PHONG", "THANHTOAN",
        "yeu_cau_dat_phong", "yeu_cau_dat_phong_dichvu",
        "KHACHSAN_DA_XEM", "YEUTHICH_KHACHSAN", "NGUOIDUNG",
        "ung_vien_khach_san",
    ]
    conn = load_ro_db_connection()
    db_meta = {}
    with conn.cursor() as cur:
        for tbl in ALL_DB_TABLES:
            cur.execute(
                "SELECT DATA_LENGTH, INDEX_LENGTH, UPDATE_TIME, CREATE_TIME "
                "FROM INFORMATION_SCHEMA.TABLES "
                "WHERE TABLE_SCHEMA=DATABASE() AND UPPER(TABLE_NAME)=UPPER(%s)",
                (tbl,),
            )
            tinfo = cur.fetchone() or {}
            cur.execute(
                "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE "
                "FROM INFORMATION_SCHEMA.COLUMNS "
                "WHERE TABLE_SCHEMA=DATABASE() AND UPPER(TABLE_NAME)=UPPER(%s) "
                "ORDER BY ORDINAL_POSITION",
                (tbl,),
            )
            cols = cur.fetchall()
            cur.execute(f"SELECT COUNT(*) AS cnt FROM `{tbl}`")
            rcnt = int(cur.fetchone()["cnt"])
            miss_map = {}
            if rcnt > 0:
                exprs = [
                    f"SUM(CASE WHEN `{c['COLUMN_NAME']}` IS NULL THEN 1 ELSE 0 END) AS `m_{i}`"
                    for i, c in enumerate(cols)
                ]
                cur.execute(f"SELECT {', '.join(exprs)} FROM `{tbl}`")
                mrow = cur.fetchone()
                for i, c in enumerate(cols):
                    mv = int(mrow[f"m_{i}"] or 0)
                    if mv > 0:
                        miss_map[c["COLUMN_NAME"]] = mv
            db_meta[tbl] = {
                "row_count": rcnt,
                "col_count": len(cols),
                "size_bytes": int((tinfo.get("DATA_LENGTH") or 0) + (tinfo.get("INDEX_LENGTH") or 0)),
                "create_time": str(tinfo.get("CREATE_TIME") or ""),
                "schema": {
                    c["COLUMN_NAME"]: f"{c['COLUMN_TYPE']} ({'NULL' if c['IS_NULLABLE']=='YES' else 'NOT NULL'})"
                    for c in cols
                },
                "missing": miss_map,
            }
    conn.close()

    xlsx_files = glob.glob(os.path.join(ROOT, "**", "*.xlsx"), recursive=True)

    def build_file_entry(rel_path, meta):
        p, digest, sz, mtime_iso, rcnt, ccnt, schema, miss, dups = inspect_file_stats(rel_path)
        return {
            "name": meta["name"],
            "data_categories_A_to_N": meta["cats"],
            "path": p,
            "sha256": digest,
            "origin": meta["origin"],
            "source_url": meta["source_url"],
            "author_org": meta["author_org"],
            "license": meta["license"],
            "collection_date": meta.get("collection_date", mtime_iso),
            "file_mtime": mtime_iso,
            "row_count": meta.get("row_count_override", rcnt),
            "col_count": ccnt,
            "size_bytes": sz,
            "schema_columns_and_types": schema,
            "features": meta["features"],
            "target": meta["target"],
            "labels": meta["labels"],
            "missing_values_per_col": miss,
            "duplicate_rows": meta.get("dups_override", dups),
            "outliers_anomalies": meta["outliers"],
            "country": meta["country"],
            "currency": meta["currency"],
            "time_range": meta["time_range"],
            "preprocessing_steps": meta["prep"],
            "train_val_test_split": meta["split"],
            "algorithms_trained": meta["algos"],
            "models_produced": meta["models"],
            "used_in_live_website_runtime": meta["live"],
            "used_in_live_website_runtime_proof": meta["live_proof"],
        }

    FILE_CATALOG = [
        ("BookingOne_AI/data/hotel_bookings.csv", {
            "name": "hotel_bookings.csv (Hotel Booking Demand Public Research Dataset)",
            "cats": ["H", "M", "N"],
            "origin": "Public academic hospitality dataset published in Data in Brief (2019), Vol. 22, pp. 41-49 (distributed via Elsevier/Kaggle).",
            "source_url": "https://doi.org/10.1016/j.dib.2018.11.126 (provable academic DOI cited in BC162/BC174 audit docs; no local URL manifest file in BookingOne_AI/data/)",
            "author_org": "Nuno Antonio, Ana de Almeida, Luis Nunes (Instituto Universitario de Lisboa / ISCTE-IUL, Portugal)",
            "license": "UNVERIFIED locally (no LICENSE file inside BookingOne_AI/data/; upstream Elsevier Data in Brief 2019 article is published under CC BY 4.0)",
            "collection_date": "2019-02 (published) / local file mtime 2020-02-13T01:27:28+07:00",
            "features": ["hotel", "lead_time", "arrival_date_year", "arrival_date_month", "arrival_date_day_of_month", "stays_in_weekend_nights", "stays_in_week_nights", "adults", "children", "babies", "meal", "market_segment", "distribution_channel", "is_repeated_guest", "customer_type", "required_car_parking_spaces", "total_of_special_requests"],
            "target": "adr (Average Daily Rate in EUR)",
            "labels": "Continuous regression target `adr` (EUR); post-outcome `is_canceled` / `reservation_status` excluded as leakage.",
            "outliers": "1 negative ADR row (-6.38 EUR), 1,959 zero-ADR complimentary rows (0.0 EUR), 1 extreme outlier >= 1000 EUR (5,400.0 EUR), 3,793 upper-IQR outliers (>211.0 EUR), 180 rows with adults == 0, 715 zero-night rows, 40,165 rows involved in exact duplicates (no booking_id column).",
            "country": "Portugal (1 City Hotel in Lisbon + 1 Resort Hotel in Algarve; guest `country` spans 177 ISO codes)",
            "currency": "EUR",
            "time_range": "2015-07-01 to 2017-08-31",
            "prep": "Phase 1 (xu_ly_du_lieu.py): drop_duplicates (-31,994), filter 0 <= adr < 1000, drop company/agent, fill country='Unknown', children=0 -> 87,368 rows. v82.7/BC162/BC174: retain duplicates (no booking_id), filter 0 < adr < 1000, adults >= 1, nights >= 1, sort chronologically by arrival_date -> 117,181 rows; ColumnTransformer(SimpleImputer(median) + SimpleImputer(most_frequent)+OneHotEncoder) fit on train only.",
            "split": "Phase 1: Random 80/20 (69,894 train / 17,474 test, seed=42). v82.7 & BC162: Chronological 70/15/15 (82,026 train / 17,577 val / 17,578 test, seed=827). BC174: Strict zero-boundary-overlap chronological split (81,973 / 17,476 / 17,732).",
            "algos": ["DummyRegressor(strategy='mean')", "RandomForestRegressor", "HistGradientBoostingRegressor", "XGBRegressor", "Ridge(alpha=10.0) [BC174 ephemeral]"],
            "models": ["models/baseline_model.joblib", "models/bookingone_price_model.joblib", "models/v82_7/adr_baseline_mean_v82_7.joblib", "models/v82_7/adr_random_forest_v82_7.joblib", "models/v82_7/adr_hist_gradient_boosting_v82_7.joblib", "models/v162/adr_xgboost_bc162.joblib"],
            "live": False,
            "live_proof": "Zero references to `hotel_bookings.csv` in `wsgi.py`, `src/api_goi_y.py`, `src/goi_y_*.py`, or `booking_khach_san/**/*.php`. Strictly offline research dataset.",
        }),
        ("BookingOne_AI/outputs/report_82_7/hotel_bookings_clean_v82_7.csv", {
            "name": "hotel_bookings_clean_v82_7.csv (Cleaned Chronological EUR ADR Dataset)",
            "cats": ["H", "M", "N"],
            "origin": "Derived locally by src/pipeline_827_audit_train.py from BookingOne_AI/data/hotel_bookings.csv.",
            "source_url": "NONE (locally derived clean CSV from hotel_bookings.csv)",
            "author_org": "BookingOne AI Team (derived from Antonio, Almeida & Nunes 2019)",
            "license": "UNVERIFIED locally (derived from hotel_bookings.csv)",
            "features": ["hotel", "lead_time", "arrival_date_year", "arrival_date_month", "arrival_date_day_of_month", "stays_in_weekend_nights", "stays_in_week_nights", "adults", "children", "babies", "meal", "market_segment", "distribution_channel", "is_repeated_guest", "customer_type", "required_car_parking_spaces", "total_of_special_requests"],
            "target": "adr (EUR, 0.26 to 510.00 EUR)",
            "labels": "Continuous `adr` in EUR; added parsed `arrival_date` (33rd column).",
            "outliers": "2,209 invalid/extreme rows removed from raw 119,390; max ADR 510.00 EUR; 4,049 IQR outliers (>214.0 EUR) retained as real peak-season rates; 39,856 exact duplicate rows retained intentionally (no booking_id).",
            "country": "Portugal",
            "currency": "EUR",
            "time_range": "2015-07-01 to 2017-08-31",
            "prep": "Filled children=0, country='Unknown'; filtered 0 < adr < 1000, adults >= 1, nights >= 1; stable-sorted by arrival_date.",
            "split": "Chronological 70/15/15: Train 82,026 (2015-07-01..2017-02-12), Val 17,577 (2017-02-12..2017-05-22), Test 17,578 (2017-05-22..2017-08-31).",
            "algos": ["DummyRegressor(mean)", "RandomForestRegressor", "HistGradientBoostingRegressor"],
            "models": ["models/v82_7/adr_baseline_mean_v82_7.joblib", "models/v82_7/adr_random_forest_v82_7.joblib", "models/v82_7/adr_hist_gradient_boosting_v82_7.joblib"],
            "live": False,
            "live_proof": "Never imported or read by Flask :5000 (`src/api_goi_y.py`) or PHP runtime.",
        }),
        ("BookingOne_AI/data/bookingone_vnd_price_dataset.csv", {
            "name": "bookingone_vnd_price_dataset.csv (Frozen BC164 MySQL VND Price Audit Export)",
            "cats": ["D", "I", "J", "L"],
            "origin": "Exported from local MariaDB `ql_datphongkhachsan` (`GIA_PHONG` + non-cancelled `DATPHONG_PHONG`) by `BookingOne_AI/src/xay_dung_du_lieu_gia_vnd.py` during BC164 freeze (2026-12-05).",
            "source_url": "NONE (internal MariaDB ql_datphongkhachsan snapshot export)",
            "author_org": "BookingOne Thesis Project (src/xay_dung_du_lieu_gia_vnd.py)",
            "license": "Internal Academic Thesis Artifact (NOT public open data; contains synthetic demo & internal QA calendar rows)",
            "features": ["ten_thanh_pho", "quan_huyen", "so_sao", "loai_hinh", "diem_danh_gia_tb", "so_luong_danh_gia", "khoang_cach_trung_tam_km", "dien_tich_m2", "so_khach_toi_da", "so_nguoi_lon_toi_da", "so_tre_em_toi_da", "loai_giuong", "co_bua_sang", "co_wifi", "co_ho_boi", "co_bai_do_xe", "thang_ap_dung", "thu_trong_tuan", "la_cuoi_tuan", "so_dem", "so_phong_dat"],
            "target": "gia_1dem_thuc_te_vnd (VND nightly effective price)",
            "labels": "Audit provenance labels: `loai_nguon_gia` (GIA_PHONG=2,332; DATPHONG_PHONG=103), `la_du_lieu_demo` (0=2,208; 1=227), `pham_vi_nguon_thanh_toan` (internal_thesis=2,205; historical_demo=227; sandbox=3), `du_dieu_kien_huan_luyen_gia_vnd` (True on 2,202 raw flat QA rows BEFORE anti-inflation deduplication, collapsing to ONLY 6 distinct price points!).",
            "dups_override": {"exact_full_row_duplicates": 0, "duplicate_room_price_pairs_ma_loai_phong_gia_1dem": 2242, "flat_calendar_duplicate_clones_on_6_public_qa_rooms": 2196},
            "outliers": "CRITICAL FORENSIC ANOMALIES: (1) 2,202 of 2,435 rows (90.43%) are 6 static QA room prices (429,030; 1,050,000; 1,250,000; 1,600,000; 2,200,000; 3,200,000 VND) flat-cloned across 367 dates (367.0x inflation, 0 dates with variation); (2) 130 GIA_PHONG rows + 97 DATPHONG_PHONG rows belong to 46 hidden `[Demo]` hotels (`An_Danh_Muc_Chinh=1`) generated by a deterministic 1.00x/1.35x/1.85x multiplier formula; (3) 6 public DATPHONG_PHONG rows are 3 sandbox + 3 unverified internal_thesis orders (`0` verified commercial paid rows!).",
            "country": "Vietnam",
            "currency": "VND",
            "time_range": "2026-04-28 to 2027-12-04 (GIA_PHONG: 2026-05-01..2027-12-04; DATPHONG check-in: 2026-04-28..2027-01-20)",
            "prep": "Joined GIA_PHONG and non-cancelled DATPHONG_PHONG (skipping 27 cancelled booking rows), tagged demo/sandbox/commercial scope, computed flat-schedule inflation ratio (367.0x) -> REJECTED for ML training (`readiness='CHUA_DU_DU_LIEU'`).",
            "split": "NOT SPLIT FOR PRODUCTION TRAINING (blocked by readiness gate). Used only in BC174 diagnostic experiments (Leave-One-Hotel-Out GroupKFold on N=6 deduplicated public rows & flat-calendar leakage trap demonstration).",
            "algos": ["NONE trained for production (BC174 diagnostic tested Dummy, Ridge, RandomForest, XGBoost in-memory without saving models)"],
            "models": ["NONE (`models/bookingone_price_model_vnd.joblib` intentionally NOT created)"],
            "live": False,
            "live_proof": "CSV file is NEVER opened by `src/api_goi_y.py` or any PHP script (`0` references in live endpoints; only its companion summary `bookingone_vnd_price_quality_report.json` is read by `GET /api/price-model-status`).",
        }),
        ("BookingOne_AI/data/bookingone_vnd_price_quality_report.json", {
            "name": "bookingone_vnd_price_quality_report.json (BC164 Frozen VND Data Readiness Gate Report)",
            "cats": ["D", "N"],
            "origin": "Generated by `BookingOne_AI/src/xay_dung_du_lieu_gia_vnd.py` alongside `bookingone_vnd_price_dataset.csv` on 2026-12-05T16:52:42+07:00.",
            "source_url": "NONE (internal audit artifact)",
            "author_org": "BookingOne Thesis Project",
            "license": "Internal Academic Thesis Artifact",
            "features": ["Summary metrics & readiness gate flags (`readiness`, `verified_commercial_paid_rows`, `flat_schedule_inflation_ratio`, `real_distinct_price_points`)"],
            "target": "N/A (metadata quality gate JSON)",
            "labels": "readiness = 'CHUA_DU_DU_LIEU'",
            "outliers": "Documents 367.0x flat-schedule inflation (2,202 rows -> 6 distinct prices) and 0 verified commercial paid rows.",
            "country": "Vietnam",
            "currency": "VND",
            "time_range": "2026-12-05T16:52:42+07:00 (frozen BC164 snapshot)",
            "prep": "Aggregated counts and SHA-256-locked readiness verdict.",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": True,
            "live_proof": "Read LIVE on `GET /api/price-model-status` in `BookingOne_AI/src/api_goi_y.py:2004-2014` and PHP fallback `getVndPriceModelStatus()` in `booking_khach_san/includes/functions.php:1885` to lock `readiness='CHUA_DU_DU_LIEU'` and `is_ml_prediction=False`.",
        }),
        ("data_import_batch81_1/datasets/vihorec_hotels.csv", {
            "name": "vihorec_hotels.csv (ViHoRec Vietnamese Hotel Research Dataset)",
            "cats": ["H"],
            "origin": "Public academic GitHub dataset ViHoRec imported into staging table `ung_vien_khach_san` during Batch 81.1.",
            "source_url": "UNVERIFIED exact GitHub URL in local files (proven local companion files `vihorec_README.md` and `vihorec_LICENSE` in `data_import_batch81_1/datasets/`)",
            "author_org": "ViHoRec Authors (academic Vietnamese hotel recommendation dataset)",
            "license": "CC BY-NC 4.0 (PROVEN by local license file `data_import_batch81_1/datasets/vihorec_LICENSE`)",
            "features": ["hotel name", "address", "url/location metadata (3 columns)"],
            "target": "N/A (directory candidate staging catalog)",
            "labels": "Staging verification statuses in `ung_vien_khach_san`: 11 `imported`, 11 `existing`, 538 `unverified_no_official_web`.",
            "outliers": "538 of 560 candidates lacked official hotel websites and were quarantined in `ung_vien_khach_san` (not imported into `KHACHSAN`); Non-Commercial CC BY-NC 4.0 restriction.",
            "country": "Vietnam",
            "currency": "N/A",
            "time_range": "Static directory crawl snapshot (imported 2026-11)",
            "prep": "Deduplicated and cross-checked against official hotel domains before importing only 11 officially verified hotels into `KHACHSAN`.",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Offline staging CSV; `BookingOne_AI` never reads `vihorec_hotels.csv` or `ung_vien_khach_san` (only the 11 officially verified hotels promoted to `KHACHSAN` exist in live catalog).",
        }),
        ("data_import_batch81_1/datasets/hamos_images.jsonl", {
            "name": "hamos_images.jsonl (HAMOS Mendeley Hospitality Image Corpus)",
            "cats": ["H"],
            "origin": "Mendeley Data repository dataset HAMOS (`hamos_meta.json` DOI `10.17632/x46f4y4fpr.4`).",
            "source_url": "https://doi.org/10.17632/x46f4y4fpr.4 (PROVEN by `data_import_batch81_1/datasets/hamos_meta.json`)",
            "author_org": "HAMOS Dataset Authors (Mendeley Data)",
            "license": "CC BY 4.0 (PROVEN by `data_import_batch81_1/datasets/hamos_meta.json`)",
            "features": ["image_id", "hotel_id", "url", "original_caption", "category/tags"],
            "target": "N/A",
            "labels": "Image aspect/scene categories & captions (2,747 missing `original_caption`).",
            "outliers": "2,747 rows have empty/missing `original_caption`; offline reference corpus only (BC177 enforced 100% hotel-specific real photos in live `ANH_KHACHSAN` / `ANH_LOAI_PHONG`).",
            "country": "Vietnam / Multi-destination hospitality corpus",
            "currency": "N/A",
            "time_range": "Mendeley v4 release (staged 2026-11)",
            "prep": "JSONL line-by-line metadata archive; not used for ML model training.",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Never read by Flask `:5000` or Apache PHP runtime.",
        }),
        ("data_import_batch81_1/datasets/hamos_reviews.jsonl", {
            "name": "hamos_reviews.jsonl (HAMOS Mendeley Hospitality Reviews Corpus)",
            "cats": ["H"],
            "origin": "Mendeley Data repository dataset HAMOS (DOI `10.17632/x46f4y4fpr.4`).",
            "source_url": "https://doi.org/10.17632/x46f4y4fpr.4 (PROVEN by `data_import_batch81_1/datasets/hamos_meta.json`)",
            "author_org": "HAMOS Dataset Authors (Mendeley Data)",
            "license": "CC BY 4.0 (PROVEN by `data_import_batch81_1/datasets/hamos_meta.json`)",
            "features": ["review text", "rating", "hotel reference", "aspect metadata (6 fields)"],
            "target": "N/A",
            "labels": "Review scores/aspects (not imported into live `DANHGIA` to prevent fabricated customer reviews).",
            "outliers": "Kept strictly offline; live `DANHGIA` has 0 active reviews on public hotels so no unverified third-party reviews pollute public hotel ratings.",
            "country": "Vietnam / Hospitality review corpus",
            "currency": "N/A",
            "time_range": "Mendeley v4 release (staged 2026-11)",
            "prep": "None (archived offline).",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Zero references in `BookingOne_AI` or `booking_khach_san`.",
        }),
        ("data_import_batch81_1/datasets/hamos_meta.json", {
            "name": "hamos_meta.json (HAMOS Mendeley Provenance & License Manifest)",
            "cats": ["H"],
            "origin": "Mendeley Data API metadata record for DOI `10.17632/x46f4y4fpr.4`.",
            "source_url": "https://doi.org/10.17632/x46f4y4fpr.4",
            "author_org": "Mendeley Data / HAMOS Authors",
            "license": "CC BY 4.0",
            "features": ["DOI, title, license, file manifest"],
            "target": "N/A",
            "labels": "N/A",
            "outliers": "None.",
            "country": "Global / Vietnam",
            "currency": "N/A",
            "time_range": "Static metadata snapshot",
            "prep": "N/A",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Offline provenance record only.",
        }),
        ("data_import_batch81_1/datasets/wikidata_vn_hotels.json", {
            "name": "wikidata_vn_hotels.json (Wikidata Vietnam Hotels SPARQL Extract)",
            "cats": ["H"],
            "origin": "Wikidata SPARQL query extract of 36 hotels in Vietnam (Batch 81.1).",
            "source_url": "https://www.wikidata.org/ (Wikidata entity URIs embedded per record)",
            "author_org": "Wikidata Contributors / Wikimedia Foundation",
            "license": "UNVERIFIED locally (no local Wikidata license file; upstream Wikidata structured data is CC0 1.0)",
            "features": ["wikidata entity URI", "hotel label", "coordinates", "administrative territory"],
            "target": "N/A",
            "labels": "N/A",
            "outliers": "Sparse room/amenity detail (used only as entity/coordinate cross-reference during catalog curation).",
            "country": "Vietnam",
            "currency": "N/A",
            "time_range": "2026-11 snapshot",
            "prep": "Cross-referenced during Batch 81.1 import.",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Offline batch import file; never read at runtime.",
        }),
        ("data_import_batch81_1/datasets/osm_vn_hotels.json", {
            "name": "osm_vn_hotels.json (Empty OpenStreetMap Extract Placeholder)",
            "cats": ["H"],
            "origin": "Batch 81.1 empty JSON array `[]` (2 bytes).",
            "source_url": "UNVERIFIED (empty `[]` file)",
            "author_org": "BookingOne Batch 81.1 Script",
            "license": "UNVERIFIED (empty 2-byte `[]` file)",
            "features": [],
            "target": "N/A",
            "labels": "N/A",
            "outliers": "Empty array (`0` rows, `2` bytes).",
            "country": "Vietnam",
            "currency": "N/A",
            "time_range": "N/A",
            "prep": "N/A",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Empty offline file (`0` rows).",
        }),
        ("data_import_batch81_1/datasets/muongthanh_urls.json", {
            "name": "muongthanh_urls.json (Official Mường Thanh Hospitality URL Seed List)",
            "cats": ["A"],
            "origin": "Curated list of 34 official `muongthanh.com` property URLs for Batch 81.1 real hotel verification.",
            "source_url": "https://booking.muongthanh.com / https://muongthanh.com (34 official URLs inside JSON)",
            "author_org": "Mường Thanh Hospitality (curated by BookingOne Batch 81.1)",
            "license": "Publicly published official hotel directory facts (non-transactional `reference` catalog attribution)",
            "features": ["url", "slug/hotel identifier"],
            "target": "N/A",
            "labels": "N/A",
            "outliers": "None.",
            "country": "Vietnam",
            "currency": "N/A",
            "time_range": "2026-11 crawl seed",
            "prep": "Fed into official hotel metadata verification for `verified_muongthanh_batch.json`.",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Offline import seed JSON; runtime reads `KHACHSAN` from MariaDB.",
        }),
        ("data_import_batch81_1/verified_muongthanh_batch.json", {
            "name": "verified_muongthanh_batch.json (59 Verified Official Mường Thanh Hotels Batch)",
            "cats": ["A", "B", "C"],
            "origin": "Structured official property & room metadata for 59 Mường Thanh hotels across Vietnam.",
            "source_url": "Official `*.muongthanh.com` property pages recorded per hotel item",
            "author_org": "Mường Thanh Hospitality (structured in Batch 81.1)",
            "license": "Public factual hotel directory metadata (stored with `Trang_Thai='reference'` & `Nguon_Du_Lieu` attribution)",
            "features": ["name", "province", "address", "coordinates", "stars", "official_url", "rooms", "amenities"],
            "target": "N/A",
            "labels": "Trang_Thai='reference' (real reference catalog)",
            "outliers": "Official pages often publish room area/beds without explicit numeric adult/child caps or daily OTA rates (leading to `CONDITIONAL_FIT` / `UNKNOWN_CAPACITY` in BC178 4-state model).",
            "country": "Vietnam",
            "currency": "VND (where reference rates exist)",
            "time_range": "2026-11 batch import",
            "prep": "Validated and imported into MariaDB `KHACHSAN` and `LOAI_PHONG`.",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Offline import batch file; live website queries MariaDB `KHACHSAN`/`LOAI_PHONG` directly.",
        }),
        ("data_import_batch78/bookingone_source_batch_78/hotel_candidates.csv", {
            "name": "hotel_candidates.csv (Batch 78 Curated Real Vietnam Hotel Candidates CSV)",
            "cats": ["A"],
            "origin": "Batch 78 curated real Vietnamese hotel import table (14 properties).",
            "source_url": "Official hotel URLs recorded in `sources_audit.csv` / `hotel_candidates.json`",
            "author_org": "BookingOne Batch 78 Data Curation",
            "license": "Public factual directory metadata (documented in `sources_audit.csv`)",
            "features": ["hotel_name", "city", "stars", "address", "lat", "lng", "official_website"],
            "target": "N/A",
            "labels": "Reference hotel import records",
            "outliers": "None.",
            "country": "Vietnam",
            "currency": "N/A",
            "time_range": "2026-11 Batch 78",
            "prep": "Imported into MariaDB `KHACHSAN`.",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Offline Batch 78 import CSV.",
        }),
        ("data_import_batch78/bookingone_source_batch_78/hotel_candidates.json", {
            "name": "hotel_candidates.json (Batch 78 Curated Real Vietnam Hotel Candidates JSON)",
            "cats": ["A"],
            "origin": "JSON counterpart of Batch 78 curated real Vietnamese hotels (14 properties).",
            "source_url": "Official hotel URLs recorded per entry",
            "author_org": "BookingOne Batch 78 Data Curation",
            "license": "Public factual directory metadata",
            "features": ["hotel_name", "city", "stars", "address", "coordinates", "amenities", "images"],
            "target": "N/A",
            "labels": "Reference hotel import records",
            "outliers": "None.",
            "country": "Vietnam",
            "currency": "N/A",
            "time_range": "2026-11 Batch 78",
            "prep": "Imported into MariaDB `KHACHSAN`.",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Offline Batch 78 import JSON.",
        }),
        ("data_import_batch78/bookingone_source_batch_78/sources_audit.csv", {
            "name": "sources_audit.csv (Batch 78 Data Source License & Attribution Audit Table)",
            "cats": ["A", "H"],
            "origin": "Batch 78 provenance audit CSV cataloging 8 upstream sources and license rules.",
            "source_url": "Upstream URLs listed inside CSV rows",
            "author_org": "BookingOne Batch 78 Governance",
            "license": "Internal provenance governance manifest",
            "features": ["source_name", "url", "license_type", "allowed_usage", "verification_status"],
            "target": "N/A",
            "labels": "Governance approval flags",
            "outliers": "None.",
            "country": "Vietnam",
            "currency": "N/A",
            "time_range": "2026-11 Batch 78",
            "prep": "N/A",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Offline governance CSV.",
        }),
        ("booking_khach_san/assets/images/IMAGE_LICENSES.json", {
            "name": "IMAGE_LICENSES.json (1,865 Governed Hotel & Room Image Provenance Manifest)",
            "cats": ["A"],
            "origin": "BC177 image provenance & SHA-256 governance ledger covering 1,865 real hotel/room photos.",
            "source_url": "Per-image source URLs & Wikimedia/Commons/Official domain attributions recorded inside JSON",
            "author_org": "BookingOne BC177 Media Governance",
            "license": "Per-image documented license (Wikimedia CC BY / CC BY-SA / CC0 / Official hotel media attribution)",
            "row_count_override": 1865,
            "features": ["file_path", "sha256", "hotel_id", "source_url", "author", "license"],
            "target": "N/A",
            "labels": "Verification status per image",
            "outliers": "0 stock/Unsplash cross-hotel reuse placeholders remaining after BC177 purge.",
            "country": "Vietnam",
            "currency": "N/A",
            "time_range": "2026-12-06..2026-12-07 (BC177/BC178)",
            "prep": "SHA-256 deduplication and license verification.",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Governance manifest for static image assets; not queried by Python AI or PHP SQL runtime.",
        }),
        ("BookingOne_AI/tests/bc176_human_relevance_rubric.json", {
            "name": "bc176_human_relevance_rubric.json (S01..S17 Agent-Authored Domain Rubric — Mislabeled Filename in BC176)",
            "cats": ["J", "K", "N"],
            "origin": "Agent-authored 17-scenario recommendation evaluation rubric created in BC176 (2026-12-06); filename said `human_relevance_rubric` though authored by AI engineering agent, transparently relabeled in BC177 (`bc177_domain_rule_benchmark.json`).",
            "source_url": "NONE (internal agent-created test specification)",
            "author_org": "BookingOne BC176 Engineering Agent (NOT an external human user study!)",
            "license": "Internal Academic Test Suite",
            "row_count_override": 17,
            "features": ["17 scenario queries (`S01..S17`): city, guests, budget, amenities, landmark, beds, trip_type"],
            "target": "Graded relevance expectations (0..3) & hard constraint rules",
            "labels": "Agent-defined domain-rule relevance grades (`S01..S17`)",
            "outliers": "FORENSIC CAVEAT: Despite filename `human_relevance_rubric`, 0 independent human annotators participated; relabeled in BC177 to `domain_rule_specification_benchmark`.",
            "country": "Vietnam",
            "currency": "VND",
            "time_range": "2026-12-06 (BC176)",
            "prep": "JSON test specification consumed by `tests/eval_bc176_ai_quality.py`.",
            "split": "Evaluation benchmark only (17 scenarios; tuned against during BC176 development).",
            "algos": ["Evaluates deterministic HybridRoomRecommender, Branch-and-Bound ComboSolver, ServiceRecommender"],
            "models": [],
            "live": False,
            "live_proof": "Read only by offline evaluation script `BookingOne_AI/tests/eval_bc176_ai_quality.py`.",
        }),
        ("BookingOne_AI/tests/bc177_domain_rule_benchmark.json", {
            "name": "bc177_domain_rule_benchmark.json (S01..S23 Agent-Authored Domain Rule Benchmark)",
            "cats": ["J", "K", "N"],
            "origin": "Expanded 23-scenario (`S01..S23`) agent-authored domain rule specification benchmark created in BC177 with honest provenance metadata (`author_type: 'agent_authored_domain_rule_spec'`).",
            "source_url": "NONE (internal agent-created benchmark)",
            "author_org": "BookingOne BC177 Engineering Agent",
            "license": "Internal Academic Test Suite",
            "row_count_override": 23,
            "features": ["23 structured recommendation scenarios (`S01..S23`) covering single-room, multi-room, landmarks, beds, amenities, services, and zero-match relaxation"],
            "target": "Expected hard-constraint compliance & graded domain-rule relevance",
            "labels": "23 scenario definitions (`S01..S23`)",
            "outliers": "Development benchmark used during BC177-BC178 tuning (NOT an untouched blind holdout).",
            "country": "Vietnam",
            "currency": "VND",
            "time_range": "2026-12-07 (BC177)",
            "prep": "Consumed by `tests/eval_bc177_ai_quality.py` and `tests/eval_bc178_ai_quality.py`.",
            "split": "23-scenario dev/regression benchmark (paired with separate 14-scenario holdout `H01..H14` in BC178).",
            "algos": ["Evaluates deterministic HybridRoomRecommender, Branch-and-Bound ComboSolver, ServiceRecommender"],
            "models": [],
            "live": False,
            "live_proof": "Offline test benchmark only; never read by live runtime.",
        }),
        ("BookingOne_AI/tests/bc178_holdout_scenarios.json", {
            "name": "bc178_holdout_scenarios.json (H01..H14 Agent-Authored 4-State Holdout Scenarios)",
            "cats": ["J", "K", "N"],
            "origin": "14 holdout scenarios (`H01..H14`) authored in BC178 to test 4-state capacity (`EXPLICIT_FIT`, `CONDITIONAL_FIT`, `UNKNOWN_CAPACITY`, `EXPLICIT_REJECT`), multi-room combos, landmarks, services, and impossible zero-match relaxation.",
            "source_url": "NONE (internal agent-created holdout suite)",
            "author_org": "BookingOne BC178 Engineering Agent",
            "license": "Internal Academic Test Suite",
            "row_count_override": 14,
            "features": ["14 holdout query payloads (`H01..H14`) + expected constraint & 4-state assertions"],
            "target": "Expected 4-state eligibility, CSR=1.0, zero-result accuracy, and graded relevance",
            "labels": "14 scenario specifications (`H01..H14`)",
            "outliers": "FORENSIC NOTE: Agent-authored specification (not real user logs); scenario `H07` (impossible zero-match query) was profiled via `cProfile` during BC178 Wave 3C to optimize counterfactual relaxation latency (24.68x speedup without altering ranking scores).",
            "country": "Vietnam",
            "currency": "VND",
            "time_range": "2026-12-07 (BC178)",
            "prep": "Consumed by `tests/eval_bc178_ai_quality.py`.",
            "split": "14-scenario holdout evaluation set (`H01..H14`).",
            "algos": ["Evaluates deterministic 4-state HybridRoomRecommender, ComboSolver, ServiceRecommender"],
            "models": [],
            "live": False,
            "live_proof": "Offline evaluation suite only; zero runtime usage.",
        }),
        ("BookingOne_AI/outputs/report_82_8_cases.json", {
            "name": "report_82_8_cases.json (Legacy v82.8 8-Case Consultation Smoke Test Output)",
            "cats": ["J", "N"],
            "origin": "Historical v82.8 8-case smoke evaluation output JSON.",
            "source_url": "NONE (internal historical test output)",
            "author_org": "BookingOne AI Team (v82.8)",
            "license": "Internal Academic Artifact",
            "row_count_override": 8,
            "features": ["8 synthetic consultation test cases"],
            "target": "Top-K recommended room outputs",
            "labels": "Rule satisfaction checks",
            "outliers": "Pre-BC178 historical snapshot.",
            "country": "Vietnam",
            "currency": "VND",
            "time_range": "2026-11 (v82.8)",
            "prep": "N/A",
            "split": "8 test cases",
            "algos": ["Legacy Content/Hybrid Recommender"],
            "models": [],
            "live": False,
            "live_proof": "Static historical report JSON in `BookingOne_AI/outputs/`.",
        }),
        ("BookingOne_AI/models/bookingone_price_metrics.json", {
            "name": "bookingone_price_metrics.json (Phase 1 Legacy EUR Random Forest vs Mean Metrics)",
            "cats": ["N"],
            "origin": "Generated by `src/huan_luyen_mo_hinh_gia.py` on 2026-10-27.",
            "source_url": "NONE (internal training metrics output)",
            "author_org": "BookingOne AI Team",
            "license": "Internal Academic Artifact",
            "features": ["17 Portugal EUR features list + MAE/RMSE/R2 for RandomForest & DummyRegressor"],
            "target": "Model evaluation metrics (EUR)",
            "labels": "N/A",
            "outliers": "Metrics reflect non-chronological random 80/20 split (`R2=0.8139`, temporal leakage).",
            "country": "Portugal",
            "currency": "EUR",
            "time_range": "2026-10-27",
            "prep": "N/A",
            "split": "69,894 train / 17,474 test (random 80/20)",
            "algos": ["DummyRegressor(mean)", "RandomForestRegressor"],
            "models": ["models/baseline_model.joblib", "models/bookingone_price_model.joblib"],
            "live": False,
            "live_proof": "Never read by `src/api_goi_y.py` or PHP runtime.",
        }),
        ("BookingOne_AI/outputs/report_82_7/data_quality_report_v82_7.json", {
            "name": "data_quality_report_v82_7.json (v82.7 Kaggle EUR Data Cleaning & Leakage Audit)",
            "cats": ["N"],
            "origin": "Generated by `src/pipeline_827_audit_train.py` on 2026-11-21.",
            "source_url": "NONE",
            "author_org": "BookingOne AI Team",
            "license": "Internal Academic Artifact",
            "features": ["SHA-256 hashes, missing counts, duplicate counts, outlier removal counts, excluded leakage columns"],
            "target": "Data quality audit metrics",
            "labels": "N/A",
            "outliers": "Documents 2,209 removed invalid/extreme rows and 40,165 exact duplicate rows.",
            "country": "Portugal",
            "currency": "EUR",
            "time_range": "2015-07-01..2017-08-31",
            "prep": "N/A",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Offline report artifact.",
        }),
        ("BookingOne_AI/outputs/report_82_7/training_metrics_v82_7.json", {
            "name": "training_metrics_v82_7.json (v82.7 Chronological EUR ADR Model Metrics)",
            "cats": ["N"],
            "origin": "Generated by `src/pipeline_827_audit_train.py` on 2026-11-21.",
            "source_url": "NONE",
            "author_org": "BookingOne AI Team",
            "license": "Internal Academic Artifact",
            "features": ["Train/Val/Test MAE, RMSE, R2, latency for Dummy, RandomForest, HistGradientBoosting"],
            "target": "EUR ADR evaluation metrics",
            "labels": "N/A",
            "outliers": "Exposes Dummy Test R2 = -0.7834 due to Summer 2017 seasonal ADR surge.",
            "country": "Portugal",
            "currency": "EUR",
            "time_range": "2015-07-01..2017-08-31",
            "prep": "N/A",
            "split": "Chronological 70/15/15 (82,026 / 17,577 / 17,578)",
            "algos": ["DummyRegressor", "RandomForestRegressor", "HistGradientBoostingRegressor"],
            "models": ["models/v82_7/adr_baseline_mean_v82_7.joblib", "models/v82_7/adr_random_forest_v82_7.joblib", "models/v82_7/adr_hist_gradient_boosting_v82_7.joblib"],
            "live": False,
            "live_proof": "Offline report artifact.",
        }),
        ("BookingOne_AI/outputs/report_82_7/model_comparison_v82_7.csv", {
            "name": "model_comparison_v82_7.csv (v82.7 3-Model Test Summary Table)",
            "cats": ["N"],
            "origin": "Generated by `src/pipeline_827_audit_train.py`.",
            "source_url": "NONE",
            "author_org": "BookingOne AI Team",
            "license": "Internal Academic Artifact",
            "features": ["model", "mae_eur", "rmse_eur", "r2", "inference_seconds_total", "inference_ms_per_row", "train_seconds", "r2_gap"],
            "target": "Test comparison table",
            "labels": "3 model rows",
            "outliers": "None.",
            "country": "Portugal",
            "currency": "EUR",
            "time_range": "2026-11-21",
            "prep": "N/A",
            "split": "Test split summary (17,578 rows)",
            "algos": ["DummyRegressor", "RandomForestRegressor", "HistGradientBoostingRegressor"],
            "models": ["models/v82_7/*.joblib"],
            "live": False,
            "live_proof": "Offline CSV table.",
        }),
        ("BookingOne_AI/outputs/bc162_ml_benchmark.json", {
            "name": "bc162_ml_benchmark.json (BC162.1 4-Model EUR ADR Benchmark with XGBoost & Bootstrap CI95)",
            "cats": ["N"],
            "origin": "Generated by `src/benchmark_ml_bc162.py` on 2026-12-05T11:58:28+07:00.",
            "source_url": "NONE",
            "author_org": "BookingOne AI Team",
            "license": "Internal Academic Artifact",
            "features": ["Full Train/Val/Test metrics, MAPE, MedianAE, 500-bootstrap 95% CIs, City vs Resort breakdown"],
            "target": "EUR ADR regression benchmark",
            "labels": "N/A",
            "outliers": "Documents 2 shared boundary dates (later tightened to 0 in BC174).",
            "country": "Portugal",
            "currency": "EUR",
            "time_range": "2015-07-01..2017-08-31",
            "prep": "N/A",
            "split": "Chronological 70/15/15 (82,026 / 17,577 / 17,578)",
            "algos": ["DummyRegressor", "RandomForestRegressor", "HistGradientBoostingRegressor", "XGBRegressor"],
            "models": ["models/v162/adr_xgboost_bc162.joblib"],
            "live": False,
            "live_proof": "Offline benchmark report JSON.",
        }),
        ("BookingOne_AI/outputs/bc162_ml_benchmark.csv", {
            "name": "bc162_ml_benchmark.csv (BC162.1 4-Model Tabular Summary CSV)",
            "cats": ["N"],
            "origin": "Generated by `src/benchmark_ml_bc162.py` on 2026-12-05.",
            "source_url": "NONE",
            "author_org": "BookingOne AI Team",
            "license": "Internal Academic Artifact",
            "features": ["model", "val_mae_eur", "test_mae_eur", "test_rmse_eur", "test_r2", "test_mape_percent", "train_seconds"],
            "target": "Tabular benchmark summary",
            "labels": "4 model rows",
            "outliers": "None.",
            "country": "Portugal",
            "currency": "EUR",
            "time_range": "2026-12-05",
            "prep": "N/A",
            "split": "Chronological 70/15/15",
            "algos": ["DummyRegressor", "RandomForestRegressor", "HistGradientBoostingRegressor", "XGBRegressor"],
            "models": ["models/v162/adr_xgboost_bc162.joblib"],
            "live": False,
            "live_proof": "Offline summary CSV.",
        }),
        ("BookingOne_AI/outputs/bc162_recommendation_eval.json", {
            "name": "bc162_recommendation_eval.json (BC162 44-Query Track A/B Recommendation Evaluation)",
            "cats": ["K", "N"],
            "origin": "Generated by `src/eval_bc162_scientific.py` on 2026-12-05.",
            "source_url": "NONE",
            "author_org": "BookingOne AI Team",
            "license": "Internal Academic Artifact",
            "row_count_override": 44,
            "features": ["44 synthetic/scripted query evaluations comparing Random, Popularity, Price-Asc, Content-Based, Hybrid"],
            "target": "Precision@K, NDCG@K, CSR, Diversity, Coverage",
            "labels": "Rule-based synthetic relevance oracle",
            "outliers": "Pre-BC178 2-state catalog evaluation using scripted oracle.",
            "country": "Vietnam",
            "currency": "VND",
            "time_range": "2026-12-05",
            "prep": "N/A",
            "split": "44 evaluation queries",
            "algos": ["HybridRoomRecommender", "ContentBasedRoomRecommender"],
            "models": [],
            "live": False,
            "live_proof": "Offline evaluation artifact.",
        }),
        ("BookingOne_AI/outputs/recommendation_evaluation_metrics.json", {
            "name": "recommendation_evaluation_metrics.json (Legacy Recommender Metrics Snapshot)",
            "cats": ["K", "N"],
            "origin": "Generated by `src/danh_gia_he_tu_van.py`.",
            "source_url": "NONE",
            "author_org": "BookingOne AI Team",
            "license": "Internal Academic Artifact",
            "features": ["Precision@K, Recall@K, NDCG@K, HitRate, Coverage"],
            "target": "Offline recommender metrics",
            "labels": "Rule-derived relevance checks",
            "outliers": "Historical synthetic evaluation.",
            "country": "Vietnam",
            "currency": "VND",
            "time_range": "2026-11..2026-12",
            "prep": "N/A",
            "split": "Synthetic test scenarios",
            "algos": ["ContentBasedRoomRecommender", "HybridRoomRecommender", "ServiceRecommender"],
            "models": [],
            "live": False,
            "live_proof": "Offline evaluation JSON.",
        }),
        ("evidence/bc174/04_ml_map_catalog/ml_scientific_feasibility_experiment.json", {
            "name": "ml_scientific_feasibility_experiment.json (BC174 EUR Strict Split & VND Data-Leakage Forensic Proof)",
            "cats": ["N"],
            "origin": "BC174 Wave 1 (`WR-AI-010`) scientific feasibility & leakage experiment (2026-12-06T17:32:00+07:00).",
            "source_url": "NONE",
            "author_org": "BookingOne BC174 ML Audit",
            "license": "Internal Academic Forensic Evidence",
            "features": ["Experiment 1 (EUR strict 0-overlap split + Ridge + dedup XGBoost) & Experiment 2A/2B/2C (VND N=6 GroupKFold, N=136 hidden demo 1.00x/1.35x/1.85x proof, 368x flat-calendar R2=1.0 leakage proof)"],
            "target": "Scientific feasibility verdict for Vietnam VND ML deployment (`NO-GO / CHUA_DU_DU_LIEU`)",
            "labels": "N/A",
            "outliers": "Exposes 95.35% (41/43) deterministic 1.00x/1.35x/1.85x synthetic pricing on hidden `[Demo]` hotels and R2=1.0000 flat-calendar leakage.",
            "country": "Portugal (Exp 1) & Vietnam (Exp 2)",
            "currency": "EUR & VND",
            "time_range": "2026-12-06",
            "prep": "Read-only in-memory GroupKFold & strict date split.",
            "split": "Exp 1: 81,973 / 17,476 / 17,732; Exp 2A: GroupKFold(4) on N=6; Exp 2B: GroupKFold(5) on N=136.",
            "algos": ["DummyRegressor", "Ridge(alpha=10)", "RandomForestRegressor", "HistGradientBoostingRegressor", "XGBRegressor"],
            "models": ["NONE persisted (strict read-only experiment)"],
            "live": False,
            "live_proof": "Evidence JSON in `evidence/bc174/`; never read at runtime.",
        }),
        ("evidence/bc178/07_wave2_impl/W2_AI_4STATE_EVAL_BC178.json", {
            "name": "W2_AI_4STATE_EVAL_BC178.json (BC178 Wave 2 4-State Parity [7,578 cases] + S01..S23 + H01..H14 Evaluation)",
            "cats": ["N"],
            "origin": "Generated by `BookingOne_AI/tests/eval_bc178_ai_quality.py` on 2026-12-07.",
            "source_url": "NONE",
            "author_org": "BookingOne BC178 Wave 2 Verification",
            "license": "Internal Academic Forensic Evidence",
            "features": ["7,578 PHP-Python 4-state parity checks, S01..S23 benchmark metrics, H01..H14 holdout metrics, 5x stability, 3-tier latency"],
            "target": "4-state recommender verification report",
            "labels": "Agent-authored domain benchmark & holdout checks",
            "outliers": "Documents 0 human user studies (`human_user_study_conducted: false`).",
            "country": "Vietnam",
            "currency": "VND",
            "time_range": "2026-12-07",
            "prep": "N/A",
            "split": "23 dev benchmark scenarios + 14 holdout scenarios + 7,578 exhaustive room-guest parity pairs",
            "algos": ["4-State HybridRoomRecommender", "Branch-and-Bound ComboSolver", "ServiceRecommender"],
            "models": [],
            "live": False,
            "live_proof": "Offline BC178 evidence JSON.",
        }),
    ]

    for rel_csv in sorted(glob.glob(os.path.join(ROOT, "docs", "thesis_final", "**", "*.csv"), recursive=True)):
        rel_norm = os.path.relpath(rel_csv, ROOT).replace("\\", "/")
        FILE_CATALOG.append((rel_norm, {
            "name": f"{os.path.basename(rel_norm)} (Thesis Report Export Table)",
            "cats": ["N"],
            "origin": f"Derived summary CSV table for thesis documentation (`{rel_norm}`).",
            "source_url": "NONE (derived from local BookingOne benchmark/audit JSONs)",
            "author_org": "BookingOne Thesis Documentation",
            "license": "Internal Academic Thesis Table",
            "features": ["Tabular thesis summary columns"],
            "target": "Thesis reporting table",
            "labels": "Summary rows",
            "outliers": "Static thesis snapshot table; must be interpreted alongside BC178A forensic caveats.",
            "country": "Vietnam / Portugal (per table scope)",
            "currency": "EUR / VND (per table scope)",
            "time_range": "2026-12 thesis export",
            "prep": "Aggregated from experiment outputs.",
            "split": "N/A",
            "algos": [],
            "models": [],
            "live": False,
            "live_proof": "Documentation CSV inside `docs/thesis_final/`; never read by runtime code.",
        }))

    file_entries = [build_file_entry(rel, meta) for rel, meta in FILE_CATALOG]

    def build_db_group(gid, name, cats, tables, origin, license_str, features, target, labels, dups, outliers, currency, time_range, prep, live, live_proof):
        tot_rows = sum(db_meta[t]["row_count"] for t in tables)
        tot_cols = sum(db_meta[t]["col_count"] for t in tables)
        tot_bytes = sum(db_meta[t]["size_bytes"] for t in tables)
        schemas = {
            t: {
                "row_count": db_meta[t]["row_count"],
                "col_count": db_meta[t]["col_count"],
                "size_bytes": db_meta[t]["size_bytes"],
                "columns": db_meta[t]["schema"],
            }
            for t in tables
        }
        missing = {t: db_meta[t]["missing"] for t in tables if db_meta[t]["missing"]}
        schema_hash = hashlib.sha256(
            json.dumps(schemas, sort_keys=True, ensure_ascii=False).encode("utf-8")
        ).hexdigest()
        return {
            "group_id": gid,
            "name": name,
            "data_categories_A_to_N": cats,
            "path": f"mariadb://127.0.0.1:3306/ql_datphongkhachsan/{{{','.join(tables)}}}",
            "sha256": f"live_mariadb_table_group_schema_and_count_sha256:{schema_hash}",
            "origin": origin,
            "source_url": "Official Vietnamese hotel websites stored per row in `KHACHSAN.Website_Chinh_Thuc` / `LOAI_PHONG.URL_Nguon_Chinh_Thuc` for verified `reference` records; internal QA/seed for operational `active` (`KS #1..#4`) and hidden `[Demo]` (`KS #5..#50`).",
            "author_org": "BookingOne System / Official Hotel Websites (for verified reference catalog)",
            "license": license_str,
            "collection_date": "2026-10 to 2026-12-07 (BC1..BC178)",
            "row_count": tot_rows,
            "per_table_row_counts": {t: db_meta[t]["row_count"] for t in tables},
            "col_count": tot_cols,
            "size_bytes": tot_bytes,
            "schema_columns_and_types": schemas,
            "features": features,
            "target": target,
            "labels": labels,
            "missing_values_per_col": missing,
            "duplicate_rows": dups,
            "outliers_anomalies": outliers,
            "country": "Vietnam",
            "currency": currency,
            "time_range": time_range,
            "preprocessing_steps": prep,
            "train_val_test_split": "NONE — live operational/reference relational tables (never used to auto-train any deployed ML model).",
            "algorithms_trained": [],
            "models_produced": [],
            "used_in_live_website_runtime": live,
            "used_in_live_website_runtime_proof": live_proof,
        }

    db_entries = [
        build_db_group(
            "MARIADB_GROUP_01_HOTELS_MEDIA_REVIEWS",
            "MariaDB Hotel Master, Media & Reviews Group (KHACHSAN, ANH_KHACHSAN, ANH_LOAI_PHONG, quan_tri_ban_quyen_anh, DANHGIA)",
            ["A", "I", "L"],
            ["KHACHSAN", "ANH_KHACHSAN", "ANH_LOAI_PHONG", "quan_tri_ban_quyen_anh", "DANHGIA"],
            "292 real Vietnamese `reference` hotels (official web/Wikidata/Batch78/81.1/BC177-178) + 4 public operational `active` QA hotels (`KS #1..#4`) + 46 hidden `[Demo]` seed hotels (`An_Danh_Muc_Chinh=1`) + 21 hidden reference + 11 pending/inactive.",
            "Public factual hotel directory metadata with `Nguon_Du_Lieu` attribution for 292 `reference` hotels; internal thesis QA/demo data for `KS #1..#50`.",
            ["Ten_Khach_San", "Ten_Tinh_Thanh", "Quan_Huyen", "So_Sao", "Loai_Hinh", "Vi_Do", "Kinh_Do", "Toa_Do_Uoc_Luong", "Khoang_Cach_Trung_Tam_Km", "Diem_Danh_Gia_TB", "Trang_Thai", "An_Danh_Muc_Chinh"],
            "Hotel candidate pool for search & recommendation",
            "Visibility & status partition: 296 public (`An_Danh_Muc_Chinh=0`: 4 `active` + 292 `reference`), 46 hidden demo (`An_Danh_Muc_Chinh=1, active`), 21 hidden `reference`, 11 `pending`/`inactive`.",
            {"KHACHSAN_duplicate_slugs": 0, "KHACHSAN_duplicate_name_city_pairs": 0},
            "45 of 292 public `reference` hotels have 0 rooms in `LOAI_PHONG` (directory-only listings, excluded from room-level recommendations); 13 roomed public hotels have `Toa_Do_Uoc_Luong=1` (province/ward centroid coordinates, guarded from exact walking-distance badges); `DANHGIA` has 120 rows total = 118 on hidden demo hotels + 2 `hidden` on public hotels = 0 active customer reviews on public hotels!",
            "N/A",
            "2026-10..2026-12-07",
            "Live SQL filters `ks.An_Danh_Muc_Chinh = 0` and `ks.Trang_Thai IN ('active', 'reference')`, quarantining all 46 hidden `[Demo]` hotels.",
            True,
            "Queried LIVE via SQL (`load_bookingone_catalog_from_mysql` in `src/goi_y_theo_noi_dung.py`) on `POST /api/recommendations` (`src/api_goi_y.py:1515-1997`), `GET /api/price-model-status` (`src/api_goi_y.py:1999-2193`), and PHP `tim-kiem.php` / `chi-tiet-khach-san.php` / `goi-y-khach-san.php` (`ANH_KHACHSAN` & `ANH_LOAI_PHONG` rendered by PHP UI).",
        ),
        build_db_group(
            "MARIADB_GROUP_02_ROOMS_AND_BEDS",
            "MariaDB Room Catalog & Structured Bed Configuration Group (LOAI_PHONG, loai_phong_giuong, loai_giuong_chuan)",
            ["B", "D", "I", "K", "L"],
            ["LOAI_PHONG", "loai_phong_giuong", "loai_giuong_chuan"],
            "744 `verified_official` rooms + 294 `illustrative_research` rooms + 83 `legacy_unverified` (`cho_xac_minh`) rooms + 12 `qa_scenario` (`mo_ban` on `KS #1..#4`, incl. 6 BC176 `LP #605..#610`) + 130 hidden demo `tam_dung` rooms = 1,263 rooms; 1,527 structured bed rows across 1,136 rooms; 7 canonical bed types.",
            "Official hotel room specifications (`verified_official`, 744 rows) separated from internal `illustrative_research` (294), `qa_scenario` (12), `legacy_unverified` (83), and hidden demo (130).",
            ["Dien_Tich_M2", "So_Khach_Toi_Da", "So_Nguoi_Lon_Toi_Da", "So_Tre_Em_Toi_Da", "Cau_Hinh_Giuong_Chuan", "Gia_Tham_Khao_VND", "Trang_Thai_Kinh_Doanh", "Nguon_Du_Lieu_Phong", "ma_loai_giuong", "so_luong", "nhom_phuong_an"],
            "4-state capacity eligibility (`EXPLICIT_FIT`, `CONDITIONAL_FIT`, `UNKNOWN_CAPACITY`, `EXPLICIT_REJECT`) & bed matching",
            "4-State pools across 1,263 rooms: 758 explicit adult>0, 247 conditional (adult IS NULL AND total>0), 258 unknown (both NULL). By business status: 12 `mo_ban`, 1,038 `tham_khao`, 83 `cho_xac_minh`, 130 `tam_dung`.",
            {"LOAI_PHONG_duplicate_primary_keys": 0},
            "505 `verified_official` rooms have NULL `So_Nguoi_Lon_Toi_Da` and 301 have NULL `So_Khach_Toi_Da` (official hotel websites omit numeric occupancy caps — handled honestly via BC178 4-state `CONDITIONAL_FIT` [-0.08 penalty] and `UNKNOWN_CAPACITY` [-0.20 penalty + non-bookable warning]); 127 rooms have no `loai_phong_giuong` rows; only 62 rooms across 13 reference hotels populate `Gia_Tham_Khao_VND` (650k..10M VND).",
            "VND (`Gia_Tham_Khao_VND` on 62 reference rooms)",
            "2026-10..2026-12-07 (BC178 +137 rooms)",
            "Joined with `loai_phong_giuong` OR-group (`nhom_phuong_an`) bed matching and 4-state capacity classification synchronously in Python (`api_goi_y.py`, `bo_giai_to_hop_phong.py`) and PHP (`includes/capacity-fit-functions.php`).",
            True,
            "Queried LIVE on every `POST /api/recommendations` (alias `/api/recommend`) call (`src/api_goi_y.py:1515-1997`, `src/goi_y_theo_noi_dung.py`, `src/bo_giai_to_hop_phong.py`) and PHP `tim-kiem.php`, `chi-tiet-khach-san.php`, `goi-y-khach-san.php`, `dat-phong.php`.",
        ),
        build_db_group(
            "MARIADB_GROUP_03_AMENITIES_SERVICES_LANDMARKS",
            "MariaDB Amenities, Ancillary Services & Tourist Landmarks Group (TIENNGHI, KHACHSAN_TIENNGHI, LOAI_PHONG_TIENNGHI, DICHVU, KHACHSAN_DICHVU, LOAI_PHONG_DICHVU, dia_danh_du_lich, tinh_thanh)",
            ["C"],
            ["TIENNGHI", "KHACHSAN_TIENNGHI", "LOAI_PHONG_TIENNGHI", "DICHVU", "KHACHSAN_DICHVU", "LOAI_PHONG_DICHVU", "dia_danh_du_lich", "tinh_thanh"],
            "32 canonical amenities (20 hotel + 12 room), 1,490 hotel-amenity links (246 hotels), 4,002 room-amenity links (779 rooms), 46 services (37 verified), 423 hotel-service links (53 active `da_xac_minh` on public hotels), 2 room-included services (Suite `#96`), 41 verified Vietnam landmarks (`dia_danh_du_lich`), plus `tinh_thanh` destination metadata.",
            "Official hotel facility listings + verified Vietnam geographical landmark coordinates.",
            ["Ma_Tien_Nghi", "Ten_Tien_Nghi", "Nhom_Tien_Nghi", "Ma_Dich_Vu", "Gia_Dich_Vu", "Don_Vi_Tinh", "Bao_Gom_Trong_Gia_Phong", "vi_do", "kinh_do", "ban_kinh_goi_y_km"],
            "Content-Based Cosine Similarity feature vector, rule-based service recommendations, and Haversine landmark proximity",
            "Verified vs unverified service flags (`Trang_Thai_Xac_Minh='da_xac_minh'`).",
            {"duplicate_junction_keys": 0},
            "128 hotels (incl. 45 roomless) have 0 `KHACHSAN_TIENNGHI` rows; 484 rooms have 0 `LOAI_PHONG_TIENNGHI` rows; only 53 of 423 `KHACHSAN_DICHVU` rows are active+verified on public hotels (`370` unverified/demo rows strictly excluded by AI); note there is NO `DIA_DIEM_NOI_BAT` table in live DB — all 41 landmarks reside in `dia_danh_du_lich`.",
            "VND (for paid ancillary services in `DICHVU` / `KHACHSAN_DICHVU`)",
            "2026-10..2026-12-07",
            "Aggregated into binary amenity vectors for Cosine Similarity (`goi_y_theo_noi_dung.py`), Haversine distance to selected `dia_danh_du_lich` (`tinh_khoang_cach.py`), and verified hotel-scoped service scoring (`goi_y_dich_vu.py`).",
            True,
            "Queried LIVE by `POST /api/recommendations` (`src/api_goi_y.py:1515-1997`) and `POST /api/service-recommendations` (`src/api_goi_y.py:1175-1331`, `src/goi_y_dich_vu.py`) and PHP `tim-kiem.php`, `chi-tiet-khach-san.php`, `goi-y-khach-san.php`.",
        ),
        build_db_group(
            "MARIADB_GROUP_04_OPERATIONAL_PRICES_AND_PARTNER_MARKET",
            "MariaDB Nightly Operational Rate Calendar & Partner Market History Group (GIA_PHONG, LICH_SU_GIA_THI_TRUONG_DOI_TAC)",
            ["D", "I", "K", "L"],
            ["GIA_PHONG", "LICH_SU_GIA_THI_TRUONG_DOI_TAC"],
            "4,404 public operational QA flat-calendar rows across 12 `mo_ban` rooms on `KS #1..#4` (552 `admin_manual` + 1,662 `rolling_calendar` on `LP #1..#6` + 2,190 `bc176_qa_scenario` on `LP #605..#610`) + 130 hidden demo `legacy_seed` rows on `2026-05-01`; `LICH_SU_GIA_THI_TRUONG_DOI_TAC` = 0 rows.",
            "Internal thesis QA rate calendar (`KS #1..#4`) and quarantined legacy demo seed (`KS #5..#50`); `LICH_SU_GIA_THI_TRUONG_DOI_TAC` empty schema awaiting consented commercial partners.",
            ["Ma_Loai_Phong", "Ngay", "Gia_Moi_Dem", "Gia_Khuyen_Mai", "Nguon_Cap_Nhat"],
            "Authoritative deterministic nightly selling price (`COALESCE(Gia_Khuyen_Mai, Gia_Moi_Dem)`) for `mo_ban` rooms and Checkout",
            "Nguon_Cap_Nhat: `bc176_qa_scenario` (2,190), `rolling_calendar` (1,662), `admin_manual` (552), `legacy_seed` (130).",
            {"duplicate_room_date_keys": 0, "flat_calendar_repeated_room_price_rows_public": 4392},
            "ZERO TEMPORAL VARIATION: Each of the 12 public `mo_ban` rooms has 1 constant price across all 365-369 dates (10 distinct VND prices total: 429,030 to 4,200,000 VND); 292 public `reference` hotels have 0 `GIA_PHONG` rows; 130 hidden demo rows follow synthetic 1.00x/1.35x/1.85x ratios on single date 2026-05-01; `LICH_SU_GIA_THI_TRUONG_DOI_TAC` has 0 rows.",
            "VND",
            "2026-05-01 to 2027-12-06",
            "Averaged/summed deterministically over requested stay `[check_in, check_out)` in SQL/Python/PHP; hidden demo rows excluded via `ks.An_Danh_Muc_Chinh = 0`.",
            True,
            "Queried LIVE as authoritative price source (`checkout_price_source='mysql_gia_phong'`) by `POST /api/recommendations`, `GET /api/price-model-status`, and PHP `tim-kiem.php`, `chi-tiet-khach-san.php`, `dat-phong.php`, `xu-ly-dat-phong.php`.",
        ),
        build_db_group(
            "MARIADB_GROUP_05_INVENTORY_STOCK",
            "MariaDB Daily Room Inventory & Stock Group (PHONG_TON)",
            ["E", "I", "L"],
            ["PHONG_TON"],
            "27,914 daily inventory rows: 4,502 public operational `mo_ban` rows (12 rooms on `KS #1..#4`, `2026-05-20..2027-12-06`) + 23,412 hidden demo `tam_dung` rows (130 rooms on `KS #5..#50`, `2026-05-11..2027-05-17`).",
            "Internal thesis operational QA & quarantined demo inventory ledger.",
            ["Ma_Loai_Phong", "Ngay", "Tong_So_Phong", "So_Phong_Da_Dat", "So_Phong_Tam_Giu", "So_Phong_Khoa_Tam", "So_Phong_Con_Trong"],
            "Hard availability constraint (`min_available_rooms >= rooms_needed`) over `[check_in, check_out)`",
            "Operational (`mo_ban`: 4,502 rows) vs quarantined demo (`tam_dung`: 23,412 rows).",
            {"duplicate_room_date_keys": 0},
            "292 public `reference` hotels (`tham_khao`) have 0 `PHONG_TON` rows (non-bookable reference listings routed to consultation/inquiry flow, never direct instant checkout).",
            "N/A",
            "2026-05-11 to 2027-12-06",
            "Computes `MIN(So_Phong_Con_Trong)` across stay nights plus `#96` 2-way late-checkout turnaround conflict deduction from active `DATPHONG`.",
            True,
            "Queried LIVE by `POST /api/recommendations` (`src/api_goi_y.py:1515-1997`), `POST /api/room-availability` (`src/api_goi_y.py:1333-1513`), and PHP search/checkout availability checks.",
        ),
        build_db_group(
            "MARIADB_GROUP_06_BOOKINGS_PAYMENTS_AND_REQUESTS",
            "MariaDB Transactional Bookings, Payments & Reference Requests Group (DATPHONG, DATPHONG_PHONG, DATPHONG_GIA_PHONG, DATPHONG_DICHVU, THANHTOAN, yeu_cau_dat_phong, yeu_cau_dat_phong_dichvu)",
            ["D", "E", "I", "J", "L"],
            ["DATPHONG", "DATPHONG_PHONG", "DATPHONG_GIA_PHONG", "DATPHONG_DICHVU", "THANHTOAN", "yeu_cau_dat_phong", "yeu_cau_dat_phong_dichvu"],
            "140 `DATPHONG` orders (146 `DATPHONG_PHONG` lines, 48 `DATPHONG_GIA_PHONG` nightly snapshots, 14 `DATPHONG_DICHVU` service lines, 139 `THANHTOAN` rows): 110 `historical_demo` (`R73-DEMO` hidden seed) + 20 `sandbox` (VNPAY staging/QA) + 10 `internal_thesis` (`0` verified commercial production orders!).",
            "Internal QA, VNPAY Sandbox test, and quarantined historical demo transactions (ZERO real customer commercial payments).",
            ["Ngay_Nhan_Phong", "Ngay_Tra_Phong", "Tra_Phong_Muon_Luc", "Trang_Thai", "Trang_Thai_Thanh_Toan", "Moi_Truong_Du_Lieu", "Trang_Thai_Xac_Minh_Du_Lieu", "Don_Gia_1Dem"],
            "(1) Live late-checkout `#96` room-turnaround deduction; (2) `/api/price-model-status` live verified commercial paid row counter (`0`).",
            "Scope classification: `commercial_verified` = 0, `sandbox` = 20 orders, `internal_thesis` = 10 orders, `historical_demo` = 110 orders.",
            {"duplicate_booking_codes": 0},
            "ZERO (`0`) verified commercial paid bookings exist (`Moi_Truong_Du_Lieu='production' AND Trang_Thai_Xac_Minh_Du_Lieu='da_xac_minh'`). AI never uses past bookings for collaborative filtering or user profiling.",
            "VND",
            "2026-04-28 to 2027-02-15",
            "Filtered strictly to active in-house/confirmed bookings for `#96` physical room turnaround overlap and scope-classified in `/api/price-model-status`.",
            True,
            "Queried LIVE by `src/api_goi_y.py` ONLY for (a) `#96` late-checkout physical inventory overlap deduction and (b) `GET /api/price-model-status` live non-cancelled/commercial-paid audit counters (`DATPHONG_DICHVU` & `THANHTOAN` used by PHP booking/admin flows, NOT for collaborative filtering).",
        ),
        build_db_group(
            "MARIADB_GROUP_07_USER_BEHAVIORAL_HISTORY_NOT_USED_BY_AI",
            "MariaDB Behavioral History & Bookmarks Group — AUDITED & PROVEN NOT READ BY AI (KHACHSAN_DA_XEM, YEUTHICH_KHACHSAN)",
            ["F"],
            ["KHACHSAN_DA_XEM", "YEUTHICH_KHACHSAN"],
            "49 hotel view rows (`KHACHSAN_DA_XEM` across 7 QA/internal users & 36 hotels, `2026-09-20..2026-12-07`) and 3 wishlist rows (`YEUTHICH_KHACHSAN` across 2 users & 3 hotels).",
            "Internal QA session browsing/bookmark records (0 PII).",
            ["Ma_Nguoi_Dung", "Ma_Khach_San", "So_Lan_Xem", "Lan_Xem_Cuoi", "Ngay_Tao"],
            "NONE in AI (used only by PHP UI 'Recently Viewed' and 'Saved Hotels' widgets)",
            "Implicit view counts & explicit favorite bookmarks",
            {"duplicate_user_hotel_pairs": 0},
            "EXTREMELY SPARSE (49 views, 3 favorites across 14 QA accounts) AND 100% DISCONNECTED FROM AI: BookingOne AI performs ZERO collaborative filtering, ZERO behavioral re-ranking, and ZERO user-history personalization!",
            "N/A",
            "2026-09-20 to 2026-12-07",
            "NONE in AI.",
            False,
            "PROVEN NOT USED BY AI (`False` for AI/recommendation runtime): Exhaustive grep across `BookingOne_AI/**/*.py` and `booking_khach_san/includes/ai-recommendation-functions.php` yields ZERO (`0`) occurrences of `KHACHSAN_DA_XEM` or `YEUTHICH_KHACHSAN`, and Flask endpoints (`/api/recommendations`, `/api/room-availability`, `/api/service-recommendations`) do not even accept a `user_id` parameter. (Read only by standard PHP account UI pages `khach-san-yeu-thich.php` / `chi-tiet-khach-san.php`).",
        ),
        build_db_group(
            "MARIADB_GROUP_08_USERS_AND_STAGING_CANDIDATES_NOT_USED_BY_AI",
            "MariaDB User Accounts & ViHoRec Staging Candidates Group — PROVEN NOT READ BY AI (NGUOIDUNG, ung_vien_khach_san)",
            ["G", "H", "J"],
            ["NGUOIDUNG", "ung_vien_khach_san"],
            "`NGUOIDUNG`: 14 internal/QA accounts (2 admin, 2 hotel_admin, 1 operator, 9 customer; 0 real customer PII exported); `ung_vien_khach_san`: 560 staged ViHoRec rows (11 imported, 11 existing, 538 unverified).",
            "Internal QA accounts (`NGUOIDUNG`) + CC BY-NC 4.0 staged directory candidates (`ung_vien_khach_san`).",
            ["Vai_Tro", "Trang_Thai (NGUOIDUNG — PII columns never read by AI)", "ten_khach_san", "trang_thai_xac_minh (ung_vien_khach_san)"],
            "NONE in AI",
            "Account roles (`NGUOIDUNG`) and verification status (`ung_vien_khach_san`)",
            {"NGUOIDUNG_duplicate_emails": 0},
            "`bookingone_ai_ro` least-privilege DB user does not query `NGUOIDUNG` or `ung_vien_khach_san` in any AI endpoint; zero demographic or user-profile personalization exists.",
            "N/A",
            "2026-09 to 2026-12-07",
            "NONE in AI.",
            False,
            "PROVEN NOT USED BY AI (`False` for AI/ML runtime): Zero (`0`) occurrences of `NGUOIDUNG` or `ung_vien_khach_san` anywhere in `BookingOne_AI/**/*.py`.",
        ),
    ]

    REQUIRED_27 = [
        "name", "path", "sha256", "origin", "source_url", "author_org", "license",
        "collection_date", "row_count", "col_count", "size_bytes", "schema_columns_and_types",
        "features", "target", "labels", "missing_values_per_col", "duplicate_rows",
        "outliers_anomalies", "country", "currency", "time_range", "preprocessing_steps",
        "train_val_test_split", "algorithms_trained", "models_produced",
        "used_in_live_website_runtime", "used_in_live_website_runtime_proof",
    ]
    for e in file_entries + db_entries:
        for k in REQUIRED_27:
            assert k in e, f"Missing key {k} in {e.get('name')}"

    audit_doc = {
        "audit_id": "BC178A_SECTION_XIV_DATASET_AND_DATA_SOURCES_AUDIT",
        "agent_id": "bc178a-a2-dataset-ml",
        "agent_role": "Agent 02: Dataset & Machine Learning Auditor",
        "generated_at": datetime.now(TZ).isoformat(timespec="seconds"),
        "git_head": "c4923c3f2218b0a5ad9ae9c07932439c2ecf929e",
        "safety_and_read_only_compliance": {
            "product_code_or_datasets_modified": False,
            "database_writes": 0,
            "database_connection_mode": "SELECT-only via bookingone_ai_ro",
            "xlsx_files_found_in_workspace": len(xlsx_files),
            "pii_or_secrets_present": False,
        },
        "required_27_attribute_schema_verified": REQUIRED_27,
        "inventory_summary": {
            "total_dataset_and_artifact_files_audited": len(file_entries),
            "total_mariadb_table_groups_audited": len(db_entries),
            "total_mariadb_tables_covered": len(ALL_DB_TABLES),
            "xlsx_files_count": len(xlsx_files),
            "files_used_in_live_website_runtime_count": sum(
                1 for x in file_entries if x["used_in_live_website_runtime"]
            ),
            "files_used_in_live_website_runtime_list": [
                x["name"] for x in file_entries if x["used_in_live_website_runtime"]
            ],
            "mariadb_groups_used_in_live_ai_runtime_count": sum(
                1 for x in db_entries if x["used_in_live_website_runtime"]
            ),
            "mariadb_groups_excluded_from_ai_runtime_count": sum(
                1 for x in db_entries if not x["used_in_live_website_runtime"]
            ),
            "mysql_to_ml_model_synchronization_exists": False,
        },
        "forensic_deep_dive_bookingone_vnd_price_dataset_csv": {
            "path": os.path.join(ROOT, "BookingOne_AI", "data", "bookingone_vnd_price_dataset.csv"),
            "sha256": sha256_file(os.path.join(ROOT, "BookingOne_AI", "data", "bookingone_vnd_price_dataset.csv")),
            "size_bytes": 518117,
            "row_count": 2435,
            "col_count": 38,
            "generated_by_script": "BookingOne_AI/src/xay_dung_du_lieu_gia_vnd.py",
            "frozen_at": "2026-12-05T16:52:42+07:00 (BC164)",
            "verdict_what_is_inside": (
                "BOTH flat-cloned internal QA calendar rows AND hidden synthetic [Demo] seed rows — with ZERO (0) "
                "verified commercial paid transactions! Specifically, 90.43% (2,202 / 2,435 rows) are just 6 static "
                "QA room prices on KS #1..#4 flat-copied across 367 calendar days (367.0x inflation, 2,196 flat "
                "duplicates, 0 dates with seasonal/weekend variation), 9.32% (227 rows = 130 GIA_PHONG + 97 "
                "DATPHONG_PHONG) come from 46 quarantined hidden `[Demo]` hotels (KS #5..#50, An_Danh_Muc_Chinh=1) "
                "whose room rates follow a deterministic 1.00x/1.35x/1.85x synthetic multiplier formula on a single "
                "date (2026-05-01), and the remaining 0.25% (6 rows) are 3 VNPAY Sandbox test booking lines and 3 "
                "legacy unverified internal booking lines."
            ),
            "exact_6_segment_row_accounting_sum_2435": [
                {"segment": 1, "loai_nguon_gia": "GIA_PHONG", "la_du_lieu_demo": 0, "pham_vi": "internal_thesis", "nguon_cap_nhat": "admin_manual", "rows": 552, "forensic_meaning": "6 public operational QA rooms (LP #1..#6 on KS #1..#4) x 92 flat days — 6 static VND prices, 0 temporal variation."},
                {"segment": 2, "loai_nguon_gia": "GIA_PHONG", "la_du_lieu_demo": 0, "pham_vi": "internal_thesis", "nguon_cap_nhat": "rolling_calendar", "rows": 1650, "forensic_meaning": "Same 6 public QA rooms (LP #1..#6) x 275 flat rolling days. Segments 1+2 = 2,202 rows = 6 prices x 367 days (367.0x flat-calendar cloning!)."},
                {"segment": 3, "loai_nguon_gia": "GIA_PHONG", "la_du_lieu_demo": 1, "pham_vi": "historical_demo", "nguon_cap_nhat": "legacy_seed", "rows": 130, "forensic_meaning": "130 hidden demo rooms across 46 hidden [Demo] hotels (KS #5..#50, An_Danh_Muc_Chinh=1) on single date 2026-05-01; 95.35% (41/43 multi-room hotels) follow deterministic 1.00x/1.35x/1.85x synthetic formula."},
                {"segment": 4, "loai_nguon_gia": "DATPHONG_PHONG", "la_du_lieu_demo": 1, "pham_vi": "historical_demo", "nguon_cap_nhat": "r73_demo_orders", "rows": 97, "forensic_meaning": "97 non-cancelled booking room lines on hidden [Demo] hotels (58 da_thanh_toan, 19 dat_coc, 20 chua_thanh_toan)."},
                {"segment": 5, "loai_nguon_gia": "DATPHONG_PHONG", "la_du_lieu_demo": 0, "pham_vi": "sandbox", "nguon_cap_nhat": "vnpay_sandbox_staging", "rows": 3, "forensic_meaning": "3 VNPAY Sandbox staging test rows (1 confirmed deposit #427, 1 pending deposit #429, 1 unpaid)."},
                {"segment": 6, "loai_nguon_gia": "DATPHONG_PHONG", "la_du_lieu_demo": 0, "pham_vi": "internal_thesis", "nguon_cap_nhat": "legacy_internal_unverified", "rows": 3, "forensic_meaning": "3 legacy internal QA booking rows (1 legacy unverified paid #2 BK002, 2 unpaid)."},
                {"segment": 7, "loai_nguon_gia": "DATPHONG_PHONG", "la_du_lieu_demo": 0, "pham_vi": "commercial_verified", "nguon_cap_nhat": "production_verified", "rows": 0, "forensic_meaning": "ZERO (0) verified commercial paid rows (`0` VND)."},
            ],
            "cancelled_booking_rows_excluded_during_export": 27,
            "used_in_live_runtime": False,
        },
        "fourteen_data_categories_separation_A_to_N": {
            "A_real_hotel_data": {
                "category_code": "A",
                "title": "Real Hotel Data (Strictly Separated from Hidden Demo & Inactive Rows)",
                "exact_counts": {
                    "KHACHSAN_total_rows": 374,
                    "public_visible_total_An_Danh_Muc_Chinh_0": 296,
                    "public_real_reference_hotels": 292,
                    "public_real_reference_with_rooms": 247,
                    "public_real_reference_roomless_directory_only": 45,
                    "public_real_reference_with_estimated_centroid_coords_Toa_Do_Uoc_Luong_1": 13,
                    "public_operational_active_QA_hotels_KS_1_to_4": 4,
                    "quarantined_hidden_demo_hotels_An_Danh_Muc_Chinh_1_active": 46,
                    "quarantined_hidden_reference_hotels_An_Danh_Muc_Chinh_1_reference": 21,
                    "non_public_pending_or_inactive_hotels": 11,
                    "ANH_KHACHSAN_and_ANH_LOAI_PHONG_governed_photos_IMAGE_LICENSES": 1865,
                    "DANHGIA_active_reviews_on_public_hotels": 0,
                    "DANHGIA_hidden_or_demo_reviews_excluded": 120,
                },
                "ai_runtime_usage": "Live AI queries ONLY `An_Danh_Muc_Chinh=0 AND Trang_Thai IN ('active','reference')` having `>=1` eligible room in `LOAI_PHONG` (`251` roomed public hotels = `4` operational `active` + `247` real `reference`; the `45` roomless directory hotels cannot emit room cards).",
            },
            "B_room_and_bed_data": {
                "category_code": "B",
                "title": "Room & Structured Bed Configuration Data",
                "exact_counts": {
                    "LOAI_PHONG_total_rows": 1263,
                    "verified_official_tham_khao_rooms": 744,
                    "illustrative_research_tham_khao_rooms": 294,
                    "qa_scenario_mo_ban_operational_rooms_KS_1_to_4": 12,
                    "legacy_unverified_cho_xac_minh_rooms": 83,
                    "hidden_demo_tam_dung_rooms_quarantined": 130,
                    "four_state_pool_explicit_adult_gt_0": 758,
                    "four_state_pool_conditional_adult_null_total_gt_0": 247,
                    "four_state_pool_unknown_both_null": 258,
                    "loai_phong_giuong_total_rows": 1527,
                    "distinct_rooms_with_structured_beds": 1136,
                    "loai_giuong_chuan_canonical_types": 7,
                },
                "ai_runtime_usage": "Queried LIVE from MariaDB on every recommendation request; `tam_dung` (130) and `cho_xac_minh` (83) are excluded from active public recommendations, leaving `1,050` public candidate rooms (`12` `mo_ban` + `1,038` `tham_khao`) evaluated under 4-state capacity and OR-group (`nhom_phuong_an`) bed matching.",
            },
            "C_amenity_facility_service_landmark_data": {
                "category_code": "C",
                "title": "Amenity, Facility, Ancillary Service & Tourist Landmark Data",
                "exact_counts": {
                    "TIENNGHI_total": 32,
                    "TIENNGHI_hotel_level": 20,
                    "TIENNGHI_room_level": 12,
                    "KHACHSAN_TIENNGHI_links": 1490,
                    "LOAI_PHONG_TIENNGHI_links": 4002,
                    "DICHVU_total": 46,
                    "DICHVU_verified": 37,
                    "KHACHSAN_DICHVU_total": 423,
                    "KHACHSAN_DICHVU_active_verified_public_read_by_AI": 53,
                    "LOAI_PHONG_DICHVU_included_in_room_rate": 2,
                    "dia_danh_du_lich_active_verified_landmarks": 41,
                },
                "ai_runtime_usage": "Queried LIVE from MariaDB to build binary amenity vectors for Cosine Similarity, Haversine landmark distances (`dia_danh_du_lich`), and verified hotel-scoped service recommendations (`53` verified links).",
            },
            "D_price_data": {
                "category_code": "D",
                "title": "Three-Tier VND Price Data (Operational Calendar vs Reference Listed vs Paid Transactions)",
                "exact_counts": {
                    "GIA_PHONG_total_rows": 4534,
                    "GIA_PHONG_public_operational_QA_flat_rows_12_rooms": 4404,
                    "GIA_PHONG_public_distinct_rooms": 12,
                    "GIA_PHONG_public_distinct_effective_prices_vnd": 10,
                    "GIA_PHONG_public_dates_with_temporal_variation": 0,
                    "GIA_PHONG_hidden_demo_synthetic_1_00_1_35_1_85_rows": 130,
                    "LOAI_PHONG_Gia_Tham_Khao_VND_reference_rows": 62,
                    "LOAI_PHONG_Gia_Tham_Khao_VND_distinct_hotels": 13,
                    "DATPHONG_total_orders": 140,
                    "DATPHONG_PHONG_total_lines": 146,
                    "DATPHONG_PHONG_non_cancelled_live": 102,
                    "DATPHONG_GIA_PHONG_nightly_snapshots": 48,
                    "THANHTOAN_rows": 139,
                    "LICH_SU_GIA_THI_TRUONG_DOI_TAC_rows": 0,
                    "verified_commercial_paid_rows": 0,
                },
                "ai_runtime_usage": "`GIA_PHONG` (`4,404` public rows on `12` `mo_ban` rooms) is read LIVE for instant bookable pricing & checkout (`mysql_gia_phong`); `LOAI_PHONG.Gia_Tham_Khao_VND` (`62` rows) provides non-transactional reference budget comparison; `0` ML price predictions exist.",
            },
            "E_inventory_stock_data": {
                "category_code": "E",
                "title": "Daily Room Inventory & Physical Turnaround Stock Data",
                "exact_counts": {
                    "PHONG_TON_total_rows": 27914,
                    "PHONG_TON_public_mo_ban_rows_12_rooms": 4502,
                    "PHONG_TON_hidden_demo_tam_dung_rows_130_rooms": 23412,
                },
                "ai_runtime_usage": "Queried LIVE (`4,502` public rows) with `#96` late-checkout turnaround deduction from `DATPHONG` to enforce hard stock constraints on `mo_ban` rooms.",
            },
            "F_behavioral_data": {
                "category_code": "F",
                "title": "User Behavioral & Bookmark Data (Audited & Proven UNUSED by AI)",
                "exact_counts": {
                    "KHACHSAN_DA_XEM_view_rows": 49,
                    "YEUTHICH_KHACHSAN_favorite_rows": 3,
                },
                "ai_runtime_usage": "FALSE (`0%` used by AI). Zero references in `BookingOne_AI/**/*.py`; no `user_id` passed to Flask `:5000`; ranking is 100% invariant to browsing/wishlist history.",
            },
            "G_user_data": {
                "category_code": "G",
                "title": "User Account Data (Audited & Proven UNUSED by AI; Zero PII Exported)",
                "exact_counts": {
                    "NGUOIDUNG_total_accounts": 14,
                    "roles_breakdown": {"admin": 2, "hotel_admin": 2, "operator": 1, "customer": 9},
                },
                "ai_runtime_usage": "FALSE (`0%` used by AI). Zero references in `BookingOne_AI/**/*.py`; zero demographic or profile-based recommendation.",
            },
            "H_public_research_datasets": {
                "category_code": "H",
                "title": "External Public Research & Open Datasets",
                "datasets": [
                    "BookingOne_AI/data/hotel_bookings.csv (119,390 rows, Antonio et al. 2019 Portugal EUR ADR, license UNVERIFIED locally / CC BY 4.0 upstream paper)",
                    "BookingOne_AI/outputs/report_82_7/hotel_bookings_clean_v82_7.csv (117,181 cleaned Portugal EUR rows)",
                    "data_import_batch81_1/datasets/vihorec_hotels.csv (560 rows, CC BY-NC 4.0 proven by vihorec_LICENSE, staged in ung_vien_khach_san)",
                    "data_import_batch81_1/datasets/hamos_images.jsonl (9,219 rows) & hamos_reviews.jsonl (8,796 rows) (DOI 10.17632/x46f4y4fpr.4, CC BY 4.0 proven by hamos_meta.json)",
                    "data_import_batch81_1/datasets/wikidata_vn_hotels.json (36 rows) & osm_vn_hotels.json (0 rows)",
                ],
                "ai_runtime_usage": "FALSE — NONE of these files are read at website runtime (only 11 officially verified hotel entities cross-checked during Batch 81.1 exist in live `KHACHSAN`).",
            },
            "I_synthetic_data": {
                "category_code": "I",
                "title": "Synthetic, Formula-Seeded & Flat-Cloned Data",
                "items": [
                    "130 hidden demo `GIA_PHONG` rows on `2026-05-01` (`KS #5..#50`, `An_Danh_Muc_Chinh=1`, `legacy_seed`) following deterministic `1.00x / 1.35x / 1.85x` room-tier price multipliers (95.35% match rate across 41/43 multi-room demo hotels) and ~0.90x promo multipliers.",
                    "294 `illustrative_research` rooms in `LOAI_PHONG` (`Nguon_Du_Lieu_Phong='illustrative_research'`, `Trang_Thai_Kinh_Doanh='tham_khao'`) created to populate room layouts where official websites lacked structured room tables.",
                    "4,404 flat-cloned daily operational QA `GIA_PHONG` rows across 12 `mo_ban` rooms (`365-369` identical daily copies per room, `0` seasonal/weekend variation).",
                    "`BookingOne_AI/data/bookingone_vnd_price_dataset.csv` (`2,435` rows combining 2,202 flat-cloned QA rows + 227 hidden demo rows + 6 sandbox/internal booking rows).",
                ],
                "ai_runtime_usage": "Hidden `[Demo]` rows (`An_Danh_Muc_Chinh=1`) are 100% quarantined from public runtime; `294` `illustrative_research` rooms (`tham_khao`, non-bookable) and `12` QA `mo_ban` flat-rate rooms (`KS #1..#4`) ARE visible in live search/recommendation with explicit provenance/bookability badges.",
            },
            "J_test_data": {
                "category_code": "J",
                "title": "Automated Test, Sandbox & Smoke Fixture Data",
                "items": [
                    "20 VNPAY `sandbox` staging bookings and 10 `internal_thesis` QA bookings in `DATPHONG`",
                    "`BookingOne_AI/outputs/report_82_8_cases.json` (8 legacy consultation smoke cases)",
                    "In-memory pytest mock catalogs across `BookingOne_AI/tests/test_*.py` (`115` pytest tests)",
                ],
                "ai_runtime_usage": "Offline pytest/QA only (except active non-cancelled QA bookings on `KS #1..#4` participating in `#96` physical room availability deduction).",
            },
            "K_agent_created_data": {
                "category_code": "K",
                "title": "AI Engineering Agent-Authored Scenarios, Benchmarks & QA Room Fixtures",
                "items": [
                    "`S01..S17` in `BookingOne_AI/tests/bc176_human_relevance_rubric.json` (`19,628` B — agent-authored in BC176 despite legacy `human_relevance_rubric` filename!)",
                    "`S01..S23` in `BookingOne_AI/tests/bc177_domain_rule_benchmark.json` (`31,501` B — honestly relabeled `agent_authored` domain rule benchmark in BC177)",
                    "`H01..H14` in `BookingOne_AI/tests/bc178_holdout_scenarios.json` (`24,936` B — 14 agent-authored 4-state holdout scenarios in BC178)",
                    "44 scripted Track A/B evaluation queries in `BookingOne_AI/src/eval_bc162_scientific.py` (`outputs/bc162_recommendation_eval.json`)",
                    "6 operational QA room types `LP #605..#610` (`Nguon_Du_Lieu_Phong='qa_scenario'`) and `2,190` `bc176_qa_scenario` `GIA_PHONG` rows on `KS #1..#4` created to test multi-room/family scenarios.",
                ],
                "ai_runtime_usage": "`S01..S23` and `H01..H14` JSONs are strictly offline test suites (`False`); `LP #605..#610` QA rooms on `KS #1..#4` ARE live `mo_ban` rooms in MariaDB (`True`).",
            },
            "L_demo_data": {
                "category_code": "L",
                "title": "Demo Data (Quarantined Historical `[Demo]` Seed vs Public Operational QA Hotels)",
                "items": [
                    "Quarantined Historical Demo (`An_Danh_Muc_Chinh=1`): 46 `[Demo]`/early seed hotels (`KS #5..#50`), 130 `tam_dung` rooms, 130 `legacy_seed` `GIA_PHONG` rows, 23,412 `PHONG_TON` rows, 110 `R73-DEMO` bookings, 118 `DANHGIA` reviews -> 100% HIDDEN from public website & AI recommendations.",
                    "Public Operational QA Demo (`An_Danh_Muc_Chinh=0, Trang_Thai='active'`): 4 showcase hotels (`KS #1` Saigon Central Hotel, `KS #2` Saigon Luxury Palace, `KS #3` Hanoi Lake View Hotel, `KS #4` Danang Beach Resort) with 12 `mo_ban` rooms -> LIVE on public website to demonstrate end-to-end cart/checkout flow.",
                ],
                "ai_runtime_usage": "Quarantined `KS #5..#50` = `False` (excluded by `WHERE ks.An_Danh_Muc_Chinh = 0`); Public QA `KS #1..#4` = `True` (only instant-bookable `mo_ban` properties in catalog).",
            },
            "M_model_training_data": {
                "category_code": "M",
                "title": "Machine Learning Model Training Splits (100% Offline Portugal EUR)",
                "items": [
                    "Phase 1 Random Train Split: 69,894 rows (80% of 87,368 deduplicated `hotel_bookings.csv` rows, `seed=42`) -> produced `baseline_model.joblib` & `bookingone_price_model.joblib`.",
                    "v82.7 & BC162 Chronological Train Split: 82,026 rows (70% of 117,181 cleaned `hotel_bookings.csv` rows, `2015-07-01..2017-02-12`, `seed=827`) -> produced `v82_7/*.joblib` & `v162/adr_xgboost_bc162.joblib`.",
                    "BC174 Strict Non-Overlapping Train Split: 81,973 rows (`2015-07-01..2017-02-11`, 0 shared boundary dates) & Deduplicated Train Split: 54,289 rows (in-memory only).",
                    "Vietnam VND Production ML Training Split: `0` rows (blocked by `CHUA_DU_DU_LIEU` readiness gate).",
                ],
                "ai_runtime_usage": "FALSE (`0%` used in live runtime).",
            },
            "N_model_and_recommender_evaluation_data": {
                "category_code": "N",
                "title": "Model & Recommender Validation/Test Splits and Output Artifacts",
                "items": [
                    "Phase 1 Random Test Split: 17,474 EUR rows (`bookingone_price_metrics.json`).",
                    "v82.7 & BC162 Chronological Val (17,577 rows, `2017-02-12..2017-05-22`) & Test (17,578 rows, `2017-05-22..2017-08-31`) (`training_metrics_v82_7.json`, `bc162_ml_benchmark.json`).",
                    "BC174 Strict Val (17,476 rows) & Test (17,732 rows) + VND GroupKFold diagnostic OOF evaluations (`ml_scientific_feasibility_experiment.json`).",
                    "Recommender evaluation artifacts (`W2_AI_4STATE_EVAL_BC178.json`, `bc162_recommendation_eval.json`, `recommendation_evaluation_metrics.json`, `bookingone_vnd_price_quality_report.json`).",
                ],
                "ai_runtime_usage": "Only `bookingone_vnd_price_quality_report.json` is read live by `GET /api/price-model-status` to report frozen BC164 data-readiness metadata; all other evaluation files are 100% offline.",
            },
        },
        "runtime_vs_offline_and_synchronization_proof": {
            "what_is_read_live_from_mariadb_at_runtime": [
                "Hotel & room catalog: `KHACHSAN`, `LOAI_PHONG`, `loai_phong_giuong`, `loai_giuong_chuan` (filtered to `An_Danh_Muc_Chinh=0`)",
                "Amenities, verified services & landmarks: `TIENNGHI`, `KHACHSAN_TIENNGHI`, `LOAI_PHONG_TIENNGHI`, `DICHVU`, `KHACHSAN_DICHVU` (`da_xac_minh`), `LOAI_PHONG_DICHVU`, `dia_danh_du_lich`",
                "Authoritative VND pricing & daily room stock: `GIA_PHONG`, `PHONG_TON`, `DATPHONG` (`#96` late-checkout overlap + `/api/price-model-status` counters), `DATPHONG_PHONG`, `LICH_SU_GIA_THI_TRUONG_DOI_TAC`",
            ],
            "what_is_read_live_from_disk_files_at_runtime": [
                "ONLY `BookingOne_AI/data/bookingone_vnd_price_quality_report.json` (read by `GET /api/price-model-status` in `src/api_goi_y.py:2004-2014` and PHP fallback `includes/functions.php:1885`), plus `os.path.isfile()` existence checks on `models/bookingone_price_model_vnd.joblib` (`False`) and `models/bookingone_price_model.joblib` (`True`, `usable_for_vnd=False`).",
            ],
            "what_is_strictly_offline_only": [
                "ALL `.csv` files (`hotel_bookings.csv`, `hotel_bookings_clean_v82_7.csv`, `bookingone_vnd_price_dataset.csv`, `vihorec_hotels.csv`, `hotel_candidates.csv`, `bc162_ml_benchmark.csv`, `model_comparison_v82_7.csv`, `docs/thesis_final/**/*.csv`)",
                "ALL `.jsonl` and import batch `.json` files (`hamos_*.jsonl`, `wikidata_vn_hotels.json`, `verified_muongthanh_batch.json`, etc.)",
                "ALL 6 `.joblib` ML model artifacts (`models/baseline_model.joblib`, `models/bookingone_price_model.joblib`, `models/v82_7/*.joblib`, `models/v162/adr_xgboost_bc162.joblib`)",
                "ALL benchmark & test scenario JSONs (`S01..S23`, `H01..H14`, `bc162_*.json`)",
            ],
            "mariadb_tables_never_read_by_ai": [
                "`KHACHSAN_DA_XEM` (49 view rows — zero behavioral personalization)",
                "`YEUTHICH_KHACHSAN` (3 wishlist rows — zero wishlist personalization)",
                "`NGUOIDUNG` (14 user accounts — zero user profile personalization)",
                "`ung_vien_khach_san` (560 staged ViHoRec candidates)",
            ],
            "mysql_to_ml_synchronization": {
                "exists": False,
                "mechanism_count": 0,
                "proof": (
                    "No ETL cron job, SQL trigger, message queue, or Flask startup/request hook retrains or updates "
                    "any `.joblib` model or `bookingone_vnd_price_dataset.csv` from MariaDB. Live SQL updates "
                    "immediately reflect in deterministic SQL/Hybrid/Combo/Service queries because those algorithms "
                    "query MariaDB directly per request with zero trained ML parameters."
                ),
            },
        },
        "dataset_files_inventory": file_entries,
        "mariadb_table_groups_inventory": db_entries,
    }

    os.makedirs(os.path.dirname(OUT_PATH), exist_ok=True)
    with open(OUT_PATH, "w", encoding="utf-8") as f:
        json.dump(audit_doc, f, ensure_ascii=False, indent=2)

    print(
        json.dumps(
            {
                "status": "OK",
                "out_path": OUT_PATH,
                "out_bytes": os.path.getsize(OUT_PATH),
                "file_entries": len(file_entries),
                "db_entries": len(db_entries),
                "xlsx_count": len(xlsx_files),
            },
            indent=2,
        )
    )


if __name__ == "__main__":
    main()
