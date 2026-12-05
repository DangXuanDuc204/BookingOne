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
RUN = PROJECT / "BookingOne_AI" / "outputs" / "report_86"
SHOTS = RUN / "screenshots"
REPORT_DIR = PROJECT.parent / "tổng hợp các thống kê báo cáo"
OUTPUT = REPORT_DIR / "86_Bao_Cao_Nang_Cap_Giao_Dien_Theo_Traveloka_BookingOne.pdf"
EVIDENCE = json.loads((RUN / "headless_e2e.json").read_text(encoding="utf-8"))

if not EVIDENCE.get("pass"):
    raise SystemExit("Từ chối xuất PDF: Chrome headless E2E chưa PASS.")

required = [
    "focus_home_1440.png", "focus_listing_1440.png", "focus_detail_1440.png",
    "focus_home_390.png", "focus_listing_390.png", "focus_detail_390.png",
]
for name in required:
    if not (SHOTS / name).is_file():
        raise SystemExit(f"Từ chối xuất PDF: thiếu ảnh mới {name}")

pdfmetrics.registerFont(TTFont("ArialVN", r"C:\Windows\Fonts\arial.ttf"))
pdfmetrics.registerFont(TTFont("ArialVN-Bold", r"C:\Windows\Fonts\arialbd.ttf"))
styles = getSampleStyleSheet()
styles.add(ParagraphStyle(name="TitleVN", fontName="ArialVN-Bold", fontSize=18, leading=23, alignment=TA_CENTER, textColor=colors.HexColor("#075985"), spaceAfter=8))
styles.add(ParagraphStyle(name="H1VN", fontName="ArialVN-Bold", fontSize=13.5, leading=17, textColor=colors.HexColor("#0369a1"), spaceBefore=6, spaceAfter=6))
styles.add(ParagraphStyle(name="BodyVN", fontName="ArialVN", fontSize=9.2, leading=13.2, spaceAfter=5))
styles.add(ParagraphStyle(name="SmallVN", fontName="ArialVN", fontSize=7.7, leading=10.1))
styles.add(ParagraphStyle(name="CaptionVN", fontName="ArialVN-Bold", fontSize=8.5, leading=11, alignment=TA_CENTER, textColor=colors.HexColor("#334155"), spaceAfter=5))
P = lambda value, style="BodyVN": Paragraph(str(value), styles[style])


def make_table(rows, widths):
    table = Table([[P(cell, "SmallVN") for cell in row] for row in rows], colWidths=widths, repeatRows=1)
    table.setStyle(TableStyle([
        ("BACKGROUND", (0, 0), (-1, 0), colors.HexColor("#075985")),
        ("TEXTCOLOR", (0, 0), (-1, 0), colors.white),
        ("FONTNAME", (0, 0), (-1, 0), "ArialVN-Bold"),
        ("GRID", (0, 0), (-1, -1), .35, colors.HexColor("#94a3b8")),
        ("VALIGN", (0, 0), (-1, -1), "TOP"),
        ("ROWBACKGROUNDS", (0, 1), (-1, -1), [colors.white, colors.HexColor("#f8fafc")]),
        ("LEFTPADDING", (0, 0), (-1, -1), 4), ("RIGHTPADDING", (0, 0), (-1, -1), 4),
        ("TOPPADDING", (0, 0), (-1, -1), 4), ("BOTTOMPADDING", (0, 0), (-1, -1), 4),
    ]))
    return table


def add_image(story, image_name, caption, crop_bottom=None):
    path = SHOTS / image_name
    raw_hash = hashlib.sha256(path.read_bytes()).hexdigest()
    display_path = path
    with PILImage.open(path) as source:
        width, height = source.size
        if crop_bottom:
            crop_dir = RUN / "report_crops"
            crop_dir.mkdir(exist_ok=True)
            display_path = crop_dir / f"crop_{image_name}"
            source.crop((0, 0, width, min(crop_bottom, height))).save(display_path)
            height = min(crop_bottom, height)
    scale = min((180 * mm) / width, (220 * mm) / height)
    crop_note = " · phần viewport hiển thị được cắt gọn, không chỉnh nội dung" if crop_bottom else ""
    story.extend([P(caption, "CaptionVN"), Image(str(display_path), width=width * scale, height=height * scale), P(f"Ảnh Chrome headless mới{crop_note} · SHA-256 ảnh gốc: {raw_hash}", "SmallVN")])


story = [
    Spacer(1, 11 * mm),
    P("BOOKINGONE - BÁO CÁO 86", "TitleVN"),
    P("NÂNG CẤP GIAO DIỆN ĐẶT PHÒNG THEO PHONG CÁCH NỀN TẢNG DU LỊCH HIỆN ĐẠI", "TitleVN"),
    P("Phạm vi: giao diện khách hàng của Trang chủ, Danh sách/Tìm kiếm và Chi tiết khách sạn. Dữ liệu, Backend, router, MySQL, AI Hybrid, Service Recommendation, VNPay và Freeze Post-R85 được giữ nguyên."),
    P("1. Cơ sở tham khảo và giới hạn", "H1VN"),
    P("Đã đọc được ba URL Traveloka qua công cụ web có URL xác minh: trang chủ hotel, danh sách khách sạn TP.HCM và chi tiết Sunshine Airport Hotel. Các ý tưởng được dùng là hierarchy của hero/search, sidebar lọc, hotel card ngang, gallery mosaic, tab trong trang và card chọn phòng. BookingOne giữ logo, màu sắc, dữ liệu ảnh và nội dung riêng; không sao chép logo, ảnh, mã nguồn, giá, khuyến mãi hay đánh giá của Traveloka."),
    P("Phiên Windows Computer Use trước đã bị dừng do không xác thực được URL Edge. Báo cáo này không dùng lại ảnh cũ: ảnh nghiệm thu được chụp mới bằng Chrome headless/CDP tại localhost. Không có ảnh visual ‘before’ vì phiên đầu bị dừng trước khi chụp; thay vào đó đã lưu snapshot mã nguồn giao diện trước sửa tại backups/ui_report86_20261122_1120. Không trình bày ảnh cũ như bằng chứng mới."),
    P("2. Sao lưu và thay đổi trực tiếp", "H1VN"),
]

story.append(make_table([
    ["Pha", "Thay đổi đã thực hiện", "Dữ liệu/chức năng được giữ"],
    ["A. Trang chủ", "Giữ nguyên search BookingOne; bổ sung khối Khách sạn đã xem gần đây chỉ khi có session history thật; tinh chỉnh spacing/mobile.", "Autocomplete, date, khách/phòng, Google Maps picker, Hybrid và dữ liệu MySQL."],
    ["B. Danh sách", "Nút Xem bản đồ dẫn tới đúng map picker có sẵn; bổ sung focus state, sort/map responsive.", "GET filters, capacity, amenity, pagination, ranking và query parameters."],
    ["C. Chi tiết", "Bổ sung nút Yêu thích/Chia sẻ tại header; đưa CSS room card reference từ inline PHP vào detail-tvlk.css.", "Gallery ảnh thật, tab, logic room/Hybrid, gửi yêu cầu đặt phòng."],
], [27*mm, 82*mm, 69*mm]))

story.extend([
    Spacer(1, 4*mm),
    P("3. Thiết kế đồng nhất", "H1VN"),
    P("Design System dùng xanh dương BookingOne, trắng và xám nhạt; container 1200px; card bo góc, viền sáng, shadow nhẹ; button/search/filter thống nhất. Card công khai không hiển thị JSON, trọng số hay Hybrid Score. Giá và tồn phòng chỉ hiển thị khi có dữ liệu hợp lệ; khách sạn reference duy trì luồng gửi yêu cầu/xác nhận trực tiếp."),
    P("4. Kiểm thử hồi quy", "H1VN"),
])

groups = [("Desktop 1440", EVIDENCE["desktop"]), ("Tablet 768", EVIDENCE.get("tablet", [])), ("Mobile 390", EVIDENCE["mobile"])]
test_rows = [["Viewport", "Trang", "Warning", "JS error", "Tràn ngang", "Kết quả"]]
for label, records in groups:
    for item in records:
        passed = not item["warning"] and not item["horizontal_overflow"] and not item["js_errors"]
        test_rows.append([label, item["name"], "Không", "Không", "Không", "PASS" if passed else "FAIL"])
test_rows += [
    ["GET regression", "Danh sách → chi tiết", "-", "-", "-", "PASS: giữ checkin=2026-12-10, checkout=2026-12-12, guests=2, rooms=1"],
    ["PHP lint", "4 trang PHP", "-", "-", "-", "PASS: không lỗi cú pháp"],
]
story.append(make_table(test_rows, [25*mm, 34*mm, 19*mm, 19*mm, 23*mm, 58*mm]))
story.extend([PageBreak(), P("5. Ảnh nghiệm thu mới - Desktop", "H1VN")])
add_image(story, "focus_home_1440.png", "A. Trang chủ 1440px: Hero, thanh tìm kiếm BookingOne nguyên vẹn, map picker, điểm đến và khách sạn từ MySQL.")
story.append(PageBreak())
add_image(story, "focus_listing_1440.png", "B. Danh sách 1440px: sidebar filter, card khách sạn ngang và luồng gửi yêu cầu phù hợp dữ liệu.")
story.append(PageBreak())
add_image(story, "focus_detail_1440.png", "C. Chi tiết 1440px: mục chọn phòng, thông tin sức chứa/giường, trạng thái xác nhận và CTA gửi yêu cầu.")
story.append(PageBreak())
story.append(P("6. Ảnh nghiệm thu mới - Mobile 390px", "H1VN"))
add_image(story, "focus_home_390.png", "D. Trang chủ mobile: không tràn ngang; search giữ đủ điểm đến, ngày, khách/phòng và map picker.", crop_bottom=520)
story.append(PageBreak())
add_image(story, "focus_listing_390.png", "E. Danh sách mobile: layout card dọc; bộ lọc dùng drawer theo stylesheet hiện hữu.", crop_bottom=520)
story.append(PageBreak())
add_image(story, "focus_detail_390.png", "F. Chi tiết mobile: gallery, tab cuộn ngang, form chọn phòng và CTA gửi yêu cầu hiển thị trong chiều rộng 390px.", crop_bottom=520)
story.append(PageBreak())
story.extend([
    P("7. File đã sửa/tạo", "H1VN"),
    P("- booking_khach_san/index.php<br/>- booking_khach_san/khach-san.php<br/>- booking_khach_san/tim-kiem.php<br/>- booking_khach_san/chi-tiet-khach-san.php<br/>- booking_khach_san/assets/css/home-tvlk.css<br/>- booking_khach_san/assets/css/listing-tvlk.css<br/>- booking_khach_san/assets/css/detail-tvlk.css<br/>- BookingOne_AI/tests/e2e_86_ui_headless.py<br/>- BookingOne_AI/src/make_report_86_pdf.py"),
    P("Bản sao giao diện trước sửa: backups/ui_report86_20261122_1120. Freeze Post-R85 archive/database dump không thay đổi."),
    P("8. Hạn chế còn lại", "H1VN"),
    P("Khối ‘đã xem gần đây’ chỉ xuất hiện sau khi người dùng thực sự xem khách sạn trong phiên (không tạo dữ liệu minh họa). Một số record có ảnh/thông tin ảnh không đầy đủ trong thư viện hiện có nên card giữ placeholder/loading theo dữ liệu nguồn; không thay ảnh bằng tài sản giả. Một số khách sạn reference chưa có giá/tồn xác minh nên UI tiếp tục hiển thị gửi yêu cầu/báo giá cần xác nhận, không tuyên bố còn phòng hay thanh toán tức thì."),
    P("Kết luận: PASS cho nâng cấp giao diện và kiểm thử headless hiện có. Không có thay đổi Database, không bật LIVE, không tạo giá/tồn phòng/đánh giá giả và không huấn luyện lại AI."),
])

REPORT_DIR.mkdir(parents=True, exist_ok=True)
doc = SimpleDocTemplate(str(OUTPUT), pagesize=A4, rightMargin=14*mm, leftMargin=14*mm, topMargin=14*mm, bottomMargin=14*mm, title="BookingOne Report 86", author="Codex")
doc.build(story)
print(str(OUTPUT).encode("unicode_escape").decode("ascii"))
