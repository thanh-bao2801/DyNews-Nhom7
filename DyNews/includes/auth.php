<?php

// ========================================
// 1. KHỞI ĐỘNG SESSION
// ========================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Đường dẫn web của thư mục project, TỰ TÍNH theo chỗ đặt project
// vd đặt ở htdocs/NewsBlog => "/NewsBlog", đặt ở htdocs/DoAn4/NewsBlog => "/DoAn4/NewsBlog"
// Trước đây ghi cứng '/NewsBlog' nên chạy trong DoAn4 thì các nút admin bị lỗi 404
if (!defined('BASE_PATH')) {
    $nbRoot = str_replace('\\', '/', (string)realpath(__DIR__ . '/..'));
    $nbDoc  = rtrim(str_replace('\\', '/', (string)realpath($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
    define('BASE_PATH', ($nbDoc !== '' && stripos($nbRoot, $nbDoc) === 0) ? substr($nbRoot, strlen($nbDoc)) : '/NewsBlog');
}

require_once __DIR__ . '/pokeball_welcome.php';

if (!function_exists('redirectTo')) {
    function redirectTo($url)
    {
        header("Location: " . $url);
        exit;
    }
}


// ========================================
// 2. KIỂM TRA ĐĂNG NHẬP
// ========================================

function isLoggedIn()
{
    return isset($_SESSION['user_id']);
}


// ========================================
// 3. LẤY THÔNG TIN NGƯỜI DÙNG HIỆN TẠI
// ========================================

function currentUser()
{

    if (!isLoggedIn()) {
        return null;
    }

    return [
        'id'        => $_SESSION['user_id'] ?? null,
        'username'  => $_SESSION['username'] ?? '',
        'full_name' => $_SESSION['full_name'] ?? '',
        'role'      => $_SESSION['role'] ?? ''
    ];
}


// ========================================
// 4. KIỂM TRA QUYỀN
// ========================================

function isAdmin()
{
    return isLoggedIn()
        && ($_SESSION['role'] ?? '') === 'admin';
}

function isAuthor()
{
    return isLoggedIn()
        && ($_SESSION['role'] ?? '') === 'author';
}

function isReader()
{
    return isLoggedIn()
        && ($_SESSION['role'] ?? '') === 'reader';
}

function isModerator()
{
    return isLoggedIn()
        && ($_SESSION['role'] ?? '') === 'moderator';
}

function isStaff()
{
    return isAdmin() || isModerator();
}


// ========================================
// 5. ĐĂNG XUẤT
// ========================================

function logoutUser()
{

    // Xóa toàn bộ dữ liệu session
    $_SESSION = [];

    // Xóa cookie session
    if (ini_get("session.use_cookies")) {

        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    // Hủy session
    session_destroy();
}


// ========================================
// 6. YÊU CẦU ĐĂNG NHẬP
// ========================================

function requireLogin()
{
    if (!isLoggedIn()) {
        redirectTo(BASE_PATH . "/login.php");
        exit;
    }
}


// ========================================
// 7. KIỂM TRA TRẠNG THÁI TÀI KHOẢN
// ========================================

function getAccountStatus(PDO $pdo, $userId)
{

    $sql = "SELECT
                status,
                login_permanently_locked,
                recovery_permanently_locked
            FROM users
            WHERE id = :id";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':id' => $userId
    ]);

    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    // Không tìm thấy tài khoản
    if (!$user) {
        return 'not_found';
    }

    // Admin đã vô hiệu hóa tài khoản
    if ((int)$user['status'] !== 1) {
        return 'disabled';
    }

    // Đổi 27/11: bỏ kiểm tra 2 cờ khóa vĩnh viễn (login_permanently_locked, recovery_permanently_locked).
    // Giờ sai mật khẩu / mã khôi phục chỉ KHÓA TẠM 5 phút; muốn chặn hẳn ai thì admin khóa (status = 0).

    // Tài khoản đang hoạt động
    return 'active';
}


// ========================================
// 8. KIỂM TRA TÀI KHOẢN CÓ BỊ KHÓA KHÔNG
// ========================================

function isAccountLocked(PDO $pdo, $userId)
{

    return getAccountStatus($pdo, $userId) !== 'active';
}


// ========================================
// 9. YÊU CẦU TÀI KHOẢN ĐANG HOẠT ĐỘNG
// ========================================

function requireActiveAccount(PDO $pdo)
{

    requireLogin();

    $userId = $_SESSION['user_id'];

    $accountStatus = getAccountStatus($pdo, $userId);

    // Nếu tài khoản không hoạt động
    if ($accountStatus !== 'active') {

        // Đăng xuất tài khoản
        logoutUser();

        // Trả về lỗi 403
        http_response_code(403);

        // Kiểm tra nguyên nhân
        if ($accountStatus === 'disabled') {
            exit("Tài khoản đã bị Admin vô hiệu hóa!");
        }

        if ($accountStatus === 'login_locked') {
            exit("Tài khoản đã bị khóa do nhập sai mật khẩu!");
        }

        if ($accountStatus === 'recovery_locked') {
            exit("Tài khoản đã bị khóa do nhập sai mã khôi phục!");
        }

        if ($accountStatus === 'not_found') {
            exit("Tài khoản không tồn tại!");
        }

        exit("Tài khoản không thể hoạt động!");
    }

    // Đồng bộ vai trò mới nhất từ DB để phân quyền có hiệu lực ngay
    $roleStmt = $pdo->prepare("SELECT role FROM users WHERE id = :id");
    $roleStmt->execute([':id' => $userId]);
    $dbRole = $roleStmt->fetchColumn();
    if ($dbRole !== false) {
        $_SESSION['role'] = $dbRole;
    }
}


// ========================================
// 10. YÊU CẦU QUYỀN ADMIN
// ========================================

function requireAdmin(PDO $pdo)
{

    requireActiveAccount($pdo);

    if (!isAdmin()) {

        http_response_code(403);

        exit("Bạn không có quyền truy cập trang quản trị!");
    }
}

function requireStaff(PDO $pdo)
{
    requireActiveAccount($pdo);

    if (!isStaff()) {
        http_response_code(403);
        exit("Bạn không có quyền truy cập trang quản trị!");
    }
}


// ========================================
// 11. YÊU CẦU QUYỀN AUTHOR
// ========================================

// Trang viết bài / bài của tôi: cho cả TÁC GIẢ và ADMIN (Duy thêm 27/11 – đề ghi "Tác giả/Admin soạn bài")
// Bài admin viết thì đăng ngay, không cần chờ duyệt (xử lý trong create_post.php, post_action.php)
function requireWriter(PDO $pdo)
{
    requireActiveAccount($pdo);

    if (!isAuthor() && !isAdmin()) {
        http_response_code(403);
        exit("Bạn không có quyền viết bài!");
    }
}

function requireAuthor(PDO $pdo)
{

    requireActiveAccount($pdo);

    if (!isAuthor()) {

        http_response_code(403);

        exit("Bạn không có quyền truy cập trang tác giả!");
    }
}

// ========================================
// 12. YÊU CẦU QUYỀN READER
// ========================================

function requireReader(PDO $pdo)
{

    requireActiveAccount($pdo);

    if (!isReader()) {

        http_response_code(403);

        exit("Bạn không có quyền truy cập trang độc giả!");
    }
}

// ========================================
// 13. YÊU CẦU ĐĂNG NHẬP ĐỂ TƯƠNG TÁC
// ========================================

function requireInteractionLogin(PDO $pdo)
{

    requireActiveAccount($pdo);
}
