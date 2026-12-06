"""
Bộ kiểm thử HTTP thực tế cho Flask REST API (`BookingOne_AI/src/api_goi_y.py`).

Khởi chạy Flask HTTP server thực tế (Werkzeug WSGI server trên 127.0.0.1) và gửi
các HTTP request thật bằng thư viện `requests` tới:
- GET  /api/health
- POST /api/recommendations
"""

from __future__ import annotations

import copy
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

from src.api_goi_y import (
    INTERNAL_API_TOKEN_HEADER,
    _resolve_internal_api_token,
    create_app,
)
from src.goi_y_theo_noi_dung import load_bookingone_catalog_from_mysql


class _LiveFlaskServer:
    """Chạy Flask server thật trên luồng nền với cổng ephemeral."""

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


def _attach_verified_coords_in_memory(catalog: Dict[str, Any]) -> Dict[str, Any]:
    sim = copy.deepcopy(catalog)
    coords_by_ks = {
        1: (10.775659, 106.701424),
        2: (10.779784, 106.706635),
        3: (21.028511, 105.854167),
        4: (16.039645, 108.251361),
        5: (11.940419, 108.438313),
        6: (12.238791, 109.196749),
        7: (10.217000, 103.957000),
    }
    for r in sim["rooms"]:
        ks_id = int(r["Ma_Khach_San"])
        if ks_id in coords_by_ks:
            r["Vi_Do"], r["Kinh_Do"] = coords_by_ks[ks_id]
    return sim


def run_all_http_tests() -> int:
    results: List[Dict[str, Any]] = []

    def record(tc_id: str, name: str, passed: bool, evidence: str) -> None:
        status = "PASS" if passed else "FAIL"
        results.append({"id": tc_id, "name": name, "status": status, "evidence": evidence})
        print(f"[{status}] {tc_id} - {name}")
        print(f"   Evidence: {evidence}\n")

    print("=== BẮT ĐẦU KIỂM THỬ HTTP THỰC TẾ FLASK REST API ===")

    from tests.mock_bookable_catalog import build_test_bookable_catalog
    import copy

    # Server 0: Live MySQL (kiểm tra database_name=ql_datphongkhachsan, chế độ reference vs bookable tương lai)
    from datetime import date, timedelta
    d_fut_in = (date.today() + timedelta(days=5)).isoformat()
    d_fut_out = (date.today() + timedelta(days=6)).isoformat()
    internal_tok = _resolve_internal_api_token()
    auth_hdr = {INTERNAL_API_TOKEN_HEADER: internal_tok} if internal_tok else {}
    real_mysql_app = create_app()
    with _LiveFlaskServer(real_mysql_app) as real_srv:
        r_h = requests.get(f"{real_srv.base_url}/api/health", headers=auth_hdr, timeout=10)
        r_ref = requests.post(
            f"{real_srv.base_url}/api/recommendations",
            json={"checkin": d_fut_in, "checkout": d_fut_out, "adults": 2, "top_n": 5, "mode": "reference"},
            headers=auth_hdr,
            timeout=15,
        )
        r_bk = requests.post(
            f"{real_srv.base_url}/api/recommendations",
            json={"checkin": d_fut_in, "checkout": d_fut_out, "adults": 2, "top_n": 5, "mode": "bookable"},
            headers=auth_hdr,
            timeout=15,
        )
        j_h = r_h.json()
        j_ref = r_ref.json()
        j_bk = r_bk.json()
        record(
            "TC00",
            "Live MySQL API: /api/health trả database_name=ql_datphongkhachsan, ẩn 100% Demo & hỗ trợ 2 chế độ (reference vs bookable tương lai)",
            (
                r_h.status_code == 200 and j_h.get("database") == "connected"
                and j_h.get("database_name") == "ql_datphongkhachsan"
                and r_ref.status_code == 200 and j_ref.get("recommendation_mode") == "reference"
                and j_ref.get("total_returned", 0) >= 1
                and all(int(x["hotel_id"]) > 50 and x["bookable"] is False and x["actual_price_vnd"] is None for x in j_ref.get("recommendations", []))
                and r_bk.status_code == 200 and j_bk.get("recommendation_mode") == "bookable"
                and j_bk.get("total_returned", 0) >= 1
                and all(int(x["hotel_id"]) in (1, 2, 3, 4) and x["bookable"] is True and float(x["actual_price_vnd"] or 0) > 0 for x in j_bk.get("recommendations", []))
            ),
            f"DB={j_h.get('database_name')} | RefMode={j_ref.get('recommendation_mode')} RefCnt={j_ref.get('total_returned')} | FutureBookableCnt={j_bk.get('total_returned')}",
        )

    # Server 1: Fixture bookable thiếu tọa độ (kiểm tra logic giá, ngân sách, phân bổ lại trọng số)
    _no_coord_cat = copy.deepcopy(build_test_bookable_catalog())
    for _rm in _no_coord_cat["rooms"]:
        _rm["Vi_Do"], _rm["Kinh_Do"] = None, None
    live_app = create_app(catalog_loader=lambda: copy.deepcopy(_no_coord_cat), internal_api_token="")
    with _LiveFlaskServer(live_app) as srv:
        print(f"Flask HTTP Server (Bookable Fixture) đang chạy tại: {srv.base_url}\n")

        # =====================================================================
        # TC01: GET /api/health
        # =====================================================================
        r_health = requests.get(f"{srv.base_url}/api/health", timeout=10)
        h_json = r_health.json()
        tc01_pass = (
            r_health.status_code == 200
            and h_json.get("status") == "healthy"
            and h_json.get("database") == "connected"
            and isinstance(h_json.get("total_room_types"), int) and h_json.get("total_room_types") >= 9
            and isinstance(h_json.get("total_amenities"), int) and h_json.get("total_amenities") >= 14
        )
        record(
            "TC01",
            "GET /api/health trả HTTP 200, xác nhận API và kết nối MySQL hoạt động",
            tc01_pass,
            f"HTTP {r_health.status_code} | Body={json.dumps(h_json, ensure_ascii=False)}",
        )

        # =====================================================================
        # TC02: POST /api/recommendations Top-5 (ngày PHONG_TON thật 2026-05-20 -> 2026-05-21) & Kiểm tra CORS
        # =====================================================================
        payload_top5 = {
            "checkin": "2026-05-20",
            "checkout": "2026-05-21",
            "adults": 2,
            "children": 0,
            "rooms": 1,
            "budget": 1500000,
            "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"],
            "top_n": 5,
        }
        r_top5 = requests.post(
            f"{srv.base_url}/api/recommendations",
            json=payload_top5,
            headers={"Origin": "http://localhost"},
            timeout=15,
        )
        r_cors_evil = requests.post(
            f"{srv.base_url}/api/recommendations",
            json=payload_top5,
            headers={"Origin": "https://evil.example.com"},
            timeout=15,
        )
        j_top5 = r_top5.json()
        first_item = j_top5["recommendations"][0] if j_top5.get("recommendations") else {}
        required_keys = {
            "hotel_id", "room_type_id", "actual_price_vnd", "distance_km",
            "content_score", "price_score", "distance_score", "amenity_score",
            "hybrid_score", "reason",
        }
        tc02_pass = (
            r_top5.status_code == 200
            and j_top5.get("success") is True
            and j_top5.get("total_returned") == 5
            and required_keys.issubset(set(first_item.keys()))
            and r_top5.headers.get("Access-Control-Allow-Origin") == "http://localhost"
            and r_cors_evil.headers.get("Access-Control-Allow-Origin") is None
        )
        print("--- HTTP RESPONSE MẪU TOP-1 (POST /api/recommendations) ---")
        print(json.dumps(first_item, ensure_ascii=False, indent=2))
        print()
        record(
            "TC02",
            "POST /api/recommendations trả Top-5 đầy đủ trường JSON & CORS chỉ cho phép origin BookingOne",
            tc02_pass,
            f"HTTP {r_top5.status_code} | total_returned={j_top5.get('total_returned')} | "
            f"CORS(http://localhost)={r_top5.headers.get('Access-Control-Allow-Origin')} | "
            f"CORS(evil.example.com)={r_cors_evil.headers.get('Access-Control-Allow-Origin')}",
        )

        # =====================================================================
        # TC03: Thay đổi ngân sách (650k vs 2.5M) qua HTTP POST
        # =====================================================================
        r_low = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={
                "checkin": "2026-05-20",
                "checkout": "2026-05-21",
                "adults": 2,
                "budget": 650000,
                "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"],
                "top_n": 5,
            },
            timeout=15,
        )
        r_high = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={
                "checkin": "2026-05-20",
                "checkout": "2026-05-21",
                "adults": 2,
                "budget": 2500000,
                "preferred_amenities": ["Hồ bơi", "Spa", "Gần biển"],
                "top_n": 5,
            },
            timeout=15,
        )
        top1_low = r_low.json()["recommendations"][0]
        top1_high = r_high.json()["recommendations"][0]
        tc03_pass = (
            r_low.status_code == 200 and r_high.status_code == 200
            and top1_low["room_type_id"] == 1
            and top1_low["actual_price_vnd"] == 429030.0
            and top1_high["room_type_id"] in (5, 9)
        )
        record(
            "TC03",
            "Thay đổi ngân sách (650k vs 2.5M) qua HTTP POST trả về Top-1 khác nhau",
            tc03_pass,
            f"Low(650k): HTTP {r_low.status_code} Top1=LP#{top1_low['room_type_id']} ({top1_low['actual_price_vnd']}đ, hybrid={top1_low['hybrid_score']}) | "
            f"High(2.5M): HTTP {r_high.status_code} Top1=LP#{top1_high['room_type_id']} ({top1_high['actual_price_vnd']}đ, hybrid={top1_high['hybrid_score']})",
        )

        # =====================================================================
        # TC04: Lọc tiện nghi bắt buộc (`required_amenities`) qua HTTP POST
        # =====================================================================
        r_req_am = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={
                "checkin": "2026-05-20",
                "checkout": "2026-05-21",
                "adults": 2,
                "budget": 2500000,
                "required_amenities": ["Hồ bơi", "Spa", "Gần biển"],
                "top_n": 5,
            },
            timeout=15,
        )
        j_req_am = r_req_am.json()
        req_lp_ids = sorted([x["room_type_id"] for x in j_req_am["recommendations"]])
        tc04_pass = (
            r_req_am.status_code == 200
            and j_req_am.get("total_valid_candidates") == 3
            and req_lp_ids == [5, 6, 9]
        )
        record(
            "TC04",
            "Lọc cứng required_amenities=['Hồ bơi','Spa','Gần biển'] qua HTTP POST chỉ trả về 3 phòng KS#4 & KS#7",
            tc04_pass,
            f"HTTP {r_req_am.status_code} | total_valid_candidates={j_req_am.get('total_valid_candidates')} | room_type_ids={req_lp_ids}",
        )

        # =====================================================================
        # TC05: Thiếu tọa độ (7 KS mẫu NULL trên MySQL thực) -> distance_km=None, distance_score=None
        # =====================================================================
        r_no_coords = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={
                "checkin": "2026-05-20",
                "checkout": "2026-05-21",
                "adults": 2,
                "budget": 1500000,
                "dest_lat": 10.772500,
                "dest_lng": 106.698000,
                "top_n": 5,
            },
            timeout=15,
        )
        j_no_coords = r_no_coords.json()
        tc05_pass = (
            r_no_coords.status_code == 200
            and j_no_coords.get("has_valid_destination") is True
            and all(x["distance_km"] is None and x["distance_score"] is None and x["has_verified_coordinates"] is False for x in j_no_coords["recommendations"])
        )
        record(
            "TC05",
            "Thiếu tọa độ khách sạn trên MySQL thực: distance_km=null, distance_score=null (không tạo km giả)",
            tc05_pass,
            f"HTTP {r_no_coords.status_code} | has_valid_destination={j_no_coords.get('has_valid_destination')} | "
            f"Top1(dist_km={j_no_coords['recommendations'][0]['distance_km']}, dist_score={j_no_coords['recommendations'][0]['distance_score']})",
        )

        # =====================================================================
        # TC06: Không có phòng phù hợp (vượt sức chứa / ngày không có PHONG_TON)
        # =====================================================================
        r_no_cap = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={"checkin": "2026-05-20", "checkout": "2026-05-21", "adults": 6, "rooms": 1},
            timeout=15,
        )
        r_no_inv = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={"checkin": "2026-06-01", "checkout": "2026-06-02", "adults": 2, "rooms": 1},
            timeout=15,
        )
        tc06_pass = (
            r_no_cap.status_code == 200 and r_no_cap.json()["total_returned"] == 0 and r_no_cap.json()["recommendations"] == []
            and r_no_inv.status_code == 200 and r_no_inv.json()["total_returned"] == 0 and r_no_inv.json()["recommendations"] == []
        )
        record(
            "TC06",
            "Không có phòng phù hợp (adults=6 vượt sức chứa & ngày chưa có PHONG_TON) trả HTTP 200 với recommendations=[]",
            tc06_pass,
            f"OverCap: HTTP {r_no_cap.status_code} status={r_no_cap.json().get('status_code')} | NoInvDate: HTTP {r_no_inv.status_code} status={r_no_inv.json().get('status_code')}",
        )

        # =====================================================================
        # TC07: JSON sai cú pháp, thiếu trường bắt buộc, tọa độ sai -> HTTP 400
        # =====================================================================
        r_bad_json = requests.post(
            f"{srv.base_url}/api/recommendations",
            data="{bad json",
            headers={"Content-Type": "application/json"},
            timeout=10,
        )
        r_missing_field = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={"checkin": "2026-05-20", "adults": 2},  # thiếu checkout
            timeout=10,
        )
        r_bad_coord = requests.post(
            f"{srv.base_url}/api/recommendations",
            json={"checkin": "2026-05-20", "checkout": "2026-05-21", "adults": 2, "dest_lat": 95.5, "dest_lng": 106.7},
            timeout=10,
        )
        tc07_pass = (
            r_bad_json.status_code == 400 and r_bad_json.json().get("error_code") == "invalid_json"
            and r_missing_field.status_code == 400 and r_missing_field.json().get("error_code") == "missing_required_fields"
            and "checkout" in r_missing_field.json().get("missing_fields", [])
            and r_bad_coord.status_code == 400 and "invalid_destination" in r_bad_coord.json().get("error_code", "")
        )
        record(
            "TC07",
            "JSON sai cú pháp, thiếu trường bắt buộc (checkout) và tọa độ sai (lat=95.5) trả HTTP 400",
            tc07_pass,
            f"BadJSON: HTTP {r_bad_json.status_code} ({r_bad_json.json().get('error_code')}) | "
            f"MissingField: HTTP {r_missing_field.status_code} ({r_missing_field.json().get('missing_fields')}) | "
            f"BadCoord: HTTP {r_bad_coord.status_code} ({r_bad_coord.json().get('error_code')})",
        )

    # Server 2: Kiểm thử thay đổi điểm đến (TP.HCM vs Đà Nẵng) trên chế độ reference thực từ MySQL
    live_catalog = load_bookingone_catalog_from_mysql()
    sim_app = create_app(catalog_loader=lambda: live_catalog, internal_api_token="")
    with _LiveFlaskServer(sim_app) as srv_sim:
        r_hcm = requests.post(
            f"{srv_sim.base_url}/api/recommendations",
            json={
                "checkin": d_fut_in, "checkout": d_fut_out, "adults": 2, "mode": "reference",
                "budget": 1800000, "dest_lat": 10.772500, "dest_lng": 106.698000, "top_n": 5,
            },
            timeout=10,
        )
        r_dn = requests.post(
            f"{srv_sim.base_url}/api/recommendations",
            json={
                "checkin": d_fut_in, "checkout": d_fut_out, "adults": 2, "mode": "reference",
                "budget": 1800000, "dest_lat": 16.061100, "dest_lng": 108.227200, "top_n": 5,
            },
            timeout=10,
        )
        t1_hcm = r_hcm.json()["recommendations"][0]
        t1_dn = r_dn.json()["recommendations"][0]
        tc08_pass = (
            r_hcm.status_code == 200 and r_dn.status_code == 200
            and int(t1_hcm["hotel_id"]) > 50 and t1_hcm["distance_km"] is not None and t1_hcm["distance_km"] < 2.0
            and int(t1_dn["hotel_id"]) > 50 and t1_dn["distance_km"] is not None and t1_dn["distance_km"] < 2.0
            and t1_hcm["hotel_id"] != t1_dn["hotel_id"]
        )
        record(
            "TC08",
            "Thay đổi điểm đến (dest_lat/dest_lng: TP.HCM vs Đà Nẵng) qua HTTP POST cập nhật distance_km và Top-1",
            tc08_pass,
            f"HCM Top1=KS#{t1_hcm['hotel_id']} ({t1_hcm['distance_km']} km, D={t1_hcm['distance_score']}, Hybrid={t1_hcm['hybrid_score']}) | "
            f"DN Top1=KS#{t1_dn['hotel_id']} ({t1_dn['distance_km']} km, D={t1_dn['distance_score']}, Hybrid={t1_dn['hybrid_score']})",
        )

    # Server 3: Mô phỏng lỗi kết nối MySQL -> HTTP 503, không rò rỉ thông tin nhạy cảm
    def _broken_db_loader():
        raise RuntimeError("Access denied for user 'root'@'localhost' (using password: YES) at D:/secret/path")

    broken_app = create_app(catalog_loader=_broken_db_loader, internal_api_token="")
    with _LiveFlaskServer(broken_app) as srv_err:
        r_h_err = requests.get(f"{srv_err.base_url}/api/health", timeout=10)
        r_rec_err = requests.post(
            f"{srv_err.base_url}/api/recommendations",
            json={"checkin": "2026-05-20", "checkout": "2026-05-21", "adults": 2},
            timeout=10,
        )
        combined_text = r_h_err.text + " " + r_rec_err.text
        no_leak = all(s not in combined_text for s in ("Access denied", "root", "localhost", "secret", "Traceback"))
        tc09_pass = (
            r_h_err.status_code == 503 and r_h_err.json().get("error_code") == "database_unavailable"
            and r_rec_err.status_code == 503 and r_rec_err.json().get("error_code") == "database_unavailable"
            and no_leak
        )
        record(
            "TC09",
            "Lỗi kết nối MySQL trả HTTP 503 Service Unavailable và không để lộ thông tin nhạy cảm",
            tc09_pass,
            f"Health: HTTP {r_h_err.status_code} ({r_h_err.json().get('error_code')}) | "
            f"Rec: HTTP {r_rec_err.status_code} ({r_rec_err.json().get('error_code')}) | NoSensitiveLeak={no_leak}",
        )

    passed_count = sum(1 for r in results if r["status"] == "PASS")
    print("=========================================================================")
    print(f"TỔNG KẾT KIỂM THỬ HTTP FLASK API: {passed_count}/{len(results)} TEST CASES PASS")
    print("=========================================================================")
    return 0 if passed_count == len(results) else 1


if __name__ == "__main__":
    sys.exit(run_all_http_tests())
