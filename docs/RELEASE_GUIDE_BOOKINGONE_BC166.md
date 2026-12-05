# Hướng dẫn Phát hành & Vận hành BookingOne — Phiên bản Chốt Bảo vệ Đồ án (BC166)

> **Tài liệu kỹ thuật chính thức** cho hệ thống **BookingOne** (`D:\Do_An_Tot_Nghiep\BookingOne`) — phục vụ bàn giao mã nguồn, tái lập môi trường, và trình diễn bảo vệ đồ án tốt nghiệp.  
> **Trạng thái phát hành:** **FINAL RELEASE (`AUDIT_APPROVED` `20/20`)** — Nhóm A: `READY_FOR_THESIS_DEFENSE_WITH_DOCUMENTED_LOCAL_LIMITATIONS`; Nhóm B: `COMMERCIAL_GOLIVE_BLOCKED` (parent baseline `main@c5f9c1d`; chi tiết Commit SHA chốt BC166 lưu ngoài Git tại `scratch/bc166/agent07/git_commit_bc166.json`).  
> **Cam kết bảo mật:** Tài liệu này chứa **0 bí mật**, **0 mật khẩu thô**, **0 SQL dump**, và **0 PII khách hàng thô**.

---

## 1. Cài đặt Môi trường (Installation & Stack Baseline)

| Thành phần | Phiên bản xác minh | Đường dẫn / Cổng chuẩn |
|---|---|---|
| Hệ điều hành & Múi giờ | Windows (`Asia/Ho_Chi_Minh`, `+07:00`) | Đồng bộ Windows, PHP, MariaDB, Flask (`+07:00`) |
| Apache HTTP Server | `Apache/2.4.58 (Win64)` (XAMPP) | Cổng `80` (`http://localhost/BookingOne/`) |
| PHP Runtime | `PHP 8.0.30` (XAMPP) | `C:\xampp\php\php.exe` |
| MariaDB Database | `10.4.32-MariaDB` (XAMPP) | Cổng `3306`, DB duy nhất: `ql_datphongkhachsan` |
| Python & AI API | `Python 3.13.1`, `Flask 3.1.1`, `XGBoost 3.4.1`, `scikit-learn 1.6.1`, `pandas 2.2.3`, `numpy 2.2.3` | Cổng `5000` (`127.0.0.1:5000/api/health`) |
| Node.js (JS lint) | `v22.14.0` | Dùng cho kiểm tra cú pháp `node --check` |

**Cấu hình Apache Alias bắt buộc:**
- Tệp include: `C:\xampp\apache\conf\extra\httpd-bookingone.conf` ánh xạ `/BookingOne` trỏ thẳng tới `D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san\`.
- Các thư mục nhạy cảm (`storage_secure_config/`, `storage_secure_partner_docs/`, `backups/`, `runtime_logs/`) nằm **ngoài Apache Webroot** (HTTP trả `404`), còn `.env`, `.git`, `config/`, `includes/` bị chặn `403` qua `.htaccess`.

---

## 2. Khởi động & Kiểm tra Dịch vụ (`start_bookingone.ps1`)

Sử dụng kịch bản vận hành chuẩn tại gốc kho mã nguồn (`D:\Do_An_Tot_Nghiep\BookingOne\start_bookingone.ps1`):

```powershell
Set-Location D:\Do_An_Tot_Nghiep\BookingOne

# 1. Kiểm tra trạng thái toàn stack (không khởi động lại dịch vụ)
powershell -NoProfile -ExecutionPolicy Bypass -File .\start_bookingone.ps1 -StatusOnly -Json

# 2. Khởi động đầy đủ Apache (:80) + MariaDB (:3306) + Flask AI (:5000)
powershell -NoProfile -ExecutionPolicy Bypass -File .\start_bookingone.ps1 -Json

# 3. Khởi động lại riêng Flask AI (không làm gián đoạn Apache/MariaDB)
powershell -NoProfile -ExecutionPolicy Bypass -File .\start_bookingone.ps1 -SkipApache -SkipMySql -RestartAI -Json
```

**Tiêu chí khỏe mạnh (`overall_ok: true`, mã thoát `0`):**
- Apache HTTP `200` tại `http://localhost/BookingOne/`.
- MariaDB kết nối đúng `ql_datphongkhachsan` với `@@session.time_zone = '+07:00'`.
- Flask AI `GET http://127.0.0.1:5000/api/health` trả `status = "healthy"`, `database_name = "ql_datphongkhachsan"`, `mysql_session_tz = "+07:00"`, `total_room_types = 557`.

---

## 3. Cấu hình Bí mật An toàn & Quyền Tối thiểu CSDL (Least-Privilege DB)

1. **Quản lý tệp cấu hình ngoài Git:**
   - `booking_khach_san/.env`: chứa cấu hình DB, SMTP, Google OAuth (đã `.gitignore`, HTTP `403`, không bao giờ commit).
   - `storage_secure_config/vnpay_merchant.local.env`: nằm ngoài webroot, giữ `VNPAY_ALLOW_PRODUCTION=0` cho môi trường đồ án/sandbox.
   - `storage_secure_config/` và `backups/` được bảo vệ bằng quyền Windows NTFS ACL (chỉ tài khoản chủ máy & SYSTEM được đọc/ghi).
2. **Tách quyền CSDL tối thiểu (BC166):**
   - **Ứng dụng PHP:** sử dụng tài khoản `bookingone_app` (chỉ có quyền DML cần thiết trên `ql_datphongkhachsan`, **không** dùng `root`, không có `DROP`/`CREATE DATABASE`/`SUPER`/truy cập `mysql.user`).
   - **Dịch vụ Flask AI (`:5000`):** sử dụng tài khoản `bookingone_ai_ro` (**chỉ `SELECT` và `SHOW VIEW`** trên `ql_datphongkhachsan`; mọi thao tác `INSERT`/`UPDATE`/`DELETE`/`DDL` bị MariaDB từ chối).
3. **Bảo vệ xác thực & API nội bộ (BC166):**
   - Toàn bộ 14 tài khoản `NGUOIDUNG` (bao gồm `#1..#5`) sử dụng băm `bcrypt` 60 ký tự; gỡ hoàn toàn nhánh so sánh mật khẩu thuần (plaintext fallback) trong `includes/auth.php`.
   - `session_regenerate_id(true)` khi đăng nhập/đổi mật khẩu (`ho-so.php`), vô hiệu hóa phiên cũ, và khóa tài khoản `@test.local` ngoài môi trường kiểm thử cục bộ.
   - Tham số `exclude_booking_id` trên Flask AI được bảo vệ fail-closed bằng header `X-BookingOne-Internal-Token` so khớp constant-time (`403` nếu thiếu/sai token).
4. **Danh mục xoay vòng trước triển khai thương mại (`SEC-01..SEC-07`):**
   - Xoay vòng mật khẩu Google OAuth Client Secret, SMTP App Password, thiết lập mật khẩu `root` MariaDB, vô hiệu hóa 5 tài khoản `@test.local` (`Trang_Thai='inactive'`, không `DELETE` do ràng buộc FK), và mã hóa kho lưu trữ backup cục bộ.

---

## 4. Cài đặt & Điều kiện Kích hoạt Scheduler (Windows Task Scheduler)

Hệ thống quản lý 2 tác vụ định kỳ, phân biệt nghiêm ngặt giữa **Dry-Run** và **Live Apply**:

| Tác vụ Windows | Trạng thái hiện tại | Tham số mặc định | Điều kiện chuyển sang Live Apply |
|---|---|---|---|
| `\BookingOne_ExtendRollingCalendar` | `Ready` (`PASS_LIVE_DRY_RUN`) | `--dry-run --acquire-lock --days=365 --max-rows=3000 --room-types=1,2,3,4,5,6` (`StartWhenAvailable=true`, `IgnoreNew`, `PT15M`) | Chỉ chạy `-Mode Apply` khi có phê duyệt `OA-01` kèm cờ `-ConfirmOwnerApproval` |
| `\BookingOne_ReleaseExpiredHolds` | `Disabled` (`NEED_OWNER_APPROVAL`) | `run_release_expired_holds.bat` mặc định `--dry-run --acquire-lock --max-orders=50 --source=windows_task_scheduler` | Đã đạt `9/9` tiêu chí an toàn `C1..C9` (`13` test `C1..C9` + `2` test `SIM34/INV` = `15/15` PASS). Bắt buộc có phê duyệt `OA-02/OA-03` để vừa bật `Enabled` vừa chuyển sang `--apply` |

---

## 5. Quy trình Backup & Restore An toàn

1. **Snapshot chuẩn trước BC166:** `D:\Do_An_Tot_Nghiep\BookingOne\backups\bc166_before_final_release\` (kèm `backup_manifest_bc166.json` chứa SHA-256 kiểm chứng và NTFS ACL bảo vệ). Các snapshot lịch sử `bc161..bc165` được giữ nguyên vẹn ngoài Git.
2. **Kiểm tra toàn vẹn trước khi khôi phục:** đối chiếu SHA-256 của tệp `.sql` và gói mã nguồn với `backup_manifest_bc166.json`.
3. **Quy trình Restore (khi cần quay lui sự cố):**
   - Dừng Flask AI (`Stop-Process` theo PID cổng `5000`) và tạm dừng tác vụ Scheduler.
   - Khôi phục CSDL duy nhất `ql_datphongkhachsan` bằng `mysql.exe` (tuyệt đối **không** tạo thêm DB phụ/test/demo trên MariaDB chính).
   - Khôi phục mã nguồn bằng `git checkout <commit-sha>` hoặc giải nén từ bản sao lưu tương ứng.
   - Chạy lại `start_bookingone.ps1 -Json` và kiểm tra `GET /api/health` (`+07:00`, `557` loại phòng).

---

## 6. Danh mục Model AI, Dataset & Checksum

Toàn bộ đường dẫn, dung lượng và mã băm SHA-256 chi tiết được ghi nhận tại [`docs/release_manifest_bc166.json`](release_manifest_bc166.json) và phân tích khoa học đầy đủ tại [`docs/AI_THESIS_ALIGNMENT_BC166.md`](AI_THESIS_ALIGNMENT_BC166.md).

- **Mô hình dự đoán giá tham khảo (EUR, Kaggle `hotel_bookings.csv`, `seed=827`, không retrain):**
  - `BookingOne_AI/models/v162/adr_xgboost_bc162.joblib` — Test `MAE = 26.0158 EUR`, `RMSE = 33.7573 EUR`, `R² = 0.5815` (17 đặc trưng thời điểm đặt phòng, 0 rò rỉ dữ liệu hậu kỳ).
  - Các mô hình đối chứng trong `BookingOne_AI/models/` (`baseline_model.joblib`, `v82_7/*`, `bookingone_price_model.joblib`).
- **Tách bạch giá Checkout VND:** `usable_for_vnd_checkout = false`. Dữ liệu thương mại VND hiện có `0` dòng đã xác minh (`GIA_PHONG` có `2,202` dòng công khai = `6` giá gốc + `2,196` dòng lịch phẳng bị bộ lọc chống lạm phát loại trừ) -> trạng thái `CHUA_DU_DU_LIEU`, Checkout dùng 100% giá thực từ bảng `GIA_PHONG` MySQL (`mysql_gia_phong`).
- **Bộ lọc gợi ý Hybrid & Dịch vụ:** 44 truy vấn đánh giá (20 Bookable + 24 Reference), công bố minh bạch hiện tượng phụ thuộc công thức (proxy circularity `r = 0.9516 / 0.8569`), đối chứng `IC-1..IC-5`, và tính ổn định trung lập hóa `0.75` (`0/16` đổi Top-1).

---

## 7. Danh mục Migration & Rollback (`BC161..BC166`)

Toàn bộ `29` tệp SQL trong `database/migrations_bc161` đến `database/migrations_bc165` đều được theo dõi trong Git và băm SHA-256 tại `docs/release_manifest_bc166.json`:

| Giai đoạn | Thư mục | Nội dung chính | Rollback |
|---|---|---|---|
| **BC161** | `database/migrations_bc161/` | View `SQL SECURITY INVOKER` (`BL-05`), sửa UTF-8/orphan, lịch giá 90 ngày, tọa độ & ảnh KS `#1..#4` | `rollback_01..04*.sql` |
| **BC162** | `database/migrations_bc162/` | Lịch giá & tồn phòng cuốn chiếu 365 ngày (`LP #1..#6`), chuẩn hóa dịch vụ & đánh giá | `rollback_bc162_02..03*.sql` |
| **BC163** | `database/migrations_bc163/` | Phân loại dữ liệu 6 phạm vi, dọn coupon/UTF-8, xử lý TX chờ của đơn hủy | `rollback_bc163_01..03*.sql` |
| **BC164** | `database/migrations_bc164/` | Lưu trữ 12 dịch vụ demo không dùng (`DICHVU=46`), cách ly `DANHGIA #1/#2` | `rollback_bc164_01..02*.sql` |
| **BC165** | `database/migrations_bc165/` | `mig_bc165_01_normalize_operational_provenance.sql` (idempotent: chuẩn hóa nhãn `internal_thesis`/`website_internal` cho `#1..#4`, thêm 8 dòng audit `LICH_SU_PHAN_LOAI_DU_LIEU`, không đổi tiền/trạng thái) | `rollback_bc165_01*.sql` |
| **BC166** | `database/migrations_bc166/` (đã triển khai sống Phase G/H) | Nâng cấp `14/14` tài khoản `NGUOIDUNG` lên `bcrypt` (`0` legacy, Run 2 idempotent `0` dòng); cấp quyền tối thiểu `bookingone_app` & `bookingone_ai_ro` (`26/26` PASS, `root`/`pma` nguyên vẹn); sửa lỗi chỉ mục Aria `mysql.global_priv` sau backup | `backups/bc166_before_final_release/` + `README_BC166_MIGRATIONS.md` |

---

## 8. Kịch bản Demo Bảo vệ Đồ án 4 Vai trò (10–12 phút)

> **Nguyên tắc vàng khi trình diễn:** Tuyệt đối không xóa hoặc sửa 6 đơn bảo vệ (`#2, #3, #4, #427, #429, #465`); trình diễn trên dữ liệu đọc hoặc luồng kiểm chứng đã khóa an toàn.

1. **Khởi động & Kiến trúc (1 phút):** Chạy `start_bookingone.ps1 -StatusOnly -Json` chứng minh 3 dịch vụ (`:80`, `:3306`, `:5000`) đồng bộ `+07:00`, Flask chạy trên tài khoản `bookingone_ai_ro` chỉ đọc.
2. **Vai trò 1 — Khách hàng (Customer, 3 phút):**
   - Tìm kiếm khách sạn bằng AI Hybrid trên trang chủ & trang tìm kiếm (`KS #1..#4` hiển thị trung thực *"Chưa có đánh giá"* sau khi cách ly `DANHGIA #1/#2`).
   - Mở trang đặt phòng (`dat-phong.php`) ngày `2026-12-17` cho `LP #3`: chứng minh đồng bộ kiểm soát sức chứa 2 chiều dịch vụ `#96` (Late Check-out) giữa PHP và Flask AI (`raw=4`, `#427` giữ `1` suất turnover -> `effective=3`).
3. **Vai trò 2 — Quản trị Khách sạn (Hotel Admin, 2 phút):**
   - Đăng nhập bằng tài khoản `bcrypt`, kiểm tra Bảng điều khiển (7 cảnh báo sống trung thực, không ẩn CSS/SQL), mở quản lý Tồn phòng/Giá 365 ngày và công cụ lịch cuốn chiếu.
4. **Vai trò 3 — Điều hành (Operator, 2 phút):**
   - Xem 9 cảnh báo vận hành, màn hình Yêu cầu tư vấn (`#62..#64` hiển thị nhãn tiếng Việt sạch, 0 raw enum), xác nhận RBAC chặn `403` khi cố truy cập chức năng cấu hình của Admin Tổng.
5. **Vai trò 4 — Quản trị Hệ thống (Admin Tổng, 3 phút):**
   - Dashboard 6 phạm vi: đối khớp công khai `operational = 14` đơn (`4 internal_thesis + 10 sandbox`), `Valid GMV = 18.160.000đ`, `Thực thu ròng = 5.378.000đ`, `Công nợ = 12.782.000đ` (`3.388.000đ` trong hạn + `9.394.000đ` quá hạn), `Thương mại đã xác minh = 0đ`.
   - Mở trang Phân loại dữ liệu, Hoa hồng (`POL-02` giải trình rõ cơ sở tính ex-VAT: `16.800.000đ` & `5.180.000đ`), và xuất thử báo cáo XLSX/PDF/CSV.

---

## 9. Phạm vi Trung thực & Giới hạn Phi thương mại (Honest Scope)

- **Nhóm A — Sẵn sàng Bảo vệ Đồ án Tốt nghiệp:** **`READY_FOR_THESIS_DEFENSE_WITH_DOCUMENTED_LOCAL_LIMITATIONS`** — Kiểm định độc lập Agent 08 **`AUDIT_APPROVED` (`20/20` tiêu chí, `0` FAIL, `0` NOT_VERIFIED, `55/55` security probes, `20/20` ảnh chụp màn hình PII-masked mới, `172/172` kiểm thử đồng thời Agent 04, `47/47` pytest, `0` biến đổi CSDL)**.
- **Nhóm B — Sẵn sàng Vận hành Thương mại Thực tế:** **`COMMERCIAL_GOLIVE_BLOCKED`** (`HOLD_PENDING_OWNER_DATA_EXTERNAL`) do các giới hạn minh bạch sau:
  1. **Tài chính & Thanh toán thật:** Doanh thu thương mại xác minh = `0đ`; cổng VNPAY giữ ở chế độ Sandbox (`VNPAY_ALLOW_PRODUCTION=0`); chưa ký hợp đồng pháp lý/tỷ lệ hoa hồng thật (`HOP_DONG_DOI_TAC=0`, `CAU_HINH_HOA_HONG=0`, `HOANTIEN=0`).
  2. **Tự động hóa tác động DB:** `ExtendRollingCalendar` đang chạy `--dry-run` (`OA-01`), `ReleaseExpiredHolds` giữ `Disabled` (`OA-02/OA-03`).
  3. **Dữ liệu AI thực tế:** Chưa có log hành vi click/booking thương mại thật để đánh giá online Recommender; mô hình giá VND giữ trạng thái `CHUA_DU_DU_LIEU` (không dùng mô hình EUR Kaggle để tính tiền checkout).
  4. **Hạ tầng triển khai ngoài localhost:** Trước khi đưa lên Internet cần chứng chỉ HTTPS cố định, xoay vòng `SEC-01..SEC-07`, và phê duyệt 14/17 hạng mục chặn thương mại trong ma trận `OA-01..OA-17`.
