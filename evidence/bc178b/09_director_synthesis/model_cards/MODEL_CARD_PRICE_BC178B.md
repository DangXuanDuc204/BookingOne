# BookingOne BC178B — Section VIII & XV Machine Learning Price Prediction Model Card

- **Batch / Wave:** `BC178B` — Wave 5 (Machine Learning Price Prediction Experiments)
- **Worker:** `bc178b-w4-ml-price` (Worker 04)
- **Generated At:** `2026-12-08T12:20:52.542183+07:00`
- **Deterministic Random Seed:** `178`
- **Peak Process RSS:** `307.14 MB` (`<= 450.00 MB` guardrail, `n_jobs=2`, `np.float32`, `0` TensorFlow imports)
- **Protected Baseline Status:** `20/20` core protected files + `1/1` companion metrics JSON + `235/235` pre-existing `BookingOne_AI` files == **`100% UNTOUCHED`** (`models/bookingone_price_model_vnd.joblib` confirmed **ABSENT**).

---

## 1. Governance Scope, Intended Use & Strict Prohibitions

1. **Track A (`eur_adr_champion_bc178b.joblib` & `eur_adr_dummy_baseline_bc178b.joblib`):**
   - **Domain & Currency:** Portugal (Lisbon City Hotel & Algarve Resort Hotel, `2015-07-01 .. 2017-08-31`), **EUR (`€`)**.
   - **Intended Use:** Offline academic regression benchmarking of leak-free pre-booking chronological ADR prediction (`Section VIII`).
   - **Prohibited Use:** **NEVER** multiply EUR predictions by FX rates to quote, estimate, or substitute Vietnam VND room selling prices.
2. **Track B (`vnd_diagnostic_groupkfold_bc178b.joblib`):**
   - **Governance Stamp:** `RESEARCH_ONLY_INSUFFICIENT_FOR_RUNTIME` (`runtime_readiness_verdict = CHUA_DU_DU_LIEU`).
   - **Domain & Currency:** Authentic deduplicated BookingOne public Vietnam room prices (`N=74` rooms across `17` hotels in **VND**, `0` flat calendar clones, `0` hidden `[Demo]` seed hotels, `0` EUR-to-VND conversion).
   - **Prohibited Use:** **NEVER** deploy into `api_goi_y.py` or Checkout pricing (`GIA_PHONG` MySQL table remains the sole transactional price authority, and runtime VND ML status MUST remain locked at `CHUA_DU_DU_LIEU`).

---

## 2. Track A — Leak-Free Portugal EUR Chronological ADR Regression (`N = 73,388`)

### 2.1 Anti-Leakage Split & Preprocessing Architecture
- **Dataset:** `data/processed/bc178b/portugal_bookings_clean_bc178b.csv` (`is_canceled == 0`, `adr > 0`, `party_size >= 1`, `total_nights >= 1`).
- **Strict 0-Date-Overlap Chronological Windows:**
  - `train`: `2015-07-01 .. 2017-02-02` (`51,372` all / `41,298` deduplicated)
  - `val`: `2017-02-03 .. 2017-05-18` (`11,010` all / `9,120` deduplicated)
  - `test`: `2017-05-19 .. 2017-08-31` (`11,006` all / `9,486` deduplicated)
- **Excluded Post-Booking Leakage Columns:** `is_canceled`, `reservation_status`, `reservation_status_date`, `assigned_room_type`, `days_in_waiting_list`, `booking_changes` (plus Wave 7 ancillary targets `target_parking_needed`, `target_special_requests`, `target_meal_upgrade` excluded from `X`).
- **Pipeline Discipline:** `ColumnTransformer` (`SimpleImputer(median) + StandardScaler` on `16` float32 numeric features; `SimpleImputer(most_frequent) + OneHotEncoder(handle_unknown='ignore', min_frequency=25)` on `10` categorical features) fit **STRICTLY ON `train` (`51,372`) ONLY**. Hyperparameters tuned **STRICTLY ON `val` (`11,010`) ONLY**; `test` (`11,006`) evaluated **ONCE**.

### 2.2 All 7 Algorithms Benchmark (`val` Selection vs Single Locked `test` Evaluation)

| Model Key | Algorithm | Best Hyperparameters (`val`-Selected) | Val MAE (€) | Val RMSE (€) | Val R² | Test MAE (€) | Test RMSE (€) | Test R² | Test MedAE (€) | Test MAPE | Train Time |
|---|---|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `dummy_mean` | DummyRegressor (mean) | `{"strategy": "mean"}` | 30.3326 | 40.0999 | -0.0001 | **50.5018** | **68.3708** | **-0.7318** | 34.7267 | 34.62% | 1.06s |
| `dummy_median` | DummyRegressor (median) | `{"strategy": "median"}` | 29.9038 | 40.6664 | -0.0285 | **55.4587** | **73.2087** | **-0.9855** | 41.3600 | 37.22% | 1.07s |
| `ridge` | Ridge Regression | `{"alpha": 10.0}` | 17.6840 | 23.8485 | 0.6463 | **27.0833** | **36.4095** | **0.5089** | 21.1789 | 23.59% | 1.14s |
| `elastic_net` | ElasticNet Regression | `{"alpha": 0.05, "l1_ratio": 0.8}` | 18.1100 | 24.5527 | 0.6251 | **28.0805** | **38.4928** | **0.4511** | 20.9091 | 23.95% | 2.11s |
| `random_forest` | RandomForestRegressor | `{"max_depth": 16, "min_samples_leaf": 3, "n_estimators": 100}` | 17.0730 | 24.5109 | 0.6263 | **24.5004** | **31.7988** | **0.6254** | 20.1047 | 20.71% | 29.87s |
| `hist_gradient_boosting` | HistGradientBoostingRegressor | `{"learning_rate": 0.08, "max_leaf_nodes": 63, "l2_regularization": 1.0, "max_iter": 200}` | 16.5814 | 23.4233 | 0.6588 | **23.8811** | **30.4400** | **0.6567** | 20.5130 | 19.97% | 16.01s |
| `xgboost` | XGBRegressor (hist) | `{"max_depth": 7, "learning_rate": 0.08, "reg_lambda": 1.0, "subsample": 0.85, "colsample_bytree": 0.85, "n_estimators": 220}` | 16.4395 | 23.2504 | 0.6638 | **23.5093** | **29.9931** | **0.6667** | 20.5294 | 19.52% | 7.37s |

- **Selected Champion (`val` MAE Winner):** `xgboost` (**XGBRegressor (hist)**) achieving `val MAE = 16.4395 EUR (R² = 0.6638)` and frozen summer `test MAE = 23.5093 EUR, RMSE = 29.9931 EUR, R² = 0.6667` (`95% Bootstrap CI`: MAE `[23.1699, 23.8433]`, R² `[0.6538, 0.6788]`).
- **Head-to-Head vs Historical `BC162.1` (`bc162_ml_benchmark.json`):** Filtering out canceled bookings (`is_canceled==1`), eliminating boundary-date leakage, and incorporating pre-booking `reserved_room_type`, `country`, `deposit_type`, and `inferred_trip_persona` improved frozen chronological `test` accuracy from BC162 XGBoost (`MAE = 26.0158 EUR, R² = 0.5815`) to **`MAE = 23.5093 EUR, R² = 0.6667`** (`+2.5065 EUR` / `+9.63%` error reduction, `+0.0852` R² gain). By contrast, legacy random 80/20 non-chronological `bookingone_price_metrics.json` (`RF MAE = 13.9516 EUR, R² = 0.8139`) was artificially optimistic due to same-day group/temporal leakage across random splits.

### 2.3 Exact Duplicate-Row Ablation (`is_exact_dup == 0`, `N = 59,904` vs All `N = 73,388`)
- **All-Rows Champion (`train=51,372`) evaluated on `test_dedup (9,486)`:** `MAE = 24.1860 EUR`, `RMSE = 30.8897 EUR`, `R² = 0.6715`.
- **Deduplicated-Trained Champion (`train=41,298`) evaluated on `test_dedup (9,486)`:** `MAE = 24.2447 EUR`, `RMSE = 30.9376 EUR`, `R² = 0.6705` (`ΔMAE = +0.0587 EUR`, `ΔR² = -0.0010`).
- **Finding:** Because strict 0-date-overlap chronological splitting already prevents same-day group-booking duplicates (`13,484` rows) from crossing train/test boundaries, deduplicating `train` changes unseen future summer `test_dedup` `R²` by only `-0.0010`, confirming strong structural generalization rather than duplicate memorization.

### 2.4 Cross-Hotel Generalization (`Resort Hotel <-> City Hotel`) & Disaggregated `test` Error

- **Cross-Hotel Unseen Transfer:**
  - Trained on `Resort Hotel` (`20,424`) -> In-domain `Resort` test (`3,712`): `MAE = 24.73€, R² = 0.7707` vs **Unseen `City Hotel` test (`7,294`)**: `MAE = 36.76€, R² = -0.2579`.
  - Trained on `City Hotel` (`30,948`) -> In-domain `City` test (`7,294`): `MAE = 22.54€, R² = 0.4917` vs **Unseen `Resort Hotel` test (`3,712`)**: `MAE = 45.59€, R² = 0.2536`.

#### (a) Disaggregated Test Error by Hotel Type
| Hotel Type | Test Rows | Mean Actual (€) | MAE (€) | RMSE (€) | R² | MAPE |
|---|---:|---:|---:|---:|---:|---:|
| City Hotel | 7,294 | 132.36 | 22.4035 | 28.3249 | 0.5160 | 18.12% |
| Resort Hotel | 3,712 | 155.65 | 25.6823 | 33.0266 | 0.7514 | 22.29% |

#### (b) Disaggregated Test Error by Season (`2017-05-19 .. 2017-08-31`)
| Season Bucket | Test Rows | Mean Actual (€) | MAE (€) | RMSE (€) | R² | MAPE |
|---|---:|---:|---:|---:|---:|---:|
| Peak Summer (Jul-Aug) | 6,372 | 151.64 | 24.5306 | 31.2740 | 0.6887 | 18.91% |
| Shoulder (May-Jun) | 4,634 | 124.51 | 22.1051 | 28.1369 | 0.5246 | 20.37% |

#### (c) Disaggregated Test Error by Reserved Room Type
| Reserved Room Type | Test Rows | Mean Actual (€) | MAE (€) | RMSE (€) | R² | MAPE |
|---|---:|---:|---:|---:|---:|---:|
| Room `A` | 6,830 | 121.40 | 20.5568 | 25.9463 | 0.5118 | 19.22% |
| Room `B` | 59 | 112.00 | 22.2697 | 29.9805 | -0.1707 | 48.65% |
| Room `C` | 192 | 203.53 | 32.6365 | 39.0534 | 0.4793 | 15.56% |
| Room `D` | 2,477 | 152.54 | 24.3868 | 29.9422 | 0.5472 | 18.41% |
| Room `E` | 786 | 175.14 | 30.2034 | 38.0016 | 0.5345 | 22.36% |
| Room `F` | 365 | 214.15 | 38.6815 | 48.2536 | 0.1042 | 26.58% |
| Room `G` | 233 | 249.00 | 41.6133 | 50.1707 | 0.2839 | 16.34% |
| Room `H` | 64 | 261.27 | 43.7507 | 50.7506 | 0.4683 | 16.38% |

#### (d) Disaggregated Test Error by Party Type
| Party Type | Test Rows | Mean Actual (€) | MAE (€) | RMSE (€) | R² | MAPE |
|---|---:|---:|---:|---:|---:|---:|
| Couple | 7,324 | 131.60 | 21.8535 | 27.7053 | 0.5782 | 18.33% |
| Family | 1,365 | 190.32 | 31.0952 | 39.1065 | 0.6230 | 19.47% |
| Group_3Plus_Adults | 856 | 186.35 | 31.6773 | 37.7649 | 0.3267 | 16.20% |
| Solo | 1,461 | 109.59 | 19.9370 | 25.7768 | 0.4802 | 27.48% |

---

## 3. Track B — Honest Vietnam VND Deduplicated Hotel-Disjoint `GroupKFold(5)` (`N = 74` & `N = 62`)

### 3.1 Out-of-Fold Unseen-Hotel Performance (`0` Hotel Overlap, `0` EUR->VND Conversion)

| Model Key | Algorithm | B1 (`N=74`, `17` Hotels) OOF MAE (VND) | B1 OOF RMSE (VND) | B1 OOF R² | B1 MedAE (VND) | B1 MAPE | B2 (`N=62` Official Rack, `13` Hotels) OOF MAE (VND) | B2 OOF R² | B2 MAPE |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|
| `dummy_mean` | DummyRegressor (mean) | 1,111,183 | 1,519,724 | **-0.0326** | 897,474 | 65.42% | 1,156,449 | **-0.0562** | 62.56% |
| `dummy_median` | DummyRegressor (median) | 1,076,635 | 1,545,689 | **-0.0681** | 900,000 | 54.87% | 1,168,992 | **-0.1457** | 54.87% |
| `ridge_vnd` | Ridge (direct VND) | 966,846 | 1,243,875 | **0.3083** | 938,146 | 54.78% | 1,106,431 | **0.0659** | 63.64% |
| `ridge_log1p_vnd` | Ridge on log1p(price_vnd) | 952,429 | 1,298,306 | **0.2464** | 798,392 | 49.94% | 1,047,855 | **0.0493** | 50.17% |
| `random_forest` | RandomForestRegressor | 951,800 | 1,348,661 | **0.1868** | 713,268 | 48.51% | 1,060,841 | **0.1867** | 53.83% |
| `hist_gradient_boosting` | HistGradientBoostingRegressor | 916,332 | 1,372,681 | **0.1576** | 648,916 | 46.00% | 1,170,921 | **0.0373** | 57.71% |
| `xgboost` | XGBRegressor (hist) | 983,118 | 1,369,956 | **0.1609** | 747,942 | 54.22% | 1,151,127 | **0.0973** | 59.49% |

- **Comparison vs Historical BC174 `N=6` LOO-Hotel (`4` hotels):**
  - In BC174 (`N=6` public rooms across `4` active hotels), degrees of freedom collapsed under Leave-One-Hotel-Out CV: `RandomForest R² = -0.6321` (`MAE = 946,677 VND`), `Dummy(mean) R² = -0.7782` (`MAE = 1,020,242 VND`).
  - Expanding strictly verified non-demo Vietnam priced rooms `12.3×` to **`N=74` across `17` hotels** (`62` verified official website rack rates + `12` unique `mo_ban` QA room rates) lifts `RandomForest` unseen-hotel `R²` from `-0.6321` to **`0.1868`** (`+0.8189`) and best diagnostic model `hist_gradient_boosting` (`HistGradientBoostingRegressor`) to **`OOF MAE = 916,332 VND, R² = 0.1576`** (and `ridge_log1p_vnd` on `B2 N=62` official rack rates to **`OOF MAE = 1,047,855 VND, R² = 0.0493`**).

### 3.2 Per-Hotel Out-of-Fold Error Breakdown (`17` Distinct Vietnam Hotels)

| Hotel (`Ma_Khach_San`) | Province / City | Price Source | Fold | Rooms | Actual Price Range (VND) | Hotel OOF MAE (VND) | Hotel OOF MAPE | Largest Single-Room Error (Actual vs Pred VND) |
|---|---|---|---:|---:|---:|---:|---:|---|
| KS#357 Khách sạn Silverland Yến | TP. Hồ Chí Minh | `listed_rack_rate` | F4 | 4 | 3,240,000 – 5,190,000 | 2,143,652 | 56.9% | Executive (3,690,000 vs 1,426,958) |
| KS#441 Apricot Hotel | Hà Nội | `listed_rack_rate` | F1 | 1 | 5,208,000 – 5,208,000 | 2,128,583 | 40.9% | Junior Studio (5,208,000 vs 3,079,417) |
| KS#387 The Mira Hotel Bình Dương | Bình Dương | `listed_rack_rate` | F1 | 6 | 1,350,000 – 10,000,000 | 1,475,193 | 29.8% | President Suite Room (10,000,000 vs 3,452,440) |
| KS#503 Nghe Home - Homestay Da Nang | Đà Nẵng | `listed_rack_rate` | F0 | 2 | 650,000 – 850,000 | 1,436,097 | 196.8% | Phòng Studio (650,000 vs 2,186,097) |
| KS#415 Petro Hotel Vũng Tàu | Vũng Tàu | `listed_rack_rate` | F4 | 6 | 1,800,000 – 3,300,000 | 1,373,043 | 46.2% | Phòng Petro Suite (3,300,000 vs 6,603,285) |
| KS#430 Hương Phong Hồ Cốc Beach Resort | Vũng Tàu | `listed_rack_rate` | F3 | 6 | 1,070,000 – 3,355,000 | 1,233,147 | 67.4% | Phòng Front Beach Villa Grand Suite Double (1,830,000 vs 5,849,696) |
| KS#457 Fortuna Hotel Hanoi | Hà Nội | `listed_rack_rate` | F2 | 4 | 1,750,000 – 4,700,000 | 1,011,062 | 36.4% | Executive Premier (3,000,000 vs 1,405,270) |
| KS#483 Khách sạn Ladalat | Đà Lạt | `listed_rack_rate` | F0 | 6 | 1,728,000 – 3,780,000 | 952,845 | 40.1% | Phòng Deluxe (2,808,000 vs 4,935,370) |
| KS#403 Bcons City Hotel Dĩ An | Bình Dương | `listed_rack_rate` | F1 | 6 | 945,000 – 1,645,000 | 898,090 | 74.3% | Superior (945,000 vs 1,951,626) |
| KS#465 Sacom Resort | Đà Lạt | `listed_rack_rate` | F4 | 4 | 1,050,000 – 2,990,000 | 840,895 | 60.7% | Standard Room (1,050,000 vs 2,407,644) |
| KS#4 Danang Beach Resort | Đà Nẵng | `operational_qa_rate` | F3 | 3 | 1,600,000 – 4,200,000 | 728,597 | 23.6% | Two-Bedroom Beach Family Suite (4,200,000 vs 5,295,298) |
| KS#413 Annata Beach Hotel Vũng Tàu | Vũng Tàu | `listed_rack_rate` | F0 | 6 | 800,000 – 1,500,000 | 535,201 | 45.8% | Deluxe Triple (1,350,000 vs 2,269,891) |
| KS#2 Saigon Luxury Palace | TP. Hồ Chí Minh | `operational_qa_rate` | F0 | 2 | 2,200,000 – 3,400,000 | 525,647 | 21.8% | Luxury Suite (2,200,000 vs 2,985,879) |
| KS#1 Saigon Central Hotel | TP. Hồ Chí Minh | `operational_qa_rate` | F2 | 5 | 429,030 – 1,950,000 | 347,421 | 56.3% | Phòng Superior Twin (429,030 vs 1,207,648) |
| KS#467 New Century Dalat Hotel | Đà Lạt | `listed_rack_rate` | F2 | 6 | 1,850,000 – 3,300,000 | 284,243 | 13.3% | Deluxe Double Balcony (2,150,000 vs 1,689,922) |
| KS#473 Sammy Hotel Dalat | Đà Lạt | `listed_rack_rate` | F3 | 5 | 2,500,000 – 6,200,000 | 192,212 | 5.4% | Super Deluxe (3,000,000 vs 2,521,575) |
| KS#3 Hanoi Lake View Hotel | Hà Nội | `operational_qa_rate` | F1 | 2 | 1,250,000 – 2,100,000 | 189,773 | 14.8% | Lake View Room (1,250,000 vs 893,337) |

- **Why Luxury Suites vs Budget Stays Challenge `N=74`:** Unseen hotel brand tiering spans a **`23.3×` range** from `429,030 VND` (`Saigon Central Superior Twin`) and `650,000 VND` (`Nghe Home Homestay Da Nang`) up to `10,000,000 VND` (`The Mira Hotel Bình Dương President Suite Room`, `175 m²`), `6,200,000 VND` (`Sammy Hotel Dalat`), and `5,208,000 VND` (`Apricot Hotel Hanoi`). With `57/74` reference rooms missing official star ratings (`So_Sao`) and only `13–14` training hotels per fold, no model can reliably separate a luxury boutique brand premium in Hoan Kiem / Ben Thanh from a provincial 3–4 star hotel without richer hotel coverage and real transaction history.

### 3.3 Quantitative Sufficiency Verdict — Why Runtime `CHUA_DU_DU_LIEU` Stays Locked

| Readiness Gate | Measured Value | Minimum Scientific Threshold | Deficit | Status |
|---|---:|---:|---:|---|
| **1. Unique Dynamic Non-Demo Priced Rooms** | **`74`** (`62` static rack + `12` QA) | `>= 200` | `-126` (`37.0%`) | **FAIL** |
| **2. Distinct Public Priced Hotels** | **`17`** (`13` ref + `4` active) | `>= 20` | `-3` (`85.0%`) | **FAIL** |
| **3. Temporal Dates with Real Price Variation** | **`0`** (`0` weekend/seasonal deltas) | `>= 12` | `-12` (`0.0%`) | **FAIL** |
| **4. Verified Commercial Paid Transactions** | **`0`** (`0 VND` commercial revenue) | `>= 10` | `-10` (`0.0%`) | **FAIL** |

> **FINAL SCIENTIFIC VERDICT (`0 / 4` Gates Passed):** Keep `BookingOne_AI/models/bookingone_price_model_vnd.joblib` **ABSENT**, keep `vnd_diagnostic_groupkfold_bc178b.joblib` strictly isolated in `models/bc178b/price/` stamped `RESEARCH_ONLY_INSUFFICIENT_FOR_RUNTIME`, and keep live runtime VND price prediction locked at **`CHUA_DU_DU_LIEU`**.
