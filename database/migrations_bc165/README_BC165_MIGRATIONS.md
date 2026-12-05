# BC165 Migrations — Official Main Database (`ql_datphongkhachsan`)

Deployed sequentially by Lead Coordinator in BC165 Phase I after full verified backup (`backups/bc165_before_operational_finalization/`).

## Migration
1. **`mig_bc165_01_normalize_operational_provenance.sql`**
   - Pure DML (0 DDL). Normalizes legacy `NULL` physical provenance on the 4 operational internal-thesis bookings (`DATPHONG #1, #2, #3, #4`) and their 4 linked payment rows (`THANHTOAN #1, #2, #3, #4`) to explicit non-commercial tags (`Moi_Truong_Du_Lieu = 'internal_thesis'`, `Nguon_Du_Lieu_Giao_Dich = 'website_internal'`), recording 8 structured `[BC165-01]` audit rows in `LICH_SU_PHAN_LOAI_DU_LIEU`.
   - Eliminates all `NULL` provenance cells across `DATPHONG` (130 rows) and `THANHTOAN` (129 rows) while keeping all 6 canonical scopes (`operational = 14 = 4 internal_thesis + 10 sandbox`, `historical_demo = 116`, `commercial_verified = 0`, `all = 130`), financial totals, statuses, timestamps (`Ngay_Cap_Nhat`), and `chua_xac_minh` flags 100% invariant.
   - Exact reversible rollback: `rollback_bc165_01_normalize_operational_provenance.sql`.

## Idempotency & Safety
- 100% idempotent (Run 1 `[4,4,4,4]`, Run 2 `[0,0,0,0]`) and 100% bit-for-bit reversible.
- Zero protected orders, financial amounts, statuses, Sandbox records (`#423..#465`), 46 hidden hotels, 116 historical bookings, 118 sample reviews, `DANHGIA #1/#2`, `DOITAC #39`, or 5 pending hotels are altered.
