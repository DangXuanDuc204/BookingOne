from pathlib import Path
import json
from reportlab.lib.pagesizes import A4
from reportlab.lib.units import mm
from reportlab.lib.styles import getSampleStyleSheet, ParagraphStyle
from reportlab.platypus import SimpleDocTemplate, Paragraph, Spacer, PageBreak, Image
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from PIL import Image as PI
ROOT=Path(__file__).resolve().parents[2]; OUT=ROOT/'BookingOne_AI'/'outputs'; SH=OUT/'report_82_7'/'screenshots'; PDF=ROOT.parent/'tổng hợp các thống kê báo cáo'/'82.8_Bao_Cao_Khac_Phuc_Do_Chinh_Xac_He_Tu_Van_BookingOne.pdf'; CASES=json.loads((OUT/'report_82_8_cases.json').read_text(encoding='utf-8'))
pdfmetrics.registerFont(TTFont('Arial',r'C:\Windows\Fonts\arial.ttf')); pdfmetrics.registerFont(TTFont('ArialB',r'C:\Windows\Fonts\arialbd.ttf')); ss=getSampleStyleSheet(); ss.add(ParagraphStyle(name='v',fontName='Arial',fontSize=9,leading=13)); ss.add(ParagraphStyle(name='h',fontName='ArialB',fontSize=15,textColor='#075985')); ss.add(ParagraphStyle(name='t',fontName='ArialB',fontSize=20,alignment=1,textColor='#075985')); P=lambda x,k='v':Paragraph(str(x),ss[k])
def I(p,w=175*mm,h=110*mm):
 im=PI.open(p); z=min(w/im.width,h/im.height); return Image(str(p),im.width*z,im.height*z)
st=[Spacer(1,20*mm),P('BOOKINGONE - BÁO CÁO 82.8','t'),P('KHẮC PHỤC GỢI Ý SAI ĐỊA ĐIỂM','t'),P('Đã sửa lỗi Đà Nẵng trả Ninh Bình bằng parser city canonical và hard-filter trước ranking.'),PageBreak(),P('1. Nguyên nhân gốc','h'),P('PHP trước đây không gửi thành phố từ mô tả chuyến đi. Khi thiếu tinh_thanh, recommender chấm toàn catalogue reference; Content/Amenity cao khiến Emeralda Resort Ninh Bình đứng Top-1. Nay parser nhận diện Đà Nẵng/Da Nang, Hà Nội/Ha Noi, TP.HCM/Sài Gòn, Nha Trang, Phú Quốc và Đà Lạt, rồi gửi city canonical.'),P('Gia đình 4 người được ghi là tổng khách, không tự hiểu thành 4 người lớn; 3 đêm không tự dựng ngày.'),PageBreak(),P('2. Hard Filtering và Hybrid','h'),P('Thứ tự: parser → canonical city → lọc khách sạn đúng địa điểm → lọc sức chứa/tiện nghi bắt buộc → Hybrid ranking. Trọng số: Content 40%, Price 25%, Distance 20%, Amenity 15%. Thiếu giá/tọa độ là N/A, không tạo điểm giả.'),P('3. Regression 12 tình huống','h')]
for x in CASES: st.append(P(f"{x['case']}: HTTP {x['http']}; cities={', '.join(x['cities']) or '-'}; hotels={x['hotel_ids']}"))
st += [P('Assertion: family_danang không chứa Ninh Bình; kết quả 12/12, 0 violation.'),PageBreak(),P('4. Chrome thực tế','h'),I(SH/'advisor_desktop_1440.png'),P('Desktop 1440px - đúng địa điểm.'),PageBreak(),I(SH/'advisor_tablet_768.png',135*mm,160*mm),P('Tablet 768px - không tràn ngang.'),PageBreak(),I(SH/'advisor_mobile_390.png',80*mm,170*mm),P('Mobile 390px - đúng tiêu chí.'),PageBreak(),P('5. File sửa và giới hạn','h'),P('Sửa: goi-y-khach-san.php (parser city/tổng khách), api_goi_y.py (metadata hard_filter), test_report828_destination.py (12 regression), report_82_8_cases.json (evidence). Model v82.7, dữ liệu khách sạn, CSRF/RBAC/OAuth được giữ nguyên.'),P('Giới hạn: gần biển chỉ dùng khi dữ liệu xác minh; reference thiếu giá/tồn kho; chưa có relevance labels; cơ cấu khách cần rõ.')]
SimpleDocTemplate(str(PDF),pagesize=A4,rightMargin=18*mm,leftMargin=18*mm,topMargin=16*mm,bottomMargin=16*mm).build(st); print(PDF)
