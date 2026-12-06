# NEXT ACTIONS — BOOKINGONE (Post-BC172 Checkpoint)

Updated: `2026-12-06T12:22:26+07:00` | Status: **`IN_PROGRESS_WITH_EXTERNAL_BLOCKERS`** | Software (22 weights): **`95.15%`** | 42 Gates: **`25 PASS / 12 PARTIAL / 5 BLOCKED_EXTERNAL / 0 FAIL`** | Word (145 atomic): **`108/145 verified/fixed (74.48%), 2 NOT_IMPLEMENTED, 0 FAIL`**

1. **Owner Decisions Required (`NEED_OWNER_DECISION` & External Blockers):**
   - Decide scope for 4 optional/future Word items: `WR-SRCH-008` (paid Google Maps/Routing API vs commercial MapTiler/Stadia), `WR-NFR-009` (PMS floor map), `WR-NFR-010` (MoMo/ZaloPay/Intl gateways), `WR-NFR-011` (Native App/Chatbot/OTA Channel Manager), plus `OA-07` cash bookings `#3/#4`.
   - For **Commercial Go-Live (`GATE 42`)**: provide cloud/staging HTTPS domain + SSL, VNPAY Production/WebAPI QueryDR enablement, real partner-signed contracts & commercially licensed hotel photography, and VN e-commerce/privacy compliance review.
2. **Remaining Engineering Items (Before Exporting `172_...pdf` per Section XXXI):**
   - Implement remaining 2 Word items (`WR-BOOK-002` multi-room-type cart, `WR-HA-002` physical room inventory) + hook `Bat_Buoc_Doi_Mat_Khau=1` in `partner-onboarding-functions.php`.
   - On target staging/production server: enable PHP OPcache + Apache gzip + `innodb_buffer_pool_size` + PHP 8.2+/MariaDB 10.11+, register `BookingOne_DailyBackup` & non-interactive scheduler tasks, and run an off-host backup restore drill.
3. **Thesis Docs (`docs/thesis_final/`):** Keep `PAUSED (0 diff)` until Owner grants formal `OWNER_ACCEPTED`.
