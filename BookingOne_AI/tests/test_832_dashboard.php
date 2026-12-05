<?php
date_default_timezone_set('Asia/Ho_Chi_Minh');
require dirname(__DIR__,2).'/booking_khach_san/config/config.php';
require dirname(__DIR__,2).'/booking_khach_san/includes/dashboard-revenue-functions.php';
require dirname(__DIR__,2).'/booking_khach_san/includes/dashboard-export-functions.php';
$db=(new Database())->getConnection();
$countsBefore=[];foreach(['KHACHSAN','DATPHONG','THANHTOAN','HOANTIEN','PHONG_TON','KHACHSAN_DICHVU'] as $t)$countsBefore[$t]=(int)$db->query('SELECT COUNT(*) FROM '.$t)->fetchColumn();
$base=[];foreach(['actual','historical','test'] as $mode)$base[$mode]=getDashboardRevenueMetrics($db,['mode'=>$mode,'grain'=>'month','hotel_id'=>0,'from_date'=>'','to_date'=>'']);
$directBookings=(int)$db->query('SELECT COUNT(*) FROM DATPHONG')->fetchColumn();$directBookingValue=(float)$db->query('SELECT COALESCE(SUM(Tong_Tien),0) FROM DATPHONG')->fetchColumn();$directCollected=(float)$db->query("SELECT COALESCE(SUM(So_Tien),0) FROM THANHTOAN WHERE Trang_Thai='thanh_cong'")->fetchColumn();
$fixture=['actual'=>null,'test'=>null];$id=(int)$db->query('SELECT MIN(Ma_Dat_Phong) FROM DATPHONG')->fetchColumn();
$db->beginTransaction();
$db->exec("UPDATE DATPHONG SET Nguon_Du_Lieu_Giao_Dich='partner_verified',Moi_Truong_Du_Lieu='production',Trang_Thai_Xac_Minh_Du_Lieu='da_xac_minh' WHERE Ma_Dat_Phong={$id}");$db->exec("UPDATE THANHTOAN SET Nguon_Du_Lieu_Giao_Dich='partner_verified',Moi_Truong_Du_Lieu='production',Trang_Thai_Xac_Minh_Du_Lieu='da_xac_minh' WHERE Ma_Dat_Phong={$id}");$fixture['actual']=getDashboardRevenueMetrics($db,['mode'=>'actual','grain'=>'month']);
$db->exec("UPDATE DATPHONG SET Nguon_Du_Lieu_Giao_Dich='fixture',Moi_Truong_Du_Lieu='staging',Trang_Thai_Xac_Minh_Du_Lieu='chua_xac_minh' WHERE Ma_Dat_Phong={$id}");$db->exec("UPDATE THANHTOAN SET Nguon_Du_Lieu_Giao_Dich='fixture',Moi_Truong_Du_Lieu='staging',Trang_Thai_Xac_Minh_Du_Lieu='chua_xac_minh' WHERE Ma_Dat_Phong={$id}");$fixture['test']=getDashboardRevenueMetrics($db,['mode'=>'test','grain'=>'month']);$db->rollBack();
$xlsx=dashboardExportXlsx($base['historical'],['mode'=>'historical','grain'=>'month','hotel_id'=>0,'from_date'=>'','to_date'=>'']);$zip=new ZipArchive();$xlsxOk=$zip->open($xlsx)===true&&$zip->locateName('xl/worksheets/sheet1.xml')!==false&&$zip->locateName('xl/workbook.xml')!==false;if($zip->status===ZipArchive::ER_OK)$zip->close();$xlsxBytes=is_file($xlsx)?filesize($xlsx):0;@unlink($xlsx);
$countsAfter=[];foreach($countsBefore as $t=>$v)$countsAfter[$t]=(int)$db->query('SELECT COUNT(*) FROM '.$t)->fetchColumn();
$assert=[
 'no_data_loss'=>$countsBefore===$countsAfter,
 'demo_hotels_preserved'=>(int)$db->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai='active' AND COALESCE(An_Danh_Muc_Chinh,0)=1")->fetchColumn()===50,
 'demo_service_links_preserved'=>(int)$db->query("SELECT COUNT(*) FROM KHACHSAN_DICHVU kd JOIN KHACHSAN k ON k.Ma_Khach_San=kd.Ma_Khach_San WHERE COALESCE(k.An_Danh_Muc_Chinh,0)=1")->fetchColumn()===370,
 'unverified_history_is_not_actual'=>$base['actual']['kpis']['bookings']===0&&$base['historical']['kpis']['bookings']===$directBookings,
 'unverified_history_is_not_test'=>$base['test']['kpis']['bookings']===0,
 'historical_booking_value_reconciles'=>abs($base['historical']['kpis']['booking_value']-$directBookingValue)<0.01,
 'historical_collected_reconciles'=>abs($base['historical']['kpis']['collected']-$directCollected)<0.01,
 'actual_fixture_works'=>$fixture['actual']['kpis']['bookings']===1,
 'test_fixture_works'=>$fixture['test']['kpis']['bookings']===1,
 'xlsx_export_valid'=>$xlsxOk&&$xlsxBytes>1000,
];
$out=['generated_at'=>date(DATE_ATOM),'counts_before'=>$countsBefore,'counts_after'=>$countsAfter,'base_modes'=>array_map(static fn($m)=>['mode'=>$m['mode'],'kpis'=>$m['kpis'],'series_count'=>count($m['series']),'top_hotels_count'=>count($m['top_hotels'])],$base),'transaction_fixture'=>['booking_id'=>$id,'actual_kpis'=>$fixture['actual']['kpis'],'test_kpis'=>$fixture['test']['kpis'],'rolled_back'=>true],'direct_controls'=>['bookings'=>$directBookings,'booking_value'=>$directBookingValue,'collected'=>$directCollected],'xlsx'=>['valid'=>$xlsxOk,'bytes'=>$xlsxBytes],'assertions'=>$assert,'pass'=>!in_array(false,$assert,true)];
$dir=dirname(__DIR__).'/outputs/report_832';if(!is_dir($dir))mkdir($dir,0775,true);file_put_contents($dir.'/evidence.json',json_encode($out,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));echo json_encode($out,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
