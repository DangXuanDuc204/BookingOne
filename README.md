# BookingOne

Website đặt phòng khách sạn trực tuyến tích hợp **Hệ tư vấn gợi ý chọn phòng và đặt dịch vụ** (PHP + MySQL + Flask AI).

## Cấu trúc dự án
- `booking_khach_san/`: Mã nguồn Website khách hàng và 3 cổng quản trị (Đối tác Khách sạn, Nhân viên Vận hành, Admin Tổng).
- `BookingOne_AI/`: Dịch vụ Hệ tư vấn AI (Flask + Waitress `wsgi.py`, TF-IDF + LSA-64, NMF chủ đề tiếng Việt, Bộ giải tổ hợp đa phòng, Gợi ý dịch vụ đi kèm, Notebook huấn luyện `notebooks/huan_luyen_mo_hinh_he_tu_van.ipynb`).
- `database/`: Tệp CSDL sạch mới nhất (`ql_datphongkhachsan_clean_final.sql`) và các tác vụ cron/sao lưu tự động.

## Khởi chạy nhanh (Localhost / XAMPP)
1. Import `database/ql_datphongkhachsan_clean_final.sql` vào MySQL (`ql_datphongkhachsan`).
2. Sao chép `booking_khach_san/.env.example` thành `booking_khach_san/.env` và điền thông số kết nối CSDL.
3. Khởi chạy hệ thống bằng `.\start_bookingone.ps1` (hoặc chạy `python wsgi.py` trong `BookingOne_AI/`).
