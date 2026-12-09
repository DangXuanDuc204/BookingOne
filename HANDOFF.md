# BookingOne — HANDOFF (Sau BC181)

## 1. Trạng thái
- **Cấp Học thuật Localhost (Đồ án):** **ĐẠT CHUẨN LOCALHOST BC181** (`10/10 FIX-181`, `5/5 AI PASS`, `0` lỗi chặn, `134/134` runtime + `21/21` research pytest = `161` tổng gồm `6` freeze BC178B, `191/191` webroot / `2,626/2,626` full-repo PHP lint, Load `60/60` HTTP 200 `p50=30.22ms`).
- **Cấp Kỹ thuật Production:** `NOT_YET_MET` (chạy Windows XAMPP + Waitress localhost; cần Linux/PHP 8.3/TLS/systemd, soak 50–200 CCU, Docker OSRM hoặc Google Routes v2).
- **Cấp Thương mại Go-Live:** `BLOCKED_EXTERNAL_COMMERCIAL_SCOPE` (`0` VNĐ GMV thực, `0` đơn thương mại thực, `0` phiếu Human Eval thật; VNPAY Prod/OAuth/SMTP/MOIT/DPO ngoài phạm vi localhost).
- **Khóa bất biến:** `owner_accepted: false`; `docs/thesis_final/` `PAUSED` (`0` diff); VNĐ ML khóa `CHUA_DU_DU_LIEU` (`bookingone_price_model_vnd.joblib` không tồn tại); cá nhân hóa lịch sử dài hạn **OFF (0%)**; `17/17` `.joblib` (16+1) bất biến SHA-256; `DATPHONG=140`, `NGUOIDUNG=14`, `DANHGIA=120`.

## 2. Đã xong
- **Quy tắc chính thức FE05 (`per_room_night`) & FE09 (`guest_conservation`):** Chốt `per_room_night` = **trần tối đa từng phòng/đêm** (không lấy trung bình tổ hợp) đồng nhất Python == PHP (`FE05 CSR 0.50 -> 1.00`, `0 FP`); vá `FE09 CONDITIONAL_FIT` gắn `provisional_adult_limit_unverified=True` (`90/90` FE & `52/52` BF = **100%**).
- **Đồng bộ UX `new_trip=1` & `q/location`:** Tách `reset_trip_context=1` khỏi `new_trip=1` (xóa phiên cũ + nạp ngay tham số mới Load 1) và chuẩn hóa ưu tiên `q > keyword > location > city`; vá lỗi `url()` -> `BASE_URL` tại `chi-tiet-khach-san.php:1322` bắt qua Chrome thật.
- **Làm giàu dữ liệu chính thức (`bc181_01` idempotent):** Tọa độ chuẩn `283 -> 294/296 (99.32%)` (+11 KS gồm `#257, #265`, chỉ còn `#237, #268` ước lượng); KS có phòng `251 -> 261/296 (88.18%)` (+10 KS, `+50` phòng `tham_khao` -> `1,313`, `0 mo_ban`, `0` bịa giá/ảnh, `1,865/1,865` bản quyền ảnh 3 chiều).
- **Định tuyến đường bộ & Human Eval Kit:** So sánh 5 phương án + đo 5 cặp VN (`1.36x–3.82x`); tạo `api/road-distance-preview.php` opt-in OSRM (PDPL `403` GPS, `422` tọa độ ước lượng, cache 24h, fallback Haversine); xuất bộ `docs/human_evaluation_bc181/` (6 tệp, 6 kịch bản, 120 dòng trống, `0` giả lập, `0` PII).
- **Tập mù mới & Nghiệm thu 5 AI (`QA_01..QA_05`):** Hạ cấp `FE/FES` về regression; niêm phong `BF01..BF20` & `BFS01..BFS12` (`SHA-256 fcfa0db9...`, `0` trùng lặp): `0 FP` trên 8/8 nhánh chuẩn (`adaptive_hybrid` CSR `0.95`, NDCG@5 `0.9014`, `hybrid_plus_both` NDCG@5 `0.9218`), `12/12` BFS & `14/14` FES **100% parity PHP==Python**; hiệu chỉnh 1-1 `CP-01..CP-18` (sửa 13 dòng lệch BC180) & chốt `22/29` Form; xuất bản duy nhất PDF `181` (15 trang, 8/8 ảnh, PII `0/0`), Manifest `292/292`.

## 3. Bước tiếp theo
- Đọc bộ chốt BC181: PDF `181`, `evidence/bc181/07_five_ai_acceptance/QA_05_DIRECTOR_ACCEPTANCE_BC181.json`, và `evidence/bc181/08_final_publish_proof/BC181_FINAL_PUBLISH_PROOF.json`.
- Dùng bộ `docs/human_evaluation_bc181/` thu thập 10–20 phiếu khảo sát người dùng thật nếu muốn bổ sung vào chương Thực nghiệm.
- Sau khi Chủ dự án bỏ `PAUSED`, cập nhật số liệu BC181 vào `docs/thesis_final/`.

## 4. Chờ tôi quyết định
- **GVHD (2 điểm):** Phê duyệt tách bạch *ML giá EUR (RF+XGBoost)* vs *GIA_PHONG VNĐ (`CHUA_DU_DU_LIEU`)* và thay thế mã nguồn mở *MapLibre + Haversine + OSRM opt-in preview* cho Google Maps/Distance trả phí trên Localhost.
- **Chủ dự án (3 điểm):** Thời điểm mở khóa `docs/thesis_final/`; kế hoạch khảo sát Human Eval thật; các quyết định thương mại `OA-04..17` (PDPL Opt-In, Google Routes v2 / Docker OSRM VPS, VNPAY Prod/OAuth/SMTP/MOIT/DPO, bản quyền ảnh & 2 tọa độ `#237, #268`).

## 5. Bẫy đã gặp
- **Bẫy `url()` chưa định nghĩa tại `chi-tiet-khach-san.php:1322`:** Chỉ lộ khi click nút OSRM preview trên Chrome thật (`QA_01`); đã sửa sang `BASE_URL . 'api/road-distance-preview.php'` và xác minh lại `0` lỗi console.
- **Bẫy lệch 13/18 dòng `CP-04..CP-18` & 21 vs 22/29 ở BC180:** Đã kiểm toán đối chiếu nguyên văn đề cương `4_DangXuanDuc.docx` và sửa khớp 1-1 toàn bộ 18 checkpoint + chốt 22/29 Verified.
- **Ghi nhận không chặn `OBS-QA03-01` (LOW):** `search-demand-functions.php:645` thận trọng lọc phòng `CONDITIONAL_FIT` khi `children > 0` và `So_Tre_Em_Toi_Da IS NULL` (an toàn, không mất khách/không bịa sức chứa).
