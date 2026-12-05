<?php
require_once __DIR__ . '/config/config.php';

$lang = trim($_GET['lang'] ?? 'vi');
if (!in_array($lang, ['vi', 'en'])) $lang = 'vi';

$_SESSION['lang'] = $lang;

// Redirect về trang trước hoặc trang chủ
$referer = $_SERVER['HTTP_REFERER'] ?? '';
if ($referer && strpos($referer, BASE_URL) === 0 && strpos($referer, 'doi-ngon-ngu.php') === false) {
    header('Location: ' . $referer);
} else {
    header('Location: ' . BASE_URL . 'index.php');
}
exit;
