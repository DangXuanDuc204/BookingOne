<?php
class Database
{
    public const BUSINESS_TIMEZONE       = 'Asia/Ho_Chi_Minh';
    public const BUSINESS_MYSQL_OFFSET   = '+07:00';

    private $host;
    private $db_name;
    private $username;
    private $password;
    private $charset;
    private $conn;

    public function __construct()
    {
        $this->host     = DB_HOST;
        $this->db_name  = DB_NAME;
        $this->username = DB_USER;
        $this->password = DB_PASS;
        $this->charset  = DB_CHARSET;
    }

    /**
     * Establish PDO connection to BookingOne MariaDB/MySQL.
     * [BC172 SEC-P2-01] Never leaks raw PDOException messages, DB host, or DB user to HTTP clients.
     *
     * @param bool $throwOnError When true, throws a sanitized RuntimeException instead of halting HTTP response.
     * @return PDO
     */
    public function getConnection(bool $throwOnError = false)
    {
        $this->conn = null;
        try {
            $dsn = "mysql:host={$this->host};dbname={$this->db_name};charset={$this->charset}";
            $this->conn = new PDO($dsn, $this->username, $this->password);
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $this->conn->exec("SET NAMES utf8mb4");
            $this->conn->exec("SET time_zone = '" . self::BUSINESS_MYSQL_OFFSET . "'");
        } catch (PDOException $e) {
            try {
                $errRef = 'DB-' . date('YmdHis') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
            } catch (Throwable $randErr) {
                $errRef = 'DB-' . date('YmdHis') . '-' . substr(md5(uniqid('', true)), 0, 6);
            }

            error_log("[BookingOne][Database][{$errRef}] Connection failed: " . $e->getMessage());

            if ($throwOnError || PHP_SAPI === 'cli') {
                throw new RuntimeException("Hệ thống tạm thời không thể kết nối cơ sở dữ liệu (Mã tham chiếu: {$errRef}).");
            }

            if (!headers_sent()) {
                http_response_code(503);
                header('Content-Type: text/html; charset=utf-8');
                header('Retry-After: 30');
            }
            echo '<!DOCTYPE html><html lang="vi"><head><meta charset="UTF-8"><title>Hệ thống tạm thời gián đoạn</title></head>'
                . '<body style="font-family:system-ui,-apple-system,sans-serif;max-width:560px;margin:64px auto;padding:24px;color:#1e293b;">'
                . '<h1 style="font-size:20px;margin:0 0 12px;color:#0f172a;">Hệ thống đang tạm thời gián đoạn</h1>'
                . '<p style="line-height:1.6;margin:0 0 12px;">Không thể kết nối tới cơ sở dữ liệu ở thời điểm hiện tại. Vui lòng thử lại sau ít phút.</p>'
                . '<p style="font-size:13px;color:#64748b;margin:0;">Mã tham chiếu sự cố: <strong>' . htmlspecialchars($errRef, ENT_QUOTES, 'UTF-8') . '</strong></p>'
                . '</body></html>';
            exit;
        }
        return $this->conn;
    }
}
