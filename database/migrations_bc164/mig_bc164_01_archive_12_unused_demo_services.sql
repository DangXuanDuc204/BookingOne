-- ============================================================================
-- BC164 Phase I Migration 01: Archive & Remove 12 Zero-FK Unused (Demo) DICHVU Rows
-- File      : mig_bc164_01_archive_12_unused_demo_services.sql
-- Target DB : ql_datphongkhachsan (Official Main Stack ONLY)
-- Author    : Agent 01 (data-source-guardian) — Deployed by Lead in Phase I
--
-- Scope & Safety Guarantees:
--   1. Removes ONLY the 12 strictly verified zero-FK unused `(Demo)` service
--      catalog rows from DICHVU (#48, #50, #51, #53..#61), reducing DICHVU
--      from 58 -> 46 rows cleanly.
--   2. Preserves ALL 9 FK-bound `(Demo)` services (#41..#47, #49, #52) linked
--      to quarantined hidden hotels (#5..#50), ALL verified/internal services
--      (including #93..#98), ALL 46 hidden hotels, ALL 116 historical orders,
--      and ALL protected bookings (#2, #3, #4, #427, #429, #465) / TX (#374, #375).
--   3. Pre-verified 0 FK references across ALL 4 FK tables referencing DICHVU:
--        - KHACHSAN_DICHVU          (0 rows)
--        - LOAI_PHONG_DICHVU        (0 rows)
--        - DATPHONG_DICHVU          (0 rows)
--        - YEU_CAU_DAT_PHONG_DICHVU (0 rows)
--      and 0 live code references in booking_khach_san/ and BookingOne_AI/.
--   4. Full exact 12-row snapshots are archived in data_provenance_bc164.json
--      and restored bit-for-bit by rollback_bc164_01_archive_12_unused_demo_services.sql.
--   5. 100% idempotent (Run 1 deletes 12 rows; Run 2 affects 0 rows) and
--      100% reversible (Rollback restores all 12 rows bit-for-bit).
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

DELETE FROM DICHVU
WHERE Ma_Dich_Vu IN (48, 50, 51, 53, 54, 55, 56, 57, 58, 59, 60, 61)
  AND Ten_Dich_Vu LIKE '%(Demo)%'
  AND Trang_Thai_Xac_Minh = 'chua_xac_minh'
  AND NOT EXISTS (SELECT 1 FROM KHACHSAN_DICHVU ksdv WHERE ksdv.Ma_Dich_Vu = DICHVU.Ma_Dich_Vu)
  AND NOT EXISTS (SELECT 1 FROM LOAI_PHONG_DICHVU lpdv WHERE lpdv.Ma_Dich_Vu = DICHVU.Ma_Dich_Vu)
  AND NOT EXISTS (SELECT 1 FROM DATPHONG_DICHVU dpdv WHERE dpdv.Ma_Dich_Vu = DICHVU.Ma_Dich_Vu)
  AND NOT EXISTS (SELECT 1 FROM YEU_CAU_DAT_PHONG_DICHVU ycdv WHERE ycdv.Ma_Dich_Vu = DICHVU.Ma_Dich_Vu);
