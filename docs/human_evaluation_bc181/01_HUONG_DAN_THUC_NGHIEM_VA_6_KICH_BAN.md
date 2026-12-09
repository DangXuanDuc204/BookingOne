# HƯỚNG DẪN THỰC NGHIỆM ĐÁNH GIÁ NGƯỜI DÙNG (HUMAN EVALUATION) & 6 KỊCH BẢN CHUẨN — BOOKINGONE (BC181)

> **Tuyên bố trung thực học thuật & Bảo vệ quyền riêng tư (Zero-PII / Zero-Fabrication):**
> - Bộ tài liệu này là **gói công cụ thực nghiệm sẵn sàng triển khai** cho **10–20 người tham gia thật, hoàn toàn tự nguyện** đánh giá hệ thống BookingOne trên môi trường Localhost (`http://localhost/BookingOne/`).
> - **Tuyệt đối không** đóng vai người dùng giả, không tự điền hay bịa đặt bất kỳ điểm khảo sát nào. Mọi tệp dữ liệu mẫu đi kèm (`03_BANG_TONG_HOP_KET_QUA_MAU.csv`) đều để trống hoàn toàn các ô điểm.
> - **Không thu thập dữ liệu định danh cá nhân (0 PII):** không ghi họ tên, email, số điện thoại, MSSV/CCCD, hay địa chỉ IP. Mỗi người tham gia chỉ được gán mã ẩn danh `P01` đến `P20`.

---

## 1. Mục tiêu & Phạm vi Thực nghiệm

Thực nghiệm đánh giá trải nghiệm người dùng (User Study / Human Evaluation) nhằm kiểm chứng định lượng và định tính hiệu quả của hệ thống **Gợi ý Khách sạn & Tư vấn Tổ hợp Phòng / Dịch vụ đi kèm** trên BookingOne theo 5 tiêu chí cốt lõi:

1. **Mức độ phù hợp (Relevance):** Kết quả khách sạn, tổ hợp phòng và dịch vụ có đúng với nhu cầu/ràng buộc của kịch bản không.
2. **Mức độ hữu ích (Usefulness):** Hệ thống có giúp người dùng ra quyết định nhanh hơn, chính xác hơn so với tìm kiếm thủ công không.
3. **Khả năng giải thích (Explainability):** Lý do gợi ý, phân tách giá (`per_room_night` / `total_stay`, gồm thuế/phí), cảnh báo ràng buộc hoặc giải thích tổ hợp phòng có rõ ràng, minh bạch không.
4. **Mức độ dễ sử dụng (Ease of Use):** Giao diện tìm kiếm, bộ lọc, trang chi tiết và quy trình đặt phòng có trực quan, dễ thao tác không.
5. **Mức độ hài lòng chung (Overall Satisfaction):** Mức độ hài lòng tổng thể khi sử dụng BookingOne cho kịch bản đó.

---

## 2. Thiết lập Môi trường Localhost (Dành cho Điều phối viên — Facilitator)

Trước khi bắt đầu mỗi phiên thực nghiệm (dự kiến **20–30 phút / người tham gia**):

1. **Khởi động dịch vụ nền:**
   - Mở XAMPP Control Panel, đảm bảo **Apache** và **MySQL** đang ở trạng thái `Running`.
   - Khởi động dịch vụ AI Recommendation (`BookingOne_AI`, mặc định Flask local) và kiểm tra `http://localhost/BookingOne/booking_khach_san/health.php` (hoặc trang chủ `http://localhost/BookingOne/`) phản hồi HTTP `200 OK`.
2. **Chuẩn bị trình duyệt sạch:**
   - Mở trình duyệt (Chrome/Edge) ở chế độ cửa sổ sạch hoặc ẩn danh (Incognito) để không lưu lịch sử/cookie của người tham gia trước.
   - Đảm bảo cửa sổ trình duyệt ở độ phân giải chuẩn (`1366×768` hoặc `1920×1080`, tỷ lệ zoom `100%`).
3. **Điểm truy cập chuẩn:**
   - Trang chủ BookingOne: `http://localhost/BookingOne/`
   - Trang tìm kiếm khách sạn: `http://localhost/BookingOne/booking_khach_san/tim-kiem.php`
   - Trang gợi ý AI chuyên biệt (nếu người dùng chủ động chuyển sang hoặc được hướng dẫn thử): `http://localhost/BookingOne/booking_khach_san/goi-y-khach-san.php`
4. **Quy ước ngày nhận/trả phòng thống nhất:**
   - Để tránh lệch tồn phòng theo ngày hiện tại, điều phối viên chọn sẵn một khoảng ngày trong tương lai gần (khuyến nghị **+14 ngày** kể từ ngày thực nghiệm, ví dụ check-in sau 2 tuần) và dùng thống nhất cho toàn bộ đợt khảo sát.
   - Lưu ý: Thực nghiệm dừng ở bước **kiểm tra trang Checkout (`dat-phong.php`)** và **không bắt buộc thực hiện thanh toán thật** trên cổng VNPay.

---

## 3. Đồng thuận Tự nguyện & Quyền riêng tư (Informed Consent — Zero PII)

Trước khi thực hiện kịch bản đầu tiên, điều phối viên đọc hoặc đưa người tham gia đọc thông báo sau:

> **Thông báo Đồng thuận Tham gia Nghiên cứu (Ẩn danh hoàn toàn):**
> - Bạn đang tham gia tự nguyện vào buổi đánh giá giao diện và tính năng gợi ý của hệ thống đặt phòng khách sạn **BookingOne** (đồ án tốt nghiệp).
> - Hệ thống kiểm thử năng lực của **phần mềm**, không kiểm tra hay chấm điểm người tham gia.
> - Buổi thực nghiệm **không thu thập bất kỳ thông tin cá nhân nào** (không họ tên, không email, không số điện thoại, không ghi hình khuôn mặt). Dữ liệu của bạn chỉ được lưu dưới mã ẩn danh (`P01..P20`).
> - Bạn có **quyền dừng hoặc rút khỏi buổi thực nghiệm bất cứ lúc nào** mà không cần nêu lý do và không chịu bất kỳ ảnh hưởng nào.
> - Kết quả tổng hợp chỉ phục vụ mục đích phân tích học thuật trong báo cáo đồ án.

Người tham gia chỉ cần xác nhận miệng (hoặc tích ô đồng ý trên phiếu giấy/HTML) trước khi bắt đầu.

---

## 4. Quy trình Điều phối, Cân bằng Thứ tự (Order Balancing) & Ghi nhận

### 4.1. Quy trình 4 bước cho mỗi người tham gia
1. **Giới thiệu ngắn (2 phút):** Xác nhận đồng thuận tự nguyện, cấp mã ẩn danh (`P01..P20`), giải thích ngắn phương pháp **Think-Aloud** (nói thành tiếng suy nghĩ khi thao tác: thấy gì, tìm gì, chỗ nào dễ hiểu hoặc gây bối rối).
2. **Làm quen (1 phút):** Cho người tham gia mở trang chủ `http://localhost/BookingOne/` để quan sát bố cục tổng thể (không can thiệp hướng dẫn chi tiết cách bấm).
3. **Thực hiện 6 kịch bản theo thứ tự cân bằng (15–22 phút):**
   - Giao từng kịch bản một; bấm giờ (`duration_sec`) từ lúc người tham gia bắt đầu thao tác trên trình duyệt đến khi họ xác nhận đã tìm được kết quả/kiểm tra xong yêu cầu của kịch bản.
   - Điều phối viên **không nhắc bài** trừ khi người tham gia bế tắc quá 90 giây hoặc chủ động xin trợ giúp; nếu có hỗ trợ, đánh dấu trạng thái là `Hoàn thành có hỗ trợ` (`assisted`).
   - Ghi nhận liệu người tham gia có sử dụng trang gợi ý AI chuyên biệt (`goi-y-khach-san.php`) hay chỉ dùng luồng tìm kiếm chính (`used_separate_ai_page`: `1` hoặc `0`).
   - Ngay sau **mỗi kịch bản**, người tham gia chấm 5 tiêu chí Likert `1–5` trên phiếu `02_PHIEU_DANH_GIA_THANG_1_5.md` (hoặc bản in `02_PHIEU_DANH_GIA_PRINTABLE.html`) và ghi 1–2 câu nhận xét ngắn.
4. **Kết thúc (2 phút):** Cảm ơn người tham gia, thu phiếu (chỉ có mã `Pxx`), đóng cửa sổ ẩn danh.

### 4.2. Cân bằng thứ tự kịch bản (Balanced Latin Square 6×6)
Để triệt tiêu hiệu ứng học dần (learning effect) và hiệu ứng mệt mỏi (fatigue effect), điều phối viên xoay vòng thứ tự 6 kịch bản (`S1..S6`) theo chu kỳ 6 người tham gia:

| Nhóm mã người tham gia | Thứ tự thực hiện 6 kịch bản |
| :--- | :--- |
| `P01`, `P07`, `P13`, `P19` | `S1 → S2 → S6 → S3 → S5 → S4` |
| `P02`, `P08`, `P14`, `P20` | `S2 → S3 → S1 → S4 → S6 → S5` |
| `P03`, `P09`, `P15` | `S3 → S4 → S2 → S5 → S1 → S6` |
| `P04`, `P10`, `P16` | `S4 → S5 → S3 → S6 → S2 → S1` |
| `P05`, `P11`, `P17` | `S5 → S6 → S4 → S1 → S3 → S2` |
| `P06`, `P12`, `P18` | `S6 → S1 → S5 → S2 → S4 → S3` |

---

## 5. Chi tiết 6 Kịch bản Thực nghiệm Bắt buộc (Gắn dữ liệu thực BookingOne)

Tất cả 6 kịch bản dưới đây được xây dựng trực tiếp từ dữ liệu thực tế hiện có trong cơ sở dữ liệu BookingOne (`TP. Hồ Chí Minh`, `Hà Nội`, `Đà Nẵng`, `Đà Lạt` cùng các khách sạn, địa danh, tiện nghi và dịch vụ thực tế).

---

### Kịch bản `S1` — Tìm khách sạn tiết kiệm (Budget Search, `per_room_night` / `total_stay` & Minh bạch thuế/phí)
- **Bối cảnh đưa cho người tham gia:**
  > *"Bạn dự định đi **TP. Hồ Chí Minh** hoặc **Đà Nẵng** trong **2 đêm** cho **2 người lớn** với ngân sách tiết kiệm (ưu tiên mức giá hợp lý, ví dụ khoảng `800.000đ – 1.500.000đ/phòng/đêm` hoặc tổng ngân sách toàn kỳ lưu trú dưới `3.000.000đ`). Hãy dùng BookingOne để tìm khách sạn phù hợp, so sánh chế độ hiển thị giá theo **mỗi phòng/đêm (`per_room_night`)** và **tổng kỳ lưu trú (`total_stay`)**, đồng thời kiểm tra xem giá hiển thị đã bao gồm thuế/phí hay chưa."*
- **Dữ liệu thực liên quan trên BookingOne:** Thành phố `TP. Hồ Chí Minh` (`Saigon Central Hotel` — `Phòng Superior Twin`, `Phòng Deluxe Double`, cùng danh mục khách sạn tại TP.HCM) hoặc `Đà Nẵng`.
- **Tiêu chí hoàn thành (`completed`):**
  1. Thiết lập đúng điểm đến, `2 đêm`, `2 người lớn` và lọc/chọn theo ngân sách tiết kiệm.
  2. Chuyển đổi hoặc đối chiếu được đơn vị ngân sách/giá giữa `per_room_night` và `total_stay`.
  3. Chỉ ra được thông tin giá đã gồm thuế/phí (tax-inclusive) hoặc bảng phân tách giá trên thẻ kết quả / trang chi tiết khách sạn.
- **Điểm quan sát cho Facilitator:** Người dùng có nhận ra ngay cách hệ thống giải thích ngân sách theo đêm vs tổng chuyến đi không? Có bị nhầm lẫn về thuế/phí không?

---

### Kịch bản `S2` — Tìm phòng cho gia đình (`2A + 2C`, giám sát trẻ em & phòng/tổ hợp gia đình)
- **Bối cảnh đưa cho người tham gia:**
  > *"Gia đình bạn gồm **2 người lớn và 2 trẻ em (`2A+2C`)** đi nghỉ dưỡng tại **Đà Nẵng** hoặc **TP. Hồ Chí Minh** trong **2 đêm**. Bạn cần phòng rộng rãi phù hợp gia đình (hoặc tổ hợp phòng đảm bảo trẻ em luôn ở cùng người lớn, không tách trẻ em sang phòng riêng) và có tiện nghi thân thiện gia đình như `Phòng gia đình` / `Hồ bơi` / `Bữa sáng`. Hãy tìm và chọn phương án phòng phù hợp nhất."*
- **Dữ liệu thực liên quan trên BookingOne:**
  - `Danang Beach Resort` (Đà Nẵng) — `Two-Bedroom Beach Family Suite` (`5A+2C`), `Beach Suite` (`3A+2C`).
  - `Saigon Central Hotel` (TP.HCM) — `Family Quad Room` (`4A+2C`); `Saigon Luxury Palace` — `Executive Family Suite` (`4A+2C`); `Hanoi Lake View Hotel` (Hà Nội) — `Family Bunk & King Room` (`4A+2C`).
- **Tiêu chí hoàn thành (`completed`):**
  1. Nhập đúng số lượng khách `2 người lớn + 2 trẻ em`.
  2. Tìm được phòng gia đình đủ sức chứa (`4A+2C` hoặc `5A+2C`) hoặc tổ hợp phòng đảm bảo quy tắc giám sát trẻ em (mỗi phòng có trẻ em đều có người lớn).
  3. Đọc và xác nhận được lý do gợi ý / sức chứa hiển thị trên hệ thống.
- **Điểm quan sát cho Facilitator:** Hệ thống có hiển thị rõ sức chứa `người lớn + trẻ em` và chính sách/phù hợp gia đình không?

---

### Kịch bản `S3` — Tìm khách sạn đi công tác (Gần địa danh, yên tĩnh + Wi-Fi, lưu trú ngắn ngày)
- **Bối cảnh đưa cho người tham gia:**
  > *"Bạn có chuyến **công tác ngắn ngày (1 đêm, 1 người lớn)** tại **Hà Nội** (ưu tiên gần khu vực trung tâm / `Văn Miếu - Quốc Tử Giám` hoặc tiện di chuyển ra `Sân bay Quốc tế Nội Bài`) hoặc **TP. Hồ Chí Minh**. Bạn cần không gian yên tĩnh để làm việc, có `Wifi miễn phí` và `Bàn làm việc`. Hãy tìm khách sạn và hạng phòng phù hợp nhất cho chuyến công tác này."*
- **Dữ liệu thực liên quan trên BookingOne:**
  - Địa danh thực: `Văn Miếu - Quốc Tử Giám (Hà Nội)`, `Sân bay Quốc tế Nội Bài (Hà Nội)`, `Cầu Rồng / Sân bay Quốc tế Đà Nẵng (Đà Nẵng)`.
  - Khách sạn & phòng thực: `Hanoi Lake View Hotel` (`Lake View Room`), `Saigon Central Hotel` (`Standard Solo Single` 1A+0C, `Phòng Deluxe Double`), tiện nghi `Wifi miễn phí`, `Bàn làm việc`, `Lễ tân 24h`, `Đưa đón sân bay`.
- **Tiêu chí hoàn thành (`completed`):**
  1. Chọn đúng điểm đến/địa danh, `1 đêm`, `1 người lớn`.
  2. Áp dụng tiêu chí công tác (gần địa danh/trung tâm, `Wifi miễn phí`, `Bàn làm việc` hoặc ghi chú yêu cầu yên tĩnh).
  3. Chọn được ít nhất 1 khách sạn + phòng phù hợp và giải thích vì sao chọn phương án đó dựa trên thông tin hệ thống cung cấp.
- **Điểm quan sát cho Facilitator:** Khoảng cách tới địa danh và nhãn lý do gợi ý cho khách công tác có dễ hiểu và đáng tin cậy không?

---

### Kịch bản `S4` — Tìm tổ hợp phòng cho nhóm đông (`6–8` người lớn, tổ hợp đa phòng tối ưu `K_min..K_max`)
- **Bối cảnh đưa cho người tham gia:**
  > *"Nhóm bạn thân hoặc đồng nghiệp của bạn gồm **6 người lớn** (hoặc **8 người lớn**) dự định đi **TP. Hồ Chí Minh** hoặc **Đà Nẵng** trong **2 đêm**. Vì không có 1 phòng đơn lẻ nào chứa hết cả nhóm, hãy dùng BookingOne để tìm **tổ hợp nhiều phòng tối ưu** (đủ chỗ cho toàn bộ nhóm trong khoảng số phòng hợp lý `K_min..K_max`, tối ưu chi phí và không bị dư thừa quá nhiều phòng trống)."*
- **Dữ liệu thực liên quan trên BookingOne:**
  - `Saigon Central Hotel` (TP.HCM): đa dạng hạng phòng (`Family Quad Room` 4A, `Deluxe Triple City View` 3A, `Phòng Superior Twin` 2A, `Phòng Deluxe Double` 2A) — cho phép hệ thống tổ hợp nhiều phòng linh hoạt cho 6–8 người lớn.
  - `Danang Beach Resort` (Đà Nẵng): `Two-Bedroom Beach Family Suite` (5A) + `Ocean Deluxe` (2A) / `Beach Suite` (3A).
- **Tiêu chí hoàn thành (`completed`):**
  1. Nhập đúng `6` hoặc `8 người lớn` (và chọn số phòng hoặc để hệ thống gợi ý tổ hợp phòng).
  2. Xem được đề xuất **tổ hợp đa phòng** (ví dụ: `2 phòng` hoặc `3 phòng` kết hợp các hạng phòng cụ thể) đủ tổng sức chứa cho `6–8` người lớn.
  3. Kiểm tra được tổng giá tổ hợp phòng và lý do hệ thống đề xuất tổ hợp đó.
- **Điểm quan sát cho Facilitator:** Người dùng có hiểu ngay cấu trúc tổ hợp phòng (loại phòng × số lượng phòng = tổng sức chứa & tổng tiền) mà không phải tự cộng tay không?

---

### Kịch bản `S5` — Tìm phòng theo tiện nghi (Tiện nghi bắt buộc vs ưu tiên mềm + ghi chú tiếng Việt có phủ định)
- **Bối cảnh đưa cho người tham gia:**
  > *"Bạn muốn đặt phòng **2 đêm cho 2 người lớn** tại **Đà Nẵng** (gần `Biển Mỹ Khê`) hoặc **Đà Lạt** (gần `Hồ Xuân Hương`). Bạn **bắt buộc** phải có `Wifi miễn phí` và `Bữa sáng` (hoặc `Hồ bơi`), ưu tiên thêm `Ban công riêng` nếu có, nhưng hãy nhập thêm ghi chú tự nhiên bằng tiếng Việt có ý **phủ định** (ví dụ: `'cần phòng yên tĩnh có ban công, không cần spa hay bar ồn ào, không hút thuốc'`). Hãy kiểm tra xem hệ thống hiểu đúng yêu cầu bắt buộc, ưu tiên mềm và câu phủ định hay không."*
- **Dữ liệu thực liên quan trên BookingOne:**
  - Tiện nghi thực trong CSDL: `Wifi miễn phí`, `Bữa sáng`, `Hồ bơi`, `Ban công riêng`, `Gần biển`, `Spa`, `Quầy bar`, `Bãi đỗ xe`.
  - Địa danh thực: `Biển Mỹ Khê (Đà Nẵng)`, `Hồ Xuân Hương (Đà Lạt)`.
- **Tiêu chí hoàn thành (`completed`):**
  1. Chọn được tiện nghi bắt buộc / ưu tiên mềm trên bộ lọc hoặc form gợi ý.
  2. Nhập được ghi chú tiếng Việt tự nhiên có yếu tố phủ định (ví dụ `không cần spa`, `không ồn ào`).
  3. Kiểm tra kết quả trả về và phần giải thích xem hệ thống có tôn trọng tiêu chí bắt buộc và không gán sai tiện nghi bị phủ định thành yêu cầu mong muốn hay không.
- **Điểm quan sát cho Facilitator:** Người dùng có thấy rõ sự khác biệt giữa tiêu chí bắt buộc vs tiêu chí mềm và cách hệ thống phản hồi ghi chú tiếng Việt không?

---

### Kịch bản `S6` — Tư vấn dịch vụ đi kèm (Cập nhật động theo phòng, `0` dịch vụ trả phí bị tự tick, đồng nhất tới Checkout)
- **Bối cảnh đưa cho người tham gia:**
  > *"Hãy mở trang chi tiết của **Saigon Central Hotel** (TP.HCM) hoặc **Danang Beach Resort** (Đà Nẵng) cho **2 người lớn, 2 đêm**. Hãy thử **thay đổi hạng phòng hoặc số lượng phòng** và quan sát mục **Tư vấn dịch vụ đi kèm** (ví dụ: `Bữa sáng Buffet tiêu chuẩn` đã bao gồm trong giá phòng, `Nước uống chào mừng khi nhận phòng` miễn phí, cùng các dịch vụ trả phí như `Đưa đón sân bay (1 chiều)`, `Giặt ủi nhanh trong ngày`, `Trả phòng muộn đến 15:00`, `Chỗ đậu xe có mái che`). Hãy kiểm tra xem có dịch vụ trả phí nào bị tự động tick sẵn không, sau đó tự chọn thêm **1 dịch vụ trả phí** rồi chuyển sang bước **Checkout (`dat-phong.php`)** để đối chiếu tổng tiền và danh sách dịch vụ."*
- **Dữ liệu thực liên quan trên BookingOne:**
  - `Saigon Central Hotel`: `Bữa sáng Buffet tiêu chuẩn` (đã gồm trong giá phòng), `Nước uống chào mừng khi nhận phòng` (0đ), `Đưa đón sân bay (1 chiều)` (300.000đ), `Giặt ủi nhanh trong ngày` (70.000đ), `Trả phòng muộn đến 15:00` (200.000đ).
  - `Danang Beach Resort`: `Bữa sáng Buffet tiêu chuẩn` (đã gồm), `Đưa đón sân bay (1 chiều)` (280.000đ), `Liệu trình Spa thư giãn 60 phút` (450.000đ), `Trả phòng muộn đến 15:00` (250.000đ).
- **Tiêu chí hoàn thành (`completed`):**
  1. Quan sát mục dịch vụ đi kèm tự cập nhật động (dynamic refresh) khi chọn/đổi phòng.
  2. Xác nhận **không có (`0`) dịch vụ trả phí nào bị tự động chọn sẵn** (không gài bẫy opt-out / dark pattern).
  3. Chủ động tick chọn 1 dịch vụ trả phí, đi tiếp sang trang Checkout (`dat-phong.php`) và xác nhận tên dịch vụ, đơn giá và tổng tiền **khớp hoàn toàn** với bước chọn phòng.
- **Điểm quan sát cho Facilitator:** Người dùng có tin tưởng vào tính minh bạch của mục dịch vụ đi kèm và có nhận ra dịch vụ nào đã bao gồm/miễn phí so với dịch vụ trả phí không?

---

## 6. Danh mục Tệp trong Bộ Công cụ Thực nghiệm (`docs/human_evaluation_bc181/`)

| Tệp | Mục đích sử dụng |
| :--- | :--- |
| `01_HUONG_DAN_THUC_NGHIEM_VA_6_KICH_BAN.md` | Tài liệu này — quy trình điều phối, đồng thuận ẩn danh, cân bằng thứ tự & 6 kịch bản chuẩn. |
| `02_PHIEU_DANH_GIA_THANG_1_5.md` | Phiếu đánh giá thang đo Likert 1–5 (định dạng Markdown) cho 5 tiêu chí × 6 kịch bản. |
| `02_PHIEU_DANH_GIA_PRINTABLE.html` | Phiên bản HTML chuẩn in A4 (Print-to-PDF / in giấy trực tiếp phát cho người tham gia). |
| `03_BANG_TONG_HOP_KET_QUA_MAU.csv` | Bảng tổng hợp UTF-8 BOM với 120 dòng trống (`P01..P20` × `S1..S6`), **0 điểm giả lập**, sẵn sàng nhập liệu thật. |
| `04_phan_tich_human_eval_bc181.py` | Script Python phân tích thống kê tự động (Mean, SD, Median, IQR, 95% CI, Cronbach's Alpha, tỷ lệ hoàn thành & biểu đồ). |
| `05_mau_bieu_do_human_eval_template.png` | Ảnh mẫu cấu trúc biểu đồ trống (đóng dấu watermark rõ ràng *"MẪU BIỂU ĐỒ TRỐNG — CHƯA CÓ DỮ LIỆU KHẢO SÁT THẬT"*). |
