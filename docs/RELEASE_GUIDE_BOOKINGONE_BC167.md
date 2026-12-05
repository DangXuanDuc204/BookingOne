# Hướng dẫn Phát hành & Vận hành BookingOne — Phiên bản Chốt Bảo vệ Đồ án (BC167)

> **Tài liệu kỹ thuật chính thức** cho hệ thống **BookingOne** (`D:\Do_An_Tot_Nghiep\BookingOne`) — kế thừa và cập nhật trực tiếp từ [`RELEASE_GUIDE_BOOKINGONE_BC166.md`](RELEASE_GUIDE_BOOKINGONE_BC166.md) sau khi thực thi các hạng mục vận hành được Chủ dự án phê duyệt trong BC167.  
> **Trạng thái phát hành:** **FINAL RELEASE (`AUDIT_APPROVED` `20/20`, `0 FAIL`, `0 NOT_VERIFIED`, `auditor_zero_db_mutation=true`)** — Nhóm A: **`READY_FOR_THESIS_DEFENSE_WITH_DOCUMENTED_LOCAL_LIMITATIONS`**; Nhóm B: **`COMMERCIAL_GOLIVE_BLOCKED`** (`0` chặn đồ án, `10` chặn thương mại giảm từ `14`).  
> **Git & Báo cáo:** Baseline `main@35ed29d`, siêu dữ liệu commit chốt BC167 lưu ngoài Git tại `scratch/bc167/agent07/git_commit_bc167.json`; tài liệu AI học thuật giữ nguyên bản tại [`AI_THESIS_ALIGNMENT_BC166.md`](AI_THESIS_ALIGNMENT_BC166.md).  
> **Cam kết bảo mật:** Chứa **0 bí mật**, **0 mật khẩu thô**, **0 SQL dump**, và **0 PII khách hàng thô**.

---

## 1. Môi trường & Khởi động Dịch vụ (`start_bookingone.ps1`)

| Thành phần | Phiên bản xác minh | Đường dẫn / Cổng chuẩn | Quyền CSDL / Bảo mật |
|---|---|---|---|
| Hệ điều hành & Múi giờ | Windows (`Asia/Ho_Chi_Minh`, `+07:00`) | Đồng bộ Windows, PHP, MariaDB, Flask (`+07:00`) | NTFS ACL giới hạn trên `storage_secure_config/`, `backups/bc166_*`, `backups/bc167_*` |
| Apache HTTP Server | `Apache/2.4.58 (Win64)` (XAMPP) | Cổng `80` (`http://localhost/BookingOne/`) | `/.env` bị chặn HTTP `403`, `storage_secure_config/` trả `404` |
| PHP Runtime | `PHP 8.0.30` (XAMPP) | `C:\xampp\php\php.exe` | Kết nối MariaDB bằng `bookingone_app@localhost` (DML tối thiểu, không `root`) |
| MariaDB Database | `10.4.32-MariaDB` (XAMPP) | Cổng `3306`, DB duy nhất: `ql_datphongkhachsan` (`14` DB hệ thống, `0` DB test/demo) | `14/14` `NGUOIDUNG` băm `bcrypt` 60 ký tự, `0` plaintext fallback |
| Python & Flask AI API | `Python 3.13.1`, `Flask 3.1.1`, `XGBoost 3.4.1`, `scikit-learn 1.6.1` | Loopback `127.0.0.1:5000` (`/api/health`) | Kết nối MariaDB bằng `bookingone_ai_ro@localhost` (`SELECT`/`SHOW VIEW` only); `exclude_booking_id` khóa fail-closed HTTP `403` (`X-BookingOne-Internal-Token`) |

```powershell
Set-Location D:\Do_An_Tot_Nghiep\BookingOne

# 1. Kiểm tra trạng thái toàn stack (không khởi động lại dịch vụ)
powershell -NoProfile -ExecutionPolicy Bypass -File .\start_bookingone.ps1 -StatusOnly -Json

# 2. Khởi động đầy đủ Apache (:80) + MariaDB (:3306) + Flask AI (:5000)
powershell -NoProfile -ExecutionPolicy Bypass -File .\start_bookingone.ps1 -Json

# 3. Khởi động lại riêng Flask AI (không làm gián đoạn Apache/MariaDB)
powershell -NoProfile -ExecutionPolicy Bypass -File .\start_bookingone.ps1 -SkipApache -SkipMySql -RestartAI -Json
```

---

## 2. Vận hành Live Scheduler (`--apply`) & Quy trình Dừng / Rollback An toàn

Sau khi Chủ dự án phê duyệt `OA-01`, `OA-03` và `OA-02` (chỉ bật `OA-02` sau khi `OA-03` hoàn tất), cả 2 tác vụ Windows Task Scheduler đã chuyển sang trạng thái **Live Apply** (`State = Ready`, chạy dưới tài khoản CSDL tối thiểu `bookingone_app@localhost`, `0` bí mật trong XML/arguments):

| Tác vụ Windows | Trạng thái BC167 | Tham số Live Apply hiện hành | Xác minh thực tế BC167 |
|---|---|---|---|
| `\BookingOne_ExtendRollingCalendar` (`OA-01`) | `Ready` (**`LIVE_APPLY_NOOP`**) | `--apply --acquire-lock --days=365 --max-rows=3000 --room-types=1,2,3,4,5,6` (`StartWhenAvailable=true`, `IgnoreNew`, `PT15M`, chạy hàng đêm `02:15`) | Run 1 (`20:06:49`) & Run 2 (`20:06:51`) đều `exit_code=0`, `lock_acquired=true`, `total_rows_added=0` (đã phủ đủ `2.190/2.190` dòng `2026-12-05..2027-12-04`; `2027-12-05=NULL` fail-closed) |
| `\BookingOne_ReleaseExpiredHolds` (`OA-02`) | `Ready` (**`LIVE_APPLY_NOOP`**) | `--apply --acquire-lock --max-orders=50 --source=windows_task_scheduler` (`StartWhenAvailable=true`, `IgnoreNew`, `PT5M`, `ExecutionTimeLimit=PT10M`) | Bật lúc `20:07:59` (nghiêm ngặt sau `OA-03` lúc `20:07:41`); các lượt quét tự động `PT5M` (`20:08..20:33`) đều `completed`, `eligible=0`, `released=0`, bảo toàn tuyệt đối `#429` (`paid_protected=1`); chạy thủ công không truyền cờ vẫn mặc định `--dry-run` |

**Quy trình Dừng khẩn cấp & Rollback Scheduler an toàn:**

```powershell
# A. Tạm dừng ngay tác vụ giải phóng giữ chỗ (giữ nguyên dữ liệu DB)
Disable-ScheduledTask -TaskName "BookingOne_ReleaseExpiredHolds"

# B. Đưa lịch cuốn chiếu về chế độ Dry-Run (hoặc Disable)
powershell -NoProfile -ExecutionPolicy Bypass -File .\database\install_rolling_calendar_task.ps1 -Mode DryRun

# C. Khôi phục cấu hình Task XML gốc trước BC167 (khi cần rollback toàn phần)
Register-ScheduledTask -TaskName "BookingOne_ExtendRollingCalendar" -Xml (Get-Content -Raw ".\backups\bc167_before_owner_approved_operations\schedulers\BookingOne_ExtendRollingCalendar.xml") -Force
Register-ScheduledTask -TaskName "BookingOne_ReleaseExpiredHolds" -Xml (Get-Content -Raw ".\backups\bc167_before_owner_approved_operations\schedulers\BookingOne_ReleaseExpiredHolds.xml") -Force
```

---

## 3. Quy trình Giải phóng Giữ chỗ Quá hạn & Xử lý VNPAY IPN Đến muộn / Trùng lặp

1. **Giải phóng giữ chỗ có kiểm soát (`OA-03` — đã áp dụng sống trên `#465`):**
   - Trong BC167 Phase E, đơn Sandbox chưa thanh toán quá hạn `#465` (`BK20261130678841`, `2.420.000đ`) đã được xử lý qua hàm nghiệp vụ chính thức kèm `ADMIN_OVERRIDE [OA-03]`: `DATPHONG #465 -> da_huy` (`Da_Giai_Phong_Giu_Cho=1`, `Thoi_Gian_Giai_Phong=2026-12-05 20:07:41`), `THANHTOAN #401 -> that_bai`, `PHONG_TON #835` trả tồn chính xác `Tong=4 / Da_Dat=0 / Giu_Cho=0 / Da_Xac_Nhan=0 / Con_Trong=4`, ghi `HUY_DATPHONG #150` (`So_Tien_Hoan=0đ`), `LICH_SU_GIU_PHONG #276`, `HOA_HONG_DON #41787 -> da_huy_hoac_hoan`, `0` email, `0` bản ghi `HOANTIEN`. Gọi lại lần 2 trả HTTP `409` idempotent (`24/24` assertions PASS).
2. **Bảo vệ đơn đã thanh toán / đặt cọc (Tiêu chí `C2`):**
   - `cron_release_expired_holds.php` và `booking-hold-functions.php` cấm tuyệt đối chạm vào đơn đã có giao dịch thành công hoặc trạng thái `dat_coc`/`da_thanh_toan`. Thực tế quét sống `PT5M` chứng minh `#429` (đã cọc `726.000đ`) luôn được phân loại `paid_protected=1`, không bị giải phóng.
3. **Chốt chặn VNPAY IPN đến muộn / gửi trùng (Tiêu chí `C9`):**
   - Kiểm thử hồi quy rollback-TX (Agent 05+06, `177/177 PASS`) xác nhận khi VNPAY IPN gửi đến muộn hoặc lặp lại cho đơn đã hủy `#465`: hệ thống **không phục sinh đơn**, **không khóa lại** `PHONG_TON #835` (giữ `4/0/0/0/4`), và trả `RspCode=02` idempotent cho bản tin lặp. Nếu trong vận hành thương mại thật phát sinh giao dịch VNPAY thành công đến sau khi hủy giữ chỗ, hệ thống ghi log đối soát muộn để Admin Tổng kiểm tra và xử lý hoàn tiền có chứng từ trên `/admin/hoan-tien/` (không tự động mở lại đơn).

---

## 4. Phân loại Thực thể CSDL (`ql_datphongkhachsan`: `60` Bảng Vật lý + `3` View)

> **Giải trình chênh lệch `35` vs `60` bảng (tránh sai lệch ERD trong Khóa luận):**  
> Ở BC166, Agent 08 (`BC166-20`) thực hiện băm kiểm chứng tập con **`35` bảng trọng yếu** (`tables_fingerprinted = 35`) để chứng minh không biến đổi CSDL, dẫn đến ghi chú nhầm "ERD 35 bảng" trong `HANDOFF.md` bản BC166. Kết quả truy vấn trực tiếp `information_schema.TABLES` của `ql_datphongkhachsan` (BC167 `bc167_baseline.json` & Agent 08 `BC167-20`) xác nhận lược đồ vật lý đầy đủ gồm chính xác **`60 BASE TABLE` + `3 VIEW` = `63` đối tượng**. Khi vẽ ERD khóa luận, có thể trình bày **ERD lõi nghiệp vụ (`39` bảng)** trong chương thiết kế và liệt kê đầy đủ **nhóm hỗ trợ/nhật ký kiểm toán (`21` bảng) + `3` View** ở phụ lục Data Dictionary để đảm bảo khớp 100% với CSDL thực.

### 4.1. Nhóm (a) — `39` Bảng Nghiệp vụ Lõi (Core Business / Domain Tables)
- **Người dùng & Đối tác (`5`):** `nguoidung` (14), `doitac` (4), `hop_dong_doi_tac` (0), `tai_lieu_doitac` (0), `yeu_cau_hop_tac` (0).
- **Danh mục Địa lý & Tiện ích (`5`):** `tinh_thanh` (44), `don_vi_hanh_chinh` (34), `tiennghi` (32), `dichvu` (46), `cam_nang_du_lich` (4).
- **Khách sạn, Hạng phòng & Đa phương tiện (`10`):** `khachsan` (207), `anh_khachsan` (536), `chinhsach_khachsan` (98), `khachsan_tiennghi` (1.390), `khachsan_dichvu` (423), `loai_phong` (557), `anh_loai_phong` (919), `loai_phong_tiennghi` (1.304), `loai_phong_dichvu` (2), `yeuthich_khachsan` (3).
- **Giá, Tồn phòng & Khuyến mãi (`4`):** `gia_phong` (2.332), `phong_ton` (25.712), `khuyenmai` (6), `ma_giam_gia` (18).
- **Đặt phòng, Lưu trú, Tư vấn & Đánh giá (`9`):** `datphong` (130), `datphong_phong` (130), `datphong_gia_phong` (17), `datphong_dichvu` (0), `khach_o` (0), `huy_datphong` (8 sau OA-03), `danhgia` (120), `yeu_cau_dat_phong` (3), `yeu_cau_dat_phong_dichvu` (1).
- **Thanh toán, Hoàn tiền & Hoa hồng (`6`):** `thanhtoan` (129), `hoantien` (0), `cau_hinh_hoa_hong` (0), `hoa_hong_don` (130), `ky_quyet_toan_hoa_hong` (0), `chi_tiet_quyet_toan_hoa_hong` (0).

### 4.2. Nhóm (b) — `21` Bảng Kiểm toán, Lịch sử, Bảo mật & Hỗ trợ Vận hành
- **Nhật ký kiểm toán & lịch sử (`15`):** `lich_su_chay_tac_vu_giu_phong` (1.127+ live `PT5M`), `lich_su_chinh_sach_thanh_toan` (0), `lich_su_gia_phong` (2.190), `lich_su_giu_phong` (185 sau OA-03), `lich_su_hoa_hong` (0), `lich_su_ho_tro_don` (0), `lich_su_kiem_duyet_khachsan` (10), `lich_su_kiem_duyet_loai_phong` (124), `lich_su_phan_loai_du_lieu` (242), `lich_su_quan_tri_tai_khoan` (0), `lich_su_quyet_toan_hoa_hong` (0), `lich_su_ton_phong` (1.206), `lich_su_xac_minh_doitac` (0), `lich_su_yeu_cau_dat_phong` (3 sau OA-13), `lich_su_yeu_cau_hop_tac` (0).
- **Bảo mật, Xác thực & Phân quyền (`3`):** `password_reset_rate_limit` (0), `password_reset_tokens` (0), `phancong_admin_khachsan` (7).
- **Hỗ trợ vận hành, Email & Dữ liệu ứng viên (`3`):** `email_log` (14), `khachsan_da_xem` (45), `ung_vien_khach_san` (560).

### 4.3. Nhóm (c) — `3` Khung nhìn (Views)
- `view_datphong_gan_day`, `view_doanh_thu_ngay`, `view_khachsan_gia_thap_nhat` (đều chạy `SQL SECURITY INVOKER` sau `BC161`).

---

## 5. Đối soát Tài chính 6 Phạm vi, Cảnh báo Dashboard & Ma trận `OA-01..OA-17` (Hậu BC167)

### 5.1. Tổng hợp Tài chính 6 Phạm vi (Khớp `6/6` bề mặt & `18/18` Export XLSX/PDF/CSV)

| Phạm vi (`scope`) | Tổng đơn | Hợp lệ / Hủy | Valid GMV | Thực thu ròng (`Net Paid`) | Công nợ chờ (`Active + Overdue`) | Ghi chú đối soát |
|---|---:|---:|---:|---:|---:|---|
| **`operational`** (Vận hành hiện tại) | `14` | `5` / `9` | `15.740.000đ` | `5.378.000đ` | `10.362.000đ` (`3.388.000đ` + `6.974.000đ`) | Giảm `-2.420.000đ` GMV & công nợ quá hạn sau `OA-03` (`#465`) |
| `internal_thesis` (Nội bộ đồ án) | `4` | `3` / `1` | `8.480.000đ` | `3.200.000đ` | `5.280.000đ` (`0đ` + `5.280.000đ`) | Giữ nguyên `#2`, `#3`, `#4` (`OA-07` = `NEED_OWNER_CONFIRMATION`) |
| `sandbox` (Sandbox VNPAY) | `10` | `2` / `8` | `7.260.000đ` | `2.178.000đ` | `5.082.000đ` (`3.388.000đ` + `1.694.000đ`) | Giữ nguyên `#427` (active) & `#429` (paid-immune); `TX` chờ = `0` |
| `historical_demo` (Lịch sử mẫu) | `116` | `97` / `19` | `559.484.000đ` | `318.200.000đ` | `241.284.000đ` (`161.238.000đ` + `80.046.000đ`) | Giữ nguyên `19` hoàn tiền lịch sử (`89.660.000đ`), `HOANTIEN=0` |
| `commercial_verified` (Thương mại) | `0` | `0` / `0` | `0đ` | `0đ` | `0đ` | Trung thực 100%, `VNPAY_ALLOW_PRODUCTION=0` |
| **`all`** (Toàn bộ dữ liệu) | `130` | `102` / `28` | `575.224.000đ` | `323.578.000đ` | `251.646.000đ` (`164.626.000đ` + `87.020.000đ`) | Phân hoạch 4 chiều khớp tuyệt đối (`14 + 116 = 130`) |

- **Mô phỏng đối chứng `POL-02` (10% ex-VAT hậu `OA-03`, không ghi DB, `CAU_HINH_HOA_HONG=0`):** Trên `5` đơn `operational` hợp lệ (`#2, #3, #4, #427, #429`), `Valid GMV = 15.740.000đ` trừ VAT `1.140.000đ` = Cơ sở tính `14.600.000đ` -> Dự kiến `10% = 1.460.000đ` (chênh `114.000đ` so với `10%` GMV); `Net Paid = 5.378.000đ` trừ VAT trong tiền cọc `198.000đ` = `5.180.000đ` -> `POL-02A Cash-Basis = 518.000đ` (chênh `19.800đ`) vs `POL-02B Post-Checkout = 0đ`.

### 5.2. Cảnh báo Dashboard Sống (Trung thực 3 Vai trò, 0 Ép Ẩn)
- **Admin Tổng:** `15 -> 13` (phạm vi vận hành `8 -> 6`; đã tự sạch `expired_unpaid_holds` nhờ `OA-03` và `consultation_open` nhờ `OA-13`; `pending_tx_operational` giảm `3 -> 2` còn `TX #3/#4`).
- **Operator:** `9 -> 7` (phạm vi vận hành `5 -> 3`; sạch hoàn toàn hàng đợi yêu cầu tư vấn quá hạn và giữ chỗ hết hạn).
- **Hotel Admin (KS `#1..#4`):** `7 -> 6` (phạm vi vận hành `5 -> 4`; sạch giữ chỗ hết hạn, `pending_tx_anomalies` giảm `3 -> 2`).

### 5.3. Tình trạng `17` Hạng mục Quyết định (`OA-01..OA-17`, `owner_approval_matrix_bc167.json`)
- **Đã hoàn tất trong BC167 (`4` hạng mục):** `OA-01` (`LIVE_APPLY_NOOP`), `OA-02` (`LIVE_APPLY_NOOP`), `OA-03` (`PASS_DEPLOYED_DATA`), `OA-13` (`PASS_DEPLOYED_DATA`).
- **Giữ lại trung thực chờ xác nhận bổ sung (`1` hạng mục):** `OA-07` (`NEED_OWNER_CONFIRMATION` — `#3/#4` & `TX #3/#4` tiền mặt `cash` giữ nguyên 100% vì thiếu văn bản xác nhận trực tiếp từ Chủ dự án rằng không phát sinh thu tiền mặt ngoài hệ thống).
- **Chặn Bảo vệ Đồ án:** **`0 / 17`**.
- **Chặn Thương mại Go-Live còn lại (`10 / 17`, giảm từ `14`):** `OA-04` (`#429`), `OA-06` (`#2`), `OA-07` (`#3/#4`), `OA-08` (Hợp đồng `HOP_DONG_DOI_TAC=0`), `OA-09` (Tỷ lệ hoa hồng `CAU_HINH_HOA_HONG=0`), `OA-10` (Chính sách `POL-02`), `OA-12` (`DOITAC #39` mojibake), `OA-14` (16 ảnh đối tác bản quyền), `OA-16` (`VNPAY_ALLOW_PRODUCTION=0`), `OA-17` (SMTP/OAuth/Maps thương mại & xoay vòng `SEC-01..SEC-07`). (`7` hạng mục không chặn thương mại / đã xong: `OA-01, OA-02, OA-03, OA-05, OA-11, OA-13, OA-15`).

---

## 6. Sao lưu, Migration (`BC161..BC167`) & Mô hình AI

- **Snapshot chuẩn BC167:** `backups/bc167_before_owner_approved_operations/backup_manifest_bc167.json` (tạo lúc `2026-12-05T19:57:47+07:00`, trước `OA-01` & `OA-03`; SQL dump `4.342.905` bytes đã kiểm SHA-256 + `Dump completed`, `2` Task XML gốc, NTFS ACL giới hạn).
- **Migration & Nhật ký thay đổi:** Giữ nguyên `29` tệp SQL `BC161..BC165` + hồ sơ `BC166` (`bcrypt 14/14`, `bookingone_app`/`bookingone_ai_ro`). BC167 bổ sung nhật ký vận hành sống cho `OA-01/02/03/13` và sửa `2` tệp kịch bản hold scheduler (`database/cron_release_expired_holds.php`, `database/run_release_expired_holds.bat`) đã băm SHA-256 tại [`release_manifest_bc167.json`](release_manifest_bc167.json).
- **AI & Benchmark học thuật:** Giữ nguyên vẹn `7` tệp model, `3` tệp dataset, `pytest 47/47 PASS`, và [`AI_THESIS_ALIGNMENT_BC166.md`](AI_THESIS_ALIGNMENT_BC166.md) (XGBoost EUR `MAE=26.0158`, `RMSE=33.7573`, `R²=0.5815`; mô hình VND giữ trung thực `CHUA_DU_DU_LIEU`, Checkout dùng 100% giá MySQL `GIA_PHONG`).

---

## 7. Kịch bản Demo Bảo vệ Đồ án 4 Vai trò (10–12 phút) & Giới hạn Phi thương mại

> **Nguyên tắc vàng khi trình diễn:** Tuyệt đối không xóa/sửa các đơn bảo vệ còn lại (`#2, #3, #4, #427, #429`) và không tắt quyền `bookingone_ai_ro`; chỉ trình diễn trên dữ liệu đọc hoặc luồng kiểm chứng an toàn.

1. **Khởi động & Kiến trúc (1 phút):** Chạy `start_bookingone.ps1 -StatusOnly -Json` chứng minh 3 dịch vụ (`:80`, `:3306`, `:5000`) đồng bộ `+07:00`, quyền CSDL tối thiểu (`bookingone_app` / `bookingone_ai_ro`), và 2 tác vụ Windows Task Scheduler đang `Ready` ở chế độ `--apply` có `GET_LOCK`.
2. **Vai trò 1 — Khách hàng (Customer, 3 phút):**
   - Tìm kiếm khách sạn bằng AI Hybrid trên trang chủ & trang chi tiết `KS #2 / LP #3`.
   - Mở `dat-phong.php` ngày `2026-12-17` cho `LP #3`: chứng minh đồng bộ kiểm soát sức chứa 2 chiều dịch vụ `#96` (Late Check-out) giữa PHP & Flask AI (`raw=4`, `#427` giữ `1` suất turnover -> `effective=3`) và chứng minh `exclude_booking_id=427` không token bị Flask chặn `403`.
3. **Vai trò 2 — Quản trị Khách sạn (Hotel Admin, 2 phút):**
   - Đăng nhập `bcrypt`, xem Dashboard KS `#2` (`6` cảnh báo sống trung thực, đã sạch cảnh báo giữ chỗ hết hạn), mở Tồn phòng `PHONG_TON #835` (`2026-12-01` đã hoàn tồn `4/0/0/0/4` sau `OA-03`) và lịch giá 365 ngày (`2026-12-05..2027-12-04`).
4. **Vai trò 3 — Điều hành (Operator, 2 phút):**
   - Xem Dashboard (`7` cảnh báo sống, `3` cảnh báo vận hành), mở `/admin/yeu-cau-dat-phong/` chứng minh `0` yêu cầu tư vấn quá hạn mở (`#62/#63/#64` & dịch vụ `#18` đã đóng `tu_choi` kèm `3` nhật ký kiểm toán), xác nhận RBAC chặn `403` các trang Admin Tổng.
5. **Vai trò 4 — Quản trị Hệ thống (Admin Tổng, 3 phút):**
   - Dashboard 6 phạm vi (`13` cảnh báo sống): đối khớp `operational = 14` đơn (`5` hợp lệ / `9` hủy), `Valid GMV = 15.740.000đ`, `Thực thu ròng = 5.378.000đ`, `Công nợ = 10.362.000đ` (`3.388.000đ` trong hạn + `6.974.000đ` quá hạn), `Thương mại đã xác minh = 0đ`.
   - Mở chi tiết `#465` (đã hủy có kiểm toán `OA-03`), trang Hoa hồng (`POL-02` ex-VAT `14.600.000đ` / `5.180.000đ`), và xuất thử báo cáo XLSX/PDF/CSV.

**Danh mục Điều kiện Thương mại ngoài phạm vi Bảo vệ Đồ án (`COMMERCIAL_GOLIVE_BLOCKED`):**
- Còn `10/17` hạng mục chặn thương mại (`OA-04, OA-06, OA-07, OA-08, OA-09, OA-10, OA-12, OA-14, OA-16, OA-17`): chưa có hợp đồng pháp lý & hoa hồng thật, `VNPAY_ALLOW_PRODUCTION=0`, doanh thu thương mại `0đ`, Apache/MariaDB XAMPP local chưa giới hạn bind-address ngoài localhost, cần chứng chỉ HTTPS công khai và xoay vòng `SEC-01..SEC-07` trước khi mở bán thương mại.

---

## 8. Lộ trình Hoàn thiện Hồ sơ Khóa luận & Bảo vệ (Thesis Deliverables Roadmap)

| Hạng mục Khóa luận | Nguồn dữ liệu chuẩn đã khóa | Yêu cầu hoàn thiện trước ngày bảo vệ |
|---|---|---|
| **1. Sơ đồ UML Use Case (4 vai trò)** | `01_Chuc_Nang_He_Thong.docx` + RBAC thực tế (`70/70` probes PASS) | Phản ánh đúng 4 tác nhân: Customer, Hotel Admin (scoped theo `phancong_admin_khachsan`), Operator, Admin Tổng |
| **2. Sơ đồ Activity Diagram** | Luồng đặt phòng + giữ chỗ `15` phút + thanh toán VNPAY + giải phóng giữ chỗ `OA-02/03` | Thể hiện rõ nhánh hết hạn giữ chỗ, bảo vệ đơn đã cọc (`C2`) và xử lý IPN đến muộn (`C9`) |
| **3. Sơ đồ Sequence Diagram** | `xu-ly-dat-phong.php`, `api_goi_y.py`, `vnpay-ipn.php` | Vẽ 2 sequence trọng điểm: (i) Đồng bộ `#96` 2 chiều PHP <-> Flask AI (`X-BookingOne-Internal-Token`), (ii) VNPAY IPN idempotent + `GET_LOCK` |
| **4. ERD (`60` bảng + `3` View) & Data Dictionary** | Mục 4 tài liệu này + `docs/release_manifest_bc167.json` | Vẽ ERD lõi `39` bảng nghiệp vụ ở chương Thiết kế, liệt kê đầy đủ `21` bảng kiểm toán/hỗ trợ + `3` View ở phụ lục (ghi chú rõ phân biệt với tập con `35` bảng kiểm chứng BC166) |
| **5. Chương AI & Thực nghiệm** | `docs/AI_THESIS_ALIGNMENT_BC166.md` + `4_DangXuanDuc.docx` | Giữ nguyên số liệu XGBoost EUR (`MAE=26.0158`, `RMSE=33.7573`, `R²=0.5815`), Hybrid 44 truy vấn (nêu minh bạch proxy circularity), và cổng chống ML giả `CHUA_DU_DU_LIEU` cho VND |
| **6. Slide Bảo vệ (`15–20` slides)** | Mục 5 & Mục 7 tài liệu này + `10` ảnh chụp PII-masked BC167 | Trình bày kiến trúc 3 tầng, đối soát tài chính 6 phạm vi hậu `OA-03`, bảo mật least-privilege, và tuyên bố trung thực phạm vi đồ án vs thương mại |
| **7. Kịch bản Demo & Ngân hàng Q&A** | Mục 7 tài liệu này + `owner_approval_matrix_bc167.json` | Diễn tập `10–12` phút; chuẩn bị trả lời hội đồng về: (a) Vì sao `commercial_verified=0đ`, (b) Vì sao giữ `OA-07` ở `NEED_OWNER_CONFIRMATION`, (c) Vì sao mô hình giá VND là `CHUA_DU_DU_LIEU`, (d) Cơ chế chống overbooking `#96` & late IPN |
