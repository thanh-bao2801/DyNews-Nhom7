<?php
// admin/profile.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/profile_helper.php';
require_once __DIR__ . '/../includes/notification_helper.php';
require_once __DIR__ . '/../includes/admin_sidebar.php';

requireStaff($pdo);

$currentUser = currentUser();
$userId = (int)$currentUser['id'];
$unreadNotifications = getUnreadNotificationCount($pdo, $userId);

$userData = fetchUserProfile($pdo, $userId) ?: $currentUser;
handleProfileUpdateRequest($pdo, $userId, $userData, 'profile.php');

$totalPending = 0;
$totalManagedPosts = 0;
$totalUsersCount = 0;

try {
    $totalPending = (int)$pdo
        ->query("SELECT COUNT(*) FROM posts WHERE status = 'pending'")
        ->fetchColumn();
    $totalManagedPosts = (int)$pdo
        ->query("SELECT COUNT(*) FROM posts WHERE status = 'published'")
        ->fetchColumn();
    $totalUsersCount = (int)$pdo
        ->query("SELECT COUNT(*) FROM users")
        ->fetchColumn();
} catch (PDOException $e) {
    // Giữ giá trị mặc định 0
}

$extraStats = [
    ['label' => 'Bài đã xuất bản', 'value' => number_format($totalManagedPosts)],
    ['label' => 'Thành viên hệ thống', 'value' => number_format($totalUsersCount)],
];
?>
<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Thông tin cá nhân - DyNews</title>
    <link rel="icon" type="image/png" href="../public/images/logo.png">
    <link rel="stylesheet" href="../public/css/styles.css">
    <?php renderProfileSharedStyles(); ?>
</head>

<body>
    <div class="admin-layout">
        <?php renderAdminSidebar('profile', $totalPending, $unreadNotifications); ?>

        <main class="admin-main">
            <header class="admin-header">
                <h2>Thông tin cá nhân</h2>
                <span>
                    Xin chào,
                    <strong><?= e($userData['full_name'] ?: $userData['username']) ?></strong>
                </span>
            </header>

            <div class="admin-content">
                <?php renderProfileFormView($userData, $extraStats, isModerator() ? 'Kiểm duyệt viên (Moderator)' : 'Quản trị viên (Admin)', 'role-pill-admin'); ?>
            </div>
        </main>
    </div>
</body>

</html>