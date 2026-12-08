"""
Automated Data Integrity, Anti-Leakage & Protected-Baseline Pytest Suite for BC178B Waves 3 & 4.

Run with:
    python -B -m pytest -p no:cacheprovider BookingOne_AI/tests/bc178b/test_w3_w4_data_integrity_bc178b.py
"""

from __future__ import annotations

import json
from pathlib import Path

import pandas as pd

from src.bc178b.preprocess_and_fe_bc178b import (
    AI_ROOT,
    EVIDENCE_W3_DIR,
    EXCLUDED_POST_BOOKING_LEAKAGE_COLS,
    MANIFEST_DIR,
    PROC_DIR,
    QUARANTINE_DIR,
    RAW_DIR,
    sha256_file,
    verify_protected_baseline,
)


def test_protected_baseline_100pct_untouched() -> None:
    check = verify_protected_baseline()
    assert check["status"] == "100%_UNTOUCHED_VERIFIED"
    assert check["core_20_protected_files_verified"] == "20/20"
    assert check["companion_metrics_json_verified"] == "1/1"
    assert check["all_235_pre_existing_bookingone_ai_files_verified"] == "235/235"
    assert check["sentinel_bookingone_price_model_vnd_joblib_absent"] is True
    assert check["new_files_strictly_confined_to_bc178b_namespaces"] is True


def test_dataset1_tripadvisor_lineage_and_zero_leakage() -> None:
    raw_p = RAW_DIR / "tripadvisor_reviews_raw.csv"
    clean_p = PROC_DIR / "tripadvisor_reviews_clean.csv"
    assert sha256_file(raw_p).startswith("cd07e515")
    df = pd.read_csv(clean_p)
    assert len(df) == 20491
    assert set(df["split"].unique()) == {"train", "val", "test"}

    # 0 duplicate review texts across splits
    tr = set(df.loc[df["split"] == "train", "review_text_clean"])
    va = set(df.loc[df["split"] == "val", "review_text_clean"])
    te = set(df.loc[df["split"] == "test", "review_text_clean"])
    assert len(tr & va) == 0
    assert len(tr & te) == 0
    assert len(va & te) == 0


def test_dataset2_hamos_hotel_disjoint_and_zero_bstatic_urls() -> None:
    df_rev = pd.read_csv(PROC_DIR / "hamos_reviews_clean.csv")
    assert len(df_rev) == 8796
    assert df_rev["split"].value_counts().to_dict() == {"train": 6156, "dev": 1320, "test": 1320}
    assert int(df_rev["contains_vi"].sum()) == 1093
    assert int((df_rev["detected_lang"] == "vi").sum()) == 1093

    h_tr = set(df_rev.loc[df_rev["split"] == "train", "hotel_id"])
    h_dv = set(df_rev.loc[df_rev["split"] == "dev", "hotel_id"])
    h_te = set(df_rev.loc[df_rev["split"] == "test", "hotel_id"])
    assert len(h_tr & h_dv) == 0
    assert len(h_tr & h_te) == 0
    assert len(h_dv & h_te) == 0

    df_cap = pd.read_csv(PROC_DIR / "hamos_vi_captions_clean.csv")
    assert len(df_cap) == 6358
    assert "photo_url" not in df_cap.columns
    assert not df_cap["caption_vi_clean"].astype(str).str.contains("bstatic.com", case=False).any()


def test_dataset3_bookingone_catalog_and_74_dedup_vnd_rooms() -> None:
    df_h = pd.read_csv(PROC_DIR / "bookingone_public_hotels_296.csv")
    assert len(df_h) == 296
    assert int((df_h["active_room_count_all_251"] > 0).sum()) == 251

    df_cb = pd.read_csv(PROC_DIR / "bookingone_public_rooms_cb_features.csv")
    assert len(df_cb) == 1050
    tn_cols = [c for c in df_cb.columns if c.startswith("tn_")]
    assert len(tn_cols) == 32
    bed_cols = ["bed_single", "bed_double", "bed_queen", "bed_king", "bed_bunk", "bed_sofa_bed", "bed_extra_bed"]
    for bc in bed_cols:
        assert bc in df_cb.columns
    assert df_cb["content_text_corpus"].notna().all()

    df_74 = pd.read_csv(PROC_DIR / "bookingone_vnd_dedup_74_rooms.csv")
    assert len(df_74) == 74
    assert int(df_74["Ma_Loai_Phong"].nunique()) == 74
    assert int(df_74["Ma_Khach_San"].nunique()) == 17
    assert df_74["price_source_type"].value_counts().to_dict() == {
        "listed_rack_rate": 62,
        "operational_qa_rate": 12,
    }


def test_dataset4_portugal_zero_date_overlap_and_zero_leakage_cols() -> None:
    df_pt = pd.read_csv(PROC_DIR / "portugal_bookings_clean_bc178b.csv")
    for col in EXCLUDED_POST_BOOKING_LEAKAGE_COLS:
        assert col not in df_pt.columns

    tr_max = df_pt.loc[df_pt["split"] == "train", "arrival_date"].max()
    va_min = df_pt.loc[df_pt["split"] == "val", "arrival_date"].min()
    va_max = df_pt.loc[df_pt["split"] == "val", "arrival_date"].max()
    te_min = df_pt.loc[df_pt["split"] == "test", "arrival_date"].min()
    assert tr_max < va_min
    assert va_max < te_min
    assert set(df_pt["inferred_trip_persona"].unique()) == {
        "business_solo",
        "couple_leisure",
        "family_kids",
        "group_friends",
    }


def test_dataset5_quarantine_and_manifests() -> None:
    assert (QUARANTINE_DIR / "vihorec_hotels_cc_by_nc_4_0.csv").is_file()
    df_uci = pd.read_csv(QUARANTINE_DIR / "uci_online_retail_cf_benchmark_clean.csv")
    assert (df_uci["domain_stamp"] == "DOMAIN=UK_GIFTWARE_RETAIL__OUT_OF_DOMAIN_CF_BENCHMARK_ONLY").all()
    assert set(df_uci["split"].unique()) == {"train", "val", "test"}

    proof_p = EVIDENCE_W3_DIR / "W3_W4_PREPROCESSING_AND_FE_PROOF_BC178B.json"
    manifest_p = MANIFEST_DIR / "BC178B_DATA_LINEAGE_AND_SPLITS_MANIFEST.json"
    cards_p = MANIFEST_DIR / "DATA_CARDS_BC178B.md"
    assert proof_p.is_file() and manifest_p.is_file() and cards_p.is_file()
    proof = json.loads(proof_p.read_text(encoding="utf-8"))
    assert proof["resource_guardrail_verification"]["within_900mb_ram_guardrail"] is True
    assert proof["waves_5_to_8_launch_ready"] is True
