# DECISION LOG — CÁC VẤN ĐỀ CẦN CHỦ DỰ ÁN QUYẾT ĐỊNH (CẬP NHẬT BC170)
- Cập nhật: `2026-12-06T00:40:13+07:00` | Không hỏi lại các quyết định đã phê duyệt (`OA-01`, `OA-02`, `OA-03`, `OA-13`).

## DEC-01 — OA-07: Đơn tiền mặt `#3` & `#4` (`TX #3/#4`, tổng `5.280.000đ`)
- **Trạng thái:** `NEED_OWNER_CONFIRMATION` (giữ nguyên 100%, không chạm trong BC170).
- **Khuyến nghị:** Chủ dự án xác nhận bằng văn bản trạng thái thu tiền mặt ngoài hệ thống nếu muốn đóng sổ.

## DEC-02 — 3 mã giảm giá `DEMO10`, `DEMO15`, `DEMO20` đang `active` trong `MA_GIAM_GIA`
- **Trạng thái:** `NEED_OWNER_DECISION` (giữ nguyên cho kịch bản thử nghiệm).

## DEC-03 — Đăng ký lại Public HTTPS IPN URL với VNPAY Sandbox (`G10 BLOCKED_EXTERNAL`)
- **Trạng thái:** `BLOCKED_EXTERNAL` (cổng VNPAY Sandbox & Return URL đã `PASS_SANDBOX_GATEWAY` với đơn `#655`/`#512`, nhưng Quick Tunnel cũ `trycloudflare.com` đã offline -> VNPAY server-to-server IPN không thể gọi vào `localhost`).
- **Khuyến nghị:** Khi cần kiểm thử IPN live từ máy chủ VNPAY, Chủ dự án cấu hình Named Tunnel HTTPS cố định và đăng ký IPN URL tương ứng trên VNPAY Merchant Portal (không mở toàn bộ Apache/MariaDB/Admin ra Internet).

## DEC-04 — 10/17 Hạng mục chặn Thương mại hóa Go-Live (`G25 COMMERCIAL_GOLIVE_BLOCKED`)
- **Trạng thái:** `BLOCKED_EXTERNAL` (tách riêng hoàn toàn: `verified_commercial_paid_rows=0`, VNPAY Production tắt, cần hợp đồng đối tác thật, credential sản xuất, dữ liệu giao dịch VNĐ thật cho ML dự báo giá).

## DEC-05 — Trạng thái Hồ sơ Học thuật BC168 (`docs/thesis_final/`)
- **Trạng thái:** `DRAFT_BASELINE_PENDING_PRODUCT_FINALIZATION` (tạm dừng 100% theo Mục XIX cho đến khi Chủ dự án trực tiếp nghiệm thu và xác nhận `OWNER_ACCEPTED`).
