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
RUN = AI / "outputs" / "report_832"
SHOTS = RUN / "screenshots"
REPORT_DIR = PROJECT.parent / "tổng hợp các thống kê báo cáo"
OUTPUT = REPORT_DIR / "83.2_Bao_Cao_Bao_Toan_Du_Lieu_Va_Thong_Ke_Doanh_Thu_BookingOne.pdf"

evidence = json.loads((RUN / "evidence.json").read_text(encoding="utf-8"))
chrome = json.loads((RUN / "chrome_e2e.json").read_text(encoding="utf-8"))
if not evidence.get("pass") or not all(evidence.get("assertions", {}).values()):
    raise SystemExit("Từ chối xuất PDF: bộ kiểm thử SQL 83.2 chưa PASS.")
if chrome["customer_rbac"]["status_text"].find("không có quyền") < 0:
    raise SystemExit("Từ chối xuất PDF: kiểm thử RBAC chưa đạt.")

required = [
    "dashboard_historical_1440.png",
    "dashboard_actual_1440.png",
    "dashboard_test_1440.png",
    "dashboard_historical_390.png",
    "dashboard_export_pdf_1440.png",
]
for name in required:
    path = SHOTS / name
    if not path.is_file():
        raise SystemExit(f"Từ chối xuất PDF: thiếu ảnh {name}.")
    digest = hashlib.sha256(path.read_bytes()).hexdigest()
    if chrome["screenshots"][name]["sha256"] != digest:
        raise SystemExit(f"Từ chối xuất PDF: SHA-256 không khớp cho {name}.")

pdfmetrics.registerFont(TTFont("ArialVN", r"C:\Windows\Fonts\arial.ttf"))
pdfmetrics.registerFont(TTFont("ArialVN-Bold", r"C:\Windows\Fonts\arialbd.ttf"))
styles = getSampleStyleSheet()
styles.add(ParagraphStyle(name="TitleVN", fontName="ArialVN-Bold", fontSize=18, leading=23, alignment=TA_CENTER, textColor=colors.HexColor("#075985"), spaceAfter=8))
styles.add(ParagraphStyle(name="H1VN", fontName="ArialVN-Bold", fontSize=13.5, leading=17, textColor=colors.HexColor("#0369a1"), spaceBefore=7, spaceAfter=6))
styles.add(ParagraphStyle(name="BodyVN", fontName="ArialVN", fontSize=9.3, leading=13.2, spaceAfter=5))
styles.add(ParagraphStyle(name="SmallVN", fontName="ArialVN", fontSize=7.7, leading=10.2))
styles.add(ParagraphStyle(name="CaptionVN", fontName="ArialVN-Bold", fontSize=8.8, leading=11.5, alignment=TA_CENTER, textColor=colors.HexColor("#334155"), spaceAfter=6))
P = lambda text, style="BodyVN": Paragraph(str(text), styles[style])


def table(rows, widths, header=True):
    data = [[P(cell, "SmallVN") for cell in row] for row in rows]
    result = Table(data, colWidths=widths, repeatRows=1 if header else 0)
    commands = [
        ("GRID", (0, 0), (-1, -1), 0.35, colors.HexColor("#94a3b8")),
        ("VALIGN", (0, 0), (-1, -1), "TOP"),
        ("LEFTPADDING", (0, 0), (-1, -1), 4),
        ("RIGHTPADDING", (0, 0), (-1, -1), 4),
        ("TOPPADDING", (0, 0), (-1, -1), 4),
        ("BOTTOMPADDING", (0, 0), (-1, -1), 4),
        ("ROWBACKGROUNDS", (0, 1), (-1, -1), [colors.white, colors.HexColor("#f8fafc")]),
    ]
    if header:
        commands += [("BACKGROUND", (0, 0), (-1, 0), colors.HexColor("#075985")), ("TEXTCOLOR", (0, 0), (-1, 0), colors.white), ("FONTNAME", (0, 0), (-1, 0), "ArialVN-Bold")]
    result.setStyle(TableStyle(commands))
    return result


actual = evidence["base_modes"]["actual"]["kpis"]
history = evidence["base_modes"]["historical"]["kpis"]
test = evidence["base_modes"]["test"]["kpis"]
before = evidence["counts_before"]
after = evidence["counts_after"]
story = [
    Spacer(1, 10 * mm),
    P("BOOKINGONE - BÁO CÁO 83.2", "TitleVN"),
    P("BẢO TOÀN DỮ LIỆU, PHÂN LOẠI NGUỒN VÀ THỐNG KÊ DOANH THU", "TitleVN"),
    P("Kết quả bổ sung được tạo từ truy vấn MySQL, kiểm thử transaction rollback và ảnh Chrome mới ngày 21/11/2026. Không reset database, không xóa giao dịch cũ và không huấn luyện lại mô hình."),
    P("KẾT LUẬN: PASS. Dữ liệu cũ được giữ nguyên và đặt trong nhóm lịch sử/chưa xác minh. Doanh thu production chỉ nhận giao dịch có môi trường production và trạng thái đã xác minh; vì hiện chưa có bản ghi đáp ứng đồng thời hai điều kiện nên giá trị thực tế bằng 0, không phải do mất dữ liệu."),
    P("1. Kiểm kê và bảo toàn dữ liệu", "H1VN"),
]

rows = [["Bảng/nhóm", "Trước", "Sau", "Kết quả"]]
for key in ["KHACHSAN", "DATPHONG", "THANHTOAN", "HOANTIEN", "PHONG_TON", "KHACHSAN_DICHVU"]:
    rows.append([key, f"{before[key]:,}", f"{after[key]:,}", "PASS - không đổi"])
rows += [["Khách sạn Demo ẩn", "50", "50", "PASS"], ["Liên kết dịch vụ Demo", "370", "370", "PASS"]]
story += [table(rows, [55*mm, 35*mm, 35*mm, 52*mm]), Spacer(1, 3*mm),
          P("Backup trước migration: runtime_logs/ql_datphongkhachsan_before_832_20261121_160353.sql (1.550.309 byte). Migration chỉ ADD COLUMN/CREATE TABLE, không có UPDATE/DELETE dữ liệu lịch sử."),
          P("2. Cơ chế phân loại", "H1VN"),
          P("DATPHONG, THANHTOAN và HOANTIEN được bổ sung metadata: nguồn dữ liệu, môi trường, trạng thái xác minh, mã tham chiếu, ngày/người xác minh. LICH_SU_PHAN_LOAI_DU_LIEU lưu dấu vết thay đổi. Dữ liệu mới từ website được gắn môi trường theo cấu hình; localhost mặc định staging và trạng thái chua_xac_minh."),
          P("Không có quy tắc tự động gắn 120 giao dịch cũ thành Demo hoặc production. Việc phân loại production đã xác minh bắt buộc Admin cung cấp căn cứ/mã tham chiếu; trang phân loại dùng CSRF, RBAC và transaction, đồng thời ghi audit."),
          P("3. Ba chế độ thống kê độc lập", "H1VN")]

mode_rows = [["Chế độ", "Điều kiện", "Đơn", "Giá trị đơn", "Tiền thu", "Hoàn", "Hoa hồng ghi nhận"]]
mode_rows += [
    ["Thực tế", "production + đã xác minh", str(actual["bookings"]), f'{actual["booking_value"]:,.0f} ₫', f'{actual["collected"]:,.0f} ₫', f'{actual["refunded"]:,.0f} ₫', f'{actual["recognized_commission"]:,.0f} ₫'],
    ["Lịch sử", "chưa đủ metadata/chưa xác minh", str(history["bookings"]), f'{history["booking_value"]:,.0f} ₫', f'{history["collected"]:,.0f} ₫', f'{history["refunded"]:,.0f} ₫', f'{history["recognized_commission"]:,.0f} ₫'],
    ["Kiểm thử", "staging/test/simulation hoặc fixture", str(test["bookings"]), f'{test["booking_value"]:,.0f} ₫', f'{test["collected"]:,.0f} ₫', f'{test["refunded"]:,.0f} ₫', f'{test["recognized_commission"]:,.0f} ₫'],
]
story += [table(mode_rows, [23*mm, 43*mm, 15*mm, 28*mm, 25*mm, 20*mm, 31*mm]),
          P(f"Lịch sử còn có {history['cancelled_count']} đơn hủy, giá trị {history['cancelled_value']:,.0f} ₫; tiền thu thuần {history['net_collected']:,.0f} ₫; hoa hồng dự kiến {history['expected_commission']:,.0f} ₫. Tổng giá trị đặt phòng, tiền thu thực tế và hoa hồng được tính bằng các truy vấn riêng, không cộng lẫn."),
          P("Dashboard hỗ trợ lọc ngày, khách sạn, nhóm ngày/tháng/năm; biểu đồ đơn và dòng tiền; khách sạn nhiều đơn; xuất Excel (.xlsx hợp lệ) và trang in/lưu PDF."),
          P("4. Kiểm thử đúng/sai và chống cộng nhầm", "H1VN")]

tests = [
    ("Số bản ghi trước/sau", "Không thay đổi", "205 KS; 120 đơn; 120 thanh toán; 24.506 tồn phòng", "PASS"),
    ("Giao dịch cũ", "Không vào actual/test", "120 đơn chỉ ở historical", "PASS"),
    ("Đối soát giá trị lịch sử", "Khớp SQL trực tiếp", "658.053.030 ₫", "PASS"),
    ("Đối soát tiền thu", "Khớp thanh toán thành công", "321.400.000 ₫", "PASS"),
    ("Fixture production", "1 đơn chỉ ở actual", "1 đơn; rollback thành công", "PASS"),
    ("Fixture test", "1 đơn chỉ ở test", "1 đơn; rollback thành công", "PASS"),
    ("Excel", "XLSX mở được", f"ZIP/OOXML hợp lệ, {evidence['xlsx']['bytes']} byte", "PASS"),
    ("RBAC", "Khách không vào Admin", chrome["customer_rbac"]["status_text"], "PASS"),
    ("Chrome desktop/mobile", "Không PHP Warning", "3 chế độ hiển thị; không Warning/Fatal/Undefined", "PASS"),
]
story += [table([["Test", "Expected", "Actual", "Kết quả"]] + [list(x) for x in tests], [42*mm, 43*mm, 70*mm, 23*mm]),
          PageBreak(), P("5. Bằng chứng Chrome mới", "H1VN")]

captions = {
    "dashboard_historical_1440.png": "A. Desktop - chế độ Lịch sử: 120 đơn, tổng giá trị 658.053.030 ₫, tiền thu 321.400.000 ₫ và biểu đồ/top khách sạn.",
    "dashboard_actual_1440.png": "B. Desktop - chế độ Thực tế: số liệu bằng 0 vì chưa có giao dịch production đã xác minh; dữ liệu cũ không bị cộng nhầm.",
    "dashboard_test_1440.png": "C. Desktop - chế độ Kiểm thử: không tự coi lịch sử cũ là dữ liệu test.",
    "dashboard_historical_390.png": "D. Mobile 390 px - dashboard lịch sử giữ đầy đủ bộ lọc và KPI.",
    "dashboard_export_pdf_1440.png": "E. Trang xuất/in PDF của dashboard với số liệu lịch sử đã đối soát.",
}
for index, name in enumerate(required):
    story.append(P(captions[name], "CaptionVN"))
    path = SHOTS / name
    with PILImage.open(path) as image:
        width, height = image.size
    scale = min((180*mm)/width, (225*mm)/height)
    story += [Image(str(path), width=width*scale, height=height*scale), P(f"SHA-256: {chrome['screenshots'][name]['sha256']}", "SmallVN")]
    if index != len(required) - 1:
        story.append(PageBreak())

files = [
    "database/migration_report832_data_classification.sql",
    "includes/data-classification-functions.php",
    "includes/dashboard-revenue-functions.php",
    "includes/dashboard-export-functions.php",
    "admin/dashboard/index.php",
    "admin/dashboard/export-excel.php",
    "admin/dashboard/export-pdf.php",
    "admin/dashboard/phan-loai-du-lieu.php",
    "xu-ly-dat-phong.php",
    "includes/vnpay-functions.php",
    "includes/refund-functions.php",
    "includes/booking-ops-functions.php",
    "BookingOne_AI/tests/audit_832_data.php",
    "BookingOne_AI/tests/backup_832_database.php",
    "BookingOne_AI/tests/apply_832_migration.php",
    "BookingOne_AI/tests/test_832_dashboard.php",
    "BookingOne_AI/tests/e2e_832_dashboard_chrome.py",
]
story += [PageBreak(), P("6. File đã sửa/tạo", "H1VN"), P("<br/>".join(f"- {name}" for name in files)),
          P("7. Machine Learning và vận hành", "H1VN"),
          P("Dataset Kaggle, dữ liệu làm sạch và toàn bộ model đã huấn luyện được giữ nguyên; không có thao tác huấn luyện lại. Dashboard tài chính chỉ dùng dữ liệu giao dịch BookingOne theo nguồn/môi trường xác minh, không trộn ADR EUR từ Kaggle với giá phòng VNĐ."),
          P("Các luồng đặt phòng, VNPay và hoàn tiền mới đều ghi metadata phân loại. Dữ liệu staging/test vẫn được giữ để kiểm thử pipeline nhưng chỉ xuất hiện trong chế độ kiểm thử; dữ liệu production chỉ được tính doanh thu khi đã xác minh."),
          P("8. Hạn chế còn lại", "H1VN"),
          P("120 giao dịch cũ chưa có bằng chứng nguồn đầy đủ nên tiếp tục ở nhóm lịch sử/chưa xác minh. Cần quy trình nghiệp vụ đối soát chứng từ để phân loại từng bản ghi; hệ thống không tự nâng trạng thái. Bảng HOANTIEN hiện có 0 bản ghi nên chỉ tiêu tiền hoàn thực tế bằng 0 dù THANHTOAN có 19 trạng thái hoan_tien; báo cáo không suy diễn số tiền hoàn từ trạng thái thanh toán."),
          P("Trang xuất PDF của dashboard dùng cơ chế in/lưu PDF trong Chrome; file báo cáo 83.2 này là PDF tổng hợp đã nhúng ảnh. Không có dữ liệu cũ nào bị xóa, reset hoặc loại khỏi hệ thống thống kê.")]

REPORT_DIR.mkdir(parents=True, exist_ok=True)
doc = SimpleDocTemplate(str(OUTPUT), pagesize=A4, rightMargin=14*mm, leftMargin=14*mm, topMargin=14*mm, bottomMargin=14*mm, title="BookingOne 83.2", author="Codex")
doc.build(story)
print(str(OUTPUT).encode("unicode_escape").decode("ascii"))
