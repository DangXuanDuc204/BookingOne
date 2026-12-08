import hashlib
import json
import math
import os
import re
import sys
from datetime import datetime, timedelta, timezone
from pathlib import Path

import pymysql

sys.dont_write_bytecode = True

VN_TZ = timezone(timedelta(hours=7))
BO = Path(r"D:\Do_An_Tot_Nghiep\BookingOne")
AI = BO / "BookingOne_AI"
OUT = BO / r"evidence\bc180\02_wp1_wp8_thesis_price_geo"


def sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(65536), b""):
            h.update(chunk)
    return h.hexdigest()


def hav_km(a, b, c, d):
    R = 6371.0
    p1, p2 = math.radians(a), math.radians(c)
    x = math.sin(math.radians(c - a) / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(math.radians(d - b) / 2) ** 2
    return 2 * R * math.atan2(math.sqrt(x), math.sqrt(1 - x))


# Load pre-extracted verified data
thesis_dump = json.loads((OUT / "_tmp_thesis_dump.json").read_text(encoding="utf-8"))
db_data = json.loads((OUT / "_tmp_db_and_callers.json").read_text(encoding="utf-8"))
w5_data = json.loads((BO / r"evidence\bc178b\04_price_ml\W5_PRICE_ML_EXPERIMENTS_BC178B.json").read_text(encoding="utf-8"))
bc179_data = json.loads((BO / r"evidence\bc179\02_aud01_02_08\AUD_BC179_01_02_08_REPORT.json").read_text(encoding="utf-8"))
bc178_map = json.loads((BO / r"evidence\bc178\04_maps_and_coords\MAP_COORDS_AND_ARCH_AUDIT_BC178.json").read_text(encoding="utf-8"))

# ==============================================================================
# SECTION 1: VERBATIM THESIS EXTRACTION (4_DangXuanDuc.docx, .pdf, 01_Chuc_Nang_He_Thong.docx)
# ==============================================================================
docx_paras = thesis_dump["4_DangXuanDuc.docx"]["paragraphs"]
pdf_pages = thesis_dump["4_DangXuanDuc.pdf"]["pages"]
cn_paras = thesis_dump["01_Chuc_Nang_He_Thong.docx"]["paragraphs"]

# Build exact section verbatim text for 3, 4.1, 4.2, 5.1, 5.2, 6
sec_paras = {}
cur_sec = "header"
for p in docx_paras:
    t = p["text"]
    m = re.match(r"^(1|2|3|4|4\.1|4\.2|5|5\.1|5\.2|6)\.\s+", t)
    if m and (p["style"].startswith("Heading") or len(t) < 80):
        cur_sec = m.group(1)
    sec_paras.setdefault(cur_sec, []).append(p)


def find_pdf_pages_for_text(text_snippet: str):
    # Match first 40 normalized chars in pdf_pages
    norm = re.sub(r"\s+", " ", text_snippet).strip()
    probe = norm[:42] if len(norm) >= 42 else norm
    hits = []
    for pg in pdf_pages:
        if probe in re.sub(r"\s+", " ", pg["text"]):
            hits.append(pg["page"])
    if not hits and len(norm) > 20:
        probe2 = norm[8:38]
        for pg in pdf_pages:
            if probe2 in re.sub(r"\s+", " ", pg["text"]):
                hits.append(pg["page"])
    return hits


target_sections = ["3", "4.1", "4.2", "5.1", "5.2", "6"]
verbatim_sections = {}
for s in target_sections:
    plist = sec_paras.get(s, [])
    pages_covered = sorted({pg for p in plist for pg in find_pdf_pages_for_text(p["text"])})
    verbatim_sections[f"section_{s}"] = {
        "section_number": s,
        "heading": plist[0]["text"] if plist else "",
        "pdf_pages": pages_covered,
        "paragraphs": [
            {
                "docx_paragraph_idx": p["idx"],
                "pdf_pages": find_pdf_pages_for_text(p["text"]),
                "verbatim_text": p["text"],
            }
            for p in plist
        ],
    }

# Extract key verbatim passages from 01_Chuc_Nang_He_Thong.docx relevant to AI/Price/Map/Services/Recommendation
cn_relevant = []
cur_h = ""
for p in cn_paras:
    t = p["text"]
    if re.match(r"^([0-9]+\.|[0-9]+\.[0-9]+|[IVX]+\.|PHẦN|NHÓM)", t) and len(t) < 120:
        cur_h = t
    if re.search(
        r"(bản đồ|google maps|khoảng cách|haversine|dự đoán|giá tham khảo|gợi ý|tư vấn|random forest|xgboost|cosine|content-based|ăn sáng|bữa sáng|đậu xe|đỗ xe|tiện nghi|dịch vụ|api|flask|localhost|hotel booking)",
        t,
        re.IGNORECASE,
    ):
        cn_relevant.append({"docx_paragraph_idx": p["idx"], "parent_heading": cur_h, "verbatim_text": t})

# Helper to find exact verbatim matches across 4_DangXuanDuc.docx (+ PDF page) & 01_Chuc_Nang_He_Thong.docx
def locate_checkpoint(cp_id: str, label: str, regex_pat: str):
    hits_dc = []
    for s in ["3", "4", "4.1", "4.2", "5", "5.1", "5.2", "6"]:
        for p in sec_paras.get(s, []):
            if re.search(regex_pat, p["text"], re.IGNORECASE):
                hits_dc.append(
                    {
                        "source_doc": "4_DangXuanDuc.docx / 4_DangXuanDuc.pdf",
                        "section": s,
                        "docx_paragraph_idx": p["idx"],
                        "pdf_pages": find_pdf_pages_for_text(p["text"]),
                        "verbatim_quote": p["text"],
                    }
                )
    hits_cn = []
    for item in cn_relevant:
        if re.search(regex_pat, item["verbatim_text"], re.IGNORECASE):
            hits_cn.append(
                {
                    "source_doc": "01_Chuc_Nang_He_Thong.docx",
                    "parent_heading": item["parent_heading"],
                    "docx_paragraph_idx": item["docx_paragraph_idx"],
                    "verbatim_quote": item["verbatim_text"],
                }
            )
    return {
        "checkpoint_id": cp_id,
        "checkpoint_label": label,
        "found_in_thesis_outline": len(hits_dc) > 0,
        "found_in_system_functions_doc": len(hits_cn) > 0,
        "thesis_outline_matches": hits_dc,
        "system_functions_doc_matches": hits_cn[:4],
    }


checkpoints_18 = [
    locate_checkpoint("CP-01", "Hotel Booking Demand", r"Hotel Booking Demand"),
    locate_checkpoint("CP-02", "Random Forest", r"Random Forest"),
    locate_checkpoint("CP-03", "XGBoost", r"XGBoost"),
    locate_checkpoint("CP-04", "Cosine Similarity", r"Cosine Similarity"),
    locate_checkpoint("CP-05", "Content-Based", r"Content-Based"),
    locate_checkpoint("CP-06", "Haversine", r"Haversine"),
    locate_checkpoint("CP-07", "Google Maps", r"Google Maps"),
    locate_checkpoint("CP-08", "Google Distance API / Distance Matrix API", r"Google Distance API|Distance Matrix API"),
    locate_checkpoint(
        "CP-09",
        "dự đoán giá theo số khách/số ngày/loại chuyến đi",
        r"Dự đoán giá.*số khách.*số ngày.*loại chuyến đi|dự đoán.*giá phòng tham khảo",
    ),
    locate_checkpoint("CP-10", "tư vấn giá hợp lý", r"Giá hợp lý|khoảng giá mong muốn|lọc phòng theo khoảng cách/giá"),
    locate_checkpoint("CP-11", "tư vấn khoảng cách gần", r"Khoảng cách gần|đo khoảng cách thực tế"),
    locate_checkpoint("CP-12", "tư vấn tiện nghi phù hợp", r"Tiện nghi phù hợp"),
    locate_checkpoint("CP-13", "tư vấn bữa sáng", r"gói ăn sáng|ăn sáng|bữa sáng|ăn uống"),
    locate_checkpoint("CP-14", "tư vấn chỗ đậu xe", r"chỗ đậu xe|đỗ xe"),
    locate_checkpoint("CP-15", "API kết nối ML", r"Flask API|kết nối API|dịch vụ API|API.*Học máy|kết nối.*AI"),
    locate_checkpoint("CP-16", "tích hợp trực tiếp website", r"tích hợp trực tiếp|tích hợp hệ tư vấn"),
    locate_checkpoint("CP-17", "thực nghiệm Localhost", r"Localhost|môi trường thử nghiệm local|XAMPP"),
    locate_checkpoint(
        "CP-18",
        "source code & script huấn luyện",
        r"Toàn bộ source code.*script Python huấn luyện mô hình AI|script Python huấn luyện",
    ),
]

# Verify how many of the 18 checkpoints matched in 4_DangXuanDuc
cp_found_count = sum(1 for c in checkpoints_18 if c["found_in_thesis_outline"])
print(f"[CHECKPOINTS] Found in 4_DangXuanDuc.docx/pdf: {cp_found_count}/18")
for c in checkpoints_18:
    if not c["found_in_thesis_outline"]:
        print("  MISSING IN OUTLINE:", c["checkpoint_id"], c["checkpoint_label"])

# ==============================================================================
# SECTION 2: INVENTORY OF ALL .JOBLIB MODELS & VND DATASET RE-VERIFICATION
# ==============================================================================
model_inventory = []
for fp in sorted((AI / "models").rglob("*.joblib")):
    rel = str(fp.relative_to(AI))
    model_inventory.append(
        {
            "rel_path": rel.replace("\\", "/"),
            "size_bytes": fp.stat().st_size,
            "sha256": sha256_file(fp),
        }
    )

# Check landmark overlaps for the 13 estimated hotels via live MariaDB RO
env = {}
for line in (BO / "storage_secure_config" / "db_runtime.local.env").read_text(encoding="utf-8-sig").splitlines():
    if "=" in line and not line.strip().startswith("#"):
        k, v = line.strip().split("=", 1)
        env[k.strip()] = v.strip().strip('"').strip("'")

conn = pymysql.connect(
    host=env.get("AI_DB_HOST", "127.0.0.1"),
    user=env.get("AI_DB_USER", "bookingone_ai_ro"),
    password=env.get("AI_DB_PASS", ""),
    database=env.get("AI_DB_NAME", "ql_datphongkhachsan"),
    charset="utf8mb4",
    cursorclass=pymysql.cursors.DictCursor,
)
with conn:
    with conn.cursor() as cur:
        cur.execute("SET SESSION TRANSACTION READ ONLY")
        cur.execute(
            "SELECT Ma_Dia_Danh, Ten_Dia_Danh, Ma_Tinh_Thanh, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km "
            "FROM dia_danh_du_lich ORDER BY Ma_Tinh_Thanh, Ma_Dia_Danh"
        )
        all_lms = cur.fetchall()

est_13_enriched = []
for h in db_data["estimated_13_hotels"]:
    lat, lng = float(h["Vi_Do"]), float(h["Kinh_Do"])
    same_prov_lms = []
    within_15km_lms = []
    for lm in all_lms:
        if lm["Vi_Do"] is None or lm["Kinh_Do"] is None:
            continue
        d = round(hav_km(lat, lng, float(lm["Vi_Do"]), float(lm["Kinh_Do"])), 3)
        rad = float(lm["Ban_Kinh_Mac_Dinh_Km"] or 0.0)
        entry = {
            "ma_dia_danh": int(lm["Ma_Dia_Danh"]),
            "ten_dia_danh": lm["Ten_Dia_Danh"],
            "haversine_km": d,
            "default_radius_km": rad,
            "would_slip_inside_default_radius_if_unguarded": d <= rad,
        }
        if int(lm["Ma_Tinh_Thanh"]) == int(h["Ma_Tinh_Thanh"]):
            same_prov_lms.append(entry)
        if d <= max(rad, 15.0):
            within_15km_lms.append(entry)
    same_prov_lms.sort(key=lambda x: x["haversine_km"])
    within_15km_lms.sort(key=lambda x: x["haversine_km"])
    h_copy = dict(h)
    h_copy["same_province_landmarks"] = same_prov_lms
    h_copy["landmarks_within_15km_or_default_radius"] = within_15km_lms
    if int(h["Ma_Khach_San"]) == 257:
        h_copy["bc178_forensic_conflict_summary"] = (
            "DEC-BC178-01 REVERTED TO ESTIMATED (phuong_xa): Unresolved 1,658.9 m conflict between Official Muong Thanh "
            "embed (18.801348, 105.709884, zoomed-out !1d15107.7m inland) vs Wikidata Q111862660 (18.804464, 105.725296); "
            "OSM has 0 named Mường Thanh POIs in Cửa Lò and Nominatim address ('232 Bình Minh, Cửa Lò') lands 3,188.1 m SE."
        )
    elif int(h["Ma_Khach_San"]) == 265:
        h_copy["bc178_forensic_conflict_summary"] = (
            "DEC-BC178-01 REVERTED TO ESTIMATED (phuong_xa): Massive 42,346.2 m (42.35 km) discrepancy between Official "
            "Muong Thanh embed (20.703956, 105.545966 in Phú Thọ) vs Wikidata Q111862705 (20.539480, 105.912960). "
            "Live OSM geometry proves directional contradiction: DB coord sits ~190 m SOUTH of Cầu Hồng Phú (way/167101322), "
            "directly contradicting official address 'Khu Đất phía Bắc Cầu Hồng Phú'."
        )
    est_13_enriched.append(h_copy)

slip_risk_count = sum(
    1 for h in est_13_enriched if any(x["would_slip_inside_default_radius_if_unguarded"] for x in h["landmarks_within_15km_or_default_radius"])
)
print(f"[WP8] Estimated hotels that WOULD slip inside a landmark default_radius_km if unguarded: {slip_risk_count}/13")
for h in est_13_enriched:
    slips = [x for x in h["landmarks_within_15km_or_default_radius"] if x["would_slip_inside_default_radius_if_unguarded"]]
    if slips:
        print(f"  RISK KS#{h['Ma_Khach_San']} ({h['Ten_Khach_San']}): {slips}")

# ==============================================================================
# SECTION 3: ASSEMBLE FINAL DELIVERABLE JSON
# ==============================================================================
deliverable = {
    "artifact_id": "WP1_WP8_THESIS_PRICE_AND_GEO_AUDIT_BC180",
    "schema_version": "BC180_W1_WP1_WP8_v1.0",
    "batch": "BC180",
    "wave": "Wave 1 — Worker 2 (Verbatim Thesis Auditor, WP1 ML Price Prediction & WP8 Maps/Distance Specialist)",
    "worker": "bc180-w1-thesis-price",
    "scope_tags": ["WP1", "WP8", "AUD-180-10", "AUD-180-11", "Section_XIX"],
    "generated_at": datetime.now(VN_TZ).isoformat(),
    "strict_boundary_attestation": {
        "product_code_datasets_models_docs_readonly": True,
        "mariadb_user": db_data["session_check"]["cur_user"],
        "mariadb_database": db_data["session_check"]["db_name"],
        "mariadb_tx_read_only": int(db_data["session_check"]["tx_ro"]),
        "mariadb_writes_executed": 0,
        "product_file_writes_executed": 0,
        "all_writes_strictly_inside_evidence_bc180_02": True,
        "credentials_or_secrets_exposed": 0,
    },

    # --------------------------------------------------------------------------
    # TASK 1: VERBATIM THESIS EXTRACTION & 18 MANDATORY CHECKPOINTS
    # --------------------------------------------------------------------------
    "task_1_verbatim_thesis_audit": {
        "source_documents": {
            "thesis_outline_docx": {
                "path": r"D:\Do_An_Tot_Nghiep\4_DangXuanDuc.docx",
                "sha256": sha256_file(Path(r"D:\Do_An_Tot_Nghiep\4_DangXuanDuc.docx")),
                "paragraph_count": len(docx_paras),
                "table_count": len(thesis_dump["4_DangXuanDuc.docx"]["tables"]),
            },
            "thesis_outline_pdf": {
                "path": r"D:\Do_An_Tot_Nghiep\4_DangXuanDuc.pdf",
                "sha256": sha256_file(Path(r"D:\Do_An_Tot_Nghiep\4_DangXuanDuc.pdf")),
                "page_count": len(pdf_pages),
            },
            "system_functions_docx": {
                "path": r"D:\Do_An_Tot_Nghiep\01_Chuc_Nang_He_Thong.docx",
                "sha256": sha256_file(Path(r"D:\Do_An_Tot_Nghiep\01_Chuc_Nang_He_Thong.docx")),
                "paragraph_count": len(cn_paras),
                "ai_map_price_service_relevant_paragraphs": len(cn_relevant),
            },
        },
        "verbatim_sections_3_4_1_4_2_5_1_5_2_6": verbatim_sections,
        "system_functions_doc_relevant_verbatim_excerpts": cn_relevant,
        "mandatory_18_checkpoints_summary": {
            "total_checkpoints": 18,
            "found_in_thesis_outline_count": cp_found_count,
            "checkpoints": checkpoints_18,
        },
    },

    # --------------------------------------------------------------------------
    # TASK 2: WP1 (AUD-180-10) — ML PRICE PREDICTION + CONFORMAL + VND + DEMO SPEC
    # --------------------------------------------------------------------------
    "task_2_wp1_aud_180_10_ml_price_prediction": {
        "dataset_audit": {
            "raw_hotel_bookings_csv": {
                "path": r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\data\hotel_bookings.csv",
                "rows": 119390,
                "domain": "Portugal (Lisbon City Hotel & Algarve Resort Hotel, 2015-07-01..2017-08-31)",
                "currency": "EUR",
                "source_citation": "Antonio, de Almeida & Nunes (2019), Hotel booking demand datasets, Data in Brief 22: 41-49",
            },
            "clean_bc178b_csv": {
                "path": r"D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI\data\processed\bc178b\portugal_bookings_clean_bc178b.csv",
                "sha256": w5_data["input_lineage_sha256"]["portugal_bookings_clean_bc178b.csv"],
                "rows_total": 73388,
                "filter_criteria": "is_canceled == 0, adr > 0, party_size >= 1, total_nights >= 1",
                "split_protocol": "strict_0_date_overlap_chronological",
                "splits": {
                    "train": {"rows": 51372, "start": "2015-07-01", "end": "2017-02-02", "mean_adr_eur": 95.7733, "std_adr_eur": 43.6833},
                    "val": {"rows": 11010, "start": "2017-02-03", "end": "2017-05-18", "mean_adr_eur": 95.4137, "std_adr_eur": 40.1002},
                    "test": {"rows": 11006, "start": "2017-05-19", "end": "2017-08-31", "mean_adr_eur": 140.2171, "std_adr_eur": 51.9572},
                },
                "excluded_post_booking_leakage_columns": [
                    "is_canceled",
                    "reservation_status",
                    "reservation_status_date",
                    "assigned_room_type",
                    "days_in_waiting_list",
                    "booking_changes",
                ],
                "excluded_ancillary_wave7_targets": [
                    "target_parking_needed",
                    "target_special_requests",
                    "target_meal_upgrade",
                ],
            },
        },
        "joblib_model_inventory_and_rf_gap_finding": {
            "all_joblib_files_under_models": model_inventory,
            "critical_rf_artifact_finding": {
                "bc178b_eur_champion_xgb_exists": True,
                "bc178b_eur_champion_xgb_path": "models/bc178b/price/eur_adr_champion_bc178b.joblib",
                "bc178b_eur_chrono_rf_joblib_exists": False,
                "why_missing": (
                    "During BC178B Wave 5 (train_price_models_bc178b.py lines 649-662), non-champion models including "
                    "Chronological Random Forest were freed after evaluation to enforce the <=450 MB RSS guardrail; "
                    "only eur_adr_champion_bc178b.joblib (XGBoost) and eur_adr_dummy_baseline_bc178b.joblib were persisted."
                ),
                "legacy_rf_models_present_but_NOT_recommended_for_demo": [
                    {
                        "path": "models/bookingone_price_model.joblib",
                        "size_mb": 109.8,
                        "defect": "Legacy v1 Random 80/20 split (17 features, 81.67% exact tuple overlap + contemporaneous Summer 2017 leakage -> artificially optimistic MAE=13.95 EUR, R²=0.8139).",
                    },
                    {
                        "path": "models/v82_7/adr_random_forest_v82_7.joblib",
                        "size_mb": 85.0,
                        "defect": "Legacy v82_7 Chronological RF (17 features, trained WITH canceled bookings and post-inquiry request columns required_car_parking_spaces & total_of_special_requests).",
                    },
                ],
                "wave2_action_required": (
                    "Train and persist models/bc178b/price/eur_adr_random_forest_bc178b.joblib on exact BC178B train (N=51,372) "
                    "using exact W5 val-selected hyperparameters (RandomForestRegressor(n_estimators=100, max_depth=16, "
                    "min_samples_leaf=3, random_state=178, n_jobs=2)) + exact 26-feature ColumnTransformer so the isolated "
                    "localhost academic demo serves BOTH leak-free chronological Random Forest AND XGBoost side-by-side."
                ),
            },
            "sentinel_vnd_runtime_model_absent": not (AI / "models" / "bookingone_price_model_vnd.joblib").exists(),
        },
        "live_reproduced_metrics_and_bc179_same_split_comparison": {
            "bc178b_xgboost_champion_reproduced_live": {
                "artifact": "models/bc178b/price/eur_adr_champion_bc178b.joblib",
                "hyperparameters": {
                    "max_depth": 7,
                    "learning_rate": 0.08,
                    "reg_lambda": 1.0,
                    "subsample": 0.85,
                    "colsample_bytree": 0.85,
                    "n_estimators": 220,
                    "tree_method": "hist",
                },
                "val_11010": {"mae_eur": 16.4395, "rmse_eur": 23.2504, "r2": 0.6638, "medae_eur": 11.4087, "mape_pct": 18.36},
                "test_11006": {"mae_eur": 23.5093, "rmse_eur": 29.9931, "r2": 0.6667, "medae_eur": 20.5294, "mape_pct": 19.52},
                "dtype_inference_guardrail_discovered": (
                    "CRITICAL: Passing raw int64/float64 pandas DataFrames directly into eur_adr_champion_bc178b.joblib "
                    "without casting EUR_NUMERIC_FEATURES to np.float32 (as done in prepare_eur_features()) shifts test "
                    "MAE from 23.5093 -> 25.8956 EUR due to StandardScaler+XGBoost float64 vs float32 tree-split boundary drift! "
                    "Wave-2 inference MUST enforce exact prepare_eur_features() float32 numeric & str categorical casting."
                ),
            },
            "bc178b_chronological_rf_reproduced_live_in_memory": {
                "hyperparameters": {"n_estimators": 100, "max_depth": 16, "min_samples_leaf": 3, "random_state": 178, "n_jobs": 2},
                "val_11010": {"mae_eur": 17.0730, "rmse_eur": 24.5109, "r2": 0.6263, "medae_eur": 11.9164, "mape_pct": 21.49},
                "test_11006": {"mae_eur": 24.5004, "rmse_eur": 31.7988, "r2": 0.6254, "medae_eur": 20.1047, "mape_pct": 20.71},
                "delta_xgb_vs_rf_on_test_11006": {
                    "mae_delta_eur": -0.9911,
                    "mae_pct_delta": -4.05,
                    "rmse_delta_eur": -1.8057,
                    "r2_delta": 0.0413,
                },
            },
            "aud_bc179_01_authoritative_same_split_comparison": {
                "retracted_cross_split_claim": "-9.63% (26.0158 on BC162 canceled-inclusive N=17,578 vs 23.5093 on BC178B realized N=11,006)",
                "same_test_T1_11006_vs_raw_bc162_xgb_joblib": {
                    "bc162_mae_eur": 25.4999,
                    "bc162_r2": 0.5874,
                    "bc178b_xgb_mae_eur": 23.5093,
                    "bc178b_xgb_r2": 0.6667,
                    "mae_pct_delta": -7.81,
                    "mae_delta_eur": -1.9906,
                    "ci95_pct": [-8.66, -6.99],
                    "r2_delta": 0.0794,
                },
                "same_train_51372_and_same_test_T1_11006_vs_refit_bc162_17feat_xgb": {
                    "refit_bc162_mae_eur": 25.5608,
                    "refit_bc162_r2": 0.5836,
                    "bc178b_xgb_mae_eur": 23.5093,
                    "bc178b_xgb_r2": 0.6667,
                    "mae_pct_delta": -8.03,
                    "mae_delta_eur": -2.0514,
                    "ci95_pct": [-8.80, -7.27],
                    "r2_delta": 0.0831,
                },
                "same_train_51372_and_same_test_T1_11006_vs_refit_v1_rf_17feat": {
                    "refit_v1_rf_mae_eur": 26.1016,
                    "refit_v1_rf_r2": 0.5557,
                    "mae_pct_delta": -9.93,
                    "r2_delta": 0.1111,
                },
            },
            "temporal_and_cross_hotel_generalization_limits": {
                "temporal_regime_shift_val_to_test": {
                    "val_mean_adr_eur": 95.4137,
                    "test_summer_mean_adr_eur": 140.2171,
                    "mean_adr_jump_pct": 46.96,
                    "xgb_val_to_test_mae_increase_eur": 7.0698,
                    "rf_val_to_test_mae_increase_eur": 7.4274,
                },
                "cross_hotel_unseen_transfer": {
                    "train_resort_to_unseen_city_test": {"mae_eur": 36.76, "r2": -0.2579},
                    "train_city_to_unseen_resort_test": {"mae_eur": 45.59, "r2": 0.2536},
                    "scientific_conclusion": (
                        "Even within Portugal itself, transferring a price model from one unseen hotel property type "
                        "to another collapses R² to -0.2579 / 0.2536 — mathematically refuting any attempt to transfer "
                        "Portugal EUR models to unseen Vietnamese hotels in VND."
                    ),
                },
            },
        },
        "split_conformal_prediction_intervals_80_90": {
            "methodology": {
                "calibration_split": "Chronological val (N = 11,010, 2017-02-03..2017-05-18) — STRICTLY ZERO peeking at test",
                "evaluation_split": "Blind chronological test (N = 11,006, 2017-05-19..2017-08-31)",
                "finite_sample_quantile_formula": "k = ceil((n_cal + 1) * (1 - alpha)), order statistic s_(k)",
                "two_nonconformity_scores_evaluated": [
                    "1. Standard Additive Split-Conformal: s_i = |y_i - y_hat_i|, interval = [max(0, y_hat - q), y_hat + q]",
                    "2. Scale-Adaptive Relative Split-Conformal: s_i = |y_i - y_hat_i| / max(y_hat_i, 1.0), interval = [max(0, y_hat * (1 - r)), y_hat * (1 + r)]",
                ],
            },
            "xgboost_eur_adr_champion_bc178b": {
                "80pct": {
                    "nominal_coverage": 0.80,
                    "order_statistic_k": 8809,
                    "additive_conformal": {
                        "q_80_eur": 26.3246,
                        "val_coverage": 0.8001,
                        "test_coverage_overall": 0.6239,
                        "test_coverage_shoulder_may_jun": 0.6463,
                        "test_coverage_peak_jul_aug": 0.6077,
                        "test_coverage_city_hotel": 0.6453,
                        "test_coverage_resort_hotel": 0.5819,
                        "test_mean_width_eur": 52.6490,
                    },
                    "relative_scale_adaptive_conformal": {
                        "r_80_multiplier": 0.3067,
                        "val_coverage": 0.8001,
                        "test_coverage_overall": 0.8005,
                        "test_coverage_shoulder_may_jun": 0.7641,
                        "test_coverage_peak_jul_aug": 0.8269,
                        "test_coverage_city_hotel": 0.7963,
                        "test_coverage_resort_hotel": 0.8087,
                        "test_mean_width_eur": 75.4778,
                    },
                },
                "90pct": {
                    "nominal_coverage": 0.90,
                    "order_statistic_k": 9910,
                    "additive_conformal": {
                        "q_90_eur": 36.5303,
                        "val_coverage": 0.9001,
                        "test_coverage_overall": 0.7940,
                        "test_coverage_shoulder_may_jun": 0.8129,
                        "test_coverage_peak_jul_aug": 0.7803,
                        "test_coverage_city_hotel": 0.8225,
                        "test_coverage_resort_hotel": 0.7381,
                        "test_mean_width_eur": 73.0592,
                    },
                    "relative_scale_adaptive_conformal": {
                        "r_90_multiplier": 0.4033,
                        "val_coverage": 0.9001,
                        "test_coverage_overall": 0.9204,
                        "test_coverage_shoulder_may_jun": 0.8921,
                        "test_coverage_peak_jul_aug": 0.9410,
                        "test_coverage_city_hotel": 0.9231,
                        "test_coverage_resort_hotel": 0.9151,
                        "test_mean_width_eur": 99.2521,
                    },
                },
            },
            "random_forest_chrono_bc178b": {
                "80pct": {
                    "nominal_coverage": 0.80,
                    "order_statistic_k": 8809,
                    "additive_conformal": {
                        "q_80_eur": 27.8028,
                        "val_coverage": 0.8001,
                        "test_coverage_overall": 0.6480,
                        "test_coverage_shoulder_may_jun": 0.6735,
                        "test_coverage_peak_jul_aug": 0.6295,
                        "test_coverage_city_hotel": 0.6704,
                        "test_coverage_resort_hotel": 0.6040,
                        "test_mean_width_eur": 55.6056,
                    },
                    "relative_scale_adaptive_conformal": {
                        "r_80_multiplier": 0.3158,
                        "val_coverage": 0.8001,
                        "test_coverage_overall": 0.8001,
                        "test_coverage_shoulder_may_jun": 0.7743,
                        "test_coverage_peak_jul_aug": 0.8189,
                        "test_coverage_city_hotel": 0.8015,
                        "test_coverage_resort_hotel": 0.7974,
                        "test_mean_width_eur": 77.2972,
                    },
                },
                "90pct": {
                    "nominal_coverage": 0.90,
                    "order_statistic_k": 9910,
                    "additive_conformal": {
                        "q_90_eur": 38.9810,
                        "val_coverage": 0.9001,
                        "test_coverage_overall": 0.8033,
                        "test_coverage_shoulder_may_jun": 0.8330,
                        "test_coverage_peak_jul_aug": 0.7817,
                        "test_coverage_city_hotel": 0.8314,
                        "test_coverage_resort_hotel": 0.7481,
                        "test_mean_width_eur": 77.9617,
                    },
                    "relative_scale_adaptive_conformal": {
                        "r_90_multiplier": 0.4415,
                        "val_coverage": 0.9001,
                        "test_coverage_overall": 0.9317,
                        "test_coverage_shoulder_may_jun": 0.9126,
                        "test_coverage_peak_jul_aug": 0.9455,
                        "test_coverage_city_hotel": 0.9437,
                        "test_coverage_resort_hotel": 0.9081,
                        "test_mean_width_eur": 108.0680,
                    },
                },
            },
            "key_scientific_insight": (
                "Under Portugal's +47.0% Spring-to-Summer seasonal ADR jump (val mean 95.41 EUR -> test mean 140.22 EUR), "
                "standard fixed-width additive split-conformal under-covers on Summer test (XGB 80% -> 62.39%, 90% -> 79.40%; "
                "RF 80% -> 64.80%, 90% -> 80.33%) because heteroscedastic price variance scales with ADR level. "
                "By contrast, scale-adaptive relative split-conformal achieves near-exact blind test coverage "
                "(XGB 80.05% / 92.04%; RF 80.01% / 93.17%) across both Shoulder and Peak Summer windows! "
                "Wave-2 API MUST expose BOTH additive and scale-adaptive relative 80%/90% intervals with transparent empirical test coverage."
            ),
        },
        "exact_26_feature_input_mapping_without_fabrication": {
            "principle": (
                "User-supplied parameters map deterministically to their exact pre-booking columns; any omitted auxiliary "
                "feature falls back transparently to its documented training-split (train N=51,372) median (numeric) or "
                "mode (categorical), explicitly listed in response.imputed_defaults_applied — ZERO hidden fabrication."
            ),
            "user_facing_inputs_to_26_features": [
                {"api_field": "adults", "type": "int [1..10]", "maps_to": ["adults", "party_size", "is_family", "inferred_trip_persona"], "required": True},
                {"api_field": "children", "type": "int [0..10]", "default_if_omitted": 0, "maps_to": ["children", "party_size", "is_family", "inferred_trip_persona"]},
                {"api_field": "babies", "type": "int [0..5]", "default_if_omitted": 0, "maps_to": ["babies", "party_size", "is_family", "inferred_trip_persona"]},
                {"api_field": "nights (or checkin_date + checkout_date)", "type": "int [1..30]", "maps_to": ["total_nights", "stays_in_weekend_nights", "stays_in_week_nights", "weekend_night_ratio"], "exact_derivation": "Compute exact Fri/Sat weekend nights vs Sun-Thu week nights from checkin_date..checkout_date; weekend_night_ratio = stays_in_weekend_nights / total_nights"},
                {"api_field": "checkin_date", "type": "YYYY-MM-DD", "maps_to": ["arrival_year (clamped transparently to training domain 2015..2017 with out_of_period_warning if >2017)", "arrival_month_cat (f'M{month:02d}')", "arrival_week (ISO week 1..53)", "arrival_day_of_month (1..31)"]},
                {"api_field": "lead_time", "type": "int [0..730]", "default_if_omitted": "train_median (39.0 days) if not provided, or max(0, (checkin_date - booking_date).days) if booking_date supplied"},
                {"api_field": "trip_type (declared) -> inferred_trip_persona", "type": "enum {business_solo, couple_leisure, family_kids, group_friends}", "exact_handling": "Accept explicit user-declared trip_type OR derive via exact BC178B deterministic rule (preprocess_and_fe_bc178b.py:1543-1552: kids_total>0 -> 'family_kids'; party_size==1 or (corp & party_size<=2) -> 'business_solo'; party_size==2 -> 'couple_leisure'; else 'group_friends'). Always return BOTH declared_trip_type and model_inferred_trip_persona with mismatch flag if user declared e.g. business_solo with 2 children!"},
                {"api_field": "hotel_type", "type": "enum {'City Hotel', 'Resort Hotel'}", "default_if_omitted": "City Hotel (train mode)"},
                {"api_field": "reserved_room_type", "type": "enum {'A','B','C','D','E','F','G','H'}", "default_if_omitted": "A (train mode)"},
                {"api_field": "meal", "type": "enum {'BB','HB','SC','FB','Undefined'}", "default_if_omitted": "BB (train mode)"},
                {"api_field": "optional_advanced_fields", "fields": ["country", "market_segment", "distribution_channel", "customer_type", "deposit_type", "is_repeated_guest", "previous_cancellations", "previous_bookings_not_canceled"], "default_policy": "Exact train (N=51,372) median/mode listed below and echoed in response.imputed_defaults_applied"},
            ],
            "exact_train_51372_defaults": db_data["portugal_train_defaults"],
        },
        "vietnam_vnd_dataset_reverification": {
            "workspace_wide_scan_verdict": "ZERO_LICENSABLE_EXTERNAL_VND_ROOM_PRICE_DATASET_FOUND",
            "live_mariadb_ro_reverification": db_data["vnd_live_counts"],
            "verified_public_non_demo_vnd_counts": {
                "gia_phong_active_mo_ban": {"unique_rooms": 12, "distinct_hotels": 4, "note": "Flat calendar schedule (0 temporal variation dates)"},
                "loai_phong_gia_tham_khao_vnd": {"unique_rooms": 62, "distinct_hotels": 13, "note": "Static official website rack rates"},
                "union_deduplicated_total": {"unique_rooms": 74, "distinct_hotels": 17, "verified_commercial_paid_transactions": 0},
            },
            "other_workspace_datasets_checked_and_excluded": [
                {"dataset": "hotel_bookings.csv / portugal_bookings_clean_bc178b.csv", "rows": 73388, "reason_excluded_for_vnd": "Portugal EUR (2015-2017); EUR->VND FX conversion strictly prohibited."},
                {"dataset": "vihorec_hotels_cc_by_nc_4_0.csv", "rows": 27792, "reason_excluded_for_vnd": "Quarantined CC BY-NC 4.0 non-commercial research license; hotel review/catalog metadata, not dynamic room-night VND transaction history."},
                {"dataset": "hamos_reviews.jsonl / hamos_images.jsonl", "reason_excluded_for_vnd": "Vietnamese hotel reviews & image captions (NLP/semantic topics), zero structured room-night VND price labels."},
                {"dataset": "tripadvisor_reviews_raw.csv / uci_online_retail_cf_benchmark_clean.csv", "reason_excluded_for_vnd": "English reviews / UK retail e-commerce CF benchmark; zero Vietnam hotel VND prices."},
            ],
            "strict_prohibitions_confirmed": {
                "zero_tos_or_captcha_scraping": True,
                "zero_eur_to_vnd_fx_conversion": True,
                "zero_demo_or_flat_clone_mixing": True,
                "runtime_vnd_ml_status_locked": "CHUA_DU_DU_LIEU",
            },
        },
        "wave_2_isolated_localhost_academic_demo_blueprint": {
            "endpoint_spec": {
                "method": "POST",
                "route": "/api/research/eur-price-predict",
                "server": "BookingOne_AI/src/api_goi_y.py (Waitress WSGI on 127.0.0.1:5000)",
                "security_and_isolation_gates": [
                    "1. Strictly localhost-only guard (request.remote_addr in {'127.0.0.1', '::1'} AND no forwarded non-local host) + existing _require_internal_auth('/api/research/eur-price-predict').",
                    "2. NEVER invoked by /api/recommendations, /api/recommend, /api/similar-hotels, /api/service-recommendations, /api/price-model-status, khach-san.php, tim-kiem.php, chi-tiet-khach-san.php, or dat-phong.php (Checkout).",
                    "3. Customer AI runtime allowlist remains strictly COMP-01..03 ONLY; Vietnam VND ML status stays locked at CHUA_DU_DU_LIEU and models/bookingone_price_model_vnd.joblib remains ABSENT.",
                    "4. Models loaded lazily & read-only: models/bc178b/price/eur_adr_champion_bc178b.joblib (XGBoost) + newly persisted models/bc178b/price/eur_adr_random_forest_bc178b.joblib (Chronological RF, same 26 features & train=51,372).",
                    "5. Enforce exact prepare_eur_features()-compatible np.float32 numeric + str categorical DataFrame construction (preventing the float64 XGBoost drift bug discovered in this audit!).",
                    "6. Zero VND conversion fields in response (currency strictly 'EUR'; never return vnd_equivalent or fx_rate).",
                ],
                "request_json_schema": {
                    "adults": "int (1..10, required)",
                    "children": "int (0..10, default 0)",
                    "babies": "int (0..5, default 0)",
                    "nights": "int (1..30, required unless checkout_date supplied)",
                    "checkin_date": "YYYY-MM-DD (required; arrival_year clamped to 2017 if >2017 with explicit out_of_period_warning=true)",
                    "trip_type": "optional enum {business_solo, couple_leisure, family_kids, group_friends}",
                    "hotel_type": "optional enum {'City Hotel', 'Resort Hotel'} (default 'City Hotel')",
                    "reserved_room_type": "optional enum {'A'..'H'} (default 'A')",
                    "meal": "optional enum {'BB','HB','SC','FB','Undefined'} (default 'BB')",
                    "lead_time": "optional int [0..730] (default train median 39)",
                    "country": "optional ISO-3 string (default train mode 'PRT')",
                    "market_segment": "optional string (default 'Online TA')",
                    "distribution_channel": "optional string (default 'TA/TO')",
                    "customer_type": "optional string (default 'Transient')",
                    "deposit_type": "optional string (default 'No Deposit')",
                },
                "response_json_contract": {
                    "success": True,
                    "scope_isolation_stamp": "LOCALHOST_ACADEMIC_RESEARCH_DEMO_ONLY__PORTUGAL_EUR_2015_2017__NEVER_FOR_VIETNAM_VND",
                    "currency": "EUR",
                    "usable_for_vietnam_vnd": False,
                    "domain_disclaimer_vi": "Mô hình học máy dự đoán ADR (EUR/đêm) huấn luyện trên bộ dữ liệu Hotel Booking Demand (Bồ Đào Nha, 2015–2017, N=73.388). Chỉ dùng cho thực nghiệm học thuật cục bộ trên Localhost; tuyệt đối không quy đổi sang VNĐ và không can thiệp vào bảng giá GIA_PHONG hay xếp hạng khách sạn Việt Nam.",
                    "input_echo": {"declared_trip_type": "...", "model_inferred_trip_persona": "...", "out_of_period_year_clamped": True, "imputed_defaults_applied": {}},
                    "predictions": {
                        "xgboost_champion_bc178b": {
                            "predicted_adr_eur": "float",
                            "estimated_total_stay_eur": "round(predicted_adr_eur * total_nights, 2)",
                            "conformal_80pct_additive_eur": ["max(0, y_hat - 26.3246)", "y_hat + 26.3246"],
                            "conformal_90pct_additive_eur": ["max(0, y_hat - 36.5303)", "y_hat + 36.5303"],
                            "conformal_80pct_relative_eur": ["max(0, y_hat * (1 - 0.3067))", "y_hat * (1 + 0.3067)"],
                            "conformal_90pct_relative_eur": ["max(0, y_hat * (1 - 0.4033))", "y_hat * (1 + 0.4033)"],
                            "offline_benchmarks": {"val_mae_eur": 16.4395, "test_mae_eur": 23.5093, "test_r2": 0.6667, "test_coverage_relative_80_90": [0.8005, 0.9204]},
                        },
                        "random_forest_chrono_bc178b": {
                            "predicted_adr_eur": "float",
                            "estimated_total_stay_eur": "round(predicted_adr_eur * total_nights, 2)",
                            "conformal_80pct_additive_eur": ["max(0, y_hat - 27.8028)", "y_hat + 27.8028"],
                            "conformal_90pct_additive_eur": ["max(0, y_hat - 38.9810)", "y_hat + 38.9810"],
                            "conformal_80pct_relative_eur": ["max(0, y_hat * (1 - 0.3158))", "y_hat * (1 + 0.3158)"],
                            "conformal_90pct_relative_eur": ["max(0, y_hat * (1 - 0.4415))", "y_hat * (1 + 0.4415)"],
                            "offline_benchmarks": {"val_mae_eur": 17.0730, "test_mae_eur": 24.5004, "test_r2": 0.6254, "test_coverage_relative_80_90": [0.8001, 0.9317]},
                        },
                    },
                },
            },
            "php_isolated_page_spec": {
                "file_path": "BookingOne/booking_khach_san/nghien-cuu-du-doan-gia.php",
                "access_control": "Localhost-only guard ($_SERVER['REMOTE_ADDR'] in ['127.0.0.1', '::1']), HTTP 403 outside localhost; NO link in customer primary booking navbar or checkout flow (linked ONLY from admin/research footer or direct URL for thesis defense demo).",
                "csp_compliance": "Strict CSP script-src-attr 'none' (0 inline onclick/onchange handlers; external or nonce-protected JS).",
                "mandatory_ui_elements": [
                    "Prominent top warning banner: Market = Portugal (Lisbon/Algarve), Currency = EUR (€), Period = 2015–2017, Research/Academic Localhost Demo ONLY, NOT Vietnam VND pricing.",
                    "Form inputs: adults, children, babies, checkin_date, nights, trip_type, hotel_type (City/Resort), reserved_room_type (A–H), meal (BB/HB/SC/FB), optional lead_time.",
                    "Side-by-side comparison cards: Chronological Random Forest (MAE 24.50€, R² 0.6254) vs Chronological XGBoost Champion (MAE 23.51€, R² 0.6667), showing point estimate (EUR/night & total stay EUR) + 80%/90% Split-Conformal uncertainty bands (both additive and scale-adaptive relative).",
                    "Transparent disclosure panel listing imputed training-split defaults (N=51,372) and Vietnam VND readiness status (CHUA_DU_DU_LIEU: 74 rooms / 17 hotels / 0 temporal variation / 0 verified commercial paid transactions).",
                ],
            },
            "decision_log_compliance_check": {
                "checked_file": "BookingOne/docs/project_control/DECISION_LOG.md",
                "checked_rules": [
                    "DEC-BC171-01..04 (statistical_reference_vnd is_ml_prediction=false; Vietnam VND checkout strictly from GIA_PHONG)",
                    "MODEL_CARD_PRICE_BC178B.md Section 1 (Prohibition on EUR->VND FX conversion and deploying Track A/B into customer Vietnam pricing)",
                    "BC179 Customer Allowlist (COMP-01..03 ONLY in customer runtime)",
                ],
                "violation_count": 0,
                "compliance_verdict": "100%_COMPLIANT_ZERO_DECISION_LOG_VIOLATION",
            },
        },
        "honest_4_track_academic_and_defense_verdicts": {
            "A_academic_training_random_forest_and_xgboost": {
                "status": "ACHIEVED_WITH_RIGOROUS_ANTI_LEAKAGE_PROOF",
                "summary": (
                    "Trained & benchmarked 7 algorithms (including Chronological Random Forest MAE=24.50€, R²=0.6254 and "
                    "Chronological XGBoost Champion MAE=23.51€, R²=0.6667) on leak-free Hotel Booking Demand Portugal EUR "
                    "(N=73,388 realized stays, 0-date-overlap chronological splits, same-split BC179 improvement -7.81%/-8.03% "
                    "over BC162 XGBoost), with full reproducible source code, Jupyter notebook, and pytest suite. "
                    "Wave-2 will also persist eur_adr_random_forest_bc178b.joblib alongside XGBoost."
                ),
            },
            "B_academic_localhost_api_and_demo": {
                "status": "READY_FOR_WAVE2_ISOLATED_IMPLEMENTATION",
                "summary": (
                    "Building POST /api/research/eur-price-predict + localhost-only nghien-cuu-du-doan-gia.php closes the "
                    "thesis outline's 'API kết nối ML + thực nghiệm Localhost' checkpoint cleanly for BOTH Random Forest and "
                    "XGBoost with honest Split-Conformal 80%/90% uncertainty bands, while remaining 100% isolated from "
                    "Vietnam customer pricing, ranking, and Checkout."
                ),
            },
            "C_vietnam_website_reference_price_ml": {
                "status": "CHUA_DU_DU_LIEU__HONESTLY_LOCKED_OUT_OF_PRODUCTION",
                "summary": (
                    "Live MariaDB RO confirms only 74 deduplicated public non-demo VND priced rooms across 17 hotels "
                    "(12 active GIA_PHONG + 62 static official website rack rates), 0 temporal price-variation dates, "
                    "and 0 verified commercial paid transactions (0/4 readiness gates passed; GroupKFold OOF R² <= 0.3083, "
                    "MAE >= 916,332 VND). No licensable external Vietnam VND room-price dataset exists in the workspace. "
                    "Customer website displays verified GIA_PHONG prices & non-ML statistical_reference_vnd only."
                ),
            },
            "D_items_to_discuss_with_thesis_advisor": [
                "1. Scope separation of ML Price Prediction: Confirm with advisor (GVHD Dương Thị Kim Chi) that training & serving RF/XGBoost on Portugal EUR Hotel Booking Demand via an isolated Localhost research demo page—while transparently holding Vietnam VND ML at CHUA_DU_DU_LIEU rather than fabricating synthetic VND data or multiplying EUR by FX—satisfies the thesis outline with higher scientific integrity.",
                "2. Map & Distance API substitution (WR-SRCH-008): Confirm replacing paid Google Maps JS API & Google Distance Matrix API with self-hosted MapLibre GL JS v4.7.1 + OpenFreeMap/OSM + verified Haversine (and optional pluggable Google Routes adapter behind DEC-06) due to academic zero-billing constraints.",
                "3. PHP Core Architecture vs Laravel wording in Section 6: Clarify that Section 5.2 allows 'PHP (Laravel Framework hoặc PHP thuần)' while Section 6 mentions Laravel; BookingOne is implemented in clean modular PHP 8 + PDO + strict CSP + Waitress Python Flask AI.",
                "4. Commercialization / External Sandbox Blockers (DEC-03/DEC-04): Confirm thesis defense evaluates Localhost + VNPAY Sandbox / Google OAuth Localhost live proofs, while commercial go-live items remain outside graduation-project scope.",
            ],
        },
    },

    # --------------------------------------------------------------------------
    # TASK 3: WP8 (AUD-180-11) — MAPS / DISTANCE MATRIX VS MAPLIBRE / HAVERSINE + 13 EST COORDS
    # --------------------------------------------------------------------------
    "task_3_wp8_aud_180_11_maps_distance_and_13_estimated_coords": {
        "decision_log_governance": {
            "DEC_06_WR_SRCH_008": "NEED_OWNER_DECISION — Keep MapLibre GL JS + Haversine vs purchase commercial road-routing API (Google/Goong/VietMap) behind W2-MAP-03 TTL cache.",
            "DEC_BC178_01": "Reverted KS#257 (Mường Thanh Grand Cửa Lò, 1,658.9 m conflict) & KS#265 (Mường Thanh Luxury Hà Nam, 42.35 km conflict + south of Cầu Hồng Phú directional contradiction) to Toa_Do_Uoc_Luong=1 / phuong_xa -> 283/296 (95.61%) exact, 13 estimated.",
            "DEC_BC178_06": "100% MapLibre GL JS v4.7.1 across all UI screens including hop-tac.php (0 Leaflet, 0 maps.googleapis.com in CSP).",
            "google_routes_adapter_status": "calculateGoogleRoutesDistances() exists in booking_khach_san/includes/functions.php:1303 as an optional inactive adapter when Google API key is absent; live localhost uses Haversine straight-line distance (R=6371 km) with explicit UI disclosure ('đường chim bay') and Google Maps deep-link directions (https://www.google.com/maps/dir/?api=1&destination=...) using street address when Toa_Do_Uoc_Luong=1.",
        },
        "live_mariadb_ro_coordinate_audit": {
            "session_verified_read_only": db_data["session_check"],
            "summary_counts": db_data["hotel_coord_summary"],
            "public_exact_ratio_pct": round(
                100.0 * db_data["hotel_coord_summary"]["public_296_exact"] / max(1, db_data["hotel_coord_summary"]["public_296_total"]),
                2,
            ),
            "landmark_table": db_data["landmark_table"],
            "landmark_total_count": db_data["landmark_total_count"],
            "all_13_estimated_coordinate_hotels": est_13_enriched,
            "slip_risk_if_unguarded_count": slip_risk_count,
            "spotlight_257_and_265": {
                "ks_257": next((h for h in est_13_enriched if int(h["Ma_Khach_San"]) == 257), None),
                "ks_265": next((h for h in est_13_enriched if int(h["Ma_Khach_San"]) == 265), None),
            },
        },
        "codebase_guard_verification_audit": {
            "layers_currently_blocking_estimated_coords": [
                {"file": "BookingOne_AI/src/goi_y_theo_noi_dung.py", "lines": "2370-2379, 3047-3048", "status": "GUARDED", "behavior": "Excludes _toa_do_uoc_luong==True BEFORE Haversine radius check (ma_ly_do='estimated_coordinates_excluded') for both active rooms and directory reference hotels."},
                {"file": "BookingOne_AI/src/goi_y_ket_hop.py", "lines": "665-720, 827-831", "status": "GUARDED", "behavior": "Sets dist_km=None and toa_do_uoc_luong=True; never computes fake Haversine distance score for estimated coordinates."},
                {"file": "BookingOne_AI/src/hamos_runtime_bc179.py", "lines": "913-936", "status": "GUARDED", "behavior": "Sets Vi_Do=None, Kinh_Do=None, has_verified_coords=False when _toa_do_uoc_luong==True so estimated hotels never enter /api/similar-hotels <=35 km Haversine."},
                {"file": "booking_khach_san/khach-san.php", "lines": "449-468, 531-542", "status": "GUARDED_POST_HOC", "behavior": "Manually wipes Trang_Thai_Khoang_Cach='estimated_centroid' & Khoang_Cach_Km=null AFTER attachAndSortHotelsByDistance(), before filterHotelsByRadius() and sort='khoang_cach'."},
                {"file": "booking_khach_san/tim-kiem.php", "lines": "570-616", "status": "GUARDED_POST_HOC", "behavior": "Manually wipes Trang_Thai_Khoang_Cach='estimated_centroid' & Khoang_Cach_Km=null AFTER attachAndSortHotelsByDistance(), before sort='khoang_cach' and filterHotelsByRadius()."},
                {"file": "booking_khach_san/chi-tiet-khach-san.php", "lines": "202-209, 1093, 1300-1326", "status": "GUARDED_POST_HOC", "behavior": "Manually wipes distance to null, renders area-estimate badge, and directs Google Maps link to street address text instead of estimated lat/lng."},
            ],
            "defense_in_depth_gaps_found_for_wave_2": [
                {
                    "gap_id": "WP8-G1",
                    "severity": "HIGH_DEFENSE_IN_DEPTH",
                    "file": "booking_khach_san/includes/functions.php",
                    "lines": "1418-1575",
                    "functions": ["attachAndSortHotelsByDistance", "attachHotelDistance"],
                    "finding": (
                        "Central shared PHP helper attachAndSortHotelsByDistance() NEVER checks Toa_Do_Uoc_Luong === 1! "
                        "It forwards all 13 estimated-coordinate hotels (including #257, #265, and #246/#268/#270/#272 which sit "
                        "within 0.62–1.44 km of city/landmark centroids!) to callPythonHaversineModule() AND calculateGoogleRoutesDistances(), "
                        "temporarily marks them Trang_Thai_Khoang_Cach='valid' with centroid distances, sorts them into $withCoords "
                        "when $sortByDistanceAsc===true, and leaves attachHotelDistance() (line 1571) completely unguarded unless callers manually wipe it."
                    ),
                    "wave2_exact_fix": (
                        "Inside attachAndSortHotelsByDistance() BEFORE building $minimalHotels (line 1452): detect "
                        "(int)($h['Toa_Do_Uoc_Luong'] ?? 0) === 1, exclude those indices from $minimalHotels (so neither Python "
                        "Haversine nor Google Routes is called on them), and immediately assign Trang_Thai_Khoang_Cach='estimated_centroid', "
                        "Khoang_Cach_Km=null, Khoang_Cach_Duong_Thang_Km=null, Khoang_Cach_Duong_Bo_Km=null, "
                        "Nhan_Khoang_Cach='Vị trí ước lượng theo khu vực'. Also handle the same flag in the !$hasValidDest branch (line 1433)."
                    ),
                },
                {
                    "gap_id": "WP8-G2",
                    "severity": "MEDIUM_DEFENSE_IN_DEPTH",
                    "file": "booking_khach_san/includes/search-demand-functions.php",
                    "lines": "1578-1593",
                    "functions": ["filterHotelsByRadius"],
                    "finding": "filterHotelsByRadius() checks Trang_Thai_Khoang_Cach !== 'valid' but does NOT explicitly check (int)($h['Toa_Do_Uoc_Luong'] ?? 0) === 1.",
                    "wave2_exact_fix": "Add explicit `if ((int)($h['Toa_Do_Uoc_Luong'] ?? 0) === 1) { continue; }` at the top of the foreach loop in filterHotelsByRadius().",
                },
                {
                    "gap_id": "WP8-G3",
                    "severity": "MEDIUM_DEFENSE_IN_DEPTH",
                    "file": "BookingOne_AI/src/tinh_khoang_cach.py",
                    "lines": "404-560",
                    "functions": ["tinh_khoang_cach_danh_sach_khach_san"],
                    "finding": "Low-level Python Haversine list calculator ignores Toa_Do_Uoc_Luong / toa_do_uoc_luong flags if passed in hotel dicts.",
                    "wave2_exact_fix": "Add `loai_tru_toa_do_uoc_luong: bool = True` parameter to tinh_khoang_cach_danh_sach_khach_san(); skip any record with truthy Toa_Do_Uoc_Luong/toa_do_uoc_luong/is_estimated_coordinates into danh_sach_bo_qua with ma_loi='estimated_coordinates_excluded'.",
                },
                {
                    "gap_id": "WP8-G4",
                    "severity": "VERIFICATION_TEST_MANDATE",
                    "scope": "Wave-2 Automated Regression Test Suite",
                    "wave2_exact_fix": (
                        "Add automated PHP + Python tests asserting that ALL 13 Toa_Do_Uoc_Luong=1 hotels — explicitly including "
                        "KS#257 (Mường Thanh Grand Cửa Lò), KS#265 (Mường Thanh Luxury Hà Nam), KS#246 (Nha Trang, 1.44 km from center), "
                        "and KS#268/#270/#272 (Hạ Long, 0.62 km from center) — ALWAYS yield Trang_Thai_Khoang_Cach='estimated_centroid', "
                        "Khoang_Cach_Km=null, and 0 inclusion in strict-radius filters across attachAndSortHotelsByDistance(), "
                        "filterHotelsByRadius(), tinh_khoang_cach_danh_sach_khach_san(), /api/recommendations, and /api/similar-hotels."
                    ),
                },
            ],
            "php_distance_helper_callers_audited": db_data["php_distance_helper_callers"],
        },
    },
}

out_path = OUT / "WP1_WP8_THESIS_PRICE_AND_GEO_AUDIT_BC180.json"
out_path.write_text(json.dumps(deliverable, ensure_ascii=False, indent=2), encoding="utf-8")

# Clean up temporary intermediate dump files so evidence dir stays crisp
for tmp_name in ("_tmp_thesis_dump.json", "_tmp_db_and_callers.json", "_tmp_forensics_results.json"):
    p = OUT / tmp_name
    if p.exists():
        p.unlink()

print(f"\n[SUCCESS] Wrote {out_path} ({out_path.stat().st_size:,} bytes, sha256={sha256_file(out_path)[:16]}...)")
