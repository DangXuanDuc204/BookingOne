# DECISION LOG — CÁC VẤN ĐỀ CẦN CHỦ DỰ ÁN QUYẾT ĐỊNH (MỤC XIX)
- Cập nhật: `2026-12-05T22:49:26+07:00` | Không hỏi lại các quyết định đã phê duyệt (`OA-01`, `OA-02`, `OA-03`, `OA-13`).

## DEC-01 — OA-07: Đơn tiền mặt `#3` & `#4` (`TX #3/#4`, tổng `5.280.000đ`)
- **Trạng thái:** `NEED_OWNER_CONFIRMATION` (giữ nguyên 100% từ BC167–BC168, chưa đụng chạm).
- **Lý do cần Chủ dự án:** Dữ liệu DB `cho_thanh_toan` không chứng minh được khách có trả tiền mặt ngoài hệ thống hay không.
- **Khuyến nghị:** Chủ dự án xác nhận bằng văn bản trước khi đóng sổ hoặc giữ nguyên làm mẫu đối soát công nợ.

## DEC-02 — 3 mã giảm giá `DEMO10`, `DEMO15`, `DEMO20` đang `active` trong `MA_GIAM_GIA`
- **Trạng thái:** `NEED_OWNER_DECISION` (giữ nguyên trong BC169 để không làm gãy kịch bản thử mã giảm giá nếu cần trình diễn).
- **Lý do cần Chủ dự án:** Xác nhận muốn giữ làm mã demo bảo vệ hay chuyển sang `inactive` trước khi đóng gói vận hành.

## DEC-03 — 10/17 Hạng mục chặn Thương mại hóa Go-Live (`COMMERCIAL_GOLIVE_BLOCKED`)
- **Trạng thái:** `BLOCKED_EXTERNAL` (tách riêng hoàn toàn khỏi phạm vi hoàn thiện phần mềm đồ án).
- **Bao gồm:** `OA-04/06/07/08/09/10/12/14/16/17` (VNPAY Production, HTTPS domain công khai, Google OAuth/SMTP/Maps sản xuất, xoay khóa `SEC-01..07`, hợp đồng đối tác thật, bản quyền 16 ảnh, dữ liệu giao dịch VNĐ thật để mở khóa mô hình ML dự báo giá VNĐ).

## DEC-04 — Trạng thái Hồ sơ Học thuật BC168
- **Trạng thái:** `DRAFT_BASELINE_PENDING_PRODUCT_FINALIZATION` (tạm dừng chỉnh sửa Word/Slide/UML/ERD theo Mục XXIV cho đến khi Chủ dự án nghiệm thu xong phần mềm).
