# HANDOFF — BookingOne (Chốt Hồ sơ Thiết kế, Thực nghiệm AI & Phiên bản Bảo vệ BC168)

## 1. Trạng thái phiên bản & Kiểm định
- **Hệ thống chính duy nhất:** `D:\Do_An_Tot_Nghiep\BookingOne` (Apache `:80`, MariaDB `10.4.32` `:3306` DB `ql_datphongkhachsan` gồm `60` bảng [`39` core + `21` ops/audit] + `3` view + `74` FK, Flask AI `:5000` qua `bookingone_ai_ro`, đồng bộ `+07:00`, `14` DBs — `0` DB test/demo).
- **Kiểm định độc lập (Agent 08):** **`AUDIT_APPROVED` (`20/20`: `19 PASS`, `1 PASS_WITH_NOTE [C03]`, `0 FAIL`)**, `pytest 49/49` (BC168 gồm 2 test `OBS-02`), hồi quy BC167 `177/177` (đã gồm `47 pytest`, không cộng gộp trùng lặp).
- **Kết luận 3 tầng tách bạch:** Bảo vệ đồ án = **`READY_FOR_THESIS_DEFENSE_WITH_DOCUMENTED_LOCAL_LIMITATIONS`** (`0` chặn); Nộp bản thảo = **`NEED_ACADEMIC_REVIEW`**; Thương mại hóa = **`COMMERCIAL_GOLIVE_BLOCKED`** (`10/17` chặn, tách riêng).
- **Git & Báo cáo duy nhất:** Nhánh `main`, commit nội bộ sạch nối tiếp `02384bf` (`0` remote, `0` push, `0` bí mật/PII/BOM; chi tiết tại `docs/release_manifest_bc168.json`). Báo cáo PDF duy nhất: `D:\Do_An_Tot_Nghiep\tổng hợp các thống kê báo cáo\168_Swarm_Doi_Chieu_De_Cuong_Hoan_Thien_Ho_So_Va_Chot_Phien_Ban_Bao_Ve_BookingOne.pdf`.

## 2. Tiến độ trọng số (Trước BC168 → Sau BC168)
- **Sản phẩm phần mềm (70%):** `87.50%` → `87.50%` (`61.25/70`); đã xử lý `OBS-02` (`/api/price-model-status` tách `research_snapshot 103` SHA-256 bất biến vs `live_runtime_stats 102`, `CHUA_DU_DU_LIEU`, Checkout dùng `mysql_gia_phong`).
- **Hồ sơ thiết kế & Khóa luận (20%):** `18.75%` → `96.25%` (`19.25/20`): RTM `100%`, UML/ERD/Dictionary `100%`, Chương AI `100%` (tổng AI & thực nghiệm `80.77%`), Bản thảo khóa luận DOCX `75.00%` (`NEED_ACADEMIC_REVIEW`).
- **Slide, Kịch bản Demo & Q&A (10%):** `0.00%` → `100.00%` (`10/10`).
- **Tổng tiến độ trọng số đồ án:** **`65.00%` → `90.50%` (`+25.50%`)** — trung thực, không thổi phồng lên `100%` (chi tiết tại `docs/thesis_final/09_progress_and_release/PROGRESS_MATRIX_BC168.json`).

## 3. Bộ hồ sơ khóa luận & thiết kế (`docs/thesis_final/`)
- `01_requirements/`: RTM `42` yêu cầu (`27 MET_FULL`, `7 MET_WITH_SUBSTITUTION`, `5 MET_LOCAL_SANDBOX`, `3 PARTIAL_DATA_LIMITED`), `01_Chuc_Nang_He_Thong_BC168.md/.docx`, danh mục 4 vai trò (tài liệu gốc không bị ghi đè).
- `02_system_design/` & `03_database_design/`: `25` sơ đồ UML (`100` tệp `.mmd/.puml/.svg/.png`) + `10` đặc tả UC; Từ điển CSDL `60` bảng + `3` view + `74` FK (`DATA_DICTIONARY_BC168.md/.csv/.json`) + `9` sơ đồ ERD (`36` tệp).
- `04_ai_experiments/`: Chương 4 AI đầy đủ công thức, ví dụ tính tay `LP#1..#6`, `44` truy vấn, `IC-1..IC-5`, Kaggle EUR (`XGBoost MAE 26.0158 EUR / R² 0.5815`), VND `CHUA_DU_DU_LIEU`, `5` biểu đồ 300 DPI, `6` tài liệu tham khảo thật.
- `05_thesis_manuscript/` & `06_user_guides/`: Bản thảo Word chỉnh sửa được `BookingOne_Khoa_Luan_Tot_Nghiep_Draft_BC168.docx` (`7.51 MB`, `21` hình) + 3 tài liệu Cài đặt, Sử dụng 4 vai trò và Vận hành/Bảo mật/Rollback chọn lọc.
- `07_defense_slides/` & `08_demo_and_questions/`: `BookingOne_Slide_Bao_Ve_BC168.pptx` (`15` slide 16:9, `12` hình, `15/15` speaker notes), `DEMO_SCRIPT_BC168.md` (`10–12` phút + `5` fallback), `DEFENSE_QA_BANK_BC168.md` (`46` Q&A).

## 4. Hạng mục cần Sinh viên / GVHD rà soát & Hạn chế trung thực
- **Cần Sinh viên & GVHD (Dương Thị Kim Chi) thực hiện trước nộp chính thức:** Tự viết Lời cam đoan/Lời cảm ơn (đang để `[PLACEHOLDER]`), kiểm tra dàn trang in ấn quy chuẩn TDMU trong bản thảo DOCX, điền số điện thoại cá nhân bản nộp nội bộ (đã chủ động che trong kho mã/báo cáo), và ký duyệt học thuật.
- **Hạn chế trung thực giữ nguyên:** `OA-07` (`#3/#4` & `TX #3/#4` tiền mặt `5.280.000đ`) vẫn `NEED_OWNER_CONFIRMATION`; mô hình giá VNĐ là `CHUA_DU_DU_LIEU`; VNPAY/OAuth/SMTP chạy Sandbox local; `10/17` hạng mục thương mại giữ trạng thái `COMMERCIAL_GOLIVE_BLOCKED`.

## 5. Vận hành nhanh & Bẫy đã phòng ngừa
- **Khởi động hệ thống trình diễn:** Chạy `scripts/start_bookingone.ps1`, kiểm tra Apache `:80` (`http://localhost/BookingOne/`), MariaDB `:3306`, Flask `:5000` (`/api/health` = `200`, `/api/price-model-status` tách `103` vs `102`), và 2 Scheduled Task (`BookingOne_ExtendRollingCalendar` `365d LIVE_APPLY_NOOP`, `BookingOne_ReleaseExpiredHolds` `PT5M` `1,138/1,138 completed`, `paid_immune=1`).
- **Quy tắc bảo vệ dữ liệu:** Không chạy `git reset --hard`, không sửa tay ảnh chụp nghiên cứu `bookingone_vnd_price_quality_report.json` (`SHA-256 c85b7fa6...`), không cộng gộp `47 pytest` vào `177` BC167, và chỉ dùng Selective Rollback trong `06_user_guides/OPERATIONS_SECURITY_ROLLBACK_BC168.md` khi phục hồi sự cố.
