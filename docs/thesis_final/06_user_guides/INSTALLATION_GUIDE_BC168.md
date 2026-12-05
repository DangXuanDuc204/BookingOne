# Hướng dẫn Cài đặt & Khởi chạy Hệ thống BookingOne (BC168)

> **Phạm vi áp dụng:** Triển khai và chạy thử nghiệm trên máy cục bộ Windows (`Localhost / XAMPP`) phục vụ kiểm thử và bảo vệ khóa luận tốt nghiệp.  
> **Mã nguồn chuẩn:** `D:\Do_An_Tot_Nghiep\BookingOne` (`main@02384bf`)  
> **Tài liệu bảo mật & khôi phục chuyên sâu:** Xem thêm [`OPERATIONS_SECURITY_ROLLBACK_BC168.md`](./OPERATIONS_SECURITY_ROLLBACK_BC168.md).  
> **Cam kết bảo mật:** Tài liệu này sử dụng biến giữ chỗ (`<PLACEHOLDER>`), **không chứa** mật khẩu thật, khóa API, email hay số điện thoại cá nhân.

---

## 1. Yêu cầu Môi trường Phần mềm

| Thành phần | Phiên bản kiểm chứng | Đường dẫn mặc định trên Windows |
| :--- | :--- | :--- |
| **XAMPP (Apache + PHP + MariaDB)** | Apache `2.4.58`, PHP `8.0.30`, MariaDB `10.4.32` | `C:\xampp\` (`httpd.exe`, `php.exe`, `mysqld.exe`) |
| **Python Runtime** | Python `3.13.1` (khuyến nghị `>= 3.10`) | `%LOCALAPPDATA%\Programs\Python\Python313\python.exe` |
| **Thư viện Python AI** | `Flask 3.1.1`, `Flask-Cors`, `scikit-learn 1.6.1`, `xgboost 3.4.1`, `joblib`, `numpy`, `pandas`, `tzdata`, `pymysql` | Cài qua `BookingOne_AI\requirements.txt` |
| **Hệ điều hành** | Windows 10 / Windows 11 (PowerShell 5.1+, Windows Task Scheduler) | — |

---

## 2. Cấu trúc Thư mục Chính của Dự án

```text
D:\Do_An_Tot_Nghiep\BookingOne\
├── booking_khach_san\          # Ứng dụng Web PHP 8 + PDO (Apache Alias /BookingOne)
├── BookingOne_AI\              # Dịch vụ AI Flask (:5000), mã nguồn gợi ý, mô hình & pytest
├── database\                   # Migrations SQL và tập lệnh CLI cron_extend_rolling_calendar.php, cron_release_expired_holds.php
├── storage_secure_config\      # Cấu hình bí mật NGOÀI webroot (db_runtime.local.env, vnpay_merchant.local.env)
├── storage\logs\               # Nhật ký tác vụ Scheduler (JSONL) và đối soát
├── runtime_logs\               # Nhật ký chạy dịch vụ Flask (flask.log, flask.stdout.log, flask.stderr.log)
└── start_bookingone.ps1        # Kịch bản khởi động đồng bộ & kiểm tra sức khỏe 3 tầng
```

---

## 3. Các bước Cài đặt Ban đầu

### Bước 1: Chuẩn bị Cơ sở dữ liệu `ql_datphongkhachsan` và Tài khoản Tối thiểu
1. Khởi động MariaDB (`:3306`) và tạo cơ sở dữ liệu `ql_datphongkhachsan` với bảng mã `utf8mb4_unicode_ci`.
2. Nạp bản sao lưu lược đồ và dữ liệu chuẩn (`.sql`) vào `ql_datphongkhachsan` (`60` bảng vật lý + `3` Views).
3. Tạo hai tài khoản MariaDB riêng biệt theo nguyên tắc đặc quyền tối thiểu (*Least Privilege*):
   - **`bookingone_app@localhost`**: Cấp quyền DML nghiệp vụ (`SELECT, INSERT, UPDATE, DELETE, SHOW VIEW`) trên `ql_datphongkhachsan.*` cho ứng dụng Web PHP.
   - **`bookingone_ai_ro@localhost`**: Chỉ cấp quyền đọc (`SELECT, SHOW VIEW`) trên `ql_datphongkhachsan.*` cho dịch vụ Flask AI.

### Bước 2: Thiết lập Tệp Cấu hình Ngoài Webroot (`storage_secure_config\`)
Tạo hai tệp cấu hình bên ngoài thư mục webroot `booking_khach_san\` (và thiết lập NTFS ACL chỉ cho phép chủ sở hữu, `Administrators` và `SYSTEM`):

1. **`D:\Do_An_Tot_Nghiep\BookingOne\storage_secure_config\db_runtime.local.env`**:
   ```ini
   DB_HOST=127.0.0.1
   DB_NAME=ql_datphongkhachsan
   DB_USER=bookingone_app
   DB_PASS=<MAT_KHAU_APP_DB>

   AI_DB_HOST=127.0.0.1
   AI_DB_NAME=ql_datphongkhachsan
   AI_DB_USER=bookingone_ai_ro
   AI_DB_PASS=<MAT_KHAU_AI_RO_DB>
   ```

2. **`D:\Do_An_Tot_Nghiep\BookingOne\storage_secure_config\vnpay_merchant.local.env`**:
   ```ini
   VNPAY_ALLOW_PRODUCTION=0
   VNPAY_TMN_CODE=<MA_TMN_SANDBOX>
   VNPAY_HASH_SECRET=<KHOA_BI_MAT_SANDBOX>
   VNPAY_URL=https://sandbox.vnpayment.vn/paymentv2/vpcpay.html
   VNPAY_RETURN_URL=http://localhost/BookingOne/vnpay-return.php
   ```

3. **`D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san\.env`** (chỉ lưu cấu hình tích hợp cục bộ, bị chặn truy cập HTTP `403` qua `.htaccess`):
   ```ini
   APP_ENV=local
   APP_TIMEZONE=Asia/Ho_Chi_Minh
   AI_API_BASE_URL=http://127.0.0.1:5000
   BOOKINGONE_INTERNAL_API_TOKEN=<TOKEN_NOI_BO_32_BYTE>
   GOOGLE_CLIENT_ID=<GOOGLE_OAUTH_CLIENT_ID>
   GOOGLE_CLIENT_SECRET=<GOOGLE_OAUTH_CLIENT_SECRET>
   SMTP_HOST=smtp.gmail.com
   SMTP_PORT=587
   SMTP_USERNAME=<EMAIL_SMTP_THU_NGHIEM>
   SMTP_PASSWORD=<APP_PASSWORD_SMTP>
   ```

### Bước 3: Cấu hình Apache Alias tới `booking_khach_san`
Đảm bảo Apache (`C:\xampp\apache\conf\httpd.conf` hoặc tệp cấu hình alias) ánh xạ đường dẫn `/BookingOne` tới `D:/Do_An_Tot_Nghiep/BookingOne/booking_khach_san` với `AllowOverride All` để kích hoạt `.htaccess` (chặn truy cập `/.env` trả HTTP `403`).

### Bước 4: Cài đặt Thư viện Python cho Mô-đun AI
Mở PowerShell tại thư mục gốc dự án và chạy:
```powershell
cd D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI
python -m pip install -r requirements.txt
```

---

## 4. Khởi chạy và Kiểm tra Sức khỏe Hệ thống bằng `start_bookingone.ps1`

Kịch bản `start_bookingone.ps1` tự động kiểm tra và khởi động đồng bộ 3 dịch vụ (MariaDB `:3306`, Apache `:80`, Flask AI `:5000`), đồng bộ múi giờ `+07:00` (`Asia/Ho_Chi_Minh`), nạp tài khoản chỉ-đọc `bookingone_ai_ro` cho Flask và kiểm tra bề mặt bảo mật:

```powershell
# Khởi động đầy đủ 3 tầng (Apache, MariaDB, Flask AI)
powershell -ExecutionPolicy Bypass -File D:\Do_An_Tot_Nghiep\BookingOne\start_bookingone.ps1

# Chỉ kiểm tra trạng thái sống (không khởi động/dừng tiến trình)
powershell -ExecutionPolicy Bypass -File D:\Do_An_Tot_Nghiep\BookingOne\start_bookingone.ps1 -StatusOnly

# Khởi động lại riêng dịch vụ Flask AI sau khi cập nhật mã Python
powershell -ExecutionPolicy Bypass -File D:\Do_An_Tot_Nghiep\BookingOne\start_bookingone.ps1 -RestartAI

# Xuất kết quả kiểm tra dạng JSON
powershell -ExecutionPolicy Bypass -File D:\Do_An_Tot_Nghiep\BookingOne\start_bookingone.ps1 -StatusOnly -Json
```

**Dấu hiệu hệ thống sẵn sàng (`OverallOK=True`):**
- **Web BookingOne:** `http://localhost/BookingOne/` trả HTTP `200`.
- **MariaDB (`:3306`):** `DB=ql_datphongkhachsan`, `User=bookingone_app@localhost`, `SessionTZ=+07:00`.
- **Flask AI (`127.0.0.1:5000`):** `GET http://127.0.0.1:5000/api/health` trả `status=healthy`, `database_name=ql_datphongkhachsan`, `mysql_session_tz=+07:00`, `total_room_types=557`, `total_amenities=32`.
- **Cổng sẵn sàng ML VNĐ:** `GET http://127.0.0.1:5000/api/price-model-status` trả `readiness=CHUA_DU_DU_LIEU`, `snapshot_vs_runtime_separated=true` (`research_snapshot` tách biệt `live_runtime_stats`).
- **Cách ly bí mật Web:** `http://127.0.0.1/BookingOne/.env` trả HTTP `403`.

---

## 5. Tác vụ Tự động hóa Windows Task Scheduler

Hệ thống sử dụng 02 tác vụ định kỳ chạy qua PHP CLI (`C:\xampp\php\php.exe`) với khóa đồng thời `GET_LOCK`:

| Tên tác vụ Windows Task Scheduler | Tệp chạy | Chu kỳ | Chức năng & Cơ chế an toàn |
| :--- | :--- | :--- | :--- |
| **`BookingOne_ExtendRollingCalendar`** | `database\run_extend_rolling_calendar.bat` (`cron_extend_rolling_calendar.php --apply --days=365`) | Hàng đêm `02:15` | Bổ sung lịch giá `GIA_PHONG` và tồn kho `PHONG_TON` đủ 365 ngày tương lai; không ghi đè dữ liệu đã có; ghi log JSONL vào `storage\logs\rolling_calendar_scheduler.log`. |
| **`BookingOne_ReleaseExpiredHolds`** | `database\run_release_expired_holds.bat` (`cron_release_expired_holds.php --apply`) | Mỗi 5 phút (`PT5M`) | Giải phóng giữ chỗ quá hạn chưa thanh toán (tối đa 50 đơn/lượt); **miễn nhiễm tuyệt đối** đơn đã thanh toán/cọc (`C2`) và đơn đang đối soát IPN (`C4`); ghi kiểm toán bảng `LICH_SU_CHAY_TAC_VU_GIU_PHONG`. |

Để chạy kiểm thử xem trước (0 ghi CSDL) bằng tay:
```powershell
C:\xampp\php\php.exe D:\Do_An_Tot_Nghiep\BookingOne\database\cron_extend_rolling_calendar.php --dry-run
C:\xampp\php\php.exe D:\Do_An_Tot_Nghiep\BookingOne\database\cron_release_expired_holds.php --dry-run
```

---

## 6. Chạy Bộ Kiểm thử Tự động Mô-đun AI (`pytest`)

```powershell
cd D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI
python -m pytest -v -p no:cacheprovider
```
Kết quả chuẩn BC168: **`49 passed, 0 failed`** (gồm kiểm thử gợi ý phòng Hybrid, kiểm soát luân chuyển hai chiều `#96`, chốt chặn `HTTP 403` cho `exclude_booking_id`, cổng `CHUA_DU_DU_LIEU` và phân tách `OBS-02`).

---

## 7. Xử lý Sự cố Thường gặp (Troubleshooting)

1. **Trang Web báo lỗi kết nối CSDL hoặc Flask AI không phản hồi:** Chạy `start_bookingone.ps1 -StatusOnly` để xem cổng `:80`, `:3306`, `:5000` nào chưa lắng nghe; kiểm tra nhật ký tại `runtime_logs\flask.stderr.log`.
2. **Múi giờ không phải `+07:00`:** Không đặt biến môi trường Windows `TZ=Asia/Ho_Chi_Minh` (trên Windows CRT sẽ rơi về UTC); hãy để `start_bookingone.ps1` tự xóa `Env:TZ` và dùng `BOOKINGONE_TIMEZONE=Asia/Ho_Chi_Minh`.
3. **Truy cập `http://localhost/BookingOne/admin/` báo `403 Forbidden`:** Tài khoản đang đăng nhập không có vai trò quản trị tương ứng (`hotel_admin`, `operator`, `admin`). Hãy đăng xuất và đăng nhập lại bằng đúng tài khoản vai trò tại `admin/dang-nhap.php`.
