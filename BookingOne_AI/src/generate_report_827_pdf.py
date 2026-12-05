from pathlib import Path
import json, hashlib
from reportlab.lib import colors
from reportlab.lib.enums import TA_CENTER
from reportlab.lib.pagesizes import A4, landscape
from reportlab.lib.styles import getSampleStyleSheet, ParagraphStyle
from reportlab.lib.units import mm
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.platypus import SimpleDocTemplate, Paragraph, Spacer, Table, TableStyle, PageBreak, Image, KeepTogether
from PIL import Image as PILImage

ROOT=Path(__file__).resolve().parents[2]
AI=ROOT/'BookingOne_AI'; OUT=AI/'outputs'/'report_82_7'
PDF=ROOT.parent/'tổng hợp các thống kê báo cáo'/'82.7_Bao_Cao_Hoan_Thien_He_Tu_Van_AI_Va_Huan_Luyen_Du_Lieu_BookingOne.pdf'
pdfmetrics.registerFont(TTFont('Arial',r'C:\Windows\Fonts\arial.ttf')); pdfmetrics.registerFont(TTFont('Arial-Bold',r'C:\Windows\Fonts\arialbd.ttf'))
styles=getSampleStyleSheet()
for s in styles.byName.values(): s.fontName='Arial'
styles.add(ParagraphStyle(name='TitleVN',parent=styles['Title'],fontName='Arial-Bold',fontSize=20,leading=25,textColor=colors.HexColor('#075985'),alignment=TA_CENTER,spaceAfter=12))
styles.add(ParagraphStyle(name='H1VN',parent=styles['Heading1'],fontName='Arial-Bold',fontSize=15,leading=19,textColor=colors.HexColor('#075985'),spaceBefore=10,spaceAfter=7))
styles.add(ParagraphStyle(name='H2VN',parent=styles['Heading2'],fontName='Arial-Bold',fontSize=11.5,leading=15,textColor=colors.HexColor('#0f172a'),spaceBefore=7,spaceAfter=4))
styles.add(ParagraphStyle(name='BodyVN',parent=styles['BodyText'],fontSize=9.2,leading=13,spaceAfter=5))
styles.add(ParagraphStyle(name='SmallVN',parent=styles['BodyText'],fontSize=7.5,leading=10,textColor=colors.HexColor('#475569')))

def P(x,style='BodyVN'): return Paragraph(str(x),styles[style])
def table(data,widths=None,header=True):
    t=Table([[P(c,'SmallVN') for c in row] for row in data],colWidths=widths,repeatRows=1 if header else 0,hAlign='LEFT')
    cmds=[('VALIGN',(0,0),(-1,-1),'TOP'),('GRID',(0,0),(-1,-1),.35,colors.HexColor('#cbd5e1')),('LEFTPADDING',(0,0),(-1,-1),4),('RIGHTPADDING',(0,0),(-1,-1),4),('TOPPADDING',(0,0),(-1,-1),4),('BOTTOMPADDING',(0,0),(-1,-1),4)]
    if header: cmds += [('BACKGROUND',(0,0),(-1,0),colors.HexColor('#e0f2fe')),('FONTNAME',(0,0),(-1,0),'Arial-Bold')]
    t.setStyle(TableStyle(cmds)); return t
def img(path,maxw=175*mm,maxh=115*mm):
    im=PILImage.open(path); w,h=im.size; scale=min(maxw/w,maxh/h); return Image(str(path),w*scale,h*scale)
def bullet(text): return P('• '+text)
def footer(canvas,doc):
    canvas.saveState(); canvas.setFont('Arial',7); canvas.setFillColor(colors.HexColor('#64748b')); canvas.drawString(18*mm,10*mm,'BookingOne - Báo cáo 82.7'); canvas.drawRightString(192*mm,10*mm,f'Trang {doc.page}'); canvas.restoreState()

audit=json.loads((OUT/'data_quality_report_v82_7.json').read_text(encoding='utf-8'))
metrics=json.loads((OUT/'training_metrics_v82_7.json').read_text(encoding='utf-8'))
browser=json.loads((OUT/'screenshots'/'browser_results.json').read_text(encoding='utf-8'))
story=[]
story += [Spacer(1,22*mm),P('BOOKINGONE - BÁO CÁO 82.7','TitleVN'),P('KIỂM TOÁN, HUẤN LUYỆN LẠI VÀ HOÀN THIỆN HỆ TƯ VẤN GỢI Ý CHỌN PHÒNG VÀ ĐẶT DỊCH VỤ','TitleVN'),Spacer(1,8*mm),P('Ngày kiểm thử: 21/11/2026 - Môi trường Windows/XAMPP/Python 3.13','BodyVN'),P('Phạm vi: dữ liệu Hotel Booking Demand, mô hình ADR, Recommendation Engine, dịch vụ, Flask API và 3 điểm chạm giao diện PHP/MySQL.','BodyVN'),Spacer(1,8*mm),table([['Kết luận chính','Trạng thái'],['Recommendation Engine / Flask','HOẠT ĐỘNG - /api/health healthy, MySQL connected'],['Mô hình ADR EUR','ĐÃ HUẤN LUYỆN v82.7 - nghiên cứu, không dùng giá bán VNĐ'],['Mô hình giá VNĐ','CHUA_DU_DU_LIEU - checkout tiếp tục dùng MySQL GIA_PHONG'],['Dịch vụ khách sạn thật','CHƯA CÓ LIÊN KẾT XÁC MINH - không gợi ý dịch vụ Demo'],['Giao diện','Autocomplete + mô tả chuyến đi + responsive đã kiểm thử']], [115*mm,55*mm]),PageBreak()]

story += [P('1. Đối chiếu báo cáo cũ với mã hiện tại','H1VN')]
rows=[['Nhóm BC','Kết luận kiểm toán 82.7','Phân loại'],['02-03, 30, 70','Model Random Forest cũ load được; metrics lịch sử tái lập 13,9516/22,5673/0,8139. ADR xác minh là EUR, không phải USD.','Đã có, giới hạn miền dữ liệu'],['12, 15-19, 68','Haversine, Content-Based Cosine, Hybrid và Flask API còn trong mã; test script thực chạy đạt yêu cầu.','Đã có và hoạt động'],['22','Metrics cũ không được tái sử dụng làm kết quả mới vì thiếu nhãn liên quan thật trên catalogue 144 KS.','Kết quả cũ không đại diện'],['23-28','Module gợi ý dịch vụ hoạt động với catalogue Demo; DB hiện có 0 liên kết dịch vụ cho khách sạn reference.','Có nhưng không đủ dữ liệu thật'],['73.1','Các test cũ dùng catalogue Demo/fixture vẫn hữu ích cho hồi quy thuật toán, không phải bằng chứng hành vi thật.','PASS kỹ thuật, giới hạn dữ liệu'],['79-81.8','144 khách sạn reference công khai; 50 active Demo ẩn; 359 hạng phòng reference.','Đã có và hoạt động'],['82.2-82.5','Giao diện Traveloka hiện hành được giữ nguyên; chỉ bổ sung 3 điểm chạm AI.','Không xây dựng lại']]
story += [table(rows,[25*mm,105*mm,40*mm]),P('Không có repository Git tại workspace. Model cũ và raw dataset được giữ nguyên; artefact v82.7 dùng tên/thư mục phiên bản riêng.','BodyVN')]

story += [P('2. Kiểm kê dữ liệu và chất lượng','H1VN'),table([['Dataset','Kích thước/nguồn','Vai trò'],['hotel_bookings.csv','119.390 dòng × 32 cột; 16.855.599 byte; Kaggle/Hotel Booking Demand','Huấn luyện ADR EUR'],['bookingone_vnd_price_dataset.csv','Dataset trích xuất từ MySQL BookingOne','Đánh giá readiness VNĐ; CHUA_DU_DU_LIEU'],['vihorec_hotels.csv','27.792 byte; ViHoRec kèm README/LICENSE','Đối chiếu catalogue, không dùng làm nhãn sở thích'],['data.csv / tripadvisor.csv','Đã phát hiện trong workspace; không trộn vào ADR vì schema/nguồn khác','Không dùng huấn luyện v82.7'],['hotel_bookings_clean_v82_7.csv',f"{audit['clean_rows']:,} dòng; giữ bản ghi trùng do không có transaction ID",'Đầu ra tái lập v82.7']], [45*mm,80*mm,45*mm])]
story += [P('Chính sách làm sạch','H2VN')]
for x in audit['rules']: story.append(bullet(x))
story += [table([['Chỉ tiêu','Giá trị'],['Raw',f"{audit['raw_rows']:,} × {audit['raw_columns']}"],['Dòng drop_duplicates cũ loại',f"{audit['rows_removed_by_legacy_drop_duplicates']:,}"],['Dòng sạch v82.7',f"{audit['clean_rows']:,}"],['Bị loại tổng',f"{audit['removed_rows_total']:,}"],['ADR <= 0',f"{audit['removed_reason_counts_nonexclusive']['adr_non_positive']:,}"],['ADR >= 1000',f"{audit['removed_reason_counts_nonexclusive']['adr_ge_1000']:,}"],['Không có người lớn',f"{audit['removed_reason_counts_nonexclusive']['no_adult']:,}"],['0 đêm',f"{audit['removed_reason_counts_nonexclusive']['zero_nights']:,}"]],[75*mm,45*mm])]
story += [P('Đơn vị ADR','H2VN'),P('BC02 ghi USD là sai. Dataset mô tả hai khách sạn tại Bồ Đào Nha giai đoạn 2015-2017; BC03/30/70 và tài liệu nguồn xác nhận ADR là EUR. Pipeline không quy đổi sang VNĐ.','BodyVN'),img(OUT/'eda_overview_v82_7.png',175*mm,100*mm),P('Hình 1. EDA sinh trực tiếp từ dataset thật: ADR, số đêm, số khách, loại khách sạn, mùa vụ và missing rate.','SmallVN'),PageBreak()]

story += [P('3. Huấn luyện và đánh giá Machine Learning','H1VN'),P('Split mới theo thời gian 70%/15%/15% để giảm lạc quan do chia ngẫu nhiên. 17 đặc trưng chỉ gồm thông tin có thể biết lúc dự đoán; loại reservation_status, status_date, is_canceled, assigned_room_type và các trường hậu nghiệm có nguy cơ leakage. Random state = 827.','BodyVN')]
mrows=[['Mô hình','MAE test','RMSE test','R² test','Train (s)','ms/dòng']]
for name,v in metrics['models'].items(): mrows.append([name,f"{v['test']['mae_eur']:.4f}",f"{v['test']['rmse_eur']:.4f}",f"{v['test']['r2']:.4f}",f"{v['train_seconds']:.2f}",f"{v['test']['inference_ms_per_row']:.4f}"])
story += [table(mrows,[42*mm,24*mm,24*mm,22*mm,22*mm,22*mm]),img(OUT/'model_comparison_v82_7.png',170*mm,70*mm),P('Kết quả mới thấp hơn BC30 (RF MAE 13,9516; RMSE 22,5673; R² 0,8139) do BC30 xóa 31.994 dòng trùng và chia ngẫu nhiên. Đánh giá theo thời gian v82.7 đo drift khó hơn; HistGradientBoosting tốt nhất nhưng vẫn chỉ dùng nghiên cứu EUR.','BodyVN')]
story += [P('Model inventory (không xóa/ghi đè)','H2VN'),table([['Artefact','Dung lượng','SHA-256 (rút gọn)'],['bookingone_price_model.joblib cũ','115.131.651','C62BD701046A...7118F7DE'],['baseline_model.joblib cũ','5.514','AD1FC4FD594B...A8EA3B5'],['adr_random_forest_v82_7.joblib','89.171.795','D3C0652FC897...8DC5527'],['adr_hist_gradient_boosting_v82_7.joblib','667.738','23919C303432...B25B231'],['adr_baseline_mean_v82_7.joblib','5.514','F4FECE75361E...D1B4479']],[65*mm,30*mm,70*mm]),PageBreak()]

story += [P('4. Recommendation Engine trên catalogue hiện tại','H1VN'),table([['Thành phần','Kết quả kiểm định'],['Catalogue','144 reference công khai; 50 active Demo ẩn; 6 inactive; 5 pending'],['Hạng phòng','495 tổng, trong đó 359 thuộc khách sạn reference'],['Content-Based','Cosine similarity hoạt động; tiện nghi bắt buộc lọc cứng, mong muốn tăng điểm'],['Hybrid','Trọng số gốc 40/25/20/15; thành phần không có dữ liệu được đặt N/A và phân bổ lại phần còn lại về 100%'],['Khoảng cách','Haversine chỉ tính khi cả hai tọa độ hợp lệ; không tạo km giả'],['Giá/tồn kho reference','Price Score N/A, không kết luận còn phòng/đúng ngân sách; dùng luồng yêu cầu xác nhận'],['Cá nhân hóa','Mã có hỗ trợ lịch sử xem/yêu thích; không dùng lịch sử Demo làm bằng chứng thật'],['Đánh giá ranking','Không báo Precision@K/Recall@K/NDCG@K mới vì chưa có relevance label thật; kiểm thử constraint/coverage/latency bằng script']], [45*mm,125*mm])]
story += [P('Ví dụ Top-3 thực tế','H2VN'),P('Truy vấn: “Gia đình 4 người đi Đà Nẵng 3 đêm, thích gần biển và có hồ bơi”. Hệ thống tách 4 người lớn, 3 đêm, Hồ bơi và Gần biển; Top-1 quan sát: Emeralda Resort Ninh Bình - Duplex Family Room, Hybrid 0,6819, Price=N/A, Distance=N/A. Đây là xếp hạng theo dữ liệu tiện nghi/sức chứa hiện có, không hứa còn phòng hay giá bán.','BodyVN')]

story += [P('5. Gợi ý dịch vụ và luồng yêu cầu','H1VN'),table([['Chỉ tiêu MySQL','Giá trị'],['DICHVU','23'],['KHACHSAN_DICHVU','370, toàn bộ thuộc Demo; reference = 0'],['LOAI_PHONG_DICHVU','0'],['YEU_CAU_DAT_PHONG hiện tại','0'],['Kết luận','Không có dịch vụ thật đã xác minh cho 144 reference; giao diện/API trả thông báo thiếu dữ liệu, không gán Spa/Buffet/đưa đón hay giá Demo.']], [65*mm,105*mm]),P('Không tạo migration dịch vụ cho YEU_CAU_DAT_PHONG trong đợt này vì không có liên kết dịch vụ reference để người dùng chọn hợp lệ. Tự thêm bảng khi dữ liệu nguồn chưa tồn tại sẽ tạo khả năng lưu yêu cầu giả, trái yêu cầu kiểm toán. Luồng DATPHONG_DICHVU cũ cho Demo vẫn được bảo toàn.','BodyVN')]

story += [P('6. Flask API, khởi động và kiểm thử','H1VN'),table([['Kiểm thử','Kết quả'],['/api/health','HTTP 200; healthy; database connected; 32 amenities; 495 room types'],['/api/recommendations','Contract giữ nguyên; Top-N, constraint, N/A score và error 503 đã được test'],['/api/price-model-status','Giữ trạng thái CHUA_DU_DU_LIEU cho VNĐ'],['Connection refused','Nguyên nhân quan sát: tiến trình Flask chưa chạy. start_bookingone.ps1 khởi động Apache/MySQL/Flask, health-check và log riêng'],['PHP lint','api-autocomplete.php, index.php, goi-y-khach-san.php: không lỗi cú pháp'],['AI regression scripts','API dịch vụ 6/6; API gợi ý 10/10; dữ liệu VNĐ 5/5; dịch vụ 7/7; Hybrid/Content/Haversine/RF đều PASS'],['Trình duyệt','1440×900, 768×1024, 390×844: 0 console error; không overflow ngang']], [45*mm,125*mm])]

story += [PageBreak(),P('7. Ảnh kiểm thử Chrome Before/After và responsive','H1VN'),P('Before: giao diện BC82.2 trước bổ sung autocomplete AI. After: trang chủ 82.7 hiển thị gợi ý thành phố/khách sạn theo MySQL, tìm không dấu “Da Nang”.','BodyVN'),img(ROOT/'data_import_batch82_2'/'r82_2_home_before_1440.png',175*mm,92*mm),P('Hình 2. Before - trang chủ trước chuỗi nâng cấp BC82.x.','SmallVN'),img(OUT/'screenshots'/'home_desktop_1440.png',175*mm,92*mm),P('Hình 3. After 82.7 - autocomplete thật, có Đà Nẵng (11 khách sạn) và khách sạn reference.','SmallVN'),PageBreak(),img(OUT/'screenshots'/'advisor_desktop_1440.png',175*mm,105*mm),P('Hình 4. Desktop 1440px - mô tả chuyến đi, tiêu chí đã nhận diện và Top-3 có giải thích/N/A dữ liệu thiếu.','SmallVN'),PageBreak(),img(OUT/'screenshots'/'advisor_tablet_768.png',125*mm,150*mm),P('Hình 5. Tablet 768px - không lỗi console, không tràn ngang.','SmallVN'),PageBreak(),img(OUT/'screenshots'/'advisor_mobile_390.png',75*mm,165*mm),P('Hình 6. Mobile 390px - không tràn ngang, nội dung tiếng Việt đọc được.','SmallVN')]

story += [PageBreak(),P('8. File đã tạo/chỉnh sửa và giới hạn còn lại','H1VN'),table([['File','Thay đổi'],['BookingOne_AI/src/pipeline_827_audit_train.py','Audit, cleaning, EDA, split thời gian, train 3 model, version/hash/metrics'],['BookingOne_AI/models/v82_7/*','Ba pipeline model mới; không ghi đè model cũ'],['BookingOne_AI/outputs/report_82_7/*','Dataset sạch, quality JSON, metrics CSV/JSON, biểu đồ và ảnh kiểm thử'],['booking_khach_san/api-autocomplete.php','Autocomplete PHP/MySQL, hỗ trợ có dấu/không dấu, chỉ reference công khai'],['booking_khach_san/index.php','Combobox accessible, debounce 250ms, keyboard/Escape/Enter, mobile'],['booking_khach_san/goi-y-khach-san.php','Ô mô tả chuyến đi, parser tiêu chí cấu trúc, advanced options, không cho nội dung tự thực thi SQL'],['start_bookingone.ps1','Khởi động XAMPP + Flask, health-check và log'],['BookingOne_AI/tests/capture_report_827.py','Ảnh Chrome Desktop/Tablet/Mobile + console/overflow evidence'],['generate_report_827_pdf.py','Sinh duy nhất PDF báo cáo 82.7']], [63*mm,107*mm])]
story += [P('Giới hạn còn tồn tại','H2VN')]
for x in ['Chưa có interaction/relevance label thật nên không công bố Precision@K, Recall@K, NDCG@K mới.','144 khách sạn reference chưa có giá/tồn kho realtime; chỉ hỗ trợ gửi yêu cầu và chờ xác nhận.','0 liên kết dịch vụ reference; không thể cho chọn dịch vụ thật mà không bịa dữ liệu.','Mô hình ADR học dữ liệu Bồ Đào Nha 2015-2017 (EUR), không dùng cho checkout VNĐ.','Autocomplete “điểm du lịch” hiện dựa trên tỉnh/thành, địa chỉ và tên khách sạn vì DB chưa có bảng POI chuẩn hóa.'] : story.append(bullet(x))
story += [P('Kết luận nghiệm thu','H2VN'),P('Hệ tư vấn cốt lõi hoạt động thật trên MySQL/Flask/PHP và đã được giữ nguyên/nâng cấp đúng chỗ. Pipeline ML v82.7 tái lập, minh bạch chính sách duplicate/leakage và đánh giá theo thời gian. Hệ thống không tạo dữ liệu giả, không dùng ADR EUR để bán phòng VNĐ, không đưa 50 Demo ẩn vào kết quả công khai và không báo PASS cho dịch vụ reference khi dữ liệu liên kết chưa tồn tại.','BodyVN')]

doc=SimpleDocTemplate(str(PDF),pagesize=A4,rightMargin=18*mm,leftMargin=18*mm,topMargin=16*mm,bottomMargin=16*mm,title='BookingOne Báo cáo 82.7',author='BookingOne')
doc.build(story,onFirstPage=footer,onLaterPages=footer)
print(PDF)
