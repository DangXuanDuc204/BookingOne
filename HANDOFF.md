# BookingOne — HANDOFF (Sau BC180)

## 1. Trạng thái
- **Cấp Học thuật Localhost (Đồ án):** **ĐẠT CHUẨN CHỐT ĐỒ ÁN** (`12/12 AUD-180`, `5/5 AI PASS/APPROVE`, `128/128` runtime + `21/21` research pytest, `209/209` PHP lint, `0` lỗi).
- **Cấp Kỹ thuật Production:** `NOT_YET_MET` (`12/16 PASS | 4 PARTIAL: TECH-02/07/08/11` — thiếu Linux/PHP 8.3/TLS/systemd/offsite backup/soak 50–200 CCU).
- **Cấp Thương mại Go-Live:** `BLOCKED_EXTERNAL_COMMERCIAL_SCOPE` (`0/12 FULL | 1 PARTIAL | 11 BLOCKED | 0 VNĐ GMV`).
- **7 Trục tiến độ (0 phồng điểm):** Rubric `97.27%` (BC178); Word `133/145 (91.72%)`; Gates `28/42 PASS`; UX `9.83/10`; Data `251/296` có phòng, `283/296` tọa độ chuẩn, `21/29` hình thức tư vấn Verified (`5` Partial trung thực, `2` Off PDPL, `1` Not-Required).
- **Khóa bất biến:** `docs/thesis_final/` `PAUSED` (`0` diff); `database/` `0` diff; `DATPHONG=140` (`ID 1..717`); `16/16` `.joblib` cũ bất biến SHA-256; VNĐ ML khóa `CHUA_DU_DU_LIEU` (`bookingone_price_model_vnd.joblib` không tồn tại); cá nhân hóa lịch sử dài hạn **TẮT (0%)**.

## 2. Đã xong
- **Khép 12/12 `AUD-180-01..12`:** Backup trước BC180 tại `backups/bc180_before_recommender_final_closure/`; chặn 83 phòng `cho_xac_minh` ở `mode=reference` + giường `OR` -> đóng 2/2 FP & 1/1 FN trên `NH01..NH24` (`CSR 0.9410 -> 1.0000`, `0 FP`).
- **Adaptive Hybrid & COMP-03 4 chiều:** Chế độ Bypass (`NH18` sạch nhiễu) + Tie-Band (`<=+0.020`) + Dual-pass VI/không dấu/EN/phủ định (`Negated-FPR 0%`).
- **Đánh giá mù niêm phong (`AUD-180-04`):** Hạ cấp `S/H/NH/NHS` về regression; niêm phong `FE01..FE24` + `FES01..FES14` (`SHA-256 c03bcda3...`): `FE CSR=0.9792`, `NDCG@5=0.9726` (duy nhất 1 FP `FE05` avg-vs-max `per_room_night` công bố trung thực); dịch vụ `FES` đạt **100% Parity PHP==Python (`NDCG@2=0.9750`)**.
- **ML Giá Đề cương (EUR tách biệt) & Khoảng cách:** Lưu `eur_adr_random_forest_bc178b.joblib` (T1 MAE `24.50 EUR`) song song XGBoost (`23.51 EUR`) + Split-Conformal 80%/90% qua `POST /api/research/eur-price-predict` (401) & `nghien-cuu-du-doan-gia.php` (403 ngoài localhost, `0` link từ khách); chặn `13/13` KS tọa độ ước lượng (`#257/#265`, `FE20/FE21 CSR=1.0`).
- **Nghiệm thu 5 AI (`QA_01..QA_05`) & Xuất bản:** `QA_01` booking thật `Ma_Dat_Phong=774` + teardown sạch + 6 ảnh Chrome; `QA_02` 209 PHP lint + cache invalidation `40.8ms`; `QA_03` bắt lỗi L907 -> vá -> Pass-2 `6/6` bed parity; `QA_04` 149 pytest + PDPL/CSP PASS; `QA_05` xuất bản duy nhất PDF `180` (`15` trang, `10/10` ảnh, PII `0/0`), đồng bộ Manifest `291/291`.

## 3. Bước tiếp theo
- Đọc bộ chốt BC180: PDF `180` (31 mục + 22 Q&A), `evidence/bc180/06_five_ai_acceptance/QA_05_DIRECTOR_ACCEPTANCE_BC180.json`, và `evidence/bc180/07_final_publish_proof/BC180_FINAL_PUBLISH_PROOF.json`.
- Trao đổi GVHD theo 3 điểm `WP1 Verdict D` để chốt bảo vệ đồ án; chỉ sửa `docs/thesis_final/` sau khi chủ dự án bỏ trạng thái `PAUSED`.
- (Tùy chọn sau đồ án) Tinh chỉnh tùy chọn `max` vs `avg` cho `per_room_night` tổ hợp dị chủng (`FE05`) và triển khai checklist Linux/TLS/soak 50–200 CCU.

## 4. Chờ tôi quyết định
- **GVHD & Luận văn:** Phê duyệt tách biệt học thuật *RF+XGBoost EUR* vs *GIA_PHONG VNĐ* và quyết định thời điểm mở khóa `docs/thesis_final/`.
- **Chính sách `OA-04..17` (Thương mại hóa):** PDPL Opt-In cá nhân hóa lịch sử dài hạn; khóa trả phí Google Distance API; hợp đồng VNPAY Prod/IPN/QueryDR, Prod OAuth/SMTP, MOIT/DPO; bản quyền ảnh đối tác (`0/1,865`), 13 tọa độ ước lượng và 45 KS trống.

## 5. Bẫy đã gặp
- **Bẫy gộp giường `double` với `king/queen` ở Python L907:** `QA_03` Pass 1 phát hiện `bo_giai_to_hop_phong.py:907` làm lệch Case 2 (`KS#2, 4A, double, required`); đã tách chặt `'double'` vs `'double_like'` và restart Waitress :5000 (Pass 2 `6/6` parity).
- **Bẫy `1a_login` thiếu mật khẩu QA:** Không lưu mật khẩu rõ trong workspace (`BOOKINGONE_AUDIT_PASS` unset) -> ghi nhận trung thực `BLOCKED` cho `1a_login`, không reset/giả mạo, chạy E2E qua guest checkout thật.
- **Bẫy định nghĩa `FE05` (`per_room_night`):** Bộ giải kiểm tra giá trung bình mỗi phòng/đêm còn kịch bản mù `FE05` kiểm tra giá trần từng phòng — tuyệt đối không sửa ngược tập mù sau khi mở niêm phong; công bố trung thực.
