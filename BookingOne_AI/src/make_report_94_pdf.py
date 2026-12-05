"""Generate the single evidence-based Report 94 PDF from the current test run."""
from __future__ import annotations

import json
import sys
from datetime import datetime
from pathlib import Path

from reportlab.lib import colors
from reportlab.lib.enums import TA_CENTER
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import ParagraphStyle, getSampleStyleSheet
from reportlab.lib.units import cm
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.lib.utils import ImageReader
from reportlab.platypus import (Image, KeepTogether, PageBreak, Paragraph,
                                SimpleDocTemplate, Spacer, Table, TableStyle)

if hasattr(sys.stdout, "reconfigure"):
    sys.stdout.reconfigure(encoding="utf-8")

ROOT = Path(r"D:\Do_An_Tot_Nghiep\BookingOne")
OUT = Path(r"D:\Do_An_Tot_Nghiep\tổng hợp các thống kê báo cáo\94_Tong_Hoan_Thien_Du_Lieu_Giao_Dien_Chuc_Nang_BookingOne.pdf")
E2E = ROOT / "BookingOne_AI" / "outputs" / "report_94" / "catalog_safety.json"
SHOTS = E2E.parent / "screenshots"

FONT = r"C:\Windows\Fonts\arial.ttf"
FONT_BOLD = r"C:\Windows\Fonts\arialbd.ttf"
pdfmetrics.registerFont(TTFont("ArialVN", FONT))
pdfmetrics.registerFont(TTFont("ArialVN-Bold", FONT_BOLD))

styles = getSampleStyleSheet()
styles.add(ParagraphStyle(name="TitleVN", parent=styles["Title"], fontName="ArialVN-Bold", fontSize=22, leading=28, textColor=colors.HexColor("#0F4C81"), alignment=TA_CENTER, spaceAfter=12))
styles.add(ParagraphStyle(name="SubVN", parent=styles["Normal"], fontName="ArialVN", fontSize=10, leading=15, textColor=colors.HexColor("#475569"), alignment=TA_CENTER))
styles.add(ParagraphStyle(name="H1VN", parent=styles["Heading1"], fontName="ArialVN-Bold", fontSize=15, leading=20, textColor=colors.HexColor("#0F4C81"), spaceBefore=8, spaceAfter=7))
styles.add(ParagraphStyle(name="H2VN", parent=styles["Heading2"], fontName="ArialVN-Bold", fontSize=12, leading=16, textColor=colors.HexColor("#075985"), spaceBefore=8, spaceAfter=5))
styles.add(ParagraphStyle(name="BodyVN", parent=styles["BodyText"], fontName="ArialVN", fontSize=9.5, leading=14, textColor=colors.HexColor("#1E293B"), spaceAfter=6))
styles.add(ParagraphStyle(name="SmallVN", parent=styles["BodyText"], fontName="ArialVN", fontSize=7.8, leading=10.5, textColor=colors.HexColor("#334155")))
styles.add(ParagraphStyle(name="CaptionVN", parent=styles["BodyText"], fontName="ArialVN", fontSize=8, leading=11, textColor=colors.HexColor("#475569"), alignment=TA_CENTER, spaceBefore=3, spaceAfter=8))


def p(text: str, style: str = "BodyVN") -> Paragraph:
    return Paragraph(text, styles[style])


def table(rows, widths, header=True):
    data = [[p(str(c), "SmallVN") for c in row] for row in rows]
    result = Table(data, colWidths=widths, repeatRows=1 if header else 0, hAlign="LEFT")
    commands = [
        ("GRID", (0, 0), (-1, -1), 0.35, colors.HexColor("#CBD5E1")),
        ("VALIGN", (0, 0), (-1, -1), "MIDDLE"),
        ("LEFTPADDING", (0, 0), (-1, -1), 5), ("RIGHTPADDING", (0, 0), (-1, -1), 5),
        ("TOPPADDING", (0, 0), (-1, -1), 5), ("BOTTOMPADDING", (0, 0), (-1, -1), 5),
    ]
    if header:
        commands += [("BACKGROUND", (0, 0), (-1, 0), colors.HexColor("#0F4C81")), ("TEXTCOLOR", (0, 0), (-1, 0), colors.white)]
    for idx in range(1 if header else 0, len(rows)):
        if idx % 2 == 0:
            commands.append(("BACKGROUND", (0, idx), (-1, idx), colors.HexColor("#F8FAFC")))
    result.setStyle(TableStyle(commands))
    return result


def footer(canvas, doc):
    canvas.saveState()
    canvas.setFont("ArialVN", 8)
    canvas.setFillColor(colors.HexColor("#64748B"))
    canvas.drawString(1.55 * cm, 1.0 * cm, "BookingOne - Báo cáo 94 - dữ liệu kiểm chứng từ lần chạy hiện tại")
    canvas.drawRightString(19.4 * cm, 1.0 * cm, f"Trang {doc.page}")
    canvas.restoreState()


def screenshot(name: str, caption: str, width=16.6 * cm):
    path = SHOTS / name
    raw_width, raw_height = ImageReader(str(path)).getSize()
    img = Image(str(path), width=width, height=width * raw_height / raw_width)
    return KeepTogether([img, p(caption, "CaptionVN")])


def mobile_pair(left_name: str, left_caption: str, right_name: str, right_caption: str):
    width = 7.0 * cm
    images = []
    for name in (left_name, right_name):
        path = SHOTS / name
        raw_width, raw_height = ImageReader(str(path)).getSize()
        images.append(Image(str(path), width=width, height=width * raw_height / raw_width))
    grid = Table([[images[0], images[1]]], colWidths=[8.2 * cm, 8.2 * cm], hAlign="CENTER")
    grid.setStyle(TableStyle([("VALIGN", (0, 0), (-1, -1), "TOP"), ("ALIGN", (0, 0), (-1, -1), "CENTER")]))
    captions = Table([[p(left_caption, "CaptionVN"), p(right_caption, "CaptionVN")]], colWidths=[8.2 * cm, 8.2 * cm], hAlign="CENTER")
    captions.setStyle(TableStyle([("VALIGN", (0, 0), (-1, -1), "TOP")]))
    return KeepTogether([grid, captions])


def main():
    result = json.loads(E2E.read_text(encoding="utf-8"))
    OUT.parent.mkdir(parents=True, exist_ok=True)
    doc = SimpleDocTemplate(str(OUT), pagesize=A4, leftMargin=1.55 * cm, rightMargin=1.55 * cm, topMargin=1.45 * cm, bottomMargin=1.55 * cm)
    story = []
    story += [Spacer(1, 1.0 * cm), p("BÁO CÁO 94", "TitleVN"), p("Hoàn thiện an toàn dữ liệu khách sạn, luồng yêu cầu và giao diện BookingOne", "SubVN"), Spacer(1, 0.45 * cm)]
    story += [p("Kết luận thực hiện", "H1VN"), p("Đợt triển khai này sửa các lỗi xác minh được trong mã nguồn: loại bỏ việc tự gán sức chứa cho khách sạn chưa có danh mục phòng, ngăn giao diện suy ra 2 khách/phòng khi dữ liệu trẻ em chưa xác minh, thay các nhãn công khai không phù hợp bằng trạng thái yêu cầu xác nhận, và tắt hiển thị lỗi PHP ra HTML trong khi vẫn log nội bộ.")]
    story += [p("Các giới hạn nghiệp vụ không bị che giấu: 33 khách sạn reference chưa có loại phòng; toàn bộ giá và tồn phòng xác minh hiện chỉ nằm ở dữ liệu Demo ẩn. Không có bản ghi reference nào được chuyển sang đặt trực tiếp, không tạo giá/tồn kho, không thanh toán VNPAY LIVE.")]
    story += [p("Phạm vi và trạng thái hạ tầng", "H1VN"), table([
        ["Hạng mục", "Kết quả lần chạy"],
        ["Backup trước sửa", "Snapshot source + MySQL tạo lúc 2026-11-26 17:55; SQL 2,854,011 bytes; SHA-256 D3C0425D93A4B22329CFEDAED0CF524A13723AE77279885877CD38427EBAC893."],
        ["MySQL / Apache / Flask", "MySQL và Apache cục bộ chạy; /api/health trả healthy, database connected, 495 room types."],
        ["VNPAY", "Sandbox credential có cấu hình cục bộ; tunnel callback chưa có URL. LIVE giữ OFF; không thực hiện giao dịch cổng."],
        ["Chrome", "Headless Chrome kiểm thử trực tiếp localhost ở 1440px và 390px; ảnh trong báo cáo là ảnh mới của lần chạy này."],
    ], [4.0 * cm, 13.0 * cm])]
    story += [PageBreak(), p("1. Kiểm kê dữ liệu và quyết định an toàn", "H1VN")]
    story += [table([
        ["Tập dữ liệu", "Số lượng", "Diễn giải"],
        ["Khách sạn reference công khai", "144", "Có thể được khám phá và gửi yêu cầu; không có quyền tự đặt trực tiếp nếu thiếu xác nhận thương mại."],
        ["Khách sạn Demo active", "50 (ẩn)", "Giữ nguyên; không công khai, không dùng để lấp giá/tồn cho reference."],
        ["Reference chưa có room type active", "33", "Giữ hồ sơ, hiển thị trạng thái cần tư vấn thay vì tạo phòng/giá giả."],
        ["Phòng có giá và tồn trong kiểm kê", "136 active Demo; 0 reference", "Không chuyển dữ liệu Demo sang reference."],
        ["DATPHONG hiện có", "120", "Không reset, không xóa lịch sử trong đợt này."],
    ], [4.6 * cm, 2.6 * cm, 9.8 * cm])]
    story += [p("Danh sách 33 hồ sơ cần hoàn thiện dữ liệu bao gồm Hilton Đà Nẵng (#201), Meliá Hanoi (#146), Sheraton Nha Trang (#154), Pullman Danang (#303) và các hồ sơ khác đã được kiểm kê. Các hồ sơ này không bị xóa hay đổi ID; thay vào đó luồng chi tiết hiển thị yêu cầu tư vấn để chờ đối tác xác nhận phòng, giá, tồn, chính sách và quyền nhận booking.")]
    story += [p("2. File mã nguồn đã sửa", "H1VN"), table([
        ["File", "Thay đổi có kiểm chứng"],
        ["includes/booking-request-functions.php", "Loại bỏ sức chứa ngầm 4 người lớn/2 trẻ em của yêu cầu tư vấn cấp khách sạn. Dữ liệu thiếu để NULL; ngưỡng form chỉ là chống lạm dụng, không phải kết luận sức chứa."],
        ["chi-tiet-khach-san.php", "Không suy ra 2 khách/phòng khi chưa có danh mục; chính sách trẻ em thiếu dữ liệu chuyển thành yêu cầu kiểm tra sức chứa. Cập nhật thông điệp công khai sang xác nhận thông tin."],
        ["includes/hotel-card.php", "Không gắn nhãn reference; card dùng thông điệp gửi yêu cầu kiểm tra giá và phòng."],
        ["config/config.php", "Tắt display_errors, bật error log nội bộ để không lộ stack trace/đường dẫn trên HTML."],
        ["BookingOne_AI/tests/e2e_94_catalog_safety.py", "Kịch bản Chrome mới: danh sách Đà Nẵng, khách sạn #201 không phòng và #239 có danh mục phòng, ở Desktop/Mobile."],
    ], [5.2 * cm, 11.8 * cm])]
    story += [PageBreak(), p("3. Kiểm thử giao diện trực tiếp", "H1VN")]
    story += [p("Ảnh dưới đây được tạo lại lúc " + result["generated_at"] + ". Không dùng ảnh Header/Gallery thay cho khu vực phòng.")]
    story += [screenshot("roomless_201_1440.png", "Hình 1 - Desktop #rooms, hotel_id=201: chưa có danh mục phòng; UI chỉ cho liên hệ tư vấn, không tạo giá/tồn hoặc sức chứa.")]
    story += [screenshot("rooms_239_1440.png", "Hình 2 - Desktop #rooms, hotel_id=239: danh mục phòng thật, badge đề xuất phù hợp và giá cần xác nhận.")]
    story += [PageBreak(), p("4. Kiểm thử Mobile và hồi quy", "H1VN")]
    story += [mobile_pair(
        "roomless_201_390.png", "Hình 3 - Mobile 390px, #rooms chưa có loại phòng: không tràn ngang; CTA là liên hệ tư vấn.",
        "rooms_239_390.png", "Hình 4 - Mobile 390px, #rooms có danh mục: biểu mẫu và đề xuất hiển thị trong khu vực phòng.",
    )]
    story += [p("Bảng Expected / Actual", "H1VN"), table([
        ["Test", "Expected", "Actual", "Kết quả"],
        ["PHP lint (4 file sửa)", "Không lỗi cú pháp", "php -l PASS", "PASS"],
        ["Consult #201", "Không gán sức chứa giả", "adult_capacity=null, child_capacity=null; validate không kết luận phòng phù hợp", "PASS"],
        ["Desktop 1440", "Không Warning/JS error/overflow", "3 URL PASS", "PASS"],
        ["Mobile 390", "Không Warning/JS error/overflow", "3 URL PASS", "PASS"],
        ["Flask health", "API phản hồi", "healthy, database connected", "PASS"],
        ["VNPAY callback", "Không tuyên bố đã thanh toán", "Tunnel URL thiếu; chưa chạy callback cổng", "BLOCKED"],
    ], [3.1 * cm, 4.8 * cm, 6.2 * cm, 2.9 * cm])]
    story += [PageBreak(), p("5. Những việc không được báo PASS", "H1VN")]
    story += [p("Chưa thể nghiệm thu đặt phòng trực tiếp cho 144 khách sạn reference vì thiếu đồng thời dữ liệu đối tác xác nhận: bảng giá theo ngày, tồn phòng, số lượng phòng vật lý, quyền nhận booking và chính sách cọc/hủy. Hoàn thiện mô tả hoặc room type không đủ để mở bán. 33 khách sạn chưa room type cần được thu thập từ nguồn chính thức/đối tác trước, sau đó trải qua kiểm duyệt thương mại.")]
    story += [p("Chưa thực hiện VNPAY end-to-end qua cổng do callback tunnel/merchant URL chưa cấu hình. Điều kiện còn thiếu là tunnel HTTPS được cấp trên VNPAY Merchant Portal; Return URL không được dùng làm bằng chứng thanh toán, chỉ IPN có chữ ký HMAC-SHA512 hợp lệ mới cập nhật trạng thái.")]
    story += [p("Không tạo khách sạn thay thế hoặc ảnh mới trong đợt này vì chưa có nguồn chính thức và giấy phép ảnh theo từng cơ sở. Không thay đổi Kaggle/model AI, dữ liệu lịch sử, 50 Demo ẩn, 370 liên kết dịch vụ Demo, hay dữ liệu thanh toán.")]
    story += [p("Khuyến nghị bước tiếp theo", "H1VN"), p("Tiếp nhận feed đối tác có xác nhận bằng văn bản cho từng khách sạn (room type, giá, allotment, chính sách, quyền bán), áp dụng migration staging có audit, rồi kiểm thử giữ phòng/khóa tồn/VNPAY Sandbox bằng tài khoản test riêng. Chỉ khi đó mới mở khách sạn reference cho đặt trực tiếp.")]
    doc.build(story, onFirstPage=footer, onLaterPages=footer)
    print(OUT)


if __name__ == "__main__":
    main()
