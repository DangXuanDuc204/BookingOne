# ĐẶC TẢ USE CASE CHI TIẾT — HỆ THỐNG BOOKINGONE (BC168)

- **Phiên bản mã nguồn tham chiếu:** `BookingOne` Official (`main@02384bf`)
- **Cơ sở phân quyền (RBAC):** `booking_khach_san/includes/auth.php` (`customer`, `hotel_admin`, `operator`, `admin`/`super_admin`)
- **Phạm vi tài liệu:** Đặc tả chi tiết 10 Use Case cốt lõi phục vụ Chương Phân tích & Thiết kế Hệ thống (Khóa luận tốt nghiệp).

---

## Tổng hợp Danh mục 10 Use Case Cốt lõi

| Mã UC | Tên Use Case | Actor chính | Actor phụ / Hệ thống ngoài | Mã nguồn kiểm chứng |
| :--- | :--- | :--- | :--- | :--- |
| **UC-01** | Đăng nhập, Google OAuth 2.0 & Quản lý phiên | Tất cả vai trò (`customer`, `hotel_admin`, `operator`, `admin`) | Google OAuth 2.0, MariaDB | `dang-nhap.php`, `google-callback.php`, `includes/auth.php` |
| **UC-02** | Tìm kiếm, Lọc khách sạn & Bản đồ vị trí | Khách hàng (`customer` / `guest`) | MapLibre GL JS, MariaDB | `tim-kiem.php`, `khach-san.php`, `includes/inventory-functions.php` |
| **UC-03** | Tư vấn Gợi ý Phòng & Dịch vụ AI Hybrid | Khách hàng (`customer` / `guest`) | Flask AI `:5000` (`bookingone_ai_ro`) | `goi-y-khach-san.php`, `BookingOne_AI/src/api_goi_y.py`, `goi_y_ket_hop.py` |
| **UC-04** | Đặt phòng Trực tuyến & Khóa tồn phòng `FOR UPDATE` | Khách hàng (`customer` / `guest`) | Gmail SMTP, MariaDB | `dat-phong.php`, `xu-ly-dat-phong.php`, `includes/inventory-functions.php` |
| **UC-05** | Đặt Dịch vụ phụ trợ & Kiểm soát Trả phòng muộn 15:00 (#96) | Khách hàng (`customer`), Đối tác KS (`hotel_admin`) | Flask AI `:5000`, MariaDB | `includes/service-functions.php`, `xu-ly-dat-phong.php` |
| **UC-06** | Thanh toán VNPAY Sandbox & Xử lý IPN Server-to-Server | Khách hàng (`customer`), VNPAY Sandbox | VNPAY Sandbox API v2.1.0, Gmail SMTP | `vnpay-create-payment.php`, `vnpay-ipn.php`, `includes/vnpay-functions.php` |
| **UC-07** | Hủy đơn & Đổi ngày Lưu trú (Failure Invariance) | Khách hàng (`customer`), Nhân viên Vận hành (`operator`) | Gmail SMTP, MariaDB | `huy-dat-phong.php`, `xu-ly-doi-ngay-dat-phong.php`, `includes/booking-ops-functions.php` |
| **UC-08** | Điều phối Yêu cầu Tư vấn Khách sạn Tham khảo | Nhân viên Vận hành (`operator`), Đối tác KS (`hotel_admin`) | Khách hàng, Gmail SMTP | `yeu-cau-dat-phong.php`, `admin/yeu-cau-dat-phong/index.php` |
| **UC-09** | Quản lý Giá phòng, Lịch Tồn kho & Gia hạn Rolling 365 ngày | Đối tác KS (`hotel_admin`), Admin Tổng (`admin`) | Windows Task Scheduler | `admin/gia-phong/`, `admin/ton-phong/`, `cron_extend_rolling_calendar.php` |
| **UC-10** | Giải phóng Giữ chỗ Quá hạn An toàn (9 Tiêu chí BC165) & Hoa hồng | Admin Tổng (`admin`), Nhân viên Vận hành (`operator`) | Windows Task Scheduler (Disabled) | `cron_release_expired_holds.php`, `includes/booking-hold-functions.php`, `admin/hoa-hong/` |

---

## Chi tiết Đặc tả 10 Use Case

### UC-01: Đăng nhập, Google OAuth 2.0 & Quản lý Phiên Bảo mật

| Thuộc tính | Nội dung đặc tả |
| :--- | :--- |
| **Actor** | Chính: Người dùng (`customer`, `hotel_admin`, `operator`, `admin`). Phụ: Google OAuth 2.0. |
| **Tiền điều kiện (Precondition)** | Người dùng có tài khoản `NGUOIDUNG.Trang_Thai = 'active'` (hoặc tài khoản Google hợp lệ). Trong môi trường Production (`APP_ENV=production` hoặc `VNPAY_ALLOW_PRODUCTION=1`), tài khoản `@test.local` bị chặn fail-closed. |
| **Luồng chính (Main Flow)** | 1. Người dùng mở `dang-nhap.php` và chọn đăng nhập bằng Email/Mật khẩu hoặc nút "Đăng nhập với Google".<br>2. Với Email/Mật khẩu: hệ thống kiểm tra CSRF token, kiểm tra `isTestLocalLoginBlocked()`, truy vấn `NGUOIDUNG` và xác minh mật khẩu bằng `password_verify()`.<br>3. Với Google OAuth: `google-login.php` sinh CSRF `state`, chuyển hướng tới Google; `google-callback.php` xác minh `state`, đổi `code` lấy token và xác thực hồ sơ email.<br>4. Hệ thống gọi `loginUser()`: thực hiện `session_regenerate_id(true)`, tính `AuthPwdFp = sha256('bo_auth_pwd_v1|' . Mat_Khau_Hash)`, xoay vòng `csrf_token` và lưu `UserId`, `UserRole`.<br>5. Điều hướng tự động theo vai trò: `admin`/`operator`/`hotel_admin` về `admin/index.php`, `customer` về `index.php`. |
| **Luồng thay thế / Ngoại lệ (Alternate / Exception Flow)** | - **E1 (Sai mật khẩu / tài khoản bị khóa):** Từ chối đăng nhập, hiển thị thông báo lỗi chung.<br>- **E2 (Sai OAuth state / người dùng hủy):** `google-callback.php` lưu flash error và chuyển về `dang-nhap.php?oauth_error=invalid_state`.<br>- **E3 (Trùng email chưa liên kết Google):** Chuyển về `dang-nhap.php?google_link=1` yêu cầu xác nhận liên kết.<br>- **E4 (Đổi mật khẩu ở thiết bị khác — BC166 SEC-01):** `syncCurrentSessionWithDatabase()` phát hiện lệch `AuthPwdFp`, gọi `invalidateCurrentSession()` buộc đăng nhập lại.<br>- **E5 (Truy cập vượt quyền RBAC):** Trả đúng mã HTTP `403 Forbidden` (HTML chuẩn hoặc JSON 403 cho API/AJAX) qua `renderBookingOne403Page()`. |
| **Hậu điều kiện (Postcondition)** | Phiên làm việc hợp lệ được thiết lập kèm `AuthPwdFp` và `csrf_token` mới; mọi phiên cũ nếu đổi mật khẩu bị vô hiệu hóa tức thì. |

---

### UC-02: Tìm kiếm, Lọc khách sạn & Bản đồ vị trí

| Thuộc tính | Nội dung đặc tả |
| :--- | :--- |
| **Actor** | Chính: Khách hàng (`customer` / `guest`). Phụ: MapLibre GL JS / OpenStreetMap Tiles. |
| **Tiền điều kiện (Precondition)** | Cơ sở dữ liệu có danh mục `KHACHSAN` (`active` và `reference`), lịch giá `GIA_PHONG` và lịch tồn kho `PHONG_TON`. |
| **Luồng chính (Main Flow)** | 1. Khách hàng nhập điểm đến (tỉnh thành / từ khóa / chọn tọa độ trên bản đồ MapLibre), ngày nhận phòng (`checkin`), ngày trả phòng (`checkout`), số người lớn, trẻ em, số phòng và bộ lọc (khoảng giá, hạng sao, tiện nghi).<br>2. Hệ thống kiểm tra hợp lệ khoảng ngày bằng `boValidateStayDateRange()`.<br>3. Truy vấn `KHACHSAN`, `LOAI_PHONG`, `GIA_PHONG` (tính giá thực nhiều đêm) và `PHONG_TON` (tính tồn khả dụng hiệu dụng sau khi trừ suất trả phòng muộn `#96`).<br>4. Phân tách rõ hai nhóm kết quả: khách sạn đủ điều kiện đặt trực tuyến (`active` + sẵn sàng thương mại) và khách sạn tham khảo (`reference` — chỉ mở nút Gửi yêu cầu tư vấn).<br>5. Hiển thị danh sách thẻ khách sạn kèm bản đồ vị trí và giá trung bình/đêm thực tế. |
| **Luồng thay thế / Ngoại lệ (Alternate / Exception Flow)** | - **E1 (Ngày lưu trú không hợp lệ / quá khứ):** Báo lỗi ngay tại form, không truy vấn tồn kho.<br>- **E2 (Không có khách sạn khớp bộ lọc):** Hiển thị trạng thái trống, gợi ý nới lỏng tiêu chí hoặc chuyển sang công cụ Tư vấn AI Hybrid (`goi-y-khach-san.php`).<br>- **E3 (Khách sạn thiếu tọa độ xác minh):** Không hiển thị vị trí giả trên bản đồ, giữ `khoang_cach_km = null`. |
| **Hậu điều kiện (Postcondition)** | Khách hàng xem được danh sách khách sạn/phòng trung thực với giá MySQL và tồn phòng khả dụng theo thời gian thực. |

---

### UC-03: Tư vấn Gợi ý Phòng & Dịch vụ AI Hybrid

| Thuộc tính | Nội dung đặc tả |
| :--- | :--- |
| **Actor** | Chính: Khách hàng (`customer` / `guest`). Phụ: Flask Hybrid AI Service (`:5000`, `bookingone_ai_ro`). |
| **Tiền điều kiện (Precondition)** | Dịch vụ Flask `BookingOne_AI/src/api_goi_y.py` đang hoạt động tại `:5000` và kết nối thành công tới MariaDB bằng tài khoản chỉ đọc `bookingone_ai_ro`. |
| **Luồng chính (Main Flow)** | 1. Khách hàng mở `goi-y-khach-san.php`, nhập tỉnh thành, ngày lưu trú, số khách/phòng, ngân sách phòng, ngân sách dịch vụ, tiện nghi mong muốn và (tùy chọn) tọa độ điểm đến.<br>2. PHP gửi HTTP `POST /api/recommendations` (JSON) sang Flask `:5000`.<br>3. Flask xác thực CORS, tải danh mục trực tiếp từ MySQL (0 ghi dữ liệu), lọc cứng theo sức chứa, lịch giá `GIA_PHONG` đủ mọi đêm và tồn phòng `PHONG_TON` đã trừ suất giữ chỗ trả phòng muộn `#96` (Chiều 2).<br>4. `HybridRoomRecommender` tính 4 thành phần chuẩn hóa `[0, 1]`: `Content` (TF-IDF Cosine, 0.40), `Price` (giá thực `GIA_PHONG`, 0.25), `Distance` (Haversine `R=6,371 km`, 0.20), `Amenity` (0.15).<br>5. `ServiceRecommender` xếp hạng dịch vụ phụ trợ đã xác minh của đúng khách sạn (kèm kiểm tra quỹ quay vòng `#96` Chiều 1).<br>6. Flask trả JSON Top-N loại phòng kèm điểm thành phần và lời giải thích; PHP hiển thị trực quan cho khách chọn Đặt phòng hoặc Gửi tư vấn. |
| **Luồng thay thế / Ngoại lệ (Alternate / Exception Flow)** | - **A1 (Thiếu tọa độ điểm đến hoặc khách sạn có `Vi_Do`/`Kinh_Do` NULL):** Không tạo số km giả; tự động gọi `_redistribute_weights_without_distance()` phân bổ lại trọng số `0.20` theo đúng tỷ lệ cho `Content`, `Price`, `Amenity`.<br>- **E1 (Client ngoài gửi `exclude_booking_id > 0` không có `X-BookingOne-Internal-Token` hợp lệ):** Flask chặn fail-closed với HTTP `403` (`unauthorized_exclude_booking_id`).<br>- **E2 (Flask `:5000` không phản hồi / timeout):** PHP hiển thị thông báo thân thiện và hướng dẫn dùng tìm kiếm chuẩn (`tim-kiem.php`). |
| **Hậu điều kiện (Postcondition)** | Khách hàng nhận được danh sách Top-N gợi ý có giải thích minh bạch, đồng bộ 100% giá và tồn phòng với MySQL. |

---

### UC-04: Đặt phòng Trực tuyến & Khóa Tồn phòng `FOR UPDATE`

| Thuộc tính | Nội dung đặc tả |
| :--- | :--- |
| **Actor** | Chính: Khách hàng (`customer` / `guest`). Phụ: MariaDB InnoDB, Gmail SMTP. |
| **Tiền điều kiện (Precondition)** | Khách sạn đang `active`, đạt đủ 5 tiêu chí `READY_FOR_REAL_BOOKING` (`assessHotelRealBookingReadiness`) và có chính sách đặt cọc đã xác minh (`getHotelDepositPolicy`). |
| **Luồng chính (Main Flow)** | 1. Khách hàng mở `dat-phong.php`, điền thông tin liên hệ, chọn dịch vụ phụ trợ, mã giảm giá (nếu có), phương thức thanh toán (`pay_at_hotel`, `vnpay_deposit`, `vnpay_full`) và nhấn Xác nhận đặt phòng (`POST xu-ly-dat-phong.php`).<br>2. Backend xác thực CSRF, khoảng ngày, sức chứa `checkRoomCapacity()`, dịch vụ `validateAndCalculateBookingServices()` và tính lại toàn bộ tiền phòng từ `GIA_PHONG` + thuế VAT/phí đối tác (không tin giá client).<br>3. Kiểm tra chống gửi trùng bằng `Idempotency_Key` (`uniq_datphong_idempotency`).<br>4. Mở Transaction InnoDB (`BEGIN`), khóa các dòng `PHONG_TON` theo thứ tự `Ngay_Luu_Tru ASC` bằng `SELECT ... FOR UPDATE`, kiểm tra đủ tồn mọi đêm kể cả quỹ trả phòng muộn `#96`.<br>5. Trừ tồn kho (`decreaseInventory`), chèn `DATPHONG` (gán `Thoi_Han_Giu_Cho`), `DATPHONG_PHONG`, `DATPHONG_DICHVU`, `THANHTOAN` (`cho_thanh_toan`), ghi `LICH_SU_GIU_PHONG` (`hold_created`) và `COMMIT`.<br>6. Gửi email xác nhận qua SMTP (nếu không thuộc môi trường test) và chuyển hướng sang `dat-phong-thanh-cong.php` hoặc trang khởi tạo VNPAY. |
| **Luồng thay thế / Ngoại lệ (Alternate / Exception Flow)** | - **E1 (Double-submit cùng `Idempotency_Key`):** Chuyển thẳng tới `dat-phong-thanh-cong.php?dup_prevented=1`, không tạo đơn trùng và không trừ tồn lần 2.<br>- **E2 (Hai khách đặt cùng phòng cuối cùng — Race condition):** Phiên thứ 2 chờ khóa `FOR UPDATE`, sau khi phiên 1 commit thấy `So_Phong_Con_Trong = 0`, thực hiện `ROLLBACK` và báo hết phòng.<br>- **E3 (Khách sạn chưa đạt 5 tiêu chí sẵn sàng hoặc vi phạm chính sách cọc):** Chặn đặt trực tiếp, hướng dẫn gửi yêu cầu tư vấn.<br>- **E4 (Vướng quỹ quay vòng Trả phòng muộn `#96`):** `ROLLBACK` và báo rõ lý do `late_checkout_turnover_reserved`. |
| **Hậu điều kiện (Postcondition)** | Đơn `DATPHONG` được lưu ở trạng thái `cho_xac_nhan` / `chua_thanh_toan`, tồn kho `PHONG_TON` được giữ chỗ an toàn với thời hạn `Thoi_Han_Giu_Cho`. |

---

### UC-05: Đặt Dịch vụ phụ trợ & Kiểm soát Trả phòng muộn 15:00 (#96)

| Thuộc tính | Nội dung đặc tả |
| :--- | :--- |
| **Actor** | Chính: Khách hàng (`customer`). Phụ: Đối tác KS (`hotel_admin`), MariaDB, Flask AI `:5000`. |
| **Tiền điều kiện (Precondition)** | Dịch vụ thuộc đúng `Ma_Khach_San` của đơn đặt phòng và đang hoạt động. Giờ trả phòng tiêu chuẩn `12:00`, nhận phòng `14:00`, trả muộn `#96` đến `15:00` (trùng khung nhận phòng +60 phút). |
| **Luồng chính (Main Flow)** | 1. Khách hàng chọn dịch vụ phụ trợ (trong lúc đặt phòng hoặc bổ sung sau khi đã có đơn qua `boAddLateCheckoutServiceToBooking()`).<br>2. Hệ thống xác minh quyền sở hữu đơn, kiểm tra đơn giá từ bảng `DICHVU` của MySQL.<br>3. Nếu có dịch vụ Trả phòng muộn 15:00 (`#96`): hệ thống khóa dòng `PHONG_TON` ngày trả phòng `D` (`FOR UPDATE`) và gọi `boEvaluateLateCheckoutAvailability()` (Chiều 1).<br>4. Tính `remaining_turnover_slots = raw_avail(D) - existing_late_checkout_rooms(D)` (bao gồm cả đơn đặt tường minh `#96` và hạng Suite đã kèm trả muộn).<br>5. Khi đủ suất quay vòng: ghi `DATPHONG_DICHVU`, cập nhật `Tong_Tien` và `COMMIT`.<br>6. Từ thời điểm đó, mọi lượt tìm kiếm/đặt phòng/AI nhận phòng ngày `D` (Chiều 2 — `boEvaluateArrivalCapacityWithLateCheckout()` & Flask `/api/room-availability`) tự động trừ đi số phòng đang giữ trả muộn `#96`. |
| **Luồng thay thế / Ngoại lệ (Alternate / Exception Flow)** | - **E1 (Hết suất quay vòng ngày `D` — Chiều 1):** Trả HTTP `409 Conflict`, từ chối thêm dịch vụ `#96`.<br>- **E2 (Khách khác đặt nhận phòng ngày `D` vượt `effective_avail` — Chiều 2):** Chặn đặt phòng với mã lỗi `late_checkout_turnover_reserved`.<br>- **E3 (Hotel Admin giảm `Tong_So_Phong` hoặc bật bảo trì ảnh hưởng quỹ `#96`):** `boAssertInventoryUpdateRespectsLateCheckout()` chặn cập nhật để bảo toàn cam kết với khách. |
| **Hậu điều kiện (Postcondition)** | Quỹ phòng quay vòng ngày trả phòng được bảo vệ nhất quán 2 chiều giữa PHP Checkout, Admin Inventory và Flask AI. |

---

### UC-06: Thanh toán VNPAY Sandbox & Xử lý IPN Server-to-Server

| Thuộc tính | Nội dung đặc tả |
| :--- | :--- |
| **Actor** | Chính: Khách hàng (`customer`), VNPAY Sandbox API v2.1.0. Phụ: Gmail SMTP, MariaDB. |
| **Tiền điều kiện (Precondition)** | `VNPAY_ALLOW_PRODUCTION = 0` (`LIVE = OFF`), URL là `sandbox.vnpayment.vn`, file bí mật `storage_secure_config/vnpay_merchant.local.env` ngoài webroot hợp lệ, tài khoản được phép qua `canExecuteVnpaySandboxPayment()`, đơn chưa hủy và chưa hết hạn giữ chỗ. |
| **Luồng chính (Main Flow)** | 1. Khách hàng chọn thanh toán đặt cọc hoặc 100% (`vnpay-create-payment.php`).<br>2. `createVnpayTransactionAndUrl()` khóa `DATPHONG FOR UPDATE`, kiểm tra chính sách thanh toán đối tác (không thu tiền với 144 KS `reference`), tính số tiền còn lại, sinh `vnp_TxnRef` duy nhất (kèm chống trùng `Idempotency_Key` và double-click 3s), chèn `THANHTOAN` (`cho_thanh_toan`) và tạo URL ký HMAC-SHA512.<br>3. Khách hàng hoàn tất thanh toán thẻ test trên cổng VNPAY Sandbox.<br>4. VNPAY gọi Server-to-Server `GET /vnpay-ipn.php` (`processVnpayIpn()`): xác minh HMAC-SHA512, `vnp_TmnCode`, khóa `THANHTOAN` và `DATPHONG FOR UPDATE`, đối chiếu `vnp_Amount`.<br>5. Cập nhật `THANHTOAN.Trang_Thai = 'thanh_cong'`, tính lại `Trang_Thai_Thanh_Toan` (`dat_coc` hoặc `da_thanh_toan`). Nếu thanh toán đủ 100% từ `cho_xac_nhan`, tự động gọi `confirmHeldInventory()` và cấp mã `VNP-AUTO-...`.<br>6. Ghi log `vnpay_ipn_requests.log`, đồng bộ nguồn gốc dữ liệu (`boEnsureVnpayRecordProvenance`), gửi email xác nhận và trả JSON `{"RspCode":"00","Message":"Confirm Success"}`.<br>7. Trình duyệt quay về `vnpay-return.php` — trang này CHỈ đọc kết quả từ CSDL để hiển thị, tuyệt đối không tự ghi nhận thanh toán từ tham số URL. |
| **Luồng thay thế / Ngoại lệ (Alternate / Exception Flow)** | - **E1 (Sai chữ ký HMAC / sai TmnCode / sai số tiền):** Trả `RspCode: 97` hoặc `04`, `ROLLBACK`.<br>- **E2 (IPN trùng lặp cho giao dịch đã xử lý):** Trả `RspCode: 02` (`Order already confirmed`), không cộng tiền 2 lần.<br>- **E3 (IPN thành công đến MUỘN sau khi Hold đã hết hạn/giải phóng — Criterion 9):** `boGuardLateVnpayCallbackAfterHoldRelease()` giữ nguyên trạng thái `da_huy` và không trừ ngầm `PHONG_TON`; lưu bằng chứng thanh toán an toàn + đánh dấu cảnh báo đối soát trong `DATPHONG`, `LICH_SU_GIU_PHONG` và JSONL. |
| **Hậu điều kiện (Postcondition)** | Trạng thái thanh toán và giữ chỗ được cập nhật duy nhất qua IPN đã xác thực; mọi ngoại lệ đến muộn đều được giữ bằng chứng để đối soát. |

---

### UC-07: Hủy đơn & Đổi ngày Lưu trú (Failure Invariance)

| Thuộc tính | Nội dung đặc tả |
| :--- | :--- |
| **Actor** | Chính: Khách hàng (`customer`) hoặc Nhân viên Vận hành (`operator` / `admin` ở chế độ hỗ trợ). Phụ: MariaDB, Gmail SMTP. |
| **Tiền điều kiện (Precondition)** | Người dùng đã đăng nhập (`requireLogin()`), là chủ đơn hoặc có vai trò `operator`/`admin`. Đơn đang ở trạng thái hợp lệ (`cho_xac_nhan` hoặc `da_xac_nhan`). |
| **Luồng chính (Main Flow)** | **Nhánh Hủy đơn (`executeBookingCancellation`):**<br>1. Xác thực CSRF, quyền sở hữu và tính mức hoàn tiền theo `calculateCancelRefund()`.<br>2. Mở Transaction: hoàn trả tồn kho `increaseInventory()`, cập nhật `DATPHONG = 'da_huy'`, ghi `HUY_DATPHONG`, tạo bản ghi `HOANTIEN` (`cho_xu_ly`) nếu đã phát sinh tiền thanh toán xác nhận, rồi `COMMIT`.<br>**Nhánh Đổi ngày (`executeBookingDateChange`):**<br>1. Kiểm tra định dạng ngày mới, chống trùng ngày cũ (`same_dates`).<br>2. Mở Transaction (hoặc `SAVEPOINT bo_date_change_sp`), thực hiện **Khóa Level 1** trên dải hợp nhất `PHONG_TON` (ngày cũ + ngày mới, `ORDER BY Ngay_Luu_Tru ASC FOR UPDATE`) trước **Khóa Level 2** trên `DATPHONG FOR UPDATE` để triệt tiêu deadlock.<br>3. Tính lại giá `GIA_PHONG` cho ngày mới, hoàn tạm tồn ngày cũ, kiểm tra tồn ngày mới kèm bảo vệ `#96` (loại trừ chính `booking_id`).<br>4. Trừ tồn ngày mới, cập nhật `DATPHONG`, `Tong_Tien`, đồng bộ snapshot hoa hồng và `COMMIT`. |
| **Luồng thay thế / Ngoại lệ (Alternate / Exception Flow)** | - **E1 (Đổi ngày thất bại do thiếu giá `GIA_PHONG`, hết phòng hoặc trùng quỹ `#96`):** Gọi `$rollbackStep()` (`ROLLBACK` hoặc `ROLLBACK TO SAVEPOINT`). Toàn bộ ngày cũ, số tiền cũ và tồn phòng cũ bất biến 100% (*Failure Invariance*), trả HTTP `409` / thông báo lỗi.<br>- **E2 (Truy cập trái phép đơn của người khác):** Trả HTTP `403 Forbidden`. |
| **Hậu điều kiện (Postcondition)** | Tồn kho và trạng thái đơn nhất quán tuyệt đối; nếu đổi ngày thất bại, khách không bị mất phòng cũ. |

---

### UC-08: Điều phối Yêu cầu Tư vấn Khách sạn Tham khảo

| Thuộc tính | Nội dung đặc tả |
| :--- | :--- |
| **Actor** | Chính: Nhân viên Vận hành (`operator`), Đối tác KS (`hotel_admin` theo phạm vi KS). Phụ: Khách hàng, Gmail SMTP. |
| **Tiền điều kiện (Precondition)** | Khách hàng đã gửi yêu cầu tư vấn từ `yeu-cau-dat-phong.php` cho khách sạn tham khảo (`reference`) — lưu tại `YEU_CAU_DAT_PHONG` (0 thu tiền, 0 trừ tồn kho). |
| **Luồng chính (Main Flow)** | 1. Operator/Hotel Admin truy cập `admin/yeu-cau-dat-phong/index.php` (Hotel Admin bị chặn HTTP `403` nếu truy cập yêu cầu ngoài KS được giao).<br>2. Xem chi tiết yêu cầu, ngày lưu trú, dịch vụ đi kèm (`YEU_CAU_DAT_PHONG_DICHVU`) và liên hệ xác nhận với khách sạn.<br>3. Cập nhật trạng thái tuần tự (`moi` -> `da_lien_he` -> `da_xac_nhan` hoặc `tu_choi`) kèm nguồn xác nhận và bằng chứng.<br>4. Ghi lịch sử kiểm toán vào `LICH_SU_YEU_CAU_DAT_PHONG` và gửi email thông báo kết quả tới khách hàng. |
| **Luồng thay thế / Ngoại lệ (Alternate / Exception Flow)** | - **A1 (Yêu cầu đã qua ngày trả phòng `Ngay_Tra < Hôm nay` — BC165):** Sử dụng thao tác `boCloseExpiredConsultationRequest()` ("Đóng do quá hạn lưu trú"): bắt buộc nhập lý do >= 5 ký tự, chuyển `Trang_Thai = 'tu_choi'` (tuyệt đối không đánh dấu thành công), đồng bộ đóng dịch vụ đi kèm sang `tu_choi`, ghi kiểm toán và **KHÔNG gửi email khách hàng**.<br>- **E1 (Cập nhật đồng thời bởi 2 phiên):** Khóa `FOR UPDATE` + kiểm tra `rowCount() === 1`, trả HTTP `409` yêu cầu tải lại trang. |
| **Hậu điều kiện (Postcondition)** | Yêu cầu tư vấn được xử lý có đầy đủ dấu vết kiểm toán mà không làm sai lệch tồn kho hay doanh thu thương mại. |

---

### UC-09: Quản lý Giá phòng, Lịch Tồn kho & Gia hạn Rolling 365 ngày

| Thuộc tính | Nội dung đặc tả |
| :--- | :--- |
| **Actor** | Chính: Đối tác KS (`hotel_admin` trong phạm vi KS), Admin Tổng (`admin`). Phụ: Windows Task Scheduler (`BookingOne_ExtendRollingCalendar`). |
| **Tiền điều kiện (Precondition)** | Tài khoản vượt qua `requireInventoryManager()` (với UI) hoặc chạy qua CLI (với tác vụ định kỳ; HTTP bị chặn `403`). |
| **Luồng chính (Main Flow)** | **Nhánh Thủ công (Admin UI):**<br>1. Quản trị viên chọn loại phòng và khoảng ngày tại `admin/gia-phong/` hoặc `admin/ton-phong/`.<br>2. Hệ thống kiểm tra quyền phạm vi KS (`userCanManageRoomType`), kiểm tra không giảm tồn dưới số phòng đã đặt và gọi `boAssertInventoryUpdateRespectsLateCheckout()` bảo vệ `#96`.<br>3. Cập nhật `GIA_PHONG` / `PHONG_TON` trong Transaction và ghi `LICH_SU_TON_PHONG`.<br>**Nhánh Định kỳ (`cron_extend_rolling_calendar.php`):**<br>1. Windows Task Scheduler chạy CLI `--apply --days=365 --max-rows=3000`.<br>2. Lấy khóa đồng thời `GET_LOCK('bookingone_rolling_calendar_extend', 10)`, probe số dòng thiếu của Giá & Tồn, phân bổ ngân sách cân bằng (*water-filling*).<br>3. Chèn bổ sung các ngày tương lai còn thiếu (tuyệt đối 0 ghi đè giá/tồn đã có, 0 phụ thu cuối tuần chưa duyệt), kiểm tra sức khỏe lịch `boGetCalendarHealthDiagnostics()`, giải phóng `RELEASE_LOCK()` và ghi 1 dòng JSONL vào `storage/logs/rolling_calendar_scheduler.log`. |
| **Luồng thay thế / Ngoại lệ (Alternate / Exception Flow)** | - **E1 (Tiến trình Rolling khác đang giữ `GET_LOCK`):** Ghi log `reason='lock_busy'` và thoát an toàn (exit 1).<br>- **E2 (Chạy không truyền `--apply`):** Mặc định chạy `--dry-run` (chỉ xem trước, 0 ghi CSDL).<br>- **E3 (Hotel Admin gửi POST cho KS không thuộc quyền):** Chặn HTTP `403`. |
| **Hậu điều kiện (Postcondition)** | Cửa sổ lịch giá và tồn kho 365 ngày luôn sẵn sàng, nhất quán và có nhật ký kiểm toán đầy đủ. |

---

### UC-10: Giải phóng Giữ chỗ Quá hạn An toàn (9 Tiêu chí BC165) & Quản trị Hoa hồng

| Thuộc tính | Nội dung đặc tả |
| :--- | :--- |
| **Actor** | Chính: Admin Tổng (`admin`), Nhân viên Vận hành (`operator`). Phụ: Windows Task Scheduler (`BookingOne_ReleaseExpiredHolds` — giữ `Disabled` mặc định). |
| **Tiền điều kiện (Precondition)** | Chạy qua CLI (`cron_release_expired_holds.php`) hoặc thao tác quản trị được cấp quyền; với quyết toán hoa hồng bắt buộc `requireAdminStrict()` (`admin`/`super_admin`). |
| **Luồng chính (Main Flow)** | **Giải phóng Hold quá hạn (`boPreviewExpiredBookingHolds` / `executeControlledExpiredHoldRelease`):**<br>1. Lấy khóa đồng thời `GET_LOCK('bookingone_release_holds_lock', 0)` (fail-fast `skipped_locked` / HTTP 409 nếu bận).<br>2. Quét các đơn `cho_xac_nhan`, `Da_Giai_Phong_Giu_Cho = 0`, `Thoi_Han_Giu_Cho IS NOT NULL AND Thoi_Han_Giu_Cho < NOW()`, giới hạn cứng tối đa 50 đơn/lượt.<br>3. Áp dụng 4 lớp lọc an toàn: bỏ qua đơn đã có mã xác nhận KS; miễn nhiễm tuyệt đối đơn có thanh toán/cọc/hoàn tiền (Tiêu chí 2); bỏ qua đơn đang có 1 trong 6 tín hiệu đối soát/IPN (Tiêu chí 4); khóa bảo vệ danh sách `#2, #3, #4, #427, #429, #465` (Tiêu chí 3).<br>4. Ở chế độ `--apply`: khóa `FOR UPDATE`, hoàn tồn `PHONG_TON`, chuyển `DATPHONG = 'da_huy'`, `THANHTOAN = 'that_bai'`, ghi `HUY_DATPHONG`, `LICH_SU_GIU_PHONG`, `LICH_SU_CHAY_TAC_VU_GIU_PHONG` và xuất JSONL (đã che PII + kèm `rollback_payload`) rồi `RELEASE_LOCK()`.<br>**Hoa hồng (`admin/hoa-hong/index.php`):**<br>1. Operator/Admin cấu hình tỷ lệ hoa hồng và xem báo cáo theo 6 phạm vi dữ liệu; Hotel Admin chỉ xem (POST trả HTTP 403).<br>2. Chỉ Admin Tổng được tạo kỳ quyết toán (`create_settlement`) và xác nhận chi trả (`confirm_payout`). |
| **Luồng thay thế / Ngoại lệ (Alternate / Exception Flow)** | - **A1 (Mặc định không truyền `--apply`):** Chạy `--dry-run`, trả bản xem trước JSON với 0 thay đổi CSDL.<br>- **A2 (Ghi đè đơn lẻ đơn bảo vệ `#465`):** Chỉ hợp lệ khi đủ `single_id_explicit=true`, vai trò `admin`/`cli_admin`, lý do >= 8 ký tự và có phê duyệt chủ dự án; các đơn đã thanh toán (`#2, #427, #429`) vẫn miễn nhiễm tuyệt đối kể cả khi ghi đè.<br>- **E1 (Operator cố tạo kỳ quyết toán hoa hồng):** Chặn HTTP `403`. |
| **Hậu điều kiện (Postcondition)** | Tồn kho quá hạn chưa thanh toán được giải phóng an toàn, idempotent, có `rollback_payload` và không ảnh hưởng đơn đã trả tiền hay đơn đang đối soát IPN. |
