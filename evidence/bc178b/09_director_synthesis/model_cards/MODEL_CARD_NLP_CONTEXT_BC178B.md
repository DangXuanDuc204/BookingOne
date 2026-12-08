# MODEL CARD — BC178B Waves 7 & 8: Hotel Review NLP, Vietnamese Topic Modeling & Context-Aware Service/Persona ML

- **Batch / Worker:** `BC178B` — `bc178b-w6-svc-nlp-ctx` (Worker 06, Sections X, XI & XV)
- **Deterministic Seed / Threads / Peak RSS:** `seed = 178`, `n_jobs = 2`, `peak_rss = 439.33 MB` (`<= 450 MB` guardrail)
- **Anti-Leakage Attestation (Section XII):** 100% of `TfidfVectorizer`, `CountVectorizer`, `MaxAbsScaler`, `TruncatedSVD`, and `ColumnTransformer` pipelines were `.fit()` **strictly on `train`**; all hyperparameters (`C`, `alpha`, `K`, thresholds) were chosen **strictly on `val`/`dev`**; frozen `test` was evaluated **once**.
- **Section XI Hard Governance:** **0** external reviews/ratings from TripAdvisor, HAMOS, or ViHoReC were copied or imported into `DANHGIA` (`active_public_reviews = 0`).

---

## 1. Saved `.joblib` Model Artifacts (`BookingOne_AI/models/bc178b/nlp_context/`)

| Artifact File | Task & Selected Champion | License & Governance Stamp | SHA-256 |
|---|---|---|---|
| `tripadvisor_sentiment_3class_bc178b.joblib` | Wave 8A-2 3-Class Sentiment (`8A2_LogisticRegression_Balanced`) | `ACADEMIC_RESEARCH_ONLY__NON_COMMERCIAL` | `7c009ff4e8683c9e...` |
| `tripadvisor_rating_5star_bc178b.joblib` | Wave 8A-3 1–5 Star Prediction (`8A3_LogisticRegression_5Class`) | `ACADEMIC_RESEARCH_ONLY__NON_COMMERCIAL` | `aab43dcaeae1a4f7...` |
| `hamos_vi_nmf_topics_bc178b.joblib` | Wave 8B Vietnamese Hospitality NMF (`K* = 12`) | `CC_BY_4_0__OFFLINE_VIETNAMESE_TOPIC_MODEL_ONLY` | `eae9e271cc085717...` |
| `context_ancillary_demand_xgb_bc178b.joblib` | Wave 7A Multi-Target Pre-Booking `XGBClassifier(hist)` | `PORTUGAL_PREBOOKING_CONTEXT_RESEARCH_PRIOR_ONLY` | `38c5d93a35eb5d44...` |

---

## 2. Wave 8A — TripAdvisor Hotel Review Sentiment & 1–5 Star Rating ML (`train=14,343 / val=3,074 / test=3,074`)

### 2.1 Sub-Task 8A-1: Binary Sentiment (`1–2★` vs `4–5★`) vs Student's `sentiment.py` Baseline

| Model | Val Macro-F1 | Test Accuracy | Test Macro-F1 | Test Neg-Class F1 (`1–2★`) | Test ROC-AUC | Test PR-AUC (Pos / Neg) | Train / Inf (ms) |
|---|---|---|---|---|---|---|---|
| `DummyClassifier (most_frequent)` | `0.4519` | `0.8245` | **`0.4519`** | **`0.0000`** | `0.5000` | `0.8245` / `0.1755` | `0.6` / `2.1` |
| `Student-Baseline MultinomialNB (sentiment.py unigram, alpha=1.0)` | `0.4562` | `0.8248` | **`0.4541`** | **`0.0041`** | `0.9136` | `0.9756` / `0.7733` | `1342.6` / `205.7` |
| `ComplementNB (1-2 gram, negation-aware TF-IDF)` | `0.9118` | `0.9432` | **`0.9014`** | **`0.8372`** | `0.9758` | `0.9945` / `0.9149` | `3294.7` / `643.4` |
| `LogisticRegression (1-2 gram + 14 aspect/lexical features)` | `0.9355` | `0.9563` | **`0.9265`** | **`0.8798`** | `0.9871` | `0.9971` / `0.9519` | `7078.2` / `639.7` |
| `CalibratedClassifierCV(LinearSVC, 1-2 gram + 14 aspect features)` | `0.9401` | `0.9592` | **`0.9281`** | **`0.8809`** | `0.9882` | `0.9973` / `0.9555` | `7025.9` / `653.3` |

### 2.2 Sub-Task 8A-2: Realistic 3-Class Sentiment (`Neg[1–2★]` / `Neu[3★]` / `Pos[4–5★]` — Retaining All `3★` Reviews)

| Model | Val Macro-F1 | Test Accuracy | Test Macro-F1 | Test Weighted-F1 | Neg F1 | **Neutral `3★` (P / R / F1)** | Pos F1 |
|---|---|---|---|---|---|---|---|
| `DummyClassifier (most_frequent)` | `0.2828` | `0.7365` | **`0.2828`** | `0.6247` | `0.0000` | **`0.0000` / `0.0000` / `0.0000`** | `0.8483` |
| `ComplementNB (1-2 gram + aspect counts)` | `0.5845` | `0.8478` | **`0.5750`** | `0.8010` | `0.7839` | **`0.6667` / `0.0122` / `0.0240`** | `0.9173` |
| `LogisticRegression(class_weight='balanced', 1-2 gram + aspects)` | `0.7182` | `0.8471` | **`0.7119`** | `0.8522` | `0.7828` | **`0.3947` / `0.4573` / `0.4237`** | `0.9291` |
| `LinearSVC(class_weight='balanced', 1-2 gram + aspects)` | `0.7082` | `0.8617` | **`0.6861`** | `0.8482` | `0.7911` | **`0.4620` / `0.2591` / `0.3320`** | `0.9352` |
| `XGBClassifier(tree_method='hist', SVD-96D + 14 aspect features)` | `0.6824` | `0.8243` | **`0.6729`** | `0.8284` | `0.7530` | **`0.3370` / `0.3689` / `0.3523`** | `0.9135` |

### 2.3 Sub-Task 8A-3: Fine-Grained 1–5 Star Rating Prediction

| Model | Val QWK | Test Exact 5★ Acc | Test Within ±1★ Acc | Test Macro-F1 | Test MAE (★) | Test RMSE (★) | Test QWK |
|---|---|---|---|---|---|---|---|
| `Dummy Majority Baseline (always 5★)` | `0.0000` | `0.4418` | `0.7365` | `0.1226` | `1.0478` | `1.6179` | **`0.0000`** |
| `LogisticRegression (5-class, 1-2 gram + aspects)` | `0.8164` | `0.6070` | `0.9545` | `0.5446` | `0.4483` | `0.7627` | **`0.8109`** |
| `LinearSVC (5-class, 1-2 gram + aspects)` | `0.8158` | `0.6116` | `0.9470` | `0.5361` | `0.4541` | `0.7833` | **`0.8065`** |
| `Ridge Ordinal Regression (clipped & rounded 1..5)` | `0.7863` | `0.5390` | `0.9655` | `0.4791` | `0.4964` | `0.7545` | **`0.7782`** |

---

## 3. Wave 8B — Vietnamese & Multilingual Hospitality Topic Modeling (`HAMOS` Hotel-Disjoint Splits) & Entity Audit

- **Selected Vietnamese NMF (`K* = 12` on `dev`):** Unseen-hotel `test` `C_NPMI = -0.0092`, `C_UMass = -1.2753`, `Topic Diversity = 0.8917`.
- **Selected Vietnamese LDA (`K* = 12` on `dev`):** Unseen-hotel `test` `C_NPMI = 0.1647`, `Perplexity = 1468.26`.
- **Ontology Coverage:** Mapped directly across **`32/32` `TIENNGHI`**, **`37/46` verified `DICHVU` (`53` verified hotel links)**, and all **7 Section X Trip Personas**.
- **Section XI Entity Matching Audit:** `HAMOS` (`3,399` hotel IDs, `0` street addresses) has `24` exact normalized name matches with BookingOne's `296` public hotels (`22` with embedded city token, `2` name-only unverified); `ViHoReC` (`560` rows, `CC BY-NC 4.0` quarantined) has `11` exact normalized name+city matches (`22` verified links in `ung_vien_khach_san`, `538` quarantined). **`0` external reviews imported to `DANHGIA`!**

---

## 4. Wave 7A & 7B — Pre-Booking Context -> Ancillary Demand ML, Association Rules & 7-Persona Evaluation

| Target (`portugal_bookings_clean_bc178b.csv`, `test=11,006`) | Model | Val PR-AUC | Test ROC-AUC | Test PR-AUC | Test F1 (`val τ*`) | Test Brier Score |
|---|---|---|---|---|---|---|
| `target_parking_needed` | `DummyClassifier (train prior)` | `0.0815` | `0.5000` | **`0.0890`** | `0.1634` | `0.0813` |
| `target_parking_needed` | `LogisticRegression (calibrated posterior + val threshold)` | `0.2480` | `0.8102` | **`0.2881`** | `0.3862` | `0.0709` |
| `target_parking_needed` | `HistGradientBoostingClassifier` | `0.2629` | `0.8198` | **`0.2967`** | `0.3704` | `0.0714` |
| `target_parking_needed` | `XGBClassifier(tree_method='hist', n_jobs=2)` | `0.2711` | `0.8255` | **`0.3094`** | `0.3933` | `0.0704` |
| `target_special_requests` | `DummyClassifier (train prior)` | `0.5233` | `0.5000` | **`0.6344`** | `0.7763` | `0.2542` |
| `target_special_requests` | `LogisticRegression (calibrated posterior + val threshold)` | `0.7240` | `0.6679` | **`0.7367`** | `0.7890` | `0.2180` |
| `target_special_requests` | `HistGradientBoostingClassifier` | `0.7288` | `0.6703` | **`0.7427`** | `0.7920` | `0.2159` |
| `target_special_requests` | `XGBClassifier(tree_method='hist', n_jobs=2)` | `0.7281` | `0.6737` | **`0.7436`** | `0.7957` | `0.2091` |
| `target_meal_upgrade` | `DummyClassifier (train prior)` | `0.1005` | `0.5000` | **`0.1561`** | `0.2700` | `0.1323` |
| `target_meal_upgrade` | `LogisticRegression (calibrated posterior + val threshold)` | `0.3009` | `0.7718` | **`0.3422`** | `0.4023` | `0.1170` |
| `target_meal_upgrade` | `HistGradientBoostingClassifier` | `0.2611` | `0.7931` | **`0.4689`** | `0.4884` | `0.1152` |
| `target_meal_upgrade` | `XGBClassifier(tree_method='hist', n_jobs=2)` | `0.3038` | `0.8084` | **`0.4866`** | `0.4725` | `0.1070` |

### 4.2 BookingOne 7-Persona Context-Aware Service + Room Scorer vs AS-IS `ServiceRecommender`
- **Explicit `trip_type` Service `NDCG@2` (`7 Personas × KS#1..#4`):** AS-IS `0.6123` -> **BC178B Context-Aware `1.0000`**
- **Omitted `trip_type` Natural Flow (`DEF-178A-07`) Service `NDCG@2`:** AS-IS `0.4020` -> **BC178B Context-Aware `1.0000`**
- **Budget (`P5`) vs Comfort (`P6`) Mean Top-1 Paid Service Price (`KS#1..#4`):** AS-IS `0 VND` vs `0 VND` -> **BC178B `73,750 VND` (`P5` Laundry) vs `405,000 VND` (`P6` Spa/Transfer)**
- **Room Persona Differentiation (`DEF-178A-06`):** `6` distinct Top-1 rooms across the 7 personas (vs AS-IS `1` identical room across `cong_tac` & `nghi_duong`).
- **Safety & Privacy Invariants:** `0` anti-double-charge violations, `0` `#96` turnover guard violations, `0` `[Demo]` unverified leaks across all `53` verified links, `0` auto-checked cart services, `0` secret clickstream tracking.

## 5. Publication Figures (`dpi=160`)
- `fig08_tripadvisor_sentiment_rating_comparison.png` (`133,899` B)
- `fig09_sentiment_confusion_matrix_3class.png` (`126,850` B)
- `fig10_hamos_vietnamese_topics_heatmap.png` (`291,129` B)
- `fig11_context_ancillary_roc_pr_curves.png` (`373,136` B)
