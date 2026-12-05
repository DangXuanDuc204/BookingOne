# DÀN Ý SLIDE & LỜI THUYẾT TRÌNH (SPEAKER NOTES) — BOOKINGONE (BC168)

> **Tệp trình chiếu:** [`BookingOne_Slide_Bao_Ve_BC168.pptx`](./BookingOne_Slide_Bao_Ve_BC168.pptx) (`15` slide chuẩn 16:9 `13.333 × 7.5 in`, `12` hình ảnh/biểu đồ nhúng có kiểm duyệt `0` PII)  
> **Thời lượng trình bày slide mục tiêu:** `8 – 10 phút` (trước khi chuyển sang `10 – 12 phút` Demo trực tiếp theo [`DEMO_SCRIPT_BC168.md`](../08_demo_and_questions/DEMO_SCRIPT_BC168.md))  
> **Sinh viên thực hiện:** Đặng Xuân Đức (`MSSV: 2224802010667`, Lớp `D22CNTT04`) | **GVHD:** Dương Thị Kim Chi | **Đơn vị:** Viện Công nghệ số, Trường Đại học Thủ Dầu Một  
> **Cam kết bảo mật:** `0` số điện thoại cá nhân, `0` mật khẩu, `0` bí mật cấu hình.

---

## Bảng Điều Phối Thời Gian 15 Slide

| Slide | Tiêu đề | Hình ảnh / Biểu đồ nhúng | Thời lượng dự kiến |
| :-: | :--- | :--- | :-: |
| 1 | Trang bìa — BookingOne | Bố cục bìa học thuật Navy/Teal | 0:30 |
| 2 | Bối cảnh, Mục tiêu & Đối chiếu Đề cương (`42` RTM) | 4 thẻ KPI (`27/7/5/3`) | 0:40 |
| 3 | Kiến trúc Hệ thống & Công nghệ Triển khai | `arch_01_system_deployment.png` | 0:40 |
| 4 | 4 Vai trò Nghiệp vụ & Cơ chế Phân quyền RBAC | `uc_01_system_overview.png` | 0:40 |
| 5 | Thiết kế CSDL `ql_datphongkhachsan` (`60` bảng + `3` views) | `erd_00_system_overview.png` | 0:40 |
| 6 | Nghiệp vụ Trọng tâm: `FOR UPDATE` & VNPAY IPN Guard | `seq_06_vnpay_sandbox_ipn_late_guard.png` | 0:45 |
| 7 | Tự động hóa: Rolling Calendar 365 ngày & Expired Holds `PT5M` | 3 thẻ KPI (`365d`, `1,136/1,136`, `paid_immune=1`) | 0:40 |
| 8 | Thiết kế AI Gợi ý Phòng Hybrid + `#96` + Fail-Closed `403` | `chart_01_hybrid_weights_and_pipeline.png` | 0:45 |
| 9 | Thực nghiệm AI Gợi ý: 44 Truy vấn & `IC-1..IC-5` | `chart_03_ic1_to_ic5_independent_criteria.png` | 0:45 |
| 10 | Dự báo Giá: Kaggle EUR Benchmark vs VNĐ `CHUA_DU_DU_LIEU` | `chart_04_ml_eur_benchmark...` + `chart_05_vnd_readiness...` | 0:45 |
| 11 | Gia cố Bảo mật, Phân quyền & Khắc phục `OBS-02` | Thẻ bảo mật + `OBS-02` + Rollback 5 cấp | 0:40 |
| 12 | Minh họa Giao diện Thực tế 4 Vai trò | 4 ảnh chụp UI thực tế sạch PII (`09`, `07`, `05`, `01`) | 0:30 |
| 13 | Kết quả Kiểm thử & Đối soát Độc lập | 4 thẻ KPI (`177/177`, `49/49`, `32/32`, `0 Lỗi`) | 0:40 |
| 14 | Hạn chế Trung thực & Ranh giới Bảo vệ vs Thương mại | 2 huy hiệu (`0/17` vs `10/17` blockers) | 0:40 |
| 15 | Kết luận, Tiến độ Trọng số (`90.50%`) & Hướng Phát triển | 4 thẻ KPI (`87.50%`, `96.25%`, `100%`, `90.50%`) | 0:40 |
| | **TỔNG THỜI LƯỢNG TRÌNH BÀY SLIDE** | **12 hình ảnh / biểu đồ nhúng** | **~9:40** |

---

## Chi Tiết Nội Dung & Lời Thuyết Trình Từng Slide (Đồng bộ 100% với PPTX Notes)

### Slide 1 — Trang bìa
- **Điểm nhấn hiển thị:** Trường Đại học Thủ Dầu Một — Viện Công nghệ số; Tên đề tài *BookingOne — Xây dựng website đặt phòng khách sạn trực tuyến tích hợp hệ tư vấn gợi ý chọn phòng và đặt dịch vụ*; SV Đặng Xuân Đức (`2224802010667`, `D22CNTT04`); GVHD Dương Thị Kim Chi; 4 thông số nổi bật (`4 Vai trò`, `60 Bảng + 3 Views`, `AI Hybrid + ML`, `90.50% Tiến độ`).
- **Speaker Notes:**
  > Kính chào Quý Thầy Cô Hội đồng bảo vệ Khóa luận Tốt nghiệp. Em là Đặng Xuân Đức, lớp D22CNTT04, Viện Công nghệ số, Trường Đại học Thủ Dầu Một. Hôm nay em xin trình bày đề tài BookingOne — xây dựng website đặt phòng khách sạn trực tuyến tích hợp hệ tư vấn gợi ý chọn phòng và đặt dịch vụ, dưới sự hướng dẫn của cô Dương Thị Kim Chi. Toàn bộ số liệu trong bài trình bày đều được trích xuất trực tiếp từ mã nguồn, CSDL và kết quả kiểm thử độc lập phiên bản BC168.

### Slide 2 — Bối cảnh, Mục tiêu & Đối chiếu Đề cương (`42` Yêu cầu RTM)
- **Điểm nhấn hiển thị:** `27 MET_FULL`, `7 MET_WITH_SUBSTITUTION`, `5 MET_LOCAL_SANDBOX`, `3 PARTIAL_DATA_LIMITED`; 3 điểm thay thế kỹ thuật minh bạch (Native PHP + PDO, MapLibre + OpenFreeMap + Nominatim + Haversine, tách ML EUR với Checkout VNĐ).
- **Speaker Notes:**
  > Slide 2 đối chiếu trực tiếp 42 yêu cầu trong Ma trận truy vết RTM_BC168 gồm 37 yêu cầu bắt buộc từ đề cương và 5 hạng mục mở rộng vượt đề cương. Trong đó có 27 yêu cầu đạt MET_FULL, 7 yêu cầu đạt MET_WITH_SUBSTITUTION với 3 thay thế kỹ thuật hoàn toàn minh bạch: PHP thuần + PDO, bộ bản đồ mã nguồn mở MapLibre + Haversine thay Google Maps có phí, và tách biệt rõ benchmark học máy EUR với giá Checkout VNĐ. 5 yêu cầu chạy chuẩn ở môi trường Local Sandbox (VNPAY, Google OAuth, SMTP) và 3 yêu cầu trung thực ghi nhận giới hạn dữ liệu ML VNĐ.

### Slide 3 — Kiến trúc Hệ thống & Công nghệ Triển khai
- **Điểm nhấn hiển thị:** Sơ đồ `arch_01_system_deployment.png`; 3 tầng Apache/PHP `:80` (`bookingone_app`), Flask AI `:5000` (`bookingone_ai_ro`), MariaDB `:3306` (`ql_datphongkhachsan`), Windows Task Scheduler và các dịch vụ ngoài.
- **Speaker Notes:**
  > Kiến trúc hệ thống BookingOne tách thành 3 tầng rõ ràng. Tầng Web chạy trên Apache cổng 80 bằng PHP 8.0.30 và PDO, kết nối CSDL qua tài khoản nghiệp vụ bookingone_app. Tầng dịch vụ AI chạy độc lập bằng Python 3.13 và Flask trên 127.0.0.1 cổng 5000, chỉ được cấp tài khoản đọc bookingone_ai_ro nên tuyệt đối không thể ghi đè dữ liệu giao dịch. Cả hai cùng kết nối MariaDB 10.4.32 cổng 3306 và đồng bộ múi giờ +07:00, đi kèm 2 tác vụ nền Windows Task Scheduler.

### Slide 4 — 4 Vai trò Nghiệp vụ & Cơ chế Phân quyền RBAC
- **Điểm nhấn hiển thị:** Sơ đồ `uc_01_system_overview.png`; `customer` (40+ tuyến), `hotel_admin` (13 tuyến, scoped theo `PHANCONG_ADMIN_KHACHSAN`), `operator` (12 tuyến), `admin` (23 tuyến); `70/70` RBAC probes PASS.
- **Speaker Notes:**
  > Hệ thống phân quyền RBAC chặt chẽ cho 4 vai trò nghiệp vụ. Khách hàng thao tác ở cổng công khai và bị chặn 403 toàn bộ khu vực quản trị. Hotel Admin chỉ được phép quản lý đúng các khách sạn được gán trong bảng PHANCONG_ADMIN_KHACHSAN. Operator vận hành kiểm duyệt, tư vấn, hỗ trợ đơn, hoàn tiền và hoa hồng nhưng bị chặn khỏi quản lý người dùng và danh mục lõi. Admin Tổng có toàn quyền giám sát 6 phạm vi tài chính và xuất báo cáo.

### Slide 5 — Thiết kế Cơ sở Dữ liệu `ql_datphongkhachsan`
- **Điểm nhấn hiển thị:** Sơ đồ `erd_00_system_overview.png`; `60 BASE TABLEs` (`39 Core + 21 Audit/Ops`), `3 VIEWs`, `74` FKs vật lý, `204` indexes, `40,074` bản ghi sống; giải thích rõ `35` bảng (BC166) vs `60` bảng (BC167/BC168).
- **Speaker Notes:**
  > CSDL ql_datphongkhachsan chạy trên MariaDB 10.4.32 InnoDB với 60 bảng cơ sở gồm 39 bảng nghiệp vụ lõi và 21 bảng nhật ký kiểm toán, lịch sử và bảo mật, cùng 3 SQL Views và 74 khóa ngoại vật lý. Một điểm em xin làm rõ luôn: đợt BC166 từng nhắc con số 35 bảng là tập con bảng lõi để lấy SHA-256 fingerprint, còn toàn bộ lược đồ vật lý trong information_schema là đúng 60 bảng và 3 views. Các bảng giao dịch lõi dùng 74 FK vật lý để cưỡng chế toàn vẹn, còn các bảng audit dùng liên kết logic để không bị mất dấu vết kiểm toán.

### Slide 6 — Nghiệp vụ Trọng tâm: Chống Overbooking & VNPAY IPN Guard
- **Điểm nhấn hiển thị:** Sơ đồ `seq_06_vnpay_sandbox_ipn_late_guard.png`; `SELECT ... FOR UPDATE`, giữ chỗ 15 phút, VNPAY HMAC-SHA512 + IPN idempotent (`RspCode=02`) + chốt chặn Callback muộn `Criterion 9`, `VNPAY_ALLOW_PRODUCTION=0`.
- **Speaker Notes:**
  > Trong nghiệp vụ đặt phòng trực tuyến, hai rủi ro lớn nhất là bán vượt tồn phòng khi có nhiều người đặt đồng thời và sai lệch trạng thái khi cổng thanh toán phản hồi muộn. BookingOne giải quyết bài toán đầu tiên bằng giao dịch nguyên tử kết hợp khóa bi quan SELECT FOR UPDATE trên từng đêm trong bảng PHONG_TON. Với thanh toán VNPAY Sandbox, hệ thống xác thực HMAC-SHA512, xử lý IPN idempotent trả mã 02 khi lặp, và đặc biệt là chốt chặn Criterion 9 không phục sinh đơn đã bị hủy giữ chỗ nếu callback đến trễ.

### Slide 7 — Tự động hóa Vận hành: Rolling Calendar & Giải phóng Giữ phòng
- **Điểm nhấn hiển thị:** `365 ngày` (`2026-12-05..2027-12-04`), `1,136/1,136` lượt `COMPLETED` (`0` lỗi), `paid_immune = 1`, `LIVE_APPLY_NOOP` và khóa tương tranh `GET_LOCK`.
- **Speaker Notes:**
  > Để hệ thống vận hành bền bỉ không cần thao tác thủ công, em triển khai hai tác vụ nền trên Windows Task Scheduler chạy ở chế độ --apply có khóa GET_LOCK. Tác vụ Rolling Calendar đảm bảo 6 loại phòng công khai luôn có đủ 365 ngày giá và tồn phòng; hiện trạng LIVE_APPLY_NOOP cho thấy lịch đã phủ kín nên script tự nhận biết và không chèn thừa. Tác vụ Release Expired Holds chạy mỗi 5 phút, đã ghi nhận 1,136/1,136 lượt chạy thành công không lỗi và luôn bảo vệ tuyệt đối các đơn đã cọc hoặc thanh toán.

### Slide 8 — Thiết kế AI Gợi ý Phòng Hybrid & Bảo vệ Sức chứa `#96`
- **Điểm nhấn hiển thị:** Biểu đồ `chart_01_hybrid_weights_and_pipeline.png`; công thức `0.40/0.25/0.20/0.15`, tái phân bổ `0.50/0.3125/0.1875`, công thức trừ quỹ luân chuyển `#96` hai chiều và cổng fail-closed HTTP `403`.
- **Speaker Notes:**
  > Hệ tư vấn gợi ý phòng sử dụng kiến trúc Hybrid kết hợp 4 thành phần đã chuẩn hóa về đoạn [0, 1] với trọng số 0.40 Content-Based Cosine, 0.25 PriceScore, 0.20 DistanceScore theo Haversine và 0.15 AmenityScore. Khi thiếu tọa độ mục tiêu, hệ thống không bịa điểm khoảng cách mà tái phân bổ trọng số về 0.50, 0.3125 và 0.1875. Đặc biệt, cả PHP và Flask AI đều đồng bộ công thức trừ quỹ luân chuyển trả phòng muộn #96 hai chiều và khóa fail-closed HTTP 403 đối với tham số nội bộ exclude_booking_id.

### Slide 9 — Thực nghiệm AI Gợi ý: 44 Truy vấn & 5 Tiêu chí Độc lập `IC-1..IC-5`
- **Điểm nhấn hiển thị:** Biểu đồ `chart_03_ic1_to_ic5_independent_criteria.png`; `0` vi phạm khả năng đặt phòng, độ trễ p50 `3.0–5.7 ms`, công bố trung thực `Proxy NDCG@5` (`r = 0.9516`) là policy alignment, và kết quả `IC-4 = 0.8491` / `IC-5 = 57.14%` biên Pareto.
- **Speaker Notes:**
  > Trên bộ đánh giá ngoại tuyến 44 truy vấn, hệ thống đạt 0 vi phạm khả năng đặt phòng với độ trễ chỉ 3 đến 5.7 mili-giây. Điểm quan trọng về liêm chính khoa học: em công bố rõ Proxy NDCG@5 gần 0.996 chỉ phản ánh mức độ tuân thủ chính sách xếp hạng vì có tương quan công thức r = 0.9516, tuyệt đối không gọi đó là độ chính xác dự báo. Khi kiểm chứng lại bằng 5 tiêu chí độc lập IC-1 đến IC-5 không dùng chung trọng số, mỗi thuật toán đơn tiêu chí đều thắng ở mục tiêu riêng, còn Hybrid chứng minh rõ giá trị ở bài toán cân bằng đa mục tiêu với 57.14% Top-1 nằm trên biên Pareto.

### Slide 10 — Dự báo Giá: Kaggle EUR Benchmark vs Cổng VNĐ `CHUA_DU_DU_LIEU`
- **Điểm nhấn hiển thị:** Biểu đồ `chart_04_ml_eur_benchmark_mae_rmse_r2.png` + `chart_05_vnd_readiness_anti_inflation.png`; XGBoost `MAE 26.02 EUR / R² 0.5815` (`0 leakage`); chống thổi phồng `367×` (`2,202` -> `6` điểm giá gốc) -> `CHUA_DU_DU_LIEU`.
- **Speaker Notes:**
  > Về bài toán dự báo giá phòng, em thực nghiệm trên bộ dữ liệu Kaggle Hotel Booking Demand (117,181 dòng sạch, chia theo trình tự thời gian, loại 6 cột rò rỉ hậu nghiệm). Mô hình XGBoost đạt kết quả tốt nhất trên tập Test với MAE 26.02 EUR và R² 0.5815, giảm gần một nửa sai số so với DummyRegressor. Tuy nhiên, với dữ liệu VNĐ trong BookingOne, bảng GIA_PHONG có 2,202 dòng công khai nhưng thực chất là 6 mức giá nền lặp phẳng 367 ngày. Để không tạo ra R² giả 0.99, cổng chất lượng chủ động trả về CHUA_DU_DU_LIEU và luôn dùng giá thực MySQL GIA_PHONG tại Checkout.

### Slide 11 — Gia cố Bảo mật, Phân quyền & Khắc phục `OBS-02`
- **Điểm nhấn hiển thị:** `bcrypt 14/14`, `bookingone_app` + `bookingone_ai_ro`, cấu hình ngoài webroot + NTFS ACL `3` principals, khắc phục `OBS-02` (`research_snapshot 103` vs `live_runtime_stats 102`, `49/49 pytest`), kế hoạch Rollback `5` cấp.
- **Speaker Notes:**
  > Về bảo mật, hệ thống đã chuyển 100% 14 tài khoản sang băm bcrypt và bỏ hoàn toàn fallback mật khẩu rõ, tách hai tài khoản DB đặc quyền tối thiểu là bookingone_app và bookingone_ai_ro, đưa cấu hình bí mật ra ngoài webroot và siết NTFS ACL chỉ cho 3 chủ thể quản trị máy. Trong đợt BC168, em cũng đã xử lý dứt điểm quan sát OBS-02 tại endpoint /api/price-model-status bằng cách tách rõ research_snapshot 103 và live_runtime_stats 102 truy vấn trực tiếp từ MariaDB, nâng bộ kiểm thử AI lên 49/49 pytest PASS.

### Slide 12 — Minh họa Giao diện Thực tế 4 Vai trò Nghiệp vụ
- **Điểm nhấn hiển thị:** 4 ảnh chụp màn hình sạch PII (`09_customer_homepage_sanity.png`, `07_hotel_admin_dashboard_ks2.png`, `05_operator_dashboard_post_bc167.png`, `01_admin_tong_dashboard_desktop.png`).
- **Speaker Notes:**
  > Slide 12 minh họa giao diện thực tế của cả 4 không gian làm việc trong BookingOne đã được chụp kiểm chứng và lọc sạch 100% thông tin định danh cá nhân. Từ giao diện tìm kiếm hiện đại của khách hàng, dashboard cô lập dữ liệu cho chủ khách sạn, trung tâm cảnh báo vận hành của nhân viên điều phối, cho tới dashboard tổng hợp 6 phạm vi tài chính của quản trị viên tổng. Ngay sau phần trình bày slide, em sẽ thực hiện demo trực tiếp trên hệ thống sống.

### Slide 13 — Kết quả Kiểm thử & Đối soát Độc lập
- **Điểm nhấn hiển thị:** `177/177` BC167 (đã gồm `47 pytest`, không cộng gộp), `49/49 pytest` BC168, `32/32` bất biến, `6/6` phạm vi & `18/18` file xuất, `14/14` đối soát hồ sơ, `0` lỗi bảo mật nghiêm trọng.
- **Speaker Notes:**
  > Slide 13 tổng hợp kết quả kiểm thử và đối soát độc lập với nguyên tắc không cộng gộp trùng lặp. Bộ hồi quy 177/177 PASS ở BC167 đã bao gồm 47 bài pytest AI; sang BC168 em bổ sung thêm 2 bài test cho OBS-02 nâng bộ pytest lên 49/49 PASS, không cộng thành 226. Ngoài ra, 32/32 bất biến tài chính và tồn phòng, 6/6 phạm vi hiển thị và 18/18 file xuất đều khớp 100%, và dấu vân tay SHA-256 của 60 bảng được bảo toàn tuyệt đối.

### Slide 14 — Hạn chế Trung thực & Ranh giới Bảo vệ vs Thương mại
- **Điểm nhấn hiển thị:** Hai cột đối sánh rõ `READY_FOR_THESIS_DEFENSE_WITH_DOCUMENTED_LOCAL_LIMITATIONS` (`0/17` blockers) vs `COMMERCIAL_GOLIVE_BLOCKED` (`10/17` blockers); `OA-07` `#3/#4`, `VND CHUA_DU_DU_LIEU`, Local Sandbox.
- **Speaker Notes:**
  > Một điểm quan trọng trong phương pháp làm việc của em là tách bạch hoàn toàn giữa ranh giới bảo vệ đồ án tốt nghiệp và điều kiện mở bán thương mại. Ở phạm vi bảo vệ đồ án, hệ thống đạt 0/17 hạng mục chặn, toàn bộ nghiệp vụ, AI, bảo mật và tự động hóa đã hoạt động ổn định và có bằng chứng. Ở phạm vi thương mại hóa, hệ thống chủ động giữ trạng thái COMMERCIAL_GOLIVE_BLOCKED với 10 điều kiện pháp lý, thanh toán thật, hạ tầng HTTPS và dữ liệu ML VNĐ cần hoàn thiện trước khi mở bán công khai.

### Slide 15 — Kết luận, Tiến độ Trọng số & Hướng Phát triển
- **Điểm nhấn hiển thị:** 4 KPI (`87.50%` Phần mềm, `96.25%` Hồ sơ, `100%` Slide/Demo/Q&A, `90.50%` Tổng tiến độ so với `65.00%` trước BC168); lộ trình 4 giai đoạn sau tốt nghiệp; lời cảm ơn Hội đồng.
- **Speaker Notes:**
  > Tóm lại, sau đợt chuẩn hóa BC168, tổng tiến độ hoàn thiện đồ án có trọng số đạt 90.50%, tăng 25.50% so với mốc 65.00% trước đó. Em chủ động giữ mức 90.50% thay vì thổi phồng 100% vì bản thảo khóa luận đang ở mốc 75% chờ rà soát học thuật và mô hình giá VNĐ giữ trạng thái chưa đủ dữ liệu. Em xin trân trọng cảm ơn Quý Thầy Cô Hội đồng đã lắng nghe. Sau đây em xin phép chuyển sang phần demo trực tiếp hệ thống BookingOne và đón nhận câu hỏi phản biện từ Hội đồng.
