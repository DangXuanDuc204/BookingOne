<?php
require dirname(__DIR__, 2) . '/booking_khach_san/config/database.php';
$db = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$sql = file_get_contents(dirname(__DIR__, 2) . '/booking_khach_san/database/migration_report832_data_classification.sql');
$db->exec($sql);
echo json_encode(['ok'=>true,'datphong'=>(int)$db->query('SELECT COUNT(*) FROM DATPHONG')->fetchColumn(),'thanhtoan'=>(int)$db->query('SELECT COUNT(*) FROM THANHTOAN')->fetchColumn(),'phong_ton'=>(int)$db->query('SELECT COUNT(*) FROM PHONG_TON')->fetchColumn()], JSON_UNESCAPED_UNICODE);
