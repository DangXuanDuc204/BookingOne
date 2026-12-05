-- ============================================================================
-- BC163 Migration 03: Cancelled-Order Orphaned Pending Transaction Cleanup
-- Target DB: ql_datphongkhachsan (Official Main Stack ONLY)
-- Author: Agent 05 (finance-scope-pro)
-- Scope: ONLY the 2 non-protected already-cancelled orders (#1 BK001, #444 BK20261128D12FC5)
--        whose THANHTOAN rows (#1 cash 429,030đ, #383 vnpay 117,983đ) were left orphaned
--        in Trang_Thai = 'cho_thanh_toan' after booking cancellation (Trang_Thai_Dat_Phong = 'da_huy')
--        with 0đ paid (0 thanh_cong TX) and 0đ refund.
-- Hard Safety Guarantees:
--   - NEVER touches protected bookings (#2, #3, #4, #427, #429, #465) or TX (#374, #375, #401, #3, #4).
--   - NEVER touches historical R73-DEMO archive rows or hidden KS #5..#50.
--   - NEVER deletes rows or alters amounts, dates, GMV (577,644,000đ), Net Collected (323,578,000đ),
--     Receivables (254,066,000đ), Historical Refunds (19 = 89,660,000đ), HOANTIEN (0), or HOA_HONG_DON.
--   - 100% idempotent (Run 2 updates 0 rows) and byte-for-byte reversible via rollback_bc163_03.
-- ============================================================================

UPDATE THANHTOAN tt
JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
SET tt.Trang_Thai = 'that_bai',
    tt.Noi_Dung   = CASE
        WHEN COALESCE(tt.Noi_Dung, '') LIKE '%[BC163] Dong giao dich cho tren don da huy%'
            THEN tt.Noi_Dung
        ELSE CONCAT(COALESCE(tt.Noi_Dung, ''), ' | [BC163] Dong giao dich cho tren don da huy')
    END
WHERE tt.Ma_Thanh_Toan IN (1, 383)
  AND tt.Trang_Thai = 'cho_thanh_toan'
  AND dp.Trang_Thai_Dat_Phong = 'da_huy'
  AND dp.Ma_Dat_Phong IN (1, 444)
  AND dp.Ma_Dat_Phong NOT IN (2, 3, 4, 427, 429, 465)
  AND dp.Ma_Don_Dat_Phong NOT LIKE 'R73-DEMO-%'
  AND NOT EXISTS (
      SELECT 1
      FROM (SELECT Ma_Dat_Phong FROM THANHTOAN WHERE Trang_Thai = 'thanh_cong') paid_bk
      WHERE paid_bk.Ma_Dat_Phong = tt.Ma_Dat_Phong
  );
