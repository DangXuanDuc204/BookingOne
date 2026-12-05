-- =============================================================================
-- [BC159] Agent 05 — DATA-APPROVAL PREVIEW SQL SCRIPT
-- STATUS: PREVIEW ONLY — TESTED EXCLUSIVELY ON ql_datphongkhachsan_test159_catalog
-- DO NOT EXECUTE ON PRODUCTION (ql_datphongkhachsan) WITHOUT EXPLICIT APPROVAL!
-- =============================================================================

-- -----------------------------------------------------------------------------
-- SECTION A: SAFE_DETERMINISTIC_AFTER_APPROVAL (100% Lossless Byte-Verified)
-- -----------------------------------------------------------------------------

-- A1. Fix CP850->UTF-8 double-encoded Don_Vi_Tinh ('lã░ß╗út' -> 'lượt') on DICHVU #62..#68
-- Byte proof: HEX 6CC3A3E29691C39FE29597C3BA74 == iconv('UTF-8','CP850') -> 6CC6B0E1BBA374 ('lượt')
-- Referenced by KS #239 (Mường Thanh Quy Nhơn) & KS #262 (Mường Thanh Luxury Sông Lam); 0 bookings.
UPDATE DICHVU
SET    Don_Vi_Tinh = 'lượt'
WHERE  Ma_Dich_Vu IN (62, 63, 64, 65, 66, 67, 68)
  AND  HEX(Don_Vi_Tinh) = '6CC3A3E29691C39FE29597C3BA74';

-- A2. Fix MySQL latin1->utf8mb4 double-encoded DEFAULT on HOP_DONG_DOI_TAC.Chinh_Sach_Huy_Mac_Dinh
-- Byte proof: CONVERT(CAST(CONVERT(raw USING latin1) AS BINARY) USING utf8mb4)
--          == 'Hủy miễn phí trước 72 giờ; sau hạn hoàn theo thỏa thuận đối tác' (matches contract-functions.php:84)
ALTER TABLE HOP_DONG_DOI_TAC
    MODIFY `Chinh_Sach_Huy_Mac_Dinh` varchar(255) NOT NULL
    DEFAULT 'Hủy miễn phí trước 72 giờ; sau hạn hoàn theo thỏa thuận đối tác';

-- -----------------------------------------------------------------------------
-- SECTION B: REQUIRES_BUSINESS_OR_MANUAL_INPUT (DO NOT AUTO-GUESS OR FABRICATE!)
-- -----------------------------------------------------------------------------

-- B1. DICHVU #24 & #25 — LOSSY 0x3F ('?') REPLACEMENT BYTES (0 KS/LP/DP references)
--   #24: Ten_Dich_Vu='An s?ng mi?n ph? (Test)' (HEX 416E20733F6E67206D693F6E2070683F20285465737429), Don_Vi_Tinh='b?a'
--   #25: Ten_Dich_Vu='?ua d?n s?n bay (Test)'  (HEX 3F756120643F6E20733F6E2062617920285465737429), Don_Vi_Tinh='lu?t'
--   DECISION NEEDED: Admin manually enters verified Vietnamese names OR deactivates test rows:
--   /* OPTION 1 (Deactivate unused test rows):
--      UPDATE DICHVU SET Trang_Thai = 'inactive' WHERE Ma_Dich_Vu IN (24, 25);
--   */
--   /* OPTION 2 (Admin manual verified text):
--      UPDATE DICHVU SET Ten_Dich_Vu = '<ADMIN_VERIFIED_NAME>', Don_Vi_Tinh = '<ADMIN_VERIFIED_UNIT>' WHERE Ma_Dich_Vu = 24;
--      UPDATE DICHVU SET Ten_Dich_Vu = '<ADMIN_VERIFIED_NAME>', Don_Vi_Tinh = '<ADMIN_VERIFIED_UNIT>' WHERE Ma_Dich_Vu = 25;
--   */

-- B2. DOITAC #39 (Saigon Central Hotel) — LOSSY 0x3F ('?') IN Can_Cu_Hop_Tac
--   Stored: 'Co s? v?n hÓnh n?i b? BookingOne (m¶i tru?ng ki?m th? c?c b?)'
--   Contextual reference ONLY (sibling rows #79/#80/#81 approved by #614 at identical 2026-11-28 11:48:02):
--   'Cơ sở vận hành nội bộ BookingOne (môi trường kiểm thử cục bộ)'
--   DECISION NEEDED: Admin confirms exact wording OR replaces naturally when a real verified contract is signed:
--   /* UPDATE DOITAC SET Can_Cu_Hop_Tac = '<ADMIN_CONFIRMED_TEXT>' WHERE Ma_Doi_Tac = 39; */

-- B3. GIA_PHONG — 540-ROW 90-DAY EXPLICIT PRICING FOR 6 ACTIVE PUBLIC ROOM TYPES (LP #1..#6)
--   Requires business/partner rate approval (weekday, Fri-Sat weekend, holiday pricing) via Admin UI /admin/gia-phong/.
--   Clone preview verified: upserting 540 rows (6 room types x 90 days) resolves 84/84 inherited slots to explicit (0 alerts).

-- B4. CAU_HINH_HOA_HONG — COMMERCIAL COMMISSION RATES FOR KS #1..#4
--   Requires signed commercial agreement with each partner via Admin UI /admin/hoa-hong/.
--   Clone preview verified: configuring active rates resolves 4/4 unconfigured commission alerts to 0.

-- B5. HOP_DONG_DOI_TAC — COMMERCIAL PARTNER CONTRACTS FOR KS #1..#4
--   Requires real legal onboarding, partner acceptance, and Admin verification via /admin/kiem-duyet-khach-san/hop-dong.php.
--   Note: SHA-256 snapshot hash is an internal document-integrity checksum, NOT standalone legal e-signature validity.

-- B6. ANH_LOAI_PHONG — 6 DUPLICATE-MD5 ACTIVE PUBLIC ROOM TYPE MAIN PHOTOS (LP #1..#6)
--   MD5 4da7c0925b1fd0b8309f708db12cd297: KS#1/LP#1 (Anh#1), KS#1/LP#2 (Anh#3), KS#3/LP#4 (Anh#7)
--   MD5 f19eb7e19d3a5c57f84210532b9e5886: KS#2/LP#3 (Anh#5), KS#4/LP#5 (Anh#9), KS#4/LP#6 (Anh#11)
--   DECISION NEEDED: Partners upload authentic distinct photography per room type (NEVER fabricate photos).
