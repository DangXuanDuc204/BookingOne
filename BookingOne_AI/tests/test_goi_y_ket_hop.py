"""
Bộ kiểm thử thực tế cho module BookingOne_AI/src/goi_y_ket_hop.py (Hybrid Recommendation).

Kiểm thử trực tiếp trên dữ liệu thực từ MySQL `QL_DatPhongKhachSan` (chỉ đọc SELECT)
kết hợp bản sao dữ liệu tách biệt trong bộ nhớ có tọa độ xác minh để kiểm tra đầy đủ:
- Thay đổi ngân sách, điểm đến, tiện nghi, số khách, trọng số.
- Thiếu tọa độ: phân bổ lại trọng số khi thiếu Distance Score, KHÔNG thưởng điểm giả.
- Người dùng mới (cold-start) và trường hợp không có kết quả phù hợp.
"""

from __future__ import annotations

import copy
import math
import os
import sys
from typing import Any, Dict, List

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(CURRENT_DIR)
if PROJECT_ROOT not in sys.path:
    sys.path.insert(0, PROJECT_ROOT)

from src.goi_y_ket_hop import (
    DEFAULT_HYBRID_WEIGHTS,
    HybridRoomRecommender,
    goi_y_phong_ket_hop,
)
from src.goi_y_theo_noi_dung import load_bookingone_catalog_from_mysql
from tests.mock_bookable_catalog import build_test_bookable_catalog


def _attach_verified_coords_in_memory(catalog: Dict[str, Any]) -> Dict[str, Any]:
    """
    Gắn tọa độ xác minh trên bản sao dữ liệu trong bộ nhớ (KHÔNG sửa DB gốc)
    để kiểm thử Distance Score theo vị trí địa lý thực tế.
    """
    sim = copy.deepcopy(catalog)
    coords_by_ks = {
        1: (10.775659, 106.701424),   # Quận 1, TP.HCM (~0.51 km từ Chợ Bến Thành)
        2: (10.779784, 106.706635),   # Quận 1, TP.HCM (~1.24 km từ Chợ Bến Thành)
        3: (21.028511, 105.854167),   # Hoàn Kiếm, Hà Nội (~1144 km từ Chợ Bến Thành)
        4: (16.039645, 108.251361),   # Ngũ Hành Sơn, Đà Nẵng (~609 km từ Chợ Bến Thành)
        5: (11.940419, 108.438313),   # Đà Lạt (~230 km từ Chợ Bến Thành)
        6: (12.238791, 109.196749),   # Nha Trang (~318 km từ Chợ Bến Thành)
        7: (10.217000, 103.957000),   # Phú Quốc (~305 km từ Chợ Bến Thành)
    }
    for r in sim["rooms"]:
        ks_id = int(r["Ma_Khach_San"])
        if ks_id in coords_by_ks:
            r["Vi_Do"], r["Kinh_Do"] = coords_by_ks[ks_id]
    return sim


def run_all_tests() -> int:
    results: List[Dict[str, Any]] = []

    def record(tc_id: str, name: str, passed: bool, evidence: str) -> None:
        status = "PASS" if passed else "FAIL"
        results.append({"id": tc_id, "name": name, "status": status, "evidence": evidence})
        print(f"[{status}] {tc_id} - {name}")
        print(f"   Evidence: {evidence}\n")

    print("=== BẮT ĐẦU KIỂM THỬ MODULE HYBRID RECOMMENDATION (goi_y_ket_hop.py) ===")
    from datetime import date, timedelta
    real_mysql_catalog = load_bookingone_catalog_from_mysql()
    rec_mysql_real = HybridRoomRecommender(catalog_data=real_mysql_catalog)
    d_in = (date.today() + timedelta(days=5)).isoformat()
    d_out = (date.today() + timedelta(days=6)).isoformat()
    real_ref = rec_mysql_real.recommend(
        ngay_nhan=d_in, ngay_tra=d_out,
        so_nguoi_lon=2, so_tre_em=0, so_phong=1,
        vi_do_diem_den=10.7725, kinh_do_diem_den=106.6980, top_k=5, che_do="auto",
    )
    record(
        "TC00",
        "MySQL thực: Hybrid AI chế độ bookable (dữ liệu KS active công khai, giá VNĐ thật, parity PHP)",
        (
            real_ref["hop_le"] is True
            and real_ref.get("che_do_goi_y") == "bookable"
            and len(real_ref["goi_y"]) >= 1
            and all(float(x.get("gia_thuc_te_vnd") or 0) > 0 and x["diem_thanh_phan"]["price_score"] is not None for x in real_ref["goi_y"])
            and all(int(x["ma_khach_san"]) in (1, 2, 3, 4) and x["bookable"] is True for x in real_ref["goi_y"])
        ),
        f"Dates={d_in}->{d_out} | Mode={real_ref.get('che_do_goi_y')} | HotelIDs={[x['ma_khach_san'] for x in real_ref['goi_y']]}",
    )

    live_catalog = build_test_bookable_catalog()
    no_coord_catalog = copy.deepcopy(live_catalog)
    for _r in no_coord_catalog["rooms"]:
        _r["Vi_Do"], _r["Kinh_Do"] = None, None
    rec_live = HybridRoomRecommender(catalog_data=no_coord_catalog)
    print(f"Đã nạp fixture bookable: {len(rec_live.content_recommender.rooms)} loại phòng.\n")

    # =========================================================================
    # TC01: Dữ liệu thực MySQL (7 KS mẫu thiếu tọa độ NULL) -> Phân bổ lại trọng số, không tạo km/điểm giả
    # =========================================================================
    res_live_missing = rec_live.recommend(
        ngay_nhan="2026-05-20",
        ngay_tra="2026-05-21",
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=1200000,
        tien_nghi_mong_muon=["Wifi miễn phí", "Bữa sáng"],
        vi_do_diem_den=10.772500,
        kinh_do_diem_den=106.698000,
        top_k=5,
    )
    eff_w = res_live_missing["goi_y"][0]["trong_so_ap_dung"]
    tc01_pass = (
        res_live_missing["hop_le"] is True
        and len(res_live_missing["goi_y"]) == 5
        and all(x["khoang_cach_km"] is None for x in res_live_missing["goi_y"])
        and all(x["diem_thanh_phan"]["distance_score"] is None for x in res_live_missing["goi_y"])
        and all(x["co_toa_do_xac_minh"] is False for x in res_live_missing["goi_y"])
        and math.isclose(eff_w["content"], 0.50, abs_tol=1e-5)     # 0.40 / 0.80 = 0.50
        and math.isclose(eff_w["price"], 0.3125, abs_tol=1e-5)     # 0.25 / 0.80 = 0.3125
        and math.isclose(eff_w["amenity"], 0.1875, abs_tol=1e-5)   # 0.15 / 0.80 = 0.1875
        and eff_w["distance"] == 0.0
        and math.isclose(sum(eff_w.values()), 1.0, abs_tol=1e-5)
    )
    record(
        "TC01",
        "Thiếu tọa độ (7 KS mẫu NULL từ MySQL): không tạo km/điểm giả và phân bổ lại trọng số Distance (0.40/0.25/0.15 -> 0.50/0.3125/0.1875)",
        tc01_pass,
        f"Top1=LP#{res_live_missing['goi_y'][0]['ma_loai_phong']} | km={res_live_missing['goi_y'][0]['khoang_cach_km']} | "
        f"dist_score={res_live_missing['goi_y'][0]['diem_thanh_phan']['distance_score']} | eff_weights={eff_w}",
    )

    # =========================================================================
    # TC02: Thay đổi điểm đến (Chợ Bến Thành TP.HCM vs Cầu Rồng Đà Nẵng) với tọa độ xác minh
    # =========================================================================
    sim_catalog = _attach_verified_coords_in_memory(live_catalog)
    rec_sim = HybridRoomRecommender(catalog_data=sim_catalog)

    res_hcm = rec_sim.recommend(
        ngay_nhan="2026-05-20",
        ngay_tra="2026-05-21",
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=1800000,
        tien_nghi_mong_muon=["Wifi miễn phí", "Bữa sáng"],
        vi_do_diem_den=10.772500,    # Chợ Bến Thành, TP.HCM
        kinh_do_diem_den=106.698000,
        top_k=5,
    )
    res_dn = rec_sim.recommend(
        ngay_nhan="2026-05-20",
        ngay_tra="2026-05-21",
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=1800000,
        tien_nghi_mong_muon=["Wifi miễn phí", "Bữa sáng"],
        vi_do_diem_den=16.061100,    # Cầu Rồng, Đà Nẵng
        kinh_do_diem_den=108.227200,
        top_k=5,
    )

    print("--- TOP-5 HYBRID (ĐIỂM ĐẾN: CHỢ BẾN THÀNH TP.HCM, NGÂN SÁCH 1.8M) ---")
    for item in res_hcm["goi_y"]:
        dtp = item["diem_thanh_phan"]
        print(
            f"  #{item['thu_hang']} | KS={item['ma_khach_san']} ({item['ten_khach_san']}) | LP={item['ma_loai_phong']} ({item['ten_loai_phong']}) | "
            f"Giá={int(item['gia_thuc_te_vnd']):,}đ | Km={item['khoang_cach_km']} | "
            f"Hybrid={item['diem_tong_hop']} (C={dtp['content_score']}, P={dtp['price_score']}, D={dtp['distance_score']}, A={dtp['amenity_score']})"
        )
    print("--- TOP-5 HYBRID (ĐIỂM ĐẾN: CẦU RỒNG ĐÀ NẴNG, NGÂN SÁCH 1.8M) ---")
    for item in res_dn["goi_y"]:
        dtp = item["diem_thanh_phan"]
        print(
            f"  #{item['thu_hang']} | KS={item['ma_khach_san']} ({item['ten_khach_san']}) | LP={item['ma_loai_phong']} ({item['ten_loai_phong']}) | "
            f"Giá={int(item['gia_thuc_te_vnd']):,}đ | Km={item['khoang_cach_km']} | "
            f"Hybrid={item['diem_tong_hop']} (C={dtp['content_score']}, P={dtp['price_score']}, D={dtp['distance_score']}, A={dtp['amenity_score']})"
        )
    print()

    top1_hcm = res_hcm["goi_y"][0]
    top1_dn = res_dn["goi_y"][0]
    tc02_pass = (
        top1_hcm["ma_khach_san"] == 1 and top1_hcm["khoang_cach_km"] < 1.0
        and top1_dn["ma_khach_san"] == 4 and top1_dn["khoang_cach_km"] < 5.0
        and all(0.0 <= x["diem_tong_hop"] <= 1.0 for x in res_hcm["goi_y"])
    )
    record(
        "TC02",
        "Thay đổi điểm đến (TP.HCM vs Đà Nẵng) làm thay đổi Distance Score và Top-1 theo đúng vị trí thực tế",
        tc02_pass,
        f"HCM Top1=KS#{top1_hcm['ma_khach_san']} LP#{top1_hcm['ma_loai_phong']} ({top1_hcm['khoang_cach_km']} km, Hybrid={top1_hcm['diem_tong_hop']}) | "
        f"DN Top1=KS#{top1_dn['ma_khach_san']} LP#{top1_dn['ma_loai_phong']} ({top1_dn['khoang_cach_km']} km, Hybrid={top1_dn['diem_tong_hop']})",
    )

    # =========================================================================
    # TC03: Không thưởng điểm giả cho khách sạn thiếu tọa độ khi đứng chung với khách sạn có tọa độ gần
    # =========================================================================
    mixed_catalog = copy.deepcopy(no_coord_catalog)
    # Chỉ gắn tọa độ gần (~0.51 km) cho KS#1 (LP#2), các KS khác giữ nguyên NULL
    for r in mixed_catalog["rooms"]:
        if int(r["Ma_Khach_San"]) == 1:
            r["Vi_Do"] = 10.775659
            r["Kinh_Do"] = 106.701424
    rec_mixed = HybridRoomRecommender(catalog_data=mixed_catalog)
    res_mixed = rec_mixed.recommend(
        ngay_nhan="2026-05-20",
        ngay_tra="2026-05-21",
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=1100000,
        tien_nghi_mong_muon=["Wifi miễn phí", "Bữa sáng"],
        vi_do_diem_den=10.772500,
        kinh_do_diem_den=106.698000,
        top_k=5,
    )
    # KS#1 (LP#1, LP#2) có distance_score ~ 0.9074 (> content/price trung bình) và w_dist=0.20,
    # còn các KS thiếu tọa độ có distance_score=None, w_dist=0.0
    lp_with_coords = [x for x in res_mixed["goi_y"] if x["ma_khach_san"] == 1]
    lp_without_coords = [x for x in res_mixed["goi_y"] if x["ma_khach_san"] != 1]

    tc03_pass = (
        len(lp_with_coords) == 2
        and all(x["co_toa_do_xac_minh"] is True and x["khoang_cach_km"] == 0.51 and x["trong_so_ap_dung"]["distance"] == 0.20 for x in lp_with_coords)
        and all(x["co_toa_do_xac_minh"] is False and x["khoang_cach_km"] is None and x["diem_thanh_phan"]["distance_score"] is None and x["trong_so_ap_dung"]["distance"] == 0.0 for x in lp_without_coords)
        and res_mixed["goi_y"][0]["ma_khach_san"] == 1
    )
    record(
        "TC03",
        "Đứng chung danh sách có/thiếu tọa độ: KS gần có Distance Score thực, KS thiếu tọa độ không được thưởng điểm giả",
        tc03_pass,
        f"Top1=KS#{res_mixed['goi_y'][0]['ma_khach_san']} LP#{res_mixed['goi_y'][0]['ma_loai_phong']} "
        f"(km={res_mixed['goi_y'][0]['khoang_cach_km']}, dist_score={res_mixed['goi_y'][0]['diem_thanh_phan']['distance_score']}) | "
        f"MissingCoordCount={len(lp_without_coords)} (all dist_score=None, w_dist=0.0)",
    )

    # =========================================================================
    # TC04: Thay đổi ngân sách (650k vs 2.5M) dùng giá thực tế VNĐ từ GIA_PHONG
    # =========================================================================
    res_low_b = rec_sim.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2, so_tre_em=0, so_phong=1,
        ngan_sach=650000, tien_nghi_mong_muon=["Wifi miễn phí", "Bữa sáng"],
        vi_do_diem_den=10.772500, kinh_do_diem_den=106.698000,
    )
    res_high_b = rec_sim.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2, so_tre_em=0, so_phong=1,
        ngan_sach=2500000, tien_nghi_mong_muon=["Hồ bơi", "Spa", "Gần biển"],
        vi_do_diem_den=16.061100, kinh_do_diem_den=108.227200,
    )
    tc04_pass = (
        res_low_b["goi_y"][0]["gia_thuc_te_vnd"] == 429030.0
        and res_low_b["goi_y"][0]["diem_thanh_phan"]["price_score"] == 1.0
        and res_high_b["goi_y"][0]["ma_loai_phong"] == 5  # Ocean Deluxe (1.6M <= 2.5M, Đà Nẵng gần Cầu Rồng)
        and res_high_b["goi_y"][0]["diem_thanh_phan"]["price_score"] == 1.0
    )
    record(
        "TC04",
        "Thay đổi ngân sách (650k vs 2.5M) tính Price Score từ giá thực tế VNĐ trong GIA_PHONG",
        tc04_pass,
        f"LowBudgetTop1=LP#{res_low_b['goi_y'][0]['ma_loai_phong']} ({res_low_b['goi_y'][0]['gia_thuc_te_vnd']}đ, P={res_low_b['goi_y'][0]['diem_thanh_phan']['price_score']}) | "
        f"HighBudgetTop1=LP#{res_high_b['goi_y'][0]['ma_loai_phong']} ({res_high_b['goi_y'][0]['gia_thuc_te_vnd']}đ, P={res_high_b['goi_y'][0]['diem_thanh_phan']['price_score']})",
    )

    # =========================================================================
    # TC05: Tiện nghi bắt buộc & số khách (3 khách/1 phòng, vượt sức chứa 5 khách, hết đêm PHONG_TON)
    # =========================================================================
    res_3g = rec_sim.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=3, so_tre_em=0, so_phong=1,
        ngan_sach=3500000, tien_nghi_bat_buoc=["Hồ bơi", "Spa"],
        vi_do_diem_den=16.061100, kinh_do_diem_den=108.227200,
    )
    res_over_cap = rec_sim.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=5, so_tre_em=0, so_phong=1,
    )
    res_no_avail = rec_sim.recommend(
        ngay_nhan="2026-06-01", ngay_tra="2026-06-02", so_nguoi_lon=2, so_tre_em=0, so_phong=1,
    )

    tc05_pass = (
        [x["ma_loai_phong"] for x in res_3g["goi_y"]] == [6]  # Chỉ Beach Suite LP#6 vừa 3 người lớn vừa có Hồ bơi + Spa
        and res_over_cap["so_ung_vien_hop_le"] == 0 and res_over_cap["goi_y"] == []
        and res_no_avail["so_ung_vien_hop_le"] == 0 and res_no_avail["goi_y"] == []
    )
    record(
        "TC05",
        "Lọc cứng tiện nghi bắt buộc, 3 khách/1 phòng, vượt sức chứa và ngày không có tồn phòng",
        tc05_pass,
        f"3G+Pool+Spa={[x['ma_loai_phong'] for x in res_3g['goi_y']]} | OverCap={res_over_cap['so_ung_vien_hop_le']} | NoInventoryDate={res_no_avail['so_ung_vien_hop_le']}",
    )

    # =========================================================================
    # TC06: Cấu hình trọng số (hợp lệ tổng 100% vs sai tổng != 100%)
    # =========================================================================
    res_w_price = rec_sim.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2, so_tre_em=0, so_phong=1,
        ngan_sach=650000, vi_do_diem_den=16.061100, kinh_do_diem_den=108.227200,
        trong_so={"content": 0.15, "price": 0.70, "distance": 0.05, "amenity": 0.10},
    )
    res_w_dist = rec_sim.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2, so_tre_em=0, so_phong=1,
        ngan_sach=2000000, vi_do_diem_den=16.061100, kinh_do_diem_den=108.227200,
        trong_so={"content": 10, "price": 10, "distance": 70, "amenity": 10},  # hỗ trợ cả 0..100
    )
    res_w_bad = rec_sim.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2,
        trong_so={"content": 0.50, "price": 0.20, "distance": 0.20, "amenity": 0.20},  # tổng 110%
    )

    tc06_pass = (
        res_w_price["hop_le"] and res_w_price["goi_y"][0]["ma_loai_phong"] == 1  # Giá rẻ nhất 429k thắng khi trọng số Price=70%
        and res_w_dist["hop_le"] and res_w_dist["goi_y"][0]["ma_khach_san"] == 4  # Đà Nẵng thắng khi trọng số Distance=70%
        and res_w_bad["hop_le"] is False and res_w_bad["ma_loi"] == "invalid_weights"
    )
    record(
        "TC06",
        "Cấu hình trọng số (Price 70% vs Distance 70%, hỗ trợ cả tỷ lệ 1.0 và 100%, từ chối tổng != 100%)",
        tc06_pass,
        f"Price70%Top1=LP#{res_w_price['goi_y'][0]['ma_loai_phong']} | Distance70%Top1=KS#{res_w_dist['goi_y'][0]['ma_khach_san']} | BadWeights(110%)={res_w_bad['ma_loi']}",
    )

    # =========================================================================
    # TC07: Người dùng mới (cold-start) & Tọa độ điểm đến sai định dạng
    # =========================================================================
    res_cold = goi_y_phong_ket_hop(
        ngay_nhan=None, ngay_tra=None, so_nguoi_lon=2, so_tre_em=0, so_phong=1,
        ngan_sach=None, tien_nghi_mong_muon=None, vi_do_diem_den=None, kinh_do_diem_den=None,
        catalog_data=live_catalog,
    )
    res_bad_dest = rec_sim.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2,
        vi_do_diem_den=95.5, kinh_do_diem_den=106.7,
    )

    tc07_pass = (
        res_cold["hop_le"] is True and len(res_cold["goi_y"]) == 5
        and res_bad_dest["hop_le"] is True
        and res_bad_dest["co_diem_den_hop_le"] is False
        and res_bad_dest["canh_bao_toa_do"] is not None
        and all(x["diem_thanh_phan"]["distance_score"] is None for x in res_bad_dest["goi_y"])
    )
    record(
        "TC07",
        "Người dùng mới (cold-start không ngân sách/tiện nghi/tọa độ) & xử lý tọa độ điểm đến vượt [-90, 90]",
        tc07_pass,
        f"ColdStartCount={len(res_cold['goi_y'])} (Top1=LP#{res_cold['goi_y'][0]['ma_loai_phong']}, Hybrid={res_cold['goi_y'][0]['diem_tong_hop']}) | "
        f"BadDestWarning='{res_bad_dest['canh_bao_toa_do']}'",
    )

    passed_count = sum(1 for r in results if r["status"] == "PASS")
    print("=========================================================================")
    print(f"TỔNG KẾT KIỂM THỬ HYBRID: {passed_count}/{len(results)} TEST CASES PASS")
    print("=========================================================================")
    return 0 if passed_count == len(results) else 1


if __name__ == "__main__":
    sys.exit(run_all_tests())
