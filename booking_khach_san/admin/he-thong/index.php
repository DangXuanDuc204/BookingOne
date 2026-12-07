<?php
/**
 * [BC172 / BC174] admin/he-thong/index.php
 * Trung tâm Giám sát Hệ thống, AI/ML, Scheduler, Hàng đợi Email & Bảo mật.
 * Dành riêng cho Quản trị viên Tổng (requireAdminStrict).
 * POST bị chặn 403 trừ 2 thao tác whitelisted có CSRF: retry_email_queue_item & process_email_queue_now.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
if (is_file(__DIR__ . '/../../includes/dashboard-functions.php')) {
    require_once __DIR__ . '/../../includes/dashboard-functions.php';
}
if (is_file(__DIR__ . '/../../includes/booking-management-functions.php')) {
    require_once __DIR__ . '/../../includes/booking-management-functions.php';
}
if (is_file(__DIR__ . '/../../includes/vnpay-functions.php')) {
    require_once __DIR__ . '/../../includes/vnpay-functions.php';
}
if (is_file(__DIR__ . '/../../includes/email-queue-functions.php')) {
    require_once __DIR__ . '/../../includes/email-queue-functions.php';
}
if (is_file(__DIR__ . '/../../includes/mail-functions.php')) {
    require_once __DIR__ . '/../../includes/mail-functions.php';
}
if (is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
}
if (is_file(__DIR__ . '/../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../includes/ha-ui-helpers.php';
}

requireAdminStrict();

$db          = (new Database())->getConnection();
$projectRoot = dirname(__DIR__, 3);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        renderBookingOne403Page(
            'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Vui lòng tải lại trang và thử lại.',
            BASE_URL . 'admin/he-thong/',
            'Quay về Giám sát Hệ thống'
        );
    }

    $postAction   = trim((string)($_POST['action'] ?? ''));
    $returnStatus = trim((string)($_POST['return_email_status'] ?? ''));
    if (!in_array($returnStatus, ['', 'queued', 'processing', 'retrying', 'sent', 'failed_permanent', 'failed', 'skipped'], true)) {
        $returnStatus = '';
    }
    $redirectUrl = BASE_URL . 'admin/he-thong/'
        . ($returnStatus !== '' ? ('?email_status=' . urlencode($returnStatus)) : '')
        . '#sec-email-log';

    if ($postAction === 'retry_email_queue_item') {
        $emailLogId = (int)($_POST['email_log_id'] ?? 0);
        if (function_exists('boRetryFailedEmail')) {
            $retryRes = boRetryFailedEmail($db, $emailLogId, currentUserId(), currentUserRole());
            $_SESSION['he_thong_flash'] = [
                'type' => !empty($retryRes['ok']) ? 'success' : 'error',
                'text' => (string)($retryRes['message'] ?? ($retryRes['error'] ?? 'Không thể đưa email trở lại hàng đợi.')),
            ];
        } else {
            $_SESSION['he_thong_flash'] = [
                'type' => 'error',
                'text' => 'Mô-đun hàng đợi email chưa sẵn sàng.',
            ];
        }
        header('Location: ' . $redirectUrl);
        exit;
    }

    if ($postAction === 'process_email_queue_now') {
        if (function_exists('boProcessEmailQueueBatch')) {
            $procRes = boProcessEmailQueueBatch($db, [
                'batch_size'   => 10,
                'acquire_lock' => true,
                'transport'    => 'smtp',
                'dry_run'      => false,
            ]);
            if (function_exists('boLogSecurityAudit')) {
                boLogSecurityAudit(
                    $db,
                    'email_queue_manual_process',
                    'info',
                    currentUserId(),
                    currentUserRole(),
                    sprintf(
                        'Admin kích hoạt xử lý hàng đợi email (status=%s, claimed=%d, sent=%d, retrying=%d, failed_perm=%d, recovered=%d).',
                        (string)($procRes['status'] ?? 'unknown'),
                        (int)($procRes['claimed_count'] ?? 0),
                        (int)($procRes['sent_count'] ?? 0),
                        (int)($procRes['retrying_count'] ?? 0),
                        (int)($procRes['failed_perm_count'] ?? 0),
                        (int)($procRes['recovered_stale'] ?? 0)
                    )
                );
            }
            if (!empty($procRes['locked'])) {
                $_SESSION['he_thong_flash'] = [
                    'type' => 'warn',
                    'text' => 'Một tiến trình xử lý hàng đợi email khác đang chạy (GET_LOCK đang được giữ). Vui lòng thử lại sau ít giây.',
                ];
            } elseif (!empty($procRes['ok'])) {
                $_SESSION['he_thong_flash'] = [
                    'type' => 'success',
                    'text' => sprintf(
                        'Đã chạy xử lý hàng đợi email (tối đa 10): nhận %d · đã gửi %d · hẹn thử lại %d · lỗi vĩnh viễn %d · phục hồi lock treo %d.',
                        (int)($procRes['claimed_count'] ?? 0),
                        (int)($procRes['sent_count'] ?? 0),
                        (int)($procRes['retrying_count'] ?? 0),
                        (int)($procRes['failed_perm_count'] ?? 0),
                        (int)($procRes['recovered_stale'] ?? 0)
                    ),
                ];
            } else {
                $_SESSION['he_thong_flash'] = [
                    'type' => 'error',
                    'text' => 'Lỗi xử lý hàng đợi email: ' . (string)($procRes['error'] ?? 'Không rõ nguyên nhân.'),
                ];
            }
        } else {
            $_SESSION['he_thong_flash'] = [
                'type' => 'error',
                'text' => 'Mô-đun xử lý hàng đợi email chưa sẵn sàng.',
            ];
        }
        header('Location: ' . $redirectUrl);
        exit;
    }

    renderBookingOne403Page(
        'Thao tác POST không nằm trong danh sách cho phép trên trang Giám sát Hệ thống.',
        BASE_URL . 'admin/he-thong/',
        'Quay về Giám sát Hệ thống'
    );
}

$heThongFlash = null;
if (!empty($_SESSION['he_thong_flash']) && is_array($_SESSION['he_thong_flash'])) {
    $heThongFlash = $_SESSION['he_thong_flash'];
    unset($_SESSION['he_thong_flash']);
}
$csrfToken = generateCsrfToken();

$fmtMoney = static fn($v): string => function_exists('admFormatMoney') ? admFormatMoney($v) : formatPrice((float)$v);
$fmtNum   = static fn($v): string => function_exists('admFormatNumber') ? admFormatNumber($v) : number_format((float)$v, 0, ',', '.');
$fmtDT    = static fn(?string $v): string => function_exists('admFormatDateTime')
    ? admFormatDateTime($v)
    : (($v !== null && trim($v) !== '') ? date('d/m/Y H:i:s', strtotime($v)) : '—');
$fmtDate  = static fn(?string $v): string => function_exists('admFormatDate')
    ? admFormatDate($v)
    : (($v !== null && trim($v) !== '') ? date('d/m/Y', strtotime($v)) : '—');

/**
 * Masks email address for privacy-safe admin log previews (e.g. ab***@example.com).
 */
$maskEmailPreview = static function (?string $raw): string {
    $email = trim((string)$raw);
    if ($email === '') {
        return '—';
    }
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2) {
        return mb_substr($email, 0, 2, 'UTF-8') . '***';
    }
    [$local, $domain] = $parts;
    $len = mb_strlen($local, 'UTF-8');
    if ($len <= 2) {
        $maskedLocal = mb_substr($local, 0, 1, 'UTF-8') . '***';
    } else {
        $maskedLocal = mb_substr($local, 0, 2, 'UTF-8') . str_repeat('*', min(5, $len - 2)) . mb_substr($local, -1, 1, 'UTF-8');
    }
    return $maskedLocal . '@' . $domain;
};

/**
 * Helper: Safe HTTP GET JSON with strict timeout (never blocks page load).
 */
$fetchLocalJson = static function (string $url, int $timeoutSec = 3): array {
    $t0 = microtime(true);
    $raw = false;
    $httpCode = 0;
    $errMsg = '';

    $localHeaders = function_exists('boBuildAiInternalHeaders')
        ? boBuildAiInternalHeaders(['Accept: application/json'])
        : ['Accept: application/json'];

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(2, $timeoutSec),
            CURLOPT_TIMEOUT        => $timeoutSec,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER     => $localHeaders,
        ]);
        $raw      = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errMsg   = (string)curl_error($ch);
        curl_close($ch);
    } else {
        $hdrStr = function_exists('boBuildAiInternalHeaderString')
            ? boBuildAiInternalHeaderString(['Accept: application/json'])
            : "Accept: application/json\r\n";
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'timeout'       => $timeoutSec,
                'ignore_errors' => true,
                'header'        => $hdrStr,
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', (string)$http_response_header[0], $m)) {
            $httpCode = (int)$m[1];
        }
        if ($raw === false) {
            $errMsg = 'Không thể kết nối dịch vụ cục bộ.';
        }
    }

    $latencyMs = round((microtime(true) - $t0) * 1000, 1);
    if ($raw === false || $httpCode < 200 || $httpCode >= 300) {
        return [
            'ok'         => false,
            'http_code'  => $httpCode,
            'latency_ms' => $latencyMs,
            'error'      => $errMsg !== '' ? $errMsg : ('HTTP ' . $httpCode),
            'data'       => null,
        ];
    }
    $decoded = json_decode((string)$raw, true);
    if (!is_array($decoded)) {
        return [
            'ok'         => false,
            'http_code'  => $httpCode,
            'latency_ms' => $latencyMs,
            'error'      => 'Phản hồi không phải JSON hợp lệ.',
            'data'       => null,
        ];
    }
    return [
        'ok'         => true,
        'http_code'  => $httpCode,
        'latency_ms' => $latencyMs,
        'error'      => '',
        'data'       => $decoded,
    ];
};

// ═══ 1. FLASK AI & ML MODEL HEALTH ════════════════════════════════════════════
$flaskBaseUrl = defined('AI_API_BASE_URL') ? rtrim((string)AI_API_BASE_URL, '/') : 'http://127.0.0.1:5000';
$flaskHealth  = $fetchLocalJson($flaskBaseUrl . '/api/health', 2);
$flaskModel   = $fetchLocalJson($flaskBaseUrl . '/api/price-model-status', 3);

$localFallbackStatus = function_exists('getVndPriceModelStatus') ? getVndPriceModelStatus() : [];
$aiStatusPayload     = !empty($flaskModel['ok']) && is_array($flaskModel['data'])
    ? $flaskModel['data']
    : (is_array($localFallbackStatus) ? $localFallbackStatus : []);

$aiReadiness      = (string)($aiStatusPayload['readiness'] ?? 'CHUA_DU_DU_LIEU');
$aiModelReady     = !empty($aiStatusPayload['model_ready']);
$aiCheckoutSrc    = (string)($aiStatusPayload['checkout_price_source'] ?? 'mysql_gia_phong');
$aiResearchSnap   = is_array($aiStatusPayload['research_snapshot'] ?? null) ? $aiStatusPayload['research_snapshot'] : [];
$aiLiveRuntime    = is_array($aiStatusPayload['live_runtime_stats'] ?? null) ? $aiStatusPayload['live_runtime_stats'] : [];
$aiStatRef        = is_array($aiStatusPayload['statistical_reference_vnd'] ?? null) ? $aiStatusPayload['statistical_reference_vnd'] : [];
$aiVndDataset     = is_array($aiStatusPayload['vnd_dataset'] ?? null) ? $aiStatusPayload['vnd_dataset'] : [];
$expectedSha256   = (string)($aiResearchSnap['source_sha256'] ?? ($aiVndDataset['snapshot_sha256'] ?? 'c85b7fa68f445b56ebe9ff931b46c10eb4b2b4bda29c6b0b4c3f044638f29446'));
$qualityJsonPath  = $projectRoot . '/BookingOne_AI/data/bookingone_vnd_price_quality_report.json';
$actualSha256     = (is_file($qualityJsonPath) && is_readable($qualityJsonPath)) ? (string)@hash_file('sha256', $qualityJsonPath) : '';
$sha256Matches    = ($actualSha256 !== '' && $expectedSha256 !== '' && hash_equals(strtolower($expectedSha256), strtolower($actualSha256)));

// ═══ 2. SCHEDULER MONITOR (HOLD RELEASE + ROLLING CALENDAR) ═══════════════════
$holdSweepRuns = [];
try {
    $stHsr = $db->query('
        SELECT Ma_Lan_Chay, Nguon_Kich_Hoat, Thoi_Gian_Bat_Dau, Thoi_Gian_Ket_Thuc,
               Trang_Thai, So_Don_Quet, So_Don_Giai_Phong, So_Phong_Giai_Phong, Chi_Tiet_Loi
        FROM   lich_su_chay_tac_vu_giu_phong
        ORDER  BY Ma_Lan_Chay DESC
        LIMIT  10
    ');
    $holdSweepRuns = $stHsr->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $holdSweepRuns = [];
}

$holdStaleAlert    = false;
$holdMinutesAgo    = null;
$holdLastRunTime   = '';
if (!empty($holdSweepRuns)) {
    $latestRun = $holdSweepRuns[0];
    $holdLastRunTime = (string)($latestRun['Thoi_Gian_Ket_Thuc'] ?: ($latestRun['Thoi_Gian_Bat_Dau'] ?? ''));
    if ($holdLastRunTime !== '') {
        $tsLast = strtotime($holdLastRunTime);
        if ($tsLast !== false) {
            $holdMinutesAgo = max(0, (int)floor((time() - $tsLast) / 60));
            if ($holdMinutesAgo > 15) {
                $holdStaleAlert = true;
            }
        }
    }
} else {
    $holdStaleAlert = true;
}

// Rolling calendar JSONL log tail (latest 10 entries, newest first)
$rollingLogPath = $projectRoot . '/storage/logs/rolling_calendar_scheduler.log';
$rollingEntries = [];
$rollingLogExists = is_file($rollingLogPath) && is_readable($rollingLogPath);
if ($rollingLogExists) {
    $rawLines = @file($rollingLogPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (is_array($rawLines) && !empty($rawLines)) {
        $tailLines = array_slice($rawLines, -15);
        foreach (array_reverse($tailLines) as $ln) {
            $obj = json_decode(trim((string)$ln), true);
            if (is_array($obj)) {
                $rollingEntries[] = $obj;
                if (count($rollingEntries) >= 10) {
                    break;
                }
            }
        }
    }
}
$rollingStaleAlert   = false;
$rollingHoursAgo     = null;
$rollingLastTs       = '';
if (!empty($rollingEntries)) {
    $rollingLastTs = (string)($rollingEntries[0]['timestamp'] ?? '');
    if ($rollingLastTs !== '') {
        $tsRol = strtotime($rollingLastTs);
        if ($tsRol !== false) {
            $rollingHoursAgo = round(max(0, time() - $tsRol) / 3600, 1);
            if ($rollingHoursAgo > 26.0) {
                $rollingStaleAlert = true;
            }
        }
    }
} else {
    $rollingStaleAlert = true;
}

$horizonInfo = ['max_inv_date' => null, 'max_price_date' => null];
try {
    $horizonInfo['max_inv_date']   = $db->query('SELECT MAX(Ngay_Luu_Tru) FROM PHONG_TON')->fetchColumn() ?: null;
    $horizonInfo['max_price_date'] = $db->query("SELECT MAX(Ngay_Ap_Dung) FROM GIA_PHONG WHERE Trang_Thai = 'active'")->fetchColumn() ?: null;
} catch (Throwable $e) {
}

// [DEF-BC173-SADM-03] BookingOne_DailyBackup freshness & SHA-256 verification (backups/automated_daily/)
$dailyBackupDir            = $projectRoot . '/backups/automated_daily';
$dailyBackupRuns           = [];
$dailyBackupHoursAgo       = null;
$dailyBackupStaleAlert     = true;
$dailyBackupRetention      = null;
$dailyBackupLatestManifest = null;
$dailyBackupEncInfo        = [
    'manifest_present'           => false,
    'enabled'                    => false,
    'algorithm'                  => '',
    'mode'                       => '',
    'key_id'                     => '',
    'filename'                   => '',
    'sha256_file'                => '',
    'bytes'                      => 0,
    'size_mb'                    => 0.0,
    'ciphertext_sha256'          => '',
    'enc_file_exists'            => false,
    'enc_sha_file_exists'        => false,
    'enc_sha256_match'           => null,
    'gcm_tag_verified'           => false,
    'roundtrip_decrypt_verified' => false,
    'bit_for_bit_match'          => false,
];
if (is_dir($dailyBackupDir) && is_readable($dailyBackupDir)) {
    $manifestPath = $dailyBackupDir . '/latest_backup_manifest.json';
    if (is_file($manifestPath) && is_readable($manifestPath)) {
        $mRaw = @file_get_contents($manifestPath);
        if (is_string($mRaw) && $mRaw !== '') {
            $mDec = json_decode($mRaw, true);
            if (is_array($mDec)) {
                $dailyBackupLatestManifest = $mDec;
                $dailyBackupEncInfo['manifest_present'] = true;
                if (isset($mDec['retention_days'])) {
                    $dailyBackupRetention = (int)$mDec['retention_days'];
                }
                if (isset($mDec['encryption']) && is_array($mDec['encryption'])) {
                    $encM = $mDec['encryption'];
                    $encFname    = basename((string)($encM['filename'] ?? ''));
                    $encShaFname = basename((string)($encM['sha256_file'] ?? ($encFname !== '' ? ($encFname . '.sha256') : '')));
                    $encKeyId    = (string)preg_replace('/[^a-fA-F0-9_-]/', '', (string)($encM['key_id'] ?? ''));
                    $encBytes    = max(0, (int)($encM['bytes'] ?? 0));
                    $encManSha   = strtolower(trim((string)($encM['ciphertext_sha256'] ?? '')));
                    $encFull     = $encFname !== '' ? ($dailyBackupDir . '/' . $encFname) : '';
                    $encShaFull  = $encShaFname !== '' ? ($dailyBackupDir . '/' . $encShaFname) : '';
                    $encExists   = ($encFull !== '' && is_file($encFull) && is_readable($encFull));
                    $encShaEx    = ($encShaFull !== '' && is_file($encShaFull) && is_readable($encShaFull));
                    if ($encExists && $encBytes <= 0) {
                        $encBytes = max(0, (int)(@filesize($encFull) ?: 0));
                    }
                    $encSidecarSha = '';
                    if ($encShaEx) {
                        $encShaRaw = trim((string)@file_get_contents($encShaFull));
                        if (preg_match('/^([a-fA-F0-9]{64})\b/', $encShaRaw, $mEncSha)) {
                            $encSidecarSha = strtolower($mEncSha[1]);
                        }
                    }
                    $encShaMatch = null;
                    if ($encExists && ($encSidecarSha !== '' || preg_match('/^[a-f0-9]{64}$/', $encManSha))) {
                        $calcEncSha = strtolower((string)@hash_file('sha256', $encFull));
                        if ($calcEncSha !== '') {
                            $okSidecar = ($encSidecarSha === '') || hash_equals($encSidecarSha, $calcEncSha);
                            $okMan     = !preg_match('/^[a-f0-9]{64}$/', $encManSha) || hash_equals($encManSha, $calcEncSha);
                            $encShaMatch = ($okSidecar && $okMan);
                        }
                    }
                    $dailyBackupEncInfo = [
                        'manifest_present'           => true,
                        'enabled'                    => !empty($encM['enabled']),
                        'algorithm'                  => trim((string)($encM['algorithm'] ?? 'AES-256-GCM')),
                        'mode'                       => trim((string)($encM['mode'] ?? '')),
                        'key_id'                     => $encKeyId,
                        'filename'                   => $encFname,
                        'sha256_file'                => $encShaFname,
                        'bytes'                      => $encBytes,
                        'size_mb'                    => round($encBytes / (1024 * 1024), 2),
                        'ciphertext_sha256'          => $encSidecarSha !== '' ? $encSidecarSha : $encManSha,
                        'enc_file_exists'            => $encExists,
                        'enc_sha_file_exists'        => $encShaEx,
                        'enc_sha256_match'           => $encShaMatch,
                        'gcm_tag_verified'           => !empty($encM['gcm_tag_verified']),
                        'roundtrip_decrypt_verified' => !empty($encM['roundtrip_decrypt_verified']),
                        'bit_for_bit_match'          => !empty($encM['bit_for_bit_match']),
                    ];
                }
            }
        }
    }
    $dbItems = @scandir($dailyBackupDir);
    if (is_array($dbItems)) {
        foreach ($dbItems as $fname) {
            if ($fname === '.' || $fname === '..' || strtolower(pathinfo($fname, PATHINFO_EXTENSION)) !== 'sql') {
                continue;
            }
            $sqlFull = $dailyBackupDir . '/' . $fname;
            if (!is_file($sqlFull)) {
                continue;
            }
            $mtime   = (int)(@filemtime($sqlFull) ?: 0);
            $sizeB   = (int)(@filesize($sqlFull) ?: 0);
            $shaFile = $sqlFull . '.sha256';
            $hasSha  = is_file($shaFile) && is_readable($shaFile);
            $shaVal  = '';
            if ($hasSha) {
                $shaRaw = trim((string)@file_get_contents($shaFile));
                if (preg_match('/^([a-fA-F0-9]{64})\b/', $shaRaw, $mSha)) {
                    $shaVal = strtolower($mSha[1]);
                }
            }
            $encSidecar = $sqlFull . '.enc';
            $hasEncSide = is_file($encSidecar) && is_readable($encSidecar);
            $dailyBackupRuns[] = [
                'filename'      => $fname,
                'full_path'     => $sqlFull,
                'mtime'         => $mtime,
                'size_bytes'    => $sizeB,
                'size_mb'       => round($sizeB / (1024 * 1024), 2),
                'has_sha256'    => $hasSha,
                'sha256_file'   => $fname . '.sha256',
                'sha256_expect' => $shaVal,
                'sha256_match'  => null,
                'has_enc'       => $hasEncSide,
                'enc_filename'  => $hasEncSide ? ($fname . '.enc') : '',
            ];
        }
        usort($dailyBackupRuns, static function (array $a, array $b): int {
            $cmp = $b['mtime'] <=> $a['mtime'];
            return $cmp !== 0 ? $cmp : strcmp($b['filename'], $a['filename']);
        });
        if (!empty($dailyBackupRuns)) {
            $newestBk = &$dailyBackupRuns[0];
            if ($newestBk['mtime'] > 0) {
                $dailyBackupHoursAgo   = round(max(0, time() - $newestBk['mtime']) / 3600, 1);
                $dailyBackupStaleAlert = ($dailyBackupHoursAgo > 26.0);
            }
            if ($newestBk['has_sha256'] && $newestBk['sha256_expect'] !== '' && is_readable($newestBk['full_path'])) {
                $calcSha = strtolower((string)@hash_file('sha256', $newestBk['full_path']));
                if ($calcSha !== '') {
                    $newestBk['sha256_match'] = hash_equals($newestBk['sha256_expect'], $calcSha);
                }
            }
            unset($newestBk);
        }
    }
}

// [BC174 / WR-BOOK-016] BookingOne_ProcessEmailQueue JSONL log tail (latest 10 runs, newest first)
$emailQueueLogPath   = $projectRoot . '/database/logs/process_email_queue.log';
$emailQueueLogExists = is_file($emailQueueLogPath) && is_readable($emailQueueLogPath);
$emailQueueRuns      = [];
if ($emailQueueLogExists) {
    $eqRawLines = @file($emailQueueLogPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (is_array($eqRawLines) && !empty($eqRawLines)) {
        $eqTailLines = array_slice($eqRawLines, -15);
        foreach (array_reverse($eqTailLines) as $eqLn) {
            $eqObj = json_decode(trim((string)$eqLn), true);
            if (is_array($eqObj)) {
                $emailQueueRuns[] = $eqObj;
                if (count($emailQueueRuns) >= 10) {
                    break;
                }
            }
        }
    }
}
$emailQueueStaleAlert = false;
$emailQueueMinutesAgo = null;
$emailQueueLastTs     = '';
if (!empty($emailQueueRuns)) {
    $emailQueueLastTs = (string)($emailQueueRuns[0]['timestamp'] ?? '');
    if ($emailQueueLastTs !== '') {
        $tsEq = strtotime($emailQueueLastTs);
        if ($tsEq !== false) {
            $emailQueueMinutesAgo = max(0, (int)floor((time() - $tsEq) / 60));
            if ($emailQueueMinutesAgo > 15) {
                $emailQueueStaleAlert = true;
            }
        }
    }
} else {
    $emailQueueStaleAlert = true;
}

// ═══ 3. EMAIL QUEUE & RETRY MONITOR (EMAIL_LOG, PAGINATED) ════════════════════
$emailStatusFilter = trim((string)($_GET['email_status'] ?? ''));
if (!in_array($emailStatusFilter, ['', 'queued', 'processing', 'retrying', 'sent', 'failed_permanent', 'failed', 'skipped'], true)) {
    $emailStatusFilter = '';
}
$emailPerPage    = 15;
$emailPage       = max(1, (int)($_GET['email_page'] ?? 1));
$emailTotalRows  = 0;
$emailTotalPages = 1;
$emailRows       = [];
$emailQueueStats = function_exists('boGetEmailQueueStats')
    ? boGetEmailQueueStats($db)
    : [
        'ok'               => true,
        'total'            => 0,
        'queued'           => 0,
        'processing'       => 0,
        'retrying'         => 0,
        'sent'             => 0,
        'failed'           => 0,
        'failed_permanent' => 0,
        'skipped'          => 0,
        'due_now'          => 0,
        'stale_locks'      => 0,
    ];
$emailSummary = [
    'total'            => (int)($emailQueueStats['total'] ?? 0),
    'queued'           => (int)($emailQueueStats['queued'] ?? 0),
    'processing'       => (int)($emailQueueStats['processing'] ?? 0),
    'retrying'         => (int)($emailQueueStats['retrying'] ?? 0),
    'sent'             => (int)($emailQueueStats['sent'] ?? 0),
    'failed_permanent' => (int)($emailQueueStats['failed_permanent'] ?? 0),
    'failed'           => (int)($emailQueueStats['failed'] ?? 0),
    'skipped'          => (int)($emailQueueStats['skipped'] ?? 0),
    'due_now'          => (int)($emailQueueStats['due_now'] ?? 0),
    'stale_locks'      => (int)($emailQueueStats['stale_locks'] ?? 0),
];

try {
    $emWhere  = ['1=1'];
    $emParams = [];
    if ($emailStatusFilter !== '') {
        $emWhere[]       = 'el.Trang_Thai = :est';
        $emParams[':est'] = $emailStatusFilter;
    }
    $emWhereSql = implode(' AND ', $emWhere);

    $stEmCnt = $db->prepare("SELECT COUNT(*) FROM EMAIL_LOG el WHERE {$emWhereSql}");
    $stEmCnt->execute($emParams);
    $emailTotalRows  = (int)$stEmCnt->fetchColumn();
    $emailTotalPages = max(1, (int)ceil($emailTotalRows / $emailPerPage));
    $emailPage       = min($emailPage, $emailTotalPages);
    $emailOffset     = ($emailPage - 1) * $emailPerPage;

    $stEmRows = $db->prepare("
        SELECT el.Ma_Email_Log, el.Ma_Dat_Phong, el.Loai_Email, el.Email_Nhan,
               el.Tieu_De, el.Trang_Thai, el.So_Lan_Thu, el.So_Lan_Thu_Toi_Da,
               el.Thoi_Diem_Thu_Lai_Tiep, el.Thong_Bao_Loi, el.Loi_Cuoi,
               el.Uu_Tien, el.Locked_By, el.Locked_At,
               el.Ngay_Gui, el.Ngay_Tao, el.Ngay_Cap_Nhat,
               (el.Payload_Json IS NOT NULL AND el.Payload_Json <> '') AS Has_Payload,
               dp.Ma_Don_Dat_Phong
        FROM   EMAIL_LOG el
        LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = el.Ma_Dat_Phong
        WHERE  {$emWhereSql}
        ORDER  BY el.Ma_Email_Log DESC
        LIMIT  {$emailPerPage} OFFSET {$emailOffset}
    ");
    $stEmRows->execute($emParams);
    $emailRows = $stEmRows->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $emailRows = [];
}

// ═══ 4. SECURITY AUDIT LOG VIEWER & BACKUP DIRECTORY HEALTH ═══════════════════
$secTableExists = false;
$secAuditRows   = [];
try {
    $chkSal = $db->query("SHOW TABLES LIKE 'SECURITY_AUDIT_LOG'")->fetchColumn();
    $secTableExists = !empty($chkSal);
    if ($secTableExists) {
        $stSal = $db->query('
            SELECT sal.Ma_Log, sal.Thoi_Gian, sal.Loai_Su_Kien, sal.Muc_Do,
                   sal.Ma_Nguoi_Dung, sal.Vai_Tro, sal.IP_Address, sal.Duong_Dan, sal.Chi_Tiet,
                   u.Ho_Ten AS Ten_Nguoi_Dung
            FROM   SECURITY_AUDIT_LOG sal
            LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = sal.Ma_Nguoi_Dung
            ORDER  BY sal.Ma_Log DESC
            LIMIT  25
        ');
        $secAuditRows = $stSal->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    $secAuditRows = [];
}

$secFileLogPath  = $projectRoot . '/storage_secure_config/security_audit.log';
$secFileTail     = [];
if (is_file($secFileLogPath) && is_readable($secFileLogPath)) {
    $sLines = @file($secFileLogPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (is_array($sLines) && !empty($sLines)) {
        $secFileTail = array_reverse(array_slice($sLines, -12));
    }
}

// Backup directory health (metadata ONLY — zero file contents/secrets)
$backupsDirPath   = $projectRoot . '/backups';
$backupEntries    = [];
$backupSqlCount   = 0;
$backupEncCount   = 0;
$backupTotalBytes = 0;
if (is_dir($backupsDirPath) && is_readable($backupsDirPath)) {
    $items = @scandir($backupsDirPath);
    if (is_array($items)) {
        foreach ($items as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $full = $backupsDirPath . '/' . $name;
            $isDir = is_dir($full);
            $mtime = @filemtime($full) ?: 0;
            $sizeBytes = 0;
            $fileCnt   = 0;
            $hasSql    = false;
            $hasEnc    = false;

            if ($isDir) {
                try {
                    $it = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS),
                        RecursiveIteratorIterator::SELF_FIRST
                    );
                    foreach ($it as $fi) {
                        if ($fi->isFile()) {
                            $fileCnt++;
                            $sz = (int)$fi->getSize();
                            $sizeBytes += $sz;
                            $fExt = strtolower($fi->getExtension());
                            if ($fExt === 'sql') {
                                $hasSql = true;
                                $backupSqlCount++;
                            } elseif ($fExt === 'enc') {
                                $hasEnc = true;
                                $backupEncCount++;
                            }
                            $fm = (int)$fi->getMTime();
                            if ($fm > $mtime) {
                                $mtime = $fm;
                            }
                        }
                    }
                } catch (Throwable $e) {
                }
            } elseif (is_file($full)) {
                $fileCnt   = 1;
                $sizeBytes = (int)@filesize($full);
                $fExt = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if ($fExt === 'sql') {
                    $hasSql = true;
                    $backupSqlCount++;
                } elseif ($fExt === 'enc') {
                    $hasEnc = true;
                    $backupEncCount++;
                }
            }
            $backupTotalBytes += $sizeBytes;
            $backupEntries[] = [
                'name'       => $name,
                'is_dir'     => $isDir,
                'file_count' => $fileCnt,
                'size_mb'    => round($sizeBytes / (1024 * 1024), 2),
                'has_sql'    => $hasSql,
                'has_enc'    => $hasEnc,
                'mtime'      => $mtime,
            ];
        }
        usort($backupEntries, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
    }
}

// ═══ 6. PDPL 91/2025/QH15 TECHNICAL CONTROLS & RETENTION TELEMETRY (BC178) ═══
$pdplMonitor = [
    'prv_tickets_open'       => 0,
    'prv_tickets_total'      => 0,
    'pseudonymized_accounts' => 0,
    'audit_exports'          => 0,
    'audit_erasure_reqs'     => 0,
    'audit_pseudonymized'    => 0,
    'audit_hard_deleted'     => 0,
];
try {
    $pdplMonitor['prv_tickets_total'] = (int)$db->query("SELECT COUNT(*) FROM LIEN_HE_HOTRO WHERE Ma_Ticket LIKE 'PRV-%'")->fetchColumn();
    $pdplMonitor['prv_tickets_open']  = (int)$db->query("SELECT COUNT(*) FROM LIEN_HE_HOTRO WHERE Ma_Ticket LIKE 'PRV-%' AND Trang_Thai <> 'dong'")->fetchColumn();
    $pdplMonitor['pseudonymized_accounts'] = (int)$db->query("SELECT COUNT(*) FROM NGUOIDUNG WHERE Email LIKE '%@pseudonymized.bookingone.local'")->fetchColumn();
    $stPdplEv = $db->query("
        SELECT Loai_Su_Kien, COUNT(*) AS cnt
        FROM SECURITY_AUDIT_LOG
        WHERE Loai_Su_Kien IN ('personal_data_export','personal_data_erasure_request','user_pii_pseudonymized','user_hard_deleted')
        GROUP BY Loai_Su_Kien
    ");
    foreach ($stPdplEv->fetchAll(PDO::FETCH_ASSOC) as $prRow) {
        $evk = (string)($prRow['Loai_Su_Kien'] ?? '');
        $cnt = (int)($prRow['cnt'] ?? 0);
        if ($evk === 'personal_data_export') $pdplMonitor['audit_exports'] = $cnt;
        elseif ($evk === 'personal_data_erasure_request') $pdplMonitor['audit_erasure_reqs'] = $cnt;
        elseif ($evk === 'user_pii_pseudonymized') $pdplMonitor['audit_pseudonymized'] = $cnt;
        elseif ($evk === 'user_hard_deleted') $pdplMonitor['audit_hard_deleted'] = $cnt;
    }
} catch (Throwable $e) {
}

$pageTitle = 'Giám sát Hệ thống, AI, Scheduler, Email & Bảo mật – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<div class="ha-page">
    <!-- ═══ HERO HEADER ═══ -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-server"></i> TRUNG TÂM GIÁM SÁT HỆ THỐNG · ADMIN TỔNG</span>
            <h1>Giám sát Hệ thống, AI/ML, Scheduler, Hàng đợi Email &amp; Bảo mật</h1>
            <p>
                Quan sát trực tiếp sức khỏe Flask AI (:5000), trạng thái sẵn sàng mô hình giá VNĐ, tác vụ định kỳ giữ chỗ, lịch tồn phòng 365 ngày &amp; hàng đợi Email tự động thử lại, nhật ký bảo mật và tình trạng thư mục sao lưu.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <a href="<?= BASE_URL ?>admin/he-thong/" class="ha-btn ha-btn--primary ha-btn--sm">
                <i class="fa-solid fa-rotate"></i> Làm mới trạng thái
            </a>
            <a href="<?= BASE_URL ?>admin/dashboard/" class="ha-btn ha-btn--outline ha-btn--sm">
                <i class="fa-solid fa-chart-line"></i> Thống kê doanh thu
            </a>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft ha-btn--sm">
                <i class="fa-solid fa-arrow-left"></i> Tổng quan
            </a>
        </div>
    </section>

    <!-- ═══ 4 OVERVIEW STATUS CARDS (CALM NEUTRAL WHITE, >=7:1 CONTRAST) ═══ -->
    <?php
    $emailHasAlert = ($emailSummary['failed_permanent'] > 0 || $emailSummary['failed'] > 0 || $emailSummary['retrying'] > 0 || $emailSummary['stale_locks'] > 0);
    $rfLocalDs = is_array($localFallbackStatus['vnd_dataset'] ?? null) ? $localFallbackStatus['vnd_dataset'] : [];
    ?>
    <section class="adm-stat-strip-4" aria-label="Tổng quan trạng thái kỹ thuật hệ thống">
        <div class="adm-stat-card<?= empty($flaskModel['ok']) ? ' ha-kpi-accent--alert' : '' ?>">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">Flask AI (:5000)</span>
                <span class="ha-badge <?= !empty($flaskModel['ok']) ? 'ha-badge--green' : 'ha-badge--red' ?>">
                    <i class="fa-solid <?= !empty($flaskModel['ok']) ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
                    <?= !empty($flaskModel['ok']) ? 'Trực tuyến' : 'Fallback' ?>
                </span>
            </div>
            <div class="adm-stat-val" style="font-size:20px"><?= !empty($flaskModel['ok']) ? 'Hoạt động ổn định' : 'Ngoại tuyến / Fallback' ?></div>
            <div class="adm-stat-sub">
                <?= !empty($flaskModel['ok'])
                    ? ('Độ trễ: ' . number_format((float)$flaskModel['latency_ms'], 0) . ' ms · ' . e($aiReadiness))
                    : ('Lỗi: ' . e((string)$flaskModel['error'])) ?>
            </div>
        </div>

        <div class="adm-stat-card<?= $holdStaleAlert ? ' ha-kpi-accent--warn' : '' ?>">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">Scheduler Giữ chỗ</span>
                <span class="ha-badge <?= $holdStaleAlert ? 'ha-badge--amber' : 'ha-badge--green' ?>">
                    <i class="fa-solid <?= $holdStaleAlert ? 'fa-triangle-exclamation' : 'fa-circle-check' ?>"></i>
                    <?= $holdStaleAlert ? 'Quá hạn >15p' : 'Đúng lịch' ?>
                </span>
            </div>
            <div class="adm-stat-val" style="font-size:20px"><?= $holdStaleAlert ? 'Cần kiểm tra' : 'Hoạt động tốt' ?></div>
            <div class="adm-stat-sub">
                <?= $holdMinutesAgo !== null ? ('Chạy gần nhất: ' . number_format($holdMinutesAgo) . ' phút trước') : 'Chưa có lượt chạy nào' ?>
            </div>
        </div>

        <div class="adm-stat-card<?= $emailHasAlert ? ' ha-kpi-accent--warn' : '' ?>">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">Hàng đợi &amp; Nhật ký Email</span>
                <span class="ha-badge <?= $emailHasAlert ? 'ha-badge--amber' : 'ha-badge--green' ?>">
                    <i class="fa-solid <?= $emailHasAlert ? 'fa-triangle-exclamation' : 'fa-circle-check' ?>"></i>
                    <?= $emailHasAlert ? 'Có mục chờ/lỗi' : 'Ổn định' ?>
                </span>
            </div>
            <div class="adm-stat-val" style="font-size:20px"><?= $fmtNum($emailSummary['sent']) ?> <span style="font-size:14px;font-weight:600;color:#64748b">/ <?= $fmtNum($emailSummary['total']) ?></span></div>
            <div class="adm-stat-sub">
                Chờ: <?= $fmtNum($emailSummary['queued']) ?> · Thử lại: <?= $fmtNum($emailSummary['retrying']) ?> · Lỗi vĩnh viễn: <?= $fmtNum($emailSummary['failed_permanent'] + $emailSummary['failed']) ?>
            </div>
        </div>

        <div class="adm-stat-card">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">Bảo mật &amp; Sao lưu</span>
                <span class="ha-badge <?= $backupSqlCount > 0 ? 'ha-badge--green' : 'ha-badge--amber' ?>">
                    <i class="fa-solid fa-shield-halved"></i>
                    <?= $backupSqlCount > 0 ? 'Có bản sao lưu' : 'Kiểm tra' ?>
                </span>
            </div>
            <div class="adm-stat-val" style="font-size:20px"><?= $fmtNum(count($backupEntries)) ?> mục</div>
            <div class="adm-stat-sub">
                SQL dump: <?= $fmtNum($backupSqlCount) ?> · Sự kiện bảo mật: <?= $secTableExists ? $fmtNum(count($secAuditRows)) : 'Chờ bảng' ?>
            </div>
        </div>
    </section>

    <!-- ═══ SECTION 1: FLASK AI & ML PRICE MODEL HEALTH ═══ -->
    <section class="ha-card" id="sec-ai-health">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-robot"></i> FLASK AI &amp; QUẢN TRỊ MÔ HÌNH ML VNĐ</span>
                <h2 class="ha-card-title">Trạng thái Dịch vụ AI (:5000) &amp; Khóa Toàn vẹn Dữ liệu Giá VNĐ</h2>
                <p class="ha-card-sub">
                    Nguồn trực tiếp: <code><?= e($flaskBaseUrl) ?>/api/price-model-status</code> (timeout 3 giây) ·
                    Nguồn giá Checkout bắt buộc: <strong><?= e($aiCheckoutSrc) ?></strong> ·
                    Trạng thái ML: <strong><?= $aiModelReady ? 'READY' : 'model_ready=false' ?></strong>.
                </p>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <span class="ha-badge <?= !empty($flaskModel['ok']) ? 'ha-badge--green' : 'ha-badge--red' ?>">
                    <i class="fa-solid fa-circle"></i> <?= !empty($flaskModel['ok']) ? ('Flask HTTP ' . (int)$flaskModel['http_code'] . ' · ' . $flaskModel['latency_ms'] . 'ms') : 'Flask Fallback' ?>
                </span>
                <span class="ha-badge <?= $aiModelReady ? 'ha-badge--green' : 'ha-badge--amber' ?>">
                    readiness: <?= e($aiReadiness) ?>
                </span>
                <span class="ha-badge <?= $sha256Matches ? 'ha-badge--cyan' : 'ha-badge--red' ?>">
                    <i class="fa-solid fa-fingerprint"></i> SHA-256 <?= $sha256Matches ? 'Khớp nguyên vẹn' : 'Cần kiểm tra' ?>
                </span>
            </div>
        </div>

        <?php if (empty($flaskModel['ok'])): ?>
        <div class="ha-alert ha-alert--warn" style="margin-bottom:12px">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <span>Không thể kết nối trực tiếp tới Flask AI (<code><?= e($flaskBaseUrl) ?></code> — <?= e((string)$flaskModel['error']) ?>). Đang hiển thị trạng thái dự phòng cục bộ; quy trình đặt phòng MySQL không bị gián đoạn.</span>
        </div>
        <?php endif; ?>

        <div class="ha-grid-3" style="gap:12px;margin-bottom:12px">
            <!-- Research Snapshot (BC164 Frozen) -->
            <div class="ha-field-box" style="background:#f8fafc">
                <div class="ha-field-lbl"><i class="fa-solid fa-snowflake" style="color:#6366f1"></i> Ảnh chụp Nghiên cứu Đóng băng (research_snapshot)</div>
                <div class="ha-field-val" style="font-size:16px;color:#0f172a">
                    <?= $fmtNum($aiResearchSnap['booking_price_rows_non_cancelled'] ?? ($aiVndDataset['research_snapshot_booking_price_rows_non_cancelled'] ?? 103)) ?> dòng đơn hợp lệ
                </div>
                <div style="font-size:12px;color:#475569;line-height:1.55;margin-top:4px">
                    Phiên bản: <strong><?= e((string)($aiResearchSnap['audit_version'] ?? 'BC164')) ?></strong><br>
                    Giá công khai thực (không lặp phẳng): <strong><?= $fmtNum($aiResearchSnap['real_distinct_price_points'] ?? 6) ?></strong> mức giá<br>
                    Đơn thương mại xác minh: <strong><?= $fmtNum($aiResearchSnap['verified_commercial_paid_rows'] ?? 0) ?></strong> · Sandbox: <strong><?= $fmtNum($aiResearchSnap['sandbox_paid_rows'] ?? 2) ?></strong> · Mẫu ẩn: <strong><?= $fmtNum($aiResearchSnap['historical_demo_any_paid_rows'] ?? 77) ?></strong>
                </div>
            </div>

            <!-- Live Runtime Stats (MySQL bookingone_ai_ro) -->
            <div class="ha-field-box" style="background:#f0fdf4;border-color:#bbf7d0">
                <div class="ha-field-lbl"><i class="fa-solid fa-database" style="color:#15803d"></i> Trạng thái MySQL Trực tiếp (live_runtime_stats)</div>
                <div class="ha-field-val" style="font-size:16px;color:#166534">
                    <?= $fmtNum($aiLiveRuntime['booking_price_rows_non_cancelled'] ?? 0) ?> dòng đơn hợp lệ
                </div>
                <div style="font-size:12px;color:#334155;line-height:1.55;margin-top:4px">
                    Tổng đơn DATPHONG: <strong><?= $fmtNum($aiLiveRuntime['datphong_total'] ?? 0) ?></strong> · Vận hành hợp lệ: <strong><?= $fmtNum($aiLiveRuntime['operational_valid_bookings'] ?? 0) ?></strong><br>
                    Lịch giá công khai 365 ngày: <strong><?= $fmtNum($aiLiveRuntime['gia_phong_public_future_365d_rows'] ?? 0) ?></strong> dòng (<strong><?= $fmtNum($aiLiveRuntime['gia_phong_public_distinct_prices'] ?? 0) ?></strong> mức giá)<br>
                    Thương mại xác minh: <strong><?= $fmtNum($aiLiveRuntime['verified_commercial_paid_rows'] ?? 0) ?></strong> · Tài khoản RO: <code><?= e((string)($aiLiveRuntime['db_user'] ?? 'bookingone_ai_ro')) ?></code>
                </div>
            </div>

            <!-- Statistical Reference VND (STRICTLY NON-ML) -->
            <div class="ha-field-box" style="background:#eff6ff;border-color:#bfdbfe;min-width:0;overflow:hidden">
                <div class="ha-field-lbl" style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:6px">
                    <span style="min-width:0;overflow-wrap:anywhere"><i class="fa-solid fa-chart-simple" style="color:#0284c7"></i> statistical_reference_vnd</span>
                    <span class="ha-badge ha-badge--blue" style="font-size:10px;padding:1.5px 6px;max-width:100%">is_ml_prediction=<?= !empty($aiStatRef['is_ml_prediction']) ? 'true' : 'false' ?></span>
                </div>
                <?php if (!empty($aiStatRef['available'])): ?>
                <div class="ha-field-val" style="font-size:15.5px;color:#0369a1;margin-top:2px">
                    Trung vị: <?= $fmtMoney($aiStatRef['median_vnd'] ?? 0) ?>
                </div>
                <div style="font-size:12px;color:#334155;line-height:1.55;margin-top:4px">
                    Thấp nhất: <strong><?= $fmtMoney($aiStatRef['min_vnd'] ?? 0) ?></strong> · Cao nhất: <strong><?= $fmtMoney($aiStatRef['max_vnd'] ?? 0) ?></strong><br>
                    Trên <strong><?= $fmtNum($aiStatRef['distinct_room_types'] ?? 0) ?></strong> hạng phòng công khai.<br>
                    <span style="font-size:11.2px;color:#475569">Thống kê mô tả từ lịch giá GIA_PHONG, <strong>KHÔNG phải dự đoán ML</strong>.</span>
                </div>
                <?php else: ?>
                <div style="font-size:12.4px;color:#64748b;margin-top:4px">Chưa tải được tham chiếu thống kê (Flask chưa phản hồi).</div>
                <?php endif; ?>
            </div>
        </div>

        <div style="padding:10px 12px;border-radius:10px;background:#f8fafc;border:1px solid #e2e8f0;font-size:12px;color:#334155;margin-bottom:10px;line-height:1.55">
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:6px;margin-bottom:4px">
                <strong style="color:#0f172a"><i class="fa-solid fa-diagram-project" style="color:#0064D2;margin-right:4px"></i> Mô hình Dự đoán Giá Phòng VNĐ (Random Forest)</strong>
                <span class="ha-badge <?= $aiModelReady ? 'ha-badge--green' : 'ha-badge--amber' ?>">readiness: <?= e($aiReadiness) ?> · model_ready=<?= $aiModelReady ? 'true' : 'false' ?></span>
            </div>
            <div>
                <?= e((string)($localFallbackStatus['message'] ?? 'Giá đặt phòng luôn áp dụng trực tiếp từ bảng giá chính thức GIA_PHONG (không dùng dự đoán ML).')) ?>
                · Dữ liệu thực VNĐ: <strong><?= $fmtNum($rfLocalDs['catalog_price_rows'] ?? 0) ?></strong> dòng giá phòng,
                <strong><?= $fmtNum($rfLocalDs['distinct_hotels'] ?? 0) ?></strong> khách sạn,
                <strong><?= $fmtNum($rfLocalDs['verified_commercial_paid_rows'] ?? 0) ?></strong> đơn thương mại xác minh đã thanh toán<?php if (!empty($rfLocalDs['sandbox_paid_rows'])): ?> (Sandbox VNPAY: <strong><?= $fmtNum($rfLocalDs['sandbox_paid_rows']) ?></strong>)<?php endif; ?>.
            </div>
        </div>

        <div style="padding:9px 12px;border-radius:10px;background:#f8fafc;border:1px solid #e2e8f0;font-size:12px;color:#334155;display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;align-items:center">
            <div style="word-break:break-all">
                <strong>Khóa SHA-256 (BC164):</strong>
                <code><?= e($expectedSha256) ?></code>
                <?php if ($actualSha256 !== ''): ?>
                    · <span style="color:<?= $sha256Matches ? '#15803d' : '#dc2626' ?>;font-weight:700"><?= $sha256Matches ? 'Đã đối chiếu khớp trên đĩa' : ('Lệch đĩa: ' . e($actualSha256)) ?></span>
                <?php endif; ?>
            </div>
            <?php if (!empty($flaskHealth['ok']) && is_array($flaskHealth['data'])): ?>
            <span class="ha-badge ha-badge--slate">
                DB AI: <?= e((string)($flaskHealth['data']['database'] ?? 'ok')) ?> · TZ: <?= e((string)($flaskHealth['data']['server_timezone'] ?? 'Asia/Ho_Chi_Minh')) ?> · <?= $fmtNum($flaskHealth['data']['total_room_types'] ?? 0) ?> hạng phòng
            </span>
            <?php endif; ?>
        </div>
    </section>

    <!-- ═══ SECTION 2: SCHEDULER MONITOR ═══ -->
    <section class="ha-card" id="sec-scheduler">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-clock-rotate-left"></i> GIÁM SÁT TÁC VỤ ĐỊNH KỲ (SCHEDULER)</span>
                <h2 class="ha-card-title">Lịch chạy ReleaseExpiredHolds, ExtendRollingCalendar, DailyBackup &amp; ProcessEmailQueue</h2>
                <p class="ha-card-sub">
                    Ngưỡng cảnh báo trễ hạn giữ chỗ &amp; hàng đợi email: <strong>&gt; 15 phút</strong> ·
                    Chân trời tồn phòng hiện tại: <strong><?= e($fmtDate($horizonInfo['max_inv_date'])) ?></strong> ·
                    Chân trời giá phòng: <strong><?= e($fmtDate($horizonInfo['max_price_date'])) ?></strong>.
                </p>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap">
                <span class="ha-badge <?= $holdStaleAlert ? 'ha-badge--amber' : 'ha-badge--green' ?>">
                    <i class="fa-solid <?= $holdStaleAlert ? 'fa-triangle-exclamation' : 'fa-circle-check' ?>"></i>
                    ReleaseExpiredHolds: <?= $holdStaleAlert ? 'Quá hạn > 15 phút' : 'Bình thường' ?>
                </span>
                <span class="ha-badge <?= $rollingStaleAlert ? 'ha-badge--amber' : 'ha-badge--green' ?>">
                    <i class="fa-solid <?= $rollingStaleAlert ? 'fa-triangle-exclamation' : 'fa-calendar-check' ?>"></i>
                    RollingCalendar: <?= $rollingStaleAlert ? 'Cần kiểm tra (>26h)' : 'Đúng lịch' ?>
                </span>
                <span class="ha-badge <?= $dailyBackupStaleAlert ? 'ha-badge--amber' : 'ha-badge--green' ?>">
                    <i class="fa-solid <?= $dailyBackupStaleAlert ? 'fa-triangle-exclamation' : 'fa-hard-drive' ?>"></i>
                    DailyBackup: <?= $dailyBackupStaleAlert ? 'Cần kiểm tra (>26h)' : 'Đúng lịch' ?>
                </span>
                <span class="ha-badge <?= $emailQueueStaleAlert ? 'ha-badge--amber' : 'ha-badge--green' ?>">
                    <i class="fa-solid <?= $emailQueueStaleAlert ? 'fa-triangle-exclamation' : 'fa-envelope-circle-check' ?>"></i>
                    ProcessEmailQueue: <?= $emailQueueStaleAlert ? 'Quá hạn > 15 phút' : 'Hoạt động tốt' ?>
                </span>
            </div>
        </div>

        <?php if ($holdStaleAlert): ?>
        <div class="ha-alert ha-alert--warn" style="margin-bottom:12px">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <span>
                <strong>Cảnh báo trễ hạn <code>BookingOne_ReleaseExpiredHolds</code>:</strong>
                <?php if ($holdMinutesAgo !== null): ?>
                    Lượt chạy gần nhất cách đây <strong><?= number_format($holdMinutesAgo) ?> phút</strong> (vượt ngưỡng 15 phút, lúc <?= e($fmtDT($holdLastRunTime)) ?>). Kiểm tra Windows Task Scheduler hoặc chạy thủ công có xem trước tại <a href="<?= BASE_URL ?>admin/dat-phong/#controlled-hold-panel" style="font-weight:800;color:#92400e">Đơn đặt phòng</a>.
                <?php else: ?>
                    Chưa có lượt chạy nào được ghi nhận trong bảng <code>lich_su_chay_tac_vu_giu_phong</code>.
                <?php endif; ?>
            </span>
        </div>
        <?php endif; ?>

        <h3 style="margin:0 0 8px;font-size:14px;font-weight:800;color:#0f172a">
            1) 10 lượt gần nhất — <code>BookingOne_ReleaseExpiredHolds</code> (lich_su_chay_tac_vu_giu_phong)
        </h3>
        <div class="ha-table-wrap" style="margin-bottom:18px">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th class="adm-nowrap" style="width:72px;min-width:56px">ID</th>
                        <th style="width:165px">Nguồn kích hoạt</th>
                        <th style="width:145px">Bắt đầu</th>
                        <th style="width:145px">Kết thúc</th>
                        <th style="width:115px">Trạng thái</th>
                        <th class="adm-nowrap" style="width:190px">Kết quả quét</th>
                        <th style="min-width:185px">Ghi chú</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($holdSweepRuns)): ?>
                    <tr><td colspan="7" style="text-align:center;color:#64748b;padding:16px">Chưa có bản ghi chạy tác vụ giải phóng giữ chỗ.</td></tr>
                    <?php else: foreach ($holdSweepRuns as $run):
                        $trigLbl = function_exists('haGetSweepTriggerLabel') ? haGetSweepTriggerLabel((string)($run['Nguon_Kich_Hoat'] ?? '')) : (string)($run['Nguon_Kich_Hoat'] ?? '');
                        $stBadge = function_exists('haRenderSweepStatusBadge') ? haRenderSweepStatusBadge((string)($run['Trang_Thai'] ?? '')) : ('<span class="ha-badge ha-badge--slate">' . e((string)($run['Trang_Thai'] ?? '')) . '</span>');
                    ?>
                    <tr>
                        <td class="adm-nowrap" style="min-width:56px"><strong>#<?= (int)$run['Ma_Lan_Chay'] ?></strong></td>
                        <td><?= e($trigLbl) ?></td>
                        <td class="adm-nowrap"><?= e($fmtDT((string)($run['Thoi_Gian_Bat_Dau'] ?? ''))) ?></td>
                        <td class="adm-nowrap"><?= e($fmtDT((string)($run['Thoi_Gian_Ket_Thuc'] ?? ''))) ?></td>
                        <td><?= $stBadge ?></td>
                        <td class="adm-nowrap"><?= (int)$run['So_Don_Quet'] ?> quét · <strong><?= (int)$run['So_Don_Giai_Phong'] ?></strong> đơn · <?= (int)$run['So_Phong_Giai_Phong'] ?> phòng</td>
                        <td style="white-space:normal;word-break:break-word;color:#475569;font-size:12px"><?= e(!empty($run['Chi_Tiet_Loi']) ? (string)$run['Chi_Tiet_Loi'] : 'Hoàn tất bình thường') ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <h3 style="margin:0 0 8px;font-size:14px;font-weight:800;color:#0f172a">
            2) 10 lượt gần nhất — <code>BookingOne_ExtendRollingCalendar</code> (storage/logs/rolling_calendar_scheduler.log)
        </h3>
        <?php if (empty($rollingEntries)): ?>
        <div class="ha-empty" style="padding:18px">
            <i class="fa-regular fa-file-lines"></i>
            <div><?= $rollingLogExists ? 'Tệp nhật ký tồn tại nhưng chưa có dòng JSONL hợp lệ.' : 'Không tìm thấy tệp storage/logs/rolling_calendar_scheduler.log.' ?></div>
        </div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:155px">Thời điểm</th>
                        <th style="width:130px">Runner / Mode</th>
                        <th style="width:90px">Kết quả</th>
                        <th style="width:185px">Chân trời (Horizon)</th>
                        <th style="width:165px">Dòng thêm (Giá / Tồn)</th>
                        <th style="width:95px">Hạng phòng</th>
                        <th style="width:85px">Thời lượng</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rollingEntries as $re):
                        $reOk   = !empty($re['ok']) && (int)($re['exit_code'] ?? 1) === 0;
                        $reMode = (string)($re['mode'] ?? '');
                        $reHs   = (string)($re['horizon_start'] ?? '');
                        $reHe   = (string)($re['horizon_end'] ?? '');
                    ?>
                    <tr>
                        <td class="adm-nowrap"><?= e($fmtDT((string)($re['timestamp'] ?? ''))) ?></td>
                        <td>
                            <strong><?= e((string)($re['runner'] ?? '—')) ?></strong>
                            <span class="ha-badge <?= $reMode === 'apply' ? 'ha-badge--blue' : 'ha-badge--slate' ?>" style="font-size:10px;padding:1px 6px"><?= e($reMode ?: 'n/a') ?></span>
                        </td>
                        <td>
                            <span class="ha-badge <?= $reOk ? 'ha-badge--green' : 'ha-badge--red' ?>">
                                <?= $reOk ? 'OK (0)' : ('Lỗi (' . (int)($re['exit_code'] ?? -1) . ')') ?>
                            </span>
                        </td>
                        <td class="adm-nowrap"><?= e($fmtDate($reHs)) ?> → <?= e($fmtDate($reHe)) ?></td>
                        <td class="adm-nowrap">
                            +<?= $fmtNum($re['pricing_added'] ?? 0) ?> giá · +<?= $fmtNum($re['inventory_added'] ?? 0) ?> tồn
                        </td>
                        <td style="text-align:center"><?= $fmtNum($re['eligible_rooms'] ?? 0) ?></td>
                        <td class="adm-nowrap"><?= $fmtNum($re['duration_ms'] ?? 0) ?> ms</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <h3 style="margin:18px 0 8px;font-size:14px;font-weight:800;color:#0f172a">
            3) Tác vụ sao lưu CSDL hằng ngày — <code>BookingOne_DailyBackup</code> (backups/automated_daily/)
        </h3>
        <?php if (empty($dailyBackupRuns)): ?>
        <div class="ha-empty" style="padding:18px">
            <i class="fa-regular fa-hard-drive"></i>
            <div>Chưa tìm thấy bản sao lưu <code>.sql</code> trong thư mục <code>backups/automated_daily/</code>.</div>
        </div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="min-width:170px">Tác vụ / Tệp SQL</th>
                        <th class="adm-nowrap" style="width:180px">Thời điểm tạo</th>
                        <th class="adm-nowrap" style="width:105px;text-align:right">Dung lượng</th>
                        <th style="min-width:190px">Kiểm chứng SHA-256 (.sql.sha256)</th>
                        <th class="adm-nowrap" style="width:125px">Trạng thái</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($dailyBackupRuns, 0, 5) as $idxDbk => $dbk):
                        $isLatestBk = ($idxDbk === 0);
                        $dbkTimeStr = $dbk['mtime'] > 0 ? date('d/m/Y H:i:s', (int)$dbk['mtime']) : '—';
                        $dbkAgeH    = $dbk['mtime'] > 0 ? round(max(0, time() - (int)$dbk['mtime']) / 3600, 1) : null;
                        $shaShort   = $dbk['sha256_expect'] !== '' ? (substr($dbk['sha256_expect'], 0, 16) . '…') : '';
                    ?>
                    <tr>
                        <td>
                            <div style="font-weight:700;color:#0f172a">
                                <i class="fa-solid fa-database" style="color:#0284c7;margin-right:4px"></i>
                                <code><?= e($dbk['filename']) ?></code>
                                <?php if (!empty($dbk['has_enc'])): ?>
                                <span class="ha-badge ha-badge--blue" style="font-size:10px;padding:1px 5px;margin-left:4px"><i class="fa-solid fa-lock"></i> .sql.enc</span>
                                <?php endif; ?>
                            </div>
                            <div style="font-size:11.2px;color:#64748b">
                                Task: <strong>BookingOne_DailyBackup</strong><?= $isLatestBk ? ' · Bản mới nhất' : '' ?>
                                <?php if ($isLatestBk && is_array($dailyBackupLatestManifest) && isset($dailyBackupLatestManifest['duration_ms'])): ?>
                                    · <?= $fmtNum($dailyBackupLatestManifest['duration_ms']) ?> ms
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="adm-nowrap">
                            <div><?= e($dbkTimeStr) ?></div>
                            <?php if ($dbkAgeH !== null): ?>
                            <div style="font-size:11.2px;color:#64748b"><?= number_format($dbkAgeH, 1, ',', '.') ?> giờ trước</div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-nowrap" style="text-align:right">
                            <strong><?= number_format((float)$dbk['size_mb'], 2, ',', '.') ?> MB</strong>
                        </td>
                        <td>
                            <?php if ($dbk['sha256_match'] === true): ?>
                                <span class="ha-badge ha-badge--green"><i class="fa-solid fa-fingerprint"></i> Khớp SHA-256</span>
                                <code style="font-size:11px;color:#475569;margin-left:4px"><?= e($shaShort) ?></code>
                            <?php elseif ($dbk['sha256_match'] === false): ?>
                                <span class="ha-badge ha-badge--red"><i class="fa-solid fa-triangle-exclamation"></i> Lệch SHA-256</span>
                            <?php elseif ($dbk['has_sha256'] && $shaShort !== ''): ?>
                                <span class="ha-badge ha-badge--cyan"><i class="fa-solid fa-file-shield"></i> Có .sql.sha256</span>
                                <code style="font-size:11px;color:#475569;margin-left:4px"><?= e($shaShort) ?></code>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--amber"><i class="fa-solid fa-circle-info"></i> Chưa có .sql.sha256</span>
                            <?php endif; ?>
                        </td>
                        <td class="adm-nowrap">
                            <?php if ($isLatestBk): ?>
                                <span class="ha-badge <?= $dailyBackupStaleAlert ? 'ha-badge--amber' : 'ha-badge--green' ?>">
                                    <i class="fa-solid <?= $dailyBackupStaleAlert ? 'fa-triangle-exclamation' : 'fa-circle-check' ?>"></i>
                                    <?= $dailyBackupStaleAlert ? 'Quá hạn >26h' : 'Đúng lịch' ?>
                                </span>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--slate">Lưu trữ</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div style="margin-top:8px;font-size:11.8px;color:#475569">
            Tìm thấy <strong><?= count($dailyBackupRuns) ?></strong> tệp sao lưu <code>.sql</code> trong <code>backups/automated_daily/</code><?= $dailyBackupRetention !== null ? (' · Chính sách lưu giữ: <strong>' . $dailyBackupRetention . ' ngày</strong>') : '' ?>.
        </div>
        <?php
        $encVerifiedAll = !empty($dailyBackupEncInfo['enabled'])
            && !empty($dailyBackupEncInfo['enc_file_exists'])
            && ($dailyBackupEncInfo['enc_sha256_match'] === true)
            && !empty($dailyBackupEncInfo['roundtrip_decrypt_verified']);
        $encShaShort = !empty($dailyBackupEncInfo['ciphertext_sha256'])
            ? (substr((string)$dailyBackupEncInfo['ciphertext_sha256'], 0, 16) . '…')
            : '';
        ?>
        <div id="dailyBackupEncStatus" style="margin-top:10px;padding:10px 12px;border-radius:10px;background:<?= $encVerifiedAll ? '#f0fdf4' : '#fffbeb' ?>;border:1px solid <?= $encVerifiedAll ? '#bbf7d0' : '#fde68a' ?>;font-size:12px;color:#1e293b;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px">
            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;min-width:0;word-break:break-word">
                <span class="ha-badge <?= $encVerifiedAll ? 'ha-badge--green' : 'ha-badge--amber' ?>">
                    <i class="fa-solid fa-lock"></i>
                    <?= e($dailyBackupEncInfo['algorithm'] !== '' ? $dailyBackupEncInfo['algorithm'] : 'AES-256-GCM') ?> Encrypted Backup
                </span>
                <?php if (!empty($dailyBackupEncInfo['enabled']) && $dailyBackupEncInfo['filename'] !== ''): ?>
                <span>
                    Tệp: <code><?= e($dailyBackupEncInfo['filename']) ?></code>
                    <?php if ($dailyBackupEncInfo['size_mb'] > 0): ?>
                    (<strong><?= number_format((float)$dailyBackupEncInfo['size_mb'], 2, ',', '.') ?> MB</strong>)
                    <?php endif; ?>
                </span>
                <span>
                    · <code>.sql.enc.sha256</code>:
                    <?php if ($dailyBackupEncInfo['enc_sha256_match'] === true): ?>
                    <strong style="color:#15803d">Khớp SHA-256</strong><?php if ($encShaShort !== ''): ?> <code style="font-size:11px;color:#475569">(<?= e($encShaShort) ?>)</code><?php endif; ?>
                    <?php elseif ($dailyBackupEncInfo['enc_sha256_match'] === false): ?>
                    <strong style="color:#dc2626">Lệch SHA-256</strong>
                    <?php else: ?>
                    <strong style="color:#b45309">Chưa kiểm chứng</strong>
                    <?php endif; ?>
                </span>
                <?php if ($dailyBackupEncInfo['key_id'] !== ''): ?>
                <span>· <code>key_id</code>: <code><?= e($dailyBackupEncInfo['key_id']) ?></code></span>
                <?php endif; ?>
                <?php else: ?>
                <span>Chưa tìm thấy thông tin mã hóa <code>AES-256-GCM</code> trong <code>latest_backup_manifest.json</code>.</span>
                <?php endif; ?>
            </div>
            <?php if (!empty($dailyBackupEncInfo['enabled'])): ?>
            <span class="ha-badge <?= !empty($dailyBackupEncInfo['roundtrip_decrypt_verified']) ? 'ha-badge--green' : 'ha-badge--amber' ?>">
                <i class="fa-solid <?= !empty($dailyBackupEncInfo['roundtrip_decrypt_verified']) ? 'fa-shield-halved' : 'fa-triangle-exclamation' ?>"></i>
                roundtrip_decrypt_verified: <?= !empty($dailyBackupEncInfo['roundtrip_decrypt_verified']) ? 'Khớp nguyên vẹn' : 'Chưa xác minh' ?>
            </span>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <h3 style="margin:18px 0 8px;font-size:14px;font-weight:800;color:#0f172a">
            4) 10 lượt gần nhất — <code>BookingOne_ProcessEmailQueue</code> (database/logs/process_email_queue.log)
        </h3>
        <?php if (empty($emailQueueRuns)): ?>
        <div class="ha-empty" style="padding:18px">
            <i class="fa-regular fa-envelope-open"></i>
            <div><?= $emailQueueLogExists ? 'Tệp nhật ký tồn tại nhưng chưa có dòng JSONL hợp lệ.' : 'Chưa tìm thấy tệp database/logs/process_email_queue.log.' ?></div>
        </div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:155px">Thời điểm</th>
                        <th style="width:170px">Nguồn / Chế độ</th>
                        <th style="width:95px">Kết quả</th>
                        <th style="width:140px">Nhận / Phục hồi</th>
                        <th style="width:205px">Kết quả gửi (Gửi / Thử lại / Lỗi)</th>
                        <th style="width:85px">Thời lượng</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($emailQueueRuns as $eqr):
                        $eqOk   = !empty($eqr['ok']) && (int)($eqr['exit_code'] ?? 1) === 0;
                        $eqMode = (string)($eqr['mode'] ?? '');
                        $eqTr   = (string)($eqr['transport'] ?? 'smtp');
                    ?>
                    <tr>
                        <td class="adm-nowrap"><?= e($fmtDT((string)($eqr['timestamp'] ?? ''))) ?></td>
                        <td>
                            <strong><?= e((string)($eqr['trigger_source'] ?? '—')) ?></strong>
                            <span class="ha-badge <?= $eqMode === 'execute' ? 'ha-badge--blue' : 'ha-badge--slate' ?>" style="font-size:10px;padding:1px 6px"><?= e($eqMode ?: 'n/a') ?> · <?= e($eqTr) ?></span>
                        </td>
                        <td>
                            <span class="ha-badge <?= $eqOk ? 'ha-badge--green' : 'ha-badge--red' ?>">
                                <?= $eqOk ? 'OK (0)' : ('Lỗi (' . (int)($eqr['exit_code'] ?? -1) . ')') ?>
                            </span>
                        </td>
                        <td class="adm-nowrap">
                            <?= $fmtNum($eqr['claimed_count'] ?? 0) ?> nhận · <?= $fmtNum($eqr['recovered_stale'] ?? 0) ?> lock treo
                        </td>
                        <td class="adm-nowrap">
                            <strong><?= $fmtNum($eqr['sent_count'] ?? 0) ?></strong> gửi · <?= $fmtNum($eqr['retrying_count'] ?? 0) ?> thử lại · <?= $fmtNum($eqr['failed_perm_count'] ?? 0) ?> lỗi vĩnh viễn
                        </td>
                        <td class="adm-nowrap"><?= $fmtNum($eqr['duration_ms'] ?? 0) ?> ms</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- ═══ SECTION 3: EMAIL QUEUE & RETRY MONITOR (PAGINATED, MASKED PII, POST+CSRF RETRY) ═══ -->
    <section class="ha-card" id="sec-email-log">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-envelope-open-text"></i> GIÁM SÁT HÀNG ĐỢI &amp; THỬ LẠI EMAIL</span>
                <h2 class="ha-card-title">Hàng đợi Email &amp; Theo dõi gửi lại (<?= $fmtNum($emailTotalRows) ?>)</h2>
                <p class="ha-card-sub">
                    Địa chỉ người nhận được che một phần để bảo vệ PII; phân trang <?= $emailPerPage ?> dòng/trang.
                    Tác vụ nền <code>BookingOne_ProcessEmailQueue</code> (mỗi 5 phút, backoff 60s → 300s → 900s → 3600s):
                    <strong><?= $emailQueueMinutesAgo !== null ? ('chạy gần nhất ' . $fmtNum($emailQueueMinutesAgo) . ' phút trước') : 'chưa ghi nhận lượt chạy' ?></strong>.
                </p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                <form method="POST" action="<?= BASE_URL ?>admin/he-thong/" style="margin:0;display:inline-flex">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="process_email_queue_now">
                    <input type="hidden" name="return_email_status" value="<?= e($emailStatusFilter) ?>">
                    <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm">
                        <i class="fa-solid fa-paper-plane"></i> Xử lý hàng đợi ngay (tối đa 10 email)
                    </button>
                </form>
            </div>
        </div>

        <?php if ($heThongFlash !== null): ?>
        <?php
        $flCls = match ((string)($heThongFlash['type'] ?? 'info')) {
            'success' => 'ha-alert--success',
            'error'   => 'ha-alert--error',
            default   => 'ha-alert--warn',
        };
        ?>
        <div class="ha-alert <?= $flCls ?>" style="margin-bottom:12px">
            <i class="fa-solid <?= ($heThongFlash['type'] ?? '') === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
            <span><?= e((string)($heThongFlash['text'] ?? '')) ?></span>
        </div>
        <?php endif; ?>

        <!-- Live Email Queue Status Breakdown -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin-bottom:14px">
            <div class="ha-field-box" style="background:#eff6ff;border-color:#bfdbfe;padding:10px 12px">
                <div class="ha-field-lbl" style="font-size:11px;color:#1d4ed8">Chờ gửi (queued)</div>
                <div class="ha-field-val" style="font-size:18px;color:#1e3a8a"><?= $fmtNum($emailSummary['queued']) ?></div>
            </div>
            <div class="ha-field-box" style="background:#f5f3ff;border-color:#ddd6fe;padding:10px 12px">
                <div class="ha-field-lbl" style="font-size:11px;color:#6d28d9">Đang xử lý (processing)</div>
                <div class="ha-field-val" style="font-size:18px;color:#4c1d95">
                    <?= $fmtNum($emailSummary['processing']) ?>
                    <?php if ($emailSummary['stale_locks'] > 0): ?>
                    <span class="ha-badge ha-badge--red" style="font-size:10px;margin-left:4px"><?= $fmtNum($emailSummary['stale_locks']) ?> treo</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="ha-field-box" style="background:#fffbeb;border-color:#fde68a;padding:10px 12px">
                <div class="ha-field-lbl" style="font-size:11px;color:#b45309">Đang thử lại (retrying)</div>
                <div class="ha-field-val" style="font-size:18px;color:#92400e"><?= $fmtNum($emailSummary['retrying']) ?></div>
            </div>
            <div class="ha-field-box" style="background:#f0fdf4;border-color:#bbf7d0;padding:10px 12px">
                <div class="ha-field-lbl" style="font-size:11px;color:#15803d">Đã gửi (sent)</div>
                <div class="ha-field-val" style="font-size:18px;color:#166534"><?= $fmtNum($emailSummary['sent']) ?></div>
            </div>
            <div class="ha-field-box" style="background:#fef2f2;border-color:#fecaca;padding:10px 12px">
                <div class="ha-field-lbl" style="font-size:11px;color:#b91c1c">Lỗi vĩnh viễn (failed_permanent)</div>
                <div class="ha-field-val" style="font-size:18px;color:#991b1b"><?= $fmtNum($emailSummary['failed_permanent']) ?></div>
            </div>
            <div class="ha-field-box" style="background:#f8fafc;border-color:#e2e8f0;padding:10px 12px">
                <div class="ha-field-lbl" style="font-size:11px;color:#475569">Đến hạn gửi ngay</div>
                <div class="ha-field-val" style="font-size:18px;color:#0f172a"><?= $fmtNum($emailSummary['due_now']) ?></div>
            </div>
        </div>

        <div class="ha-pill-tabs" style="margin:0 0 12px;flex-wrap:wrap">
            <?php foreach ([
                ''                 => 'Tất cả (' . $emailSummary['total'] . ')',
                'queued'           => 'Chờ gửi (' . $emailSummary['queued'] . ')',
                'processing'       => 'Đang gửi (' . $emailSummary['processing'] . ')',
                'retrying'         => 'Thử lại (' . $emailSummary['retrying'] . ')',
                'sent'             => 'Đã gửi (' . $emailSummary['sent'] . ')',
                'failed_permanent' => 'Lỗi vĩnh viễn (' . $emailSummary['failed_permanent'] . ')',
                'failed'           => 'Lỗi cũ (' . $emailSummary['failed'] . ')',
                'skipped'          => 'Bỏ qua (' . $emailSummary['skipped'] . ')',
            ] as $eKey => $eLbl):
                $eUrl = BASE_URL . 'admin/he-thong/' . ($eKey !== '' ? ('?email_status=' . urlencode($eKey)) : '') . '#sec-email-log';
            ?>
            <a href="<?= e($eUrl) ?>" class="ha-pill-tab <?= $emailStatusFilter === $eKey ? 'is-active' : '' ?>"><?= e($eLbl) ?></a>
            <?php endforeach; ?>
        </div>

        <?php if (empty($emailRows)): ?>
        <div class="ha-empty" style="padding:24px">
            <i class="fa-regular fa-envelope"></i>
            <div>Không có bản ghi nào trong EMAIL_LOG phù hợp bộ lọc.</div>
        </div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th class="adm-nowrap" style="width:62px;min-width:54px">#ID</th>
                        <th style="width:136px">Thời gian</th>
                        <th style="width:155px">Loại &amp; Ưu tiên</th>
                        <th style="width:165px">Người nhận (che bớt)</th>
                        <th style="width:115px">Đơn liên quan</th>
                        <th>Tiêu đề &amp; Lỗi gần nhất</th>
                        <th style="width:125px">Lần thử / Hẹn lại</th>
                        <th style="width:115px">Trạng thái</th>
                        <th style="width:108px;text-align:right">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($emailRows as $er):
                        $eSt = (string)($er['Trang_Thai'] ?? '');
                        $eBadge = match ($eSt) {
                            'queued'           => '<span class="ha-badge ha-badge--blue"><i class="fa-regular fa-clock"></i> Chờ gửi</span>',
                            'processing'       => '<span class="ha-badge ha-badge--cyan"><i class="fa-solid fa-spinner"></i> Đang gửi</span>',
                            'retrying'         => '<span class="ha-badge ha-badge--amber"><i class="fa-solid fa-rotate-right"></i> Thử lại</span>',
                            'sent'             => '<span class="ha-badge ha-badge--green"><i class="fa-solid fa-check"></i> Đã gửi</span>',
                            'failed_permanent' => '<span class="ha-badge ha-badge--red"><i class="fa-solid fa-ban"></i> Lỗi vĩnh viễn</span>',
                            'failed'           => '<span class="ha-badge ha-badge--red"><i class="fa-solid fa-xmark"></i> Thất bại</span>',
                            default            => '<span class="ha-badge ha-badge--slate">Bỏ qua</span>',
                        };
                        $errDisplay   = trim((string)($er['Loi_Cuoi'] ?: ($er['Thong_Bao_Loi'] ?? '')));
                        $attemptsNow  = (int)($er['So_Lan_Thu'] ?? 0);
                        $attemptsMax  = max(1, (int)($er['So_Lan_Thu_Toi_Da'] ?? 5));
                        $nextRetryRaw = (string)($er['Thoi_Diem_Thu_Lai_Tiep'] ?? '');
                        $canManualRetry = in_array($eSt, ['retrying', 'failed_permanent', 'failed', 'skipped'], true)
                            && (((int)($er['Has_Payload'] ?? 0) === 1) || !empty($er['Ma_Dat_Phong']));
                    ?>
                    <tr>
                        <td class="adm-nowrap" style="min-width:54px"><strong>#<?= (int)$er['Ma_Email_Log'] ?></strong></td>
                        <td class="adm-nowrap" style="font-size:11.6px">
                            <div><?= e($fmtDT((string)($er['Ngay_Gui'] ?? ''))) ?></div>
                            <?php if (!empty($er['Ngay_Tao']) && (string)$er['Ngay_Tao'] !== (string)$er['Ngay_Gui']): ?>
                            <div style="color:#64748b;font-size:10.8px">Tạo: <?= e($fmtDT((string)$er['Ngay_Tao'])) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="ha-badge ha-badge--blue" style="font-size:10.6px"><?= e((string)($er['Loai_Email'] ?? '—')) ?></span>
                            <div style="font-size:10.8px;color:#64748b;margin-top:2px">Ưu tiên: P<?= (int)($er['Uu_Tien'] ?? 50) ?></div>
                        </td>
                        <td class="adm-nowrap" style="font-family:monospace;font-size:11.8px"><?= e($maskEmailPreview((string)($er['Email_Nhan'] ?? ''))) ?></td>
                        <td class="adm-nowrap">
                            <?php if (!empty($er['Ma_Dat_Phong'])): ?>
                            <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$er['Ma_Dat_Phong'] ?>" style="font-weight:700;color:#2563eb;text-decoration:none">
                                #<?= (int)$er['Ma_Dat_Phong'] ?><?= !empty($er['Ma_Don_Dat_Phong']) ? (' · ' . e((string)$er['Ma_Don_Dat_Phong'])) : '' ?>
                            </a>
                            <?php else: ?>
                            <span style="color:#94a3b8">—</span>
                            <?php endif; ?>
                        </td>
                        <td style="white-space:normal;word-break:break-word">
                            <div style="font-weight:600;color:#0f172a;font-size:12.2px"><?= e((string)($er['Tieu_De'] ?? '—')) ?></div>
                            <?php if ($errDisplay !== ''): ?>
                            <div style="font-size:11.3px;color:#b91c1c;margin-top:2px">
                                <i class="fa-solid fa-circle-exclamation"></i> <?= e($errDisplay) ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-nowrap" style="font-size:11.6px">
                            <div><strong><?= $attemptsNow ?></strong> / <?= $attemptsMax ?> lần</div>
                            <?php if ($nextRetryRaw !== '' && in_array($eSt, ['queued', 'retrying'], true)): ?>
                            <div style="color:#b45309;font-size:10.8px">Hẹn: <?= e($fmtDT($nextRetryRaw)) ?></div>
                            <?php elseif ($eSt === 'processing' && !empty($er['Locked_At'])): ?>
                            <div style="color:#0369a1;font-size:10.8px">Lock: <?= e($fmtDT((string)$er['Locked_At'])) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?= $eBadge ?></td>
                        <td style="text-align:right" class="adm-nowrap">
                            <?php if ($canManualRetry): ?>
                            <form method="POST" action="<?= BASE_URL ?>admin/he-thong/" style="margin:0;display:inline">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="action" value="retry_email_queue_item">
                                <input type="hidden" name="email_log_id" value="<?= (int)$er['Ma_Email_Log'] ?>">
                                <input type="hidden" name="return_email_status" value="<?= e($emailStatusFilter) ?>">
                                <button type="submit" class="ha-btn ha-btn--outline ha-btn--sm" style="padding:4px 9px;font-size:11.4px">
                                    <i class="fa-solid fa-rotate-right"></i> Thử lại ngay
                                </button>
                            </form>
                            <?php else: ?>
                            <span style="color:#94a3b8;font-size:11.5px">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        $emQueryParams = $emailStatusFilter !== '' ? ['email_status' => $emailStatusFilter] : [];
        if (function_exists('admRenderPagination')) {
            echo admRenderPagination($emailPage, $emailTotalPages, $emailTotalRows, BASE_URL . 'admin/he-thong/', $emQueryParams, 'email_page');
        }
        ?>
        <?php endif; ?>
    </section>

    <!-- ═══ SECTION 4: SECURITY AUDIT LOG & BACKUP DIRECTORY HEALTH (FULL-WIDTH FOR SCANNABILITY) ═══ -->
    <section class="ha-card" id="sec-security-log">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-shield-halved"></i> NHẬT KÝ BẢO MẬT (SECURITY_AUDIT_LOG)</span>
                <h2 class="ha-card-title">Sự kiện Bảo mật Gần nhất</h2>
                <p class="ha-card-sub">
                    Trạng thái bảng: <strong><?= $secTableExists ? 'Đã kích hoạt (MySQL)' : 'Chưa tạo bảng (đang chờ migration)' ?></strong>.
                </p>
            </div>
            <span class="ha-badge <?= $secTableExists ? 'ha-badge--green' : 'ha-badge--amber' ?>">
                <?= $secTableExists ? ($fmtNum(count($secAuditRows)) . ' sự kiện') : 'Fallback file' ?>
            </span>
        </div>

        <?php if ($secTableExists && !empty($secAuditRows)): ?>
        <style>
            .bo-sec-audit-table th,
            .bo-sec-audit-table td { vertical-align: top; }
            .bo-sec-event-chip {
                display: inline-block;
                max-width: 100%;
                margin-top: 4px;
                padding: 2px 7px;
                border-radius: 6px;
                background: #f1f5f9;
                border: 1px solid #cbd5e1;
                color: #0f172a;
                font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
                font-size: 11.2px;
                font-weight: 700;
                line-height: 1.4;
                white-space: normal;
                word-break: normal;
                overflow-wrap: break-word;
            }
        </style>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense bo-sec-audit-table">
                <thead>
                    <tr>
                        <th style="width:130px;min-width:120px">Thời điểm</th>
                        <th style="width:295px;min-width:255px">Sự kiện / Mức</th>
                        <th style="width:145px;min-width:130px">Tài khoản / IP</th>
                        <th>Chi tiết</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($secAuditRows as $sr):
                        $sev = strtolower((string)($sr['Muc_Do'] ?? 'info'));
                        $sevCls = match ($sev) {
                            'critical', 'high', 'error' => 'ha-badge--red',
                            'warn', 'warning', 'medium' => 'ha-badge--amber',
                            default                     => 'ha-badge--blue',
                        };
                        $evSlugSafe = str_replace('_', '_<wbr>', e((string)($sr['Loai_Su_Kien'] ?? '')));
                    ?>
                    <tr>
                        <td class="adm-nowrap" style="font-size:11.6px"><?= e($fmtDT((string)($sr['Thoi_Gian'] ?? ''))) ?></td>
                        <td>
                            <div><span class="ha-badge <?= $sevCls ?>" style="font-size:10.3px"><?= e(strtoupper($sev)) ?></span></div>
                            <code class="bo-sec-event-chip"><?= $evSlugSafe ?></code>
                        </td>
                        <td style="font-size:11.6px">
                            <div class="adm-nowrap"><?= !empty($sr['Ma_Nguoi_Dung']) ? ('#' . (int)$sr['Ma_Nguoi_Dung'] . ' · ' . e((string)($sr['Vai_Tro'] ?? ''))) : 'Khách / Hệ thống' ?></div>
                            <div style="color:#64748b;font-family:monospace"><?= e((string)($sr['IP_Address'] ?? '—')) ?></div>
                        </td>
                        <td style="font-size:12px;color:#334155;white-space:normal;overflow-wrap:break-word;word-break:normal">
                            <?= e((string)($sr['Chi_Tiet'] ?? '')) ?>
                            <?php if (!empty($sr['Duong_Dan'])): ?>
                            <div style="font-size:11px;color:#64748b;margin-top:2px;overflow-wrap:anywhere"><code><?= e((string)$sr['Duong_Dan']) ?></code></div>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php elseif (!empty($secFileTail)): ?>
        <div style="font-size:12px;color:#334155;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px;max-height:280px;overflow:auto;font-family:monospace">
            <?php foreach ($secFileTail as $sl): ?>
            <div style="padding:3px 0;border-bottom:1px dashed #e2e8f0"><?= e((string)$sl) ?></div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="ha-empty" style="padding:24px">
            <i class="fa-solid fa-shield-halved"></i>
            <div style="font-weight:700;color:#334155">Chưa phát sinh sự kiện cảnh báo bảo mật</div>
            <div style="font-size:12.2px;color:#64748b">Các sự kiện đăng nhập thất bại, khóa tốc độ (rate-limit) và quản trị tài khoản sẽ tự động hiển thị tại đây.</div>
        </div>
        <?php endif; ?>
    </section>

    <section class="ha-card" id="sec-backups">
            <div class="ha-card-head">
                <div>
                    <span class="ha-eyebrow"><i class="fa-solid fa-hard-drive"></i> SỨC KHỎE SAO LƯU (BACKUPS)</span>
                    <h2 class="ha-card-title">Thư mục Sao lưu Dữ liệu &amp; Mã nguồn</h2>
                    <p class="ha-card-sub">
                        Tổng: <strong><?= $fmtNum(count($backupEntries)) ?></strong> mục ·
                        Dung lượng: <strong><?= number_format($backupTotalBytes / (1024 * 1024), 2, ',', '.') ?> MB</strong> ·
                        Tệp SQL dump: <strong><?= $fmtNum($backupSqlCount) ?></strong><?= $backupEncCount > 0 ? (' · Mã hóa <code>.sql.enc</code>: <strong>' . $fmtNum($backupEncCount) . '</strong>') : '' ?>.
                    </p>
                </div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                    <span class="ha-badge <?= $backupSqlCount > 0 ? 'ha-badge--green' : 'ha-badge--amber' ?>">
                        <?= $backupSqlCount > 0 ? 'Có bản sao lưu SQL' : 'Chưa có SQL dump' ?>
                    </span>
                    <?php if (!empty($dailyBackupEncInfo['enabled'])): ?>
                    <span class="ha-badge <?= (!empty($dailyBackupEncInfo['roundtrip_decrypt_verified']) && $dailyBackupEncInfo['enc_sha256_match'] === true) ? 'ha-badge--green' : 'ha-badge--amber' ?>">
                        <i class="fa-solid fa-lock"></i> <?= e($dailyBackupEncInfo['algorithm'] !== '' ? $dailyBackupEncInfo['algorithm'] : 'AES-256-GCM') ?>
                    </span>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($dailyBackupEncInfo['enabled']) && $dailyBackupEncInfo['filename'] !== ''):
                $secBkEncOk = !empty($dailyBackupEncInfo['enc_file_exists'])
                    && ($dailyBackupEncInfo['enc_sha256_match'] === true)
                    && !empty($dailyBackupEncInfo['roundtrip_decrypt_verified']);
            ?>
            <div id="secBackupsEncStatus" style="margin-bottom:12px;padding:10px 12px;border-radius:10px;background:<?= $secBkEncOk ? '#f0fdf4' : '#fffbeb' ?>;border:1px solid <?= $secBkEncOk ? '#bbf7d0' : '#fde68a' ?>;font-size:11.8px;color:#1e293b;line-height:1.55;word-break:break-word">
                <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px;margin-bottom:4px">
                    <strong style="color:<?= $secBkEncOk ? '#15803d' : '#92400e' ?>">
                        <i class="fa-solid fa-shield-halved"></i>
                        <?= e($dailyBackupEncInfo['algorithm'] !== '' ? $dailyBackupEncInfo['algorithm'] : 'AES-256-GCM') ?> Encrypted Backup (DailyBackup)
                    </strong>
                    <span class="ha-badge <?= !empty($dailyBackupEncInfo['roundtrip_decrypt_verified']) ? 'ha-badge--green' : 'ha-badge--amber' ?>" style="font-size:10.5px">
                        roundtrip_decrypt_verified = <?= !empty($dailyBackupEncInfo['roundtrip_decrypt_verified']) ? 'Khớp nguyên vẹn' : 'Chưa xác minh' ?>
                    </span>
                </div>
                <div>
                    Tệp mã hóa: <code><?= e($dailyBackupEncInfo['filename']) ?></code>
                    · <code>.sql.enc.sha256</code>:
                    <?php if ($dailyBackupEncInfo['enc_sha256_match'] === true): ?>
                        <strong style="color:#15803d">Khớp SHA-256</strong>
                    <?php elseif ($dailyBackupEncInfo['enc_sha256_match'] === false): ?>
                        <strong style="color:#dc2626">Lệch SHA-256</strong>
                    <?php else: ?>
                        <strong style="color:#b45309">Chưa kiểm chứng</strong>
                    <?php endif; ?>
                    <?php if ($dailyBackupEncInfo['key_id'] !== ''): ?>
                    · <code>key_id</code>: <code><?= e($dailyBackupEncInfo['key_id']) ?></code>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php if (empty($backupEntries)): ?>
            <div class="ha-empty" style="padding:24px">
                <i class="fa-regular fa-folder-open"></i>
                <div>Chưa tìm thấy bản sao lưu nào trong thư mục <code>backups/</code>.</div>
            </div>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Bản sao lưu</th>
                            <th style="text-align:center;width:75px">Số tệp</th>
                            <th style="text-align:right;width:90px">Dung lượng</th>
                            <th style="width:140px">Cập nhật cuối</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_slice($backupEntries, 0, 12) as $bkEnt): ?>
                        <tr>
                            <td>
                                <strong style="color:#0f172a;word-break:break-word">
                                    <i class="fa-solid <?= $bkEnt['is_dir'] ? 'fa-folder' : 'fa-file' ?>" style="color:#0284c7;margin-right:4px"></i>
                                    <?= e((string)$bkEnt['name']) ?>
                                </strong>
                                <?php if (!empty($bkEnt['has_sql'])): ?>
                                <span class="ha-badge ha-badge--green" style="font-size:10px;padding:1px 5px;margin-left:4px">SQL</span>
                                <?php endif; ?>
                                <?php if (!empty($bkEnt['has_enc'])): ?>
                                <span class="ha-badge ha-badge--blue" style="font-size:10px;padding:1px 5px;margin-left:4px"><i class="fa-solid fa-lock"></i> AES-256-GCM</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center"><?= $fmtNum($bkEnt['file_count']) ?></td>
                            <td style="text-align:right" class="adm-nowrap"><?= number_format((float)$bkEnt['size_mb'], 2, ',', '.') ?> MB</td>
                            <td class="adm-nowrap" style="font-size:11.6px;color:#475569"><?= $bkEnt['mtime'] > 0 ? e(date('d/m/Y H:i', (int)$bkEnt['mtime'])) : '—' ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
    </section>

    <!-- ═══ 6. PDPL 91/2025/QH15 TECHNICAL CONTROLS & RETENTION MONITOR (BC178) ═══ -->
    <section class="ha-card" id="sec-pdpl-governance" style="border-color:#ddd6fe">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow" style="color:#6d28d9"><i class="fa-solid fa-user-shield"></i> BẢO VỆ DỮ LIỆU CÁ NHÂN · PDPL 91/2025/QH15 &amp; LUẬT KẾ TOÁN 88/2015/QH13</span>
                <h2 class="ha-card-title">Kiểm soát Kỹ thuật Quyền Dữ liệu Cá nhân &amp; Bảo toàn Chứng từ</h2>
                <p class="ha-card-sub">Theo dõi trực tiếp phiếu yêu cầu <code>PRV-*</code>, ẩn danh hóa PII có kiểm soát (<code>user_pii_pseudonymized</code>) và xóa cứng an toàn có nhật ký kiểm toán (<code>user_hard_deleted</code>).</p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <a href="<?= BASE_URL ?>admin/tin-nhan/?tab=tickets&amp;ticket_category=prv_only" class="ha-btn ha-btn--sm ha-btn--outline">
                    <i class="fa-solid fa-ticket"></i> Phiếu PRV-* (<?= $fmtNum($pdplMonitor['prv_tickets_open']) ?> mở)
                </a>
                <a href="<?= BASE_URL ?>admin/nguoi-dung/" class="ha-btn ha-btn--sm ha-btn--soft">
                    <i class="fa-solid fa-users-gear"></i> Quản trị tài khoản
                </a>
            </div>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:10px;margin-bottom:12px">
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.6px;color:#64748b;font-weight:700">Phiếu yêu cầu PRV-*</div>
                <div style="font-size:20px;font-weight:900;color:#0f172a;margin-top:2px"><?= $fmtNum($pdplMonitor['prv_tickets_total']) ?></div>
                <div style="font-size:11.4px;color:<?= $pdplMonitor['prv_tickets_open'] > 0 ? '#b45309' : '#15803d' ?>;font-weight:700"><?= $fmtNum($pdplMonitor['prv_tickets_open']) ?> đang chờ xử lý</div>
            </div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.6px;color:#64748b;font-weight:700">Tài khoản đã ẩn danh PII</div>
                <div style="font-size:20px;font-weight:900;color:#4c1d95;margin-top:2px"><?= $fmtNum($pdplMonitor['pseudonymized_accounts']) ?></div>
                <div style="font-size:11.4px;color:#64748b">Audit: <?= $fmtNum($pdplMonitor['audit_pseudonymized']) ?> lượt ẩn danh</div>
            </div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.6px;color:#64748b;font-weight:700">Xuất dữ liệu cá nhân (JSON)</div>
                <div style="font-size:20px;font-weight:900;color:#0f172a;margin-top:2px"><?= $fmtNum($pdplMonitor['audit_exports']) ?></div>
                <div style="font-size:11.4px;color:#64748b">Yêu cầu xóa gửi vào: <?= $fmtNum($pdplMonitor['audit_erasure_reqs']) ?></div>
            </div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.6px;color:#64748b;font-weight:700">Xóa cứng an toàn (0 lịch sử)</div>
                <div style="font-size:20px;font-weight:900;color:#0f172a;margin-top:2px"><?= $fmtNum($pdplMonitor['audit_hard_deleted']) ?></div>
                <div style="font-size:11.4px;color:#15803d;font-weight:700">Bảo toàn 100% nhật ký kiểm toán</div>
            </div>
        </div>
        <div style="font-size:12px;color:#475569;background:#f5f3ff;border:1px solid #e9d5ff;border-radius:10px;padding:9px 12px;line-height:1.55">
            <strong>Ranh giới kiểm soát kỹ thuật vs nghĩa vụ pháp lý ngoài mã nguồn:</strong> Hệ thống thực thi kỹ thuật xuất dữ liệu JSON, hàng rào bảo toàn chứng từ <code>DATPHONG</code>/<code>THANHTOAN</code>/<code>HOANTIEN</code>/<code>LICH_SU_QUAN_TRI_TAI_KHOAN</code>, ẩn danh hóa PII và ghi <code>SECURITY_AUDIT_LOG</code>. Các thủ tục pháp lý tổ chức (bổ nhiệm DPO, nộp hồ sơ DPIA/OTIA tới Cục A05 trong 60 ngày, quy trình thông báo sự cố 72 giờ) thuộc trách nhiệm vận hành pháp chế ngoài phạm vi mã nguồn.
        </div>
    </section>
</div>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
