r"""
Assembles the authoritative BC179 Wave 1 Worker B deliverable:
  `D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc179\02_aud01_02_08\AUD_BC179_01_02_08_REPORT.json`

Consolidating:
  1. `AUD-BC179-01`: Apples-to-Apples Portugal EUR Old vs New Model Evaluation across all 6 legacy `.joblib`
     models, exact row-level overlap/leakage forensics, 3 leak-free same-test-set benchmarks (`T1`, `T2`, `T3`),
     3-step causal ablation, 500-replicate paired bootstrap 95% CIs, and formal retraction/qualification of
     BC178B's cross-split `-9.63%` MAE reduction figure.
  2. `AUD-BC179-02`: Independent Sealed Holdout Specification (`NH01..NH24` + `NHS01..NHS14`) with locked
     cryptographic SHA-256 hash and binding Wave 2 / Wave 3 blind evaluation rules.
  3. `AUD-BC179-08`: Forensic Audit of Service Labels, `Service NDCG@2 = 1.0000` self-referential single-author
     rule alignment & zero-ML ablation proof, full 29-rule statistical/domain-transfer audit, and binding
     Anti-Conflation Governance Rules for Wave 2 PHP/Python & Wave 5 PDF.
"""
from __future__ import annotations

import sys
sys.dont_write_bytecode = True

import hashlib
import json
from pathlib import Path
from typing import Any, Dict

REPO_ROOT = Path(r"D:\Do_An_Tot_Nghiep\BookingOne")
AI_ROOT = REPO_ROOT / "BookingOne_AI"
OUT_DIR = REPO_ROOT / "evidence" / "bc179" / "02_aud01_02_08"
MANIFEST_PATH = AI_ROOT / "data" / "manifests" / "bc179_independent_holdout_nh01_nh24.json"
REPORT_PATH = OUT_DIR / "AUD_BC179_01_02_08_REPORT.json"


def sha256_file(p: Path) -> str:
    return hashlib.sha256(p.read_bytes()).hexdigest()


def main() -> None:
    aud01 = json.loads((OUT_DIR / "_aud01_eur_results.json").read_text(encoding="utf-8"))
    aud08 = json.loads((OUT_DIR / "_aud08_and_db_census.json").read_text(encoding="utf-8"))
    manifest_obj = json.loads(MANIFEST_PATH.read_text(encoding="utf-8"))

    manifest_bytes = MANIFEST_PATH.read_bytes()
    manifest_sha256 = hashlib.sha256(manifest_bytes).hexdigest()

    champ_joblib_path = AI_ROOT / "models" / "bc178b" / "price" / "eur_adr_champion_bc178b.joblib"
    champ_sha256 = sha256_file(champ_joblib_path)
    champ_size = champ_joblib_path.stat().st_size

    report_payload: Dict[str, Any] = {
        "artifact_id": "AUD_BC179_01_02_08_REPORT",
        "schema_version": "BC179_WAVE1_AUDITS_01_02_08_v1.0",
        "batch": "BC179",
        "wave": "Wave 1 — Independent Sealed Holdout Architecture & Price/Service Provenance Forensics",
        "authored_by": "bc179-w1-holdout-aud (Wave 1 Worker B)",
        "authored_date": "2026-12-08",
        "audit_scope": ["AUD-BC179-01", "AUD-BC179-02", "AUD-BC179-08"],
        "strict_boundary_attestation": {
            "product_and_ai_existing_sources_readonly": True,
            "mariadb_user": "bookingone_ai_ro@localhost",
            "mariadb_session_mode": "SET SESSION TRANSACTION READ ONLY (@@session.tx_read_only = 1)",
            "mariadb_writes_executed": 0,
            "legacy_and_bc178b_joblib_writes_executed": 0,
            "recommender_or_ml_weights_run_or_tuned_on_nh01_nh24_or_nhs01_nhs14": 0,
            "credentials_or_tokens_exposed": 0,
            "written_deliverables_only": [
                "BookingOne_AI/data/manifests/bc179_independent_holdout_nh01_nh24.json",
                "evidence/bc179/02_aud01_02_08/AUD_BC179_01_02_08_REPORT.json"
            ]
        },
        "AUD_BC179_01_portugal_eur_apples_to_apples_evaluation": {
            "audit_verdict": "CROSS_SPLIT_MINUS_9_63_PCT_CLAIM_RETRACTED_AND_REPLACED_WITH_EXACT_SAME_SPLIT_METRICS",
            "executive_finding": (
                "BC178B compared BC162 XGBoost's MAE = 26.0158 EUR (R² = 0.5815) measured on BC162's N = 17,578 "
                "chronological test split (2017-05-22..2017-08-31, which retained duplicate rows and included 6,967 "
                "canceled bookings = 39.63% canceled!) against eur_adr_champion_bc178b.joblib's MAE = 23.5093 EUR "
                "(R² = 0.6667) measured on BC178B's N = 11,006 realized-stays chronological test split "
                "(2017-05-19..2017-08-31, 0% canceled), inflating the apparent MAE reduction to -9.63% across two "
                "different test populations. Furthermore, Legacy v1 (bookingone_price_model.joblib, random 80/20 split "
                "on N = 87,368 deduplicated rows) had 7,683 rows (79.62% by raw index) and 8,989 / 11,006 rows (81.67% "
                "by exact 17-feature + ADR tuple!) of BC178B's chronological test set directly inside its 80% training "
                "set. Evaluated strictly apples-to-apples on the EXACT SAME leak-free chronological test set T1 "
                "(N = 11,006 realized stays), raw adr_xgboost_bc162.joblib achieves MAE = 25.4999 EUR (RMSE = 33.3747, "
                "R² = 0.5874, MedAE = 20.8201) and re-fit Legacy-BC162-17feat XGBoost (trained on the exact same "
                "BC178B train N = 51,372) achieves MAE = 25.5608 EUR (RMSE = 33.5251, R² = 0.5836, MedAE = 20.6174), "
                "versus eur_adr_champion_bc178b.joblib at MAE = 23.5093 EUR (RMSE = 29.9931, R² = 0.6667, "
                "MedAE = 20.5294). Thus, the true leak-free same-split MAE reduction of BC178B over BC162 XGBoost is "
                "-7.81% (-1.9906 EUR, 95% CI [-8.66%, -6.99%], ΔR² = +0.0794) against raw BC162 .joblib and -8.03% "
                "(-2.0514 EUR, 95% CI [-8.80%, -7.27%], ΔR² = +0.0831) under identical train + identical test."
            ),
            "retraction_and_replacement_mandate_for_wave5_thesis": {
                "retracted_claim": "-9.63% MAE reduction (26.0158 -> 23.5093 EUR) comparing BC162 17,578-row canceled-inclusive test set vs BC178B 11,006-row realized-stays test set.",
                "authoritative_replacement_figures": {
                    "same_test_T1_raw_bc162_vs_bc178b_champion": {
                        "test_set": "T1: BC178B Chronological Realized Stays (N = 11,006, 2017-05-19..2017-08-31, 0 train overlap)",
                        "bc162_raw_joblib_mae_eur": 25.4999,
                        "bc162_raw_joblib_rmse_eur": 33.3747,
                        "bc162_raw_joblib_r2": 0.5874,
                        "bc162_raw_joblib_medae_eur": 20.8201,
                        "bc178b_champion_mae_eur": 23.5093,
                        "bc178b_champion_rmse_eur": 29.9931,
                        "bc178b_champion_r2": 0.6667,
                        "bc178b_champion_medae_eur": 20.5294,
                        "mae_delta_eur": -1.9906,
                        "mae_pct_delta": -7.81,
                        "mae_pct_delta_bootstrap_ci95": [-8.66, -6.99],
                        "r2_delta": 0.0794
                    },
                    "same_train_51372_and_same_test_T1_refit_bc162_vs_bc178b_champion": {
                        "train_set": "BC178B Chronological Realized Stays Train (N = 51,372, 2015-07-01..2017-01-24)",
                        "test_set": "T1: BC178B Chronological Realized Stays Test (N = 11,006, 2017-05-19..2017-08-31)",
                        "refit_bc162_17feat_mae_eur": 25.5608,
                        "refit_bc162_17feat_rmse_eur": 33.5251,
                        "refit_bc162_17feat_r2": 0.5836,
                        "refit_bc162_17feat_medae_eur": 20.6174,
                        "bc178b_champion_26feat_mae_eur": 23.5093,
                        "mae_delta_eur": -2.0514,
                        "mae_pct_delta": -8.03,
                        "mae_pct_delta_bootstrap_ci95": [-8.80, -7.27],
                        "r2_delta": 0.0831
                    },
                    "same_train_51372_and_same_test_T1_refit_v1_rf_vs_bc178b_champion": {
                        "refit_v1_rf100_17feat_mae_eur": 26.1016,
                        "refit_v1_rf100_17feat_rmse_eur": 34.6323,
                        "refit_v1_rf100_17feat_r2": 0.5557,
                        "refit_v1_rf100_17feat_medae_eur": 20.9974,
                        "bc178b_champion_26feat_mae_eur": 23.5093,
                        "mae_delta_eur": -2.5923,
                        "mae_pct_delta": -9.93,
                        "mae_pct_delta_bootstrap_ci95": [-10.80, -8.98],
                        "r2_delta": 0.1111
                    },
                    "same_test_T3_bc162_test_intersect_bc178b_test_10611": {
                        "test_set": "T3: BC162 Test ∩ BC178B Test (N = 10,611 realized stays, 2017-05-22..2017-08-31)",
                        "bc162_raw_joblib_mae_eur": 25.4075,
                        "refit_bc162_17feat_mae_eur": 25.4935,
                        "bc178b_champion_mae_eur": 23.4232,
                        "mae_pct_delta_vs_raw_bc162": -7.81,
                        "mae_pct_delta_vs_refit_bc162": -8.12
                    }
                }
            },
            "bc178b_champion_artifact_verified": {
                "rel_path": "models/bc178b/price/eur_adr_champion_bc178b.joblib",
                "size_bytes": champ_size,
                "sha256": champ_sha256,
                "input_feature_count": 26,
                "added_pre_booking_features_over_legacy_17": [
                    "reserved_room_type",
                    "country",
                    "deposit_type",
                    "arrival_week",
                    "inferred_trip_persona",
                    "total_nights",
                    "weekend_night_ratio",
                    "party_size",
                    "is_family",
                    "previous_cancellations",
                    "previous_bookings_not_canceled"
                ],
                "removed_post_inquiry_request_features_from_legacy_17": [
                    "required_car_parking_spaces",
                    "total_of_special_requests"
                ]
            },
            "three_step_causal_attribution_on_T1_11006": {
                "step_1_clean_canceled_and_dedup_train_with_fixed_17feat_bc162_xgb": {
                    "from_mae_eur": 25.4999,
                    "to_mae_eur": 25.5608,
                    "mae_pct_delta": 0.24,
                    "r2_delta": -0.0037,
                    "interpretation": "Statistically neutral (95% CI [-0.25%, +0.73%] spans 0); cleaning canceled bookings from training is conceptually required for realized-stay target fidelity rather than the source of the EUR error drop."
                },
                "step_2_upgrade_17_legacy_features_to_26_prebooking_features_with_fixed_bc162_xgb": {
                    "from_mae_eur": 25.5608,
                    "to_mae_eur": 24.1832,
                    "mae_pct_delta": -5.39,
                    "r2_delta": 0.0641,
                    "interpretation": "Primary scientific driver (~67% of total MAE gain and ~77% of R² gain), driven by pre-booking reserved_room_type, guest origin country, deposit_type, and arrival_date_week_number."
                },
                "step_3_validation_only_xgboost_regularization_and_depth_tuning_on_26feat": {
                    "from_mae_eur": 24.1832,
                    "to_mae_eur": 23.5093,
                    "mae_pct_delta": -2.79,
                    "r2_delta": 0.0190,
                    "interpretation": "Secondary genuine gain (~33% of total MAE gain), tuned strictly on chronological val (2017-01-25..2017-05-18)."
                }
            },
            "future_regime_temporal_leakage_note_on_T2": (
                "On T2 (N = 1,868 rows in Legacy v1's 20% random holdout ∩ BC178B chronological test with zero exact "
                "17-feature+ADR train tuple collisions), raw v1_random_forest scores MAE = 18.0443 EUR solely because "
                "its random 80% training split contained 7,683 contemporaneous Summer 2017 bookings (2017-05-19..08-31, "
                "when Portugal ADR jumped from 95.77 EUR train mean to 140.22 EUR summer peak), leaking future date-rate "
                "regime information across booking cohorts. When the exact same v1 RandomForestRegressor(n_estimators=100, "
                "max_depth=20, random_state=42) is re-fit honestly on BC178B chronological train (<= 2017-01-24), its "
                "T2 MAE degrades from 18.0443 -> 27.9144 EUR (R² = 0.5345), beaten by eur_adr_champion_bc178b.joblib "
                "at 24.7055 EUR (R² = 0.6656, -11.50% MAE reduction, 95% CI [-13.74%, -8.93%])."
            ),
            "detailed_6_legacy_models_and_3_test_sets": aud01
        },
        "AUD_BC179_02_sealed_independent_holdout_specification": {
            "audit_verdict": "SEALED_24_ROOM_SCENARIOS_AND_14_SERVICE_SCENARIOS_CRYPTOGRAPHICALLY_LOCKED",
            "sealed_manifest_lock": {
                "manifest_rel_path": "BookingOne_AI/data/manifests/bc179_independent_holdout_nh01_nh24.json",
                "manifest_abs_path": str(MANIFEST_PATH),
                "size_bytes": len(manifest_bytes),
                "sha256_locked": manifest_sha256,
                "schema_version": manifest_obj["schema_version"],
                "nh01_nh24_scenarios_count": len(manifest_obj["scenarios"]),
                "nhs01_nhs14_service_scenarios_count": len(manifest_obj["service_holdout_scenarios"]),
                "closed_world_nh_scenarios_count": sum(1 for s in manifest_obj["scenarios"] if s["closed_world_ground_truth"]),
                "open_world_nh_scenarios_count": sum(1 for s in manifest_obj["scenarios"] if not s["closed_world_ground_truth"]),
                "zero_match_counterfactual_scenarios_count": sum(1 for s in manifest_obj["scenarios"] if s["is_zero_match_expected"])
            },
            "mandatory_blind_governance_protocol": {
                "rule_1_zero_wave2_peeking_or_tuning": (
                    "Wave 2 engineers MUST NOT read NH01..NH24 or NHS01..NHS14 to fit LTR models, tune hybrid/service "
                    "simplex weights, add scenario-ID branches, or calibrate thresholds. All model fitting and weight "
                    "selection in Wave 2 MUST use strictly pre-existing dev splits (S01..S23 / HAMOS train+dev / "
                    "Portugal train+val)."
                ),
                "rule_2_wave3_cryptographic_verification": (
                    f"Before Wave 3 runs blind evaluation, Wave 3 MUST compute SHA-256 of "
                    f"BookingOne_AI/data/manifests/bc179_independent_holdout_nh01_nh24.json and assert exact equality "
                    f"with '{manifest_sha256}'. Any byte mismatch invalidates the blind holdout gate."
                ),
                "rule_3_provenance_honesty_in_thesis": (
                    "Wave 5 thesis & reports MUST describe NH01..NH24 and NHS01..NHS14 truthfully as a pre-Wave-2 "
                    "cryptographically sealed, model-independent domain-specification holdout authored against live "
                    "read-only MariaDB constraints (0 external human annotators, 0 production click/purchase telemetry)."
                )
            },
            "coverage_and_disjointness_proof": manifest_obj["coverage_matrix_summary"] | manifest_obj["disjointness_attestation"]
        },
        "AUD_BC179_08_service_labels_29_rules_and_ndcg_forensic_audit": {
            "audit_verdict": "SERVICE_NDCG_1_0000_PROVEN_SELF_REFERENTIAL_ZERO_ML_GAIN_AND_29_RULES_QUARANTINED_TO_SOFT_TIE_BREAKER",
            "self_referential_ndcg_at_2_forensic_proof": {
                "empirical_vn_purchase_rows_in_mariadb": aud08["persona_7_and_db_census"]["real_vn_service_purchase_census_datphong_dichvu"],
                "why_bc178b_ndcg_at_2_reached_1_0000": [
                    "1. Zero Empirical VN Labels: MariaDB DATPHONG_DICHVU has only 6 internal QA rows from 1 QA user and 0 commercial Vietnamese guest service purchases.",
                    "2. Single-Author Co-Authored Rubric & Scorer: In BookingOne_AI/src/bc178b/train_review_nlp_and_context_bc178b.py, PERSONAS_7_META['ideal_service_ids'] (lines 2052-2137) and ContextAwareServiceScorerBC178B's p_need lookup table (lines 2410-2487) were written by the same agent in the same file encoding identical persona->service priorities.",
                    "3. Tiny Candidate Pool & High Ideal Density on 4 Partner Hotels: Only 4 of 15 verified service hotels (KS #1..#4, 28 cases) were evaluated, leaving 11 verified service hotels unscored. After room-included #97 Breakfast (and LP #3 #96 Late Check-out) move to dich_vu_da_bao_gom, mean eligible pool size is just 4.25 items while 1.93 items (45.36%!) are marked binary ideal=1.0, giving even uniform random shuffling Expected Random NDCG@2 = 0.4975 (up to 0.7500 on P2 & P7).",
                    "4. Zero Marginal ML Contribution: Setting all Portugal XGBClassifier ML priors (parking/special/meal) to 0.0 across all 28 benchmark cases yields exact NDCG@2 = 1.0000 (marginal ML contribution = 0.0000), proving NDCG@2 = 1.0000 was 100% determined by hand-coded p_need alignment with hand-coded ideal_service_ids.",
                    "5. Synthetic Service-Budget Hint in BC178B 'Omitted trip_type' Test: At line 2702 of train_review_nlp_and_context_bc178b.py, BC178B's omitted-trip_type evaluation still passed persona['service_budget'] (150,000 VND for P5, 1,200,000 VND for P6), allowing infer_situational_persona() (lines 2307-2310) to reverse-engineer P5 and P6. Under true natural UI flow (trip_type=None AND service_budget=None), P5 collapses to P3_nghi_duong and NDCG@2 drops from 1.0000 -> 0.8571 (0.0000 on all 4 P5 cases)."
                ],
                "quantitative_ablation_summary": {
                    "evaluated_dev_cases": 28,
                    "hotels_scored_in_bc178b": [1, 2, 3, 4],
                    "verified_service_hotels_unscored_in_bc178b": [143, 149, 155, 168, 195, 202, 204, 206, 211, 239, 262],
                    "mean_eligible_services_per_case": 4.25,
                    "mean_ideal_services_per_case": 1.93,
                    "mean_ideal_density_pct": 45.36,
                    "uniform_random_expected_ndcg_at_2": 0.4975,
                    "bc178b_full_scorer_ndcg_at_2": 1.0000,
                    "ablation_zero_ml_priors_handcoded_rules_only_ndcg_at_2": 1.0000,
                    "marginal_ml_prior_gain_on_dev_ndcg_at_2": 0.0000,
                    "true_natural_ui_flow_no_triptype_no_svc_budget_ndcg_at_2": 0.8571
                },
                "per_case_diagnostics_28": aud08["persona_7_and_db_census"]["self_referential_ndcg1_proof"]["per_case_diagnostics_28"]
            },
            "association_rules_29_forensic_audit": aud08["rules_29_forensic_audit"],
            "binding_anti_conflation_governance_rules_for_wave2_and_wave5": {
                "GOV_SVC_01_verified_inventory_gate": (
                    "Ancillary service recommendations for hotel H and room R MUST strictly filter to active rows in "
                    "KHACHSAN_DICHVU (merged with LOAI_PHONG_DICHVU overrides for room R). Cross-domain priors MUST "
                    "NEVER fabricate, inject, or display unverified services that hotel H does not offer."
                ),
                "GOV_SVC_02_soft_tie_breaker_cap": (
                    "International inferred demand priors (Portugal 2015-2017 parking/special-requests/meal-board "
                    "proxies and HAMOS review co-mentions) may ONLY act as a bounded soft ordering tie-breaker "
                    "(combined weight <= 0.15 of total service suitability score) AFTER verified room-inclusion exclusion, "
                    "#96 turnover capacity gating, explicit user service_needs matching, and complimentary/price-tier rules. "
                    "The 12 rejected rules (10 with lift <= 1.05 or p_fisher >= 0.01, plus 2 confounded HAMOS proxy rules "
                    "#26 word_count>=40 and #29 mapped_dichvu_count>0) MUST NOT be given positive scoring weight."
                ),
                "GOV_SVC_03_zero_empirical_vn_probability_conflation": (
                    "Neither the Python API JSON, the PHP UI (chi-tiet-khach-san.php / dat-phong.php), nor the Wave 5 "
                    "thesis PDF may label or present Portugal/HAMOS prior scores as 'xác suất mua thực nghiệm của khách "
                    "Việt Nam' or 'tỷ lệ chuyển đổi thực tế'. UI/API provenance labels MUST distinguish verified catalog "
                    "compatibility ('Gợi ý theo ngữ cảnh chuyến đi & danh mục dịch vụ xác minh của khách sạn') from "
                    "international research priors."
                ),
                "GOV_SVC_04_never_auto_select_paid_services": (
                    "Every paid ancillary service (is_paid=true / Mien_Phi=0 and Bao_Gom_Trong_Gia_Phong=0) MUST render "
                    "unchecked by default (default_selected=false) in PHP booking flows so total checkout payable VND "
                    "never increases without explicit user opt-in; room-included services (Bao_Gom_Trong_Gia_Phong=1 at "
                    "hotel or LOAI_PHONG_DICHVU level, e.g. #97 Breakfast and Suite #96 on LP #3 / LP #6) MUST be isolated "
                    "in included_services with 0 upsell double-charge."
                ),
                "GOV_SVC_05_blind_multi_hotel_holdout_evaluation": (
                    "Wave 2/3 service ranking evaluation MUST report blind graded NDCG@2, NDCG@3, MRR, anti-double-charge "
                    "rate, non-auto-select compliance, and #96 turnover safety across all 14 sealed multi-hotel holdout "
                    "scenarios NHS01..NHS14 (covering all 11 previously unscored verified service hotels plus 3 operational "
                    "edge cases), and Wave 5 MUST explicitly disclose why BC178B's 4-hotel dev NDCG@2 = 1.0000 was "
                    "self-referential."
                )
            }
        }
    }

    OUT_DIR.mkdir(parents=True, exist_ok=True)
    serialized = json.dumps(report_payload, ensure_ascii=False, indent=2) + "\n"
    REPORT_PATH.write_text(serialized, encoding="utf-8")
    rep_bytes = REPORT_PATH.read_bytes()
    rep_sha256 = hashlib.sha256(rep_bytes).hexdigest()

    # Security scan: ensure zero password / token substrings leaked into either JSON deliverable
    for check_p in (MANIFEST_PATH, REPORT_PATH):
        txt_low = check_p.read_text(encoding="utf-8").lower()
        for forbidden_sub in ("ai_db_pass=", "db_pass=", "x-bookingone-internal-token:", "password\": \""):
            assert forbidden_sub not in txt_low, f"Secret scan tripped on {check_p}: {forbidden_sub}"

    print(json.dumps({
        "report_path": str(REPORT_PATH.relative_to(REPO_ROOT)).replace("\\", "/"),
        "report_size_bytes": len(rep_bytes),
        "report_sha256": rep_sha256,
        "locked_holdout_manifest_sha256": manifest_sha256,
        "locked_holdout_manifest_size_bytes": len(manifest_bytes),
    }, indent=2))


if __name__ == "__main__":
    main()
