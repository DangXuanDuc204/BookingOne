<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';

if (isset($_GET['lang'])) {
    $lang = strtolower(trim((string)$_GET['lang']));
    if (in_array($lang, ['vi', 'en'], true)) {
        $_SESSION['lang'] = $lang;
    }
}

if (isset($_GET['currency'])) {
    $cur = strtoupper(trim((string)$_GET['currency']));
    $allowedCurrencies = function_exists('boCurrencyCatalog') ? array_keys(boCurrencyCatalog()) : ['VND', 'USD', 'EUR'];
    if (in_array($cur, $allowedCurrencies, true)) {
        $_SESSION['currency'] = $cur;
    }
}

// Redirect về trang trước hoặc trang chủ
$referer = $_SERVER['HTTP_REFERER'] ?? '';
if ($referer && strpos($referer, BASE_URL) === 0 && strpos($referer, 'doi-ngon-ngu.php') === false) {
    header('Location: ' . $referer);
} else {
    header('Location: ' . BASE_URL . 'index.php');
}
exit;
