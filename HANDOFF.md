# BOOKINGONE — PROJECT HANDOFF (BC171)

## 1. Current State & Locked Runtime
- **Branch / Checkpoint:** `main` (BC171 local commit pending SHA stamp; `0` remotes, `0` push).
- **Sole Database:** MariaDB `10.4.32` `:3306` `ql_datphongkhachsan` (`14` DBs, `0` test/demo, `60` tables, `3` views, `74` FKs, `+07:00`).
- **Live Services:** Apache `:80` (`http://localhost/BookingOne/`, `bookingone_app`), Flask AI `:5000` (`bookingone_ai_ro`, `52/52 pytest PASSED`), 2 Windows Scheduled Tasks (`1,181/1,181 completed`, `0 failed`).
- **Live Data:** `DATPHONG=132` (`102` non-cancelled), `THANHTOAN=131`, `EMAIL_LOG=20/20 sent`, `#655=da_huy` (auto-expired `00:43:02`, `PHONG_TON #770=0/8`).
- **Thesis Docs (`docs/thesis_final/`):** `PAUSED` (`DRAFT_BASELINE_PENDING_PRODUCT_FINALIZATION`, `0` diff).

## 2. Progress & Independent QA Verdict
- **Software Progress (22 fixed weights):** `87.23% -> 90.78% (BC169) -> 92.12% (BC170) -> 93.19% (BC171)` (`+1.07%` vs BC170).
- **Independent `QA_DIRECTOR` (`qa-director-171`):** **`QA_ACCEPTED_WITH_EXTERNAL_BLOCKERS`** | **`NOT_OWNER_ACCEPTED`**.
- **30 Original Gates (`G01..G30`):** `27 PASS`, `1 PASS_WITH_DOCUMENTED_LIMITATION` (`G20` VND ML `CHUA_DU_DU_LIEU`), `2 BLOCKED_EXTERNAL` (`G10` Live VNPAY IPN/QueryDR S2S; `G25` Commercial Go-Live), `0 FAIL`.
- **Function Inventory (`FULL_FUNCTION_INVENTORY.json`):** `56` real functions (`54` `PASS_E2E_VERIFIED`, `2` `PASS_PARTIAL_EXTERNAL_BLOCKED`), `2` BC170 audit items cleanly separated.

## 3. BC171 Verified Fixes (13 Product Files)
- **VNPAY (`vnpay-functions.php`, `vnpay-return.php`, `dat-phong-thanh-cong.php`):** Auto-calls VNPAY 2.1.0 `queryVnpayTransactionDr()`, propagates Criterion 9 `late_reconciliation_required`, 3/3 rollback closure tests PASS (`0` DB pollution), proved Sandbox QueryDR returns `vnp_ResponseCode=99` server-side (`BLOCKED_EXTERNAL`).
- **Mobile `390x844` & UX (`tim-kiem.php`, `index.php`, `destination-map-picker.php`, `footer.php`, `chi-tiet-don-dat-phong.php`):** Consistent Vietnamese `DD/MM/YYYY` dates, map card whitespace cut `200px->57px`, `44x44` Chat FAB, `#655` PMS label `Không áp dụng (đơn đã hủy)`.
- **AI & Tests (`api_goi_y.py`, `test_bc165_ai_suite.py`):** Added honest `statistical_reference_vnd` (`is_ml_prediction=false`, `429,030/1,425,000/3,200,000 VNĐ`), exact live SQL pytest (`52/52`), 12/12 live scenarios PASS.
- **Images (`anh1.png`, `phong1.png`, `phong3.png`):** Optimized 3 BC169-skipped misnamed-extension JPEGs saving `4,076.3 KB` (`-78.1%`).

## 4. Open External & Owner Blockers (Non-Code)
- `G10`: Live public VNPAY IPN webhook & Sandbox QueryDR S2S (`vnp_ResponseCode=99` external).
- `G20`: VND ML dataset (`CHUA_DU_DU_LIEU`); `G25`: Commercial revenue `0 VNĐ` (outside thesis scope).
- `CUST-11`: Live interactive Google OAuth consent (redirect & CSRF/cancel guards PASS); `OA-07`: Owner decision on cash `#3/#4`.

## 5. Next Step for Owner / Next Session
- Read sole BC171 PDF in `D:\Do_An_Tot_Nghiep	ổng hợp các thống kê báo cáoy_Autonomous_Swarm_Khep_Kin_VNPAY_Hoan_Thien_AI_Giao_Dien_Va_Nghiem_Thu_Toan_Dien_BookingOne.pdf`.
- Decide `OWNER_ACCEPTED` (and `OA-07` `#3/#4`) before unpausing `docs/thesis_final/`.
