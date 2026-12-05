<?php
date_default_timezone_set('Asia/Ho_Chi_Minh');
require dirname(__DIR__, 2) . '/booking_khach_san/config/database.php';
$db = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$tables = ['DATPHONG','THANHTOAN','HOANTIEN','PHONG_TON','HOA_HONG_DON','KHACHSAN','KHACHSAN_DICHVU'];
$out = ['generated_at'=>date(DATE_ATOM),'schema'=>[],'counts'=>[]];
foreach ($tables as $table) {
    $out['schema'][$table] = array_map(static fn($r)=>$r['Field'], $db->query('DESCRIBE ' . $table)->fetchAll());
    $out['counts'][$table] = (int)$db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
}
$out['hotel_groups'] = $db->query("SELECT Trang_Thai,COALESCE(An_Danh_Muc_Chinh,0) an_danh_muc,COUNT(*) cnt FROM KHACHSAN GROUP BY Trang_Thai,COALESCE(An_Danh_Muc_Chinh,0) ORDER BY Trang_Thai,an_danh_muc")->fetchAll();
$out['booking_status'] = $db->query("SELECT Trang_Thai_Dat_Phong,COUNT(*) cnt,COALESCE(SUM(Tong_Tien),0) tong_gia_tri,MIN(Ngay_Tao) min_date,MAX(Ngay_Tao) max_date FROM DATPHONG GROUP BY Trang_Thai_Dat_Phong ORDER BY Trang_Thai_Dat_Phong")->fetchAll();
$out['payment_status'] = $db->query("SELECT Trang_Thai,COUNT(*) cnt,COALESCE(SUM(So_Tien),0) tong_tien,MIN(Ngay_Thanh_Toan) min_date,MAX(Ngay_Thanh_Toan) max_date FROM THANHTOAN GROUP BY Trang_Thai ORDER BY Trang_Thai")->fetchAll();
$out['refund_status'] = $db->query("SELECT Trang_Thai,COUNT(*) cnt,COALESCE(SUM(So_Tien_Hoan_Thuc_Te),0) tong_tien FROM HOANTIEN GROUP BY Trang_Thai ORDER BY Trang_Thai")->fetchAll();
$out['demo_service_links'] = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN_DICHVU kd JOIN KHACHSAN k ON k.Ma_Khach_San=kd.Ma_Khach_San WHERE COALESCE(k.An_Danh_Muc_Chinh,0)=1")->fetchColumn();
$out['verified_reference_service_links'] = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN_DICHVU kd JOIN KHACHSAN k ON k.Ma_Khach_San=kd.Ma_Khach_San WHERE k.Trang_Thai='reference' AND kd.Trang_Thai_Xac_Minh='da_xac_minh'")->fetchColumn();
$out['booking_hotel_groups'] = $db->query("SELECT k.Trang_Thai,COALESCE(k.An_Danh_Muc_Chinh,0) an_danh_muc,COUNT(*) cnt,COALESCE(SUM(dp.Tong_Tien),0) tong_gia_tri FROM DATPHONG dp JOIN KHACHSAN k ON k.Ma_Khach_San=dp.Ma_Khach_San GROUP BY k.Trang_Thai,COALESCE(k.An_Danh_Muc_Chinh,0)")->fetchAll();
echo json_encode($out, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
