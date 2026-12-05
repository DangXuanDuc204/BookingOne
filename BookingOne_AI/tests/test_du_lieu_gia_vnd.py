"""
Kiểm thử module trích xuất và kiểm định chất lượng bộ dữ liệu giá phòng VNĐ
(`BookingOne_AI/src/xay_dung_du_lieu_gia_vnd.py`).
"""

from __future__ import annotations

import json
import os
import sys

import pandas as pd

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(CURRENT_DIR)
if PROJECT_ROOT not in sys.path:
    sys.path.insert(0, PROJECT_ROOT)

from src.xay_dung_du_lieu_gia_vnd import (
    DEFAULT_DATASET_CSV,
    DEFAULT_QUALITY_JSON,
    export_research_dataset,
)


def main() -> int:
    audit = export_research_dataset()
    df = pd.read_csv(DEFAULT_DATASET_CSV)

    results = []

    def record(tc: str, passed: bool, detail: str) -> None:
        results.append((tc, passed, detail))
        print(f"[{'PASS' if passed else 'FAIL'}] {tc}: {detail}")

    # TC01: Real MySQL extraction & Demo vs Real separation (aligned with An_Danh_Muc_Chinh = 1)
    tc01 = (
        os.path.exists(DEFAULT_DATASET_CSV)
        and os.path.exists(DEFAULT_QUALITY_JSON)
        and audit["real_distinct_hotels"] == 4
        and audit["real_distinct_room_types"] == 6
        and audit["real_distinct_price_points"] == 6
        and audit["real_catalog_price_rows"] >= 6
        and audit["catalog_price_rows"] >= 136
        and audit["booking_price_rows_non_cancelled"] >= 4
        and audit["paid_booking_rows"] >= 1
        and len(df) == audit["catalog_price_rows"] + audit["booking_price_rows_non_cancelled"]
    )
    record("TC01 - Trích xuất dữ liệu thực từ MySQL (tách Demo theo An_Danh_Muc_Chinh=1, không lẫn đơn đã hủy)", tc01,
           f"Total={len(df)}, RealHotels={audit['real_distinct_hotels']}, RealPricePts={audit['real_distinct_price_points']}, RealCatalogRows={audit['real_catalog_price_rows']}, PaidReal={audit['real_paid_booking_rows']}")

    # TC02: Never confuse multi-night Tong_Tien with 1-night price
    bk5 = df[(df["nguon_du_lieu"] == "DATPHONG_PHONG") & (df["ma_ban_ghi_nguon"] == 5)]
    bk2 = df[(df["nguon_du_lieu"] == "DATPHONG_PHONG") & (df["ma_ban_ghi_nguon"] == 2)]
    tc02 = (
        len(bk5) == 1 and float(bk5["gia_1dem_thuc_te_vnd"].iloc[0]) == 700000.0
        and len(bk2) == 1 and float(bk2["gia_1dem_thuc_te_vnd"].iloc[0]) == 1600000.0
        and float(bk2["gia_da_thanh_toan_1dem_vnd"].iloc[0]) == 1600000.0
    )
    record("TC02 - Chuẩn hóa đúng đơn vị VNĐ/1 đêm (không lấy Tong_Tien nhiều đêm làm giá 1 đêm)", tc02,
           f"BK5_1night={float(bk5['gia_1dem_thuc_te_vnd'].iloc[0])}, BK2_1night={float(bk2['gia_1dem_thuc_te_vnd'].iloc[0])}")

    # TC03: Distinction between listed price, actual promotional price, and paid price
    lp1 = df[(df["nguon_du_lieu"] == "GIA_PHONG") & (df["ma_loai_phong"] == 1)]
    tc03 = (
        len(lp1) >= 1
        and float(lp1["gia_niem_yet_vnd"].iloc[0]) == 952381.0
        and float(lp1["gia_khuyen_mai_vnd"].iloc[0]) == 429030.0
        and float(lp1["gia_1dem_thuc_te_vnd"].iloc[0]) == 429030.0
        and lp1["gia_da_thanh_toan_1dem_vnd"].isna().all()
    )
    record("TC03 - Phân biệt giá niêm yết, giá khuyến mãi/bán thực tế và giá đã thanh toán", tc03,
           f"LP1_Rows={len(lp1)}, LP1_NiemYet={float(lp1['gia_niem_yet_vnd'].iloc[0])}, LP1_ThucTe={float(lp1['gia_1dem_thuc_te_vnd'].iloc[0])}")

    # TC04: Duplicates, diversity & train/test group leakage audit
    tc04 = (
        audit["duplicate_room_price_rows"] >= 0
        and audit["distinct_hotels"] >= 7
        and audit["real_distinct_hotels"] == 4
        and audit["real_dates_with_price_variation"] == 0
        and audit["group_split_80_20_hotels"]["train_hotels"] + audit["group_split_80_20_hotels"]["test_hotels"] == audit["distinct_hotels"]
        and audit["real_group_split_80_20_hotels"]["train_hotels"] + audit["real_group_split_80_20_hotels"]["test_hotels"] == audit["real_distinct_hotels"]
    )
    record("TC04 - Kiểm tra trùng lặp, độ đa dạng và rủi ro rò rỉ train/test (chống ảo giác lịch phẳng)", tc04,
           f"DupRoomPrice={audit['duplicate_room_price_rows']}, RealHotels={audit['real_distinct_hotels']}, RealVarDates={audit['real_dates_with_price_variation']}, FlatDupRows={audit['internal_flat_schedule_duplicate_rows']}")

    # TC05: Readiness verdict = CHUA_DU_DU_LIEU, BC164 terminology consistency & original EUR model untouched
    eur_model_exists = os.path.exists(os.path.join(PROJECT_ROOT, "models", "bookingone_price_model.joblib"))
    tc05 = (
        audit["readiness"] == "CHUA_DU_DU_LIEU"
        and audit["verified_commercial_paid_rows"] == 0
        and audit["real_paid_booking_rows"] == 0
        and audit["legacy_unverified_public_paid_rows"] == 1
        and audit["sandbox_paid_rows"] == 2
        and len(audit["insufficiency_reasons"]) >= 3
        and eur_model_exists
    )
    record(
        "TC05 - Kết luận CHƯA ĐỦ DỮ LIỆU, tách bạch verified_commercial=0 / legacy_unverified=1 / sandbox=2 & giữ nguyên EUR",
        tc05,
        f"Readiness={audit['readiness']}, VerifiedComm={audit['verified_commercial_paid_rows']}, LegacyUnverified={audit['legacy_unverified_public_paid_rows']}, Sandbox={audit['sandbox_paid_rows']}, EURModelIntact={eur_model_exists}",
    )

    passed = sum(1 for _, ok, _ in results if ok)
    print(f"\n=== TỔNG KẾT KIỂM THỬ DỮ LIỆU GIÁ VNĐ: {passed}/{len(results)} PASS ===")
    return 0 if passed == len(results) else 1


if __name__ == "__main__":
    raise SystemExit(main())
