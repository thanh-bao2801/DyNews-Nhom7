<?php
// reader/profile.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/profile_helper.php';

requireReader($pdo);

$currentUser = currentUser();
$userId = (int)$currentUser['id'];

$userData = fetchUserProfile($pdo, $userId) ?: $currentUser;
handleProfileUpdateRequest($pdo, $userId, $userData, 'profile.php');

$unreadNotifications = 0;
$totalComments = 0;
$totalLikedPosts = 0;

try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = :id AND read_at IS NULL");
    $stmt->execute([':id' => $userId]);
    $unreadNotifications = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM comments WHERE user_id = :id");
    $stmt->execute([':id' => $userId]);
    $totalComments = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM likes WHERE user_id = :id");
    $stmt->execute([':id' => $userId]);
    $totalLikedPosts = (int)$stmt->fetchColumn();
} catch (PDOException $e) {
    // Giữ giá trị mặc định 0
}

$extraStats = [
    ['label' => 'Bình luận đã gửi', 'value' => number_format($totalComments)],
    ['label' => 'Bài viết đã thích', 'value' => number_format($totalLikedPosts)],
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
    <div class="reader-layout">
        <aside class="reader-sidebar">
            <div class="reader-logo" style="display:flex;align-items:center;justify-content:center;gap:10px">
                <img src="../public/images/logo.png" alt="Logo DyNews" width="40" height="40" style="border-radius:50%">DyNews
            </div>

            <a href="../index.php">Xem trang chủ</a>

            <hr>

            <h4>KHÔNG GIAN ĐỘC GIẢ</h4>

            <a href="dashboard.php">Tổng quan</a>

            <a href="my_comments.php">Bình luận của tôi</a>

            <a href="liked_posts.php">Bài viết đã thích</a>

            <a href="notifications.php">
                <span>Thông báo</span>
                <?php if ($unreadNotifications > 0): ?>
                    <span class="notification-badge"><?= $unreadNotifications ?></span>
                <?php endif; ?>
            </a>

            <hr>

            <h4>TÀI KHOẢN</h4>

            <a href="profile.php" class="active">Thông tin cá nhân</a>

            <a href="change_password.php">Đổi mật khẩu</a>

            <a href="login_history.php">Lịch sử đăng nhập</a>

            <a class="logout" href="logout.php"
                onclick="return confirm('Bạn có chắc chắn muốn đăng xuất không?');">
                Đăng xuất
            </a>
        </aside>

        <main class="reader-main">
            <header class="reader-header">
                <h2>Thông tin cá nhân</h2>
                <span>
                    Xin chào,
                    <strong><?= e($userData['full_name'] ?: $userData['username']) ?></strong>
                </span>
            </header>

            <div class="reader-content">
                <?php renderProfileFormView($userData, $extraStats, 'Độc giả (Reader)', 'role-pill-reader'); ?>
            </div>
        </main>
    </div>
</body>

</html>
