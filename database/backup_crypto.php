<?php
/**
 * BookingOne [BC174 WR-NFR-004 / GATE 36] - Cross-Platform AES-256-GCM AEAD Backup Crypto Utility.
 *
 * Security guarantees:
 *   - CLI-only (returns HTTP 403 Forbidden fail-closed if ever invoked via web SAPI).
 *   - Uses native PHP OpenSSL `aes-256-gcm` authenticated encryption (AEAD) with:
 *       * 256-bit master key loaded strictly from env `BO_BACKUP_KEY_FILE` (preferred) or `--key-file`
 *       * 12-byte (96-bit) CSPRNG base IV per archive + unique 64-bit counter-XOR nonce per chunk
 *       * 16-byte (128-bit) GCM authentication tag on header (GMAC) AND on every streamed chunk
 *       * Authenticated AAD JSON binding version, key_id, backup_id, db, plain_sha256, plain_bytes,
 *         chunk_size, plus per-chunk index & final-chunk flag (prevents reordering/truncation/tampering)
 *   - Streaming constant-memory I/O (default 4 MiB chunk size) safe for multi-GB production SQL dumps.
 *   - Key rotation support via 8-hex-char `key_id = substr(sha256(raw_key), 0, 8)` and keyring resolution.
 *   - NEVER prints, logs, or returns raw key material in stdout, stderr, JSON output, or exceptions.
 *
 * Binary Envelope Format (B1GCM01 v1):
 *   MAGIC (7 bytes: "B1GCM01")
 *   || VERSION (1 byte: 0x01)
 *   || BASE_NONCE (12 bytes: random_bytes(12))
 *   || HEADER_TAG (16 bytes: AES-256-GCM tag over empty plaintext with AAD = MAGIC||VERSION||BASE_NONCE||AAD_LEN||AAD)
 *   || AAD_LEN (2 bytes: uint16 big-endian)
 *   || AAD (UTF-8 JSON metadata including v, key_id, mode, chunk_size, backup_id, db, plain_sha256, plain_bytes)
 *   || REPEATED CHUNKS:
 *        CHUNK_CT_LEN (4 bytes: uint32 big-endian)
 *        || CHUNK_TAG (16 bytes: AES-256-GCM tag over chunk ciphertext with nonce = deriveNonce(BASE_NONCE, idx+1)
 *                       and AAD = AAD_JSON || "|c:" || idx || "|f:" || (isFinal ? "1" : "0"))
 *        || CHUNK_CIPHERTEXT (CHUNK_CT_LEN bytes)
 *
 * Usage (CLI):
 *   php database/backup_crypto.php encrypt --in <plain.sql> --out <archive.sql.enc> [--key-file <path>] [--backup-id <id>] [--db <name>] [--chunk-size <bytes>]
 *   php database/backup_crypto.php decrypt --in <archive.sql.enc> --out <restored.sql> [--key-file <path>] [--keyring <path1,path2>]
 *   php database/backup_crypto.php verify-roundtrip --enc <archive.sql.enc> [--plain <orig.sql>] [--key-file <path>] [--keyring <path1,path2>]
 *   php database/backup_crypto.php rotate-key-check --enc <archive.sql.enc> [--key-file <active_key>] [--old-key-file <old_key>] [--new-key-file <new_key>] [--reencrypt-out <new.sql.enc>]
 *   php database/backup_crypto.php inspect --in <archive.sql.enc>
 *   php database/backup_crypto.php key-id [--key-file <path>]
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
    }
    echo '403 Forbidden: CLI-only backup crypto utility.';
    exit(1);
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

const BO_GCM_MAGIC              = 'B1GCM01';
const BO_GCM_VERSION            = 1;
const BO_GCM_CIPHER             = 'aes-256-gcm';
const BO_GCM_NONCE_LEN          = 12;
const BO_GCM_TAG_LEN            = 16;
const BO_GCM_FIXED_HEADER_LEN   = 38; // 7 (magic) + 1 (ver) + 12 (nonce) + 16 (header_tag) + 2 (aad_len)
const BO_GCM_DEFAULT_CHUNK_SIZE = 4194304; // 4 MiB
const BO_GCM_MIN_CHUNK_SIZE     = 65536;   // 64 KiB
const BO_GCM_MAX_CHUNK_SIZE     = 16777216; // 16 MiB

/**
 * Emit structured JSON output and exit cleanly.
 *
 * @param array<string, mixed> $payload
 */
function boCryptoRespond(array $payload, int $exitCode): void
{
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
    exit($exitCode);
}

/**
 * Parse simple --key=value and --key value CLI options.
 *
 * @param string[] $args
 * @return array<string, string|bool>
 */
function boParseCliOptions(array $args): array
{
    $opts = [];
    $count = count($args);
    for ($i = 0; $i < $count; $i++) {
        $arg = $args[$i];
        if (!str_starts_with($arg, '--')) {
            continue;
        }
        $eqPos = strpos($arg, '=');
        if ($eqPos !== false) {
            $k = substr($arg, 2, $eqPos - 2);
            $v = substr($arg, $eqPos + 1);
            $opts[$k] = $v;
        } else {
            $k = substr($arg, 2);
            if (($i + 1) < $count && !str_starts_with($args[$i + 1], '--')) {
                $opts[$k] = $args[$i + 1];
                $i++;
            } else {
                $opts[$k] = true;
            }
        }
    }
    return $opts;
}

/**
 * Derive an 8-hex-char non-secret key identifier from raw 32-byte key material.
 */
function boDeriveKeyId(string $rawKey): string
{
    return substr(hash('sha256', $rawKey), 0, 8);
}

/**
 * Resolve key file path from CLI option, BO_BACKUP_KEY_FILE env var, or default outside-webroot path.
 *
 * @param array<string, string|bool> $opts
 */
function boResolveKeyFilePath(array $opts, string $optName = 'key-file', bool $allowDefault = true): string
{
    if (isset($opts[$optName]) && is_string($opts[$optName]) && trim($opts[$optName]) !== '') {
        return trim($opts[$optName]);
    }
    if ($optName === 'key-file') {
        $envPath = getenv('BO_BACKUP_KEY_FILE');
        if (is_string($envPath) && trim($envPath) !== '') {
            return trim($envPath);
        }
        if ($allowDefault) {
            return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config_secrets' . DIRECTORY_SEPARATOR . 'backup_master.key';
        }
    }
    return '';
}

/**
 * Parse one or more 256-bit keys (64-hex chars) from a key file.
 * Supports:
 *   - Bare 64-hex-char line (primary key)
 *   - `KEY_NAME=<64-hex-chars>` lines (e.g. BACKUP_MASTER_KEY=... or KEY_OLD_1=...)
 *   - `#` comment lines and blank lines ignored.
 *
 * Returns list of ['key_id' => string, 'raw' => string, 'source' => string].
 * Primary (active) key is index 0.
 *
 * @return array<int, array{key_id: string, raw: string, source: string}>
 */
function boLoadKeysFromFile(string $path): array
{
    if ($path === '' || !is_file($path)) {
        throw new RuntimeException('Backup master key file not found.');
    }
    if (!is_readable($path)) {
        throw new RuntimeException('Backup master key file is not readable (check NTFS/POSIX ACL).');
    }

    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        throw new RuntimeException('Failed to read backup master key file.');
    }

    $keys = [];
    $seenIds = [];
    foreach ($lines as $rawLine) {
        $line = ltrim((string)$rawLine, "\xEF\xBB\xBF");
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $candidate = $line;
        $eqPos = strpos($line, '=');
        if ($eqPos !== false) {
            $candidate = trim(substr($line, $eqPos + 1), " \t\"'");
        }
        if (!preg_match('/^[A-Fa-f0-9]{64}$/', $candidate)) {
            throw new RuntimeException('Invalid key format in key file (expected 64 hex characters / 256-bit key).');
        }
        $rawKey = hex2bin($candidate);
        if (!is_string($rawKey) || strlen($rawKey) !== 32) {
            throw new RuntimeException('Failed to decode 256-bit binary key.');
        }
        $keyId = boDeriveKeyId($rawKey);
        if (!isset($seenIds[$keyId])) {
            $seenIds[$keyId] = true;
            $keys[] = [
                'key_id' => $keyId,
                'raw'    => $rawKey,
                'source' => basename($path),
            ];
        }
    }

    if (empty($keys)) {
        throw new RuntimeException('Backup master key file contains no valid 256-bit keys.');
    }

    return $keys;
}

/**
 * Load all candidate keys from primary key-file plus optional --keyring / BO_BACKUP_KEYRING.
 *
 * @param array<string, string|bool> $opts
 * @return array<string, array{key_id: string, raw: string, source: string}> Indexed by key_id
 */
function boLoadKeyring(array $opts, ?string $primaryPathOverride = null): array
{
    $paths = [];
    $primaryPath = $primaryPathOverride !== null ? $primaryPathOverride : boResolveKeyFilePath($opts, 'key-file', true);
    if ($primaryPath !== '' && is_file($primaryPath)) {
        $paths[] = $primaryPath;
    }

    $keyringArg = '';
    if (isset($opts['keyring']) && is_string($opts['keyring'])) {
        $keyringArg = trim($opts['keyring']);
    } else {
        $envRing = getenv('BO_BACKUP_KEYRING');
        if (is_string($envRing)) {
            $keyringArg = trim($envRing);
        }
    }
    if ($keyringArg !== '') {
        foreach (explode(',', $keyringArg) as $p) {
            $p = trim($p);
            if ($p !== '') {
                $paths[] = $p;
            }
        }
    }

    $byId = [];
    foreach (array_unique($paths) as $p) {
        foreach (boLoadKeysFromFile($p) as $k) {
            if (!isset($byId[$k['key_id']])) {
                $byId[$k['key_id']] = $k;
            }
        }
    }
    if (empty($byId)) {
        throw new RuntimeException('No readable 256-bit backup master key available.');
    }
    return $byId;
}

/**
 * Verify OpenSSL AES-256-GCM support on current PHP runtime.
 */
function boAssertAesGcmAvailable(): void
{
    if (!extension_loaded('openssl')) {
        throw new RuntimeException('PHP openssl extension is not loaded.');
    }
    $ciphers = array_map('strtolower', openssl_get_cipher_methods(true));
    if (!in_array(BO_GCM_CIPHER, $ciphers, true)) {
        throw new RuntimeException('OpenSSL cipher aes-256-gcm is not available in this PHP build.');
    }
}

/**
 * Derive a unique 12-byte chunk IV from base nonce + 64-bit unsigned counter (>= 1).
 * Counter 0 is reserved strictly for the header GMAC tag, so (key, iv) is never reused.
 */
function boDeriveChunkNonce(string $baseNonce, int $counter): string
{
    if (strlen($baseNonce) !== BO_GCM_NONCE_LEN) {
        throw new RuntimeException('Invalid base nonce length.');
    }
    if ($counter < 1) {
        throw new RuntimeException('Chunk counter must be >= 1.');
    }
    $ctrMask = "\x00\x00\x00\x00" . pack('J', $counter);
    return $baseNonce ^ $ctrMask;
}

/**
 * Read exact byte count from stream; throws on unexpected EOF.
 *
 * @param resource $fh
 */
function boReadExact($fh, int $length, string $label): string
{
    if ($length === 0) {
        return '';
    }
    $buf = '';
    while (strlen($buf) < $length) {
        $chunk = fread($fh, $length - strlen($buf));
        if ($chunk === false || $chunk === '') {
            throw new RuntimeException("Unexpected EOF while reading {$label}.");
        }
        $buf .= $chunk;
    }
    return $buf;
}

/**
 * Write all bytes to stream; throws on short write.
 *
 * @param resource $fh
 */
function boWriteAll($fh, string $data, string $label): void
{
    $total = strlen($data);
    $written = 0;
    while ($written < $total) {
        $n = fwrite($fh, substr($data, $written));
        if ($n === false || $n === 0) {
            throw new RuntimeException("Failed writing {$label}.");
        }
        $written += $n;
    }
}

/**
 * Read & parse binary header and AAD JSON from an open encrypted archive stream.
 * Leaves stream positioned at the first chunk byte.
 *
 * @param resource $inFh
 * @return array{version: int, base_nonce: string, header_tag: string, aad_len: int, aad_json: string, aad: array<string, mixed>, header_aad: string}
 */
function boReadArchiveHeader($inFh): array
{
    $fixed = boReadExact($inFh, BO_GCM_FIXED_HEADER_LEN, 'archive header');
    $magic = substr($fixed, 0, 7);
    if ($magic !== BO_GCM_MAGIC) {
        throw new RuntimeException('Invalid encrypted archive magic header (expected B1GCM01).');
    }
    $verUnpack = unpack('Cver', substr($fixed, 7, 1));
    $version = (int)($verUnpack['ver'] ?? 0);
    if ($version !== BO_GCM_VERSION) {
        throw new RuntimeException("Unsupported encrypted archive version: {$version}.");
    }
    $baseNonce = substr($fixed, 8, BO_GCM_NONCE_LEN);
    $headerTag = substr($fixed, 20, BO_GCM_TAG_LEN);
    $aadLenUnpack = unpack('nlen', substr($fixed, 36, 2));
    $aadLen = (int)($aadLenUnpack['len'] ?? 0);
    if ($aadLen < 2 || $aadLen > 16384) {
        throw new RuntimeException("Invalid archive AAD length: {$aadLen}.");
    }
    $aadJson = boReadExact($inFh, $aadLen, 'archive AAD');
    $aad = json_decode($aadJson, true);
    if (!is_array($aad) || !isset($aad['key_id']) || !is_string($aad['key_id'])) {
        throw new RuntimeException('Corrupted archive AAD JSON metadata.');
    }

    $headerAad = $magic . chr($version) . $baseNonce . pack('n', $aadLen) . $aadJson;

    return [
        'version'    => $version,
        'base_nonce' => $baseNonce,
        'header_tag' => $headerTag,
        'aad_len'    => $aadLen,
        'aad_json'   => $aadJson,
        'aad'        => $aad,
        'header_aad' => $headerAad,
    ];
}

/**
 * Encrypt plaintext file to AES-256-GCM B1GCM01 archive using streaming chunked AEAD.
 *
 * @return array<string, mixed>
 */
function boEncryptFile(
    string $inPath,
    string $outPath,
    string $rawKey,
    string $keyId,
    string $backupId = '',
    string $dbName = 'ql_datphongkhachsan',
    int $chunkSize = BO_GCM_DEFAULT_CHUNK_SIZE
): array {
    boAssertAesGcmAvailable();
    if (!is_file($inPath) || !is_readable($inPath)) {
        throw new RuntimeException("Input plaintext file not found or unreadable: {$inPath}");
    }
    if ($chunkSize < BO_GCM_MIN_CHUNK_SIZE || $chunkSize > BO_GCM_MAX_CHUNK_SIZE) {
        throw new RuntimeException('Chunk size out of allowed bounds (64 KiB .. 16 MiB).');
    }

    $plainBytes = filesize($inPath);
    if ($plainBytes === false || $plainBytes <= 0) {
        throw new RuntimeException('Input plaintext file is empty (0 bytes); refusing to encrypt empty backup.');
    }

    $plainSha256 = strtolower((string)hash_file('sha256', $inPath));
    if (strlen($plainSha256) !== 64) {
        throw new RuntimeException('Failed to compute SHA-256 of input plaintext file.');
    }

    $baseNonce = random_bytes(BO_GCM_NONCE_LEN);
    $aadMeta = [
        'v'            => BO_GCM_VERSION,
        'alg'          => 'AES-256-GCM',
        'mode'         => 'chunked',
        'chunk_size'   => $chunkSize,
        'key_id'       => $keyId,
        'backup_id'    => $backupId !== '' ? $backupId : basename($inPath),
        'db'           => $dbName,
        'plain_bytes'  => (int)$plainBytes,
        'plain_sha256' => $plainSha256,
        'created_at'   => date('c'),
    ];
    $aadJson = json_encode($aadMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($aadJson) || strlen($aadJson) > 16384) {
        throw new RuntimeException('Failed to serialize AAD metadata.');
    }

    $headerPrefix = BO_GCM_MAGIC . chr(BO_GCM_VERSION) . $baseNonce;
    $aadLenPacked = pack('n', strlen($aadJson));
    $headerAad    = $headerPrefix . $aadLenPacked . $aadJson;

    // Authenticate header metadata via GCM tag with counter=0 (baseNonce) over empty plaintext
    $headerTag = '';
    $hdrOk = openssl_encrypt('', BO_GCM_CIPHER, $rawKey, OPENSSL_RAW_DATA, $baseNonce, $headerTag, $headerAad, BO_GCM_TAG_LEN);
    if ($hdrOk === false || strlen($headerTag) !== BO_GCM_TAG_LEN) {
        throw new RuntimeException('OpenSSL AES-256-GCM header authentication failed.');
    }

    $outDir = dirname($outPath);
    if (!is_dir($outDir) && !@mkdir($outDir, 0700, true)) {
        throw new RuntimeException("Failed to create output directory: {$outDir}");
    }

    $tmpOut = $outPath . '.tmp.' . bin2hex(random_bytes(6));
    $inFh = @fopen($inPath, 'rb');
    if ($inFh === false) {
        throw new RuntimeException("Failed to open input file for reading: {$inPath}");
    }
    $outFh = @fopen($tmpOut, 'wb');
    if ($outFh === false) {
        fclose($inFh);
        throw new RuntimeException("Failed to create temporary encrypted output file.");
    }

    $chunksCount = 0;
    $bytesReadTotal = 0;
    try {
        boWriteAll($outFh, $headerPrefix . $headerTag . $aadLenPacked . $aadJson, 'header');

        while ($bytesReadTotal < $plainBytes) {
            $remaining = $plainBytes - $bytesReadTotal;
            $toRead = (int)min($chunkSize, $remaining);
            $plainChunk = boReadExact($inFh, $toRead, "plaintext chunk {$chunksCount}");
            $bytesReadTotal += strlen($plainChunk);
            $isFinal = ($bytesReadTotal === $plainBytes);

            $chunkNonce = boDeriveChunkNonce($baseNonce, $chunksCount + 1);
            $chunkAad   = $aadJson . '|c:' . $chunksCount . '|f:' . ($isFinal ? '1' : '0');
            $chunkTag   = '';
            $cipherChunk = openssl_encrypt(
                $plainChunk,
                BO_GCM_CIPHER,
                $rawKey,
                OPENSSL_RAW_DATA,
                $chunkNonce,
                $chunkTag,
                $chunkAad,
                BO_GCM_TAG_LEN
            );
            if (!is_string($cipherChunk) || strlen($chunkTag) !== BO_GCM_TAG_LEN) {
                throw new RuntimeException("OpenSSL AES-256-GCM encryption failed on chunk {$chunksCount}.");
            }

            boWriteAll($outFh, pack('N', strlen($cipherChunk)) . $chunkTag . $cipherChunk, "chunk {$chunksCount}");
            $chunksCount++;
        }

        fflush($outFh);
        fclose($outFh);
        $outFh = null;
        fclose($inFh);
        $inFh = null;

        if (is_file($outPath)) {
            @unlink($outPath);
        }
        if (!@rename($tmpOut, $outPath)) {
            throw new RuntimeException('Failed to finalize encrypted archive rename.');
        }
    } catch (Throwable $e) {
        if (is_resource($outFh)) {
            fclose($outFh);
        }
        if (is_resource($inFh)) {
            fclose($inFh);
        }
        if (is_file($tmpOut)) {
            @unlink($tmpOut);
        }
        throw $e;
    }

    $encBytes  = (int)(filesize($outPath) ?: 0);
    $encSha256 = strtolower((string)hash_file('sha256', $outPath));

    return [
        'ok'                => true,
        'action'            => 'encrypt',
        'algorithm'         => 'AES-256-GCM',
        'format_magic'      => BO_GCM_MAGIC,
        'format_version'    => BO_GCM_VERSION,
        'mode'              => 'chunked',
        'chunk_size_bytes'  => $chunkSize,
        'chunks_count'      => $chunksCount,
        'key_id'            => $keyId,
        'backup_id'         => $aadMeta['backup_id'],
        'database'          => $dbName,
        'plain_bytes'       => (int)$plainBytes,
        'plain_sha256'      => $plainSha256,
        'ciphertext_bytes'  => $encBytes,
        'ciphertext_sha256' => $encSha256,
        'output_file'       => $outPath,
    ];
}

/**
 * Stream-decrypt (and/or verify without writing output when $outPath === null) a B1GCM01 archive.
 * Verifies header GMAC tag, every chunk GCM tag, EOF finality, exact plaintext length, and SHA-256.
 *
 * @param array<string, array{key_id: string, raw: string, source: string}> $keyring
 * @return array<string, mixed>
 */
function boDecryptOrVerifyStream(string $encPath, ?string $outPath, array $keyring): array
{
    boAssertAesGcmAvailable();
    if (!is_file($encPath) || !is_readable($encPath)) {
        throw new RuntimeException("Encrypted archive not found or unreadable: {$encPath}");
    }
    $encSize = filesize($encPath);
    if ($encSize === false || $encSize < BO_GCM_FIXED_HEADER_LEN + 2) {
        throw new RuntimeException('Encrypted archive is truncated or too small.');
    }

    $inFh = @fopen($encPath, 'rb');
    if ($inFh === false) {
        throw new RuntimeException("Failed to open encrypted archive: {$encPath}");
    }

    $tmpOut = null;
    $outFh = null;
    try {
        $hdr = boReadArchiveHeader($inFh);
        $aad = $hdr['aad'];
        $targetKeyId = (string)$aad['key_id'];

        if (!isset($keyring[$targetKeyId])) {
            $avail = implode(',', array_keys($keyring));
            throw new RuntimeException("Key mismatch: archive key_id={$targetKeyId} not found in loaded keyring [{$avail}].");
        }
        $rawKey = $keyring[$targetKeyId]['raw'];

        // Verify header GMAC tag immediately before processing any ciphertext chunks
        $hdrCheck = openssl_decrypt(
            '',
            BO_GCM_CIPHER,
            $rawKey,
            OPENSSL_RAW_DATA,
            $hdr['base_nonce'],
            $hdr['header_tag'],
            $hdr['header_aad']
        );
        if ($hdrCheck === false) {
            throw new RuntimeException('AES-256-GCM authentication FAILED on archive header (tampered header/AAD or wrong key).');
        }

        if ($outPath !== null) {
            $outDir = dirname($outPath);
            if (!is_dir($outDir) && !@mkdir($outDir, 0700, true)) {
                throw new RuntimeException("Failed to create output directory: {$outDir}");
            }
            $tmpOut = $outPath . '.tmp.' . bin2hex(random_bytes(6));
            $outFh = @fopen($tmpOut, 'wb');
            if ($outFh === false) {
                throw new RuntimeException('Failed to create temporary decrypted output file.');
            }
        }

        $shaCtx = hash_init('sha256');
        $chunksVerified = 0;
        $plainBytesOut = 0;
        $sawFinalChunk = false;

        while (true) {
            $pos = ftell($inFh);
            if ($pos === false) {
                throw new RuntimeException('Failed reading stream position.');
            }
            if ($pos === $encSize) {
                break;
            }
            if ($pos > $encSize) {
                throw new RuntimeException('Archive framing error: read past EOF.');
            }

            $lenBytes = boReadExact($inFh, 4, "chunk {$chunksVerified} length");
            $lenUnpack = unpack('Nlen', $lenBytes);
            $ctLen = (int)($lenUnpack['len'] ?? 0);
            if ($ctLen <= 0 || $ctLen > BO_GCM_MAX_CHUNK_SIZE) {
                throw new RuntimeException("Invalid chunk ciphertext length ({$ctLen}) at chunk {$chunksVerified}.");
            }

            $chunkTag = boReadExact($inFh, BO_GCM_TAG_LEN, "chunk {$chunksVerified} GCM tag");
            $cipherChunk = boReadExact($inFh, $ctLen, "chunk {$chunksVerified} ciphertext");

            $afterPos = ftell($inFh);
            $isFinal = ($afterPos === $encSize);

            $chunkNonce = boDeriveChunkNonce($hdr['base_nonce'], $chunksVerified + 1);
            $chunkAad   = $hdr['aad_json'] . '|c:' . $chunksVerified . '|f:' . ($isFinal ? '1' : '0');

            $plainChunk = openssl_decrypt(
                $cipherChunk,
                BO_GCM_CIPHER,
                $rawKey,
                OPENSSL_RAW_DATA,
                $chunkNonce,
                $chunkTag,
                $chunkAad
            );
            if (!is_string($plainChunk)) {
                throw new RuntimeException("AES-256-GCM authentication FAILED on chunk {$chunksVerified} (ciphertext, tag, nonce, or EOF tampered).");
            }

            hash_update($shaCtx, $plainChunk);
            $plainBytesOut += strlen($plainChunk);
            if ($outFh !== null) {
                boWriteAll($outFh, $plainChunk, "decrypted chunk {$chunksVerified}");
            }
            if ($isFinal) {
                $sawFinalChunk = true;
            }
            $chunksVerified++;
        }

        if ($chunksVerified === 0 || !$sawFinalChunk) {
            throw new RuntimeException('Encrypted archive contains no verified final chunk (truncated archive).');
        }

        $decryptedSha256 = strtolower(hash_final($shaCtx));
        $expectedSha256  = isset($aad['plain_sha256']) ? strtolower((string)$aad['plain_sha256']) : '';
        $expectedBytes   = isset($aad['plain_bytes']) ? (int)$aad['plain_bytes'] : -1;

        if ($expectedSha256 !== '' && !hash_equals($expectedSha256, $decryptedSha256)) {
            throw new RuntimeException('Decrypted plaintext SHA-256 does not match authenticated AAD plain_sha256.');
        }
        if ($expectedBytes >= 0 && $expectedBytes !== $plainBytesOut) {
            throw new RuntimeException("Decrypted byte length ({$plainBytesOut}) does not match AAD plain_bytes ({$expectedBytes}).");
        }

        if ($outFh !== null) {
            fflush($outFh);
            fclose($outFh);
            $outFh = null;
            if (is_file($outPath)) {
                @unlink($outPath);
            }
            if (!@rename($tmpOut, $outPath)) {
                throw new RuntimeException('Failed to finalize decrypted output file.');
            }
        }
        fclose($inFh);
        $inFh = null;

        return [
            'ok'               => true,
            'algorithm'        => 'AES-256-GCM',
            'format_magic'     => BO_GCM_MAGIC,
            'format_version'   => $hdr['version'],
            'key_id'           => $targetKeyId,
            'backup_id'        => (string)($aad['backup_id'] ?? ''),
            'database'         => (string)($aad['db'] ?? ''),
            'chunks_verified'  => $chunksVerified,
            'plain_bytes'      => $plainBytesOut,
            'decrypted_sha256' => $decryptedSha256,
            'aad_plain_sha256' => $expectedSha256,
            'gcm_tag_verified' => true,
            'sha256_verified'  => true,
            'output_file'      => $outPath,
        ];
    } catch (Throwable $e) {
        if (is_resource($outFh)) {
            fclose($outFh);
        }
        if (is_resource($inFh)) {
            fclose($inFh);
        }
        if ($tmpOut !== null && is_file($tmpOut)) {
            @unlink($tmpOut);
        }
        throw $e;
    }
}

// ── CLI Dispatch ─────────────────────────────────────────────────────────────
$cmd = isset($argv[1]) ? strtolower(trim((string)$argv[1])) : '';
$opts = boParseCliOptions(array_slice($argv, 2));

if ($cmd === '' || $cmd === '--help' || $cmd === '-h' || $cmd === 'help') {
    boCryptoRespond([
        'ok'       => true,
        'tool'     => 'BookingOne AES-256-GCM Backup Crypto CLI',
        'version'  => BO_GCM_VERSION,
        'magic'    => BO_GCM_MAGIC,
        'commands' => [
            'encrypt'          => '--in <plain> --out <enc> [--key-file <path>] [--backup-id <id>] [--db <name>] [--chunk-size <bytes>]',
            'decrypt'          => '--in <enc> --out <plain> [--key-file <path>] [--keyring <p1,p2>]',
            'verify-roundtrip' => '--enc <enc> [--plain <orig>] [--key-file <path>] [--keyring <p1,p2>]',
            'rotate-key-check' => '--enc <enc> [--key-file <active>] [--old-key-file <old>] [--new-key-file <new>] [--reencrypt-out <out>]',
            'inspect'          => '--in <enc>',
            'key-id'           => '[--key-file <path>]',
        ],
    ], 0);
}

try {
    switch ($cmd) {
        case 'key-id': {
            $keyPath = boResolveKeyFilePath($opts, 'key-file', true);
            $keys = boLoadKeysFromFile($keyPath);
            boCryptoRespond([
                'ok'           => true,
                'action'       => 'key-id',
                'active_key_id'=> $keys[0]['key_id'],
                'keys_loaded'  => count($keys),
                'key_ids'      => array_column($keys, 'key_id'),
            ], 0);
            break;
        }

        case 'inspect': {
            $inPath = isset($opts['in']) && is_string($opts['in']) ? trim($opts['in']) : (isset($opts['enc']) && is_string($opts['enc']) ? trim($opts['enc']) : '');
            if ($inPath === '' || !is_file($inPath)) {
                throw new RuntimeException('Missing or unreadable --in <archive.sql.enc> path.');
            }
            $fh = @fopen($inPath, 'rb');
            if ($fh === false) {
                throw new RuntimeException('Failed to open encrypted archive.');
            }
            try {
                $hdr = boReadArchiveHeader($fh);
            } finally {
                fclose($fh);
            }
            boCryptoRespond([
                'ok'               => true,
                'action'           => 'inspect',
                'format_magic'     => BO_GCM_MAGIC,
                'format_version'   => $hdr['version'],
                'ciphertext_bytes' => (int)(filesize($inPath) ?: 0),
                'aad'              => $hdr['aad'],
            ], 0);
            break;
        }

        case 'encrypt': {
            $inPath  = isset($opts['in']) && is_string($opts['in']) ? trim($opts['in']) : '';
            $outPath = isset($opts['out']) && is_string($opts['out']) ? trim($opts['out']) : '';
            if ($inPath === '' || $outPath === '') {
                throw new RuntimeException('encrypt requires --in <plain_file> and --out <enc_file>.');
            }
            $keyPath = boResolveKeyFilePath($opts, 'key-file', true);
            $keys = boLoadKeysFromFile($keyPath);
            $active = $keys[0];
            $backupId = isset($opts['backup-id']) && is_string($opts['backup-id']) ? trim($opts['backup-id']) : '';
            $dbName = isset($opts['db']) && is_string($opts['db']) && trim($opts['db']) !== '' ? trim($opts['db']) : 'ql_datphongkhachsan';
            $chunkSize = isset($opts['chunk-size']) && is_string($opts['chunk-size']) ? (int)$opts['chunk-size'] : BO_GCM_DEFAULT_CHUNK_SIZE;

            $res = boEncryptFile($inPath, $outPath, $active['raw'], $active['key_id'], $backupId, $dbName, $chunkSize);
            boCryptoRespond($res, 0);
            break;
        }

        case 'decrypt': {
            $inPath  = isset($opts['in']) && is_string($opts['in']) ? trim($opts['in']) : (isset($opts['enc']) && is_string($opts['enc']) ? trim($opts['enc']) : '');
            $outPath = isset($opts['out']) && is_string($opts['out']) ? trim($opts['out']) : '';
            if ($inPath === '' || $outPath === '') {
                throw new RuntimeException('decrypt requires --in <enc_file> and --out <plain_file>.');
            }
            $keyring = boLoadKeyring($opts);
            $res = boDecryptOrVerifyStream($inPath, $outPath, $keyring);
            $res['action'] = 'decrypt';
            boCryptoRespond($res, 0);
            break;
        }

        case 'verify-roundtrip': {
            $encPath = isset($opts['enc']) && is_string($opts['enc']) ? trim($opts['enc']) : (isset($opts['in']) && is_string($opts['in']) ? trim($opts['in']) : '');
            $plainPath = isset($opts['plain']) && is_string($opts['plain']) ? trim($opts['plain']) : (isset($opts['orig']) && is_string($opts['orig']) ? trim($opts['orig']) : '');
            if ($encPath === '') {
                throw new RuntimeException('verify-roundtrip requires --enc <enc_file> (and optional --plain <orig_file>).');
            }
            $keyring = boLoadKeyring($opts);
            $res = boDecryptOrVerifyStream($encPath, null, $keyring);
            $res['action'] = 'verify-roundtrip';

            if ($plainPath !== '') {
                if (!is_file($plainPath) || !is_readable($plainPath)) {
                    throw new RuntimeException("Original plaintext file not found: {$plainPath}");
                }
                $origSha256 = strtolower((string)hash_file('sha256', $plainPath));
                $origBytes  = (int)(filesize($plainPath) ?: 0);
                $match = hash_equals($origSha256, (string)$res['decrypted_sha256']) && ($origBytes === (int)$res['plain_bytes']);
                $res['original_plain_bytes']  = $origBytes;
                $res['original_plain_sha256'] = $origSha256;
                $res['bit_for_bit_match']     = $match;
                if (!$match) {
                    $res['ok'] = false;
                    $res['error'] = 'Round-trip decrypted SHA-256/bytes mismatch against original plaintext.';
                    boCryptoRespond($res, 1);
                }
            } else {
                $res['bit_for_bit_match'] = (bool)$res['sha256_verified'];
            }
            boCryptoRespond($res, 0);
            break;
        }

        case 'rotate-key-check': {
            $encPath = isset($opts['enc']) && is_string($opts['enc']) ? trim($opts['enc']) : (isset($opts['in']) && is_string($opts['in']) ? trim($opts['in']) : '');
            if ($encPath === '' || !is_file($encPath)) {
                throw new RuntimeException('rotate-key-check requires --enc <enc_file>.');
            }

            $fh = @fopen($encPath, 'rb');
            if ($fh === false) {
                throw new RuntimeException('Failed to open encrypted archive.');
            }
            try {
                $hdr = boReadArchiveHeader($fh);
            } finally {
                fclose($fh);
            }
            $archiveKeyId = (string)$hdr['aad']['key_id'];

            $activePath = isset($opts['new-key-file']) && is_string($opts['new-key-file']) && trim($opts['new-key-file']) !== ''
                ? trim($opts['new-key-file'])
                : boResolveKeyFilePath($opts, 'key-file', true);
            $activeKeys = boLoadKeysFromFile($activePath);
            $activeKey = $activeKeys[0];

            $allRing = [];
            foreach ($activeKeys as $k) {
                $allRing[$k['key_id']] = $k;
            }
            if (isset($opts['old-key-file']) && is_string($opts['old-key-file']) && trim($opts['old-key-file']) !== '') {
                foreach (boLoadKeysFromFile(trim($opts['old-key-file'])) as $k) {
                    $allRing[$k['key_id']] = $k;
                }
            }
            if (isset($opts['key-file']) && is_string($opts['key-file']) && trim($opts['key-file']) !== '' && trim($opts['key-file']) !== $activePath) {
                foreach (boLoadKeysFromFile(trim($opts['key-file'])) as $k) {
                    $allRing[$k['key_id']] = $k;
                }
            }

            $matchesActive = hash_equals($archiveKeyId, $activeKey['key_id']);
            $decryptableWithLoadedKeys = isset($allRing[$archiveKeyId]);
            $streamVerified = false;
            if ($decryptableWithLoadedKeys) {
                $v = boDecryptOrVerifyStream($encPath, null, $allRing);
                $streamVerified = !empty($v['ok']);
            }

            $reencryptedInfo = null;
            if (isset($opts['reencrypt-out']) && is_string($opts['reencrypt-out']) && trim($opts['reencrypt-out']) !== '') {
                if (!$decryptableWithLoadedKeys) {
                    throw new RuntimeException("Cannot re-encrypt: archive key_id={$archiveKeyId} is not present in loaded keys.");
                }
                $reencOut = trim($opts['reencrypt-out']);
                $tmpPlain = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bo_rot_' . bin2hex(random_bytes(8)) . '.sql';
                try {
                    boDecryptOrVerifyStream($encPath, $tmpPlain, $allRing);
                    $encRes = boEncryptFile(
                        $tmpPlain,
                        $reencOut,
                        $activeKey['raw'],
                        $activeKey['key_id'],
                        (string)($hdr['aad']['backup_id'] ?? ''),
                        (string)($hdr['aad']['db'] ?? 'ql_datphongkhachsan'),
                        (int)($hdr['aad']['chunk_size'] ?? BO_GCM_DEFAULT_CHUNK_SIZE)
                    );
                    $verifyNew = boDecryptOrVerifyStream($reencOut, null, [$activeKey['key_id'] => $activeKey]);
                    $reencryptedInfo = [
                        'output_file'           => $reencOut,
                        'new_key_id'            => $activeKey['key_id'],
                        'ciphertext_sha256'     => $encRes['ciphertext_sha256'],
                        'plain_sha256'          => $encRes['plain_sha256'],
                        'new_archive_verified'  => !empty($verifyNew['ok']),
                    ];
                } finally {
                    if (is_file($tmpPlain)) {
                        @unlink($tmpPlain);
                    }
                }
            }

            boCryptoRespond([
                'ok'                           => true,
                'action'                       => 'rotate-key-check',
                'archive_key_id'               => $archiveKeyId,
                'active_key_id'                => $activeKey['key_id'],
                'matches_active_key'           => $matchesActive,
                'rotation_needed'              => !$matchesActive,
                'decryptable_with_loaded_keys' => $decryptableWithLoadedKeys,
                'archive_gcm_verified'         => $streamVerified,
                'reencrypted'                  => $reencryptedInfo,
            ], 0);
            break;
        }

        default:
            throw new RuntimeException("Unknown command '{$cmd}'. Use encrypt, decrypt, verify-roundtrip, rotate-key-check, inspect, or key-id.");
    }
} catch (Throwable $e) {
    boCryptoRespond([
        'ok'     => false,
        'action' => $cmd,
        'error'  => $e->getMessage(),
    ], 1);
}
