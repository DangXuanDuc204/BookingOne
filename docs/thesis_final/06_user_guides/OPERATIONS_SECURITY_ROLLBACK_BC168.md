# Hướng dẫn Vận hành, Bảo mật, Kiểm soát ACL & Phục hồi Chọn lọc — BookingOne (BC168)

> **Phạm vi tài liệu:** Tài liệu chuẩn vận hành, an ninh và phục hồi sự cố cho hệ thống **BookingOne** (`D:\Do_An_Tot_Nghiep\BookingOne`, CSDL duy nhất `ql_datphongkhachsan`, Git baseline `main@02384bf`, múi giờ nghiệp vụ `Asia/Ho_Chi_Minh / +07:00`).  
> **Trạng thái phát hành:** Phục vụ Bảo vệ Đồ án Tốt nghiệp (Nhóm A: `READY_FOR_THESIS_DEFENSE_WITH_DOCUMENTED_LOCAL_LIMITATIONS`) · Khóa Thương mại Go-Live (Nhóm B: `COMMERCIAL_GOLIVE_BLOCKED` cho đến khi hoàn tất các điều kiện pháp lý, thanh toán thật và xoay vòng bí mật ngoài localhost).  
> **Cam kết bảo mật tuyệt đối:** Tài liệu này chứa **0 bí mật**, **0 mật khẩu thô**, **0 token/hash**, **0 SQL dump**, và **0 PII khách hàng thô**.

---

## 1. Khởi động, Kiểm tra Sức khỏe & Dừng Hệ thống 1 Lệnh (`start_bookingone.ps1`)

Hệ thống BookingOne vận hành 3 dịch vụ nền tại máy cục bộ: **Apache HTTP (`:80`)**, **MariaDB (`:3306`)**, và **Flask Hybrid AI API (`127.0.0.1:5000`)**. Toàn bộ quy trình khởi động và xác minh sức khỏe được chuẩn hóa qua một kịch bản duy nhất: [`start_bookingone.ps1`](file:///D:/Do_An_Tot_Nghiep/BookingOne/start_bookingone.ps1).

### 1.1. Các lệnh vận hành chuẩn

```powershell
Set-Location D:\Do_An_Tot_Nghiep\BookingOne

# 1. Kiểm tra trạng thái toàn stack (chỉ đọc, không khởi động lại dịch vụ)
powershell -NoProfile -ExecutionPolicy Bypass -File .\start_bookingone.ps1 -StatusOnly -Json

# 2. Khởi động đầy đủ Apache (:80) + MariaDB (:3306) + Flask AI (:5000) trong 1 lệnh
powershell -NoProfile -ExecutionPolicy Bypass -File .\start_bookingone.ps1 -Json

# 3. Khởi động lại riêng Flask AI (:5000) khi cập nhật mã Python (không làm gián đoạn Web/DB)
powershell -NoProfile -ExecutionPolicy Bypass -File .\start_bookingone.ps1 -SkipApache -SkipMySql -RestartAI -Json
```

### 1.2. Tiêu chí Sức khỏe Đạt chuẩn (`overall_ok: true`, mã thoát `0`)

| Dịch vụ | Đầu kiểm tra | Kết quả đạt chuẩn bắt buộc |
|---|---|---|
| **Apache (`:80`)** | `GET http://localhost/BookingOne/` | `HTTP 200`, `/.env` trả `HTTP 403`, `/storage_secure_config/*` trả `HTTP 404` |
| **MariaDB (`:3306`)** | PHP PDO (`bookingone_app@localhost`) | `DATABASE() = ql_datphongkhachsan`, `@@session.time_zone = '+07:00'`, không dùng `root` |
| **Flask AI (`127.0.0.1:5000`)** | `GET http://127.0.0.1:5000/api/health` | `status = "healthy"`, `database_name = "ql_datphongkhachsan"`, `mysql_session_tz = "+07:00"`, `total_room_types = 557` |
| **AI Price Status (`OBS-02`)** | `GET http://127.0.0.1:5000/api/price-model-status` | `readiness = "CHUA_DU_DU_LIEU"`, `model_ready = false`, `checkout_price_source = "mysql_gia_phong"`, tách bạch hoàn toàn `research_snapshot` (BC164 đóng băng: `103` dòng đơn chưa hủy, SHA-256 bất biến) với `live_runtime_stats` (MySQL trực tiếp qua `bookingone_ai_ro`: `102` dòng đơn chưa hủy, `5` đơn `operational` hợp lệ, `0` đơn thương mại xác minh) |

### 1.3. Quy trình Dừng Dịch vụ An toàn (Safe Stop)

Khi cần bảo trì hoặc trước khi thực hiện sao lưu/khôi phục CSDL:

```powershell
# 1. Dừng riêng Flask AI theo PID đang lắng nghe cổng 5000 (không kill toàn bộ python khác)
Get-NetTCPConnection -State Listen -LocalPort 5000 -ErrorAction SilentlyContinue |
  Select-Object -ExpandProperty OwningProcess -Unique |
  ForEach-Object { Stop-Process -Id $_ -Force }

# 2. Dừng Apache (nếu chạy bằng XAMPP standalone)
C:\xampp\apache_stop.bat

# 3. Dừng MariaDB sạch (ưu tiên shutdown chuẩn thay vì ép kill để bảo toàn InnoDB/Aria)
C:\xampp\mysql\bin\mysqladmin.exe -u root shutdown
# (Nếu MariaDB đã đặt mật khẩu root ở môi trường thương mại: dùng -p thay vì không mật khẩu)
```

> **Lưu ý:** Không bao giờ dùng `Stop-Process -Name mysqld -Force` trừ khi MariaDB treo hoàn toàn; luôn ưu tiên `mysqladmin shutdown` để tránh hỏng bảng hệ thống Aria/InnoDB.

---

## 2. Quản trị Live Scheduler (`--apply`), Kiểm chứng `OBS-01` & Quy trình Tạm dừng An toàn

Cả hai tác vụ Windows Task Scheduler đã chuyển sang chế độ **Live Apply** có khóa đồng thời MySQL `GET_LOCK`, giới hạn lô (`max-rows` / `max-orders`), chạy bằng tài khoản đặc quyền tối thiểu `bookingone_app@localhost`, và **0 bí mật** trong XML/tham số dòng lệnh.

### 2.1. Trạng thái Kiểm chứng Sống tại Mốc BC168 (`2026-12-05 +07:00`)

| Tác vụ Windows | Trạng thái | Lịch chạy & Tham số Live | Bằng chứng Kiểm chứng Sống BC168 |
|---|---|---|---|
| `\BookingOne_ExtendRollingCalendar` (`OA-01` / `OBS-01`) | `Ready` (**`LIVE_APPLY_NOOP`**) | Hàng đêm `02:15` (`NextRun: 2026-12-06 02:15:00`); `--apply --acquire-lock --days=365 --max-rows=3000 --room-types=1,2,3,4,5,6` | Nhật ký `storage/logs/rolling_calendar_scheduler.log` gồm `30` dòng: giữ nguyên `4` dòng tiền-BC164 (L1–L4) + `26` dòng JSONL chuẩn (L5–L30). Hai lượt `--apply` sống (`20:06:49` & `20:06:51`) đều `exit_code=0`, `ok=true`, `lock_acquired=true`, `total_rows_added=0`, `pricing_skipped=2190`, `inventory_skipped=2190` (`2026-12-05..2027-12-04`). Do chưa qua mốc nửa đêm `2026-12-06` và **cấm tuyệt đối chỉnh đồng hồ hệ thống**, ghi nhận trung thực trạng thái `LIVE_APPLY_NOOP`. |
| `\BookingOne_ReleaseExpiredHolds` (`OA-02`) | `Ready` (**`LIVE_APPLY_NOOP`**) | Chu kỳ `PT5M` (mỗi 5 phút); `--apply --acquire-lock --max-orders=50 --source=windows_task_scheduler` | Bảng `LICH_SU_CHAY_TAC_VU_GIU_PHONG` ghi nhận `1.136` lượt chạy (`100% completed`, `0 failed`, `0 skipped_locked`). Tính từ mốc bật `OA-02` (`2026-12-05 20:08:00`) đến `21:18:02`, có **`16/16` lượt quét `PT5M` liên tục** (`Ma_Lan_Chay #1131..#1146`), tất cả `Trang_Thai='completed'`, `So_Don_Quet=1`, `So_Don_Giai_Phong=0`, `So_Phong_Giai_Phong=0`, `paid_immune=1` (bảo toàn tuyệt đối đơn đã cọc `#429`), `0` lỗi. Chạy tay file `.bat` không tham số vẫn fail-safe mặc định `--dry-run`. |

### 2.2. Lệnh Kiểm tra, Tạm dừng Khẩn cấp & Đưa về Dry-Run

```powershell
# 1. Xem trạng thái tức thời của cả 2 tác vụ
Get-ScheduledTask -TaskName "BookingOne_ExtendRollingCalendar","BookingOne_ReleaseExpiredHolds" |
  Select-Object TaskName, State

Get-ScheduledTaskInfo -TaskName "BookingOne_ExtendRollingCalendar","BookingOne_ReleaseExpiredHolds" |
  Select-Object TaskName, LastRunTime, LastTaskResult, NextRunTime

# 2. Tạm dừng khẩn cấp (KHÔNG xóa dữ liệu, KHÔNG xóa tác vụ)
Disable-ScheduledTask -TaskName "BookingOne_ReleaseExpiredHolds"
Disable-ScheduledTask -TaskName "BookingOne_ExtendRollingCalendar"

# 3. Đưa riêng lịch cuốn chiếu về chế độ chỉ xem trước (Dry-Run)
powershell -NoProfile -ExecutionPolicy Bypass -File .\database\install_rolling_calendar_task.ps1 -Mode DryRun

# 4. Bật lại sau khi hoàn tất bảo trì / phục hồi
Enable-ScheduledTask -TaskName "BookingOne_ExtendRollingCalendar"
Enable-ScheduledTask -TaskName "BookingOne_ReleaseExpiredHolds"

# 5. Khôi phục cấu hình Task XML gốc trước BC167 (khi cần hoàn tác cấu hình Scheduler)
Register-ScheduledTask -TaskName "BookingOne_ExtendRollingCalendar" `
  -Xml (Get-Content -Raw ".\backups\bc167_before_owner_approved_operations\schedulers\BookingOne_ExtendRollingCalendar.xml") -Force
Register-ScheduledTask -TaskName "BookingOne_ReleaseExpiredHolds" `
  -Xml (Get-Content -Raw ".\backups\bc167_before_owner_approved_operations\schedulers\BookingOne_ReleaseExpiredHolds.xml") -Force
```

---

## 3. Quy trình Phục hồi Chọn lọc (Selective Rollback Procedure)

> **Nguyên tắc vàng:** Một khi hệ thống đã có hoạt động sống sau mốc sao lưu (ví dụ: đơn đặt phòng mới, lượt thanh toán/hoàn tiền mới, yêu cầu tư vấn mới, hoặc lượt ghi `LICH_SU_CHAY_TAC_VU_GIU_PHONG`), **KHÔNG ĐƯỢC phục hồi đè toàn bộ tệp SQL dump** (`mysql < full_backup.sql`) vì thao tác đó sẽ xóa sạch toàn bộ dữ liệu phát sinh sau thời điểm backup. Hãy áp dụng đúng cấp độ **Phục hồi Chọn lọc** dưới đây.

### 3.1. Ma trận Lựa chọn Cấp độ Phục hồi

| Tình huống sự cố | Cấp độ áp dụng | Ảnh hưởng đến dữ liệu sống mới phát sinh |
|---|---|---|
| Lỗi mã nguồn PHP/Python/cấu hình sau bản vá | **Cấp 1 — Mã nguồn / Tài liệu chọn lọc** | **0 ảnh hưởng** tới CSDL |
| Cần hoàn tác trạng thái/tồn phòng của **một hoặc vài đơn đặt phòng** cụ thể | **Cấp 2 — Đơn đặt phòng chọn lọc** | **0 ghi đè** các đơn khác và lịch sử vận hành khác |
| Cần hoàn tác trạng thái **yêu cầu tư vấn** (`YEU_CAU_DAT_PHONG`) cụ thể | **Cấp 3 — Yêu cầu tư vấn chọn lọc** | **0 ghi đè** các yêu cầu/đơn đặt phòng khác |
| Cần dọn/hoàn tác bản ghi **lịch giá hoặc tồn phòng cuốn chiếu** trong khoảng ngày mới mở | **Cấp 4 — Lịch cuốn chiếu chọn lọc** | **0 ảnh hưởng** tới ngày đã có đặt phòng (`So_Phong_Da_Dat > 0`) |
| Hỏng toàn bộ CSDL / mất tính toàn vẹn lược đồ toàn hệ thống | **Cấp 5 — Khôi phục toàn phần (DR)** | Quay về đúng thời điểm snapshot (bắt buộc được Chủ dự án duyệt bằng văn bản) |

### 3.2. Cấp 1 — Phục hồi Chọn lọc Mã nguồn & Cấu hình (0 chạm DB)

```powershell
Set-Location D:\Do_An_Tot_Nghiep\BookingOne

# Cách A: Hoàn tác đúng 1 tệp về commit chuẩn trong Git (ví dụ baseline 02384bf)
git checkout 02384bf -- BookingOne_AI/src/api_goi_y.py

# Cách B: Đối chiếu SHA-256 và sao chép lại từ gói sao lưu có ACL bảo vệ
Get-FileHash .\backups\bc168_before_thesis_finalization\files\api_goi_y.py -Algorithm SHA256
# So khớp với backups\bc168_before_thesis_finalization\backup_manifest_bc168.json trước khi chép đè

# Khởi động lại riêng Flask AI (nếu sửa Python) & kiểm tra health + pytest
powershell -NoProfile -ExecutionPolicy Bypass -File .\start_bookingone.ps1 -SkipApache -SkipMySql -RestartAI -Json
```

### 3.3. Cấp 2 — Phục hồi Chọn lọc Đơn Đặt phòng (`DATPHONG` & Bảng Liên kết)

Áp dụng khi cần hoàn tác một đơn đặt phòng mục tiêu (`@target_dp_id`) mà **giữ nguyên 100% các đơn mới hơn**:

1. **Bước 1 — Đóng băng tác vụ nền liên quan:**
   ```powershell
   Disable-ScheduledTask -TaskName "BookingOne_ReleaseExpiredHolds"
   ```
2. **Bước 2 — Tạo ảnh chụp an toàn riêng cho đơn mục tiêu trước khi sửa (chỉ dữ liệu liên quan):**
   ```powershell
   $ts = Get-Date -Format "yyyyMMdd_HHmmss"
   $targetId = 465  # Thay bằng Ma_Dat_Phong cần xử lý
   C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --no-create-info `
     ql_datphongkhachsan DATPHONG DATPHONG_PHONG DATPHONG_GIA_PHONG DATPHONG_DICHVU THANHTOAN HUY_DATPHONG HOA_HONG_DON LICH_SU_GIU_PHONG `
     --where="Ma_Dat_Phong = $targetId" > ".\backups\selective_pre_rollback_dp${targetId}_${ts}.sql"
   ```
   *(Áp dụng ngay NTFS ACL hạn chế lên tệp snapshot tạm nếu lưu cục bộ).*
3. **Bước 3 — Trích xuất đúng trạng thái tham chiếu của đơn mục tiêu từ bản sao lưu nguồn** (ví dụ đọc chọn lọc bằng script chỉ lọc `Ma_Dat_Phong = @target_dp_id` từ `backups/bc167_before_owner_approved_operations/`, **không** nạp toàn bộ dump vào `ql_datphongkhachsan`).
4. **Bước 4 — Thực thi hoàn tác chọn lọc trong 1 Transaction nguyên tử (`START TRANSACTION`) kèm kiểm tra bất biến tồn phòng:**
   - Khóa dòng mục tiêu bằng `SELECT ... FOR UPDATE` trên `DATPHONG`, `THANHTOAN`, và đúng các dòng `PHONG_TON` thuộc `(Ma_Loai_Phong, Ngay_Luu_Tru IN [Ngay_Nhan_Phong, Ngay_Tra_Phong))`.
   - Kiểm tra điều kiện chống ghi đè: nếu `PHONG_TON.So_Phong_Con_Trong < So_Luong_Phong` (do đã có đơn mới đặt chiếm phòng sau thời điểm đó), **bắt buộc `ROLLBACK`** ngay lập tức và chuyển sang quy trình xử lý sự cố thủ công — tuyệt đối không tạo overbooking âm tồn phòng.
   - Cập nhật chọn lọc đúng khóa chính `WHERE Ma_Dat_Phong = @target_dp_id`; giữ lại hoặc ghi bổ sung bản ghi kiểm toán bù (`LICH_SU_GIU_PHONG` / `LICH_SU_HO_TRO_DON`) ghi rõ lý do rollback (không xóa dấu vết kiểm toán nếu không có yêu cầu pháp lý).
   - Xác minh bất biến tồn phòng trước khi `COMMIT`:
     `So_Phong_Con_Trong = Tong_So_Phong - So_Phong_Da_Dat - So_Phong_Bao_Tri` và `So_Phong_Con_Trong >= 0`.
5. **Bước 5 — Bật lại tác vụ & đối soát:**
   - Bật lại `BookingOne_ReleaseExpiredHolds`, kiểm tra `/admin/dashboard/` 6 phạm vi và chạy `start_bookingone.ps1 -StatusOnly -Json`.

### 3.4. Cấp 3 — Phục hồi Chọn lọc Yêu cầu Tư vấn (`YEU_CAU_DAT_PHONG`)

Áp dụng khi cần mở lại hoặc hoàn tác trạng thái một yêu cầu tư vấn cụ thể (`Ma_Yeu_Cau`) mà không đụng tới bất kỳ bảng đặt phòng/tài chính nào:

1. Sao lưu trước các dòng liên quan trong `YEU_CAU_DAT_PHONG`, `YEU_CAU_DAT_PHONG_DICHVU`, `LICH_SU_YEU_CAU_DAT_PHONG` theo `WHERE Ma_Yeu_Cau IN (...)`.
2. Thực hiện trong `START TRANSACTION`:
   - Cập nhật chọn lọc `YEU_CAU_DAT_PHONG.Trang_Thai` và `YEU_CAU_DAT_PHONG_DICHVU.Trang_Thai` cho đúng `Ma_Yeu_Cau` mục tiêu.
   - Ghi thêm 1 dòng lịch sử bù vào `LICH_SU_YEU_CAU_DAT_PHONG` (`Hanh_Dong`, `Ghi_Chu`, `Ma_Nguoi_Thuc_Hien`, `Thoi_Gian`) để giữ chuỗi kiểm toán liền mạch.
   - Xác minh số dòng ảnh hưởng (`ROW_COUNT()`) khớp chính xác trước khi `COMMIT`.

### 3.5. Cấp 4 — Phục hồi Chọn lọc Lịch Giá & Tồn phòng Cuốn chiếu (`GIA_PHONG`, `PHONG_TON`)

Khi cần hoàn tác các dòng lịch tương lai vừa mở bởi `BookingOne_ExtendRollingCalendar`:

1. Chuyển tác vụ sang `DryRun` hoặc `Disable-ScheduledTask -TaskName "BookingOne_ExtendRollingCalendar"`.
2. Truy vấn kiểm tra trước (`SELECT COUNT(*)`) phạm vi mục tiêu: lọc nghiêm ngặt theo `Ma_Loai_Phong IN (1,2,3,4,5,6)` và `Ngay_Ap_Dung >= '<ngay_bat_dau_rollback>'` (đối với `GIA_PHONG`), và đối với `PHONG_TON` **bắt buộc** thêm chốt an toàn `AND So_Phong_Da_Dat = 0 AND So_Phong_Giu_Cho = 0 AND So_Phong_Da_Xac_Nhan = 0` để tuyệt đối không xóa dòng tồn phòng đã gắn đơn đặt phòng thật.
3. Thực thi trong `START TRANSACTION`, kiểm tra lại số dòng ảnh hưởng và `COMMIT`.

### 3.6. Cấp 5 — Khôi phục Toàn phần CSDL (Chỉ dùng cho Sự cố Toàn hệ thống)

Chỉ sử dụng khi toàn bộ CSDL bị hỏng và Chủ dự án chấp nhận mất mọi giao dịch sau mốc snapshot:

1. Dừng Flask AI (`:5000`) và vô hiệu hóa cả 2 tác vụ Scheduler.
2. Kiểm tra mã băm SHA-256 tệp `.sql` trong `backups/bc167_before_owner_approved_operations/` (hoặc `backups/bc166_before_final_release/`) khớp `backup_manifest_*.json` và có dòng cuối `-- Dump completed`.
3. Nạp lại vào **duy nhất** CSDL `ql_datphongkhachsan` (tuyệt đối không tạo DB phụ/test/demo).
4. Khởi động lại bằng `start_bookingone.ps1 -Json` và xác minh đầy đủ `GET /api/health`, `GET /api/price-model-status`.

---

## 4. Quản trị Thông tin Đăng nhập, Phân quyền CSDL & Kiểm soát NTFS ACL

### 4.1. Nguyên tắc Tách quyền CSDL Tối thiểu (Least-Privilege DB)

| Lớp dịch vụ | Tài khoản MariaDB | Phạm vi quyền | Nguồn cấu hình ngoài webroot |
|---|---|---|---|
| **PHP Web & Scheduler** | `bookingone_app@localhost` | Chỉ DML (`SELECT/INSERT/UPDATE/DELETE`) cần thiết trên `ql_datphongkhachsan`; **không** có `SUPER`, `GRANT`, `DROP DATABASE`, hay quyền đọc `mysql.user` | `storage_secure_config/db_runtime.local.env` (ngoài Apache webroot; `booking_khach_san/.env` chỉ làm fallback & bị chặn HTTP `403`) |
| **Flask Hybrid AI (`:5000`)** | `bookingone_ai_ro@localhost` | **Chỉ đọc (`SELECT`, `SHOW VIEW`)** trên `ql_datphongkhachsan`; mọi thao tác ghi/DDL bị MariaDB từ chối | `storage_secure_config/db_runtime.local.env` (`AI_DB_USER` / `AI_DB_PASS`) |
| **API nội bộ PHP <-> Flask** | Header `X-BookingOne-Internal-Token` | Bắt buộc khớp constant-time (`hmac.compare_digest`) cho `exclude_booking_id > 0`; fail-closed `HTTP 403` nếu thiếu/sai/chưa cấu hình token | `storage_secure_config/ai_internal_token.local.env` |

### 4.2. Kiểm chứng NTFS ACL Thực tế tại Mốc BC168 (Đọc trực tiếp `icacls`)

Toàn bộ thư mục sao lưu và tệp bí mật cục bộ đều đã gỡ bỏ quyền thừa kế rộng (`Users`, `Authenticated Users`, `Everyone`) và chỉ cấp toàn quyền `(F)` cho đúng **3 chủ thể hệ thống/chủ máy** (`LAPTOP-SGK3EG8L\dangx`, `BUILTIN\Administrators`, `NT AUTHORITY\SYSTEM`):

| Đường dẫn kiểm tra | Quyền NTFS ACL xác minh (`icacls`) | Tính bền vững kế thừa (`OI`/`CI`) |
|---|---|---|
| `backups/bc166_before_final_release` | Chỉ `dangx`, `Administrators`, `SYSTEM`: `(OI)(CI)(F)` | Đạt — mọi tệp/thư mục con kế thừa tự động |
| `backups/bc167_before_owner_approved_operations` | Chỉ `dangx`, `Administrators`, `SYSTEM`: `(OI)(CI)(F)` | Đạt — mọi tệp/thư mục con kế thừa tự động |
| `backups/bc168_before_thesis_finalization` | Chỉ `dangx`, `Administrators`, `SYSTEM`: `(OI)(CI)(F)` | Đạt — mọi tệp/thư mục con kế thừa tự động |
| `storage_secure_config/` | Chỉ `dangx`, `Administrators`, `SYSTEM`: `(OI)(CI)(F)` | **Đã xác minh bền vững:** `(OI)(CI)(F)` (Object Inherit + Container Inherit) bật trên thư mục gốc; `8/9` tệp con hiện hữu (`ai_recommendation_runtime.log`, `vnpay_ipn_requests.log`, `vnpay_merchant.local.env`, `vnpay_refund_api.log`, `vnpay_refund_reconcile.log`, `.htaccess`, `cacert.pem`, `vnpay_merchant.example.env`) mang cờ `(I)(F)` kế thừa chỉ đúng 3 chủ thể trên; `db_runtime.local.env` mang quyền tường minh `(F)` cho đúng 3 chủ thể trên. Mọi tệp tạo mới bên trong `storage_secure_config/` tự động kế thừa ACL hạn chế, không hở cho `Users`/`Everyone`. |
| `booking_khach_san/.env` | Chỉ `dangx`, `Administrators`, `SYSTEM`: `(F)` | Đạt (tệp đơn lẻ đã cô lập + chặn HTTP `403` qua `.htaccess`) |

### 4.3. Quản trị Tài khoản, Trạng thái Chờ Xác nhận & Xoay vòng Bí mật Thương mại

1. **Tài khoản `NGUOIDUNG` (`14/14` dùng `bcrypt` 60 ký tự, `0` plaintext fallback):**
   - **Chính sách `NEED_OWNER_RESET` cho 5 tài khoản gốc `#1..#5`:** Các tài khoản `#1` (`admin`), `#2` (`hotel_admin`), `#3`, `#4`, `#5` (`customer`) đã được nâng cấp băm `bcrypt` từ BC166 nhưng có nguồn gốc từ bộ dữ liệu khởi tạo đồ án. Trước bất kỳ kịch bản mở mạng hoặc triển khai ngoài máy cục bộ nào, Chủ dự án **bắt buộc** thực hiện đặt lại mật khẩu mạnh duy nhất (kích hoạt quy trình `NEED_OWNER_RESET` cho `#1..#5`) và vô hiệu hóa (`Trang_Thai = 'inactive'`, không `DELETE` để bảo toàn khóa ngoại lịch sử) toàn bộ các tài khoản `@test.local`.
2. **Bảo lưu Trung thực Hạng mục `OA-07 = NEED_OWNER_CONFIRMATION`:**
   - Hai đơn đặt phòng nội bộ `#3` (`BK202605080A3A9C`) và `#4` (`BK202605110D7D20`) cùng hai bản ghi giao dịch tiền mặt `TX #3/#4` (`cash`) được **giữ nguyên 100% không tự ý hủy hay chỉnh sửa** vì chưa có xác nhận văn bản trực tiếp từ Chủ dự án về việc có hay không phát sinh thu tiền mặt ngoài hệ thống. Mọi thao tác xử lý tiếp theo trên `#3/#4` bắt buộc có phê duyệt tường minh của Chủ dự án.
3. **Danh mục Xoay vòng Bí mật Bên ngoài Trước Khi Mở Thương mại (`SEC-01..SEC-07`, `OA-16`, `OA-17`):**
   - **Google OAuth (`GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET`):** Tạo OAuth Client riêng cho domain production HTTPS và xoay vòng bí mật (không tái sử dụng khóa đồ án).
   - **SMTP Mail (`MAIL_USERNAME` / `MAIL_PASSWORD`):** Tạo App Password / SMTP credential riêng cho môi trường production và thu hồi App Password cục bộ cũ.
   - **VNPAY Merchant (`vnpay_merchant.local.env`):** Giữ tuyệt đối `VNPAY_ALLOW_PRODUCTION=0` trong suốt giai đoạn đồ án/sandbox; khi có hợp đồng pháp lý và cổng thật, cập nhật `TmnCode`/`HashSecret` thật ngoài webroot, kiểm thử đối soát IPN/Refund qua HTTPS cố định rồi mới chuyển cờ production.
   - **MariaDB `root` & Token nội bộ:** Đặt mật khẩu mạnh cho `root@localhost`, định kỳ xoay vòng mật khẩu `bookingone_app`, `bookingone_ai_ro` và `BOOKINGONE_INTERNAL_API_TOKEN` trong `storage_secure_config/`.
   - **Mã hóa bản sao lưu:** Mã hóa toàn bộ thư mục `backups/` trước khi lưu trữ dài hạn hoặc sao chép sang phương tiện ngoài máy.

---

## 5. Phạm vi Lắng nghe Mạng Cục bộ XAMPP (Bind Scope — Công bố Trung thực)

Để tôn trọng môi trường XAMPP dùng chung trên máy phát triển, các tệp cấu hình toàn cục của XAMPP (`C:\xampp\mysql\bin\my.ini` và `C:\xampp\apache\conf\httpd.conf`) **không bị chỉnh sửa tự động** trong phạm vi BC168. Thực trạng cổng lắng nghe được kiểm chứng chỉ đọc tại thời điểm BC168 như sau:

| Dịch vụ | Cổng & Địa chỉ lắng nghe thực tế (`Get-NetTCPConnection`) | Cấu hình hiện tại (chỉ đọc) | Đánh giá & Khuyến nghị khi Go-Live |
|---|---|---|---|
| **Flask Hybrid AI** | `127.0.0.1:5000` | `api_goi_y.py` cố định `host="127.0.0.1"` | **Đạt cô lập loopback-only** — không lộ ra LAN/WAN. |
| **VNPAY IPN Gateway** | Không chạy mặc định (`:8090` tắt khi không dùng tunnel) | `tools/vnpay_ipn_gateway.py`: `127.0.0.1:8090`, chỉ cho phép `/BookingOne/vnpay-ipn.php` & `/BookingOne/vnpay-return.php`; chặn `403` với `/admin/`, `/phpmyadmin/`, `/.env` | **Đạt cô lập tĩnh** — chỉ bật tạm khi kiểm thử VNPAY IPN qua Cloudflare Tunnel. |
| **Apache HTTP / HTTPS** | `0.0.0.0:80`, `[::]:80`, `0.0.0.0:443`, `[::]:443` | `C:\xampp\apache\conf\httpd.conf` dòng 60: `Listen 80` (mặc định XAMPP local) | **Giới hạn cục bộ đã công bố:** Lắng nghe wildcard trên máy phát triển. Khi trình diễn cục bộ cần giữ Windows Firewall chặn kết nối từ mạng công cộng; khi triển khai thực tế cần reverse proxy HTTPS chuẩn, chứng chỉ TLS công khai, và chặn truy cập `/phpmyadmin/`. |
| **MariaDB** | `[::]:3306` | `C:\xampp\mysql\bin\my.ini` dòng 46: `# bind-address="127.0.0.1"` (đang chú thích, mặc định XAMPP local) | **Giới hạn cục bộ đã công bố:** Dù tài khoản ứng dụng đã khóa phạm vi `@localhost` (`bookingone_app@localhost`, `bookingone_ai_ro@localhost`), trước khi triển khai thương mại hoặc kết nối mạng không tin cậy **bắt buộc** bỏ chú thích `bind-address=127.0.0.1` trong `my.ini` và khóa tường lửa cổng `3306`. |
