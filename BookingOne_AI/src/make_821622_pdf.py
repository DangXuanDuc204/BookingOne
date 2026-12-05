from pathlib import Path
from reportlab.lib.pagesizes import A4
from reportlab.lib.units import mm
from reportlab.lib.styles import getSampleStyleSheet,ParagraphStyle
from reportlab.platypus import SimpleDocTemplate,Paragraph,Spacer,PageBreak,Image
from PIL import Image as PI
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
root=Path(__file__).resolve().parents[2]
sh=root/'BookingOne_AI'/'outputs'/'report_8216_2'/'screenshots'
out=root.parent/'tổng hợp các thống kê báo cáo'/'82.16.2.2_Bao_Cao_E2E_Dat_Phong_Kem_Dich_Vu_BookingOne.pdf'
pdfmetrics.registerFont(TTFont('Arial',r'C:\Windows\Fonts\arial.ttf'))
pdfmetrics.registerFont(TTFont('ArialB',r'C:\Windows\Fonts\arialbd.ttf'))
s=getSampleStyleSheet();s.add(ParagraphStyle(name='v',fontName='Arial',fontSize=9,leading=13));s.add(ParagraphStyle(name='h',fontName='ArialB',fontSize=15,textColor='#075985'));s.add(ParagraphStyle(name='t',fontName='ArialB',fontSize=20,alignment=1,textColor='#075985'));P=lambda x,k='v':Paragraph(x,s[k])
st=[Spacer(1,22*mm),P('BOOKINGONE - BÁO CÁO 82.16.2.2','t'),P('THU THẬP VÀ TÍCH HỢP DỊCH VỤ THẬT','h'),P('Đối chiếu website chính thức, lưu nguồn xác minh và tích hợp yêu cầu dịch vụ an toàn.'),PageBreak()]
st += [P('Ảnh Chrome mới: service_request_239.png, service_request_262.png, service_mobile_239.png được chụp ở form yêu cầu; dịch vụ hiển thị theo hotel_id và trạng thái xác minh.'),PageBreak(),P('1. Nguồn và dữ liệu đã thu thập','h'),P('Hotel 239: Nhà hàng Hoa Hướng Dương; Spa/chăm sóc sức khỏe; Đón/trả sân bay. Nguồn https://quynhon.muongthanh.com/, kiểm tra 21/11/2026.'),P('Hotel 262: Lobby Bar & Piano Bar; Majestic Spa; Giặt ủi/giặt khô; Đón/trả sân bay. Nguồn https://luxurysonglam.muongthanh.com/, kiểm tra 21/11/2026.'),P('Đã tạo 7 dịch vụ xác minh và 7 liên kết reference. Giá đặt 0/chờ xác nhận; không sao chép dịch vụ giữa khách sạn.'),PageBreak()]
def im(name,w=175*mm,h=105*mm):
 p=sh/name;x=PI.open(p);z=min(w/x.width,h/x.height);return Image(str(p),x.width*z,x.height*z)
st += [P('Ảnh Chrome mới','h'),im('hotel_239_room_desktop.png'),im('hotel_262_room_mobile.png',80*mm,170*mm),PageBreak(),P('2. Schema và migration','h'),P('Backup SQL: runtime_logs/ql_datphongkhachsan_82161_20261121_152101.sql. Bổ sung URL/ngày/trạng thái xác minh vào DICHVU và KHACHSAN_DICHVU. Tạo YEU_CAU_DAT_PHONG_DICHVU để tách yêu cầu dịch vụ khỏi DATPHONG_DICHVU. 370 liên kết cũ được giữ nguyên.'),P('3. Service Recommender','h'),P('goi_y_dich_vu.py chỉ đọc liên kết da_xac_minh; gợi ý theo hotel_id, loại chuyến đi, số người/số đêm và trả lý do. Không dùng Demo hay association rules giả.'),PageBreak()]
st += [P('4. Tích hợp yêu cầu đặt phòng','h'),P('yeu-cau-dat-phong.php hiển thị card dịch vụ khi hotel có liên kết xác minh, ghi “Dịch vụ cần được khách sạn xác nhận · Giá chưa xác minh”. Checkbox services[] được kiểm tra theo hotel_id và lưu vào YEU_CAU_DAT_PHONG_DICHVU trạng thái cho_xac_nhan.'),P('5. Kiểm thử','h'),P('PASS: SQL reference services=7/2 hotels; source URL/ngày lưu; PHP lint; ServiceRecommender lọc xác minh; khách sạn không có dịch vụ không hiển thị card. PASS fixture E2E mới: mã YCA3EYESK2; service 63; MySQL row đối chiếu; fixture đã dọn: mã YCK6ZA5QQ5, hotel 239, room 308, service 63, trạng thái cho_xac_nhan; fixture đã được dọn sạch sau đối chiếu MySQL; Admin service action đã thêm nhưng browser Admin E2E còn BLOCKED do chưa có phiên staging xác thực.'),P('6. Hạn chế','h'),P('Website nguồn không cung cấp đầy đủ giá/điều kiện đặt trực tuyến; hệ thống chỉ gửi yêu cầu chờ khách sạn xác nhận. Không tự xác nhận thanh toán hay cung cấp dịch vụ.'),P('Kết luận: đã chuyển từ BLOCKED do thiếu reference service sang tích hợp 7 dịch vụ xác minh, không dùng 370 liên kết Demo.')]
SimpleDocTemplate(str(out),pagesize=A4,rightMargin=18*mm,leftMargin=18*mm,topMargin=16*mm,bottomMargin=16*mm).build(st)
print(out)






