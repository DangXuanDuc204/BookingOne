# Model Card — Wave 6 Hotel, Room, Amenity, CF & Learning-to-Rank Recommenders (`BC178B`)

- **Batch / Wave:** `BC178B` — Wave 6 (`Section IX, XII, XIII & XV`)
- **Deterministic Seed:** `178`
- **Runtime Isolation:** `100% RESEARCH_PROTOTYPE_ISOLATED` (`0` existing runtime files or MariaDB rows modified)
- **External Human Annotators:** `0` (`S01..S23` and `H01..H14` are internal agent-authored OTA domain-rule specification benchmarks; `H07` tagged `PROFILING_TOUCHED_LATENCY_TUNED_HOLDOUT`)

## 1. Serialized Wave 6 Model Artifacts (`BookingOne_AI/models/bc178b/recommenders/`)
1. `tfidf_lsa64_hospitality_bc178b.joblib`: Bilingual (`VI+EN`) `TfidfVectorizer` (`1–2` word n-grams, `8,000` features, `sublinear_tf=True`, `np.float32`) + `TruncatedSVD(n_components=64, random_state=178)` LSA pretrained strictly on `HAMOS` `train` (`6,156` reviews + `4,395` VI captions) + BookingOne `1,050` public room descriptions (`11,601` docs, `0` HAMOS `dev/test` leakage, `0` preference labels). Per Section IX.1, `TruncatedSVD` learns unsupervised latent subspace projections, NOT supervised preference weights.
2. `xgbranker_s01_s23_research_bc178b.joblib`: `XGBRanker(objective='rank:ndcg', tree_method='hist', n_jobs=2)` + companion `LogisticRegression`, `RandomForestRegressor`, and `HistGradientBoostingRegressor` trained strictly on `S01..S23` (`21` query groups, `20` leak-free query-candidate features, `0%` `S_hybrid` usage!) tuned via 5-fold `GroupKFold(query_id)`.
3. `cf_item_knn_svd_uci_quarantine_bc178b.joblib`: Stamped `OUT_OF_DOMAIN_UK_RETAIL_BENCHMARK_ONLY` — sparse `Item-KNN` + `svds` Matrix Factorization benchmarked strictly offline on `uci_online_retail_cf_benchmark_clean.csv` (`4,080 × 3,661`, `train=186,273 -> val=39,965 -> test=39,965`). **NEVER wired to BookingOne hotel runtime!**

## 2. Frozen Holdout `H01..H14` Head-to-Head Comparison (`0.0%` Hard Constraint Violations)

| System | CSR | P@10 Var A (>=1, adap) | P@10 Var B (>=2, adap) | P@10 Var C (>=1, K=10) | P@10 Var D (>=2, K=10) | P@10 Var E (==3, adap) | R@10 (CW N=7) | NDCG@5 (N=11) | NDCG@5 (Static N=9) | MRR (grade==3, N=9) | Top-1 Multi-Room Savings (%) | Mean Latency (ms) |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `CB-MultiHot-Cosine (BC178A AS-IS 38-D)` | 1.0000 | 1.0000 | 0.9424 | 0.4727 | 0.4273 | 0.7848 | 0.9592 | 0.9810 | 0.9767 | 0.9444 | -3.81% | 5.48 |
| `CB-Amenity-Jaccard` | 1.0000 | 1.0000 | 0.9424 | 0.4727 | 0.4273 | 0.7848 | 0.9592 | 0.9630 | 0.9547 | 0.9167 | 57.04% | 13.24 |
| `CB-Amenity-Asymmetric-Coverage` | 1.0000 | 1.0000 | 0.9152 | 0.4727 | 0.4000 | 0.7576 | 0.9592 | 0.8895 | 0.8650 | 0.7870 | -15.81% | 13.27 |
| `CB-TFIDF-Bilingual-Cosine` | 1.0000 | 1.0000 | 0.9424 | 0.4727 | 0.4273 | 0.7848 | 0.9592 | 0.9855 | 0.9823 | 0.9444 | 4.70% | 13.30 |
| `CB-LSA64-KNN-Cosine` | 1.0000 | 1.0000 | 0.9424 | 0.4727 | 0.4273 | 0.7848 | 0.9592 | 0.9857 | 0.9825 | 0.9444 | 32.29% | 13.30 |
| `LTR-1_LogisticRegression` | 1.0000 | 1.0000 | 0.9333 | 0.4727 | 0.4182 | 0.7667 | 0.9592 | 0.9399 | 0.9265 | 0.8704 | -16.64% | 13.62 |
| `LTR-2_RandomForest` | 1.0000 | 1.0000 | 0.9424 | 0.4727 | 0.4273 | 0.7848 | 0.9592 | 0.9708 | 0.9643 | 0.9259 | 53.09% | 198.75 |
| `LTR-3_HistGradientBoosting` | 1.0000 | 1.0000 | 0.9333 | 0.4727 | 0.4182 | 0.7848 | 0.9592 | 0.9372 | 0.9232 | 0.9111 | 53.09% | 64.78 |
| `LTR-4_XGBRanker_NDCG` | 1.0000 | 1.0000 | 0.9424 | 0.4727 | 0.4273 | 0.7848 | 0.9592 | 0.9789 | 0.9742 | 0.9259 | 53.09% | 25.46 |
| `Hybrid-AS-IS (BC178A)` | 1.0000 | 1.0000 | 0.9424 | 0.4727 | 0.4273 | 0.7848 | 0.9592 | 0.9811 | 0.9769 | 0.9259 | 0.00% | 32.46 |
| `Hybrid-BC178B-Improved` | 1.0000 | 1.0000 | 0.9424 | 0.4727 | 0.4273 | 0.7848 | 0.9592 | 0.9902 | 0.9880 | 1.0000 | 57.04% | 13.31 |

## 3. Similar-Hotels Retrieval (`Top-5` Across All `251` Roomed Public Hotels)

| Content-Based Representation | Same-Property-Type@5 | Amenity-Jaccard@5 | Star-Tier-Agreement@5 | Bed-Compatibility@5 | Catalog Coverage (%) | Latency (ms/hotel) |
|---|---:|---:|---:|---:|---:|---:|
| `CB-MultiHot-Cosine (BC178A AS-IS 38-D)` | 0.7442 | 0.8268 | 0.8653 | 0.6102 | 90.44% | 0.1185 |
| `CB-Amenity-Jaccard` | 0.7450 | 0.8321 | 0.8207 | 0.5781 | 75.70% | 0.0165 |
| `CB-Amenity-Asymmetric-Coverage` | 0.6773 | 0.5591 | 0.7729 | 0.4886 | 35.46% | 0.0064 |
| `CB-TFIDF-Bilingual-Cosine` | 0.9737 | 0.6202 | 0.8837 | 0.7141 | 93.63% | 0.1246 |
| `CB-LSA64-KNN-Cosine` | 0.9721 | 0.5886 | 0.8805 | 0.7842 | 93.63% | 0.0806 |

## 4. Collaborative Filtering: Native Insufficiency Proof & Quarantined UK Retail Benchmark
- **Native BookingOne Hotel CF Verdict:** **`INSUFFICIENT_DATA`** (`14` internal accounts, `49` QA views, `3` favorites, `0` active public reviews across `296` public hotels; `0` fake ratings created).
- **Quarantined Out-of-Domain Benchmark (`OUT_OF_DOMAIN_UK_RETAIL_BENCHMARK_ONLY`, `test = 39,965` pairs):**

| CF Algorithm (UK Giftware Retail Quarantine) | Val-Tuned Params | Precision@10 | Recall@10 | NDCG@10 | MRR@10 | HitRate@10 | Item Coverage (%) | Novelty (bits) | Latency (ms/user) |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|
| `MostPopular Baseline` | `{}` | 0.0194 | 0.0323 | 0.0265 | 0.0482 | 0.1694 | 1.88% | 2.8231 | 0.0618 |
| `Item-Based Cosine KNN` | `{'k': 20}` | 0.0483 | 0.0968 | 0.0880 | 0.1503 | 0.3238 | 47.61% | 4.8750 | 0.0683 |
| `User-Based Cosine KNN` | `{'k': 100}` | 0.0460 | 0.0898 | 0.0806 | 0.1400 | 0.3196 | 23.46% | 3.5732 | 0.1358 |
| `TruncatedSVD / svds MF` | `{'n_components': 96}` | 0.0494 | 0.0912 | 0.0838 | 0.1465 | 0.3377 | 24.94% | 4.2488 | 0.0729 |
| `NMF Matrix Factorization` | `{'n_components': 48}` | 0.0450 | 0.0762 | 0.0720 | 0.1254 | 0.2993 | 18.49% | 4.1201 | 0.0669 |

## 5. Limitations, License & Runtime Integration Governance
- **Zero-Click LTR Disclosure:** `XGBRanker` and pointwise LTR models are offline domain-rule specification rankers trained on `21` `S01..S23` query groups (`External Human Annotators = 0`, `0` clickstream logs). While `XGBRanker` generalizes strongly on `H01..H14`, white-box **`Hybrid-BC178B-Improved`** delivers deterministic, auditable explainability (`0` black-box drift) and is recommended as the primary candidate architecture for **TO-BE Option C (`BC179-WP1/WP3`)**.
- **CC BY 4.0 Attribution:** `HAMOS` (`Doan et al., HCMUS, DOI: 10.17632/x46f4y4fpr.4`) caption/review vocabulary is CC BY 4.0 (zero third-party `bstatic.com` photos used; zero external reviews imported into `DANHGIA`).
- **CF Domain Quarantine:** `cf_item_knn_svd_uci_quarantine_bc178b.joblib` is strictly stamped `OUT_OF_DOMAIN_UK_RETAIL_BENCHMARK_ONLY` (UCI Online Retail DOI `10.24432/C5BW33`, CC BY 4.0) and is prohibited from hotel recommendation runtime.
