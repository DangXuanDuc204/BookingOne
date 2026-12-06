<?php
/**
 * booking_khach_san/includes/rate-limit-functions.php
 * [BC172 SEC-P1-04 / SEC-P2-08] Lightweight atomic file-backed Rate Limiter
 * and Centralized Security Audit Logger (DB + outside-webroot file fallback).
 *
 * Zero UTF-8 BOM. PHP 8.0+ compatible. Direct HTTP access blocked (403).
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
    }
    exit('403 Forbidden');
}

/**
 * Resolve verified client IP address.
 * Honors X-Forwarded-For ONLY when BOOKINGONE_TRUST_PROXY is explicitly enabled.
 */
function boGetClientIp(): string
{
    $trustProxy = defined('BOOKINGONE_TRUST_PROXY') && BOOKINGONE_TRUST_PROXY === true;
    if ($trustProxy && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']);
        $candidate = trim((string)($parts[0] ?? ''));
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
            return $candidate;
        }
    }
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP) !== false) {
        return $remote;
    }
    return '0.0.0.0';
}

/**
 * Mask email address before writing to security audit logs (avoid raw PII).
 */
function boMaskEmailForAudit(string $email): string
{
    $email = strtolower(trim($email));
    if ($email === '') {
        return '';
    }
    $at = strpos($email, '@');
    if ($at === false) {
        return substr($email, 0, 2) . '***';
    }
    $local  = substr($email, 0, $at);
    $domain = substr($email, $at + 1);
    $prefix = substr($local, 0, min(2, strlen($local)));
    return $prefix . '***@' . $domain;
}

/**
 * Internal helper: resolve and ensure temp directory for atomic rate-limit files.
 */
function boGetRateLimitDir(): string
{
    $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'bookingone_rl';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

/**
 * Sliding-window atomic file-backed rate limiter (zero DB write burden, auto-pruning).
 *
 * @param string $bucket        Logical namespace (e.g. 'login', 'register', 'forgot_pw', 'hop_tac').
 * @param string $key           Identifier to throttle (e.g. IP or IP|email).
 * @param int    $maxAttempts   Maximum allowed attempts inside $windowSec.
 * @param int    $windowSec     Rolling window duration in seconds.
 * @param bool   $recordAttempt Whether to count this check as an attempt when allowed (default true).
 * @return array{allowed: bool, remaining: int, retry_after: int, attempts: int, limit: int, window: int}
 */
function boRateLimitCheck(
    string $bucket,
    string $key,
    int $maxAttempts,
    int $windowSec,
    bool $recordAttempt = true
): array {
    $maxAttempts = max(1, $maxAttempts);
    $windowSec   = max(1, $windowSec);
    $safeBucket  = preg_replace('/[^a-zA-Z0-9_-]/', '_', $bucket) ?: 'default';
    $hashKey     = hash('sha256', $safeBucket . '|' . strtolower(trim($key)));
    $dir         = boGetRateLimitDir();
    $filePath    = $dir . DIRECTORY_SEPARATOR . $safeBucket . '_' . $hashKey . '.json';
    $now         = time();
    $cutoff      = $now - $windowSec;

    $fp = @fopen($filePath, 'c+');
    if ($fp === false) {
        error_log('[BookingOne][RateLimit] Cannot open rate-limit file in ' . $dir);
        return [
            'allowed'     => true,
            'remaining'   => $maxAttempts,
            'retry_after' => 0,
            'attempts'    => 0,
            'limit'       => $maxAttempts,
            'window'      => $windowSec,
        ];
    }

    $allowed    = true;
    $retryAfter = 0;
    $attempts   = 0;

    try {
        if (@flock($fp, LOCK_EX)) {
            $raw = stream_get_contents($fp);
            $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $hits = (is_array($data) && isset($data['hits']) && is_array($data['hits'])) ? $data['hits'] : [];

            // Prune expired timestamps outside the rolling window
            $validHits = [];
            foreach ($hits as $ts) {
                $tsInt = (int)$ts;
                if ($tsInt > $cutoff && $tsInt <= ($now + 5)) {
                    $validHits[] = $tsInt;
                }
            }

            if (count($validHits) >= $maxAttempts) {
                $allowed    = false;
                $attempts   = count($validHits);
                $oldest     = min($validHits);
                $retryAfter = max(1, ($oldest + $windowSec) - $now);
            } else {
                if ($recordAttempt) {
                    $validHits[] = $now;
                }
                $allowed    = true;
                $attempts   = count($validHits);
                $retryAfter = 0;
            }

            $payload = json_encode([
                'bucket'  => $safeBucket,
                'updated' => $now,
                'hits'    => $validHits,
            ], JSON_UNESCAPED_SLASHES);

            rewind($fp);
            ftruncate($fp, 0);
            if (is_string($payload)) {
                fwrite($fp, $payload);
            }
            fflush($fp);
            @flock($fp, LOCK_UN);
        }
    } catch (Throwable $e) {
        error_log('[BookingOne][RateLimit] Exception: ' . $e->getMessage());
    } finally {
        @fclose($fp);
    }

    // Probabilistic background pruning (~2% of calls) so temp directory stays bounded
    try {
        if (random_int(1, 50) === 1) {
            boPruneStaleRateLimitFiles($dir, max(3600, $windowSec * 2));
        }
    } catch (Throwable $e) {
        // Non-fatal
    }

    return [
        'allowed'     => $allowed,
        'remaining'   => $allowed ? max(0, $maxAttempts - $attempts) : 0,
        'retry_after' => $retryAfter,
        'attempts'    => $attempts,
        'limit'       => $maxAttempts,
        'window'      => $windowSec,
    ];
}

/**
 * Reset a rate-limit bucket+key (e.g. after successful authentication).
 */
function boRateLimitReset(string $bucket, string $key): void
{
    $safeBucket = preg_replace('/[^a-zA-Z0-9_-]/', '_', $bucket) ?: 'default';
    $hashKey    = hash('sha256', $safeBucket . '|' . strtolower(trim($key)));
    $filePath   = boGetRateLimitDir() . DIRECTORY_SEPARATOR . $safeBucket . '_' . $hashKey . '.json';
    if (is_file($filePath)) {
        @unlink($filePath);
    }
}

/**
 * Remove stale rate-limit JSON files older than $maxAgeSec.
 */
function boPruneStaleRateLimitFiles(string $dir, int $maxAgeSec = 7200): void
{
    if (!is_dir($dir)) {
        return;
    }
    $files = @glob($dir . DIRECTORY_SEPARATOR . '*.json');
    if (!is_array($files)) {
        return;
    }
    $now = time();
    $checked = 0;
    foreach ($files as $f) {
        if (++$checked > 200) {
            break;
        }
        $mtime = @filemtime($f);
        if ($mtime !== false && ($now - $mtime) > $maxAgeSec) {
            @unlink($f);
        }
    }
}

/**
 * [BC174 SEC-LOG-01] Redact sensitive query string / fragment parameters from REQUEST_URI
 * before writing to SECURITY_AUDIT_LOG or outside-webroot security_audit.log.
 */
function boRedactSensitiveRequestUri(string $rawUri): string
{
    $clean = str_replace(["\r", "\n", "\0"], ' ', trim($rawUri));
    if ($clean === '') {
        return '';
    }

    $sensitiveExact = [
        'receipt_token'  => true,
        'vnp_securehash' => true,
        'vnp_tmncode'    => true,
        'vnp_txnref'     => true,
        'vnp_hashsecret' => true,
        'code'           => true,
        'state'          => true,
        'id_token'       => true,
        'access_token'   => true,
        'refresh_token'  => true,
        'code_verifier'  => true,
        'nonce'          => true,
        'token'          => true,
        'csrf_token'     => true,
        'password'       => true,
        'passwd'         => true,
        'pwd'            => true,
        'otp'            => true,
        'pin'            => true,
        'client_secret'  => true,
        'secret'         => true,
        'api_key'        => true,
        'apikey'         => true,
    ];

    $redactQuerySegment = static function (string $segment) use ($sensitiveExact): string {
        if ($segment === '') {
            return '';
        }
        $parts = explode('&', $segment);
        $out   = [];
        foreach ($parts as $pair) {
            if ($pair === '') {
                continue;
            }
            $eqPos = strpos($pair, '=');
            if ($eqPos === false) {
                $rawKey = $pair;
                $decodedKey = strtolower(trim(urldecode($rawKey)));
                if (isset($sensitiveExact[$decodedKey]) || preg_match('/(?:token|secret|password|passwd|securehash|otp|apikey|api_key)/i', $decodedKey)) {
                    $out[] = $rawKey . '=[REDACTED]';
                } else {
                    $out[] = $pair;
                }
                continue;
            }
            $rawKey = substr($pair, 0, $eqPos);
            $decodedKey = strtolower(trim(urldecode($rawKey)));
            $isSensitive = isset($sensitiveExact[$decodedKey])
                || (bool)preg_match('/(?:token|secret|password|passwd|securehash|otp|apikey|api_key)/i', $decodedKey);
            $out[] = $isSensitive ? ($rawKey . '=[REDACTED]') : $pair;
        }
        return implode('&', $out);
    };

    $fragPart = '';
    $hashPos  = strpos($clean, '#');
    if ($hashPos !== false) {
        $rawFrag = substr($clean, $hashPos + 1);
        $clean   = substr($clean, 0, $hashPos);
        if (strpos($rawFrag, '=') !== false) {
            $fragPart = '#' . $redactQuerySegment($rawFrag);
        } elseif ($rawFrag !== '') {
            $fragPart = '#' . $rawFrag;
        }
    }

    $qPos = strpos($clean, '?');
    if ($qPos === false) {
        return substr($clean . $fragPart, 0, 255);
    }

    $pathOnly  = substr($clean, 0, $qPos);
    $queryOnly = substr($clean, $qPos + 1);
    $redactedQ = $redactQuerySegment($queryOnly);

    $rebuilt = $pathOnly . ($redactedQ !== '' ? ('?' . $redactedQ) : '') . $fragPart;
    return substr($rebuilt, 0, 255);
}

/**
 * Centralized Security Audit Logger (BC172 SEC-P2-08 / BC174 SEC-LOG-01).
 * Safely records event into SECURITY_AUDIT_LOG (if table exists and $db is available)
 * AND appends a structured JSONL record to outside-webroot storage_secure_config/security_audit.log.
 */
function boLogSecurityAudit(
    ?PDO $db,
    string $eventType,
    string $severity,
    ?int $userId,
    ?string $role,
    string $detail
): void {
    $safeEvent = substr(preg_replace('/[^a-zA-Z0-9_.\-:]/', '_', trim($eventType)) ?: 'security_event', 0, 60);
    $sevNorm   = strtolower(trim($severity));
    if (!in_array($sevNorm, ['info', 'low', 'medium', 'warning', 'high', 'critical'], true)) {
        $sevNorm = 'info';
    }
    $safeUid    = ($userId !== null && $userId > 0) ? $userId : null;
    $safeRole   = ($role !== null && trim($role) !== '') ? substr(trim($role), 0, 30) : null;
    $clientIp   = substr(boGetClientIp(), 0, 64);
    $rawReqTarget = isset($_SERVER['REQUEST_URI']) && trim((string)$_SERVER['REQUEST_URI']) !== ''
        ? (string)$_SERVER['REQUEST_URI']
        : (PHP_SAPI === 'cli'
            ? ('cli:' . basename(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? 'cli'))))
            : (string)($_SERVER['SCRIPT_NAME'] ?? PHP_SAPI));
    $reqPath    = boRedactSensitiveRequestUri($rawReqTarget);
    $safeDetail = mb_substr(str_replace(["\r", "\n"], ' ', trim($detail)), 0, 2000, 'UTF-8');

    $dbLogged = false;
    if ($db instanceof PDO) {
        try {
            $stmt = $db->prepare("
                INSERT INTO SECURITY_AUDIT_LOG
                    (Thoi_Gian, Loai_Su_Kien, Muc_Do, Ma_Nguoi_Dung, Vai_Tro, IP_Address, Duong_Dan, Chi_Tiet)
                VALUES
                    (NOW(), :evt, :sev, :uid, :role, :ip, :path, :detail)
            ");
            $stmt->execute([
                ':evt'    => $safeEvent,
                ':sev'    => $sevNorm,
                ':uid'    => $safeUid,
                ':role'   => $safeRole,
                ':ip'     => $clientIp,
                ':path'   => $reqPath,
                ':detail' => $safeDetail,
            ]);
            $dbLogged = true;
        } catch (Throwable $e) {
            // Table may not yet be migrated or DB temporarily unavailable — fallback file log still records it.
            $dbLogged = false;
        }
    }

    try {
        $logDir = dirname(__DIR__, 2) . '/storage_secure_config';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0750, true);
        }
        $logFile = $logDir . '/security_audit.log';
        $entry = [
            'timestamp'  => date('c'),
            'event_type' => $safeEvent,
            'severity'   => $sevNorm,
            'user_id'    => $safeUid,
            'role'       => $safeRole,
            'ip'         => $clientIp,
            'path'       => $reqPath,
            'detail'     => $safeDetail,
            'db_logged'  => $dbLogged,
        ];
        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($line)) {
            @file_put_contents($logFile, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    } catch (Throwable $e) {
        error_log('[BookingOne][SecurityAudit] Failed writing fallback audit log: ' . $e->getMessage());
    }
}

/**
 * Validate that a redirect URL belongs strictly to this BookingOne origin (prevents Open Redirect).
 */
function boIsSafeLocalRedirect(string $url, bool $requireAdminPrefix = false): bool
{
    $url = trim($url);
    if ($url === '' || preg_match('/[\r\n\0\\\\]/', $url)) {
        return false;
    }
    if (!defined('BASE_URL') || BASE_URL === '') {
        return false;
    }
    $baseParts = @parse_url(BASE_URL);
    $urlParts  = @parse_url($url);
    if (!is_array($baseParts) || !is_array($urlParts)) {
        return false;
    }
    if (isset($urlParts['user']) || isset($urlParts['pass'])) {
        return false;
    }
    $baseScheme = strtolower((string)($baseParts['scheme'] ?? 'http'));
    $baseHost   = strtolower((string)($baseParts['host'] ?? ''));
    $basePort   = (int)($baseParts['port'] ?? ($baseScheme === 'https' ? 443 : 80));
    $basePath   = rtrim((string)($baseParts['path'] ?? '/'), '/') . '/';

    $urlScheme = strtolower((string)($urlParts['scheme'] ?? ''));
    $urlHost   = strtolower((string)($urlParts['host'] ?? ''));
    $urlPort   = (int)($urlParts['port'] ?? ($urlScheme === 'https' ? 443 : 80));
    $urlPath   = (string)($urlParts['path'] ?? '/');

    if ($urlScheme !== $baseScheme || $urlHost !== $baseHost || $urlPort !== $basePort) {
        return false;
    }
    if (strpos($urlPath, $basePath) !== 0) {
        return false;
    }
    if ($requireAdminPrefix) {
        return strpos($urlPath, $basePath . 'admin/') === 0;
    }
    return true;
}
