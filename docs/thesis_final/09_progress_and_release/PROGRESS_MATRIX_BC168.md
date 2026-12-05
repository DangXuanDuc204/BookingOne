# MA TRẬN ĐÁNH GIÁ TIẾN ĐỘ HOÀN THIỆN ĐỒ ÁN CÓ TRỌNG SỐ — BOOKINGONE (BC168)

> **Dự án:** BookingOne — Website đặt phòng khách sạn trực tuyến tích hợp hệ tư vấn gợi ý chọn phòng và đặt dịch vụ  
> **Phiên bản đối chiếu:** BC168 (`main@02384bf`, `2026-12-05T21:40:00+07:00`)  
> **Nguyên tắc chấm điểm:** Thang mốc rời rạc `0% / 25% / 50% / 75% / 100%`, đối chiếu song song **TRƯỚC BC168 (sau BC167)** và **SAU BC168**. Không thổi phồng lên `100%` tổng thể; tách biệt tuyệt đối giữa **Sẵn sàng bảo vệ đồ án** và **Sẵn sàng thương mại hóa**.

---

## 1. Bảng Tổng Hợp 9 Chỉ Số Bắt Buộc (BC168 Section IX)

| STT | Chỉ số bắt buộc | Trước BC168 (Sau BC167) | Sau BC168 | Ghi chú kiểm chứng |
| :-: | :--- | :---: | :---: | :--- |
| **1** | **Tiến độ sản phẩm phần mềm** | `87.50%` | **`87.50%`** | `61.25 / 70.00` điểm trọng số (BC168 đã bổ sung xử lý `OBS-02` và `49/49 pytest`, giữ mức trung thực `75%` ở 3 hạng mục có giới hạn local/dữ liệu) |
| **2** | **Tiến độ bản thảo khóa luận** | `0.00%` | **`75.00%`** | Trạng thái `NEED_ACADEMIC_REVIEW`: hoàn chỉnh bản thảo có bằng chứng, chờ lời cảm ơn/cam đoan cá nhân, kiểm tra in ấn TDMU & GVHD duyệt |
| **3** | **Tiến độ hồ sơ UML / ERD / Data Dictionary** | `12.50%` | **`100.00%`** | `10.00 / 10.00` trọng số (`25/25` UML + `9/9` ERD + `DATA_DICTIONARY_BC168.md` đủ `60` bảng, `3` views, `74` FKs) |
| **4** | **Tiến độ phần AI & thực nghiệm** | `69.23%` | **`80.77%`** | `(7.50 + 3.00) / 13.00` trọng số: Phần mềm AI `75%` (VND `CHUA_DU_DU_LIEU`) + Chương thực nghiệm AI `100%` |
| **5** | **Tiến độ slide, kịch bản demo & Q&A** | `0.00%` | **`100.00%`** | `10.00 / 10.00` trọng số (`15` slide PPTX + Speaker Notes + Demo 10–12 phút + `46` Q&A phản biện) |
| **6** | **Tiến độ hoàn thiện đồ án tổng thể có trọng số** | `65.00%` | **`90.50%`** | Tăng **`+25.50%`** sau BC168; không thổi phồng `100%` |
| **7** | **Mức độ sẵn sàng nộp khóa luận** | `NOT_READY` | **`NEED_ACADEMIC_REVIEW`** | Cần rà soát học thuật của GVHD và hoàn thiện trang thủ tục cá nhân trước khi đóng quyển |
| **8** | **Mức độ sẵn sàng bảo vệ đồ án** | `READY_FOR_THESIS_DEFENSE_WITH_DOCUMENTED_LOCAL_LIMITATIONS` | **`READY_FOR_THESIS_DEFENSE_WITH_DOCUMENTED_LOCAL_LIMITATIONS`** | **`0 / 17`** hạng mục chặn bảo vệ; đủ toàn bộ phần mềm, hồ sơ thiết kế, slide và Q&A |
| **9** | **Mức độ sẵn sàng thương mại hóa** | `COMMERCIAL_GOLIVE_BLOCKED` | **`COMMERCIAL_GOLIVE_BLOCKED`** | **`10 / 17`** hạng mục chặn thương mại — **tách riêng hoàn toàn, KHÔNG gộp vào điểm đồ án** |

---

## 2. Chi Tiết Ma Trận Chấm Điểm Có Trọng Số (14 Hạng Mục / 3 Nhóm)

| Nhóm | Mã | Hạng mục đánh giá | Trọng số | Trước BC168 | Sau BC168 | Điểm trước | Điểm sau | Chênh lệch | Bằng chứng & Lý do chấm điểm trung thực |
| :--- | :-: | :--- | ---: | ---: | ---: | ---: | ---: | ---: | :--- |
| **Nhóm 1: Sản phẩm phần mềm (70%)** | `G1-01` | Kiến trúc hệ thống & 4 vai trò nghiệp vụ | `15%` | `100%` | `100%` | `15.00%` | `15.00%` | `0.00%` | Kiến trúc 3 tầng PHP 8.0.30 + MariaDB 10.4.32 + Flask 3.1.1; đủ 4 vai trò (`customer`, `hotel_admin`, `operator`, `admin`); MapLibre + Haversine; responsive UI. |
| | `G1-02` | Nghiệp vụ cốt lõi & Tài chính | `15%` | `75%` | `75%` | `11.25%` | `11.25%` | `0.00%` | Đặt phòng `FOR UPDATE`, VNPAY Sandbox IPN `C9`, đối soát `6/6` phạm vi & `18/18` file xuất khớp 100%. Giữ `75%` do VNPAY/OAuth/SMTP là local sandbox và `OA-07` (`#3/#4`, `5,280,000đ`) vẫn `NEED_OWNER_CONFIRMATION`. |
| | `G1-03` | CSDL & Toàn vẹn dữ liệu | `10%` | `100%` | `100%` | `10.00%` | `10.00%` | `0.00%` | `60 BASE TABLEs` (`39 Core + 21 Audit/Ops`), `3 VIEWs`, `74` FKs, `204` indexes, `32/32` bất biến PASS, SHA-256 bất biến. |
| | `G1-04` | AI gợi ý & Thực nghiệm giá | `10%` | `75%` | `75%` | `7.50%` | `7.50%` | `0.00%` | Hybrid `0.40/0.25/0.20/0.15`, `#96` hai chiều, fail-closed `403`, 44q + `IC-1..IC-5`, Kaggle EUR `XGBoost MAE 26.02 EUR / R² 0.5815`, `OBS-02` đã tách `103` vs `102` (`49/49 pytest`). Giữ `75%` do ML giá VNĐ là `CHUA_DU_DU_LIEU` (`0/4` cổng). |
| | `G1-05` | Bảo mật & Phân quyền | `10%` | `75%` | `75%` | `7.50%` | `7.50%` | `0.00%` | `bcrypt 14/14`, `70/70` RBAC PASS, tách `bookingone_app`/`bookingone_ai_ro`, NTFS ACL 3 principals, CSRF + `AuthPwdFp`. Giữ `75%` do XAMPP bind `0.0.0.0:80`/`[::]:3306` và tài khoản `#1..#5` cần `NEED_OWNER_RESET` nếu mở ngoài localhost. |
| | `G1-06` | Tự động hóa & Kiểm thử | `10%` | `100%` | `100%` | `10.00%` | `10.00%` | `0.00%` | Rolling Calendar 365 ngày (`LIVE_APPLY_NOOP`) & Release Expired Holds `PT5M` (`1,136/1,136`, `paid_immune=1`); BC167 `177/177` + BC168 `49/49 pytest`. |
| **Cộng Nhóm 1** | | **Sản phẩm phần mềm** | **`70%`** | **`87.50%`** | **`87.50%`** | **`61.25%`** | **`61.25%`** | **`0.00%`** | |
| **Nhóm 2: Hồ sơ thiết kế & Khóa luận (20%)** | `G2-01` | RTM & Tài liệu yêu cầu | `4%` | `25%` | `100%` | `1.00%` | `4.00%` | `+3.00%` | `RTM_BC168.{json,md,csv}` (`42` yêu cầu), `01_Chuc_Nang_He_Thong_BC168.{md,docx}`, `FOUR_ROLES_CATALOG_AND_LIMITATIONS_BC168.md`. |
| | `G2-02` | 25 UML & Đặc tả UC | `5%` | `0%` | `100%` | `0.00%` | `5.00%` | `+5.00%` | `25/25` sơ đồ UML (`100` tệp `.mmd/.puml/.svg/.png`) + `USE_CASE_SPECIFICATIONS_BC168.md`. |
| | `G2-03` | 9 ERD & Data Dictionary | `5%` | `25%` | `100%` | `1.25%` | `5.00%` | `+3.75%` | `9/9` sơ đồ ERD (`erd_00..erd_08`) + `DATA_DICTIONARY_BC168.md` (`60` bảng, `3` views, `74` FKs). |
| | `G2-04` | Chương thực nghiệm AI | `3%` | `50%` | `100%` | `1.50%` | `3.00%` | `+1.50%` | `AI_CHAPTER_AND_EXPERIMENTS_BC168.md` + `5` biểu đồ PNG + `5` bảng CSV + `VERIFIED_REFERENCES_BC168.md`. |
| | `G2-05` | Bản thảo khóa luận DOCX + Hướng dẫn | `3%` | `0%` | `75%` | `0.00%` | `2.25%` | `+2.25%` | Bản thảo DOCX có bằng chứng + `OPERATIONS_SECURITY_ROLLBACK_BC168.md`; giữ `75%` (`NEED_ACADEMIC_REVIEW`) chờ lời cảm ơn/cam đoan cá nhân, kiểm tra in ấn TDMU & GVHD duyệt. |
| **Cộng Nhóm 2** | | **Hồ sơ thiết kế & Khóa luận** | **`20%`** | **`18.75%`** | **`96.25%`** | **`3.75%`** | **`19.25%`** | **`+15.50%`** | |
| **Nhóm 3: Slide, Demo & Chuẩn bị bảo vệ (10%)** | `G3-01` | Slide bảo vệ PPTX | `4%` | `0%` | `100%` | `0.00%` | `4.00%` | `+4.00%` | `BookingOne_Slide_Bao_Ve_BC168.pptx` (`15` slide 16:9, nhúng sơ đồ/UI sạch PII) + `SLIDE_SPEAKER_NOTES_AND_OUTLINE_BC168.md`. |
| | `G3-02` | Kịch bản demo & Fallback | `3%` | `0%` | `100%` | `0.00%` | `3.00%` | `+3.00%` | `DEMO_SCRIPT_BC168.md` (10–12 phút từng phút cho 4 vai trò + đối chứng Scheduler + kịch bản dự phòng sự cố). |
| | `G3-03` | Ngân hàng Q&A phản biện | `3%` | `0%` | `100%` | `0.00%` | `3.00%` | `+3.00%` | `DEFENSE_QA_BANK_BC168.md` (`46` Q&A có bằng chứng, phủ kín `20` chủ đề bắt buộc). |
| **Cộng Nhóm 3** | | **Slide, Demo & Chuẩn bị bảo vệ** | **`10%`** | **`0.00%`** | **`100.00%`** | **`0.00%`** | **`10.00%`** | **`+10.00%`** | |
| **TỔNG CỘNG** | **ALL** | **TỔNG TIẾN ĐỘ ĐỒ ÁN CÓ TRỌNG SỐ** | **`100%`** | **`65.00%`** | **`90.50%`** | **`65.00%`** | **`90.50%`** | **`+25.50%`** | **Sẵn sàng bảo vệ đồ án; Thương mại hóa tách riêng (`COMMERCIAL_GOLIVE_BLOCKED`)** |

---

## 3. Lý Do Không Thổi Phồng Lên `100%` & Ranh Giới Thương Mại Hóa

1. **Bản thảo khóa luận (`75%` — `NEED_ACADEMIC_REVIEW`):** Toàn bộ nội dung kỹ thuật, sơ đồ, bảng biểu và số liệu đã được sinh đầy đủ và đối soát, nhưng sinh viên vẫn cần bổ sung trang lời cảm ơn/lời cam đoan cá nhân, rà soát quy chuẩn in ấn TDMU và lấy chữ ký xác nhận học thuật của Giảng viên hướng dẫn.
2. **AI gợi ý & Thực nghiệm giá (`75%`):** Thuật toán Hybrid, bảo vệ `#96`, kiểm chứng `44` truy vấn + `IC-1..IC-5` và benchmark Kaggle EUR (`XGBoost`) đã hoàn tất; riêng bài toán dự đoán giá VNĐ trung thực giữ trạng thái `CHUA_DU_DU_LIEU` (`0/4` cổng) để chống thổi phồng dữ liệu phẳng `367×`.
3. **Nghiệp vụ & Bảo mật (`75%`):** Các luồng nghiệp vụ và bảo mật lõi đạt chuẩn bảo vệ (`0` lỗ hổng nghiêm trọng, `bcrypt 14/14`, `70/70` RBAC), nhưng các dịch vụ tích hợp ngoài (VNPAY, Google OAuth, Gmail SMTP) chạy ở môi trường Localhost/Sandbox, `OA-07` (`#3/#4`) chờ chủ dự án xác nhận bằng văn bản, và XAMPP local chưa cấu hình cho Internet công khai.
4. **Tách biệt Thương mại hóa (`COMMERCIAL_GOLIVE_BLOCKED`):** `10 / 17` điều kiện thương mại (hợp đồng đối tác thật `HOP_DONG_DOI_TAC = 0`, biểu phí hoa hồng `CAU_HINH_HOA_HONG = 0`, `VNPAY_ALLOW_PRODUCTION = 0`, xoay vòng bí mật `SEC-01..SEC-07`, tên miền HTTPS, bản quyền ảnh đối tác `OA-14`, dữ liệu ML VNĐ...) được theo dõi độc lập và không làm sai lệch đánh giá hoàn thiện đồ án tốt nghiệp.
