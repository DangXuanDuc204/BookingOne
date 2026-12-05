-- ============================================================================
-- BC163 Migration 02: Catalog Corrupted UTF-8 Orphan & Hidden-Hotel Coupons Cleanup
-- Target DB : ql_datphongkhachsan (Official Main Stack ONLY)
-- Author    : Agent 04 (catalog-service-clean) — Deployed by Lead in Phase I
-- Safety    : 100% Idempotent (Run 1 + Run 2 safe), ZERO guessing of lost '?' bytes,
--             ZERO alteration of DOITAC #39, ZERO approval of 5 pending hotels,
--             ZERO alteration of protected bookings/payments/reviews.
-- Rollback  : rollback_bc163_02_catalog_coupons_utf8_cleanup.sql
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- PART 1: Remove 2 permanently unrecoverable lossy '?' inactive orphan test rows
--         from DICHVU (#24 'An s?ng mi?n ph? (Test)', #25 '?ua d?n s?n bay (Test)')
-- Pre-verified 0 FK references across:
--   KHACHSAN_DICHVU (0), LOAI_PHONG_DICHVU (0),
--   DATPHONG_DICHVU (0), YEU_CAU_DAT_PHONG_DICHVU (0).
-- Full exact row snapshots are archived in catalog_cleanup_bc163.json and
-- restored byte-for-byte in rollback_bc163_02_catalog_coupons_utf8_cleanup.sql.
-- ----------------------------------------------------------------------------
DELETE FROM DICHVU
WHERE Ma_Dich_Vu IN (24, 25)
  AND Trang_Thai = 'inactive'
  AND Trang_Thai_Xac_Minh = 'chua_xac_minh'
  AND (Ten_Dich_Vu LIKE '%?%' OR Don_Vi_Tinh LIKE '%?%')
  AND NOT EXISTS (SELECT 1 FROM KHACHSAN_DICHVU ksdv WHERE ksdv.Ma_Dich_Vu = DICHVU.Ma_Dich_Vu)
  AND NOT EXISTS (SELECT 1 FROM LOAI_PHONG_DICHVU lpdv WHERE lpdv.Ma_Dich_Vu = DICHVU.Ma_Dich_Vu)
  AND NOT EXISTS (SELECT 1 FROM DATPHONG_DICHVU dpdv WHERE dpdv.Ma_Dich_Vu = DICHVU.Ma_Dich_Vu)
  AND NOT EXISTS (SELECT 1 FROM YEU_CAU_DAT_PHONG_DICHVU ycdv WHERE ycdv.Ma_Dich_Vu = DICHVU.Ma_Dich_Vu);

-- ----------------------------------------------------------------------------
-- PART 2: Disable 6 active coupons (#6..#11) strictly scoped to hidden demo hotels
--         (KS #16, #21, #27, #29, #33, #35 — all An_Danh_Muc_Chinh = 1, 0 DATPHONG usage)
--   #6  DANANG200K  -> KS #16 ([Demo] Mỹ Khê Oceanfront Resort)
--   #7  DALAT150K   -> KS #21 ([Demo] Hồ Xuân Hương Grand Hotel)
--   #8  PHUQUOC500K -> KS #27 ([Demo] Dương Đông Pearl Resort)
--   #9  HUE100K     -> KS #29 ([Demo] Sông Hương Imperial Hotel)
--   #10 SAPA120K    -> KS #33 ([Demo] Fansipan Cloud View Resort)
--   #11 HALONG300K  -> KS #35 ([Demo] Bãi Cháy Bayview Hotel)
-- Preserves all 18 rows (soft disable Trang_Thai = 'inactive', reversible)
-- and leaves all 12 global active coupons (#1..#5, #12..#18) untouched.
-- ----------------------------------------------------------------------------
UPDATE MA_GIAM_GIA mg
JOIN KHACHSAN ks ON ks.Ma_Khach_San = mg.Ma_Khach_San
SET mg.Trang_Thai = 'inactive'
WHERE mg.Ma_Giam_Gia IN (6, 7, 8, 9, 10, 11)
  AND mg.Trang_Thai = 'active'
  AND COALESCE(ks.An_Danh_Muc_Chinh, 0) = 1
  AND COALESCE(mg.So_Lan_Da_Dung, 0) = 0
  AND NOT EXISTS (
      SELECT 1 FROM DATPHONG dp WHERE dp.Ma_Giam_Gia = mg.Ma_Giam_Gia
  );
