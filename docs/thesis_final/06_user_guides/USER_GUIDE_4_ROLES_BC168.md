# Hướng dẫn Sử dụng Hệ thống BookingOne theo 4 Vai trò (BC168)

> **Địa chỉ truy cập cục bộ:** `http://localhost/BookingOne/` (Cổng khách hàng) · `http://localhost/BookingOne/admin/` (Cổng quản trị & vận hành)  
> **Cơ chế bảo mật:** Xác thực `bcrypt` (hoặc Google OAuth 2.0 cho khách hàng), phân quyền RBAC 4 vai trò (`customer`, `hotel_admin`, `operator`, `admin`/`super_admin`), chặn `HTTP 403` khi truy cập ngoài quyền.  
> **Lưu ý riêng tư:** Tài liệu không ghi mật khẩu hay thông tin tài khoản thật. Người chấm thi/kiểm thử sử dụng danh sách tài khoản kiểm thử nội bộ do sinh viên bàn giao riêng khi bảo vệ.

---

## 1. Tổng quan Cổng Truy cập theo 4 Vai trò

| Vai trò | Đường dẫn đăng nhập | Không gian làm việc chính | Phạm vi thao tác |
| :--- | :--- | :--- | :--- |
| **1. Khách hàng (`customer`)** | `/BookingOne/dang-nhap.php` | Trang chủ, Tìm kiếm, Gợi ý AI, Đặt phòng, Tài khoản cá nhân | Tìm phòng, nhận gợi ý AI, đặt phòng/dịch vụ, thanh toán Sandbox, quản lý đơn của chính mình |
| **2. Chủ khách sạn (`hotel_admin`)** | `/BookingOne/admin/dang-nhap.php` | Dashboard Quản trị Khách sạn (`ha-views/*`) | Quản lý thông tin, loại phòng, giá, tồn phòng, đơn đặt & check-in/out **chỉ cho các KS được phân công** |
| **3. Nhân viên vận hành (`operator`)** | `/BookingOne/admin/dang-nhap.php` | Trung tâm Vận hành Nền tảng (`ops-views/*`) | Kiểm duyệt đối tác/KS/ảnh, điều phối yêu cầu tư vấn, hỗ trợ hủy/đổi ngày, hoàn tiền, hoa hồng |
| **4. Quản trị viên Tổng (`admin`)** | `/BookingOne/admin/dang-nhap.php` | Bảng điều khiển Quản trị Toàn hệ thống (`adm-views/*`) | Toàn quyền quản trị tài khoản, phân công KS, danh mục dùng chung, đối soát 6 phạm vi tài chính & xuất báo cáo |

---

## 2. Hướng dẫn Sử dụng cho Khách hàng (`customer`)

### 2.1. Đăng ký, Đăng nhập và Quản lý Hồ sơ
1. Truy cập `dang-ky.php` để tạo tài khoản mới (mật khẩu tự động băm `bcrypt`) hoặc dùng nút **"Đăng nhập với Google"** tại `dang-nhap.php` (Google OAuth 2.0).
2. Khi quên mật khẩu, chọn `quen-mat-khau.php` để nhận liên kết đặt lại qua SMTP. Sau khi đổi mật khẩu, mọi phiên đăng nhập cũ trên thiết bị khác tự động hết hiệu lực (`AuthPwdFp`).
3. Quản lý thông tin cá nhân, hành khách thường đi cùng, danh sách khách sạn yêu thích và lịch sử giao dịch tại thanh điều hướng `tai-khoan.php`.

### 2.2. Tìm kiếm, Ghim Bản đồ và Nhận Gợi ý Phòng/Dịch vụ từ AI Hybrid
1. **Tìm kiếm chuẩn (`tim-kiem.php`):** Nhập tỉnh/thành hoặc tên khách sạn, chọn ngày nhận phòng – trả phòng, số người lớn/trẻ em/phòng và lọc theo khoảng giá, hạng sao, tiện nghi.
2. **Ghim điểm đến trên bản đồ:** Nhấn **"Ghim vị trí trên bản đồ"** (MapLibre GL JS + OpenFreeMap) để chọn địa điểm công tác/du lịch; hệ thống tự động đo khoảng cách Haversine tới từng khách sạn.
3. **Tư vấn AI Hybrid (`goi-y-khach-san.php`):** Nhập ngân sách mong muốn, tiện nghi ưu tiên, mục đích chuyến đi và (tùy chọn) tọa độ điểm đến. Hệ thống gọi Flask AI (`:5000`) trả về danh sách Top-N loại phòng kèm điểm thành phần (*Nội dung, Giá, Khoảng cách, Tiện nghi*) và gợi ý dịch vụ phụ trợ phù hợp.
   - Khách sạn trạng thái **Đang hoạt động (công khai)** hiển thị giá thực theo ngày từ `GIA_PHONG` và nút **Đặt phòng ngay**.
   - Khách sạn trạng thái **Tham khảo (`reference`)** không thu tiền trực tuyến mà mở nút **Gửi yêu cầu tư vấn** (`yeu-cau-dat-phong.php`).

### 2.3. Đặt phòng, Chọn Dịch vụ Phụ trợ và Thanh toán
1. Tại `dat-phong.php`, kiểm tra chi tiết tiền phòng theo từng đêm (lấy 100% từ bảng giá thực `GIA_PHONG`), chọn thêm dịch vụ phụ trợ (ăn sáng, chỗ đậu xe, trả phòng muộn 15:00 `#96` — hệ thống tự kiểm tra quỹ phòng quay vòng hai chiều) và áp mã giảm giá nếu có.
2. Chọn phương thức thanh toán: **Thanh toán tại khách sạn** hoặc **VNPay Sandbox** (đặt cọc / thanh toán toàn bộ).
3. Khi chọn VNPay Sandbox, hệ thống tạo giao dịch ký HMAC-SHA512 và giữ chỗ tồn phòng trong thời hạn quy định. Sau khi hoàn tất thẻ thử nghiệm trên cổng VNPay Sandbox, kết quả được xác nhận qua IPN và gửi email xác nhận tự động qua SMTP.

### 2.4. Theo dõi, Hủy, Đổi ngày, Gia hạn và Đánh giá Đơn
- Vào `dat-phong-cua-toi.php` để xem trạng thái đơn, in phiếu xác nhận (`in-phieu-dat-phong.php`), gửi yêu cầu hủy (`huy-dat-phong.php`), đổi ngày (`doi-ngay-dat-phong.php` — bảo toàn nguyên vẹn phòng cũ nếu ngày mới hết phòng), gia hạn lưu trú (`gia-han-phong.php`) hoặc yêu cầu hoàn tiền (`hoan-tien.php`).
- Sau khi hoàn tất trả phòng (`da_tra_phong`), khách hàng có thể gửi đánh giá xác thực tại `danh-gia.php`.

---

## 3. Hướng dẫn Sử dụng cho Chủ khách sạn / Đối tác (`hotel_admin`)

> **Lưu ý phạm vi:** Tài khoản `hotel_admin` chỉ nhìn thấy và thao tác trên các khách sạn được Admin Tổng phân công trong bảng `PHANCONG_ADMIN_KHACHSAN`. Mọi thao tác tới khách sạn ngoài phạm vi sẽ bị chặn HTTP `403`.

1. **Tổng quan & Chuyển đổi khách sạn (`admin/index.php`):** Sử dụng bộ chọn **"Đổi khách sạn"** ở góc trên thanh bên trái để chuyển giữa từng khách sạn được giao hoặc xem tổng hợp. Theo dõi trung tâm cảnh báo đơn chờ xác nhận và doanh thu thực thu.
2. **Cập nhật thông tin & tọa độ (`admin/khach-san/index.php`, `admin/loai-phong/index.php`):** Cập nhật mô tả, ảnh, tiện nghi, chính sách và ghim tọa độ khách sạn trên bản đồ tương tác; thêm/sửa các hạng phòng và sức chứa.
3. **Quản lý Giá phòng & Lịch Tồn phòng (`admin/gia-phong/index.php`, `admin/ton-phong/index.php`):** Điều chỉnh giá bán và số lượng phòng mở bán theo ngày. Hệ thống tự động chặn giảm tồn phòng dưới số phòng đã đặt hoặc làm ảnh hưởng quỹ quay vòng Trả phòng muộn `#96`.
4. **Xử lý Đơn đặt phòng & Lễ tân (`admin/dat-phong/index.php`, `admin/dat-phong/check-in-out.php`):** Xác nhận đơn mới, cấp mã xác nhận khách sạn, thực hiện Check-in khi khách đến và Check-out khi khách trả phòng.
5. **Dịch vụ, Tài chính & Báo cáo (`admin/dich-vu/`, `admin/thanh-toan/`, `admin/hoa-hong/`, `admin/khach-san/bao-cao.php`):** Cấu hình dịch vụ đi kèm, theo dõi thanh toán, xem đối soát hoa hồng (chỉ xem), hợp đồng đối tác và biểu đồ thống kê doanh thu Chart.js riêng theo khách sạn.

---

## 4. Hướng dẫn Sử dụng cho Nhân viên Vận hành (`operator`)

1. **Trung tâm Vận hành (`admin/index.php`):** Theo dõi thời gian thực hàng đợi cần xử lý: yêu cầu tư vấn đặt phòng mở, đơn quá hạn trên khách sạn công khai, hồ sơ khách sạn/đối tác chờ duyệt và yêu cầu hoàn tiền.
2. **Kiểm duyệt Đối tác, Khách sạn & Ảnh (`admin/kiem-duyet-khach-san/`, `admin/kiem-duyet-anh/`, `admin/khach-san/kiem-ke-du-lieu.php`):** Thẩm định hồ sơ đăng ký hợp tác từ `hop-tac.php`, duyệt hoặc từ chối kèm lý do kiểm toán, duyệt ảnh khách sạn và kiểm kê chất lượng dữ liệu.
3. **Điều phối Yêu cầu Tư vấn (`admin/yeu-cau-dat-phong/index.php`):** Liên hệ khách sạn tham khảo, cập nhật trạng thái tuần tự (`moi` → `da_lien_he` → `da_xac_nhan` / `tu_choi`). Với yêu cầu đã quá ngày trả phòng, sử dụng thao tác **"Đóng do quá hạn lưu trú"** (bắt buộc nhập lý do >= 5 ký tự, ghi nhật ký kiểm toán và không gửi email làm phiền khách).
4. **Hỗ trợ Hủy/Đổi ngày, Hoàn tiền & Hoa hồng (`admin/ho-tro-don/`, `admin/hoan-tien/`, `admin/hoa-hong/`):** Hỗ trợ xử lý sự cố hủy/đổi ngày, thẩm định yêu cầu hoàn tiền và theo dõi chiết khấu hoa hồng.
5. **Cẩm nang & Đánh giá (`admin/cam-nang/`, `admin/danh-gia/`):** Biên tập bài viết cẩm nang du lịch và kiểm duyệt đánh giá khách hàng. *(Nhân viên vận hành bị chặn HTTP `403` đối với Quản lý người dùng, Danh mục hệ thống, Phân loại dữ liệu và Chốt kỳ quyết toán hoa hồng).*

---

## 5. Hướng dẫn Sử dụng cho Quản trị viên Tổng (`admin` / `super_admin`)

1. **Bảng điều khiển & 6 Phạm vi Tài chính (`admin/index.php`, `admin/dashboard/index.php`):**
   - Chuyển đổi tức thì giữa **6 phạm vi dữ liệu**: *Vận hành hiện tại (`operational`)*, *Toàn bộ dữ liệu (`all`)*, *Lịch sử mẫu (`historical_demo`)*, *Sandbox VNPay (`sandbox`)*, *Thương mại xác minh (`commercial_verified` — luôn tách bạch `0đ` ở môi trường đồ án)* và *Dữ liệu nội bộ đồ án (`internal_thesis`)*.
   - Theo dõi biểu đồ Chart.js, kiểm tra trạng thái cổng ML giá VNĐ (`CHUA_DU_DU_LIEU`) và xuất báo cáo **Excel (`.xlsx`) / PDF / CSV** khớp 100% theo đúng phạm vi đang chọn.
2. **Phân loại & Kiểm toán Dữ liệu (`admin/dashboard/phan-loai-du-lieu.php`):** Rà soát nguồn gốc dữ liệu (`Moi_Truong_Du_Lieu`, `Trang_Thai_Xac_Minh_Du_Lieu`) và nhật ký `LICH_SU_PHAN_LOAI_DU_LIEU`.
3. **Quản lý Tài khoản & Phân công Khách sạn (`admin/nguoi-dung/index.php`):** Tạo/khóa tài khoản, đặt lại mật khẩu (`bcrypt`), phân vai trò RBAC và gán danh sách khách sạn quản lý cho từng tài khoản `hotel_admin` (`PHANCONG_ADMIN_KHACHSAN`).
4. **Quản lý Danh mục Dùng chung (`admin/danh-muc/index.php`):** Quản trị tỉnh/thành, tiện nghi, khuyến mãi và mã giảm giá toàn sàn.
5. **Quyết toán Hoa hồng & Kiểm thử Thanh toán (`admin/hoa-hong/index.php`, `admin/thanh-toan/vnpay-sandbox-test.php`):** Chỉ Admin Tổng được phép tạo kỳ quyết toán hoa hồng, xác nhận chi trả và chạy trang kiểm thử VNPay Sandbox (khóa fail-closed `VNPAY_ALLOW_PRODUCTION=0`).
