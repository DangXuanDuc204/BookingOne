# CHỈ MỤC THIẾT KẾ HỆ THỐNG & SƠ ĐỒ UML — BOOKINGONE (BC168)

- **Dự án:** Hệ thống Đặt phòng Khách sạn & Tư vấn AI Hybrid **BookingOne** (`main@02384bf`)
- **Phụ trách:** Agent 03 (`bc168-uml-design`)
- **Thư mục đầu ra:** `docs/thesis_final/02_system_design/`
  - `sources/`: 50 tệp nguồn có thể chỉnh sửa (25 `.mmd` Mermaid + 25 `.puml` PlantUML)
  - `images/`: 50 tệp hình ảnh sắc nét hỗ trợ tiếng Việt UTF-8 (25 `.svg` vector + 25 `.png` độ phân giải cao 1800–2220px, tất cả > 100 KB)
  - Tài liệu đặc tả: [USE_CASE_SPECIFICATIONS_BC168.md](USE_CASE_SPECIFICATIONS_BC168.md)
  - Kiểm kê JSON: `scratch/bc168/agent03/uml_inventory_bc168.json`

---

## 1. Biểu đồ Use Case (5 Sơ đồ)

| STT | Mã sơ đồ | Tên sơ đồ | Nguồn chỉnh sửa | Hình ảnh xuất bản |
| :-: | :--- | :--- | :--- | :--- |
| 1 | `uc_01_system_overview` | Tổng quan Hệ thống BookingOne (4 Actor nội bộ & 4 Hệ thống ngoài) | [MMD](sources/uc_01_system_overview.mmd) · [PUML](sources/uc_01_system_overview.puml) | [SVG](images/uc_01_system_overview.svg) · [PNG](images/uc_01_system_overview.png) |
| 2 | `uc_02_customer` | Phân hệ Khách hàng (`customer` / `guest`) | [MMD](sources/uc_02_customer.mmd) · [PUML](sources/uc_02_customer.puml) | [SVG](images/uc_02_customer.svg) · [PNG](images/uc_02_customer.png) |
| 3 | `uc_03_hotel_admin` | Phân hệ Đối tác Khách sạn (`hotel_admin`, scoped) | [MMD](sources/uc_03_hotel_admin.mmd) · [PUML](sources/uc_03_hotel_admin.puml) | [SVG](images/uc_03_hotel_admin.svg) · [PNG](images/uc_03_hotel_admin.png) |
| 4 | `uc_04_operator` | Phân hệ Nhân viên Vận hành (`operator`) | [MMD](sources/uc_04_operator.mmd) · [PUML](sources/uc_04_operator.puml) | [SVG](images/uc_04_operator.svg) · [PNG](images/uc_04_operator.png) |
| 5 | `uc_05_admin_tong` | Phân hệ Quản trị viên Tổng (`admin` / `super_admin`) | [MMD](sources/uc_05_admin_tong.mmd) · [PUML](sources/uc_05_admin_tong.puml) | [SVG](images/uc_05_admin_tong.svg) · [PNG](images/uc_05_admin_tong.png) |

---

## 2. Biểu đồ Hoạt động — Activity Diagrams (10 Sơ đồ)

| STT | Mã sơ đồ | Tên sơ đồ | Nguồn chỉnh sửa | Hình ảnh xuất bản |
| :-: | :--- | :--- | :--- | :--- |
| 6 | `act_01_auth_login_oauth` | Xác thực Đăng nhập & Google OAuth 2.0 (BC166 SEC-01/02) | [MMD](sources/act_01_auth_login_oauth.mmd) · [PUML](sources/act_01_auth_login_oauth.puml) | [SVG](images/act_01_auth_login_oauth.svg) · [PNG](images/act_01_auth_login_oauth.png) |
| 7 | `act_02_search_filter` | Tìm kiếm, Lọc khách sạn & Kiểm tra khả dụng | [MMD](sources/act_02_search_filter.mmd) · [PUML](sources/act_02_search_filter.puml) | [SVG](images/act_02_search_filter.svg) · [PNG](images/act_02_search_filter.png) |
| 8 | `act_03_ai_consultation` | Tư vấn Gợi ý Phòng & Dịch vụ AI Hybrid | [MMD](sources/act_03_ai_consultation.mmd) · [PUML](sources/act_03_ai_consultation.puml) | [SVG](images/act_03_ai_consultation.svg) · [PNG](images/act_03_ai_consultation.png) |
| 9 | `act_04_select_book_room` | Chọn phòng, Kiểm định 5 tiêu chí & Tạo đơn Đặt phòng | [MMD](sources/act_04_select_book_room.mmd) · [PUML](sources/act_04_select_book_room.puml) | [SVG](images/act_04_select_book_room.svg) · [PNG](images/act_04_select_book_room.png) |
| 10 | `act_05_book_service` | Đặt Dịch vụ phụ trợ & Kiểm soát Trả phòng muộn `#96` | [MMD](sources/act_05_book_service.mmd) · [PUML](sources/act_05_book_service.puml) | [SVG](images/act_05_book_service.svg) · [PNG](images/act_05_book_service.png) |
| 11 | `act_06_vnpay_payment` | Thanh toán trực tuyến VNPAY Sandbox & IPN Guard | [MMD](sources/act_06_vnpay_payment.mmd) · [PUML](sources/act_06_vnpay_payment.puml) | [SVG](images/act_06_vnpay_payment.svg) · [PNG](images/act_06_vnpay_payment.png) |
| 12 | `act_07_cancel_reschedule` | Hủy đơn & Đổi ngày Lưu trú (Failure Invariance) | [MMD](sources/act_07_cancel_reschedule.mmd) · [PUML](sources/act_07_cancel_reschedule.puml) | [SVG](images/act_07_cancel_reschedule.svg) · [PNG](images/act_07_cancel_reschedule.png) |
| 13 | `act_08_consultation_coordination` | Điều phối Yêu cầu Tư vấn Khách sạn Tham khảo | [MMD](sources/act_08_consultation_coordination.mmd) · [PUML](sources/act_08_consultation_coordination.puml) | [SVG](images/act_08_consultation_coordination.svg) · [PNG](images/act_08_consultation_coordination.png) |
| 14 | `act_09_price_inventory_mgmt` | Quản lý Giá phòng, Lịch Tồn kho & Rolling 365 ngày | [MMD](sources/act_09_price_inventory_mgmt.mmd) · [PUML](sources/act_09_price_inventory_mgmt.puml) | [SVG](images/act_09_price_inventory_mgmt.svg) · [PNG](images/act_09_price_inventory_mgmt.png) |
| 15 | `act_10_expired_hold_release` | Giải phóng Giữ chỗ Quá hạn An toàn (9 Tiêu chí BC165) | [MMD](sources/act_10_expired_hold_release.mmd) · [PUML](sources/act_10_expired_hold_release.puml) | [SVG](images/act_10_expired_hold_release.svg) · [PNG](images/act_10_expired_hold_release.png) |

---

## 3. Biểu đồ Tuần tự — Sequence Diagrams (9 Sơ đồ)

| STT | Mã sơ đồ | Tên sơ đồ | Nguồn chỉnh sửa | Hình ảnh xuất bản |
| :-: | :--- | :--- | :--- | :--- |
| 16 | `seq_01_customer_booking` | Luồng Đặt phòng Trực tuyến End-to-End của Khách hàng | [MMD](sources/seq_01_customer_booking.mmd) · [PUML](sources/seq_01_customer_booking.puml) | [SVG](images/seq_01_customer_booking.svg) · [PNG](images/seq_01_customer_booking.png) |
| 17 | `seq_02_php_to_flask_ai` | Tích hợp PHP BookingOne gọi Flask Hybrid AI API (`:5000`) | [MMD](sources/seq_02_php_to_flask_ai.mmd) · [PUML](sources/seq_02_php_to_flask_ai.puml) | [SVG](images/seq_02_php_to_flask_ai.svg) · [PNG](images/seq_02_php_to_flask_ai.png) |
| 18 | `seq_03_hybrid_recommendation` | Luồng Tính điểm Hybrid Recommendation (`0.40/0.25/0.20/0.15`) | [MMD](sources/seq_03_hybrid_recommendation.mmd) · [PUML](sources/seq_03_hybrid_recommendation.puml) | [SVG](images/seq_03_hybrid_recommendation.svg) · [PNG](images/seq_03_hybrid_recommendation.png) |
| 19 | `seq_04_booking_stock_lock_for_update` | Chống Bán vượt Tồn phòng bằng `SELECT ... FOR UPDATE` | [MMD](sources/seq_04_booking_stock_lock_for_update.mmd) · [PUML](sources/seq_04_booking_stock_lock_for_update.puml) | [SVG](images/seq_04_booking_stock_lock_for_update.svg) · [PNG](images/seq_04_booking_stock_lock_for_update.png) |
| 20 | `seq_05_bidirectional_96_late_checkout` | Bảo vệ Tồn phòng 2 Chiều cho Trả phòng muộn 15:00 (`#96`) | [MMD](sources/seq_05_bidirectional_96_late_checkout.mmd) · [PUML](sources/seq_05_bidirectional_96_late_checkout.puml) | [SVG](images/seq_05_bidirectional_96_late_checkout.svg) · [PNG](images/seq_05_bidirectional_96_late_checkout.png) |
| 21 | `seq_06_vnpay_sandbox_ipn_late_guard` | Thanh toán VNPAY Sandbox IPN & Chốt chặn Callback Muộn (Criterion 9) | [MMD](sources/seq_06_vnpay_sandbox_ipn_late_guard.mmd) · [PUML](sources/seq_06_vnpay_sandbox_ipn_late_guard.puml) | [SVG](images/seq_06_vnpay_sandbox_ipn_late_guard.svg) · [PNG](images/seq_06_vnpay_sandbox_ipn_late_guard.png) |
| 22 | `seq_07_reschedule_failure_invariance` | Đổi ngày Lưu trú & Bất biến Khi Thất bại (Level-1 Lock + Savepoint) | [MMD](sources/seq_07_reschedule_failure_invariance.mmd) · [PUML](sources/seq_07_reschedule_failure_invariance.puml) | [SVG](images/seq_07_reschedule_failure_invariance.svg) · [PNG](images/seq_07_reschedule_failure_invariance.png) |
| 23 | `seq_08_scheduler_rolling_calendar` | Tác vụ Định kỳ Gia hạn Lịch Rolling 365 ngày (`GET_LOCK`) | [MMD](sources/seq_08_scheduler_rolling_calendar.mmd) · [PUML](sources/seq_08_scheduler_rolling_calendar.puml) | [SVG](images/seq_08_scheduler_rolling_calendar.svg) · [PNG](images/seq_08_scheduler_rolling_calendar.png) |
| 24 | `seq_09_scheduler_release_expired_holds` | Tác vụ Giải phóng Giữ chỗ Quá hạn An toàn (BC165 9 Tiêu chí) | [MMD](sources/seq_09_scheduler_release_expired_holds.mmd) · [PUML](sources/seq_09_scheduler_release_expired_holds.puml) | [SVG](images/seq_09_scheduler_release_expired_holds.svg) · [PNG](images/seq_09_scheduler_release_expired_holds.png) |

---

## 4. Kiến trúc Hệ thống & Triển khai (1 Sơ đồ)

| STT | Mã sơ đồ | Tên sơ đồ | Nguồn chỉnh sửa | Hình ảnh xuất bản |
| :-: | :--- | :--- | :--- | :--- |
| 25 | `arch_01_system_deployment` | Kiến trúc Hệ thống & Triển khai (Apache `:80` <-> MariaDB `:3306` <-> Flask `:5000` + Scheduler + External Services) | [MMD](sources/arch_01_system_deployment.mmd) · [PUML](sources/arch_01_system_deployment.puml) | [SVG](images/arch_01_system_deployment.svg) · [PNG](images/arch_01_system_deployment.png) |

---

## 5. Kiểm chứng Chất lượng Xuất bản

- **Tổng số sơ đồ:** `25/25` (5 Use Case + 10 Activity + 9 Sequence + 1 Architecture/Deployment).
- **Định dạng đầy đủ:** `25 .mmd` + `25 .puml` + `25 .svg` + `25 .png` = **100 tệp sơ đồ** + **2 tài liệu Markdown** + **1 kiểm kê JSON**.
- **Xác minh hiển thị:** Toàn bộ 25 PNG đạt độ phân giải `1800–2220 px`, dung lượng `104 KB – 356 KB` (> 15 KB yêu cầu), không chồng lấn nút (`(lane, row)` collision-checked), không cắt chữ tiếng Việt UTF-8, và đã kiểm tra trực quan các sơ đồ đại diện.
- **Tính toàn vẹn mã nguồn:** Không chỉnh sửa mã nguồn sản phẩm, không thực hiện thao tác ghi CSDL.
