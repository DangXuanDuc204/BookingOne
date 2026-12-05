# HANDOFF — BookingOne (Autonomous Project Director — Checkpoint BC169)

## 1. Trạng thái
- **Trạng thái sản phẩm:** **`READY_FOR_OWNER_ACCEPTANCE`** (chưa gán `OWNER_ACCEPTED` cho đến khi Chủ dự án duyệt trực tiếp); **Thương mại Go-Live (tách riêng):** `COMMERCIAL_GOLIVE_BLOCKED` (`10/17` chặn).
- **Tiến độ phần mềm thực tế (22 nhóm cố định, KHÔNG trộn hồ sơ học thuật):** **`87.23%` → `90.78%` (`+3.55%`)** (`docs/project_control/PRODUCT_PROGRESS.json`).
- **Hồ sơ học thuật BC168:** **`DRAFT_BASELINE_PENDING_PRODUCT_FINALIZATION`** (`docs/thesis_final/` giữ nguyên 100%, tạm dừng viết khóa luận/slide/UML/ERD theo Mục XXIV).
- **Git & Môi trường sống:** Nhánh `main`, commit nội bộ sạch nối tiếp `1d58701` (`0` remote, `0` push); Apache `:80` (`200`), MariaDB `10.4.32` (`14` DBs, `60` bảng/`3` view/`74` FK), Flask `:5000` (`200 healthy`, `51/51 pytest`), 2 Scheduled Task `Ready/--apply`.

## 2. Đã xong
- **Giai đoạn 0 — Nghiên cứu toàn bộ lịch sử báo cáo:** Kiểm kê & đọc **`277/277` tệp (`BC1–BC168`, `902` trang PDF, `0` lỗi đọc)**; lập đủ 18 tệp kiểm soát tại `docs/project_control/`: `PROJECT_KNOWLEDGE_BASE.md`, `REPORT_READING_MANIFEST.json`, `MASTER_BACKLOG.md`, `PROJECT_MASTER_STATE.json`, `DO_NOT_REPEAT.md`, `FAILED_APPROACHES.md`, `PRODUCT_PROGRESS.json`, `DECISION_LOG.md`.
- **Triển khai & Nghiệm thu độc lập (`QA_ACCEPTED` `7/7`, `0` REJECTED + Chrome QA Desktop/Mobile PASS):**
  - `T-AI-01`: Sửa hậu lọc `radius_km` trong `BookingOne_AI/src/api_goi_y.py` (`no_candidates` + thông báo trung thực, `51/51 pytest`).
  - `T-SRCH-01`: Sửa `tim-kiem.php` (`sort=gia_tang/gia_giam` xếp KS có giá thật trước, đếm bộ lọc khớp `1+125=126`, phân trang `20`/trang giữ đủ `129` marker bản đồ, alias `?co_the_dat=1`).
  - `T-UI-01` & `T-UI-02`: Bỏ trùng `<title>` (`includes/header.php`), sửa tuổi trẻ em `0–11` (`includes/guest-room-picker.php`), sửa copy bản đồ trực tuyến (`index.php`), đồng bộ sticky nav/scroll-spy/mobile `390px`/giờ `14:00` + khối Dịch vụ đi kèm (`chi-tiet-khach-san.php`), sửa `<label>` (`dang-nhap.php`), bỏ `#rooms#rooms` (`goi-y-khach-san.php`).
  - `T-MAP-01` & `T-UX-03`: Thêm OSM raster fallback + banner lỗi (`includes/destination-map-picker.php`) & khóa chống gửi kép `BookingOneFormGuard` (`assets/js/booking.js`, `dat-phong.php`, `doi-ngay-dat-phong.php`, `yeu-cau-dat-phong.php`).
  - `T-PERF-01` / `T-OPS-01` / `T-BE-01`: Tối ưu `121/124` ảnh `>1.5MB` (`448.37→53.27 MB`, tiết kiệm **`-395.10 MB` / `-88.12%`**, `1,455/1,455` ảnh CSDL toàn vẹn, backup ACL `backups/bc169_before_autonomous_fixes/`), dọn `.codex_tmp_csv_check/` & `8` tệp PHP 0-byte.
- **Báo cáo PDF duy nhất:** `D:\Do_An_Tot_Nghiep\tổng hợp các thống kê báo cáo\169_Autonomous_Swarm_Nghien_Cuu_Toan_Bo_Lich_Su_Tong_Dieu_Phoi_Phat_Trien_Kiem_Dinh_Va_Hoan_Thien_BookingOne.pdf`.

## 3. Bước tiếp theo
- Chủ dự án trực tiếp kiểm tra sản phẩm trên `http://localhost/BookingOne/` (Desktop & Mobile) theo hướng dẫn nghiệm thu trong PDF 169.
- Sau khi Chủ dự án xác nhận `OWNER_ACCEPTED`, mới mở khóa cập nhật phần sản phẩm mới vào hồ sơ khóa luận `docs/thesis_final/` (nếu cần).
- Phiên sau đọc `PROJECT_MASTER_STATE.json` & `REPORT_READING_MANIFEST.json` để tiếp tục trực tiếp mà không đọc lại 277 báo cáo cũ.

## 4. Chờ chủ dự án quyết định
- `DEC-01` (`OA-07`): Xác nhận bằng văn bản trạng thái thu tiền mặt của đơn `#3/#4` (`TX #3/#4`, `5.280.000đ` — vẫn giữ nguyên).
- `DEC-02`: Giữ hay tắt 3 mã giảm giá `DEMO10`, `DEMO15`, `DEMO20` đang `active` trong `MA_GIAM_GIA`.
- `DEC-03` (`COMMERCIAL_GOLIVE_BLOCKED`): `10/17` hạng mục ngoài phạm vi đồ án (VNPAY Production, HTTPS/OAuth/SMTP thật, hợp đồng đối tác, bản quyền ảnh, dữ liệu giao dịch VNĐ thật).

## 5. Bẫy đã gặp
- **Không lặp việc cũ (`DO_NOT_REPEAT.md`):** Không tạo DB test/demo (bị bác ở BC161), không tạo lại trang AI rời `/tu-van.php` (đã gộp vào `tim-kiem.php` từ BC82.10), không huấn luyện lại ML giá VNĐ khi chưa đủ dữ liệu thật, không chạy lại `OA-01/02/03/13`.
- **Daemon bền vững & Hạn mức Model:** MariaDB (`mysqld.exe`) và Flask (`api_goi_y.py`) phải chạy dạng daemon bền vững (tránh Job Object đóng khi shell kết thúc); pool Claude trả `429` third-party quota nên dùng Gemini phân tầng hợp lý.
