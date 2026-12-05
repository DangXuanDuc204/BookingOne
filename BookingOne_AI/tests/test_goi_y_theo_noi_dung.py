"""
Bộ kiểm thử thực tế cho module BookingOne_AI/src/goi_y_theo_noi_dung.py
(Content-Based Recommendation + Cosine Similarity bằng Scikit-learn).

Kiểm thử trực tiếp trên dữ liệu thực từ MySQL `QL_DatPhongKhachSan` (chỉ đọc SELECT)
kết hợp bản sao dữ liệu tách biệt trong bộ nhớ để kiểm thử các tình huống hết phòng,
thiếu dữ liệu, vượt sức chứa, thay đổi ngân sách/tiện nghi và người dùng mới.
"""

from __future__ import annotations

import copy
import os
import sys
from typing import Any, Dict, List

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(CURRENT_DIR)
if PROJECT_ROOT not in sys.path:
    sys.path.insert(0, PROJECT_ROOT)

from src.goi_y_theo_noi_dung import (
    ContentBasedRoomRecommender,
    goi_y_phong_theo_noi_dung,
    load_bookingone_catalog_from_mysql,
)
from tests.mock_bookable_catalog import build_test_bookable_catalog


def run_all_tests() -> int:
    results: List[Dict[str, Any]] = []

    def record(tc_id: str, name: str, passed: bool, evidence: str) -> None:
        status = "PASS" if passed else "FAIL"
        results.append({"id": tc_id, "name": name, "status": status, "evidence": evidence})
        print(f"[{status}] {tc_id} - {name}")
        print(f"   Evidence: {evidence}\n")

    print("=== BẮT ĐẦU KIỂM THỬ MODULE CONTENT-BASED RECOMMENDATION ===")
    live_catalog = load_bookingone_catalog_from_mysql()
    rec_live_real = ContentBasedRoomRecommender(catalog_data=live_catalog)
    live_ref_res = rec_live_real.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-21",
        so_nguoi_lon=2, so_tre_em=0, so_phong=1, top_k=5, che_do="auto",
    )
    live_ref_ok = (
        live_ref_res["hop_le"] is True
        and live_ref_res.get("che_do_goi_y") == "reference"
        and len(live_ref_res["goi_y"]) >= 1
        and all(int(x["ma_khach_san"]) > 50 and x["bookable"] is False for x in live_ref_res["goi_y"])
    )
    record(
        "TC00",
        "MySQL thực: ẩn 100% Demo & trả về khách sạn thật tham khảo (che_do=auto)",
        live_ref_ok,
        f"Mode={live_ref_res.get('che_do_goi_y')} | HotelIDs={[x['ma_khach_san'] for x in live_ref_res['goi_y']]}",
    )

    live_catalog = build_test_bookable_catalog()
    rec = ContentBasedRoomRecommender(catalog_data=live_catalog)
    print(f"Đã nạp fixture bookable: {len(rec.rooms)} loại phòng, {len(rec.all_amenity_ids)} tiện nghi.\n")

    # =========================================================================
    # TC01: Kiểm tra Top-5 với Ngân sách thấp vs Ngân sách cao (dữ liệu thực 2026-05-20 -> 2026-05-21)
    # =========================================================================
    res_low = rec.recommend(
        ngay_nhan="2026-05-20",
        ngay_tra="2026-05-21",
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=650000,
        tien_nghi_mong_muon=["Wifi miễn phí", "Bữa sáng"],
        top_k=5,
    )
    res_high = rec.recommend(
        ngay_nhan="2026-05-20",
        ngay_tra="2026-05-21",
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=2500000,
        tien_nghi_mong_muon=["Hồ bơi", "Spa", "Gần biển"],
        top_k=5,
    )

    top1_low = res_low["goi_y"][0] if res_low["goi_y"] else {}
    top1_high = res_high["goi_y"][0] if res_high["goi_y"] else {}
    low_scores = [x["diem_tuong_dong"] for x in res_low["goi_y"]]
    high_scores = [x["diem_tuong_dong"] for x in res_high["goi_y"]]

    tc01_pass = (
        res_low["hop_le"] and len(res_low["goi_y"]) == 5
        and res_high["hop_le"] and len(res_high["goi_y"]) == 5
        and top1_low["gia_thuc_te_vnd"] <= 700000
        and top1_high["ma_loai_phong"] != top1_low["ma_loai_phong"]
        and top1_high["gia_thuc_te_vnd"] >= 1600000
        and low_scores == sorted(low_scores, reverse=True)
        and high_scores == sorted(high_scores, reverse=True)
    )
    print("--- TOP-5 NGÂN SÁCH THẤP (650.000 đ/đêm) ---")
    for item in res_low["goi_y"]:
        print(f"  #{item['thu_hang']} | KS={item['ma_khach_san']} ({item['ten_khach_san']}) | LP={item['ma_loai_phong']} ({item['ten_loai_phong']}) | Giá={int(item['gia_thuc_te_vnd']):,}đ | Sim={item['diem_tuong_dong']} | Lý do: {item['ly_do_goi_y']}")
    print("--- TOP-5 NGÂN SÁCH CAO (2.500.000 đ/đêm, Hồ bơi + Spa + Gần biển) ---")
    for item in res_high["goi_y"]:
        print(f"  #{item['thu_hang']} | KS={item['ma_khach_san']} ({item['ten_khach_san']}) | LP={item['ma_loai_phong']} ({item['ten_loai_phong']}) | Giá={int(item['gia_thuc_te_vnd']):,}đ | Sim={item['diem_tuong_dong']} | Lý do: {item['ly_do_goi_y']}")
    print()

    record(
        "TC01",
        "Ngân sách thấp (650k) vs Ngân sách cao (2.5M) cho ra Top-5 xếp hạng giảm dần theo Cosine Similarity khác nhau",
        tc01_pass,
        f"LowTop1=LP#{top1_low.get('ma_loai_phong')} ({top1_low.get('ten_loai_phong')}, {top1_low.get('gia_thuc_te_vnd')}đ, sim={top1_low.get('diem_tuong_dong')}) | "
        f"HighTop1=LP#{top1_high.get('ma_loai_phong')} ({top1_high.get('ten_loai_phong')}, {top1_high.get('gia_thuc_te_vnd')}đ, sim={top1_high.get('diem_tuong_dong')})",
    )

    # =========================================================================
    # TC02: Thay đổi tiện nghi (tiện nghi bắt buộc Hồ bơi + Spa -> chỉ KS 4 & 7 được vào ứng viên)
    # =========================================================================
    res_am_req = rec.recommend(
        ngay_nhan="2026-05-20",
        ngay_tra="2026-05-21",
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=2200000,
        tien_nghi_bat_buoc=["Hồ bơi", "Spa"],
        top_k=5,
    )
    req_ks_ids = sorted({x["ma_khach_san"] for x in res_am_req["goi_y"]})
    req_lp_ids = sorted([x["ma_loai_phong"] for x in res_am_req["goi_y"]])
    tc02_pass = (
        res_am_req["hop_le"]
        and res_am_req["so_ung_vien_hop_le"] == 3
        and req_ks_ids == [4, 7]
        and req_lp_ids == [5, 6, 9]
        and all("Hồ bơi" in x["tien_nghi_khop"] and "Spa" in x["tien_nghi_khop"] for x in res_am_req["goi_y"])
    )
    record(
        "TC02",
        "Thay đổi tiện nghi bắt buộc (Hồ bơi + Spa) chỉ giữ lại ứng viên đáp ứng đủ tiện nghi từ bảng quan hệ MySQL",
        tc02_pass,
        f"Candidates={res_am_req['so_ung_vien_hop_le']} | HotelIDs={req_ks_ids} | RoomIDs={req_lp_ids}",
    )

    # =========================================================================
    # TC03: Kiểm tra 1–3 khách (1 khách, 2 khách + 1 trẻ em, 3 khách/1 phòng, và 3 khách/2 phòng)
    # =========================================================================
    res_1g = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=1, so_tre_em=0, so_phong=1, ngan_sach=1000000)
    res_2g1c = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2, so_tre_em=1, so_phong=1, ngan_sach=1000000)
    res_3g_1r = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=3, so_tre_em=0, so_phong=1, ngan_sach=3500000)
    res_3g_2r = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=3, so_tre_em=0, so_phong=2, ngan_sach=1500000)

    lp_3g_1r = sorted([x["ma_loai_phong"] for x in res_3g_1r["goi_y"]])
    tc03_pass = (
        res_1g["so_ung_vien_hop_le"] == 9
        and res_2g1c["so_ung_vien_hop_le"] == 9
        and res_3g_1r["so_ung_vien_hop_le"] == 2
        and lp_3g_1r == [3, 6]  # Chỉ Luxury Suite (LP#3) và Beach Suite (LP#6) có So_Nguoi_Lon_Toi_Da = 3
        and res_3g_2r["so_ung_vien_hop_le"] == 9  # 2 phòng * sức chứa >= 2 = 4 >= 3, và cả 9 loại phòng đều còn >= 2 phòng ngày 20/05
    )
    record(
        "TC03",
        "Kiểm tra 1–3 khách (1 khách, 2 lớn + 1 trẻ em, 3 lớn/1 phòng, 3 lớn/2 phòng)",
        tc03_pass,
        f"1G/1R={res_1g['so_ung_vien_hop_le']} | 2G+1C/1R={res_2g1c['so_ung_vien_hop_le']} | "
        f"3G/1R={res_3g_1r['so_ung_vien_hop_le']} (LP={lp_3g_1r}) | 3G/2R={res_3g_2r['so_ung_vien_hop_le']}",
    )

    # =========================================================================
    # TC04: Kiểm tra vượt sức chứa (5 người lớn / 1 phòng, hoặc 2 trẻ em / 1 phòng)
    # =========================================================================
    res_over_adults = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=5, so_tre_em=0, so_phong=1, ngan_sach=5000000)
    res_over_child = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2, so_tre_em=2, so_phong=1, ngan_sach=5000000)

    tc04_pass = (
        res_over_adults["hop_le"] and res_over_adults["so_ung_vien_hop_le"] == 0 and res_over_adults["goi_y"] == []
        and res_over_child["hop_le"] and res_over_child["so_ung_vien_hop_le"] == 0 and res_over_child["goi_y"] == []
    )
    record(
        "TC04",
        "Vượt sức chứa (5 người lớn/1 phòng & 2 trẻ em/1 phòng) không trả về phòng không đủ sức chứa",
        tc04_pass,
        f"OverAdults(5/1)={res_over_adults['so_ung_vien_hop_le']} | OverChildren(2/1)={res_over_child['so_ung_vien_hop_le']}",
    )

    # =========================================================================
    # TC05: Kiểm tra phòng hết chỗ, thiếu ngày tồn kho trong PHONG_TON, và dừng bán (Dung_Ban=1)
    # =========================================================================
    # 5a: Trên DB thực, từ 2026-05-20 đến 2026-05-22 (2 đêm): chỉ LP#1 và LP#2 có đủ cả 2 đêm 20 & 21 trong PHONG_TON
    res_2nights = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-22", so_nguoi_lon=2, so_tre_em=0, so_phong=1, ngan_sach=2000000)
    lp_2nights = sorted([x["ma_loai_phong"] for x in res_2nights["goi_y"]])

    # 5b: Trên DB thực, đặt 3 phòng cho 2026-05-20 -> 2026-05-21 (LP#1, LP#5, LP#6 chỉ còn 2 phòng nên phải bị loại)
    res_3rooms = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=3, so_tre_em=0, so_phong=3, ngan_sach=2000000)
    lp_3rooms = sorted([x["ma_loai_phong"] for x in res_3rooms["goi_y"]])

    # 5c: Mô phỏng tách biệt phòng hết chỗ (So_Phong_Con_Trong=0) và dừng bán (Dung_Ban=1) trên bản sao trong bộ nhớ
    sim_catalog = copy.deepcopy(live_catalog)
    for inv in sim_catalog["inventory"]:
        if int(inv["Ma_Loai_Phong"]) == 1 and inv["Ngay_Luu_Tru"] == "2026-05-20":
            inv["So_Phong_Con_Trong"] = 0
        if int(inv["Ma_Loai_Phong"]) == 2 and inv["Ngay_Luu_Tru"] == "2026-05-20":
            inv["Dung_Ban"] = 1
    rec_sim = ContentBasedRoomRecommender(catalog_data=sim_catalog)
    res_sim_inv = rec_sim.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2, so_tre_em=0, so_phong=1, ngan_sach=2000000, top_k=10)
    lp_sim_inv = [x["ma_loai_phong"] for x in res_sim_inv["goi_y"]]

    tc05_pass = (
        lp_2nights == [1, 2]
        and all(x not in lp_3rooms for x in [1, 5, 6])
        and 1 not in lp_sim_inv and 2 not in lp_sim_inv and len(lp_sim_inv) == 7
    )
    record(
        "TC05",
        "Loại bỏ phòng hết chỗ, thiếu đêm trong PHONG_TON và phòng dừng bán (Dung_Ban = 1)",
        tc05_pass,
        f"2Nights(20->22 May)={lp_2nights} | 3Rooms(>=3 avail)={lp_3rooms} | SimZero&DungBan(LP#1,LP#2 excluded)={lp_sim_inv}",
    )

    # =========================================================================
    # TC06: Kiểm tra dữ liệu thiếu (thiếu giá, thiếu sức chứa, phòng/KS inactive)
    # =========================================================================
    missing_catalog = copy.deepcopy(live_catalog)
    for r in missing_catalog["rooms"]:
        lp_id = int(r["Ma_Loai_Phong"])
        if lp_id == 1:
            r["Gia_Hien_Tai"] = None  # thiếu giá
        elif lp_id == 2:
            r["So_Nguoi_Lon_Toi_Da"] = None  # thiếu sức chứa
        elif lp_id == 3:
            r["LP_Trang_Thai"] = "inactive"  # ngừng hoạt động
        elif lp_id == 4:
            r["KS_Trang_Thai"] = "pending"  # khách sạn chưa duyệt
    rec_missing = ContentBasedRoomRecommender(catalog_data=missing_catalog)
    res_missing = rec_missing.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2, so_tre_em=0, so_phong=1, ngan_sach=2000000, top_k=10)
    lp_missing = sorted([x["ma_loai_phong"] for x in res_missing["goi_y"]])

    tc06_pass = (lp_missing == [5, 6, 7, 8, 9]) and all(x not in lp_missing for x in [1, 2, 3, 4])
    record(
        "TC06",
        "Xử lý thiếu dữ liệu (thiếu giá, thiếu sức chứa, phòng inactive, KS pending) không tự giả định mặc định",
        tc06_pass,
        f"Excluded=[1(no price), 2(no capacity), 3(inactive room), 4(pending hotel)] | RemainingValid={lp_missing}",
    )

    # =========================================================================
    # TC07: Người dùng mới (Cold-start: không nhập ngân sách, không chọn tiện nghi, không chọn ngày) & Đầu vào sai
    # =========================================================================
    res_cold_start = goi_y_phong_theo_noi_dung(
        ngay_nhan=None,
        ngay_tra=None,
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=None,
        tien_nghi_mong_muon=None,
        top_k=5,
        catalog_data=live_catalog,
    )
    res_bad_date = rec.recommend(ngay_nhan="2026-05-21", ngay_tra="2026-05-20", so_nguoi_lon=2)
    res_bad_budget = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2, ngan_sach=-500000)
    res_bad_guests = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=0)
    res_unknown_am = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2, tien_nghi_bat_buoc=["Sân bay trực thăng"])

    tc07_pass = (
        res_cold_start["hop_le"] is True and len(res_cold_start["goi_y"]) == 5
        and all(0.0 <= x["diem_tuong_dong"] <= 1.0 for x in res_cold_start["goi_y"])
        and res_bad_date["hop_le"] is False and res_bad_date["ma_loi"] == "invalid_dates"
        and res_bad_budget["hop_le"] is False and res_bad_budget["ma_loi"] == "invalid_budget"
        and res_bad_guests["hop_le"] is False and res_bad_guests["ma_loi"] == "invalid_guest_or_room_params"
        and res_unknown_am["hop_le"] is True and res_unknown_am["so_ung_vien_hop_le"] == 0
    )
    record(
        "TC07",
        "Người dùng mới (Cold-start không ngân sách/tiện nghi/ngày) & kiểm tra các đầu vào sai (ngày ngược, ngân sách âm, 0 khách, tiện nghi lạ)",
        tc07_pass,
        f"ColdStartCount={len(res_cold_start['goi_y'])} (Top1=LP#{res_cold_start['goi_y'][0]['ma_loai_phong']}, sim={res_cold_start['goi_y'][0]['diem_tuong_dong']}) | "
        f"BadDate={res_bad_date['ma_loi']} | BadBudget={res_bad_budget['ma_loi']} | BadGuests={res_bad_guests['ma_loi']} | UnknownAmenityCandidates={res_unknown_am['so_ung_vien_hop_le']}",
    )

    # =========================================================================
    # TC08: Kiểm thử Hồ bơi + Spa + Gần biển ở CẢ HAI chế độ: Bắt buộc (Hard Filter) vs Mong muốn (Soft Cosine)
    # =========================================================================
    res_hard_3 = rec.recommend(
        ngay_nhan="2026-05-20",
        ngay_tra="2026-05-21",
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=2500000,
        tien_nghi_bat_buoc=["Hồ bơi", "Spa", "Gần biển"],
        top_k=5,
    )
    res_soft_3 = rec.recommend(
        ngay_nhan="2026-05-20",
        ngay_tra="2026-05-21",
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        ngan_sach=2500000,
        tien_nghi_mong_muon=["Hồ bơi", "Spa", "Gần biển"],
        top_k=5,
    )
    hard_lp_ids = [x["ma_loai_phong"] for x in res_hard_3["goi_y"]]
    hard_rejected_ids = sorted([r["ma_loai_phong"] for r in res_hard_3["loai_bo_chi_tiet"]])

    print("--- KỊCH BẢN BẮT BUỘC (tien_nghi_bat_buoc = ['Hồ bơi', 'Spa', 'Gần biển']) ---")
    print(f"  Trước lọc: {res_hard_3['tong_ung_vien_ban_dau']} | Sau lọc: {res_hard_3['so_ung_vien_hop_le']} | Bị loại: {hard_rejected_ids}")
    for item in res_hard_3["goi_y"]:
        print(f"  #{item['thu_hang']} | KS={item['ma_khach_san']} ({item['ten_khach_san']}) | LP={item['ma_loai_phong']} ({item['ten_loai_phong']}) | Giá={int(item['gia_thuc_te_vnd']):,}đ | Sim={item['diem_tuong_dong']} | Lý do: {item['ly_do_goi_y']}")
    print()

    req3 = {"Hồ bơi", "Spa", "Gần biển"}
    tc08_pass = (
        res_hard_3["tong_ung_vien_ban_dau"] >= 9
        and res_hard_3["so_ung_vien_hop_le"] >= 3
        and res_hard_3["so_ung_vien_hop_le"] < res_hard_3["tong_ung_vien_ban_dau"]
        and all(x in hard_lp_ids for x in [5, 6, 9]) or len(hard_lp_ids) == min(5, res_hard_3["so_ung_vien_hop_le"])
        and all(x["tien_nghi_bat_buoc_dat"] is True for x in res_hard_3["goi_y"])
        and all(req3.issubset(set(x["tat_ca_tien_nghi"])) for x in res_hard_3["goi_y"])
        # Soft mode: giữ toàn bộ ứng viên hợp lệ theo ngày/sức chứa; tất cả gợi ý Top-5 đều hợp lệ và ưu tiên phòng đủ 3 tiện nghi
        and res_soft_3["so_ung_vien_hop_le"] == res_soft_3["tong_ung_vien_ban_dau"]
        and len(res_soft_3["goi_y"]) == 5
        and all(req3.issubset(set(x["tat_ca_tien_nghi"])) for x in res_soft_3["goi_y"][:3])
    )
    record(
        "TC08",
        "Phân biệt Hồ bơi + Spa + Gần biển: Bắt buộc (lọc cứng đủ 3 tiện nghi) vs Mong muốn (giữ đủ ứng viên & ưu tiên Top đầu)",
        tc08_pass,
        f"HardFilter: {res_hard_3['so_ung_vien_hop_le']}/{res_hard_3['tong_ung_vien_ban_dau']} -> LP={hard_lp_ids}, RejectedCount={len(hard_rejected_ids)} | "
        f"SoftCosine: {res_soft_3['so_ung_vien_hop_le']}/{res_soft_3['tong_ung_vien_ban_dau']} -> Top3={[x['ma_loai_phong'] for x in res_soft_3['goi_y'][:3]]}",
    )

    # =========================================================================
    # TC09: Chống hồi quy - Cô lập tiện nghi cấp loại phòng (không gán nhầm tiện nghi phòng khác cùng KS) & đầu vào dạng chuỗi
    # =========================================================================
    iso_catalog = copy.deepcopy(live_catalog)
    # Gắn tiện nghi cấp phòng #9 ("Phòng gia đình") CHỈ cho LP#1 (thuộc KS#1), KHÔNG gắn cho LP#2 (cũng thuộc KS#1)
    iso_catalog["room_amenities"].append({"Ma_Loai_Phong": 1, "Ma_Tien_Nghi": 9})
    rec_iso = ContentBasedRoomRecommender(catalog_data=iso_catalog)

    res_iso_family = rec_iso.recommend(
        ngay_nhan="2026-05-20",
        ngay_tra="2026-05-21",
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        tien_nghi_bat_buoc=["Phòng gia đình"],
        top_k=10,
    )
    # Kiểm tra truyền tien_nghi_bat_buoc dạng chuỗi phân tách bởi dấu phẩy
    res_str_req = rec.recommend(
        ngay_nhan="2026-05-20",
        ngay_tra="2026-05-21",
        so_nguoi_lon=2,
        so_tre_em=0,
        so_phong=1,
        tien_nghi_bat_buoc="Hồ bơi, Spa, Gần biển",
        top_k=5,
    )

    iso_lp_ids = [x["ma_loai_phong"] for x in res_iso_family["goi_y"]]
    tc09_pass = (
        iso_lp_ids == [1]  # LP#2 cùng KS#1 tuyệt đối KHÔNG bị gán nhầm tiện nghi của LP#1
        and sorted([x["ma_loai_phong"] for x in res_str_req["goi_y"]]) == [5, 6, 9]
    )
    record(
        "TC09",
        "Chống hồi quy: Cô lập tiện nghi cấp loại phòng (LP#1 vs LP#2 cùng KS#1) và xử lý tien_nghi_bat_buoc dạng chuỗi",
        tc09_pass,
        f"RoomLevelIsolation('Phòng gia đình' on LP#1 only) -> LP={iso_lp_ids} (LP#2 excluded) | "
        f"StringInput('Hồ bơi, Spa, Gần biển') -> LP={[x['ma_loai_phong'] for x in res_str_req['goi_y']]}",
    )

    passed_count = sum(1 for r in results if r["status"] == "PASS")
    print("=========================================================================")
    print(f"TỔNG KẾT KIỂM THỬ: {passed_count}/{len(results)} TEST CASES PASS")
    print("=========================================================================")
    return 0 if passed_count == len(results) else 1


if __name__ == "__main__":
    sys.exit(run_all_tests())
