# DO NOT REPEAT — DANH SÁCH CHỐNG LÀM LẠI (BC1–BC168)
- Cập nhật: `2026-12-05T22:38:51+07:00` | Dựa trên kiểm kê & đọc đủ `277/277` báo cáo (`BC1..BC168`, `902` trang PDF).

## Quy tắc tuyệt đối
1. KHÔNG tạo database test/demo/clone/staging (bị Chủ dự án bác bỏ dứt khoát từ BC161).
2. KHÔNG tạo website phụ hoặc redesign tùy tiện 4 cổng giao diện đã ổn định (BC135–BC146).
3. KHÔNG huấn luyện lại mô hình AI Kaggle EUR hay nhân bản dữ liệu lịch giá VNĐ (`2,202` dòng phẳng = chỉ `6` mức giá gốc).
4. KHÔNG chạy lại `OA-01`, `OA-02`, `OA-03`, `OA-13` (đã triển khai sống BC167) và KHÔNG tự động chạm vào `OA-07` (`#3/#4` & `TX #3/#4` tiền mặt `5.280.000đ`).
5. KHÔNG ghi thêm Word/PPTX/UML/ERD/Slide trong đợt này (`docs/thesis_final/` tạm dừng ở `DRAFT_BASELINE_PENDING_PRODUCT_FINALIZATION`).
6. KHÔNG dùng `git reset --hard`, không push remote, không mở lại cơ chế đã nghiệm thu nếu không có bằng chứng hồi quy thực tế.

## Danh mục chi tiết trích từ 5 giai đoạn lịch sử
1. [era1_bc001_055] item: Do NOT re-implement PHONG_TON per-night inventory locking or re-enable auto-insert inventory (fixed & verified in BC7, BC20).
2. [era1_bc001_055] item: Do NOT re-implement relational amenity filtering or room capacity enforcement (fixed & verified in BC8, BC9).
3. [era1_bc001_055] item: Do NOT re-implement Haversine, Content-Based, Hybrid, or Service Recommender modules or Flask REST API (completed & verified in BC12, BC15-BC19, BC23-BC27).
4. [era1_bc001_055] item: Do NOT re-standardize payment status ENUMs or multi-night price sync across Search/AI/Checkout (fixed & verified in BC29, BC32-BC35).
5. [era1_bc001_055] item: Do NOT re-fix mobile .hcard responsive layout or #quickChatWidget overlay (fixed & verified on Chromium in BC36-BC37).
6. [era1_bc001_055] item: Do NOT re-build the 4-role RBAC modules (operator, hotel/room mgmt, partner bookings, moderation, HOANTIEN refunds, cancel/date-change, commission, users, dashboard, catalogs) or date-change/partial-refund debt formulas (completed & regression-tested in BC42-BC55).
7. [era2a_bc056_082] item: Do NOT re-migrate `QLDatPhongKhachSan_PHP` configs or re-setup Gmail SMTP — live Gmail SMTP is already configured and verified (`56.9_Hoan_Tat_Gmail_SMTP.md`).
8. [era2a_bc056_082] item: Do NOT re-implement checkout coupon validation, 100% coupon handling, anti-double-refund, or `DATPHONG -> HOANTIEN` lock ordering (BC56–BC60, verified).
9. [era2a_bc056_082] item: Do NOT re-bundle Chart.js, Font Awesome, or Google Fonts for offline mode (BC63–BC64, verified).
10. [era2a_bc056_082] item: Do NOT switch MySQL PDO back to `root` — `bookingone_app` least-privilege account & phpMyAdmin `Server[2]` are already configured (BC66.1–BC66.2).
11. [era2a_bc056_082] item: Do NOT re-implement Google OAuth 2.0 Live setup on localhost (BC65.1, verified).
12. [era2a_bc056_082] item: Do NOT re-audit or re-fix the 6 empty Admin stubs or `/admin/thanh-toan/index.php` (BC62, BC72.1).
13. [era2a_bc056_082] item: Do NOT re-enable Demo hotels in the public catalog or re-run bulk room-amenity inference (BC79, BC81.7).
14. [era2a_bc056_082] item: Do NOT re-implement Hybrid AI integration into listing/search/room-selection or remove Top-50 cap — already completed and verified in BC82.11–BC82.19.1.
15. [era2b_bc083_110] item: Traveloka-style UI redesign (Home, Listing, Detail, Checkout, Account, 18/18 Admin Shell) — completed & verified in BC86.1–86.5.
16. [era2b_bc083_110] item: MapLibre + OpenFreeMap + DOM Clustering + Near Me + Vietnam GeoJSON MultiPolygon validation — completed & verified in BC87–87.2.1.
17. [era2b_bc083_110] item: Smart Guest/Room/Child-Age search (room_mode=auto, Tiers A/B/C/D) — completed & verified in BC88.1–88.1.1.
18. [era2b_bc083_110] item: Booking Request workflow + FOR UPDATE concurrency + Customer/Notification sync — completed & verified in BC88.2–88.3.
19. [era2b_bc083_110] item: 5-mode Deposit/Payment & Cancel/Refund policy with immutable snapshots — completed & verified in BC92–92.1.
20. [era2b_bc083_110] item: 557/557 active room bedroom interior images & 536 hotel image audit — completed & verified in BC94.7 & BC104.
21. [era2b_bc083_110] item: Mobile (320–768px) & Desktop (1024–1440px) #rooms table overflow fixes — completed & verified in BC105–106.
22. [era2b_bc083_110] item: VNPay Refund race-condition GET_LOCK, immutable Vnp_Create_Date, pre-commit Vnp_Request_Id, and signed refund JSON verification — completed & verified in BC96–97.
23. [era2b_bc083_110] item: Flask AI integration on tim-kiem.php + /api/service-recommendations + city/radius filter sync — completed & verified in BC102–103.
24. [era2b_bc083_110] item: Google OAuth 2.0 security hardening, 7-type SMTP email wiring, and 4-role RBAC (53/53) + Chrome E2E — completed & verified in BC107–110.
25. [era3_bc111_149] item: Do NOT re-implement or redesign the frozen Traveloka-style UI/UX across Header (BC136), Homepage (BC137), Listing/Search (BC138), Hotel Detail/Room Cards (BC139), Booking Confirmation (BC140), Customer Account (BC141), Hotel Admin (BC142), Operator (BC143), Super Admin (BC144), or Cancelled Order Payment Status (BC146).
26. [era3_bc111_149] item: Do NOT re-audit or restore the 188 deleted gallery_1..4.jpg paths from BC78.1 manifest — BC131 proved they were intentional deletions and 536/536 hotel + 919/919 room DB images are intact.
27. [era3_bc111_149] item: Do NOT re-fix MapLibre ?city= sync, blank background, OSM fallback, or Geolocation Deny/Allow (completed & CDP-verified in BC111-BC113).
28. [era3_bc111_149] item: Do NOT re-fix UTF-8 BOM in includes/auth.php or binary PDF/Excel Dashboard exports (completed in BC116).
29. [era3_bc111_149] item: Do NOT re-implement unpaid booking confirmation guard (BC119), Late Payment -> HOANTIEN pipeline (BC120-122), Ngay_Ap_Dung <= :today price readiness (BC127-128), No-Show +2h server-time guard (BC128), Image Moderation backend 409 lock (BC133), Hotel Admin pending-booking bell (BC148), or VNPAY Return email trigger & AI TC00 fix (BC149).
30. [era4_bc150_168_misc] item: DO NOT create any test/demo clone databases (ql_datphongkhachsan_test*, demo160, etc.) or secondary websites — strictly banned since BC161.
31. [era4_bc150_168_misc] item: DO NOT retrain Kaggle EUR ML models or fabricate VND ML price prediction models — 7/7 ML artifacts & BC164 audit snapshot SHA-256 are locked; VND ML stays CHUA_DU_DU_LIEU.
32. [era4_bc150_168_misc] item: DO NOT touch protected orders #2, #427, #429, or OA-07 (#3/#4 cash 5,280,000 VND) without explicit written Owner confirmation.
33. [era4_bc150_168_misc] item: DO NOT redo BC166 security hardening (14/14 bcrypt, plaintext fallback removal, bookingone_app/bookingone_ai_ro least privilege, Flask exclude_booking_id HTTP 403, NTFS ACLs) unless a live regression is proven.
34. [era4_bc150_168_misc] item: DO NOT redo BC167 live activations (OA-01, OA-02, OA-03, OA-13) or BC168 OBS-02 fix (49/49 pytest) or regenerate the 173-file docs/thesis_final/ package unless a concrete defect is found.
35. [era4_bc150_168_misc] item: DO NOT push to any Git remote (0 remotes policy) or expose raw PII/secrets in any report or artifact.
