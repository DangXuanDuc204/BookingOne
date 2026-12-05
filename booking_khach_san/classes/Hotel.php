<?php
/**
 * classes/Hotel.php
 * Quản lý thông tin và kiểm tra tọa độ địa lý (Vi_Do, Kinh_Do) của khách sạn
 */

require_once __DIR__ . '/../includes/functions.php';

class Hotel
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Kiểm tra tọa độ vĩ độ [-90, 90] và kinh độ [-180, 180]
     */
    public static function validateCoordinates($viDo, $kinhDo): array
    {
        return validateHotelCoordinates($viDo, $kinhDo);
    }

    /**
     * Đối chiếu tọa độ với địa chỉ và tỉnh/thành của khách sạn
     */
    public static function verifyAddressAndCoordinates(?string $diaChi, ?string $tenTinhThanh, $viDo, $kinhDo): array
    {
        return verifyHotelAddressAndCoordinates($diaChi, $tenTinhThanh, $viDo, $kinhDo);
    }

    /**
     * Cập nhật tọa độ khách sạn (chỉ lưu khi tọa độ hợp lệ và đã xác minh địa chỉ)
     */
    public function updateCoordinates(int $hotelId, $viDo, $kinhDo, bool $requireAddressVerification = true): array
    {
        return updateHotelCoordinates($this->db, $hotelId, $viDo, $kinhDo, $requireAddressVerification);
    }
}
