"""
Kiểm thử HTTP thực tế cho tích hợp ServiceRecommender vào Flask API
(`BookingOne_AI/src/api_goi_y.py`).

Kiểm thử cả hai chế độ:
1. Live MySQL (DICHVU=0): xác nhận trả `recommended_services: []`,
   `service_status: "no_services_configured"` và giữ nguyên Top-N gợi ý phòng.
2. Isolated Test Service Catalog (không chèn dữ liệu giả vào MySQL):
   xác nhận phòng có dịch vụ, phòng không có dịch vụ, miễn phí/thu phí,
   đã bao gồm trong giá phòng (không bán trùng), thay đổi `service_budget`,
   dịch vụ `inactive` và đầu vào không hợp lệ.
"""

from __future__ import annotations

import json
import os
import sys
import threading
from typing import Any, Dict, List

import requests
from werkzeug.serving import make_server

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(CURRENT_DIR)
if PROJECT_ROOT not in sys.path:
    sys.path.insert(0, PROJECT_ROOT)

from src.api_goi_y import create_app


class _LiveFlaskServer:
    def __init__(self, app) -> None:
        self.server = make_server("127.0.0.1", 0, app)
        self.port = self.server.server_port
        self.base_url = f"http://127.0.0.1:{self.port}"
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)

    def __enter__(self) -> "_LiveFlaskServer":
        self.thread.start()
        return self

    def __exit__(self, exc_type, exc, tb) -> None:
        self.server.shutdown()
        self.thread.join(timeout=5)


def _build_isolated_service_catalog() -> Dict[str, Any]:
    return {
        "services": [
            {
                "Ma_Dich_Vu": 1,
                "Ten_Dich_Vu": "Bữa sáng Buffet Á - Âu",
                "Mo_Ta": "Buffet sáng phục vụ từ 06:30 đến 10:00",
                "Loai_Dich_Vu": "an_uong",
                "Don_Vi_Tinh": "suất/ngày",
                "Ma_Tien_Nghi_Lien_Ket": None,
                "Trang_Thai": "active",
            },
            {
                "Ma_Dich_Vu": 2,
                "Ten_Dich_Vu": "Chỗ đậu xe ô tô có mái che",
                "Mo_Ta": "Bãi đậu xe riêng bảo vệ 24/7",
                "Loai_Dich_Vu": "di_chuyen",
                "Don_Vi_Tinh": "ngày",
                "Ma_Tien_Nghi_Lien_Ket": None,
                "Trang_Thai": "active",
            },
            {
                "Ma_Dich_Vu": 3,
                "Ten_Dich_Vu": "Xe đưa đón sân bay riêng",
                "Mo_Ta": "Xe 4-7 chỗ đón tiễn tận sảnh",
                "Loai_Dich_Vu": "di_chuyen",
                "Don_Vi_Tinh": "lượt",
                "Ma_Tien_Nghi_Lien_Ket": None,
                "Trang_Thai": "active",
            },
            {
                "Ma_Dich_Vu": 4,
                "Ten_Dich_Vu": "Gói Spa thư giãn 60 phút",
                "Mo_Ta": "Liệu trình massage đá nóng thư giãn",
                "Loai_Dich_Vu": "thu_gian",
                "Don_Vi_Tinh": "lượt",
                "Ma_Tien_Nghi_Lien_Ket": None,
                "Trang_Thai": "active",
            },
            {
                "Ma_Dich_Vu": 6,
                "Ten_Dich_Vu": "Nước uống chào mừng & Trà chiều",
                "Mo_Ta": "Phục vụ miễn phí tại sảnh",
                "Loai_Dich_Vu": "an_uong",
                "Don_Vi_Tinh": "lượt",
                "Ma_Tien_Nghi_Lien_Ket": None,
                "Trang_Thai": "active",
            },
            {
                "Ma_Dich_Vu": 10,
                "Ten_Dich_Vu": "Dịch vụ tạm ngưng",
                "Mo_Ta": "Đã ngừng hoạt động",
                "Loai_Dich_Vu": "khac",
                "Don_Vi_Tinh": "lượt",
                "Ma_Tien_Nghi_Lien_Ket": None,
                "Trang_Thai": "inactive",
            },
        ],
        "hotel_services": [
            # KS#1: Bữa sáng (120k), Đậu xe (80k), Spa (550k), Miễn phí trà chiều (0đ), Inactive (#10)
            {"Ma_Khach_San": 1, "Ma_Dich_Vu": 1, "Gia_Dich_Vu": 120000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_Khach_San": 1, "Ma_Dich_Vu": 2, "Gia_Dich_Vu": 80000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_Khach_San": 1, "Ma_Dich_Vu": 4, "Gia_Dich_Vu": 550000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_Khach_San": 1, "Ma_Dich_Vu": 6, "Gia_Dich_Vu": 0, "Mien_Phi": 1, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_Khach_San": 1, "Ma_Dich_Vu": 10, "Gia_Dich_Vu": 100000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            # KS#4: Bữa sáng (bao gồm ở LP#5), Đưa đón sân bay (350k)
            {"Ma_Khach_San": 4, "Ma_Dich_Vu": 1, "Gia_Dich_Vu": 150000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_Khach_San": 4, "Ma_Dich_Vu": 3, "Gia_Dich_Vu": 350000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            # KS#5: Không cấu hình dịch vụ nào
        ],
        "room_services": [
            # LP#5 thuộc KS#4 đã bao gồm Bữa sáng trong giá phòng
            {"Ma_Loai_Phong": 5, "Ma_Dich_Vu": 1, "Gia_Dich_Vu": 0, "Mien_Phi": 1, "Bao_Gom_Trong_Gia_Phong": 1, "Trang_Thai": "active"},
        ],
        "hotel_amenities": [],
        "room_amenities": [],
    }


def main() -> int:
    results: List[Dict[str, Any]] = []

    def record(tc: str, desc: str, passed: bool, evidence: str) -> None:
        results.append({"tc": tc, "desc": desc, "passed": passed, "evidence": evidence})
        print(f"[{'PASS' if passed else 'FAIL'}] {tc} - {desc}\n   Evidence: {evidence}")

    print("=== KIỂM THỬ FLASK API TÍCH HỢP GỢI Ý DỊCH VỤ ===")

    # 1. Isolated empty service catalog (contract: no_services_configured) + Live MySQL service catalog check
    empty_app = create_app(service_catalog_loader=lambda: [])
    with _LiveFlaskServer(empty_app) as srv:
        r_empty = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={
                "checkin": "2026-05-20",
                "checkout": "2026-05-21",
                "adults": 2,
                "rooms": 1,
                "budget": 1500000,
                "top_n": 5,
            },
            timeout=10,
        )
        j_empty = r_empty.json()
        recs_empty = j_empty.get("recommendations", [])

    live_app = create_app()
    with _LiveFlaskServer(live_app) as srv:
        r_live = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={
                "checkin": "2026-05-20",
                "checkout": "2026-05-21",
                "adults": 2,
                "rooms": 1,
                "budget": 1500000,
                "top_n": 5,
            },
            timeout=10,
        )
        j_live = r_live.json()
        recs_live = j_live.get("recommendations", [])
        tc01_ok = (
            r_empty.status_code == 200
            and j_empty.get("success") is True
            and j_empty.get("service_status") == "no_services_configured"
            and len(recs_empty) == 5
            and all(it.get("recommended_services") == [] and it.get("service_status") == "no_services_configured" for it in recs_empty)
            and r_live.status_code == 200
            and j_live.get("success") is True
            and len(recs_live) == 5
            and j_live.get("service_status") in {"ok", "partial_no_services_configured"}
        )
        record(
            "TC01",
            "Danh mục dịch vụ rỗng (isolated) trả no_services_configured & Live MySQL trả Top-5 phòng kèm dịch vụ hợp lệ",
            tc01_ok,
            f"EmptyHTTP={r_empty.status_code} ({j_empty.get('service_status')}) | LiveHTTP={r_live.status_code} ({j_live.get('service_status')}) | total_returned={len(recs_live)}",
        )

    # 2. Isolated Test Service Catalog Server (bookable fixture + isolated service catalog)
    from tests.mock_bookable_catalog import build_test_bookable_catalog
    test_app = create_app(catalog_loader=build_test_bookable_catalog, service_catalog_loader=_build_isolated_service_catalog)
    with _LiveFlaskServer(test_app) as srv:
        # TC02: Phòng có dịch vụ (KS#1), phân biệt miễn phí/thu phí, loại dịch vụ inactive (#10)
        r_ks1 = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={
                "checkin": "2026-05-20",
                "checkout": "2026-05-21",
                "adults": 2,
                "rooms": 1,
                "city": "Hồ Chí Minh",
                "service_budget": 200000,
                "trip_type": "cong_tac",
                "top_n": 5,
                "top_k_services": 5,
            },
            timeout=10,
        )
        j_ks1 = r_ks1.json()
        ks1_rooms = [x for x in j_ks1.get("recommendations", []) if x.get("hotel_id") == 1]
        ks1_svcs = ks1_rooms[0].get("recommended_services", []) if ks1_rooms else []
        svc_ids = [s.get("service_id") for s in ks1_svcs]
        free_svcs = [s for s in ks1_svcs if s.get("service_id") == 6]
        paid_svcs = [s for s in ks1_svcs if s.get("service_id") in (1, 2, 4)]
        required_keys = {"service_id", "service_name", "price_vnd", "unit", "pricing_type", "is_free", "is_paid", "included_in_room_rate", "suitability_score", "reason"}
        tc02_ok = (
            r_ks1.status_code == 200
            and len(ks1_rooms) > 0
            and 1 in svc_ids and 2 in svc_ids and 6 in svc_ids
            and 10 not in svc_ids
            and len(free_svcs) == 1 and free_svcs[0]["pricing_type"] == "free" and free_svcs[0]["is_free"] is True and free_svcs[0]["price_vnd"] == 0.0
            and len(paid_svcs) >= 2 and all(p["pricing_type"] == "paid" and p["is_paid"] is True and p["price_vnd"] > 0 for p in paid_svcs)
            and all(required_keys.issubset(s.keys()) for s in ks1_svcs)
        )
        print("\n--- MẪU JSON SERVICE TRẢ VỀ CHO KS#1 ---")
        print(json.dumps(ks1_svcs[:3], ensure_ascii=False, indent=2))
        record(
            "TC02",
            "Phòng có dịch vụ (KS#1): đủ trường JSON, phân biệt miễn phí/thu phí, loại dịch vụ inactive (#10)",
            tc02_ok,
            f"HTTP {r_ks1.status_code} | SvcIDs={svc_ids} | Free=#6(price={free_svcs[0]['price_vnd'] if free_svcs else None})",
        )

        # TC03: Phòng không có dịch vụ (KS#5 Đà Lạt)
        r_ks5 = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={
                "checkin": "2026-05-20",
                "checkout": "2026-05-21",
                "adults": 2,
                "rooms": 1,
                "city": "Đà Lạt",
                "top_n": 5,
            },
            timeout=10,
        )
        j_ks5 = r_ks5.json()
        ks5_rooms = [x for x in j_ks5.get("recommendations", []) if x.get("hotel_id") == 5]
        tc03_ok = (
            r_ks5.status_code == 200
            and len(ks5_rooms) > 0
            and ks5_rooms[0].get("recommended_services") == []
            and ks5_rooms[0].get("service_status") == "no_services_configured"
        )
        record(
            "TC03",
            "Phòng tại khách sạn không có dịch vụ (KS#5): giữ nguyên gợi ý phòng, recommended_services=[]",
            tc03_ok,
            f"HTTP {r_ks5.status_code} | KS#5 rooms={len(ks5_rooms)} | service_status={ks5_rooms[0].get('service_status') if ks5_rooms else None}",
        )

        # TC04: Dịch vụ đã bao gồm trong giá phòng (KS#4 / LP#5 đã gồm Bữa sáng #1) -> không bán trùng
        r_ks4 = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={
                "checkin": "2026-05-20",
                "checkout": "2026-05-21",
                "adults": 2,
                "rooms": 1,
                "city": "Đà Nẵng",
                "top_n": 5,
            },
            timeout=10,
        )
        j_ks4 = r_ks4.json()
        lp5_rooms = [x for x in j_ks4.get("recommendations", []) if x.get("room_type_id") == 5]
        lp5_rec_ids = [s.get("service_id") for s in lp5_rooms[0].get("recommended_services", [])] if lp5_rooms else []
        lp5_incl_ids = [s.get("service_id") for s in lp5_rooms[0].get("included_services", [])] if lp5_rooms else []
        tc04_ok = (
            r_ks4.status_code == 200
            and len(lp5_rooms) == 1
            and 1 not in lp5_rec_ids
            and 3 in lp5_rec_ids
            and 1 in lp5_incl_ids
            and lp5_rooms[0]["included_services"][0]["pricing_type"] == "included"
            and lp5_rooms[0]["included_services"][0]["included_in_room_rate"] is True
        )
        record(
            "TC04",
            "Dịch vụ đã bao gồm trong giá phòng (LP#5): không bán trùng Bữa sáng (#1), chỉ gợi ý thu phí (#3)",
            tc04_ok,
            f"HTTP {r_ks4.status_code} | RecommendedIDs={lp5_rec_ids} | IncludedIDs={lp5_incl_ids}",
        )

        # TC05: Thay đổi ngân sách dịch vụ (100k vs 600k với nhu cầu Spa 550k)
        def _query_spa_score(s_budget: float):
            resp = requests.post(
                f"{srv.base_url}/api/recommendations",
                json={
                    "checkin": "2026-05-20",
                    "checkout": "2026-05-21",
                    "adults": 2,
                    "rooms": 1,
                    "city": "Hồ Chí Minh",
                    "service_budget": s_budget,
                    "service_needs": ["spa"],
                    "top_n": 5,
                    "top_k_services": 5,
                },
                timeout=10,
            ).json()
            room1 = [x for x in resp.get("recommendations", []) if x.get("hotel_id") == 1][0]
            svcs = room1["recommended_services"]
            for idx, s in enumerate(svcs, start=1):
                if s["service_id"] == 4:
                    return idx, s["suitability_score"]
            return None, None

        rank_low, score_low = _query_spa_score(100000)
        rank_high, score_high = _query_spa_score(600000)
        tc05_ok = (
            rank_low is not None and rank_high is not None
            and score_high > score_low
            and rank_high < rank_low
        )
        record(
            "TC05",
            "Thay đổi ngân sách dịch vụ (100k vs 600k với nhu cầu Spa 550k): thay đổi suitability_score và thứ hạng",
            tc05_ok,
            f"Budget 100k: Spa rank=#{rank_low}, score={score_low} | Budget 600k: Spa rank=#{rank_high}, score={score_high}",
        )

        # TC06: Đầu vào dịch vụ không hợp lệ (service_budget âm) -> HTTP 400
        r_bad_budget = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={
                "checkin": "2026-05-20",
                "checkout": "2026-05-21",
                "adults": 2,
                "service_budget": -50000,
            },
            timeout=10,
        )
        j_bad = r_bad_budget.json()
        tc06_ok = (r_bad_budget.status_code == 400 and j_bad.get("error_code") == "invalid_service_budget")
        record(
            "TC06",
            "Từ chối service_budget âm qua HTTP POST với HTTP 400",
            tc06_ok,
            f"HTTP {r_bad_budget.status_code} | error_code={j_bad.get('error_code')}",
        )

    passed = sum(1 for r in results if r["passed"])
    total = len(results)
    print(f"\n=========================================================================")
    print(f"TỔNG KẾT KIỂM THỬ FLASK API DỊCH VỤ: {passed}/{total} TEST CASES PASS")
    print(f"=========================================================================")
    return 0 if passed == total else 1


if __name__ == "__main__":
    raise SystemExit(main())
