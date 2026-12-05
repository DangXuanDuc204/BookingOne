<?php
date_default_timezone_set('Asia/Ho_Chi_Minh');
require dirname(__DIR__, 2) . '/booking_khach_san/config/database.php';
$path = dirname(__DIR__) . '/outputs/report_8216_3/e2e_evidence.json';
$evidence = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$id = (int)$evidence['request']['Ma_Yeu_Cau'];
$code = (string)$evidence['request']['Ma_Tra_Cuu'];
$db = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$check = $db->prepare('SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG WHERE Ma_Yeu_Cau=? AND Ma_Tra_Cuu=? AND Ma_Nguoi_Dung=613');
$check->execute([$id, $code]);
$before = (int)$check->fetchColumn();
if ($before === 1) {
    $db->beginTransaction();
    foreach (['YEU_CAU_DAT_PHONG_DICHVU', 'LICH_SU_YEU_CAU_DAT_PHONG'] as $table) {
        $db->exec('DELETE FROM ' . $table . ' WHERE Ma_Yeu_Cau=' . $id);
    }
    $del = $db->prepare('DELETE FROM YEU_CAU_DAT_PHONG WHERE Ma_Yeu_Cau=? AND Ma_Tra_Cuu=? AND Ma_Nguoi_Dung=613');
    $del->execute([$id, $code]);
    $db->commit();
}
$check->execute([$id, $code]);
$after = (int)$check->fetchColumn();
$evidence['cleanup'] = ['performed_at'=>date(DATE_ATOM), 'request_id'=>$id, 'request_code'=>$code, 'rows_before'=>$before, 'rows_after'=>$after, 'pass'=>($before===1 && $after===0)];
file_put_contents($path, json_encode($evidence, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));
echo json_encode($evidence['cleanup'], JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
