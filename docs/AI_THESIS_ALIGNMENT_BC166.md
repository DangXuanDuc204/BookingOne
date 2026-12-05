# BookingOne AI — Tài Liệu Đối Chiếu Đề Cương Khóa Luận & Liêm Chính Khoa Học (BC166)

> **Phiên bản:** BC166 (Section VII — AI Scientific Integrity & Thesis Alignment)  
> **Ngày cập nhật:** 2026-12-05 (`Asia/Ho_Chi_Minh`, UTC+7)  
> **Phạm vi:** Mô-đun AI / Hệ tư vấn (`BookingOne_AI`), tích hợp API Flask `:5000` với nền tảng BookingOne PHP/MySQL (`ql_datphongkhachsan`).  
> **Nguyên tắc liêm chính:** Mọi số liệu dưới đây được trích xuất trực tiếp từ mã nguồn thực tế, tệp chuẩn hóa không huấn luyện lại (`0 retraining`), và truy vấn chỉ-đọc (`SET SESSION TRANSACTION READ ONLY`) trên cơ sở dữ liệu chính thức. Không chứa bí mật cấu hình hay thông tin định danh cá nhân (PII).

---

## 1. Đối Chiếu Đề Cương Khóa Luận & Đặc Tả Chức Năng

### 1.1. Nguồn tài liệu đối chiếu trên đĩa
1. **Đề cương Báo cáo Tốt nghiệp chính thức (`4_DangXuanDuc.docx`)** — Đề tài: *"Xây dựng website BookingOne đặt phòng khách sạn trực tuyến tích hợp hệ tư vấn gợi ý chọn phòng và đặt dịch vụ"*.
   - Xác định 04 nhóm người dùng: Khách hàng, Chủ khách sạn/Đối tác, Nhân viên vận hành, Quản trị viên.
   - Xác định trọng tâm kỹ thuật: Hệ tư vấn gợi ý phòng & dịch vụ tích hợp trực tiếp (Học máy + tính toán khoảng cách địa lý), dùng bộ dữ liệu công khai *Hotel Booking Demand (Kaggle)*, thư viện Python (`Pandas`, `NumPy`, `Scikit-learn`, `XGBoost`), và dịch vụ `Flask API` kết nối với website PHP/MySQL.
2. **Tài liệu đặc tả chức năng tham khảo (`01_Chuc_Nang_He_Thong.docx`, Phiên bản 17)** — Hệ thống nền tảng tham khảo (`QLDatPhongKhachSan`, kiến trúc cũ `ASP.NET MVC 5 + Entity Framework 5 + SQL Server`, 27+ bảng, 3 phân khu Public / Admin / HotelAdmin).
   - Tài liệu này mô tả luồng nghiệp vụ cốt lõi đặt phòng, tồn kho `PHONG_TON`, giá theo ngày `GIA_PHONG`, thanh toán VNPay, đánh giá `DANHGIA`, đối soát hoa hồng `DOI_SOAT_HOA_HONG`, nhưng **chưa có mô-đun AI / Hệ tư vấn gợi ý phòng và dịch vụ** (chỉ có gợi ý địa điểm AJAX).
   - BookingOne đã chuyển đổi sang nền tảng **PHP + MariaDB/MySQL + Python Flask AI API** theo đúng Đề cương, mở rộng đầy đủ 04 vai trò và tích hợp hoàn chỉnh lớp AI/Hệ tư vấn.

### 1.2. Bảng ánh xạ phạm vi Đề cương sang Mô-đun thực tế

| Hạng mục trong Đề cương (`4_DangXuanDuc.docx`) | Mô-đun / Tệp thực tế trong BookingOne | Trạng thái | Ghi chú trung thực về phạm vi triển khai |
| :--- | :--- | :--- | :--- |
| **Gợi ý phòng theo nội dung (Content-Based / Cosine Similarity)** | `BookingOne_AI/src/goi_y_theo_noi_dung.py` (`ContentBasedRoomRecommender`) | **Đã triển khai** | Vector đặc trưng có trọng số (giá, sức chứa, diện tích, hạng sao, điểm đánh giá, multi-hot tiện nghi) + `cosine_similarity`; lọc cứng sức chứa, tồn kho `PHONG_TON`, lịch giá `GIA_PHONG`, và chặn luân chuyển `#96`. |
| **Hệ tư vấn kết hợp (Hybrid Recommendation)** | `BookingOne_AI/src/goi_y_ket_hop.py` (`HybridRoomRecommender`) | **Đã triển khai** | Kết hợp tuyến tính 4 thành phần: `0.40 Content + 0.25 Price + 0.20 Distance + 0.15 Amenity`, tự động tái phân bổ trọng số khi thiếu tọa độ điểm đến hoặc ngân sách. |
| **Đo khoảng cách địa lý từ điểm đến tới khách sạn** | `BookingOne_AI/src/tinh_khoang_cach.py` (`HaversineDistanceCalculator`) | **Đã triển khai (Haversine)** | Dùng công thức cầu lớn Haversine (`R = 6371.0 km`) với tọa độ `Vi_Do`/`Kinh_Do` trong MySQL và bản đồ tương tác; **không** phụ thuộc Google Distance Matrix API có phí trong môi trường localhost. |
| **Gợi ý dịch vụ đi kèm (ăn sáng, đậu xe, trả phòng muộn...)** | `BookingOne_AI/src/goi_y_dich_vu.py` (`ServiceRecommender`) | **Đã triển khai** | Chấm điểm theo ngữ cảnh chuyến đi (số khách, trẻ em, số đêm, mục đích, ngân sách) trên 46 dịch vụ sạch (37 active); đồng bộ 100% quy tắc luân chuyển hai chiều Trả phòng muộn `#96` với PHP. |
| **Tiền xử lý Kaggle *Hotel Booking Demand* & ML dự đoán giá (RF, XGBoost)** | `BookingOne_AI/src/xu_ly_du_lieu.py`, `benchmark_ml_bc162.py`, `models/v162/adr_xgboost_bc162.joblib` | **Đã triển khai (Benchmark học thuật EUR)** | So sánh 4 mô hình (`DummyRegressor`, `RandomForest`, `HistGradientBoosting`, `XGBoost`) trên `117,181` dòng sạch (`EUR`, Bồ Đào Nha 2015–2017). **Tuyệt đối không dùng để báo giá Checkout VNĐ.** |
| **Cổng sẵn sàng dữ liệu giá VNĐ (`VND Readiness Gate`)** | `BookingOne_AI/src/xay_dung_du_lieu_gia_vnd.py`, `data/bookingone_vnd_price_quality_report.json`, `GET /api/price-model-status` | **Đã triển khai (`CHUA_DU_DU_LIEU`)** | Chống thổi phồng lịch phẳng (`anti_inflation_guard_active = true`). Giá bán thực tế tại Checkout luôn đọc trực tiếp từ `GIA_PHONG` (`checkout_price_source = 'mysql_gia_phong'`). |
| **API kết nối mô hình AI với Website BookingOne** | `BookingOne_AI/src/api_goi_y.py` (Flask `:5000`) | **Đã triển khai (5 endpoints)** | `/api/health`, `/api/recommendations`, `/api/service-recommendations`, `/api/room-availability`, `/api/price-model-status`. Kết nối MySQL qua tài khoản chỉ-đọc ít đặc quyền (`bookingone_ai_ro`). |

---

## 2. Kiến Trúc Tích Hợp & Luồng Dữ Liệu AI

### 2.1. Sơ đồ luồng dữ liệu (Mermaid)

```mermaid
flowchart LR
    U["Trình duyệt Khách hàng (Tìm phòng / Bản đồ / Checkout)"] -->|"HTTP/AJAX"| PHP["BookingOne Web App (Apache + PHP, DB user: bookingone_app)"]
    PHP -->|"POST /api/recommendations\nPOST /api/service-recommendations\nPOST /api/room-availability"| FLASK["BookingOne AI API (Flask :5000, DB user: bookingone_ai_ro READ-ONLY)"]
    FLASK -->|"1. Hard Filters + Content Cosine"| CB["ContentBasedRoomRecommender"]
    FLASK -->|"2. Haversine Distance (R=6371 km)"| HAV["HaversineDistanceCalculator"]
    CB --> HYB["HybridRoomRecommender (0.40/0.25/0.20/0.15)"]
    HAV --> HYB
    FLASK -->|"3. Context Scoring + Bidir #96"| SVC["ServiceRecommender"]
    FLASK -->|"SELECT ONLY (GIA_PHONG, PHONG_TON, LOAI_PHONG, DICHVU, DANHGIA)"| DB[("MariaDB: ql_datphongkhachsan")]
    PHP -->|"Đặt phòng & Giá Checkout (mysql_gia_phong)"| DB
    KAG[("Kaggle hotel_bookings.csv\n119,390 dòng EUR 2015-2017")] -.->|"Offline Academic Benchmark ONLY\n(usable_for_vnd_checkout = false)"| ML["XGBoost / HGB / RF\n(adr_xgboost_bc162.joblib)"]
    ML -.->|"GET /api/price-model-status\n(CHUA_DU_DU_LIEU cho VND)"| FLASK
```

### 2.2. Sơ đồ kiến trúc ASCII (dùng trực tiếp cho tài liệu văn bản / phụ lục)

```text
+---------------------------+        HTTP/JSON         +--------------------------------------+
|  BookingOne Web (PHP)     | -----------------------> |  Flask AI Service (127.0.0.1:5000)   |
|  - Search / AI Advisor    |  /api/recommendations    |  - HybridRoomRecommender             |
|  - Checkout (GIA_PHONG)   |  /api/service-rec...     |  - ContentBasedRoomRecommender       |
|  - DB: bookingone_app     |  /api/room-availability  |  - HaversineDistanceCalculator       |
+-------------+-------------+  /api/price-model-status |  - ServiceRecommender (Bidir #96)    |
              |                                        |  - DB: bookingone_ai_ro (SELECT ONLY)|
              | Read/Write (Transactions)              +------------------+-------------------+
              v                                                           |
+------------------------------------------------------+                  | READ-ONLY SELECT
|            MariaDB: ql_datphongkhachsan              | <----------------+
|  KHACHSAN | LOAI_PHONG | GIA_PHONG | PHONG_TON       |
|  DICHVU (46) | DANHGIA | DATPHONG | DATPHONG_DICHVU  |
+------------------------------------------------------+
                                     ^
  [RANH GIỚI KHOA HỌC TÁCH BIỆT]     |  (KHÔNG ghi đè giá Checkout VNĐ)
  Kaggle hotel_bookings.csv (EUR) ---+--> Offline ML Benchmark (XGBoost/HGB/RF)
                                          usable_for_vnd_checkout = false
```

---

## 3. Công Thức Toán Học Chính Xác Của Các Mô-đun AI

### 3.1. Lọc dựa trên nội dung (`ContentBasedRoomRecommender`)
Trước khi xếp hạng, ứng viên phải vượt qua bộ lọc cứng (*hard constraints*): khách sạn công khai (`An_Danh_Muc_Chinh = 0`, `Trang_Thai = 'active'`), sức chứa người lớn/trẻ em, tiện nghi bắt buộc, đủ lịch giá `GIA_PHONG` và đủ tồn phòng hiệu dụng `PHONG_TON` sau khi trừ phòng giữ trả phòng muộn `#96` (chế độ `bookable`).

Mỗi ứng viên và nhu cầu người dùng được biểu diễn thành vector $\mathbf{u}, \mathbf{r} \in \mathbb{R}^{5 + M}$ (với $M = 32$ tiện nghi hoạt động) có trọng số mặc định $w_{\text{price}} = 1.6,\; w_{\text{amen}} = 1.8,\; w_{\text{cap}} = 1.0,\; w_{\text{qual}} = 0.9,\; w_{\text{area}} = 0.5$:

$$\mathbf{u} = \Big[\, 1.0 \cdot w_{\text{price}},\; 1.0 \cdot w_{\text{cap}},\; a_{\text{target}} \cdot w_{\text{area}},\; 0.9 \cdot w_{\text{qual}},\; 0.9 \cdot w_{\text{qual}},\; \underbrace{s_a \cdot \mathbb{I}(i \in A_{\text{pref}})}_{i = 1..M} \,\Big]$$

$$\mathbf{r} = \Big[\, f_{\text{price}} \cdot w_{\text{price}},\; f_{\text{cap}} \cdot w_{\text{cap}},\; a_{\text{norm}} \cdot w_{\text{area}},\; \text{star}_{\text{norm}} \cdot w_{\text{qual}},\; \text{rating}_{\text{norm}} \cdot w_{\text{qual}},\; \underbrace{s_a \cdot \mathbb{I}(i \in A_{\text{room}})}_{i = 1..M} \,\Big]$$

Trong đó:
- $s_a = \frac{w_{\text{amen}}}{\sqrt{|A_{\text{pref}}|}}$ nếu khách chọn tiện nghi mong muốn, ngược lại $s_a = 0$ để tránh làm loãng vector khi khởi đầu lạnh (*cold-start*).
- $f_{\text{price}}$: khi có ngân sách $B$, nếu $p \le B$ thì $f_{\text{price}} = 0.85 + 0.15 \cdot \min(1, p/B)$; nếu $p > B$ thì $f_{\text{price}} = \max(0,\, 1 - 1.25 \cdot \frac{p - B}{B})$.
- $f_{\text{cap}} = \frac{1}{1 + 0.2 \cdot (\Delta_{\text{adult}} + 0.5 \cdot \Delta_{\text{child}})}$ ưu tiên phòng vừa vặn sức chứa.
- $\text{rating}_{\text{norm}}$ dùng hàm `_normalize_rating_honest`: chỉ tính đánh giá hợp lệ sau lưu trú (`DANHGIA.Trang_Thai = 'approved'`); nếu khách sạn chưa có đánh giá hợp lệ thì gán giá trị **trung tính `0.75`** (tương đương `3.75/5`), bỏ qua bộ đệm cũ trên bảng `KHACHSAN`.
- Độ tương đồng nội dung:
$$\text{ContentScore}(\mathbf{u}, \mathbf{r}) = \frac{\mathbf{u} \cdot \mathbf{r}}{\|\mathbf{u}\|_2 \, \|\mathbf{r}\|_2} \in [0, 1]$$

### 3.2. Khoảng cách địa lý Haversine (`HaversineDistanceCalculator`)
Với bán kính Trái Đất $R = 6371.0\text{ km}$ và tọa độ $(\varphi_1, \lambda_1), (\varphi_2, \lambda_2)$ đổi sang radian:

$$a = \sin^2\!\left(\frac{\Delta \varphi}{2}\right) + \cos(\varphi_1)\cos(\varphi_2)\sin^2\!\left(\frac{\Delta \lambda}{2}\right), \qquad d_{\text{km}} = 2R \cdot \arcsin\!\left(\sqrt{\min(1, a)}\right)$$

Điểm gần vị trí mục tiêu (tham số tỷ lệ $s_d = 5.0\text{ km}$):
$$\text{DistanceScore}(d_{\text{km}}) = \frac{1}{1 + d_{\text{km}} / 5.0} \in (0, 1]$$

### 3.3. Xếp hạng kết hợp (`HybridRoomRecommender`)
Trọng số mặc định: $w_c = 0.40,\; w_p = 0.25,\; w_d = 0.20,\; w_a = 0.15$ ($\sum w = 1.0$).

$$\text{HybridScore} = w_c \cdot \text{ContentScore} + w_p \cdot \text{PriceScore} + w_d \cdot \text{DistanceScore} + w_a \cdot \text{AmenityScore}$$

- $\text{PriceScore}(p, B) = 1.0$ nếu $p \le B$, ngược lại $\max\!\left(0,\, 1 - 1.5 \cdot \frac{p - B}{B}\right)$ (khi không nhập ngân sách, chuẩn hóa min-max trên tập ứng viên).
- $\text{AmenityScore} = \frac{|A_{\text{room}} \cap A_{\text{target}}|}{|A_{\text{target}}|}$ khi có tiện nghi mục tiêu, ngược lại chuẩn hóa theo tổng số tiện nghi hoạt động.
- Khi thiếu tọa độ điểm đến hợp lệ, trọng số $w_d = 0.20$ được tái phân bổ theo tỷ lệ sang ba tiêu chí còn lại: $w'_c = 0.5000,\; w'_p = 0.3125,\; w'_a = 0.1875$. Khi ở chế độ `reference` (không có giá), trọng số giá được tái phân bổ tương ứng.

### 3.4. Gợi ý dịch vụ đi kèm & Quy tắc luân chuyển hai chiều `#96` (`ServiceRecommender`)
Mỗi dịch vụ đang hoạt động (trong 46 dịch vụ sạch, 37 `active`) được chấm điểm:
- Khi có giá dịch vụ:
$$\text{ServiceScore} = 0.40 \cdot S_{\text{need}} + 0.30 \cdot S_{\text{price}} + 0.15 \cdot S_{\text{avail}} + 0.15 \cdot S_{\text{context}}$$
- Khi dịch vụ miễn phí / không có giá:
$$\text{ServiceScore} = 0.55 \cdot S_{\text{need}} + 0.15 \cdot S_{\text{avail}} + 0.30 \cdot S_{\text{context}}$$

**Bất biến đồng bộ hai chiều Trả phòng muộn 15:00 (`#96`) giữa PHP và Flask:**
- Tồn thô: $\text{raw\_avail}(R, D) = 0$ nếu `Dung_Ban = 1`, ngược lại $\max\big(0, \min(\text{So\_Phong\_Con\_Trong},\; \text{Tong\_So\_Phong} - \text{So\_Phong\_Da\_Dat} - \text{So\_Phong\_Bao\_Tri})\big)$.
- **Chiều 1 (kiểm tra dịch vụ `#96` ngày trả phòng $D$):** $\text{remaining\_turnover\_slots}(R, D) = \max(0,\; \text{raw\_avail}(R, D) - L(R, D, \text{exclude\_booking\_id}))$.
- **Chiều 2 (kiểm tra tồn phòng cho đơn nhận phòng mới $[d_{\text{in}}, d_{\text{out}})$):** Với mọi đêm $d \in [d_{\text{in}}, d_{\text{out}})$, $\text{effective\_avail}(R, d) = \max(0,\; \text{raw\_avail}(R, d) - L(R, d, \text{exclude\_booking\_id}))$. Nếu $\text{raw\_avail} \ge n_{\text{rooms}} > \text{effective\_avail}$, hệ thống chặn đặt phòng với mã lý do `late_checkout_turnover_reserved`.
- **Bảo mật tham số `exclude_booking_id` (BC166 Fail-Closed Guard):** Trên cả 3 endpoint `POST` (`/api/room-availability`, `/api/recommendations`, `/api/service-recommendations`), mọi yêu cầu truyền `exclude_booking_id > 0` đều bị từ chối mặc định (HTTP `403`, `unauthorized_exclude_booking_id`) trừ khi có header nội bộ `X-BookingOne-Internal-Token` khớp bằng so sánh hằng-thời-gian (`hmac.compare_digest`); PHP Checkout luôn đặt `exclude_booking_id = 0` cho luồng công khai.

---

## 4. Kiểm Chứng Thực Nghiệm ML Học Thuật (EUR ADR — Kaggle)

### 4.1. Tính toàn vẹn hiện vật (SHA-256, `0 retraining`)

| Hiện vật | Đường dẫn tương đối / nguồn | Dung lượng (bytes) | SHA-256 (đã kiểm chứng) |
| :--- | :--- | ---: | :--- |
| Bộ dữ liệu gốc Kaggle | `BookingOne_AI/data/hotel_bookings.csv` | 16,855,599 | `7c2ae42a7353905ea136e5c2287f17c92c5435826598bfbb8491c6f0c7b1fc06` |
| Kết quả benchmark JSON | `BookingOne_AI/outputs/bc162_ml_benchmark.json` | 11,353 | `2c782ad79c27988859fc35e22567e122ebb9553bc35a15239a5204fe137612d1` |
| Kết quả benchmark CSV | `BookingOne_AI/outputs/bc162_ml_benchmark.csv` | 657 | `592c2c7a407c4e8aeed114db9a2d4096571fced076d291a52b9be3622bc81d5a` |
| Mô hình XGBoost lưu đĩa | `BookingOne_AI/models/v162/adr_xgboost_bc162.joblib` | 794,016 | `a44ab1ff3daf2e996450e35086c56b610bbfd48455506fb3d8eddffff836f1d6` |
| Bảng đối chiếu BC164 | `scratch/bc164/agent06/ml_verified_table_bc164.json` | 16,033 | `b545a4d8d50027f7e5c7bf33b9503d7eaafd333e2be08b54d672d17167073e5a` |

### 4.2. Giao thức thực nghiệm & Kiểm toán chống rò rỉ dữ liệu (`0 Data Leakage`)
- **Bộ dữ liệu:** Kaggle *Hotel Booking Demand* (Bồ Đào Nha, 2015–2017), `119,390` dòng gốc (`32` cột) $\rightarrow$ `117,181` dòng sạch (`2,209` dòng lỗi/ngoại lai bị loại). Biến mục tiêu: `adr` (đơn vị **EUR**).
- **Chia tập theo thời gian (`chronological_70_15_15`, `random_state = 827`):**
  - **Train:** `82,026` dòng (`2015-07-01` .. `2017-02-12`)
  - **Validation:** `17,577` dòng (`2017-02-12` .. `2017-05-22`)
  - **Test Holdout:** `17,578` dòng (`2017-05-22` .. `2017-08-31`)
- **17 đặc trưng sẵn có tại thời điểm đặt phòng (*booking-time features*):**
  - *11 biến số:* `lead_time`, `arrival_date_year`, `arrival_date_day_of_month`, `stays_in_weekend_nights`, `stays_in_week_nights`, `adults`, `children`, `babies`, `is_repeated_guest`, `required_car_parking_spaces`, `total_of_special_requests`.
  - *6 biến phân loại:* `hotel`, `arrival_date_month`, `meal`, `market_segment`, `distribution_channel`, `customer_type`.
- **Kiểm toán rò rỉ (`leakage_feature_overlap_count = 0`):** Loại bỏ tuyệt đối 6 cột hậu nghiệm (*post-outcome*): `reservation_status`, `reservation_status_date`, `is_canceled`, `assigned_room_type`, `booking_changes`, `days_in_waiting_list`. `ColumnTransformer` (median + most_frequent/OneHotEncoder) chỉ `fit` trên tập Train.
- **Lưu ý trung thực:** Tập gốc chứa `40,165` dòng trùng hoàn toàn do không có cột `booking_id` (được giữ nguyên theo chuẩn Kaggle và công bố rõ); hai ranh giới ngày `2017-02-12` và `2017-05-22` có thể xuất hiện ở hai phía biên do cắt theo tỷ lệ dòng.

### 4.3. Bảng kết quả so sánh 4 mô hình (khớp 100% JSON ↔ CSV ↔ `adr_xgboost_bc162.joblib`)

| Mô hình | Train (s) | Val MAE (EUR) | Val R² | Test MAE (EUR) | Test MAE 95% CI | Test RMSE (EUR) | Test R² | Test MAPE (%) | Infer (ms/dòng) | Train–Test R² Gap |
| :--- | ---: | ---: | ---: | ---: | :---: | ---: | ---: | ---: | ---: | ---: |
| **DummyRegressor (Mean)** | **0.4890** | 30.4775 | -0.0220 | 51.4849 | [50.7682, 52.1002] | 69.6898 | -0.7834 | 34.03 | **0.009536** | 0.7834 |
| **RandomForest (80 trees, d=20)** | 9.4250 | 20.1468 | 0.5099 | 26.9498 | [26.6212, 27.2835] | 34.9871 | 0.5505 | 22.34 | 0.039329 | 0.3818 |
| **HistGradientBoosting (180, lr=0.07)** | 6.5635 | **19.2659** | **0.5523** | 26.4039 | [26.0819, 26.6928] | 34.1783 | 0.5710 | 21.02 | 0.019638 | 0.2589 |
| **XGBRegressor (hist, 180, d=6)** | 1.6981 | 19.2702 | 0.5488 | **26.0158** | [25.6945, 26.2944] | **33.7573** | **0.5815** | **20.45** | 0.010328 | **0.2520** |

**Nhận xét khoa học trung thực:**
1. **XGBoost dẫn đầu tập Test Holdout** (`MAE 26.0158 EUR`, `RMSE 33.7573 EUR`, `R² 0.5815`, giảm `49.47%` MAE so với `DummyRegressor`) và nhanh nhất trong **3 mô hình ML thực sự** (`1.6981 s` train, `0.010328 ms/dòng` suy luận).
2. **Không tuyên bố quá đà:** `DummyRegressor` vẫn nhanh nhất tổng thể (`0.4890 s` / `0.009536 ms/dòng`). Trên tập Validation, `HistGradientBoosting` dẫn trước `XGBoost` rất nhẹ (`19.2659` vs `19.2702 EUR`, chênh `0.0043 EUR`).
3. **Dịch chuyển phân phối mùa vụ:** Cả 4 mô hình đều có mức tăng sai số từ Validation (mùa xuân 2017) sang Test (mùa cao điểm hè tháng 5–8/2017; riêng `DummyRegressor` có `Test R² = -0.7834`).
4. **Ranh giới ứng dụng:** `usable_for_vnd_checkout = false`. Toàn bộ 4 mô hình chỉ phục vụ nghiên cứu học thuật trên dữ liệu Bồ Đào Nha (EUR), **tuyệt đối không** chuyển đổi tỷ giá hay ghi đè giá bán VNĐ của BookingOne.

---

## 5. Cổng Sẵn Sàng ML VNĐ (`CHUA_DU_DU_LIEU`) & Đối Soát Toán Học `2,190` vs `2,196` vs `2,202`

### 5.1. Chứng minh số học trực tiếp từ MySQL (`GIA_PHONG`, truy vấn READ-ONLY ngày `2026-12-05`)

Một điểm dễ gây nhầm lẫn trong báo cáo nếu không tách rõ ngữ cảnh là sự xuất hiện đồng thời của ba con số `2,190`, `2,196` và `2,202` liên quan đến bảng `GIA_PHONG`. Kết quả truy vấn trực tiếp trên `ql_datphongkhachsan` chứng minh chính xác:

| Đại lượng | Giá trị | Công thức / Nguồn gốc chính xác | Ngữ cảnh sử dụng |
| :--- | ---: | :--- | :--- |
| Tổng dòng toàn bảng `GIA_PHONG` | **2,332** | `2,202` (công khai) + `130` (Demo ẩn `An_Danh_Muc_Chinh = 1`) | Thống kê toàn CSDL |
| Tổng dòng `GIA_PHONG` công khai (`KS #1..#4`) | **2,202** | `367` mốc ngày (`2026-05-01` .. `2027-12-04`) × `6` loại phòng (`LP #1..#6`) | Tổng kho lịch giá công khai |
| Dòng lịch cuốn tương lai (`Ngay_Ap_Dung >= CURDATE()`) | **2,190** | `365` ngày tương lai (`2026-12-05` .. `2027-12-04`) × `6` loại phòng | Phạm vi vận hành Rolling Calendar 365 ngày |
| Dòng lịch sử cũ (`Ngay_Ap_Dung < CURDATE()`) | **12** | `2` mốc ngày cũ (`2026-05-01`: 6 dòng; `2026-11-28`: 6 dòng) | `2,190 + 12 = 2,202` |
| Số điểm giá độc lập thực sự (Distinct Base Prices) | **6** | Mỗi loại phòng `LP #1..#6` chỉ có đúng `1` mức `Gia_Moi_Dem` cố định (`952,381` / `1,200,000` / `2,500,000` / `1,400,000` / `1,800,000` / `3,200,000` VNĐ) | Mẫu độc lập đầu vào cổng sẵn sàng ML |
| **Dòng lặp lịch phẳng bị loại bởi Anti-Inflation Guard** | **2,196** | `2,202 - 6 = 2,196` dòng lặp giá y hệt nhau qua 367 ngày (`flat_schedule_inflation_ratio = 367.0`) | Cổng chống thổi phồng dữ liệu ML VNĐ |

> **Kết luận đối soát:** `2,190` là số dòng **lịch cuốn tương lai 365 ngày** (`365 × 6`), còn `2,196` là số dòng **lặp lịch phẳng bị loại trừ** trong tổng `2,202` dòng công khai (`2,202 = 6 điểm giá gốc + 2,196 dòng lặp phẳng`). Hai con số hoàn toàn nhất quán và đo hai khái niệm khác nhau.

### 5.2. Bốn điều kiện của Cổng sẵn sàng ML VNĐ (`GET /api/price-model-status`)

| Tiêu chí sẵn sàng ML VNĐ | Ngưỡng tối thiểu | Giá trị thực tế hiện tại | Trạng thái |
| :--- | ---: | ---: | :---: |
| Số điểm giá độc lập không phải Demo | $\ge 200$ | **6** (loại 2,196 dòng lặp phẳng & 130 dòng Demo) | Chưa đạt |
| Số khách sạn công khai (`An_Danh_Muc_Chinh = 0`) có giá | $\ge 20$ | **4** khách sạn / 6 loại phòng (chia 80/20 chỉ còn 1 KS ở tập test) | Chưa đạt |
| Số mốc ngày có biến động giá thực tế (mùa vụ/cuối tuần) | $\ge 12$ | **0** / 367 mốc ngày | Chưa đạt |
| Số đơn đặt phòng thương mại đã xác minh thanh toán (`production` + `da_xac_minh`) | $\ge 10$ | **0** đơn (`0 đ`; tách riêng `1` đơn nội bộ cũ `#2`, `2` đơn VNPAY Sandbox `#427/#429`, `77` đơn lịch sử Demo) | Chưa đạt |

**Quyết định kỹ thuật:** Hệ thống trả về `readiness = "CHUA_DU_DU_LIEU"`, `model_ready = false`, `checkout_price_source = "mysql_gia_phong"`. Đây là thiết kế bảo vệ tính trung thực khoa học: **từ chối huấn luyện mô hình ML ảo trên 6 điểm giá lặp lại 367 lần**.

---

## 6. Đánh Giá Hệ Tư Vấn 44 Truy Vấn, Đối Soát `P@5`, Công Bố Circularity & Tiêu Chí Độc Lập `IC-1..IC-5`

### 6.1. Cấu trúc bộ kiểm thử 44 truy vấn & Đối soát mẫu số `P@5`
Bộ đánh giá ngoại tuyến (`eval_bc162_scientific.py` / `eval_44q_bc165_post_bidir96.json`, `0` vi phạm khả năng đặt phòng trên toàn bộ 44 truy vấn) gồm **2 nhánh tách biệt**:
- **Track 1 — Bookable (`20` truy vấn):** Chạy trên danh mục công khai thực sự đặt được (`6` loại phòng thuộc `4` khách sạn).
  - `16` truy vấn có kết quả (đánh giá được bằng proxy metrics): `11` truy vấn có $\ge 5$ ứng viên (`ret = 5`) và **`5` truy vấn có `< 5` ứng viên** (`BK08`: 2 phòng, `BK09`: 3 phòng, `BK10`: 2 phòng, `BK11`: 1 phòng, `BK12`: 2 phòng).
  - `4` truy vấn biên rỗng (*empty edge cases*, `4/4` PASS): `BK15_EMPTY_CAP` (vượt sức chứa), `BK16_EMPTY_CITY` (thành phố không có phòng), `BK17_EMPTY_AMEN` (tiện nghi bắt buộc không có), `BK18_EMPTY_PAST` (ngày quá khứ).
- **Track 2 — Reference (`24` truy vấn):** Chạy trên tập tham chiếu diện rộng (`269` loại phòng đủ điều kiện).
  - `21` truy vấn có kết quả (`0` truy vấn có `< 5` ứng viên; mọi truy vấn đều trả đủ `5` kết quả, tổng `105` mục).
  - `3` truy vấn rỗng: `RF11` (Đà Lạt 3 người lớn — rỗng tự nhiên do không đủ sức chứa), `RF23_EMPTY_CITY`, `RF24_EMPTY_CAP`.

**Giải thích chính xác hai cách tính `Precision@5` khi số ứng viên trả về $< 5$:**
- **`exact_denom = min(5, returned)`:** Chia số phòng liên quan trong Top-5 cho $\min(5, |\text{returned}|)$. Ví dụ trên `BK11` (chỉ tồn tại đúng 1 phòng hợp lệ và phòng đó liên quan): $1/1 = 1.0000$. Trung bình 16 truy vấn Track 1 của Hybrid = **`0.4604`**.
- **`fixed_k = 5`:** Luôn chia cho $k = 5$ cố định theo chuẩn IR cổ điển, bất kể tập ứng viên có $< 5$ phòng. Ví dụ trên `BK11`: $1/5 = 0.2000$. Trung bình 16 truy vấn Track 1 của Hybrid = **`0.3375`** (thấp hơn `0.1229` hoàn toàn do mẫu số cố định trên 5 truy vấn `BK08..BK12`).
- Trên Track 2, vì $100\%$ (`21/21`) truy vấn có kết quả đều trả về đủ 5 phòng, hai định nghĩa trùng khớp tuyệt đối: **`0.9810 === 0.9810`**.

### 6.2. Công bố trung thực về tính tuần hoàn của Proxy Ground Truth (*Proxy Circularity*)
Vì BookingOne ở quy mô đồ án chưa có nhật ký click/đặt phòng thực tế của hàng nghìn người dùng thương mại, bộ đánh giá sử dụng nhãn proxy dựa trên luật (`proxy_relevant`, `graded_rel`, `composite_utility`). Kiểm toán toán học xác nhận **có sự chồng lấp công thức trực tiếp** giữa `HybridRoomRecommender` và nhãn proxy:
- **Giá / Ngân sách:** Cả hai dùng cùng ngưỡng $p \le B$ và độ dốc phạt `1.5` khi vượt ngân sách.
- **Khoảng cách Haversine:** Cả hai dùng cùng hàm $\frac{1}{1 + d_{\text{km}}/5.0}$.
- **Tiện nghi mong muốn:** Cả hai dùng cùng tỷ lệ khớp $|A_{\text{room}} \cap A_{\text{pref}}| / |A_{\text{pref}}|$.
- **Điểm đánh giá:** Nhãn proxy gọi trực tiếp hàm `_normalize_rating_honest` (giá trị trung tính `0.75`).

Hệ quả định lượng: tương quan gộp giữa `HybridScore` và `composite_utility` rất cao:
- **Track 1 (76 cặp ứng viên):** Pearson $r = \mathbf{0.9516}$, Spearman $\rho = \mathbf{0.9409}$, Kendall $\tau = 0.8012$.
- **Track 2 (615 cặp ứng viên):** Pearson $r = \mathbf{0.8569}$, Spearman $\rho = \mathbf{0.8966}$, Kendall $\tau = 0.7263$.

> **Khuyến nghị diễn đạt trong Khóa luận:** `ProxyNDCG@5 = 0.9958` (Track 1) / `0.9957` (Track 2) **chỉ đo mức độ tuân thủ nhất quán chính sách đa tiêu chí (deterministic policy alignment)**, **KHÔNG** được diễn giải là tỷ lệ click (CTR), tỷ lệ chuyển đổi đặt phòng hay mức độ hài lòng thực tế của người dùng cuối.

### 6.3. Đánh giá bằng 5 tiêu chí độc lập không tuần hoàn (`IC-1..IC-5`)
Để tránh tự chấm điểm theo công thức của chính mình, hệ thống được kiểm chứng bổ sung trên 5 tiêu chí độc lập (`IC-1`: tối thiểu hóa chi phí; `IC-2`: gần điểm đến dạng hàm mũ $\exp(-d/2\text{km})$; `IC-3`: giá trị diện tích/giá; `IC-4`: gói bậc thang phi tuyến; `IC-5`: tối ưu biên Pareto đa mục tiêu). Kết quả cho thấy **Hybrid không thắng mọi tiêu chí chuyên biệt**, đúng bản chất của hệ xếp hạng cân bằng:

| Thuật toán | Track 1 `IC-1` (Cost NDCG@5) | Track 1 `IC-2` (Prox Exp2km NDCG@5) | Track 1 `IC-3` (Space Value NDCG@5) | Track 1 `IC-4` (Step Bundle Util@5) | Track 2 `IC-2` (Prox Exp2km NDCG@5) | Track 2 `IC-3` (Space Value NDCG@5) | Track 2 `IC-4` (Step Bundle NDCG@5) | Track 2 `IC-5` (Top-1 Pareto) |
| :--- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| **Price-Sort** | **1.0000** | 0.6871 | **0.9997** | 0.6843 | 0.5918 | 0.2322 | 0.8189 | 0.0952 |
| **Distance-Sort** | 0.7925 | **1.0000** | 0.7571 | 0.6944 | **1.0000** | 0.0694 | 0.6484 | 0.3333 |
| **Content-Based** | 0.8105 | 0.8377 | 0.6337 | 0.6925 | 0.5996 | **0.3610** | 0.5579 | 0.2381 |
| **Hybrid** | 0.8326 | 0.9590 | 0.6841 | **0.6960** | 0.8060 | 0.2149 | **0.8491** | **0.5714** |

- **Đơn mục tiêu:** `Price-Sort` thắng tuyệt đối `IC-1` (`1.0000`) và `IC-3` Track 1 (`0.9997`); `Distance-Sort` thắng tuyệt đối `IC-2` trên cả hai track (`1.0000`) và nhỉnh hơn rất nhẹ ở `IC-4 NDCG@5` Track 1 (`0.9600` vs `0.9593`); `Content-Based` thắng `IC-3` Track 2 (`0.3610`).
- **Cân bằng đa mục tiêu:** Trên Track 2 quy mô lớn hơn (`269` phòng), `Hybrid` vượt trội ở tiêu chí phi tuyến `IC-4` (`0.8491` / util `0.7981`) và đặc biệt ở **biên Pareto `IC-5`** (`57.14%` Top-1 nằm trên biên Pareto, so với `33.33%` của Distance-Sort và `9.52%` của Price-Sort).

### 6.4. Tác động của giá trị đánh giá trung tính `0.75` sau cách ly đánh giá không hợp lệ
Sau khi cách ly 2 đánh giá không hợp lệ trên danh mục công khai (`DANHGIA #1` gắn với đơn đã hủy `DP #1`; `DANHGIA #2` gắn với đơn chưa hoàn tất lưu trú `DP #2`), cả 4 khách sạn công khai (`KS #1..#4`) đều trở về trạng thái `unrated` (`0.0 / 0` lượt) và nhận `rating_norm = 0.75`:
- **Thứ hạng Top-1:** `0/16` truy vấn đổi Top-1 (`100%` ổn định).
- **Thứ hạng giữa/cuối danh sách:** `4/16` truy vấn (`BK03`, `BK07`, `BK14`, `BK20_HORIZON_300D`) được hiệu chỉnh công bằng (trung bình Kendall $\tau = \mathbf{0.9467}$), giúp `LP #4 (KS #3)` không còn bị bất lợi giả tạo `+0.0034 .. +0.0047` điểm so với `KS #1/#4`.
- **Biến động cơ học `CompositeUtility@5`:** Giảm từ `0.7789` xuống `0.7300` (`-0.0489`) hoàn toàn do `rating_norm` chiếm `25%` trong `composite_utility` và 4/6 phòng hạ từ `1.00` xuống `0.75`; các chỉ số khách quan `BudgetFit@5` (`0.6978`), `AmenityRecall@5` (`0.8567`), `ProxyPrecision@5` (`0.4604`) không đổi `100%`, trong khi `ProxyNDCG@5` tăng nhẹ từ `0.9880` lên `0.9958`.
- **Phân tích độ nhạy hằng số trung tính (`0.00 / 0.50 / 0.75 / 0.90`):** Khi cả 4 khách sạn đều chưa có đánh giá, thứ hạng Top-1 và toàn bộ thứ tự khớp **`16/16` (`100%`)** ở mọi mức hằng số; mức `0.75` (`3.75/5`) là tiên nghiệm (*prior*) hợp lý, không trừng phạt khách sạn mới khi có đánh giá thật trong tương lai.

---

## 7. Hạn Chế Trung Thực & Bộ Câu Hỏi Phản Biện Bảo Vệ Khóa Luận (Q&A)

### 7.1. Hạn chế hiện tại (công bố minh bạch)
1. **Quy mô danh mục công khai nhỏ (`4` khách sạn, `6` loại phòng, `0` đơn thương mại xác minh):** Đủ để chứng minh kiến trúc end-to-end, bảo vệ luân chuyển `#96` và luồng vận hành 4 vai trò, nhưng chưa đủ mẫu thực để huấn luyện mô hình dự đoán giá VNĐ (`CHUA_DU_DU_LIEU`) hay thuật toán lọc cộng tác (*Collaborative Filtering*).
2. **Khoảng cách Haversine là đường chim bay:** Nhanh, ổn định, miễn phí trên localhost, nhưng chưa phản ánh thời gian di chuyển theo tuyến đường giao thông thực tế như Google Distance Matrix API.
3. **Đánh giá hệ tư vấn ở mức ngoại tuyến (*offline*):** Chưa có thử nghiệm A/B trực tuyến (*online A/B testing*) với người dùng thực để đo CTR và tỷ lệ chuyển đổi.

### 7.2. Câu hỏi phản biện trọng tâm & Gợi ý trả lời ngắn gọn trước Hội đồng

1. **Hội đồng: *"Tại sao mô hình XGBoost đạt R² = 0.5815 nhưng không dùng trực tiếp để tính giá phòng trên website BookingOne?"***  
   - **Trả lời:** Vì mô hình được huấn luyện trên bộ dữ liệu công khai Kaggle (khách sạn Bồ Đào Nha 2015–2017, đơn vị **EUR**), khác hoàn toàn thị trường và cấu trúc giá **VNĐ** tại Việt Nam. Quy đổi tỷ giá máy móc sẽ gây sai lệch thương mại. Trong BookingOne, mô hình EUR chỉ là thực nghiệm học thuật có kiểm toán chống rò rỉ (`0 leakage`), còn giá Checkout luôn lấy chính xác từ bảng `GIA_PHONG` (`mysql_gia_phong`), và cổng sẵn sàng VNĐ tự động khóa (`CHUA_DU_DU_LIEU`) cho đến khi có đủ $\ge 200$ điểm giá độc lập, $\ge 20$ khách sạn công khai, $\ge 12$ mốc biến động giá và $\ge 10$ đơn thương mại xác minh.

2. **Hội đồng: *"Bảng `GIA_PHONG` đã có hơn 2,200 dòng, tại sao vẫn báo thiếu dữ liệu huấn luyện ML VNĐ?"***  
   - **Trả lời:** Trong `2,202` dòng công khai (`2,190` ngày tương lai 365 ngày × 6 phòng + `12` dòng lịch sử 2 ngày), mỗi phòng chỉ có đúng 1 mức giá cố định lặp lại suốt 367 ngày (`6` điểm giá gốc + `2,196` dòng lặp phẳng). Bộ lọc chống thổi phồng (`anti_inflation_guard`) chủ động loại `2,196` dòng trùng lặp để tránh làm sai lệch chỉ số ML ảo (*data inflation*).

3. **Hội đồng: *"Tại sao `ProxyNDCG@5` của Hybrid đạt tới `0.9958`? Có bị rò rỉ hay tự chấm điểm không?"***  
   - **Trả lời:** Có sự chồng lấp công thức trực tiếp giữa nhãn proxy và Hybrid (`r = 0.9516` trên Track 1, `r = 0.8569` trên Track 2), và em đã công bố rõ điều này trong tài liệu. Vì vậy `ProxyNDCG@5` chỉ chứng minh tính nhất quán chính sách đa tiêu chí. Để đánh giá khách quan hơn, em bổ sung 5 tiêu chí độc lập `IC-1..IC-5`: kết quả cho thấy `Price-Sort` và `Distance-Sort` thắng ở các mục tiêu đơn lẻ, còn `Hybrid` vượt trội ở cân bằng đa mục tiêu và biên Pareto `IC-5` (`57.14%` trên Track 2).

4. **Hội đồng: *"Vì sao `Precision@5` trên Track 1 có lúc ghi `0.4604`, có lúc ghi `0.3375`?"***  
   - **Trả lời:** Do trên Track 1 có `5/16` truy vấn chỉ có từ `1` đến `3` phòng thỏa điều kiện cứng (`BK08..BK12`). Nếu chia cho mẫu số thực tế $\min(5, \text{returned})$ thì đạt `0.4604`; nếu chia cho mẫu số cố định $k = 5$ thì đạt `0.3375`. Trên Track 2 (mọi truy vấn đều đủ 5 kết quả), hai con số trùng nhau hoàn toàn (`0.9810`).

5. **Hội đồng: *"Tại sao không dùng Google Distance Matrix API như trong Đề cương mà dùng Haversine?"***  
   - **Trả lời:** Haversine (`R = 6371.0 km`) được nêu trực tiếp trong mục 5.1 Đề cương, đảm bảo độ trễ thấp (`p50 ~ 3–6 ms`), hoạt động ổn định 100% trên môi trường localhost mà không phụ thuộc khóa API trả phí hay hạn mức mạng ngoài; khi triển khai thương mại chỉ cần thay tầng tính khoảng cách mà giữ nguyên toàn bộ công thức `HybridRoomRecommender`.

6. **Hội đồng: *"Hệ tư vấn AI có thể gợi ý nhầm phòng đã hết hoặc bị kẹt trả phòng muộn `#96` không?"***  
   - **Trả lời:** Không. Trước khi chấm điểm Cosine/Hybrid, `ContentBasedRoomRecommender` và `/api/room-availability` thực thi cùng bất biến tồn phòng hai chiều như PHP (`raw_avail - L(R, D, exclude_booking_id)`). Kiểm thử trên toàn bộ `44` truy vấn ghi nhận `0` vi phạm khả năng đặt phòng (`bookability_violation_count = 0`).

7. **Hội đồng: *"Làm sao đảm bảo Flask AI API không thể làm hỏng dữ liệu đặt phòng trong MySQL?"***  
   - **Trả lời:** Dịch vụ Flask `:5000` kết nối CSDL bằng tài khoản chỉ-đọc ít đặc quyền (`bookingone_ai_ro`, chỉ có quyền `SELECT`/`SHOW VIEW`), tách biệt hoàn toàn với tài khoản nghiệp vụ của ứng dụng PHP (`bookingone_app`), nên không thể thực hiện `INSERT`/`UPDATE`/`DELETE`/`DROP`.

8. **Hội đồng: *"Hướng phát triển tiếp theo của hệ tư vấn sau đồ án là gì?"***  
   - **Trả lời:** Khi thu thập đủ dữ liệu vận hành thực tế vượt 4 ngưỡng cổng sẵn sàng VNĐ, hệ thống có thể (1) kích hoạt huấn luyện lại mô hình dự đoán giá động theo mùa vụ VNĐ, (2) bổ sung lọc cộng tác (*Collaborative Filtering*) / học xếp hạng (*Learning-to-Rank*) từ hành vi click/đặt phòng thực, và (3) triển khai thử nghiệm A/B trực tuyến.
