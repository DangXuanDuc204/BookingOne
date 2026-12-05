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

    public function getConnection()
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
            die("Lỗi kết nối database: " . $e->getMessage());
        }
        return $this->conn;
    }
}
