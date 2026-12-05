<?php
require __DIR__ . '/../../booking_khach_san/config/config.php';
$r = rankHotelsWithHybrid([['Ma_Khach_San'=>239,'Ma_Loai_Phong'=>308]], ['adults'=>2,'children'=>0,'rooms'=>1,'mode'=>'reference']);
echo json_encode(['active'=>$r['active'],'items'=>array_keys($r['items'] ?? []),'error'=>$r['error'] ?? null,'api_count'=>count($r['api']['recommendations'] ?? [])], JSON_UNESCAPED_UNICODE);
