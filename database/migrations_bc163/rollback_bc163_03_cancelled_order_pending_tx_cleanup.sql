-- ============================================================================
-- BC163 Rollback 03: Exact Byte-for-Byte Restoration for mig_bc163_03
-- Target DB: ql_datphongkhachsan (Official Main Stack ONLY)
-- Author: Agent 05 (finance-scope-pro)
-- Restores THANHTOAN #1 and #383 back to pre-migration Trang_Thai='cho_thanh_toan'
-- and exact original Noi_Dung values captured in BC163 baseline.
-- ============================================================================

UPDATE THANHTOAN
SET Trang_Thai = 'cho_thanh_toan',
    Noi_Dung   = 'Thanh toán tại khách sạn'
WHERE Ma_Thanh_Toan = 1
  AND Ma_Dat_Phong = 1
  AND Trang_Thai = 'that_bai'
  AND Noi_Dung LIKE '%[BC163] Dong giao dich cho tren don da huy%';

UPDATE THANHTOAN
SET Trang_Thai = 'cho_thanh_toan',
    Noi_Dung   = 'Dat coc 25% don BK20261128D12FC5 qua VNPay Sandbox (117.983 VND)'
WHERE Ma_Thanh_Toan = 383
  AND Ma_Dat_Phong = 444
  AND Trang_Thai = 'that_bai'
  AND Noi_Dung LIKE '%[BC163] Dong giao dich cho tren don da huy%';
