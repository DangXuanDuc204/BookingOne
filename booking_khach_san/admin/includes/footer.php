<?php
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '403 Forbidden - Direct access to internal include file is not allowed.';
    exit;
}

require_once __DIR__ . '/../../includes/footer.php';
