"""
Bộ kiểm thử thực tế cho module gợi ý dịch vụ đi kèm (`BookingOne_AI/src/goi_y_dich_vu.py`).

Kiểm thử cả trên dữ liệu MySQL thực tế (`QL_DatPhongKhachSan`) và bộ dữ liệu kiểm thử
tách biệt trong bộ nhớ cho đầy đủ các kịch bản bắt buộc.
"""

from __future__ import annotations

import os
import sys
from typing import Any, Dict, List

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(CURRENT_DIR)
if PROJECT_ROOT not in sys.path:
    sys.path.insert(0, PROJECT_ROOT)

from src.goi_y_dich_vu import ServiceRecommender, load_service_catalog_from_mysql
from src.goi_y_ket_hop import HybridRoomRecommender


def _build_test_service_catalog() -> Dict[str, Any]:
    """Tạo bộ dữ liệu dịch vụ kiểm thử tách biệt trong bộ nhớ (KHÔNG ghi vào DB gốc)."""
    return {
        "services": [
            {"Ma_Dich_Vu": 1, "Ten_Dich_Vu": "Bữa sáng Buffet Á - Âu", "Mo_Ta": "Buffet sáng phong phú phục vụ tại nhà hàng", "Loai_Dich_Vu": "an_uong", "Don_Vi_Tinh": "suất/ngày", "Ma_Tien_Nghi_Lien_Ket": 8, "Trang_Thai": "active"},
            {"Ma_Dich_Vu": 2, "Ten_Dich_Vu": "Chỗ đậu xe ô tô có mái che", "Mo_Ta": "Bãi đỗ xe an ninh 24/7 trong khuôn viên", "Loai_Dich_Vu": "di_chuyen", "Don_Vi_Tinh": "ngày", "Ma_Tien_Nghi_Lien_Ket": 3, "Trang_Thai": "active"},
            {"Ma_Dich_Vu": 3, "Ten_Dich_Vu": "Xe đưa đón sân bay riêng", "Mo_Ta": "Xe 4-7 chỗ đón tiễn tận sân bay", "Loai_Dich_Vu": "di_chuyen", "Don_Vi_Tinh": "lượt", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active"},
            {"Ma_Dich_Vu": 4, "Ten_Dich_Vu": "Liệu trình Spa & Massage thư giãn", "Mo_Ta": "Massage toàn thân 60 phút với tinh dầu", "Loai_Dich_Vu": "thu_gian", "Don_Vi_Tinh": "lần", "Ma_Tien_Nghi_Lien_Ket": 10, "Trang_Thai": "active"},
            {"Ma_Dich_Vu": 5, "Ten_Dich_Vu": "Giặt ủi lấy ngay trong ngày", "Mo_Ta": "Dịch vụ giặt ủi quần áo công tác", "Loai_Dich_Vu": "tien_ich", "Don_Vi_Tinh": "kg", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active"},
            {"Ma_Dich_Vu": 6, "Ten_Dich_Vu": "Nước uống chào mừng & Trà chiều", "Mo_Ta": "Phục vụ miễn phí tại sảnh cho khách lưu trú", "Loai_Dich_Vu": "an_uong", "Don_Vi_Tinh": "lượt", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active"},
            {"Ma_Dich_Vu": 7, "Ten_Dich_Vu": "Tour tham quan nhóm riêng", "Mo_Ta": "Áp dụng cho nhóm từ 4 khách trở lên", "Loai_Dich_Vu": "khac", "Don_Vi_Tinh": "nhóm", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active"},
            {"Ma_Dich_Vu": 8, "Ten_Dich_Vu": "Dịch vụ thiếu giá", "Mo_Ta": "Dữ liệu giá bị NULL", "Loai_Dich_Vu": "khac", "Don_Vi_Tinh": "lần", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active"},
            {"Ma_Dich_Vu": 9, "Ten_Dich_Vu": "Dịch vụ thiếu đơn vị tính", "Mo_Ta": "Thiếu đơn vị tính", "Loai_Dich_Vu": "khac", "Don_Vi_Tinh": "", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active"},
            {"Ma_Dich_Vu": 10, "Ten_Dich_Vu": "Dịch vụ tạm ngừng", "Mo_Ta": "Ngừng phục vụ", "Loai_Dich_Vu": "khac", "Don_Vi_Tinh": "lượt", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "inactive"},
        ],
        "hotel_services": [
            # KS#1: Có đủ 1..6 (thu phí + miễn phí) và 7..10 (điều kiện/thiếu dữ liệu)
            {"Ma_KS_Dich_Vu": 1, "Ma_Khach_San": 1, "Ma_Dich_Vu": 1, "Gia_Dich_Vu": 120000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 2, "Ma_Khach_San": 1, "Ma_Dich_Vu": 2, "Gia_Dich_Vu": 80000,  "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 3, "Ma_Khach_San": 1, "Ma_Dich_Vu": 3, "Gia_Dich_Vu": 350000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 4, "Ma_Khach_San": 1, "Ma_Dich_Vu": 4, "Gia_Dich_Vu": 550000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 5, "Ma_Khach_San": 1, "Ma_Dich_Vu": 5, "Gia_Dich_Vu": 70000,  "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 6, "Ma_Khach_San": 1, "Ma_Dich_Vu": 6, "Gia_Dich_Vu": 0,      "Mien_Phi": 1, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 7, "Ma_Khach_San": 1, "Ma_Dich_Vu": 7, "Gia_Dich_Vu": 900000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 4, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 8, "Ma_Khach_San": 1, "Ma_Dich_Vu": 8, "Gia_Dich_Vu": -10000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 9, "Ma_Khach_San": 1, "Ma_Dich_Vu": 9, "Gia_Dich_Vu": 50000,  "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 10,"Ma_Khach_San": 1, "Ma_Dich_Vu": 10,"Gia_Dich_Vu": 100000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            # KS#2: Đưa đón sân bay + Bữa sáng (nhưng LP#3 bao gồm miễn phí bữa sáng)
            {"Ma_KS_Dich_Vu": 11,"Ma_Khach_San": 2, "Ma_Dich_Vu": 1, "Gia_Dich_Vu": 180000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 12,"Ma_Khach_San": 2, "Ma_Dich_Vu": 3, "Gia_Dich_Vu": 400000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            # KS#4: Chỉ có các dịch vụ đã bao gồm miễn phí qua tiện nghi
            {"Ma_KS_Dich_Vu": 13,"Ma_Khach_San": 4, "Ma_Dich_Vu": 1, "Gia_Dich_Vu": 200000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 1, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
        ],
        "room_services": [
            # LP#3 thuộc KS#2 đã bao gồm bữa sáng trong giá phòng -> KHÔNG gợi ý bán trùng cho LP#3
            {"Ma_LP_Dich_Vu": 1, "Ma_Loai_Phong": 3, "Ma_Dich_Vu": 1, "Gia_Dich_Vu": 0.0, "Mien_Phi": 1, "Bao_Gom_Trong_Gia_Phong": 1, "Trang_Thai": "active"},
        ],
        "hotel_amenities": [
            # Giả lập KS#1 chưa bao gồm bữa sáng & đậu xe miễn phí (để test gợi ý dịch vụ bữa sáng/đậu xe tính phí),
            # còn KS#4 đã có Bữa sáng(8) + Spa(10) miễn phí trong KHACHSAN_TIENNGHI
            {"Ma_Khach_San": 1, "Ma_Tien_Nghi": 1},
            {"Ma_Khach_San": 4, "Ma_Tien_Nghi": 1},
            {"Ma_Khach_San": 4, "Ma_Tien_Nghi": 8},
            {"Ma_Khach_San": 4, "Ma_Tien_Nghi": 10},
        ],
        "room_amenities": [],
    }


def run_all_tests() -> int:
    results: List[Dict[str, Any]] = []

    def record(tc_id: str, name: str, passed: bool, evidence: str) -> None:
        status = "PASS" if passed else "FAIL"
        results.append({"id": tc_id, "name": name, "status": status, "evidence": evidence})
        print(f"[{status}] {tc_id} - {name}")
        print(f"   Evidence: {evidence}\n")

    print("=== BẮT ĐẦU KIỂM THỬ MODULE GỢI Ý DỊCH VỤ ĐI KÈM (goi_y_dich_vu.py) ===\n")

    # =========================================================================
    # TC01: Kết nối dữ liệu thực MySQL (chỉ đọc dịch vụ da_xac_minh) & từ chối bịa dịch vụ cho KS chưa cấu hình
    # =========================================================================
    live_svc_catalog = load_service_catalog_from_mysql()
    rec_live = ServiceRecommender(service_catalog=live_svc_catalog)
    res_verified_ref = rec_live.recommend_services(ma_khach_san=143)
    res_ks1_check = rec_live.recommend_services(ma_khach_san=1, ma_loai_phong=1)
    res_empty_hotel = rec_live.recommend_services(ma_khach_san=999999, ma_loai_phong=1)
    ks1_all_ids = [int(s["ma_dich_vu"]) for s in (res_ks1_check["goi_y_dich_vu"] + res_ks1_check["dich_vu_da_bao_gom"])]
    ks1_no_demo_leak = all(not (41 <= sid <= 61) for sid in ks1_all_ids)
    ks1_valid_state = (
        res_ks1_check["hop_le"] is True
        and ks1_no_demo_leak
        and (
            res_ks1_check["ma_loi"] == "no_services_configured"
            or (
                res_ks1_check["ma_loi"] == "ok"
                and all(s.get("service_provenance") == "internal_operational" for s in res_ks1_check["goi_y_dich_vu"])
            )
        )
    )
    tc01_pass = (
        len(live_svc_catalog["services"]) >= 5
        and len(live_svc_catalog["hotel_services"]) >= 27
        and res_verified_ref["hop_le"] is True
        and res_verified_ref["ma_loi"] == "ok"
        and len(res_verified_ref["goi_y_dich_vu"]) >= 1
        and ks1_valid_state
        and res_empty_hotel["hop_le"] is True
        and res_empty_hotel["ma_loi"] == "no_services_configured"
        and res_empty_hotel["goi_y_dich_vu"] == []
    )
    record(
        "TC01",
        "Đọc từ MySQL thực (chỉ dịch vụ da_xac_minh, chặn 100% Demo #41..#61) & từ chối bịa dịch vụ",
        tc01_pass,
        f"LiveRows(DICHVU={len(live_svc_catalog['services'])}, KHACHSAN_DICHVU_VERIFIED={len(live_svc_catalog['hotel_services'])}) | "
        f"KS#143 ma_loi='{res_verified_ref['ma_loi']}', recs={len(res_verified_ref['goi_y_dich_vu'])} | "
        f"KS#1 ma_loi='{res_ks1_check['ma_loi']}', recs={len(res_ks1_check['goi_y_dich_vu'])}, no_demo_leak={ks1_no_demo_leak} | "
        f"KS#999999 ma_loi='{res_empty_hotel['ma_loi']}'",
    )

    # =========================================================================
    # TC02: Gợi ý Top-5 dịch vụ (ưu tiên Bữa sáng & Chỗ đậu xe) + Tích hợp kết quả Hybrid Recommendation
    # =========================================================================
    test_cat = _build_test_service_catalog()
    rec_test = ServiceRecommender(service_catalog=test_cat)

    hybrid_rec = HybridRoomRecommender()
    hybrid_res = hybrid_rec.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-21",
        so_nguoi_lon=2, so_tre_em=0, so_phong=1, ngan_sach=1000000, top_k=2,
        che_do="auto",
    )
    svc_for_hybrid = rec_test.recommend_for_hybrid_result(
        hybrid_res, so_nguoi_lon=2, so_tre_em=0, ngan_sach_dich_vu=200000, loai_chuyen_di="cong_tac", top_k_services=5
    )

    res_ks1 = rec_test.recommend_services(
        ma_khach_san=1,
        ma_loai_phong=1,
        so_nguoi_lon=2,
        so_tre_em=0,
        so_dem=2,
        ngan_sach_dich_vu=200000,
        loai_chuyen_di="cong_tac",
        top_k=5,
    )
    print("--- TOP-5 DỊCH VỤ GỢI Ý CHO KS#1 / LP#1 (Ngân sách 200k, Công tác) ---")
    for item in res_ks1["goi_y_dich_vu"]:
        gia_str = f"{int(item['gia_vnd']):,}đ" if item.get("gia_vnd") is not None else "Cần xác nhận"
        print(
            f"  #{item['thu_hang']} | DV#{item['ma_dich_vu']} {item['ten_dich_vu']} | "
            f"Giá={gia_str}/{item['don_vi_tinh']} | Miễn phí={item['la_mien_phi']} | "
            f"Score={item['diem_phu_hop']} | Lý do: {item['ly_do_goi_y']}"
        )
    print()

    top_ids = [x["ma_dich_vu"] for x in res_ks1["goi_y_dich_vu"]]
    top_scores = [x["diem_phu_hop"] for x in res_ks1["goi_y_dich_vu"]]
    tc02_pass = (
        len(res_ks1["goi_y_dich_vu"]) == 5
        and 1 in top_ids[:3]  # Bữa sáng ưu tiên trong Top-3
        and 2 in top_ids[:3]  # Chỗ đậu xe ưu tiên trong Top-3
        and top_scores == sorted(top_scores, reverse=True)
        and isinstance(svc_for_hybrid, dict) and len(svc_for_hybrid) > 0
    )
    record(
        "TC02",
        "Gợi ý Top-5 dịch vụ (ưu tiên Bữa sáng & Chỗ đậu xe) & tái sử dụng kết quả Hybrid Recommendation",
        tc02_pass,
        f"Top5_IDs={top_ids} | Scores={top_scores} | HybridAttachedRooms={list(svc_for_hybrid.keys())}",
    )

    # =========================================================================
    # TC03: Phân biệt dịch vụ miễn phí, dịch vụ tính phí & dịch vụ đã bao gồm trong giá phòng (KHÔNG bán trùng)
    # =========================================================================
    # LP#3 (KS#2) đã bao gồm Bữa sáng (DV#1) trong LOAI_PHONG_DICHVU -> chỉ còn Đưa đón sân bay (DV#3) tính phí
    res_lp3 = rec_test.recommend_services(ma_khach_san=2, ma_loai_phong=3, so_nguoi_lon=2)
    lp3_paid_ids = [x["ma_dich_vu"] for x in res_lp3["goi_y_dich_vu"]]
    lp3_included_ids = [x["ma_dich_vu"] for x in res_lp3["dich_vu_da_bao_gom"]]

    # Kiểm tra DV#6 (Nước uống chào mừng miễn phí) trên KS#1 được đánh dấu la_mien_phi=True, gia_vnd=0.0
    free_dv6 = [x for x in res_ks1["goi_y_dich_vu"] if x["ma_dich_vu"] == 6]
    tc03_pass = (
        1 in lp3_included_ids
        and 1 not in lp3_paid_ids
        and lp3_paid_ids == [3]
        and len(free_dv6) == 1 and free_dv6[0]["la_mien_phi"] is True and free_dv6[0]["gia_vnd"] == 0.0
    )
    record(
        "TC03",
        "Phân biệt tiện nghi/dịch vụ miễn phí, dịch vụ thu phí & không gợi ý bán trùng Bữa sáng đã gồm trong LP#3",
        tc03_pass,
        f"LP#3 Included={lp3_included_ids}, PaidRecommended={lp3_paid_ids} | KS#1 FreeDV6={free_dv6[0]['la_mien_phi'] if free_dv6 else None}",
    )

    # =========================================================================
    # TC04: Khách sạn không có dịch vụ (KS#3) & Khách sạn chỉ có dịch vụ đã bao gồm (KS#4)
    # =========================================================================
    res_ks3 = rec_test.recommend_services(ma_khach_san=3, ma_loai_phong=4)
    res_ks4 = rec_test.recommend_services(ma_khach_san=4, ma_loai_phong=5)
    tc04_pass = (
        res_ks3["hop_le"] and res_ks3["ma_loi"] == "no_services_configured" and res_ks3["goi_y_dich_vu"] == []
        and res_ks4["hop_le"] and res_ks4["ma_loi"] == "no_eligible_services" and res_ks4["goi_y_dich_vu"] == []
        and len(res_ks4["dich_vu_da_bao_gom"]) == 1
    )
    record(
        "TC04",
        "Khách sạn không có dịch vụ (KS#3) & Khách sạn chỉ có dịch vụ đã bao gồm trong giá phòng (KS#4)",
        tc04_pass,
        f"KS#3: ma_loi='{res_ks3['ma_loi']}', recs=0 | KS#4: ma_loi='{res_ks4['ma_loi']}', included={len(res_ks4['dich_vu_da_bao_gom'])}, recs=0",
    )

    # =========================================================================
    # TC05: Thay đổi ngân sách dịch vụ (100k vs 600k + nhu cầu Spa)
    # =========================================================================
    res_b_low = rec_test.recommend_services(
        ma_khach_san=1, ma_loai_phong=1, ngan_sach_dich_vu=100000, nhu_cau_dich_vu=["spa"], top_k=6
    )
    res_b_high = rec_test.recommend_services(
        ma_khach_san=1, ma_loai_phong=1, ngan_sach_dich_vu=600000, nhu_cau_dich_vu=["spa"], top_k=6
    )
    spa_low = next(x for x in res_b_low["goi_y_dich_vu"] if x["ma_dich_vu"] == 4)
    spa_high = next(x for x in res_b_high["goi_y_dich_vu"] if x["ma_dich_vu"] == 4)
    tc05_pass = (
        spa_low["diem_thanh_phan"]["price_score"] == 0.0
        and spa_high["diem_thanh_phan"]["price_score"] == 1.0
        and spa_high["diem_phu_hop"] > spa_low["diem_phu_hop"]
        and spa_high["thu_hang"] < spa_low["thu_hang"]
    )
    record(
        "TC05",
        "Thay đổi ngân sách dịch vụ (100k vs 600k với nhu cầu Spa 550k): thay đổi Price Score và thứ hạng Spa",
        tc05_pass,
        f"Budget 100k: Spa rank=#{spa_low['thu_hang']} (P={spa_low['diem_thanh_phan']['price_score']}, score={spa_low['diem_phu_hop']}) | "
        f"Budget 600k: Spa rank=#{spa_high['thu_hang']} (P={spa_high['diem_thanh_phan']['price_score']}, score={spa_high['diem_phu_hop']})",
    )

    # =========================================================================
    # TC06: Dữ liệu thiếu (thiếu giá, thiếu đơn vị), dịch vụ inactive & điều kiện số người không đạt
    # =========================================================================
    rejected_ids = sorted([x["ma_dich_vu"] for x in res_ks1["dich_vu_loai_bo"]])
    all_rec_ids = [x["ma_dich_vu"] for x in res_ks1["goi_y_dich_vu"]]
    tc06_pass = (
        rejected_ids == [7, 8, 9, 10]
        and all(rid not in all_rec_ids for rid in [7, 8, 9, 10])
    )
    record(
        "TC06",
        "Loại bỏ dịch vụ thiếu giá (#8), thiếu đơn vị (#9), inactive (#10) và không đủ số người (#7 yêu cầu >=4 khách)",
        tc06_pass,
        f"RejectedIDs={rejected_ids} | RecommendedIDs={all_rec_ids}",
    )

    # =========================================================================
    # TC07: Đầu vào không hợp lệ (ma_khach_san <= 0, ngân sách âm)
    # =========================================================================
    res_bad_ks = rec_test.recommend_services(ma_khach_san=0)
    res_bad_b = rec_test.recommend_services(ma_khach_san=1, ngan_sach_dich_vu=-50000)
    tc07_pass = (
        res_bad_ks["hop_le"] is False and res_bad_ks["ma_loi"] == "invalid_hotel_id"
        and res_bad_b["hop_le"] is False and res_bad_b["ma_loi"] == "invalid_service_budget"
    )
    record(
        "TC07",
        "Từ chối đầu vào không hợp lệ (ma_khach_san=0, ngan_sach_dich_vu=-50000)",
        tc07_pass,
        f"BadHotel={res_bad_ks['ma_loi']} | BadBudget={res_bad_b['ma_loi']}",
    )

    passed_count = sum(1 for r in results if r["status"] == "PASS")
    print("=========================================================================")
    print(f"TỔNG KẾT KIỂM THỬ MODULE DỊCH VỤ ĐI KÈM: {passed_count}/{len(results)} TEST CASES PASS")
    print("=========================================================================")
    return 0 if passed_count == len(results) else 1


if __name__ == "__main__":
    sys.exit(run_all_tests())
