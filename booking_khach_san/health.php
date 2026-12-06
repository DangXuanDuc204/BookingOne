<?php
/**
 * booking_khach_san/health.php
 * [BC172 OPS-P1-03] Lightweight JSON health check endpoint for load balancers & uptime monitors.
 *
 * Returns HTTP 200 when database connectivity is healthy (HTTP 503 if DB is down).
 * Strictly exposes ZERO secrets, ZERO runtime versions, ZERO DB credentials/names, and ZERO PII.
 */

require_once __DIR__ . '/config/config.php';

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
}

$dbOk                = false;
$flaskAiOk           = false;
$releaseHoldsLastRun = null;
$rollingCalLastRun   = null;

// 1. Lightweight Database Probe (SELECT 1) + latest Hold-Release scheduler timestamp
try {
    $db = (new Database())->getConnection(true);
    $probe = $db->query('SELECT 1')->fetchColumn();
    $dbOk  = ((int)$probe === 1);

    if ($dbOk) {
        try {
            $st = $db->query('SELECT Thoi_Gian_Bat_Dau FROM LICH_SU_CHAY_TAC_VU_GIU_PHONG ORDER BY Ma_Lan_Chay DESC LIMIT 1');
            $val = $st ? $st->fetchColumn() : false;
            if (is_string($val) && trim($val) !== '') {
                $releaseHoldsLastRun = trim($val);
            }
        } catch (Throwable $schedDbErr) {
            // Optional table; do not fail overall health probe
        }
    }
} catch (Throwable $dbErr) {
    $dbOk = false;
}

// 2. Latest Rolling Calendar scheduler timestamp from structured JSONL log tail (read-only)
try {
    $rollingLogPath = dirname(__DIR__) . '/storage/logs/rolling_calendar_scheduler.log';
    if (is_file($rollingLogPath) && is_readable($rollingLogPath)) {
        $fp = @fopen($rollingLogPath, 'rb');
        if ($fp !== false) {
            $size   = (int)@filesize($rollingLogPath);
            $offset = max(0, $size - 4096);
            if ($offset > 0) {
                @fseek($fp, $offset);
            }
            $chunk = (string)@stream_get_contents($fp);
            @fclose($fp);
            $lines = array_values(array_filter(array_map('trim', explode("\n", $chunk))));
            for ($i = count($lines) - 1; $i >= 0; $i--) {
                $decoded = json_decode($lines[$i], true);
                if (is_array($decoded) && !empty($decoded['timestamp']) && is_string($decoded['timestamp'])) {
                    $rollingCalLastRun = $decoded['timestamp'];
                    break;
                }
            }
        }
    }
} catch (Throwable $logErr) {
    $rollingCalLastRun = null;
}

// 3. Lightweight Flask AI health probe (short timeout, fail-safe)
try {
    $flaskBase = defined('FLASK_RECOMMENDATION_API_URL') ? rtrim((string)FLASK_RECOMMENDATION_API_URL, '/') : 'http://127.0.0.1:5000';
    $healthUrl = $flaskBase . '/api/health';

    if (function_exists('curl_init')) {
        $ch = curl_init($healthUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT        => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        $resp     = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (is_string($resp) && $httpCode === 200) {
            $json = json_decode($resp, true);
            $flaskAiOk = is_array($json) && (
                ($json['status'] ?? '') === 'healthy'
                || ($json['status'] ?? '') === 'ok'
                || !empty($json['ok'])
            );
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'timeout'       => 2,
                'ignore_errors' => true,
                'header'        => "Accept: application/json\r\n",
            ],
        ]);
        $resp = @file_get_contents($healthUrl, false, $ctx);
        if (is_string($resp) && $resp !== '') {
            $json = json_decode($resp, true);
            $flaskAiOk = is_array($json) && (
                ($json['status'] ?? '') === 'healthy'
                || ($json['status'] ?? '') === 'ok'
                || !empty($json['ok'])
            );
        }
    }
} catch (Throwable $aiErr) {
    $flaskAiOk = false;
}

$status = !$dbOk ? 'unhealthy' : ($flaskAiOk ? 'ok' : 'degraded');
$httpStatus = $dbOk ? 200 : 503;

if (!headers_sent()) {
    http_response_code($httpStatus);
}

echo json_encode([
    'status'             => $status,
    'db_ok'              => $dbOk,
    'flask_ai_ok'        => $flaskAiOk,
    'scheduler_last_run' => [
        'release_expired_holds' => $releaseHoldsLastRun,
        'rolling_calendar'      => $rollingCalLastRun,
    ],
    'app_tz'             => date_default_timezone_get(),
    'timestamp'          => date('c'),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
