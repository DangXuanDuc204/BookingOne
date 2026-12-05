# KỊCH BẢN DEMO TRỰC TIẾP TRƯỚC HỘI ĐỒNG — BOOKINGONE (BC168)

> **Thời lượng mục tiêu:** `10 – 12 phút` (thực thi ngay sau `~9 phút 40 giây` trình bày Slide)  
> **Mục tiêu demo:** Chứng minh trực tiếp hệ thống sống gồm đủ 4 vai trò (`Customer` → `Hotel Admin` → `Operator` → `Admin Tổng`), AI Hybrid + bảo vệ `#96` + cổng `CHUA_DU_DU_LIEU`, VNPAY Sandbox, và bằng chứng vận hành 2 tác vụ Windows Task Scheduler.  
> **Nguyên tắc an toàn tuyệt đối:** Tài liệu này chứa **`0` mật khẩu thật, `0` email cá nhân, `0` khóa bí mật**. Khi demo, sinh viên dùng tài khoản thử nghiệm đã chuẩn bị sẵn trên trình duyệt (4 profile / cửa sổ ẩn danh riêng cho 4 vai trò) và KHÔNG thao tác chỉnh sửa trực tiếp trên dữ liệu bảo lưu (`OA-07` `#3/#4`).

---

## 1. Checklist Chuẩn Bị Trước Giờ Bảo Vệ (Pre-Demo Checklist — 15 phút trước khi vào phòng)

Chạy kiểm tra nhanh trên PowerShell (chỉ-đọc, không ghi CSDL):

```powershell
# 1. Khởi động toàn bộ dịch vụ BookingOne (Apache :80, MariaDB :3306, Flask AI :5000)
powershell -ExecutionPolicy Bypass -File "D:\Do_An_Tot_Nghiep\BookingOne\start_bookingone.ps1"

# 2. Kiểm tra 3 cổng dịch vụ đang LISTEN
netstat -ano | Select-String -Pattern ":80\s+.*LISTENING|:3306\s+.*LISTENING|:5000\s+.*LISTENING"

# 3. Kiểm tra sức khỏe Flask AI API (:5000)
Invoke-RestMethod "http://127.0.0.1:5000/api/health" | ConvertTo-Json -Depth 4

# 4. Kiểm tra OBS-02 & Cổng sẵn sàng ML VNĐ (phải tách research_snapshot=103 và live_runtime_stats=102)
Invoke-RestMethod "http://127.0.0.1:5000/api/price-model-status" | ConvertTo-Json -Depth 4

# 5. Kiểm tra trạng thái 2 Windows Task Scheduler
Get-ScheduledTask -TaskName "BookingOne_ExtendRollingCalendar","BookingOne_ReleaseExpiredHolds" | Select-Object TaskName, State
```

**Tiêu chí ĐẠT trước khi bước lên bục:**
- [ ] Apache `:80` trả trang `http://localhost/BookingOne/` HTTP `200`, giao diện không lỗi font/CSS.
- [ ] MariaDB `:3306` hoạt động ổn định, `ql_datphongkhachsan` sẵn sàng.
- [ ] Flask `:5000` `/api/health` trả `status: "ok"`, `db_connected: true`, `mysql_session_tz: "+07:00"`.
- [ ] Flask `:5000` `/api/price-model-status` trả `readiness: "CHUA_DU_DU_LIEU"`, `snapshot_vs_runtime_separated: true`, `research_snapshot.booking_price_rows_non_cancelled: 103`, `live_runtime_stats.booking_price_rows_non_cancelled: 102`.
- [ ] Mở sẵn 4 tab/cửa sổ trình duyệt (hoặc 4 Chrome Profiles): `Customer`, `Hotel Admin`, `Operator`, `Admin Tổng` + 1 tab Terminal sẵn lệnh kiểm tra log Scheduler.
- [ ] Mở sẵn thư mục ảnh chụp dự phòng (`10` ảnh PNG sạch PII) và Slide để fallback trong `5 giây` nếu có sự cố mạng/máy chiếu.

---

## 2. Kịch Bản Demo Chi Tiết Theo Từng Phút (10 – 12 Phút)

| Mốc thời gian | Phân đoạn / Vai trò | Đường dẫn thực tế (`localhost/BookingOne/...`) | Thao tác trình diễn trực tiếp | Điểm nhấn kỹ thuật cần nói với Hội đồng |
| :-: | :--- | :--- | :--- | :--- |
| **00:00 – 01:00** | **Kiểm chứng Dịch vụ sống** | Terminal + `http://127.0.0.1:5000/api/health` & `/api/price-model-status` | Hiển thị JSON trả về của `/api/health` (`bookingone_ai_ro`, `+07:00`) và `/api/price-model-status` (`CHUA_DU_DU_LIEU`, tách `snapshot 103` vs `live 102`). | Chứng minh kiến trúc tách lớp PHP – Flask `:5000` – MariaDB, nguyên tắc đọc tối thiểu và liêm chính khoa học (`OBS-02` đã xử lý). |
| **01:00 – 03:30** | **Vai trò 1: Khách hàng (`customer`) — Tìm kiếm, Bản đồ & AI Hybrid** | `index.php` → `goi-y-khach-san.php` | 1. Chọn ngày nhận/trả (`2` đêm tương lai), `2` người lớn, ngân sách `1,500,000đ/đêm`, tiện nghi *Wifi* + *Hồ bơi*.<br>2. Chọn điểm đến trên bản đồ **MapLibre GL JS + OpenFreeMap** (ví dụ khu vực Chợ Bến Thành).<br>3. Nhấn **Gợi ý phòng AI** → chỉ rõ điểm thành phần `ContentScore (0.40)`, `PriceScore (0.25)`, `DistanceScore (0.20)`, `AmenityScore (0.15)` và khoảng cách Haversine `0.51 km`. | Nhấn mạnh: 46 KS Demo ẩn bị loại 100%; phòng xếp hạng khớp ví dụ tính tay `LP #2 (0.7057)` trong khóa luận; giá luôn đọc từ `GIA_PHONG`. |
| **03:30 – 05:30** | **Vai trò 1: Khách hàng (`customer`) — Chi tiết, Dịch vụ `#96`, Đặt phòng & VNPAY Sandbox** | `chi-tiet-khach-san.php?id=2` → `dat-phong.php` → `vnpay-create-payment.php` | 1. Mở chi tiết khách sạn, chọn hạng phòng còn tồn.<br>2. Tại trang đặt phòng, chỉ mục **Gợi ý dịch vụ đi kèm** (từ `/api/service-recommendations`) và dịch vụ **Trả phòng muộn 15:00 (`#96`)**.<br>3. Áp mã giảm giá (nếu cần), chọn thanh toán **VNPAY Sandbox** → chuyển tới cổng thanh toán mô phỏng VNPAY (hiển thị URL ký `HMAC-SHA512`).<br>4. *(Tùy thời gian)* Quay lại màn hình `dat-phong-cua-toi.php` trình diễn quản lý đơn, hủy/đổi ngày. | Giải thích: tạo đơn khóa dòng `PHONG_TON` bằng `SELECT ... FOR UPDATE`, giữ chỗ `15 phút`; `VNPAY_ALLOW_PRODUCTION = 0` fail-closed; IPN có chốt chặn `C9`. |
| **05:30 – 07:00** | **Vai trò 2: Chủ khách sạn (`hotel_admin`)** | `admin/index.php` → `admin/ton-phong/` → `admin/gia-phong/` → `admin/dat-phong/` | 1. Đăng nhập tài khoản `hotel_admin` đã gán KS.<br>2. Cho thấy dashboard chỉ hiển thị đúng KS được phân công (`PHANCONG_ADMIN_KHACHSAN`).<br>3. Mở lịch tồn phòng `admin/ton-phong/` (chỉ rõ tồn kho phủ đủ 365 ngày) và bảng giá `admin/gia-phong/`.<br>4. Thử gõ URL quản trị người dùng (`admin/nguoi-dung/`) → hệ thống trả **HTTP 403** ngay lập tức. | Chứng minh cơ chế cô lập phạm vi dữ liệu theo đối tác và RBAC `70/70` probes PASS. |
| **07:00 – 08:30** | **Vai trò 3: Nhân viên vận hành (`operator`)** | `admin/index.php` → `admin/kiem-duyet-khach-san/` → `admin/yeu-cau-dat-phong/` → `admin/hoa-hong/` | 1. Mở Trung tâm Vận hành (`ops-views/dashboard.php`) với các cảnh báo sống.<br>2. Mở màn hình kiểm duyệt khách sạn / hợp đồng đối tác (`HOP_DONG_DOI_TAC = 0` trung thực).<br>3. Mở màn hình Yêu cầu tư vấn (`0` yêu cầu mở quá hạn sau `OA-13`) và đối soát hoa hồng (`POL-02` mô phỏng). | Cho thấy vai trò trung gian của sàn OTA: kiểm duyệt thật, điều phối tư vấn, hỗ trợ hoàn tiền/đổi ngày. |
| **08:30 – 10:00** | **Vai trò 4: Quản trị viên Tổng (`admin`)** | `admin/index.php` → `admin/dashboard/index.php` → `admin/dashboard/phan-loai-du-lieu.php` | 1. Mở Dashboard Quản trị Tổng, chuyển nhanh bộ lọc **6 phạm vi tài chính** (`Operational`, `All`, `Commercial Verified = 0đ`, `Sandbox`, `Demo`).<br>2. Chỉ khung trạng thái ML giá VNĐ (`CHUA_DU_DU_LIEU`) đồng bộ từ Flask AI.<br>3. Chỉ nút xuất báo cáo **Excel (XLSX) / PDF / CSV** (đã đối soát `18/18` khớp `100%`) và trang phân loại dữ liệu. | Chứng minh tách bạch tuyệt đối giữa dữ liệu vận hành, dữ liệu Sandbox, dữ liệu Demo và doanh thu thương mại (`0đ`). |
| **10:00 – 11:30** | **Đối chứng Tự động hóa Scheduler & Bảo mật** | Terminal PowerShell (chỉ-đọc) | 1. Xem `3` dòng cuối `storage/logs/rolling_calendar_scheduler.log` (`mode=apply`, `exit_code=0`, `LIVE_APPLY_NOOP`, `horizon=2026-12-05..2027-12-04`).<br>2. Chạy truy vấn chỉ-đọc xem `5` dòng mới nhất của `LICH_SU_CHAY_TAC_VU_GIU_PHONG` (`1,136/1,136 COMPLETED`, `paid_immune=1`).<br>3. *(Nếu Hội đồng hỏi)* Gọi `POST /api/room-availability` với `exclude_booking_id: 1` không token → chứng minh trả **HTTP 403** fail-closed. | Chốt lại bằng bằng chứng vận hành thực tế không cần can thiệp thủ công và phòng thủ bảo mật nhiều lớp. |

### Lệnh đối chứng chỉ-đọc dùng ở phút `10:00 – 11:30`
```powershell
# 1. Xem 3 dòng JSONL cuối của Rolling Calendar Scheduler
Get-Content "D:\Do_An_Tot_Nghiep\BookingOne\storage\logs\rolling_calendar_scheduler.log" -Tail 3

# 2. Kiểm tra nhanh fail-closed HTTP 403 trên Flask AI (không ghi DB)
try {
  Invoke-RestMethod -Method Post -Uri "http://127.0.0.1:5000/api/room-availability" -ContentType "application/json" -Body '{"ma_loai_phong":1,"check_in":"2026-12-20","check_out":"2026-12-22","rooms":1,"exclude_booking_id":1}'
} catch {
  Write-Host "HTTP Status:" $_.Exception.Response.StatusCode.value__
}
```

---

## 3. Quy Trình Dự Phòng Sự Cố Khi Bảo Vệ (Concrete Fallback Procedures)

Nếu xảy ra sự cố kỹ thuật ngoài ý muốn trong phòng bảo vệ, sinh viên xử lý bình tĩnh theo bảng sau (mục tiêu khôi phục trong `< 30 giây`, không để chết sân khấu):

| Tình huống sự cố | Dấu hiệu nhận biết | Bước khắc phục nhanh (< 30 giây) | Phương án Fallback nếu chưa lên ngay |
| :--- | :--- | :--- | :--- |
| **1. Flask AI (`127.0.0.1:5000`) bị dừng / timeout** | Trang `goi-y-khach-san.php` báo không kết nối được dịch vụ AI hoặc `/api/health` lỗi kết nối. | Chạy lệnh khởi động lại Flask trong cửa sổ terminal riêng:<br>`cd D:\Do_An_Tot_Nghiep\BookingOne\BookingOne_AI`<br>`python src\api_goi_y.py` | Chuyển ngay sang giải thích cơ chế **Graceful Degradation** của PHP (tìm kiếm SQL `tim-kiem.php` và đặt phòng `GIA_PHONG` vẫn chạy 100% độc lập không phụ thuộc Flask), kết hợp mở Slide 8–10 & bảng `table_05_worked_example_lp1_lp6.csv`. |
| **2. MariaDB (`:3306`) bị tắt hoặc treo** | PHP báo lỗi kết nối PDO `SQLSTATE[HY000] [2002]`. | Mở XAMPP Control Panel nhấn **Start** MySQL (hoặc chạy `net start mysql` / `start_bookingone.ps1`), đợi `5 giây` rồi F5. | Nếu dịch vụ MySQL máy chủ gặp sự cố cổng, mở ngay bộ **10 ảnh chụp UI thực tế** (`screenshots_manifest_bc167.json`, sạch PII) + Slide 12 và báo cáo kiểm chứng `release_manifest_bc167.json` để trình bày luồng nghiệp vụ, không tự ý chạy lệnh sửa DB trong phòng thi. |
| **3. Mất kết nối Internet phòng bảo vệ (ảnh hưởng MapLibre tiles / Nominatim / VNPAY Sandbox / Google OAuth)** | Bản đồ OpenFreeMap không tải được nền tile hoặc chuyển hướng `sandbox.vnpayment.vn` không mở được. | 1. Kiểm tra ngay Wi-Fi / phát 4G dự phòng từ điện thoại.<br>2. Lưu ý: Apache (`localhost`), MariaDB (`127.0.0.1:3306`) và Flask (`127.0.0.1:5000`) chạy **100% offline trên máy cục bộ**. | 1. **Bản đồ:** Nhập trực tiếp tọa độ tham chiếu hoặc chọn tỉnh/thành trên form — thuật toán Haversine và AI Hybrid chạy 100% cục bộ không cần Internet.<br>2. **Thanh toán:** Chuyển sang phương thức **Thanh toán tại khách sạn** để demo trọn vẹn quy trình tạo đơn + trừ tồn `PHONG_TON`, đồng thời mở sơ đồ `seq_06_vnpay_sandbox_ipn_late_guard.png` giải thích luồng VNPAY IPN. |
| **4. Lỗi cổng Apache `:80` bị chiếm dụng** | `http://localhost/BookingOne/` không phản hồi. | Chạy `netstat -ano | findstr :80` kiểm tra tiến trình chiếm cổng, tắt tiến trình xung đột hoặc khởi động lại Apache trong XAMPP Control Panel. | Dùng ngay **10 ảnh chụp UI thực tế** + terminal gọi trực tiếp Flask `:5000` (`/api/recommendations`, `/api/price-model-status`) và chạy `python -m pytest -v -p no:cacheprovider` (`49/49 PASS`) để chứng minh hệ thống sống. |
| **5. Hết thời gian demo (Hội đồng rút ngắn còn 5 phút)** | Chủ tịch Hội đồng yêu cầu rút gọn phần demo. | Chuyển sang **Lộ trình Demo Rút gọn 4 phút**: (1) `goi-y-khach-san.php` AI Hybrid (1 phút) → (2) `dat-phong.php` + `#96` + VNPAY Sandbox (1 phút) → (3) `admin/dashboard/` 6 phạm vi + `CHUA_DU_DU_LIEU` (1 phút) → (4) Terminal kiểm chứng `OBS-02` (`103` vs `102`) & Scheduler logs (1 phút). | Đảm bảo dù rút gọn vẫn chứng minh đủ 3 trụ cột: Nghiệp vụ an toàn, AI minh bạch và Tự động hóa/Bảo mật. |
