<?php
require dirname(__DIR__, 2) . '/booking_khach_san/config/database.php';
$db = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec(file_get_contents(dirname(__DIR__, 2) . '/booking_khach_san/database/fix_821631_service_utf8.sql'));
$q = $db->prepare("SELECT Ma_Yeu_Cau FROM YEU_CAU_DAT_PHONG WHERE Ma_Tra_Cuu = ? AND Ma_Nguoi_Dung = 613");
$q->execute(['YC9R2EYNFY']);
$id = (int)$q->fetchColumn();
if ($id > 0) {
    $db->beginTransaction();
    foreach (['YEU_CAU_DAT_PHONG_DICHVU', 'LICH_SU_YEU_CAU_DAT_PHONG'] as $table) {
        $db->exec('DELETE FROM ' . $table . ' WHERE Ma_Yeu_Cau=' . $id);
    }
    $db->exec('DELETE FROM YEU_CAU_DAT_PHONG WHERE Ma_Yeu_Cau=' . $id . ' AND Ma_Nguoi_Dung=613');
    $db->commit();
}
echo json_encode(['cleaned_request_id' => $id], JSON_UNESCAPED_UNICODE);
