# Hướng dẫn cấu hình HTTPS cố định cho VNPAY IPN (Cloudflare Named Tunnel)

Quick Tunnel (`*.trycloudflare.com`) cấp URL ngẫu nhiên mỗi lần khởi động lại nên **không phù hợp làm IPN URL cố định** trên VNPAY Merchant Portal (`OHV***`).

## Phần kỹ thuật đã chuẩn bị sẵn trên máy
- Isolated IPN Gateway (`127.0.0.1:8090`): `tools/vnpay_ipn_gateway.py` — chỉ cho phép `GET /BookingOne/vnpay-ipn.php` và `GET /BookingOne/vnpay-return.php`, chặn `403` toàn bộ `/admin/`, `phpMyAdmin`, `.env`.
- Script khởi chạy Named Tunnel: `tools/start_vnpay_named_tunnel.ps1`.

## Các bước người dùng cần thực hiện (yêu cầu tài khoản Cloudflare & VNPAY Merchant)
1. Đăng nhập Cloudflare CLI:
   `tools\cloudflared.exe tunnel login`
2. Tạo Named Tunnel cố định và trỏ DNS tới tên miền của bạn (ví dụ `vnpay-ipn.tenmien.vn`):
   `tools\cloudflared.exe tunnel create bookingone-vnpay-ipn`
   `tools\cloudflared.exe tunnel route dns bookingone-vnpay-ipn vnpay-ipn.tenmien.vn`
3. Chạy `tools\start_vnpay_named_tunnel.ps1` (khởi động Gateway `8090` + Named Tunnel).
4. Cập nhật `VNPAY_IPN_PUBLIC_BASE_URL=https://vnpay-ipn.tenmien.vn/BookingOne` trong `storage_secure_config/vnpay_merchant.local.env`.
5. Đăng nhập **VNPAY Sandbox Merchant Portal** (`OHV***`) và lưu **IPN URL** = `https://vnpay-ipn.tenmien.vn/BookingOne/vnpay-ipn.php`.
