-- ============================================================================
-- BC173 Stage 2A Migration 04: Atomic Wrong-Extension Image Path Update
-- Target DB : ql_datphongkhachsan
-- Safety    : Updates ONLY the exact 4 ANH_LOAI_PHONG rows mapped in
--             BC173_AI_MAP_MEDIA_AUDIT.json after lossless .png -> .jpg rename.
--             100% IDEMPOTENT (re-running affects 0 rows once normalized).
-- ============================================================================

SET NAMES utf8mb4;

START TRANSACTION;

UPDATE ANH_LOAI_PHONG
SET Duong_Dan_Anh = 'assets/images/rooms/phong1.jpg'
WHERE Ma_Anh = 906
  AND Duong_Dan_Anh = 'assets/images/rooms/phong1.png';

UPDATE ANH_LOAI_PHONG
SET Duong_Dan_Anh = 'assets/images/rooms/phong2.jpg'
WHERE Ma_Anh = 917
  AND Duong_Dan_Anh = 'assets/images/rooms/phong2.png';

UPDATE ANH_LOAI_PHONG
SET Duong_Dan_Anh = 'assets/images/rooms/phong3.jpg'
WHERE Ma_Anh = 895
  AND Duong_Dan_Anh = 'assets/images/rooms/phong3.png';

UPDATE ANH_LOAI_PHONG
SET Duong_Dan_Anh = 'assets/images/rooms/phong4.jpg'
WHERE Ma_Anh = 899
  AND Duong_Dan_Anh = 'assets/images/rooms/phong4.png';

COMMIT;

SELECT 'BC173_04_IMAGE_PATHS_OK' AS migration_status;
