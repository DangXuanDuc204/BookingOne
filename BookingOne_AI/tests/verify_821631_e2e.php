<?php
date_default_timezone_set('Asia/Ho_Chi_Minh');
require dirname(__DIR__, 2) . '/booking_khach_san/config/database.php';
require dirname(__DIR__, 2) . '/booking_khach_san/includes/booking-request-functions.php';

$root = dirname(__DIR__) . '/outputs/report_8216_3';
$run = json_decode((string)file_get_contents($root . '/run_result.json'), true, 512, JSON_THROW_ON_ERROR);
$code = (string)($run['request_code'] ?? '');
if (!preg_match('/^YC[A-Z0-9]{8}$/', $code)) {
    throw new RuntimeException('Không có mã yêu cầu hợp lệ từ lần chạy Chrome hiện tại.');
}
$db = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$q = $db->prepare("SELECT y.Ma_Yeu_Cau,y.Ma_Tra_Cuu,y.Ma_Nguoi_Dung,y.Ma_Khach_San,y.Ma_Loai_Phong,y.Trang_Thai,yd.Ma_Yeu_Cau_Dich_Vu,yd.Ma_Dich_Vu,yd.Trang_Thai AS Trang_Thai_Dich_Vu,yd.Nguoi_Xu_Ly,yd.Ngay_Xu_Ly,yd.Ghi_Chu_Xu_Ly,kd.Gia_Dich_Vu,kd.Trang_Thai_Xac_Minh,kd.Nguon_Xac_Minh_URL FROM YEU_CAU_DAT_PHONG y JOIN YEU_CAU_DAT_PHONG_DICHVU yd ON yd.Ma_Yeu_Cau=y.Ma_Yeu_Cau JOIN KHACHSAN_DICHVU kd ON kd.Ma_Khach_San=y.Ma_Khach_San AND kd.Ma_Dich_Vu=yd.Ma_Dich_Vu WHERE y.Ma_Tra_Cuu=?");
$q->execute([$code]);
$row = $q->fetch();
if (!$row) throw new RuntimeException('Không tìm thấy hàng MySQL của lần chạy Chrome hiện tại.');

$room = brFetchRoom($db, 308);
$invalidData = ['checkin'=>'2026-12-03','checkout'=>'2026-12-04','adults'=>2,'children'=>0,'rooms'=>1,'name'=>'Test customer','email'=>'r782_cust@test.local','phone'=>'0900000000','note'=>'TEST invalid service'];
$invalid = brCreateRequest($db, 613, $room, $invalidData, [65]);
$invalidCount = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG WHERE Ma_Nguoi_Dung=613 AND Ngay_Nhan='2026-12-03' AND Ngay_Tra='2026-12-04'")->fetchColumn();

$sameData = ['checkin'=>'2026-12-01','checkout'=>'2026-12-02','adults'=>2,'children'=>0,'rooms'=>1,'name'=>'Test customer','email'=>'r782_cust@test.local','phone'=>'0900000000','note'=>''];
$duplicate = brCreateRequest($db, 613, $room, $sameData, [63]);
$otherUserCount = (int)$db->query('SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG WHERE Ma_Yeu_Cau=' . (int)$row['Ma_Yeu_Cau'] . ' AND Ma_Nguoi_Dung<>613')->fetchColumn();
$priceNull = (int)$db->query('SELECT COUNT(*) FROM KHACHSAN_DICHVU WHERE Ma_Dich_Vu BETWEEN 62 AND 68 AND Gia_Dich_Vu IS NULL')->fetchColumn();

$evidence = [
    'generated_at' => date(DATE_ATOM),
    'request' => $row,
    'assertions' => [
        'correct_customer_hotel_room_service' => ((int)$row['Ma_Nguoi_Dung']===613 && (int)$row['Ma_Khach_San']===239 && (int)$row['Ma_Loai_Phong']===308 && (int)$row['Ma_Dich_Vu']===63),
        'admin_processed_test_service' => ($row['Trang_Thai_Dich_Vu']==='tu_choi' && (int)$row['Nguoi_Xu_Ly']===614 && str_contains((string)$row['Ghi_Chu_Xu_Ly'],'TEST staging')),
        'unknown_price_is_null' => ($row['Gia_Dich_Vu']===null && $priceNull===7),
        'invalid_cross_hotel_service_rejected' => (!$invalid['ok'] && $invalidCount===0),
        'duplicate_request_rejected' => (!$duplicate['ok']),
        'other_account_query_cannot_match_owner' => ($otherUserCount===0),
    ],
    'negative_tests' => ['invalid_service_result'=>$invalid,'invalid_rows_created'=>$invalidCount,'duplicate_result'=>$duplicate,'other_user_rows'=>$otherUserCount],
    'reference_services_with_null_price' => $priceNull,
    'screenshots' => $run['screenshots'] ?? [],
];
file_put_contents($root . '/e2e_evidence.json', json_encode($evidence, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));
echo json_encode($evidence, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
