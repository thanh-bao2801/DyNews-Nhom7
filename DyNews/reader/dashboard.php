<?php
// ========================================
// 1. KẾT NỐI DATABASE VÀ KIỂM TRA QUYỀN
// ========================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

// Chỉ Reader mới được truy cập trang này
requireReader($pdo);

$user = currentUser();
$userId = (int)$user['id'];


// ========================================
// 2. KHỞI TẠO DỮ LIỆU
// ========================================

$totalComments = 0;
$totalLikedPosts = 0;
$totalNotifications = 0;
$unreadNotifications = 0;

$recentComments = [];
$recentLikedPosts = [];
$recentNotifications = [];

$databaseErrors = [];


// ========================================
// 3. LẤY THỐNG KÊ HOẠT ĐỘNG CỦA READER
// ========================================

try {
    // Tổng số bình luận của Reader
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM comments
        WHERE user_id = :user_id
    ");
    $stmt->execute([':user_id' => $userId]);
    $totalComments = (int)$stmt->fetchColumn();

    // Tổng số bài viết Reader đã thích
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM likes
        WHERE user_id = :user_id
    ");
    $stmt->execute([':user_id' => $userId]);
    $totalLikedPosts = (int)$stmt->fetchColumn();
} catch (PDOException $e) {
    $databaseErrors[] = "Không thể tải thống kê hoạt động.";
}


// ========================================
// 4. LẤY THÔNG BÁO
// Yêu cầu đã tạo bảng notifications
// ========================================

try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM notifications
        WHERE user_id = :user_id
    ");
    $stmt->execute([':user_id' => $userId]);
    $totalNotifications = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM notifications
        WHERE user_id = :user_id
          AND read_at IS NULL
    ");
    $stmt->execute([':user_id' => $userId]);
    $unreadNotifications = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT
            n.id,
            n.type,
            n.message,
            n.read_at,
            n.created_at,
            actor.full_name AS actor_name
        FROM notifications n
        LEFT JOIN users actor ON actor.id = n.actor_id
        WHERE n.user_id = :user_id
        ORDER BY n.created_at DESC
        LIMIT 5
    ");
    $stmt->execute([':user_id' => $userId]);
    $recentNotifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $databaseErrors[] = "Chưa tải được thông báo. Hãy kiểm tra bảng notifications.";
}


// ========================================
// 5. LẤY BÌNH LUẬN GẦN ĐÂY CỦA READER
// ========================================

try {
    $stmt = $pdo->prepare("
        SELECT
            c.id,
            c.post_id,
            c.content,
            c.status,
            c.created_at,
            p.title AS post_title,
            p.slug AS post_slug
        FROM comments c
        INNER JOIN posts p ON p.id = c.post_id
        WHERE c.user_id = :user_id
        ORDER BY c.created_at DESC
        LIMIT 5
    ");
    $stmt->execute([':user_id' => $userId]);
    $recentComments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $databaseErrors[] = "Không thể tải bình luận gần đây.";
}


// ========================================
// 6. LẤY BÀI VIẾT ĐÃ THÍCH GẦN ĐÂY
// Chỉ hiển thị bài viết đã xuất bản
// ========================================

try {
    $stmt = $pdo->prepare("
        SELECT
            p.id,
            p.title,
            p.slug,
            l.created_at AS liked_at
        FROM likes l
        INNER JOIN posts p ON p.id = l.post_id
        WHERE l.user_id = :user_id
          AND p.status = 'published'
        ORDER BY l.created_at DESC
        LIMIT 5
    ");
    $stmt->execute([':user_id' => $userId]);
    $recentLikedPosts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $databaseErrors[] = "Không thể tải danh sách bài viết đã thích.";
}

?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Reader Dashboard - DyNews</title>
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

        .btn-view {
            display: inline-block;
            padding: 10px 16px;
            background: #0d6efd;
            color: white;
            text-decoration: none;
            border-radius: 6px;
            margin-top: 18px;
        }

        .btn-view:hover {
            background: #0b5ed7;
        }

        /* STATISTICS */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: white;
            padding: 22px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
        }

        .stat-card p {
            color: #777;
            margin: 0 0 12px;
        }

        .stat-card h2 {
            font-size: 30px;
            margin: 0;
        }

        .stat-card.blue {
            border-left: 4px solid #0d6efd;
        }

        .stat-card.red {
            border-left: 4px solid #dc3545;
        }

        .stat-card.yellow {
            border-left: 4px solid #ffc107;
        }

        /* CONTENT GRID */
        .content-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 25px;
        }

        .data-box {
            background: white;
            padding: 22px;
            border-radius: 10px;
            min-width: 0;
            overflow-x: auto;
        }

        .data-box h3 {
            margin: 0 0 20px;
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 420px;
        }

        .data-table th,
        .data-table td {
            padding: 13px 10px;
            text-align: left;
            border-bottom: 1px solid #eee;
            vertical-align: top;
        }

        .data-table th {
            background: #f8f9fa;
        }

        .data-table a {
            color: #0d6efd;
            text-decoration: none;
        }

        .data-table a:hover {
            text-decoration: underline;
        }

        .empty-message {
            text-align: center !important;
            color: #888;
            padding: 25px !important;
        }

        .comment-content {
            max-width: 300px;
            overflow-wrap: anywhere;
            line-height: 1.5;
        }

        .status-label {
            display: inline-block;
            padding: 4px 9px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .status-visible {
            background: #d1e7dd;
            color: #0f5132;
        }

        .status-hidden {
            background: #f8d7da;
            color: #842029;
        }

        /* NOTIFICATIONS */
        .notification-list {
            display: flex;
            flex-direction: column;
        }

        .notification-item {
            padding: 14px 5px;
            border-bottom: 1px solid #eee;
            line-height: 1.5;
        }

        .notification-item:last-child {
            border-bottom: 0;
        }

        .notification-item.unread {
            background: #f0f6ff;
            padding-left: 12px;
            border-radius: 6px;
        }

        .notification-item small {
            display: block;
            color: #888;
            margin-top: 5px;
        }

        .notification-item strong {
            color: #0d6efd;
        }

        .notice-error {
            background: #f8d7da;
            color: #842029;
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 12px;
        }

        .section-link {
            display: inline-block;
            margin-top: 15px;
            color: #0d6efd;
            text-decoration: none;
        }

        .section-link:hover {
            text-decoration: underline;
        }
    </style>
</head>

<body>

    <div class="reader-layout">

        <!-- SIDEBAR -->
        <aside class="reader-sidebar">

            <div class="reader-logo" style="display:flex;align-items:center;justify-content:center;gap:10px"><img src="../public/images/logo.png" alt="Logo DyNews" width="40" height="40" style="border-radius:50%">DyNews</div>

            <a href="../index.php">
                Xem trang chủ
            </a>

            <hr>

            <h4>KHÔNG GIAN ĐỘC GIẢ</h4>

            <a href="dashboard.php" class="active">
                Tổng quan
            </a>

            <a href="my_comments.php">
                Bình luận của tôi
            </a>

            <a href="liked_posts.php">
                Bài viết đã thích
            </a>

            <a href="notifications.php">
                Thông báo

                <?php if ($unreadNotifications > 0): ?>
                    <span class="notification-badge">
                        <?= $unreadNotifications ?>
                    </span>
                <?php endif; ?>
            </a>

            <hr>

            <h4>TÀI KHOẢN</h4>

            <a href="profile.php">
                Thông tin cá nhân
            </a>

            <a href="change_password.php">
                Đổi mật khẩu
            </a>

            <a href="login_history.php">
                Lịch sử đăng nhập
            </a>

            <a class="logout" href="logout.php"
                onclick="return confirm('Bạn có chắc chắn muốn đăng xuất không?');">
                Đăng xuất
            </a>

        </aside>


        <!-- MAIN CONTENT -->
        <main class="reader-main">

            <header class="reader-header">
                <h2>Tổng quan độc giả</h2>

                <span>
                    Xin chào,
                    <strong><?= e($user['full_name'] ?: $user['username']) ?></strong>
                </span>
            </header>


            <div class="reader-content">

                <!-- WELCOME -->
                <section class="welcome-box">

                    <h2>
                        Chào mừng trở lại,
                        <?= e($user['full_name'] ?: $user['username']) ?>!
                    </h2>

                    <p>
                        Theo dõi những bình luận, bài viết bạn yêu thích
                        và các thông báo mới nhất trên DyNews.
                    </p>

                    <a href="../index.php" class="btn-view">
                        Khám phá bài viết
                    </a>

                </section>


                <!-- DATABASE ERRORS -->
                <?php foreach ($databaseErrors as $error): ?>
                    <div class="notice-error">
                        <?= e($error) ?>
                    </div>
                <?php endforeach; ?>


                <!-- STATISTICS -->
                <section class="stats-grid">

                    <div class="stat-card blue">
                        <p>Tổng bình luận</p>
                        <h2><?= $totalComments ?></h2>
                    </div>

                    <div class="stat-card red">
                        <p>Bài viết đã thích</p>
                        <h2><?= $totalLikedPosts ?></h2>
                    </div>

                    <div class="stat-card yellow">
                        <p>Thông báo chưa đọc</p>
                        <h2><?= $unreadNotifications ?></h2>
                    </div>

                </section>


                <!-- RECENT COMMENTS AND LIKED POSTS -->
                <div class="content-grid">

                    <!-- RECENT COMMENTS -->
                    <section class="data-box">

                        <h3>Bình luận gần đây</h3>

                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Bình luận</th>
                                    <th>Bài viết</th>
                                    <th>Trạng thái</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php if (empty($recentComments)): ?>

                                    <tr>
                                        <td colspan="3" class="empty-message">
                                            Bạn chưa có bình luận nào.
                                        </td>
                                    </tr>

                                <?php else: ?>

                                    <?php foreach ($recentComments as $comment): ?>
                                        <tr>
                                            <td class="comment-content">
                                                <?= e($comment['content']) ?>
                                            </td>

                                            <td>
                                                <?= e($comment['post_title']) ?>
                                            </td>

                                            <td>
                                                <?php if ($comment['status'] === 'visible'): ?>
                                                    <span class="status-label status-visible">
                                                        Hiển thị
                                                    </span>
                                                <?php else: ?>
                                                    <span class="status-label status-hidden">
                                                        Đã ẩn
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>

                                <?php endif; ?>
                            </tbody>
                        </table>

                        <a href="my_comments.php" class="section-link">
                            Quản lý bình luận của tôi →
                        </a>

                    </section>


                    <!-- RECENT LIKED POSTS -->
                    <section class="data-box">

                        <h3>Bài viết đã thích gần đây</h3>

                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Tiêu đề bài viết</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php if (empty($recentLikedPosts)): ?>

                                    <tr>
                                        <td class="empty-message">
                                            Bạn chưa thích bài viết nào.
                                        </td>
                                    </tr>

                                <?php else: ?>

                                    <?php foreach ($recentLikedPosts as $post): ?>
                                        <tr>
                                            <td>
                                                <?= e($post['title']) ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>

                                <?php endif; ?>
                            </tbody>
                        </table>

                        <a href="liked_posts.php" class="section-link">
                            Xem tất cả bài viết đã thích →
                        </a>

                    </section>

                </div>


                <!-- RECENT NOTIFICATIONS -->
                <section class="data-box">

                    <h3>Thông báo gần đây</h3>

                    <div class="notification-list">

                        <?php if (empty($recentNotifications)): ?>

                            <div class="empty-message">
                                Bạn chưa có thông báo nào.
                            </div>

                        <?php else: ?>

                            <?php foreach ($recentNotifications as $notification): ?>

                                <div class="notification-item <?= $notification['read_at'] === null ? 'unread' : '' ?>">

                                    <strong>
                                        <?= e($notification['actor_name'] ?: 'Người dùng') ?>
                                    </strong>

                                    <?= e($notification['message']) ?>

                                    <small>
                                        <?= e(formatDateTimeShort($notification['created_at'])) ?>

                                        <?php if ($notification['read_at'] === null): ?>
                                            · Chưa đọc
                                        <?php else: ?>
                                            · Đã đọc
                                        <?php endif; ?>
                                    </small>

                                </div>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </div>

                    <a href="notifications.php" class="section-link">
                        Xem tất cả thông báo →
                    </a>

                </section>

            </div>

        </main>

    </div>
    <?php renderLoginPokeballAnimation($user['full_name'] ?: $user['username']); ?>

</body>

</html>