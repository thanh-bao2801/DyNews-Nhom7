<?php
// admin/users.php

// ========================================
// 1. KẾT NỐI DATABASE VÀ KIỂM TRA QUYỀN
// ========================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notification_helper.php';
require_once __DIR__ . '/../includes/admin_sidebar.php';

// Chỉ Admin mới được truy cập trang này
requireAdmin($pdo);

$user = currentUser();
$currentAdminId = (int)$user['id'];
$unreadNotifications = getUnreadNotificationCount($pdo, $currentAdminId);

// ========================================
// 2. HÀM HỖ TRỢ FLASH MESSAGE
// ========================================

function userFlash(string $type, string $message): void
{
    if ($type === 'success') {
        $_SESSION['user_flash_success'] = $message;
    } else {
        $_SESSION['user_flash_error'] = $message;
    }
}

function getUserRoleById(PDO $pdo, int $id): string
{
    $stmt = $pdo->prepare("SELECT role FROM users WHERE id = :id");
    $stmt->execute([':id' => $id]);
    return (string)$stmt->fetchColumn();
}

$flashSuccess = $_SESSION['user_flash_success'] ?? '';
$flashError = $_SESSION['user_flash_error'] ?? '';
unset($_SESSION['user_flash_success'], $_SESSION['user_flash_error']);

// ========================================
// 3. XỬ LÝ CÁC HÀNH ĐỘNG QUẢN LÝ TÀI KHOẢN (POST)
// ========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';
    $targetUserId = (int)($_POST['user_id'] ?? 0);

    if (!csrf_verify($csrfToken)) {
        userFlash('error', 'Yêu cầu không hợp lệ hoặc phiên đã hết hạn. Vui lòng thử lại.');
        redirectTo('users.php');
    }

    try {
        // ----------------------------------------
        // 3.1. TẠO TÀI KHOẢN MỚI
        // ----------------------------------------
        if ($action === 'create_user') {
            $username = trim($_POST['username'] ?? '');
            $fullName = trim($_POST['full_name'] ?? '');
            $rawPassword = $_POST['password'] ?? '';
            $recoveryCode = trim($_POST['recovery_code'] ?? '');
            $role = $_POST['role'] ?? 'reader';

            if ($username === '' || $rawPassword === '' || $recoveryCode === '') {
                userFlash('error', 'Vui lòng nhập đầy đủ tên đăng nhập, mật khẩu và mã khôi phục.');
            } elseif (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
                userFlash('error', 'Tên đăng nhập chỉ được gồm chữ cái, số và dấu gạch dưới (_).');
            } elseif (strlen($username) > 30) {
                userFlash('error', 'Tên đăng nhập tối đa 30 ký tự.');
            } elseif (mb_strlen($fullName, 'UTF-8') > 100) {
                userFlash('error', 'Họ và tên tối đa 100 ký tự.');
            } elseif (!validatePassword($rawPassword)) {
                userFlash('error', 'Mật khẩu phải có ít nhất 8 ký tự.');
            } elseif (!in_array($role, ['reader', 'author'], true)) {
                userFlash('error', 'Vai trò được chọn không hợp lệ.');
            } else {
                // Kiểm tra trùng username
                $checkStmt = $pdo->prepare("
                    SELECT id
                    FROM users
                    WHERE username = :username
                    LIMIT 1
                ");
                $checkStmt->execute([
                    ':username' => $username,
                ]);

                if ($checkStmt->fetch()) {
                    userFlash('error', 'Tên đăng nhập này đã tồn tại trên hệ thống.');
                } else {
                    $recoveryHash = hash('sha256', $recoveryCode);
                    $dupRecStmt = $pdo->prepare("SELECT id FROM users WHERE recovery_code_hash = :h LIMIT 1");
                    $dupRecStmt->execute([':h' => $recoveryHash]);
                    if ($dupRecStmt->fetch()) {
                        userFlash('error', 'Mã khôi phục này đã trùng với một tài khoản khác, vui lòng tạo mã khác.');
                    } else {
                        $insertStmt = $pdo->prepare("
                            INSERT INTO users (
                                username,
                                full_name,
                                password,
                                recovery_code_hash,
                                role,
                                status,
                                password_changed_at,
                                created_at,
                                updated_at
                            ) VALUES (
                                :username,
                                :full_name,
                                :password,
                                :recovery_code_hash,
                                :role,
                                1,
                                NOW(),
                                NOW(),
                                NOW()
                            )
                        ");
                        $insertStmt->execute([
                            ':username'           => $username,
                            ':full_name'          => $fullName !== '' ? $fullName : null,
                            ':password'           => password_hash($rawPassword, PASSWORD_DEFAULT),
                            ':recovery_code_hash' => $recoveryHash,
                            ':role'               => $role,
                        ]);

                        unset($_SESSION['csrf_token']);
                        userFlash('success', 'Đã tạo tài khoản "' . $username . '" thành công. Mã khôi phục: ' . $recoveryCode);
                    }
                }
            }

            redirectTo('users.php');
        }

        // Các thao tác bên dưới bắt buộc phải có user_id hợp lệ
        if ($targetUserId <= 0) {
            userFlash('error', 'ID tài khoản không hợp lệ.');
            redirectTo('users.php');
        }

        // ----------------------------------------
        // 3.2. ĐỔI VAI TRÒ (PHÂN QUYỀN)
        // ----------------------------------------
        if ($action === 'change_role') {
            $newRole = $_POST['role'] ?? '';

            if ($targetUserId === $currentAdminId) {
                userFlash('error', 'Bạn không thể tự thay đổi vai trò của chính mình.');
            } elseif (!in_array($newRole, ['reader', 'author', 'moderator'], true)) {
                userFlash('error', 'Vai trò được chọn không hợp lệ.');
            } elseif (getUserRoleById($pdo, $targetUserId) === 'admin') {
                userFlash('error', 'Không thể đổi vai trò của Admin.');
            } else {
                $stmt = $pdo->prepare("
                    UPDATE users
                    SET role = :role,
                        updated_at = NOW()
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':role' => $newRole,
                    ':id'   => $targetUserId,
                ]);

                unset($_SESSION['csrf_token']);
                userFlash('success', 'Đã cập nhật vai trò tài khoản thành công.');
            }
        }

        // ----------------------------------------
        // 3.3. KHÓA TÀI KHOẢN (status = 0)
        // ----------------------------------------
        elseif ($action === 'lock_user') {
            if ($targetUserId === $currentAdminId) {
                userFlash('error', 'Bạn không thể tự khóa tài khoản của chính mình.');
            } else {
                $stmt = $pdo->prepare("
                    UPDATE users
                    SET status = 0,
                        updated_at = NOW()
                    WHERE id = :id
                ");
                $stmt->execute([':id' => $targetUserId]);

                unset($_SESSION['csrf_token']);
                userFlash('success', 'Đã khóa tài khoản thành công.');
            }
        }

        // ----------------------------------------
        // 3.4. MỞ KHÓA TÀI KHOẢN (status = 1 + reset cờ khóa tự động)
        // ----------------------------------------
        elseif ($action === 'unlock_user') {
            $stmt = $pdo->prepare("
                UPDATE users
                SET status = 1,
                    failed_login_attempts = 0,
                    recovery_failed_attempts = 0,
                    locked_until = NULL,
                    recovery_locked_until = NULL,
                    login_permanently_locked = 0,
                    recovery_permanently_locked = 0,
                    updated_at = NOW()
                WHERE id = :id
            ");
            $stmt->execute([':id' => $targetUserId]);

            unset($_SESSION['csrf_token']);
            userFlash('success', 'Đã mở khóa tài khoản thành công.');
        }

        // ----------------------------------------
        // 3.5. ĐẶT LẠI MẬT KHẨU & MÃ KHÔI PHỤC
        // ----------------------------------------
        elseif ($action === 'reset_password') {
            $newPassword = $_POST['new_password'] ?? '';
            $newRecoveryCode = trim($_POST['new_recovery_code'] ?? '');

            if (!validatePassword($newPassword)) {
                userFlash('error', 'Mật khẩu mới phải có ít nhất 8 ký tự.');
            } else {
                if ($newRecoveryCode !== '') {
                    $newRecHash = hash('sha256', $newRecoveryCode);
                    $dupRecStmt = $pdo->prepare("SELECT id FROM users WHERE recovery_code_hash = :h AND id <> :id LIMIT 1");
                    $dupRecStmt->execute([':h' => $newRecHash, ':id' => $targetUserId]);
                    if ($dupRecStmt->fetch()) {
                        userFlash('error', 'Mã khôi phục mới bị trùng, vui lòng tạo mã khác.');
                        redirectTo('users.php');
                    }

                    $stmt = $pdo->prepare("
                        UPDATE users
                        SET password = :password,
                            recovery_code_hash = :recovery_code_hash,
                            recovery_failed_attempts = 0,
                            recovery_locked_until = NULL,
                            password_changed_at = NOW(),
                            updated_at = NOW()
                        WHERE id = :id
                    ");
                    $stmt->execute([
                        ':password'           => password_hash($newPassword, PASSWORD_DEFAULT),
                        ':recovery_code_hash' => $newRecHash,
                        ':id'                 => $targetUserId,
                    ]);
                } else {
                    $stmt = $pdo->prepare("
                        UPDATE users
                        SET password = :password,
                            password_changed_at = NOW(),
                            updated_at = NOW()
                        WHERE id = :id
                    ");
                    $stmt->execute([
                        ':password' => password_hash($newPassword, PASSWORD_DEFAULT),
                        ':id'       => $targetUserId,
                    ]);
                }

                unset($_SESSION['csrf_token']);
                userFlash('success', 'Đã cập nhật thông tin bảo mật cho tài khoản thành công.');
            }
        }

        // ----------------------------------------
        // 3.6. XÓA TÀI KHOẢN (CHỈ KHI CHƯA CÓ BÀI VIẾT)
        // ----------------------------------------
        elseif ($action === 'delete_user') {
            if ($targetUserId === $currentAdminId) {
                userFlash('error', 'Bạn không thể tự xóa tài khoản của chính mình.');
            } else {
                $postCountStmt = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM posts
                    WHERE author_id = :id
                ");
                $postCountStmt->execute([':id' => $targetUserId]);
                $postCount = (int)$postCountStmt->fetchColumn();

                if ($postCount > 0) {
                    userFlash('error', "Tài khoản này đang có $postCount bài viết. Vui lòng dùng chức năng Khóa tài khoản thay vì xóa vĩnh viễn.");
                } else {
                    $delStmt = $pdo->prepare("
                        DELETE FROM users
                        WHERE id = :id
                    ");
                    $delStmt->execute([':id' => $targetUserId]);

                    if ($delStmt->rowCount() > 0) {
                        unset($_SESSION['csrf_token']);
                        userFlash('success', 'Đã xóa tài khoản vĩnh viễn.');
                    } else {
                        userFlash('error', 'Không tìm thấy tài khoản cần xóa.');
                    }
                }
            }
        } else {
            userFlash('error', 'Thao tác không hợp lệ.');
        }
    } catch (PDOException $e) {
        error_log('Manage user error: ' . $e->getMessage());
        userFlash('error', 'Không thể thực hiện thao tác do tài khoản đang có dữ liệu liên quan hoặc lỗi hệ thống.');
    }

    redirectTo('users.php');
}

// ========================================
// 4. LẤY THỐNG KÊ, BỘ LỌC & DANH SÁCH NGƯỜI DÙNG
// ========================================

$totalPending = 0;
$stats = [
    'total'        => 0,
    'active_count' => 0,
    'author_count' => 0,
    'locked_count' => 0,
];
$usersList = [];
$pageError = '';
$defaultRecoveryCode = generateToken(6);

$search = trim($_GET['search'] ?? '');
$roleFilter = $_GET['role'] ?? 'all';
$statusFilter = $_GET['status'] ?? 'all';

if (!in_array($roleFilter, ['all', 'reader', 'author', 'moderator', 'admin'], true)) {
    $roleFilter = 'all';
}
if (!in_array($statusFilter, ['all', '1', '0'], true)) {
    $statusFilter = 'all';
}

try {
    // Đếm bài chờ duyệt cho badge ở sidebar
    $totalPending = (int)$pdo
        ->query("SELECT COUNT(*) FROM posts WHERE status = 'pending'")
        ->fetchColumn();

    // Thống kê nhanh tài khoản
    $statsRow = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN status = 1 AND login_permanently_locked = 0 AND recovery_permanently_locked = 0 THEN 1 ELSE 0 END) AS active_count,
            SUM(CASE WHEN role = 'author' THEN 1 ELSE 0 END) AS author_count,
            SUM(CASE WHEN status = 0 OR login_permanently_locked = 1 OR recovery_permanently_locked = 1 THEN 1 ELSE 0 END) AS locked_count
        FROM users
    ")->fetch(PDO::FETCH_ASSOC);

    if ($statsRow) {
        $stats = [
            'total'        => (int)($statsRow['total'] ?? 0),
            'active_count' => (int)($statsRow['active_count'] ?? 0),
            'author_count' => (int)($statsRow['author_count'] ?? 0),
            'locked_count' => (int)($statsRow['locked_count'] ?? 0),
        ];
    }

    // Điều kiện tìm kiếm & lọc
    $conditions = [];
    $params = [];

    if ($search !== '') {
        $conditions[] = "(u.username LIKE :s1 OR u.full_name LIKE :s2)";
        $likeValue = '%' . $search . '%';
        $params[':s1'] = $likeValue;
        $params[':s2'] = $likeValue;
    }

    if ($roleFilter !== 'all') {
        $conditions[] = "u.role = :role";
        $params[':role'] = $roleFilter;
    }

    if ($statusFilter === '1') {
        $conditions[] = "(u.status = 1 AND u.login_permanently_locked = 0 AND u.recovery_permanently_locked = 0)";
    } elseif ($statusFilter === '0') {
        $conditions[] = "(u.status = 0 OR u.login_permanently_locked = 1 OR u.recovery_permanently_locked = 1)";
    }

    $whereClause = count($conditions) > 0 ? 'WHERE ' . implode(' AND ', $conditions) : '';

    $listSql = "
        SELECT
            u.id,
            u.username,
            u.full_name,
            u.recovery_code_hash,
            u.role,
            u.status,
            u.login_permanently_locked,
            u.recovery_permanently_locked,
            (u.locked_until IS NOT NULL AND u.locked_until > NOW()) AS is_temp_login_locked,
            (u.recovery_locked_until IS NOT NULL AND u.recovery_locked_until > NOW()) AS is_temp_rec_locked,
            u.last_login_at,
            u.created_at,
            (
                SELECT COUNT(*)
                FROM posts p
                WHERE p.author_id = u.id
            ) AS post_count
        FROM users u
        $whereClause
        ORDER BY u.id ASC
    ";

    $stmt = $pdo->prepare($listSql);
    $stmt->execute($params);
    $usersList = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Load users error: ' . $e->getMessage());
    $pageError = 'Không thể tải danh sách người dùng.';
}
?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quản lý người dùng - DyNews</title>
    <link rel="icon" type="image/png" href="../public/images/logo.png">
    <link rel="stylesheet" href="../public/css/styles.css">
    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f5f6fa;
            font-family: Arial, sans-serif;
            color: #333;
        }

        .admin-sidebar a {
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .admin-sidebar a .badge-red {
            margin-left: auto;
        }

        /* NOTIFICATIONS */
        .notice-box {
            padding: 12px 16px;
            border-radius: 7px;
            font-size: 14px;
            margin-bottom: 16px;
        }

        .notice-success {
            background: #d1e7dd;
            color: #0f5132;
            border: 1px solid #badbcc;
        }

        /* STATISTICS */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 18px;
            margin-bottom: 24px;
        }

        @media (max-width: 992px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 576px) {
            .stats-grid {
                grid-template-columns: 1fr;
            }
        }

        .stat-card {
            background: #ffffff;
            padding: 20px 22px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
        }

        .stat-card p {
            color: #777;
            margin: 0 0 10px;
            font-size: 15px;
        }

        .stat-card h2 {
            font-size: 32px;
            margin: 0;
            color: #212529;
        }

        .stat-card.blue {
            border-left: 4px solid #0d6efd;
        }

        .stat-card.green {
            border-left: 4px solid #198754;
        }

        .stat-card.yellow {
            border-left: 4px solid #ffc107;
        }

        .stat-card.red {
            border-left: 4px solid #dc3545;
        }

        /* CARD BOX */
        .card-box {
            background: #ffffff;
            padding: 24px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
            margin-bottom: 22px;
        }

        .card-header-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 18px;
        }

        .card-header-bar h3 {
            margin: 0;
            font-size: 19px;
            color: #212529;
        }

        /* TOOLBAR & FILTER */
        .toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            margin-bottom: 18px;
        }

        .form-control {
            padding: 9px 12px;
            border: 1px solid #ced4da;
            border-radius: 6px;
            font-size: 14px;
            font-family: inherit;
            color: #333;
            background: #fff;
        }

        .form-control:focus {
            outline: none;
            border-color: #0d6efd;
            box-shadow: 0 0 0 3px rgba(13, 110, 253, 0.15);
        }

        /* TÌM KIẾM (có dấu x xóa nhanh) + BỘ LỌC */
        .search-bar {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 14px;
        }

        .search-field {
            position: relative;
            flex: 1;
            min-width: 220px;
        }

        .search-field .form-control {
            width: 100%;
            padding-right: 34px;
        }

        .search-clear {
            position: absolute;
            right: 6px;
            top: 50%;
            transform: translateY(-50%);
            width: 24px;
            height: 24px;
            padding: 0;
            border: none;
            border-radius: 50%;
            background: transparent;
            color: #868e96;
            font-size: 20px;
            line-height: 1;
            cursor: pointer;
        }

        .search-clear:hover {
            background: #e9ecef;
            color: #343a40;
        }

        .search-clear[hidden] {
            display: none;
        }

        .filter-row {
            display: flex;
            align-items: center;
            gap: 18px;
            flex-wrap: wrap;
            margin-bottom: 18px;
            font-size: 14px;
            color: #555;
        }

        .filter-row select {
            margin-left: 6px;
        }

        /* BUTTONS */
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 9px 16px;
            border-radius: 6px;
            font-size: 14px;
            font-weight: 600;
            border: 1px solid transparent;
            cursor: pointer;
            text-decoration: none;
            white-space: nowrap;
            transition: 0.2s;
        }

        .btn-primary {
            background: #0d6efd;
            color: #ffffff;
        }

        .btn-primary:hover {
            background: #0b5ed7;
        }

        .btn-secondary {
            background: #ffffff;
            color: #495057;
            border-color: #ced4da;
        }

        .btn-secondary:hover {
            background: #f1f3f5;
        }

        /* TABLE */
        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 880px;
        }

        .data-table th {
            background: #f8f9fa;
            color: #444;
            font-size: 14px;
            font-weight: 600;
            text-align: left;
            padding: 13px 12px;
            border-bottom: 1px solid #e5e7eb;
            white-space: nowrap;
        }

        .data-table td {
            padding: 13px 12px;
            font-size: 14px;
            color: #444;
            border-bottom: 1px solid #eee;
            vertical-align: middle;
        }

        .data-table tbody tr:hover {
            background: #fafafa;
        }

        .data-table th.center,
        .data-table td.center {
            text-align: center;
        }

        .user-name {
            font-weight: 600;
            color: #212529;
        }

        .user-sub {
            font-size: 13px;
            color: #6c757d;
            margin-top: 2px;
        }

        .badge-you {
            display: inline-block;
            background: #cfe2ff;
            color: #084298;
            font-size: 11px;
            font-weight: 600;
            padding: 2px 7px;
            border-radius: 4px;
            margin-left: 6px;
        }

        .recovery-badge {
            display: inline-block;
            background: #e7f1ff;
            color: #0d6efd;
            padding: 3px 9px;
            border-radius: 5px;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }

        .text-muted {
            color: #6c757d;
            font-size: 13px;
        }

        .lock-sub {
            display: block;
            font-size: 12px;
            color: #dc3545;
            margin-top: 3px;
        }

        /* STATUS PILL BADGES */
        .user-status {
            display: inline-block;
            padding: 4px 11px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }

        .status-active {
            background: #d1e7dd;
            color: #0f5132;
        }

        .status-locked {
            background: #f8d7da;
            color: #842029;
        }

        .role-select {
            padding: 6px 9px;
            border-radius: 6px;
            border: 1px solid #ced4da;
            font-size: 13px;
            background: #ffffff;
            color: #333;
            cursor: pointer;
        }

        .empty-state {
            text-align: center;
            color: #777;
            padding: 35px 15px;
            font-size: 14px;
        }

        /* MODAL */
        .modal-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(17, 24, 39, 0.5);
            align-items: center;
            justify-content: center;
            z-index: 1000;
            padding: 16px;
        }

        .modal-backdrop.show {
            display: flex;
        }

        .modal-box {
            background: #ffffff;
            width: 100%;
            max-width: 460px;
            border-radius: 10px;
            padding: 24px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.15);
        }

        .modal-title {
            font-size: 18px;
            font-weight: 700;
            margin: 0 0 16px;
            color: #212529;
        }

        .form-group {
            margin-bottom: 14px;
        }

        .form-group label {
            display: block;
            font-size: 14px;
            font-weight: 600;
            margin-bottom: 6px;
            color: #333;
        }

        .req {
            color: #dc3545;
        }

        .form-group .form-control {
            width: 100%;
        }

        .input-inline {
            display: flex;
            gap: 8px;
        }

        .input-inline .form-control {
            flex: 1;
        }

        .modal-footer {
            display: flex;
            justify-content: flex-end;
            gap: 8px;
            margin-top: 20px;
        }
    </style>
</head>

<body>
    <div class="admin-layout">

        <!-- ========================================
             SIDEBAR
        ======================================== -->
        <?php renderAdminSidebar('users', $totalPending, $unreadNotifications); ?>

        <!-- ========================================
             MAIN CONTENT
        ======================================== -->
        <main class="admin-main">
            <header class="admin-header">
                <h2>Quản lý người dùng</h2>

                <span>
                    Xin chào,
                    <strong><?= e($user['full_name'] ?: $user['username']) ?></strong>
                </span>
            </header>

            <div class="admin-content">

                <!-- THÔNG BÁO -->
                <?php if ($flashSuccess !== ''): ?>
                    <div class="notice-box notice-success">
                        <?= e($flashSuccess) ?>
                    </div>
                <?php endif; ?>

                <?php if ($flashError !== ''): ?>
                    <div class="notification notification-error">
                        <?= e($flashError) ?>
                    </div>
                <?php endif; ?>

                <?php if ($pageError !== ''): ?>
                    <div class="notification notification-error">
                        <?= e($pageError) ?>
                    </div>
                <?php endif; ?>

                <!-- THỐNG KÊ NHANH -->
                <section class="stats-grid">
                    <div class="stat-card blue">
                        <p>Tổng tài khoản</p>
                        <h2><?= number_format($stats['total']) ?></h2>
                    </div>

                    <div class="stat-card green">
                        <p>Đang hoạt động</p>
                        <h2><?= number_format($stats['active_count']) ?></h2>
                    </div>

                    <div class="stat-card yellow">
                        <p>Tác giả (Author)</p>
                        <h2><?= number_format($stats['author_count']) ?></h2>
                    </div>

                    <div class="stat-card red">
                        <p>Đang bị khóa</p>
                        <h2><?= number_format($stats['locked_count']) ?></h2>
                    </div>
                </section>

                <!-- DANH SÁCH NGƯỜI DÙNG -->
                <section class="card-box">
                    <div class="card-header-bar">
                        <h3>Danh sách tài khoản (<?= count($usersList) ?>)</h3>

                        <button type="button" class="btn btn-primary" onclick="openCreateModal()">
                            + Thêm tài khoản
                        </button>
                    </div>

                    <!-- TÌM KIẾM + BỘ LỌC (chọn là hiện danh sách ngay) -->
                    <form method="GET" action="users.php" id="userFilterForm">
                        <div class="search-bar">
                            <div class="search-field">
                                <input
                                    type="text"
                                    name="search"
                                    id="searchInput"
                                    class="form-control"
                                    autocomplete="off"
                                    placeholder="Tìm theo tên đăng nhập hoặc họ tên..."
                                    data-initial="<?= e($search) ?>"
                                    value="<?= e($search) ?>">
                                <button type="button" class="search-clear" id="searchClear"
                                    aria-label="Xóa nội dung tìm kiếm" title="Xóa nội dung tìm kiếm" hidden>×</button>
                            </div>

                            <button type="submit" class="btn btn-primary">Tìm kiếm</button>
                        </div>

                        <div class="filter-row">
                            <label>
                                Vai trò:
                                <select name="role" class="form-control" onchange="this.form.submit()">
                                    <option value="all" <?= $roleFilter === 'all' ? 'selected' : '' ?>>Tất cả</option>
                                    <option value="admin" <?= $roleFilter === 'admin' ? 'selected' : '' ?>>Admin</option>
                                    <option value="moderator" <?= $roleFilter === 'moderator' ? 'selected' : '' ?>>Moderator (Kiểm duyệt)</option>
                                    <option value="author" <?= $roleFilter === 'author' ? 'selected' : '' ?>>Author (Tác giả)</option>
                                    <option value="reader" <?= $roleFilter === 'reader' ? 'selected' : '' ?>>Reader (Độc giả)</option>
                                </select>
                            </label>

                            <label>
                                Trạng thái:
                                <select name="status" class="form-control" onchange="this.form.submit()">
                                    <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>Tất cả</option>
                                    <option value="1" <?= $statusFilter === '1' ? 'selected' : '' ?>>Hoạt động</option>
                                    <option value="0" <?= $statusFilter === '0' ? 'selected' : '' ?>>Bị khóa</option>
                                </select>
                            </label>
                        </div>
                    </form>

                    <!-- BẢNG DỮ LIỆU -->
                    <?php if (empty($usersList)): ?>
                        <div class="empty-state">
                            <p>Không tìm thấy tài khoản nào phù hợp.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Người dùng</th>
                                        <th>Mã khôi phục</th>
                                        <th>Vai trò</th>
                                        <th>Trạng thái</th>
                                        <th class="center">Bài viết</th>
                                        <th>Ngày tham gia</th>
                                        <th class="center">Thao tác</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($usersList as $u): ?>
                                        <?php
                                        $isSelf = ((int)$u['id'] === $currentAdminId);
                                        $isAutoLocked = ((int)$u['login_permanently_locked'] === 1 || (int)$u['recovery_permanently_locked'] === 1);
                                        $isTempLocked = ((int)($u['is_temp_login_locked'] ?? 0) === 1 || (int)($u['is_temp_rec_locked'] ?? 0) === 1);
                                        $isLocked = ((int)$u['status'] === 0 || $isAutoLocked || $isTempLocked);
                                        $displayName = !empty($u['full_name']) ? $u['full_name'] : $u['username'];
                                        $hasRecovery = !empty($u['recovery_code_hash']);
                                        ?>
                                        <tr>
                                            <td><?= (int)$u['id'] ?></td>
                                            <td>
                                                <div class="user-name">
                                                    <?= e($displayName) ?>
                                                    <?php if ($isSelf): ?>
                                                        <span class="badge-you">Bạn</span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="user-sub">
                                                    @<?= e($u['username']) ?>
                                                </div>
                                            </td>
                                            <td>
                                                <?php if ($hasRecovery): ?>
                                                    <span class="recovery-badge">Đã thiết lập</span>
                                                <?php else: ?>
                                                    <span class="text-muted">Chưa có</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($isSelf || $u['role'] === 'admin'): ?>
                                                    <strong>Admin</strong>
                                                <?php else: ?>
                                                    <form method="POST" action="users.php" style="display:inline;">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="change_role">
                                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                        <select
                                                            name="role"
                                                            class="role-select"
                                                            onchange="if (confirm('Xác nhận đổi vai trò tài khoản này?')) { this.form.submit(); } else { this.value = '<?= e($u['role']) ?>'; }">
                                                            <option value="reader" <?= $u['role'] === 'reader' ? 'selected' : '' ?>>Reader</option>
                                                            <option value="author" <?= $u['role'] === 'author' ? 'selected' : '' ?>>Author</option>
                                                            <option value="moderator" <?= $u['role'] === 'moderator' ? 'selected' : '' ?>>Moderator</option>
                                                        </select>
                                                    </form>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (!$isLocked): ?>
                                                    <span class="user-status status-active">Hoạt động</span>
                                                <?php else: ?>
                                                    <span class="user-status status-locked"><?= $isTempLocked && (int)$u['status'] === 1 ? 'Tạm khóa' : 'Bị khóa' ?></span>
                                                    <?php if ((int)$u['status'] === 1 && ($isAutoLocked || $isTempLocked)): ?>
                                                        <span class="lock-sub">Khóa do nhập sai nhiều lần</span>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                            <td class="center"><?= (int)$u['post_count'] ?></td>
                                            <td><?= e(date('d/m/Y', strtotime($u['created_at']))) ?></td>
                                            <td class="center">
                                                <div class="action-buttons center">
                                                    <?php if (!$isSelf): ?>
                                                        <?php if (!$isLocked): ?>
                                                            <form method="POST" action="users.php"
                                                                onsubmit="return confirm('Bạn có chắc chắn muốn khóa tài khoản này?');">
                                                                <?= csrf_field() ?>
                                                                <input type="hidden" name="action" value="lock_user">
                                                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                                <button type="submit" class="btn-action btn-cancel">
                                                                    Khóa
                                                                </button>
                                                            </form>
                                                        <?php else: ?>
                                                            <form method="POST" action="users.php"
                                                                onsubmit="return confirm('Mở khóa cho tài khoản này?');">
                                                                <?= csrf_field() ?>
                                                                <input type="hidden" name="action" value="unlock_user">
                                                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                                <button type="submit" class="btn-action btn-submit-review">
                                                                    Mở khóa
                                                                </button>
                                                            </form>
                                                        <?php endif; ?>
                                                    <?php endif; ?>

                                                    <button
                                                        type="button"
                                                        class="btn-action btn-neutral"
                                                        data-user-id="<?= (int)$u['id'] ?>"
                                                        data-user-name="<?= e($displayName) ?>"
                                                        onclick="openResetPasswordModal(this)">
                                                        Đổi MK
                                                    </button>

                                                    <?php if (!$isSelf): ?>
                                                        <form method="POST" action="users.php"
                                                            onsubmit="return confirm('Bạn có chắc chắn muốn xóa vĩnh viễn tài khoản này không?');">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="delete_user">
                                                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                            <button type="submit" class="btn-action btn-delete">
                                                                Xóa
                                                            </button>
                                                        </form>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>

            </div>
        </main>
    </div>

    <!-- ========================================
         MODAL 1: THÊM TÀI KHOẢN MỚI
    ======================================== -->
    <div id="createUserModal" class="modal-backdrop">
        <div class="modal-box">
            <h4 class="modal-title">Thêm tài khoản mới</h4>
            <form method="POST" action="users.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_user">

                <div class="form-group">
                    <label for="create_username">Tên đăng nhập <span class="req">*</span></label>
                    <input
                        type="text"
                        id="create_username"
                        name="username"
                        class="form-control"
                        maxlength="30"
                        placeholder="Ví dụ: nguyenvana"
                        required>
                </div>

                <div class="form-group">
                    <label for="create_fullname">Họ và tên</label>
                    <input
                        type="text"
                        id="create_fullname"
                        name="full_name"
                        class="form-control"
                        maxlength="100"
                        placeholder="Ví dụ: Nguyễn Văn A">
                </div>

                <div class="form-group">
                    <label for="create_password">Mật khẩu (tối thiểu 8 ký tự) <span class="req">*</span></label>
                    <input
                        type="password"
                        id="create_password"
                        name="password"
                        class="form-control"
                        minlength="8"
                        required>
                </div>

                <div class="form-group">
                    <label for="create_recovery_code">Mã khôi phục <span class="req">*</span></label>
                    <div class="input-inline">
                        <input
                            type="text"
                            id="create_recovery_code"
                            name="recovery_code"
                            class="form-control"
                            value="<?= e($defaultRecoveryCode) ?>"
                            data-default="<?= e($defaultRecoveryCode) ?>"
                            placeholder="Nhập hoặc tạo mã..."
                            required>
                        <button
                            type="button"
                            class="btn-action btn-neutral"
                            onclick="fillRandomRecoveryCode('create_recovery_code')">
                            Tạo ngẫu nhiên
                        </button>
                    </div>
                </div>

                <div class="form-group">
                    <label for="create_role">Vai trò</label>
                    <select id="create_role" name="role" class="form-control">
                        <option value="reader">Reader (Độc giả)</option>
                        <option value="author">Author (Tác giả)</option>
                    </select>
                    <small class="hint">Muốn cấp quyền Moderator: tạo tài khoản xong rồi đổi vai trò ở danh sách.</small>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('createUserModal')">
                        Hủy
                    </button>
                    <button type="submit" class="btn btn-primary">
                        Tạo tài khoản
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- ========================================
         MODAL 2: ĐẶT LẠI MẬT KHẨU & MÃ KHÔI PHỤC
    ======================================== -->
    <div id="resetPasswordModal" class="modal-backdrop">
        <div class="modal-box">
            <h4 class="modal-title">Cập nhật bảo mật: <span id="resetPwdUserName"></span></h4>
            <form method="POST" action="users.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="reset_password">
                <input type="hidden" name="user_id" id="resetPwdUserId">

                <div class="form-group">
                    <label for="new_password">Mật khẩu mới (tối thiểu 8 ký tự) <span class="req">*</span></label>
                    <input
                        type="password"
                        id="new_password"
                        name="new_password"
                        class="form-control"
                        minlength="8"
                        required>
                </div>

                <div class="form-group">
                    <label for="new_recovery_code">Mã khôi phục mới (bỏ trống nếu giữ nguyên)</label>
                    <div class="input-inline">
                        <input
                            type="text"
                            id="new_recovery_code"
                            name="new_recovery_code"
                            class="form-control"
                            placeholder="Để trống nếu không đổi...">
                        <button
                            type="button"
                            class="btn-action btn-neutral"
                            onclick="fillRandomRecoveryCode('new_recovery_code')">
                            Tạo ngẫu nhiên
                        </button>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('resetPasswordModal')">
                        Hủy
                    </button>
                    <button type="submit" class="btn btn-primary">
                        Lưu thay đổi
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openModal(modalId) {
            document.getElementById(modalId).classList.add('show');
        }

        function closeModal(modalId) {
            document.getElementById(modalId).classList.remove('show');
        }

        // Sinh chuỗi hex in hoa 12 ký tự tương đương generateToken(6) trong PHP
        function generateTokenJS(byteLength = 6) {
            const bytes = new Uint8Array(byteLength);
            window.crypto.getRandomValues(bytes);
            return Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('').toUpperCase();
        }

        function fillRandomRecoveryCode(inputId) {
            document.getElementById(inputId).value = generateTokenJS(6);
        }

        function openCreateModal() {
            const recInput = document.getElementById('create_recovery_code');
            if (!recInput.value) {
                recInput.value = recInput.dataset.default || generateTokenJS(6);
            }
            openModal('createUserModal');
        }

        function openResetPasswordModal(button) {
            document.getElementById('resetPwdUserId').value = button.dataset.userId;
            document.getElementById('resetPwdUserName').textContent = button.dataset.userName;
            document.getElementById('new_password').value = '';
            document.getElementById('new_recovery_code').value = '';
            openModal('resetPasswordModal');
        }

        // Ô tìm kiếm: dấu x xóa nội dung và tải lại danh sách không còn từ khóa
        (function() {
            var input = document.getElementById('searchInput');
            var clear = document.getElementById('searchClear');
            if (!input || !clear) {
                return;
            }

            function syncClear() {
                clear.hidden = input.value === '';
            }

            input.addEventListener('input', syncClear);
            clear.addEventListener('click', function() {
                input.value = '';
                syncClear();
                if (input.dataset.initial !== '') {
                    input.form.submit();
                } else {
                    input.focus();
                }
            });
            syncClear();
        })();

        // Đóng modal khi bấm ra ngoài vùng hộp thoại
        window.addEventListener('click', function(event) {
            if (event.target.classList.contains('modal-backdrop')) {
                event.target.classList.remove('show');
            }
        });
    </script>
</body>

</html>