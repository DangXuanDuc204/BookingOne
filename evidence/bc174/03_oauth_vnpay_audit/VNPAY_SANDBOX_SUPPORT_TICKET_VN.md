# YÊU CẦU HỖ TRỢ KỸ THUẬT VNPAY SANDBOX (API v2.1.0 — LỖI `99 Unexpected error` TRÊN `querydr` & CẤU HÌNH IPN)

> **Lưu ý bảo mật trước khi gửi:** Tài liệu này **KHÔNG chứa `vnp_HashSecret`**, không chứa thông tin cá nhân (PII) và đã che mã giao dịch nhạy cảm. Chủ dự án chỉ cần điền đủ `vnp_TmnCode` (8 ký tự), email/SĐT liên hệ kỹ thuật của dự án và (nếu có) địa chỉ IPv4 tĩnh đầu ra của máy chủ vào các mục `[...]` trước khi gửi tới bộ phận Hỗ trợ Kỹ thuật VNPAY (`hotrovnpay@vnpay.vn` hoặc cổng Ticket Merchant VNPAY). **TUYỆT ĐỐI KHÔNG gửi kèm `vnp_HashSecret` trong email/ticket.**

---

## 1. Thông tin định danh & Môi trường

| Hạng mục | Giá trị |
| :--- | :--- |
| **Tên hệ thống / Website tích hợp** | BookingOne (Hệ thống đặt phòng khách sạn — môi trường kiểm thử nội bộ/đồ án) |
| **Môi trường gặp sự cố** | **VNPAY Sandbox (API v2.1.0)** |
| **Mã Website (`vnp_TmnCode`)** | `OHV*****` *(Chủ dự án điền đủ 8 ký tự trước khi gửi; kiểm tra hiện tại: dài 8 ký tự, chữ hoa + số, không có khoảng trắng)* |
| **Cổng thanh toán `pay` (Hoạt động bình thường)** | `https://sandbox.vnpayment.vn/paymentv2/vpcpay.html` (đã chuyển hướng & ký HMAC-SHA512 thành công, không lỗi 70/97) |
| **Endpoint WebAPI gặp lỗi (`querydr`)** | `https://sandbox.vnpayment.vn/merchant_webapi/api/transaction` |
| **Định dạng & Giao thức gửi** | `POST`, `Content-Type: application/json`, `Accept: application/json`, `User-Agent: BookingOne-VNPAY-Client/2.1.0`, TLS 1.2/1.3 xác thực chứng chỉ CA (`cacert.pem`) |
| **Múi giờ hệ thống & Độ lệch đồng hồ** | `Asia/Ho_Chi_Minh` (GMT+7) — **0 giây lệch** so với HTTP Header `Date` từ máy chủ VNPAY |
| **Khung thời gian ghi nhận sự cố (GMT+7 / UTC)** | • Đợt đo 1 (12 phép đo đối chứng): `2026-12-06 13:01:02 +07:00` (`Sun, 06 Dec 2026 06:01:02 GMT`)<br>• Đợt đo 2 (5 phép đo bổ sung): `2026-12-06 17:32:42 +07:00` (`Sun, 06 Dec 2026 10:32:42 GMT`) |
| **Người liên hệ kỹ thuật** | `[Họ tên Chủ dự án]` · Email: `[email liên hệ]` · SĐT: `[SĐT liên hệ]` |
| **IPv4 đầu ra gọi API (nếu cần Whitelist)** | `[Điền IPv4 tĩnh của máy chủ Staging/Test hoặc ghi rõ đang gọi từ IP động nội bộ localhost]` |

---

## 2. Mô tả hiện tượng & Mã lỗi chính xác

Khi hệ thống gọi API truy vấn kết quả giao dịch **`vnp_Command = "querydr"`** (phiên bản **`2.1.0`**) tới `https://sandbox.vnpayment.vn/merchant_webapi/api/transaction`, máy chủ VNPAY Sandbox luôn phản hồi **HTTP 200 OK** (Server: `openresty`, 58 bytes) với nội dung JSON sau (không kèm `vnp_ResponseId`, `vnp_Command`, hay `vnp_SecureHash`):

```json
{
  "vnp_ResponseCode": "99",
  "vnp_Message": "Unexpected error"
}
```

### Phát hiện kỹ thuật then chốt (bằng chứng lỗi xảy ra **SAU** kiểm tra schema cơ bản và **TRƯỚC** bước tra cứu Merchant / HMAC / Giao dịch):
Qua **17 phép đo đối chứng chỉ đọc** (12 phép đo lúc `13:01:02 +07:00` và 5 phép đo lúc `17:32:42 +07:00`), endpoint Sandbox thể hiện rõ thứ tự xử lý sau:
1. **WAF OpenResty hoạt động bình thường:** Gửi thiếu `User-Agent` bị chặn `HTTP 403 Forbidden`; thêm `User-Agent` đi qua bình thường.
2. **Tầng kiểm tra tham số đầu vào hoạt động bình thường:**
   - Thiếu trường bắt buộc (`vnp_SecureHash` bị bỏ khỏi JSON — Probe `BC174-K4`) → trả `99` với thông điệp chính xác `"Parameter required"`.
   - Sai lệnh (`vnp_Command = "invalidcmd"` — Probe `BC174-K5`) → trả `99` với thông điệp chính xác `"Command not support"`.
   - Sai độ dài mã merchant (`vnp_TmnCode` 7 ký tự — Probe `BC173-H`) → trả **`03`** (`"Invalid data format"`).
3. **Ngay khi payload vượt qua bước kiểm tra định dạng trên, mọi yêu cầu hợp lệ đều rơi ngay vào `99 Unexpected error` TRƯỚC các bước nghiệp vụ chuẩn:**
   - Gửi **`vnp_SecureHash` cố tình sai** (128 ký tự `0` — Probe `BC173-D`) → vẫn trả `99 Unexpected error` **thay vì `97` (Invalid Checksum)**.
   - Gửi **`vnp_TmnCode` giả không tồn tại** (`ZZZZ9999`, đủ 8 ký tự — Probe `BC173-I`) → vẫn trả `99 Unexpected error` **thay vì `02` (Merchant not found)**.
   - Gửi **giao dịch thật đã thanh toán thành công trước đó** trên Sandbox (`TransNo đã che: 1575****83`, ngân hàng `NCB` — Probe `BC173-F`/`F2`) lẫn giao dịch mới tạo trong ngày (`#512`, `#518`, `#528`) và mã số đơn giản (`123456`, `999999`) → tất cả đều trả `99 Unexpected error` **thay vì `00` hoặc `91` (Transaction not found)**.

---

## 3. Ma trận 17 phép đo đối chứng (đã che toàn bộ mã nhạy cảm)

| Mã phép đo | Thời điểm (GMT+7) | Biến thể gửi đi (đã che mã nhạy cảm) | HTTP | Độ trễ | `vnp_ResponseCode` | `vnp_Message` | Kết luận loại trừ |
| :--- | :--- | :--- | :---: | :---: | :---: | :--- | :--- |
| `WAF-01` | 13:01:02 | Thiếu header `User-Agent` | 403 | — | — | `403 Forbidden` (openresty) | Xác nhận phải có `User-Agent` |
| `BC173-A` | 13:01:02 | GD `#512` (`VNP655***D53E`), `Vnp_Create_Date=20261206001306`, code chuẩn | 200 | 183.3 ms | `99` | `Unexpected error` | Tái hiện lỗi gốc |
| `BC173-B` | 13:01:02 | GD `#512`, `vnp_RequestId` thuần số, `vnp_OrderInfo` rút gọn ASCII | 200 | 164.1 ms | `99` | `Unexpected error` | Loại trừ tiền tố chữ trong `RequestId` & nội dung `OrderInfo` |
| `BC173-C` | 13:01:02 | GD `#512`, chữ ký HMAC-SHA512 viết HOA (uppercase hex) | 200 | 138.5 ms | `99` | `Unexpected error` | Loại trừ phân biệt hoa/thường hex |
| **`BC173-D`** | 13:01:02 | GD `#512`, **cố tình gửi `vnp_SecureHash` = 128 số `0`** | 200 | 148.8 ms | **`99`** | **`Unexpected error`** | **Chứng minh lỗi xảy ra TRƯỚC bước kiểm tra chữ ký (`97`)** |
| `BC173-D2` | 13:01:02 | GD `#512`, bổ sung trường tùy chọn `vnp_TransactionNo="0"` | 200 | 122.7 ms | `99` | `Unexpected error` | Loại trừ thiếu/thừa `vnp_TransactionNo` |
| `BC173-E` | 13:01:02 | GD `#518` (`VNP665***4077`, tạo lúc `20261206110109` — cách 2 giờ) | 200 | 120.8 ms | `99` | `Unexpected error` | Loại trừ lỗi riêng lẻ của GD `#512` |
| `BC173-F` | 13:01:02 | GD `#375` (`VNP429***9D79`, đã TT NCB thành công, kèm `TransNo đã che 1575****83`) | 200 | 119.2 ms | `99` | `Unexpected error` | Loại trừ trạng thái giao dịch chưa thanh toán/đã hủy |
| `BC173-F2` | 13:01:02 | GD `#375` (đã TT thành công, không kèm `vnp_TransactionNo`) | 200 | 127.0 ms | `99` | `Unexpected error` | Loại trừ trường hợp `TransNo` trên GD đã thanh toán |
| `BC173-G` | 13:01:02 | `vnp_TxnRef` thuần số 6 chữ số (`123456`) + TMN thật `OHV*****` | 200 | 130.6 ms | `99` | `Unexpected error` | Loại trừ dấu gạch dưới `_` hoặc độ dài `vnp_TxnRef` |
| **`BC173-H`** | 13:01:02 | **`vnp_TmnCode` sai định dạng (7 ký tự)** | 200 | 129.3 ms | **`03`** | **`Invalid data format`** | **Xác nhận API đọc JSON & kiểm tra chuẩn 8 ký tự TMN trước** |
| **`BC173-I`** | 13:01:02 | **`vnp_TmnCode = "ZZZZ9999"` (8 ký tự, merchant không tồn tại)** | 200 | 137.7 ms | **`99`** | **`Unexpected error`** | **Chứng minh lỗi xảy ra TRƯỚC bước tra cứu Merchant (`02`)** |
| `BC173-J` | 13:01:02 | Đặt `vnp_IpAddr = "1.1.1.1"` (IPv4 công cộng thay vì `127.0.0.1`) | 200 | 154.0 ms | `99` | `Unexpected error` | Loại trừ giá trị `127.0.0.1` trong trường JSON `vnp_IpAddr` |
| `BC174-K1` | 17:32:42 | GD `#528` (`VNP694***09BA`, tạo `20261206143014`), ép socket IPv4 | 200 | 162.5 ms | `99` | `Unexpected error` | Xác nhận lỗi vẫn tiếp diễn sau 4,5 giờ; lệch đồng hồ `0s` |
| `BC174-K2` | 17:32:42 | GD `#512`, truyền `vnp_TransactionDate` & `vnp_CreateDate` kiểu JSON integer | 200 | 122.4 ms | `99` | `Unexpected error` | Loại trừ khác biệt kiểu dữ liệu string/number cho ngày giờ |
| `BC174-K3` | 17:32:42 | `vnp_TransactionDate == vnp_CreateDate` (cùng giây) + `TxnRef="999999"` | 200 | 153.2 ms | `99` | `Unexpected error` | Loại trừ chênh lệch thời gian giữa ngày GD và ngày tra cứu |
| **`BC174-K4`** | 17:32:42 | **Bỏ trống/xóa trường `vnp_SecureHash`** | 200 | 113.1 ms | **`99`** | **`Parameter required`** | **Xác nhận không bị thiếu trường bắt buộc ở các phép đo chuẩn** |
| **`BC174-K5`** | 17:32:42 | **Sai `vnp_Command = "invalidcmd"`** | 200 | 110.4 ms | **`99`** | **`Command not support`** | **Xác nhận tên lệnh `querydr` được chấp nhận trước khi lỗi `99`** |

---

## 4. Các bước phía Merchant đã tự kiểm tra & xác minh tuân thủ tài liệu VNPAY v2.1.0

1. **Chuỗi tạo chữ ký (`signData`) cho `querydr`:** Đúng chính xác 9 trường ngăn cách bằng ký tự `|` (KHÔNG URL-encode trước khi băm):
   `vnp_RequestId|vnp_Version|vnp_Command|vnp_TmnCode|vnp_TxnRef|vnp_TransactionDate|vnp_CreateDate|vnp_IpAddr|vnp_OrderInfo` → `HMAC-SHA512` với `vnp_HashSecret` (độ dài 32 ký tự chữ-số, không khoảng trắng).
2. **Định dạng thời gian GMT+7:** Cả `vnp_TransactionDate` (đọc từ cột `Vnp_Create_Date` bất biến lưu đúng lúc tạo URL `pay`) và `vnp_CreateDate` đều đúng 14 chữ số `yyyyMMddHHmmss` theo `Asia/Ho_Chi_Minh`, chênh lệch `0 giây` so với header `Date` từ máy chủ VNPAY.
3. **Định dạng `vnp_OrderInfo` & `vnp_IpAddr`:** Đã chuẩn hóa ASCII không dấu/không ký tự đặc biệt; `vnp_IpAddr` chuẩn hóa IPv4.
4. **Cấu trúc JSON & TLS:** Gửi `POST` JSON chuẩn tới đúng URL Sandbox `https://sandbox.vnpayment.vn/merchant_webapi/api/transaction`, bật `CURLOPT_SSL_VERIFYPEER=true` kèm CA bundle chuẩn, gửi kèm `User-Agent`.
5. **Xác minh phản hồi (Fail-closed):** Hệ thống đã cài đặt kiểm tra chặt 15 trường chữ ký phản hồi QueryDR (từ chối nếu thiếu hoặc sai chữ ký) và bảo vệ chống ghi đè đơn đã hủy quá hạn.

---

## 5. Đề nghị bộ phận Kỹ thuật VNPAY kiểm tra & hỗ trợ 4 hạng mục

Kính đề nghị quý bộ phận kiểm tra log hệ thống phía VNPAY Sandbox tại hai mốc thời gian **`2026-12-06 13:01:02 +07:00`** và **`2026-12-06 17:32:42 +07:00`** và xác nhận giúp 4 nội dung sau:

1. **Tình trạng dịch vụ Sandbox WebAPI (`merchant_webapi/api/transaction`):** Kiểm tra xem dịch vụ `querydr` / `refund` trên môi trường Sandbox hiện có đang gặp lỗi nội bộ hay bảo trì không (lý do ngay cả `vnp_TmnCode = ZZZZ9999` và `vnp_SecureHash` sai toàn bộ số `0` đều trả `99 Unexpected error` thay vì `02` / `97`).
2. **Cơ chế Whitelist IP đầu ra cho WebAPI Sandbox:** Xác nhận endpoint `https://sandbox.vnpayment.vn/merchant_webapi/api/transaction` có đang áp dụng kiểm tra Whitelist IPv4 nguồn (caller IP) trước bước tra cứu merchant hay không. Nếu có, hướng dẫn quy trình đăng ký IPv4 tĩnh của máy chủ kiểm thử/Staging vào danh sách Whitelist cho mã `OHV*****`.
3. **Quyền kích hoạt API `querydr` và `refund` cho mã Merchant `OHV*****`:** Xác nhận tài khoản Sandbox `OHV*****` đã được bật đầy đủ quyền gọi WebAPI v2.1.0 (`querydr` & `refund`) và trạng thái khóa bí mật hiện hành có đồng bộ với cổng `vpcpay.html` hay không.
4. **Cập nhật URL IPN công khai (HTTPS) trên Merchant Portal Sandbox:** Hướng dẫn/hỗ trợ cập nhật địa chỉ IPN HTTPS cố định mới (thay thế địa chỉ Quick Tunnel cũ đã ngưng hoạt động) để BookingOne có thể hoàn tất kiểm thử vòng khép kín Server-to-Server IPN thật từ máy chủ VNPAY.

---

## 6. Checklist Xoay vòng Khóa bí mật VNPAY Sandbox (Sandbox Secret Rotation Checklist — 0 secrets)

> Thực hiện checklist này nếu cần cấp lại/xoay vòng `VNPAY_HASH_SECRET` trên Sandbox (hoặc khi chuyển sang Staging/Production):

- [ ] **Bước 1 — Đề nghị cấp lại Secret Key qua kênh chính thức VNPAY:** Yêu cầu xoay vòng `vnp_HashSecret` mới cho `OHV*****` qua email/cổng quản trị Merchant VNPAY chính thức; không bao giờ chia sẻ khóa cũ hay khóa mới qua chat công khai, git commit, hay tài liệu báo cáo.
- [ ] **Bước 2 — Cập nhật duy nhất tại tệp bảo mật ngoài webroot:** Ghi giá trị mới vào `D:\Do_An_Tot_Nghiep\BookingOne\storage_secure_config\vnpay_merchant.local.env` (tuyệt đối KHÔNG ghi vào `booking_khach_san/.env` hoặc mã nguồn PHP).
- [ ] **Bước 3 — Kiểm tra khóa quyền truy cập tệp (NTFS ACL / chmod 600):** Xác nhận `storage_secure_config/vnpay_merchant.local.env` chỉ cấp quyền cho `SYSTEM`, `Administrators` và tài khoản chạy dịch vụ web (không cho `Users`/`Everyone`), và kiểm tra `GET /BookingOne/.env` trả HTTP `403`.
- [ ] **Bước 4 — Giữ nguyên chốt chặn an toàn Production:** Xác nhận trong `vnpay_merchant.local.env` vẫn giữ:
  - `APP_ENV=local` (hoặc `staging` cho môi trường test công khai)
  - `VNPAY_ALLOW_PRODUCTION=0` (chặn tuyệt đối URL Production trong suốt giai đoạn Sandbox)
  - `VNPAY_URL=https://sandbox.vnpayment.vn/paymentv2/vpcpay.html`
- [ ] **Bước 5 — Cập nhật URL IPN cố định (nếu đã có Named Tunnel / domain HTTPS):** Thay giá trị `VNPAY_IPN_PUBLIC_BASE_URL` (hiện đang trỏ tới Quick Tunnel cũ đã chết) bằng domain HTTPS cố định đã đăng ký với VNPAY, đồng thời giữ `BOOKINGONE_ALLOW_EXTERNAL_HOST=0` trên localhost (chỉ mở duy nhất `vnpay-ipn.php` và `vnpay-return.php` cho lưu lượng từ ngoài).
- [ ] **Bước 6 — Kiểm thử xác minh sau xoay vòng (3 lớp):**
  1. Tạo 1 giao dịch kiểm thử cô lập trên `admin/thanh-toan/vnpay-sandbox-test.php` (dữ liệu `Moi_Truong_Du_Lieu='test'`) → xác nhận cổng `sandbox.vnpayment.vn` mở thành công, không báo lỗi `70` (Sai chữ ký).
  2. Chạy lại phép đo `querydr` chỉ đọc → xác nhận chữ ký sai trả `97` và giao dịch không tồn tại trả `91` (không còn `99 Unexpected error`), giao dịch thật đã thanh toán trả `00` kèm chữ ký phản hồi hợp lệ.
  3. Kiểm tra nhật ký `storage_secure_config/vnpay_ipn_requests.log` và `vnpay_querydr_requests.log` xác nhận không có giá trị secret hay PII thô bị ghi ra log; dọn sạch đơn kiểm thử `R90-TEST-*` sau khi nghiệm thu.
