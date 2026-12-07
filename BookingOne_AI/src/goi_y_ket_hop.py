"""
Module gợi ý phòng khách sạn kết hợp (Hybrid Recommendation) cho BookingOne.

Kiến trúc tái sử dụng:
- Tái sử dụng `BookingOne_AI/src/goi_y_theo_noi_dung.py` (`ContentBasedRoomRecommender`,
  `load_bookingone_catalog_from_mysql`) để lọc điều kiện bắt buộc và tính Content-Based
  Cosine Similarity (Scikit-learn) trên dữ liệu thực MySQL `QL_DatPhongKhachSan`.
- Tái sử dụng `BookingOne_AI/src/tinh_khoang_cach.py` (`HaversineDistanceCalculator`,
  `kiem_tra_toa_do`) để tính khoảng cách đường chim bay (km) từ điểm đến khách hàng
  đến khách sạn.

Quy tắc chấm điểm & chuẩn hóa về [0, 1]:
- Mặc định: Content = 40% (0.40), Price = 25% (0.25), Distance = 20% (0.20), Amenity = 15% (0.15).
- Cho phép cấu hình trọng số nhưng tổng trọng số phải bằng 100% (1.0 hoặc 100.0).
- Giá bán tính Price Score là giá thực tế VNĐ từ MySQL `GIA_PHONG` (không dùng Random Forest).
- Nếu thiếu tọa độ điểm đến hoặc khách sạn chưa có tọa độ xác minh (`Vi_Do`/`Kinh_Do` là NULL):
  `distance_score = None`, `khoang_cach_km = None`, KHÔNG tạo số km giả hay thưởng điểm giả;
  phần trọng số Distance được phân bổ lại theo đúng tỷ lệ cho Content, Price và Amenity.
"""

from __future__ import annotations

import math
from typing import Any, Dict, Iterable, List, Optional, Tuple

from src.bo_giai_to_hop_phong import (
    HAVERSINE_DISTANCE_LABEL_VI,
    SOLVER_NAME_VI,
    select_diverse_hotel_combos,
)
from src.goi_y_theo_noi_dung import (
    ContentBasedRoomRecommender,
    _normalize_text,
    _to_float_or_none,
    _to_int_or_none,
    load_bookingone_catalog_from_mysql,
)
from src.tinh_khoang_cach import HaversineDistanceCalculator, kiem_tra_toa_do

DEFAULT_HYBRID_WEIGHTS: Dict[str, float] = {
    "content": 0.40,
    "price": 0.25,
    "distance": 0.20,
    "amenity": 0.15,
}

DEFAULT_DISTANCE_SCALE_KM: float = 5.0


def validate_and_normalize_weights(trong_so: Optional[Dict[str, Any]] = None) -> Tuple[bool, Dict[str, float], str]:
    """
    Kiểm tra và chuẩn hóa trọng số 4 tiêu chí (content, price, distance, amenity).
    Chấp nhận tổng bằng 1.0 (tỷ lệ thập phân) hoặc 100.0 (phần trăm); từ chối nếu sai tổng hoặc âm.
    """
    if trong_so is None:
        return True, dict(DEFAULT_HYBRID_WEIGHTS), "ok"

    if not isinstance(trong_so, dict):
        return False, {}, "Trọng số phải là dictionary gồm 4 khóa: content, price, distance, amenity."

    required_keys = ("content", "price", "distance", "amenity")
    parsed: Dict[str, float] = {}
    for k in required_keys:
        if k not in trong_so:
            return False, {}, f"Thiếu trọng số '{k}' trong cấu hình trọng số."
        val = _to_float_or_none(trong_so[k])
        if val is None or val < 0.0:
            return False, {}, f"Trọng số '{k}' không hợp lệ (phải là số >= 0)."
        parsed[k] = float(val)

    total = sum(parsed.values())
    if math.isclose(total, 1.0, abs_tol=1e-6):
        return True, {k: round(v, 6) for k, v in parsed.items()}, "ok"
    if math.isclose(total, 100.0, abs_tol=1e-4):
        return True, {k: round(v / 100.0, 6) for k, v in parsed.items()}, "ok"

    return False, {}, f"Tổng trọng số phải bằng 100% (1.0 hoặc 100), hiện tại đang là {total}."


def _compute_price_score(gia_vnd: float, ngan_sach: Optional[float], min_price: float, max_price: float) -> float:
    """
    Tính Price Score trong [0, 1] dựa trên giá bán thực tế VNĐ từ bảng GIA_PHONG.
    """
    if ngan_sach is not None and ngan_sach > 0:
        if gia_vnd <= ngan_sach:
            return 1.0
        over_ratio = (gia_vnd - ngan_sach) / max(ngan_sach, 1.0)
        return round(max(0.0, 1.0 - 1.5 * over_ratio), 4)

    # Người dùng mới chưa nhập ngân sách: chuẩn hóa min-max trên giá thực tế
    if max_price > min_price:
        score = 1.0 - 0.5 * ((gia_vnd - min_price) / (max_price - min_price))
        return round(min(1.0, max(0.0, score)), 4)
    return 1.0


def _compute_distance_score(distance_km: Optional[float], scale_km: float = DEFAULT_DISTANCE_SCALE_KM) -> Optional[float]:
    """
    Chuyển khoảng cách Haversine (km) thành Distance Score trong (0, 1].
    Trả về None nếu không có khoảng cách hợp lệ (tuyệt đối không tạo điểm giả).
    """
    if distance_km is None or distance_km < 0:
        return None
    score = 1.0 / (1.0 + (float(distance_km) / max(0.1, float(scale_km))))
    return round(min(1.0, max(0.0, score)), 4)


def _compute_amenity_score(
    room_amenity_ids: set,
    target_amenity_ids: set,
    total_active_amenities: int,
) -> float:
    """
    Tính Amenity Score trong [0, 1].
    - Khi có tiện nghi mong muốn/bắt buộc: tỷ lệ tiện nghi đáp ứng trên tổng tiện nghi yêu cầu.
    - Khi người dùng mới chưa chọn tiện nghi: chuẩn hóa theo mức độ phong phú tiện nghi của phòng.
    """
    if target_amenity_ids:
        matched = len(room_amenity_ids & target_amenity_ids)
        return round(min(1.0, max(0.0, matched / len(target_amenity_ids))), 4)

    if total_active_amenities > 0:
        return round(min(1.0, max(0.0, len(room_amenity_ids) / total_active_amenities)), 4)
    return 0.0


def _redistribute_weights_without_distance(weights: Dict[str, float]) -> Dict[str, float]:
    """
    Phân bổ lại trọng số Distance theo tỷ lệ cho Content, Price và Amenity
    khi thiếu Distance Score, đảm bảo tổng trọng số áp dụng vẫn bằng 1.0 (100%).
    """
    avail_sum = weights["content"] + weights["price"] + weights["amenity"]
    if avail_sum <= 0:
        return {"content": 0.40 / 0.80, "price": 0.25 / 0.80, "distance": 0.0, "amenity": 0.15 / 0.80}

    return {
        "content": round(weights["content"] / avail_sum, 6),
        "price": round(weights["price"] / avail_sum, 6),
        "distance": 0.0,
        "amenity": round(weights["amenity"] / avail_sum, 6),
    }


class HybridRoomRecommender:
    """
    Hệ tư vấn gợi ý phòng kết hợp (Hybrid Recommendation) cho BookingOne.
    Kết hợp 4 tiêu chí: Content-Based Cosine Similarity, Price Score, Distance Score, Amenity Score.
    """

    def __init__(
        self,
        catalog_data: Optional[Dict[str, Any]] = None,
        distance_scale_km: float = DEFAULT_DISTANCE_SCALE_KM,
    ) -> None:
        self.catalog_data = catalog_data if catalog_data is not None else load_bookingone_catalog_from_mysql()
        self.content_recommender = ContentBasedRoomRecommender(catalog_data=self.catalog_data)
        self.distance_calculator = HaversineDistanceCalculator(precision=4)
        self.distance_scale_km = float(distance_scale_km)

        # Ánh xạ nhanh tọa độ & tập ID tiện nghi theo Ma_Loai_Phong / Ma_Khach_San từ ContentBasedRoomRecommender
        self._room_index: Dict[int, Dict[str, Any]] = {
            r["_ma_loai_phong"]: r for r in self.content_recommender.rooms
        }
        self._dir_hotel_index: Dict[int, Dict[str, Any]] = {
            h["_ma_khach_san"]: h for h in self.content_recommender.directory_reference_hotels
        }
        for h in getattr(self.content_recommender, "unverified_capacity_reference_hotels", []):
            self._dir_hotel_index.setdefault(h["_ma_khach_san"], h)

    def recommend(
        self,
        ngay_nhan: Optional[str] = None,
        ngay_tra: Optional[str] = None,
        so_nguoi_lon: Any = 2,
        so_tre_em: Any = 0,
        so_phong: Any = 1,
        ngan_sach: Optional[Any] = None,
        tien_nghi_mong_muon: Optional[Iterable[Any]] = None,
        tien_nghi_bat_buoc: Optional[Iterable[Any]] = None,
        vi_do_diem_den: Any = None,
        kinh_do_diem_den: Any = None,
        tinh_thanh: Optional[str] = None,
        trong_so: Optional[Dict[str, Any]] = None,
        top_k: int = 5,
        che_do: str = "bookable",
        reference_today: Optional[str] = None,
        loai_hinh: Optional[str] = None,
        strict_budget: bool = False,
        ban_kinh_km: Optional[float] = None,
        bookable_only: Optional[bool] = None,
        bed_types: Optional[Any] = None,
        bed_mode: Optional[str] = None,
        rooms_mode: str = "exact",
        budget_scope: str = "per_room_night",
        landmark_id: Optional[Any] = None,
        landmark_slug: Optional[str] = None,
        landmark_query: Optional[str] = None,
        trip_description: Optional[str] = None,
        include_directory_hotels: bool = False,
        include_conditional_fit: bool = False,
        include_unknown_capacity: bool = False,
        target_hotel_ids: Optional[Any] = None,
    ) -> Dict[str, Any]:
        """
        Gợi ý Top-N phương án phòng / tổ hợp phòng theo điểm tổng hợp Hybrid giảm dần,
        tích hợp Thuật toán tối ưu tổ hợp phòng (không phải ML), lọc cấu hình giường
        và địa danh du lịch xác minh TRƯỚC khi xếp hạng.
        """
        w_ok, base_weights, w_err = validate_and_normalize_weights(trong_so)
        if not w_ok:
            return {
                "hop_le": False,
                "ma_loi": "invalid_weights",
                "thong_bao": w_err,
                "goi_y": [],
                "tong_ung_vien_ban_dau": len(self.content_recommender.rooms),
                "so_ung_vien_hop_le": 0,
            }

        # Kiểm tra tọa độ điểm đến (cho phép để trống cả hai; từ chối nếu nhập sai định dạng/vượt biên)
        dest_has_input = (
            (vi_do_diem_den is not None and str(vi_do_diem_den).strip() != "")
            or (kinh_do_diem_den is not None and str(kinh_do_diem_den).strip() != "")
        )
        dest_valid = False
        dest_warning = None
        if dest_has_input:
            dest_check = kiem_tra_toa_do(vi_do_diem_den, kinh_do_diem_den)
            if not dest_check["hop_le"]:
                dest_warning = f"Tọa độ điểm đến không hợp lệ ({dest_check['thong_bao']}); bỏ qua tiêu chí khoảng cách."
            else:
                dest_valid = True

        # Bước 1 & 2: Tái sử dụng ContentBasedRoomRecommender để lọc điều kiện cứng + giải tổ hợp + phân giải địa danh TRƯỚC xếp hạng
        total_rooms_cap = max(1000, len(self.content_recommender.rooms) * 4)
        cb_res = self.content_recommender.recommend(
            ngay_nhan=ngay_nhan,
            ngay_tra=ngay_tra,
            so_nguoi_lon=so_nguoi_lon,
            so_tre_em=so_tre_em,
            so_phong=so_phong,
            ngan_sach=ngan_sach,
            tien_nghi_mong_muon=tien_nghi_mong_muon,
            tien_nghi_bat_buoc=tien_nghi_bat_buoc,
            tinh_thanh=tinh_thanh,
            top_k=total_rooms_cap,
            che_do=che_do,
            reference_today=reference_today,
            loai_hinh=loai_hinh,
            strict_budget=strict_budget,
            vi_do_diem_den=vi_do_diem_den if dest_valid else None,
            kinh_do_diem_den=kinh_do_diem_den if dest_valid else None,
            ban_kinh_km=ban_kinh_km,
            bookable_only=bookable_only,
            bed_types=bed_types,
            bed_mode=bed_mode,
            rooms_mode=rooms_mode,
            budget_scope=budget_scope,
            landmark_id=landmark_id,
            landmark_slug=landmark_slug,
            landmark_query=landmark_query,
            trip_description=trip_description,
            include_directory_hotels=include_directory_hotels,
            include_conditional_fit=include_conditional_fit,
            include_unknown_capacity=include_unknown_capacity,
            target_hotel_ids=target_hotel_ids,
        )

        if not cb_res.get("hop_le"):
            return cb_res

        landmark_resolved = cb_res.get("landmark_resolved")
        eff_dest_lat = vi_do_diem_den if dest_valid else cb_res.get("effective_dest_lat")
        eff_dest_lng = kinh_do_diem_den if dest_valid else cb_res.get("effective_dest_lng")
        if not dest_valid and eff_dest_lat is not None and eff_dest_lng is not None:
            lm_chk = kiem_tra_toa_do(eff_dest_lat, eff_dest_lng)
            if lm_chk["hop_le"]:
                dest_valid = True

        solver_info = cb_res.get("solver_info") or {
            "name_vi": SOLVER_NAME_VI,
            "is_ml_prediction": False,
            "rooms_mode": rooms_mode,
            "multi_room_combos_evaluated": 0,
        }

        cb_items = cb_res.get("goi_y", [])
        if not cb_items:
            return {
                "hop_le": True,
                "ma_loi": "no_candidates",
                "che_do_goi_y": cb_res.get("che_do_goi_y", che_do),
                "silent_fallback_applied": bool(cb_res.get("silent_fallback_applied", False)),
                "pre_radius_candidate_count": int(cb_res.get("pre_radius_candidate_count", 0) or 0),
                "thong_bao": cb_res.get("thong_bao", "Không có phòng phù hợp."),
                "thuat_toan": "Hybrid Recommendation (Content-Based + Price + Haversine Distance + Amenity)",
                "solver_info": solver_info,
                "landmark_resolved": landmark_resolved,
                "effective_dest_lat": eff_dest_lat,
                "effective_dest_lng": eff_dest_lng,
                "effective_radius_km": cb_res.get("effective_radius_km"),
                "trong_so_cau_hinh": base_weights,
                "co_diem_den_hop_le": dest_valid,
                "canh_bao_toa_do": dest_warning,
                "so_dem": cb_res.get("so_dem", 0),
                "tong_ung_vien_ban_dau": cb_res.get("tong_ung_vien_ban_dau", 0),
                "so_ung_vien_hop_le": 0,
                "goi_y": [],
                "loai_bo_chi_tiet": cb_res.get("loai_bo_chi_tiet", []),
                "zero_match_diagnostics": cb_res.get("zero_match_diagnostics"),
            }

        budget_val = _to_float_or_none(ngan_sach) if ngan_sach is not None and str(ngan_sach).strip() != "" else None
        so_dem_stay = max(1, _to_int_or_none(cb_res.get("so_dem")) or 1)
        scope_norm = _normalize_text(budget_scope or "per_room_night")

        stay_totals = [float(it.get("tong_tien_du_kien_vnd") or it["gia_thuc_te_vnd"]) for it in cb_items if it.get("gia_thuc_te_vnd") is not None]
        min_stay_price = min(stay_totals) if stay_totals else 0.0
        max_stay_price = max(stay_totals) if stay_totals else 0.0

        req_ids, _ = self.content_recommender._resolve_amenity_tokens(tien_nghi_bat_buoc)
        des_ids, _ = self.content_recommender._resolve_amenity_tokens(tien_nghi_mong_muon)
        target_am_ids = req_ids | des_ids
        total_active_am = len(self.content_recommender.all_amenity_ids)

        weights_no_dist = _redistribute_weights_without_distance(base_weights)

        hybrid_items: List[Dict[str, Any]] = []
        for it in cb_items:
            lp_id = _to_int_or_none(it.get("ma_loai_phong"))
            ks_id = _to_int_or_none(it.get("ma_khach_san")) or 0
            if lp_id is not None and lp_id in self._room_index:
                room_raw = self._room_index[lp_id]
            else:
                room_raw = self._dir_hotel_index.get(ks_id, {})

            content_score = round(min(1.0, max(0.0, float(it["diem_tuong_dong"]))), 4)
            item_rooms_cnt = max(1, _to_int_or_none(it.get("rooms_count")) or (_to_int_or_none(so_phong) or 1))
            if budget_val is not None and budget_val > 0:
                if scope_norm in ("total stay", "total_stay"):
                    item_stay_budget = budget_val
                elif scope_norm in ("per night total", "per_night_total"):
                    item_stay_budget = budget_val * so_dem_stay
                else:
                    item_stay_budget = budget_val * so_dem_stay * item_rooms_cnt
            else:
                item_stay_budget = None

            if it.get("gia_thuc_te_vnd") is None:
                price_score = None
            else:
                gia_vnd = float(it["gia_thuc_te_vnd"])
                tong_tien_phong = float(it.get("tong_tien_du_kien_vnd") or gia_vnd)
                price_score = _compute_price_score(tong_tien_phong, item_stay_budget, min_stay_price, max_stay_price)

            # Đối với tổ hợp nhiều phòng, tập tiện nghi được tính từ union phòng trong tổ hợp (hoặc phòng đơn)
            if it.get("rooms_allocated") and len(it["rooms_allocated"]) > 1:
                combo_am_ids = set()
                for alloc in it["rooms_allocated"]:
                    a_rid = _to_int_or_none(alloc.get("room_type_id"))
                    if a_rid is not None and a_rid in self._room_index:
                        combo_am_ids |= self._room_index[a_rid].get("_amenity_ids", set())
                room_am_ids = combo_am_ids if combo_am_ids else room_raw.get("_amenity_ids", set())
            else:
                room_am_ids = room_raw.get("_amenity_ids", set())
            amenity_score = _compute_amenity_score(room_am_ids, target_am_ids, total_active_am)

            # [BC173 Priority 6 Geo Honesty] Không tính khoảng cách Haversine giả 0.0 km cho khách sạn có tọa độ ước lượng tâm tỉnh/thành (Toa_Do_Uoc_Luong = 1)
            is_estimated_coords = bool(
                it.get("_toa_do_uoc_luong")
                or room_raw.get("_toa_do_uoc_luong")
                or (_to_int_or_none(room_raw.get("Toa_Do_Uoc_Luong")) or 0) == 1
            )
            coord_accuracy = str(
                it.get("_muc_do_chinh_xac_toa_do")
                or room_raw.get("_muc_do_chinh_xac_toa_do")
                or room_raw.get("Muc_Do_Chinh_Xac_Toa_Do")
                or ("tinh_thanh" if is_estimated_coords else "chua_xac_minh")
            ).strip()

            hotel_lat = it.get("_vi_do") if it.get("_vi_do") is not None else room_raw.get("Vi_Do")
            hotel_lng = it.get("_kinh_do") if it.get("_kinh_do") is not None else room_raw.get("Kinh_Do")

            # Tính khoảng cách Haversine từ module tinh_khoang_cach.py (chỉ khi đủ tọa độ xác minh và KHÔNG phải tọa độ ước lượng)
            dist_km: Optional[float] = None
            distance_score: Optional[float] = None
            if dest_valid and not is_estimated_coords:
                dist_km = self.distance_calculator.calculate_distance(
                    vi_do_diem_den=eff_dest_lat,
                    kinh_do_diem_den=eff_dest_lng,
                    vi_do_khach_san=hotel_lat,
                    kinh_do_khach_san=hotel_lng,
                    raise_on_error=False,
                )
                if dist_km is not None:
                    distance_score = _compute_distance_score(dist_km, self.distance_scale_km)

            # Chọn trọng số áp dụng: phân bổ lại trọng số của thành phần thiếu (Distance và/hoặc Price), KHÔNG thưởng điểm giả
            scores_avail = {"content": content_score, "amenity": amenity_score}
            if price_score is not None:
                scores_avail["price"] = price_score
            if distance_score is not None:
                scores_avail["distance"] = distance_score

            if price_score is not None and distance_score is not None:
                eff_weights = dict(base_weights)
                dist_note = f"Cách điểm đến {round(dist_km, 2)} km theo đường chim bay (Haversine, R=6371 km từ tọa độ tham chiếu; Distance Score={distance_score:.4f})"
            elif price_score is not None and distance_score is None:
                eff_weights = dict(weights_no_dist)
                if is_estimated_coords:
                    dist_note = "Khách sạn chỉ có tọa độ ước lượng theo khu vực/tỉnh thành (Toa_Do_Uoc_Luong=1; không tính khoảng cách Haversine giả, đã phân bổ lại trọng số)"
                elif not dest_valid:
                    dist_note = "Chưa có tọa độ điểm đến hợp lệ (đã phân bổ lại trọng số Distance cho Content/Price/Amenity)"
                else:
                    dist_note = "Khách sạn chưa có tọa độ tham chiếu (không tính điểm khoảng cách giả, đã phân bổ lại trọng số)"
            else:
                avail_sum = sum(base_weights[k] for k in scores_avail)
                eff_weights = {k: (round(base_weights[k] / avail_sum, 6) if (k in scores_avail and avail_sum > 0) else 0.0) for k in base_weights}
                if distance_score is not None:
                    dist_note = f"Cách điểm đến {round(dist_km, 2)} km theo đường chim bay (Haversine, R=6371 km từ tọa độ tham chiếu; Distance Score={distance_score:.4f})"
                elif is_estimated_coords:
                    dist_note = "Khách sạn tham khảo có tọa độ ước lượng theo khu vực/tỉnh thành (Toa_Do_Uoc_Luong=1; không tính khoảng cách 0.0 km giả, đã phân bổ lại trọng số cho Content/Amenity)"
                else:
                    dist_note = "Khách sạn tham khảo — chỉ gửi yêu cầu tư vấn/xác nhận, chưa có giá cố định hoặc tọa độ điểm đến (đã phân bổ lại trọng số cho Content/Amenity)"

            final_score = sum(eff_weights[k] * scores_avail[k] for k in scores_avail)
            final_score = round(min(1.0, max(0.0, final_score)), 4)

            price_str = f"{price_score:.4f}" if price_score is not None else "N/A"
            giai_thich_ky_thuat = (
                f"{it['ly_do_goi_y']} "
                f"Điểm Hybrid={final_score:.4f} "
                f"[Content={content_score:.4f} (w={eff_weights['content']:.2f}), "
                f"Price={price_str} (w={eff_weights['price']:.2f}), "
                f"Distance={f'{distance_score:.4f}' if distance_score is not None else 'N/A'} (w={eff_weights['distance']:.2f}), "
                f"Amenity={amenity_score:.4f} (w={eff_weights['amenity']:.2f})]. "
                f"{dist_note}."
            )

            public_reasons: List[str] = list(it.get("public_reasons") or [])
            if dist_km is not None and not is_estimated_coords:
                km_round = round(float(dist_km), 1)
                lm_name = str(landmark_resolved.get("name") or "") if isinstance(landmark_resolved, dict) else ""
                dest_lbl = lm_name if lm_name else "điểm chọn"
                km_txt = f"Ngay gần {dest_lbl}" if km_round <= 0.1 else f"Cách {dest_lbl} {f'{km_round:.1f}'.replace('.', ',')} km"
                public_reasons.append(km_txt)
            dedup_reasons: List[str] = []
            for r_txt in public_reasons:
                r_clean = str(r_txt).strip().rstrip(".")
                if r_clean and r_clean not in dedup_reasons:
                    dedup_reasons.append(r_clean)
            dedup_reasons = dedup_reasons[:5]
            ly_do_khach_hang = " · ".join(dedup_reasons) if dedup_reasons else str(it.get("ly_do_goi_y") or "")

            enriched = dict(it)
            # Dọn khóa nội bộ không cần xuất ra JSON
            for internal_k in ("_vi_do", "_kinh_do", "_toa_do_uoc_luong", "_muc_do_chinh_xac_toa_do"):
                enriched.pop(internal_k, None)
            enriched.update({
                "diem_tong_hop": final_score,
                "diem_thanh_phan": {
                    "content_score": content_score,
                    "price_score": price_score,
                    "distance_score": distance_score,
                    "amenity_score": amenity_score,
                },
                "trong_so_ap_dung": eff_weights,
                "khoang_cach_km": round(dist_km, 2) if dist_km is not None else None,
                "loai_khoang_cach": "haversine_straight_line" if dist_km is not None else None,
                "nhan_loai_khoang_cach": HAVERSINE_DISTANCE_LABEL_VI if dist_km is not None else None,
                "co_toa_do_xac_minh": (distance_score is not None) and (not is_estimated_coords),
                "toa_do_uoc_luong": is_estimated_coords,
                "muc_do_chinh_xac_toa_do": coord_accuracy,
                "public_reasons": dedup_reasons,
                "ly_do_khach_hang": ly_do_khach_hang,
                "giai_thich_ket_hop": ly_do_khach_hang,
                "giai_thich_ky_thuat": giai_thich_ky_thuat,
            })
            hybrid_items.append(enriched)

        # Xếp hạng theo tầng 4 trạng thái sức chứa (VERIFIED_FIT=1 > CONDITIONAL_FIT=2 > UNKNOWN_CAPACITY=3),
        # sau đó giảm dần theo điểm tổng hợp; nếu bằng điểm ưu tiên giá thấp hơn, khoảng cách gần hơn, mã ổn định
        hybrid_items.sort(
            key=lambda x: (
                int(x.get("capacity_fit_rank") or 1),
                -x["diem_tong_hop"],
                x["gia_thuc_te_vnd"] if x["gia_thuc_te_vnd"] is not None else float("inf"),
                x["khoang_cach_km"] if x["khoang_cach_km"] is not None else float("inf"),
                _to_int_or_none(x.get("ma_khach_san")) or 0,
                _to_int_or_none(x.get("ma_loai_phong")) or 0,
                str(x.get("allocation_mode") or ""),
            )
        )

        eff_rooms_mode = str(solver_info.get("rooms_mode") or rooms_mode or "exact")
        req_rooms_int = _to_int_or_none(so_phong) if eff_rooms_mode == "exact" else None
        hybrid_items = select_diverse_hotel_combos(
            hybrid_items,
            max_per_hotel=3,
            rooms_mode=eff_rooms_mode,
            requested_rooms=req_rooms_int,
        )
        hybrid_items.sort(
            key=lambda x: (
                int(x.get("capacity_fit_rank") or 1),
                -x["diem_tong_hop"],
                x["gia_thuc_te_vnd"] if x["gia_thuc_te_vnd"] is not None else float("inf"),
                x["khoang_cach_km"] if x["khoang_cach_km"] is not None else float("inf"),
                _to_int_or_none(x.get("ma_khach_san")) or 0,
                _to_int_or_none(x.get("ma_loai_phong")) or 0,
                str(x.get("allocation_mode") or ""),
            )
        )

        limit = max(1, int(top_k)) if top_k else len(hybrid_items)
        top_items = hybrid_items[:limit]
        for rank, item in enumerate(top_items, start=1):
            item["thu_hang"] = rank

        return {
            "hop_le": True,
            "ma_loi": "ok",
            "che_do_goi_y": cb_res.get("che_do_goi_y", che_do),
            "silent_fallback_applied": bool(cb_res.get("silent_fallback_applied", False)),
            "pre_radius_candidate_count": int(cb_res.get("pre_radius_candidate_count", len(hybrid_items)) or len(hybrid_items)),
            "thong_bao": f"Đã gợi ý {len(top_items)}/{len(hybrid_items)} phương án phòng phù hợp nhất cho lịch trình của bạn.",
            "thuat_toan": "Hybrid Recommendation (Content-Based + Price + Haversine Distance + Amenity)",
            "solver_info": solver_info,
            "landmark_resolved": landmark_resolved,
            "effective_dest_lat": eff_dest_lat,
            "effective_dest_lng": eff_dest_lng,
            "effective_radius_km": cb_res.get("effective_radius_km"),
            "trong_so_cau_hinh": base_weights,
            "co_diem_den_hop_le": dest_valid,
            "canh_bao_toa_do": dest_warning,
            "so_dem": cb_res.get("so_dem", 0),
            "tong_ung_vien_ban_dau": cb_res.get("tong_ung_vien_ban_dau", 0),
            "so_ung_vien_hop_le": len(hybrid_items),
            "goi_y": top_items,
            "loai_bo_chi_tiet": cb_res.get("loai_bo_chi_tiet", []),
            "zero_match_diagnostics": None,
        }


def goi_y_phong_ket_hop(
    ngay_nhan: Optional[str] = None,
    ngay_tra: Optional[str] = None,
    so_nguoi_lon: Any = 2,
    so_tre_em: Any = 0,
    so_phong: Any = 1,
    ngan_sach: Optional[Any] = None,
    tien_nghi_mong_muon: Optional[Iterable[Any]] = None,
    tien_nghi_bat_buoc: Optional[Iterable[Any]] = None,
    vi_do_diem_den: Any = None,
    kinh_do_diem_den: Any = None,
    tinh_thanh: Optional[str] = None,
    trong_so: Optional[Dict[str, Any]] = None,
    top_k: int = 5,
    catalog_data: Optional[Dict[str, Any]] = None,
    reference_today: Optional[str] = None,
    loai_hinh: Optional[str] = None,
    strict_budget: bool = False,
    ban_kinh_km: Optional[float] = None,
    bookable_only: Optional[bool] = None,
    bed_types: Optional[Any] = None,
    bed_mode: Optional[str] = None,
    rooms_mode: str = "exact",
    budget_scope: str = "per_room_night",
    landmark_id: Optional[Any] = None,
    landmark_slug: Optional[str] = None,
    landmark_query: Optional[str] = None,
    trip_description: Optional[str] = None,
    include_directory_hotels: bool = False,
    include_conditional_fit: bool = False,
    include_unknown_capacity: bool = False,
    target_hotel_ids: Optional[Any] = None,
) -> Dict[str, Any]:
    """Hàm tiện ích gọi nhanh HybridRoomRecommender."""
    recommender = HybridRoomRecommender(catalog_data=catalog_data)
    return recommender.recommend(
        ngay_nhan=ngay_nhan,
        ngay_tra=ngay_tra,
        so_nguoi_lon=so_nguoi_lon,
        so_tre_em=so_tre_em,
        so_phong=so_phong,
        ngan_sach=ngan_sach,
        tien_nghi_mong_muon=tien_nghi_mong_muon,
        tien_nghi_bat_buoc=tien_nghi_bat_buoc,
        vi_do_diem_den=vi_do_diem_den,
        kinh_do_diem_den=kinh_do_diem_den,
        tinh_thanh=tinh_thanh,
        trong_so=trong_so,
        top_k=top_k,
        reference_today=reference_today,
        loai_hinh=loai_hinh,
        strict_budget=strict_budget,
        ban_kinh_km=ban_kinh_km,
        bookable_only=bookable_only,
        bed_types=bed_types,
        bed_mode=bed_mode,
        rooms_mode=rooms_mode,
        budget_scope=budget_scope,
        landmark_id=landmark_id,
        landmark_slug=landmark_slug,
        landmark_query=landmark_query,
        trip_description=trip_description,
        include_directory_hotels=include_directory_hotels,
        include_conditional_fit=include_conditional_fit,
        include_unknown_capacity=include_unknown_capacity,
        target_hotel_ids=target_hotel_ids,
    )


__all__ = [
    "DEFAULT_HYBRID_WEIGHTS",
    "DEFAULT_DISTANCE_SCALE_KM",
    "validate_and_normalize_weights",
    "HybridRoomRecommender",
    "goi_y_phong_ket_hop",
]
