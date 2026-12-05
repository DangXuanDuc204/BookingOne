# Chương 4: Thiết Kế Hệ Tư Vấn AI & Thực Nghiệm Khoa Học Trên Nền Tảng BookingOne

> **Phiên bản chuẩn hóa khóa luận:** BC168 (Agent 05 — `bc168-ai-science`)  
> **Mã nguồn đối chiếu:** `D:\Do_An_Tot_Nghiep\BookingOne` (`main@02384bf`), CSDL `ql_datphongkhachsan`  
> **Cam kết liêm chính khoa học:** Toàn bộ trọng số, công thức và số liệu thực nghiệm trong chương này được trích xuất trực tiếp từ mã nguồn Python (`BookingOne_AI/src/*.py`), kết quả đánh giá ngoại tuyến 44 truy vấn (`eval_44q_bc165_post_bidir96.json`), kết quả benchmark ML không huấn luyện lại (`bc162_ml_benchmark.json`, `0 retraining`) và truy vấn chỉ-đọc (`READ-ONLY`) trên cơ sở dữ liệu chính thức. Không chứa dữ liệu định danh cá nhân (PII) hay số liệu suy diễn.

---

## 4.1. Kiến Trúc Tích Hợp Hệ Tư Vấn AI Trong BookingOne

### 4.1.1. Mô hình tách lớp Web (PHP) — AI Service (Flask `:5000`) — CSDL Chỉ-Đọc (`bookingone_ai_ro`)

Để bảo đảm tính ổn định của luồng giao dịch đặt phòng thương mại đồng thời tận dụng hệ sinh thái tính toán khoa học của Python (`NumPy`, `Scikit-learn`, `XGBoost`), BookingOne triển khai mô-đun trí tuệ nhân tạo dưới dạng dịch vụ REST API độc lập (`BookingOne_AI/src/api_goi_y.py`, chạy trên `127.0.0.1:5000`). Kiến trúc này tuân thủ bốn nguyên tắc bảo mật và vận hành cốt lõi:

1. **Nguyên tắc đặc quyền tối thiểu (*Least Privilege*):** Ứng dụng web PHP kết nối MariaDB bằng tài khoản nghiệp vụ `bookingone_app` (có quyền giao dịch đặt phòng/thanh toán), trong khi Flask AI API kết nối bằng tài khoản chỉ-đọc riêng biệt `bookingone_ai_ro` (chỉ có quyền `SELECT` / `SHOW VIEW`, nạp từ tệp ngoài webroot `storage_secure_config/db_runtime.local.env`). Nhờ vậy, dịch vụ AI không bao giờ có khả năng ghi đè hay làm sai lệch dữ liệu đơn đặt phòng.
2. **Tiền xử lý và xác thực đầu vào nghiêm ngặt (*Request Preprocessing*):** Mọi endpoint `POST` đều kiểm tra kiểu dữ liệu JSON, chuẩn hóa ngày theo múi giờ nghiệp vụ Việt Nam (`Asia/Ho_Chi_Minh`, `UTC+07:00`, đồng bộ `SET time_zone = '+07:00'` trên phiên MySQL), kiểm tra biên số khách (`adults >= 1`, `children >= 0`, `rooms >= 1`), biên ngân sách (`> 0`), tọa độ địa lý (`lat ∈ [-90, 90]`, `lng ∈ [-180, 180]`), và giới hạn kỳ lưu trú (`1..365` đêm).
3. **Phân tách tuyệt đối danh mục đặt trực tuyến (`bookable`) và danh mục tham khảo (`reference`):**
   - **Chế độ `bookable`:** Chỉ chọn các khách sạn công khai (`An_Danh_Muc_Chinh = 0`, `Trang_Thai = 'active'`), có đối tác và chính sách đặt cọc đã xác minh (`Deposit_Policy_Verified = 1`), loại bỏ dữ liệu `legacy_seed`, kiểm tra đủ lịch giá `GIA_PHONG` và đủ tồn phòng hiệu dụng `PHONG_TON` trên mọi đêm `[ngay_nhan, ngay_tra)`.
   - **Chế độ `reference`:** Phục vụ tìm kiếm tham khảo diện rộng (`125` khách sạn / `421` loại phòng tham khảo, `An_Danh_Muc_Chinh = 0`, `Trang_Thai = 'reference'`); gán `bookable = false`, `actual_price_vnd = null`, chỉ hỗ trợ gửi yêu cầu tư vấn, không cho đặt trực tuyến và không bịa giá.
   - **Cách ly khách sạn Demo ẩn (`An_Danh_Muc_Chinh = 1`, `KS #5..#50`):** Chặn `100%` ở cả hai chế độ (`0` rò rỉ trên toàn bộ 44 truy vấn kiểm thử).
4. **Cơ chế bảo vệ luân chuyển hai chiều `#96` & Cổng bảo mật `exclude_booking_id` (HTTP `403` Fail-Closed):**
   - Dịch vụ **Trả phòng muộn đến 15:00 (`Ma_Dich_Vu = 96`)** chồng lấn khung giờ nhận phòng chuẩn `14:00`. Do đó, cả PHP và Flask AI đều áp dụng chung bất biến tồn phòng hiệu dụng trên mỗi đêm lưu trú $d$:
     $$\text{raw\_avail}(R, d) = \begin{cases} 0 & \text{nếu } \text{Dung\_Ban} = 1 \\ \max\!\big(0,\; \min(\text{So\_Phong\_Con\_Trong},\; \text{Tong\_So\_Phong} - \text{So\_Phong\_Da\_Dat} - \text{So\_Phong\_Bao\_Tri})\big) & \text{ngược lại} \end{cases}$$
     $$\text{effective\_avail}(R, d) = \max\!\big(0,\; \text{raw\_avail}(R, d) - L(R, d, \text{exclude\_booking\_id})\big)$$
     trong đó $L(R, d, \text{exclude\_booking\_id})$ là tổng số phòng đang giữ dịch vụ `#96` (cả tường minh trong `DATPHONG_DICHVU` lẫn bao gồm sẵn trong gói Suite `LOAI_PHONG_DICHVU`) của các đơn còn hiệu lực có `Ngay_Tra_Phong = d`. Nếu $\text{raw\_avail} \ge n_{\text{rooms}} > \text{effective\_avail}$, hệ thống từ chối với mã lý do `late_checkout_turnover_reserved`.
   - **Bảo mật fail-closed cho tham số `exclude_booking_id`:** Trên cả 3 endpoint `POST` (`/api/recommendations`, `/api/service-recommendations`, `/api/room-availability`), mọi yêu cầu công khai truyền `exclude_booking_id > 0` đều bị từ chối mặc định với mã **HTTP `403` (`unauthorized_exclude_booking_id`)** trừ khi đi kèm header nội bộ `X-BookingOne-Internal-Token` khớp bằng so sánh hằng-thời-gian (`hmac.compare_digest`). Luồng đặt phòng công khai từ PHP luôn truyền `exclude_booking_id = 0`.

### 4.1.2. Danh mục 5 API Endpoints của Flask AI (`127.0.0.1:5000`)

| Endpoint | Phương thức | Chức năng chính | Nguồn dữ liệu / Ràng buộc |
| :--- | :---: | :--- | :--- |
| `/api/health` | `GET` | Kiểm tra trạng thái API, múi giờ `+07:00`, số loại phòng (`557`) & tiện nghi (`32`) | `SELECT DATABASE()` (`bookingone_ai_ro`) |
| `/api/recommendations` | `POST` | Xếp hạng Top-N loại phòng theo `HybridRoomRecommender` kèm gợi ý dịch vụ | Hard Filters + `#96` Chiều 2 + Guard `403` |
| `/api/service-recommendations` | `POST` | Xếp hạng dịch vụ phụ trợ đã xác minh cho 1 khách sạn cụ thể | `ServiceRecommender` + `#96` Chiều 1 + Guard `403` |
| `/api/room-availability` | `POST` | Kiểm tra tồn phòng hiệu dụng hai chiều `#96` đồng bộ 100% PHP `checkRoomAvailability()` | `PHONG_TON` + `DATPHONG` + Guard `403` |
| `/api/price-model-status` | `GET` | Báo cáo trạng thái cổng sẵn sàng ML giá VNĐ (`CHUA_DU_DU_LIEU`) | `bookingone_vnd_price_quality_report.json` |

---

## 4.2. Các Thuật Toán Cốt Lõi, Trọng Số Kiểm Chứng & Ví Dụ Tính Toán Tay

### 4.2.1. Lọc dựa trên nội dung — `ContentBasedRoomRecommender` (`goi_y_theo_noi_dung.py`)

Sau khi vượt qua các ràng buộc cứng (trạng thái `active`, sức chứa `max_adults * so_phong >= so_nguoi_lon`, `max_children * so_phong >= so_tre_em`, tiện nghi bắt buộc, lịch giá `GIA_PHONG` và tồn phòng hiệu dụng `PHONG_TON` trừ `#96`), mỗi ứng viên và nhu cầu người dùng được ánh xạ thành vector $\mathbf{u}, \mathbf{r} \in \mathbb{R}^{5 + M}$ ($M = 32$ tiện nghi hoạt động) với bộ trọng số đặc trưng đã kiểm chứng trực tiếp từ mã nguồn:
$$w_{\text{price}} = 1.6, \quad w_{\text{amen}} = 1.8, \quad w_{\text{cap}} = 1.0, \quad w_{\text{qual}} = 0.9, \quad w_{\text{area}} = 0.5$$

Vector nhu cầu người dùng $\mathbf{u}$ và vector phòng ứng viên $\mathbf{r}$ được định nghĩa như sau:
$$\mathbf{u} = \Big[\, 1.0 \cdot w_{\text{price}},\; 1.0 \cdot w_{\text{cap}},\; a_{\text{target}} \cdot w_{\text{area}},\; 0.9 \cdot w_{\text{qual}},\; 0.9 \cdot w_{\text{qual}},\; \underbrace{s_a \cdot \mathbb{I}(i \in A_{\text{pref}})}_{i=1..M} \,\Big]$$
$$\mathbf{r} = \Big[\, f_{\text{price}} \cdot w_{\text{price}},\; f_{\text{cap}} \cdot w_{\text{cap}},\; a_{\text{norm}} \cdot w_{\text{area}},\; \text{star}_{\text{norm}} \cdot w_{\text{qual}},\; \text{rating}_{\text{norm}} \cdot w_{\text{qual}},\; \underbrace{s_a \cdot \mathbb{I}(i \in A_{\text{room}})}_{i=1..M} \,\Big]$$

Trong đó:
- **Tỷ lệ tiện nghi $s_a$:** $s_a = \frac{w_{\text{amen}}}{\sqrt{|A_{\text{pref}}|}}$ khi người dùng chọn tiện nghi mong muốn; ngược lại $s_a = 0$ để tránh làm loãng vector trong tình huống khởi đầu lạnh (*cold-start*).
- **Kỳ vọng diện tích $a_{\text{target}}$:** Bằng $0.85$ nếu ngân sách $B \ge 1{,}800{,}000$ đ/đêm, $0.65$ nếu $900{,}000 \le B < 1{,}800{,}000$ đ/đêm (hoặc không nhập ngân sách), và $0.45$ nếu $B < 900{,}000$ đ/đêm. Diện tích chuẩn hóa phòng: $a_{\text{norm}} = \min(1.0,\; \text{area} / \max(\text{area}_{\text{cands}}))$.
- **Độ phù hợp giá nội dung $f_{\text{price}}$:** Khi có ngân sách $B$, nếu $p \le B$ thì $f_{\text{price}} = 0.85 + 0.15 \cdot \min(1.0, p / B)$ (ưu tiên phòng sát phân khúc ngân sách); nếu $p > B$ thì $f_{\text{price}} = \max(0.0,\; 1.0 - 1.25 \cdot \frac{p - B}{B})$.
- **Độ vừa vặn sức chứa $f_{\text{cap}}$:** $f_{\text{cap}} = \frac{1}{1 + 0.2 \cdot (\Delta_{\text{adult}} + 0.5 \cdot \Delta_{\text{child}})}$, với $\Delta_{\text{adult}} = \max(0, \text{max\_adults} - \text{req\_adults/room})$.
- **Chuẩn hóa hạng sao & đánh giá trung thực:** $\text{star}_{\text{norm}} = \min(1.0, \text{so\_sao} / 5.0)$. Điểm đánh giá $\text{rating}_{\text{norm}}$ chỉ tính trên đánh giá đã xác thực sau trả phòng (`Trang_Thai = 'active'` và đơn `da_tra_phong`); nếu khách sạn chưa có đánh giá hợp lệ, gán **tiên nghiệm trung tính `0.75`** (tương đương `3.75/5`).
- **Độ tương đồng Cosine:**
$$\text{ContentScore}(\mathbf{u}, \mathbf{r}) = \frac{\mathbf{u} \cdot \mathbf{r}}{\|\mathbf{u}\|_2 \, \|\mathbf{r}\|_2} \in [0, 1]$$

### 4.2.2. Khoảng cách địa lý Haversine (`tinh_khoang_cach.py`)

Với bán kính trung bình Trái Đất theo chuẩn IUGG $R = 6371.0\text{ km}$ và tọa độ $(\varphi_1, \lambda_1)$, $(\varphi_2, \lambda_2)$ đổi sang radian:
$$a = \sin^2\!\left(\frac{\varphi_2 - \varphi_1}{2}\right) + \cos(\varphi_1)\cos(\varphi_2)\sin^2\!\left(\frac{\lambda_2 - \lambda_1}{2}\right), \qquad c = 2 \cdot \operatorname{atan2}\!\left(\sqrt{a},\; \sqrt{1 - a}\right), \qquad d_{\text{km}} = R \cdot c$$
Điểm gần vị trí mục tiêu sử dụng hàm suy giảm nghịch đảo với hằng số tỷ lệ `distance_scale_km = 5.0`:
$$\text{DistanceScore}(d_{\text{km}}) = \frac{1}{1 + d_{\text{km}} / 5.0} \in (0, 1]$$

### 4.2.3. Xếp hạng kết hợp — `HybridRoomRecommender` (`goi_y_ket_hop.py`)

Điểm tổng hợp Hybrid kết hợp tuyến tính 4 thành phần đã chuẩn hóa về $[0, 1]$ với trọng số mặc định $w_c = 0.40,\; w_p = 0.25,\; w_d = 0.20,\; w_a = 0.15$:
$$\text{HybridScore} = 0.40 \cdot \text{ContentScore} + 0.25 \cdot \text{PriceScore} + 0.20 \cdot \text{DistanceScore} + 0.15 \cdot \text{AmenityScore}$$

- **Điểm giá Hybrid (`PriceScore`) với hệ số phạt vượt ngân sách `1.5`:**
$$\text{PriceScore}(P_{\text{stay}}, B_{\text{stay}}) = \begin{cases} 1.0 & \text{nếu } P_{\text{stay}} \le B_{\text{stay}} \\ \max\!\left(0.0,\; 1.0 - 1.5 \cdot \dfrac{P_{\text{stay}} - B_{\text{stay}}}{B_{\text{stay}}}\right) & \text{nếu } P_{\text{stay}} > B_{\text{stay}} \end{cases}$$
  Khi khách hàng không nhập ngân sách, chuẩn hóa min-max trên tập ứng viên: $\text{PriceScore} = 1.0 - 0.5 \cdot \frac{P_{\text{stay}} - P_{\min}}{P_{\max} - P_{\min}}$.
- **Điểm tiện nghi (`AmenityScore`):** $\frac{|A_{\text{room}} \cap A_{\text{target}}|}{|A_{\text{target}}|}$ khi có tiện nghi yêu cầu/mong muốn; ngược lại $|A_{\text{room}}| / M$.
- **Tái phân bổ trọng số không tạo điểm giả:** Khi thiếu tọa độ điểm đến (hoặc khách sạn chưa có tọa độ xác minh), `distance_score = None` và $w_d = 0.20$ được phân bổ lại theo tỷ lệ sang ba tiêu chí còn lại: $w'_c = 0.5000,\; w'_p = 0.3125,\; w'_a = 0.1875$ ($\sum w' = 1.0$).

![Hình 4.1: Cấu trúc trọng số Content-Based và Hybrid](charts/chart_01_hybrid_weights_and_pipeline.png)
*Hình 4.1: Trực quan hóa trọng số đặc trưng vector Content-Based (trái) và trọng số xếp hạng Hybrid mặc định so với trường hợp tái phân bổ khi thiếu tọa độ (phải).*

### 4.2.4. Gợi ý dịch vụ đi kèm — `ServiceRecommender` (`goi_y_dich_vu.py`)

Trên `46` dịch vụ sạch trong bảng `DICHVU` (`37` hoạt động đã xác minh), `ServiceRecommender` loại trừ dịch vụ đã bao gồm miễn phí trong giá phòng/tiện nghi (tránh bán trùng), thực thi kiểm tra quỹ luân chuyển `#96` ngày trả phòng (Chiều 1), và chấm điểm theo ngữ cảnh chuyến đi (`cong_tac`, `nghi_duong`, `gia_dinh`, số đêm, số khách/trẻ em):
- **Dịch vụ có đơn giá xác minh:**
$$\text{ServiceScore} = 0.40 \cdot S_{\text{need}} + 0.30 \cdot S_{\text{price}} + 0.15 \cdot S_{\text{avail}} + 0.15 \cdot S_{\text{context}}$$
- **Dịch vụ chưa có giá cố định (`price_score = None`):**
$$\text{ServiceScore} = 0.55 \cdot S_{\text{need}} + 0.15 \cdot S_{\text{avail}} + 0.30 \cdot S_{\text{context}}$$

### 4.2.5. Mã giả thuật toán Hybrid tích hợp bảo vệ luân chuyển `#96`

```text
Algorithm 1: HybridRoomRecommendation_With_Bidir96(query Q, catalog C, weights W)
Input:  Q = (check_in, check_out, adults, children, rooms, budget, pref_am, req_am, dest_lat, dest_lng, mode)
        W = (0.40, 0.25, 0.20, 0.15), scale_km = 5.0
Output: Top-K ranked room types with component scores and explanations

1.  nights ← EnumerateStayNights(check_in, check_out)
2.  candidates ← ∅
3.  for each room r in C.rooms do
4.      if r.An_Danh_Muc_Chinh == 1 or r.status != mode then continue
5.      if not CapacitySatisfied(r, adults, children, rooms) then continue
6.      if not (req_am ⊆ r.amenities) then continue
7.      if mode == "bookable" then
8.          if not HasFullPriceSchedule(r, nights) then continue
9.          for each night d in nights do
10.             raw_av ← EffectiveRawAvail(PHONG_TON[r, d])
11.             held_96 ← CountActiveLateCheckoutRooms(r, d, exclude_booking_id)
12.             if raw_av - held_96 < rooms then reject(r, "late_checkout_turnover_reserved"); break
13.         end for
14.     end if
15.     candidates ← candidates ∪ {r}
16. end for
17. u, R_matrix ← BuildWeightedVectors(candidates, Q, w_cb = [1.6, 1.8, 1.0, 0.9, 0.5], rating_prior = 0.75)
18. for each (r, vec_r) in zip(candidates, R_matrix) do
19.     c_score ← CosineSimilarity(u, vec_r)
20.     p_score ← ComputePriceScore(r.stay_total, Q.stay_budget, overage_slope = 1.5)
21.     a_score ← ComputeAmenityScore(r.amenities, req_am ∪ pref_am)
22.     d_km    ← HaversineKm(dest_lat, dest_lng, r.lat, r.lng, R = 6371.0)
23.     d_score ← 1 / (1 + d_km / scale_km) if d_km != None else None
24.     W_eff   ← RedistributeMissingWeights(W, available_components(c_score, p_score, d_score, a_score))
25.     r.hybrid_score ← Σ_{k} W_eff[k] * score[k]
26. end for
27. return SortDesc(candidates, key = (hybrid_score, -price, -lp_id))[:K]
```

### 4.2.6. Ví dụ tính toán tay từng bước trên 6 loại phòng công khai (`LP #1..#6`, không PII)

Để Hội đồng có thể kiểm chứng từng phép tính bằng máy tính cầm tay, xét truy vấn thực tế sau trên danh mục công khai (`KS #1..#4`, tất cả đều `unrated` nên nhận `rating_norm = 0.75`):
- **Đầu vào truy vấn $Q$:** Nhận phòng `2026-12-20`, trả phòng `2026-12-22` (`2` đêm), `2` người lớn, `0` trẻ em, `1` phòng, ngân sách $B = 1{,}500{,}000\text{ đ/đêm}$ ($B_{\text{stay}} = 3{,}000{,}000\text{ đ/2 đêm}$), tiện nghi mong muốn $A_{\text{pref}} = \{\text{Wifi miễn phí}, \text{Hồ bơi}\}$ ($|A_{\text{pref}}| = 2$), điểm đến tham chiếu Chợ Bến Thành TP.HCM (`10.7725, 106.6980`).
- **Tập ứng viên hợp lệ sau bước lọc cứng:** Cả `6/6` loại phòng công khai (`LP #1..#6`) đều vượt qua lọc sức chứa, lịch giá và tồn phòng hiệu dụng; diện tích lớn nhất trong tập ứng viên là $\max(\text{area}) = 60.0\text{ m}^2$ (`LP #6`).

**Bước 1 — Dựng vector nhu cầu người dùng $\mathbf{u}$:**
- Vì $900{,}000 \le B < 1{,}800{,}000 \Rightarrow a_{\text{target}} = 0.65$; tỷ lệ tiện nghi $s_a = \frac{1.8}{\sqrt{2}} \approx 1.272792$.
- 5 tọa độ cơ sở: $[1.0 \times 1.6,\; 1.0 \times 1.0,\; 0.65 \times 0.5,\; 0.9 \times 0.9,\; 0.9 \times 0.9] = [1.600,\; 1.000,\; 0.325,\; 0.810,\; 0.810]$.
- 2 tọa độ tiện nghi mong muốn khác 0: mỗi tọa độ bằng $1.272792$.
- Chuẩn Euclid:
$$\|\mathbf{u}\|_2 = \sqrt{1.6^2 + 1.0^2 + 0.325^2 + 0.81^2 + 0.81^2 + 2 \times (1.272792)^2} = \sqrt{8.217825} \approx \mathbf{2.866675}$$

**Bước 2 — Tính tay chi tiết cho `LP #2` (*Saigon Central Hotel — Phòng Deluxe Double*, Hạng 1):**
- Thông số phòng: giá $p = 1{,}050{,}000\text{ đ/đêm}$ ($2{,}100{,}000\text{ đ/2 đêm}$), diện tích $32\text{ m}^2$, sức chứa `2` người lớn / `1` trẻ em, `4` sao, `rating_norm = 0.75`, tọa độ `(10.775659, 106.701424)`, tổng cộng `9` tiện nghi (khớp `1/2` tiện nghi mong muốn: có *Wifi miễn phí*, chưa có *Hồ bơi*).
- **Thành phần vector $\mathbf{r}_2$:**
  - $f_{\text{price}} = 0.85 + 0.15 \times \frac{1{,}050{,}000}{1{,}500{,}000} = 0.9550 \Rightarrow r_{\text{price}} = 0.9550 \times 1.6 = 1.5280$.
  - $\Delta_{\text{adult}} = 2 - 2 = 0,\; \Delta_{\text{child}} = 1 - 0 = 1 \Rightarrow f_{\text{cap}} = \frac{1}{1 + 0.2(0 + 0.5 \times 1)} = \frac{1}{1.1} \approx 0.9091 \Rightarrow r_{\text{cap}} = 0.9091$.
  - $a_{\text{norm}} = 32 / 60 = 0.5333 \Rightarrow r_{\text{area}} = 0.5333 \times 0.5 = 0.2667$.
  - $\text{star}_{\text{norm}} = 4 / 5 = 0.80 \Rightarrow r_{\text{star}} = 0.80 \times 0.9 = 0.7200$; $r_{\text{rating}} = 0.75 \times 0.9 = 0.6750$.
  - Có `9` tiện nghi hoạt động, mỗi chiều tiện nghi có giá trị $s_a = 1.272792$ (trong đó `1` chiều trùng với $\mathbf{u}$).
- **ContentScore:**
  - $\mathbf{u} \cdot \mathbf{r}_2 = (1.6)(1.5280) + (1.0)(0.9091) + (0.325)(0.2667) + (0.81)(0.7200) + (0.81)(0.6750) + 1 \times (1.272792)^2 = \mathbf{6.190508}$.
  - $\|\mathbf{r}_2\|_2 = \sqrt{1.5280^2 + 0.9091^2 + 0.2667^2 + 0.7200^2 + 0.6750^2 + 9 \times (1.272792)^2} = \mathbf{4.334324}$.
  - $\text{ContentScore}_2 = \frac{6.190508}{2.866675 \times 4.334324} = \mathbf{0.4982}$.
- **PriceScore:** Vì $2{,}100{,}000 \le 3{,}000{,}000 \Rightarrow \text{PriceScore}_2 = \mathbf{1.0000}$.
- **DistanceScore:** Khoảng cách Haversine từ `(10.7725, 106.6980)` đến `(10.775659, 106.701424)` là $d_{\text{km}} = 0.5133\text{ km}$ (hiển thị `0.51 km`) $\Rightarrow \text{DistanceScore}_2 = \frac{1}{1 + 0.5133 / 5.0} = \mathbf{0.9069}$.
- **AmenityScore:** Khớp `1/2` tiện nghi mong muốn $\Rightarrow \text{AmenityScore}_2 = \mathbf{0.5000}$.
- **HybridScore:**
$$\text{HybridScore}_2 = 0.40(0.4982) + 0.25(1.0000) + 0.20(0.9069) + 0.15(0.5000) = 0.19928 + 0.25000 + 0.18138 + 0.07500 = \mathbf{0.7057}$$

**Bước 3 — Đối chiếu nhanh trường hợp vượt ngân sách & đủ tiện nghi `LP #5` (*Danang Beach Resort — Ocean Deluxe*, Hạng 3):**
- Giá $p = 1{,}600{,}000\text{ đ/đêm}$ ($3{,}200{,}000\text{ đ/2 đêm}$, vượt $B_{\text{stay}} = 3{,}000{,}000\text{ đ}$ đúng $6.67\%$):
  - $\text{PriceScore}_5 = \max(0,\; 1 - 1.5 \times \frac{200{,}000}{3{,}000{,}000}) = \mathbf{0.9000}$.
  - Có đủ cả `2/2` tiện nghi mong muốn (*Wifi miễn phí* + *Hồ bơi*) $\Rightarrow \text{AmenityScore}_5 = \mathbf{1.0000}$ và đạt $\text{ContentScore}_5 = \mathbf{0.5450}$ (cao nhất toàn tập!).
  - Tuy nhiên cách điểm đến TP.HCM $d_{\text{km}} = 611.24\text{ km} \Rightarrow \text{DistanceScore}_5 = \frac{1}{1 + 611.24 / 5.0} = \mathbf{0.0081}$.
  - $\text{HybridScore}_5 = 0.40(0.5450) + 0.25(0.9000) + 0.20(0.0081) + 0.15(1.0000) = \mathbf{0.5946}$ (xếp Hạng 3).

**Bảng 4.1: Kết quả tính toán kiểm chứng đầy đủ cho cả 6 loại phòng công khai (`LP #1..#6`, khớp 100% `tables/table_05_worked_example_lp1_lp6.csv`)**

| Hạng | Mã LP | Khách sạn & Loại phòng | Giá/đêm (VNĐ) | Khoảng cách (km) | Tiện nghi khớp | Content ($0.40$) | Price ($0.25$) | Distance ($0.20$) | Amenity ($0.15$) | **HybridScore** |
| :---: | :---: | :--- | ---: | ---: | :---: | ---: | ---: | ---: | ---: | ---: |
| **1** | `LP #2` | Saigon Central Hotel — Phòng Deluxe Double | 1,050,000 | 0.51 | 1/2 | 0.4982 | 1.0000 | 0.9069 | 0.5000 | **0.7057** |
| **2** | `LP #1` | Saigon Central Hotel — Phòng Superior Twin | 429,030 | 0.51 | 1/2 | 0.4881 | 1.0000 | 0.9069 | 0.5000 | **0.7016** |
| **3** | `LP #5` | Danang Beach Resort — Ocean Deluxe | 1,600,000 | 611.24 | 2/2 | **0.5450** | 0.9000 | 0.0081 | **1.0000** | **0.5946** |
| **4** | `LP #4` | Hanoi Lake View Hotel — Lake View Room | 1,250,000 | 1,144.28 | 1/2 | 0.5013 | 1.0000 | 0.0044 | 0.5000 | **0.5264** |
| **5** | `LP #3` | Saigon Luxury Palace — Luxury Suite | 2,200,000 | 1.99 | 1/2 | 0.4118 | 0.3000 | 0.7157 | 0.5000 | **0.4579** |
| **6** | `LP #6` | Danang Beach Resort — Beach Suite | 3,200,000 | 611.24 | 2/2 | 0.3948 | 0.0000 | 0.0081 | **1.0000** | **0.3095** |

---

## 4.3. Thực Nghiệm Đánh Giá Hệ Tư Vấn Trên Bộ 44 Truy Vấn

### 4.3.1. Thiết kế bộ kiểm thử 44 truy vấn & Đối soát mẫu số `Precision@5`

Bộ đánh giá ngoại tuyến (`eval_44q_bc165_post_bidir96.json`) so sánh **4 phương pháp** (`Price-Sort`, `Distance-Sort`, `Content-Based`, `Hybrid`) trên **44 truy vấn** chia thành 2 nhánh độc lập, ghi nhận **`0` vi phạm khả năng đặt phòng (`bookability_violation_count = 0`)** trên toàn bộ 44 truy vấn sau khi tích hợp bảo vệ hai chiều `#96`:
- **Track 1 — Bookable (`20` truy vấn):** Chạy trên danh mục đặt trực tuyến công khai (`6` loại phòng thuộc `4` khách sạn), gồm `16` truy vấn có kết quả và `4` truy vấn biên rỗng (`BK15_EMPTY_CAP`, `BK16_EMPTY_CITY`, `BK17_EMPTY_AMEN`, `BK18_EMPTY_PAST`; `4/4` PASS). Trong 16 truy vấn có kết quả, có `11` truy vấn trả về đủ `5` phòng và **`5` truy vấn có ít hơn 5 ứng viên hợp lệ** (`BK08`: 2 phòng, `BK09`: 3 phòng, `BK10`: 2 phòng, `BK11`: 1 phòng, `BK12`: 2 phòng).
- **Track 2 — Reference (`24` truy vấn):** Chạy trên tập tham chiếu quy mô lớn (`269` loại phòng đủ điều kiện thuộc `125` khách sạn), gồm `21` truy vấn có kết quả (`100%` trả về đủ `5` phòng, tổng `105` mục) và `3` truy vấn rỗng (`RF11`, `RF23_EMPTY_CITY`, `RF24_EMPTY_CAP`).

**Giải thích minh bạch hai định nghĩa `Precision@5` trên Track 1:**
- **Mẫu số thực tế $\min(5, |R|)$ (`exact_denom`):** Chia số phòng liên quan trong Top-5 cho số lượng kết quả thực tế trả về (ví dụ trên `BK11` chỉ có đúng 1 phòng hợp lệ và phòng đó liên quan $\Rightarrow 1/1 = 1.0000$). Giá trị trung bình Track 1 = **`0.4604`**.
- **Mẫu số cố định $k = 5$ (`fixed_k`):** Luôn chia cho 5 theo chuẩn IR cổ điển (trên `BK11` cho $1/5 = 0.2000$). Giá trị trung bình Track 1 = **`0.3375`** (chênh lệch đúng `0.1229` hoàn toàn do 5 truy vấn có $< 5$ ứng viên).
- Trên Track 2, do mọi truy vấn có kết quả đều đủ 5 ứng viên (`0` truy vấn `< 5`), hai định nghĩa trùng khớp tuyệt đối (`0.9810 === 0.9810` với Hybrid).

**Bảng 4.2: So sánh 4 phương pháp trên Bộ đánh giá 44 truy vấn (nguồn: `tables/table_01_rec_44q_track1_track2.csv`)**

| Nhánh kiểm thử | Phương pháp | P@5 ($\min(5,|R|)$) | P@5 ($k=5$) | Proxy NDCG@5* | Composite Util@5 | BudgetFit@5 | AmenityRec@5 | Khoảng cách TB (km) | Vi phạm đặt phòng | Độ trễ p50 (ms) |
| :--- | :--- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | :---: | ---: |
| **Track 1** *(Bookable, 16/20)* | Price-Sort | 0.4604 | 0.3375 | 0.7881 | 0.7204 | **0.7244** | 0.8233 | 377.304 | 0 | 2.838 |
| **Track 1** *(Bookable, 16/20)* | Distance-Sort | 0.4604 | 0.3375 | 0.9922 | 0.7143 | 0.6044 | **0.8633** | **296.813** | 0 | 2.830 |
| **Track 1** *(Bookable, 16/20)* | Content-Based | 0.4604 | 0.3375 | 0.9187 | 0.7286 | 0.6978 | 0.8500 | 359.921 | 0 | **2.735** |
| **Track 1** *(Bookable, 16/20)* | **Hybrid** | 0.4604 | 0.3375 | **0.9958** | **0.7300** | 0.6978 | 0.8567 | 351.236 | **0** | 3.006 |
| **Track 2** *(Reference, 21/24)* | Price-Sort | 0.8762 | 0.8762 | 0.8930 | 0.7980 | N/A | 0.8750 | 3.288 | 0 | 4.062 |
| **Track 2** *(Reference, 21/24)* | Distance-Sort | 0.8190 | 0.8190 | 0.7290 | 0.7703 | N/A | 0.6650 | **0.924** | 0 | 4.331 |
| **Track 2** *(Reference, 21/24)* | Content-Based | 0.4857 | 0.4857 | 0.4231 | 0.6414 | N/A | 0.4050 | 2.991 | 0 | **3.963** |
| **Track 2** *(Reference, 21/24)* | **Hybrid** | **0.9810** | **0.9810** | **0.9957** | **0.8282** | N/A | **0.9050** | 1.692 | **0** | 5.711 |

> *Ghi chú khoa học bắt buộc:* **`Proxy NDCG@5` KHÔNG phải là độ chính xác dự đoán (*prediction accuracy*) hay tỷ lệ nhấp (CTR) của người dùng thực.** Chỉ số này chỉ đo **mức độ nhất quán tuân thủ chính sách xếp hạng đa tiêu chí (*deterministic policy alignment*)** trong đánh giá ngoại tuyến.

![Hình 4.2: So sánh 4 phương pháp trên Bộ đánh giá 44 truy vấn](charts/chart_02_rec_44q_track1_track2_comparison.png)
*Hình 4.2: So sánh P@5 (mẫu số thực tế vs cố định k=5) và Proxy NDCG@5 trên Track 1 (Bookable) và Track 2 (Reference).*

### 4.3.2. Công bố trung thực về tính tuần hoàn Proxy (*Proxy Circularity*) & Kiểm chứng 5 Tiêu chí Độc lập (`IC-1..IC-5`)

Do BookingOne ở quy mô đồ án chưa có nhật ký click/chuyển đổi thương mại thực tế, nhãn proxy dùng chung ngưỡng phạt giá `1.5`, hàm suy giảm khoảng cách `5.0 km`, tỷ lệ tiện nghi và hàm chuẩn hóa đánh giá trung tính `0.75` với `HybridRoomRecommender`. Kiểm toán tương quan định lượng xác nhận tính tuần hoàn công thức rõ rệt giữa `HybridScore` và `composite_utility`:
- **Track 1 (76 cặp ứng viên):** Pearson $r = \mathbf{0.9516}$, Spearman $\rho = \mathbf{0.9409}$, Kendall $\tau = 0.8012$.
- **Track 2 (615 cặp ứng viên):** Pearson $r = \mathbf{0.8569}$, Spearman $\rho = \mathbf{0.8966}$, Kendall $\tau = 0.7263$.

Để đánh giá khách quan không bị tự chấm điểm, cả 4 phương pháp được kiểm chứng trên **5 tiêu chí độc lập không tuần hoàn (`IC-1..IC-5`)** không dùng chung hệ số hay độ dốc của Hybrid:
- `IC-1`: Tối thiểu hóa chi phí thuần (`Cost-Min NDCG@5`).
- `IC-2`: Độ gần địa lý dạng hàm mũ dốc $\exp(-d / 2\text{km})$ (`Prox Exp2km NDCG@5`).
- `IC-3`: Giá trị diện tích trên chi phí (`m² / 1M VNĐ` trên Track 1; `Diện tích × Sao` trên Track 2).
- `IC-4`: Hàm tiện ích gói bậc thang phi tuyến (*Non-Linear Step/Bundle Utility*).
- `IC-5`: Tỷ lệ kết quả Top-1 nằm trên **biên Pareto đa mục tiêu** (hoàn toàn không phụ thuộc trọng số).

**Bảng 4.3: Kết quả kiểm chứng khách quan trên 5 Tiêu chí Độc lập `IC-1..IC-5` (nguồn: `tables/table_02_independent_criteria_ic1_ic5.csv`)**

| Thuật toán | T1 `IC-1` (Chi phí) | T1 `IC-2` (Gần $e^{-d/2}$) | T1 `IC-3` (Diện tích/Giá) | T1 `IC-4` (Gói bậc thang Util@5) | T2 `IC-2` (Gần $e^{-d/2}$) | T2 `IC-3` (Diện tích×Sao) | T2 `IC-4` (Gói bậc thang NDCG@5) | T2 `IC-5` (Top-1 Pareto) |
| :--- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| **Price-Sort** | **1.0000** | 0.6871 | **0.9997** | 0.6843 | 0.5918 | 0.2322 | 0.8189 | 0.0952 |
| **Distance-Sort** | 0.7925 | **1.0000** | 0.7571 | 0.6944 | **1.0000** | 0.0694 | 0.6484 | 0.3333 |
| **Content-Based** | 0.8105 | 0.8377 | 0.6337 | 0.6925 | 0.5996 | **0.3610** | 0.5579 | 0.2381 |
| **Hybrid** | 0.8326 | 0.9590 | 0.6841 | **0.6960** | 0.8060 | 0.2149 | **0.8491** | **0.5714** |

**Phân tích trung thực:**
- `Price-Sort` thắng tuyệt đối ở mục tiêu giá rẻ nhất (`IC-1 = 1.0000`) và diện tích/giá trên Track 1 (`IC-3 = 0.9997`).
- `Distance-Sort` thắng tuyệt đối ở mục tiêu gần điểm đến nhất trên cả hai track (`IC-2 = 1.0000`).
- `Content-Based` dẫn đầu tiêu chí không gian × hạng sao trên Track 2 (`IC-3 = 0.3610`).
- **`Hybrid` thắng ở bài toán cân bằng đa mục tiêu:** Trên Track 2 quy mô lớn (`269` phòng), dù NDCG@5 giảm thực tế từ `0.9957` xuống **`0.8491`** (`-0.1466`) khi rời khỏi hàm proxy tuần hoàn, `Hybrid` vẫn dẫn đầu `IC-4` (`0.8491`) và đặc biệt vượt trội ở **biên Pareto không trọng số `IC-5` (`57.14%`** Top-1 tối ưu Pareto so với `33.33%` của Distance-Sort, `23.81%` của Content-Based và `9.52%` của Price-Sort).

![Hình 4.3: So sánh 4 thuật toán trên 5 tiêu chí độc lập IC-1..IC-5](charts/chart_03_ic1_to_ic5_independent_criteria.png)
*Hình 4.3: Kết quả thực nghiệm trên 5 tiêu chí độc lập không tuần hoàn (IC-1..IC-5) cho thấy rõ ưu thế riêng của từng phương pháp và thế mạnh cân bằng đa mục tiêu của Hybrid.*

### 4.3.3. Độ ổn định và phân tích độ nhạy tiên nghiệm đánh giá trung tính `0.75`

Sau khi cách ly 2 đánh giá không hợp lệ trên danh mục công khai (`DANHGIA #1` gắn với đơn đã hủy; `DANHGIA #2` gắn với đơn chưa trả phòng), cả 4 khách sạn công khai (`KS #1..#4`) đều trở về trạng thái `unrated` và nhận tiên nghiệm `rating_norm = 0.75`:
- **Độ ổn định Top-1:** `0/16` truy vấn bị đổi Top-1 (`100%` ổn định).
- **Hiệu chỉnh công bằng thứ hạng giữa/cuối:** `4/16` truy vấn (`BK03`, `BK07`, `BK14`, `BK20_HORIZON_300D`) được điều chỉnh hợp lý với trung bình Kendall $\tau = \mathbf{0.9467}$, giúp `LP #4` (`KS #3`) không còn chịu bất lợi giả tạo so với `KS #1/#4`.
- **Phân tích độ nhạy hằng số tiên nghiệm (`0.00 / 0.50 / 0.75 / 0.90`):** Khi cả 4 khách sạn đều chưa có đánh giá xác thực, thứ hạng Top-1 và toàn bộ trật tự xếp hạng trùng khớp **`16/16` (`100%`)** ở mọi mức hằng số. Việc chọn `0.75` (`3.75/5`) tránh trừng phạt khách sạn mới gia nhập khi hệ thống bắt đầu có đánh giá thật sau lưu trú.

---

## 4.4. Thực Nghiệm Học Máy Dự Đoán Giá ADR Trên Bộ Dữ Liệu Kaggle (EUR, `0 Retraining`)

### 4.4.1. Giao thức tiền xử lý & Kiểm toán chống rò rỉ dữ liệu (`0 Data Leakage`)

- **Nguồn dữ liệu:** *Hotel Booking Demand* (Antonio, de Almeida & Nunes, 2019 — hai khách sạn tại Bồ Đào Nha giai đoạn 2015–2017, đơn vị **EUR**), SHA-256 `7c2ae42a7353905ea136e5c2287f17c92c5435826598bfbb8491c6f0c7b1fc06`.
- **Làm sạch dữ liệu:** `119,390` dòng gốc (`32` cột) $\rightarrow$ **`117,181` dòng sạch** (loại `2,209` dòng giá `adr <= 0`, giá ngoại lai bất thường hoặc số khách bằng 0).
- **Chia tập theo trình tự thời gian (`chronological_70_15_15`, `random_state = 827`):**
  - **Train:** `82,026` dòng (`2015-07-01` .. `2017-02-12`)
  - **Validation:** `17,577` dòng (`2017-02-12` .. `2017-05-22`)
  - **Test Holdout:** `17,578` dòng (`2017-05-22` .. `2017-08-31`)
- **17 đặc trưng sẵn có tại thời điểm đặt phòng (*booking-time features*):** 11 biến số (`lead_time`, `arrival_date_year`, `arrival_date_day_of_month`, `stays_in_weekend_nights`, `stays_in_week_nights`, `adults`, `children`, `babies`, `is_repeated_guest`, `required_car_parking_spaces`, `total_of_special_requests`) và 6 biến phân loại (`hotel`, `arrival_date_month`, `meal`, `market_segment`, `distribution_channel`, `customer_type`).
- **Kiểm toán chống rò rỉ (`leakage_feature_overlap_count = 0`):** Loại bỏ tuyệt đối 6 cột hậu nghiệm (*post-outcome*): `reservation_status`, `reservation_status_date`, `is_canceled`, `assigned_room_type`, `booking_changes`, `days_in_waiting_list`. Toàn bộ bộ tiền xử lý `ColumnTransformer` (điền thiếu median/mode + `OneHotEncoder`) chỉ `fit` duy nhất trên tập Train.

### 4.4.2. So sánh kết quả 4 mô hình trên tập Test Holdout

**Bảng 4.4: Kết quả thực nghiệm 4 mô hình dự đoán ADR (EUR) (nguồn: `bc162_ml_benchmark.json` / `tables/table_03_ml_eur_benchmark_bc162.csv`, khớp 100% mô hình lưu đĩa `adr_xgboost_bc162.joblib`)**

| Mô hình | Train (s) | Val MAE (EUR) | Val R² | Test MAE (EUR) | Test MAE 95% CI | Test RMSE (EUR) | Test R² | Test MAPE (%) | Suy luận (ms/dòng) | Train–Test R² Gap |
| :--- | ---: | ---: | ---: | ---: | :---: | ---: | ---: | ---: | ---: | ---: |
| **DummyRegressor (Mean)** | **0.4890** | 30.4775 | -0.0220 | 51.4849 | [50.7682, 52.1002] | 69.6898 | -0.7834 | 34.03 | **0.0095** | 0.7834 |
| **Random Forest (80 trees, d=20)** | 9.4250 | 20.1468 | 0.5099 | 26.9498 | [26.6212, 27.2835] | 34.9871 | 0.5505 | 22.34 | 0.0393 | 0.3818 |
| **HistGradientBoosting (180, lr=0.07)** | 6.5635 | **19.2659** | **0.5523** | 26.4039 | [26.0819, 26.6928] | 34.1783 | 0.5710 | 21.02 | 0.0196 | 0.2589 |
| **XGBoost (hist, 180, d=6)** | 1.6981 | 19.2702 | 0.5488 | **26.0158** | [25.6945, 26.2944] | **33.7573** | **0.5815** | **20.45** | 0.0103 | **0.2520** |

![Hình 4.4: So sánh 4 mô hình Học máy trên bộ dữ liệu Kaggle EUR](charts/chart_04_ml_eur_benchmark_mae_rmse_r2.png)
*Hình 4.4: So sánh sai số Test MAE/RMSE (EUR) và hệ số xác định R² (Validation vs Test Holdout) của 4 mô hình học máy.*

### 4.4.3. Phân tích trung thực & Giới hạn miền dữ liệu Châu Âu

1. **XGBoost dẫn đầu tập Test Holdout:** Đạt `MAE = 26.0158 EUR`, `RMSE = 33.7573 EUR`, `R² = 0.5815` (giảm `49.47%` MAE so với `DummyRegressor`), tốc độ huấn luyện (`1.6981 s`) và suy luận (`0.0103 ms/dòng`) nhanh nhất trong 3 mô hình ML thực sự, đồng thời có mức chênh lệch Train–Test nhỏ nhất (`0.2520`).
2. **Không diễn giải quá đà:** `DummyRegressor` vẫn nhanh nhất tổng thể (`0.4890 s` / `0.0095 ms/dòng`), còn trên tập Validation, `HistGradientBoosting` nhỉnh hơn `XGBoost` rất nhẹ (`19.2659` so với `19.2702 EUR`).
3. **Dịch chuyển mùa vụ & Lưu ý trùng lặp:** Tập Test rơi vào mùa cao điểm hè châu Âu (tháng 5–8/2017) nên sai số mọi mô hình đều tăng so với Validation (tháng 2–5/2017); ngoài ra tập gốc Kaggle không có `booking_id` nên chứa `40,165` dòng trùng hoàn toàn (được giữ nguyên theo chuẩn công bố và ghi nhận minh bạch).
4. **Ranh giới ứng dụng tuyệt đối (`usable_for_vnd_checkout = false`):** Mô hình EUR trên dữ liệu Bồ Đào Nha 2015–2017 **chỉ phục vụ nghiên cứu học thuật**, tuyệt đối không quy đổi tỷ giá hay dùng để báo giá Checkout VNĐ.

---

## 4.5. Giới Hạn Dự Đoán Giá VNĐ (`CHUA_DU_DU_LIEU`) & Bảo Vệ Chống Thổi Phồng

### 4.5.1. Đối soát số học bảng `GIA_PHONG` (`2,332` vs `2,202` vs `2,190` vs `2,196` vs `6`)

Một bẫy phổ biến trong các bài toán học máy trên cơ sở dữ liệu vận hành là xem số dòng lịch giá định kỳ như các mẫu huấn luyện độc lập. Kiểm toán trực tiếp (chỉ-đọc) trên bảng `GIA_PHONG` ngày `2026-12-05` chứng minh rõ ràng cơ cấu dữ liệu thực tế:

$$2{,}332 \text{ (toàn bảng)} = 2{,}202 \text{ (công khai KS \#1..\#4)} + 130 \text{ (Demo ẩn An\_Danh\_Muc\_Chinh = 1)}$$
$$2{,}202 \text{ (công khai)} = 2{,}190 \text{ (365 ngày tương lai} \times 6\text{ LP)} + 12 \text{ (2 mốc lịch sử} \times 6\text{ LP)}$$
$$2{,}202 \text{ (công khai)} = \mathbf{6} \text{ (điểm giá gốc độc lập)} + \mathbf{2{,}196} \text{ (dòng lặp lịch phẳng bị loại trừ)}$$

Vì mỗi loại phòng `LP #1..#6` chỉ có đúng `1` mức giá nền cố định lặp lại giống hệt nhau qua `367` mốc ngày (tỷ lệ thổi phồng `flat_schedule_inflation_ratio = 367.0×`), **365 ngày lịch cuốn tương lai hoàn toàn KHÔNG phải 2,190 quan sát thống kê độc lập**. Nếu huấn luyện hồi quy trên 2,202 dòng lặp phẳng này, mô hình sẽ học thuộc lòng 6 hằng số giá và tạo ra chỉ số $R^2 \approx 0.99$ giả tạo (*data inflation*).

### 4.5.2. Bốn Cổng Sẵn Sàng ML VNĐ (`GET /api/price-model-status`) & Tách biệt Giá Checkout

**Bảng 4.5: Kiểm chứng 4 Cổng Sẵn Sàng ML Giá VNĐ (nguồn: `tables/table_04_vnd_readiness_and_gia_phong_reconciliation.csv`)**

| Cổng sẵn sàng ML VNĐ | Ngưỡng tối thiểu | Giá trị thực tế hiện tại | Mức đạt | Trạng thái |
| :--- | ---: | ---: | ---: | :---: |
| **Cổng 1:** Số điểm giá độc lập không phải Demo | $\ge 200$ | **6** (loại 2,196 lặp phẳng & 130 Demo) | 3.0% | Chưa đạt |
| **Cổng 2:** Số khách sạn công khai (`An_Danh_Muc_Chinh = 0`) có giá | $\ge 20$ | **4** khách sạn / 6 loại phòng | 20.0% | Chưa đạt |
| **Cổng 3:** Số mốc ngày có biến động giá thực tế (mùa vụ / cuối tuần) | $\ge 12$ | **0** / 367 mốc ngày | 0.0% | Chưa đạt |
| **Cổng 4:** Số đơn đặt phòng thương mại đã xác minh thanh toán | $\ge 10$ | **0** đơn (`0 đ`; tách 1 nội bộ `#2`, 2 Sandbox `#427/#429`, 77 Demo) | 0.0% | Chưa đạt |

![Hình 4.5: Cổng sẵn sàng ML VNĐ và phân rã chống thổi phồng GIA_PHONG](charts/chart_05_vnd_readiness_anti_inflation.png)
*Hình 4.5: Phân rã dữ liệu bảng GIA_PHONG (trái, thang log10 làm rõ tỷ lệ lặp phẳng 367×) và kết quả kiểm tra 4 Cổng Sẵn Sàng ML VNĐ (phải, 0/4 cổng đạt → CHUA_DU_DU_LIEU).*

**Kết luận thiết kế tách biệt:** Hệ thống chủ động trả về `readiness = "CHUA_DU_DU_LIEU"`, `model_ready = false`, và giữ nguyên cơ chế **`checkout_price_source = "mysql_gia_phong"`** — toàn bộ giá bán hiển thị và tính tiền tại Checkout BookingOne **chỉ đọc trực tiếp từ bảng `ql_datphongkhachsan.GIA_PHONG`**, tách biệt hoàn toàn với mô hình benchmark học thuật EUR.

---

## 4.6. Tổng Kết Chương & Hướng Phát Triển

Chương 4 đã trình bày đầy đủ kiến trúc tích hợp PHP – Flask `:5000` (`bookingone_ai_ro`), công thức toán học và ví dụ tính toán tay kiểm chứng được trên 6 loại phòng công khai, kết quả thực nghiệm hệ tư vấn trên 44 truy vấn (`0` vi phạm khả năng đặt phòng, `Hybrid` dẫn đầu cân bằng đa mục tiêu `IC-4 = 0.8491` và biên Pareto `IC-5 = 57.14%`), thực nghiệm học máy dự đoán ADR trên Kaggle (`XGBoost` đạt `MAE 26.0158 EUR, R² 0.5815`, `0 leakage`), cùng cổng bảo vệ trung thực `CHUA_DU_DU_LIEU` cho bài toán giá VNĐ. Trong giai đoạn thương mại hóa tiếp theo khi tích lũy đủ dữ liệu vượt 4 cổng sẵn sàng, hệ thống có thể mở rộng sang dự đoán giá động VNĐ theo mùa vụ, kết hợp lọc cộng tác (*Collaborative Filtering*) / học xếp hạng (*Learning-to-Rank*) từ hành vi nhấp và đặt phòng thực, và kiểm chứng bằng thử nghiệm A/B trực tuyến.
