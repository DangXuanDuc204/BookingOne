# MASTER BACKLOG — BOOKINGONE AUTONOMOUS PROJECT DIRECTOR (BC170)
- Cập nhật: `2026-12-06T00:40:13+07:00` | Toàn bộ 7 nhiệm vụ BC169 + 6 hạng mục cải thiện BC170 + 3 defect bắt sống bởi đội 5 AI nghiệm thu đều đã `FIXED_AND_RETESTED` (`0` defect mở).

| ID | Ưu tiên | Trạng thái | Mô tả |
|---|---|---|---|
| `BC169 (7 tasks)` | P1–P3 | `ACCEPTED` | `T-AI-01`, `T-SRCH-01`, `T-UI-01`, `T-UI-02`, `T-MAP-01`, `T-UX-03`, `T-PERF-01` (kế thừa, không làm lại) |
| `AI-MAP-01` | **P1** | `FIXED_AND_RETESTED` | Chuyển lát phân trang `tim-kiem.php` sau `boFetchHotelRatingSummaries()` để giữ điểm đánh giá trên thẻ phân trang |
| `AI-MAP-02` | **P2** | `FIXED_AND_RETESTED` | Sửa chồng nút `"Đổi vị trí ghim"` trên `#selectedDestBadge` mobile `390px` |
| `ADM-01` | **P2** | `FIXED_AND_RETESTED` | Bổ sung khóa chống bấm gửi kép toàn cục cho 111 form POST Admin v2 (`assets/js/admin-v2.js`) |
| `CUST-AUDIT-01` | **P2** | `FIXED_AND_RETESTED` | Bổ sung khóa chống bấm gửi kép toàn cục cho 16 trang POST khách hàng còn lại (`includes/footer.php`) |
| `ADM-02` | **P2** | `FIXED_AND_RETESTED` | Thay cắt `LIMIT` cứng bằng phân trang SQL thật `.ha-pagination` trên 6 trang quản trị |
| `CUST-AUDIT-02` | **P3** | `FIXED_AND_RETESTED` | Đồng bộ dấu gạch ngang `– BookingOne` trên 4 trang xác thực |
| `DEF-BC170-01` | **P2** | `FIXED_AND_RETESTED` | Sửa lỗi DOM `form.id` bị `<input name="id">` che bóng trong `admin-v2.js` (bắt sống bởi `QA_OPERATOR`) |
| `DEF-BC170-02` | **P3** | `FIXED_AND_RETESTED` | Sửa lỗi `dat-phong.php` không tự điền `contact_email`/`contact_name` khi đã đăng nhập (bắt sống bởi `QA_CUSTOMER`) |
| `DEF-BC170-03` | **P3** | `FIXED_AND_RETESTED` | Bỏ hằng số cứng `130/102/2190` trong `test_bc165_ai_suite.py` sang kiểm tra nhất quán động → `51/51 pytest PASS` (bắt bởi `QA_DIRECTOR`) |

## BC171 Closed Items (2026-12-06T01:28:47+07:00)
- [x] `BC171-FIX-01` (P1): Wired `queryVnpayTransactionDr()` in `vnpay-return.php` + Criterion 9 `late_reconciliation_required` banner + 3/3 rollback closure tests + Sandbox QueryDR `code=99` root-cause proof.
- [x] `BC171-FIX-02` (P1): Fixed mobile `390x844` `MM/DD/YYYY` date clash (`.bo-date-vi-wrap` `DD/MM/YYYY`), eliminated `200px->57px` map card whitespace, compacted Chat FAB (`44x44`) with TRUE BEFORE/AFTER screenshots.
- [x] `BC171-FIX-03` (P2): Added non-ML `statistical_reference_vnd` to `/api/price-model-status` + replaced weak `>= 130` pytest check with exact live MySQL SQL cross-check (`52/52 PASSED`) + 12 live AI scenarios.
- [x] `BC171-FIX-04` (P2): Diagnosed & optimized 3 BC169-skipped misnamed-extension JPEGs (`anh1.png`, `phong1.png`, `phong3.png`), saving `4,076.3 KB` (`-78.1%`).
- [x] `BC171-FIX-05` (P3): Fixed cancelled booking PMS label on `chi-tiet-don-dat-phong.php` (`Không áp dụng (đơn đã hủy)`).
- [x] `DISC-01..DISC-12`: Closed all 12 BC170 discrepancies including `FULL_FUNCTION_INVENTORY.json` (`56` functions) & `PRODUCT_PROGRESS.json` (`93.19%`).

## Remaining External / Owner-Approval Blockers (Non-Code)
- [ ] `EXT-VNPAY-S2S`: Permanent HTTPS public IPN endpoint or VNPAY Sandbox WebAPI QueryDR `code=99` enablement (external).
- [ ] `EXT-OAUTH-LIVE`: Interactive human Google OAuth sign-in verification (external).
- [ ] `EXT-ML-VND`: Sufficient real VND booking data (`>= 300` verified rows) before training VND ML model.
- [ ] `OWNER-OA07`: Owner confirmation of legacy cash bookings `#3/#4` & cash transactions `#3/#4`.
- [ ] `OWNER-ACCEPTANCE`: Formal Owner sign-off (`OWNER_ACCEPTED`) before unpausing `docs/thesis_final/`.
