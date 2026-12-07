"""
Bộ kiểm thử pytest chính thức BC161 cho BookingOne_AI trên CSDL chính `ql_datphongkhachsan`.

Kiểm tra toàn diện:
1. Flask REST API routing (không còn duplicate `/api/service-recommendations`), `/api/health` trả
   `database_name == "ql_datphongkhachsan"` trực tiếp từ `SELECT DATABASE()`, lỗi `400/404/405/422/503`.
2. Đồng bộ ngược PHP <-> Flask (`score` + `suitability_score`, anti-double-charge dịch vụ bao gồm).
3. Hybrid Ranking 4 trọng số `0.40 / 0.25 / 0.20 / 0.15` & phân bổ lại trọng số khi thiếu tọa độ/giá.
4. Parity điều kiện đặt phòng với PHP (`dat-phong.php`, `price-functions.php`, `inventory-functions.php`,
   `deposit-policy-functions.php`): loại trừ `legacy_seed`, `An_Danh_Muc_Chinh = 1`, ngày quá khứ,
   chính sách đặt cọc chưa xác minh, và gắn nhãn rõ `reference_consultation_only` cho khách sạn tham khảo.
5. Xử lý trung thực lệch thang đánh giá 1-5 vs 1-10 và bộ đếm `943` cũ trên KS #1..#4 (không bịa đánh giá).
6. Haversine straight-line distance (`R = 6371.0 km`), kiểm tra biên và từ chối tọa độ lỗi.
7. Bộ lọc Demo `An_Danh_Muc_Chinh = 1` và chống ảo giác lịch giá phẳng 540 dòng trong `xay_dung_du_lieu_gia_vnd.py`
   (giữ nguyên `CHUA_DU_DU_LIEU`, không hạ ngưỡng).
8. Kiểm định tính tái lập & phạm vi học thuật EUR của mô hình Random Forest / HistGradientBoosting Kaggle.
"""

from __future__ import annotations

import copy
import json
import math
import os
import sys
from datetime import date, timedelta
from pathlib import Path
from typing import Any, Dict

import pandas as pd
import pytest

PROJECT_ROOT = Path(__file__).resolve().parents[1]
if str(PROJECT_ROOT) not in sys.path:
    sys.path.insert(0, str(PROJECT_ROOT))

from src.api_goi_y import _resolve_internal_api_token, create_app
from src.goi_y_dich_vu import ServiceRecommender, load_service_catalog_from_mysql
from src.goi_y_ket_hop import (
    DEFAULT_HYBRID_WEIGHTS,
    HybridRoomRecommender,
    validate_and_normalize_weights,
)
from src.goi_y_theo_noi_dung import (
    ContentBasedRoomRecommender,
    load_bookingone_catalog_from_mysql,
)
from src.tinh_khoang_cach import (
    BAN_KINH_TRAI_DAT_KM,
    HaversineDistanceCalculator,
    kiem_tra_toa_do,
    tinh_khoang_cach_haversine,
)
from src.xay_dung_du_lieu_gia_vnd import (
    MIN_RECOMMENDED_DATES,
    MIN_RECOMMENDED_HOTELS,
    MIN_RECOMMENDED_REAL_PAID_BOOKINGS,
    MIN_RECOMMENDED_SAMPLES,
    audit_dataset_quality,
    build_vnd_price_dataset,
    fetch_raw_price_sources_from_mysql,
)
from tests.mock_bookable_catalog import build_test_bookable_catalog


def _future_dates(offset_days: int = 5, nights: int = 2) -> tuple[str, str]:
    ci = (date.today() + timedelta(days=offset_days)).isoformat()
    co = (date.today() + timedelta(days=offset_days + nights)).isoformat()
    return ci, co


def _mock_service_catalog() -> Dict[str, Any]:
    return {
        "database_name": "mock_unit_test",
        "services": [
            {"Ma_Dich_Vu": 1, "Ten_Dich_Vu": "Bữa sáng Buffet", "Mo_Ta": "Buffet sáng 06:30-10:00", "Loai_Dich_Vu": "an_uong", "Don_Vi_Tinh": "suất/ngày", "Ma_Tien_Nghi_Lien_Ket": 8, "Trang_Thai": "active"},
            {"Ma_Dich_Vu": 2, "Ten_Dich_Vu": "Chỗ đậu xe có mái che", "Mo_Ta": "Bãi đậu xe 24/7", "Loai_Dich_Vu": "di_chuyen", "Don_Vi_Tinh": "ngày", "Ma_Tien_Nghi_Lien_Ket": 3, "Trang_Thai": "active"},
            {"Ma_Dich_Vu": 3, "Ten_Dich_Vu": "Xe đưa đón sân bay", "Mo_Ta": "Xe 4-7 chỗ đón tận sảnh", "Loai_Dich_Vu": "di_chuyen", "Don_Vi_Tinh": "lượt", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active"},
            {"Ma_Dich_Vu": 4, "Ten_Dich_Vu": "Spa thư giãn 60 phút", "Mo_Ta": "Massage đá nóng", "Loai_Dich_Vu": "thu_gian", "Don_Vi_Tinh": "lượt", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "active"},
            {"Ma_Dich_Vu": 5, "Ten_Dich_Vu": "Dịch vụ tạm ngưng", "Mo_Ta": "Đã tắt", "Loai_Dich_Vu": "khac", "Don_Vi_Tinh": "lượt", "Ma_Tien_Nghi_Lien_Ket": None, "Trang_Thai": "inactive"},
        ],
        "hotel_services": [
            {"Ma_KS_Dich_Vu": 1, "Ma_Khach_San": 1, "Ma_Dich_Vu": 1, "Gia_Dich_Vu": 150000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 2, "Ma_Khach_San": 1, "Ma_Dich_Vu": 2, "Gia_Dich_Vu": 80000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 3, "Ma_Khach_San": 1, "Ma_Dich_Vu": 3, "Gia_Dich_Vu": 350000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 4, "Ma_Khach_San": 1, "Ma_Dich_Vu": 4, "Gia_Dich_Vu": 550000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 5, "Ma_Khach_San": 1, "Ma_Dich_Vu": 5, "Gia_Dich_Vu": 100000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            # KS #2 chỉ có đưa đón sân bay + bữa sáng đã bao gồm qua tiện nghi liên kết (Ma_Tien_Nghi=8)
            {"Ma_KS_Dich_Vu": 6, "Ma_Khach_San": 2, "Ma_Dich_Vu": 1, "Gia_Dich_Vu": 180000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
            {"Ma_KS_Dich_Vu": 7, "Ma_Khach_San": 2, "Ma_Dich_Vu": 3, "Gia_Dich_Vu": 400000, "Mien_Phi": 0, "Bao_Gom_Trong_Gia_Phong": 0, "Ap_Dung_Tu_So_Nguoi": 1, "Trang_Thai": "active"},
        ],
        "room_services": [
            # LP #1 thuộc KS #1 đã bao gồm Bữa sáng trong giá phòng -> không bán trùng
            {"Ma_LP_Dich_Vu": 1, "Ma_Loai_Phong": 1, "Ma_Dich_Vu": 1, "Gia_Dich_Vu": 0, "Mien_Phi": 1, "Bao_Gom_Trong_Gia_Phong": 1, "Trang_Thai": "active"},
        ],
        "hotel_amenities": [
            {"Ma_Khach_San": 2, "Ma_Tien_Nghi": 8},  # Bữa sáng miễn phí -> không bán trùng DV #1 ở KS #2
        ],
        "room_amenities": [],
    }


# =============================================================================
# 1. Flask API Routing, /api/health & Error Handling
# =============================================================================

def test_no_duplicate_service_recommendations_route():
    app = create_app(
        catalog_loader=build_test_bookable_catalog,
        service_catalog_loader=_mock_service_catalog,
    )
    rules = [
        r for r in app.url_map.iter_rules()
        if r.rule == "/api/service-recommendations" and "POST" in (r.methods or set())
    ]
    assert len(rules) == 1, f"Duplicate POST /api/service-recommendations routes detected: {rules}"


def _auth_client(app):
    client = app.test_client()
    tok = _resolve_internal_api_token()
    if tok:
        client.environ_base["HTTP_X_BOOKINGONE_INTERNAL_TOKEN"] = tok
    return client


def test_live_health_returns_runtime_select_database():
    app = create_app()
    client = _auth_client(app)
    resp = client.get("/api/health")
    assert resp.status_code == 200
    body = resp.get_json()
    assert body["status"] == "healthy"
    assert body["database"] == "connected"
    assert body["database_name"] == "ql_datphongkhachsan"
    assert body["total_room_types"] >= 500
    assert body["total_amenities"] >= 20


def test_health_and_endpoints_return_503_without_leaking_secrets_on_db_error():
    def _boom():
        raise RuntimeError("Access denied for user 'root'@'127.0.0.1' secret_pwd_xyz")

    app = create_app(catalog_loader=_boom, service_catalog_loader=_boom)
    client = _auth_client(app)

    r_health = client.get("/api/health")
    assert r_health.status_code == 503
    assert r_health.get_json()["error_code"] == "database_unavailable"
    assert "secret_pwd_xyz" not in r_health.get_data(as_text=True)

    r_rec = client.post("/api/recommendations", json={"checkin": "2026-12-20", "checkout": "2026-12-21", "adults": 2})
    assert r_rec.status_code == 503
    assert r_rec.get_json()["error_code"] == "database_unavailable"
    assert "secret_pwd_xyz" not in r_rec.get_data(as_text=True)

    r_svc = client.post("/api/service-recommendations", json={"hotel_id": 1})
    assert r_svc.status_code == 503
    assert r_svc.get_json()["error_code"] == "database_unavailable"
    assert "secret_pwd_xyz" not in r_svc.get_data(as_text=True)


def test_api_error_handlers_400_404_405_422():
    app = create_app(
        catalog_loader=build_test_bookable_catalog,
        service_catalog_loader=_mock_service_catalog,
    )
    client = _auth_client(app)

    # 400 invalid JSON
    assert client.post("/api/recommendations", data="{bad", content_type="application/json").status_code == 400
    assert client.post("/api/service-recommendations", data="{bad", content_type="application/json").status_code == 400
    # 400 non-dict JSON
    assert client.post("/api/recommendations", json=[1, 2, 3]).status_code == 400
    assert client.post("/api/service-recommendations", json=[1, 2, 3]).status_code == 400
    # 400 invalid parameters on /api/service-recommendations
    assert client.post("/api/service-recommendations", json={"hotel_id": 0}).status_code == 400
    assert client.post("/api/service-recommendations", json={"hotel_id": 1, "top_k": 50}).status_code == 400
    assert client.post("/api/service-recommendations", json={"hotel_id": 1, "service_budget": -1}).status_code == 400
    assert client.post("/api/service-recommendations", json={"hotel_id": 1, "adults": 0}).status_code == 400
    assert client.post("/api/service-recommendations", json={"hotel_id": 1, "nights": 0}).status_code == 400
    # 422 unknown guest structure
    r_422 = client.post(
        "/api/recommendations",
        json={"checkin": "2026-05-20", "checkout": "2026-05-21", "adults": 2, "total_guests": 4, "guest_structure_known": False},
    )
    assert r_422.status_code == 422
    assert r_422.get_json()["error_code"] == "needs_guest_structure"
    # 404 & 405 JSON responses
    r_404 = client.get("/api/nonexistent-endpoint")
    assert r_404.status_code == 404
    assert r_404.get_json()["error_code"] == "not_found"
    r_405 = client.get("/api/recommendations")
    assert r_405.status_code == 405
    assert r_405.get_json()["error_code"] == "method_not_allowed"


# =============================================================================
# 2. Hybrid Ranking Weights, Dynamic Reweighting & Haversine Straight-Line
# =============================================================================

def test_hybrid_default_weights_and_validation():
    assert DEFAULT_HYBRID_WEIGHTS == {
        "content": 0.40,
        "price": 0.25,
        "distance": 0.20,
        "amenity": 0.15,
    }
    assert math.isclose(sum(DEFAULT_HYBRID_WEIGHTS.values()), 1.0, abs_tol=1e-9)

    ok_pct, w_pct, _ = validate_and_normalize_weights({"content": 40, "price": 25, "distance": 20, "amenity": 15})
    assert ok_pct and w_pct == DEFAULT_HYBRID_WEIGHTS

    ok_bad, _, _ = validate_and_normalize_weights({"content": 0.5, "price": 0.5, "distance": 0.2, "amenity": 0.1})
    assert not ok_bad


def test_hybrid_dynamic_reweighting_without_coords_and_reference_without_price():
    cat = build_test_bookable_catalog()
    rec = HybridRoomRecommender(catalog_data=cat)

    # With destination coords: hotel with coords uses exact 0.40/0.25/0.20/0.15; hotel without coords (KS#5) redistributes to 0.50/0.3125/0.0/0.1875
    res = rec.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-21",
        so_nguoi_lon=2, so_tre_em=0, so_phong=1, ngan_sach=1500000,
        vi_do_diem_den=10.7725, kinh_do_diem_den=106.6980, top_k=10,
    )
    assert res["hop_le"]
    by_lp = {it["ma_loai_phong"]: it for it in res["goi_y"]}
    assert by_lp[1]["trong_so_ap_dung"] == DEFAULT_HYBRID_WEIGHTS
    assert by_lp[1]["loai_khoang_cach"] == "haversine_straight_line"
    assert by_lp[7]["diem_thanh_phan"]["distance_score"] is None
    assert by_lp[7]["khoang_cach_km"] is None
    assert by_lp[7]["trong_so_ap_dung"] == {"content": 0.5, "price": 0.3125, "distance": 0.0, "amenity": 0.1875}
    assert math.isclose(sum(by_lp[7]["trong_so_ap_dung"].values()), 1.0, abs_tol=1e-5)

    # Reference hotel without price (and without dest coords): redistributes to Content 40/55 + Amenity 15/55
    cat_ref = copy.deepcopy(cat)
    cat_ref["rooms"][0]["KS_Trang_Thai"] = "reference"
    rec_ref = HybridRoomRecommender(catalog_data=cat_ref)
    res_ref = rec_ref.recommend(
        ngay_nhan="2026-05-20", ngay_tra="2026-05-21",
        so_nguoi_lon=2, che_do="reference", top_k=5,
    )
    assert res_ref["hop_le"] and len(res_ref["goi_y"]) == 1
    item_ref = res_ref["goi_y"][0]
    assert item_ref["bookable"] is False
    assert item_ref["kenh_dat_phong"] == "reference_consultation_only"
    assert item_ref["diem_thanh_phan"]["price_score"] is None
    assert item_ref["diem_thanh_phan"]["distance_score"] is None
    assert math.isclose(item_ref["trong_so_ap_dung"]["content"], 0.40 / 0.55, abs_tol=1e-5)
    assert math.isclose(item_ref["trong_so_ap_dung"]["amenity"], 0.15 / 0.55, abs_tol=1e-5)
    assert math.isclose(sum(item_ref["trong_so_ap_dung"].values()), 1.0, abs_tol=1e-5)


def test_haversine_straight_line_accuracy():
    assert BAN_KINH_TRAI_DAT_KM == 6371.0
    assert tinh_khoang_cach_haversine(10.7725, 106.6980, 10.7725, 106.6980) == 0.0
    # Hà Nội -> TP.HCM great-circle ~1144 km
    d_hn_hcm = tinh_khoang_cach_haversine(21.028511, 105.854167, 10.772500, 106.698000)
    assert d_hn_hcm is not None and 1130.0 <= d_hn_hcm <= 1160.0
    assert kiem_tra_toa_do(95.0, 106.0)["hop_le"] is False
    assert kiem_tra_toa_do(True, 106.0)["hop_le"] is False
    assert HaversineDistanceCalculator().calculate_distance(10.77, 106.70, None, None) is None


# =============================================================================
# 3. Bookability Parity with PHP Business Rules & Honest Review Scale Audit
# =============================================================================

def test_bookability_parity_excludes_unverified_deposit_policy_and_hidden_demo():
    cat = build_test_bookable_catalog()
    # Mark LP#1 (KS#1) as having unverified deposit policy (PHP dat-phong.php:134 blocks booking!)
    cat["rooms"][0]["Deposit_Policy_Verified"] = 0
    # Mark LP#2 (KS#1) as hidden demo (An_Danh_Muc_Chinh=1)
    cat["rooms"][1]["An_Danh_Muc_Chinh"] = 1
    # Mark LP#3 (KS#2) as verified
    cat["rooms"][2]["Deposit_Policy_Verified"] = 1

    rec = ContentBasedRoomRecommender(catalog_data=cat)
    res = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2, che_do="bookable", top_k=20)
    returned_lps = {it["ma_loai_phong"] for it in res["goi_y"]}
    assert 1 not in returned_lps, "Room with unverified deposit policy must NEVER be marked bookable!"
    assert 2 not in returned_lps, "Hidden Demo room (An_Danh_Muc_Chinh=1) must NEVER be returned!"
    assert 3 in returned_lps


def test_live_mysql_bookability_parity_future_vs_past_and_reference():
    catalog = load_bookingone_catalog_from_mysql()
    assert catalog["database_name"] == "ql_datphongkhachsan"
    rec = HybridRoomRecommender(catalog_data=catalog)

    # Past date (2026-05-20): PHP dat-phong.php & legacy_seed PHONG_TON disallow online booking!
    res_past_bk = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2, che_do="bookable")
    assert res_past_bk["hop_le"] and len(res_past_bk["goi_y"]) == 0

    # Future date (today + 5..7): public bookable hotels KS #1..#4 are strictly bookable
    ci, co = _future_dates(5, 2)
    res_fut_bk = rec.recommend(ngay_nhan=ci, ngay_tra=co, so_nguoi_lon=2, che_do="bookable", top_k=10)
    assert res_fut_bk["hop_le"] and len(res_fut_bk["goi_y"]) >= 1
    for item in res_fut_bk["goi_y"]:
        assert item["ma_khach_san"] in (1, 2, 3, 4)
        assert item["bookable"] is True
        assert item["kenh_dat_phong"] == "online_booking"
        assert float(item["gia_thuc_te_vnd"]) > 0

    # Reference mode: NEVER marked bookable, NEVER assigned fake price
    res_ref = rec.recommend(ngay_nhan=ci, ngay_tra=co, so_nguoi_lon=2, tinh_thanh="TP. Hồ Chí Minh", che_do="reference", top_k=10)
    assert res_ref["hop_le"] and len(res_ref["goi_y"]) >= 1
    for item in res_ref["goi_y"]:
        assert item["bookable"] is False
        assert item["kenh_dat_phong"] == "reference_consultation_only"
        assert item["gia_thuc_te_vnd"] is None
        assert item["trang_thai_ks"] == "reference"


def test_review_scale_mismatch_handled_honestly_without_fabrication():
    # 1. Scale 1-5 room (e.g. 4.7/5 from DANHGIA) must NOT be divided by 10 or labeled "4.7/10"
    cat = build_test_bookable_catalog()
    cat["rooms"][0]["Diem_Danh_Gia"] = 4.7
    cat["rooms"][0]["So_Luong_Danh_Gia"] = 3
    cat["rooms"][0]["Verified_Review_Count"] = 3
    cat["rooms"][0]["Verified_Review_Avg_5"] = 4.7
    # 2. Scale 1-10 room with stale catalog counter (like KS #1: 8.7/10, 245 stored vs 1 in DANHGIA)
    cat["rooms"][1]["Diem_Danh_Gia"] = 8.7
    cat["rooms"][1]["So_Luong_Danh_Gia"] = 245
    cat["rooms"][1]["Verified_Review_Count"] = 1
    cat["rooms"][1]["Verified_Review_Avg_5"] = 5.0

    rec = ContentBasedRoomRecommender(catalog_data=cat)
    res = rec.recommend(ngay_nhan="2026-05-20", ngay_tra="2026-05-21", so_nguoi_lon=2, top_k=10)
    by_lp = {it["ma_loai_phong"]: it for it in res["goi_y"]}

    assert by_lp[1]["thang_diem_danh_gia"] == "1-5"
    assert "4.7/5" in by_lp[1]["ly_do_goi_y"]
    assert "4.7/10" not in by_lp[1]["ly_do_goi_y"]

    assert by_lp[2]["thang_diem_danh_gia"] == "1-10"
    assert by_lp[2]["so_danh_gia_xac_thuc"] == 1
    assert by_lp[2]["so_danh_gia_danh_muc"] == 245
    assert by_lp[2]["ghi_chu_danh_gia"] is not None and "DANHGIA" in by_lp[2]["ghi_chu_danh_gia"]

    # 3. Verify live MySQL KS #1..#4 expose real post-stay verified counts (NEVER fabricated)
    # BC164: DANHGIA #1 (DP #1 da_huy) & #2 (DP #2 da_xac_nhan) fail post-stay eligibility and are quarantined
    # by mig_bc164_02 -> all 4 public hotels cleanly report 0 verified post-stay reviews & rating_scale='unrated'.
    live_cat = load_bookingone_catalog_from_mysql()
    live_rec = ContentBasedRoomRecommender(catalog_data=live_cat)
    ci, co = _future_dates(5, 1)
    live_res = live_rec.recommend(ngay_nhan=ci, ngay_tra=co, so_nguoi_lon=2, che_do="bookable", top_k=10)
    seen_hotels = {}
    for it in live_res["goi_y"]:
        seen_hotels[it["ma_khach_san"]] = (
            it["so_danh_gia_xac_thuc"],
            it["so_danh_gia_danh_muc"],
            it["thang_diem_danh_gia"],
            it["ghi_chu_danh_gia"],
        )
    total_verified = sum(v[0] for v in seen_hotels.values() if v[0] is not None)
    assert total_verified == 0
    for ks_id, (vcnt, ccnt, scale, note) in seen_hotels.items():
        assert vcnt == 0
        assert scale == "unrated" and note is not None


# =============================================================================
# 4. ServiceRecommender Hotel Scoping, Anti-Double-Charge & PHP Score Parity
# =============================================================================

def test_service_recommendations_endpoint_php_parity_and_anti_double_charge():
    app = create_app(
        catalog_loader=build_test_bookable_catalog,
        service_catalog_loader=_mock_service_catalog,
    )
    client = _auth_client(app)

    # KS #1, LP #1: DV #1 (Bữa sáng) is included in LP #1 -> MUST be in included_services, NOT ranked_services!
    # DV #5 is inactive -> MUST be in rejected_services!
    r1 = client.post(
        "/api/service-recommendations",
        json={
            "hotel_id": 1,
            "room_type_id": 1,
            "adults": 2,
            "children": 0,
            "nights": 2,
            "service_budget": 400000,
            "trip_type": "cong_tac",
            "service_needs": ["đậu xe"],
            "top_k": 10,
        },
    )
    assert r1.status_code == 200
    body1 = r1.get_json()
    assert body1["success"] is True
    ranked_ids = [s["service_id"] for s in body1["ranked_services"]]
    included_ids = [s["service_id"] for s in body1["included_services"]]
    assert 1 in included_ids and 1 not in ranked_ids, "Included room service must NOT be double-charged!"
    assert 5 not in ranked_ids, "Inactive service must NOT be recommended!"
    # Crucial PHP checkout parity: EVERY ranked service must have BOTH numeric `score` AND `suitability_score`
    for s in body1["ranked_services"]:
        assert isinstance(s["score"], (int, float)) and s["score"] > 0
        assert s["score"] == s["suitability_score"]
        assert s["reason"]

    # KS #2: DV #1 linked to amenity #8 present in KS #2 -> MUST be deduplicated into included_services!
    r2 = client.post("/api/service-recommendations", json={"hotel_id": 2, "adults": 2, "nights": 1})
    assert r2.status_code == 200
    body2 = r2.get_json()
    assert [s["service_id"] for s in body2["included_services"]] == [1]
    assert [s["service_id"] for s in body2["ranked_services"]] == [3]


def test_live_mysql_service_recommender_scoping():
    live_svc = load_service_catalog_from_mysql()
    assert live_svc["database_name"] == "ql_datphongkhachsan"
    rec = ServiceRecommender(service_catalog=live_svc)

    # KS #143 (Caravelle Saigon) has 3 verified services
    res_143 = rec.recommend_services(ma_khach_san=143, so_nguoi_lon=2, so_dem=2, loai_chuyen_di="cong_tac")
    assert res_143["hop_le"] and res_143["ma_loi"] == "ok"
    assert len(res_143["goi_y_dich_vu"]) == 3
    assert all(s["diem_phu_hop"] > 0 for s in res_143["goi_y_dich_vu"])

    # KS #1: ZERO unverified (Demo) services (#41..#61) may ever appear!
    # Pre-Phase-I -> no_services_configured; Post-Phase-I (mig_bc162_03) -> internal_operational services (#93..#98) only!
    res_1 = rec.recommend_services(ma_khach_san=1, ma_loai_phong=1, so_nguoi_lon=2)
    assert res_1["hop_le"]
    returned_ids_1 = [int(s["ma_dich_vu"]) for s in res_1["goi_y_dich_vu"]]
    included_ids_1 = [int(s["ma_dich_vu"]) for s in res_1["dich_vu_da_bao_gom"]]
    assert all(not (41 <= sid <= 61) for sid in (returned_ids_1 + included_ids_1)), "Unverified (Demo) services #41..#61 must NEVER leak!"
    if res_1["ma_loi"] == "ok":
        assert all(s.get("service_provenance") == "internal_operational" for s in res_1["goi_y_dich_vu"])
        assert all(s.get("provenance_label") == "Dịch vụ nội bộ đồ án" for s in res_1["goi_y_dich_vu"])
    else:
        assert res_1["ma_loi"] == "no_services_configured"
        assert res_1["goi_y_dich_vu"] == []


# =============================================================================
# 5. Honest VND Price Dataset Quality Gate & Anti-540-Flat-Schedule Inflation
# =============================================================================

def test_vnd_price_dataset_demo_detection_and_anti_540_flat_inflation():
    raw = fetch_raw_price_sources_from_mysql()
    df, audit = build_vnd_price_dataset(raw)

    # Thresholds must NEVER be lowered
    assert MIN_RECOMMENDED_SAMPLES == 200
    assert MIN_RECOMMENDED_HOTELS == 20
    assert MIN_RECOMMENDED_DATES == 12
    assert MIN_RECOMMENDED_REAL_PAID_BOOKINGS == 10

    # An_Danh_Muc_Chinh=1 hotels (KS #5..#50) must be tagged is_demo=1
    hidden_rows = df[df["an_danh_muc_chinh"] == 1]
    assert len(hidden_rows) > 0 and (hidden_rows["is_demo"] == 1).all()
    assert audit["real_distinct_hotels"] == 4
    assert audit["real_distinct_room_types"] == 12  # BC176: 6 original + 6 new QA room types (#605..#610)
    assert audit["real_distinct_price_points"] == 12
    assert audit["readiness"] == "CHUA_DU_DU_LIEU"

    # Simulate Phase E adding 540 flat internal 90-day rows (6 room types x 90 days at same base rates):
    # Readiness MUST STILL be CHUA_DU_DU_LIEU!
    sim_raw = copy.deepcopy(raw)
    base_public = [
        r for r in raw["catalog_prices"]
        if int(r.get("An_Danh_Muc_Chinh") or 0) == 0 and str(r.get("Gia_Trang_Thai")) == "active"
    ]
    seen_lp = {}
    for r in base_public:
        seen_lp[int(r["Ma_Loai_Phong"])] = r
    next_id = 90000
    for day_i in range(90):
        d_str = (date.today() + timedelta(days=day_i)).isoformat()
        for lp_id, tmpl in seen_lp.items():
            row_copy = dict(tmpl)
            row_copy["Ma_Gia_Phong"] = next_id
            row_copy["Ngay_Ap_Dung"] = d_str
            row_copy["Nguon_Cap_Nhat"] = "admin_manual"
            sim_raw["catalog_prices"].append(row_copy)
            next_id += 1

    _, sim_audit = build_vnd_price_dataset(sim_raw)
    assert sim_audit["real_catalog_price_rows"] >= 540
    assert sim_audit["real_distinct_price_points"] == 12
    assert sim_audit["real_distinct_hotels"] == 4
    assert sim_audit["real_dates_with_price_variation"] == 0
    assert sim_audit["readiness"] == "CHUA_DU_DU_LIEU", "540 flat internal schedule rows must NEVER fake training readiness!"


def test_price_model_status_endpoint_honest():
    app = create_app(catalog_loader=build_test_bookable_catalog)
    client = _auth_client(app)
    resp = client.get("/api/price-model-status")
    assert resp.status_code == 200
    body = resp.get_json()
    assert body["success"] is True
    assert body["readiness"] == "CHUA_DU_DU_LIEU"
    assert body["model_ready"] is False
    assert body["checkout_price_source"] == "mysql_gia_phong"
    assert body["legacy_eur_model"]["currency"] == "EUR"
    assert body["legacy_eur_model"]["usable_for_vnd"] is False


# =============================================================================
# 6. Kaggle EUR Price Models Integrity (Untouched Originals, Honest Scope)
# =============================================================================

def test_kaggle_eur_models_and_metrics_intact():
    rf_path = PROJECT_ROOT / "models" / "bookingone_price_model.joblib"
    metrics_path = PROJECT_ROOT / "models" / "bookingone_price_metrics.json"
    v827_metrics = PROJECT_ROOT / "outputs" / "report_82_7" / "training_metrics_v82_7.json"
    hgb_path = PROJECT_ROOT / "models" / "v82_7" / "adr_hist_gradient_boosting_v82_7.joblib"

    assert rf_path.is_file() and rf_path.stat().st_size > 1_000_000
    assert hgb_path.is_file() and hgb_path.stat().st_size > 100_000

    m_legacy = json.loads(metrics_path.read_text(encoding="utf-8"))
    assert abs(m_legacy["random_forest"]["mae"] - 13.9516) < 0.01
    assert abs(m_legacy["random_forest"]["r2"] - 0.8139) < 0.01

    m_v827 = json.loads(v827_metrics.read_text(encoding="utf-8"))
    assert m_v827["currency"] == "EUR"
    assert m_v827["split"] == "chronological_70_15_15"
    assert m_v827["models"]["hist_gradient_boosting"]["test"]["mae_eur"] < m_v827["models"]["random_forest"]["test"]["mae_eur"]
