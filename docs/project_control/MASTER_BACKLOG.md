# MASTER BACKLOG — BOOKINGONE AUTONOMOUS PROJECT DIRECTOR
- Cập nhật: `2026-12-05T22:49:26+07:00` | Baseline: `main@1d58701` | Đã loại bỏ trùng lặp đối chiếu với `277/277` báo cáo (`DO_NOT_REPEAT.md`).

| ID | Ưu tiên | Trạng thái | Worker phụ trách | Mô tả & Giá trị người dùng |
|---|---|---|---|---|
| `T-AI-01` | **P1** | `ACCEPTED` | `dev-ai-radius-fix` | Sửa lỗi hậu lọc radius_km trong /api/recommendations trả status ok & message sai khi danh sách rỗng |
| `T-SRCH-01` | **P1** | `ACCEPTED` | `dev-search-title-ux` | Sửa 3 lỗi thực tế trên tim-kiem.php: sort gia_tang đẩy KS chưa có giá lên trước, lệch bộ đếm lọc, phân trang mượt |
| `T-UI-01` | **P2** | `ACCEPTED` | `dev-search-title-ux` | Khắc phục lỗi trùng hậu tố <title> "– BookingOne – BookingOne" trên toàn website |
| `T-UI-02` | **P2** | `ACCEPTED` | `dev-search-title-ux + dev-detail-map-forms` | Sửa lỗi UX/Copy thực tế trên Trang chủ, Chi tiết khách sạn & Đăng nhập (tuổi trẻ em, Google Maps copy, sticky nav/scroll-spy/mobile clip, giờ 14:00:00, dịch vụ đi kèm, label lồng nhau) |
| `T-MAP-01` | **P2** | `ACCEPTED` | `dev-detail-map-forms` | Bổ sung OSM raster fallback & thông báo lỗi cho destination-map-picker.php khi OpenFreeMap lỗi |
| `T-UX-03` | **P2** | `ACCEPTED` | `dev-detail-map-forms` | Bổ sung khóa chống bấm gửi kép (double-submit guard + trạng thái loading) cho 4 biểu mẫu giao dịch khách hàng |
| `T-PERF-01` | **P2** | `ACCEPTED` | `dev-perf-hygiene` | Tối ưu 124 ảnh cục bộ quá khổ >1.5MB (tổng 448.35MB, tối đa 9.98MB/ảnh) & dọn tệp rác/0-byte trong webroot |

## Chi tiết kiểm tra chống trùng lặp & Bằng chứng hiện tại

### T-AI-01 — Sửa lỗi hậu lọc radius_km trong /api/recommendations trả status ok & message sai khi danh sách rỗng (`P1` / `ACCEPTED`)
- **historical_references:** BC82, BC149, BC164, BC168 (OBS-02)
- **duplicate_check:** `NEW_DEFECT_NOT_IN_HISTORY (chưa từng sửa trong BC1–BC168)`
- **current_problem_evidence:** Live test POST /api/recommendations với tọa độ xa (48.8566, 2.3522, radius_km=10) trả recommendations=[] nhưng vẫn status_code="ok" và message="Đã gợi ý 5/6 loại phòng theo mô hình Hybrid." (api_goi_y.py:1095-1104).
- **reason_for_reopening:** Lỗi thực tế mới phát hiện ở Giai đoạn 1 khảo sát API sống.
- **expected_user_value:** Khách hàng lọc bán kính nhận thông báo trung thực thay vì thông báo có 5 gợi ý nhưng danh sách trống.
- **affected_modules:** BookingOne_AI/src/api_goi_y.py, BookingOne_AI/tests/test_bc165_ai_suite.py

### T-SRCH-01 — Sửa 3 lỗi thực tế trên tim-kiem.php: sort gia_tang đẩy KS chưa có giá lên trước, lệch bộ đếm lọc, phân trang mượt (`P1` / `ACCEPTED`)
- **historical_references:** BC88, BC135, BC146
- **duplicate_check:** `NEW_LIVE_BROWSER_DEFECT (phát hiện trực tiếp qua Chrome Giai đoạn 1)`
- **current_problem_evidence:** Chrome kiểm tra sống: (1) sort=gia_tang xếp KS "Giá cần xác nhận" trước 4 KS có giá thật 429.030đ; (2) lọc max_price=1000000 ra 126 KS nhưng ghi "(4 có phòng xác minh · 125 Cần xác nhận)" (4+125=129); (3) dựng cả 129 thẻ trên 1 trang dài, ?co_the_dat=1 chưa alias về ?dat_ngay=1.
- **reason_for_reopening:** Lỗi nghiệp vụ tìm kiếm và UX thực tế khi khách dùng website.
- **expected_user_value:** Sắp xếp giá tăng dần hiển thị đúng phòng giá thấp trước, số đếm khớp 100% kết quả lọc, tải trang gọn nhẹ mà bản đồ vẫn đủ toàn bộ kết quả.
- **affected_modules:** booking_khach_san/tim-kiem.php

### T-UI-01 — Khắc phục lỗi trùng hậu tố <title> "– BookingOne – BookingOne" trên toàn website (`P2` / `ACCEPTED`)
- **historical_references:** BC86, BC135
- **duplicate_check:** `NEW_LIVE_BROWSER_DEFECT`
- **current_problem_evidence:** Chrome kiểm tra sống: includes/header.php luôn nối " – BookingOne" kể cả khi $pageTitle đã chứa "BookingOne" → hiển thị "Tìm kiếm khách sạn – BookingOne – BookingOne".
- **reason_for_reopening:** Lỗi hiển thị tiêu đề tab trình duyệt toàn hệ thống.
- **expected_user_value:** Tiêu đề trình duyệt và SEO sạch, chuyên nghiệp trên toàn bộ trang.
- **affected_modules:** booking_khach_san/includes/header.php

### T-UI-02 — Sửa lỗi UX/Copy thực tế trên Trang chủ, Chi tiết khách sạn & Đăng nhập (tuổi trẻ em, Google Maps copy, sticky nav/scroll-spy/mobile clip, giờ 14:00:00, dịch vụ đi kèm, label lồng nhau) (`P2` / `ACCEPTED`)
- **historical_references:** BC88, BC105, BC141
- **duplicate_check:** `NEW_LIVE_BROWSER_DEFECT`
- **current_problem_evidence:** Chrome kiểm tra sống: (1) Bộ chọn khách chồng lấn tuổi (Người lớn >=12 vs Trẻ em 0–17); (2) Bước 1 trang chủ ghi nhầm "Google Maps" dù dùng MapLibre/OSM; (3) chi-tiet-khach-san.php lệch thứ tự sticky nav & sai active tab khi cuộn tới #rooms, bị cắt "Tiện ng" trên 390px, hiện giờ thô "14:00:00", chưa xem trước dịch vụ đi kèm; (4) dang-nhap.php lồng link Quên mật khẩu trong <label>.
- **reason_for_reopening:** Tập hợp lỗi UX xác minh trực tiếp trên Desktop & Mobile 390px.
- **expected_user_value:** Trải nghiệm khách hàng mạch lạc, trung thực công nghệ bản đồ, không vỡ tab trên điện thoại và thấy trước dịch vụ đi kèm.
- **affected_modules:** booking_khach_san/index.php, booking_khach_san/tim-kiem.php, booking_khach_san/chi-tiet-khach-san.php, booking_khach_san/dang-nhap.php, booking_khach_san/goi-y-khach-san.php

### T-MAP-01 — Bổ sung OSM raster fallback & thông báo lỗi cho destination-map-picker.php khi OpenFreeMap lỗi (`P2` / `ACCEPTED`)
- **historical_references:** BC87, BC112
- **duplicate_check:** `PARTIAL_IMPLEMENTATION_GAP (bookingone-map.js đã có fallback nhưng destination-map-picker.php bị sót)`
- **current_problem_evidence:** booking_khach_san/includes/destination-map-picker.php:104-110 khởi tạo OpenFreeMap không có map.on("error") fallback sang OSM raster hoặc banner thông báo khi mất mạng/lỗi tile.
- **reason_for_reopening:** Đồng bộ độ bền bản đồ giữa modal chọn điểm đến và bản đồ kết quả tìm kiếm.
- **expected_user_value:** Không bị màn hình bản đồ trắng khi OpenFreeMap gián đoạn.
- **affected_modules:** booking_khach_san/includes/destination-map-picker.php

### T-UX-03 — Bổ sung khóa chống bấm gửi kép (double-submit guard + trạng thái loading) cho 4 biểu mẫu giao dịch khách hàng (`P2` / `ACCEPTED`)
- **historical_references:** BC56, BC89
- **duplicate_check:** `NEW_UX_HARDENING`
- **current_problem_evidence:** dat-phong.php, huy-dat-phong.php, doi-ngay-dat-phong.php, yeu-cau-dat-phong.php thiếu khóa nút submit + spinner phía client khi người dùng bấm đúp lúc gửi yêu cầu.
- **reason_for_reopening:** Giảm lỗi người dùng gửi kép và cải thiện phản hồi loading trực quan.
- **expected_user_value:** Nút chuyển sang trạng thái "Đang xử lý..." khi submit hợp lệ, tự mở lại khi quay lại từ bfcache.
- **affected_modules:** booking_khach_san/dat-phong.php, booking_khach_san/huy-dat-phong.php, booking_khach_san/doi-ngay-dat-phong.php, booking_khach_san/yeu-cau-dat-phong.php, booking_khach_san/assets/js/booking.js

### T-PERF-01 — Tối ưu 124 ảnh cục bộ quá khổ >1.5MB (tổng 448.35MB, tối đa 9.98MB/ảnh) & dọn tệp rác/0-byte trong webroot (`P2` / `ACCEPTED`)
- **historical_references:** BC62, BC131
- **duplicate_check:** `NEW_PERFORMANCE_AND_HYGIENE_DEFECT (khác các tệp admin đã xử lý ở BC62)`
- **current_problem_evidence:** Kiểm toán sống phát hiện 124 ảnh JPEG trong assets/images/ nặng >1.5MB (tổng 448.35MB, nhiều ảnh 8–10MB), 1 thư mục rỗng .codex_tmp_csv_check/ và 8 tệp PHP 0-byte không có tham chiếu.
- **reason_for_reopening:** Ảnh quá nặng làm chậm tải trang đáng kể; tệp 0-byte webroot trả trang trắng HTTP 200.
- **expected_user_value:** Giảm >85% dung lượng tải ảnh (giữ nguyên đường dẫn & chất lượng hiển thị sắc nét), sạch webroot.
- **affected_modules:** booking_khach_san/assets/images/, booking_khach_san/.codex_tmp_csv_check/, 8 zero-byte PHP files (verified 0 refs)
