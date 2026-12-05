# HANDOFF — BookingOne (BC170 Autonomous Director & 5-AI Role-Play Acceptance)

## 1. Trạng thái
- **Trạng thái sản phẩm:** **`READY_FOR_OWNER_ACCEPTANCE`** *(chưa tự gán `OWNER_ACCEPTED`)* | **QA Director (30 cổng):** **`QA_ACCEPTED_WITH_EXTERNAL_BLOCKERS`** (`27 PASS`, `1 PASS_WITH_DOCUMENTED_LIMITATION [G20]`, `2 BLOCKED_EXTERNAL [G10 IPN, G25 Thương mại]`, **`0 FAIL`**).
- **Tiến độ phần mềm thực tế (22 nhóm cố định, 0 hồ sơ học thuật):** **`87.23%` (đầu BC169) → `90.78%` (BC169) → `92.12%` (BC170, `+1.34%`)** (`docs/project_control/PRODUCT_PROGRESS.json`).
- **Hồ sơ học thuật BC168:** **`DRAFT_BASELINE_PENDING_PRODUCT_FINALIZATION`** (`docs/thesis_final/` giữ nguyên `0` thay đổi).
- **Môi trường & Git:** Nhánh `main`, commit nội bộ sạch nối tiếp `cf2b0da` (`0` remote, `0` push); Apache `:80` (`200`), MariaDB `10.4.32` (`14` DBs, `60/3/74`), Flask `:5000` (`200 healthy`, `51/51 pytest`), 2 Scheduled Task `Ready/--apply`.

## 2. Đã xong
- **Kế thừa lịch sử tăng dần (`278/278` báo cáo `BC1–BC169`):** Cập nhật `REPORT_READING_MANIFEST.json`, `FULL_FUNCTION_INVENTORY.json` (`58` chức năng), `FULL_PAGE_ROUTE_INVENTORY.json` (`169` PHP + `5` Flask), `UI_SCREEN_COVERAGE_MATRIX.json`, `END_TO_END_COVERAGE_MATRIX.json`, `BUSINESS_REQUIREMENT_TRACEABILITY.json`.
- **Sửa mã nguồn thực tế & Tích hợp (`16` tệp mã, backup ACL tại `backups/bc170_before_full_product_completion/`):**
  - `AI-MAP-01/02`: Sửa mất `_rating_summary` trên thẻ phân trang `tim-kiem.php` & chồng nút mobile `390px` tại `destination-map-picker.php`.
  - `ADM-01` & `CUST-AUDIT-01/02`: Khóa chống bấm gửi kép toàn cục cho `111` form Admin (`assets/js/admin-v2.js`) & `16` trang Customer (`includes/footer.php`), chuẩn hóa dấu `– BookingOne` trên 4 trang Auth.
  - `ADM-02`: Phân trang SQL thật `.ha-pagination` thay `LIMIT` cứng trên 6 trang quản trị (`hoa-hong`, `khach-san/bao-cao`, `thanh-toan`, `danh-muc`, `yeu-cau-dat-phong`, `kiem-duyet-khach-san/hop-dong`).
  - **3 Defect bắt sống trong nghiệm thu 5 AI (`FIXED_AND_RETESTED`):** `DEF-BC170-01` (`admin-v2.js` `form.getAttribute('id')` tránh `<input name="id">` shadow), `DEF-BC170-02` (`dat-phong.php` prefill `contact_email`/`contact_name`), `DEF-BC170-03` (`test_bc165_ai_suite.py` động hóa kiểm tra live → `51/51 pytest`).
- **Nghiệm thu đóng vai 5 AI thực tế (`TEST_RUN_ID=BC170_E2E_20261205`, `45/45` PNG thật tại `evidence/bc170/`):** `QA_CUSTOMER` đặt đơn thật **`#655` (`BK20261206E2B170`)** thanh toán qua **cổng VNPAY Sandbox chính thức (`PASS_SANDBOX_GATEWAY`, `TX #512`)**, đơn **`#656` (`BK202612062B1C4E`)** đổi ngày + hủy trả tồn, tư vấn **`#65` (`YCLU9KTL68`)** → `QA_HOTEL_ADMIN` + `QA_OPERATOR` + `QA_ADMIN_SUPER` đối soát chéo cùng mã đơn + IDOR/RBAC `403` → `QA_DIRECTOR` xác minh 30 cổng & SQL `0` sai lệch.
- **Báo cáo PDF duy nhất:** `D:\Do_An_Tot_Nghiep\tổng hợp các thống kê báo cáo\170_Autonomous_Swarm_Hoan_Thien_San_Pham_Nghiem_Thu_Thuc_Te_4_Vai_Tro_Va_VNPAY_Sandbox_BookingOne.pdf`.

## 3. Bước tiếp theo
- Chủ dự án trực tiếp duyệt website `http://localhost/BookingOne/`, xem `evidence/bc170/` (`45` PNG thật) và PDF 170 để xác nhận `OWNER_ACCEPTED`.
- Phiên sau đọc `docs/project_control/PROJECT_MASTER_STATE.json` để khôi phục trực tiếp (không đọc lại lịch sử cũ, không làm lại 9 hạng mục đã `FIXED_AND_RETESTED`).

## 4. Chờ chủ dự án quyết định
- `DEC-01` (`OA-07`): Xác nhận bằng văn bản trạng thái thu tiền mặt `#3/#4` (`5.280.000đ` — giữ nguyên).
- `DEC-02`: Giữ hay tắt 3 mã `DEMO10/15/20` đang `active`.
- `DEC-03` (`G10 BLOCKED_EXTERNAL`): Đăng ký lại Named Tunnel HTTPS IPN URL với VNPAY Merchant Portal nếu cần test live IPN webhook vào localhost.
- `DEC-04/05`: `10/17` chặn Go-Live thương mại (`G25`) & thời điểm mở lại hoàn thiện `docs/thesis_final/`.

## 5. Bẫy đã gặp
- **DOM `form.id` shadow (`DEF-BC170-01`):** `<input name="id">` trong form che bóng `form.id` thành Element gây `TypeError` — luôn dùng `form.getAttribute('id')`.
- **Copy-on-write PHP (`AI-MAP-01`) & Test cứng (`DEF-BC170-03`):** Luôn cắt phân trang sau khi gắn metadata vào mảng; không hardcode số dòng DB sống trong `pytest`.
