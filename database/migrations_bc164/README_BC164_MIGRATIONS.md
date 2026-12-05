# BC164 Migrations — Official Main Database (`ql_datphongkhachsan`)

Deployed sequentially by Lead Coordinator in BC164 Phase I after full verified backup (`backups/bc164_before_final_acceptance/`).

## Migrations
1. **`mig_bc164_01_archive_12_unused_demo_services.sql`**
   - Pure DML (0 DDL). Archives and removes ONLY the 12 zero-FK unused `(Demo)` rows in `DICHVU` (`#48, #50, #51, #53..#61`), reducing `DICHVU` from `58 -> 46` while preserving all 9 FK-bound demo rows, 31 verified external services, and 6 internal thesis services (`#93..#98`).
   - Exact reversible rollback: `rollback_bc164_01_archive_12_unused_demo_services.sql`.
2. **`mig_bc164_02_quarantine_invalid_reviews_and_sync_ratings.sql`**
   - Pure DML (0 DDL). Quarantines invalid pre-stay/cancelled public reviews `DANHGIA #1` (`DP #1 da_huy`) and `DANHGIA #2` (`DP #2 da_xac_nhan`) to `Trang_Thai = 'hidden'` (preserving both rows in history — `DANHGIA = 120` unchanged), logs 2 `[BC164-02]` entries in `LICH_SU_PHAN_LOAI_DU_LIEU`, and reconciles `KHACHSAN #1..#4` rating caches to `0.0 / 0` (`Chưa có đánh giá sau lưu trú`).
   - Exact reversible rollback: `rollback_bc164_02_quarantine_invalid_reviews_and_sync_ratings.sql`.

## Idempotency & Safety
- Both migrations are 100% idempotent (Run 2 affects `0` rows) and 100% reversible.
- Zero protected orders (`#2, #3, #4, #427, #429, #465`), transactions (`#374, #375`), historical refunds (`19 = 89.660.000 VND`), 46 hidden hotels, 116 historical bookings, `DOITAC #39`, or 5 pending hotels (`#174, #183, #184, #187, #190`) are modified.
