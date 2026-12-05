"""
Script đánh giá khách quan chất lượng Hệ tư vấn Hybrid Recommendation của BookingOne.

So sánh 3 phương pháp trên cùng tập ứng viên hợp lệ:
1. Popularity-Based (Baseline): Xếp hạng theo So_Sao DESC, Diem_Danh_Gia DESC, So_Luong_Danh_Gia DESC.
2. Content-Based Cosine Similarity (`ContentBasedRoomRecommender` - `goi_y_theo_noi_dung.py`).
3. Hybrid Recommendation (`HybridRoomRecommender` - `goi_y_ket_hop.py`).

Hai luồng đánh giá tách biệt:
- Track A: Dữ liệu thực tế từ MySQL `QL_DatPhongKhachSan` (7 khách sạn mẫu `Vi_Do = NULL, Kinh_Do = NULL`,
  9 loại phòng, 14 tiện nghi). Không dùng tọa độ giả.
- Track B: Bản sao dữ liệu trong bộ nhớ có gắn tọa độ xác minh tại 7 thành phố để đánh giá
  tác động của tiêu chí khoảng cách Haversine (Distance Score 20%).

Lưu ý khoa học: Do hệ thống chưa có nhật ký phản hồi người dùng thực tế (click/booking logs),
nhãn liên quan được tạo theo quy tắc nghiệp vụ công bố rõ ràng (đánh giá mô phỏng).
"""

from __future__ import annotations

import copy
import json
import math
import os
import sys
from datetime import timedelta
from typing import Any, Dict, List, Optional, Set, Tuple

import matplotlib
matplotlib.use("Agg")
import matplotlib.pyplot as plt
import numpy as np

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(CURRENT_DIR)
if PROJECT_ROOT not in sys.path:
    sys.path.insert(0, PROJECT_ROOT)

from src.goi_y_ket_hop import HybridRoomRecommender
from src.goi_y_theo_noi_dung import (
    ContentBasedRoomRecommender,
    _to_int_or_none,
    get_business_now,
    load_bookingone_catalog_from_mysql,
)
from src.tinh_khoang_cach import HaversineDistanceCalculator


def _attach_verified_coords_in_memory(catalog: Dict[str, Any]) -> Dict[str, Any]:
    """Tạo bản sao trong bộ nhớ có gắn tọa độ xác minh tại 7 thành phố (KHÔNG sửa DB gốc)."""
    sim = copy.deepcopy(catalog)
    coords_by_ks = {
        1: (10.775659, 106.701424),   # Quận 1, TP.HCM
        2: (10.779784, 106.706635),   # Quận 1, TP.HCM
        3: (21.028511, 105.854167),   # Hoàn Kiếm, Hà Nội
        4: (16.039645, 108.251361),   # Ngũ Hành Sơn, Đà Nẵng
        5: (11.940419, 108.438313),   # Đà Lạt
        6: (12.238791, 109.196749),   # Nha Trang
        7: (10.217000, 103.957000),   # Phú Quốc
    }
    for r in sim["rooms"]:
        ks_id = int(r["Ma_Khach_San"])
        if ks_id in coords_by_ks:
            r["Vi_Do"], r["Kinh_Do"] = coords_by_ks[ks_id]
    return sim


def _popularity_baseline_recommend(
    content_rec: ContentBasedRoomRecommender,
    scenario: Dict[str, Any],
    top_k: int = 5,
) -> Dict[str, Any]:
    """
    Baseline Popularity-Based trên CÙNG tập ứng viên hợp lệ đã qua lọc cứng
    (hoạt động, sức chứa, tồn phòng, tiện nghi bắt buộc), xếp hạng theo độ phổ biến/đánh giá.
    """
    cb_all = content_rec.recommend(
        ngay_nhan=scenario.get("checkin"),
        ngay_tra=scenario.get("checkout"),
        so_nguoi_lon=scenario.get("adults", 2),
        so_tre_em=scenario.get("children", 0),
        so_phong=scenario.get("rooms", 1),
        ngan_sach=scenario.get("budget"),
        tien_nghi_mong_muon=scenario.get("preferred_amenities"),
        tien_nghi_bat_buoc=scenario.get("required_amenities"),
        top_k=max(1, len(content_rec.rooms)),
    )
    if not cb_all.get("hop_le"):
        return cb_all

    room_idx = {r["_ma_loai_phong"]: r for r in content_rec.rooms}
    items = list(cb_all.get("goi_y", []))
    items.sort(
        key=lambda it: (
            -(float(it.get("so_sao") or 0)),
            -(float(it.get("diem_danh_gia") or 0)),
            -(int(room_idx.get(it["ma_loai_phong"], {}).get("So_Luong_Danh_Gia") or 0)),
            float(it["gia_thuc_te_vnd"]),
            int(it["ma_loai_phong"]),
        )
    )
    top_items = items[:top_k]
    return {
        "hop_le": True,
        "so_ung_vien_hop_le": len(items),
        "goi_y": top_items,
    }


def _compute_simulated_relevance(
    content_rec: ContentBasedRoomRecommender,
    scenario: Dict[str, Any],
    candidates: List[Dict[str, Any]],
    dist_calc: HaversineDistanceCalculator,
    room_idx: Dict[int, Dict[str, Any]],
) -> Tuple[Set[int], Dict[int, float]]:
    """
    Xây dựng bộ nhãn liên quan mô phỏng theo quy tắc nghiệp vụ công bố rõ:
    - Ứng viên đã thỏa mãn lọc cứng (hoạt động, sức chứa, PHONG_TON, tiện nghi bắt buộc).
    - Phù hợp ngân sách: gia <= budget (nếu có budget).
    - Phù hợp tiện nghi mong muốn: đáp ứng >= ceil(0.5 * |preferred|) (nếu có preferred).
    - Phù hợp vị trí (chỉ khi có tọa độ điểm đến & khách sạn hợp lệ): distance_km <= max_distance_km (mặc định 15 km).
    - Điểm liên quan phân bậc (graded relevance) cho NDCG@5:
      +1 nếu thỏa mãn đủ điều kiện liên quan nhị phân,
      +1 nếu khớp 100% tiện nghi mong muốn (hoặc thuộc nhóm sao >= 4 khi không có preferred),
      +1 nếu trong bán kính <= 5 km (khi có tọa độ) hoặc giá <= 0.85 * budget.
    """
    budget = scenario.get("budget")
    pref_tokens = scenario.get("preferred_amenities") or []
    pref_ids, _ = content_rec._resolve_amenity_tokens(pref_tokens)
    dest_lat = scenario.get("dest_lat")
    dest_lng = scenario.get("dest_lng")
    max_dist_km = float(scenario.get("eval_max_dist_km", 15.0))
    has_dest = dest_lat is not None and dest_lng is not None

    relevant_ids: Set[int] = set()
    graded_rel: Dict[int, float] = {}

    for it in candidates:
        lp_id = int(it["ma_loai_phong"])
        raw = room_idx.get(lp_id, {})
        gia = float(it["gia_thuc_te_vnd"])
        room_am_ids = raw.get("_amenity_ids", set())

        # 1. Ngân sách
        budget_ok = True if (budget is None or budget <= 0) else (gia <= float(budget))

        # 2. Tiện nghi mong muốn
        if pref_ids:
            matched_cnt = len(room_am_ids & pref_ids)
            min_needed = len(pref_ids) if len(pref_ids) <= 2 else math.ceil(0.5 * len(pref_ids))
            pref_ok = matched_cnt >= min_needed
            full_pref = matched_cnt == len(pref_ids)
        else:
            pref_ok = True
            full_pref = (float(it.get("so_sao") or 0) >= 4.0)

        # 3. Khoảng cách (chỉ áp dụng khi cả điểm đến và khách sạn có tọa độ hợp lệ)
        dist_km = None
        dist_ok = True
        near_5km = False
        if has_dest and raw.get("Vi_Do") is not None and raw.get("Kinh_Do") is not None:
            dist_km = dist_calc.calculate_distance(dest_lat, dest_lng, raw.get("Vi_Do"), raw.get("Kinh_Do"))
            if dist_km is not None:
                dist_ok = dist_km <= max_dist_km
                near_5km = dist_km <= 5.0

        is_rel = budget_ok and pref_ok and dist_ok
        if is_rel:
            relevant_ids.add(lp_id)
            rel_grade = 1.0
            if full_pref:
                rel_grade += 1.0
            if near_5km or (budget and gia <= 0.85 * float(budget)):
                rel_grade += 1.0
            graded_rel[lp_id] = rel_grade
        else:
            graded_rel[lp_id] = 0.0

    return relevant_ids, graded_rel


def _dcg_at_k(ranked_ids: List[int], graded_rel: Dict[int, float], k: int) -> float:
    dcg = 0.0
    for idx, rid in enumerate(ranked_ids[:k], start=1):
        rel = graded_rel.get(rid, 0.0)
        if rel > 0:
            dcg += (2.0 ** rel - 1.0) / math.log2(idx + 1.0)
    return dcg


def _ndcg_at_k(ranked_ids: List[int], graded_rel: Dict[int, float], k: int) -> float:
    ideal_rels = sorted(graded_rel.values(), reverse=True)[:k]
    idcg = 0.0
    for idx, rel in enumerate(ideal_rels, start=1):
        if rel > 0:
            idcg += (2.0 ** rel - 1.0) / math.log2(idx + 1.0)
    if idcg <= 0.0:
        return 0.0
    return _dcg_at_k(ranked_ids, graded_rel, k) / idcg


def _check_constraints_violation(
    content_rec: ContentBasedRoomRecommender,
    scenario: Dict[str, Any],
    recommended_items: List[Dict[str, Any]],
) -> int:
    """Đếm số lượng mục gợi ý vi phạm sức chứa, tồn phòng hoặc tiện nghi bắt buộc."""
    violations = 0
    adults = int(scenario.get("adults", 2))
    children = int(scenario.get("children", 0))
    rooms = int(scenario.get("rooms", 1))
    req_ids, _ = content_rec._resolve_amenity_tokens(scenario.get("required_amenities"))
    room_idx = {r["_ma_loai_phong"]: r for r in content_rec.rooms}

    for it in recommended_items:
        lp_id = int(it["ma_loai_phong"])
        raw = room_idx.get(lp_id, {})
        max_a = int(raw.get("_max_adults") or 0)
        max_c = int(raw.get("_max_children") or 0)
        if (max_a * rooms) < adults or (max_c * rooms) < children:
            violations += 1
            continue
        if req_ids and not req_ids.issubset(raw.get("_amenity_ids", set())):
            violations += 1
            continue
        if scenario.get("checkin") and scenario.get("checkout"):
            # Kiểm tra tồn kho từ ton_phong_toi_thieu
            min_av = it.get("ton_phong_toi_thieu")
            if min_av is None or int(min_av) < rooms:
                violations += 1
    return violations


def _evaluate_track(
    track_name: str,
    catalog: Dict[str, Any],
    scenarios: List[Dict[str, Any]],
    k: int = 5,
) -> Dict[str, Any]:
    content_rec = ContentBasedRoomRecommender(catalog_data=catalog)
    hybrid_rec = HybridRoomRecommender(catalog_data=catalog)
    dist_calc = HaversineDistanceCalculator(precision=4)
    room_idx = {r["_ma_loai_phong"]: r for r in content_rec.rooms}
    total_catalog_rooms = len(content_rec.rooms)

    algos = ("Popularity-Based", "Content-Based", "Hybrid")
    agg: Dict[str, Dict[str, List[float]]] = {
        a: {"precision": [], "recall": [], "ndcg": [], "hit": []} for a in algos
    }
    covered_ids: Dict[str, Set[int]] = {a: set() for a in algos}
    violations_count: Dict[str, int] = {a: 0 for a in algos}
    total_recs_count: Dict[str, int] = {a: 0 for a in algos}
    per_scenario_details: List[Dict[str, Any]] = []

    for sc in scenarios:
        # Lấy toàn bộ ứng viên hợp lệ cho kịch bản
        cb_full = content_rec.recommend(
            ngay_nhan=sc.get("checkin"),
            ngay_tra=sc.get("checkout"),
            so_nguoi_lon=sc.get("adults", 2),
            so_tre_em=sc.get("children", 0),
            so_phong=sc.get("rooms", 1),
            ngan_sach=sc.get("budget"),
            tien_nghi_mong_muon=sc.get("preferred_amenities"),
            tien_nghi_bat_buoc=sc.get("required_amenities"),
            top_k=max(1, total_catalog_rooms),
        )
        candidates = cb_full.get("goi_y", [])
        relevant_ids, graded_rel = _compute_simulated_relevance(
            content_rec=content_rec,
            scenario=sc,
            candidates=candidates,
            dist_calc=dist_calc,
            room_idx=room_idx,
        )

        # Bỏ qua các kịch bản không có nhãn liên quan trong tính Precision/Recall/NDCG (nhưng vẫn kiểm tra ràng buộc!)
        res_pop = _popularity_baseline_recommend(content_rec, sc, top_k=k)
        res_cb = content_rec.recommend(
            ngay_nhan=sc.get("checkin"),
            ngay_tra=sc.get("checkout"),
            so_nguoi_lon=sc.get("adults", 2),
            so_tre_em=sc.get("children", 0),
            so_phong=sc.get("rooms", 1),
            ngan_sach=sc.get("budget"),
            tien_nghi_mong_muon=sc.get("preferred_amenities"),
            tien_nghi_bat_buoc=sc.get("required_amenities"),
            top_k=k,
        )
        res_hyb = hybrid_rec.recommend(
            ngay_nhan=sc.get("checkin"),
            ngay_tra=sc.get("checkout"),
            so_nguoi_lon=sc.get("adults", 2),
            so_tre_em=sc.get("children", 0),
            so_phong=sc.get("rooms", 1),
            ngan_sach=sc.get("budget"),
            tien_nghi_mong_muon=sc.get("preferred_amenities"),
            tien_nghi_bat_buoc=sc.get("required_amenities"),
            vi_do_diem_den=sc.get("dest_lat"),
            kinh_do_diem_den=sc.get("dest_lng"),
            trong_so=sc.get("weights"),
            top_k=k,
        )

        outputs = {
            "Popularity-Based": res_pop.get("goi_y", []),
            "Content-Based": res_cb.get("goi_y", []),
            "Hybrid": res_hyb.get("goi_y", []),
        }

        sc_summary: Dict[str, Any] = {
            "id": sc["id"],
            "name": sc["name"],
            "num_candidates": len(candidates),
            "relevant_room_ids": sorted(relevant_ids),
            "top_ids": {},
        }

        for a_name, items in outputs.items():
            ids = [int(x["ma_loai_phong"]) for x in items]
            sc_summary["top_ids"][a_name] = ids
            covered_ids[a_name].update(ids)
            total_recs_count[a_name] += len(items)
            violations_count[a_name] += _check_constraints_violation(content_rec, sc, items)

            if relevant_ids:
                hits_k = [rid for rid in ids[:k] if rid in relevant_ids]
                denom = max(1, min(k, len(items)))
                prec = len(hits_k) / float(denom)
                rec_val = len(hits_k) / float(len(relevant_ids))
                hit_val = 1.0 if len(hits_k) > 0 else 0.0
                ndcg_val = _ndcg_at_k(ids, graded_rel, k)

                agg[a_name]["precision"].append(prec)
                agg[a_name]["recall"].append(rec_val)
                agg[a_name]["ndcg"].append(ndcg_val)
                agg[a_name]["hit"].append(hit_val)

        per_scenario_details.append(sc_summary)

    summary_metrics: Dict[str, Dict[str, float]] = {}
    for a_name in algos:
        summary_metrics[a_name] = {
            "Precision@5": round(float(np.mean(agg[a_name]["precision"])) if agg[a_name]["precision"] else 0.0, 4),
            "Recall@5": round(float(np.mean(agg[a_name]["recall"])) if agg[a_name]["recall"] else 0.0, 4),
            "NDCG@5": round(float(np.mean(agg[a_name]["ndcg"])) if agg[a_name]["ndcg"] else 0.0, 4),
            "HitRate@5": round(float(np.mean(agg[a_name]["hit"])) if agg[a_name]["hit"] else 0.0, 4),
            "Coverage@5": round(len(covered_ids[a_name]) / float(max(1, total_catalog_rooms)), 4),
            "ConstraintViolationRate": round(
                violations_count[a_name] / float(max(1, total_recs_count[a_name])), 4
            ),
            "EvaluatedQueries": len(agg[a_name]["precision"]),
        }

    return {
        "track": track_name,
        "summary_metrics": summary_metrics,
        "per_scenario": per_scenario_details,
    }


def _plot_comparison(metrics_by_algo: Dict[str, Dict[str, float]], title: str, out_path: str) -> None:
    os.makedirs(os.path.dirname(out_path), exist_ok=True)
    metric_names = ["Precision@5", "Recall@5", "NDCG@5", "HitRate@5", "Coverage@5"]
    algos = ["Popularity-Based", "Content-Based", "Hybrid"]
    colors = ["#94a3b8", "#3b82f6", "#10b981"]

    x = np.arange(len(metric_names))
    width = 0.25

    fig, ax = plt.subplots(figsize=(10, 5.2))
    for i, algo in enumerate(algos):
        vals = [metrics_by_algo[algo][m] for m in metric_names]
        bars = ax.bar(x + (i - 1) * width, vals, width, label=algo, color=colors[i])
        for b in bars:
            h = b.get_height()
            ax.annotate(
                f"{h:.2f}",
                xy=(b.get_x() + b.get_width() / 2, h),
                xytext=(0, 3),
                textcoords="offset points",
                ha="center",
                va="bottom",
                fontsize=8.5,
            )

    ax.set_ylabel("Giá trị chỉ số [0.0 – 1.0]")
    ax.set_title(title, fontsize=12, fontweight="bold")
    ax.set_xticks(x)
    ax.set_xticklabels(metric_names)
    ax.set_ylim(0, 1.15)
    ax.grid(axis="y", linestyle="--", alpha=0.4)
    ax.legend()
    plt.tight_layout()
    plt.savefig(out_path, dpi=150)
    plt.close(fig)


def main() -> int:
    print("=== BẮT ĐẦU ĐÁNH GIÁ CHẤT LƯỢNG HỆ TƯ VẤN BOOKINGONE ===\n")
    live_catalog = load_bookingone_catalog_from_mysql()

    base_today = get_business_now().date()
    d_in_1n = (base_today + timedelta(days=5)).isoformat()
    d_out_1n = (base_today + timedelta(days=6)).isoformat()
    d_out_2n = (base_today + timedelta(days=7)).isoformat()

    # Track A: Dữ liệu thực tế từ MySQL QL_DatPhongKhachSan (ngày động theo Asia/Ho_Chi_Minh +07:00)
    track_a_scenarios = [
        {"id": "A01", "name": "Ngân sách thấp 650k, Wifi + Bữa sáng", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 2, "children": 0, "rooms": 1, "budget": 650000, "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"]},
        {"id": "A02", "name": "Ngân sách trung bình 1.1M, Wifi + Bãi đỗ xe", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 2, "children": 0, "rooms": 1, "budget": 1100000, "preferred_amenities": ["Wifi miễn phí", "Bãi đỗ xe"]},
        {"id": "A03", "name": "Ngân sách trung bình 1.3M, Nhà hàng + Điều hòa", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 2, "children": 1, "rooms": 1, "budget": 1300000, "preferred_amenities": ["Nhà hàng", "Điều hòa"]},
        {"id": "A04", "name": "Ngân sách cao 2.5M, Hồ bơi + Spa + Gần biển", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 2, "children": 0, "rooms": 1, "budget": 2500000, "preferred_amenities": ["Hồ bơi", "Spa", "Gần biển"]},
        {"id": "A05", "name": "Bắt buộc Hồ bơi + Spa, ngân sách 2.2M", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 2, "children": 0, "rooms": 1, "budget": 2200000, "required_amenities": ["Hồ bơi", "Spa"], "preferred_amenities": ["Gần biển"]},
        {"id": "A06", "name": "3 người lớn / 1 phòng, ngân sách 3.5M", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 3, "children": 0, "rooms": 1, "budget": 3500000, "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"]},
        {"id": "A07", "name": "2 đêm liên tiếp, ngân sách 1.1M", "checkin": d_in_1n, "checkout": d_out_2n, "adults": 2, "children": 0, "rooms": 1, "budget": 1100000, "preferred_amenities": ["Wifi miễn phí", "Điều hòa"]},
        {"id": "A08", "name": "Người dùng mới (Cold-start, không ngân sách, không tiện nghi)", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 2, "children": 0, "rooms": 1, "budget": None, "preferred_amenities": []},
        {"id": "A09", "name": "Ngân sách thấp 850k, 1 người lớn, Tủ lạnh mong muốn", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 1, "children": 0, "rooms": 1, "budget": 850000, "preferred_amenities": ["Wifi miễn phí", "Tủ lạnh"]},
        {"id": "A10", "name": "Ngân sách 1.7M, 2 phòng (4 người lớn)", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 4, "children": 0, "rooms": 2, "budget": 1700000, "preferred_amenities": ["Hồ bơi", "Bữa sáng"]},
    ]

    eval_a = _evaluate_track(
        "Track A - Live MySQL (ngày động Asia/Ho_Chi_Minh +07:00; đánh giá mô phỏng)",
        live_catalog,
        track_a_scenarios,
        k=5,
    )

    # Track B: Dữ liệu thực nghiệm trong bộ nhớ có gắn tọa độ xác minh tại 7 thành phố
    sim_catalog = _attach_verified_coords_in_memory(live_catalog)
    track_b_scenarios = [
        {"id": "B01", "name": "Điểm đến Chợ Bến Thành (TP.HCM), 1.8M", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 2, "rooms": 1, "budget": 1800000, "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"], "dest_lat": 10.772500, "dest_lng": 106.698000},
        {"id": "B02", "name": "Điểm đến Chợ Bến Thành (TP.HCM), ngân sách thấp 650k", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 2, "rooms": 1, "budget": 650000, "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"], "dest_lat": 10.772500, "dest_lng": 106.698000},
        {"id": "B03", "name": "Điểm đến Cầu Rồng (Đà Nẵng), 2.5M, Hồ bơi + Spa", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 2, "rooms": 1, "budget": 2500000, "preferred_amenities": ["Hồ bơi", "Spa", "Gần biển"], "dest_lat": 16.061100, "dest_lng": 108.227200},
        {"id": "B04", "name": "Điểm đến Hồ Hoàn Kiếm (Hà Nội), 1.5M", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 2, "rooms": 1, "budget": 1500000, "preferred_amenities": ["Wifi miễn phí", "Nhà hàng"], "dest_lat": 21.028511, "dest_lng": 105.854167},
        {"id": "B05", "name": "Điểm đến Quảng trường Lâm Viên (Đà Lạt), 900k", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 2, "rooms": 1, "budget": 900000, "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"], "dest_lat": 11.940419, "dest_lng": 108.438313},
        {"id": "B06", "name": "Điểm đến Tháp Trầm Hương (Nha Trang), 1.0M", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 2, "rooms": 1, "budget": 1000000, "preferred_amenities": ["Wifi miễn phí", "Bãi đỗ xe"], "dest_lat": 12.238791, "dest_lng": 109.196749},
        {"id": "B07", "name": "Điểm đến Dương Đông (Phú Quốc), 2.2M, Gần biển + Spa", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 2, "rooms": 1, "budget": 2200000, "preferred_amenities": ["Hồ bơi", "Gần biển", "Spa"], "dest_lat": 10.217000, "dest_lng": 103.957000},
        {"id": "B08", "name": "Điểm đến TP.HCM Q.1, 3 khách/1 phòng, 2.5M", "checkin": d_in_1n, "checkout": d_out_1n, "adults": 3, "rooms": 1, "budget": 2500000, "preferred_amenities": ["Wifi miễn phí", "Bữa sáng"], "dest_lat": 10.772500, "dest_lng": 106.698000},
    ]

    eval_b = _evaluate_track(
        "Track B - Location-Aware (Tọa độ xác minh trong bộ nhớ tại 7 thành phố; đánh giá mô phỏng)",
        sim_catalog,
        track_b_scenarios,
        k=5,
    )

    # Xuất biểu đồ so sánh
    plot_a_path = os.path.join(PROJECT_ROOT, "outputs", "plots", "recommendation_comparison_track_a.png")
    plot_b_path = os.path.join(PROJECT_ROOT, "outputs", "plots", "recommendation_comparison_track_b.png")
    _plot_comparison(eval_a["summary_metrics"], "So sánh 3 thuật toán - Track A (Dữ liệu MySQL thực, thiếu tọa độ)", plot_a_path)
    _plot_comparison(eval_b["summary_metrics"], "So sánh 3 thuật toán - Track B (Có tọa độ xác minh 7 thành phố)", plot_b_path)

    # Lưu kết quả JSON đầy đủ để tái lập
    metrics_json_path = os.path.join(PROJECT_ROOT, "outputs", "recommendation_evaluation_metrics.json")
    os.makedirs(os.path.dirname(metrics_json_path), exist_ok=True)
    report_payload = {
        "note": "Đánh giá mô phỏng dựa trên quy tắc nghiệp vụ (chưa có dữ liệu phản hồi người dùng thực tế).",
        "track_a": eval_a,
        "track_b": eval_b,
        "plots": {
            "track_a": plot_a_path,
            "track_b": plot_b_path,
        },
    }
    with open(metrics_json_path, "w", encoding="utf-8") as f:
        json.dump(report_payload, f, ensure_ascii=False, indent=2)

    print("=== KẾT QUẢ TRACK A (MySQL thực - thiếu tọa độ) ===")
    print(json.dumps(eval_a["summary_metrics"], ensure_ascii=False, indent=2))
    print("\n=== KẾT QUẢ TRACK B (Tọa độ xác minh 7 thành phố) ===")
    print(json.dumps(eval_b["summary_metrics"], ensure_ascii=False, indent=2))
    print(f"\nĐã lưu JSON kết quả tại: {metrics_json_path}")
    print(f"Đã lưu biểu đồ Track A tại: {plot_a_path}")
    print(f"Đã lưu biểu đồ Track B tại: {plot_b_path}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
