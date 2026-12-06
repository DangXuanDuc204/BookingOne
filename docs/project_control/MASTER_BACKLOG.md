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

## BC172 Closed Engineering Waves (2026-12-06T12:22:26+07:00)
- [x] `BC172-W1`: Extracted 145 atomic Word requirements from all 3 Owner Word docs + pre-BC172 ACL SQL backup (`4.38 MB`, SHA-256) + Security/Perf/AI/Map/Image/4-Role/VNPAY audits.
- [x] `BC172-W2`: Closed 2 P0 + 7 P1 security findings, full AI Room+Service E2E funnel (`goi-y-khach-san.php` -> `chi-tiet-khach-san.php` -> `dat-phong.php` -> 4 roles), fail-closed VNPAY HMAC + advisory lock, `pymysql`, 13 DB composite indexes, `admin/he-thong/index.php`, `health.php`, `DEPLOYMENT_AND_OPERATIONS_RUNBOOK.md`.
- [x] `BC172-W2B`: Real DB `TINNHAN_KHACHSAN` messaging, `HANH_KHACH_LUU` passengers, `LIEN_HE_HOTRO` contact tickets, DB loyalty, `KHACH_O`, HotelAdmin amenities/review-reply/commission-proof, 163/163 catalog images optimized (`-102.89 MB`), `IMAGE_LICENSES.json` HTTP `403`, 2 avatar 404s fixed.
- [x] `BC172-W3/3.5`: 5-AI Independent Acceptance (`qa-customer-172`, `qa-hotel-admin-172`, `qa-operator-172`, `qa-admin-super-172`, `qa-director-172`) across live `#665` + service `#96` + msg `#9/#10` + ticket `LH-20261206-98B8` + clean cancel (`8/8` restored); all 6 QA defects fixed & visually retested.
- [x] `BC172-W4`: `waitress 3.0.2` WSGI + 20s TTL cache (`527ms->8.53ms`, `141.7 req/s`), `run_daily_backup.ps1` + `run_hidden.vbs`, Email OTP (`WR-AUTH-003`), forced temp-password (`WR-AUTH-004`), avatar/DOB/address (`WR-AUTH-009`), Front Desk incidental charges & `LICHSU_LUUTRU` (`WR-HA-019`), `YEU_CAU_GIA_HAN` (`WR-ADM-014`), Checkout loyalty redemption (`WR-BOOK-008/015`), `FULL_PAGE_ROUTE_INVENTORY.json` (`174` PHP + `5` Flask + `17` CLI).

## Remaining Engineering & External/Owner Blockers (Post-BC172 Checkpoint)
- [ ] `ENG-WORD-01`: `WR-BOOK-002` (multi-room-type cart checkout) & `WR-HA-002` (physical room number inventory table/CRUD).
- [ ] `ENG-OPS-01`: Server/hosting tuning (PHP 8.2+/OPcache/Apache gzip/MariaDB buffer pool, non-interactive Scheduled Tasks + register `BookingOne_DailyBackup`, non-destructive restore drill on staging host, partner-onboarding `Bat_Buoc_Doi_Mat_Khau=1` hook).
- [ ] `EXT-BLOCKERS (5 Gates)`: `GATE 16` VND ML data scarcity, `GATE 24/25` VNPAY live S2S QueryDR `99`/HTTPS IPN & Prod VNPAY, `GATE 28` live interactive Google OAuth, `GATE 19/42` licensed commercial hotel photos, signed `HOP_DONG_DOI_TAC`/`CAU_HINH_HOA_HONG`, VN MOIT Decree 52/85/13 legal compliance, domain/SSL, `OA-07` `#3/#4`, and `OWNER_ACCEPTED`.
