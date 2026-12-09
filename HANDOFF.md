# BookingOne — HANDOFF (Sau BC182)

## 1. Trạng thái
- **Cấp Học thuật Localhost (Đồ án):** **ĐẠT CHUẨN LOCALHOST — ĐỀ XUẤT ĐÓNG BĂNG `Recommender v1.0-RC`** (`5/5 AI PASS`, `0` lỗi chặn, `OBS-QA03-01` CLOSED, `139/139` runtime + `21/21` research pytest = `166` collected gồm `6` freeze BC178B, `191/191` webroot PHP lint, `1,313/1,313` phòng parity PHP==Python, Waitress `:5000` RSS `229.99 MB`).
- **Cấp Kỹ thuật Production:** `NOT_YET_MET` (chạy Windows XAMPP + Waitress localhost; cần Linux/PHP 8.3/TLS/systemd, soak 50–200 CCU, Docker OSRM hoặc Google Routes v2).
- **Cấp Thương mại Go-Live:** `BLOCKED_EXTERNAL_COMMERCIAL_SCOPE` (`0` VNĐ GMV thực, `0` đơn thương mại thực, `0` phiếu Human Eval thật; VNPAY Prod/Google trả phí/OAuth/SMTP/MOIT/DPO ngoài phạm vi localhost).
- **Khóa bất biến:** `owner_accepted: false`; `docs/thesis_final/` `PAUSED` (`0` diff); VNĐ ML khóa `CHUA_DU_DU_LIEU` (`bookingone_price_model_vnd.joblib` không tồn tại); cá nhân hóa lịch sử dài hạn **OFF (0%)**; `17/17` `.joblib` nguyên vẹn SHA-256 (`COMP-02` & `COMP-03` allowlist); `0` đột biến CSDL (`DATPHONG=140`, `NGUOIDUNG=14`, `DANHGIA=120`).

## 2. Đã xong
- **Đóng dứt điểm `BF10` (`LP#610`) & `BF09` (`LP#607`):** Bổ sung `conditional_extra_bed` (+1 tổng sức chứa khi `Cho_Phep_Giuong_Phu=1`, giữ nguyên trần `max_adults`/`eff_c`, `allow_instant_booking=False`, chỉ bật khi `include_conditional_fit=True`); `BF10` CSR `0->1.0`, `BF09` NDCG@5 `0.7872->1.0000`, `0 FP`.
- **Đóng dứt điểm `BF17` tránh rõ ràng (`0` vi phạm Top-3):** 3 vá phẫu thuật tại `goi_y_ket_hop.py` (loại tiện nghi bị tránh khỏi `amenity_score`, phạt theo số mệnh đề `0.06/0.09/0.12`, neo tie-band `adaptive_hybrid` sau phạt); Top-4 sạch Mường Thanh, `BF17` NDCG@5 `0.5925->1.0000`.
- **Đồng nhất PHP==Python & Đóng `OBS-QA03-01`:** Vá `search-demand-functions.php#L652-L655` (`$rawChildUpper`) và đồng bộ `conditional_extra_bed` tại `capacity-fit-functions.php`; `22/22` PHP CLI assertions PASS, `8/8` KS#355/#405/#410/#433 khớp Python, `0` mất khách.
- **Tập mù mới `BF2_01..16` / `BFS2_01..10` & Ablation 9 nhánh:** Hạ cấp `BF01..20` về hồi quy (`20/20` CSR `1.0000`, `0 FP`, NDCG@5 `0.9824`, `0` avoid); tập mù mới `BF2` (SHA-256 `3abd1d5f...`, `0` trùng lặp) khẳng định `adaptive_hybrid` đạt đỉnh **NDCG@5=0.9449, MRR=1.0000, 56/56 bảo toàn khách, p95=53.86ms** (nhanh hơn 2.6× `hybrid_plus_both`).
- **Nghiệm thu 5/5 AI, Chrome E2E & Xuất bản duy nhất PDF `182`:** 4/4 bước Chrome thật (`QA_01`), 3 nhóm tách bạch + đặc tả `Recommender v1.0-RC`, PDF `182` (7 trang, 7/7 ảnh, PII `0/0`), Manifest `293/293`.

## 3. Bước tiếp theo
- Đọc bộ chốt BC182: PDF `182`, `evidence/bc182/04_five_ai_acceptance/QA_05_DIRECTOR_ACCEPTANCE_BC182.json`, và `evidence/bc182/05_final_publish_proof/BC182_FINAL_PUBLISH_PROOF.json`.
- **Sau khi Chủ dự án phê duyệt đóng băng `Recommender v1.0-RC`:** Dừng tinh chỉnh hệ tư vấn và quay lại hoàn thiện phần còn lại của website BookingOne (các trang/luồng nghiệp vụ phụ, UX đồng bộ toàn site, kiểm thử liên thông).
- Khi Chủ dự án bỏ khóa `PAUSED`, cập nhật toàn bộ số liệu BC182 vào `docs/thesis_final/`.

## 4. Chờ tôi quyết định
- **D5 (Ưu tiên cao nhất):** Phê duyệt đóng băng `Recommender v1.0-RC` (`adaptive_hybrid`) để chuyển toàn lực sang hoàn thiện phần còn lại của website BookingOne.
- **GVHD (D1–D3):** Xác nhận phương án A cho `CP-07` (MapLibre + OSM), `CP-08` (Haversine + OSRM opt-in preview) và `CP-09` (tách bạch ML EUR học thuật vs `GIA_PHONG` VNĐ `CHUA_DU_DU_LIEU`).
- **Chủ dự án (D4):** Chốt kế hoạch thu thập 10–20 phiếu Human Eval thật (`docs/human_evaluation_bc181/`) và thời điểm mở khóa `docs/thesis_final/`.

## 5. Bẫy đã gặp
- **Giới hạn trung thực hậu-freeze (`BF2_10`, `BF2_03`, `BFS2_05`):** Chưa có bộ lọc cứng giường phủ định (`negated_bed_types` cho phòng hỗn hợp `LP#216`); auto-K chấp nhận tổ hợp K=5 dưới ngân sách ở hạng #2 sau tối ưu K=4 (#1); `service_budget=0` Python trả thêm dịch vụ trả phí ở Top-3 (0% tự tick) trong khi PHP lọc cứng 0đ.
- **Cờ in PDF headless Edge:** `--print-to-pdf-no-header` không ẩn footer đường dẫn cục bộ trên Edge mới; đã chuyển sang `--no-pdf-header-footer` và xác minh trực quan 0 đường dẫn nội bộ trên toàn bộ 7 trang PDF `182`.
