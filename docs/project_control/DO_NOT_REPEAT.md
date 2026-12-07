# DO NOT REPEAT — DANH SÁCH CHỐNG LÀM LẠI (BC1–BC178)
- Cập nhật: `2026-12-07T23:12:00+07:00` (`bc178-qa-director`) | Dựa trên `286/286` báo cáo (`BC1–BC177`, SHA-256 toàn vẹn) + toàn bộ bằng chứng `evidence/bc178/`.

## Quy tắc tuyệt đối (Bất biến)
1. KHÔNG tạo database test/demo/clone/staging (bị Chủ dự án bác bỏ dứt khoát từ BC161).
2. KHÔNG tạo website phụ hoặc redesign tùy tiện 4 cổng giao diện đã ổn định (BC135–BC146).
3. KHÔNG huấn luyện lại mô hình AI Kaggle EUR hay bịa/nhân bản dữ liệu giá VNĐ (`CHUA_DU_DU_LIEU`, `62/12/0`, `is_ml_prediction=false`).
4. KHÔNG chạy lại `OA-01`, `OA-02`, `OA-03`, `OA-13` và KHÔNG chạm đơn bảo vệ `#2`, `#427`, `#429` hoặc `OA-07` (`#3/#4` tiền mặt `5.280.000đ`).
5. KHÔNG ghi/chỉnh sửa `docs/thesis_final/*` (`PAUSED`, `0` diff) cho đến khi Chủ dự án xác nhận `OWNER_ACCEPTED`.
6. KHÔNG dùng `git reset --hard`, KHÔNG push remote (`0` remote), KHÔNG lộ PII/secret, và KHÔNG tuyên bố `COMMERCIAL_GOLIVE_READY` / `OWNER_ACCEPTED` / xuất PDF 100% (Mục XXXI `PROHIBITED`).

## 35 Hạng mục Kế thừa Đã Khóa (BC1–BC168)
1. `[BC1–55]` Không làm lại khóa tồn phòng `PHONG_TON` `FOR UPDATE`, bộ lọc tiện nghi/sức chứa, Haversine/Hybrid/Service AI, chuẩn hóa ENUM thanh toán, mobile `.hcard`/`#quickChatWidget`, 4-role RBAC & hoàn tiền/đổi ngày.
2. `[BC56–82]` Không cấu hình lại Gmail SMTP, coupon/anti-double-refund, offline Chart.js/FA/Fonts, `bookingone_app` least privilege, Google OAuth localhost base, cô lập 46 demo ẩn, tích hợp Hybrid AI.
3. `[BC83–110]` Không làm lại giao diện Traveloka 4 cổng, MapLibre + OpenFreeMap + Vietnam GeoJSON, tìm kiếm đa phòng/tuổi trẻ em, quy trình yêu cầu đặt phòng, 5 chế độ cọc/hủy bất biến, VNPAY Refund `GET_LOCK`, OAuth hardening & 7 loại email SMTP.
4. `[BC111–149]` Không làm lại thiết kế UI đông cứng BC136–146, không khôi phục 188 đường dẫn gallery đã xóa BC78.1, không làm lại UTF-8 BOM, khóa xác nhận đơn chưa cọc, pipeline Late Payment -> `HOANTIEN`, No-Show +2h, khóa 409 kiểm duyệt ảnh.
5. `[BC150–168]` Không làm lại tăng cường bảo mật BC166 (`14/14` bcrypt, `bookingone_ai_ro`, NTFS ACLs), kích hoạt BC167, hay tạo lại gói `docs/thesis_final/`.

## 7 Quy tắc Chống Làm Lại Mới Bổ Sung từ BC173–BC178 (#36–#42)
36. `[BC175–178]` **KHÔNG phá vỡ `102/102` strict CSP `script-src-attr 'none'`** và **KHÔNG đưa lại `maps.googleapis.com` hoặc `Leaflet`** vào bất kỳ tệp PHP/JS/config nào (`100%` self-hosted MapLibre GL JS v4.7.1 + `ajax/geocode-cache.php`).
37. `[BC177–178]` **KHÔNG dùng lại ảnh đồ họa/AI/CGI/placeholder trong 4 bảng hiển thị chính** (`ANH_KHACHSAN`, `ANH_LOAI_PHONG`, `CAM_NANG_DU_LICH`, `TINH_THANH`) và **KHÔNG trộn giường tầng (`bunk_bed`) vào `extra_bed`** (`18` nhóm / `74` ảnh phòng thật, `1.865` đối soát 3 chiều `v2.4-bc178`, Guard 1E HTTP `422`, `commercial_verified=0`).
38. `[BC178]` **KHÔNG dùng `COALESCE(So_Nguoi_Lon_Toi_Da, Tong_Suc_Chua_Toi_Da)` hay giá trị mặc định `2`** — mọi tầng PHP & Python phải gọi hợp đồng 4 trạng thái chuẩn (`capacity-fit-functions.php` & `bo_giai_to_hop_phong.py`, `7.578/7.578` khớp 100%) và chỉ cho đặt ngay khi `VERIFIED_FIT` + `mo_ban`.
39. `[BC178]` **KHÔNG gán `Toa_Do_Uoc_Luong=0` khi thiếu >=2 nguồn độc lập đồng thuận <=300m** — giữ trung thực `#257` & `#265` ở `phuong_xa` ước lượng (`283/296` chính xác, `13` ước lượng) cho tới khi có xác minh đối tác/OSM thực tế.
40. `[BC178]` **KHÔNG để sót phòng vật lý thử nghiệm trong bảng `PHONG`** — mọi bài test PMS phải dọn sạch trong `try/finally` bảo toàn `PHONG=0`, và mọi bài kiểm thử tài khoản QA phải khôi phục bcrypt hash bit-for-bit.
41. `[BC178]` **KHÔNG lặp lại các probe `VNPAY Sandbox QueryDR code=99`** (đã có bằng chứng 17 phép đo và ticket hỗ trợ sẵn sàng) và **KHÔNG trộn kiểm thử cục bộ (`5->15->30 CCU` / TX rollback) thành tuyên bố sẵn sàng Production/Thương mại**.
42. `[BC178]` **KHÔNG dùng nhầm tên cột cũ `Bao_Gom_Trong_Gia` (đúng là `Bao_Gom_Trong_Gia_Phong`) hoặc `THANHTOAN.Phuong_Thuc` (đúng là `Cong_Thanh_Toan`)**, và luôn giữ rõ phân tách 3 tầng độ trễ AI (Cold / Warm / Waitress E2E) cùng nhãn `domain_rule_specification_benchmark (agent_authored)`.
