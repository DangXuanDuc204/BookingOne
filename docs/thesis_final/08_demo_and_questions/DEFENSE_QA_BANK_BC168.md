# NGÂN HÀNG CÂU HỎI PHẢN BIỆN BẢO VỆ KHÓA LUẬN — BOOKINGONE (BC168)

> **Tổng số câu hỏi:** **`46` câu hỏi & câu trả lời có bằng chứng** (phủ kín `20/20` chủ đề bắt buộc của Hội đồng + `26` câu hỏi chuyên sâu về Kiến trúc, CSDL, Nghiệp vụ, Tài chính, AI/ML, Bảo mật, RBAC, UX và Phương pháp nghiên cứu).  
> **Nguồn đối chiếu:** Mã nguồn `BookingOne` (`main@02384bf`), `RTM_BC168.json`, `DATA_DICTIONARY_BC168.md`, `AI_CHAPTER_AND_EXPERIMENTS_BC168.md`, `OPERATIONS_SECURITY_ROLLBACK_BC168.md`, `release_manifest_bc167.json`, `PROGRESS_MATRIX_BC168.json`.  
> **Cam kết bảo mật:** `0` mật khẩu thật, `0` bí mật cấu hình, `0` số điện thoại/email cá nhân thô.

---

## Mục Lục Nhanh 20 Chủ Đề Bắt Buộc

| Chủ đề | Câu số | Chủ đề | Câu số |
| :--- | :-: | :--- | :-: |
| 1. PHP + MariaDB + Flask vs ASP.NET MVC 5 | **Q01** | 11. 5 tiêu chí độc lập `IC-1..IC-5` & Hybrid không thắng hết | **Q24** |
| 2. `FOR UPDATE` chống overbooking | **Q08** | 12. Late checkout `#96` hai chiều & `exclude_booking_id` 403 | **Q25** |
| 3. Xử lý trễ VNPAY IPN (Criterion 9) | **Q09** | 13. Tại sao XGBoost EUR không dùng tính giá Checkout VNĐ | **Q26** |
| 4. Giữ phòng `PT5M` miễn nhiễm đơn đã thanh toán | **Q15** | 14. Tại sao ML VNĐ là `CHUA_DU_DU_LIEU` (chống inflation) | **Q27** |
| 5. Rolling Calendar 365 ngày & `LIVE_APPLY_NOOP` | **Q16** | 15. Giải thích `OBS-02` (`snapshot 103` vs `live 102`) | **Q28** |
| 6. CSDL 60 bảng + 3 views vs BC166 báo 35 bảng | **Q18** | 16. `bcrypt 14/14`, bỏ plaintext & cấu hình ngoài webroot | **Q33** |
| 7. 74 FK vật lý vs quan hệ logic ứng dụng | **Q19** | 17. Đối soát tài chính & `OA-07` (`#3/#4`) `NEED_OWNER_CONFIRMATION` | **Q38** |
| 8. Tách `bookingone_app` và `bookingone_ai_ro` | **Q20** | 18. Tại sao `177/177` (BC167) & `49/49` (BC168) không cộng thành 226 | **Q41** |
| 9. Tại sao Hybrid (`0.40/0.25/0.20/0.15`) thay vì DL/CF | **Q22** | 19. Bảo vệ (`READY...`) vs Thương mại (`COMMERCIAL_GOLIVE_BLOCKED`) | **Q42** |
| 10. `Proxy NDCG@5` & `proxy circularity (r=0.9516)` | **Q23** | 20. Hạn chế lớn nhất & lộ trình phát triển sau tốt nghiệp | **Q43** |

---

## Phần I. Kiến Trúc Hệ Thống, Công Nghệ & Bản Đồ (Q01 – Q07)

### Q01. *(Chủ đề bắt buộc #1)* Tại sao hệ thống dùng PHP + MariaDB + Flask thay vì ASP.NET MVC 5 như tài liệu đặc tả cũ?
- **Trả lời:** Tài liệu `01_Chuc_Nang_He_Thong.docx` (v17) dùng ASP.NET MVC 5 + EF5 + SQL Server chỉ là bản đặc tả tham khảo cũ (3 phân khu, 27+ bảng, chưa có Operator và chưa có AI). Đề cương khóa luận chính thức `4_DangXuanDuc.docx` (Mục 5.2) cho phép triển khai bằng **PHP thuần + MySQL/MariaDB** kết hợp **Python** cho hệ tư vấn AI. Thực tế BookingOne dùng **Native PHP 8.0.30 + PDO** (kiểm soát trực tiếp giao dịch SQL `FOR UPDATE` và `GET_LOCK`), **MariaDB 10.4.32** (`ql_datphongkhachsan`) và **Flask 3.1.1 (`:5000`)** để tận dụng trực tiếp `NumPy`, `Scikit-learn`, `XGBoost` mà không phải viết lại thuật toán ML bằng PHP.
- **Bằng chứng:** `RTM_BC168.md` (Mục 2.1), `01_Chuc_Nang_He_Thong_BC168.md`, `arch_01_system_deployment.png`.

### Q02. Tại sao dùng Native PHP + PDO thay vì Laravel như ghi chú ngắn ở Mục 6 Đề cương?
- **Trả lời:** Mục 5.2 Đề cương ghi rõ `PHP (Laravel Framework hoặc PHP thuần)`. Chọn Native PHP + PDO theo cấu trúc mô-đun (`classes/`, `includes/`, `admin/`, `router.php`) giúp kiểm soát minh bạch từng câu lệnh SQL trong giao dịch nguyên tử (`BEGIN`/`SELECT ... FOR UPDATE`/`COMMIT`/`SAVEPOINT`), giảm tầng trừu tượng ORM khi tối ưu khóa tồn phòng, chạy nhẹ ổn định trên XAMPP Windows và đã được ghi nhận công khai là 1 trong 3 thay thế kỹ thuật minh bạch trong `RTM_BC168.json`.

### Q03. Tại sao tách dịch vụ AI sang Flask (`127.0.0.1:5000`) thay vì gọi script Python bằng `exec()` từ PHP?
- **Trả lời:** Gọi `exec()` mỗi request phải khởi động lại tiến trình Python và nạp lại thư viện `NumPy`/`Pandas`/`XGBoost` (tốn hàng giây và dễ rò rỉ command injection). Chạy Flask REST API dài hạn trên loopback `127.0.0.1:5000` giữ độ trễ trung vị `p50` chỉ **`3.006 ms`** (Track 1) đến **`5.711 ms`** (Track 2), tách biệt quyền CSDL (`bookingone_ai_ro`), và cho phép hệ thống web PHP vẫn hoạt động độc lập (Graceful Degradation) nếu dịch vụ AI bảo trì.

### Q04. Nếu dịch vụ Flask AI (`:5000`) bị tắt đột ngột thì khách hàng có đặt phòng được không?
- **Trả lời:** **Có.** Toàn bộ luồng tìm kiếm SQL (`tim-kiem.php`), xem chi tiết khách sạn (`chi-tiet-khach-san.php`), tính giá Checkout từ `GIA_PHONG`, kiểm tra tồn phòng hai chiều `#96` trong PHP (`checkRoomAvailability()`), tạo đơn `xu-ly-dat-phong.php` và thanh toán VNPAY đều vận hành 100% độc lập trên PHP + MariaDB. Chỉ tính năng xếp hạng gợi ý AI trên `goi-y-khach-san.php` tạm ngưng và báo trạng thái rõ ràng.

### Q05. Tại sao thay Google Maps / Distance Matrix API bằng MapLibre GL JS + OpenFreeMap + Nominatim + Haversine?
- **Trả lời:** Google Maps JS API và Distance Matrix API yêu cầu thẻ tín dụng Google Cloud Billing và giới hạn quota. Thay thế bằng **MapLibre GL JS** (`assets/vendor/maplibre/`), **OpenFreeMap** (dự phòng raster OSM), **Nominatim** và công thức cầu lớn **Haversine (`R = 6,371.0 km`)** hoàn toàn miễn phí, nhất quán với Mục 5.1 Đề cương (*"Haversine / Google Distance API"*), tránh rủi ro khóa key lúc bảo vệ. Hạn chế trung thực là Haversine đo khoảng cách đường chim bay thay vì tuyến đường bộ thực tế.

### Q06. Đồng bộ múi giờ giữa PHP, MariaDB và Flask AI được xử lý như thế nào?
- **Trả lời:** Cả ba tầng đều khóa chuẩn múi giờ Việt Nam **`Asia/Ho_Chi_Minh` (`UTC+07:00`)**: PHP thiết lập `date_default_timezone_set('Asia/Ho_Chi_Minh')` và `SET time_zone = '+07:00'`, còn Flask AI chạy `SET time_zone = '+07:00'` trên kết nối MySQL và xác nhận qua `GET /api/health` (`mysql_session_tz: "+07:00"`). Điều này ngăn lỗi lệch ngày check-in/check-out hoặc hết hạn giữ chỗ 15 phút khi qua nửa đêm.

### Q07. Thiết kế giao diện Responsive của BookingOne được kiểm chứng ra sao?
- **Trả lời:** Toàn bộ giao diện 4 vai trò dùng hệ thống CSS chuẩn hóa (`design-system.css`, `responsive.css`, `admin-v2.css`) kết hợp mobile drawer (`includes/user-sidebar.php`, `admin-shell-top.php`) và font cục bộ Inter/FontAwesome. Đã kiểm chứng trực tiếp bằng ảnh chụp desktop (`1440×1180`) và mobile (`390×844` — `02_admin_tong_dashboard_mobile.png`) trong `screenshots_manifest_bc167.json`.

---

## Phần II. Nghiệp Vụ Đặt Phòng, VNPAY & Tự Động Hóa (Q08 – Q17)

### Q08. *(Chủ đề bắt buộc #2)* Tại sao đặt phòng dùng `SELECT ... FOR UPDATE` để chống overbooking?
- **Trả lời:** Khi hai khách đặt cùng 1 loại phòng cho cùng khoảng ngày trong cùng mili-giây, nếu chỉ kiểm tra `SELECT` thường rồi mới `UPDATE`, cả hai đều thấy còn `1` phòng và cùng trừ tồn gây bán vượt (`overbooking`, `So_Phong_Con_Trong < 0`). BookingOne mở giao dịch SQL (`BEGIN`), khóa bi quan toàn bộ các dòng `PHONG_TON` theo từng đêm `[check_in, check_out)` bằng **`SELECT ... FOR UPDATE`** (theo thứ tự khóa nhất quán để tránh deadlock), kiểm tra lại tồn hiệu dụng trừ quỹ `#96`, cập nhật tồn và tạo đơn nguyên tử rồi mới `COMMIT`.
- **Bằng chứng:** `seq_04_booking_stock_lock_for_update.png`, `booking_khach_san/xu-ly-dat-phong.php`.

### Q09. *(Chủ đề bắt buộc #3)* Tại sao xử lý trễ VNPAY IPN (Criterion 9) lại bảo vệ giao dịch?
- **Trả lời:** Giả sử khách tạo đơn VNPAY lúc 10:00 (giữ chỗ 15 phút), tới 10:16 chưa thanh toán nên Scheduler hủy đơn và trả phòng lại cho khách B đặt. Nếu lúc 10:18 bản tin VNPAY IPN thành công mới đến trễ, một hệ thống ngây thơ sẽ tự đổi đơn cũ sang `da_xac_nhan`, gây **phục sinh đơn đã hủy** và overbooking nghiêm trọng. Chốt chặn **Criterion 9** trong `vnpay-ipn.php` kiểm tra nếu đơn đã ở trạng thái `da_huy` thì **tuyệt đối không phục sinh đơn**, ghi nhận trạng thái bất thường để Operator/Admin đối soát hoàn tiền thủ công cho khách.
- **Bằng chứng:** `seq_06_vnpay_sandbox_ipn_late_guard.png`, `booking_khach_san/vnpay-ipn.php`.

### Q10. VNPAY IPN đảm bảo tính idempotent (chống xử lý trùng lặp) bằng cách nào?
- **Trả lời:** Cổng VNPAY có thể gửi lại cùng một bản tin IPN nhiều lần nếu mạng chập chờn. `vnpay-ipn.php` xác thực chữ ký **HMAC-SHA512**, kiểm tra số tiền (`vnp_Amount / 100`) khớp với `THANHTOAN.So_Tien`, sau đó kiểm tra trạng thái giao dịch trong khóa giao dịch: nếu đã xác nhận thành công trước đó thì trả ngay **`RspCode = "02"`** (*Order already confirmed*) mà không cộng trùng doanh thu hay gửi trùng email.

### Q11. Cơ chế "Bất biến khi thất bại" (Failure Invariance) khi khách hàng đổi ngày đặt phòng hoạt động thế nào?
- **Trả lời:** Trong `xu-ly-doi-ngay-dat-phong.php`, khi khách đổi từ khoảng ngày cũ sang ngày mới, hệ thống dùng khóa mức 1 (`FOR UPDATE`) trên cả tập ngày cũ và ngày mới kết hợp **SQL `SAVEPOINT`**. Nếu bất kỳ đêm mới nào hết tồn phòng hiệu dụng (hoặc vướng `#96`), toàn bộ thao tác `ROLLBACK` hoàn toàn về trạng thái ban đầu: đơn cũ không bị mất giữ chỗ và tồn kho `PHONG_TON` bất biến 100%.
- **Bằng chứng:** `seq_07_reschedule_failure_invariance.png`.

### Q12. Tại sao cần bảng `DATPHONG_GIA_PHONG` tách riêng với `GIA_PHONG`?
- **Trả lời:** `GIA_PHONG` là bảng giá niêm yết thay đổi theo thời gian (Hotel Admin có thể tăng/giảm giá bất kỳ lúc nào). `DATPHONG_GIA_PHONG` đóng vai trò **snapshot bất biến** ghi nhận chính xác đơn giá từng đêm tại thời điểm khách đặt phòng, giúp hóa đơn, đối soát tài chính, tính hoa hồng và hoàn tiền sau này không bị sai lệch khi giá niêm yết thay đổi.

### Q13. Tại sao khách hàng chọn "Thanh toán đặt cọc" và hệ thống kiểm soát chính sách cọc thế nào?
- **Trả lời:** Chức năng đặt cọc (`includes/deposit-policy-functions.php`) cho phép khách chỉ thanh toán trước tỷ lệ cọc quy định qua VNPAY Sandbox, phần còn lại thanh toán tại khách sạn. Hệ thống chỉ cho phép đặt trực tuyến trên các khách sạn đã xác minh chính sách cọc (`Deposit_Policy_Verified = 1`) và theo dõi tách biệt `Net Collected` (đã thu) với `Pending Receivable` (còn phải thu).

### Q14. Luồng xử lý "Khách sạn tham khảo" (`reference`) khác gì "Khách sạn đặt trực tuyến" (`bookable`)?
- **Trả lời:** Danh mục `bookable` (`4` KS công khai, `6` loại phòng) có đủ hợp lệ lịch giá `GIA_PHONG` 365 ngày và tồn `PHONG_TON` nên đặt trực tuyến ngay. Danh mục `reference` (`125` KS, `421` loại phòng) chưa có lịch giá/tồn trực tiếp nên gán `bookable = false`, `actual_price_vnd = null` (không bịa giá), và chỉ cho khách gửi **Yêu cầu tư vấn đặt phòng** (`YEU_CAU_DAT_PHONG`) để Operator điều phối.

### Q15. *(Chủ đề bắt buộc #4)* Tại sao tác vụ giải phóng giữ phòng hết hạn (`PT5M`) phải miễn nhiễm với đơn đã thanh toán (`paid_immune`)?
- **Trả lời:** Trong thực tế có thể tồn tại độ trễ nhỏ giữa lúc giao dịch `THANHTOAN` đã chuyển sang `thanh_cong` (hoặc đơn đã đóng cọc một phần) và lúc trạng thái tổng hợp đơn cập nhật. Tiêu chí **C2 (`paid_immune`)** của `cron_release_expired_holds.php` buộc truy vấn lọc phải kiểm tra chéo bảng `THANHTOAN` (`NOT EXISTS` giao dịch thành công/đã thu tiền) trước khi hủy giữ chỗ quá 15 phút. Nhờ đó, trên `1,136/1,136` lượt chạy `COMPLETED`, tác vụ luôn đạt `paid_protected_count = 1` trên `16/16` lượt gần nhất và `0` lần hủy nhầm đơn đã thanh toán.
- **Bằng chứng:** `tech_fixes_bc168.json` (Task B), `seq_09_scheduler_release_expired_holds.png`.

### Q16. *(Chủ đề bắt buộc #5)* Tại sao cần Rolling Calendar 365 ngày và ý nghĩa của trạng thái `LIVE_APPLY_NOOP` là gì?
- **Trả lời:** BookingOne lưu giá (`GIA_PHONG`) và tồn kho (`PHONG_TON`) theo từng ngày cụ thể. Nếu không tự động nối dài lịch mỗi ngày, khi thời gian trôi qua khách hàng đặt phòng xa 6–12 tháng sẽ gặp lỗi thiếu dữ liệu giá/tồn. Tác vụ `BookingOne_ExtendRollingCalendar` chạy `02:15` hằng ngày ở chế độ `--apply --acquire-lock` để luôn giữ đủ `365` ngày tương lai (`2026-12-05..2027-12-04`, `2,190` dòng cho `6` LP). Trạng thái **`LIVE_APPLY_NOOP`** nghĩa là tác vụ đã chạy thật ở chế độ `--apply` (`exit_code = 0`, `ok = true`, `lock_acquired = true`), kiểm tra thấy toàn bộ `2,190` dòng giá và `2,190` dòng tồn đã phủ đủ 365 ngày nên chủ động không chèn thêm (`total_rows_added = 0`), và sinh viên **không gian lận chỉnh đồng hồ hệ thống** để ép ghi thêm dòng.
- **Bằng chứng:** `storage/logs/rolling_calendar_scheduler.log` (L29–L30), `seq_08_scheduler_rolling_calendar.png`.

### Q17. Khóa `GET_LOCK` trong MySQL dùng cho 2 tác vụ Scheduler giải quyết vấn đề gì?
- **Trả lời:** Nếu một lượt chạy trước chưa kết thúc (hoặc quản trị viên kích hoạt chạy tay trùng giờ lịch định kỳ), hai tiến trình chạy song song có thể cùng chèn trùng ngày hoặc cùng nhả tồn phòng 2 lần. `GET_LOCK` của MariaDB đảm bảo tại một thời điểm chỉ duy nhất 1 phiên bản của mỗi tác vụ được thực thi phần ghi (`mutual exclusion`), phiên bản đến sau sẽ thoát an toàn mà không làm hỏng dữ liệu.

---

## Phần III. Thiết Kế Cơ Sở Dữ Liệu & Toàn Vẹn Dữ Liệu (Q18 – Q21)

### Q18. *(Chủ đề bắt buộc #6)* Tại sao CSDL có 60 bảng + 3 views, trong khi đợt BC166 từng báo cáo 35 bảng?
- **Trả lời:** Con số `35` bảng trong báo cáo kiểm toán BC166 (`BC166-20`) là **tập con 35 bảng nghiệp vụ lõi** được chọn để tính dấu vân tay SHA-256 kiểm chứng tính bất biến dữ liệu lõi. Khi kiểm kê toàn bộ lược đồ vật lý trực tiếp từ `information_schema` của `ql_datphongkhachsan` ở BC167 và BC168, CSDL có chính xác **`60` `BASE TABLE`** (gồm **`39` bảng Core Business/Domain** và **`21` bảng Audit/History/Security/Operational Support** như `14` bảng `lich_su_*`, `email_log`, `phancong_admin_khachsan`, `password_reset_*`) cùng **`3` `VIEW`** (`view_datphong_gan_day`, `view_doanh_thu_ngay`, `view_khachsan_gia_thap_nhat`).
- **Bằng chứng:** `DATA_DICTIONARY_BC168.md` (Mục 1), `release_manifest_bc167.json`.

### Q19. *(Chủ đề bắt buộc #7)* Tại sao CSDL có cả 74 khóa ngoại vật lý lẫn quan hệ logic ở tầng ứng dụng?
- **Trả lời:** Đây là thiết kế toàn vẹn 2 lớp có chủ đích:
  1. **`74` Khóa ngoại vật lý (`FOREIGN KEY` InnoDB):** Cưỡng chế tuyệt đối ở tầng DBMS cho các chuỗi giao dịch cốt lõi (`khachsan -> loai_phong -> gia_phong/phong_ton`, `datphong -> datphong_phong/thanhtoan/huy_datphong/danhgia`) nhằm ngăn dữ liệu mồ côi.
  2. **`14` Quan hệ nghiệp vụ logic (tầng ứng dụng PHP):** Nằm chủ yếu ở các bảng nhật ký kiểm toán (`lich_su_ton_phong`, `lich_su_giu_phong`, `lich_su_kiem_duyet_loai_phong`, `lich_su_chinh_sach_thanh_toan`) và quy trình hồ sơ đối tác (`yeu_cau_hop_tac`, `hop_dong_doi_tac`) nhằm bảo toàn **dấu vết kiểm toán bất biến (immutable audit trail)** không bị `CASCADE` xóa mất hoặc khóa chéo khi lưu trữ lịch sử.
- **Bằng chứng:** `DATA_DICTIONARY_BC168.md` (Mục 3).

### Q20. *(Chủ đề bắt buộc #8)* Tại sao tách tài khoản CSDL `bookingone_app` và `bookingone_ai_ro`?
- **Trả lời:** Tuân thủ nguyên tắc **Đặc quyền tối thiểu (Least Privilege)**:
  - `bookingone_app@localhost`: Dành riêng cho ứng dụng Web PHP, chỉ cấp quyền DML (`SELECT, INSERT, UPDATE, DELETE`) trên `ql_datphongkhachsan`, không cấp quyền `DROP`/`ALTER`/`GRANT` và không dùng `root`.
  - `bookingone_ai_ro@localhost`: Dành riêng cho dịch vụ Flask AI (`:5000`), chỉ cấp duy nhất quyền **`SELECT`** và **`SHOW VIEW`**. Nhờ vậy, kể cả khi dịch vụ AI bị lỗi logic hay bị tấn công injection, nó **không bao giờ có quyền sửa giá phòng, trừ tồn kho hay thay đổi đơn đặt phòng**.
- **Bằng chứng:** `OPERATIONS_SECURITY_ROLLBACK_BC168.md`, `AI_CHAPTER_AND_EXPERIMENTS_BC168.md` (Mục 4.1.1).

### Q21. Ba SQL Views trong `ql_datphongkhachsan` dùng `SQL SECURITY INVOKER` để làm gì?
- **Trả lời:** Ba view (`view_datphong_gan_day`, `view_doanh_thu_ngay`, `view_khachsan_gia_thap_nhat`) được cấu hình `SQL SECURITY INVOKER` thay vì `DEFINER = root@localhost` để đảm bảo truy vấn chạy đúng theo quyền thực tế của tài khoản gọi (`bookingone_app` hoặc `bookingone_ai_ro`), tránh lỗi leo thang đặc quyền hoặc lỗi quyền definer khi sao lưu/khôi phục CSDL.

---

## Phần IV. Hệ Tư Vấn AI Hybrid, Thực Nghiệm 44 Truy Vấn & Học Máy Giá (Q22 – Q32)

### Q22. *(Chủ đề bắt buộc #9)* Tại sao AI gợi ý dùng Hybrid Scoring (`0.40/0.25/0.20/0.15`) thay vì Deep Learning hay Collaborative Filtering thuần?
- **Trả lời:** Trong bài toán đặt phòng khách sạn ở quy mô sàn mới/đồ án:
  1. **Vấn đề khởi đầu lạnh (Cold-Start):** Chưa có hàng chục nghìn lượt click/đặt phòng lịch sử trên từng người dùng để Collaborative Filtering hay Deep Learning học ma trận tương tác có ý nghĩa.
  2. **Ràng buộc cứng miền nghiệp vụ:** Gợi ý phòng khách sạn đòi hỏi độ chính xác tuyệt đối về sức chứa, ngày còn trống, giá thực và vị trí địa lý — những điều mà mô hình nhúng hộp đen khó đảm bảo không ảo giác.
  3. **Tính giải thích (Explainability) & Độ trễ thấp:** `HybridRoomRecommender` kết hợp `0.40 ContentScore + 0.25 PriceScore + 0.20 DistanceScore + 0.15 AmenityScore` cho phép giải thích minh bạch từng điểm thành phần cho khách hàng, kiểm chứng tay được trên từng phòng (`LP #1..#6`), đạt độ trễ `3.0–5.7 ms` và `0` vi phạm khả năng đặt phòng.
- **Bằng chứng:** `AI_CHAPTER_AND_EXPERIMENTS_BC168.md` (Mục 4.2), `chart_01_hybrid_weights_and_pipeline.png`.

### Q23. *(Chủ đề bắt buộc #10)* `Proxy NDCG@5` là gì, tại sao KHÔNG được gọi là độ chính xác dự báo, và vấn đề `proxy circularity (r = 0.9516)` là gì?
- **Trả lời:**
  - `Proxy NDCG@5` là chỉ số đánh giá thứ hạng ngoại tuyến dựa trên **nhãn lợi ích tổng hợp (proxy relevance)** do chưa có nhật ký click/đặt phòng thương mại thực.
  - Vì hàm tạo nhãn proxy dùng chung một số đặc trưng với `HybridRoomRecommender` (hệ số phạt giá `1.5`, suy giảm khoảng cách `5 km`, khớp tiện nghi), kiểm toán tương quan chỉ ra **tính tuần hoàn công thức (*proxy circularity*) rất cao**: Pearson $r = \mathbf{0.9516}$ (Track 1) và $r = \mathbf{0.8569}$ (Track 2).
  - Do đó, `Proxy NDCG@5 = 0.9958 / 0.9957` **chỉ chứng minh độ nhất quán tuân thủ chính sách xếp hạng (*deterministic policy alignment*)**, tuyệt đối **KHÔNG** được gọi là độ chính xác dự báo (*prediction accuracy*) hay tỷ lệ chuyển đổi thực tế (CTR).
- **Bằng chứng:** `AI_CHAPTER_AND_EXPERIMENTS_BC168.md` (Mục 4.3.1 & 4.3.2).

### Q24. *(Chủ đề bắt buộc #11)* Giải thích 5 tiêu chí độc lập `IC-1..IC-5` và tại sao Hybrid không thắng mọi tiêu chí?
- **Trả lời:** Để loại bỏ tính tuần hoàn proxy, hệ thống đánh giá 4 thuật toán trên **5 tiêu chí hoàn toàn độc lập không dùng chung hệ số với Hybrid**:
  - `IC-1`: Chi phí thấp nhất thuần (`Cost-Min`) → **`Price-Sort` thắng `1.0000`**.
  - `IC-2`: Gần điểm đến theo hàm mũ dốc $e^{-d/2\text{km}}$ → **`Distance-Sort` thắng `1.0000`**.
  - `IC-3`: Diện tích/Giá (T1) hoặc Diện tích×Sao (T2) → `Price-Sort` thắng T1 (`0.9997`), `Content-Based` dẫn đầu T2 (`0.3610`).
  - `IC-4`: Hàm tiện ích gói bậc thang phi tuyến → **`Hybrid` dẫn đầu (`0.8491` trên Track 2)**.
  - `IC-5`: Tỷ lệ Top-1 nằm trên **biên Pareto đa mục tiêu (không trọng số)** → **`Hybrid` vượt trội với `57.14%`** (so với `33.33%` Distance-Sort, `23.81%` Content-Based, `9.52%` Price-Sort).
  - **Kết luận trung thực:** Theo nguyên lý tối ưu đa mục tiêu, không thuật toán nào thắng tuyệt đối trên mọi mục tiêu đơn lẻ; giá trị của Hybrid nằm ở sự cân bằng đa tiêu chí (`IC-4`, `IC-5`).
- **Bằng chứng:** `chart_03_ic1_to_ic5_independent_criteria.png`, `table_02_independent_criteria_ic1_ic5.csv`.

### Q25. *(Chủ đề bắt buộc #12)* Giải thích cơ chế tránh xung đột late checkout `#96` hai chiều và `exclude_booking_id` fail-closed HTTP `403`?
- **Trả lời:**
  - **Bảo vệ hai chiều `#96` (Trả phòng muộn đến 15:00):** Vì giờ nhận phòng chuẩn là `14:00`, một đơn trả phòng muộn vào ngày $D$ sẽ chiếm phòng chồng lấn khách nhận phòng ngày $D$. Do đó:
    - *Chiều 1 (ServiceRecommender):* Chỉ gợi ý/cho mua `#96` nếu ngày trả phòng $D$ còn đủ quỹ luân chuyển.
    - *Chiều 2 (RoomRecommender & PHP `checkRoomAvailability`):* Tồn phòng hiệu dụng ngày $d$ bằng $\max(0, \text{raw\_avail} - L(R, d))$, trong đó $L(R, d)$ là số phòng đang giữ `#96` (tường minh hoặc gói Suite) trả phòng đúng ngày $d$.
  - **Fail-Closed HTTP `403` cho `exclude_booking_id`:** Tham số `exclude_booking_id` chỉ dùng nội bộ khi khách đang đổi ngày chính đơn của mình để không tự chặn mình. Nếu để mở công khai trên Flask API, kẻ tấn công có thể truyền `exclude_booking_id` của người khác để dò đơn hoặc lách kiểm tra tồn. Do đó cả 3 endpoint `POST` đều chặn mặc định **HTTP `403`** nếu `exclude_booking_id > 0` mà thiếu header `X-BookingOne-Internal-Token` khớp bằng `hmac.compare_digest`.
- **Bằng chứng:** `seq_05_bidirectional_96_late_checkout.png`, `AI_CHAPTER_AND_EXPERIMENTS_BC168.md` (Mục 4.1.1).

### Q26. *(Chủ đề bắt buộc #13)* Tại sao mô hình XGBoost Kaggle EUR (`MAE 26.02 EUR`, `R² 0.5815`) KHÔNG dùng để tính giá Checkout VNĐ?
- **Trả lời:** Có 3 lý do kỹ thuật và nghiệp vụ bắt buộc:
  1. **Khác miền dữ liệu (Domain Shift):** Bộ dữ liệu Kaggle là 2 khách sạn tại Bồ Đào Nha giai đoạn 2015–2017, đơn vị EUR, hành vi mùa vụ châu Âu — hoàn toàn không đại diện thị trường khách sạn Việt Nam năm 2026.
  2. **Rủi ro tài chính:** Giá phòng tại Checkout là cam kết hợp đồng thương mại phải chính xác 100% theo niêm yết của đối tác khách sạn trong bảng MySQL `GIA_PHONG`; dùng giá dự đoán (có sai số `~20.45% MAPE`) sẽ gây thất thoát hoặc tranh chấp pháp lý.
  3. **Tách biệt vai trò:** Mô hình XGBoost EUR được đánh dấu rõ `usable_for_vnd_checkout = false`, chỉ phục vụ chứng minh năng lực xây dựng pipeline ML không rò rỉ dữ liệu (`0 leakage`) trong nghiên cứu khóa luận.
- **Bằng chứng:** `AI_CHAPTER_AND_EXPERIMENTS_BC168.md` (Mục 4.4.3), `chart_04_ml_eur_benchmark_mae_rmse_r2.png`.

### Q27. *(Chủ đề bắt buộc #14)* Tại sao mô hình giá VNĐ đang ở trạng thái `CHUA_DU_DU_LIEU` (chống inflation `2,202` dòng phẳng)?
- **Trả lời:** Bảng `GIA_PHONG` có `2,332` dòng tổng cộng, trừ `130` dòng Demo ẩn còn `2,202` dòng công khai (`KS #1..#4`). Tuy nhiên, do tác vụ Rolling Calendar sao chép cùng `1` mức giá nền cho mỗi loại phòng suốt `367` mốc ngày, thực chất chỉ có đúng **`6` điểm giá gốc độc lập** và **`2,196` dòng lặp phẳng** (`flat_schedule_inflation_ratio = 367.0×`), `0` mốc biến động mùa vụ và `0` đơn thương mại xác minh. Nếu đem `2,202` dòng phẳng này huấn luyện hồi quy, mô hình sẽ học thuộc lòng 6 hằng số và cho $R^2 \approx 0.99$ hoàn toàn giả tạo. Do không đạt `0/4` cổng sẵn sàng (`>= 200` điểm giá độc lập, `>= 20` KS, `>= 12` mốc biến động, `>= 10` đơn thương mại), hệ thống trung thực khóa `readiness = "CHUA_DU_DU_LIEU"`.
- **Bằng chứng:** `chart_05_vnd_readiness_anti_inflation.png`, `table_04_vnd_readiness_and_gia_phong_reconciliation.csv`.

### Q28. *(Chủ đề bắt buộc #15)* Giải thích quan sát `OBS-02` (`research_snapshot 103` vs `live_runtime_stats 102`)?
- **Trả lời:** Trong BC167, sau khi hủy đơn thử nghiệm `#465` (`OA-03`), số đơn hợp lệ không bị hủy trong CSDL giảm từ `103` xuống còn **`102`**. Tuy nhiên trước BC168, endpoint `GET /api/price-model-status` vẫn đọc số `103` từ tệp kiểm toán đóng băng `bookingone_vnd_price_quality_report.json` (từ BC164), dễ gây hiểu nhầm đó là số liệu sống. Trong BC168, em đã sửa `api_goi_y.py` giữ nguyên tệp kiểm toán gốc (SHA-256 bất biến) nhưng tách JSON thành 2 khối rõ ràng:
  - `research_snapshot`: `103` (`is_frozen_research_audit = true`, kèm `source_sha256`).
  - `live_runtime_stats`: **`102`** (truy vấn trực tiếp thời gian thực qua `bookingone_ai_ro`), kèm `snapshot_vs_runtime_separated = true` và fallback an toàn khi DB gián đoạn (`49/49 pytest PASS`).
- **Bằng chứng:** `tech_fixes_bc168.json` (Task A), `BookingOne_AI/src/api_goi_y.py`.

### Q29. Tại sao trên Track 1 có 2 giá trị `Precision@5` (`0.4604` và `0.3375`)?
- **Trả lời:** Danh mục `bookable` công khai chỉ có `6` loại phòng, nên trên `5/16` truy vấn có điều kiện lọc chặt (`BK08..BK12`), hệ thống chỉ có `1–3` ứng viên hợp lệ thay vì đủ `5`. Nếu chia cho mẫu số thực tế $\min(5, |R|)$ sẽ ra **`0.4604`**, còn chia cho mẫu số cố định $k = 5$ theo chuẩn IR cổ điển ra **`0.3375`** (chênh lệch đúng `0.1229`). Em báo cáo song song cả hai con số để đảm bảo minh bạch tuyệt đối; trên Track 2 (mọi truy vấn đều đủ 5 ứng viên) hai con số trùng khớp hoàn toàn (`0.9810`).

### Q30. Khi khách hàng không chọn điểm đến trên bản đồ, công thức Hybrid xử lý thế nào để không tạo điểm giả?
- **Trả lời:** Khi thiếu tọa độ điểm đến (hoặc khách sạn chưa có tọa độ xác minh), `DistanceScore` được gán `None` thay vì gán `0` hay `0.5` giả tạo. Trọng số $w_d = 0.20$ được tái phân bổ theo đúng tỷ lệ sang 3 thành phần còn lại: $w'_c = 0.40/0.80 = \mathbf{0.5000}$, $w'_p = 0.25/0.80 = \mathbf{0.3125}$, $w'_a = 0.15/0.80 = \mathbf{0.1875}$ (tổng vẫn đúng `1.0`).

### Q31. Tại sao tiên nghiệm đánh giá cho khách sạn chưa có review được chọn là `0.75` (`3.75/5`)?
- **Trả lời:** Nếu gán `0.0` cho khách sạn mới chưa có đánh giá hợp lệ sau lưu trú (`da_tra_phong`), khách sạn mới sẽ bị trừng phạt bất công không bao giờ lên Top. Phân tích độ nhạy trên 4 mức `0.00 / 0.50 / 0.75 / 0.90` cho thấy khi cả 4 KS công khai đều `unrated`, thứ hạng ổn định `16/16` (`100%`). Mức trung tính `0.75` giúp khách sạn mới có cơ hội cạnh tranh công bằng khi hệ thống bắt đầu có đánh giá thật.

### Q32. Giao thức chống rò rỉ dữ liệu (`0 Data Leakage`) trong thực nghiệm Kaggle EUR gồm những bước nào?
- **Trả lời:** (1) Chia dữ liệu theo trình tự thời gian `chronological_70_15_15` (`Train` 2015–02/2017, `Val` 02–05/2017, `Test` 05–08/2017) thay vì chia ngẫu nhiên làm rò rỉ tương lai; (2) Loại bỏ hoàn toàn 6 cột hậu nghiệm chỉ biết sau khi đặt (`reservation_status`, `reservation_status_date`, `is_canceled`, `assigned_room_type`, `booking_changes`, `days_in_waiting_list`), kiểm toán `leakage_feature_overlap_count = 0`; (3) Bộ tiền xử lý `ColumnTransformer` chỉ `fit` duy nhất trên tập Train rồi `transform` sang Val/Test.

---

## Phần V. Bảo Mật, Phân Quyền & Tài Chính (Q33 – Q40)

### Q33. *(Chủ đề bắt buộc #16)* Tại sao mật khẩu chuyển sang `bcrypt (14/14)`, bỏ plaintext fallback, và cấu hình đặt ngoài webroot?
- **Trả lời:**
  1. **`bcrypt` (`14/14` tài khoản, 60 ký tự):** Là hàm băm mật khẩu thích ứng có salt ngẫu nhiên và yếu tố chi phí tính toán chống dò vét brute-force/rainbow table. Bỏ hoàn toàn nhánh kiểm tra plaintext fallback loại bỏ rủi ro đăng nhập bằng mật khẩu chưa băm còn sót.
  2. **Cấu hình ngoài Webroot (`storage_secure_config/`):** Nếu đặt tệp `.env`/bí mật trong thư mục công khai `htdocs/` và Apache bị cấu hình sai, trình duyệt có thể tải trực tiếp file bí mật. Đưa cấu hình ra ngoài webroot kết hợp siết **NTFS ACL** chỉ cho đúng `3` chủ thể (`dangx`, `Administrators`, `SYSTEM`) bảo vệ bí mật ở cả tầng web lẫn hệ điều hành.
- **Bằng chứng:** `tech_fixes_bc168.json` (Task C), `OPERATIONS_SECURITY_ROLLBACK_BC168.md`.

### Q34. Cơ chế vô hiệu hóa phiên cũ (`AuthPwdFp`) và chống CSRF hoạt động ra sao?
- **Trả lời:** Khi người dùng đăng nhập, session lưu dấu vân tay băm mật khẩu (`AuthPwdFp`). Ngay khi người dùng đổi hoặc đặt lại mật khẩu qua email (`dat-lai-mat-khau.php`), dấu vân tay trên các thiết bị/trình duyệt cũ lập tức không khớp và bị đăng xuất tự động. Song song, mọi biểu mẫu thay đổi trạng thái (`POST`) đều kiểm tra `csrf_token` gắn với phiên và xoay vòng `session_regenerate_id(true)` sau đăng nhập.

### Q35. Làm sao ngăn Hotel Admin A xem hoặc sửa giá/đơn của Khách sạn B?
- **Trả lời:** Toàn bộ 13 tuyến của `hotel_admin` đều đi qua hàm kiểm tra phạm vi trong `includes/auth.php`, đối chiếu `Ma_Khach_San` yêu cầu với danh sách khách sạn được gán trong bảng `PHANCONG_ADMIN_KHACHSAN` của chính `Ma_Nguoi_Dung` đang đăng nhập. Nếu truy cập ID khách sạn hoặc loại phòng ngoài phạm vi, hệ thống chặn ngay ở tầng server bằng **HTTP `403`**, đã kiểm chứng `70/70` RBAC probes PASS.

### Q36. Tại sao trong môi trường đồ án XAMPP vẫn ghi nhận giới hạn `0.0.0.0:80` và `[::]:3306`?
- **Trả lời:** Kiểm toán trung thực `tech_fixes_bc168.json` ghi nhận cấu hình mặc định của XAMPP (`httpd.conf` `Listen 80` và `my.ini` comment `# bind-address="127.0.0.1"`) mở lắng nghe wildcard trên máy local Windows, trong khi các user ứng dụng DB đều khóa chặt `@localhost` và Flask AI chỉ lắng nghe `127.0.0.1:5000`. Em không tự ý sửa file cấu hình toàn cục của XAMPP để tránh ảnh hưởng máy cá nhân, mà công bố minh bạch đây là giới hạn local và đưa vào checklist bắt buộc khi chuyển lên VPS production.

### Q37. Hệ thống xử lý tách biệt dữ liệu Demo, Sandbox và Thương mại như thế nào trên báo cáo tài chính?
- **Trả lời:** Admin Tổng có **6 phạm vi đối soát tài chính** (ví dụ `Operational`: `14` đơn / `5` đơn hợp lệ / GMV `15,740,000đ` / `Net Collected` `5,378,000đ`; `All Scope`: `130` đơn / `102` hợp lệ / GMV `575,224,000đ`; và **`Commercial Verified = 0đ`**). Nhờ gắn cờ phân loại dữ liệu rõ ràng (`An_Danh_Muc_Chinh`, loại giao dịch Sandbox/Demo/Nội bộ), số liệu thử nghiệm không bao giờ bị trộn thành doanh thu thương mại thật. Cả `6/6` bề mặt và `18/18` file xuất XLSX/PDF/CSV đều khớp 100%.

### Q38. *(Chủ đề bắt buộc #17)* Xử lý an toàn đối soát tài chính & lý do `OA-07` (`#3/#4`) vẫn giữ `NEED_OWNER_CONFIRMATION`?
- **Trả lời:** Hai đơn tiền mặt `#3` và `#4` (tổng công nợ quá hạn `5,280,000đ`) là bản ghi thanh toán tiền mặt ngoại tuyến từ trước đợt BC167. Trong kiểm toán tài chính, kỹ sư không được tự ý xóa, hủy hay đánh dấu "đã thu tiền" khi chưa có chứng từ đối chiếu tiền mặt thực tế và xác nhận bằng văn bản từ Chủ dự án. Do đó, giữ nguyên `OA-07` ở trạng thái **`NEED_OWNER_CONFIRMATION`** thể hiện nguyên tắc kiểm soát nội bộ và không làm sai lệch sổ cái tài chính.
- **Bằng chứng:** `release_manifest_bc167.json` (`OA-07`), `OPERATIONS_SECURITY_ROLLBACK_BC168.md`.

### Q39. Nếu xảy ra sự cố dữ liệu sau khi triển khai, quy trình Rollback 5 cấp hoạt động thế nào?
- **Trả lời:** Thay vì luôn khôi phục toàn bộ file dump SQL (làm mất toàn bộ đơn sống phát sinh sau thời điểm backup), `OPERATIONS_SECURITY_ROLLBACK_BC168.md` thiết kế 5 cấp hoàn tác chọn lọc: **Level 1** (Code/Config từ Git/backup SHA-256, 0 chạm DB) → **Level 2** (Hoàn tác 1 đơn cụ thể bằng giao dịch `FOR UPDATE` + kiểm tra bất biến `PHONG_TON`) → **Level 3** (Hoàn tác yêu cầu tư vấn kèm log bù trừ) → **Level 4** (Hoàn tác lịch Rolling Calendar chỉ trên ngày tương lai có `Da_Dat = 0` và `Giu_Cho = 0`) → **Level 5** (Full Disaster Recovery chỉ khi có phê duyệt chấp nhận mất dữ liệu sau snapshot).

### Q40. Chính sách hoa hồng `POL-02` (ex-VAT) trong báo cáo Admin có phải là hợp đồng thật không?
- **Trả lời:** **Không.** Hệ thống ghi nhận minh bạch `HOP_DONG_DOI_TAC = 0` và `CAU_HINH_HOA_HONG = 0` (chưa ký hợp đồng đối tác thương mại). Các con số `POL-02` (`10%` trên giá trước VAT: `1,460,000đ` dự kiến / `518,000đ` theo thực thu) được gắn nhãn rõ là **mô phỏng nghiệp vụ (simulation)** nhằm kiểm chứng công thức tính toán tách thuế VAT chính xác trước khi đưa vào vận hành thương mại.

---

## Phần VI. Kiểm Thử, Tiến Độ & Ranh Giới Học Thuật — Thương Mại (Q41 – Q46)

### Q41. *(Chủ đề bắt buộc #18)* Tại sao điểm kiểm thử `177/177` (BC167) và `49/49 pytest` (BC168) KHÔNG được cộng gộp thành `226`?
- **Trả lời:** Vì trong bộ **`177/177`** kiểm thử hồi quy của đợt BC167 đã bao gồm sẵn **`47`** bài kiểm thử `pytest` của phân hệ AI (`test_bc164_ai_suite.py` + `test_bc165_ai_suite.py`). Sang đợt BC168, sau khi khắc phục `OBS-02`, em bổ sung thêm đúng **`2`** bài kiểm thử mới nâng tổng bộ `pytest` lên **`49/49 PASS`**. Nếu cộng `177 + 49 = 226` sẽ là **đếm trùng 47 bài test**, vi phạm nguyên tắc báo cáo kiểm thử trung thực.
- **Bằng chứng:** `release_manifest_bc167.json` (`agent05_06_regression`), `tech_fixes_bc168.json` (`pytest_total: 49`).

### Q42. *(Chủ đề bắt buộc #19)* Sự khác biệt giữa `READY_FOR_THESIS_DEFENSE_WITH_DOCUMENTED_LOCAL_LIMITATIONS` và `COMMERCIAL_GOLIVE_BLOCKED` là gì?
- **Trả lời:**
  - **`READY_FOR_THESIS_DEFENSE_WITH_DOCUMENTED_LOCAL_LIMITATIONS` (`0 / 17` blockers):** Đánh giá ở phạm vi **Đồ án Tốt nghiệp** — toàn bộ kiến trúc 3 tầng, 4 vai trò, 60 bảng CSDL, AI Hybrid + thực nghiệm khoa học, VNPAY Sandbox, tự động hóa Scheduler, bảo mật lõi và bộ hồ sơ thiết kế đều hoàn thiện, kiểm chứng độc lập không có lỗi nghiêm trọng.
  - **`COMMERCIAL_GOLIVE_BLOCKED` (`10 / 17` blockers):** Đánh giá ở phạm vi **Mở bán Thương mại thu tiền thật** — hệ thống chủ động chặn Go-Live cho tới khi hoàn tất 10 điều kiện pháp lý & hạ tầng: ký hợp đồng đối tác (`HOP_DONG_DOI_TAC`), cấu hình hoa hồng thật, ký merchant VNPAY Production (`VNPAY_ALLOW_PRODUCTION = 1`), mua tên miền HTTPS/TLS, xác minh Google OAuth/SMTP production, chuyển lên VPS Linux, xoay vòng bí mật `SEC-01..SEC-07`, xác nhận `OA-07` và xử lý bản quyền 16 ảnh đối tác (`OA-14`).
- **Bằng chứng:** `RTM_BC168.json`, `PROGRESS_MATRIX_BC168.md`.

### Q43. *(Chủ đề bắt buộc #20)* Hạn chế lớn nhất của đồ án hiện tại và lộ trình phát triển thực tế sau tốt nghiệp là gì?
- **Trả lời:**
  - **Hạn chế lớn nhất:** (1) Thiếu dữ liệu giao dịch thương mại thực tại Việt Nam nên ML giá VNĐ ở mức `CHUA_DU_DU_LIEU` và đánh giá AI gợi ý mới dừng ở kiểm thử ngoại tuyến 44 truy vấn chưa có CTR thực; (2) Môi trường chạy trên XAMPP Localhost với các tích hợp Sandbox và kênh chat mới dừng ở mô phỏng session.
  - **Lộ trình 4 giai đoạn sau tốt nghiệp:**
    1. *Hạ tầng & Pháp lý:* Lên Linux VPS + HTTPS/TLS, xoay vòng bí mật, ký hợp đồng đối tác và VNPAY Production.
    2. *Thu thập hành vi thực:* Ghi nhận click, thời gian xem, chuyển đổi đặt phòng để huấn luyện Collaborative Filtering / Learning-to-Rank và chạy A/B Testing.
    3. *Mở khóa ML giá VNĐ:* Khi vượt qua 4 cổng sẵn sàng (`>= 200` điểm giá độc lập, `>= 20` KS, `>= 12` mốc biến động, `>= 10` đơn thương mại), huấn luyện mô hình giá động VNĐ theo mùa vụ.
    4. *Mở rộng trải nghiệm:* Xây dựng chat thời gian thực bằng WebSocket và ứng dụng di động cho đối tác khách sạn.

### Q44. Tại sao Ma trận Tiến độ `PROGRESS_MATRIX_BC168` chỉ chấm `90.50%` mà không chấm `100%`?
- **Trả lời:** Vì áp dụng thang mốc rời rạc trung thực `0/25/50/75/100%` trên 14 hạng mục có trọng số và **không che giấu giới hạn**: Bản thảo khóa luận chấm `75%` (`NEED_ACADEMIC_REVIEW`, chờ lời cảm ơn cá nhân, rà soát in ấn TDMU & GVHD duyệt); AI gợi ý & giá chấm `75%` (do VNĐ `CHUA_DU_DU_LIEU`); Nghiệp vụ & Tài chính chấm `75%` (Local Sandbox + `OA-07`); Bảo mật chấm `75%` (giới hạn XAMPP local bind & `#1..#5` reset trước khi mở Internet). Tổng trọng số tăng từ **`65.00%`** (trước BC168) lên **`90.50%`** (`+25.50%`).

### Q45. Nếu Hội đồng yêu cầu kiểm chứng nhanh một phép tính tay của thuật toán Hybrid ngay tại buổi bảo vệ thì làm thế nào?
- **Trả lời:** Em đã chuẩn bị sẵn ví dụ tính tay từng bước trên 6 loại phòng công khai (`LP #1..#6`) trong Chương 4 (`AI_CHAPTER_AND_EXPERIMENTS_BC168.md`, Mục 4.2.6 & `table_05_worked_example_lp1_lp6.csv`). Với truy vấn Chợ Bến Thành (`2` đêm, `2` NL, ngân sách `1.5M/đêm`, Wifi + Hồ bơi), `LP #2` (*Saigon Central Hotel — Deluxe Double*, `1,050,000đ`, cách `0.51 km`) đạt `Content = 0.4982`, `Price = 1.0000`, `Distance = 0.9069`, `Amenity = 0.5000` → **`HybridScore = 0.40(0.4982) + 0.25(1.0) + 0.20(0.9069) + 0.15(0.5) = 0.7057`** (Hạng 1), khớp 100% kết quả trả về từ Flask API trực tiếp.

### Q46. Cách kiểm chứng rằng quá trình hoàn thiện hồ sơ BC168 không làm biến đổi dữ liệu CSDL sống?
- **Trả lời:** Toàn bộ nhóm phân tích, thiết kế UML/ERD, thực nghiệm AI và xây dựng slide/Q&A trong BC168 đều vận hành theo kỷ luật **0 DB writes** và **0 model retraining**. Dấu vân tay `SHA-256` của toàn bộ `60` bảng (`88f9e14dcd5a01dc16e830a085fdec86d39720171fd79e1d71ff0fdecae3335f`), tệp `bookingone_vnd_price_quality_report.json` (`c85b7fa6...`), và số lượng bản ghi sống (`130` đơn, `102` hợp lệ, `40,074` dòng toàn CSDL) đều được kiểm chứng bất biến.
