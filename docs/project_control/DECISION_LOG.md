# DECISION LOG — CÁC VẤN ĐỀ CẦN CHỦ DỰ ÁN QUYẾT ĐỊNH (CẬP NHẬT BC170)
- Cập nhật: `2026-12-06T00:40:13+07:00` | Không hỏi lại các quyết định đã phê duyệt (`OA-01`, `OA-02`, `OA-03`, `OA-13`).

## DEC-01 — OA-07: Đơn tiền mặt `#3` & `#4` (`TX #3/#4`, tổng `5.280.000đ`)
- **Trạng thái:** `NEED_OWNER_CONFIRMATION` (giữ nguyên 100%, không chạm trong BC170).
- **Khuyến nghị:** Chủ dự án xác nhận bằng văn bản trạng thái thu tiền mặt ngoài hệ thống nếu muốn đóng sổ.

## DEC-02 — 3 mã giảm giá `DEMO10`, `DEMO15`, `DEMO20` đang `active` trong `MA_GIAM_GIA`
- **Trạng thái:** `NEED_OWNER_DECISION` (giữ nguyên cho kịch bản thử nghiệm).

## DEC-03 — Đăng ký lại Public HTTPS IPN URL với VNPAY Sandbox (`G10 BLOCKED_EXTERNAL`)
- **Trạng thái:** `BLOCKED_EXTERNAL` (cổng VNPAY Sandbox & Return URL đã `PASS_SANDBOX_GATEWAY` với đơn `#655`/`#512`, nhưng Quick Tunnel cũ `trycloudflare.com` đã offline -> VNPAY server-to-server IPN không thể gọi vào `localhost`).
- **Khuyến nghị:** Khi cần kiểm thử IPN live từ máy chủ VNPAY, Chủ dự án cấu hình Named Tunnel HTTPS cố định và đăng ký IPN URL tương ứng trên VNPAY Merchant Portal (không mở toàn bộ Apache/MariaDB/Admin ra Internet).

## DEC-04 — 10/17 Hạng mục chặn Thương mại hóa Go-Live (`G25 COMMERCIAL_GOLIVE_BLOCKED`)
- **Trạng thái:** `BLOCKED_EXTERNAL` (tách riêng hoàn toàn: `verified_commercial_paid_rows=0`, VNPAY Production tắt, cần hợp đồng đối tác thật, credential sản xuất, dữ liệu giao dịch VNĐ thật cho ML dự báo giá).

## DEC-05 — Trạng thái Hồ sơ Học thuật BC168 (`docs/thesis_final/`)
- **Trạng thái:** `DRAFT_BASELINE_PENDING_PRODUCT_FINALIZATION` (tạm dừng 100% theo Mục XIX cho đến khi Chủ dự án trực tiếp nghiệm thu và xác nhận `OWNER_ACCEPTED`).

## BC171 Decisions (2026-12-06T01:28:47+07:00)
- **DEC-BC171-01 (VNPAY QueryDR & Classification Honesty):** Wired official VNPAY 2.1.0 `queryVnpayTransactionDr()` into `vnpay-return.php` with Criterion 9 `late_reconciliation_required` handling (never marking paid from Return URL alone, never reviving `#655`). Proved via 5 read-only probes that VNPAY Sandbox `merchant_webapi/api/transaction` returns HTTP 200 `vnp_ResponseCode=99` server-side before HMAC/lookup even on historical-paid TX `#375` and dummy 8-char TMN -> classified live external S2S honestly as `BLOCKED_EXTERNAL` while internal rollback closure is `PASS_MOCK_CALLBACK_ROLLBACK`.
- **DEC-BC171-02 (Honest Statistical VND Reference Price):** Kept VND ML model strictly `CHUA_DU_DU_LIEU` (`model_ready=false`) and immutable BC164 SHA-256 report; added live read-only `statistical_reference_vnd` (`is_ml_prediction=false`, min/median/max from `GIA_PHONG`) + upgraded `DEF-BC170-03` pytest to exact live MySQL SQL cross-check (`52/52 PASSED`).
- **DEC-BC171-03 (Misnamed `.png` JPEG Optimization):** Diagnosed BC169's 3 skipped PNGs (`anh1.png`, `phong1.png`, `phong3.png`) as JPEG payloads carrying `.png` extensions; optimized in-place as JPEG (`max 1600px, q=84`) after ACL backup, saving `4,076.3 KB` (`-78.1%`) with zero DB path breakage.
- **DEC-BC171-04 (Inventory & Progress Honesty):** Separated 2 misplaced BC170 audit records (`CUST-AUDIT-01/02`) out of `FULL_FUNCTION_INVENTORY.json` (true inventory = `56` functions: `54` `PASS_E2E_VERIFIED`, `2` `PASS_PARTIAL_EXTERNAL_BLOCKED`) and fixed stale `delta_software_pct` in `PRODUCT_PROGRESS.json` (`92.12% -> 93.19%`).

## BC172 Decisions (2026-12-06T12:22:26+07:00)
- **DEC-BC172-01 (100% Owner Word Spec Extraction):** Confirmed `4_DangXuanDuc.docx/.pdf`, `01_Chuc_Nang_He_Thong.docx`, and `Nhom9_Xây dựng hệ thống booking và quản lý chuỗi khách sạn (1) - Copy.docx` (owner is Member #3 of Nhóm 9) as `OWNER_ORIGINAL`, extracting 145 atomic testable requirements into `WORD_REQUIREMENTS_MASTER.json` & `WORD_REQUIREMENTS_TRACEABILITY_MATRIX.json`.
- **DEC-BC172-02 (Commercial Hardening & Production WSGI):** Closed all Wave 1 P0/P1 findings (`SEC-P0-01` IDOR 403, `SEC-P0-02` env host toggle, fail-closed VNPAY HMAC, Stored XSS `cam-nang.php`, `assets/images/.htaccess`, GD re-encode, HTTP 429 rate-limiting, `pymysql` eliminating CLI password leak, `waitress 3.0.2` + 20s TTL cache achieving `8.53ms` / `141.7 req/s` AI & `76.39ms` / `70.4 req/s` homepage, 13 composite indexes, 102.89 MB image savings, and real DB messaging/loyalty/passengers/tickets/incidental charges/extension workflow).
- **DEC-BC172-03 (Strict Section XXXI PDF Discipline):** Following independent `qa-director-w4` ruling (`FINAL_PDF_EXPORT_ELIGIBILITY = PROHIBITED`: 25 PASS / 12 PARTIAL / 5 BLOCKED_EXTERNAL / 0 FAIL across 42 gates; `TECHNICALLY_PRODUCTION_READY = NOT_YET_MET`), intentionally withheld exporting `172_...pdf` until external blockers & remaining commercial/Word items are resolved or owner decides scope.
