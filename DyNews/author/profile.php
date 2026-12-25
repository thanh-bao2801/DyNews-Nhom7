<?php
// author/profile.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/profile_helper.php';
require_once __DIR__ . '/../includes/notification_helper.php';
require_once __DIR__ . '/../includes/author_sidebar.php';

// Chỉ Author mới được truy cập trang này
requireAuthor($pdo);

$currentUser = currentUser();
$userId = (int)$currentUser['id'];
$unreadNotifications = getUnreadNotificationCount($pdo, $userId);

$userData = fetchUserProfile($pdo, $userId) ?: $currentUser;
handleProfileUpdateRequest($pdo, $userId, $userData, 'profile.php');

$totalPublished = 0;
$totalPending = 0;

try {
    $stmtPub = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE author_id = :id AND status = 'published'");
    $stmtPub->execute([':id' => $userId]);
    $totalPublished = (int)$stmtPub->fetchColumn();

    $stmtPen = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE author_id = :id AND status = 'pending'");
    $stmtPen->execute([':id' => $userId]);
    $totalPending = (int)$stmtPen->fetchColumn();
} catch (PDOException $e) {
    // Giữ giá trị mặc định 0 nếu bảng/cột có thay đổi
}

$extraStats = [
    ['label' => 'Bài đã xuất bản', 'value' => number_format($totalPublished)],
    ['label' => 'Bài đang chờ duyệt', 'value' => number_format($totalPending)],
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
    <div class="author-layout">

        <!-- ================================= -->
        <!-- SIDEBAR -->
        <!-- ================================= -->

        <?php renderAuthorSidebar('profile', $unreadNotifications); ?>

        <main class="author-main">
            <header class="author-header">
                <h2>Thông tin cá nhân</h2>
                <span>
                    Xin chào,
                    <strong><?= e($userData['full_name'] ?: $userData['username']) ?></strong>
                </span>
            </header>

            <div class="author-content">
                <?php renderProfileFormView($userData, $extraStats, 'Tác giả (Author)', 'role-pill-author'); ?>
            </div>
        </main>
    </div>
</body>

</html>