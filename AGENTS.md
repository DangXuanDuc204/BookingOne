# AGENTS.md — Quy tắc dự án BookingOne

## Quy tắc bắt buộc về xuất và lưu trữ báo cáo
1. **CHỈ xuất 1 file báo cáo PDF duy nhất**: Từ nay, sau mỗi công việc, chỉ xuất **1 file `.pdf`** (không xuất thêm `.md`, `.zip` hoặc ảnh rời vào thư mục tổng hợp; ảnh phục vụ kiểm thử có thể giữ trong thư mục dự án khi cần).
2. **Thư mục lưu trữ & đặt tên**:
   - Lưu trực tiếp tại: `D:\Do_An_Tot_Nghiep\tổng hợp các thống kê báo cáo` (không ghi đè các báo cáo đã có trước đó).
   - Đặt tên theo số báo cáo, ví dụ: `82.3_Bao_Cao_BookingOne.pdf`.
3. **Nội dung bắt buộc trong PDF**:
   - Nội dung công việc đã thực hiện.
   - Danh sách file mã nguồn đã chỉnh sửa.
   - Kết quả kiểm thử và các lỗi còn tồn tại.
   - Ảnh chụp Chrome thực tế được nhúng trực tiếp vào PDF.
   - Ảnh Before/After khi có sửa giao diện, gồm đầy đủ Desktop và Mobile.
4. **Tiêu chuẩn hình ảnh & trình bày**:
   - Ảnh rõ nét, kích thước đủ lớn, có chú thích, giữ nguyên tỷ lệ, không bị cắt hoặc méo.
   - Hỗ trợ tiếng Việt đầy đủ (font Unicode), trình bày chuyên nghiệp, không có trang trắng.
5. **Kiểm tra trước khi báo hoàn thành**: Phải kiểm tra file PDF đã tồn tại, mở được bình thường và toàn bộ ảnh hiển thị đầy đủ trước khi báo hoàn thành.

## Nguyên tắc dữ liệu & giao diện
- Giữ nguyên trạng thái `KHACHSAN.Trang_Thai = 'reference'` (`144` khách sạn thật) và `active` (`50` khách sạn Demo ẩn); không tự tạo giá, tồn kho hoặc tự động xác nhận phòng cho khách sạn `reference`.
- Không đưa nhãn `"THAM KHẢO"` hoặc `"Chưa hỗ trợ đặt phòng"` lên giao diện công khai.
- Phân biệt rõ tiện nghi khách sạn (`khachsan_tiennghi`) và tiện nghi riêng từng hạng phòng (`loai_phong_tiennghi`).
