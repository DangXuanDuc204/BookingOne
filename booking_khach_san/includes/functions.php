<?php
/**
 * functions.php
 * Các hàm tiện ích dùng chung toàn dự án
 */

// ─── Thư mục gốc vật lý của project ────────────────────────────────────────
if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', rtrim(str_replace('\\', '/', dirname(__DIR__)), '/'));
}

// ─── Unified 4-State Capacity Fit Classifier (BC178 Frozen Contract) ─────────
if (is_file(__DIR__ . '/capacity-fit-functions.php')) {
    require_once __DIR__ . '/capacity-fit-functions.php';
}

// ─── Bảng map đường dẫn ảnh cũ → thư mục mới ───────────────────────────────
// Dùng để chuẩn hoá đường dẫn SQL lưu sai thư mục
const IMAGE_DIR_MAP = [
    'assets/images/hotels/'  => 'assets/images/properties/',
    'assets/images/hotel/'   => 'assets/images/properties/',
    'assets/images/banner/'  => 'assets/images/banners/',
    'assets/images/room/'    => 'assets/images/rooms/',
];

// ─── Ảnh mặc định theo type (BC177: 100% ảnh chụp thực tế, 0 đồ họa/SVG/placeholder) ──
const IMAGE_DEFAULTS = [
    'banner'   => 'assets/images/banners/hero-banner.jpg',
    'property' => 'assets/images/hotels/bc177_homestay_category_real.jpg',
    'room'     => 'assets/images/room_library/double_room.jpg',
];

// ─── Thư mục đích theo type ──────────────────────────────────────────────────
const IMAGE_TYPE_DIR = [
    'banner'   => 'assets/images/banners/',
    'property' => 'assets/images/properties/',
    'room'     => 'assets/images/rooms/',
];

// ────────────────────────────────────────────────────────────────────────────

/**
 * Escape HTML để tránh XSS
 */
function e(?string $str): string
{
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

/**
 * Danh mục đơn vị tiền tệ hiển thị cho khách du lịch trong nước & quốc tế (lưu trữ & đối soát gốc luôn là VND).
 */
function boCurrencyCatalog(): array
{
    return [
        'VND' => ['code' => 'VND', 'name' => 'Việt Nam Đồng',     'symbol' => 'VND', 'rate' => 1.0,     'decimals' => 0, 'prefix' => false],
        'USD' => ['code' => 'USD', 'name' => 'Đô la Mỹ',          'symbol' => '$',   'rate' => 25400.0, 'decimals' => 2, 'prefix' => true],
        'EUR' => ['code' => 'EUR', 'name' => 'Euro',              'symbol' => '€',   'rate' => 27500.0, 'decimals' => 2, 'prefix' => true],
        'GBP' => ['code' => 'GBP', 'name' => 'Bảng Anh',          'symbol' => '£',   'rate' => 32200.0, 'decimals' => 2, 'prefix' => true],
        'KRW' => ['code' => 'KRW', 'name' => 'Won Hàn Quốc',      'symbol' => '₩',   'rate' => 18.2,    'decimals' => 0, 'prefix' => true],
        'JPY' => ['code' => 'JPY', 'name' => 'Yên Nhật',          'symbol' => '¥',   'rate' => 166.0,   'decimals' => 0, 'prefix' => true],
        'CNY' => ['code' => 'CNY', 'name' => 'Nhân dân tệ',       'symbol' => 'CN¥', 'rate' => 3520.0,  'decimals' => 0, 'prefix' => true],
        'TWD' => ['code' => 'TWD', 'name' => 'Đô la Đài Loan',    'symbol' => 'NT$', 'rate' => 785.0,   'decimals' => 0, 'prefix' => true],
        'AUD' => ['code' => 'AUD', 'name' => 'Đô la Úc',          'symbol' => 'AU$', 'rate' => 16500.0, 'decimals' => 2, 'prefix' => true],
        'SGD' => ['code' => 'SGD', 'name' => 'Đô la Singapore',   'symbol' => 'S$',  'rate' => 18900.0, 'decimals' => 2, 'prefix' => true],
        'THB' => ['code' => 'THB', 'name' => 'Baht Thái Lan',     'symbol' => '฿',   'rate' => 735.0,   'decimals' => 0, 'prefix' => true],
        'MYR' => ['code' => 'MYR', 'name' => 'Ringgit Malaysia',  'symbol' => 'RM',  'rate' => 5720.0,  'decimals' => 2, 'prefix' => true],
        'CAD' => ['code' => 'CAD', 'name' => 'Đô la Canada',      'symbol' => 'CA$', 'rate' => 18100.0, 'decimals' => 2, 'prefix' => true],
        'CHF' => ['code' => 'CHF', 'name' => 'Franc Thụy Sĩ',     'symbol' => 'CHF', 'rate' => 28900.0, 'decimals' => 2, 'prefix' => false],
        'HKD' => ['code' => 'HKD', 'name' => 'Đô la Hồng Kông',   'symbol' => 'HK$', 'rate' => 3260.0,  'decimals' => 0, 'prefix' => true],
        'AED' => ['code' => 'AED', 'name' => 'Dirham UAE',        'symbol' => 'AED', 'rate' => 6915.0,  'decimals' => 2, 'prefix' => false],
    ];
}

/**
 * Tỷ giá tham chiếu hiển thị đa tiền tệ (lưu trữ & đối soát gốc luôn là VND).
 */
function boCurrencyRates(): array
{
    $rates = [];
    foreach (boCurrencyCatalog() as $code => $meta) {
        $rates[$code] = (float)$meta['rate'];
    }
    return $rates;
}

/**
 * Lấy đơn vị tiền tệ hiển thị hiện tại cho trang khách hàng (mặc định VND).
 * Khu vực /admin/ luôn cố định VND để bảo toàn kế toán & đối soát.
 */
function boGetDisplayCurrency(): string
{
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (stripos($script, '/admin/') !== false) {
        return 'VND';
    }
    $cur = strtoupper(trim((string)($_SESSION['currency'] ?? 'VND')));
    $catalog = boCurrencyCatalog();
    return isset($catalog[$cur]) ? $cur : 'VND';
}

/**
 * Định dạng giá tiền chuẩn hóa VND (mặc định) hoặc quy đổi hiển thị đa tiền tệ cho khách quốc tế.
 * Ví dụ: 1200000 → "1.200.000 VND" (hoặc "$47.24" khi chọn USD, "₩65,934" khi chọn KRW)
 */
function formatPrice($price, ?string $forceCurrency = null): string
{
    if ($price === null || $price === '') return '—';
    $amountVnd = (float)$price;
    $cur = $forceCurrency !== null ? strtoupper(trim($forceCurrency)) : boGetDisplayCurrency();
    $catalog = boCurrencyCatalog();
    if (!isset($catalog[$cur]) || $cur === 'VND') {
        return number_format($amountVnd, 0, ',', '.') . ' VND';
    }
    $meta = $catalog[$cur];
    $converted = $amountVnd / (float)$meta['rate'];
    $dec = (int)$meta['decimals'];
    $formatted = number_format($converted, $dec, '.', ',');
    return !empty($meta['prefix'])
        ? ($meta['symbol'] . $formatted)
        : ($formatted . ' ' . $meta['symbol']);
}

/**
 * Redirect đến URL và dừng script
 */
function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

/**
 * Tạo URL đầy đủ từ đường dẫn tương đối
 * Ví dụ: asset('assets/css/style.css') → BASE_URL . 'assets/css/style.css'
 */
function asset(string $path): string
{
    return rtrim(BASE_URL, '/') . '/' . ltrim($path, '/');
}

/**
 * Chuẩn hoá và trả về URL ảnh đúng thư mục thực tế.
 *
 * Xử lý:
 *  - Map đường dẫn cũ (hotels/ → properties/, banner/ → banners/, ...)
 *  - Nếu file tồn tại → trả về asset URL
 *  - Nếu không tồn tại → thử tìm chỉ theo tên file trong thư mục đúng type
 *  - Nếu vẫn không có → trả về ảnh default theo type
 *
 * @param string|null $path  Đường dẫn lưu trong DB
 * @param string      $type  'banner' | 'property' | 'room'
 */
function imageUrl(?string $path, string $type = 'property'): string
{
    $default = IMAGE_DEFAULTS[$type] ?? IMAGE_DEFAULTS['property'];

    if (empty($path)) {
        return asset($default);
    }

    // Chuẩn hoá dấu gạch chéo & chặn tuyệt đối URI data: (BC177: 100% ảnh chụp thực tế trên đĩa)
    $path = str_replace('\\', '/', trim($path));
    if (stripos($path, 'data:') === 0) {
        return asset($default);
    }

    // Bước 0: Nếu đường dẫn gốc tồn tại thực tế trên đĩa → trả về trực tiếp
    $directPhysical = ROOT_PATH . '/' . ltrim($path, '/');
    if (is_file($directPhysical)) {
        return asset(ltrim($path, '/'));
    }

    // Bước 1: Map thư mục cũ → thư mục mới
    foreach (IMAGE_DIR_MAP as $old => $new) {
        if (strpos($path, $old) === 0) {
            $path = $new . substr($path, strlen($old));
            break;
        }
    }

    // Bước 2: Kiểm tra file tồn tại theo đường dẫn đã map
    $physicalPath = ROOT_PATH . '/' . ltrim($path, '/');
    if (is_file($physicalPath)) {
        return asset($path);
    }

    // Bước 3: Thử tìm chỉ theo tên file trong thư mục đúng type
    $filename  = basename($path);
    $targetDir = IMAGE_TYPE_DIR[$type] ?? IMAGE_TYPE_DIR['property'];
    $tryPath   = $targetDir . $filename;
    $tryPhysical = ROOT_PATH . '/' . $tryPath;

    if (is_file($tryPhysical)) {
        return asset($tryPath);
    }

    // Bước 4: Trả về ảnh chụp thực tế mặc định
    return asset($default);
}

/**
 * Tìm ảnh phù hợp cho khách sạn dựa theo tên/slug/thành phố.
 * Ưu tiên: ảnh DB → ảnh local theo tên → ảnh theo thành phố → ảnh chụp thực tế mặc định (BC177)
 *
 * @param string|null $dbPath     Đường dẫn ảnh từ DB (ANH_KHACHSAN)
 * @param string      $tenKS      Tên khách sạn (dùng để tìm ảnh local)
 * @param string      $tinhThanh  Tên tỉnh/thành (fallback theo khu vực)
 * @param string      $loaiHinh   Loại hình (hotel/resort/villa...)
 */
function imageUrlKhachSan(?string $dbPath, string $tenKS = '', string $tinhThanh = '', string $loaiHinh = ''): string
{
    // Bước 1: Thử ảnh từ DB (trả trực tiếp nếu tệp thực sự tồn tại trên đĩa)
    if (!empty($dbPath)) {
        $normRel = ltrim(str_replace('\\', '/', trim((string)$dbPath)), '/');
        if ($normRel !== ''
            && stripos($normRel, 'data:') !== 0
            && is_file(ROOT_PATH . '/' . $normRel)
        ) {
            return asset($normRel);
        }
        $url = imageUrl($dbPath, 'property');
        if ($url !== asset(IMAGE_DEFAULTS['property']) && strpos($url, 'default-property') === false) {
            return $url;
        }
    }

    // Bước 2: Tìm ảnh local theo slug tên khách sạn
    $slug = _makeSlugKS($tenKS);
    $dir  = ROOT_PATH . '/assets/images/properties/';

    // Thử tên file khớp slug + _1.jpg
    $candidates = [
        $slug . '_1.jpg',
        $slug . '_hotel_1.jpg',
        $slug . '_1.png',
    ];
    foreach ($candidates as $f) {
        if (is_file($dir . $f)) {
            return asset('assets/images/properties/' . $f);
        }
    }

    // Bước 3: Không mượn ảnh của khách sạn khác theo từ khóa chung;
    // chỉ fallback theo tỉnh/thành đối với mô hình/danh mục không phải reference.
    if (strtolower(trim($loaiHinh)) !== 'reference' && strpos($tenKS, 'The Reverie') === false && strpos($tenKS, 'Four Seasons') === false) {
        $cityImg = _cityFallbackImage($tinhThanh);
        if ($cityImg && is_file($dir . $cityImg)) {
            return asset('assets/images/properties/' . $cityImg);
        }
    }

    return asset(IMAGE_DEFAULTS['property']);
}

/**
 * Tìm ảnh phù hợp cho điểm đến (TINH_THANH).
 */
function imageUrlDiemDen(?string $dbPath, string $tenTinh = ''): string
{
    // Bước 1: Thử ảnh DB
    if (!empty($dbPath)) {
        $normRel = ltrim(str_replace('\\', '/', trim((string)$dbPath)), '/');
        if ($normRel !== '' && is_file(ROOT_PATH . '/' . $normRel)) {
            return asset($normRel);
        }
        $url = imageUrl($dbPath, 'property');
        if ($url !== asset(IMAGE_DEFAULTS['property']) && strpos($url, 'default-property') === false) {
            return $url;
        }
    }

    // Bước 2: Tìm ảnh local theo tên tỉnh
    $cityImg = _cityFallbackImage($tenTinh);
    if ($cityImg && is_file(ROOT_PATH . '/assets/images/properties/' . $cityImg)) {
        return asset('assets/images/properties/' . $cityImg);
    }

    return asset(IMAGE_DEFAULTS['property']);
}

/**
 * Tìm ảnh phòng phù hợp theo tên phòng / khách sạn.
 */
function imageUrlPhong(?string $dbPath, string $tenPhong = '', string $tenKS = ''): string
{
    if (!empty($dbPath)) {
        $normRel = ltrim(str_replace('\\', '/', trim((string)$dbPath)), '/');
        if ($normRel !== ''
            && stripos($normRel, 'data:') !== 0
            && is_file(ROOT_PATH . '/' . $normRel)
        ) {
            return asset($normRel);
        }
        $url = imageUrl($dbPath, 'room');
        if ($url !== asset(IMAGE_DEFAULTS['room']) && strpos($url, 'default-room') === false) {
            return $url;
        }
    }

    $dir  = ROOT_PATH . '/assets/images/rooms/';
    $slug = _makeSlugKS($tenKS);

    // Chỉ khớp file ảnh riêng khi có tên khách sạn rõ ràng (không mượn ảnh của khách sạn khác theo từ khóa chung)
    if ($slug !== '') {
        $loaiSlug = _makeSlugKS($tenPhong);
        $candidates = [
            $slug . '_' . $loaiSlug . '.jpg',
            $slug . '_standard.jpg',
            $slug . '_superior.jpg',
            $slug . '_deluxe.jpg',
        ];
        foreach ($candidates as $f) {
            if (is_file($dir . $f)) {
                return asset('assets/images/rooms/' . $f);
            }
        }
    }

    return asset(IMAGE_DEFAULTS['room']);
}

// ── Private helpers ──────────────────────────────────────────────────────────

/** Chuyển tên khách sạn → slug đơn giản để tìm file */
function _makeSlugKS(string $name): string
{
    $name = mb_strtolower($name, 'UTF-8');
    // Bỏ dấu tiếng Việt
    $map = [
        'à'=>'a','á'=>'a','ả'=>'a','ã'=>'a','ạ'=>'a',
        'ă'=>'a','ắ'=>'a','ặ'=>'a','ằ'=>'a','ẳ'=>'a','ẵ'=>'a',
        'â'=>'a','ấ'=>'a','ầ'=>'a','ẩ'=>'a','ẫ'=>'a','ậ'=>'a',
        'è'=>'e','é'=>'e','ẻ'=>'e','ẽ'=>'e','ẹ'=>'e',
        'ê'=>'e','ế'=>'e','ề'=>'e','ể'=>'e','ễ'=>'e','ệ'=>'e',
        'ì'=>'i','í'=>'i','ỉ'=>'i','ĩ'=>'i','ị'=>'i',
        'ò'=>'o','ó'=>'o','ỏ'=>'o','õ'=>'o','ọ'=>'o',
        'ô'=>'o','ố'=>'o','ồ'=>'o','ổ'=>'o','ỗ'=>'o','ộ'=>'o',
        'ơ'=>'o','ớ'=>'o','ờ'=>'o','ở'=>'o','ỡ'=>'o','ợ'=>'o',
        'ù'=>'u','ú'=>'u','ủ'=>'u','ũ'=>'u','ụ'=>'u',
        'ư'=>'u','ứ'=>'u','ừ'=>'u','ử'=>'u','ữ'=>'u','ự'=>'u',
        'ỳ'=>'y','ý'=>'y','ỷ'=>'y','ỹ'=>'y','ỵ'=>'y',
        'đ'=>'d',
    ];
    $name = strtr($name, $map);
    $name = preg_replace('/[^a-z0-9\s_]/', '', $name);
    $name = preg_replace('/[\s]+/', '_', trim($name));
    return $name;
}

/** Trích từ khóa ngắn từ tên để tìm file ảnh */
function _extractKeywordsKS(string $text): array
{
    $text = _makeSlugKS($text);
    // Tách từ, lấy từ dài >= 4 ký tự
    $words = preg_split('/[_\s]+/', $text);
    $kws = [];
    foreach ($words as $w) {
        if (strlen($w) >= 4) $kws[] = $w;
    }
    return array_unique($kws);
}

/**
 * Trả về tên file ảnh fallback theo tên tỉnh/thành.
 * Map dựa trên ảnh thực tế có trong assets/images/properties/
 */
function _cityFallbackImage(string $tenTinh): string
{
    $t = mb_strtolower($tenTinh, 'UTF-8');
    // Hà Nội
    if (strpos($t, 'n') !== false && (strpos($t, 'h') !== false) && (strpos($t, 'i') !== false || strpos($t, 'oi') !== false)) {
        if (strpos($t, 'ha') !== false || strpos($t, 'hà') !== false) {
            return 'hanoi_hotel_1.jpg';
        }
    }
    if (strpos($t, 'hanoi') !== false || strpos($t, 'ha noi') !== false || strpos($t, 'hà nội') !== false) return 'hanoi_hotel_1.jpg';
    if (strpos($t, 'hcm') !== false || strpos($t, 'hồ chí minh') !== false || strpos($t, 'ho chi minh') !== false || strpos($t, 'sài gòn') !== false || strpos($t, 'saigon') !== false) return 'saigon_hotel_1.jpg';
    if (strpos($t, 'đà nẵng') !== false || strpos($t, 'da nang') !== false || strpos($t, 'danang') !== false) return 'danang_hotel_1.jpg';
    if (strpos($t, 'đà lạt') !== false || strpos($t, 'da lat') !== false || strpos($t, 'dalat') !== false) return 'ngu_hanh_son_garden_hotel_1.jpg';
    if (strpos($t, 'nha trang') !== false) return 'my_khe_ocean_hotel_1.jpg';
    if (strpos($t, 'phú quốc') !== false || strpos($t, 'phu quoc') !== false) return 'saigon_riverside_boutique_hotel_1.jpg';
    if (strpos($t, 'vũng tàu') !== false || strpos($t, 'vung tau') !== false) return 'ben_thanh_avenue_hotel_1.jpg';
    if (strpos($t, 'hội an') !== false || strpos($t, 'hoi an') !== false) return 'old_quarter_lantern_hotel_1.jpg';
    if (strpos($t, 'huế') !== false || strpos($t, 'hue') !== false) return 'hanoi_heritage_boutique_hotel_1.jpg';
    if (strpos($t, 'hải phòng') !== false || strpos($t, 'hai phong') !== false) return 'west_lake_emerald_hotel_1.jpg';
    if (strpos($t, 'cần thơ') !== false || strpos($t, 'can tho') !== false) return 'thao_dien_garden_hotel_1.jpg';
    return '';
}

function dateVN(?string $date): string
{
    if (empty($date)) return '';
    $ts = strtotime($date);
    if ($ts === false) return $date;
    return date('d/m/Y', $ts);
}

/**
 * Tính số đêm giữa ngày nhận phòng và ngày trả phòng
 * Trả về 0 nếu dữ liệu không hợp lệ
 */
function calculateNights(string $checkin, string $checkout): int
{
    $in  = strtotime($checkin);
    $out = strtotime($checkout);
    if ($in === false || $out === false || $out <= $in) return 0;
    return (int)(($out - $in) / 86400);
}

/**
 * Kiểm tra request hiện tại có phải POST không
 */
function isPost(): bool
{
    return $_SERVER['REQUEST_METHOD'] === 'POST';
}

/**
 * Tạo mã đặt phòng ngẫu nhiên
 * Ví dụ: BK-20260507-A3F9
 */
function generateBookingCode(): string
{
    $date   = date('Ymd');
    $random = strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
    return 'BK-' . $date . '-' . $random;
}

/**
 * Kiểm tra tính hợp lệ của tọa độ khách sạn:
 *  - Cho phép cả hai cùng NULL (chưa có tọa độ xác thực).
 *  - Không cho phép chỉ có 1 trong 2 trường (Vi_Do hoặc Kinh_Do bị thiếu).
 *  - Không cho phép chuỗi rỗng, ký tự chữ, boolean, mảng, NaN/INF.
 *  - Vĩ độ (Vi_Do) bắt buộc trong khoảng [-90, 90].
 *  - Kinh độ (Kinh_Do) bắt buộc trong khoảng [-180, 180].
 *
 * @param mixed $viDo
 * @param mixed $kinhDo
 * @return array [
 *   'valid'   => bool,
 *   'is_null' => bool,
 *   'vi_do'   => float|null,
 *   'kinh_do' => float|null,
 *   'reason'  => string,
 *   'message' => string,
 * ]
 */
function validateHotelCoordinates($viDo, $kinhDo): array
{
    if ($viDo === null && $kinhDo === null) {
        return [
            'valid'   => true,
            'is_null' => true,
            'vi_do'   => null,
            'kinh_do' => null,
            'reason'  => 'null_allowed',
            'message' => 'Tọa độ đang để trống (NULL).',
        ];
    }

    if ($viDo === null || $kinhDo === null) {
        return [
            'valid'   => false,
            'is_null' => false,
            'vi_do'   => null,
            'kinh_do' => null,
            'reason'  => 'partial_null',
            'message' => 'Phải cung cấp đầy đủ cả Vĩ độ (Vi_Do) và Kinh độ (Kinh_Do) hoặc để NULL cả hai.',
        ];
    }

    if (is_bool($viDo) || is_bool($kinhDo) || is_array($viDo) || is_array($kinhDo) || is_object($viDo) || is_object($kinhDo)) {
        return [
            'valid'   => false,
            'is_null' => false,
            'vi_do'   => null,
            'kinh_do' => null,
            'reason'  => 'invalid_type',
            'message' => 'Kiểu dữ liệu tọa độ không hợp lệ.',
        ];
    }

    $strLat = trim((string)$viDo);
    $strLng = trim((string)$kinhDo);

    if ($strLat === '' || $strLng === '') {
        return [
            'valid'   => false,
            'is_null' => false,
            'vi_do'   => null,
            'kinh_do' => null,
            'reason'  => 'empty_string',
            'message' => 'Tọa độ không được là chuỗi rỗng.',
        ];
    }

    $numRegex = '/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/';
    if (!preg_match($numRegex, $strLat) || !preg_match($numRegex, $strLng)) {
        return [
            'valid'   => false,
            'is_null' => false,
            'vi_do'   => null,
            'kinh_do' => null,
            'reason'  => 'non_numeric',
            'message' => 'Vĩ độ và Kinh độ phải là số thực hợp lệ.',
        ];
    }

    $lat = (float)$strLat;
    $lng = (float)$strLng;

    if (!is_finite($lat) || !is_finite($lng)) {
        return [
            'valid'   => false,
            'is_null' => false,
            'vi_do'   => null,
            'kinh_do' => null,
            'reason'  => 'non_finite',
            'message' => 'Giá trị tọa độ không hợp lệ.',
        ];
    }

    if ($lat < -90.0 || $lat > 90.0) {
        return [
            'valid'   => false,
            'is_null' => false,
            'vi_do'   => null,
            'kinh_do' => null,
            'reason'  => 'lat_out_of_range',
            'message' => 'Vĩ độ (Vi_Do = ' . $strLat . ') nằm ngoài phạm vi hợp lệ [-90, 90].',
        ];
    }

    if ($lng < -180.0 || $lng > 180.0) {
        return [
            'valid'   => false,
            'is_null' => false,
            'vi_do'   => null,
            'kinh_do' => null,
            'reason'  => 'lng_out_of_range',
            'message' => 'Kinh độ (Kinh_Do = ' . $strLng . ') nằm ngoài phạm vi hợp lệ [-180, 180].',
        ];
    }

    return [
        'valid'   => true,
        'is_null' => false,
        'vi_do'   => round($lat, 7),
        'kinh_do' => round($lng, 7),
        'reason'  => 'ok',
        'message' => 'Tọa độ hợp lệ trong khoảng [-90, 90] và [-180, 180].',
    ];
}

/**
 * Đối chiếu tọa độ với địa chỉ và tỉnh/thành của khách sạn.
 *  - Kiểm tra địa chỉ có cụ thể để xác minh vị trí không (không chấp nhận địa chỉ chung chung chỉ có tên Quận/Phường/Thành phố).
 *  - Kiểm tra tọa độ có nằm trong phạm vi địa lý của tỉnh/thành phố của khách sạn hay không.
 */
function verifyHotelAddressAndCoordinates(?string $diaChi, ?string $tenTinhThanh, $viDo, $kinhDo): array
{
    $coordCheck = validateHotelCoordinates($viDo, $kinhDo);
    if (!$coordCheck['valid'] || $coordCheck['is_null']) {
        return [
            'verified'         => false,
            'coord_valid'      => $coordCheck['valid'],
            'is_null'          => $coordCheck['is_null'],
            'address_specific' => false,
            'region_matched'   => false,
            'reason'           => $coordCheck['is_null'] ? 'null_coordinates' : $coordCheck['reason'],
            'message'          => $coordCheck['message'],
        ];
    }

    $lat = (float)$coordCheck['vi_do'];
    $lng = (float)$coordCheck['kinh_do'];
    $addr = trim((string)$diaChi);
    $city = mb_strtolower(trim((string)$tenTinhThanh), 'UTF-8');

    // Kiểm tra địa chỉ có số nhà / vị trí cụ thể hay chỉ là địa chỉ mô phỏng chung chung (Quận, Phường, Tên đường không số)
    $hasHouseNumber = (bool)preg_match('/^\d+[A-Za-z0-9\/\-]*\s+\S+/u', $addr)
        || (bool)preg_match('/(?:số|so|lô|lo|km)\s*\d+/iu', $addr);

    // Khung tọa độ (bounding box) của các tỉnh/thành phố trong hệ thống
    $cityBounds = [
        'hồ chí minh' => ['min_lat' => 10.35, 'max_lat' => 11.16, 'min_lng' => 106.35, 'max_lng' => 107.05],
        'hà nội'      => ['min_lat' => 20.55, 'max_lat' => 21.40, 'min_lng' => 105.28, 'max_lng' => 106.05],
        'đà nẵng'     => ['min_lat' => 15.90, 'max_lat' => 16.25, 'min_lng' => 107.90, 'max_lng' => 108.35],
        'đà lạt'      => ['min_lat' => 11.80, 'max_lat' => 12.05, 'min_lng' => 108.30, 'max_lng' => 108.60],
        'nha trang'   => ['min_lat' => 12.10, 'max_lat' => 12.40, 'min_lng' => 109.05, 'max_lng' => 109.30],
        'phú quốc'    => ['min_lat' => 9.90,  'max_lat' => 10.45, 'min_lng' => 103.80, 'max_lng' => 104.15],
        'vũng tàu'    => ['min_lat' => 10.30, 'max_lat' => 10.50, 'min_lng' => 107.00, 'max_lng' => 107.25],
    ];

    $regionMatched = true;
    foreach ($cityBounds as $cityKey => $box) {
        if (mb_strpos($city, $cityKey) !== false || mb_strpos(mb_strtolower($addr, 'UTF-8'), $cityKey) !== false) {
            if ($lat < $box['min_lat'] || $lat > $box['max_lat'] || $lng < $box['min_lng'] || $lng > $box['max_lng']) {
                $regionMatched = false;
            }
            break;
        }
    }

    if (!$regionMatched) {
        return [
            'verified'         => false,
            'coord_valid'      => true,
            'is_null'          => false,
            'address_specific' => $hasHouseNumber,
            'region_matched'   => false,
            'reason'           => 'address_region_mismatch',
            'message'          => 'Tọa độ (' . $lat . ', ' . $lng . ') không khớp với khu vực địa chỉ "' . $addr . ' (' . $tenTinhThanh . ')".',
        ];
    }

    if (!$hasHouseNumber) {
        return [
            'verified'         => false,
            'coord_valid'      => true,
            'is_null'          => false,
            'address_specific' => false,
            'region_matched'   => true,
            'reason'           => 'unverifiable_generic_address',
            'message'          => 'Địa chỉ "' . $addr . '" là địa chỉ mô phỏng/chung chung (thiếu số nhà cụ thể), không thể xác minh vị trí chính xác để gán tọa độ.',
        ];
    }

    return [
        'verified'         => true,
        'coord_valid'      => true,
        'is_null'          => false,
        'address_specific' => true,
        'region_matched'   => true,
        'vi_do'            => $coordCheck['vi_do'],
        'kinh_do'          => $coordCheck['kinh_do'],
        'reason'           => 'ok',
        'message'          => 'Tọa độ hợp lệ và khớp với khu vực địa chỉ khách sạn.',
    ];
}

/**
 * Cập nhật tọa độ khách sạn vào bảng KHACHSAN sau khi kiểm tra hợp lệ.
 *
 * @param PDO   $db
 * @param int   $hotelId
 * @param mixed $viDo
 * @param mixed $kinhDo
 * @param bool  $requireAddressVerification  Bắt buộc đối chiếu với địa chỉ khách sạn trước khi lưu
 * @return array ['success' => bool, 'reason' => string, 'message' => string]
 */
function updateHotelCoordinates(
    PDO $db,
    int $hotelId,
    $viDo,
    $kinhDo,
    bool $requireAddressVerification = true
): array {
    if ($hotelId <= 0) {
        return ['success' => false, 'reason' => 'invalid_hotel_id', 'message' => 'Mã khách sạn không hợp lệ.'];
    }

    $coordCheck = validateHotelCoordinates($viDo, $kinhDo);
    if (!$coordCheck['valid']) {
        return [
            'success' => false,
            'reason'  => $coordCheck['reason'],
            'message' => $coordCheck['message'],
        ];
    }

    try {
        $stmt = $db->prepare("
            SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, tt.Ten_Tinh_Thanh
            FROM   KHACHSAN k
            LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
            WHERE  k.Ma_Khach_San = :id
            LIMIT  1
        ");
        $stmt->execute([':id' => $hotelId]);
        $hotel = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$hotel) {
            return ['success' => false, 'reason' => 'not_found', 'message' => 'Không tìm thấy khách sạn.'];
        }

        if (!$coordCheck['is_null'] && $requireAddressVerification) {
            $verify = verifyHotelAddressAndCoordinates(
                $hotel['Dia_Chi'] ?? '',
                $hotel['Ten_Tinh_Thanh'] ?? '',
                $viDo,
                $kinhDo
            );
            if (!$verify['verified']) {
                return [
                    'success' => false,
                    'reason'  => $verify['reason'],
                    'message' => $verify['message'],
                ];
            }
        }

        $upd = $db->prepare("
            UPDATE KHACHSAN
            SET Vi_Do   = :lat,
                Kinh_Do = :lng
            WHERE Ma_Khach_San = :id
        ");
        $upd->execute([
            ':lat' => $coordCheck['is_null'] ? null : (string)$coordCheck['vi_do'],
            ':lng' => $coordCheck['is_null'] ? null : (string)$coordCheck['kinh_do'],
            ':id'  => $hotelId,
        ]);

        return [
            'success' => true,
            'reason'  => 'ok',
            'vi_do'   => $coordCheck['vi_do'],
            'kinh_do' => $coordCheck['kinh_do'],
            'message' => 'Cập nhật tọa độ khách sạn thành công.',
        ];
    } catch (Exception $e) {
        return [
            'success' => false,
            'reason'  => 'db_rejected',
            'message' => 'Database từ chối lưu tọa độ: ' . $e->getMessage(),
        ];
    }
}

/**
 * Đăng ký thông tin đối tác và khách sạn mới kèm vị trí trên bản đồ.
 *
 * Quy tắc:
 *  - Kiểm tra tọa độ bằng validateHotelCoordinates() và verifyHotelAddressAndCoordinates().
 *  - Không bỏ qua ràng buộc MySQL (Trigger kiểm tra [-90, 90] và [-180, 180]).
 *  - Khách sạn đăng ký mới luôn được lưu với Trang_Thai = 'pending' (chờ duyệt),
 *    tuyệt đối KHÔNG coi là khách sạn đã xác thực ('active') trên website.
 *  - Nếu vị trí chưa được đối tác xác nhận hoặc địa chỉ chưa đủ cụ thể (thiếu số nhà),
 *    hệ thống đánh dấu rõ trạng thái vị trí "CHƯA XÁC MINH - Chờ duyệt".
 */
function registerPartnerHotelWithLocation(PDO $db, array $input): array
{
    $name            = trim((string)($input['partner_name']  ?? ''));
    $email           = trim((string)($input['partner_email'] ?? ''));
    $phone           = trim((string)($input['partner_phone'] ?? ''));
    $hotelName       = trim((string)($input['hotel_name']    ?? ''));
    $cityInput       = trim((string)($input['city']          ?? ''));
    $address         = trim((string)($input['address']       ?? ''));
    $numRooms        = max(0, (int)($input['num_rooms']      ?? 0));
    $note            = trim((string)($input['note']          ?? ''));
    $rawViDo         = isset($input['vi_do'])   ? trim((string)$input['vi_do'])   : '';
    $rawKinhDo       = isset($input['kinh_do']) ? trim((string)$input['kinh_do']) : '';
    $confirmLocation = !empty($input['confirm_location']);
    $locationSource  = trim((string)($input['location_source'] ?? ''));

    $errors = [];
    if ($name === '')  $errors[] = 'Vui lòng nhập họ và tên người liên hệ.';
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email liên hệ không hợp lệ.';
    if ($phone === '') $errors[] = 'Vui lòng nhập số điện thoại.';
    if ($hotelName === '') $errors[] = 'Vui lòng nhập tên khách sạn.';
    if ($cityInput === '') $errors[] = 'Vui lòng chọn tỉnh/thành phố.';
    if ($address === '')   $errors[] = 'Vui lòng nhập hoặc chọn địa chỉ khách sạn trên bản đồ.';

    // 1. Kiểm tra tọa độ qua hàm PHP đã xây dựng
    $viDoArg   = ($rawViDo === '' && $rawKinhDo === '') ? null : ($rawViDo === '' ? null : $rawViDo);
    $kinhDoArg = ($rawViDo === '' && $rawKinhDo === '') ? null : ($rawKinhDo === '' ? null : $rawKinhDo);

    $coordCheck = validateHotelCoordinates($viDoArg, $kinhDoArg);
    if (!$coordCheck['valid']) {
        $errors[] = $coordCheck['message'];
    }

    // 2. Xác định tỉnh/thành trong bảng TINH_THANH
    $tinhRow = null;
    if ($cityInput !== '') {
        $stmtTinh = $db->query("SELECT Ma_Tinh_Thanh, Ten_Tinh_Thanh FROM TINH_THANH WHERE Trang_Thai = 'active' ORDER BY Ma_Tinh_Thanh");
        $allTinh  = $stmtTinh->fetchAll(PDO::FETCH_ASSOC);
        $cityNorm = _makeSlugKS($cityInput);
        foreach ($allTinh as $t) {
            if (is_numeric($cityInput) && (int)$cityInput === (int)$t['Ma_Tinh_Thanh']) {
                $tinhRow = $t;
                break;
            }
            $tSlug = _makeSlugKS($t['Ten_Tinh_Thanh']);
            if ($cityNorm === $tSlug || strpos($tSlug, $cityNorm) !== false || strpos($cityNorm, $tSlug) !== false) {
                $tinhRow = $t;
                break;
            }
            if ((strpos($cityNorm, 'hcm') !== false || strpos($cityNorm, 'sai_gon') !== false) && strpos($tSlug, 'ho_chi_minh') !== false) {
                $tinhRow = $t;
                break;
            }
        }
        if (!$tinhRow) {
            $errors[] = 'Tỉnh/Thành phố "' . $cityInput . '" không có trong danh mục hỗ trợ.';
        }
    }

    // 3. Đối chiếu tọa độ với địa chỉ và tỉnh/thành phố
    $locationVerificationStatus = 'missing_coordinates_pending';
    $locationStatusLabel        = 'Chưa có tọa độ – Chờ xác minh & duyệt';
    $viDoToSave                 = null;
    $kinhDoToSave               = null;

    if (empty($errors) && $tinhRow && !$coordCheck['is_null']) {
        $addrVerify = verifyHotelAddressAndCoordinates(
            $address,
            $tinhRow['Ten_Tinh_Thanh'],
            $coordCheck['vi_do'],
            $coordCheck['kinh_do']
        );

        if (!$addrVerify['region_matched']) {
            // Tọa độ nằm lệch khỏi khu vực Tỉnh/Thành phố đã chọn -> chặn lưu
            $errors[] = $addrVerify['message'];
        } else {
            $viDoToSave   = (string)$coordCheck['vi_do'];
            $kinhDoToSave = (string)$coordCheck['kinh_do'];

            if ($addrVerify['verified'] && $confirmLocation) {
                $locationVerificationStatus = 'partner_confirmed_pending_review';
                $locationStatusLabel        = 'Đã ghim & đối tác xác nhận tọa độ – Chờ Admin duyệt thực tế';
            } elseif (!$addrVerify['address_specific']) {
                $locationVerificationStatus = 'unverified_generic_address_pending';
                $locationStatusLabel        = 'Địa chỉ chưa có số nhà cụ thể – Vị trí đánh dấu CHỜ DUYỆT (chưa xác thực)';
            } else {
                $locationVerificationStatus = 'unconfirmed_by_partner_pending';
                $locationStatusLabel        = 'Đối tác chưa tích xác nhận vị trí – Đánh dấu CHỜ DUYỆT (chưa xác thực)';
            }
        }
    }

    if (!empty($errors)) {
        return [
            'success' => false,
            'errors'  => $errors,
            'reason'  => !$coordCheck['valid'] ? $coordCheck['reason'] : 'validation_failed',
        ];
    }

    // 4. Lưu vào MySQL trong Transaction (NGUOIDUNG -> DOITAC -> KHACHSAN với Trang_Thai = 'pending')
    try {
        $db->beginTransaction();

        // Tìm hoặc tạo user đối tác trong NGUOIDUNG
        $userId = isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] > 0 ? (int)$_SESSION['user_id'] : 0;
        if ($userId <= 0) {
            $stmtU = $db->prepare("SELECT Ma_Nguoi_Dung FROM NGUOIDUNG WHERE Email = :email LIMIT 1");
            $stmtU->execute([':email' => $email]);
            $userId = (int)($stmtU->fetchColumn() ?: 0);
        }
        if ($userId <= 0) {
            $insU = $db->prepare("
                INSERT INTO NGUOIDUNG (Ho_Ten, Email, So_Dien_Thoai, Mat_Khau_Hash, Vai_Tro, Trang_Thai)
                VALUES (:ten, :email, :phone, :pw, 'hotel_admin', 'active')
            ");
            $insU->execute([
                ':ten'   => $name,
                ':email' => $email,
                ':phone' => $phone,
                ':pw'    => password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT),
            ]);
            $userId = (int)$db->lastInsertId();
        }

        // Tạo bản ghi DOITAC với Trang_Thai = 'inactive' (chờ duyệt)
        $ghiChuDoiTac = trim(sprintf(
            "[ĐĂNG KÝ HỢP TÁC - CHỜ DUYỆT] SĐT: %s | Số phòng dự kiến: %d | Nguồn vị trí: %s | Trạng thái vị trí: %s (%s)%s",
            $phone,
            $numRooms,
            $locationSource !== '' ? $locationSource : 'manual',
            $locationVerificationStatus,
            $locationStatusLabel,
            $note !== '' ? ' | Ghi chú: ' . $note : ''
        ));

        $insDT = $db->prepare("
            INSERT INTO DOITAC (Ma_Nguoi_Dung, Ten_Doi_Tac, Ten_Cong_Ty, Dia_Chi, Ghi_Chu, Trang_Thai)
            VALUES (:uid, :ten_dt, :cong_ty, :dia_chi, :ghi_chu, 'inactive')
        ");
        $insDT->execute([
            ':uid'     => $userId,
            ':ten_dt'  => $name,
            ':cong_ty' => $hotelName,
            ':dia_chi' => $address,
            ':ghi_chu' => $ghiChuDoiTac,
        ]);
        $maDoiTac = (int)$db->lastInsertId();

        // Tạo bản ghi KHACHSAN với Trang_Thai = 'pending' (chờ duyệt, KHÔNG hiển thị như KS đã xác thực)
        $baseSlug = str_replace('_', '-', _makeSlugKS($hotelName));
        if ($baseSlug === '') {
            $baseSlug = 'khach-san-doi-tac';
        }
        $uniqueSlug = $baseSlug . '-pending-' . strtolower(substr(bin2hex(random_bytes(3)), 0, 6));

        $moTaChiTiet = trim(($note !== '' ? $note . "\n" : '') . '[' . $locationStatusLabel . ']');

        $insKS = $db->prepare("
            INSERT INTO KHACHSAN (
                Ma_Doi_Tac, Ma_Tinh_Thanh, Ten_Khach_San, Slug, Dia_Chi,
                Mo_Ta_Ngan, Mo_Ta_Chi_Tiet, Loai_Hinh, So_Sao,
                Vi_Do, Kinh_Do, Trang_Thai, Noi_Bat
            ) VALUES (
                :ma_dt, :ma_tinh, :ten_ks, :slug, :dia_chi,
                :mo_ta_ngan, :mo_ta_ct, 'Khách sạn', 3,
                :vi_do, :kinh_do, 'pending', 0
            )
        ");
        $insKS->execute([
            ':ma_dt'      => $maDoiTac,
            ':ma_tinh'    => (int)$tinhRow['Ma_Tinh_Thanh'],
            ':ten_ks'     => $hotelName,
            ':slug'       => $uniqueSlug,
            ':dia_chi'    => $address,
            ':mo_ta_ngan' => 'Khách sạn đối tác đăng ký mới (Đang chờ kiểm duyệt & xác minh vị trí).',
            ':mo_ta_ct'   => $moTaChiTiet,
            ':vi_do'      => $viDoToSave,
            ':kinh_do'    => $kinhDoToSave,
        ]);
        $maKhachSan = (int)$db->lastInsertId();

        $db->commit();

        return [
            'success'                    => true,
            'hotel_id'                   => $maKhachSan,
            'partner_id'                 => $maDoiTac,
            'hotel_name'                 => $hotelName,
            'city_name'                  => $tinhRow['Ten_Tinh_Thanh'],
            'address'                    => $address,
            'vi_do'                      => $viDoToSave,
            'kinh_do'                    => $kinhDoToSave,
            'hotel_status'               => 'pending',
            'partner_status'             => 'inactive',
            'location_verification_code' => $locationVerificationStatus,
            'location_status_label'      => $locationStatusLabel,
        ];
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        return [
            'success' => false,
            'errors'  => ['Lỗi lưu dữ liệu đăng ký đối tác: ' . $e->getMessage()],
            'reason'  => 'db_error',
        ];
    }
}

/**
 * Xử lý, kiểm tra tính hợp lệ và đồng bộ tọa độ điểm đến do khách hàng chọn trên bản đồ.
 *
 * Hỗ trợ:
 *  - Đọc tham số từ URL GET/POST ('dest_lat', 'dest_lng', 'dest_place', 'dest_source').
 *  - Kiểm tra vĩ độ [-90, 90] và kinh độ [-180, 180] thông qua validateHotelCoordinates().
 *  - Từ chối rõ ràng tọa độ sai định dạng, vượt giới hạn hoặc thiếu 1 chiều tọa độ.
 *  - Cho phép xóa vị trí đã chọn khi truyền 'clear_dest=1'.
 *  - Đồng bộ vào $_SESSION['customer_destination'] để giữ vị trí xuyên suốt phiên tìm kiếm.
 *
 * @param array $params      Thường là $_GET hoặc $_REQUEST
 * @param bool  $useSession  Có đồng bộ / khôi phục từ $_SESSION['customer_destination'] hay không
 * @return array [
 *   'has_destination' => bool,
 *   'valid'           => bool,
 *   'is_null'         => bool,
 *   'dest_lat'        => float|null,
 *   'dest_lng'        => float|null,
 *   'dest_place'      => string,
 *   'dest_source'     => string,
 *   'error_reason'    => string,
 *   'error_message'   => string,
 * ]
 */
function resolveCustomerDestination(array $params, bool $useSession = true): array
{
    if (!empty($params['clear_dest'])) {
        if ($useSession && isset($_SESSION['customer_destination'])) {
            unset($_SESSION['customer_destination']);
        }
        return [
            'has_destination' => false,
            'valid'           => true,
            'is_null'         => true,
            'dest_lat'        => null,
            'dest_lng'        => null,
            'dest_place'      => '',
            'dest_source'     => '',
            'error_reason'    => 'cleared',
            'error_message'   => '',
        ];
    }

    $hasLatKey   = array_key_exists('dest_lat', $params);
    $hasLngKey   = array_key_exists('dest_lng', $params);
    $rawLat      = $hasLatKey ? trim((string)$params['dest_lat']) : '';
    $rawLng      = $hasLngKey ? trim((string)$params['dest_lng']) : '';
    $rawPlace    = isset($params['dest_place']) ? trim((string)$params['dest_place']) : '';
    $rawSource   = isset($params['dest_source']) ? trim((string)$params['dest_source']) : '';
    $landmarkId  = isset($params['landmark_id']) && is_numeric($params['landmark_id']) ? max(0, (int)$params['landmark_id']) : 0;
    $landmarkSlug = isset($params['landmark_slug']) && is_scalar($params['landmark_slug']) ? trim((string)$params['landmark_slug']) : '';

    // Nếu trên URL có truyền ít nhất 1 giá trị khác rỗng cho dest_lat hoặc dest_lng
    if ($rawLat !== '' || $rawLng !== '') {
        $latArg = $rawLat === '' ? null : $rawLat;
        $lngArg = $rawLng === '' ? null : $rawLng;
        $check  = validateHotelCoordinates($latArg, $lngArg);

        if (!$check['valid']) {
            return [
                'has_destination' => false,
                'valid'           => false,
                'is_null'         => false,
                'dest_lat'        => null,
                'dest_lng'        => null,
                'dest_place'      => $rawPlace,
                'dest_source'     => $rawSource,
                'landmark_id'     => $landmarkId,
                'landmark_slug'   => $landmarkSlug,
                'error_reason'    => $check['reason'],
                'error_message'   => 'Tọa độ điểm đến không hợp lệ: ' . $check['message'],
            ];
        }

        $placeLabel = $rawPlace !== ''
            ? $rawPlace
            : sprintf('Vị trí đã chọn (%.6f, %.6f)', (float)$check['vi_do'], (float)$check['kinh_do']);
        $sourceLabel = $rawSource !== '' ? $rawSource : 'url_param';

        $destData = [
            'has_destination' => true,
            'valid'           => true,
            'is_null'         => false,
            'dest_lat'        => (float)$check['vi_do'],
            'dest_lng'        => (float)$check['kinh_do'],
            'dest_place'      => $placeLabel,
            'dest_source'     => $sourceLabel,
            'landmark_id'     => $landmarkId,
            'landmark_slug'   => $landmarkSlug,
            'error_reason'    => 'ok',
            'error_message'   => '',
        ];

        return $destData;
    }

    // Không ghim/lưu giữ vị trí cũ qua $_SESSION khi chuyển trang hoặc tải lại mà URL không truyền dest_lat/dest_lng
    if ($useSession && isset($_SESSION['customer_destination'])) {
        unset($_SESSION['customer_destination']);
    }

    return [
        'has_destination' => false,
        'valid'           => true,
        'is_null'         => true,
        'dest_lat'        => null,
        'dest_lng'        => null,
        'dest_place'      => '',
        'dest_source'     => '',
        'landmark_id'     => $landmarkId,
        'landmark_slug'   => $landmarkSlug,
        'error_reason'    => 'null_allowed',
        'error_message'   => '',
    ];
}

/**
 * Bổ sung các tham số tọa độ điểm đến hợp lệ vào mảng query params để giữ tọa độ khi chuyển trang.
 */
function appendDestinationParamsToArray(array $queryParams, ?array $destState): array
{
    if (!empty($destState) && !empty($destState['has_destination']) && !empty($destState['valid'])) {
        $queryParams['dest_lat']   = (string)$destState['dest_lat'];
        $queryParams['dest_lng']   = (string)$destState['dest_lng'];
        if (!empty($destState['dest_place'])) {
            $queryParams['dest_place'] = (string)$destState['dest_place'];
        }
        if (!empty($destState['dest_source'])) {
            $queryParams['dest_source'] = (string)$destState['dest_source'];
        }
        if (!empty($destState['landmark_id'])) {
            $queryParams['landmark_id'] = (int)$destState['landmark_id'];
        }
        if (!empty($destState['landmark_slug'])) {
            $queryParams['landmark_slug'] = (string)$destState['landmark_slug'];
        }
    }
    return $queryParams;
}

/**
 * Tính khoảng cách địa lý Haversine trực tiếp trong PHP thuần bằng `boGeoHaversineKm()`
 * (R = 6371.0 km), giữ nguyên cấu trúc kết quả tương thích hoàn toàn với contract cũ
 * mà không cần khởi chạy tiến trình Python bên ngoài.
 */
function callPythonHaversineModule(array $payload): array
{
    $mode = strtolower(trim((string)($payload['mode'] ?? 'list')));
    $precisionRaw = array_key_exists('so_chu_so_thap_phan', $payload) ? $payload['so_chu_so_thap_phan'] : 2;
    $precision = ($precisionRaw === null) ? null : max(0, (int)$precisionRaw);

    $rawDestLat = array_key_exists('vi_do_diem_den', $payload)
        ? $payload['vi_do_diem_den']
        : ($payload['dest_lat'] ?? null);
    $rawDestLng = array_key_exists('kinh_do_diem_den', $payload)
        ? $payload['kinh_do_diem_den']
        : ($payload['dest_lng'] ?? null);

    $checkDest = validateHotelCoordinates($rawDestLat, $rawDestLng);
    if (!$checkDest['valid'] || $checkDest['is_null']) {
        $errCode = $checkDest['is_null'] ? 'null_coordinates' : (string)$checkDest['reason'];
        return [
            'hop_le'              => false,
            'valid'               => false,
            'diem_den'            => null,
            'danh_sach_hop_le'    => [],
            'danh_sach_bo_qua'    => [],
            'tong_so_khach_san'   => 0,
            'so_khach_san_hop_le' => 0,
            'so_khach_san_bo_qua' => 0,
            'ma_loi'              => 'destination_' . $errCode,
            'thong_bao'           => 'Tọa độ điểm đến không hợp lệ: ' . (string)$checkDest['message'],
        ];
    }

    $destLat = (float)$checkDest['vi_do'];
    $destLng = (float)$checkDest['kinh_do'];

    $computeSingle = static function ($hLatRaw, $hLngRaw) use ($destLat, $destLng, $precision): array {
        $checkHotel = validateHotelCoordinates($hLatRaw, $hLngRaw);
        if (!$checkHotel['valid'] || $checkHotel['is_null']) {
            $errCode = $checkHotel['is_null'] ? 'null_coordinates' : (string)$checkHotel['reason'];
            return [
                'hop_le'         => false,
                'valid'          => false,
                'khoang_cach_km' => null,
                'distance_km'    => null,
                'don_vi'         => 'km',
                'trung_vi_tri'   => false,
                'diem_den'       => ['vi_do' => $destLat, 'kinh_do' => $destLng],
                'khach_san'      => null,
                'ma_loi'         => 'hotel_' . $errCode,
                'thong_bao'      => 'Tọa độ khách sạn không hợp lệ: ' . (string)$checkHotel['message'],
            ];
        }

        $hLat = (float)$checkHotel['vi_do'];
        $hLng = (float)$checkHotel['kinh_do'];
        $sameLocation = (abs($destLat - $hLat) <= 1e-9 && abs($destLng - $hLng) <= 1e-9);
        $distKm = $sameLocation ? 0.0 : boGeoHaversineKm($destLat, $destLng, $hLat, $hLng);
        if ($precision !== null) {
            $distKm = round($distKm, $precision);
        }

        return [
            'hop_le'         => true,
            'valid'          => true,
            'khoang_cach_km' => $distKm,
            'distance_km'    => $distKm,
            'don_vi'         => 'km',
            'trung_vi_tri'   => $sameLocation,
            'diem_den'       => ['vi_do' => $destLat, 'kinh_do' => $destLng],
            'khach_san'      => ['vi_do' => $hLat, 'kinh_do' => $hLng],
            'ma_loi'         => 'ok',
            'thong_bao'      => $sameLocation
                ? 'Hai vị trí trùng nhau (khoảng cách = 0.0 km).'
                : 'Tính khoảng cách Haversine thành công.',
        ];
    };

    if ($mode === 'single') {
        $hLatRaw = array_key_exists('vi_do_khach_san', $payload)
            ? $payload['vi_do_khach_san']
            : ($payload['Vi_Do'] ?? null);
        $hLngRaw = array_key_exists('kinh_do_khach_san', $payload)
            ? $payload['kinh_do_khach_san']
            : ($payload['Kinh_Do'] ?? null);
        return $computeSingle($hLatRaw, $hLngRaw);
    }

    $maxRadius = $payload['ban_kinh_toi_da_km'] ?? null;
    if ($maxRadius !== null) {
        if (is_bool($maxRadius) || !is_numeric($maxRadius) || (float)$maxRadius < 0.0) {
            return [
                'hop_le'              => false,
                'valid'               => false,
                'diem_den'            => ['vi_do' => $destLat, 'kinh_do' => $destLng],
                'danh_sach_hop_le'    => [],
                'danh_sach_bo_qua'    => [],
                'tong_so_khach_san'   => 0,
                'so_khach_san_hop_le' => 0,
                'so_khach_san_bo_qua' => 0,
                'ma_loi'              => 'invalid_max_radius',
                'thong_bao'           => 'Bán kính tối đa (ban_kinh_toi_da_km) phải là số không âm.',
            ];
        }
        $maxRadius = (float)$maxRadius;
    }

    $hotelsList = $payload['danh_sach_khach_san'] ?? [];
    if (!is_array($hotelsList)) {
        return [
            'hop_le'              => false,
            'valid'               => false,
            'diem_den'            => ['vi_do' => $destLat, 'kinh_do' => $destLng],
            'danh_sach_hop_le'    => [],
            'danh_sach_bo_qua'    => [],
            'tong_so_khach_san'   => 0,
            'so_khach_san_hop_le' => 0,
            'so_khach_san_bo_qua' => 0,
            'ma_loi'              => 'invalid_hotel_list',
            'thong_bao'           => 'Danh sách khách sạn phải là một mảng bản ghi.',
        ];
    }

    $validHotels   = [];
    $skippedHotels = [];
    $totalCount    = 0;
    $latKeys       = ['Vi_Do', 'vi_do', 'lat', 'latitude'];
    $lngKeys       = ['Kinh_Do', 'kinh_do', 'lng', 'lon', 'longitude'];

    foreach ($hotelsList as $idx => $item) {
        $totalCount++;
        if (!is_array($item)) {
            $skippedHotels[] = [
                'index'        => $idx,
                'du_lieu_goc'  => $item,
                'ma_loi'       => 'invalid_record_type',
                'ly_do_bo_qua' => 'Phần tử không phải là kiểu mảng/object.',
            ];
            continue;
        }

        $hLatRaw = null;
        foreach ($latKeys as $k) {
            if (array_key_exists($k, $item)) {
                $hLatRaw = $item[$k];
                break;
            }
        }
        $hLngRaw = null;
        foreach ($lngKeys as $k) {
            if (array_key_exists($k, $item)) {
                $hLngRaw = $item[$k];
                break;
            }
        }

        $detail = $computeSingle($hLatRaw, $hLngRaw);
        if (empty($detail['hop_le'])) {
            $skippedCopy = $item;
            $skippedCopy['khoang_cach_km'] = null;
            $skippedCopy['ma_loi_toa_do']  = $detail['ma_loi'];
            $skippedCopy['ly_do_bo_qua']   = $detail['thong_bao'];
            $skippedHotels[] = $skippedCopy;
            continue;
        }

        $distKm = (float)$detail['khoang_cach_km'];
        if ($maxRadius !== null && $distKm > $maxRadius) {
            $skippedCopy = $item;
            $skippedCopy['khoang_cach_km'] = $distKm;
            $skippedCopy['ma_loi_toa_do']  = 'exceeded_max_radius';
            $skippedCopy['ly_do_bo_qua']   = sprintf('Khoảng cách (%s km) vượt quá bán kính tối đa (%s km).', $distKm, $maxRadius);
            $skippedHotels[] = $skippedCopy;
            continue;
        }

        $enriched = $item;
        $enriched['vi_do_hop_le']       = $detail['khach_san']['vi_do'];
        $enriched['kinh_do_hop_le']     = $detail['khach_san']['kinh_do'];
        $enriched['khoang_cach_km']     = $distKm;
        $enriched['distance_km']        = $distKm;
        $enriched['don_vi_khoang_cach'] = 'km';
        $enriched['trung_vi_tri']       = $detail['trung_vi_tri'];
        $validHotels[] = $enriched;
    }

    usort($validHotels, static function (array $a, array $b): int {
        $cmp = ((float)$a['khoang_cach_km']) <=> ((float)$b['khoang_cach_km']);
        if ($cmp !== 0) {
            return $cmp;
        }
        $idA = (int)($a['Ma_Khach_San'] ?? $a['ma_khach_san'] ?? $a['id'] ?? 0);
        $idB = (int)($b['Ma_Khach_San'] ?? $b['ma_khach_san'] ?? $b['id'] ?? 0);
        return $idA <=> $idB;
    });

    foreach ($validHotels as $rankIdx => &$vh) {
        $vh['thu_hang_khoang_cach'] = $rankIdx + 1;
    }
    unset($vh);

    return [
        'hop_le'              => true,
        'valid'               => true,
        'diem_den'            => ['vi_do' => $destLat, 'kinh_do' => $destLng],
        'danh_sach_hop_le'    => $validHotels,
        'danh_sach_bo_qua'    => $skippedHotels,
        'tong_so_khach_san'   => $totalCount,
        'so_khach_san_hop_le' => count($validHotels),
        'so_khach_san_bo_qua' => count($skippedHotels),
        'ma_loi'              => 'ok',
        'thong_bao'           => sprintf(
            'Đã tính khoảng cách thành công cho %d/%d khách sạn (bỏ qua %d khách sạn thiếu hoặc sai tọa độ).',
            count($validHotels),
            $totalCount,
            count($skippedHotels)
        ),
    ];
}

/**
 * Tính khoảng cách từ điểm đến của khách hàng (dest_lat, dest_lng) tới danh sách khách sạn
 * bằng cách gọi trực tiếp `BookingOne_AI/src/tinh_khoang_cach.py`, gắn thông tin khoảng cách
 * vào từng khách sạn và hỗ trợ sắp xếp khách sạn từ gần nhất đến xa nhất.
 *
 * Quy tắc:
 *  - Tái sử dụng 100% module `BookingOne_AI/src/tinh_khoang_cach.py`.
 *  - Nếu khách sạn thiếu tọa độ (Vi_Do/Kinh_Do là NULL hoặc không hợp lệ), gắn rõ
 *    `Nhan_Khoang_Cach = 'Chưa có thông tin khoảng cách'`, tuyệt đối không tự tạo số km giả.
 *  - Nếu khách hàng chưa chọn điểm đến (hoặc tọa độ điểm đến không hợp lệ), không tính số km giả.
 *  - Khi $sortByDistanceAsc = true và có điểm đến hợp lệ, các khách sạn có tọa độ hợp lệ được
 *    sắp xếp tăng dần từ gần nhất đến xa nhất (theo kết quả của module Python), các khách sạn
 *    thiếu tọa độ được xếp ở cuối danh sách.
 *
 * @param array      $hotels             Danh sách khách sạn từ MySQL
 * @param array|null $destState          Kết quả từ resolveCustomerDestination()
 * @param bool       $sortByDistanceAsc  Có sắp xếp tăng dần theo khoảng cách hay không
 * @param int        $precision          Số chữ số thập phân làm tròn km (mặc định 2)
 * @return array Danh sách khách sạn đã gắn thông tin khoảng cách (và đã sắp xếp nếu yêu cầu)
 */
/**
 * Tính khoảng cách đường bộ thực tế qua Google Routes API (computeRouteMatrix) khi có GOOGLE_MAPS_API_KEY hợp lệ.
 * Nếu chưa cấu hình API key, tuyệt đối không giả lập khoảng cách đường bộ và trả về trạng thái fallback Haversine.
 */
function calculateGoogleRoutesDistances(
    float $destLat,
    float $destLng,
    array $validHotels,
    ?string $apiKeyOverride = null,
    ?callable $httpTransport = null
): array {
    $apiKey = $apiKeyOverride !== null
        ? trim($apiKeyOverride)
        : (defined('GOOGLE_MAPS_API_KEY') ? trim((string)GOOGLE_MAPS_API_KEY) : '');

    if ($apiKey === '') {
        return ['ok' => false, 'reason' => 'missing_api_key', 'distances' => []];
    }
    if (empty($validHotels)) {
        return ['ok' => false, 'reason' => 'empty_hotels', 'distances' => []];
    }

    $batch = array_slice(array_values($validHotels), 0, 25);
    $destinations = [];
    foreach ($batch as $h) {
        $destinations[] = [
            'waypoint' => [
                'location' => [
                    'latLng' => [
                        'latitude'  => (float)$h['Vi_Do'],
                        'longitude' => (float)$h['Kinh_Do'],
                    ],
                ],
            ],
        ];
    }

    $payload = json_encode([
        'origins' => [[
            'waypoint' => [
                'location' => [
                    'latLng' => [
                        'latitude'  => $destLat,
                        'longitude' => $destLng,
                    ],
                ],
            ],
        ]],
        'destinations' => $destinations,
        'travelMode'   => 'DRIVE',
    ], JSON_UNESCAPED_UNICODE);

    $httpCode = 0;
    $rawResp  = false;
    $errMsg   = '';

    if ($httpTransport !== null) {
        $tRes     = $httpTransport('https://routes.googleapis.com/distanceMatrix/v2:computeRouteMatrix', $payload, $apiKey);
        $httpCode = (int)($tRes['http_code'] ?? 0);
        $rawResp  = $tRes['body'] ?? false;
        $errMsg   = (string)($tRes['error'] ?? '');
    } elseif (function_exists('curl_init')) {
        $ch = curl_init('https://routes.googleapis.com/distanceMatrix/v2:computeRouteMatrix');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'X-Goog-Api-Key: ' . $apiKey,
                'X-Goog-FieldMask: originIndex,destinationIndex,status,condition,distanceMeters,duration',
            ],
        ]);
        $rawResp  = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errMsg   = (string)curl_error($ch);
        curl_close($ch);
    } else {
        return ['ok' => false, 'reason' => 'curl_missing', 'distances' => []];
    }

    if ($rawResp === false || $httpCode < 200 || $httpCode >= 300) {
        return ['ok' => false, 'reason' => 'api_error', 'http_code' => $httpCode, 'message' => $errMsg, 'distances' => []];
    }

    $rows = json_decode((string)$rawResp, true);
    if (!is_array($rows)) {
        return ['ok' => false, 'reason' => 'invalid_json', 'distances' => []];
    }

    $distances = [];
    foreach ($rows as $entry) {
        if (!is_array($entry) || !isset($entry['destinationIndex'])) {
            continue;
        }
        $dIdx = (int)$entry['destinationIndex'];
        if (!isset($batch[$dIdx])) {
            continue;
        }
        $rowIdx    = (int)$batch[$dIdx]['_row_idx'];
        $condition = (string)($entry['condition'] ?? '');
        if ($condition !== 'ROUTE_EXISTS' || !isset($entry['distanceMeters'])) {
            $distances[$rowIdx] = ['ok' => false, 'reason' => 'no_route'];
            continue;
        }
        $km = round(((float)$entry['distanceMeters']) / 1000.0, 2);
        $durSec = isset($entry['duration']) ? (int)rtrim((string)$entry['duration'], 's') : null;
        $distances[$rowIdx] = [
            'ok'               => true,
            'km'               => $km,
            'duration_minutes' => $durSec !== null ? (int)max(1, round($durSec / 60)) : null,
        ];
    }

    return ['ok' => true, 'reason' => 'ok', 'distances' => $distances];
}

function attachAndSortHotelsByDistance(
    array $hotels,
    ?array $destState,
    bool $sortByDistanceAsc = false,
    int $precision = 2,
    array $options = []
): array {
    if (empty($hotels)) {
        return [];
    }

    $hasValidDest = !empty($destState) && !empty($destState['has_destination']) && !empty($destState['valid']);

    // Trường hợp khách hàng CHƯA chọn điểm đến hoặc tọa độ điểm đến sai
    if (!$hasValidDest) {
        foreach ($hotels as &$h) {
            $h['Khoang_Cach_Km']            = null;
            $h['Khoang_Cach_Duong_Thang_Km']= null;
            $h['Khoang_Cach_Duong_Bo_Km']   = null;
            $h['Thoi_Gian_Di_Chuyen_Phut']  = null;
            $h['Thu_Hang_Khoang_Cach']      = null;
            if ((int)($h['Toa_Do_Uoc_Luong'] ?? 0) === 1) {
                $h['Trang_Thai_Khoang_Cach'] = 'estimated_centroid';
                $h['Nhan_Khoang_Cach']       = 'Vị trí ước lượng theo khu vực';
                $h['Ghi_Chu_Khoang_Cach']    = 'Tọa độ ước lượng theo khu vực — không dùng để tính khoảng cách chính xác.';
                continue;
            }
            $coordCheck = validateHotelCoordinates($h['Vi_Do'] ?? null, $h['Kinh_Do'] ?? null);
            if ($coordCheck['is_null'] || !$coordCheck['valid']) {
                $h['Trang_Thai_Khoang_Cach'] = 'missing_hotel_coordinates';
                $h['Nhan_Khoang_Cach']       = 'Chưa có thông tin khoảng cách';
                $h['Ghi_Chu_Khoang_Cach']    = 'Khách sạn chưa cập nhật tọa độ xác thực.';
            } else {
                $h['Trang_Thai_Khoang_Cach'] = 'no_destination_selected';
                $h['Nhan_Khoang_Cach']       = 'Chưa chọn điểm đến để tính khoảng cách';
                $h['Ghi_Chu_Khoang_Cach']    = 'Chọn điểm đến trên bản đồ để xem khoảng cách đường chim bay.';
            }
        }
        unset($h);
        return $hotels;
    }

    // [BC180 WP8-G1] Bảo vệ tập trung: loại trừ toàn bộ khách sạn có Toa_Do_Uoc_Luong === 1
    // TRƯỚC khi gửi sang Python Haversine hoặc Google Routes / sắp xếp gần nhất
    $minimalHotels    = [];
    $estimatedIndices = [];
    foreach ($hotels as $idx => $h) {
        if ((int)($h['Toa_Do_Uoc_Luong'] ?? 0) === 1) {
            $estimatedIndices[$idx] = true;
            continue;
        }
        $minimalHotels[] = [
            '_row_idx'     => $idx,
            'Ma_Khach_San' => (int)($h['Ma_Khach_San'] ?? ($idx + 1)),
            'Vi_Do'        => $h['Vi_Do'] ?? null,
            'Kinh_Do'      => $h['Kinh_Do'] ?? null,
        ];
    }

    if (empty($minimalHotels)) {
        foreach ($hotels as $idx => &$h) {
            $h['Khoang_Cach_Km']            = null;
            $h['Khoang_Cach_Duong_Bo_Km']   = null;
            $h['Khoang_Cach_Duong_Thang_Km']= null;
            $h['Thoi_Gian_Di_Chuyen_Phut']  = null;
            $h['Loai_Khoang_Cach']          = null;
            $h['Nhan_Loai_Khoang_Cach']     = null;
            $h['Thu_Hang_Khoang_Cach']      = null;
            if (isset($estimatedIndices[$idx])) {
                $h['Trang_Thai_Khoang_Cach'] = 'estimated_centroid';
                $h['Nhan_Khoang_Cach']       = 'Vị trí ước lượng theo khu vực';
                $h['Ghi_Chu_Khoang_Cach']    = 'Tọa độ ước lượng theo khu vực — không dùng để lọc bán kính hoặc sắp xếp khoảng cách.';
            } else {
                $h['Trang_Thai_Khoang_Cach'] = 'missing_hotel_coordinates';
                $h['Nhan_Khoang_Cach']       = 'Chưa có thông tin khoảng cách';
                $h['Ghi_Chu_Khoang_Cach']    = 'Khách sạn chưa có tọa độ xác thực';
            }
        }
        unset($h);
        return $hotels;
    }

    $pyResult = callPythonHaversineModule([
        'mode'                 => 'list',
        'vi_do_diem_den'       => $destState['dest_lat'],
        'kinh_do_diem_den'     => $destState['dest_lng'],
        'danh_sach_khach_san'  => $minimalHotels,
        'so_chu_so_thap_phan' => $precision,
    ]);

    if (empty($pyResult['hop_le'])) {
        foreach ($hotels as $idx => &$h) {
            $h['Khoang_Cach_Km']            = null;
            $h['Khoang_Cach_Duong_Bo_Km']   = null;
            $h['Khoang_Cach_Duong_Thang_Km']= null;
            $h['Thu_Hang_Khoang_Cach']      = null;
            if (isset($estimatedIndices[$idx])) {
                $h['Trang_Thai_Khoang_Cach'] = 'estimated_centroid';
                $h['Nhan_Khoang_Cach']       = 'Vị trí ước lượng theo khu vực';
                $h['Ghi_Chu_Khoang_Cach']    = 'Tọa độ ước lượng theo khu vực — không dùng để lọc bán kính hoặc sắp xếp khoảng cách.';
            } else {
                $h['Trang_Thai_Khoang_Cach'] = 'calculation_error';
                $h['Nhan_Khoang_Cach']       = 'Chưa có thông tin khoảng cách';
                $h['Ghi_Chu_Khoang_Cach']    = $pyResult['thong_bao'] ?? 'Không thể tính khoảng cách.';
            }
        }
        unset($h);
        return $hotels;
    }

    // Ánh xạ kết quả từ module Python về từng bản ghi khách sạn theo _row_idx
    $validByRowIdx = [];
    foreach (($pyResult['danh_sach_hop_le'] ?? []) as $vItem) {
        $rIdx = (int)$vItem['_row_idx'];
        if (isset($estimatedIndices[$rIdx])) {
            continue;
        }
        $validByRowIdx[$rIdx] = $vItem;
    }

    // [BC181 PDPL Guard] Tuyệt đối không gửi tọa độ GPS cá nhân (dest_source === 'geolocation') ra API định tuyến ngoài nếu chưa có đồng ý tường minh
    $isPrivateGeoOrigin = strtolower(trim((string)($destState['dest_source'] ?? ''))) === 'geolocation';
    $allowExternalGeo   = !empty($options['allow_external_geolocation']);
    if ($isPrivateGeoOrigin && !$allowExternalGeo) {
        $routingRes = ['ok' => false, 'reason' => 'pdpl_geolocation_blocked', 'distances' => []];
    } else {
        $routingRes = calculateGoogleRoutesDistances(
            (float)$destState['dest_lat'],
            (float)$destState['dest_lng'],
            $pyResult['danh_sach_hop_le'] ?? [],
            $options['google_api_key'] ?? null,
            $options['routing_transport'] ?? null
        );
    }
    $roadByRowIdx = $routingRes['distances'] ?? [];

    foreach ($hotels as $idx => &$h) {
        if (isset($estimatedIndices[$idx]) || (int)($h['Toa_Do_Uoc_Luong'] ?? 0) === 1) {
            $h['Khoang_Cach_Km']            = null;
            $h['Khoang_Cach_Duong_Bo_Km']   = null;
            $h['Khoang_Cach_Duong_Thang_Km']= null;
            $h['Thoi_Gian_Di_Chuyen_Phut']  = null;
            $h['Loai_Khoang_Cach']          = null;
            $h['Nhan_Loai_Khoang_Cach']     = null;
            $h['Thu_Hang_Khoang_Cach']      = null;
            $h['Trang_Thai_Khoang_Cach']    = 'estimated_centroid';
            $h['Nhan_Khoang_Cach']          = 'Vị trí ước lượng theo khu vực';
            $h['Ghi_Chu_Khoang_Cach']       = 'Tọa độ ước lượng theo khu vực — không dùng để lọc bán kính hoặc sắp xếp khoảng cách.';
        } elseif (isset($validByRowIdx[$idx])) {
            $vItem  = $validByRowIdx[$idx];
            $distKm = (float)$vItem['khoang_cach_km'];
            $road   = $roadByRowIdx[$idx] ?? null;

            if (is_array($road) && !empty($road['ok'])) {
                $roadKm = round((float)$road['km'], $precision);
                $h['Khoang_Cach_Km']            = $roadKm;
                $h['Khoang_Cach_Duong_Bo_Km']   = $roadKm;
                $h['Khoang_Cach_Duong_Thang_Km']= $distKm;
                $h['Thoi_Gian_Di_Chuyen_Phut']  = $road['duration_minutes'] ?? null;
                $h['Loai_Khoang_Cach']          = 'road';
                $h['Nhan_Loai_Khoang_Cach']     = 'Khoảng cách đường bộ (Google Routes)';
                $h['Thu_Hang_Khoang_Cach']      = (int)($vItem['thu_hang_khoang_cach'] ?? 0);
                $h['Trang_Thai_Khoang_Cach']    = 'valid';
                $h['Nhan_Khoang_Cach']          = number_format($roadKm, $precision, '.', '') . ' km';
                $h['Ghi_Chu_Khoang_Cach']       = 'Khoảng cách đường bộ thực tế (Google Routes API)';
            } else {
                $noRouteReason = (is_array($road) && ($road['reason'] ?? '') === 'no_route')
                    ? 'Không có tuyến đường bộ — hiển thị khoảng cách đường chim bay (Haversine)'
                    : 'Khoảng cách đường chim bay (Haversine)';
                $h['Khoang_Cach_Km']            = $distKm;
                $h['Khoang_Cach_Duong_Bo_Km']   = null;
                $h['Khoang_Cach_Duong_Thang_Km']= $distKm;
                $h['Thoi_Gian_Di_Chuyen_Phut']  = null;
                $h['Loai_Khoang_Cach']          = 'straight_line';
                $h['Nhan_Loai_Khoang_Cach']     = 'Khoảng cách đường chim bay (Haversine)';
                $h['Thu_Hang_Khoang_Cach']      = (int)($vItem['thu_hang_khoang_cach'] ?? 0);
                $h['Trang_Thai_Khoang_Cach']    = 'valid';
                $h['Nhan_Khoang_Cach']          = number_format($distKm, $precision, '.', '') . ' km';
                $h['Ghi_Chu_Khoang_Cach']       = $noRouteReason;
            }
        } else {
            $h['Khoang_Cach_Km']            = null;
            $h['Khoang_Cach_Duong_Bo_Km']   = null;
            $h['Khoang_Cach_Duong_Thang_Km']= null;
            $h['Thoi_Gian_Di_Chuyen_Phut']  = null;
            $h['Loai_Khoang_Cach']          = null;
            $h['Nhan_Loai_Khoang_Cach']     = null;
            $h['Thu_Hang_Khoang_Cach']      = null;
            $h['Trang_Thai_Khoang_Cach']    = 'missing_hotel_coordinates';
            $h['Nhan_Khoang_Cach']          = 'Chưa có thông tin khoảng cách';
            $h['Ghi_Chu_Khoang_Cach']       = 'Khách sạn chưa có tọa độ xác thực';
        }
    }
    unset($h);

    // Nếu người dùng chọn sắp xếp "Gần điểm đến nhất (khoang_cach)",
    // sắp xếp theo đúng khoảng cách cuối cùng tăng dần (đường bộ nếu có, ngược lại đường thẳng),
    // các khách sạn thiếu tọa độ hoặc tọa độ ước lượng (Toa_Do_Uoc_Luong === 1) xếp phía sau.
    if ($sortByDistanceAsc) {
        $withCoords = [];
        $withoutCoords = [];
        foreach ($hotels as $h) {
            if (($h['Trang_Thai_Khoang_Cach'] ?? '') === 'valid'
                && $h['Khoang_Cach_Km'] !== null
                && (int)($h['Toa_Do_Uoc_Luong'] ?? 0) !== 1) {
                $withCoords[] = $h;
            } else {
                $withoutCoords[] = $h;
            }
        }
        usort($withCoords, static fn($a, $b) => (float)$a['Khoang_Cach_Km'] <=> (float)$b['Khoang_Cach_Km']);
        return array_merge($withCoords, $withoutCoords);
    }

    return $hotels;
}

/**
 * Tính khoảng cách từ điểm đến của khách hàng đến 1 khách sạn cụ thể (dùng cho trang chi tiết).
 */
function calculateSingleHotelDistance(array $hotelRow, ?array $destState, int $precision = 2): array
{
    $enriched = attachAndSortHotelsByDistance([$hotelRow], $destState, false, $precision);
    return $enriched[0] ?? $hotelRow;
}

// [BC173] Shared AI internal-auth headers, cache invalidation & outage telemetry helpers
if (is_file(__DIR__ . '/ai-recommendation-functions.php')) {
    require_once __DIR__ . '/ai-recommendation-functions.php';
}

/**
 * Gửi HTTP POST JSON tới Flask Hybrid Recommendation API (`/api/recommendations`).
 * Địa chỉ và timeout được cấu hình tập trung tại `config/config.php`.
 * Tự động gắn `X-BookingOne-Internal-Token` và ghi telemetry sự cố (`WR-AI-007`).
 *
 * @param array       $payload        Dữ liệu tiêu chí khách hàng gửi lên Flask API
 * @param string|null $apiBaseUrl     Ghi đè URL khi kiểm thử (mặc định dùng FLASK_RECOMMENDATION_API_URL)
 * @param int         $timeoutSeconds Timeout tính bằng giây (mặc định dùng FLASK_API_TIMEOUT_SECONDS)
 * @return array ['ok' => bool, 'http_status' => int, 'error_code' => string, 'message' => string, 'data' => array|null]
 */
function callFlaskRecommendationApi(
    array $payload,
    ?string $apiBaseUrl = null,
    int $timeoutSeconds = 0
): array {
    $baseUrl = function_exists('boGetAiApiBaseUrl')
        ? boGetAiApiBaseUrl($apiBaseUrl)
        : ($apiBaseUrl !== null && trim($apiBaseUrl) !== ''
            ? rtrim(trim($apiBaseUrl), '/')
            : (defined('FLASK_RECOMMENDATION_API_URL') ? FLASK_RECOMMENDATION_API_URL : 'http://127.0.0.1:5000'));

    $timeout = $timeoutSeconds > 0
        ? $timeoutSeconds
        : (defined('FLASK_API_TIMEOUT_SECONDS') ? (int)FLASK_API_TIMEOUT_SECONDS : 8);

    $endpoint = $baseUrl . '/api/recommendations';
    $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($jsonBody === false) {
        return [
            'ok'          => false,
            'http_status' => 0,
            'error_code'  => 'json_encode_failed',
            'message'     => 'Không thể đóng gói dữ liệu yêu cầu JSON.',
            'data'        => null,
        ];
    }

    // [Perf] Cache phản hồi AI thành công trong 120s (tự xóa khi boInvalidateAiCache() chạy)
    $recCacheKey = $endpoint . '|' . $jsonBody;
    if (function_exists('boPerfCacheGet')) {
        $cachedRec = boPerfCacheGet('rec', $recCacheKey, 120);
        if (is_array($cachedRec) && !empty($cachedRec['ok'])) {
            return $cachedRec;
        }
    }

    $reqHeaders = function_exists('boBuildAiInternalHeaders')
        ? boBuildAiInternalHeaders([
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
        ])
        : [
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
        ];

    $rawResponse = false;
    $httpStatus  = 0;
    $connError   = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $jsonBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $reqHeaders,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_TIMEOUT        => $timeout,
        ]);
        $rawResponse = curl_exec($ch);
        $httpStatus  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($rawResponse === false) {
            $connError = curl_error($ch);
        }
        curl_close($ch);
    } else {
        $headerStr = function_exists('boBuildAiInternalHeaderString')
            ? boBuildAiInternalHeaderString([
                'Content-Type: application/json; charset=utf-8',
                'Accept: application/json',
            ])
            : "Content-Type: application/json; charset=utf-8\r\nAccept: application/json\r\n";
        $context = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => $headerStr,
                'content'       => $jsonBody,
                'timeout'       => $timeout,
                'ignore_errors' => true,
            ],
        ]);
        $rawResponse = @file_get_contents($endpoint, false, $context);
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $hdr) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $hdr, $m)) {
                    $httpStatus = (int)$m[1];
                    break;
                }
            }
        }
        if ($rawResponse === false) {
            $connError = 'Không thể kết nối tới máy chủ Flask API.';
        }
    }

    if ($rawResponse === false || $httpStatus === 0) {
        if (function_exists('boLogAiOutageEvent')) {
            boLogAiOutageEvent('flask_recommendations', 'flask_connection_failed', 0, [
                'timeout_sec' => $timeout,
                'conn_error'  => substr($connError, 0, 160),
            ]);
        }
        return [
            'ok'              => false,
            'http_status'     => 0,
            'error_code'      => 'flask_connection_failed',
            'message'         => 'Tính năng gợi ý nhanh đang tạm bảo trì. Bạn vẫn có thể tìm kiếm và đặt phòng trực tiếp với đầy đủ tiêu chí đã chọn.',
            'technical_error' => $connError,
            'data'            => null,
        ];
    }

    $decoded = json_decode((string)$rawResponse, true);
    if (!is_array($decoded)) {
        if (function_exists('boLogAiOutageEvent')) {
            boLogAiOutageEvent('flask_recommendations', 'invalid_api_response', $httpStatus);
        }
        return [
            'ok'          => false,
            'http_status' => $httpStatus,
            'error_code'  => 'invalid_api_response',
            'message'     => 'Hệ thống gợi ý đang tạm gián đoạn. Bạn vẫn có thể tìm kiếm phòng trực tiếp.',
            'data'        => null,
        ];
    }

    if ($httpStatus !== 200 || empty($decoded['success'])) {
        $errCode = (string)($decoded['error_code'] ?? 'api_error');
        if ($httpStatus >= 500 || $httpStatus === 401 || $httpStatus === 403) {
            if (function_exists('boLogAiOutageEvent')) {
                boLogAiOutageEvent('flask_recommendations', $errCode, $httpStatus);
            }
        }
        $customerMsg = ($httpStatus >= 500 || $httpStatus === 401 || $httpStatus === 403)
            ? 'Tính năng gợi ý nhanh đang tạm bảo trì. Bạn vẫn có thể tìm kiếm phòng trực tiếp.'
            : (string)($decoded['message'] ?? 'Thông tin tìm kiếm chưa hợp lệ, vui lòng kiểm tra lại tiêu chí đã chọn.');
        return [
            'ok'          => false,
            'http_status' => $httpStatus,
            'error_code'  => $errCode,
            'message'     => $customerMsg,
            'data'        => $decoded,
        ];
    }

    $okResult = [
        'ok'          => true,
        'http_status' => 200,
        'error_code'  => (string)($decoded['status_code'] ?? 'ok'),
        'message'     => (string)($decoded['message'] ?? ''),
        'data'        => $decoded,
    ];
    // Chỉ cache trực tiếp response nhẹ (< 1.5MB); các lô lớn (top_n=1000) được cache dạng tinh gọn trong rankHotelsWithHybrid()
    if (function_exists('boPerfCacheSet') && strlen((string)$rawResponse) < 1500000) {
        boPerfCacheSet('rec', $recCacheKey, $okResult);
    }
    return $okResult;
}

/** Xếp hạng một tập khách sạn đã hard-filter bằng một lần gọi Flask theo lô. */
function rankHotelsWithHybrid(array $hotels, array $criteria): array
{
    if (!$hotels) return ['active' => false, 'hotels' => [], 'scores' => [], 'error' => 'empty_candidates'];
    $rawPropType = trim((string)($criteria['loai_hinh'] ?? $criteria['property_type'] ?? ''));
    $propType    = ($rawPropType !== '' && function_exists('boNormalizeAiPropertyType'))
        ? boNormalizeAiPropertyType($rawPropType)
        : $rawPropType;
    $rawBudget   = $criteria['budget'] ?? $criteria['max_price'] ?? null;
    $budgetVal   = ($rawBudget !== null && $rawBudget !== '' && (float)$rawBudget > 0) ? (float)$rawBudget : null;
    $rawRadius   = $criteria['radius_km'] ?? $criteria['radius'] ?? null;
    $radiusVal   = ($rawRadius !== null && $rawRadius !== '' && (float)$rawRadius > 0) ? (float)$rawRadius : null;

    $rawRoomMode = strtolower(trim((string)($criteria['room_mode'] ?? '')));
    $rawRoomsVal = $criteria['rooms'] ?? null;
    $isAutoMode  = ($rawRoomMode === 'auto') || ($rawRoomsVal === null || $rawRoomsVal === '' || strtolower((string)$rawRoomsVal) === 'auto');
    $bedTypesArr = array_values(array_unique(array_filter(array_map('trim', is_array($criteria['bed_types'] ?? null) ? $criteria['bed_types'] : []))));
    $bedModeVal  = !empty($bedTypesArr) ? (in_array(strtolower((string)($criteria['bed_mode'] ?? 'required')), ['required', 'preferred'], true) ? strtolower((string)$criteria['bed_mode']) : 'required') : null;

    $budgetScopeVal = function_exists('boNormalizeBudgetScope')
        ? boNormalizeBudgetScope((string)($criteria['budget_scope'] ?? 'per_night_total'), 'per_night_total')
        : (in_array((string)($criteria['budget_scope'] ?? ''), ['per_room_night', 'per_night_total', 'total_stay'], true) ? (string)$criteria['budget_scope'] : 'per_night_total');
    $budgetIncTax   = !empty($criteria['budget_includes_tax']) || !empty($criteria['include_tax_in_budget']);
    $tripTypeVal    = function_exists('boNormalizeTripType')
        ? boNormalizeTripType((string)($criteria['trip_type'] ?? ''))
        : trim((string)($criteria['trip_type'] ?? ''));
    $softPrefsVal   = is_array($criteria['soft_preferences'] ?? null)
        ? array_values(array_filter(array_map('strval', $criteria['soft_preferences'])))
        : (is_array($criteria['preferred_amenities'] ?? null) ? array_values(array_filter(array_map('strval', $criteria['preferred_amenities']))) : []);
    $freeTextVal    = function_exists('boSanitizeFreeTextIntent')
        ? boSanitizeFreeTextIntent((string)($criteria['free_text_intent'] ?? ''))
        : trim((string)($criteria['free_text_intent'] ?? ''));

    $payload = [
        'checkin'               => (string)(($criteria['checkin'] ?? '') ?: date('Y-m-d', strtotime('+1 day'))),
        'checkout'              => (string)(($criteria['checkout'] ?? '') ?: date('Y-m-d', strtotime('+2 days'))),
        'adults'                => max(1, (int)($criteria['adults'] ?? 2)),
        'children'              => max(0, (int)($criteria['children'] ?? 0)),
        'rooms'                 => $isAutoMode ? null : max(1, min(20, (int)$rawRoomsVal)),
        'room_mode'             => $isAutoMode ? 'auto' : 'manual',
        'rooms_mode'            => $isAutoMode ? 'auto' : 'exact',
        'city'                  => trim((string)($criteria['city'] ?? '')) ?: null,
        'property_type'         => $propType !== '' ? $propType : null,
        'budget'                => $budgetVal,
        'budget_scope'          => $budgetScopeVal,
        'budget_includes_tax'   => $budgetIncTax,
        'include_tax_in_budget' => $budgetIncTax,
        'strict_budget'         => !empty($criteria['strict_budget']),
        'trip_type'             => $tripTypeVal !== '' ? $tripTypeVal : null,
        'dest_lat'              => $criteria['dest_lat'] ?? null,
        'dest_lng'              => $criteria['dest_lng'] ?? null,
        'radius_km'             => $radiusVal,
        'required_amenities'    => $criteria['required_amenities'] ?? [],
        'preferred_amenities'   => $softPrefsVal,
        'soft_preferences'      => $softPrefsVal,
        'free_text_intent'      => $freeTextVal !== '' ? $freeTextVal : null,
        'bed_types'             => $bedTypesArr,
        'bed_preference'        => $bedTypesArr,
        'bed_mode'              => $bedModeVal,
        'landmark_id'           => !empty($criteria['landmark_id']) ? (int)$criteria['landmark_id'] : null,
        'landmark_slug'         => !empty($criteria['landmark_slug']) ? (string)$criteria['landmark_slug'] : null,
        // Yêu cầu toàn bộ kết quả hợp lệ; top_n chỉ giới hạn output API.
        'top_n'                 => 1000,
        'mode'                  => (string)($criteria['mode'] ?? 'auto'),
    ];
    if (array_key_exists('bookable_only', $criteria)) {
        $payload['bookable_only'] = !empty($criteria['bookable_only']);
    }

    $allowed = [];
    foreach ($hotels as $h) $allowed[(int)$h['Ma_Khach_San']] = $h;

    // [Perf] Cache kết quả xếp hạng tinh gọn theo ĐÚNG $payload (dùng chung cho Trang chủ, Danh sách KS & mọi trang Chi tiết KS #1..#296!)
    $hybCacheKey = 'v2|' . json_encode($payload, JSON_UNESCAPED_UNICODE);
    if (function_exists('boPerfCacheGet')) {
        $cachedHyb = boPerfCacheGet('hyb', $hybCacheKey, 300);
        if (is_array($cachedHyb) && !empty($cachedHyb['active']) && is_array($cachedHyb['order'] ?? null)) {
            $ranked = [];
            $scores = [];
            $allScores = is_array($cachedHyb['scores'] ?? null) ? $cachedHyb['scores'] : [];
            $allReasons = is_array($cachedHyb['reasons'] ?? null) ? $cachedHyb['reasons'] : [];
            $allItems  = is_array($cachedHyb['items'] ?? null) ? $cachedHyb['items'] : [];
            $items = [];
            foreach ($allItems as $ridKey => $itRow) {
                $itHid = (int)($itRow['hotel_id'] ?? 0);
                if ($itHid > 0 && isset($allowed[$itHid])) {
                    $items[(int)$ridKey] = $itRow;
                }
            }
            $seenHid = [];
            foreach ($cachedHyb['order'] as $hid) {
                $hidInt = (int)$hid;
                if (isset($allowed[$hidInt])) {
                    $row = $allowed[$hidInt];
                    $scVal = isset($allScores[$hidInt]) ? (float)$allScores[$hidInt] : null;
                    $row['_hybrid_score']  = $scVal;
                    $row['_hybrid_reason'] = (string)($allReasons[$hidInt] ?? '');
                    $ranked[] = $row;
                    if ($scVal !== null) {
                        $scores[$hidInt] = $scVal;
                    }
                    $seenHid[$hidInt] = true;
                }
            }
            foreach ($hotels as $h) {
                $hidInt = (int)$h['Ma_Khach_San'];
                if (!isset($seenHid[$hidInt])) {
                    $h['_hybrid_score']  = null;
                    $h['_hybrid_reason'] = '';
                    $ranked[] = $h;
                }
            }
            return ['active' => true, 'hotels' => $ranked, 'scores' => $scores, 'items' => $items, 'error' => null, 'api' => null];
        }
    }

    $res = callFlaskRecommendationApi($payload, null, 15);
    if (!$res['ok'] && $isAutoMode && ($res['error_code'] ?? '') === 'invalid_rooms') {
        $retryPayload = $payload;
        $retryPayload['rooms'] = max(1, min(20, (int)ceil($payload['adults'] / 2)));
        $res = callFlaskRecommendationApi($retryPayload, null, 15);
    }
    if (!$res['ok']) return ['active' => false, 'hotels' => $hotels, 'scores' => [], 'error' => $res['error_code']];
    $ranked = [];
    $scores = [];
    $items = [];
    // Lưu toàn bộ bảng xếp hạng tinh gọn từ Flask (để mọi trang khác cùng $payload dùng lại tức thì!)
    $globalOrder = [];
    $globalScores = [];
    $globalReasons = [];
    $globalItemsSlim = [];
    foreach (($res['data']['recommendations'] ?? []) as $item) {
        $hid = (int)($item['hotel_id'] ?? 0);
        $rid = (int)($item['room_type_id'] ?? 0);
        if ($hid > 0 && $rid > 0 && !isset($globalItemsSlim[$rid])) {
            $globalItemsSlim[$rid] = [
                'hotel_id'      => $hid,
                'room_type_id'  => $rid,
                'hybrid_score'  => (float)($item['hybrid_score'] ?? $item['diem_tong_hop'] ?? 0),
                'diem_tong_hop' => (float)($item['diem_tong_hop'] ?? $item['hybrid_score'] ?? 0),
                'reason'        => (string)($item['reason'] ?? $item['ly_do_goi_y'] ?? ''),
                'ly_do_goi_y'   => (string)($item['ly_do_goi_y'] ?? $item['reason'] ?? ''),
            ];
        }
        if ($hid > 0 && !isset($globalScores[$hid])) {
            $gScore = (float)($item['hybrid_score'] ?? 0);
            $pubList = function_exists('boFormatAiPublicReasons') ? boFormatAiPublicReasons($item) : [];
            $gReason = !empty($pubList)
                ? implode(' · ', array_slice($pubList, 0, 2))
                : formatPublicHybridReason((string)($item['reason'] ?? 'Đáp ứng các tiêu chí đã chọn.'));
            $globalScores[$hid]  = $gScore;
            $globalReasons[$hid] = $gReason;
            $globalOrder[]       = $hid;
        }
        if ($hid && isset($allowed[$hid]) && $rid) {
            $items[$rid] = $item;
        }
        if ($hid && isset($allowed[$hid]) && !isset($scores[$hid])) {
            $row = $allowed[$hid];
            $row['_hybrid_score']  = $globalScores[$hid];
            $row['_hybrid_reason'] = $globalReasons[$hid];
            $ranked[] = $row;
            $scores[$hid] = $row['_hybrid_score'];
        }
    }
    // Bảo toàn tìm kiếm: khách sạn công khai không có recommendation room hợp lệ
    // vẫn hiển thị như fallback, không gắn nhãn AI và không tuyên bố phù hợp.
    foreach ($hotels as $h) {
        $hid = (int)$h['Ma_Khach_San'];
        if (!isset($scores[$hid])) {
            $h['_hybrid_score'] = null;
            $h['_hybrid_reason'] = '';
            $ranked[] = $h;
        }
    }
    if (function_exists('boPerfCacheSet')) {
        boPerfCacheSet('hyb', $hybCacheKey, [
            'active'  => true,
            'order'   => $globalOrder,
            'scores'  => $globalScores,
            'reasons' => $globalReasons,
            'items'   => $globalItemsSlim,
        ]);
    }
    return ['active' => true, 'hotels' => $ranked, 'scores' => $scores, 'items' => $items, 'error' => null, 'api' => $res['data']];
}

/**
 * Lấy trạng thái mô hình Random Forest dự đoán giá phòng VNĐ (chỉ hiển thị thông tin, KHÔNG dùng cho Checkout).
 */
function getVndPriceModelStatus(): array
{
    $baseUrl  = function_exists('boGetAiApiBaseUrl')
        ? boGetAiApiBaseUrl()
        : (defined('FLASK_RECOMMENDATION_API_URL') ? rtrim((string)FLASK_RECOMMENDATION_API_URL, '/') : 'http://127.0.0.1:5000');
    $endpoint = $baseUrl . '/api/price-model-status';

    $reqHeaders = function_exists('boBuildAiInternalHeaders')
        ? boBuildAiInternalHeaders(['Accept: application/json'])
        : ['Accept: application/json'];

    $raw = false;
    $code = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_HTTPHEADER     => $reqHeaders,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $hdrStr = function_exists('boBuildAiInternalHeaderString')
            ? boBuildAiInternalHeaderString(['Accept: application/json'])
            : "Accept: application/json\r\n";
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'header'        => $hdrStr,
                'timeout'       => 3,
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents($endpoint, false, $ctx);
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $hdr) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$hdr, $m)) {
                    $code = (int)$m[1];
                    break;
                }
            }
        }
    }

    if ($raw !== false && $code === 200) {
        $dec = json_decode((string)$raw, true);
        if (is_array($dec) && !empty($dec['success'])) {
            $dec['source'] = 'flask_api';
            return $dec;
        }
    } elseif (function_exists('boLogAiOutageEvent')) {
        boLogAiOutageEvent('price_model_status', $code === 0 ? 'flask_connection_failed' : ('http_' . $code), $code);
    }

    $localReport = dirname(ROOT_PATH) . '/BookingOne_AI/data/bookingone_vnd_price_quality_report.json';
    if (is_file($localReport) && is_readable($localReport)) {
        $q = json_decode((string)file_get_contents($localReport), true);
        if (is_array($q)) {
            return [
                'success'               => true,
                'source'                => 'local_quality_report',
                'readiness'             => (string)($q['readiness'] ?? 'CHUA_DU_DU_LIEU'),
                'model_ready'           => false,
                'checkout_price_source' => 'mysql_gia_phong',
                'message'               => 'Dữ liệu giá phòng VNĐ thực tế chưa đủ ngưỡng tối thiểu để huấn luyện Random Forest; giá Checkout luôn dùng bảng giá thực tế GIA_PHONG.',
                'vnd_dataset'           => $q,
            ];
        }
    }

    return [
        'success'               => false,
        'source'                => 'unavailable',
        'readiness'             => 'CHUA_DU_DU_LIEU',
        'model_ready'           => false,
        'checkout_price_source' => 'mysql_gia_phong',
        'message'               => 'Chưa kích hoạt mô hình Random Forest VNĐ. Giá phòng luôn lấy trực tiếp từ MySQL GIA_PHONG.',
    ];
}

/**
 * Rút gọn lý do gợi ý thành 1–2 lý do tiếng Việt tự nhiên,
 * ẩn hoàn toàn công thức điểm số, trọng số, chuỗi kỹ thuật và lặp 'Giá thực tế' trên card công khai.
 */
function formatPublicHybridReason(string $rawReason): string
{
    $text = trim($rawReason);
    if ($text === '') {
        return '';
    }
    // Cắt bỏ phần "Điểm Hybrid=..." và phần giải thích phân bổ lại trọng số kỹ thuật
    $text = (string)preg_replace('/\s*Điểm\s+Hybrid\s*=.*$/iu', '', $text);
    $text = (string)preg_replace('/\s*Khách sạn đặt theo yêu cầu,\s*chưa có giá cố định\/tọa độ điểm đến.*$/iu', '', $text);
    $parts = preg_split('/\s*(?:;|·)\s*/u', $text) ?: [];
    $clean = [];
    foreach ($parts as $p) {
        $p = trim((string)$p);
        if ($p === '') {
            continue;
        }
        if ($p === 'Khách sạn thật đã xác minh (hỗ trợ gửi yêu cầu đặt phòng)') {
            continue;
        }
        if (function_exists('boSanitizeAiPublicClause')) {
            $p = boSanitizeAiPublicClause($p);
        } else {
            $p = (string)preg_replace('/\bGiá\s+thực\s+tế\s+[0-9\.,]+\s*(?:đ|₫|vnđ)(?:\s*\/\s*[^\s;·,\.]+)?/iu', '', $p);
            if (preg_match('/Price=N\/A|Distance=N\/A|Toa_Do_Uoc_Luong|Haversine|R=6371|phân bổ lại trọng số|#96|tồn thô/iu', $p)) {
                $p = '';
            }
            $p = trim($p, " \t\n\r\0\x0B.;·");
        }
        if ($p === '' || in_array($p, $clean, true)) {
            continue;
        }
        $clean[] = $p;
        if (count($clean) >= 2) {
            break;
        }
    }
    if (!$clean) {
        return 'Phù hợp với nhu cầu tìm kiếm và sức chứa đã chọn';
    }
    return implode(' · ', $clean);
}

/**
 * Ghi log phân biệt luồng AI (Flask) với PHP fallback vào storage_secure_config/ai_recommendation_runtime.log.
 */
function logAiRuntimeEvent(string $flow, string $source, string $detail = '', array $meta = []): void
{
    $logDir = dirname(ROOT_PATH) . DIRECTORY_SEPARATOR . 'storage_secure_config';
    if (!is_dir($logDir)) {
        return;
    }
    $entry = [
        'ts'     => date('c'),
        'flow'   => $flow,
        'source' => $source, // 'AI' | 'fallback'
        'detail' => $detail,
        'meta'   => $meta,
    ];
    @file_put_contents($logDir . DIRECTORY_SEPARATOR . 'ai_recommendation_runtime.log', json_encode($entry, JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);
}

/**
 * Đồng bộ kết quả xếp hạng và lý do gợi ý từ Flask Hybrid AI (`/api/recommendations`)
 * với danh sách khách sạn đã lọc điều kiện đặt/tồn phòng/giá VNĐ thực tế từ MySQL.
 * Khi Flask tắt, timeout, trả JSON lỗi hoặc rỗng, tự động fallback về danh sách PHP MySQL hợp lệ.
 */
function enrichSearchResultsWithFlaskAi(array $hotels, array $criteria, ?callable $flaskCaller = null): array
{
    if (empty($hotels)) {
        return ['hotels' => [], 'source' => 'fallback', 'reason' => 'empty_mysql_candidates'];
    }

    $rawPropType = trim((string)($criteria['loai_hinh'] ?? $criteria['property_type'] ?? ''));
    $propType    = ($rawPropType !== '' && function_exists('boNormalizeAiPropertyType'))
        ? boNormalizeAiPropertyType($rawPropType)
        : $rawPropType;
    $maxPriceVal = (!empty($criteria['max_price']) && (float)$criteria['max_price'] > 0)
        ? (float)$criteria['max_price']
        : ((!empty($criteria['budget']) && (float)$criteria['budget'] > 0) ? (float)$criteria['budget'] : null);
    $strictBudget = array_key_exists('strict_budget', $criteria)
        ? !empty($criteria['strict_budget'])
        : ($maxPriceVal !== null);

    $rawRoomModeE = strtolower(trim((string)($criteria['room_mode'] ?? '')));
    $rawRoomsValE = $criteria['rooms'] ?? null;
    $isAutoModeE  = ($rawRoomModeE === 'auto') || ($rawRoomsValE === null || $rawRoomsValE === '' || strtolower((string)$rawRoomsValE) === 'auto');
    $bedTypesArrE = array_values(array_unique(array_filter(array_map('trim', is_array($criteria['bed_types'] ?? null) ? $criteria['bed_types'] : []))));
    $bedModeValE  = !empty($bedTypesArrE) ? (in_array(strtolower((string)($criteria['bed_mode'] ?? 'required')), ['required', 'preferred'], true) ? strtolower((string)$criteria['bed_mode']) : 'required') : null;

    $budgetScopeE = function_exists('boNormalizeBudgetScope')
        ? boNormalizeBudgetScope((string)($criteria['budget_scope'] ?? 'per_night_total'), 'per_night_total')
        : (in_array((string)($criteria['budget_scope'] ?? ''), ['per_room_night', 'per_night_total', 'total_stay'], true) ? (string)$criteria['budget_scope'] : 'per_night_total');
    $budgetIncTaxE = !empty($criteria['budget_includes_tax']) || !empty($criteria['include_tax_in_budget']);
    $tripTypeE     = function_exists('boNormalizeTripType')
        ? boNormalizeTripType((string)($criteria['trip_type'] ?? ''))
        : trim((string)($criteria['trip_type'] ?? ''));
    $softPrefsE    = is_array($criteria['soft_preferences'] ?? null)
        ? array_values(array_filter(array_map('strval', $criteria['soft_preferences'])))
        : (is_array($criteria['preferred_amenities'] ?? null) ? array_values(array_filter(array_map('strval', $criteria['preferred_amenities']))) : []);
    $freeTextE     = function_exists('boSanitizeFreeTextIntent')
        ? boSanitizeFreeTextIntent((string)($criteria['free_text_intent'] ?? ''))
        : trim((string)($criteria['free_text_intent'] ?? ''));

    $payload = [
        'checkin'               => (string)($criteria['checkin'] ?? date('Y-m-d', strtotime('+1 day'))),
        'checkout'              => (string)($criteria['checkout'] ?? date('Y-m-d', strtotime('+2 days'))),
        'adults'                => max(1, (int)($criteria['adults'] ?? 2)),
        'children'              => max(0, (int)($criteria['children'] ?? 0)),
        'rooms'                 => $isAutoModeE ? null : max(1, min(20, (int)$rawRoomsValE)),
        'room_mode'             => $isAutoModeE ? 'auto' : 'manual',
        'rooms_mode'            => $isAutoModeE ? 'auto' : 'exact',
        'budget'                => $maxPriceVal,
        'budget_scope'          => $budgetScopeE,
        'budget_includes_tax'   => $budgetIncTaxE,
        'include_tax_in_budget' => $budgetIncTaxE,
        'strict_budget'         => $strictBudget,
        'trip_type'             => $tripTypeE !== '' ? $tripTypeE : null,
        'property_type'         => $propType !== '' ? $propType : null,
        'city'                  => trim((string)($criteria['city'] ?? '')),
        'dest_lat'              => isset($criteria['dest_lat']) ? $criteria['dest_lat'] : null,
        'dest_lng'              => isset($criteria['dest_lng']) ? $criteria['dest_lng'] : null,
        'radius_km'             => (!empty($criteria['radius_km']) && (float)$criteria['radius_km'] > 0) ? (float)$criteria['radius_km'] : null,
        'required_amenities'    => !empty($criteria['required_amenities']) && is_array($criteria['required_amenities']) ? array_values($criteria['required_amenities']) : [],
        'preferred_amenities'   => $softPrefsE,
        'soft_preferences'      => $softPrefsE,
        'free_text_intent'      => $freeTextE !== '' ? $freeTextE : null,
        'bed_types'             => $bedTypesArrE,
        'bed_preference'        => $bedTypesArrE,
        'bed_mode'              => $bedModeValE,
        'landmark_id'           => !empty($criteria['landmark_id']) ? (int)$criteria['landmark_id'] : null,
        'landmark_slug'         => !empty($criteria['landmark_slug']) ? (string)$criteria['landmark_slug'] : null,
        'bookable_only'         => array_key_exists('bookable_only', $criteria) ? !empty($criteria['bookable_only']) : true,
        'top_n'                 => 50,
    ];

    $apiRes = $flaskCaller !== null
        ? $flaskCaller($payload)
        : callFlaskRecommendationApi($payload, null, 2);
    if ($flaskCaller === null && is_array($apiRes) && empty($apiRes['ok']) && $isAutoModeE && ($apiRes['error_code'] ?? '') === 'invalid_rooms') {
        $retryPayloadE = $payload;
        $retryPayloadE['rooms'] = max(1, min(20, (int)ceil($payload['adults'] / 2)));
        $apiRes = callFlaskRecommendationApi($retryPayloadE, null, 2);
    }

    $recs = (is_array($apiRes) && !empty($apiRes['ok']) && is_array($apiRes['data']['recommendations'] ?? null))
        ? $apiRes['data']['recommendations']
        : [];

    if (empty($recs)) {
        $reason = is_array($apiRes) ? (string)($apiRes['error_code'] ?? 'empty_recommendations') : 'invalid_response';
        foreach ($hotels as &$h) {
            $h['_ai_source'] = 'fallback';
        }
        unset($h);
        logAiRuntimeEvent('room_search', 'fallback', $reason, ['candidates' => count($hotels)]);
        return ['hotels' => $hotels, 'source' => 'fallback', 'reason' => $reason];
    }

    $aiByHotel = [];
    foreach ($recs as $pos => $item) {
        if (!is_array($item) || empty($item['bookable'])) {
            continue;
        }
        $hid = (int)($item['hotel_id'] ?? 0);
        if ($hid <= 0 || isset($aiByHotel[$hid])) {
            continue;
        }
        $pubList = function_exists('boFormatAiPublicReasons') ? boFormatAiPublicReasons($item) : [];
        $cleanReason = !empty($pubList)
            ? implode(' · ', array_slice($pubList, 0, 2))
            : formatPublicHybridReason(trim((string)($item['reason'] ?? '')));
        $aiByHotel[$hid] = [
            'rank'         => (int)($item['rank'] ?? ($pos + 1)),
            'hybrid_score' => isset($item['hybrid_score']) ? (float)$item['hybrid_score'] : null,
            'reason'       => $cleanReason,
        ];
    }

    if (empty($aiByHotel)) {
        foreach ($hotels as &$h) {
            $h['_ai_source'] = 'fallback';
        }
        unset($h);
        logAiRuntimeEvent('room_search', 'fallback', 'no_bookable_ai_match', ['candidates' => count($hotels)]);
        return ['hotels' => $hotels, 'source' => 'fallback', 'reason' => 'no_bookable_ai_match'];
    }

    $matchedCount = 0;
    foreach ($hotels as $idx => &$h) {
        $hid = (int)($h['Ma_Khach_San'] ?? 0);
        $h['_orig_idx'] = $idx;
        if (isset($aiByHotel[$hid])) {
            $h['_hybrid_score']  = $aiByHotel[$hid]['hybrid_score'];
            $h['_hybrid_reason'] = $aiByHotel[$hid]['reason'];
            $h['_ai_rank']       = $aiByHotel[$hid]['rank'];
            $h['_ai_source']     = 'AI';
            $matchedCount++;
        } else {
            $h['_ai_rank']   = PHP_INT_MAX;
            $h['_ai_source'] = 'mysql_unranked';
        }
    }
    unset($h);

    if (($criteria['sort_by'] ?? 'de_xuat') === 'de_xuat' && $matchedCount > 0) {
        $tierOrder = ['A' => 1, 'B' => 2, 'C' => 3];
        usort($hotels, static function ($a, $b) use ($tierOrder) {
            $ta = $tierOrder[$a['_demand_eval']['tier'] ?? 'C'] ?? 9;
            $tb = $tierOrder[$b['_demand_eval']['tier'] ?? 'C'] ?? 9;
            if ($ta !== $tb) return $ta <=> $tb;
            $ra = (int)($a['_ai_rank'] ?? PHP_INT_MAX);
            $rb = (int)($b['_ai_rank'] ?? PHP_INT_MAX);
            if ($ra !== $rb) return $ra <=> $rb;
            return ((int)($a['_orig_idx'] ?? 0)) <=> ((int)($b['_orig_idx'] ?? 0));
        });
    }

    logAiRuntimeEvent('room_search', 'AI', 'flask_hybrid_ranked', ['candidates' => count($hotels), 'matched' => $matchedCount]);
    $apiMeta = is_array($apiRes['data'] ?? null) ? $apiRes['data'] : [];
    return [
        'hotels'                 => $hotels,
        'source'                 => 'AI',
        'matched_count'          => $matchedCount,
        'relaxation_suggestions' => is_array($apiMeta['relaxation_suggestions'] ?? null) ? $apiMeta['relaxation_suggestions'] : [],
        'runtime_models_used'    => is_array($apiMeta['runtime_models_used'] ?? null) ? $apiMeta['runtime_models_used'] : [],
        'tax_fee_applied'        => $apiMeta['tax_fee_applied'] ?? null,
        'budget_scope_used'      => (string)($apiMeta['budget_scope_used'] ?? $budgetScopeE),
    ];
}

/**
 * [BC179 Wave 2] Gọi `:5000/api/similar-hotels` (COMP-02 fused similarity + Haversine decay) để hiển thị mục
 * "Chỗ nghỉ tương tự gần đây" trên chi-tiet-khach-san.php.
 * Tự động fallback mượt mà về truy vấn MariaDB thuần nếu Flask :5000 tạm không khả dụng (0 lỗi trang, 0 thuật ngữ ML).
 *
 * @param array<string, mixed> $opts ['limit'=>4, 'max_distance_km'=>35, 'checkin'=>..., 'checkout'=>..., 'adults'=>..., 'children'=>...]
 * @return array{source: string, model_used: string, hotels: array<int, array<string, mixed>>}
 */
function boFetchSimilarHotelsFromAiOrFallback(PDO $db, int $hotelId, array $opts = []): array
{
    $limit         = max(1, min(8, (int)($opts['limit'] ?? 4)));
    $maxDistanceKm = max(5.0, min(200.0, (float)($opts['max_distance_km'] ?? 35.0)));
    if ($hotelId <= 0) {
        return ['source' => 'none', 'model_used' => 'none', 'hotels' => []];
    }

    // [Perf] Cache khách sạn tương tự trong 180s (tự xóa khi boInvalidateAiCache() chạy)
    $simCacheKey = $hotelId . '|' . $limit . '|' . $maxDistanceKm . '|'
        . trim((string)($opts['checkin'] ?? '')) . '|' . trim((string)($opts['checkout'] ?? ''))
        . '|' . (int)($opts['adults'] ?? 2) . '|' . (int)($opts['children'] ?? 0);
    if (function_exists('boPerfCacheGet')) {
        $cachedSim = boPerfCacheGet('sim', $simCacheKey, 300);
        if (is_array($cachedSim) && !empty($cachedSim['hotels'])) {
            return $cachedSim;
        }
    }

    // 1. Gọi Python Waitress :5000 POST /api/similar-hotels (timeout ngắn 2.0s)
    $flaskBaseUrl = function_exists('boGetAiApiBaseUrl')
        ? boGetAiApiBaseUrl()
        : (defined('FLASK_RECOMMENDATION_API_URL') ? rtrim((string)FLASK_RECOMMENDATION_API_URL, '/') : 'http://127.0.0.1:5000');
    if (!function_exists('boBuildAiInternalHeaders') && is_file(__DIR__ . '/ai-recommendation-functions.php')) {
        require_once __DIR__ . '/ai-recommendation-functions.php';
    }
    $reqPayload = [
        'hotel_id'        => $hotelId,
        'limit'           => $limit,
        'max_distance_km' => $maxDistanceKm,
    ];
    foreach (['checkin', 'checkout'] as $dk) {
        if (!empty($opts[$dk]) && is_scalar($opts[$dk])) {
            $reqPayload[$dk] = trim((string)$opts[$dk]);
        }
    }
    if (isset($opts['adults']))   $reqPayload['adults']   = max(1, (int)$opts['adults']);
    if (isset($opts['children'])) $reqPayload['children'] = max(0, (int)$opts['children']);

    $jsonBody = json_encode($reqPayload, JSON_UNESCAPED_UNICODE);
    $raw      = false;
    $httpCode = 0;
    try {
        if (function_exists('curl_init')) {
            $ch = curl_init($flaskBaseUrl . '/api/similar-hotels');
            if ($ch !== false) {
                $hdrs = function_exists('boBuildAiInternalHeaders')
                    ? boBuildAiInternalHeaders(['Content-Type: application/json; charset=utf-8', 'Accept: application/json'])
                    : ['Content-Type: application/json; charset=utf-8', 'Accept: application/json'];
                curl_setopt_array($ch, [
                    CURLOPT_POST              => true,
                    CURLOPT_POSTFIELDS        => $jsonBody,
                    CURLOPT_RETURNTRANSFER    => true,
                    CURLOPT_HTTPHEADER        => $hdrs,
                    CURLOPT_CONNECTTIMEOUT_MS => 800,
                    CURLOPT_TIMEOUT_MS        => 2200,
                ]);
                $raw      = curl_exec($ch);
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
            }
        } else {
            $hdrStr = function_exists('boBuildAiInternalHeaderString')
                ? boBuildAiInternalHeaderString(['Content-Type: application/json; charset=utf-8', 'Accept: application/json'])
                : "Content-Type: application/json; charset=utf-8\r\nAccept: application/json\r\n";
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => $hdrStr,
                    'content'       => $jsonBody,
                    'timeout'       => 2,
                    'ignore_errors' => true,
                ],
            ]);
            $raw = @file_get_contents($flaskBaseUrl . '/api/similar-hotels', false, $ctx);
            if (isset($http_response_header) && is_array($http_response_header)) {
                foreach ($http_response_header as $hdr) {
                    if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$hdr, $m)) {
                        $httpCode = (int)$m[1];
                        break;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        $raw = false;
    }

    $aiItems   = [];
    $modelUsed = 'php_fallback';
    if (is_string($raw) && $httpCode === 200) {
        $dec = json_decode($raw, true);
        if (is_array($dec) && !empty($dec['similar_hotels']) && is_array($dec['similar_hotels'])) {
            $aiItems   = $dec['similar_hotels'];
            $modelUsed = (string)($dec['model_used'] ?? 'similar_hotels_fused');
        }
    }

    // Helper nạp ảnh, giá tối thiểu và trạng thái xác minh từ MariaDB cho tập hotel_ids
    $enrichHotelsById = static function (array $candidateIds) use ($db): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $candidateIds), static fn(int $x): bool => $x > 0)));
        if (empty($ids)) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("
            SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Slug, k.Loai_Hinh, k.So_Sao, k.Trang_Thai,
                   k.Dia_Chi, k.Vi_Do, k.Kinh_Do, tt.Ten_Tinh_Thanh,
                   (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
                    WHERE a.Ma_Khach_San = k.Ma_Khach_San
                    ORDER BY a.La_Anh_Chinh DESC, a.Thu_Tu_Hien_Thi ASC, a.Ma_Anh ASC
                    LIMIT 1) AS Anh_Chinh,
                   (SELECT MIN(CASE WHEN gp.Gia_Khuyen_Mai IS NOT NULL AND gp.Gia_Khuyen_Mai > 0 AND gp.Gia_Khuyen_Mai < gp.Gia_Moi_Dem
                                    THEN gp.Gia_Khuyen_Mai ELSE gp.Gia_Moi_Dem END)
                    FROM LOAI_PHONG lp
                    JOIN GIA_PHONG gp ON gp.Ma_Loai_Phong = lp.Ma_Loai_Phong AND gp.Trang_Thai = 'active'
                         AND gp.Gia_Moi_Dem > 0 AND COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
                    WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active'
                      AND COALESCE(lp.Trang_Thai_Mo_Ban, 'mo_ban') = 'mo_ban'
                      AND gp.Ngay_Ap_Dung >= CURDATE()
                   ) AS Gia_Tu
            FROM KHACHSAN k
            JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
            WHERE k.Ma_Khach_San IN ({$ph})
              AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND k.Trang_Thai IN ('active', 'reference')
        ");
        $st->execute($ids);
        $map = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map[(int)$r['Ma_Khach_San']] = $r;
        }
        return $map;
    };

    if (!empty($aiItems)) {
        $ids = [];
        foreach ($aiItems as $it) {
            $cid = (int)($it['Ma_Khach_San'] ?? $it['hotel_id'] ?? 0);
            if ($cid > 0 && $cid !== $hotelId) {
                $ids[] = $cid;
            }
        }
        $dbMap = $enrichHotelsById($ids);
        $out = [];
        $seenSimIds = [];
        foreach ($aiItems as $it) {
            $cid = (int)($it['Ma_Khach_San'] ?? $it['hotel_id'] ?? 0);
            if ($cid <= 0 || $cid === $hotelId || isset($seenSimIds[$cid]) || !isset($dbMap[$cid])) {
                continue;
            }
            $seenSimIds[$cid] = true;
            $row = $dbMap[$cid];
            $rawReason = trim((string)($it['reason_vi'] ?? ''));
            $cleanReason = function_exists('boSanitizeAiPublicClause') ? boSanitizeAiPublicClause($rawReason) : $rawReason;
            $cleanReason = trim((string)preg_replace('/\b(COMP-0[1-3]|LSA|SVD|NMF|TF-IDF|Cosine|Hybrid|XGBoost|Random\s*Forest)\b/iu', '', $cleanReason));
            if ($cleanReason === '') {
                $cleanReason = 'Phong cách lưu trú & tiện nghi tương đồng';
            }
            $row['distance_km']      = isset($it['distance_km']) && is_numeric($it['distance_km']) ? round((float)$it['distance_km'], 1) : null;
            $row['reason_vi']        = $cleanReason;
            $row['similarity_source'] = 'ai_fused';
            $out[] = $row;
            if (count($out) >= $limit) {
                break;
            }
        }
        if (!empty($out)) {
            $simResult = ['source' => 'flask_similar_hotels', 'model_used' => $modelUsed, 'hotels' => $out];
            if (function_exists('boPerfCacheSet')) {
                boPerfCacheSet('sim', $simCacheKey, $simResult);
            }
            return $simResult;
        }
    }

    // 2. Fallback PHP sạch từ MariaDB (cùng loại hình + tiện nghi tương đồng + khoảng cách gần)
    try {
        $stBase = $db->prepare("
            SELECT Ma_Khach_San, Ma_Tinh_Thanh, Loai_Hinh, So_Sao, Vi_Do, Kinh_Do,
                   COALESCE(Toa_Do_Uoc_Luong, 0) AS Toa_Do_Uoc_Luong
            FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1
        ");
        $stBase->execute([':hid' => $hotelId]);
        $baseH = $stBase->fetch(PDO::FETCH_ASSOC);
        if (!$baseH) {
            return ['source' => 'fallback_empty', 'model_used' => 'php_fallback', 'hotels' => []];
        }

        $stAmBase = $db->prepare("SELECT Ma_Tien_Nghi FROM KHACHSAN_TIENNGHI WHERE Ma_Khach_San = :hid");
        $stAmBase->execute([':hid' => $hotelId]);
        $baseAm = array_flip(array_map('intval', $stAmBase->fetchAll(PDO::FETCH_COLUMN)));

        $stCand = $db->prepare("
            SELECT k.Ma_Khach_San, k.Ma_Tinh_Thanh, k.Loai_Hinh, k.So_Sao, k.Trang_Thai, k.Vi_Do, k.Kinh_Do,
                   COALESCE(k.Toa_Do_Uoc_Luong, 0) AS Toa_Do_Uoc_Luong
            FROM KHACHSAN k
            WHERE k.Ma_Khach_San <> :hid
              AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND k.Trang_Thai IN ('active', 'reference')
              AND EXISTS (SELECT 1 FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active')
        ");
        $stCand->execute([':hid' => $hotelId]);
        $cands = $stCand->fetchAll(PDO::FETCH_ASSOC);
        if (empty($cands)) {
            return ['source' => 'fallback_empty', 'model_used' => 'php_fallback', 'hotels' => []];
        }

        $amByHotel = [];
        foreach ($db->query("SELECT Ma_Khach_San, Ma_Tien_Nghi FROM KHACHSAN_TIENNGHI")->fetchAll(PDO::FETCH_ASSOC) as $ar) {
            $amByHotel[(int)$ar['Ma_Khach_San']][(int)$ar['Ma_Tien_Nghi']] = true;
        }

        $hasBaseCoords = (int)($baseH['Toa_Do_Uoc_Luong'] ?? 0) !== 1
            && is_numeric($baseH['Vi_Do'] ?? null) && is_numeric($baseH['Kinh_Do'] ?? null)
            && ((float)$baseH['Vi_Do'] != 0.0 || (float)$baseH['Kinh_Do'] != 0.0);
        $baseLat  = $hasBaseCoords ? (float)$baseH['Vi_Do'] : 0.0;
        $baseLng  = $hasBaseCoords ? (float)$baseH['Kinh_Do'] : 0.0;
        $baseType = trim((string)($baseH['Loai_Hinh'] ?? ''));
        $baseStar = (int)($baseH['So_Sao'] ?? 0);
        $baseTinh = (int)($baseH['Ma_Tinh_Thanh'] ?? 0);

        $scoredLocal = [];
        $scoredAll   = [];
        foreach ($cands as $c) {
            $cid = (int)$c['Ma_Khach_San'];
            $cAm = $amByHotel[$cid] ?? [];
            $inter = count(array_intersect_key($baseAm, $cAm));
            $union = count($baseAm + $cAm);
            $jacc  = $union > 0 ? ($inter / $union) : 0.0;

            $sameType = ($baseType !== '' && mb_strtolower(trim((string)($c['Loai_Hinh'] ?? '')), 'UTF-8') === mb_strtolower($baseType, 'UTF-8')) ? 1.0 : 0.0;
            $sameTinh = ((int)$c['Ma_Tinh_Thanh'] === $baseTinh) ? 1.0 : 0.0;
            $starSim  = ($baseStar > 0 && (int)($c['So_Sao'] ?? 0) > 0)
                ? max(0.0, 1.0 - abs($baseStar - (int)$c['So_Sao']) * 0.25)
                : 0.5;

            $distKm = null;
            if ($hasBaseCoords && (int)($c['Toa_Do_Uoc_Luong'] ?? 0) !== 1
                && is_numeric($c['Vi_Do'] ?? null) && is_numeric($c['Kinh_Do'] ?? null)
                && ((float)$c['Vi_Do'] != 0.0 || (float)$c['Kinh_Do'] != 0.0)) {
                $distKm = boGeoHaversineKm($baseLat, $baseLng, (float)$c['Vi_Do'], (float)$c['Kinh_Do']);
            }

            $geoBoost = $distKm !== null ? exp(-$distKm / 15.0) : ($sameTinh * 0.5);
            $score = 0.45 * $jacc + 0.25 * $sameType + 0.15 * $starSim + 0.15 * $geoBoost + (($c['Trang_Thai'] === 'active') ? 0.04 : 0.0);

            $tags = [];
            if ($sameType > 0) $tags[] = 'Cùng loại hình ' . $baseType;
            if ($distKm !== null && $distKm <= $maxDistanceKm) {
                $tags[] = 'Cách ' . number_format($distKm, 1, '.', '') . ' km';
            } elseif ($sameTinh > 0) {
                $tags[] = 'Cùng khu vực';
            }
            if ($inter >= 2) {
                $tags[] = 'Tiện nghi tương đồng';
            }
            if (empty($tags)) {
                $tags[] = 'Phân khúc tương đương';
            }

            $entry = [
                'id'          => $cid,
                'score'       => $score,
                'distance_km' => $distKm !== null ? round($distKm, 1) : null,
                'reason_vi'   => implode(' · ', array_slice($tags, 0, 2)),
            ];
            $scoredAll[] = $entry;
            if (($distKm !== null && $distKm <= $maxDistanceKm) || ($distKm === null && $sameTinh > 0)) {
                $scoredLocal[] = $entry;
            }
        }

        $cmpFn = static fn(array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['id'] <=> $b['id']);
        usort($scoredLocal, $cmpFn);
        usort($scoredAll, $cmpFn);

        $picked = array_slice($scoredLocal, 0, $limit);
        if (count($picked) < $limit) {
            $pickedIds = array_flip(array_column($picked, 'id'));
            foreach ($scoredAll as $sa) {
                if (!isset($pickedIds[$sa['id']])) {
                    $picked[] = $sa;
                    $pickedIds[$sa['id']] = true;
                    if (count($picked) >= $limit) {
                        break;
                    }
                }
            }
        }

        $dbMap = $enrichHotelsById(array_column($picked, 'id'));
        $out   = [];
        foreach ($picked as $pk) {
            if (!isset($dbMap[$pk['id']])) continue;
            $row = $dbMap[$pk['id']];
            $row['distance_km']       = $pk['distance_km'];
            $row['reason_vi']         = $pk['reason_vi'];
            $row['similarity_source'] = 'php_fallback';
            $out[] = $row;
        }
        return ['source' => 'php_similar_fallback', 'model_used' => 'php_structured_geo_fallback', 'hotels' => $out];
    } catch (Throwable $e) {
        return ['source' => 'error', 'model_used' => 'none', 'hotels' => []];
    }
}

/**
 * [BC179 Wave 2] Cầu nối thống nhất gọi gợi ý dịch vụ đi kèm (`:5000/api/service-recommendations` có PHP fallback).
 */
function boCallAiServiceRecommendations(PDO $db, int $hotelId, array $params = []): array
{
    if (!function_exists('brRecommendServicesForCheckout') && is_file(__DIR__ . '/booking-request-functions.php')) {
        require_once __DIR__ . '/booking-request-functions.php';
    }
    if (!function_exists('brRecommendServicesForCheckout')) {
        return ['source' => 'none', 'recommended' => [], 'other' => [], 'others' => [], 'included' => [], 'all_ranked' => [], 'default_selected' => false];
    }

    $roomId      = isset($params['room_type_id']) && (int)$params['room_type_id'] > 0 ? (int)$params['room_type_id'] : null;
    $roomTypeIds = is_array($params['room_type_ids'] ?? null) ? array_map('intval', $params['room_type_ids']) : [];
    $adults      = max(1, (int)($params['adults'] ?? 2));
    $children    = max(0, (int)($params['children'] ?? 0));
    $nights      = max(1, (int)($params['nights'] ?? 1));
    $rooms       = max(1, (int)($params['rooms'] ?? max(1, count($roomTypeIds))));
    $tripType    = trim((string)($params['trip_type'] ?? ''));
    $needs       = is_array($params['service_needs'] ?? null) ? $params['service_needs'] : [];
    $topK        = max(1, min(20, (int)($params['top_k'] ?? 4)));
    $svcBudget   = isset($params['service_budget']) && is_numeric($params['service_budget']) && (float)$params['service_budget'] >= 0
        ? (float)$params['service_budget']
        : null;
    $checkin     = isset($params['checkin']) && is_scalar($params['checkin']) ? trim((string)$params['checkin']) : null;
    $checkout    = isset($params['checkout']) && is_scalar($params['checkout'])
        ? trim((string)$params['checkout'])
        : (isset($params['checkout_date']) && is_scalar($params['checkout_date']) ? trim((string)$params['checkout_date']) : null);

    return brRecommendServicesForCheckout(
        $db,
        $hotelId,
        $roomId,
        $adults,
        $children,
        $nights,
        $tripType,
        $needs,
        $topK,
        $svcBudget,
        $checkout !== '' ? $checkout : null,
        $rooms,
        $roomTypeIds,
        $checkin !== '' ? $checkin : null
    );
}

/**
 * Chuẩn hóa chuỗi tìm kiếm không dấu phục vụ đối chiếu điểm đến / địa danh.
 */
function normalizeSearchAscii(string $text): string
{
    $s = mb_strtolower(trim($text), 'UTF-8');
    $map = [
        'á'=>'a','à'=>'a','ả'=>'a','ã'=>'a','ạ'=>'a','ă'=>'a','ắ'=>'a','ằ'=>'a','ẳ'=>'a','ẵ'=>'a','ặ'=>'a',
        'â'=>'a','ấ'=>'a','ầ'=>'a','ẩ'=>'a','ẫ'=>'a','ậ'=>'a','đ'=>'d',
        'é'=>'e','è'=>'e','ẻ'=>'e','ẽ'=>'e','ẹ'=>'e','ê'=>'e','ế'=>'e','ề'=>'e','ể'=>'e','ễ'=>'e','ệ'=>'e',
        'í'=>'i','ì'=>'i','ỉ'=>'i','ĩ'=>'i','ị'=>'i',
        'ó'=>'o','ò'=>'o','ỏ'=>'o','õ'=>'o','ọ'=>'o','ô'=>'o','ố'=>'o','ồ'=>'o','ổ'=>'o','ỗ'=>'o','ộ'=>'o',
        'ơ'=>'o','ớ'=>'o','ờ'=>'o','ở'=>'o','ỡ'=>'o','ợ'=>'o',
        'ú'=>'u','ù'=>'u','ủ'=>'u','ũ'=>'u','ụ'=>'u','ư'=>'u','ứ'=>'u','ừ'=>'u','ử'=>'u','ữ'=>'u','ự'=>'u',
        'ý'=>'y','ỳ'=>'y','ỷ'=>'y','ỹ'=>'y','ỵ'=>'y',
    ];
    $s = strtr($s, $map);
    $s = preg_replace('/[^a-z0-9\s]+/', ' ', $s);
    return trim((string)preg_replace('/\s+/', ' ', (string)$s));
}

/**
 * Xác định phạm vi điểm đến khi tìm theo từ khóa:
 * Phân biệt rõ khu vực đô thị (VD: TP. Hồ Chí Minh Ma_Tinh_Thanh=1) với ĐVHC sáp nhập (Ma_DVHC=2 gồm BR-VT/Hồ Tràm),
 * đồng thời hỗ trợ tìm không dấu và địa danh du lịch (Hồ Tràm, Phú Quốc, Đà Nẵng...).
 */
function resolveDestinationKeywordScope(PDO $db, string $keyword): array
{
    $norm = normalizeSearchAscii($keyword);
    if ($norm === '') {
        return ['matched_tinh_id' => 0, 'matched_tinh_name' => '', 'matched_dvhc_id' => 0, 'ascii_keyword' => ''];
    }
    $rows = $db->query("SELECT Ma_Tinh_Thanh, Ten_Tinh_Thanh, Ma_DVHC FROM TINH_THANH WHERE Trang_Thai='active'")->fetchAll(PDO::FETCH_ASSOC);
    $aliases = [
        'hcm' => 1, 'tp hcm' => 1, 'tphcm' => 1, 'sai gon' => 1, 'saigon' => 1, 'ho chi minh' => 1, 'tp ho chi minh' => 1, 'thanh pho ho chi minh' => 1,
        'hn' => 2, 'ha noi' => 2, 'hanoi' => 2, 'thu do ha noi' => 2,
        'dn' => 3, 'da nang' => 3, 'danang' => 3, 'tp da nang' => 3,
        'dl' => 4, 'da lat' => 4, 'dalat' => 4, 'tp da lat' => 4,
        'vt' => 6, 'vung tau' => 6, 'vungtau' => 6, 'ba ria vung tau' => 6, 'ho tram' => 6, 'hotram' => 6, 'long hai' => 6, 'xuyen moc' => 6,
        'bd' => 77, 'binh duong' => 77, 'binhduong' => 77, 'thu dau mot' => 77, 'thudaumot' => 77, 'thuan an' => 77, 'di an' => 77, 'ben cat' => 77, 'tan uyen' => 77,
    ];
    if (isset($aliases[$norm])) {
        foreach ($rows as $r) {
            if ((int)$r['Ma_Tinh_Thanh'] === $aliases[$norm]) {
                return [
                    'matched_tinh_id'   => (int)$r['Ma_Tinh_Thanh'],
                    'matched_tinh_name' => (string)$r['Ten_Tinh_Thanh'],
                    'matched_dvhc_id'   => (int)($r['Ma_DVHC'] ?? 0),
                    'ascii_keyword'     => $norm,
                ];
            }
        }
    }
    $normCompact = str_replace(' ', '', $norm);
    foreach ($rows as $r) {
        $tNorm = normalizeSearchAscii((string)$r['Ten_Tinh_Thanh']);
        $tCompact = str_replace(' ', '', $tNorm);
        if ($tNorm !== '' && ($norm === $tNorm || ($normCompact !== '' && $normCompact === $tCompact) || (strlen($norm) >= 4 && (strpos($tNorm, $norm) !== false || strpos($norm, $tNorm) !== false)))) {
            return [
                'matched_tinh_id'   => (int)$r['Ma_Tinh_Thanh'],
                'matched_tinh_name' => (string)$r['Ten_Tinh_Thanh'],
                'matched_dvhc_id'   => (int)($r['Ma_DVHC'] ?? 0),
                'ascii_keyword'     => $norm,
            ];
        }
    }
    return ['matched_tinh_id' => 0, 'matched_tinh_name' => '', 'matched_dvhc_id' => 0, 'ascii_keyword' => $norm];
}

function boGeoHaversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r = 6371.0;
    $p1 = deg2rad($lat1);
    $p2 = deg2rad($lat2);
    $dp = deg2rad($lat2 - $lat1);
    $dl = deg2rad($lng2 - $lng1);
    $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;
    return 2.0 * $r * asin(min(1.0, sqrt($a)));
}

function boGeoPointInRing(float $lat, float $lng, array $ring): bool
{
    $inside = false;
    $n = count($ring);
    if ($n < 3) {
        return false;
    }
    $j = $n - 1;
    for ($i = 0; $i < $n; $i++) {
        $xi = (float)$ring[$i][0];
        $yi = (float)$ring[$i][1];
        $xj = (float)$ring[$j][0];
        $yj = (float)$ring[$j][1];
        if ((($yi > $lat) !== ($yj > $lat))) {
            $denom = ($yj - $yi);
            if (abs($denom) < 1e-15) {
                $denom = 1e-15;
            }
            if ($lng < ($xj - $xi) * ($lat - $yi) / $denom + $xi) {
                $inside = !$inside;
            }
        }
        $j = $i;
    }
    return $inside;
}

function boGeoDistPointToSegmentKm(float $lat, float $lng, float $x1, float $y1, float $x2, float $y2): float
{
    $dx = $x2 - $x1;
    $dy = $y2 - $y1;
    $lenSq = $dx * $dx + $dy * $dy;
    $t = ($lenSq > 0.0) ? max(0.0, min(1.0, (($lng - $x1) * $dx + ($lat - $y1) * $dy) / $lenSq)) : 0.0;
    $px = $x1 + $t * $dx;
    $py = $y1 + $t * $dy;
    $dLatKm = ($lat - $py) * 111.32;
    $dLngKm = ($lng - $px) * 111.32 * cos(deg2rad($lat));
    return hypot($dLatKm, $dLngKm);
}

/**
 * Kiểm tra tọa độ khách sạn theo ranh giới lãnh thổ Việt Nam (GeoJSON MultiPolygon + hải đảo)
 * và đối chiếu mức độ phù hợp với Tỉnh/Thành phố đã chọn.
 */
function validateVietnamHotelLocation(float $lat, float $lng, int $maTinhThanh = 0, string $diaChi = ''): array
{
    static $boundaryFeatures = null;
    static $provinceMap = null;

    if ($boundaryFeatures === null) {
        $gjPath = dirname(__DIR__) . '/assets/data/vietnam-boundary.geojson';
        $raw = is_file($gjPath) ? @file_get_contents($gjPath) : false;
        $gj = is_string($raw) ? json_decode($raw, true) : null;
        $boundaryFeatures = is_array($gj['features'] ?? null) ? $gj['features'] : [];
    }
    if ($provinceMap === null) {
        $provPath = dirname(__DIR__) . '/assets/data/vietnam-provinces.json';
        $rawP = is_file($provPath) ? @file_get_contents($provPath) : false;
        $pm = is_string($rawP) ? json_decode($rawP, true) : null;
        $provinceMap = is_array($pm) ? $pm : [];
    }

    if (empty($boundaryFeatures)) {
        return [
            'valid'          => false,
            'in_vietnam'     => false,
            'province_match' => false,
            'needs_review'   => true,
            'warning'        => '',
            'message'        => 'Không thể tải dữ liệu ranh giới Việt Nam để xác thực tọa độ.',
        ];
    }

    $inVietnam = false;
    $minBorderDistKm = 99999.0;

    foreach ($boundaryFeatures as $feat) {
        $geom = $feat['geometry'] ?? null;
        if (!is_array($geom)) {
            continue;
        }
        $polys = (($geom['type'] ?? '') === 'Polygon')
            ? [$geom['coordinates'] ?? []]
            : ($geom['coordinates'] ?? []);

        foreach ($polys as $poly) {
            if (empty($poly[0]) || !is_array($poly[0])) {
                continue;
            }
            if (boGeoPointInRing($lat, $lng, $poly[0])) {
                $inHole = false;
                for ($h = 1, $hc = count($poly); $h < $hc; $h++) {
                    if (boGeoPointInRing($lat, $lng, $poly[$h])) {
                        $inHole = true;
                        break;
                    }
                }
                if (!$inHole) {
                    $inVietnam = true;
                    $minBorderDistKm = 0.0;
                    break 2;
                }
            }
            $ring = $poly[0];
            for ($i = 0, $rc = count($ring) - 1; $i < $rc; $i++) {
                $d = boGeoDistPointToSegmentKm(
                    $lat, $lng,
                    (float)$ring[$i][0], (float)$ring[$i][1],
                    (float)$ring[$i + 1][0], (float)$ring[$i + 1][1]
                );
                if ($d < $minBorderDistKm) {
                    $minBorderDistKm = $d;
                }
            }
        }
    }

    // Cho phép dung sai ven biển/hải đảo <= 2.5 km cho các resort sát bờ biển; ngoài ra từ chối
    if (!$inVietnam && $minBorderDistKm <= 2.5) {
        $inVietnam = true;
    }

    if (!$inVietnam) {
        return [
            'valid'          => false,
            'in_vietnam'     => false,
            'province_match' => false,
            'needs_review'   => true,
            'border_dist_km' => round($minBorderDistKm, 2),
            'warning'        => '',
            'message'        => sprintf(
                'Tọa độ (%.6f, %.6f) nằm ngoài lãnh thổ Việt Nam (cách ranh giới ~%.1f km). Hệ thống từ chối lưu vị trí này.',
                $lat, $lng, $minBorderDistKm
            ),
        ];
    }

    $provinceMatch = true;
    $warning = '';
    $message = 'Tọa độ nằm trong ranh giới Việt Nam (chưa xác minh tự động đến số nhà, cần kiểm duyệt địa chỉ thực tế).';

    if ($maTinhThanh > 0 && isset($provinceMap[(string)$maTinhThanh])) {
        $pInfo = $provinceMap[(string)$maTinhThanh];
        $pName = (string)($pInfo['name'] ?? 'tỉnh/thành đã chọn');
        $pLat = (float)($pInfo['lat'] ?? 0);
        $pLng = (float)($pInfo['lng'] ?? 0);
        $pRad = (float)($pInfo['radius_km'] ?? 60);
        $distProv = round(boGeoHaversineKm($lat, $lng, $pLat, $pLng), 1);

        if ($distProv > $pRad) {
            $provinceMatch = false;
            $warning = sprintf(
                'Cảnh báo: Tọa độ (%.6f, %.6f) nằm trong Việt Nam nhưng cách trung tâm %s ~%.1f km (vượt bán kính %s km) và chưa xác minh khớp địa chỉ "%s". Yêu cầu kiểm duyệt trước khi công khai.',
                $lat, $lng, $pName, $distProv, (string)$pRad, trim($diaChi)
            );
            $message = $warning;
        } else {
            $message = sprintf(
                'Tọa độ thuộc ranh giới Việt Nam, khu vực %s (~%.1f km từ trung tâm; chưa xác minh tự động theo địa chỉ "%s", cần kiểm duyệt).',
                $pName, $distProv, trim($diaChi)
            );
        }
    } else {
        $provinceMatch = false;
        $warning = 'Không thể xác minh tự động tọa độ với Tỉnh/Thành phố đã chọn. Yêu cầu kiểm duyệt vị trí.';
        $message = $warning;
    }

    return [
        'valid'          => true,
        'in_vietnam'     => true,
        'province_match' => $provinceMatch,
        'needs_review'   => true,
        'border_dist_km' => round($minBorderDistKm, 2),
        'warning'        => $warning,
        'message'        => $message,
    ];
}

/**
 * [BC176] Tải danh sách 41 địa danh du lịch đã xác minh tọa độ OSM/Wikidata từ bảng DIA_DANH_DU_LICH.
 */
if (!function_exists('boLoadActiveLandmarks')) {
    function boLoadActiveLandmarks(PDO $db): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        try {
            $sql = "
                SELECT d.Ma_Dia_Danh, d.Ma_Code, d.Ma_Tinh_Thanh, d.Ma_DVHC,
                       d.Ten_Dia_Danh, d.Ten_Tieng_Anh, d.Slug, d.Ten_Khong_Dau,
                       d.Tu_Khoa_Tim_Kiem, d.Loai_Dia_Danh, d.Khu_Vuc_Du_Lich,
                       d.Vi_Do, d.Kinh_Do, d.Ban_Kinh_Mac_Dinh_Km, d.Uu_Tien_Hien_Thi,
                       COALESCE(tt.Ten_Tinh_Thanh, d.Khu_Vuc_Du_Lich) AS Ten_Tinh_Thanh
                FROM   dia_danh_du_lich d
                LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = d.Ma_Tinh_Thanh
                WHERE  d.Trang_Thai = 'active'
                ORDER  BY d.Uu_Tien_Hien_Thi ASC, d.Ma_Dia_Danh ASC
            ";
            $cache = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            $cache = [];
        }
        return $cache;
    }
}

/**
 * [BC176] Tra cứu địa danh theo Ma_Dia_Danh hoặc Slug.
 */
if (!function_exists('boGetLandmarkByIdOrSlug')) {
    function boGetLandmarkByIdOrSlug(PDO $db, int $landmarkId = 0, string $slug = ''): ?array
    {
        $slugClean = strtolower(trim($slug));
        if ($landmarkId <= 0 && $slugClean === '') {
            return null;
        }
        foreach (boLoadActiveLandmarks($db) as $lm) {
            if ($landmarkId > 0 && (int)$lm['Ma_Dia_Danh'] === $landmarkId) {
                return $lm;
            }
            if ($slugClean !== '' && strtolower((string)$lm['Slug']) === $slugClean) {
                return $lm;
            }
        }
        return null;
    }
}

/**
 * [BC176] Nhận diện truy vấn tự nhiên có nhắc địa danh (có dấu hoặc không dấu),
 * ví dụ: "Khách sạn gần Đại Nam", "gần chợ Đà Lạt", "gần Bãi Sau Vũng Tàu", "gần biển Mỹ Khê",
 * "gần Hồ Hoàn Kiếm", "gần Bến Thành".
 */
if (!function_exists('boResolveLandmarkFromQuery')) {
    function boResolveLandmarkFromQuery(PDO $db, string $rawQuery, bool $requireNearPrefixForBroadAreas = false): ?array
    {
        $qNorm = normalizeSearchAscii($rawQuery);
        if ($qNorm === '' || strlen($qNorm) < 3) {
            return null;
        }

        // Bóc tiền tố loại hình tùy chọn + từ chỉ sự gần kề
        $inferredType = '';
        $hasNearPrefix = false;
        $stripped = $qNorm;
        if (preg_match('/^(khach san|resort|homestay|biet thu|villa|can ho|hostel|phong|cho nghi|nha nghi)\s+(.+)$/', $stripped, $mType)) {
            $typeToken = $mType[1];
            $rest = trim($mType[2]);
            $typeMap = [
                'khach san' => 'Khách sạn',
                'resort'    => 'Resort',
                'homestay'  => 'Homestay',
                'biet thu'  => 'Biệt thự',
                'villa'     => 'Biệt thự',
                'can ho'    => 'Căn hộ',
                'hostel'    => 'Hostel',
            ];
            if (isset($typeMap[$typeToken])) {
                $inferredType = $typeMap[$typeToken];
            }
            $stripped = $rest;
        }
        if (preg_match('/^(?:o\s+)?(?:gan khu vuc|gan khu|khu vuc|gan|quanh|near|close to)\s+(.+)$/', $stripped, $mNear)) {
            $hasNearPrefix = true;
            $stripped = trim($mNear[1]);
        }

        if ($stripped === '' || strlen($stripped) < 3) {
            return null;
        }

        // Không nuốt tên tỉnh/thành thuần túy như "Bình Dương", "Đà Lạt", "Vũng Tàu", "TP.HCM", "Hà Nội", "Đà Nẵng"
        $pureCityTokens = [
            'tp hcm', 'tphcm', 'ho chi minh', 'tp ho chi minh', 'sai gon', 'saigon',
            'ha noi', 'hanoi', 'da nang', 'danang', 'da lat', 'dalat',
            'vung tau', 'vungtau', 'binh duong', 'binhduong',
            'nha trang', 'phu quoc', 'hoi an', 'ha long', 'sa pa', 'sapa', 'hue', 'can tho', 'ninh binh',
        ];
        if (!$hasNearPrefix && in_array($stripped, $pureCityTokens, true)) {
            return null;
        }

        // Các tên quận/thành phố rộng trong Bình Dương khi không có "gần" nên tìm toàn tỉnh/địa chỉ thay vì khóa bán kính địa danh
        $broadDistrictTokens = ['thu dau mot', 'thuan an', 'di an'];
        if ($requireNearPrefixForBroadAreas && !$hasNearPrefix && in_array($stripped, $broadDistrictTokens, true)) {
            return null;
        }

        $landmarks = boLoadActiveLandmarks($db);
        if (empty($landmarks)) {
            return null;
        }

        $bestMatch = null;
        $bestScore = 0;

        foreach ($landmarks as $lm) {
            $candidates = [];
            $tenAscii = normalizeSearchAscii((string)($lm['Ten_Khong_Dau'] ?: $lm['Ten_Dia_Danh']));
            if ($tenAscii !== '') $candidates[] = $tenAscii;
            $slugSpace = str_replace('-', ' ', strtolower((string)$lm['Slug']));
            if ($slugSpace !== '') $candidates[] = $slugSpace;
            $kwRaw = (string)($lm['Tu_Khoa_Tim_Kiem'] ?? '');
            if ($kwRaw !== '') {
                foreach (explode(',', $kwRaw) as $kwPiece) {
                    $kp = normalizeSearchAscii($kwPiece);
                    if ($kp !== '' && strlen($kp) >= 4) {
                        // Bỏ tiền tố "gan " trong từ khóa nếu có
                        $kpClean = preg_replace('/^gan\s+/', '', $kp);
                        if ($kpClean !== '' && strlen($kpClean) >= 4) {
                            $candidates[] = $kpClean;
                        }
                    }
                }
            }
            $candidates = array_values(array_unique($candidates));

            foreach ($candidates as $cand) {
                // Tránh trùng tên tỉnh thuần
                if (in_array($cand, $pureCityTokens, true)) {
                    continue;
                }
                $score = 0;
                if ($stripped === $cand) {
                    $score = 1000 + strlen($cand);
                } elseif (strlen($cand) >= 5 && preg_match('/(?:^|\s)' . preg_quote($cand, '/') . '(?:\s|$)/', $stripped)) {
                    $score = 700 + strlen($cand);
                } elseif (strlen($stripped) >= 5 && preg_match('/(?:^|\s)' . preg_quote($stripped, '/') . '(?:\s|$)/', $cand)) {
                    $score = 600 + strlen($stripped);
                } elseif ($hasNearPrefix && strlen($cand) >= 6 && strpos($stripped, $cand) !== false) {
                    $score = 500 + strlen($cand);
                }
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestMatch = $lm;
                }
            }
        }

        if ($bestMatch !== null) {
            $bestMatch['inferred_property_type'] = $inferredType;
            $bestMatch['had_near_prefix']        = $hasNearPrefix;
            $bestMatch['matched_core_query']     = $stripped;
        }
        return $bestMatch;
    }
}

/**
 * [BC176] Tải cấu hình giường cấu trúc từ LOAI_PHONG_GIUONG + LOAI_GIUONG_CHUAN cho danh sách Ma_Loai_Phong (1 truy vấn bulk).
 */
if (!function_exists('boGetRoomBedConfigsBatch')) {
    function boGetRoomBedConfigsBatch(PDO $conn, array $roomIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $roomIds), static fn($v) => $v > 0)));
        if (empty($ids)) {
            return [];
        }
        $out = [];
        try {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $sql = "
                SELECT lpg.Ma_Loai_Phong, lpg.Nhom_Cau_Hinh, lpg.So_Luong_Giuong,
                       lpg.Vi_Tri_Phong_Ngu, lpg.Ghi_Chu,
                       lgc.Ma_Loai_Giuong, lgc.Ma_Code, lgc.Ten_Tieng_Viet, lgc.Ten_Tieng_Anh,
                       lgc.Kich_Thuoc_Tham_Khao, lgc.Goi_Y_Suc_Chua_Nguoi, lgc.La_Giuong_Phu, lgc.Thu_Tu_Hien_Thi
                FROM   loai_phong_giuong lpg
                JOIN   loai_giuong_chuan lgc ON lgc.Ma_Loai_Giuong = lpg.Ma_Loai_Giuong
                WHERE  lpg.Ma_Loai_Phong IN ($ph)
                  AND  lpg.So_Luong_Giuong > 0
                ORDER  BY lpg.Ma_Loai_Phong ASC, lpg.Nhom_Cau_Hinh ASC, lgc.Thu_Tu_Hien_Thi ASC
            ";
            $st = $conn->prepare($sql);
            $st->execute($ids);
            $rowsByRoom = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rid = (int)$r['Ma_Loai_Phong'];
                $grp = max(1, (int)$r['Nhom_Cau_Hinh']);
                $rowsByRoom[$rid][$grp][] = [
                    'bed_type_id' => (int)$r['Ma_Loai_Giuong'],
                    'code'        => (string)$r['Ma_Code'],
                    'label_vi'    => (string)$r['Ten_Tieng_Viet'],
                    'label_en'    => (string)$r['Ten_Tieng_Anh'],
                    'size_hint'   => (string)($r['Kich_Thuoc_Tham_Khao'] ?? ''),
                    'qty'         => (int)$r['So_Luong_Giuong'],
                    'cap'         => (int)$r['Goi_Y_Suc_Chua_Nguoi'],
                    'is_extra'    => ((int)$r['La_Giuong_Phu'] === 1),
                    'location'    => trim((string)($r['Vi_Tri_Phong_Ngu'] ?? '')),
                ];
            }

            foreach ($rowsByRoom as $rid => $groups) {
                ksort($groups);
                $groupTexts = [];
                $maxBedsAny = 0;
                $primaryBeds = 0;
                $codes = [];
                $hasTwinGroup = false;
                $hasDoubleLike = false;
                $firstGroupIdx = null;
                foreach ($groups as $gIdx => $items) {
                    if ($firstGroupIdx === null) {
                        $firstGroupIdx = $gIdx;
                    }
                    $parts = [];
                    $gBeds = 0;
                    $gSingles = 0;
                    foreach ($items as $bi) {
                        $lblLower = mb_strtolower($bi['label_vi'], 'UTF-8');
                        // Giữ hoa cho King / Queen / Sofa
                        $lblNice = str_replace(['giường king', 'giường queen', 'sofa giường'], ['giường King', 'giường Queen', 'sofa giường'], $lblLower);
                        $parts[] = $bi['qty'] . ' ' . $lblNice;
                        $gBeds += $bi['qty'];
                        $codes[$bi['code']] = true;
                        if ($bi['code'] === 'single') {
                            $gSingles += $bi['qty'];
                        }
                        if (in_array($bi['code'], ['double', 'queen', 'king'], true)) {
                            $hasDoubleLike = true;
                        }
                    }
                    if ($gSingles >= 2) {
                        $hasTwinGroup = true;
                    }
                    if ($gIdx === $firstGroupIdx) {
                        $primaryBeds = $gBeds;
                    }
                    if ($gBeds > $maxBedsAny) {
                        $maxBedsAny = $gBeds;
                    }
                    $groupTexts[] = implode(' + ', $parts);
                }

                $out[$rid] = [
                    'groups'              => $groups,
                    'primary_items'       => $groups[$firstGroupIdx] ?? [],
                    'summary_vi'          => implode(' hoặc ', $groupTexts),
                    'total_beds_primary'  => $primaryBeds,
                    'max_beds_any_group'  => $maxBedsAny,
                    'is_flexible'         => (count($groups) > 1),
                    'bed_codes'           => array_keys($codes),
                    'has_twin_group'      => $hasTwinGroup,
                    'has_double_like'     => $hasDoubleLike,
                ];
            }
        } catch (Throwable $e) {
            return [];
        }
        return $out;
    }
}

/**
 * [BC176] Tính bộ thẻ lọc giường & hạng phòng chuẩn (canonical bed tokens) cho 1 dòng LOAI_PHONG.
 */
if (!function_exists('boBuildRoomBedTags')) {
    function boBuildRoomBedTags(array $roomRow, ?array $bedCfg = null): array
    {
        $tags = [];
        $hang = trim((string)($roomRow['Hang_Phong_Chuan'] ?? ''));
        $maxA = (int)($roomRow['So_Nguoi_Lon_Toi_Da'] ?? 0);
        $rawC = $roomRow['So_Tre_Em_Toi_Da'] ?? null;
        $maxC = ($rawC === null || $rawC === '') ? 0 : max(0, (int)$rawC);
        $totalCap = (isset($roomRow['Tong_Suc_Chua_Toi_Da']) && $roomRow['Tong_Suc_Chua_Toi_Da'] !== null && (int)$roomRow['Tong_Suc_Chua_Toi_Da'] > 0)
            ? (int)$roomRow['Tong_Suc_Chua_Toi_Da']
            : ($maxA + $maxC);
        $bedTextAsc = normalizeSearchAscii((string)($roomRow['Loai_Giuong'] ?? ''));
        $nameAsc    = normalizeSearchAscii((string)($roomRow['Ten_Loai_Phong'] ?? ''));

        if ($bedCfg !== null && !empty($bedCfg['bed_codes'])) {
            $codes = array_map(static fn($c): string => strtolower(trim((string)$c)), (array)$bedCfg['bed_codes']);
            // [BC180 WP4 AUD-180-08] Ánh xạ chính xác từng mã giường chuẩn (KHÔNG gộp mù king/queen thành double
            // để lọc required='double' trên KS#2 chỉ có King không trả về giường không khớp; nhu cầu "double hoặc king" dùng OR semantics!)
            $hasTwinGroup = !empty($bedCfg['has_twin_group'])
                || in_array('twin', $codes, true);
            if (!$hasTwinGroup && !empty($bedCfg['groups']) && is_array($bedCfg['groups'])) {
                foreach ($bedCfg['groups'] as $_bg) {
                    $singleCnt = 0;
                    foreach ((array)($_bg['items'] ?? []) as $_bi) {
                        if (strtolower(trim((string)($_bi['code'] ?? ''))) === 'single') {
                            $singleCnt += (int)($_bi['so_luong'] ?? 0);
                        }
                    }
                    if ($singleCnt >= 2) {
                        $hasTwinGroup = true;
                        break;
                    }
                }
            }
            if (in_array('double', $codes, true))   $tags['double'] = true;
            if ($hasTwinGroup)                      $tags['twin'] = true;
            if (in_array('king', $codes, true))     $tags['king'] = true;
            if (in_array('queen', $codes, true))    $tags['queen'] = true;
            if (in_array('single', $codes, true))   $tags['single'] = true;
            if (in_array('bunk', $codes, true))     $tags['bunk'] = true;
            if (in_array('sofa_bed', $codes, true)) $tags['sofa_bed'] = true;
            if (in_array('extra_bed', $codes, true)) $tags['extra_bed'] = true;
            $maxBedsInCfg = (int)($bedCfg['max_beds_any_group'] ?? $bedCfg['total_beds_primary'] ?? 0);
            if ($maxBedsInCfg >= 2) {
                $tags['multi_bed'] = true;
            }
        } else {
            // Fallback khi loại phòng chưa có dòng trong loai_phong_giuong
            if (preg_match('/giuong doi|queen|king|giuong lon|double/', $bedTextAsc)) $tags['double'] = true;
            if (preg_match('/2\s*giuong don|hai giuong don|twin/', $bedTextAsc) || $hang === 'Twin') $tags['twin'] = true;
            if (strpos($bedTextAsc, 'king') !== false) $tags['king'] = true;
            if (strpos($bedTextAsc, 'queen') !== false) $tags['queen'] = true;
            if (strpos($bedTextAsc, 'giuong don') !== false || strpos($bedTextAsc, 'single') !== false) $tags['single'] = true;
            if (strpos($bedTextAsc, 'giuong tang') !== false || strpos($bedTextAsc, 'bunk') !== false) $tags['bunk'] = true;
            if (strpos($bedTextAsc, 'sofa') !== false) $tags['sofa_bed'] = true;
            if (preg_match('/\b[2-9]\s*giuong|\+/', $bedTextAsc)) $tags['multi_bed'] = true;
        }

        if ($hang === 'Twin') {
            $tags['twin'] = true;
        }
        if (in_array($hang, ['Family Room', 'Family Suite', 'Quadruple', 'Villa', 'Apartment'], true)
            || $maxA >= 4
            || ($maxA >= 2 && $maxC >= 2)
        ) {
            $tags['family'] = true;
        }
        if ($hang === 'Connecting Room' || strpos($nameAsc, 'connecting') !== false || strpos($nameAsc, 'thong nhau') !== false) {
            $tags['connecting'] = true;
        }
        if ((int)($roomRow['Cho_Phep_Giuong_Phu'] ?? 0) === 1) {
            $tags['extra_bed'] = true;
        }
        if ($totalCap >= 5) {
            $tags['large_group'] = true;
        }

        return array_keys($tags);
    }
}

if (!function_exists('boFormatRoomCapacityLabelVi')) {
    /**
     * [BC178] Nhãn sức chứa phòng tiếng Việt trung thực 100% theo mô hình 4 trạng thái
     * (KHÔNG bịa 2 hoặc 4 người lớn khi NULL, KHÔNG bao giờ in '0 người lớn' / '0 NL'):
     * - Có So_Nguoi_Lon_Toi_Da (>0): "Tối đa X người lớn[, Y trẻ em] [(tổng tối đa T khách)]"
     * - Chỉ có Tong_Suc_Chua_Toi_Da (>0), So_Nguoi_Lon_Toi_Da IS NULL: "Tối đa T khách (chưa tách giới hạn người lớn)"
     * - Cả hai đều NULL: "Chưa công bố sức chứa"
     */
    function boFormatRoomCapacityLabelVi(array $roomRow): string
    {
        if (function_exists('boFormatRoomCapacitySummaryText')) {
            return boFormatRoomCapacitySummaryText($roomRow);
        }
        $rawA = $roomRow['So_Nguoi_Lon_Toi_Da'] ?? null;
        $rawC = $roomRow['So_Tre_Em_Toi_Da'] ?? null;
        $rawT = $roomRow['Tong_Suc_Chua_Toi_Da'] ?? null;

        $hasA = ($rawA !== null && $rawA !== '' && is_numeric($rawA) && (int)$rawA > 0);
        $hasC = ($rawC !== null && $rawC !== '' && is_numeric($rawC) && (int)$rawC >= 0);
        $hasT = ($rawT !== null && $rawT !== '' && is_numeric($rawT) && (int)$rawT > 0);

        if ($hasA) {
            $txt = 'Tối đa ' . (int)$rawA . ' người lớn';
            if ($hasC && (int)$rawC > 0) {
                $txt .= ', ' . (int)$rawC . ' trẻ em';
                if ($hasT && (int)$rawT !== ((int)$rawA + (int)$rawC)) {
                    $txt .= ' (tổng tối đa ' . (int)$rawT . ' khách)';
                }
            } elseif ($hasT && (int)$rawT !== (int)$rawA) {
                $txt .= ' (tổng tối đa ' . (int)$rawT . ' khách)';
            }
            return $txt;
        }
        if ($hasT) {
            return 'Tối đa ' . (int)$rawT . ' khách (chưa tách giới hạn người lớn)';
        }
        return 'Chưa công bố sức chứa';
    }
}

/**
 * [BC176 / BC177] Định dạng chuỗi mô tả giường + sức chứa tiếng Việt sạch, tự nhiên từ LOAI_PHONG_GIUONG.
 */
if (!function_exists('boFormatRoomBedSummaryVi')) {
    function boFormatRoomBedSummaryVi(array $roomRow, ?array $bedCfg = null, bool $includeGuests = false): string
    {
        $bedSummary = '';
        if ($bedCfg !== null && !empty($bedCfg['summary_vi'])) {
            $bedSummary = (string)$bedCfg['summary_vi'];
        } elseif (!empty($roomRow['Loai_Giuong'])) {
            $bedSummary = trim((string)$roomRow['Loai_Giuong']);
        }
        if (!$includeGuests) {
            return $bedSummary;
        }
        $guestPart = boFormatRoomCapacityLabelVi($roomRow);
        return $bedSummary !== '' ? ($bedSummary . ' · ' . $guestPart) : $guestPart;
    }
}

/**
 * [BC176] Render icon giường theo đúng ngữ nghĩa số lượng & loại giường (KHÔNG gán cứng 1 icon giường đơn cho phòng Twin/Quad/Family!).
 */
if (!function_exists('boRenderRoomBedIconsHtml')) {
    function boRenderRoomBedIconsHtml(array $roomRow, ?array $bedCfg = null): string
    {
        $summary = boFormatRoomBedSummaryVi($roomRow, $bedCfg, false);
        if ($summary === '') {
            return '';
        }
        $icons = [];
        if ($bedCfg !== null && !empty($bedCfg['primary_items'])) {
            foreach ($bedCfg['primary_items'] as $bi) {
                $code = (string)$bi['code'];
                $qty  = max(1, min(4, (int)$bi['qty']));
                if ($code === 'king') {
                    for ($i = 0; $i < $qty; $i++) {
                        $icons[] = '<span class="bo-bed-glyph bo-bed-glyph--king" title="Giường King"><i class="fa-solid fa-bed" aria-hidden="true"></i><i class="fa-solid fa-crown bo-bed-glyph__sup" aria-hidden="true"></i></span>';
                    }
                } elseif ($code === 'bunk') {
                    for ($i = 0; $i < $qty; $i++) {
                        $icons[] = '<i class="fa-solid fa-layer-group bo-bed-glyph" title="Giường tầng" aria-hidden="true"></i>';
                    }
                } elseif ($code === 'sofa_bed') {
                    for ($i = 0; $i < $qty; $i++) {
                        $icons[] = '<i class="fa-solid fa-couch bo-bed-glyph" title="Sofa giường" aria-hidden="true"></i>';
                    }
                } elseif ($code === 'single') {
                    for ($i = 0; $i < $qty; $i++) {
                        $icons[] = '<i class="fa-solid fa-bed bo-bed-glyph bo-bed-glyph--single" title="Giường đơn" aria-hidden="true"></i>';
                    }
                } else {
                    for ($i = 0; $i < $qty; $i++) {
                        $icons[] = '<i class="fa-solid fa-bed bo-bed-glyph bo-bed-glyph--double" title="' . e((string)$bi['label_vi']) . '" aria-hidden="true"></i>';
                    }
                }
            }
        } else {
            $icons[] = '<i class="fa-solid fa-bed bo-bed-glyph" aria-hidden="true"></i>';
        }
        $iconsHtml = '<span class="bo-bed-icons" aria-hidden="true">' . implode('', array_slice($icons, 0, 4)) . '</span>';
        return '<span class="bo-bed-spec">' . $iconsHtml . '<span>' . e($summary) . '</span></span>';
    }
}

/**
 * [BC176 / BC177] Tải phân loại pháp y (Phan_Loai_Phap_Y) & vai trò hình ảnh (Vai_Tro_Anh) theo lô
 * từ QUAN_TRI_BAN_QUYEN_ANH (1 truy vấn bulk).
 */
if (!function_exists('boGetImageRolesBatch')) {
    function boGetImageRolesBatch(PDO $conn, array $paths): array
    {
        $cleanPaths = [];
        foreach ($paths as $raw) {
            $p = ltrim(str_replace('\\', '/', trim((string)$raw)), '/');
            if ($p === '') continue;
            $cleanPaths[$p] = true;
            if (strpos($p, 'assets/') !== 0) {
                $cleanPaths['assets/images/hotels/' . $p] = true;
                $cleanPaths['assets/images/rooms/' . $p]  = true;
            }
        }
        if (empty($cleanPaths)) {
            return [];
        }
        $out = [];
        $list = array_keys($cleanPaths);
        $ph = implode(',', array_fill(0, count($list), '?'));
        try {
            $st = $conn->prepare("
                SELECT Duong_Dan_Anh, Vai_Tro_Anh, Phan_Loai_Phap_Y, Nhom_Phong_Thu_Vien,
                       Trang_Thai_Ban_Quyen, Can_Ghi_Nguon_Tac_Gia, Giay_Phep,
                       Ghi_Chu_Tac_Gia, Tac_Gia_Anh, Url_Trang_Nguon
                FROM   QUAN_TRI_BAN_QUYEN_ANH
                WHERE  Duong_Dan_Anh IN ($ph)
            ");
            $st->execute($list);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = ltrim(str_replace('\\', '/', trim((string)$r['Duong_Dan_Anh'])), '/');
                if ($k !== '') {
                    $out[$k] = $r;
                }
            }
        } catch (Throwable $e) {
            try {
                $st = $conn->prepare("
                    SELECT Duong_Dan_Anh, Vai_Tro_Anh, Nhom_Phong_Thu_Vien, Trang_Thai_Ban_Quyen,
                           Can_Ghi_Nguon_Tac_Gia, Giay_Phep, Ghi_Chu_Tac_Gia
                    FROM   QUAN_TRI_BAN_QUYEN_ANH
                    WHERE  Duong_Dan_Anh IN ($ph)
                ");
                $st->execute($list);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $k = ltrim(str_replace('\\', '/', trim((string)$r['Duong_Dan_Anh'])), '/');
                    if ($k !== '') {
                        $out[$k] = $r;
                    }
                }
            } catch (Throwable $e2) {
                return [];
            }
        }
        return $out;
    }
}

if (!function_exists('boLookupImageRoleNote')) {
    /**
     * [BC177] Trả về chú thích công bố ảnh chụp minh họa trung thực theo QUAN_TRI_BAN_QUYEN_ANH.Phan_Loai_Phap_Y:
     * - REAL_GENERIC_ROOM_PHOTO  -> "Ảnh chụp minh họa loại phòng"
     * - REAL_GENERIC_HOTEL_PHOTO -> "Ảnh chụp minh họa chỗ nghỉ"
     * - REAL_PROPERTY_PHOTO / REAL_ROOM_PHOTO -> "" (không thêm nhãn thừa; ghi nguồn CC tinh tế trong lightbox nếu cần)
     */
    function boLookupImageRoleNote(?string $rawPath, array $rolesMap): string
    {
        $p = ltrim(str_replace('\\', '/', trim((string)$rawPath)), '/');
        if ($p === '') return '';
        $row = $rolesMap[$p]
            ?? $rolesMap['assets/images/hotels/' . $p]
            ?? $rolesMap['assets/images/rooms/' . $p]
            ?? null;
        $forensic = strtoupper(trim((string)($row['Phan_Loai_Phap_Y'] ?? '')));
        if ($forensic === 'REAL_GENERIC_ROOM_PHOTO') {
            return 'Ảnh chụp minh họa loại phòng';
        }
        if ($forensic === 'REAL_GENERIC_HOTEL_PHOTO') {
            return 'Ảnh chụp minh họa chỗ nghỉ';
        }
        if (in_array($forensic, ['REAL_PROPERTY_PHOTO', 'REAL_ROOM_PHOTO', 'REAL_AMENITY_PHOTO'], true)) {
            return '';
        }
        $role = (string)($row['Vai_Tro_Anh'] ?? '');
        if ($role === 'shared_room_illustration' || $role === 'shared_bed_illustration' || strpos($p, 'room_library/') !== false) {
            return 'Ảnh chụp minh họa loại phòng';
        }
        if ($role === 'illustrative_hotel_cover') {
            return 'Ảnh chụp minh họa chỗ nghỉ';
        }
        return '';
    }
}

require_once __DIR__ . '/search-demand-functions.php';
