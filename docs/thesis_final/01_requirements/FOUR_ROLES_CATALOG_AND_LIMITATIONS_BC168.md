# Danh mục Chức năng 4 Vai trò & Tuyên bố Giới hạn Trung thực — BookingOne (BC168)

> **Hệ thống:** BookingOne (`main@02384bf`), ngày lập `2026-12-05T21:20:00+07:00`  
> **Cơ chế phân quyền:** `booking_khach_san/includes/auth.php` + `PHANCONG_ADMIN_KHACHSAN` (đã kiểm thử `70/70` RBAC probes PASS, trả trang HTTP `403` thống nhất khi truy cập ngoài quyền).  
> **Cam kết bảo mật:** `0` mật khẩu thô, `0` bí mật cấu hình, `0` PII cá nhân thô.

---

## 1. Ma trận Phân quyền Tổng quan 4 Vai trò

| Vai trò (`NGUOIDUNG.Vai_Tro`) | Không gian làm việc | Phạm vi dữ liệu | Số tuyến chính | Điểm chặn RBAC trọng yếu |
|---|---|---|---:|---|
| **1. Khách hàng (`customer`)** | Cổng công khai & Tài khoản khách (`/*.php`) | Chỉ dữ liệu đơn, đánh giá, yêu thích, giao dịch của chính mình | `40+` trang/API | Bị chặn `403` toàn bộ `/admin/*` |
| **2. Chủ khách sạn (`hotel_admin`)** | Cổng Quản trị KS (`/admin/` -> `ha-views/*`) | Chỉ các KS được phân công trong `PHANCONG_ADMIN_KHACHSAN` | `13` tuyến | Bị chặn `403` các trang Admin Tổng, Operator và KS ngoài phân công |
| **3. Nhân viên vận hành (`operator`)** | Trung tâm Vận hành (`/admin/` -> `ops-views/*`) | Toàn sàn cho nghiệp vụ kiểm duyệt, CSKH, hoàn tiền, hoa hồng | `12` tuyến | Bị chặn `403` Quản lý người dùng, Danh mục, Phân loại dữ liệu, VNPay Test, Dashboard tài chính Admin |
| **4. Quản trị viên Tổng (`admin` / `super_admin`)** | Hệ thống Quản trị Tổng (`/admin/` -> `adm-views/*`) | Toàn hệ thống + 6 phạm vi đối soát tài chính | `23` tuyến | Toàn quyền quản trị; khóa fail-closed `VNPAY_ALLOW_PRODUCTION=0` ở môi trường đồ án |

---

## 2. Chi tiết Chức năng Ánh xạ Route Thực tế theo 4 Vai trò

### 2.1. Vai trò 1 — Khách hàng (`customer`)
| Nhóm chức năng | Tuyến PHP / API thực tế | Mô tả nghiệp vụ |
|---|---|---|
| **Khám phá & Tìm kiếm** | `index.php`, `khach-san.php`, `tim-kiem.php`, `chi-tiet-khach-san.php`, `ajax/search-destinations.php`, `api-autocomplete.php` | Tìm kiếm theo địa điểm, ngày, số khách, giá, sao, tiện nghi; xem chi tiết KS, ảnh, phòng trống. |
| **Bản đồ & Tư vấn AI** | `goi-y-khach-san.php`, `api/service-recommendations.php`, `includes/destination-map-picker.php`, `assets/js/bookingone-map.js` | Chọn điểm đến trên MapLibre GL JS + OpenFreeMap, đo khoảng cách Haversine (`R=6,371 km`), nhận danh sách gợi ý phòng Hybrid và dịch vụ phụ trợ từ Flask `:5000`. |
| **Đặt phòng & Thanh toán** | `dat-phong.php`, `xu-ly-dat-phong.php`, `xac-nhan-dat-phong.php`, `dat-phong-thanh-cong.php`, `in-phieu-dat-phong.php`, `api-kiem-tra-ma-giam-gia.php`, `vnpay-create-payment.php`, `vnpay-return.php`, `vnpay-ipn.php`, `vnpay-query-status.php` | Đặt phòng theo giá thực `GIA_PHONG`, kiểm soát 2 chiều dịch vụ `#96`, áp mã giảm giá/khuyến mãi, giữ chỗ 15 phút, thanh toán tại KS hoặc VNPay Sandbox (toàn bộ/cọc), nhận email xác nhận SMTP. |
| **Quản lý đơn & Hậu mãi** | `dat-phong-cua-toi.php`, `chi-tiet-don-dat-phong.php`, `huy-dat-phong.php`, `doi-ngay-dat-phong.php`, `xu-ly-doi-ngay-dat-phong.php`, `gia-han-phong.php`, `xu-ly-gia-han-phong.php`, `hoan-tien.php`, `xu-ly-hoan-tien.php`, `ho-tro-don-dat-phong.php`, `yeu-cau-dat-phong.php`, `yeu-cau-cua-toi.php` | Xem lịch sử đơn, hủy phòng, đổi ngày, gia hạn lưu trú, gửi yêu cầu hoàn tiền và yêu cầu tư vấn đặt phòng. |
| **Tài khoản & Tiện ích** | `dang-ky.php`, `dang-nhap.php`, `dang-xuat.php`, `google-login.php`, `google-callback.php`, `quen-mat-khau.php`, `dat-lai-mat-khau.php`, `tai-khoan.php`, `ho-so.php`, `hanh-khach.php`, `yeu-thich.php`, `toggle-yeu-thich.php`, `khach-san-da-xem.php`, `danh-gia.php`, `xu-ly-danh-gia.php`, `diem-thuong.php`, `ma-giam-gia.php`, `giao-dich.php`, `thanh-toan-cua-toi.php`, `tin-nhan.php`, `thong-bao.php`, `cam-nang.php`, `hop-tac.php` | Xác thực `bcrypt`/Google OAuth, hồ sơ cá nhân, hành khách đã lưu, yêu thích AJAX, đánh giá sau lưu trú, đăng ký trở thành đối tác. |

### 2.2. Vai trò 2 — Quản trị Khách sạn / Đối tác (`hotel_admin`)
| Nhóm chức năng | Tuyến PHP thực tế (`13` tuyến) | Mô tả nghiệp vụ (Scoped theo `PHANCONG_ADMIN_KHACHSAN`) |
|---|---|---|
| **Điều hướng chính** | `admin/index.php`, `admin/khach-san/index.php`, `admin/loai-phong/index.php` | Dashboard KS, cập nhật thông tin/tọa độ bản đồ/ảnh/chính sách KS, CRUD hạng phòng. |
| **Giá, Tồn & Dịch vụ** | `admin/gia-phong/index.php`, `admin/ton-phong/index.php`, `admin/dich-vu/index.php` | Cập nhật bảng giá theo ngày, lịch tồn kho phòng theo ngày, cấu hình dịch vụ đi kèm. |
| **Booking & Lễ tân** | `admin/dat-phong/index.php`, `admin/dat-phong/check-in-out.php`, `admin/danh-gia/index.php` | Quản lý đơn đặt phòng, xử lý check-in/check-out thực tế, xem đánh giá của khách sạn. |
| **Tài chính & Báo cáo** | `admin/thanh-toan/index.php`, `admin/hoa-hong/index.php`, `admin/kiem-duyet-khach-san/hop-dong.php`, `admin/khach-san/bao-cao.php` | Theo dõi thanh toán, đối soát hoa hồng, xem/xuất PDF hợp đồng đối tác, thống kê doanh thu Chart.js riêng theo KS. |

### 2.3. Vai trò 3 — Nhân viên Vận hành (`operator`)
| Nhóm chức năng | Tuyến PHP thực tế (`12` tuyến) | Mô tả nghiệp vụ |
|---|---|---|
| **Trung tâm vận hành** | `admin/index.php` (`ops-views/dashboard.php`) | Tổng quan cảnh báo sống về tư vấn, kiểm duyệt, hoàn tiền, giữ chỗ. |
| **Điều phối & CSKH** | `admin/yeu-cau-dat-phong/index.php`, `admin/ho-tro-don/index.php`, `admin/danh-gia/index.php` | Xử lý yêu cầu tư vấn đặt phòng, hỗ trợ hủy/đổi ngày, kiểm duyệt đánh giá. |
| **Kiểm duyệt & Hợp tác** | `admin/kiem-duyet-khach-san/index.php`, `admin/kiem-duyet-khach-san/hop-dong.php`, `admin/kiem-duyet-anh/index.php`, `admin/khach-san/kiem-ke-du-lieu.php` | Duyệt hồ sơ đối tác & khách sạn, theo dõi hợp đồng, kiểm duyệt ảnh, kiểm kê chất lượng dữ liệu KS. |
| **Tài chính & Nội dung** | `admin/thanh-toan/index.php`, `admin/hoan-tien/index.php`, `admin/hoa-hong/index.php`, `admin/cam-nang/index.php` | Tra cứu nhật ký thanh toán, thẩm định yêu cầu hoàn tiền, đối soát chiết khấu hoa hồng, biên tập cẩm nang du lịch. |

### 2.4. Vai trò 4 — Quản trị viên Tổng (`admin` / `super_admin`)
| Nhóm chức năng | Tuyến PHP thực tế (`23` tuyến) | Mô tả nghiệp vụ |
|---|---|---|
| **Tổng quan & Thống kê** | `admin/index.php`, `admin/dashboard/index.php`, `admin/dashboard/export-excel.php`, `admin/dashboard/export-pdf.php`, `admin/khach-san/bao-cao.php`, `admin/dashboard/phan-loai-du-lieu.php` | Dashboard 6 phạm vi tài chính, biểu đồ Chart.js, xuất XLSX/PDF/CSV khớp 100%, phân loại & xác minh dữ liệu. |
| **Khách sạn & Đối tác** | `admin/khach-san/index.php`, `admin/kiem-duyet-khach-san/index.php`, `hop-dong.php`, `export-hop-dong-pdf.php`, `admin/kiem-duyet-anh/index.php`, `admin/khach-san/kiem-ke-du-lieu.php` | Quản lý toàn bộ cơ sở lưu trú, duyệt đối tác, hợp đồng, ảnh và kiểm kê dữ liệu. |
| **Đặt phòng, Giá & Kho** | `admin/dat-phong/index.php`, `admin/yeu-cau-dat-phong/index.php`, `admin/ho-tro-don/index.php`, `admin/gia-phong/index.php`, `admin/ton-phong/index.php`, `admin/dich-vu/index.php` | Quản trị toàn sàn đơn đặt phòng, yêu cầu tư vấn, hỗ trợ đơn, giá, tồn kho và dịch vụ. |
| **Tài chính & Đối soát** | `admin/thanh-toan/index.php`, `admin/hoan-tien/index.php`, `admin/hoa-hong/index.php`, `admin/thanh-toan/vnpay-sandbox-test.php` | Nhật ký thanh toán, phê duyệt hoàn tiền, đối soát hoa hồng (mô phỏng `POL-02` ex-VAT), kiểm thử VNPay Sandbox. |
| **Danh mục, Nội dung & Tài khoản** | `admin/danh-muc/index.php`, `admin/nguoi-dung/index.php`, `admin/danh-gia/index.php`, `admin/cam-nang/index.php` | Quản trị tỉnh/thành, tiện nghi, khuyến mãi, mã giảm giá, tài khoản (`bcrypt`), phân công `PHANCONG_ADMIN_KHACHSAN`, đánh giá và cẩm nang. |

---

## 3. Tuyên bố Trung thực: Hạng mục Đã Hoàn thiện vs Giới hạn / Trì hoãn cho Giai đoạn Thương mại

### 3.1. Đã hoàn thiện đầy đủ trong phạm vi Đồ án Tốt nghiệp (`0 / 17` chặn bảo vệ)
- Toàn bộ 4 không gian làm việc (`customer`, `hotel_admin`, `operator`, `admin`) với RBAC chặt chẽ (`70/70` probes PASS), bảo mật `bcrypt 14/14`, quyền CSDL tối thiểu (`bookingone_app` / `bookingone_ai_ro`), CSRF và `AuthPwdFp`.
- Luồng tìm kiếm, bản đồ MapLibre GL JS + OpenFreeMap + Nominatim + Haversine, hệ tư vấn AI Hybrid + Service Recommender trên Flask `:5000`, đồng bộ sức chứa hai chiều Trả phòng muộn `#96`.
- Luồng đặt phòng giá thực `GIA_PHONG`, giữ chỗ 15 phút, thanh toán VNPay Sandbox (HMAC-SHA512 + IPN idempotent + chốt chặn `C9`), gửi email SMTP.
- Tự động hóa Windows Task Scheduler `--apply` (`BookingOne_ExtendRollingCalendar` 365 ngày & `BookingOne_ReleaseExpiredHolds` `PT5M` bảo vệ đơn đã cọc `C2`).
- Đối soát tài chính 6 phạm vi đồng nhất `6/6` bề mặt và `18/18` file xuất XLSX/PDF/CSV; nghiên cứu học thuật ML dự đoán giá ADR trên Kaggle EUR (`XGBoost MAE = 26.0158 EUR, RMSE = 33.7573 EUR, R² = 0.5815`).

### 3.2. Giới hạn minh bạch & Các hạng mục Trì hoãn trước khi Mở bán Thương mại (`10 / 17` chặn thương mại)
| Nhóm giới hạn | Hiện trạng trung thực trong BC168 | Điều kiện cần để lên Thương mại (Go-Live) |
|---|---|---|
| **1. Dữ liệu ML giá VNĐ** | `readiness = CHUA_DU_DU_LIEU` (`6` điểm giá độc lập / `4` KS công khai / `0` mốc biến động mùa vụ / `0` đơn thương mại xác minh; loại `2,196` dòng lịch phẳng). | Thu thập tối thiểu `>= 200` điểm giá độc lập, `>= 20` KS công khai, `>= 12` mốc biến động mùa vụ và `>= 10` đơn thương mại xác minh. |
| **2. Đánh giá hệ tư vấn** | Đánh giá ngoại tuyến 44 truy vấn dùng nhãn proxy có độ tương đồng công thức (proxy circularity) kết hợp 5 tiêu chí độc lập `IC-1..IC-5`. | Thu thập nhật ký hành vi thật (click/CTR, đặt phòng chuyển đổi) hoặc thử nghiệm A/B với người dùng thực. |
| **3. Hợp đồng & Hoa hồng thật** | `HOP_DONG_DOI_TAC = 0`, `CAU_HINH_HOA_HONG = 0`, doanh thu thương mại xác minh `0đ` (`OA-08`, `OA-09`, `OA-10`). | Ký kết hợp đồng pháp lý với đối tác, phê duyệt biểu phí hoa hồng chính thức (ví dụ `POL-02` ex-VAT) và cấu hình vào CSDL. |
| **4. Cổng thanh toán & Tích hợp ngoài** | `VNPAY_ALLOW_PRODUCTION = 0`; VNPay Sandbox, Google OAuth, Gmail SMTP chạy ở môi trường Localhost (`OA-16`, `OA-17`). | Ký hợp đồng merchant VNPay Production, cấp tên miền + chứng chỉ HTTPS công khai, xác minh Google OAuth Production và SMTP tên miền riêng. |
| **5. Dữ liệu vận hành cần Chủ dự án quyết định** | Giữ nguyên trung thực các bản ghi cần xác nhận nghiệp vụ (`OA-04` `#429`, `OA-06` `#2`, `OA-07` `#3/#4` tiền mặt, `OA-12` `DOITAC #39`, `OA-14` bản quyền 16 ảnh đối tác). | Xác nhận văn bản từ Chủ dự án, làm sạch tên đối tác và thay thế toàn bộ ảnh có chứng từ bản quyền trước khi mở bán. |
| **6. Hạ tầng & Xoay vòng bí mật** | Chạy trên XAMPP Localhost Windows; chưa đóng băng bind-address công khai và cần xoay vòng `SEC-01..SEC-07` trước khi mở Internet. | Triển khai máy chủ Linux/VPS production, tường lửa, HTTPS/TLS, sao lưu tự động ngoài máy chủ và xoay vòng toàn bộ khóa bí mật. |
| **7. Kênh chat thời gian thực** | `tin-nhan.php` / `chat-khach-san.php` hoạt động ở mức mô phỏng giao diện hội thoại phiên làm việc (`$_SESSION['chat_demo']`), chưa dùng WebSocket/CSDL tin nhắn thời gian thực. | Bổ sung bảng tin nhắn bền vững và WebSocket/Server-Sent Events nếu triển khai chăm sóc khách hàng trực tuyến 24/7. |
