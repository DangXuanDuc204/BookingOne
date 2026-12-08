# BookingOne BC178B — Data Cards, SHA-256 Lineage & Leak-Free Split Specifications

- **Batch / Waves:** `BC178B` — Waves 3 & 4 (Data Engineering & Feature Engineering)
- **Author Worker:** `bc178b-w3-data-fe` (Worker 03)
- **Generated At:** `2026-12-08T11:53:50.919101+07:00`
- **Deterministic Random Seed:** `178`
- **Protected Baseline Verification:** `20/20` core protected files + `1/1` companion metrics JSON + `235/235` pre-existing `BookingOne_AI` files == **`100% UNTOUCHED`**
- **MariaDB Read-Only Attestation:** `bookingone_ai_ro@localhost` (`tx_read_only = 1`, `0` DB writes, `0` PII/PIN columns queried)
- **Peak Process RSS:** `215.88 MB` (`<= 900.00 MB` guardrail)

---

## 1. Summary Table of Processed & Quarantined Datasets

| Dataset Card | Group ID | Staged Raw File (`SHA-256`) | Processed / Clean File (`SHA-256`) | Rows × Cols | Split Strategy & Exact Sizes | License & Usage Guardrail |
|---|---|---|---|---|---|---|
| **1. TripAdvisor EN Hotel Reviews** | `DS-02` | `data/raw/bc178b/tripadvisor_reviews_raw.csv` (`cd07e515f7c5dd9e...`) | `data/processed/bc178b/tripadvisor_reviews_clean.csv` (`07e362672e8052de...`) | `20,491 × 22` | Stratified `70/15/15` (`seed=178`) after dedup: `train=14,343`, `val=3,074`, `test=3,074` | `ACADEMIC_RESEARCH_ONLY__NON_COMMERCIAL` (Wave 8 Sentiment, 5-Star Rating & EN Topic Modeling) |
| **2A. HAMOS Multilingual Hotel Reviews** | `DS-09` | `data/raw/bc178b/hamos_reviews.jsonl` (`b15ee3b932bca320...`) | `data/processed/bc178b/hamos_reviews_clean.csv` (`6515428a6e546d81...`) | `8,796 × 29` | Official **hotel-disjoint** split: `train=6,156`, `dev=1,320`, `test=1,320` (`1,093` VI) | `CC BY 4.0` — Offline Vietnamese/Multilingual NLP & Aspect Modeling ONLY (`0` imports to `DANHGIA`) |
| **2B. HAMOS Vietnamese Room/Facility Captions** | `DS-10` | `data/raw/bc178b/hamos_images.jsonl` (`0cad5bf98200e81e...`) | `data/processed/bc178b/hamos_vi_captions_clean.csv` (`a41b8ddfbcebd642...`) | `6,358 × 13` | Inherited **hotel-disjoint** split: `train=4,395`, `dev=997`, `test=966` | `CC BY 4.0` Caption Text Metadata ONLY (`0` `bstatic.com` URLs retained or fetched) |
| **3A. BookingOne Public Hotels (296)** | `DS-21` | Live MariaDB `ql_datphongkhachsan` (`bookingone_ai_ro`) | `data/processed/bc178b/bookingone_public_hotels_296.csv` (`9082fd3f8b3caa52...`) | `296 × 22` | Full public catalog (`4` active + `292` reference; `251` roomed, `45` directory) | Offline Content-Based / Geo / Landmark benchmark (`S01..S23` dev, `H01..H14` locked holdout) |
| **3B. BookingOne Public Rooms CB Features (1,050)** | `DS-21` | Live MariaDB `ql_datphongkhachsan` (`bookingone_ai_ro`) | `data/processed/bc178b/bookingone_public_rooms_cb_features.csv` (`59c2e105e192c854...`) | `1,050 × 81` | `1,050` public rooms (`12` `mo_ban` + `1,038` `tham_khao` across `239` candidate-roomed hotels) | Wave 6 Vietnamese+English TF-IDF / LSA / Content-KNN vs 38-D Multi-Hot Cosine |
| **3C. BookingOne Deduplicated VND Diagnostic (74)** | `DS-22` | Live MariaDB `LOAI_PHONG` + `GIA_PHONG` (`bookingone_ai_ro`) | `data/processed/bc178b/bookingone_vnd_dedup_74_rooms.csv` (`f6bfd116309ac65f...`) | `74 × 86` | Hotel-disjoint `GroupKFold(5)` across `17` hotels (`62` rack across `13` + `12` QA across `4`) | Diagnostic proof why production VN VND ML MUST stay locked at `CHUA_DU_DU_LIEU` (`0` clones, `0` `[Demo]`) |
| **4. Portugal Bookings Leak-Free Price & Context** | `DS-06` | `data/hotel_bookings.csv` in-place (`7c2ae42a7353905e...`) | `data/processed/bc178b/portugal_bookings_clean_bc178b.csv` (`4968bcb058867242...`) | `73,388 × 38` (`59,904` dedup) | Strict **0-date-overlap chronological** split: `train=51,372`, `val=11,010`, `test=11,006` | `PORTUGAL_EUR_OFFLINE_RESEARCH_ONLY` (`usable_for_vnd = False`; Wave 5 ADR & Wave 7 Context/Service) |
| **5A. Quarantined ViHoReC Hotel Directory** | `DS-08` | `data_import_batch81_1/datasets/vihorec_hotels.csv` | `data/quarantine/bc178b/vihorec_hotels_cc_by_nc_4_0.csv` (`75431a485a2ad2f8...`) | `560 × 3` | Directory gazetteer (`interactions.csv` absent locally) | **QUARANTINED:** `CC BY-NC 4.0` (`ACADEMIC_RESEARCH_ONLY__NON_COMMERCIAL`) |
| **5B. Quarantined UCI Online Retail CF Benchmark** | `DS-01` | `DưLieuDauvao/data.csv` read-only (`d07aec9960083af2...`) | `data/quarantine/bc178b/uci_online_retail_cf_benchmark_clean.csv` (`f083d1c60bdaebe7...`) | `266,203 × 10` | Per-user temporal holdout (`4,080` users `>=5` items): `train=186,273`, `val=39,965`, `test=39,965` | **QUARANTINED:** `DOMAIN=UK_GIFTWARE_RETAIL__OUT_OF_DOMAIN_CF_BENCHMARK_ONLY` |

---

## 2. Anti-Leakage, PII Scrubbing & Feature Correlation Audit

### 2.1 Section XII Anti-Leakage Proofs
1. **Zero Pre-Split Fitting:** **0** TF-IDF vectorizers, scalers, target encoders, or imputers were fit prior to `train / val / test` splitting. All Waves 5–8 models MUST `.fit()` strictly on `split == 'train'` (or inner CV training folds).
2. **TripAdvisor (`DS-02`):** Exact text deduplication (`20,492 -> 20,491`, dropping duplicate raw row `2420 == 0`) ran **before** stratified splitting (`cross_split_exact_text_overlap = 0`). PII scrubbed: `26` `[URL]`, `2` `[PHONE]`, `0` `[EMAIL]` (`28` total across `28` reviews).
3. **HAMOS (`DS-09` & `DS-10`):** Preserved official hotel-disjoint `train / dev / test` split across `3,399` hotels (`hotel_disjoint_cross_split_overlap = 0` on both `8,796` reviews and `6,358` Vietnamese captions). `0` `bstatic.com` URLs retained.
4. **BookingOne Catalog & 74-Room VND (`DS-21` & `DS-22`):** Eliminated all `4,404` flat daily `GIA_PHONG` calendar clones and all `130` hidden synthetic `[Demo]` rooms, yielding exactly `74` unique priced public rooms (`62` official website rack rates across `13` reference hotels + `12` unique QA operational rates across `4` active hotels = `17` hotels) with precomputed `GroupKFold(5)` hotel-disjoint folds (`overlap = 0`).
5. **Portugal Hotel Bookings (`DS-06`):**
   - Filtered `is_canceled == 0`, `adr > 0`, `party_size >= 1`, `total_nights >= 1` (`119,390 -> 73,388` realized stays; `59,904` unique pre-booking rows).
   - Strict **0-date-overlap chronological** windows:
     - `train`: `2015-07-01` .. `2017-02-02` (`51,372` all / `41,298` dedup)
     - `val`: `2017-02-03` .. `2017-05-18` (`11,010` all / `9,120` dedup)
     - `test`: `2017-05-19` .. `2017-08-31` (`11,006` all / `9,486` dedup)
   - Excluded all 6 post-booking leakage features (`is_canceled`, `reservation_status`, `reservation_status_date`, `assigned_room_type`, `days_in_waiting_list`, `booking_changes`). Train-only leakage audit showed `assigned_room_type != reserved_room_type` occurred on `21.07%` of train stays (`r = -0.1143` with `adr`).
   - Extreme raw error `adr == 5400.0` (raw row `48515`, `2016-03-25` City Hotel) had `is_canceled == 1` and was naturally excluded without peeking at `val` or `test`.
6. **UCI Online Retail (`DS-01` Quarantine):** Per-user chronological sorting and temporal holdout (`pair_overlap_across_splits = 0`, `per_user_temporal_inversions = 0`).

### 2.2 Train-Only Feature Correlations (Zero Val/Test Peeking)
- **TripAdvisor (`train` N=14,343, correlation with `rating`):** `{"char_len": -0.08102, "word_count": -0.09245, "excl_count": 0.0, "upper_ratio": -0.02719, "aspect_room_bed": -0.15752, "aspect_cleanliness": -0.12465, "aspect_location": 0.09215, "aspect_service_staff": 0.01635, "aspect_breakfast_food": -0.00838, "aspect_pool_spa": -0.03024, "aspect_wifi_business": -0.13275, "aspect_family_kids": -0.00307, "aspect_price_value": -0.09257, "aspect_noise_sleep": -0.07036}`
- **Portugal Bookings (`train` N=51,372, correlation with `adr`):** `{"lead_time": -0.02747, "arrival_month": 0.10964, "arrival_week": 0.11238, "stays_in_weekend_nights": 0.01403, "stays_in_week_nights": 0.0231, "total_nights": 0.02273, "adults": 0.30295, "children": 0.31698, "babies": 0.04387, "party_size": 0.42303, "is_family": 0.29518, "is_repeated_guest": -0.12213, "previous_cancellations": -0.03238, "target_parking_needed": 0.095, "target_special_requests": 0.1946, "target_meal_upgrade": 0.15221}`
