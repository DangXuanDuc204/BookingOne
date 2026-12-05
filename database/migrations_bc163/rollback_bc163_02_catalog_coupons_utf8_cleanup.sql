-- ============================================================================
-- BC163 Rollback 02: Exact Reversible Restoration for mig_bc163_02
-- Target DB : ql_datphongkhachsan (Official Main Stack ONLY)
-- Author    : Agent 04 (catalog-service-clean)
-- Purpose   : Restores exact full rows of DICHVU #24/#25 and re-enables
--             MA_GIAM_GIA #6..#11 identically to pre-BC163 baseline.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- PART 1: Restore exact full rows of DICHVU #24 and #25 (idempotent)
-- ----------------------------------------------------------------------------
INSERT INTO DICHVU (
    Ma_Dich_Vu,
    Ten_Dich_Vu,
    Mo_Ta,
    Loai_Dich_Vu,
    Don_Vi_Tinh,
    Ma_Tien_Nghi_Lien_Ket,
    Trang_Thai,
    Ngay_Tao,
    Nguon_Xac_Minh_URL,
    Ngay_Xac_Minh,
    Trang_Thai_Xac_Minh
) VALUES
(
    24,
    'An s?ng mi?n ph? (Test)',
    NULL,
    'an_uong',
    'b?a',
    NULL,
    'inactive',
    '2026-11-18 01:53:46',
    NULL,
    NULL,
    'chua_xac_minh'
),
(
    25,
    '?ua d?n s?n bay (Test)',
    NULL,
    'di_chuyen',
    'lu?t',
    NULL,
    'inactive',
    '2026-11-18 01:53:46',
    NULL,
    NULL,
    'chua_xac_minh'
)
ON DUPLICATE KEY UPDATE
    Ten_Dich_Vu           = VALUES(Ten_Dich_Vu),
    Mo_Ta                 = VALUES(Mo_Ta),
    Loai_Dich_Vu          = VALUES(Loai_Dich_Vu),
    Don_Vi_Tinh           = VALUES(Don_Vi_Tinh),
    Ma_Tien_Nghi_Lien_Ket = VALUES(Ma_Tien_Nghi_Lien_Ket),
    Trang_Thai            = VALUES(Trang_Thai),
    Ngay_Tao              = VALUES(Ngay_Tao),
    Nguon_Xac_Minh_URL    = VALUES(Nguon_Xac_Minh_URL),
    Ngay_Xac_Minh         = VALUES(Ngay_Xac_Minh),
    Trang_Thai_Xac_Minh   = VALUES(Trang_Thai_Xac_Minh);

-- ----------------------------------------------------------------------------
-- PART 2: Re-enable MA_GIAM_GIA #6..#11 back to 'active' (idempotent)
-- ----------------------------------------------------------------------------
UPDATE MA_GIAM_GIA
SET Trang_Thai = 'active'
WHERE Ma_Giam_Gia IN (6, 7, 8, 9, 10, 11)
  AND Trang_Thai = 'inactive';
