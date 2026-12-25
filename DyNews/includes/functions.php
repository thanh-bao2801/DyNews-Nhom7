
<?php

// Chuyển dữ liệu thành HTML an toàn khi hiển thị
function e($value)
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

// Chuyển hướng sang trang khác
if (!function_exists('redirectTo')) {
    function redirectTo($url)
    {
        header("Location: " . $url);
        exit;
    }
}

// Tạo chuỗi ngẫu nhiên bảo mật
function generateToken($length = 32)
{
    return strtoupper(bin2hex(random_bytes($length)));
}

// Kiểm tra mật khẩu có đủ độ dài
function validatePassword($password)
{
    return strlen($password) >= 8;
}

// Định dạng ngày tháng
function formatDateTime($date)
{

    if (empty($date)) {
        return '';
    }

    return date("d/m/Y H:i:s", strtotime($date));
}

// Định dạng chỉ ngày: dd/mm/yyyy (dùng cho ngày sinh, ngày tham gia...). Rỗng/không hợp lệ -> ''
function formatDateOnly($date)
{
    if (empty($date) || $date === '0000-00-00' || $date === '0000-00-00 00:00:00') {
        return '';
    }

    $timestamp = strtotime((string)$date);

    return $timestamp === false ? '' : date('d/m/Y', $timestamp);
}

// Định dạng ngày giờ gọn: dd/mm/yyyy HH:mm (không hiện giây). Rỗng/không hợp lệ -> ''
function formatDateTimeShort($date)
{
    if (empty($date) || $date === '0000-00-00 00:00:00') {
        return '';
    }

    $timestamp = strtotime((string)$date);

    return $timestamp === false ? '' : date('d/m/Y H:i', $timestamp);
}

// Chuyển ngày người dùng nhập (dd/mm/yyyy hoặc yyyy-mm-dd) sang yyyy-mm-dd để lưu CSDL.
// Trả về '' nếu để trống, null nếu sai định dạng hoặc ngày không tồn tại.
function parseDateInput($input)
{
    $input = trim((string)$input);

    if ($input === '') {
        return '';
    }

    foreach (['!d/m/Y', '!Y-m-d'] as $format) {
        $dt = DateTime::createFromFormat($format, $input);
        $errors = DateTime::getLastErrors();
        $hasErrors = is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);

        // Năm phải đủ 4 chữ số (tránh nhập 5/3/90 bị hiểu thành năm 0090)
        if ($dt && !$hasErrors && (int)$dt->format('Y') >= 1000) {
            return $dt->format('Y-m-d');
        }
    }

    return null;
}

// Tên tiếng Việt của trạng thái bài viết: echo post_status_label($post['status']);
function post_status_label($status)
{
    $labels = [
        'draft'     => 'Nháp',
        'pending'   => 'Chờ duyệt',
        'published' => 'Đã đăng',
        'rejected'  => 'Bị từ chối',
        'hidden'    => 'Đã ẩn',
    ];
    return $labels[$status] ?? $status;
}

function formatIpAddress(?string $ip): string
{
    if ($ip === null || trim($ip) === '') {
        return 'Không xác định';
    }

    if ($ip === '::1') {
        return '127.0.0.1 (Localhost)';
    }

    return $ip;
}

// Tạo hoặc lấy CSRF Token từ Session
function csrf_token()
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

// Tạo input ẩn chứa CSRF Token
function csrf_field()
{
    return '<input type="hidden" name="csrf_token" value="' .
        e(csrf_token()) .
        '">';
}

// Kiểm tra CSRF Token gửi lên có hợp lệ không
function csrf_verify($token)
{
    if (
        empty($_SESSION['csrf_token']) ||
        !is_string($token) ||
        !hash_equals($_SESSION['csrf_token'], $token)
    ) {
        return false;
    }

    return true;
}

// Tạo chuỗi slug URL không dấu từ chuỗi tiếng Việt
function createSlug($text, $default = '')
{
    $slug = mb_strtolower(trim((string)$text), 'UTF-8');

    $vietnameseMap = [
        'à' => 'a',
        'á' => 'a',
        'ạ' => 'a',
        'ả' => 'a',
        'ã' => 'a',
        'â' => 'a',
        'ầ' => 'a',
        'ấ' => 'a',
        'ậ' => 'a',
        'ẩ' => 'a',
        'ẫ' => 'a',
        'ă' => 'a',
        'ằ' => 'a',
        'ắ' => 'a',
        'ặ' => 'a',
        'ẳ' => 'a',
        'ẵ' => 'a',
        'è' => 'e',
        'é' => 'e',
        'ẹ' => 'e',
        'ẻ' => 'e',
        'ẽ' => 'e',
        'ê' => 'e',
        'ề' => 'e',
        'ế' => 'e',
        'ệ' => 'e',
        'ể' => 'e',
        'ễ' => 'e',
        'ì' => 'i',
        'í' => 'i',
        'ị' => 'i',
        'ỉ' => 'i',
        'ĩ' => 'i',
        'ò' => 'o',
        'ó' => 'o',
        'ọ' => 'o',
        'ỏ' => 'o',
        'õ' => 'o',
        'ô' => 'o',
        'ồ' => 'o',
        'ố' => 'o',
        'ộ' => 'o',
        'ổ' => 'o',
        'ỗ' => 'o',
        'ơ' => 'o',
        'ờ' => 'o',
        'ớ' => 'o',
        'ợ' => 'o',
        'ở' => 'o',
        'ỡ' => 'o',
        'ù' => 'u',
        'ú' => 'u',
        'ụ' => 'u',
        'ủ' => 'u',
        'ũ' => 'u',
        'ư' => 'u',
        'ừ' => 'u',
        'ứ' => 'u',
        'ự' => 'u',
        'ử' => 'u',
        'ữ' => 'u',
        'ỳ' => 'y',
        'ý' => 'y',
        'ỵ' => 'y',
        'ỷ' => 'y',
        'ỹ' => 'y',
        'đ' => 'd',
    ];

    $slug = strtr($slug, $vietnameseMap);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim($slug, '-');

    return $slug !== '' ? $slug : $default;
}

require_once __DIR__ . '/post_content.php'; // clean_html(), upload_post_thumbnail(), delete_post_thumbnail()

?>
