# TÀI LIỆU ĐẶC TẢ CHỨC NĂNG HỆ THỐNG BOOKINGONE (PHIÊN BẢN CHUẨN HÓA BC168)

> **Tên hệ thống:** BookingOne — Website đặt phòng khách sạn trực tuyến tích hợp hệ tư vấn gợi ý chọn phòng và đặt dịch vụ  
> **Phiên bản chuẩn hóa:** BC168 (`main@02384bf`) | **Ngày lập:** 05/12/2026 (`Asia/Ho_Chi_Minh`, UTC+7)  
> **Nền tảng thực tế:** Native PHP 8.0.30 (PDO) + Apache 2.4.58 + MariaDB 10.4.32 (`ql_datphongkhachsan`) + Python 3.13 / Flask 3.1.1 AI API (`127.0.0.1:5000`)  
> **Ghi chú kế thừa:** Tài liệu này thay thế bản đặc tả tham khảo cũ `01_Chuc_Nang_He_Thong.docx` (v17, nền tảng cũ ASP.NET MVC 5 + Entity Framework 5 + SQL Server, 27+ bảng, 3 phân khu, chưa có vai trò Operator và chưa có hệ tư vấn AI). Tệp gốc `01_Chuc_Nang_He_Thong.docx` được giữ nguyên vẹn 100% làm tư liệu đối chiếu lịch sử.  
> **Cam kết bảo mật:** Không chứa mật khẩu, khóa bí mật hay dữ liệu định danh cá nhân thô (0 raw PII).

---

## 1. KIẾN TRÚC TỔNG QUAN HỆ THỐNG

BookingOne được xây dựng theo kiến trúc 3 tầng tách biệt giữa ứng dụng Web nghiệp vụ, dịch vụ AI gợi ý và hệ quản trị cơ sở dữ liệu quan hệ:

1. **Tầng Web Nghiệp vụ (`booking_khach_san/`, Apache `:80`, PHP 8.0.30 + PDO):**
   - Triển khai theo mô hình mô-đun hóa: lớp thực thể (`classes/`), thư viện nghiệp vụ (`includes/`), trang khách hàng (`*.php`), API nội bộ/AJAX (`ajax/`, `api/`), và khu vực quản trị hợp nhất theo vai trò (`admin/`).
   - Kết nối MariaDB bằng tài khoản ít đặc quyền **`bookingone_app@localhost`** (chỉ cấp quyền DML, không dùng `root`).
   - Hỗ trợ đầy đủ 4 không gian làm việc theo vai trò (`NGUOIDUNG.Vai_Tro`): **`customer`** (Khách hàng), **`hotel_admin`** (Quản trị khách sạn / Đối tác), **`operator`** (Nhân viên vận hành), và **`admin` / `super_admin`** (Quản trị viên Tổng).
   - Xác thực phiên (Session-based Auth) kết hợp **Google OAuth 2.0**, băm mật khẩu **`bcrypt` 60 ký tự (14/14 tài khoản, 0 plaintext fallback)**, bảo vệ **CSRF Token**, tự động vô hiệu hóa phiên cũ khi đổi mật khẩu (`AuthPwdFp`), và trang từ chối truy cập chuẩn **HTTP 403**.
2. **Tầng Dịch vụ AI & Hệ Tư Vấn (`BookingOne_AI/src/api_goi_y.py`, Flask 3.1.1, `127.0.0.1:5000`):**
   - Kết nối MariaDB bằng tài khoản chỉ-đọc tối thiểu **`bookingone_ai_ro@localhost`** (`SELECT` / `SHOW VIEW` only).
   - Cung cấp 5 REST endpoints: `GET /api/health`, `POST /api/recommendations`, `POST /api/service-recommendations`, `POST /api/room-availability`, và `GET /api/price-model-status`.
   - Khóa bảo vệ tham số nội bộ `exclude_booking_id > 0` theo cơ chế fail-closed HTTP `403` nếu thiếu header `X-BookingOne-Internal-Token`.
3. **Tầng Cơ sở Dữ liệu (`ql_datphongkhachsan`, MariaDB 10.4.32, `:3306`):**
   - Lược đồ vật lý gồm chính xác **`60` bảng cơ sở (`BASE TABLE`)** = **`39` bảng nghiệp vụ lõi** + **`21` bảng nhật ký kiểm toán, lịch sử & bảo mật**, cùng **`3` khung nhìn (`VIEW`, `SQL SECURITY INVOKER`)** và **`74` khóa ngoại (`FOREIGN KEY`)**.
   - Hai tác vụ nền Windows Task Scheduler vận hành sống ở chế độ `--apply` có khóa tương tranh `GET_LOCK`: `BookingOne_ExtendRollingCalendar` (mở rộng lịch giá/tồn 365 ngày lúc `02:15`) và `BookingOne_ReleaseExpiredHolds` (quét giải phóng giữ chỗ quá hạn 15 phút mỗi `5` phút).

---

## 2. CHỨC NĂNG PHÂN KHU KHÁCH HÀNG (PUBLIC & CUSTOMER PORTAL)

### 2.1. Xác thực & Bảo mật Tài khoản
- **Đăng ký & Đăng nhập (`dang-ky.php`, `dang-nhap.php`, `dang-xuat.php`):** Đăng ký bằng email/mật khẩu (băm `bcrypt`), đăng nhập session an toàn kèm xoay vòng `session_regenerate_id(true)` và `csrf_token`.
- **Đăng nhập Google OAuth 2.0 (`google-login.php`, `google-callback.php`, `includes/google-oauth.php`):** Xác thực tài khoản Google ở môi trường local/sandbox và đồng bộ phiên đăng nhập.
- **Quên & Đặt lại mật khẩu (`quen-mat-khau.php`, `dat-lai-mat-khau.php`):** Tạo token có thời hạn (`password_reset_tokens`), chống brute-force theo giới hạn tần suất (`password_reset_rate_limit`), gửi link qua Gmail SMTP và hủy ngay mọi phiên cũ qua `AuthPwdFp`.

### 2.2. Tìm kiếm Khách sạn, Bản đồ Tương tác & Hệ Tư Vấn AI
- **Tìm kiếm đa tiêu chí (`index.php`, `khach-san.php`, `tim-kiem.php`, `ajax/search-destinations.php`, `api-autocomplete.php`):** Lọc theo tỉnh/thành, từ khóa gợi ý AJAX, ngày nhận/trả phòng, số người lớn/trẻ em/phòng, hạng sao, khoảng giá, tiện nghi.
- **Bản đồ tương tác & Đo khoảng cách (`includes/destination-map-picker.php`, `assets/js/bookingone-map.js`, `includes/near-me-bar.php`):** Sử dụng **MapLibre GL JS + OpenFreeMap** (dự phòng raster OpenStreetMap) + **Nominatim** để khách chọn điểm đến (nơi công tác/du lịch) trực tiếp trên bản đồ; tính khoảng cách cầu lớn **Haversine (`R = 6,371.0 km`)** tới từng khách sạn.
- **Hệ tư vấn gợi ý phòng Hybrid (`goi-y-khach-san.php`, Flask `POST /api/recommendations`):**
  - Lọc cứng theo khách sạn công khai (`An_Danh_Muc_Chinh = 0`, `Trang_Thai = 'active'`), sức chứa, tiện nghi bắt buộc, đủ lịch giá `GIA_PHONG` và đủ tồn phòng hiệu dụng `PHONG_TON` (sau khi trừ phòng giữ trả phòng muộn `#96`).
  - Xếp hạng bằng tổ hợp tuyến tính: `HybridScore = 0.40 ContentScore + 0.25 PriceScore + 0.20 DistanceScore + 0.15 AmenityScore` (tự động tái phân bổ trọng số khi thiếu tọa độ hoặc ngân sách).
- **Chi tiết khách sạn (`chi-tiet-khach-san.php`):** Hiển thị thư viện ảnh, vị trí bản đồ, chính sách lưu trú, tiện nghi, đánh giá đã duyệt (`DANHGIA.Trang_Thai = 'approved'`), danh sách hạng phòng còn trống theo ngày và lịch sử đã xem (`khachsan_da_xem`).

### 2.3. Đặt phòng, Gợi ý Dịch vụ Phụ trợ & Kiểm soát Sức chứa `#96`
- **Luồng đặt phòng (`dat-phong.php`, `xu-ly-dat-phong.php`, `xac-nhan-dat-phong.php`, `dat-phong-thanh-cong.php`, `in-phieu-dat-phong.php`):**
  - Giá phòng tại Checkout luôn tính 100% từ bảng giá thực tế MySQL **`GIA_PHONG`** (`checkout_price_source = 'mysql_gia_phong'`), cộng thuế/phí minh bạch, áp dụng mã giảm giá (`api-kiem-tra-ma-giam-gia.php`, `MA_GIAM_GIA`) và khuyến mãi (`KHUYENMAI`).
  - **Gợi ý dịch vụ đi kèm (`api/service-recommendations.php`, Flask `POST /api/service-recommendations`):** Chấm điểm theo ngữ cảnh chuyến đi trên 46 dịch vụ sạch (37 active: ăn sáng, đậu xe, đưa đón, trả phòng muộn...).
  - **Đồng bộ hai chiều Trả phòng muộn 15:00 (`#96`):** Khi đơn cũ đặt dịch vụ `#96` vào ngày trả phòng $D$, tồn khả dụng cho đơn mới nhận phòng ngày $D$ bị giảm tương ứng (`effective_avail = raw_avail - L(R, D)`) đồng nhất giữa PHP và Flask AI.
  - **Giữ chỗ tạm 15 phút:** Tạo bản ghi `DATPHONG`, `DATPHONG_PHONG`, `DATPHONG_GIA_PHONG`, `DATPHONG_DICHVU`, `THANHTOAN`, `HOA_HONG_DON`, trừ tồn `PHONG_TON` trong giao dịch SQL; nếu quá hạn chưa thanh toán sẽ được tác vụ nền giải phóng tự động.
- **Yêu cầu tư vấn đặt phòng (`yeu-cau-dat-phong.php`, `yeu-cau-cua-toi.php`):** Cho phép khách gửi yêu cầu đặt phòng/dịch vụ đặc thù để Nhân viên vận hành điều phối.

### 2.4. Thanh toán Trực tuyến VNPay Sandbox & Gửi Email Tự động
- **Thanh toán (`vnpay-create-payment.php`, `vnpay-return.php`, `vnpay-ipn.php`, `vnpay-query-status.php`, `includes/vnpay-functions.php`):**
  - Hỗ trợ phương thức thanh toán tại khách sạn, thanh toán toàn bộ VNPay hoặc đặt cọc VNPay theo chính sách (`includes/deposit-policy-functions.php`).
  - Ký kiểm thực **HMAC-SHA512** chuẩn VNPay v2.1.0; xử lý **IPN idempotent** (`RspCode = 02` cho bản tin trùng lặp) và chốt chặn **C9** không phục sinh đơn đã hủy giữ chỗ khi IPN đến muộn.
  - Tự động gửi email xác nhận đặt phòng/hóa đơn qua Gmail SMTP (`includes/mail-functions.php`, lưu nhật ký `email_log`).

### 2.5. Quản lý Tài khoản & Hậu mãi Khách hàng
- **Đặt chỗ của tôi & Hậu mãi (`dat-phong-cua-toi.php`, `chi-tiet-don-dat-phong.php`, `huy-dat-phong.php`, `doi-ngay-dat-phong.php`, `xu-ly-doi-ngay-dat-phong.php`, `gia-han-phong.php`, `xu-ly-gia-han-phong.php`, `hoan-tien.php`, `xu-ly-hoan-tien.php`, `ho-tro-don-dat-phong.php`):** Xem chi tiết đơn, hủy phòng có kiểm tra chính sách hoàn tiền, đổi ngày nhận/trả, gia hạn lưu trú, gửi yêu cầu hoàn tiền.
- **Tiện ích cá nhân (`tai-khoan.php`, `ho-so.php`, `hanh-khach.php`, `yeu-thich.php`, `toggle-yeu-thich.php`, `khach-san-da-xem.php`, `danh-gia.php`, `xu-ly-danh-gia.php`, `diem-thuong.php`, `ma-giam-gia.php`, `giao-dich.php`, `thanh-toan-cua-toi.php`, `tin-nhan.php`, `thong-bao.php`, `cam-nang.php`):** Đánh giá sau khi hoàn tất lưu trú, yêu thích AJAX, theo dõi điểm thưởng, mã giảm giá, lịch sử giao dịch và cẩm nang du lịch.
- **Đăng ký đối tác (`hop-tac.php`):** Gửi hồ sơ đề nghị hợp tác kinh doanh (`YEU_CAU_HOP_TAC`) chờ Operator/Admin kiểm duyệt.

---

## 3. CHỨC NĂNG PHÂN KHU QUẢN TRỊ KHÁCH SẠN (HOTEL ADMIN — 13 TUYẾN)

Tài khoản `hotel_admin` truy cập cổng `/admin/` nhưng bị giới hạn dữ liệu nghiêm ngặt theo danh sách khách sạn được phân công trong bảng **`PHANCONG_ADMIN_KHACHSAN`** (hỗ trợ bộ chuyển đổi khách sạn *Hotel Switcher* trên thanh bên):

1. **Dashboard Khách sạn (`admin/index.php` -> `ha-views/dashboard.php`):** KPI đơn hôm nay, doanh thu, cảnh báo vận hành sống theo từng khách sạn, biểu đồ Chart.js.
2. **Thông tin Khách sạn (`admin/khach-san/index.php`, `ha-views/khach-san.php`, `tai-lieu.php`):** Cập nhật mô tả, địa chỉ, tọa độ bản đồ MapLibre (`Vi_Do`/`Kinh_Do`), ảnh, tiện nghi, chính sách nhận/trả phòng và tài liệu pháp lý.
3. **Quản lý Loại phòng (`admin/loai-phong/index.php`):** CRUD hạng phòng, sức chứa người lớn/trẻ em, diện tích, loại giường, ảnh và tiện nghi phòng.
4. **Quản lý Giá phòng (`admin/gia-phong/index.php`, `ha-views/gia-phong.php`):** Xem và cập nhật giá theo từng ngày, tạo giá hàng loạt, ghi nhận nhật ký biến động `LICH_SU_GIA_PHONG`.
5. **Quản lý Tồn phòng (`admin/ton-phong/index.php`, `ha-views/ton-phong.php`):** Lịch tồn phòng theo ngày (Tổng / Đã đặt / Giữ chỗ / Đã xác nhận / Bảo trì / Còn trống / Dừng bán), ghi nhật ký `LICH_SU_TON_PHONG`.
6. **Dịch vụ đi kèm (`admin/dich-vu/index.php`, `ha-views/dich-vu.php`):** Bật/tắt và cấu hình giá dịch vụ phụ trợ áp dụng cho khách sạn/hạng phòng (`KHACHSAN_DICHVU`, `LOAI_PHONG_DICHVU`).
7. **Booking & Đặt phòng (`admin/dat-phong/index.php`, `ha-views/booking.php`):** Theo dõi, lọc và xác nhận đơn đặt phòng của khách sạn được giao.
8. **Check-in / Check-out (`admin/dat-phong/check-in-out.php`):** Quản lý nhận phòng và trả phòng thực tế của khách lưu trú.
9. **Đánh giá Khách hàng (`admin/danh-gia/index.php`, `ha-views/danh-gia.php`):** Xem danh sách đánh giá thuộc phạm vi khách sạn mình quản lý.
10. **Thanh toán (`admin/thanh-toan/index.php`, `ha-views/thanh-toan.php`):** Theo dõi nhật ký giao dịch VNPay/tiền mặt thuộc khách sạn.
11. **Đối soát Hoa hồng (`admin/hoa-hong/index.php`, `ha-views/hoa-hong.php`):** Xem bảng hoa hồng từng đơn (`HOA_HONG_DON`) và kỳ quyết toán (`KY_QUYET_TOAN_HOA_HONG`).
12. **Hợp đồng Đối tác (`admin/kiem-duyet-khach-san/hop-dong.php`, `ha-views/hop-dong.php`):** Xem hợp đồng hợp tác và xuất PDF hợp đồng (`export-hop-dong-pdf.php`).
13. **Thống kê Doanh thu (`admin/khach-san/bao-cao.php`, `ha-views/bao-cao.php`):** Báo cáo doanh thu, tỷ lệ hủy và biểu đồ scoped riêng theo khách sạn.

---

## 4. CHỨC NĂNG PHÂN KHU NHÂN VIÊN VẬN HÀNH (OPERATOR — 12 TUYẾN)

Tài khoản `operator` đảm nhiệm điều phối, kiểm duyệt và chăm sóc khách hàng trên toàn sàn (RBAC chặn HTTP `403` các trang chỉ dành cho Admin Tổng như Quản lý người dùng, Danh mục hệ thống, Phân loại dữ liệu, Kiểm thử VNPay Sandbox):

1. **Tổng quan Vận hành (`admin/index.php` -> `ops-views/dashboard.php`):** Theo dõi cảnh báo vận hành sống (yêu cầu tư vấn mở, hồ sơ chờ duyệt, hoàn tiền mở, giữ chỗ hết hạn).
2. **Yêu cầu Đặt phòng (`admin/yeu-cau-dat-phong/index.php`):** Tiếp nhận, liên hệ khách/khách sạn, phê duyệt hoặc từ chối yêu cầu tư vấn kèm nhật ký `LICH_SU_YEU_CAU_DAT_PHONG`.
3. **Hỗ trợ Hủy / Đổi ngày (`admin/ho-tro-don/index.php`):** Xử lý sự cố hủy đơn, đổi ngày lưu trú và ghi nhật ký `LICH_SU_HO_TRO_DON`.
4. **Đánh giá Khách sạn (`admin/danh-gia/index.php`):** Kiểm duyệt, phê duyệt hoặc ẩn đánh giá không hợp lệ.
5. **Kiểm duyệt Đối tác & Khách sạn (`admin/kiem-duyet-khach-san/index.php`):** Xác minh hồ sơ đăng ký đối tác (`YEU_CAU_HOP_TAC`), duyệt/từ chối khách sạn mới và ghi `LICH_SU_KIEM_DUYET_KHACHSAN`.
6. **Hợp đồng Đối tác (`admin/kiem-duyet-khach-san/hop-dong.php`):** Theo dõi trạng thái hợp đồng đối tác (`HOP_DONG_DOI_TAC`).
7. **Kiểm duyệt Ảnh (`admin/kiem-duyet-anh/index.php`):** Duyệt chất lượng hình ảnh khách sạn và hạng phòng trước khi hiển thị công khai.
8. **Kiểm kê Dữ liệu Khách sạn (`admin/khach-san/kiem-ke-du-lieu.php`):** Rà soát tính đầy đủ tọa độ, giá, tồn phòng và dịch vụ của từng cơ sở lưu trú.
9. **Nhật ký Thanh toán (`admin/thanh-toan/index.php`):** Tra cứu giao dịch thanh toán phục vụ đối soát và hỗ trợ khách hàng.
10. **Yêu cầu Hoàn tiền (`admin/hoan-tien/index.php`):** Tiếp nhận, thẩm định và cập nhật tiến độ xử lý yêu cầu hoàn tiền (`HOANTIEN`).
11. **Chiết khấu Hoa hồng (`admin/hoa-hong/index.php`):** Quản lý và đối soát chiết khấu hoa hồng nền tảng (`CAU_HINH_HOA_HONG`, `HOA_HONG_DON`).
12. **Cẩm nang Du lịch (`admin/cam-nang/index.php`):** Quản lý nội dung bài viết cẩm nang du lịch (`CAM_NANG_DU_LICH`).

---

## 5. CHỨC NĂNG PHÂN KHU QUẢN TRỊ VIÊN TỔNG (ADMIN TỔNG — 23 TUYẾN)

Tài khoản `admin` / `super_admin` có toàn quyền quản trị hệ thống, bao gồm toàn bộ chức năng vận hành/kho và các phân hệ đặc quyền:

- **Tổng quan & Thống kê Tài chính 6 Phạm vi (`admin/index.php`, `admin/dashboard/index.php`, `export-excel.php`, `export-pdf.php`, `admin/khach-san/bao-cao.php`):**
  - Hỗ trợ bộ lọc 6 phạm vi dữ liệu: `operational` (vận hành hiện tại), `internal_thesis` (nội bộ đồ án), `sandbox` (VNPay Sandbox), `historical_demo` (lịch sử mẫu 46 KS ẩn), `commercial_verified` (thương mại đã xác minh — hiện `0đ`), và `all`.
  - Xuất báo cáo **Excel (`.xlsx`), PDF, CSV** khớp 100% số liệu giao diện (`18/18` kiểm chứng đối soát).
- **Phân loại Dữ liệu (`admin/dashboard/phan-loai-du-lieu.php`):** Gắn nhãn môi trường và trạng thái xác minh dữ liệu kèm nhật ký kiểm toán `LICH_SU_PHAN_LOAI_DU_LIEU`.
- **Quản lý Toàn diện Khách sạn, Phòng, Giá, Tồn, Dịch vụ & Đơn đặt (`admin/khach-san/`, `admin/loai-phong/`, `admin/gia-phong/`, `admin/ton-phong/`, `admin/dich-vu/`, `admin/dat-phong/`):** Giám sát và can thiệp quản trị trên mọi cơ sở lưu trú.
- **Kiểm thử VNPay Sandbox (`admin/thanh-toan/vnpay-sandbox-test.php`):** Công cụ kiểm tra cấu hình và luồng ký HMAC-SHA512 VNPay Sandbox (chỉ Admin Tổng).
- **Khuyến mãi & Danh mục Dùng chung (`admin/danh-muc/index.php`):** Quản trị tỉnh/thành (`TINH_THANH`), đơn vị hành chính (`DON_VI_HANH_CHINH`), tiện nghi (`TIENNGHI`), mã giảm giá (`MA_GIAM_GIA`) và khuyến mãi (`KHUYENMAI`).
- **Người dùng & Phân quyền (`admin/nguoi-dung/index.php`):** Quản lý tài khoản, khóa/mở khóa, đổi vai trò, phân công khách sạn cho `hotel_admin` (`PHANCONG_ADMIN_KHACHSAN`) và ghi nhật ký `LICH_SU_QUAN_TRI_TAI_KHOAN`.

---

## 6. MÔ-ĐUN AI & HỆ TƯ VẤN (`BookingOne_AI`)

| Thành phần AI | Tệp mã nguồn | Cơ chế & Kết quả kiểm chứng |
|---|---|---|
| **Gợi ý theo nội dung (Content-Based)** | `BookingOne_AI/src/goi_y_theo_noi_dung.py` | Vector đặc trưng có trọng số (giá, sức chứa, diện tích, sao, đánh giá trung tính `0.75`, 32 tiện nghi multi-hot) + `cosine_similarity` + lọc cứng tồn kho `PHONG_TON` & giá `GIA_PHONG`. |
| **Đo khoảng cách địa lý** | `BookingOne_AI/src/tinh_khoang_cach.py` | Công thức cầu lớn **Haversine (`R = 6,371.0 km`)**; điểm gần `DistanceScore = 1 / (1 + d_km / 5.0)`. |
| **Gợi ý kết hợp (Hybrid)** | `BookingOne_AI/src/goi_y_ket_hop.py` | `0.40 Content + 0.25 Price + 0.20 Distance + 0.15 Amenity`; đánh giá 44 truy vấn (Track 1: 20q, Track 2: 24q) + 5 tiêu chí độc lập `IC-1..IC-5` (`IC-5` Top-1 Pareto đạt `57.14%` trên Track 2). |
| **Gợi ý dịch vụ đi kèm** | `BookingOne_AI/src/goi_y_dich_vu.py` | Chấm điểm theo ngữ cảnh chuyến đi trên 46 dịch vụ sạch (37 active); đồng bộ 2 chiều quy tắc luân chuyển Trả phòng muộn `#96` với PHP. |
| **Benchmark ML dự đoán giá (Kaggle EUR)** | `BookingOne_AI/src/benchmark_ml_bc162.py` | `117,181` dòng sạch, chia thời gian 70/15/15, `0` data leakage: **XGBoost** dẫn đầu Test (`MAE = 26.0158 EUR`, `RMSE = 33.7573 EUR`, `R² = 0.5815`). Tuyệt đối không dùng cho Checkout VNĐ. |
| **Cổng sẵn sàng ML VNĐ** | `BookingOne_AI/src/xay_dung_du_lieu_gia_vnd.py` | Kích hoạt `Anti-Inflation Guard` loại `2,196` dòng lịch phẳng; trả về trung thực **`CHUA_DU_DU_LIEU`** (`6` điểm giá độc lập, `4` KS công khai, `0` biến động mùa vụ, `0` đơn thương mại xác minh). |

---

## 7. TÓM TẮT LƯỢC ĐỒ CƠ SỞ DỮ LIỆU (`ql_datphongkhachsan`: 60 BẢNG + 3 VIEW)

- **Nhóm A — `39` Bảng Nghiệp vụ Lõi:**
  - *Người dùng & Đối tác (5):* `nguoidung`, `doitac`, `hop_dong_doi_tac`, `tai_lieu_doitac`, `yeu_cau_hop_tac`.
  - *Danh mục Địa lý & Tiện ích (5):* `tinh_thanh`, `don_vi_hanh_chinh`, `tiennghi`, `dichvu`, `cam_nang_du_lich`.
  - *Khách sạn, Hạng phòng & Đa phương tiện (10):* `khachsan`, `anh_khachsan`, `chinhsach_khachsan`, `khachsan_tiennghi`, `khachsan_dichvu`, `loai_phong`, `anh_loai_phong`, `loai_phong_tiennghi`, `loai_phong_dichvu`, `yeuthich_khachsan`.
  - *Giá, Tồn phòng & Khuyến mãi (4):* `gia_phong`, `phong_ton`, `khuyenmai`, `ma_giam_gia`.
  - *Đặt phòng, Lưu trú, Tư vấn & Đánh giá (9):* `datphong`, `datphong_phong`, `datphong_gia_phong`, `datphong_dichvu`, `khach_o`, `huy_datphong`, `danhgia`, `yeu_cau_dat_phong`, `yeu_cau_dat_phong_dichvu`.
  - *Thanh toán, Hoàn tiền & Hoa hồng (6):* `thanhtoan`, `hoantien`, `cau_hinh_hoa_hong`, `hoa_hong_don`, `ky_quyet_toan_hoa_hong`, `chi_tiet_quyet_toan_hoa_hong`.
- **Nhóm B — `21` Bảng Kiểm toán, Lịch sử, Bảo mật & Hỗ trợ Vận hành:**
  - *15 bảng nhật ký lịch sử:* `lich_su_chay_tac_vu_giu_phong`, `lich_su_chinh_sach_thanh_toan`, `lich_su_gia_phong`, `lich_su_giu_phong`, `lich_su_hoa_hong`, `lich_su_ho_tro_don`, `lich_su_kiem_duyet_khachsan`, `lich_su_kiem_duyet_loai_phong`, `lich_su_phan_loai_du_lieu`, `lich_su_quan_tri_tai_khoan`, `lich_su_quyet_toan_hoa_hong`, `lich_su_ton_phong`, `lich_su_xac_minh_doitac`, `lich_su_yeu_cau_dat_phong`, `lich_su_yeu_cau_hop_tac`.
  - *3 bảng bảo mật & phân quyền:* `password_reset_rate_limit`, `password_reset_tokens`, `phancong_admin_khachsan`.
  - *3 bảng hỗ trợ vận hành:* `email_log`, `khachsan_da_xem`, `ung_vien_khach_san`.
- **Nhóm C — `3` Khung nhìn (Views, `SQL SECURITY INVOKER`):** `view_datphong_gan_day`, `view_doanh_thu_ngay`, `view_khachsan_gia_thap_nhat`.
