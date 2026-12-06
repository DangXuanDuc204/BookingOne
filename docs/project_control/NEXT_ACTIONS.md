# NEXT ACTIONS — BOOKINGONE (Post-BC173 Checkpoint)

Updated: `2026-12-06T16:28:45+07:00` | Verdict: **`ACCEPT_WITH_EXTERNAL_BLOCKERS`** | Owner Sign-Off: **`NOT_OWNER_ACCEPTED`**
Software Progress (22 fixed weights): **`96.52%`** (`+1.37%` vs BC172 `95.15%`) | 42 Gates: **`27 PASS / 9 PARTIAL / 6 BLOCKED_EXTERNAL / 0 FAIL`** | Word (145 atomic): **`131/145 verified/fixed (90.34%): 102 PASS_E2E + 29 FIXED_RETEST, 6 PARTIAL, 0 IMPL_NOT_VERIFIED, 0 NOT_IMPLEMENTED, 4 BLOCKED_EXTERNAL, 4 NEED_OWNER_DECISION, 0 FAIL`**

1. **Remaining Coordinator Housekeeping (Non-Blocking, ~2 min):**
   - `FULL_PAGE_ROUTE_INVENTORY.json` (`184 PHP / 6 Flask / 7 URL rules / 18 CLI / 86 SQL`) is now synced and independently re-verified `PASS` (`GATE 05`). Only secondary summary files `PRODUCT_PROGRESS.json` & `ACCEPTANCE_MATRIX.json` remain to sync to close `GATE 41`.
2. **Owner Decisions Required (`NEED_OWNER_DECISION` & Commercial Governance):**
   - Scope decisions on 4 optional Word items: `WR-SRCH-008` (commercial Maps/Routing API vs OpenFreeMap/Nominatim), `WR-NFR-009` (visual floor/zone room-map & multi-branch chain PMS beyond foundational `PHONG` CRUD), `WR-NFR-010` (MoMo/ZaloPay/intl cards), `WR-NFR-011` (Native App/Chatbot/OTA Channel Manager), plus `OA-04..OA-17` (incl. `OA-07` cash bookings `#3/#4`).
   - Explicit Owner sign-off before enabling live commercial toggles (`CAU_HINH_HANG_THANH_VIEN.Kich_Hoat=0`, `KHUYENMAI.Tu_Dong_Ap_Dung=0`, `VNPAY_ALLOW_PRODUCTION=0`).
3. **Remaining Engineering / Infrastructure Items Before Production Staging (`TECHNICALLY_PRODUCTION_READY`):**
   - **Code (optional polish, 2 minor items):** Optional HotelAdmin approval queue for date-change (`WR-POST-006`, `xu-ly-doi-ngay-dat-phong.php`) and async SMTP retry queue (`WR-BOOK-016`).
   - **Target Staging/Production Server (`GATE 30/34/35/36/37`):** Provision PHP 8.3/8.4 LTS + MariaDB 10.11/11.4 LTS (`innodb_buffer_pool_size` tuned, `bind-address=127.0.0.1`/private VPC), public HTTPS domain + TLS + HSTS + CSP nonces, switch all 3 scheduled tasks to non-interactive `SYSTEM`/`S4U` service account, configure encrypted offsite backup replication, run an off-host staging restore drill, and execute a 50–200 concurrent soak/pentest.
4. **External Commercial Go-Live Blockers (`6 BLOCKED_EXTERNAL` Gates: `GATE 16, 19, 24, 25, 28, 42`):**
   - Real partner-signed contracts (`HOP_DONG_DOI_TAC`), commission rules (`CAU_HINH_HOA_HONG`), commercially licensed partner hotel photos & street coordinates (`GATE 18/19`), VNPAY Production Merchant + public HTTPS IPN/QueryDR (`GATE 24/25`), interactive Google OAuth 2.0 + SPF/DKIM/DMARC SMTP (`GATE 28`), lawful VND commercial history (`GATE 16`), and VN business/MOIT Decree 52/85/13 compliance (`GATE 42`).
5. **Thesis Docs (`docs/thesis_final/`):** Keep `PAUSED` (`0 diff`) until Owner grants formal `OWNER_ACCEPTED`. Section XXXI 100% completion PDF remains `PROHIBITED`.
