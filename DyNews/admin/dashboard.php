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
require_once __DIR__ . '/../includes/notification_helper.php';
require_once __DIR__ . '/../includes/admin_sidebar.php';

// Admin và Moderator được truy cập trang này
requireStaff($pdo);


// Lấy thông tin Admin hiện tại
$user = currentUser();
$userId = (int)$user['id'];
$unreadNotifications = getUnreadNotificationCount($pdo, $userId);


// ========================================
// 2. KHỞI TẠO BIẾN THỐNG KÊ
// ========================================

$totalPublishedPosts = 0;
$totalPending = 0;
$totalViews = 0;
$totalComments = 0;
$totalUsers = 0;

$recentPosts = [];
$databaseError = null;


// ========================================
// 3. LẤY THỐNG KÊ VÀ 5 BÀI VIẾT GẦN ĐÂY
// ========================================

try {
    $sql = "
        SELECT
            SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) AS published_posts,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_posts,
            COALESCE(SUM(CASE WHEN status = 'published' THEN views ELSE 0 END), 0) AS total_views
        FROM posts
    ";

    $stmt = $pdo->query($sql);
    $postStats = $stmt->fetch(PDO::FETCH_ASSOC);

    $totalPublishedPosts = (int)($postStats['published_posts'] ?? 0);
    $totalPending = (int)($postStats['pending_posts'] ?? 0);
    $totalViews = (int)($postStats['total_views'] ?? 0);

    $totalComments = (int)$pdo
        ->query("SELECT COUNT(*) FROM comments WHERE status = 'visible'")
        ->fetchColumn();

    $totalUsers = (int)$pdo
        ->query("SELECT COUNT(*) FROM users")
        ->fetchColumn();

    $recentSql = "
        SELECT
            p.id,
            p.title,
            p.status,
            p.views,
            p.created_at,
            COALESCE(u.full_name, u.username) AS author_name
        FROM posts p
        LEFT JOIN users u ON p.author_id = u.id
        ORDER BY p.created_at DESC, p.id DESC
        LIMIT 5
    ";

    $recentStmt = $pdo->query($recentSql);
    $recentPosts = $recentStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $databaseError = "Không thể tải dữ liệu thống kê.";
}


// ========================================
// 4. HÀM HIỂN THỊ TRẠNG THÁI BÀI VIẾT
// ========================================

function getPostStatus($status)
{
    $statuses = [
        'draft' => [
            'label' => 'Bản nháp',
            'class' => 'status-draft'
        ],
        'pending' => [
            'label' => 'Chờ duyệt',
            'class' => 'status-pending'
        ],
        'published' => [
            'label' => 'Đã đăng',
            'class' => 'status-published'
        ],
        'rejected' => [
            'label' => 'Bị từ chối',
            'class' => 'status-rejected'
        ],
        'hidden' => [
            'label' => 'Đã ẩn',
            'class' => 'status-hidden'
        ]
    ];

    return $statuses[$status] ?? [
        'label' => 'Không xác định',
        'class' => 'status-draft'
    ];
}
?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - DyNews</title>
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
            text-align: center;
        }

        .stat-card p {
            margin: 0 0 12px;
            font-size: 20px;
            font-weight: bold;
        }

        .stat-card h2 {
            font-size: 35px;
            margin: 0 0 10px;
        }

        .stat-card a {
            font-size: 14px;
            color: #0d6efd;
            text-decoration: none;
        }

        .stat-card.blue h2 {
            color: #0d6efd;
        }

        .stat-card.green h2 {
            color: #198754;
        }

        .stat-card.purple h2 {
            color: #6f42c1;
        }
    </style>
</head>

<body>
    <div class="admin-layout">

        <!-- ================================= -->
        <!-- SIDEBAR -->
        <!-- ================================= -->

        <?php renderAdminSidebar('dashboard', $totalPending, $unreadNotifications); ?>


        <!-- ================================= -->
        <!-- MAIN CONTENT -->
        <!-- ================================= -->

        <main class="admin-main">

            <!-- HEADER -->

            <header class="admin-header">
                <h2>Tổng quan</h2>

                <span>
                    Xin chào, <strong><?= e($user['full_name'] ?: $user['username']) ?></strong>
                </span>
            </header>


            <!-- CONTENT -->

            <div class="admin-content">

                <!-- WELCOME -->

                <section class="welcome-box">
                    <h2>
                        Chào mừng trở lại, <?= e($user['full_name'] ?: $user['username']) ?>!
                    </h2>

                    <p>
                        Quản lý bài viết, kiểm duyệt nội dung và theo dõi hoạt động trên DyNews.
                    </p>

                    <br>

                    <a href="posts.php?status=pending" class="btn-create">
                        <span>Duyệt bài viết</span>
                        <?php if ($totalPending > 0): ?>
                            <span class="badge-red"><?= (int)$totalPending ?></span>
                        <?php endif; ?>
                    </a>
                </section>


                <!-- ERROR -->

                <?php if ($databaseError !== null): ?>
                    <div class="notification notification-error">
                        <?= e($databaseError) ?>
                    </div>
                <?php endif; ?>


                <!-- STATISTICS -->

                <section class="stats-grid">
                    <div class="stat-card blue">
                        <p>Bài đã đăng</p>

                        <h2><?= number_format($totalPublishedPosts) ?></h2>

                        <a href="posts.php?status=published">Quản lý bài viết →</a>
                    </div>

                    <div class="stat-card green">
                        <p>Bình luận</p>

                        <h2><?= number_format($totalComments) ?></h2>

                        <a href="comments.php">Quản lý bình luận →</a>
                    </div>

                    <?php if (isAdmin()): ?>
                        <div class="stat-card purple">
                            <p>Tài khoản</p>

                            <h2><?= number_format($totalUsers) ?></h2>

                            <a href="users.php">Quản lý tài khoản →</a>
                        </div>
                    <?php else: ?>
                        <div class="stat-card purple">
                            <p>Chờ duyệt</p>

                            <h2><?= number_format($totalPending) ?></h2>

                            <a href="post_review.php">Duyệt bài →</a>
                        </div>
                    <?php endif; ?>
                </section>


                <!-- RECENT POSTS -->

                <section class="posts-box">
                    <h3>Bài viết gần đây</h3>

                    <table class="posts-table">
                        <thead>
                            <tr>
                                <th>Tiêu đề</th>
                                <th>Tác giả</th>
                                <th>Trạng thái</th>
                                <th>Lượt xem</th>
                                <th>Ngày tạo</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (empty($recentPosts)): ?>
                                <tr>
                                    <td colspan="5" class="empty-message">
                                        Chưa có bài viết nào.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($recentPosts as $post): ?>
                                    <?php $status = getPostStatus($post['status']); ?>
                                    <tr>
                                        <td><?= e($post['title']) ?></td>
                                        <td><?= e($post['author_name'] ?: 'Không rõ') ?></td>
                                        <td>
                                            <span class="post-status <?= e($status['class']) ?>">
                                                <?= e($status['label']) ?>
                                            </span>
                                        </td>
                                        <td><?= number_format((int)$post['views']) ?></td>
                                        <td><?= e(formatDateTimeShort($post['created_at'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>

                    <br>

                    <a href="posts.php">
                        Xem tất cả bài viết →
                    </a>
                </section>

            </div>

        </main>

    </div>
    <?php renderLoginPokeballAnimation($user['full_name'] ?: $user['username']); ?>
</body>

</html>