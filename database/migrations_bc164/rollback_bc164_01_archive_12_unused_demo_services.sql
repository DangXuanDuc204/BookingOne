-- ============================================================================
-- BC164 Phase I Rollback 01: Exact Full-Row Restoration for mig_bc164_01
-- File      : rollback_bc164_01_archive_12_unused_demo_services.sql
-- Target DB : ql_datphongkhachsan (Official Main Stack ONLY)
-- Author    : Agent 01 (data-source-guardian)
--
-- Purpose:
--   Restores all 12 archived zero-FK `(Demo)` rows in DICHVU (#48, #50, #51,
--   #53..#61) bit-for-bit identically to the pre-BC164 baseline (46 -> 58 rows).
--   100% idempotent via ON DUPLICATE KEY UPDATE.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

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
    48,
    'Đặt tour tham quan (Demo)',
    'Tour nửa ngày hoặc cả ngày khám phá địa phương.',
    'khac',
    'người',
    NULL,
    'active',
    '2026-11-19 09:49:24',
    NULL,
    NULL,
    'chua_xac_minh'
),
(
    50,
    'Set up phòng kỷ niệm (Demo)',
    'Trang trí hoa tươi, nến và thiệp chúc mừng.',
    'khac',
    'gói',
    NULL,
    'active',
    '2026-11-19 09:49:24',
    NULL,
    NULL,
    'chua_xac_minh'
),
(
    51,
    'Giường phụ Extra Bed (Demo)',
    'Bổ sung giường phụ kèm gối chăn tiêu chuẩn.',
    'tien_ich',
    'đêm',
    NULL,
    'active',
    '2026-11-19 09:49:24',
    NULL,
    NULL,
    'chua_xac_minh'
),
(
    53,
    'Nhận phòng sớm (Demo)',
    'Nhận phòng từ 10:00 sáng kèm nước chào mừng.',
    'tien_ich',
    'lượt',
    6,
    'active',
    '2026-11-19 09:49:24',
    NULL,
    NULL,
    'chua_xac_minh'
),
(
    54,
    'Phòng Gym & Sauna (Demo)',
    'Sử dụng phòng tập thể hình và phòng xông hơi.',
    'thu_gian',
    'lượt',
    11,
    'active',
    '2026-11-19 09:49:24',
    NULL,
    NULL,
    'chua_xac_minh'
),
(
    55,
    'Tiệc BBQ ngoài trời (Demo)',
    'Set hải sản và thịt nướng tại sân vườn/hồ bơi.',
    'an_uong',
    'người',
    4,
    'active',
    '2026-11-19 09:49:24',
    NULL,
    NULL,
    'chua_xac_minh'
),
(
    56,
    'Thuê xe đạp dạo phố (Demo)',
    'Xe đạp địa hình/thành phố kèm khóa an toàn.',
    'di_chuyen',
    'ngày',
    29,
    'active',
    '2026-11-19 09:49:24',
    NULL,
    NULL,
    'chua_xac_minh'
),
(
    57,
    'Cano tham quan đảo (Demo)',
    'Vé cano ghép hoặc riêng theo tuyến biển đảo.',
    'di_chuyen',
    'lượt',
    7,
    'active',
    '2026-11-19 09:49:24',
    NULL,
    NULL,
    'chua_xac_minh'
),
(
    58,
    'Dịch vụ trông trẻ (Demo)',
    'Hỗ trợ chăm sóc trẻ em theo giờ tại khu vui chơi.',
    'tien_ich',
    'giờ',
    28,
    'active',
    '2026-11-19 09:49:24',
    NULL,
    NULL,
    'chua_xac_minh'
),
(
    59,
    'Gói trang trí sinh nhật (Demo)',
    'Bóng bay, bánh kem nhỏ và banner chúc mừng.',
    'khac',
    'gói',
    NULL,
    'active',
    '2026-11-19 09:49:24',
    NULL,
    NULL,
    'chua_xac_minh'
),
(
    60,
    'Bữa tối lãng mạn (Demo)',
    'Thực đơn 4 món kèm rượu vang tại nhà hàng.',
    'an_uong',
    'cặp đôi',
    4,
    'active',
    '2026-11-19 09:49:24',
    NULL,
    NULL,
    'chua_xac_minh'
),
(
    61,
    'Thuê xe ô tô riêng (Demo)',
    'Xe 4-7 chỗ có tài xế đưa đón theo lịch trình.',
    'di_chuyen',
    'chuyến',
    24,
    'active',
    '2026-11-19 09:49:24',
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
