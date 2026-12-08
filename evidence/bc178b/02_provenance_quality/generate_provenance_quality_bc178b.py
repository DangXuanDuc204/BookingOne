# -*- coding: utf-8 -*-
"""
BC178B Wave 2 — Worker 02 (bc178b-w2-provenance):
Data Quality & Provenance Auditor Generator (100% Read-Only on Source Files & MariaDB).
Writes ONLY inside D:\\Do_An_Tot_Nghiep\\BookingOne\\evidence\\bc178b\\02_provenance_quality\\.
"""
from __future__ import annotations

import hashlib
import json
import os
import re
import sys
import unicodedata
import zipfile
from datetime import datetime, timedelta, timezone
from typing import Any, Dict, List

import fitz
import numpy as np
import pandas as pd
import pymysql

sys.path.insert(0, r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI")
from src.goi_y_theo_noi_dung import _resolve_db_config

OUT_DIR = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc178b\02_provenance_quality"
OUT_JSON = os.path.join(OUT_DIR, "DATA_QUALITY_AND_PROVENANCE_BC178B.json")
W1_DISCOVERY_JSON = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc178b\01_discovery\DATASET_DISCOVERY_BC178B.json"
BC178A_AUDIT_JSON = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc178a\02_dataset_ml\DATASET_AND_DATA_SOURCES_AUDIT_BC178A.json"

TZ_VN = timezone(timedelta(hours=7))

PURPOSE_LABELS = {
    "A": "A. Room price",
    "B": "B. Bookings",
    "C": "C. Hotels",
    "D": "D. Room types",
    "E": "E. Beds/capacity",
    "F": "F. Amenities",
    "G": "G. Services",
    "H": "H. Reviews",
    "I": "I. Behavior/interactions",
    "J": "J. Geography",
    "K": "K. Trip purpose",
    "L": "L. Test data",
    "M": "M. Synthetic",
    "N": "N. Research",
}

CRITERIA_WEIGHTS = {
    "reliability": 0.15,
    "completeness": 0.10,
    "generalizability": 0.08,
    "vietnam_market_fit": 0.18,
    "trainability": 0.15,
    "evaluability": 0.10,
    "license_terms": 0.12,
    "integration_feasibility": 0.12,
}

REQUIRED_20_SECTION_V_ATTRIBUTES = [
    "publisher",
    "authors",
    "source_url",
    "version",
    "license",
    "country",
    "currency",
    "time_range",
    "record_count",
    "feature_count",
    "missing_values_by_col",
    "exact_and_near_duplicates",
    "outliers_anomalies",
    "distribution_stats",
    "feature_list",
    "target_or_labels",
    "real_vs_synthetic",
    "transaction_vs_listed_price",
    "contains_pii",
    "bookingone_usability_assessment",
]

EMAIL_RE = re.compile(r"[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}")
STRICT_PHONE_RE = re.compile(r"(?:\+\d{1,3}[\s\-]?)?(?:\(\d{3}\)|\b\d{3})[\s\-\.]\d{3}[\s\-\.]\d{4}\b")
VN_STRICT_RE = re.compile(r"[ăằắẳẵặầấẩẫậđềếểễệờớởỡợừứửữựảẩẫẻểễỉĩỏổỗởỡủửữỷỹạậệịọộợụựỵ]", re.IGNORECASE)


def sha256_file(path: str) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(1048576), b""):
            h.update(chunk)
    return h.hexdigest()


def norm_hotel_name(s: str) -> str:
    if not s:
        return ""
    s = str(s).lower().replace("đ", "d").replace("Đ", "d")
    s = unicodedata.normalize("NFD", s)
    s = "".join(ch for ch in s if unicodedata.category(ch) != "Mn")
    s = re.sub(r"\b(khach san|hotel|resort|spa|and|suites|suite|luxury|grand|the|vietnam|viet nam)\b", " ", s)
    s = re.sub(r"[^a-z0-9]+", " ", s).strip()
    return s


def build_purposes(active_codes: List[str], notes: str) -> Dict[str, Any]:
    active_set = set(active_codes)
    return {
        "applicable_codes": sorted(list(active_set)),
        "applicable_labels": [PURPOSE_LABELS[c] for c in sorted(list(active_set))],
        "matrix_A_to_N": {f"{k}_{PURPOSE_LABELS[k].split('. ')[1].lower().replace('/', '_').replace(' ', '_')}": (k in active_set) for k in PURPOSE_LABELS},
        "classification_notes": notes,
    }


def build_scores(scores: Dict[str, float], notes: Dict[str, str], verdict: str) -> Dict[str, Any]:
    mean_s = round(float(np.mean(list(scores.values()))), 4)
    weighted_s = round(float(sum(scores[k] * CRITERIA_WEIGHTS[k] for k in CRITERIA_WEIGHTS)), 4)
    return {
        "scores_0_to_10": scores,
        "mean_score_10": mean_s,
        "weighted_bookingone_score_10": weighted_s,
        "weights_applied": CRITERIA_WEIGHTS,
        "criterion_justifications": notes,
        "overall_quality_and_suitability_verdict": verdict,
    }


def num_summary(s: pd.Series) -> Dict[str, Any]:
    s_clean = pd.to_numeric(s, errors="coerce").dropna()
    if len(s_clean) == 0:
        return {"count": 0}
    q25, q50, q75 = float(s_clean.quantile(0.25)), float(s_clean.quantile(0.50)), float(s_clean.quantile(0.75))
    iqr = q75 - q25
    lo, hi = q25 - 1.5 * iqr, q75 + 1.5 * iqr
    return {
        "count": int(len(s_clean)),
        "mean": round(float(s_clean.mean()), 4),
        "std": round(float(s_clean.std()), 4) if len(s_clean) > 1 else 0.0,
        "min": round(float(s_clean.min()), 4),
        "p05": round(float(s_clean.quantile(0.05)), 4),
        "p25": round(q25, 4),
        "median": round(q50, 4),
        "p75": round(q75, 4),
        "p95": round(float(s_clean.quantile(0.95)), 4),
        "max": round(float(s_clean.max()), 4),
        "negative_count": int((s_clean < 0).sum()),
        "zero_count": int((s_clean == 0).sum()),
        "iqr_low_outliers": int((s_clean < lo).sum()),
        "iqr_high_outliers": int((s_clean > hi).sum()),
    }


def main() -> None:
    os.makedirs(OUT_DIR, exist_ok=True)

    # 1. Empirical computations on primary datasets
    p_uci = r"D:\Do_An_Tot_Nghiep\DưLieuDauvao\data.csv"
    df_uci = pd.read_csv(p_uci, encoding="latin-1", low_memory=False)
    dt_uci = pd.to_datetime(df_uci["InvoiceDate"], errors="coerce")
    uci_valid = df_uci.dropna(subset=["CustomerID"])
    uci_pos = uci_valid[(uci_valid["Quantity"] > 0) & (uci_valid["UnitPrice"] > 0)]
    uci_users = int(uci_valid["CustomerID"].nunique())
    uci_items = int(uci_valid["StockCode"].nunique())
    uci_pairs = int(uci_valid.groupby(["CustomerID", "StockCode"]).ngroups)
    uci_pos_users = int(uci_pos["CustomerID"].nunique())
    uci_pos_items = int(uci_pos["StockCode"].nunique())
    uci_pos_pairs = int(uci_pos.groupby(["CustomerID", "StockCode"]).ngroups)

    p_ta = r"D:\Do_An_Tot_Nghiep\Thư mục mới\tripadvisor.csv"
    df_ta = pd.read_csv(p_ta, encoding="utf-8")
    ta_words = df_ta["Review"].astype(str).str.split().str.len()
    ta_chars = df_ta["Review"].astype(str).str.len()

    p_hb = r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\data\hotel_bookings.csv"
    p_hb_arch = r"D:\Do_An_Tot_Nghiep\archive\hotel_bookings.csv"
    p_hb_clean = r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\outputs\report_82_7\hotel_bookings_clean_v82_7.csv"
    df_hb = pd.read_csv(p_hb, low_memory=False)
    df_hb_clean = pd.read_csv(p_hb_clean, low_memory=False)

    p_vnd = r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\data\bookingone_vnd_price_dataset.csv"
    p_vnd_rep = r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\data\bookingone_vnd_price_quality_report.json"
    df_vnd = pd.read_csv(p_vnd, low_memory=False)
    vnd_rep = json.load(open(p_vnd_rep, "r", encoding="utf-8"))

    p_vh = r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\datasets\vihorec_hotels.csv"
    df_vh = pd.read_csv(p_vh, encoding="utf-8")

    p_hr = r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\datasets\hamos_reviews.jsonl"
    hamos_rev = [json.loads(ln) for ln in open(p_hr, "r", encoding="utf-8") if ln.strip()]
    df_hr = pd.DataFrame(hamos_rev)
    hr_words = df_hr["review_text"].astype(str).str.split().str.len()
    hr_chars = df_hr["review_text"].astype(str).str.len()

    p_hi = r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\datasets\hamos_images.jsonl"
    hamos_img = [json.loads(ln) for ln in open(p_hi, "r", encoding="utf-8") if ln.strip()]
    df_hi = pd.DataFrame(hamos_img)
    hi_caps = df_hi["original_caption"].fillna("").astype(str).str.strip()

    # Live MariaDB SELECT-only snapshot via bookingone_ai_ro
    host, db_name, user, pwd = _resolve_db_config()
    conn = pymysql.connect(host=host, user=user, password=pwd, database=db_name, charset="utf8mb4", cursorclass=pymysql.cursors.DictCursor)
    with conn.cursor() as cur:
        cur.execute("SELECT CURRENT_USER() AS cu")
        ro_user = cur.fetchone()["cu"]
        cur.execute("SELECT Ma_Khach_San, Ten_Khach_San, Trang_Thai, An_Danh_Muc_Chinh, So_Sao, Toa_Do_Uoc_Luong FROM KHACHSAN")
        ks_all = cur.fetchall()
        cur.execute("SELECT Ma_Loai_Phong, Ma_Khach_San, Trang_Thai_Mo_Ban, Nguon_Xac_Minh_Du_Lieu, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da, Gia_Tham_Khao_VND FROM LOAI_PHONG")
        lp_all = cur.fetchall()
        cur.execute("SELECT COUNT(*) AS c FROM loai_phong_giuong")
        lpg_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM TIENNGHI")
        tn_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM KHACHSAN_TIENNGHI")
        kstn_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM LOAI_PHONG_TIENNGHI")
        lptn_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM DICHVU")
        dv_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM KHACHSAN_DICHVU ksdv JOIN KHACHSAN ks ON ks.Ma_Khach_San=ksdv.Ma_Khach_San WHERE ks.An_Danh_Muc_Chinh=0 AND ksdv.Trang_Thai='active' AND ksdv.Trang_Thai_Xac_Minh='da_xac_minh'")
        ksdv_ver_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM dia_danh_du_lich WHERE Trang_Thai='active'")
        lm_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM GIA_PHONG")
        gp_total_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM GIA_PHONG gp JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong=gp.Ma_Loai_Phong JOIN KHACHSAN ks ON ks.Ma_Khach_San=lp.Ma_Khach_San WHERE ks.An_Danh_Muc_Chinh=0")
        gp_pub_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM DATPHONG")
        dp_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM DATPHONG WHERE Moi_Truong_Du_Lieu='production' AND Trang_Thai_Xac_Minh_Du_Lieu='da_xac_minh'")
        dp_comm_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM LICH_SU_GIA_THI_TRUONG_DOI_TAC")
        lsg_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM KHACHSAN_DA_XEM")
        ksdx_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM YEUTHICH_KHACHSAN")
        yt_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM DANHGIA")
        dg_total_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT COUNT(*) AS c FROM DANHGIA dg JOIN KHACHSAN ks ON ks.Ma_Khach_San=dg.Ma_Khach_San WHERE ks.An_Danh_Muc_Chinh=0 AND dg.Trang_Thai='active'")
        dg_pub_active_cnt = int(cur.fetchone()["c"])
        cur.execute("SELECT Trang_Thai_Xac_Minh, COUNT(*) AS c FROM ung_vien_khach_san GROUP BY Trang_Thai_Xac_Minh")
        uv_breakdown = {r["Trang_Thai_Xac_Minh"]: int(r["c"]) for r in cur.fetchall()}
    conn.close()

    df_ks = pd.DataFrame(ks_all)
    df_lp = pd.DataFrame(lp_all)
    df_ks_pub = df_ks[df_ks["An_Danh_Muc_Chinh"] == 0].copy()
    df_ks_pub["nn"] = df_ks_pub["Ten_Khach_San"].map(norm_hotel_name)
    df_vh["nn"] = df_vh["name"].map(norm_hotel_name)
    vh_exact_overlap = len(set(df_vh["name"].str.strip().str.lower()) & set(df_ks_pub["Ten_Khach_San"].str.strip().str.lower()))
    vh_norm_overlap = len((set(df_vh["nn"]) - {""}) & (set(df_ks_pub["nn"]) - {""}))

    s_ref_vnd = pd.to_numeric(df_lp["Gia_Tham_Khao_VND"], errors="coerce").dropna()
    s_ref_vnd = s_ref_vnd[s_ref_vnd > 0]

    # Build the 23 distinct datasets list
    datasets: List[Dict[str, Any]] = []

    # DS-01: DưLieuDauvao/data.csv (UCI Online Retail)
    datasets.append({
        "dataset_id": "DS-01",
        "dataset_name": "UCI Online Retail UK Giftware E-Commerce Transactions (DưLieuDauvao/data.csv)",
        "discovery_status": "NEW_OUTSIDE_BC178A",
        "primary_path": p_uci,
        "duplicate_or_related_paths": [],
        "sha256": sha256_file(p_uci),
        "size_bytes": os.path.getsize(p_uci),
        "format": "CSV (latin-1 / cp1252)",
        "section_v_20_attributes": {
            "publisher": "UCI Machine Learning Repository / Kaggle mirror (carrie1/ecommerce-data)",
            "authors": "Dr. Daqing Chen (School of Engineering, London South Bank University, UK)",
            "source_url": "https://doi.org/10.24432/C5BW33 (UCI ML Repository ID 352: Online Retail; no local URL manifest in DưLieuDauvao/)",
            "version": "UCI Online Retail v1 (2015 release; local file mtime preserved from Kaggle download)",
            "license": {
                "license_name": "CC BY 4.0 (Upstream UCI ML Repository DOI 10.24432/C5BW33; UNVERIFIED_LOCALLY due to no local LICENSE file in DưLieuDauvao/)",
                "academic_use_allowed": True,
                "commercial_use_allowed": True,
                "commercial_caveat": "Upstream CC BY 4.0 permits commercial use with attribution, BUT domain is UK giftware e-commerce (0% hospitality), so commercial deployment inside BookingOne is scientifically invalid.",
                "local_license_file_present": False,
            },
            "country": "United Kingdom (495,478 rows = 91.43%) + 37 international shipping destinations (Germany 9,495; France 8,557; EIRE 8,196; Spain 2,533; ...; Vietnam = 0 rows)",
            "currency": "GBP (British Pound Sterling, £)",
            "time_range": f"{dt_uci.min().strftime('%Y-%m-%d %H:%M:%S')} to {dt_uci.max().strftime('%Y-%m-%d %H:%M:%S')}",
            "record_count": int(len(df_uci)),
            "feature_count": int(df_uci.shape[1]),
            "missing_values_by_col": {c: int(df_uci[c].isna().sum()) for c in df_uci.columns if int(df_uci[c].isna().sum()) > 0},
            "exact_and_near_duplicates": {
                "exact_duplicate_rows_after_first": int(df_uci.duplicated().sum()),
                "exact_duplicate_rows_all_copies": int(df_uci.duplicated(keep=False).sum()),
                "near_duplicates_on_invoice_stock_date": int(df_uci.duplicated(subset=["InvoiceNo", "StockCode", "InvoiceDate"]).sum()),
            },
            "outliers_anomalies": (
                "CRITICAL DOMAIN ANOMALY: Despite residing in DưLieuDauvao/, this file contains ZERO hotels, ZERO rooms, ZERO amenities, and ZERO Vietnam rows — "
                "it is 100% UK homeware/giftware retail ('WHITE HANGING HEART T-LIGHT HOLDER', 'REGENCY CAKESTAND 3 TIER'). "
                "Data anomalies: 9,288 cancelled invoice lines (InvoiceNo prefix 'C'), 10,624 negative Quantity rows (min -80,995; max +80,995), "
                "2 negative UnitPrice bad-debt adjustment rows (-11,062.06 GBP), 2,515 zero UnitPrice rows, and 135,080 rows (24.93%) missing CustomerID."
            ),
            "distribution_stats": {
                "Quantity": num_summary(df_uci["Quantity"]),
                "UnitPrice_GBP": num_summary(df_uci["UnitPrice"]),
                "user_item_matrix_all_nonnull_customer": {
                    "distinct_customers": uci_users,
                    "distinct_items": uci_items,
                    "unique_user_item_pairs": uci_pairs,
                    "density_pct": round(uci_pairs / (uci_users * uci_items) * 100.0, 4),
                    "sparsity_pct": round((1.0 - uci_pairs / (uci_users * uci_items)) * 100.0, 4),
                },
                "user_item_matrix_positive_purchases": {
                    "positive_rows": int(len(uci_pos)),
                    "distinct_customers": uci_pos_users,
                    "distinct_items": uci_pos_items,
                    "unique_user_item_pairs": uci_pos_pairs,
                    "density_pct": round(uci_pos_pairs / (uci_pos_users * uci_pos_items) * 100.0, 4),
                    "sparsity_pct": round((1.0 - uci_pos_pairs / (uci_pos_users * uci_pos_items)) * 100.0, 4),
                },
            },
            "feature_list": list(df_uci.columns),
            "target_or_labels": "Implicit purchase quantity / monetary spend (`Quantity * UnitPrice`) per `(CustomerID, StockCode)` pair for Collaborative Filtering / Market-Basket / RFM benchmarking.",
            "real_vs_synthetic": "REAL (authentic UK non-store online retail transactions from 2010–2011).",
            "transaction_vs_listed_price": "TRANSACTIONAL_RETAIL_PRICE (`UnitPrice` in GBP on actual invoices & credit notes; NOT hospitality room prices).",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "LOW_PSEUDONYMOUS_ID_ONLY",
                "pii_findings": "0 emails, 0 phone numbers, 0 person names. `CustomerID` is a 5-digit anonymized integer (`12346..18287`).",
                "pii_mitigation_rule": "Keep `CustomerID` strictly as an opaque integer index; never join with external retail registries.",
            },
            "bookingone_usability_assessment": (
                "STRICTLY OUT-OF-DOMAIN BENCHMARK ONLY: 0% usable for hotel price prediction or BookingOne hotel/room ranking. "
                "HOWEVER, with 4,338 active customers x 3,665 items = 266,792 positive pairs (1.6781% density, timestamps across 12 months), "
                "it is scientifically valid in Wave 6 ONLY as an offline out-of-domain Collaborative Filtering / Matrix Factorization (User-KNN, Item-KNN, TruncatedSVD, NMF, Implicit ALS) "
                "algorithmic validation benchmark to prove CF math & temporal evaluation pipelines work when interaction density >= 1%, contrasted honestly against BookingOne's cold-start sparsity."
            ),
        },
        "purposes_A_to_N": build_purposes(
            ["I", "N"],
            "Contains real user-item interaction logs (I) for academic CF research (N), but 0% hotel/room/price/booking hospitality entities.",
        ),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 9.0,
                "completeness": 7.5,
                "generalizability": 4.0,
                "vietnam_market_fit": 0.0,
                "trainability": 8.5,
                "evaluability": 9.0,
                "license_terms": 8.5,
                "integration_feasibility": 1.0,
            },
            {
                "reliability": "Peer-reviewed UCI ML Repository benchmark (DOI 10.24432/C5BW33) with authentic invoice timestamps.",
                "completeness": "24.93% missing CustomerID and 9,288 cancellation lines require standard cleaning.",
                "generalizability": "Generalizes to retail basket CF, NOT to low-frequency hotel booking behavior.",
                "vietnam_market_fit": "0.0/10 — UK giftware e-commerce in GBP, 0 Vietnam records, 0 hotels.",
                "trainability": "4,338 users x 3,665 items (1.68% density) trains SVD/ALS/Item-KNN cleanly without extreme sparsity collapse.",
                "evaluability": "Exact timestamps support strict chronological train/val/test Top-K ranking evaluation.",
                "license_terms": "Upstream CC BY 4.0 permits academic & commercial research with attribution.",
                "integration_feasibility": "Cannot be integrated into BookingOne runtime hotel catalog (zero entity/domain match).",
            },
            "APPROVED_FOR_OFFLINE_BENCHMARK_ONLY_OUT_OF_DOMAIN",
        ),
    })

    # DS-02: Thư mục mới/tripadvisor.csv (+ sentiment.py)
    ta_ratings = {str(k): int(v) for k, v in df_ta["Rating"].value_counts().sort_index().items()}
    datasets.append({
        "dataset_id": "DS-02",
        "dataset_name": "TripAdvisor English Hotel Reviews & 5-Star Ratings Dataset (Thư mục mới/tripadvisor.csv + sentiment.py)",
        "discovery_status": "NEW_OUTSIDE_BC178A",
        "primary_path": p_ta,
        "duplicate_or_related_paths": [r"D:\Do_An_Tot_Nghiep\Thư mục mới\sentiment.py"],
        "sha256": sha256_file(p_ta),
        "size_bytes": os.path.getsize(p_ta),
        "format": "CSV (utf-8)",
        "section_v_20_attributes": {
            "publisher": "Information Sciences (Elsevier) / Kaggle mirror (`andrewmvd/trip-advisor-hotel-reviews`)",
            "authors": "Md. Hijbul Alam, Woo-Jong Ryu, Sang-Wook Kim (2016), 'Joint Multi-grain Topic Sentiment: Modeling Semantic Aspects for Online Reviews', Information Sciences 339, 206-223",
            "source_url": "https://doi.org/10.1016/j.ins.2016.01.013 (Kaggle redistribution: https://www.kaggle.com/datasets/andrewmvd/trip-advisor-hotel-reviews; no local LICENSE file)",
            "version": "Preprocessed English stopword-stripped release (20,492 local rows = 20,491 unique Kaggle rows + 1 duplicated row at index 0/2420)",
            "license": {
                "license_name": "UNVERIFIED_LOCALLY (Academic research corpus crawled from TripAdvisor; Kaggle mirror lists Attribution-NonCommercial / research citation; TripAdvisor ToS prohibits commercial redistribution)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "Strictly restricted to offline academic NLP research/thesis experiments; NEVER display third-party TripAdvisor reviews on BookingOne website or use commercially.",
                "local_license_file_present": False,
            },
            "country": "Multi-country international destinations in English (top text mentions: Punta Cana 1,142; Barcelona 864; Amsterdam 746; Paris 744; Florence 717; New York 541; San Juan 488; London 467; Seattle 458; San Francisco 403; Singapore 300; Vietnam mentioned only 5 times in passing)",
            "currency": "N/A (no structured price column)",
            "time_range": "UNSPECIFIED_IN_SCHEMA (no review_date column; pre-2016 TripAdvisor crawl per Alam et al. 2016)",
            "record_count": int(len(df_ta)),
            "feature_count": int(df_ta.shape[1]),
            "missing_values_by_col": {},
            "exact_and_near_duplicates": {
                "exact_duplicate_rows_after_first": int(df_ta.duplicated().sum()),
                "exact_duplicate_row_indices": [0, 2420],
                "normalized_lowercase_duplicate_reviews": int(df_ta["Review"].astype(str).str.strip().str.lower().duplicated().sum()),
            },
            "outliers_anomalies": (
                "1 exact duplicate row (row 0 == row 2420 -> 20,491 unique reviews); reviews are pre-lowercased with English stopwords partially stripped during upstream corpus preparation; "
                "severe positive rating skew (44.18% 5-star, 29.47% 4-star vs 6.94% 1-star, 8.75% 2-star, 10.66% 3-star); text length spans 7 to 1,931 words (max 13,501 chars); "
                "0 `hotel_id`, 0 `user_id`, 0 `trip_type`, and 0 Vietnamese reviews (`strict_vn_chars = 0`). Companion `sentiment.py` (1,635 B) had random 80/20 split dropping Rating==3 with interactive `input()` loop."
            ),
            "distribution_stats": {
                "Rating_1_to_5": num_summary(df_ta["Rating"]),
                "Rating_histogram": ta_ratings,
                "Review_word_count": num_summary(ta_words),
                "Review_char_count": num_summary(ta_chars),
            },
            "feature_list": ["Review", "Rating"],
            "target_or_labels": "`Rating` (integer 1..5 stars); supports 5-class ordinal rating prediction, 3-class sentiment (1-2 Neg / 3 Neu / 4-5 Pos), binary sentiment (15,093 Pos vs 3,214 Neg after dedup), and unsupervised aspect/topic discovery.",
            "real_vs_synthetic": "REAL (authentic English hotel guest reviews crawled from TripAdvisor).",
            "transaction_vs_listed_price": "N/A (no price column).",
            "contains_pii": {
                "has_pii": True,
                "pii_risk_level": "LOW_INCIDENTAL_IN_FREE_TEXT",
                "pii_findings": "0 reviewer username/email columns, 0 email regex matches in text, 1 US phone-number regex match and 26 URL mentions embedded inside review prose (plus hotel staff first names mentioned in reviews).",
                "pii_mitigation_rule": "Apply mandatory regex redaction (`PHONE_RE -> [PHONE]`, `URL_RE -> [URL]`, `EMAIL_RE -> [EMAIL]`) during preprocessing before TF-IDF vectorization, and never emit raw review snippets without PII scrubbing.",
            },
            "bookingone_usability_assessment": (
                "APPROVED FOR OFFLINE HOSPITALITY REVIEW NLP / SENTIMENT / RATING / TOPIC MODELING (WAVES 5-7): "
                "Provides 20,491 unique labeled real hotel reviews for rigorous stratified train/val/test benchmarking of TF-IDF + MultinomialNB, ComplementNB, LogisticRegression, LinearSVC, Ridge/SGD, "
                "5-star ordinal regression, and LDA/NMF hospitality aspect topic modeling. Cannot be used for Collaborative Filtering (`0 user_id, 0 hotel_id`), Price ML (`0 prices`), "
                "or direct Vietnamese sentiment without pairing with HAMOS Vietnamese hotel reviews (`DS-09`)."
            ),
        },
        "purposes_A_to_N": build_purposes(
            ["H", "N"],
            "Authentic hotel guest review & star-rating corpus (H) for supervised sentiment/rating NLP and topic-modeling research (N).",
        ),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 8.5,
                "completeness": 7.0,
                "generalizability": 7.5,
                "vietnam_market_fit": 2.5,
                "trainability": 9.0,
                "evaluability": 8.8,
                "license_terms": 5.5,
                "integration_feasibility": 4.5,
            },
            {
                "reliability": "Well-known academic hospitality NLP benchmark (Alam et al. 2016) with 20,491 real reviews.",
                "completeness": "0% missing values in Review/Rating, but lacks hotel_id, user_id, timestamp, trip_type, and raw unstripped text.",
                "generalizability": "Covers diverse global city/resort hotels across 1..5 stars, though English-only.",
                "vietnam_market_fit": "100% English reviews across mostly US/EU/Caribbean hotels (only 5 passing text mentions of Vietnam).",
                "trainability": "20,491 labeled documents is ideal for fast, statistically tight classical & linear/tree NLP classifiers and LDA/NMF.",
                "evaluability": "Exact 1..5 star ground truth supports Macro-F1, PR-AUC, ROC-AUC, Brier score, MAE/RMSE, and bootstrap CIs.",
                "license_terms": "Academic research allowed; commercial production use prohibited (`commercial_use_allowed=False`).",
                "integration_feasibility": "Usable as an offline English review-sentiment / aspect-extraction research module, not mapped to BookingOne's 296 VN hotel IDs.",
            },
            "APPROVED_FOR_OFFLINE_TRAINING_AND_EXPERIMENTS",
        ),
    })

    # DS-03: DưLieuDauvao companion academic paper & 3 tutorial notebooks
    p_pdf5 = r"D:\Do_An_Tot_Nghiep\DưLieuDauvao\5_BaoCaoHeTuVan.pdf"
    p_nb_cf = r"D:\Do_An_Tot_Nghiep\DưLieuDauvao\Collaborative Filtering RecSys with Implicit Data_Hotel booking (1).ipynb"
    p_nb_ml = r"D:\Do_An_Tot_Nghiep\DưLieuDauvao\Movielens Recommender Metrics.ipynb"
    p_nb_bx = r"D:\Do_An_Tot_Nghiep\DưLieuDauvao\Recommender Systems - The Fundamentals.ipynb"
    datasets.append({
        "dataset_id": "DS-03",
        "dataset_name": "DưLieuDauvao Reference Literature & Tutorial Notebooks Bundle (5_BaoCaoHeTuVan.pdf + 3 CF/RecSys .ipynb — External CSVs Absent)",
        "discovery_status": "NEW_OUTSIDE_BC178A",
        "primary_path": p_nb_cf,
        "duplicate_or_related_paths": [
            p_pdf5,
            r"D:\Do_An_Tot_Nghiep\tổng hợp các thống kê báo cáo\06_Tai_Lieu_Tham_Khao_Bao_Cao_He_Tu_Van_Recommender_System.pdf",
            p_nb_ml,
            p_nb_bx,
        ],
        "sha256": sha256_file(p_nb_cf),
        "size_bytes": sum(os.path.getsize(x) for x in [p_pdf5, p_nb_cf, p_nb_ml, p_nb_bx]),
        "format": "PDF + Jupyter Notebooks (.ipynb JSON, inspected as text only, NEVER executed)",
        "section_v_20_attributes": {
            "publisher": "Can Tho University Journal of Science (2014 PDF) + Medium/TowardsDataScience & Sundog Education tutorials (.ipynb)",
            "authors": "Nguyễn Hùng Dũng & Nguyễn Thái Nghe (2014 PDF); Susan Li (Hotel Implicit ALS & Book-Crossing notebooks); Frank Kane (MovieLens Surprise metrics notebook)",
            "source_url": "Can Tho Univ. J. Sci. Vol. 31 (2014) pp. 36-51; public GitHub tutorial notebooks downloaded locally",
            "version": "2014 journal article + 3 static reference notebooks",
            "license": {
                "license_name": "Academic Journal Open-Access Article + Public Educational Tutorial Notebooks (no local LICENSE file)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "Educational/literature reference material only; contains 0 downloadable training rows on disk.",
                "local_license_file_present": False,
            },
            "country": "Canada (saved cell outputs of `hotel_booking_update.csv`: Kelowna BC, Edmonton, Ottawa, Quebec) / USA (MovieLens, Book-Crossing) / Vietnam (CTU paper)",
            "currency": "CAD (in saved stdout preview of absent `hotel_booking_update.csv`)",
            "time_range": "2014–2021 reference materials",
            "record_count": 0,
            "feature_count": 0,
            "missing_values_by_col": {},
            "exact_and_near_duplicates": {
                "pdf_exact_duplicate_copy": "5_BaoCaoHeTuVan.pdf (sha256 816e96ddcc4c...) is byte-identical to `tổng hợp các thống kê báo cáo/06_Tai_Lieu_Tham_Khao_Bao_Cao_He_Tu_Van_Recommender_System.pdf`.",
            },
            "outliers_anomalies": (
                "CRITICAL SCIENTIFIC LESSON IN SAVED OUTPUTS: None of the 3 notebooks' input CSVs (`hotel_booking_update.csv`, `movielens_data/ratings.csv`, `BX-Book-Ratings.csv`) exist on disk! "
                "Crucially, `Collaborative Filtering RecSys with Implicit Data_Hotel booking (1).ipynb` Cell 12-24 proves empirically that on sparse hotel booking logs "
                "(368 consumers x 379 Canadian hotels = 405 nonzero pairs, 99.71% sparsity), Implicit Weighted ALS FAILS to beat popularity (`ALS Mean AUC = 0.496 < Popularity AUC = 0.510`) — "
                "directly reinforcing why BookingOne (49 views / 14 QA users) must NOT deploy sparse native Collaborative Filtering in production!"
            ),
            "distribution_stats": {
                "pdf_pages": 16,
                "cf_hotel_notebook_cells": 26,
                "movielens_notebook_cells": 16,
                "book_crossing_notebook_cells": 34,
            },
            "feature_list": [],
            "target_or_labels": "N/A (methodology & metric reference literature only).",
            "real_vs_synthetic": "N/A (reference articles & code notebooks without underlying CSVs).",
            "transaction_vs_listed_price": "N/A",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 PII in PDF or notebook JSON cells.",
                "pii_mitigation_rule": "Inspect `.ipynb` strictly via `json.load()` without executing untrusted notebook cells.",
            },
            "bookingone_usability_assessment": "REFERENCE_LITERATURE_ONLY: Provides academic citation context for CF formulas, HitRate/ARHR metrics, and empirical proof of CF failure under >99.5% hotel booking sparsity.",
        },
        "purposes_A_to_N": build_purposes(["N"], "Academic literature and methodology notebooks (N); 0 local tabular training rows."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 7.5,
                "completeness": 1.0,
                "generalizability": 5.0,
                "vietnam_market_fit": 3.0,
                "trainability": 0.0,
                "evaluability": 2.0,
                "license_terms": 7.0,
                "integration_feasibility": 0.0,
            },
            {
                "reliability": "Published CTU 2014 paper and standard RecSys educational notebooks.",
                "completeness": "Underlying CSV datasets referenced by the 3 notebooks are 100% absent from local disk.",
                "generalizability": "Methodology formulas (Cosine/Pearson/SVD/ALS/HitRate) are standard IR references.",
                "vietnam_market_fit": "CTU paper is Vietnamese e-commerce (perfume); hotel notebook is Canadian hotels.",
                "trainability": "0.0/10 — zero tabular data rows present.",
                "evaluability": "Documents evaluation metric formulas only.",
                "license_terms": "Academic citation permitted.",
                "integration_feasibility": "Not a dataset.",
            },
            "REFERENCE_LITERATURE_OR_CODE_TUTORIAL_ONLY",
        ),
    })

    # DS-04: archive/hotel_bookings.csv (Exact SHA-256 duplicate check!)
    sha_hb = sha256_file(p_hb)
    sha_hb_arch = sha256_file(p_hb_arch)
    assert sha_hb == sha_hb_arch, "SHA-256 mismatch unexpected!"
    datasets.append({
        "dataset_id": "DS-04",
        "dataset_name": "Archive Duplicate Copy of Portugal Hotel Booking Demand Dataset (D:\\Do_An_Tot_Nghiep\\archive\\hotel_bookings.csv)",
        "discovery_status": "DUPLICATE_COPY_OUTSIDE_BC178A",
        "primary_path": p_hb_arch,
        "duplicate_or_related_paths": [p_hb],
        "sha256": sha_hb_arch,
        "size_bytes": os.path.getsize(p_hb_arch),
        "format": "CSV (utf-8)",
        "section_v_20_attributes": {
            "publisher": "Elsevier Data in Brief / Kaggle archive extraction folder (`archive/`)",
            "authors": "Nuno Antonio, Ana de Almeida, Luis Nunes (ISCTE-IUL, Lisbon, Portugal, 2019)",
            "source_url": "https://doi.org/10.1016/j.dib.2018.11.126",
            "version": "100% bit-for-bit identical copy (`SHA-256 == 7c2ae42a7353905ea136e5c2287f17c92c5435826598bfbb8491c6f0c7b1fc06`) of `BookingOne_AI/data/hotel_bookings.csv`",
            "license": {
                "license_name": "CC BY 4.0 upstream paper (UNVERIFIED_LOCALLY — no LICENSE file in `archive/`)",
                "academic_use_allowed": True,
                "commercial_use_allowed": True,
                "commercial_caveat": "Upstream CC BY 4.0 allows reuse with attribution, but Portugal 2015–2017 EUR ADR data is domain-incompatible with Vietnam VND commercial pricing.",
                "local_license_file_present": False,
            },
            "country": "Portugal (2 hotels: Lisbon City Hotel & Algarve Resort Hotel)",
            "currency": "EUR",
            "time_range": "2015-07-01 to 2017-08-31",
            "record_count": int(len(df_hb)),
            "feature_count": int(df_hb.shape[1]),
            "missing_values_by_col": {"children": 4, "country": 488, "agent": 16340, "company": 112593},
            "exact_and_near_duplicates": {
                "exact_file_duplicate_of_BookingOne_AI_data_hotel_bookings_csv": True,
                "sha256_parity_verified": f"{sha_hb_arch} == {sha_hb}",
                "internal_duplicate_rows_after_first": 31994,
            },
            "outliers_anomalies": "100% byte-identical duplicate of `BookingOne_AI/data/hotel_bookings.csv` (`16,855,599` B). Must be deduplicated at manifest level so it is NEVER double-counted or merged with `BookingOne_AI/data/hotel_bookings.csv` (which would cause 100% train/test leakage!).",
            "distribution_stats": {"identical_to_dataset_id": "DS-06", "adr_eur": num_summary(df_hb["adr"])},
            "feature_list": list(df_hb.columns),
            "target_or_labels": "`adr` (EUR) / `is_canceled` (binary)",
            "real_vs_synthetic": "REAL (anonymized PMS bookings from 2 Portuguese hotels).",
            "transaction_vs_listed_price": "TRANSACTIONAL_PMS_ADR (EUR).",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "Upstream PMS export was fully de-identified by Antonio et al. (2019); 0 names, emails, phones, or booking IDs.",
                "pii_mitigation_rule": "Skip duplicate file during training ingestion; read canonical `DS-06` only.",
            },
            "bookingone_usability_assessment": "DUPLICATE_SKIP: Bit-identical copy of `DS-06`. Quarantine from ingestion to prevent duplicate train/test contamination.",
        },
        "purposes_A_to_N": build_purposes(["A", "B", "N"], "Exact duplicate archive copy of DS-06 Portugal EUR hotel booking demand dataset."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 9.0,
                "completeness": 8.0,
                "generalizability": 4.5,
                "vietnam_market_fit": 1.5,
                "trainability": 0.0,
                "evaluability": 0.0,
                "license_terms": 8.0,
                "integration_feasibility": 0.0,
            },
            {
                "reliability": "Authentic Antonio et al. (2019) dataset.",
                "completeness": "Identical 119,390 x 32 schema.",
                "generalizability": "2 hotels in Portugal only.",
                "vietnam_market_fit": "EUR 2015–2017 Portugal rates do not transfer to Vietnam VND.",
                "trainability": "0.0/10 as separate file — must NOT be loaded alongside DS-06 to avoid 100% duplicate leakage.",
                "evaluability": "0.0/10 — redundant duplicate copy.",
                "license_terms": "Upstream CC BY 4.0.",
                "integration_feasibility": "Redundant raw download archive.",
            },
            "DUPLICATE_COPY_DO_NOT_DOUBLE_INGEST",
        ),
    })

    # DS-05: Root ZIP archives, RAR report archive & root temporary snapshots
    p_zip78 = r"D:\Do_An_Tot_Nghiep\bookingone_8_nguon_khao_sat_batch78.zip"
    p_zip01 = r"D:\Do_An_Tot_Nghiep\bookingone_hotel_data_batch01.zip"
    p_tmp_dn = r"D:\Do_An_Tot_Nghiep\tmp\danang.json"
    datasets.append({
        "dataset_id": "DS-05",
        "dataset_name": "Workspace Root Packaging Archives & API Smoke Snapshot (bookingone_8_nguon_khao_sat_batch78.zip, bookingone_hotel_data_batch01.zip, tmp/danang.json)",
        "discovery_status": "DUPLICATE_AND_TEMP_ARTIFACTS_OUTSIDE_BC178A",
        "primary_path": p_zip01,
        "duplicate_or_related_paths": [
            p_zip78,
            p_tmp_dn,
            r"D:\Do_An_Tot_Nghiep\_tmp94_audit.sql",
            r"D:\Do_An_Tot_Nghiep\tổng hợp các thống kê báo cáo.rar",
        ],
        "sha256": sha256_file(p_zip01),
        "size_bytes": os.path.getsize(p_zip01) + os.path.getsize(p_zip78) + os.path.getsize(p_tmp_dn),
        "format": "ZIP / JSON / SQL / RAR5 (headers inspected read-only without extraction)",
        "section_v_20_attributes": {
            "publisher": "BookingOne Internal Packaging & Smoke Testing",
            "authors": "BookingOne Engineering Team",
            "source_url": "NONE (local packaging archives of Batch 01, Batch 78, and historical reports)",
            "version": "Batch 01 & Batch 78 source bundles (2026-11-19)",
            "license": {
                "license_name": "Internal Project Archives (wrapping Wikimedia Commons / public hotel directory metadata)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "Staging & report archives only; 0 commercial verified contracts.",
                "local_license_file_present": False,
            },
            "country": "Vietnam",
            "currency": "N/A (`price_vnd` is null across all archived records)",
            "time_range": "2026-11-19 to 2026-12",
            "record_count": 37,
            "feature_count": 14,
            "missing_values_by_col": {"price_vnd": 37, "room_inventory": 37},
            "exact_and_near_duplicates": {
                "batch78_zip_parity": "7/7 files inside `bookingone_8_nguon_khao_sat_batch78.zip` match `BookingOne/data_import_batch78/bookingone_source_batch_78/*` 100% by SHA-256.",
                "batch01_zip_parity": "7/8 files inside `bookingone_hotel_data_batch01.zip` match `BookingOne/data_import_batch01/bookingone_hotel_data_batch01/*` 100% by SHA-256 (`download_batch.py` matches `.bak`).",
                "reports_rar_header": "`tổng hợp các thống kê báo cáo.rar` (232,978,444 B) contains 266 report `.md`/`.pdf` entries and 0 unique datasets.",
            },
            "outliers_anomalies": "0 zip-bomb or path-traversal (`..`) entries detected; `tmp/danang.json` (16,475 B) is a static saved `/api/recommendations` response for 10 Đà Nẵng reference rooms (`actual_price_vnd: null`).",
            "distribution_stats": {"batch01_zip_entries": 9, "batch78_zip_entries": 8, "tmp_danang_recommendations": 10},
            "feature_list": ["hotel_slug", "hotel_name", "locality", "image_candidates", "source_page_url"],
            "target_or_labels": "N/A",
            "real_vs_synthetic": "REAL (directory metadata archives) + TEST_SNAPSHOT (`tmp/danang.json`).",
            "transaction_vs_listed_price": "N/A (0 prices).",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 PII across all ZIP entries and `tmp/danang.json`.",
                "pii_mitigation_rule": "Inspect archive headers read-only; never re-extract over existing repository directories.",
            },
            "bookingone_usability_assessment": "DUPLICATE_ARCHIVE_SKIP: Already unpacked inside `BookingOne/data_import_batch01` (`DS-12`) and `data_import_batch78` (`DS-13`).",
        },
        "purposes_A_to_N": build_purposes(["C", "L"], "Root packaging ZIP duplicates of hotel catalog batches (C) and temporary API smoke output (L)."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 7.5,
                "completeness": 3.0,
                "generalizability": 2.0,
                "vietnam_market_fit": 7.0,
                "trainability": 0.0,
                "evaluability": 1.0,
                "license_terms": 6.5,
                "integration_feasibility": 0.0,
            },
            {
                "reliability": "Exact SHA-256 verified archive bundles.",
                "completeness": "No room capacities or prices.",
                "generalizability": "Small seed batches (23 + 14 hotels).",
                "vietnam_market_fit": "Vietnamese hotel entities.",
                "trainability": "0.0/10 — redundant ZIP archives.",
                "evaluability": "Smoke snapshot only.",
                "license_terms": "Academic staging metadata.",
                "integration_feasibility": "Already extracted and superseded by live MariaDB catalog.",
            },
            "DUPLICATE_COPY_DO_NOT_DOUBLE_INGEST",
        ),
    })

    # DS-06: BookingOne_AI/data/hotel_bookings.csv
    datasets.append({
        "dataset_id": "DS-06",
        "dataset_name": "Hotel Booking Demand Public Research Dataset — Raw Portugal EUR (BookingOne_AI/data/hotel_bookings.csv)",
        "discovery_status": "EXISTING_BC178A_BASELINE",
        "primary_path": p_hb,
        "duplicate_or_related_paths": [
            p_hb_arch,
            r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\notebooks\01_EDA_Hotel_Booking.ipynb",
        ],
        "sha256": sha_hb,
        "size_bytes": os.path.getsize(p_hb),
        "format": "CSV (utf-8)",
        "section_v_20_attributes": {
            "publisher": "Data in Brief (Elsevier), Vol. 22, pp. 41-49 (2019) / Kaggle mirror",
            "authors": "Nuno Antonio, Ana de Almeida, Luis Nunes (Instituto Universitario de Lisboa / ISCTE-IUL, Portugal)",
            "source_url": "https://doi.org/10.1016/j.dib.2018.11.126",
            "version": "2019 published PMS extract (local mtime 2020-02-13)",
            "license": {
                "license_name": "CC BY 4.0 on upstream Elsevier Data in Brief paper (UNVERIFIED_LOCALLY — no local LICENSE file in BookingOne_AI/data/)",
                "academic_use_allowed": True,
                "commercial_use_allowed": True,
                "commercial_caveat": "Upstream CC BY 4.0 permits reuse with attribution, BUT scientifically prohibited for Vietnam VND commercial pricing (`usable_for_vnd = False`).",
                "local_license_file_present": False,
            },
            "country": "Portugal (1 City Hotel in Lisbon = 79,330 rows; 1 Resort Hotel in Algarve = 40,060 rows; guest nationality `country` spans 177 ISO codes)",
            "currency": "EUR (Euro)",
            "time_range": "2015-07-01 to 2017-08-31 (arrival dates)",
            "record_count": int(len(df_hb)),
            "feature_count": int(df_hb.shape[1]),
            "missing_values_by_col": {c: int(df_hb[c].isna().sum()) for c in df_hb.columns if int(df_hb[c].isna().sum()) > 0},
            "exact_and_near_duplicates": {
                "exact_duplicate_rows_after_first": int(df_hb.duplicated().sum()),
                "exact_duplicate_rows_all_copies": int(df_hb.duplicated(keep=False).sum()),
                "duplicate_nuance": "Dataset lacks a `booking_id` primary key, so group/corporate block bookings booked on the same day with identical attributes appear as exact row duplicates (40,165 rows involved). Must evaluate BOTH chronological full-clean and deduplicated sensitivity!",
            },
            "outliers_anomalies": (
                "1 negative ADR row (-6.38 EUR), 1,959 zero-ADR complimentary rows (0.00 EUR), 1 extreme error outlier (5,400.00 EUR on 1-night City Hotel), "
                "3,793 upper-IQR outliers (>211.00 EUR summer resort peak), 180 rows with `adults == 0` (plus 223 rows with 0 total guests), 715 zero-night stays, "
                "and post-booking leakage columns (`is_canceled`, `reservation_status`, `reservation_status_date`, `assigned_room_type` post-check-in upgrade) that MUST be excluded when predicting pre-booking `adr`!"
            ),
            "distribution_stats": {
                "adr_eur": num_summary(df_hb["adr"]),
                "lead_time_days": num_summary(df_hb["lead_time"]),
                "adults": num_summary(df_hb["adults"]),
                "stays_in_week_nights": num_summary(df_hb["stays_in_week_nights"]),
                "stays_in_weekend_nights": num_summary(df_hb["stays_in_weekend_nights"]),
                "is_canceled_rate": round(float(df_hb["is_canceled"].mean()), 4),
            },
            "feature_list": list(df_hb.columns),
            "target_or_labels": "Primary ML target: `adr` (Average Daily Rate in EUR, continuous regression). Secondary offline classification targets: `is_canceled` (binary cancellation risk) and `market_segment` / `meal` context analysis.",
            "real_vs_synthetic": "REAL (authentic PMS booking records extracted from 2 hotels in Portugal).",
            "transaction_vs_listed_price": "TRANSACTIONAL_BOOKING_ADR (`adr` = sum of lodging transactions divided by total staying nights in EUR, including both non-canceled and canceled reservations).",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 personal names, 0 emails, 0 phone numbers, 0 credit cards; `agent` and `company` are anonymized numeric IDs.",
                "pii_mitigation_rule": "Maintain de-identified numeric codes; drop high-missing `company` (94.31% missing) or encode safely.",
            },
            "bookingone_usability_assessment": (
                "APPROVED FOR OFFLINE ACADEMIC PRICE-ML & CANCELLATION-ML EXPERIMENTS (WAVE 5): "
                "Provides 119,390 authentic hospitality booking records for rigorous strict-chronological (zero boundary-date overlap) benchmarking of Dummy, Ridge, RandomForest, HistGradientBoosting, XGBoost, LightGBM/CatBoost. "
                "STRICT GUARDRAIL: Only 2 Portuguese hotels in EUR (2015–2017) with anonymized room letters A..L and 0 amenity/bed/Vietnam features — MUST NEVER be deployed for Vietnam VND price prediction (`usable_for_vnd = False`)."
            ),
        },
        "purposes_A_to_N": build_purposes(
            ["A", "B", "D", "E", "K", "N"],
            "Covers EUR ADR room price (A), booking lifecycle/cancellations (B), anonymized room codes A..L (D), adult/child/baby party counts (E), market_segment/customer_type proxy for trip context (K), and offline ML research (N).",
        ),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 9.2,
                "completeness": 8.2,
                "generalizability": 4.8,
                "vietnam_market_fit": 1.5,
                "trainability": 9.3,
                "evaluability": 9.2,
                "license_terms": 8.0,
                "integration_feasibility": 2.0,
            },
            {
                "reliability": "Peer-reviewed Elsevier Data in Brief hospitality PMS dataset.",
                "completeness": "Complete core booking/party/date/ADR fields; lacks room amenities, bed types, coordinates, and user_id.",
                "generalizability": "Captures strong 2-year seasonality across 119k bookings, but restricted to only 2 Portuguese properties.",
                "vietnam_market_fit": "Portugal EUR (2015–2017) cannot represent Vietnam VND multi-province pricing.",
                "trainability": "Large tabular sample (81,973 strict chronological train rows) ideal for tree/boosting regression.",
                "evaluability": "Supports strict chronological out-of-time validation/test splits and 500-bootstrap 95% CIs.",
                "license_terms": "Upstream CC BY 4.0 academic & commercial attribution license (add local attribution note).",
                "integration_feasibility": "Strictly offline research benchmark (`0` runtime integration into Vietnam VND checkout/search).",
            },
            "APPROVED_FOR_OFFLINE_TRAINING_AND_EXPERIMENTS",
        ),
    })

    # DS-07: hotel_bookings_clean_v82_7.csv
    datasets.append({
        "dataset_id": "DS-07",
        "dataset_name": "Chronologically Cleaned Portugal EUR ADR Dataset (BookingOne_AI/outputs/report_82_7/hotel_bookings_clean_v82_7.csv)",
        "discovery_status": "EXISTING_BC178A_BASELINE",
        "primary_path": p_hb_clean,
        "duplicate_or_related_paths": [],
        "sha256": sha256_file(p_hb_clean),
        "size_bytes": os.path.getsize(p_hb_clean),
        "format": "CSV (utf-8)",
        "section_v_20_attributes": {
            "publisher": "BookingOne AI Research Pipeline (`src/pipeline_827_audit_train.py`, derived from Antonio et al. 2019)",
            "authors": "BookingOne Engineering Team (derived from Nuno Antonio, Ana de Almeida, Luis Nunes 2019)",
            "source_url": "Derived locally from `BookingOne_AI/data/hotel_bookings.csv` (DOI 10.1016/j.dib.2018.11.126)",
            "version": "v82.7 (2026-11-21 chronological clean export)",
            "license": {
                "license_name": "Derived from CC BY 4.0 upstream dataset (internal research derivative)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "Offline Portugal EUR academic experiment derivative (`usable_for_vnd = False`).",
                "local_license_file_present": False,
            },
            "country": "Portugal",
            "currency": "EUR",
            "time_range": "2015-07-01 to 2017-08-31",
            "record_count": int(len(df_hb_clean)),
            "feature_count": int(df_hb_clean.shape[1]),
            "missing_values_by_col": {c: int(df_hb_clean[c].isna().sum()) for c in df_hb_clean.columns if int(df_hb_clean[c].isna().sum()) > 0},
            "exact_and_near_duplicates": {
                "exact_duplicate_rows_after_first": int(df_hb_clean.duplicated().sum()),
                "exact_duplicate_rows_all_copies": int(df_hb_clean.duplicated(keep=False).sum()),
            },
            "outliers_anomalies": (
                "Filtered `0 < adr < 1000`, `adults >= 1`, `stays_in_weekend_nights + stays_in_week_nights >= 1` (removing 2,209 anomalous rows -> 117,181 rows) and sorted by `arrival_date`. "
                "NOTE FROM BC174/BC178A: Positional 70/15/15 index slicing on this file creates 2 shared boundary dates (`2017-02-12` and `2017-05-22`); Wave 5 must enforce strict date-disjoint cutoffs (`<=2017-02-11` / `2017-02-12..2017-05-21` / `>=2017-05-22`) AND evaluate deduplicated sensitivity!"
            ),
            "distribution_stats": {"adr_eur": num_summary(df_hb_clean["adr"])},
            "feature_list": list(df_hb_clean.columns),
            "target_or_labels": "`adr` (EUR, range 0.26..510.00 EUR)",
            "real_vs_synthetic": "REAL (cleaned derivative of authentic Portugal PMS bookings).",
            "transaction_vs_listed_price": "TRANSACTIONAL_BOOKING_ADR (EUR).",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 PII.",
                "pii_mitigation_rule": "Keep protected file read-only; write any new BC178B strict-split artifacts only under `BookingOne_AI/data/processed/bc178b/` in later authorized waves.",
            },
            "bookingone_usability_assessment": "APPROVED FOR OFFLINE EUR ADR BENCHMARKING (enforce strict 0-boundary-date overlap + deduplicated sensitivity check).",
        },
        "purposes_A_to_N": build_purposes(["A", "B", "D", "E", "K", "N"], "Cleaned chronological EUR ADR derivative for offline ML regression."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 9.2,
                "completeness": 8.5,
                "generalizability": 4.8,
                "vietnam_market_fit": 1.5,
                "trainability": 9.4,
                "evaluability": 9.3,
                "license_terms": 8.0,
                "integration_feasibility": 2.0,
            },
            {
                "reliability": "Deterministic clean pipeline removing negative/zero/5400-EUR errors.",
                "completeness": "0 missing values on all 17 training features.",
                "generalizability": "2 Portuguese properties only.",
                "vietnam_market_fit": "EUR currency & European seasonality.",
                "trainability": "Ready-to-train 117,181 chronological rows.",
                "evaluability": "Reproducible benchmark baseline (`XGBoost Test MAE=26.0158 EUR, R2=0.5815`).",
                "license_terms": "Academic research derivative.",
                "integration_feasibility": "Offline research only.",
            },
            "APPROVED_FOR_OFFLINE_TRAINING_AND_EXPERIMENTS",
        ),
    })

    # DS-08: vihorec_hotels.csv
    datasets.append({
        "dataset_id": "DS-08",
        "dataset_name": "ViHoRec Vietnamese Hotel Metadata Subset (data_import_batch81_1/datasets/vihorec_hotels.csv + ung_vien_khach_san)",
        "discovery_status": "PREVIOUSLY_UNEXPLOITED_FOR_ML_IN_REPO",
        "primary_path": p_vh,
        "duplicate_or_related_paths": [
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\vihorec_candidates_load.sql",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\datasets\vihorec_LICENSE",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\datasets\vihorec_README.md",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\datasets\vihorec_DATASHEET.md",
        ],
        "sha256": sha256_file(p_vh),
        "size_bytes": os.path.getsize(p_vh),
        "format": "CSV (utf-8)",
        "section_v_20_attributes": {
            "publisher": "Hugging Face Datasets (`MinhDS/ViHoRec`) / GitHub (`MinhNguyenDS/ViHoRec`) / arXiv",
            "authors": "Hoang Minh Nguyen (`Nguyen, Hoang Minh`, University of Information Technology — VNU-HCM, 2026)",
            "source_url": "https://arxiv.org/abs/2607.12946 | https://huggingface.co/datasets/MinhDS/ViHoRec | https://github.com/MinhNguyenDS/ViHoRec",
            "version": "2026 release (`hotels.csv` subset ONLY downloaded locally; upstream `interactions.csv` [18,267 rows], `users.csv` [6,832 rows], and `data_content_based_raw.csv` [309 rows] are NOT present on local disk!)",
            "license": {
                "license_name": "CC BY-NC 4.0 (Creative Commons Attribution-NonCommercial 4.0 International — PROVEN by local file `vihorec_LICENSE`)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "STRICT NON-COMMERCIAL RESTRICTION: `vihorec_LICENSE` & `vihorec_DATASHEET.md` explicitly forbid commercial use because underlying data was scraped from Booking.com, Traveloka, and Ivivu. Must remain quarantined in `ung_vien_khach_san` for commercial go-live; only the 11 hotels independently re-verified from official hotel websites exist in `KHACHSAN`.",
                "local_license_file_present": True,
            },
            "country": "Vietnam (9 tourist cities/destinations: Đà Lạt 97, Nha Trang 78, Đà Nẵng 72, Vũng Tàu 68, Phan Thiết 59, Phú Quốc 55, Hội An 47, Huế 45, Quy Nhơn 39)",
            "currency": "N/A (0 price columns in `vihorec_hotels.csv`)",
            "time_range": "2011-10-15 to 2023-12-09 upstream crawl window (static 560-hotel directory table locally)",
            "record_count": int(len(df_vh)),
            "feature_count": int(df_vh.shape[1]),
            "missing_values_by_col": {},
            "exact_and_near_duplicates": {
                "exact_duplicate_rows": int(df_vh.duplicated().sum()),
                "duplicate_name_plus_location": int(df_vh.duplicated(subset=["name", "location"]).sum()),
                "near_duplicate_normalized_name_plus_location": int(df_vh.duplicated(subset=["nn", "location"]).sum()),
            },
            "outliers_anomalies": (
                "ONLY 3 columns (`hotel_id`, `name`, `location`) exist locally (`0` ratings, `0` user interactions, `0` prices, `0` room types, `0` amenities, `0` GPS coordinates)! "
                "Entity overlap audit against live MariaDB `KHACHSAN` (296 public hotels): 7 exact case-insensitive hotel name matches and 30 normalized core-name matches (33 ViHoRec rows <-> 32 public `KHACHSAN` rows); "
                "in `ung_vien_khach_san` (560 rows): 11 `da_xac_minh_nhap` (4 public + 7 hidden reference), 11 `da_co_trong_he_thong` (8 public ref + 1 pending + 2 hidden ref), and 538 `chua_xac_minh`."
            ),
            "distribution_stats": {
                "distinct_hotels": int(df_vh["hotel_id"].nunique()),
                "distinct_locations": int(df_vh["location"].nunique()),
                "hotels_per_location": {k: int(v) for k, v in df_vh["location"].value_counts().items()},
                "overlap_with_296_public_khachsan": {
                    "exact_case_insensitive_names": vh_exact_overlap,
                    "normalized_core_names": vh_norm_overlap,
                    "ung_vien_khach_san_db_status": uv_breakdown,
                },
            },
            "feature_list": ["hotel_id", "name", "location"],
            "target_or_labels": "N/A locally (entity-resolution / candidate hotel directory table).",
            "real_vs_synthetic": "REAL (real Vietnamese hotel names & city locations aggregated from Booking.com, Traveloka, Ivivu).",
            "transaction_vs_listed_price": "N/A (no prices).",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 user rows, 0 emails, 0 phone numbers in `vihorec_hotels.csv`.",
                "pii_mitigation_rule": "Enforce CC BY-NC 4.0 commercial quarantine (`commercial_use_allowed = False`).",
            },
            "bookingone_usability_assessment": (
                "ACADEMIC ENTITY-RESOLUTION & DIRECTORY GAZETTEER ONLY (`INSUFFICIENT_LOCAL_COLUMNS_FOR_CF_OR_PRICE_ML`): "
                "Because `interactions.csv` (18,267 user-hotel ratings) was never downloaded locally and `vihorec_hotels.csv` has only `(hotel_id, name, location)` under CC BY-NC 4.0, "
                "this local file CANNOT train Collaborative Filtering or Price ML; usable only for Vietnamese hotel name normalization / entity-resolution benchmarking."
            ),
        },
        "purposes_A_to_N": build_purposes(["C", "J", "N"], "Vietnamese hotel entity list (C) across 9 tourist destinations (J) for academic entity-resolution research (N)."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 8.0,
                "completeness": 2.5,
                "generalizability": 6.0,
                "vietnam_market_fit": 9.0,
                "trainability": 1.5,
                "evaluability": 4.0,
                "license_terms": 4.5,
                "integration_feasibility": 3.5,
            },
            {
                "reliability": "Documented VNU-HCM UIT datasheet & quality-control pipeline.",
                "completeness": "Local file contains ONLY 3 columns (ID, hotel name, city) — missing interactions, ratings, rooms, amenities, coords, and prices.",
                "generalizability": "Covers 560 hotels across 9 major Vietnam tourist cities.",
                "vietnam_market_fit": "100% real Vietnamese hospitality properties.",
                "trainability": "Cannot train ML/CF models from `(hotel_id, name, location)` alone.",
                "evaluability": "Useful only for fuzzy entity-matching benchmark against `KHACHSAN`.",
                "license_terms": "CC BY-NC 4.0 strictly forbids commercial production deployment.",
                "integration_feasibility": "538/560 unverified rows properly quarantined in `ung_vien_khach_san`.",
            },
            "APPROVED_FOR_ACADEMIC_CATALOG_STAGING_NON_COMMERCIAL_ONLY",
        ),
    })

    # DS-09: hamos_reviews.jsonl
    hr_lang_dist = {k: int(v) for k, v in df_hr["languages"].apply(lambda x: ",".join(sorted(x)) if isinstance(x, list) else str(x)).value_counts().items()}
    hr_split_dist = {k: int(v) for k, v in df_hr["split"].value_counts().items()}
    datasets.append({
        "dataset_id": "DS-09",
        "dataset_name": "HAMOS Multilingual Booking.com Hotel Reviews Corpus (data_import_batch81_1/datasets/hamos_reviews.jsonl)",
        "discovery_status": "PREVIOUSLY_UNEXPLOITED_FOR_ML_IN_REPO",
        "primary_path": p_hr,
        "duplicate_or_related_paths": [
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\datasets\hamos_meta.json",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\datasets\hamos_README.md",
        ],
        "sha256": sha256_file(p_hr),
        "size_bytes": os.path.getsize(p_hr),
        "format": "JSONL (utf-8)",
        "section_v_20_attributes": {
            "publisher": "Mendeley Data Repository (`MENDELEY_DATA`, ID `x46f4y4fpr`)",
            "authors": "Tram Doan (Ho Chi Minh City University of Science — VNU-HCM, ROR `https://ror.org/05jfbgm49`)",
            "source_url": "https://doi.org/10.17632/x46f4y4fpr.4 | https://data.mendeley.com/datasets/x46f4y4fpr",
            "version": "Version 4 (published 2026-10-05T09:10:19.825Z; local file is `metadata/reviews.jsonl`)",
            "license": {
                "license_name": "CC BY 4.0 (Creative Commons Attribution 4.0 International — PROVEN by local `hamos_meta.json`)",
                "academic_use_allowed": True,
                "commercial_use_allowed": "CONDITIONAL_OFFLINE_NLP_ONLY",
                "commercial_caveat": "Mendeley Data license is CC BY 4.0 on the dataset compilation, with standard third-party Booking.com review content caveat: allowed for offline NLP/topic/aspect training with attribution, NEVER to be imported into live `DANHGIA` as fake customer reviews on BookingOne hotels!",
                "local_license_file_present": True,
            },
            "country": "Multilingual international & Vietnam Booking.com hotels (`3,399` distinct numeric `hotel_id`s; `1,093` reviews written in Vietnamese [`1,032` pure `vi` + `61` multilingual `vi`], `168` explicit Vietnam city/country mentions in text)",
            "currency": "N/A (no structured price column)",
            "time_range": "Mendeley Data v1–v4 release (2026-08 to 2026-10; individual review dates omitted in `reviews.jsonl`)",
            "record_count": int(len(df_hr)),
            "feature_count": int(df_hr.shape[1]),
            "missing_values_by_col": {},
            "exact_and_near_duplicates": {
                "duplicate_source_review_id": int(df_hr["source_review_id"].duplicated().sum()),
                "exact_duplicate_review_text": int(df_hr["review_text"].duplicated().sum()),
                "duplicate_note": "189 short generic review texts (e.g., 'Good', 'Tốt', 'Great location') repeat naturally across different hotels/reviews.",
            },
            "outliers_anomalies": (
                "FORENSIC SCHEMA NUANCE: In Batch 81.1, only `metadata/reviews.jsonl` (8,796 rows) and `metadata/images.jsonl` (9,219 rows) were downloaded locally — "
                "upstream `annotations/quads.jsonl` (23,995 ABSA sentiment quadruples) was NOT downloaded to local disk! "
                "Thus `hamos_reviews.jsonl` locally has `review_text`, `languages`, `emoji`, `hotel_id`, and hotel-disjoint `split` (`train=6,156 / dev=1,320 / test=1,320`), "
                "but `0` numeric star-rating or ground-truth polarity labels, and `0` `user_id` column (median 1 review per hotel across 3,399 numeric Booking.com hotel IDs, 0 hotel_id mapping table to BookingOne `KHACHSAN`)."
            ),
            "distribution_stats": {
                "distinct_hotels": int(df_hr["hotel_id"].nunique()),
                "reviews_per_hotel_max": int(df_hr["hotel_id"].value_counts().max()),
                "reviews_per_hotel_median": float(df_hr["hotel_id"].value_counts().median()),
                "languages_breakdown": hr_lang_dist,
                "vietnamese_containing_reviews_total": 1093,
                "hotel_disjoint_split": hr_split_dist,
                "reviews_with_emoji": int(df_hr["emoji"].apply(lambda x: len(x) > 0 if isinstance(x, list) else False).sum()),
                "review_char_length": num_summary(hr_chars),
                "review_word_length": num_summary(hr_words),
            },
            "feature_list": ["source_review_id", "hotel_id", "review_text", "languages", "split", "emoji"],
            "target_or_labels": "Official `languages` tags (`en`, `vi`, `other`), `emoji` list, and official hotel-disjoint `split` (`train/dev/test`); unsupervised Vietnamese/English hospitality aspect & topic clusters (no local polarity label column because `quads.jsonl` is absent locally).",
            "real_vs_synthetic": "REAL (authentic multilingual Booking.com guest reviews).",
            "transaction_vs_listed_price": "N/A (no prices).",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "VERY_LOW_ANONYMIZED",
                "pii_findings": "0 reviewer names/IDs, 0 email regex matches, 0 strict phone regex matches across all 8,796 reviews.",
                "pii_mitigation_rule": "Apply defensive email/phone/URL regex scrubber during text preprocessing and keep strictly offline (0 writes to `DANHGIA`).",
            },
            "bookingone_usability_assessment": (
                "APPROVED FOR OFFLINE VIETNAMESE & MULTILINGUAL HOSPITALITY NLP / TOPIC MODELING / ASPECT EXTRACTION (WAVES 5-7): "
                "Previously 100% unexploited in BookingOne_AI! Its 1,093 authentic Vietnamese hotel reviews + 7,473 English reviews (with pre-built hotel-disjoint train/dev/test splits under CC BY 4.0) "
                "enable genuine Vietnamese hospitality TF-IDF/LDA/NMF aspect-topic discovery, Vietnamese amenity/service keyword extraction aligned to BookingOne's 32 `TIENNGHI` & 46 `DICHVU`, "
                "and cross-lingual sentiment/aspect evaluation alongside `tripadvisor.csv` (`DS-02`)."
            ),
        },
        "purposes_A_to_N": build_purposes(
            ["F", "G", "H", "N"],
            "Multilingual & Vietnamese hotel guest reviews (H) rich in facility/amenity (F) and service (G) expressions for NLP/ABSA research (N).",
        ),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 9.2,
                "completeness": 6.8,
                "generalizability": 8.8,
                "vietnam_market_fit": 8.5,
                "trainability": 7.8,
                "evaluability": 8.2,
                "license_terms": 9.0,
                "integration_feasibility": 6.5,
            },
            {
                "reliability": "Peer-documented Mendeley Data v4 release (HCMUS) with SHA-256 manifest parity and hotel-disjoint splits.",
                "completeness": "0 missing fields in `reviews.jsonl`, but `quads.jsonl` sentiment labels and hotel name lookup are not downloaded locally.",
                "generalizability": "3,399 distinct hotels with strict hotel-disjoint 70/15/15 split preventing hotel memorization.",
                "vietnam_market_fit": "Contains 1,093 real Vietnamese hotel reviews reflecting authentic VN traveler vocabulary & emojis.",
                "trainability": "Directly trains unsupervised Vietnamese/English Topic Models (LDA/NMF), TF-IDF aspect extractors, and language/emoji analyzers.",
                "evaluability": "Official hotel-disjoint `train=6156 / dev=1320 / test=1320` split ensures leakage-free out-of-hotel evaluation.",
                "license_terms": "Proven CC BY 4.0 license via `hamos_meta.json`.",
                "integration_feasibility": "Enriches Vietnamese NLP query-slot/aspect lexicons offline without polluting live `DANHGIA`.",
            },
            "APPROVED_FOR_OFFLINE_TRAINING_AND_EXPERIMENTS",
        ),
    })

    # DS-10: hamos_images.jsonl
    datasets.append({
        "dataset_id": "DS-10",
        "dataset_name": "HAMOS Hospitality Image Metadata & Vietnamese Aspect Captions Corpus (data_import_batch81_1/datasets/hamos_images.jsonl)",
        "discovery_status": "PREVIOUSLY_UNEXPLOITED_FOR_ML_IN_REPO",
        "primary_path": p_hi,
        "duplicate_or_related_paths": [r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\datasets\hamos_meta.json"],
        "sha256": sha256_file(p_hi),
        "size_bytes": os.path.getsize(p_hi),
        "format": "JSONL (utf-8)",
        "section_v_20_attributes": {
            "publisher": "Mendeley Data Repository (`DOI: 10.17632/x46f4y4fpr.4`)",
            "authors": "Tram Doan (Ho Chi Minh City University of Science — VNU-HCM)",
            "source_url": "https://doi.org/10.17632/x46f4y4fpr.4",
            "version": "Version 4 (`metadata/images.jsonl` — raw image binaries intentionally excluded in v4)",
            "license": {
                "license_name": "CC BY 4.0 on metadata/annotations ONLY; Third-Party Copyright Retained on `photo_url` images (`bstatic.com`)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "`hamos_README.md` lines 105-108 explicitly warn: copyright in the original photographs (`r-xx.bstatic.com`, `q-xx.bstatic.com`) remains with third-party rights holders; CC BY 4.0 covers ONLY metadata/captions. NEVER hotlink or download `photo_url` for BookingOne website display!",
                "local_license_file_present": True,
            },
            "country": "Multilingual / Vietnam Booking.com locale crawl (`6,358` of `6,472` non-empty `original_caption` strings are in Vietnamese!)",
            "currency": "N/A",
            "time_range": "2026-10-05 Mendeley v4 release",
            "record_count": int(len(df_hi)),
            "feature_count": int(df_hi.shape[1]),
            "missing_values_by_col": {"original_caption": int((hi_caps == "").sum())},
            "exact_and_near_duplicates": {
                "exact_duplicate_image_id": int(df_hi["image_id"].duplicated().sum()),
                "duplicate_photo_url": int(df_hi["photo_url"].duplicated().sum()),
                "duplicate_image_hash": int(df_hi["image_hash"].duplicated().sum()),
            },
            "outliers_anomalies": "2,747 rows (29.80%) have null/empty `original_caption`; raw image files at `local_path` are not redistributed in v4; 6,358 non-empty captions are Vietnamese room/facility/view descriptions linked 1:N to `hamos_reviews.jsonl` via `source_review_id`.",
            "distribution_stats": {
                "total_image_records": 9219,
                "distinct_source_reviews_linked": int(df_hi["source_review_id"].nunique()),
                "non_empty_captions": int((hi_caps != "").sum()),
                "vietnamese_captions_count": int(hi_caps[hi_caps != ""].str.contains(VN_STRICT_RE).sum()),
                "ascii_english_captions_count": int(hi_caps[hi_caps != ""].apply(lambda s: s.isascii()).sum()),
                "image_order": num_summary(df_hi["image_order"]),
            },
            "feature_list": ["image_id", "source_review_id", "photo_url", "original_caption", "image_order", "image_hash", "local_path"],
            "target_or_labels": "`original_caption` (6,472 user/platform photo captions, 98.24% Vietnamese) paired with `hamos_reviews.jsonl` reviews via `source_review_id`.",
            "real_vs_synthetic": "REAL (authentic Booking.com review-photo metadata & captions).",
            "transaction_vs_listed_price": "N/A",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 emails, 0 phone numbers in `original_caption`.",
                "pii_mitigation_rule": "Use text captions (`original_caption`) offline for Vietnamese hospitality NLP/aspect vocabulary only; NEVER fetch or display `bstatic.com` URLs.",
            },
            "bookingone_usability_assessment": (
                "APPROVED FOR OFFLINE VIETNAMESE CAPTION NLP & MULTIMODAL METADATA JOIN WITH `DS-09`: "
                "Provides 6,358 authentic Vietnamese hotel/room aspect captions joinable via `source_review_id` to `hamos_reviews.jsonl` (using its hotel-disjoint split) "
                "for Vietnamese hospitality topic/aspect modeling. Zero image scraping permitted."
            ),
        },
        "purposes_A_to_N": build_purposes(["F", "H", "N"], "Vietnamese hotel/room review-photo captions (F, H) for offline NLP aspect research (N)."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 8.8,
                "completeness": 7.0,
                "generalizability": 8.0,
                "vietnam_market_fit": 8.5,
                "trainability": 7.2,
                "evaluability": 7.8,
                "license_terms": 7.5,
                "integration_feasibility": 5.5,
            },
            {
                "reliability": "Mendeley Data DOI-verified metadata with perceptual/content `image_hash`.",
                "completeness": "70.20% caption coverage (6,472/9,219); no binary images included by v4 design.",
                "generalizability": "Spans all 8,796 HAMOS reviews across 3,399 hotels.",
                "vietnam_market_fit": "6,358 authentic Vietnamese hospitality photo captions.",
                "trainability": "Valuable Vietnamese short-text corpus for room/amenity/aspect TF-IDF & topic modeling when joined with `DS-09`.",
                "evaluability": "Inherits leak-free hotel-disjoint `train/dev/test` split via `source_review_id`.",
                "license_terms": "CC BY 4.0 on text metadata; third-party photos off-limits for commercial display.",
                "integration_feasibility": "Text-only offline lexicon/NLP enrichment.",
            },
            "APPROVED_FOR_OFFLINE_TRAINING_AND_EXPERIMENTS",
        ),
    })

    # DS-11: Wikidata & OSM Vietnam Hotel Geodata Extracts
    p_wd81 = r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\datasets\wikidata_vn_hotels.json"
    p_wd02 = r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch02\wikidata_vietnam_hotels.json"
    p_osm81 = r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\datasets\osm_vn_hotels.json"
    wd02_data = json.load(open(p_wd02, "r", encoding="utf-8"))
    wd81_data = json.load(open(p_wd81, "r", encoding="utf-8"))
    datasets.append({
        "dataset_id": "DS-11",
        "dataset_name": "Wikidata & OpenStreetMap Vietnam Hotels SPARQL Geodata Extracts (data_import_batch02/wikidata_vietnam_hotels.json & batch81_1/datasets/wikidata_vn_hotels.json + osm_vn_hotels.json)",
        "discovery_status": "PARTIALLY_NEW_BATCH02_PLUS_BC178A_BATCH81_1",
        "primary_path": p_wd02,
        "duplicate_or_related_paths": [p_wd81, p_osm81],
        "sha256": sha256_file(p_wd02),
        "size_bytes": os.path.getsize(p_wd02) + os.path.getsize(p_wd81) + os.path.getsize(p_osm81),
        "format": "JSON (utf-8)",
        "section_v_20_attributes": {
            "publisher": "Wikimedia Foundation (Wikidata Query Service) / OpenStreetMap placeholder",
            "authors": "Wikidata Community Contributors (extracted in Batch 02 & Batch 81.1)",
            "source_url": "https://query.wikidata.org/ | https://www.wikidata.org/",
            "version": "2026-11 SPARQL snapshots (`batch02`: 36 rows x 9 fields; `batch81_1`: 36 rows x 6 fields; `osm_vn_hotels.json`: 0 rows empty `[]`)",
            "license": {
                "license_name": "CC0 1.0 Universal Public Domain Dedication (Upstream Wikidata structured data; UNVERIFIED_LOCALLY due to no standalone CC0 file)",
                "academic_use_allowed": True,
                "commercial_use_allowed": True,
                "commercial_caveat": "Wikidata structured facts/coordinates are CC0 1.0; linked Wikimedia Commons image URLs carry individual CC BY/CC BY-SA licenses governed in `IMAGE_LICENSES.json`.",
                "local_license_file_present": False,
            },
            "country": "Vietnam",
            "currency": "N/A",
            "time_range": "2026-11 snapshot",
            "record_count": len(wd02_data),
            "feature_count": 9,
            "missing_values_by_col": {
                "address_empty_in_batch02": sum(1 for r in wd02_data if not str(r.get("address", "")).strip()),
                "website_empty_in_batch02": sum(1 for r in wd02_data if not str(r.get("website", "")).strip()),
            },
            "exact_and_near_duplicates": {
                "duplicate_wikidata_qid_within_batch02": 36 - len({r["wikidata_qid"] for r in wd02_data}),
                "cross_file_qid_overlap_batch02_vs_batch81_1": len({r["wikidata_qid"] for r in wd02_data} & {r["qid"].split("/")[-1] for r in wd81_data}),
            },
            "outliers_anomalies": "`osm_vn_hotels.json` is an empty 2-byte `[]` placeholder; `wikidata_vietnam_hotels.json` has 100% exact WGS84 coordinates for 36 landmark Vietnamese hotels but 0 room types, 0 amenities, and 0 prices.",
            "distribution_stats": {"batch02_rows": len(wd02_data), "batch81_1_rows": len(wd81_data), "osm_rows": 0},
            "feature_list": ["wikidata_qid", "hotel_name", "description", "locality", "address", "website", "latitude", "longitude", "images"],
            "target_or_labels": "Verified `wikidata_qid` and `(latitude, longitude)` geocoordinates.",
            "real_vs_synthetic": "REAL (public knowledge-graph hotel entities & WGS84 coordinates).",
            "transaction_vs_listed_price": "N/A",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 PII (public hotel landmarks only).",
                "pii_mitigation_rule": "None required beyond standard Wikimedia image attribution.",
            },
            "bookingone_usability_assessment": "ALREADY_INTEGRATED_INTO_CATALOG: Used to verify QIDs and exact GPS coordinates in `KHACHSAN` (`79` hotels with `Wikidata_Qid`); too small (`36` rows, `0` rooms/prices) for standalone ML training.",
        },
        "purposes_A_to_N": build_purposes(["C", "J"], "Verified Vietnam hotel entities (C) and WGS84 coordinates (J)."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 9.0,
                "completeness": 4.0,
                "generalizability": 4.0,
                "vietnam_market_fit": 9.5,
                "trainability": 1.0,
                "evaluability": 5.0,
                "license_terms": 9.5,
                "integration_feasibility": 9.0,
            },
            {
                "reliability": "Verifiable Wikidata QIDs and exact WGS84 coordinates.",
                "completeness": "Only 36 hotels; missing room, bed, amenity, and price tables.",
                "generalizability": "Covers major landmark hotels only.",
                "vietnam_market_fit": "100% real Vietnamese hotels.",
                "trainability": "Geodata lookup table, not an ML training dataset.",
                "evaluability": "Coordinate ground-truth reference.",
                "license_terms": "Wikidata structured facts are CC0 1.0.",
                "integration_feasibility": "Already integrated into MariaDB `KHACHSAN`.",
            },
            "ALREADY_INTEGRATED_CATALOG_PROVENANCE_SOURCE",
        ),
    })

    # DS-12..DS-16: Import Batches 01, 78, 79, 81.1 Mường Thanh, 81.2/81.3 Verified Official VN Hotels
    p_b01 = r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch01\bookingone_hotel_data_batch01\hotel_image_sources.json"
    b01_obj = json.load(open(p_b01, "r", encoding="utf-8"))
    datasets.append({
        "dataset_id": "DS-12",
        "dataset_name": "Batch 01 Wikimedia Commons Vietnam Hotels & Media Staging Package (data_import_batch01/bookingone_hotel_data_batch01/*)",
        "discovery_status": "PREVIOUSLY_UNAUDITED_IMPORT_BATCH_IN_REPO",
        "primary_path": p_b01,
        "duplicate_or_related_paths": [
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch01\bookingone_hotel_data_batch01\bookingone_sources_STAGING.sql",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch01\bookingone_hotel_data_batch01\downloaded_images\download_results.json",
        ],
        "sha256": sha256_file(p_b01),
        "size_bytes": os.path.getsize(p_b01),
        "format": "JSON + SQL",
        "section_v_20_attributes": {
            "publisher": "Wikimedia Commons (`commons.wikimedia.org`, curated by BookingOne Batch 01)",
            "authors": "Wikimedia Commons Photographers (per-file artist/license recorded in `download_results.json`)",
            "source_url": "https://commons.wikimedia.org/ (exact `File:` URLs per image candidate)",
            "version": "bookingone_batch_01_commons_2026_11_19",
            "license": {
                "license_name": "Wikimedia Commons Open Licenses (CC BY / CC BY-SA / CC0 per photo in `download_results.json`)",
                "academic_use_allowed": True,
                "commercial_use_allowed": True,
                "commercial_caveat": "CC BY / CC BY-SA / CC0 Commons photos allow commercial reuse when exact author/license attribution (`Can_Ghi_Nguon_Tac_Gia=1`) and ShareAlike terms are honored.",
                "local_license_file_present": True,
            },
            "country": "Vietnam",
            "currency": "N/A (`price_vnd: null` on all 23 hotels)",
            "time_range": "2026-11-19",
            "record_count": len(b01_obj.get("hotels", [])),
            "feature_count": 16,
            "missing_values_by_col": {"address": 23, "latitude": 23, "longitude": 23, "rating": 23, "price_vnd": 23, "room_inventory": 23},
            "exact_and_near_duplicates": {"duplicate_hotel_slugs": 0},
            "outliers_anomalies": "Explicitly flagged `not_for_live_bookings: true`; 100% null pricing/coordinates/rooms in Batch 01 seed (subsequently enriched and verified in MariaDB + `IMAGE_LICENSES.json`).",
            "distribution_stats": {"hotels_count": len(b01_obj.get("hotels", [])), "downloaded_image_results": 40},
            "feature_list": ["slug", "hotel_name", "locality", "province_hint", "country", "image_candidates"],
            "target_or_labels": "Real hotel exterior/room photo provenance.",
            "real_vs_synthetic": "REAL (authentic Vietnamese hotels & Wikimedia Commons photographs).",
            "transaction_vs_listed_price": "N/A (0 prices).",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 customer PII (public Wikimedia artist attributions only).",
                "pii_mitigation_rule": "Preserve Wikimedia creator attribution strings.",
            },
            "bookingone_usability_assessment": "ALREADY_INTEGRATED_MEDIA_PROVENANCE: Superseded by live `KHACHSAN` and `IMAGE_LICENSES.json` (`1,865` governed images); not an ML training table.",
        },
        "purposes_A_to_N": build_purposes(["C", "J"], "Real Vietnam hotel media & locality seed batch (C, J)."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 8.8,
                "completeness": 3.0,
                "generalizability": 3.5,
                "vietnam_market_fit": 9.5,
                "trainability": 0.5,
                "evaluability": 4.0,
                "license_terms": 9.0,
                "integration_feasibility": 8.5,
            },
            {
                "reliability": "Verified Wikimedia Commons URLs and per-photo licenses.",
                "completeness": "23 hotels only; null prices, coords, and rooms.",
                "generalizability": "Landmark hotels only.",
                "vietnam_market_fit": "100% Vietnam hotels.",
                "trainability": "Media manifest, not tabular ML data.",
                "evaluability": "Audit trail for photo provenance.",
                "license_terms": "Open Creative Commons licenses with attribution.",
                "integration_feasibility": "Already governed in `quan_tri_ban_quyen_anh`.",
            },
            "ALREADY_INTEGRATED_CATALOG_PROVENANCE_SOURCE",
        ),
    })

    # DS-13: Batch 78 hotel_candidates & sources_audit
    p_b78_csv = r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\bookingone_source_batch_78\hotel_candidates.csv"
    df_b78 = pd.read_csv(p_b78_csv)
    datasets.append({
        "dataset_id": "DS-13",
        "dataset_name": "Batch 78 Curated Real Vietnam Hotel Candidates & Source Governance (data_import_batch78/*)",
        "discovery_status": "EXISTING_BC178A_BASELINE_EXPANDED_WITH_SUBFILES",
        "primary_path": p_b78_csv,
        "duplicate_or_related_paths": [
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\bookingone_source_batch_78\hotel_candidates.json",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\bookingone_source_batch_78\sources_audit.csv",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\r78_7_candidates.json",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\r78_8_room_candidates.json",
        ],
        "sha256": sha256_file(p_b78_csv),
        "size_bytes": os.path.getsize(p_b78_csv),
        "format": "CSV + JSON",
        "section_v_20_attributes": {
            "publisher": "BookingOne Batch 78 Source Governance (Wikivoyage / Wikimedia Commons / Official Hotel Pages)",
            "authors": "BookingOne Data Curation Team",
            "source_url": "Documented per row in `source_page_url` and `sources_audit.csv`",
            "version": "Batch 78 (2026-11-19)",
            "license": {
                "license_name": "Public factual hotel directory metadata + Wikimedia CC BY-SA/CC0 photo candidates (`sources_audit.csv`)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "Reference directory facts allowed academically; commercial OTA listing requires direct partner contracts (`HOP_DONG_DOI_TAC`).",
                "local_license_file_present": True,
            },
            "country": "Vietnam",
            "currency": "N/A (`price_vnd: null` on all 14 rows in `hotel_candidates.json`)",
            "time_range": "2026-11-19",
            "record_count": int(len(df_b78)),
            "feature_count": int(df_b78.shape[1]),
            "missing_values_by_col": {c: int(df_b78[c].isna().sum()) for c in df_b78.columns if int(df_b78[c].isna().sum()) > 0},
            "exact_and_near_duplicates": {"exact_duplicate_rows": int(df_b78.duplicated().sum())},
            "outliers_anomalies": "14 curated real Vietnam hotel candidates with 0 prices and 0 room inventory; already promoted into MariaDB `KHACHSAN`.",
            "distribution_stats": {"hotels": 14, "audited_upstream_sources": 8},
            "feature_list": list(df_b78.columns),
            "target_or_labels": "`import_status` / `access_status` provenance flags.",
            "real_vs_synthetic": "REAL (verified Vietnamese hotel directory facts).",
            "transaction_vs_listed_price": "N/A",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 PII.",
                "pii_mitigation_rule": "None required.",
            },
            "bookingone_usability_assessment": "ALREADY_INTEGRATED_INTO_CATALOG: Historical Batch 78 provenance manifest.",
        },
        "purposes_A_to_N": build_purposes(["C", "J"], "Curated Vietnam hotel directory candidates (C) and city locations (J)."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 8.5,
                "completeness": 3.5,
                "generalizability": 3.0,
                "vietnam_market_fit": 9.0,
                "trainability": 0.5,
                "evaluability": 4.0,
                "license_terms": 7.5,
                "integration_feasibility": 8.5,
            },
            {
                "reliability": "Explicit `sources_audit.csv` check of robots/ToS/license status.",
                "completeness": "14 hotels, 0 prices, 0 room capacities.",
                "generalizability": "Small seed sample.",
                "vietnam_market_fit": "Real Vietnam properties.",
                "trainability": "Not an ML training dataset.",
                "evaluability": "Governance audit table.",
                "license_terms": "Academic reference directory compliance.",
                "integration_feasibility": "Already merged into `KHACHSAN`.",
            },
            "ALREADY_INTEGRATED_CATALOG_PROVENANCE_SOURCE",
        ),
    })

    # DS-14: Batch 79 Official Hotel Website & JSON-LD Extracts
    p_b79 = r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch79\batch1_official_extracted.json"
    b79_list = json.load(open(p_b79, "r", encoding="utf-8"))
    datasets.append({
        "dataset_id": "DS-14",
        "dataset_name": "Batch 79 Official Vietnamese Hotel Website & Schema.org JSON-LD Extracts (data_import_batch79..79_9/*.json)",
        "discovery_status": "PREVIOUSLY_UNAUDITED_IMPORT_BATCH_IN_REPO",
        "primary_path": p_b79,
        "duplicate_or_related_paths": [
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch79\batch1_downloaded_manifest.json",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch79\audit_108_inventory.json",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch79_4\r79_4_candidates.json",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch79_6\r79_6_candidates.json",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch79_8\r79_8_candidates.json",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch79_9\r79_9_candidates.json",
        ],
        "sha256": sha256_file(p_b79),
        "size_bytes": os.path.getsize(p_b79),
        "format": "JSON (utf-8)",
        "section_v_20_attributes": {
            "publisher": "Official First-Party Vietnamese Hotel Websites (extracted in Batch 79..79.9)",
            "authors": "BookingOne Batch 79 Official Catalog Verification Pipeline",
            "source_url": "Official property URLs per record (`home`, `rooms_url`, e.g., `libertycentralsaigoncitypoint.com`, `saigon.newworldhotels.com`)",
            "version": "Batch 79.0–79.9 (2026-11-19..2026-11-20)",
            "license": {
                "license_name": "First-party published hotel directory facts (`academic_reference_unlicensed_for_commercial` on hotel website photos)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "Factual property/room attributes are usable for academic `reference` catalog; commercial use of hotel-owned media requires signed `HOP_DONG_DOI_TAC` (`0/1,865` currently `commercial_verified`).",
                "local_license_file_present": False,
            },
            "country": "Vietnam",
            "currency": "N/A (0 room price columns in Batch 79 JSON extracts)",
            "time_range": "2026-11-19..2026-11-20",
            "record_count": len(b79_list),
            "feature_count": 14,
            "missing_values_by_col": {"meta_desc_empty": sum(1 for r in b79_list if not str(r.get("meta_desc", "")).strip())},
            "exact_and_near_duplicates": {"duplicate_hotel_ids": 0},
            "outliers_anomalies": "Raw scrape lists include website UI icons (`visa.png`, `facebook.png`) which were subsequently filtered out during BC177/BC178 real-photo governance.",
            "distribution_stats": {"batch1_official_hotels": len(b79_list), "audit_108_total_hotels": 108},
            "feature_list": ["id", "name", "city", "tinh_id", "stars", "type", "home", "rooms_url", "jsonld", "title", "meta_desc", "room_headings"],
            "target_or_labels": "Official room headings & property verification.",
            "real_vs_synthetic": "REAL (official Vietnamese hotel websites).",
            "transaction_vs_listed_price": "N/A",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 personal customer PII (public business contact info in Schema.org JSON-LD only).",
                "pii_mitigation_rule": "Do not expose any non-public contact fields.",
            },
            "bookingone_usability_assessment": "ALREADY_INTEGRATED_INTO_CATALOG: Upstream raw extraction cache already normalized into MariaDB `KHACHSAN` and `LOAI_PHONG`.",
        },
        "purposes_A_to_N": build_purposes(["C", "D", "J"], "Official Vietnamese hotel & room-heading extracts (C, D, J)."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 8.8,
                "completeness": 5.0,
                "generalizability": 5.0,
                "vietnam_market_fit": 9.5,
                "trainability": 1.0,
                "evaluability": 5.0,
                "license_terms": 6.5,
                "integration_feasibility": 9.0,
            },
            {
                "reliability": "Direct official hotel domain verification.",
                "completeness": "Lacks structured numeric capacities and prices until normalized into MariaDB.",
                "generalizability": "Covers ~60+ major 4-5 star Vietnam hotels across sub-batches.",
                "vietnam_market_fit": "100% real Vietnamese hotels.",
                "trainability": "Staging crawl JSON, already normalized in MariaDB (`DS-21`).",
                "evaluability": "URL provenance proof for `KHACHSAN.Website_Nguon`.",
                "license_terms": "Academic reference allowed; commercial partner contract required for go-live.",
                "integration_feasibility": "Already integrated into live MariaDB.",
            },
            "ALREADY_INTEGRATED_CATALOG_PROVENANCE_SOURCE",
        ),
    })

    # DS-15: verified_muongthanh_batch.json
    p_mt = r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\verified_muongthanh_batch.json"
    mt_list = json.load(open(p_mt, "r", encoding="utf-8"))
    mt_total_rooms = sum(len(h.get("rooms", [])) for h in mt_list)
    datasets.append({
        "dataset_id": "DS-15",
        "dataset_name": "Verified Official Mường Thanh Hospitality 59-Hotel & Room Catalog Batch (data_import_batch81_1/verified_muongthanh_batch.json)",
        "discovery_status": "EXISTING_BC178A_BASELINE",
        "primary_path": p_mt,
        "duplicate_or_related_paths": [r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_1\datasets\muongthanh_urls.json"],
        "sha256": sha256_file(p_mt),
        "size_bytes": os.path.getsize(p_mt),
        "format": "JSON (utf-8)",
        "section_v_20_attributes": {
            "publisher": "Mường Thanh Hospitality Official Property Portals (`*.muongthanh.com`)",
            "authors": "Mường Thanh Group (structured & verified by BookingOne Batch 81.1)",
            "source_url": "https://muongthanh.com / official `*.muongthanh.com` subdomains recorded per hotel",
            "version": "Batch 81.1 (2026-11-20)",
            "license": {
                "license_name": "Publicly published official hotel specifications (`Trang_Thai='reference'`, academic reference only; commercial go-live requires partner contract)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "Non-bookable `reference` catalog facts allowed for thesis research; commercial booking/media use requires signed Mường Thanh partner agreement.",
                "local_license_file_present": False,
            },
            "country": "Vietnam (nationwide Mường Thanh Luxury/Grand/Holiday/Hotel chain across 20+ provinces)",
            "currency": "N/A (0 numeric price fields in `verified_muongthanh_batch.json`)",
            "time_range": "2026-11-20 snapshot",
            "record_count": len(mt_list),
            "feature_count": 11,
            "missing_values_by_col": {},
            "exact_and_near_duplicates": {"duplicate_websites": 0},
            "outliers_anomalies": f"Contains {len(mt_list)} verified hotels and {mt_total_rooms} nested room specifications, but official room pages frequently omit explicit numeric adult/child occupancy caps and nightly prices (handled via BC178 4-state `CONDITIONAL_FIT` / `UNKNOWN_CAPACITY` in MariaDB).",
            "distribution_stats": {"hotels_count": len(mt_list), "nested_rooms_count": mt_total_rooms},
            "feature_list": ["name", "address", "dslug", "tinh_name", "dvhc_slug", "lat", "lng", "website", "stars", "hotel_imgs", "rooms"],
            "target_or_labels": "Official Vietnamese hotel & room specifications (`Trang_Thai='reference'`).",
            "real_vs_synthetic": "REAL (100% authentic Mường Thanh properties across Vietnam).",
            "transaction_vs_listed_price": "N/A (0 prices in JSON).",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 PII.",
                "pii_mitigation_rule": "None required.",
            },
            "bookingone_usability_assessment": "ALREADY_INTEGRATED_INTO_CATALOG: All 59 hotels live in MariaDB `KHACHSAN` (`Nguon_Du_Lieu='MuongThanh Official (BC81.1)'`) powering Content-Based & Hybrid recommendations (`DS-21`).",
        },
        "purposes_A_to_N": build_purposes(["C", "D", "E", "F", "J"], "Official Vietnam hotel chain properties (C), room types (D), bed/area specs (E), facilities (F), and GPS coordinates (J)."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 9.3,
                "completeness": 7.0,
                "generalizability": 7.2,
                "vietnam_market_fit": 9.8,
                "trainability": 5.5,
                "evaluability": 7.5,
                "license_terms": 6.8,
                "integration_feasibility": 9.5,
            },
            {
                "reliability": "100% verified first-party Mường Thanh subdomains and exact coordinates.",
                "completeness": "Complete address, stars, GPS, and room names/areas; lacks prices and explicit numeric occupancy caps on some rooms.",
                "generalizability": "Broadest single hotel chain coverage across North/Central/South Vietnam.",
                "vietnam_market_fit": " quintessential domestic Vietnamese hotel chain.",
                "trainability": "Feeds Content-Based TF-IDF/Cosine via live MariaDB `DS-21` (no prices for Price ML).",
                "evaluability": "Ground-truth official URLs per property.",
                "license_terms": "Academic `reference` compliant; commercial requires partner contract.",
                "integration_feasibility": "100% live in `KHACHSAN` & `LOAI_PHONG`.",
            },
            "ALREADY_INTEGRATED_CATALOG_PROVENANCE_SOURCE",
        ),
    })

    # DS-16: Batch 81.2 & 81.3 Verified 6 Provinces & Verified ViHoRec Official Hotels + Rooms
    p_812 = r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_2\verified_6_provinces.json"
    p_813 = r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_3\verified_vihorec_batch.json"
    p_r6p = r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_3\rooms_6p.json"
    l_812 = json.load(open(p_812, "r", encoding="utf-8"))
    l_813 = json.load(open(p_813, "r", encoding="utf-8"))
    l_r6p = json.load(open(p_r6p, "r", encoding="utf-8"))
    datasets.append({
        "dataset_id": "DS-16",
        "dataset_name": "Batch 81.2 & 81.3 Official Website-Verified Provincial & ViHoRec Cross-Checked Hotels (verified_6_provinces.json, verified_vihorec_batch.json, rooms_6p.json)",
        "discovery_status": "PREVIOUSLY_UNAUDITED_IMPORT_BATCH_IN_REPO",
        "primary_path": p_812,
        "duplicate_or_related_paths": [
            p_813,
            p_r6p,
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_2\rooms_probe.json",
            r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch81_3\vihorec_rooms_cache.json",
        ],
        "sha256": sha256_file(p_812),
        "size_bytes": os.path.getsize(p_812) + os.path.getsize(p_813) + os.path.getsize(p_r6p),
        "format": "JSON (utf-8)",
        "section_v_20_attributes": {
            "publisher": "Official First-Party Vietnamese Hotel Websites (verified in Batch 81.2 & 81.3)",
            "authors": "BookingOne Catalog Verification Pipeline",
            "source_url": "Official hotel URLs recorded per entry (`anamandara-resort.com`, `silkpathhotel.com`, `indochinepalace.com`, `themiracentralpark.com.vn`, `aurorahotelplaza.com`, etc.)",
            "version": "Batch 81.2 & 81.3 (2026-11-20)",
            "license": {
                "license_name": "Independently verified first-party official website directory facts (`Trang_Thai='reference'`; detached from ViHoRec CC BY-NC text by re-collecting directly from official hotel websites)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "Reference catalog facts for academic thesis; commercial go-live requires direct partner contracts.",
                "local_license_file_present": False,
            },
            "country": "Vietnam (Đồng Tháp, Đồng Nai, Bình Dương, Đà Lạt, Huế, Nha Trang, Đà Nẵng, Hội An)",
            "currency": "N/A (0 prices in JSON)",
            "time_range": "2026-11-20",
            "record_count": len(l_812) + len(l_813),
            "feature_count": 10,
            "missing_values_by_col": {},
            "exact_and_near_duplicates": {"duplicate_urls": 0},
            "outliers_anomalies": "Covers 11 provincial hotels (`verified_6_provinces.json`) + 11 official-website-verified hotels originally spotted in ViHoRec (`verified_vihorec_batch.json`) + 7 room catalogs (`rooms_6p.json`); 0 prices.",
            "distribution_stats": {"batch81_2_hotels": len(l_812), "batch81_3_hotels": len(l_813), "rooms_6p_hotels": len(l_r6p)},
            "feature_list": ["name", "tinh", "dvhc", "addr", "lat", "lng", "stars", "loai", "url", "imgs"],
            "target_or_labels": "Verified hotel & room catalog attributes.",
            "real_vs_synthetic": "REAL (first-party official Vietnamese hotel domains).",
            "transaction_vs_listed_price": "N/A",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 PII.",
                "pii_mitigation_rule": "None required.",
            },
            "bookingone_usability_assessment": "ALREADY_INTEGRATED_INTO_CATALOG: Promoted into MariaDB `KHACHSAN` & `LOAI_PHONG` (`DS-21`).",
        },
        "purposes_A_to_N": build_purposes(["C", "D", "J"], "Official provincial Vietnam hotel & room specs (C, D, J)."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 9.1,
                "completeness": 6.5,
                "generalizability": 5.5,
                "vietnam_market_fit": 9.6,
                "trainability": 2.0,
                "evaluability": 7.0,
                "license_terms": 7.0,
                "integration_feasibility": 9.5,
            },
            {
                "reliability": "Direct first-party URL + SHA-256 image verification.",
                "completeness": "Complete coords, stars, addresses, and room names; 0 prices.",
                "generalizability": "Expands provincial diversity (Đồng Tháp, Đồng Nai, Huế, Đà Lạt).",
                "vietnam_market_fit": "100% authentic regional Vietnamese hotels.",
                "trainability": "Consumed via unified MariaDB catalog `DS-21`.",
                "evaluability": "Traceable official URLs.",
                "license_terms": "Academic `reference` compliant.",
                "integration_feasibility": "Already live in MariaDB.",
            },
            "ALREADY_INTEGRATED_CATALOG_PROVENANCE_SOURCE",
        ),
    })

    # DS-17: IMAGE_LICENSES.json + wikimedia_pool/licenses.json + vietnam-provinces.json
    p_img_lic = r"D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san\assets\images\IMAGE_LICENSES.json"
    p_wm_lic = r"D:\Do_An_Tot_Nghiep\BookingOne\database\wikimedia_pool\licenses.json"
    p_vn_prov = r"D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san\assets\data\vietnam-provinces.json"
    datasets.append({
        "dataset_id": "DS-17",
        "dataset_name": "Governed Media Copyright Ledger & Vietnam Administrative Geography JSONs (IMAGE_LICENSES.json [1,865], wikimedia_pool/licenses.json, vietnam-provinces.json [45])",
        "discovery_status": "EXISTING_BC178A_BASELINE_PLUS_GEOGRAPHY_JSON",
        "primary_path": p_img_lic,
        "duplicate_or_related_paths": [p_wm_lic, p_vn_prov],
        "sha256": sha256_file(p_img_lic),
        "size_bytes": os.path.getsize(p_img_lic),
        "format": "JSON (utf-8)",
        "section_v_20_attributes": {
            "publisher": "BookingOne BC177/BC178 Media & Geography Governance",
            "authors": "BookingOne Engineering Team + Wikimedia Commons Authors",
            "source_url": "Per-asset Wikimedia Commons / official hotel URLs inside `IMAGE_LICENSES.json`",
            "version": "v2.4-bc178 (2026-12-07, 3-way parity with `quan_tri_ban_quyen_anh` = 1,865 assets)",
            "license": {
                "license_name": "Mixed per-asset governance: Wikimedia CC BY / CC BY-SA / CC0 (`cc_attribution_required` / `cc0_public_domain`) + `academic_reference_unlicensed_for_commercial` (`0/1,865` `commercial_verified`)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "`0/1,865` images have signed commercial hotel partner contracts (`commercial_verified = 0`); commercial go-live remains gated on `GATE 18`.",
                "local_license_file_present": True,
            },
            "country": "Vietnam (`vietnam-provinces.json` covers 45 destinations/provinces)",
            "currency": "N/A",
            "time_range": "2026-11-19 to 2026-12-07",
            "record_count": 1865,
            "feature_count": 7,
            "missing_values_by_col": {},
            "exact_and_near_duplicates": {"three_way_disk_db_json_parity": "1,865 / 1,865 exact match (`0` orphan/broken assets)"},
            "outliers_anomalies": "0 AI-generated or generic stock placeholders remain active after BC177/BC178 purge.",
            "distribution_stats": {"governed_images": 1865, "vietnam_destinations_json": 45},
            "feature_list": ["file_path", "sha256", "hotel_id", "source_url", "author", "license", "commercial_verified"],
            "target_or_labels": "Copyright status & perceptual/SHA-256 deduplication governance.",
            "real_vs_synthetic": "REAL (100% real photographs & real Vietnam province coordinates).",
            "transaction_vs_listed_price": "N/A",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 customer PII.",
                "pii_mitigation_rule": "Retain photographer attribution.",
            },
            "bookingone_usability_assessment": "GOVERNANCE_AND_GEOGRAPHY_METADATA: Ensures 100% real-photo integrity on AI recommendation cards and province centroid lookups.",
        },
        "purposes_A_to_N": build_purposes(["C", "D", "J"], "Media license ledger for hotels/rooms (C, D) and Vietnam destination coordinates (J)."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 9.8,
                "completeness": 9.5,
                "generalizability": 7.0,
                "vietnam_market_fit": 9.8,
                "trainability": 0.0,
                "evaluability": 9.5,
                "license_terms": 8.5,
                "integration_feasibility": 10.0,
            },
            {
                "reliability": "Cryptographic SHA-256 + pHash/dHash/aHash 3-way verified.",
                "completeness": "Covers 100% of 1,865 active media files and 45 provinces.",
                "generalizability": "Complete Vietnam media/geography governance schema.",
                "vietnam_market_fit": "Tailored to Vietnam destinations.",
                "trainability": "Governance metadata, not an ML training set.",
                "evaluability": "100% auditable license trail.",
                "license_terms": "Transparently separates academic vs commercial rights (`0` commercial inflation).",
                "integration_feasibility": "Fully integrated.",
            },
            "GOVERNANCE_AND_PROVENANCE_LEDGER",
        ),
    })

    # DS-18: bookingone_vnd_price_dataset.csv (+ bookingone_vnd_price_quality_report.json)
    datasets.append({
        "dataset_id": "DS-18",
        "dataset_name": "Frozen BC164 Internal VND Price Audit Export & Readiness Gate Report (BookingOne_AI/data/bookingone_vnd_price_dataset.csv + bookingone_vnd_price_quality_report.json)",
        "discovery_status": "EXISTING_BC178A_BASELINE",
        "primary_path": p_vnd,
        "duplicate_or_related_paths": [p_vnd_rep],
        "sha256": sha256_file(p_vnd),
        "size_bytes": os.path.getsize(p_vnd),
        "format": "CSV + JSON (utf-8)",
        "section_v_20_attributes": {
            "publisher": "BookingOne Internal Data-Readiness Gate (`BookingOne_AI/src/xay_dung_du_lieu_gia_vnd.py`)",
            "authors": "BookingOne AI Team (frozen BC164, 2026-12-05)",
            "source_url": "Internal SQL snapshot from local MariaDB `ql_datphongkhachsan` (`GIA_PHONG` + non-cancelled `DATPHONG_PHONG`)",
            "version": "BC164 frozen snapshot (`2026-12-05T16:52:42+07:00`, `readiness = 'CHUA_DU_DU_LIEU'`)",
            "license": {
                "license_name": "Internal Academic Thesis Audit Artifact (contains synthetic demo & flat QA fixtures — NOT open data and NOT valid for commercial ML)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "Contains `0` verified commercial paid VND rows; locked at `CHUA_DU_DU_LIEU` for both academic production claims and commercial pricing.",
                "local_license_file_present": False,
            },
            "country": "Vietnam",
            "currency": "VND (Vietnamese Đồng)",
            "time_range": "2026-04-28 to 2027-12-04 (rolling QA calendar & demo orders)",
            "record_count": int(len(df_vnd)),
            "feature_count": int(df_vnd.shape[1]),
            "missing_values_by_col": {c: int(df_vnd[c].isna().sum()) for c in df_vnd.columns if int(df_vnd[c].isna().sum()) > 0},
            "exact_and_near_duplicates": {
                "exact_full_row_duplicates": int(df_vnd.duplicated().sum()),
                "duplicate_room_price_pairs_ma_loai_phong_gia_1dem": int(df_vnd.duplicated(subset=["ma_loai_phong", "gia_1dem_thuc_te_vnd"]).sum()),
                "flat_calendar_clones_on_6_public_qa_rooms": 2196,
                "flat_schedule_inflation_ratio": 367.0,
            },
            "outliers_anomalies": (
                "FORENSIC DISSECTION OF ALL 2,435 ROWS (PROVEN UNSUITABLE FOR VND ML TRAINING): "
                "(1) 2,202 rows (90.43%) = 552 `admin_manual` + 1,650 `rolling_calendar` are just 6 static QA room prices (`429,030; 1,050,000; 1,250,000; 1,600,000; 2,200,000; 3,200,000` VND on `KS #1..#4`) "
                "flat-copied across 367 days (`367.0x` inflation, `0` dates with seasonal/weekend variation — random split yields fake `R2=1.0000` memorization leakage, while deduplicated Leave-One-Hotel-Out GroupKFold collapses to `N=6` rows with negative `R2`!); "
                "(2) 227 rows (9.32%) = 130 `legacy_seed` `GIA_PHONG` + 97 `r73_demo_orders` `DATPHONG_PHONG` belong to 46 quarantined hidden `[Demo]` hotels (`An_Danh_Muc_Chinh=1`) following a deterministic `1.00x / 1.35x / 1.85x` synthetic multiplier formula (95.35% match across 41/43 multi-room demo hotels); "
                "(3) 6 rows (0.25%) = 3 VNPAY Sandbox test lines + 3 legacy unverified internal QA booking lines; "
                "(4) `verified_commercial_paid_rows = 0` (`0` VND)."
            ),
            "distribution_stats": {
                "gia_1dem_thuc_te_vnd_all_2435": num_summary(df_vnd["gia_1dem_thuc_te_vnd"]),
                "real_distinct_public_qa_hotels_in_csv": int(vnd_rep["real_distinct_hotels"]),
                "real_distinct_public_qa_rooms_in_csv": int(vnd_rep["real_distinct_room_types"]),
                "real_distinct_public_qa_price_points": int(vnd_rep["real_distinct_price_points"]),
                "verified_commercial_paid_rows": int(vnd_rep["verified_commercial_paid_rows"]),
            },
            "feature_list": list(df_vnd.columns),
            "target_or_labels": "`gia_1dem_thuc_te_vnd` (VND) + readiness verdict `CHUA_DU_DU_LIEU`.",
            "real_vs_synthetic": "SYNTHETIC_AND_QA_FLAT_CLONED (90.43% 367x flat-cloned QA prices + 9.32% synthetic `1.00x/1.35x/1.85x` hidden demo + 0.25% sandbox/QA tests; 0% real commercial market transactions).",
            "transaction_vs_listed_price": "MIXED_QA_CALENDAR_AND_SYNTHETIC_DEMO (2,332 `GIA_PHONG` QA/demo calendar rows + 103 non-commercial QA/demo/sandbox `DATPHONG_PHONG` rows; 0 real commercial transactions).",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 user/customer columns, 0 emails, 0 phones.",
                "pii_mitigation_rule": "Keep protected BC164 snapshot 100% read-only (`SHA-256 256d8dcd...`).",
            },
            "bookingone_usability_assessment": (
                "QUARANTINED FROM PRODUCTION ML TRAINING (`INSUFFICIENT_DATA` / `CHUA_DU_DU_LIEU`): "
                "May ONLY be used in Wave 5 as a negative-control / anti-leakage diagnostic proof showing why flat-calendar cloning (367x) and synthetic `1.00x/1.35x/1.85x` demo rows MUST be rejected by BookingOne's readiness gate (`W2-AI-01`)."
            ),
        },
        "purposes_A_to_N": build_purposes(
            ["A", "B", "L", "M", "N"],
            "Audits VND room price readiness (A) across QA/sandbox bookings (B, L) and synthetic demo/flat-cloned rows (M) for anti-leakage research (N).",
        ),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 9.0,
                "completeness": 3.0,
                "generalizability": 0.5,
                "vietnam_market_fit": 3.0,
                "trainability": 0.0,
                "evaluability": 8.5,
                "license_terms": 8.0,
                "integration_feasibility": 9.0,
            },
            {
                "reliability": "Provenance-tagged audit export that honestly exposes every synthetic/flat segment.",
                "completeness": "Collapses to N=6 distinct public QA price points (0 temporal variation, 0 commercial bookings).",
                "generalizability": "0.5/10 — N=6 QA prices across 4 QA hotels cannot generalize to Vietnam's hotel market.",
                "vietnam_market_fit": "VND schema is correct, but values are internal QA fixtures and synthetic demo multipliers.",
                "trainability": "0.0/10 — scientifically untrainable for generalizable VND price regression (`CHUA_DU_DU_LIEU`).",
                "evaluability": "Excellent negative-control benchmark for testing anti-inflation & anti-leakage validators (`W2-AI-01`).",
                "license_terms": "100% internal academic artifact.",
                "integration_feasibility": "`bookingone_vnd_price_quality_report.json` is already integrated live into `GET /api/price-model-status` to enforce `CHUA_DU_DU_LIEU`.",
            },
            "QUARANTINED_INSUFFICIENT_OR_LEAKAGE_RISK",
        ),
    })

    # DS-19: Agent-Authored Recommendation Benchmarks & Holdout Scenarios
    p_s17 = r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\tests\bc176_human_relevance_rubric.json"
    p_s23 = r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\tests\bc177_domain_rule_benchmark.json"
    p_h14 = r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\tests\bc178_holdout_scenarios.json"
    datasets.append({
        "dataset_id": "DS-19",
        "dataset_name": "Agent-Authored Domain Recommendation Benchmarks & 4-State Holdout Suites (bc177_domain_rule_benchmark.json [S01..S23], bc178_holdout_scenarios.json [H01..H14], bc176_human_relevance_rubric.json [S01..S17])",
        "discovery_status": "EXISTING_BC178A_BASELINE",
        "primary_path": p_h14,
        "duplicate_or_related_paths": [
            p_s23,
            p_s17,
            r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\outputs\report_82_8_cases.json",
        ],
        "sha256": sha256_file(p_h14),
        "size_bytes": os.path.getsize(p_h14) + os.path.getsize(p_s23) + os.path.getsize(p_s17),
        "format": "JSON (utf-8)",
        "section_v_20_attributes": {
            "publisher": "BookingOne AI Quality Assurance & Evaluation Suite (`BookingOne_AI/tests/`)",
            "authors": "BookingOne Autonomous Engineering Agents (`External Human Annotators = 0`, transparently disclosed in metadata)",
            "source_url": "NONE (internal domain-rule specification benchmarks)",
            "version": "BC176 (`S01..S17`), BC177 (`S01..S23`), BC178 (`H01..H14` frozen pre-Wave 2; `H07` latency-profiled in Wave 3C with 0 ranking changes)",
            "license": {
                "license_name": "Internal Academic Test & Evaluation Suite",
                "academic_use_allowed": True,
                "commercial_use_allowed": True,
                "commercial_caveat": "100% first-party test specifications; must never be misrepresented as an external human user study.",
                "local_license_file_present": False,
            },
            "country": "Vietnam (6 regions, 41 landmarks, 23+ provinces)",
            "currency": "VND",
            "time_range": "2026-12-06 to 2026-12-07",
            "record_count": 37,
            "feature_count": 10,
            "missing_values_by_col": {},
            "exact_and_near_duplicates": {
                "s17_superseded_by_s23": "`bc176_human_relevance_rubric.json` (17 scenarios) is an ancestor subset superseded by `bc177_domain_rule_benchmark.json` (`S01..S23`); `H01..H14` is query-disjoint from `S01..S23`.",
            },
            "outliers_anomalies": (
                "FORENSIC PROVENANCE CAVEATS (DR-06 & DR-07): (1) 0 external human annotators (`Cohen's Kappa = N/A`); "
                "(2) `H06` (8A/1R) and `H07` (4A+2C/1R+HCM+bunk) are impossible zero-match diagnostic scenarios, and `H05` & `H13` are 2-room combo scenarios; "
                "(3) `H07` is classified as `PROFILING_TOUCHED_LATENCY_TUNED_HOLDOUT`; "
                "(4) Precision@10 must always be reported across all 4/5 denominator & grade-threshold variants (`1.0000` adaptive grade>=1 vs `0.9424` adaptive grade>=2 vs `0.4727` fixed K=10 grade>=1 vs `0.4273` classical IR fixed K=10 grade>=2)."
            ),
            "distribution_stats": {"dev_scenarios_S01_S23": 23, "holdout_scenarios_H01_H14": 14, "ranked_holdout_queries": 11, "zero_match_holdout_queries": 2},
            "feature_list": ["scenario_id", "query_payload", "hard_constraints", "expected_capacity_states", "relevance_grades_0_to_3"],
            "target_or_labels": "4-level domain-rule relevance grades (`0..3`), hard-constraint CSR assertions, and zero-match relaxation diagnostics.",
            "real_vs_synthetic": "AGENT_AUTHORED_TEST_SPECIFICATION (structured test queries evaluated against real MariaDB Vietnam catalog `DS-21`).",
            "transaction_vs_listed_price": "LISTED_AND_QA_BUDGET_CONSTRAINTS (VND budget filters).",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 PII.",
                "pii_mitigation_rule": "Keep protected benchmark JSONs 100% read-only (`0` byte modifications); add any new BC178B scenarios only in separate BC178B evaluation files.",
            },
            "bookingone_usability_assessment": (
                "AUTHORITATIVE RECOMMENDER EVALUATION BENCHMARK (WAVES 6-8): "
                "Use `S01..S23` strictly as dev/ablation tuning set and `H01..H14` strictly as locked out-of-sample regression holdout (never fit continuous weights on `H01..H14`!), reporting all 4 Precision@K variants and 3 NDCG@K pools honestly."
            ),
        },
        "purposes_A_to_N": build_purposes(
            ["A", "D", "E", "F", "G", "J", "K", "L", "N"],
            "Tests budget (A), room/combo (D), 4-state capacity/beds (E), amenities (F), services (G), landmarks (J), trip_type (K) as test/eval data (L, N).",
        ),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 8.8,
                "completeness": 8.5,
                "generalizability": 7.2,
                "vietnam_market_fit": 9.5,
                "trainability": 5.0,
                "evaluability": 9.4,
                "license_terms": 10.0,
                "integration_feasibility": 9.5,
            },
            {
                "reliability": "Deterministic, SHA-256 locked scenario specifications.",
                "completeness": "Covers single-room, multi-room, 4-state capacity, OR-group beds, 41 landmarks, services, and zero-match diagnostics.",
                "generalizability": "37 total scenarios (`23` dev + `14` holdout); lacks real user clickthrough noise.",
                "vietnam_market_fit": "100% Vietnam destinations, VND budgets, and Vietnamese natural-language queries.",
                "trainability": "Small query count (`23` dev queries) permits low-DOF weight calibration / rule-distillation LTR ablation only (high overfitting risk if complex models are fit).",
                "evaluability": "Supports 4-way Precision@K, 3-way NDCG@K, MRR, MAP, CSR, Coverage, and Latency p50/p95.",
                "license_terms": "100% first-party internal test suite.",
                "integration_feasibility": "Directly compatible with live MariaDB & `pytest`.",
            },
            "TEST_AND_EVALUATION_BENCHMARK_ONLY",
        ),
    })

    # DS-20: Historical Evaluation Output JSONs/CSVs & Operational Runtime Audit Logs
    p_fe = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc174\04_ml_map_catalog\ml_scientific_feasibility_experiment.json"
    datasets.append({
        "dataset_id": "DS-20",
        "dataset_name": "Historical ML/Recommender Metrics Artifacts, Thesis Export Tables & Operational Runtime Audit Logs (BookingOne_AI/outputs/*, docs/thesis_final/**/*.csv, runtime_logs/*.jsonl)",
        "discovery_status": "EXISTING_BC178A_BASELINE_PLUS_RUNTIME_AUDIT_JSONL",
        "primary_path": p_fe,
        "duplicate_or_related_paths": [
            r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\models\bookingone_price_metrics.json",
            r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\outputs\bc162_ml_benchmark.json",
            r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\outputs\bc162_recommendation_eval.json",
            r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc178\07_wave2_impl\W2_AI_4STATE_EVAL_BC178.json",
            r"D:\Do_An_Tot_Nghiep\BookingOne\runtime_logs\booking_lifecycle_audit.jsonl",
            r"D:\Do_An_Tot_Nghiep\BookingOne\runtime_logs\expired_hold_release_audit.jsonl",
            r"D:\Do_An_Tot_Nghiep\BookingOne\runtime_logs\late_vnpay_reconciliation_alerts.jsonl",
        ],
        "sha256": sha256_file(p_fe),
        "size_bytes": os.path.getsize(p_fe),
        "format": "JSON / CSV / JSONL",
        "section_v_20_attributes": {
            "publisher": "BookingOne Internal Evaluation & Operational Logging Subsystems",
            "authors": "BookingOne Engineering & Audit Agents (v82.7..BC178)",
            "source_url": "NONE (locally generated evaluation reports & daemon sweep logs)",
            "version": "v82.7 through BC178 (2026-10-27..2026-12-08)",
            "license": {
                "license_name": "Internal Academic Project Artifacts & Operational Audit Logs",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "Derived metrics tables and local XAMPP QA daemon logs only.",
                "local_license_file_present": False,
            },
            "country": "Vietnam & Portugal (per metric artifact)",
            "currency": "EUR & VND (per metric artifact)",
            "time_range": "2026-10-27 to 2026-12-08",
            "record_count": 773,
            "feature_count": 20,
            "missing_values_by_col": {},
            "exact_and_near_duplicates": {"duplicate_metric_exports": "Thesis CSV tables (`table_01..05`) are formatted projections of `bc162_*.json`."},
            "outliers_anomalies": "`bookingone_price_metrics.json` reflects legacy random 80/20 split temporal leakage (`R2=0.8139`), superseded by chronological `bc162_ml_benchmark.json` (`R2=0.5815`) and `ml_scientific_feasibility_experiment.json`. `runtime_logs/*.jsonl` (`43 + 728 + 2 = 773` lines) log hold-expiry sweeps and QA lifecycle transitions (`masked_txn_ref`), NOT user recommendation preferences.",
            "distribution_stats": {"booking_lifecycle_audit_lines": 43, "expired_hold_release_audit_lines": 728, "late_vnpay_alerts_lines": 2},
            "feature_list": ["experiment_metrics", "bootstrap_ci95", "sweep_log_id", "released_count", "duration_ms"],
            "target_or_labels": "Historical baseline comparison metrics.",
            "real_vs_synthetic": "EVALUATION_OUTPUTS_AND_SYSTEM_LOGS",
            "transaction_vs_listed_price": "N/A",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 PII (`late_vnpay_reconciliation_alerts.jsonl` already masks transaction refs via `masked_txn_ref`).",
                "pii_mitigation_rule": "Keep `docs/thesis_final/` 100% untouched (`PAUSED`, `0` diff).",
            },
            "bookingone_usability_assessment": "BASELINE_COMPARISON_REFERENCE_ONLY: Provides prior benchmark numbers (`XGBoost EUR MAE=26.0158`, `BC178 4-state P@10` variants) to compare against Wave 5–7 BC178B experiments.",
        },
        "purposes_A_to_N": build_purposes(["L", "N"], "Evaluation output tables and operational QA logs (L, N)."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 9.2,
                "completeness": 9.0,
                "generalizability": 5.0,
                "vietnam_market_fit": 7.5,
                "trainability": 0.0,
                "evaluability": 9.5,
                "license_terms": 10.0,
                "integration_feasibility": 8.0,
            },
            {
                "reliability": "SHA-256 verified historical benchmark outputs.",
                "completeness": "Complete baseline metrics trail from Phase 1 to BC178.",
                "generalizability": "Summary outputs, not raw training records.",
                "vietnam_market_fit": "Documents Vietnam catalog & EUR ML baselines.",
                "trainability": "0.0/10 — output metrics/logs cannot be used as training inputs.",
                "evaluability": "Authoritative baseline reference for BC178B before/after comparison.",
                "license_terms": "100% internal.",
                "integration_feasibility": "Read-only comparison baseline.",
            },
            "BASELINE_METRICS_AND_AUDIT_LOG_ONLY",
        ),
    })

    # DS-21: Live MariaDB Public Vietnamese Hotel, Room, Bed, Amenity, Service & Landmark Catalog
    pub_ks_cnt = int((df_ks["An_Danh_Muc_Chinh"] == 0).sum())
    pub_lp = df_lp[df_lp["Ma_Khach_San"].isin(set(df_ks_pub["Ma_Khach_San"])) & df_lp["Trang_Thai_Mo_Ban"].isin(["mo_ban", "tham_khao"])].copy()
    datasets.append({
        "dataset_id": "DS-21",
        "dataset_name": "Live MariaDB Public Vietnamese Hospitality Catalog (KHACHSAN [296 public], LOAI_PHONG [1,050 public], loai_phong_giuong [1,527], TIENNGHI [32], KHACHSAN_DICHVU [53 verified], dia_danh_du_lich [41])",
        "discovery_status": "EXISTING_BC178A_LIVE_RELATIONAL_BASELINE",
        "primary_path": "mariadb://127.0.0.1:3306/ql_datphongkhachsan/{KHACHSAN,LOAI_PHONG,loai_phong_giuong,loai_giuong_chuan,TIENNGHI,KHACHSAN_TIENNGHI,LOAI_PHONG_TIENNGHI,DICHVU,KHACHSAN_DICHVU,LOAI_PHONG_DICHVU,dia_danh_du_lich,tinh_thanh}",
        "duplicate_or_related_paths": [],
        "sha256": f"readonly_verified_via_{ro_user}_ks374_pub296_lp1263_lpg1527_tn32_dv46_lm41",
        "size_bytes": 3588096,
        "format": "MariaDB 10.4.32 Relational Tables (queried strictly read-only via `bookingone_ai_ro`)",
        "section_v_20_attributes": {
            "publisher": "BookingOne Curated Vietnam Hospitality Relational Catalog (`ql_datphongkhachsan`)",
            "authors": "BookingOne Data Engineering Team (aggregated & verified from official hotel websites, Wikidata CC0, OpenStreetMap ODbL, Wikimedia Commons CC, plus 4 internal QA operational showcase hotels `KS #1..#4`)",
            "source_url": "Per-hotel `KHACHSAN.Website_Nguon`, `LOAI_PHONG.Url_Nguon_Thong_So`, `KHACHSAN_DICHVU.Nguon_Xac_Minh_URL`, and `dia_danh_du_lich.{Osm_Ref, Wikidata_Qid}`",
            "version": "BC178 locked baseline (`main@cd520ea` / `460e583`)",
            "license": {
                "license_name": "Public factual hotel/room/landmark directory metadata (`academic_use_allowed = True`; `commercial_use_allowed = CONDITIONAL_ON_PARTNER_ONBOARDING`)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "292 public `reference` hotels are non-transactional directory listings (`Trang_Thai='reference'`) suitable for academic demonstration & consultation requests; commercial OTA booking & partner media require signed `HOP_DONG_DOI_TAC` (`GATE 18/19/42`).",
                "local_license_file_present": True,
            },
            "country": "Vietnam (45 `tinh_thanh` destinations, 41 verified tourist landmarks)",
            "currency": "VND (on 53 verified `KHACHSAN_DICHVU` ancillary services and 62 `Gia_Tham_Khao_VND` reference rooms)",
            "time_range": "2026-10 to 2026-12-07",
            "record_count": int(len(pub_lp)),
            "feature_count": 48,
            "missing_values_by_col": {
                "KHACHSAN_public_roomless_directory_hotels": 45,
                "KHACHSAN_public_estimated_centroid_coords": 13,
                "LOAI_PHONG_all_1263_So_Nguoi_Lon_Toi_Da_NULL": int(df_lp["So_Nguoi_Lon_Toi_Da"].isna().sum()),
                "LOAI_PHONG_all_1263_Tong_Suc_Chua_Toi_Da_NULL": int(df_lp["Tong_Suc_Chua_Toi_Da"].isna().sum()),
                "LOAI_PHONG_all_1263_Dien_Tich_M2_NULL": int(df_lp["Dien_Tich_M2"].isna().sum()),
                "LOAI_PHONG_all_1263_Gia_Tham_Khao_VND_NULL": int(df_lp["Gia_Tham_Khao_VND"].isna().sum()),
            },
            "exact_and_near_duplicates": {"duplicate_primary_keys_or_slugs": 0},
            "outliers_anomalies": (
                "Honest 4-state capacity distribution across 1,263 total rooms: `758` explicit adult>0, `247` conditional (adult NULL, total>0), `258` unknown (both NULL). "
                "Provenance breakdown of 1,263 rooms: `744` `verified_official` + `294` `illustrative_research` + `12` `qa_scenario` (`1,050` public candidate rooms across `251` roomed public hotels) "
                "+ `83` excluded `legacy_unverified` (`cho_xac_minh`) + `130` quarantined hidden `[Demo]` (`tam_dung`, `An_Danh_Muc_Chinh=1`). "
                "3 amenities in `TIENNGHI` (`#23, #30, #32`) have 0 links and `Kitchen` is absent (`0` rows)."
            ),
            "distribution_stats": {
                "KHACHSAN_total": int(len(df_ks)),
                "KHACHSAN_public_visible": pub_ks_cnt,
                "KHACHSAN_public_roomed": 251,
                "LOAI_PHONG_total": int(len(df_lp)),
                "LOAI_PHONG_public_candidate_pool": int(len(pub_lp)),
                "LOAI_PHONG_Dien_Tich_M2": num_summary(df_lp["Dien_Tich_M2"]),
                "loai_phong_giuong_rows": lpg_cnt,
                "TIENNGHI_count": tn_cnt,
                "KHACHSAN_TIENNGHI_links": kstn_cnt,
                "LOAI_PHONG_TIENNGHI_links": lptn_cnt,
                "DICHVU_count": dv_cnt,
                "KHACHSAN_DICHVU_public_verified_links": ksdv_ver_cnt,
                "dia_danh_du_lich_landmarks": lm_cnt,
            },
            "feature_list": [
                "Ten_Khach_San", "Ten_Tinh_Thanh", "Khu_Vuc_Du_Lich", "Loai_Hinh", "So_Sao", "Vi_Do", "Kinh_Do", "Toa_Do_Uoc_Luong",
                "Ten_Loai_Phong", "Hang_Phong_Chuan", "Mo_Ta_Ngan", "Mo_Ta_Chi_Tiet", "Dien_Tich_M2",
                "So_Nguoi_Lon_Toi_Da", "So_Tre_Em_Toi_Da", "Tong_Suc_Chua_Toi_Da", "loai_phong_giuong_OR_groups",
                "TIENNGHI_32D_multihot", "KHACHSAN_DICHVU_53_verified", "dia_danh_du_lich_41_coords",
            ],
            "target_or_labels": "Candidate item representations for Content-Based (`TF-IDF` + `38-D Cosine` + `Item-KNN`), Hybrid 4-State Ranking, Multi-Room Branch-and-Bound Combo Optimization, and Context-Aware Service Recommendation.",
            "real_vs_synthetic": "PREDOMINANTLY_REAL_WITH_TAGGED_RESEARCH_SEGMENTS (`292` real `reference` hotels with `744` `verified_official` rooms + `294` tagged `illustrative_research` rooms + `4` operational `qa_scenario` hotels with `12` `mo_ban` rooms; `46` synthetic `[Demo]` hotels 100% quarantined via `An_Danh_Muc_Chinh=1`).",
            "transaction_vs_listed_price": "VERIFIED_SERVICE_PRICES_AND_62_REFERENCE_RACK_RATES (53 verified `KHACHSAN_DICHVU.Gia_Dich_Vu` in VND + 62 `Gia_Tham_Khao_VND`).",
            "contains_pii": {
                "has_pii": False,
                "pii_risk_level": "NONE",
                "pii_findings": "0 personal customer data (`So_Dien_Thoai_Cong_Khai` is public hotel reception desk phone only; `Ma_PIN_Quan_Ly_Hash` is 100% NULL across all 374 rows).",
                "pii_mitigation_rule": "Query exclusively via `bookingone_ai_ro` (`SELECT`-only) excluding any auth/PIN columns.",
            },
            "bookingone_usability_assessment": (
                "PRIMARY AUTHORITATIVE DATASET FOR WAVES 6-8 CONTENT-BASED (TF-IDF / COSINE / KNN), HYBRID, CONTEXT/TRIP-TYPE, MULTI-ROOM & SERVICE EXPERIMENTS: "
                "1,050 public rooms across 251 roomed Vietnamese hotels with rich Vietnamese descriptions, 1,527 structured bed rows, 5,492 amenity links, 53 verified service links, and 41 GPS landmarks provide "
                "100% sufficient scientific structure to train & benchmark Vietnamese TF-IDF + Structured Cosine + Item-KNN Content Recommenders and offline ablations of BC178A fixes (`FINDING-P3`, `trip_type`, `BS-01..08`)."
            ),
        },
        "purposes_A_to_N": build_purposes(
            ["C", "D", "E", "F", "G", "J", "K", "M", "N"],
            "Authoritative Vietnam catalog for hotels (C), room types (D), 4-state capacity & OR-group beds (E), 32 amenities (F), 53 verified services (G), 41 landmarks (J), trip_type service/room context (K), tagged `illustrative_research` segment (M), and RecSys research (N).",
        ),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 9.3,
                "completeness": 8.0,
                "generalizability": 8.2,
                "vietnam_market_fit": 9.8,
                "trainability": 8.6,
                "evaluability": 9.0,
                "license_terms": 8.2,
                "integration_feasibility": 10.0,
            },
            {
                "reliability": "Explicit row-level provenance enums (`verified_official`, `illustrative_research`, `qa_scenario`) and 4-state capacity honesty.",
                "completeness": "251/296 public hotels roomed (84.80%), 95.61% exact GPS coords, 1,527 bed configs; lacks dynamic pricing on `reference` hotels.",
                "generalizability": "Spans 6 geographic regions and 23+ provinces across Vietnam.",
                "vietnam_market_fit": "100% native Vietnam hospitality schema & Vietnamese text.",
                "trainability": "Directly fits unsupervised/self-supervised Content-Based vectorizers (`TfidfVectorizer`, `NearestNeighbors`, `TruncatedSVD` latent amenity/text embeddings).",
                "evaluability": "Evaluated directly against `S01..S23`, `H01..H14`, and 7,578 PHP==Python parity grid.",
                "license_terms": "100% compliant for academic thesis; commercial go-live gated on partner contracts.",
                "integration_feasibility": "Live production schema of BookingOne.",
            },
            "APPROVED_FOR_RUNTIME_DETERMINISTIC_AND_CONTENT_RANKING",
        ),
    })

    # DS-22: Live MariaDB Three-Tier VND Pricing, Stock & Booking Ledger
    datasets.append({
        "dataset_id": "DS-22",
        "dataset_name": "Live MariaDB Three-Tier VND Pricing, Daily Stock & Booking Ledger (LOAI_PHONG.Gia_Tham_Khao_VND [62], GIA_PHONG [4,546], PHONG_TON [27,914], DATPHONG [140], LICH_SU_GIA_THI_TRUONG_DOI_TAC [0])",
        "discovery_status": "EXISTING_BC178A_LIVE_RELATIONAL_BASELINE",
        "primary_path": "mariadb://127.0.0.1:3306/ql_datphongkhachsan/{GIA_PHONG,LOAI_PHONG.Gia_Tham_Khao_VND,PHONG_TON,DATPHONG,DATPHONG_PHONG,THANHTOAN,LICH_SU_GIA_THI_TRUONG_DOI_TAC}",
        "duplicate_or_related_paths": [p_vnd, p_vnd_rep],
        "sha256": f"readonly_verified_via_{ro_user}_ref62_gp{gp_total_cnt}_dp{dp_cnt}_comm{dp_comm_cnt}_lsg{lsg_cnt}",
        "size_bytes": 6225920,
        "format": "MariaDB 10.4.32 Relational Tables (`SELECT`-only)",
        "section_v_20_attributes": {
            "publisher": "BookingOne Operational QA & Official Reference Rate Tables (`ql_datphongkhachsan`)",
            "authors": "BookingOne Engineering Team (62 official hotel website listed rates + 12 QA operational flat-rate rooms + quarantined legacy demo seed)",
            "source_url": "Official hotel URLs in `LOAI_PHONG.Url_Nguon_Thong_So` for the 62 `Gia_Tham_Khao_VND` rows; internal QA fixtures for `GIA_PHONG` & `DATPHONG`",
            "version": "BC178 live baseline (`commercial_verified = 0 VND`)",
            "license": {
                "license_name": "Official public website reference rack rates (62 rows) + internal QA/sandbox fixtures (0 commercial transactions)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "0 verified commercial paid transactions (`EXT-ML-VND` / `GATE 16` blocked until commercial launch).",
                "local_license_file_present": False,
            },
            "country": "Vietnam (62 official reference rates span 6 destinations: Đà Lạt 21, Vũng Tàu 18, Bình Dương 12, Hà Nội 5, TP.HCM 4, Đà Nẵng 2; 12 QA `mo_ban` rooms span TP.HCM, Hà Nội, Đà Nẵng)",
            "currency": "VND",
            "time_range": "2026-04-28 to 2027-12-06",
            "record_count": gp_total_cnt + len(s_ref_vnd) + dp_cnt,
            "feature_count": 31,
            "missing_values_by_col": {
                "LOAI_PHONG_missing_Gia_Tham_Khao_VND": int(len(df_lp) - len(s_ref_vnd)),
                "LICH_SU_GIA_THI_TRUONG_DOI_TAC_rows": 0,
                "verified_commercial_paid_DATPHONG_rows": 0,
            },
            "exact_and_near_duplicates": {
                "public_GIA_PHONG_flat_daily_clones": int(gp_pub_cnt - 12),
                "max_distinct_effective_prices_per_public_mo_ban_room": 1,
            },
            "outliers_anomalies": (
                "HONEST VIETNAM VND PRICE VERDICT: "
                "(1) `LICH_SU_GIA_THI_TRUONG_DOI_TAC` = `0` rows; "
                "(2) `DATPHONG` = `140` orders (`110` quarantined `R73-DEMO` + `20` VNPAY `sandbox` + `10` `internal_thesis` = `0` verified commercial paid VND transactions!); "
                "(3) Public `GIA_PHONG` = `4,416` rolling daily rows across ONLY `12` QA `mo_ban` rooms on `KS #1..#4`, where every single room has `1` constant flat price across all ~368 dates (`0` weekend/seasonal dynamics); "
                "(4) Real multi-hotel Vietnam VND prices exist ONLY as `62` static listed rack rates (`LOAI_PHONG.Gia_Tham_Khao_VND`, `51` unique values, `650,000..10,000,000` VND) across `13` official `reference` hotels (`0` dates, `0` transactions). "
                "Therefore, NO valid transactional or dynamic multi-hotel Vietnam VND dataset exists anywhere in `D:\\Do_An_Tot_Nghiep` for production Price ML (`INSUFFICIENT_DATA` / `CHUA_DU_DU_LIEU`)!"
            ),
            "distribution_stats": {
                "LOAI_PHONG_Gia_Tham_Khao_VND_62_official_rows": num_summary(s_ref_vnd),
                "GIA_PHONG_total_rows": gp_total_cnt,
                "GIA_PHONG_public_flat_rows": gp_pub_cnt,
                "DATPHONG_total_orders": dp_cnt,
                "DATPHONG_commercial_verified_orders": dp_comm_cnt,
            },
            "feature_list": ["Ma_Khach_San", "Ma_Loai_Phong", "Gia_Tham_Khao_VND", "Gia_Moi_Dem", "Gia_Khuyen_Mai", "Ngay_Ap_Dung", "So_Phong_Con_Trong"],
            "target_or_labels": "Deterministic SQL nightly room rate & budget filtering (`mysql_gia_phong`); `N=62` static cross-sectional exploratory reference sample.",
            "real_vs_synthetic": "THREE_TIER_SEPARATED: Tier 1 = `62` REAL official static listed rack rates (`13` hotels); Tier 2 = `12` QA operational flat-calendar rooms (`4` QA hotels); Tier 3 = `130` quarantined SYNTHETIC `1.00x/1.35x/1.85x` hidden demo rooms (`46` demo hotels).",
            "transaction_vs_listed_price": "STATIC_LISTED_REFERENCE_RATES_ONLY (`62` real listed website rack rates; `0` real commercial paid transactions).",
            "contains_pii": {
                "has_pii": True,
                "pii_risk_level": "LOW_INTERNAL_QA_TEST_CONTACTS_IN_DATPHONG",
                "pii_findings": "`DATPHONG` and `yeu_cau_dat_phong` have `Ten_Nguoi_Lien_He`, `Email_Lien_He`, `So_Dien_Thoai_Lien_He` populated strictly by internal QA/demo/sandbox test fixtures (`0` real customers).",
                "pii_mitigation_rule": "NEVER select or export `Ten_Nguoi_Lien_He`, `Email_Lien_He`, `So_Dien_Thoai_Lien_He`, or `Ho_Ten_Lien_He` in any AI/ML script or evidence JSON.",
            },
            "bookingone_usability_assessment": (
                "AUTHORITATIVE FOR DETERMINISTIC RUNTIME CHECKOUT/BUDGET FILTERING, BUT `INSUFFICIENT_DATA` (`CHUA_DU_DU_LIEU`) FOR PRODUCTION VIETNAM VND PRICE ML: "
                "In Wave 5, `N=62` real static `Gia_Tham_Khao_VND` rows across `13` hotels may ONLY be analyzed as an honest small-sample cross-sectional diagnostic (GroupKFold by `Ma_Khach_San`) "
                "to prove empirically why `62` static 1-date rack rates across `13` hotels have high inter-hotel variance and zero seasonal signal, justifying keeping runtime `CHUA_DU_DU_LIEU` locked!"
            ),
        },
        "purposes_A_to_N": build_purposes(
            ["A", "B", "L", "M", "N"],
            "Holds 62 real static VND listed rates & flat QA calendar rates (A), QA/sandbox/demo bookings (B, L, M), and VND readiness gate proof (N).",
        ),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 9.0,
                "completeness": 2.5,
                "generalizability": 1.5,
                "vietnam_market_fit": 7.5,
                "trainability": 1.0,
                "evaluability": 8.0,
                "license_terms": 8.5,
                "integration_feasibility": 10.0,
            },
            {
                "reliability": "Strict provenance separation prevents mixing synthetic demo rates with real reference rates.",
                "completeness": "Only 62/1,050 public rooms have official reference VND rates; 0/292 reference hotels have daily `GIA_PHONG`; 0 commercial paid orders.",
                "generalizability": "13 hotels (`N=62` static room rates, 0 temporal variation) cannot generalize across 296 Vietnam hotels & 365 days.",
                "vietnam_market_fit": "62 rates are authentic Vietnamese hotel VND rack rates.",
                "trainability": "1.0/10 — `INSUFFICIENT_DATA` (`CHUA_DU_DU_LIEU`) for production supervised VND Price ML.",
                "evaluability": "GroupKFold-by-hotel diagnostic quantifies exact small-sample uncertainty.",
                "license_terms": "First-party QA + factual reference prices.",
                "integration_feasibility": "Already powers deterministic SQL pricing & descriptive min/median/max reference bar.",
            },
            "QUARANTINED_INSUFFICIENT_FOR_VND_PRICE_ML_DETERMINISTIC_SQL_ONLY",
        ),
    })

    # DS-23: Live MariaDB User Accounts, Reviews & Behavioral Interaction Tables
    datasets.append({
        "dataset_id": "DS-23",
        "dataset_name": "Live MariaDB User Accounts, Reviews & Behavioral Interaction Tables (NGUOIDUNG [14 QA], KHACHSAN_DA_XEM [49], YEUTHICH_KHACHSAN [3], DANHGIA [120 hidden/demo, 0 active public])",
        "discovery_status": "EXISTING_BC178A_LIVE_RELATIONAL_BASELINE",
        "primary_path": "mariadb://127.0.0.1:3306/ql_datphongkhachsan/{NGUOIDUNG,KHACHSAN_DA_XEM,YEUTHICH_KHACHSAN,DANHGIA}",
        "duplicate_or_related_paths": [],
        "sha256": f"readonly_verified_via_{ro_user}_nd14_ksdx{ksdx_cnt}_yt{yt_cnt}_dg{dg_total_cnt}_pubact{dg_pub_active_cnt}",
        "size_bytes": 311296,
        "format": "MariaDB 10.4.32 Relational Tables (`SELECT`-only count check; zero PII columns read)",
        "section_v_20_attributes": {
            "publisher": "BookingOne Application Database (`ql_datphongkhachsan`)",
            "authors": "BookingOne Internal QA Roleplay &Quarantined Legacy Seed",
            "source_url": "NONE (internal local application tables)",
            "version": "BC178 locked baseline",
            "license": {
                "license_name": "Internal QA Application State (governed by BC177/BC178 PDPL privacy controls)",
                "academic_use_allowed": True,
                "commercial_use_allowed": False,
                "commercial_caveat": "Contains only internal QA test accounts and quarantined demo reviews (`0` real customer traffic).",
                "local_license_file_present": False,
            },
            "country": "Vietnam",
            "currency": "N/A",
            "time_range": "2026-09-20 to 2026-12-07",
            "record_count": 14 + ksdx_cnt + yt_cnt + dg_total_cnt,
            "feature_count": 39,
            "missing_values_by_col": {"active_public_DANHGIA_reviews": 0},
            "exact_and_near_duplicates": {"duplicate_user_hotel_view_keys": 0},
            "outliers_anomalies": (
                "EXTREME COLD-START SPARSITY (PROVEN `INSUFFICIENT_DATA` FOR NATIVE BOOKINGONE COLLABORATIVE FILTERING): "
                "`NGUOIDUNG` has only `14` internal QA accounts (2 admin, 2 hotel_admin, 1 operator, 9 QA customers); "
                "`KHACHSAN_DA_XEM` has only `49` view pairs (across 7 QA users & 36 hotels); `YEUTHICH_KHACHSAN` has only `3` favorites (2 QA users & 3 hotels); "
                "`DANHGIA` has `120` rows total (`118` on quarantined hidden `[Demo]` hotels + `2` `hidden` on public hotels = `0` active public reviews!)."
            ),
            "distribution_stats": {
                "NGUOIDUNG_qa_accounts": 14,
                "KHACHSAN_DA_XEM_views": ksdx_cnt,
                "YEUTHICH_KHACHSAN_favorites": yt_cnt,
                "DANHGIA_total_rows": dg_total_cnt,
                "DANHGIA_active_on_public_hotels": dg_pub_active_cnt,
            },
            "feature_list": ["Ma_Nguoi_Dung", "Ma_Khach_San", "Lan_Xem_Cuoi", "So_Diem", "Trang_Thai"],
            "target_or_labels": "Implicit view/wishlist signals (`52` total QA pairs) — insufficient for Matrix Factorization/CF.",
            "real_vs_synthetic": "QA_ROLEPLAY_AND_QUARANTINED_DEMO (`49` views + `3` favorites from QA test runs; `118` synthetic demo reviews quarantined).",
            "transaction_vs_listed_price": "N/A",
            "contains_pii": {
                "has_pii": True,
                "pii_risk_level": "MODERATE_SCHEMA_SENSITIVITY_AUTH_TABLE",
                "pii_findings": "`NGUOIDUNG` schema contains `Ho_Ten`, `Email`, `So_Dien_Thoai`, `Mat_Khau_Hash`, `Google_Sub` (populated for 14 internal QA accounts).",
                "pii_mitigation_rule": "STRICT ZERO-READ RULE ON AUTH/PII COLUMNS: Never query or export `Ho_Ten`, `Email`, `So_Dien_Thoai`, `Mat_Khau_Hash`, or `Google_Sub`; use integer `(Ma_Nguoi_Dung, Ma_Khach_San)` only if prototyping session/history re-ranking hooks.",
            },
            "bookingone_usability_assessment": (
                "`INSUFFICIENT_DATA` FOR NATIVE COLLABORATIVE FILTERING (`49` QA views & `0` public reviews cannot train SVD/ALS/User-KNN without severe noise/memorization, as proven by `DS-03`'s 368-user AUC=0.496 failure). "
                "Suitable ONLY for testing deterministic lightweight session/history Content-Based profile boosting (`KHACHSAN_DA_XEM` / `YEUTHICH_KHACHSAN` cold-start safe fallback) in TO-BE Option C!"
            ),
        },
        "purposes_A_to_N": build_purposes(["H", "I", "L", "M"], "Quarantined demo reviews (H, M) and sparse QA browsing/wishlist logs (I, L)."),
        "eight_evaluation_criteria_scores": build_scores(
            {
                "reliability": 8.5,
                "completeness": 1.5,
                "generalizability": 1.0,
                "vietnam_market_fit": 7.0,
                "trainability": 0.5,
                "evaluability": 5.0,
                "license_terms": 9.0,
                "integration_feasibility": 8.5,
            },
            {
                "reliability": "Cleanly isolates 118 demo reviews (`0` fake review pollution on public hotels).",
                "completeness": "Only 49 views, 3 favorites, 0 active public reviews.",
                "generalizability": "7 active QA accounts cannot represent real Vietnamese traveler cohorts.",
                "vietnam_market_fit": "Schema matches BookingOne Vietnam hotels.",
                "trainability": "0.5/10 — far below minimum interaction threshold for Collaborative Filtering / Matrix Factorization.",
                "evaluability": "Usable only as deterministic smoke fixtures for history-boost plumbing tests.",
                "license_terms": "100% internal.",
                "integration_feasibility": "Ready schema for future real user interactions & lightweight Content-Based history affinity.",
            },
            "QUARANTINED_INSUFFICIENT_FOR_CF_TRAINING_COLD_START_ONLY",
        ),
    })

    # Verify all 20 Section V attributes exist on every single dataset
    for ds in datasets:
        attrs = ds["section_v_20_attributes"]
        missing_attrs = [k for k in REQUIRED_20_SECTION_V_ATTRIBUTES if k not in attrs]
        assert not missing_attrs, f"{ds['dataset_id']} missing attributes: {missing_attrs}"

    # Check Worker 01 discovery JSON and map 76/76 entries deterministically to DS-01..DS-20
    def map_w1_path_to_ds(abs_p: str) -> str:
        pl = abs_p.lower().replace("/", "\\")
        if "dưlieudauvao\\data.csv" in pl:
            return "DS-01"
        if "thư mục mới\\tripadvisor.csv" in pl or "sentiment.py" in pl or "tripadvisor.csv" in pl:
            return "DS-02"
        if "dưlieudauvao\\" in pl or "06_tai_lieu_tham_khao" in pl:
            return "DS-03"
        if "archive\\hotel_bookings.csv" in pl:
            return "DS-04"
        if pl.endswith(".zip") or pl.endswith(".rar") or "\\tmp\\danang.json" in pl or "_tmp94_audit.sql" in pl:
            return "DS-05"
        if "bookingone_ai\\data\\hotel_bookings.csv" in pl or "01_eda_hotel_booking.ipynb" in pl:
            return "DS-06"
        if "hotel_bookings_clean_v82_7.csv" in pl:
            return "DS-07"
        if "vihorec_hotels.csv" in pl or "vihorec_candidates_load.sql" in pl or "vihorec_" in pl and "verified_vihorec" not in pl and "vihorec_rooms_cache" not in pl:
            return "DS-08"
        if "hamos_reviews.jsonl" in pl:
            return "DS-09"
        if "hamos_images.jsonl" in pl or "hamos_meta.json" in pl or "hamos_readme.md" in pl:
            return "DS-10"
        if "wikidata_" in pl or "osm_vn_hotels.json" in pl:
            return "DS-11"
        if "data_import_batch01\\" in pl:
            return "DS-12"
        if "data_import_batch78\\" in pl:
            return "DS-13"
        if "data_import_batch79" in pl:
            return "DS-14"
        if "muongthanh" in pl:
            return "DS-15"
        if "data_import_batch81_2\\" in pl or "data_import_batch81_3\\" in pl:
            return "DS-16"
        if "image_licenses.json" in pl or "wikimedia_pool\\licenses.json" in pl or "vietnam-provinces.json" in pl:
            return "DS-17"
        if "bookingone_vnd_price_" in pl:
            return "DS-18"
        if "bc176_human_relevance_rubric.json" in pl or "bc177_domain_rule_benchmark.json" in pl or "bc178_holdout_scenarios.json" in pl or "report_82_8_cases.json" in pl:
            return "DS-19"
        if any(tok in pl for tok in ["bookingone_ai\\outputs\\", "bookingone_ai\\models\\", "docs\\thesis_final\\", "runtime_logs\\", "evidence\\bc174\\", "evidence\\bc178\\", "04_thong_ke"]):
            return "DS-20"
        return "UNMAPPED"

    w1_status: Dict[str, Any] = {"worker01_json_present_at_generation_time": os.path.exists(W1_DISCOVERY_JSON)}
    if os.path.exists(W1_DISCOVERY_JSON):
        w1_obj = json.load(open(W1_DISCOVERY_JSON, "r", encoding="utf-8"))
        w1_entries = w1_obj.get("datasets", [])
        assert len(w1_entries) >= 70, f"Expected ~76 entries in Worker 01 datasets, got {len(w1_entries)}"
        mapped_counts: Dict[str, int] = {}
        unmapped_paths: List[str] = []
        file_to_ds_map: List[Dict[str, str]] = []
        for entry in w1_entries:
            ap = entry["absolute_path"]
            ds_id = map_w1_path_to_ds(ap)
            if ds_id == "UNMAPPED":
                unmapped_paths.append(ap)
            else:
                mapped_counts[ds_id] = mapped_counts.get(ds_id, 0) + 1
            file_to_ds_map.append({
                "absolute_path": ap,
                "worker01_status": entry.get("dataset_status", ""),
                "sha256": entry.get("sha256", ""),
                "mapped_dataset_group_id": ds_id,
            })
        assert len(unmapped_paths) == 0, f"Unmapped Worker 01 files: {unmapped_paths}"
        w1_status.update({
            "worker01_discovery_sha256": sha256_file(W1_DISCOVERY_JSON),
            "worker01_total_entries": len(w1_entries),
            "reconciled_entries_count": len(file_to_ds_map),
            "missed_entries_count": 0,
            "live_mariadb_relational_groups_added": ["DS-21", "DS-22", "DS-23"],
            "entries_per_dataset_group": dict(sorted(mapped_counts.items())),
            "exact_76_file_to_dataset_group_mapping": file_to_ds_map,
        })

    report = {
        "artifact_id": "DATA_QUALITY_AND_PROVENANCE_BC178B",
        "schema_version": "BC178B_WAVE2_SECTION_V_PROVENANCE_AND_QUALITY_v1.0",
        "batch": "BC178B",
        "wave": "Wave 2 — Data Quality, License, PII & Scientific Sufficiency Audit",
        "author_worker": "bc178b-w2-provenance",
        "generated_at": datetime.now(TZ_VN).isoformat(),
        "strict_safety_and_read_only_compliance": {
            "source_files_modified": 0,
            "datasets_modified": 0,
            "untrusted_scripts_notebooks_or_pickles_executed": 0,
            "mariadb_writes_executed": 0,
            "mariadb_connection_account": ro_user,
            "pii_exposed_count": 0,
            "secrets_exposed_count": 0,
            "sole_write_directory": OUT_DIR,
        },
        "executive_forensic_conclusions": {
            "total_distinct_dataset_groups_audited": len(datasets),
            "mandatory_20_section_v_attributes_verified_per_dataset": True,
            "purposes_A_to_N_classified_per_dataset": True,
            "eight_criteria_scored_per_dataset": True,
            "headline_bombshell_findings": [
                "1. `D:\\Do_An_Tot_Nghiep\\DưLieuDauvao\\data.csv` (45,580,638 B, SHA-256 `d07aec99...`, 541,909 rows x 8 cols) IS NOT A HOTEL DATASET! Direct content inspection proves it is the UCI Machine Learning Repository 'Online Retail' dataset (Dr. Daqing Chen, DOI `10.24432/C5BW33`, CC BY 4.0) containing 2010–2011 UK giftware/homeware e-commerce invoices in GBP (`WHITE HANGING HEART T-LIGHT HOLDER`, `0` hotels, `0` rooms, `0` Vietnam rows; 4,338 positive-purchase customers x 3,665 stock items = 266,792 pairs, 1.6781% density). Scientifically usable ONLY as an offline out-of-domain Collaborative Filtering / Matrix Factorization (SVD/NMF/ALS/KNN) algorithmic benchmark, NEVER for hotel recommendation or hotel pricing.",
                "2. `D:\\Do_An_Tot_Nghiep\\DưLieuDauvao\\Collaborative Filtering RecSys with Implicit Data_Hotel booking (1).ipynb` references an external `hotel_booking_update.csv` (368 Canadian consumers x 379 hotels = 405 pairs, 99.71% sparsity) that is NOT on disk — and its saved outputs prove empirically that Implicit ALS fails under >99.5% hotel booking sparsity (`Mean AUC = 0.496 < Popularity AUC = 0.510`). Meanwhile `5_BaoCaoHeTuVan.pdf` is a 2014 Can Tho University CF paper on MovieLens 100K / perfume e-commerce (byte-identical to `06_Tai_Lieu_Tham_Khao...pdf`).",
                "3. `D:\\Do_An_Tot_Nghiep\\Thư mục mới\\tripadvisor.csv` (14,966,114 B, SHA-256 `cd07e515...`, 20,492 rows x 2 cols: `Review`, `Rating` 1..5; 20,491 unique rows + 1 exact duplicate [idx 0 == 2420], 0 missing) is the Alam et al. (2016) / Kaggle English TripAdvisor Hotel Reviews dataset (`100%` English, `0` Vietnamese reviews, `0` `hotel_id`, `0` `user_id`, `0` prices; 1 US phone pattern & 26 URLs inside free text requiring regex scrubbing). Scientifically SUFFICIENT for offline Supervised Hotel Review Sentiment Analysis, 5-Star Rating Prediction, and Unsupervised Aspect/Topic Modeling (LDA/NMF), strictly academic-only (`commercial_use_allowed = False`).",
                "4. `D:\\Do_An_Tot_Nghiep\\BookingOne\\data_import_batch81_1\\datasets\\hamos_reviews.jsonl` (8,796 rows x 6 cols, DOI `10.17632/x46f4y4fpr.4`, Tram Doan — HCMUS, **CC BY 4.0**) & `hamos_images.jsonl` (9,219 rows x 7 cols) are major previously unexploited multilingual hospitality NLP resources containing **1,093 Vietnamese-containing hotel reviews** (`1,032` pure `vi` + `61` bilingual) + `7,473` English reviews across `3,399` hotels (official hotel-disjoint `train=6,156 / dev=1,320 / test=1,320` split, `0` PII hits) plus **6,358 Vietnamese hotel/room aspect captions** in `hamos_images.jsonl`! Note: `annotations/quads.jsonl` was not downloaded locally in Batch 81.1, so local HAMOS files support unsupervised Vietnamese/multilingual Topic Modeling, Aspect/Amenity Lexicon Extraction, and Cross-Lingual Sentiment Transfer (while third-party `bstatic.com` photos are strictly off-limits for display).",
                "5. `D:\\Do_An_Tot_Nghiep\\BookingOne\\data_import_batch81_1\\datasets\\vihorec_hotels.csv` (560 rows x 3 cols: `hotel_id, name, location`, Hoang Minh Nguyen — UIT VNU-HCM, `arXiv:2607.12946`) is licensed under **CC BY-NC 4.0 (`commercial_use_allowed = False`)** and ONLY the 3-column hotel directory subset exists locally (`interactions.csv` [18,267 ratings] is NOT on local disk). Overlap with BookingOne's 296 public hotels: 7 exact case-insensitive names, 30 normalized core hotel names (`11` imported + `11` existing + `538` quarantined `chua_xac_minh` in `ung_vien_khach_san`).",
                "6. `D:\\Do_An_Tot_Nghiep\\archive\\hotel_bookings.csv` (16,855,599 B) has `SHA-256 = 7c2ae42a7353905ea136e5c2287f17c92c5435826598bfbb8491c6f0c7b1fc06`, **100% bit-for-bit identical** to `BookingOne_AI/data/hotel_bookings.csv` (must NOT be double-ingested!). Root `bookingone_8_nguon_khao_sat_batch78.zip` (7/7 SHA-256 match) and `bookingone_hotel_data_batch01.zip` (7/8 SHA-256 match + `.bak` script match) are exact packaging archives of `data_import_batch78` and `data_import_batch01`.",
                "7. HONEST VIETNAM VND PRICE ML VERDICT: Exhaustive inspection of every file and MariaDB table across `D:\\Do_An_Tot_Nghiep` proves **ZERO (`0`) valid transactional or time-varying multi-hotel Vietnam VND price datasets exist**! Specifically: `DATPHONG` has `0` verified commercial paid rows; `LICH_SU_GIA_THI_TRUONG_DOI_TAC` has `0` rows; public `GIA_PHONG` (`4,416` rows) is just `12` static QA room prices on `KS #1..#4` flat-cloned ~368x with `0` date variation; hidden demo `GIA_PHONG` (`130` rows) is a synthetic `1.00x/1.35x/1.85x` formula; all `data_import_batch*` JSONs have `price_vnd = null`; and `LOAI_PHONG.Gia_Tham_Khao_VND` has only `62` static 1-point-in-time website rack rates across `13` hotels (`0` dates, `0` bookings). Production Vietnam VND Price ML MUST remain honestly locked at `INSUFFICIENT_DATA` (`CHUA_DU_DU_LIEU`), while offline Price ML experiments run strictly on Portugal EUR (`DS-06`/`DS-07`, `usable_for_vnd = False`) plus an honest `N=62` GroupKFold small-sample diagnostic proving why `CHUA_DU_DU_LIEU` is scientifically mandatory!",
            ],
        },
        "vietnam_vnd_price_dataset_honesty_verdict": {
            "any_valid_vietnam_vnd_transactional_price_dataset_exists": False,
            "any_valid_vietnam_vnd_dynamic_multi_hotel_price_dataset_exists": False,
            "exhaustive_accounting_across_entire_workspace": {
                "DưLieuDauvao_data_csv": "0 hotel rows, 0 Vietnam rows (UK giftware e-commerce in GBP).",
                "tripadvisor_csv": "0 price columns (English text + 1..5 rating only).",
                "vihorec_hotels_csv": "0 price columns (hotel_id, name, location only; CC BY-NC 4.0).",
                "hamos_reviews_and_images_jsonl": "0 price columns (text/caption/image metadata only).",
                "hotel_bookings_csv_and_archive_copy": "119,390 rows in Portugal EUR (2 Lisbon/Algarve hotels, 2015-2017; `usable_for_vnd = False`).",
                "data_import_batch01_to_83_5_jsons": "`price_vnd` is `null` across 100% of candidate records.",
                "bookingone_vnd_price_dataset_csv_2435": "2,202 flat-cloned QA rows (6 prices x 367 days, 0 temporal variation) + 227 synthetic 1.00x/1.35x/1.85x hidden demo rows + 6 sandbox/QA test lines + 0 commercial rows.",
                "live_mariadb_GIA_PHONG_public": "4,416 flat-cloned daily rows across 12 QA `mo_ban` rooms on KS #1..#4 (`max_distinct_prices_per_room = 1`, `0` temporal variation).",
                "live_mariadb_LOAI_PHONG_Gia_Tham_Khao_VND": "62 static official website rack rates (`51` unique VND values, `650,000..10,000,000` VND) across ONLY 13 `verified_official` public hotels (`0` dates, `0` seasons, `0` transactions).",
                "live_mariadb_DATPHONG_commercial_verified": "0 rows (`0` VND).",
            },
            "mandatory_scientific_decision": "KEEP `VN_VND_PRODUCTION_PRICE_ML = INSUFFICIENT_DATA (CHUA_DU_DU_LIEU)` LOCKED AT RUNTIME (`is_ml_prediction = False`). Run supervised Price ML benchmarking offline on Portugal EUR (`DS-06`, strict 0-overlap chronological split + deduplicated sensitivity) and run a read-only GroupKFold(13) diagnostic on the 62 real static `Gia_Tham_Khao_VND` rack rates solely to quantify inter-hotel error and prove non-readiness.",
        },
        "waves_5_to_8_ml_and_recommender_task_sufficiency_matrix": [
            {
                "task_id": "TASK-01-PRICE-ML",
                "task_name": "Price Prediction Machine Learning (Supervised Tabular Regression)",
                "subtasks": {
                    "international_eur_adr_regression_offline": {
                        "scientific_data_status": "SUFFICIENT_DATA_FOR_OFFLINE_ACADEMIC_EXPERIMENT",
                        "primary_datasets": ["DS-06 (hotel_bookings.csv, 119,390 raw / 117,181 clean EUR rows; strict 0-overlap chronological split 81,973 / 17,476 / 17,732 & deduplicated 87,368 check)"],
                        "candidate_models_for_waves_5_7": [
                            "DummyRegressor (mean/median)",
                            "Ridge / ElasticNet (sklearn==1.6.1)",
                            "RandomForestRegressor / ExtraTreesRegressor (n_jobs<=2)",
                            "HistGradientBoostingRegressor (sklearn==1.6.1 substitute for lightgbm/catboost)",
                            "XGBRegressor(tree_method='hist', n_jobs=2) (xgboost==3.4.1)",
                        ],
                        "runtime_deployment_allowed": False,
                        "scientific_guardrail": "Strictly labeled `PORTUGAL_EUR_OFFLINE_RESEARCH_ONLY` (`usable_for_vnd = False`); forbid EUR->VND FX multiplier claims; exclude post-booking leakage (`is_canceled`, `reservation_status`, `assigned_room_type`).",
                    },
                    "vietnam_vnd_room_price_ml": {
                        "scientific_data_status": "INSUFFICIENT_DATA",
                        "readiness_code": "CHUA_DU_DU_LIEU",
                        "primary_datasets": ["DS-18 (bookingone_vnd_price_dataset.csv — negative control)", "DS-22 (62 static `Gia_Tham_Khao_VND` across 13 official hotels — exploratory diagnostic only)"],
                        "runtime_deployment_allowed": False,
                        "scientific_guardrail": "0 commercial VND transactions and 0 seasonal VND price series exist. Do NOT deploy any `.joblib` VND price model; report honest GroupKFold diagnostic proof only.",
                    },
                },
            },
            {
                "task_id": "TASK-02-CONTENT-BASED",
                "task_name": "Content-Based Recommendation (Vietnamese TF-IDF, Structured Cosine Similarity, Item-KNN, Lexical+Feature Hybrid)",
                "scientific_data_status": "SUFFICIENT_DATA_TO_TRAIN_AND_EXPERIMENT",
                "primary_datasets": [
                    "DS-21 (Live MariaDB Public Catalog: 296 public hotels [251 roomed], 1,050 public rooms, 1,527 structured bed rows, 32 TIENNGHI [5,492 links], 53 verified services, 41 GPS landmarks, rich Vietnamese room/hotel text)",
                    "DS-19 (S01..S23 dev benchmark + locked H01..H14 holdout scenarios)",
                    "DS-09 & DS-10 (HAMOS 1,093 VI reviews + 6,358 VI captions for auxiliary Vietnamese hospitality TF-IDF vocabulary check)",
                ],
                "candidate_models_for_waves_6_7": [
                    "Genuine Vietnamese Word/Char-Ngram `TfidfVectorizer` + Cosine Similarity",
                    "38-D Structured Multi-Hot Cosine (AS-IS baseline) vs Fixed Monotonic-Budget Cosine (`FINDING-P3` ablation)",
                    "Unsupervised `NearestNeighbors(metric='cosine')` Item-to-Item Similar Room/Hotel KNN",
                    "TruncatedSVD (LSA) Dense Content Embeddings + Hybrid Lexical-Structured Fusion",
                ],
                "scientific_guardrail": "Tune hyperparameters/weights ONLY on `S01..S23` (or `bc162` 44 queries); evaluate `H01..H14` strictly once out-of-sample with all 4 Precision@10 variants disclosed.",
            },
            {
                "task_id": "TASK-03-COLLABORATIVE-FILTERING",
                "task_name": "Collaborative Filtering & Matrix Factorization (User-KNN, Item-KNN, TruncatedSVD, NMF, Implicit Weighted ALS)",
                "subtasks": {
                    "native_bookingone_vietnam_hotel_cf": {
                        "scientific_data_status": "INSUFFICIENT_DATA",
                        "readiness_code": "COLD_START_SPARSE_49_QA_VIEWS_0_PUBLIC_REVIEWS",
                        "primary_datasets": ["DS-23 (49 QA views, 3 favorites, 0 active public reviews)", "DS-08 (vihorec_hotels.csv — interactions.csv absent locally & CC BY-NC 4.0)"],
                        "runtime_deployment_allowed": False,
                        "scientific_guardrail": "Native user-hotel interaction matrix is cold-start QA data (`DS-03` proves hotel CF at 99.71% sparsity gets AUC=0.496 < Popularity 0.510). Do NOT fabricate synthetic user clicks to fake native CF accuracy!",
                    },
                    "offline_out_of_domain_cf_algorithmic_benchmark": {
                        "scientific_data_status": "SUFFICIENT_FOR_OFFLINE_OUT_OF_DOMAIN_BENCHMARK_ONLY",
                        "primary_datasets": ["DS-01 (DưLieuDauvao/data.csv — UCI Online Retail, 4,338 users x 3,665 items = 266,792 positive pairs, 1.6781% density, chronological 2010-12..2011-12)"],
                        "candidate_models_for_waves_6_7": [
                            "Popularity Baseline",
                            "User-Based Cosine/Pearson KNN (scipy.sparse.csr_matrix + NearestNeighbors brute)",
                            "Item-Based Cosine KNN (scipy.sparse.csr_matrix)",
                            "TruncatedSVD / scipy.sparse.linalg.svds Matrix Factorization",
                            "NMF (sklearn.decomposition.NMF)",
                            "Pure-NumPy/SciPy Implicit Confidence-Weighted ALS (hu-koren-volinsky 2008, since `implicit`/`surprise` are not installed)",
                        ],
                        "runtime_deployment_allowed": False,
                        "scientific_guardrail": "Must be explicitly labeled `OUT_OF_DOMAIN_UK_RETAIL_CF_ALGORITHM_BENCHMARK` in reports/code and NEVER linked to BookingOne hotel IDs.",
                    },
                },
            },
            {
                "task_id": "TASK-04-LEARNING-TO-RANK",
                "task_name": "Learning-to-Rank (Pointwise / Pairwise Candidate Re-Ranking)",
                "subtasks": {
                    "empirical_user_clickthrough_conversion_ltr": {
                        "scientific_data_status": "INSUFFICIENT_DATA",
                        "readiness_code": "ZERO_REAL_USER_CLICK_IMPRESSION_LOGS",
                        "runtime_deployment_allowed": False,
                    },
                    "offline_domain_specification_feature_ablation_ltr": {
                        "scientific_data_status": "CONDITIONALLY_SUFFICIENT_FOR_OFFLINE_RULE_DISTILLATION_EXPERIMENT_ONLY",
                        "primary_datasets": ["DS-21 (1,050 public rooms) x DS-19 (`S01..S23` query-room candidate pairs as train/CV via GroupKFold(scenario_id), evaluated out-of-sample on `H01..H14`)"],
                        "candidate_models_for_waves_6_7": [
                            "Linear/Logistic Pairwise Ranker (sklearn==1.6.1)",
                            "Ridge Pointwise Ranker",
                            "xgboost.XGBRanker(objective='rank:ndcg' / 'rank:pairwise', max_depth=3, n_jobs=2) vs Deterministic Hybrid Option C",
                        ],
                        "runtime_deployment_allowed": False,
                        "scientific_guardrail": "Mandatory academic honesty disclosure: relevance labels (`0..3`) in `DS-19` are agent-authored domain rules (`External Human Annotators = 0`), so LTR measures domain-rule distillation & weight calibration rather than human click preference learning.",
                    },
                },
            },
            {
                "task_id": "TASK-05-CONTEXT-TRIP-TYPE-MULTIROOM-SERVICE",
                "task_name": "Context-Aware, Trip-Type, Multi-Room Combinatorial & Ancillary Service Recommendation",
                "subtasks": {
                    "constraint_and_hybrid_context_multiroom_service_optimization": {
                        "scientific_data_status": "SUFFICIENT_DATA_TO_EXPERIMENT_AND_BENCHMARK_FIXES",
                        "primary_datasets": ["DS-21 (251 roomed hotels, 1,050 rooms, 4-state capacity, 1,527 beds, 53 verified services, 41 landmarks)", "DS-19 (`S01..S23` & `H01..H14`)"],
                        "candidate_models_for_waves_6_7": [
                            "Trip-Type Context-Aware Room + Service Hybrid Scorer (evaluating fix for BC178A `trip_type` room disconnect)",
                            "Exact Cost-Aware Multi-Room Branch-and-Bound + Adult-Supervision Constraint (`BS-01..BS-07` offline validation)",
                            "Pre-Hybrid Hotel Combo Diversity vs Post-Hybrid Pareto Selection (`FINDING-P3` / `BS-06` offline ablation)",
                        ],
                    },
                    "supervised_service_copurchase_ml": {
                        "scientific_data_status": "INSUFFICIENT_DATA",
                        "readiness_code": "ONLY_6_QA_DATPHONG_DICHVU_ROWS_0_COMMERCIAL",
                        "auxiliary_note": "`DS-06` (`hotel_bookings.csv`) supports an offline Portugal guest-request/cancellation/meal classification study (`119,390` rows), NOT Vietnam ancillary service co-purchase.",
                    },
                },
            },
            {
                "task_id": "TASK-06-REVIEW-NLP-SENTIMENT-TOPIC",
                "task_name": "Hotel Review NLP: Sentiment Classification, 5-Star Rating Prediction & Vietnamese/English Aspect Topic Modeling",
                "scientific_data_status": "SUFFICIENT_DATA_TO_TRAIN_AND_EXPERIMENT",
                "primary_datasets": [
                    "DS-02 (`Thư mục mới/tripadvisor.csv`: 20,491 deduplicated real English hotel reviews with 1..5 star ratings — supervised sentiment & rating ML + English topic modeling)",
                    "DS-09 (`hamos_reviews.jsonl`: 8,796 Booking.com reviews across 3,399 hotels incl. 1,093 Vietnamese reviews, hotel-disjoint 70/15/15 split, CC BY 4.0 — Vietnamese & multilingual topic/aspect modeling)",
                    "DS-10 (`hamos_images.jsonl`: 6,358 Vietnamese hotel/room aspect captions, CC BY 4.0 metadata — Vietnamese hospitality aspect vocabulary & clustering)",
                ],
                "candidate_models_for_waves_5_7": [
                    "TF-IDF (word 1-2 n-grams + sublinear_tf) + MultinomialNB, ComplementNB, LogisticRegression (balanced & unweighed), LinearSVC (calibrated), RidgeClassifier, SGDClassifier",
                    "5-Star Rating Prediction: Ridge / LinearSVR / LogisticAT-style Ordinal / HistGradientBoosting / XGBoost on TF-IDF + SVD features",
                    "Unsupervised Hospitality Aspect & Topic Modeling: `LatentDirichletAllocation (LDA)` & `NMF` on BOTH English (`DS-02`) and Vietnamese (`DS-09` 1,093 VI reviews + `DS-10` 6,358 VI captions), mapped to BookingOne's 32 `TIENNGHI` & 46 `DICHVU`!",
                ],
                "runtime_deployment_allowed": False,
                "scientific_guardrail": "Deduplicate `tripadvisor.csv` (`20,492 -> 20,491`) BEFORE splitting so row 0/2420 cannot leak across train/test; scrub phone/URL regexes first; keep `tripadvisor.csv` models strictly academic/offline (`commercial_use_allowed = False`); never inject external reviews into live `DANHGIA`.",
            },
        ],
        "license_governance_summary_academic_vs_commercial": {
            "strictly_academic_non_commercial_only": [
                "DS-02 (`tripadvisor.csv` — academic TripAdvisor crawl, `commercial_use_allowed = False`)",
                "DS-08 (`vihorec_hotels.csv` — explicit **CC BY-NC 4.0**, `commercial_use_allowed = False`)",
                "DS-10 (`hamos_images.jsonl` third-party `bstatic.com` photo URLs — copyright retained by owners; metadata captions only under CC BY 4.0)",
                "DS-14/DS-15/DS-16/DS-17/DS-21 (`reference` hotel photos without signed `HOP_DONG_DOI_TAC` — `0/1,865` `commercial_verified`)",
            ],
            "cc_by_4_0_or_cc0_open_attribution_datasets": [
                "DS-01 (`DưLieuDauvao/data.csv` — upstream UCI DOI `10.24432/C5BW33` CC BY 4.0, out-of-domain UK retail)",
                "DS-06 (`BookingOne_AI/data/hotel_bookings.csv` — upstream Antonio et al. 2019 CC BY 4.0, out-of-country Portugal EUR)",
                "DS-09 (`hamos_reviews.jsonl` — proven Mendeley Data DOI `10.17632/x46f4y4fpr.4` CC BY 4.0, offline NLP allowed with attribution)",
                "DS-11 (`wikidata_vietnam_hotels.json` — upstream Wikidata CC0 1.0 structured geodata)",
                "DS-12 (`Batch 01` Wikimedia Commons CC BY / CC BY-SA / CC0 attributed photos)",
            ],
        },
        "worker01_discovery_reconciliation": w1_status,
        "datasets": datasets,
    }

    raw_out = json.dumps(report, ensure_ascii=False, indent=2)

    # Automated PII & Secret Guard on output JSON before writing
    email_hits = EMAIL_RE.findall(raw_out)
    phone_hits = STRICT_PHONE_RE.findall(raw_out)
    secret_patterns = re.findall(r"(?:AI_DB_PASS|DB_PASS|VNP_HASH_SECRET|GOOGLE_CLIENT_SECRET)\s*=\s*\S+", raw_out)
    assert len(email_hits) == 0, f"PII Guard blocked email in output: {email_hits}"
    assert len(phone_hits) == 0, f"PII Guard blocked phone in output: {phone_hits}"
    assert len(secret_patterns) == 0, "Secret Guard blocked secret pattern!"

    with open(OUT_JSON, "w", encoding="utf-8") as f:
        f.write(raw_out)

    out_sha = sha256_file(OUT_JSON)
    print(f"SUCCESS: Wrote {OUT_JSON}")
    print(f"Size: {os.path.getsize(OUT_JSON)} bytes | SHA-256: {out_sha}")
    print(f"Datasets audited: {len(datasets)} | 20-attribute check: PASS | PII/Secret Guard: 0/0 PASS")


if __name__ == "__main__":
    main()
