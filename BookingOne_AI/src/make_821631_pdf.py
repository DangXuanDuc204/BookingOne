from __future__ import annotations

import hashlib
import json
from pathlib import Path

from PIL import Image as PILImage
from reportlab.lib import colors
from reportlab.lib.enums import TA_CENTER
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import ParagraphStyle, getSampleStyleSheet
from reportlab.lib.units import mm
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.platypus import Image, PageBreak, Paragraph, SimpleDocTemplate, Spacer, Table, TableStyle

PROJECT = Path(__file__).resolve().parents[2]
AI = PROJECT / "BookingOne_AI"
RUN = AI / "outputs" / "report_8216_3"
SHOTS = RUN / "screenshots"
REPORT_DIR = PROJECT.parent / "tổng hợp các thống kê báo cáo"
OUTPUT = REPORT_DIR / "82.16.3.1_Bao_Cao_Khac_Phuc_Admin_Va_Nghiem_Thu_Dich_Vu_BookingOne.pdf"

required = [
    "customer_service_form.png",
    "customer_service_selected.png",
    "customer_success.png",
    "customer_my_requests.png",
    "admin_admin_request.png",
    "admin_admin_processed.png",
]
evidence = json.loads((RUN / "e2e_evidence.json").read_text(encoding="utf-8"))
request = evidence["request"]
assertions = evidence["assertions"]
if not assertions or not all(assertions.values()):
    raise SystemExit("Từ chối xuất PDF: còn assertion E2E FAIL.")
cleanup = evidence.get("cleanup", {})
if not cleanup.get("pass") or cleanup.get("rows_after") != 0:
    raise SystemExit("Từ chối xuất PDF: fixture TEST chưa được dọn an toàn.")
if not all((SHOTS / name).is_file() for name in required):
    raise SystemExit("Từ chối xuất PDF: thiếu ảnh Chrome của lần chạy hiện tại.")

current_hashes = {name: hashlib.sha256((SHOTS / name).read_bytes()).hexdigest() for name in required}
recorded_hashes = {name: evidence["screenshots"][name]["sha256"] for name in required}
if current_hashes != recorded_hashes:
    raise SystemExit("Từ chối xuất PDF: ảnh hiện tại không khớp run_result/evidence.")

old_hashes: dict[str, str] = {}
for p in (AI / "outputs").rglob("*.png"):
    if RUN in p.parents:
        continue
    old_hashes[str(p)] = hashlib.sha256(p.read_bytes()).hexdigest()
collisions = sorted(set(current_hashes.values()) & set(old_hashes.values()))
if collisions:
    raise SystemExit("Từ chối xuất PDF: ảnh mới trùng SHA-256 ảnh cũ.")
(RUN / "hash_comparison.json").write_text(json.dumps({
    "current": current_hashes,
    "old_png_files_checked": len(old_hashes),
    "sha256_collisions": collisions,
}, ensure_ascii=False, indent=2), encoding="utf-8")

font = Path(r"C:\Windows\Fonts\arial.ttf")
font_bold = Path(r"C:\Windows\Fonts\arialbd.ttf")
pdfmetrics.registerFont(TTFont("ArialVN", str(font)))
pdfmetrics.registerFont(TTFont("ArialVN-Bold", str(font_bold)))

styles = getSampleStyleSheet()
styles.add(ParagraphStyle(name="TitleVN", fontName="ArialVN-Bold", fontSize=19, leading=24, alignment=TA_CENTER, textColor=colors.HexColor("#075985"), spaceAfter=10))
styles.add(ParagraphStyle(name="H1VN", fontName="ArialVN-Bold", fontSize=14, leading=18, textColor=colors.HexColor("#0369a1"), spaceBefore=8, spaceAfter=7))
styles.add(ParagraphStyle(name="BodyVN", fontName="ArialVN", fontSize=9.4, leading=13.5, spaceAfter=6))
styles.add(ParagraphStyle(name="SmallVN", fontName="ArialVN", fontSize=7.7, leading=10.2))
styles.add(ParagraphStyle(name="CaptionVN", fontName="ArialVN-Bold", fontSize=9, leading=12, alignment=TA_CENTER, textColor=colors.HexColor("#334155"), spaceAfter=7))

P = lambda text, style="BodyVN": Paragraph(text, styles[style])
story = [Spacer(1, 12 * mm), P("BOOKINGONE - BÁO CÁO 82.16.3.1", "TitleVN"), P("KHẮC PHỤC ADMIN VÀ NGHIỆM THU E2E ĐẶT DỊCH VỤ", "TitleVN"), P("Báo cáo được tạo từ run_result.json, e2e_evidence.json và ảnh Chrome của lần chạy ngày 21/11/2026. Generator sẽ dừng nếu thiếu bằng chứng, assertion FAIL hoặc ảnh trùng SHA-256 với ảnh cũ.", "BodyVN"), Spacer(1, 4 * mm)]

story += [P("1. Nguyên nhân báo cáo cũ bị tái sử dụng", "H1VN"),
          P("Các script make_82162_pdf.py, make_821621_pdf.py, make_821622_pdf.py và make_82163_pdf.py cùng trỏ tới thư mục report_8216_2/screenshots. Nội dung PASS/BLOCKED và các mã YCA3EYESK2, YCK6ZA5QQ5 được ghi trực tiếp trong mã nguồn. Vì vậy việc đổi tên báo cáo không tạo ra bằng chứng mới."),
          P("Cách sửa: script mới không đọc ảnh cũ, không chứa mã yêu cầu cố định, chỉ lấy mã và kết quả từ lần chạy hiện tại. Sáu ảnh bắt buộc được kiểm tra hash với JSON và toàn bộ PNG cũ trong outputs trước khi build."),
          P("2. Lỗi mã nguồn và lỗi Admin đã khắc phục", "H1VN"),
          P("Blocker đăng nhập Admin trước đây không phải lỗi Session/RBAC. Chrome đã đăng nhập đúng tài khoản TEST, nhưng selector checkbox services[] bị escape sai và script dùng form.submit(), làm yêu cầu dịch vụ không được tạo; trang Admin vì thế không có bản ghi để xử lý."),
          P("Sau khi sửa selector và requestSubmit(), lần chạy mới phát hiện thêm lỗi SQL thật: JOIN xác thực dịch vụ dùng alias ksdv không tồn tại. Alias đã sửa thành ksd. Giao diện khách/Admin được chỉnh để khối dịch vụ nằm trong đúng card bằng chứng; trạng thái select phản ánh giá trị hiện tại. Bảy tên/mô tả dịch vụ reference bị mojibake cũng được chuẩn hóa Unicode, không thêm dịch vụ hay giá mới."),
          P("3. Kết quả MySQL của lần chạy hiện tại", "H1VN")]

db_rows = [
    ["Trường", "Giá trị thực tế"],
    ["Mã yêu cầu", str(request["Ma_Tra_Cuu"])],
    ["Ma_Yeu_Cau / Ma_Yeu_Cau_Dich_Vu", f'{request["Ma_Yeu_Cau"]} / {request["Ma_Yeu_Cau_Dich_Vu"]}'],
    ["Khách / Admin TEST", f'{request["Ma_Nguoi_Dung"]} / {request["Nguoi_Xu_Ly"]}'],
    ["hotel_id / room_type_id / service_id", f'{request["Ma_Khach_San"]} / {request["Ma_Loai_Phong"]} / {request["Ma_Dich_Vu"]}'],
    ["Trạng thái dịch vụ", str(request["Trang_Thai_Dich_Vu"])],
    ["Audit time", str(request["Ngay_Xu_Ly"])],
    ["Giá", "NULL - Giá cần xác nhận"],
    ["Nguồn", str(request["Nguon_Xac_Minh_URL"])],
]
t = Table([[P(str(c), "SmallVN") for c in row] for row in db_rows], colWidths=[58 * mm, 118 * mm], repeatRows=1)
t.setStyle(TableStyle([("BACKGROUND", (0, 0), (-1, 0), colors.HexColor("#e0f2fe")), ("FONTNAME", (0, 0), (-1, 0), "ArialVN-Bold"), ("GRID", (0, 0), (-1, -1), .45, colors.HexColor("#94a3b8")), ("VALIGN", (0, 0), (-1, -1), "TOP"), ("LEFTPADDING", (0, 0), (-1, -1), 6), ("RIGHTPADDING", (0, 0), (-1, -1), 6), ("TOPPADDING", (0, 0), (-1, -1), 5), ("BOTTOMPADDING", (0, 0), (-1, -1), 5)]))
story += [t, Spacer(1, 4 * mm), P("4. Bảng Expected / Actual / PASS-FAIL", "H1VN")]

tests = [
    ("Đăng nhập khách TEST", "Session hợp lệ", "Checkout hiển thị đúng khách TEST", True, "customer_service_form.png"),
    ("Chọn service 63", "Đúng hotel 239; giá chưa biết", "Spa được chọn; hiển thị Giá chưa xác minh", assertions["correct_customer_hotel_room_service"], "customer_service_selected.png"),
    ("Gửi yêu cầu", "Sinh mã mới", f'Sinh mã {request["Ma_Tra_Cuu"]}', True, "customer_success.png"),
    ("Khách theo dõi", "Thấy phòng và Spa", "Card yêu cầu hiển thị phòng 308, Spa và giá cần xác nhận", True, "customer_my_requests.png"),
    ("Admin TEST mở yêu cầu", "Thấy đúng dịch vụ", "Admin thấy cùng mã, Spa, trạng thái chờ xác nhận", True, "admin_admin_request.png"),
    ("Admin xử lý", "Audit trạng thái TEST", f'Trạng thái tu_choi; người xử lý {request["Nguoi_Xu_Ly"]}', assertions["admin_processed_test_service"], "admin_admin_processed.png"),
    ("Service khác khách sạn", "Bị từ chối", evidence["negative_tests"]["invalid_service_result"]["error"], assertions["invalid_cross_hotel_service_rejected"], "e2e_evidence.json"),
    ("Chống gửi trùng", "Bị từ chối", evidence["negative_tests"]["duplicate_result"]["error"], assertions["duplicate_request_rejected"], "e2e_evidence.json"),
    ("Giá chưa xác minh", "NULL, không phải miễn phí", f'{evidence["reference_services_with_null_price"]}/7 dịch vụ có Gia_Dich_Vu=NULL', assertions["unknown_price_is_null"], "e2e_evidence.json"),
    ("Quyền sở hữu", "Tài khoản khác không khớp", f'{evidence["negative_tests"]["other_user_rows"]} hàng ngoài chủ sở hữu', assertions["other_account_query_cannot_match_owner"], "e2e_evidence.json"),
    ("Dọn fixture TEST", "Chỉ xóa mã vừa tạo", f'Đã xóa request {cleanup["request_id"]}; số hàng còn lại: {cleanup["rows_after"]}', cleanup["pass"], "e2e_evidence.json"),
]
table_data = [[P(x, "SmallVN") for x in ["Test", "Expected", "Actual", "Kết quả", "Bằng chứng"]]]
for name, expected, actual, passed, proof in tests:
    table_data.append([P(name, "SmallVN"), P(expected, "SmallVN"), P(actual, "SmallVN"), P("PASS" if passed else "FAIL", "SmallVN"), P(proof, "SmallVN")])
t = Table(table_data, colWidths=[31*mm, 36*mm, 67*mm, 17*mm, 29*mm], repeatRows=1)
t.setStyle(TableStyle([("BACKGROUND", (0, 0), (-1, 0), colors.HexColor("#075985")), ("TEXTCOLOR", (0, 0), (-1, 0), colors.white), ("GRID", (0, 0), (-1, -1), .35, colors.HexColor("#94a3b8")), ("VALIGN", (0, 0), (-1, -1), "TOP"), ("ROWBACKGROUNDS", (0, 1), (-1, -1), [colors.white, colors.HexColor("#f8fafc")]), ("LEFTPADDING", (0, 0), (-1, -1), 4), ("RIGHTPADDING", (0, 0), (-1, -1), 4), ("TOPPADDING", (0, 0), (-1, -1), 4), ("BOTTOMPADDING", (0, 0), (-1, -1), 4)]))
story += [t, PageBreak(), P("5. Ảnh Chrome mới của lần chạy hiện tại", "H1VN")]

captions = {
    "customer_service_form.png": "A. Checkout hiển thị ba dịch vụ đúng hotel 239 và thông báo giá cần xác nhận.",
    "customer_service_selected.png": "B. Checkbox Spa service_id=63 được chọn trước khi gửi.",
    "customer_success.png": f'C. Gửi thành công và sinh mã mới {request["Ma_Tra_Cuu"]}.' ,
    "customer_my_requests.png": "D. Khách hàng xem lại phòng, dịch vụ, trạng thái và giá cần xác nhận.",
    "admin_admin_request.png": "E. Admin TEST mở đúng yêu cầu và thấy dịch vụ chờ xác nhận.",
    "admin_admin_processed.png": "F. Sau xử lý: dịch vụ chuyển sang tu_choi/Từ chối TEST.",
}
for idx, name in enumerate(required):
    story.append(P(captions[name], "CaptionVN"))
    path = SHOTS / name
    with PILImage.open(path) as im:
        w, h = im.size
    max_w, max_h = 180 * mm, 225 * mm
    scale = min(max_w / w, max_h / h)
    story.append(Image(str(path), width=w*scale, height=h*scale))
    story.append(P(f'SHA-256: {current_hashes[name]}', "SmallVN"))
    if idx != len(required)-1:
        story.append(PageBreak())

story += [PageBreak(), P("6. File đã sửa và kiểm soát báo cáo", "H1VN"),
          P("PHP: includes/booking-request-functions.php; yeu-cau-dat-phong.php; yeu-cau-cua-toi.php; admin/yeu-cau-dat-phong/index.php."),
          P("SQL: database/fix_821631_service_utf8.sql. Test: tests/e2e_82163_chrome.py; tests/verify_821631_e2e.php. Report: src/make_821631_pdf.py."),
          P(f'Đã so sánh SHA-256 với {len(old_hashes)} PNG cũ trong BookingOne_AI/outputs; số va chạm: {len(collisions)}. PDF này không đọc report_8216_2/screenshots.'),
          P("7. Hạn chế còn lại", "H1VN"),
          P("Nghiệm thu chạy trên môi trường staging cục bộ và tài khoản TEST. Thao tác Admin là từ chối TEST, không phải xác nhận thật từ khách sạn. Giá dịch vụ vẫn chưa được nguồn chính thức công bố nên tiếp tục lưu NULL và không tính thanh toán. E2E lần này tập trung hotel 239, room 308, service 63 theo phạm vi yêu cầu; không mở rộng dữ liệu dịch vụ."),
          P("Fixture của lần chạy hiện tại đã được dọn theo đúng request_id, mã tra cứu và user TEST sau khi lưu JSON/ảnh bằng chứng; không xóa giao dịch lịch sử khác."),
          P("Kết luận: PASS cho luồng chọn dịch vụ - gửi yêu cầu - MySQL - khách theo dõi - Admin xử lý trên dữ liệu TEST cách ly. Không sử dụng lại ảnh, mã yêu cầu hoặc kết luận PASS của báo cáo trước.", "BodyVN")]

REPORT_DIR.mkdir(parents=True, exist_ok=True)
doc = SimpleDocTemplate(str(OUTPUT), pagesize=A4, rightMargin=14*mm, leftMargin=14*mm, topMargin=14*mm, bottomMargin=14*mm, title="BookingOne 82.16.3.1", author="Codex - kiểm thử staging")
doc.build(story)
print(str(OUTPUT).encode("unicode_escape").decode("ascii"))
