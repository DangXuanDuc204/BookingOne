<?php
require_once __DIR__ . '/config/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, max-age=30');

$db = (new Database())->getConnection();
$q = trim((string)($_GET['q'] ?? ''));
$items = [];

// utf8mb4_unicode_ci is accent-insensitive, so "Da Nang" also matches "Đà Nẵng".
if ($q === '') {
    $sql = "SELECT tt.Ma_Tinh_Thanh id, tt.Ten_Tinh_Thanh label, 'destination' type,
                   COUNT(k.Ma_Khach_San) hotel_count
            FROM TINH_THANH tt JOIN KHACHSAN k ON k.Ma_Tinh_Thanh=tt.Ma_Tinh_Thanh
            WHERE k.Trang_Thai='reference' AND COALESCE(k.An_Danh_Muc_Chinh,0)=0
            GROUP BY tt.Ma_Tinh_Thanh,tt.Ten_Tinh_Thanh
            ORDER BY hotel_count DESC, label ASC LIMIT 8";
    $items = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
} else {
    $fold = static function (string $text): string {
        $text = mb_strtolower($text, 'UTF-8');
        return strtr($text, [
            'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
            'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
            'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i','ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
            'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u','ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','đ'=>'d'
        ]);
    };
    $needle = $fold(mb_substr($q, 0, 80, 'UTF-8'));
    $rows = $db->query("SELECT tt.Ma_Tinh_Thanh id, tt.Ten_Tinh_Thanh label, 'destination' type,
                              COUNT(k.Ma_Khach_San) hotel_count, '' extra
                       FROM TINH_THANH tt JOIN KHACHSAN k ON k.Ma_Tinh_Thanh=tt.Ma_Tinh_Thanh
                       WHERE k.Trang_Thai='reference' AND COALESCE(k.An_Danh_Muc_Chinh,0)=0
                       GROUP BY tt.Ma_Tinh_Thanh,tt.Ten_Tinh_Thanh
                       UNION ALL
                       SELECT k.Ma_Khach_San id,k.Ten_Khach_San label,'hotel' type,1 hotel_count,COALESCE(k.Dia_Chi,'') extra
                       FROM KHACHSAN k WHERE k.Trang_Thai='reference' AND COALESCE(k.An_Danh_Muc_Chinh,0)=0")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        if (str_contains($fold($row['label'] . ' ' . $row['extra']), $needle)) {
            unset($row['extra']); $items[] = $row;
            if (count($items) >= 10) break;
        }
    }
}
echo json_encode(['items'=>$items, 'query'=>$q], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
