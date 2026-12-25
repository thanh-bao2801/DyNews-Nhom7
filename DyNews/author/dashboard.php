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
require_once __DIR__ . '/../includes/author_sidebar.php';

// Chỉ Author mới được truy cập trang này
requireAuthor($pdo);

// Lấy thông tin Author hiện tại
$user = currentUser();
$userId = (int)$user['id'];
$unreadNotifications = getUnreadNotificationCount($pdo, $userId);


// ========================================
// 2. KHỞI TẠO BIẾN THỐNG KÊ
// ========================================

$totalPosts = 0;
$draftPosts = 0;
$pendingPosts = 0;
$publishedPosts = 0;
$rejectedPosts = 0;

$recentPosts = [];
$databaseError = null;


// ========================================
// 3. LẤY THỐNG KÊ VÀ 5 BÀI VIẾT GẦN ĐÂY
// ========================================

try {
    $sql = "
        SELECT
            COUNT(*) AS total_posts,
            SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS draft_posts,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_posts,
            SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) AS published_posts,
            SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected_posts
        FROM posts
        WHERE author_id = :author_id
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':author_id' => $userId
    ]);

    $stats = $stmt->fetch(PDO::FETCH_ASSOC);

    $totalPosts = (int)($stats['total_posts'] ?? 0);
    $draftPosts = (int)($stats['draft_posts'] ?? 0);
    $pendingPosts = (int)($stats['pending_posts'] ?? 0);
    $publishedPosts = (int)($stats['published_posts'] ?? 0);
    $rejectedPosts = (int)($stats['rejected_posts'] ?? 0);

    $recentSql = "
        SELECT
            id,
            title,
            status,
            views,
            created_at
        FROM posts
        WHERE author_id = :author_id
        ORDER BY created_at DESC, id DESC
        LIMIT 5
    ";

    $recentStmt = $pdo->prepare($recentSql);
    $recentStmt->execute([
        ':author_id' => $userId
    ]);

    $recentPosts = $recentStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $databaseError = "Không thể tải dữ liệu bài viết.";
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
    <title>Author Dashboard - DyNews</title>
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

        /* STATISTICS */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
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
            font-size: 18px;
        }

        .stat-card h2 {
            font-size: 35px;
            margin: 0;
        }

        .stat-card.blue {
            border-left: 4px solid #0d6efd;
        }

        .stat-card.yellow {
            border-left: 4px solid #ffc107;
        }

        .stat-card.green {
            border-left: 4px solid #198754;
        }

        .stat-card.red {
            border-left: 4px solid #dc3545;
        }

        .posts-table td.col-title {
            font-weight: bold;
        }

        .posts-table th.col-title,
        .posts-table td.col-title {
            width: 40%;
            min-width: 280px;
        }

        .posts-table th.center,
        .posts-table td.center {
            text-align: center;
            white-space: nowrap;
        }

        .clickable-row:hover td:first-child {
            color: #0d6efd;
        }
    </style>
</head>

<body>
    <div class="author-layout">

        <!-- ================================= -->
        <!-- SIDEBAR -->
        <!-- ================================= -->

        <?php renderAuthorSidebar('dashboard', $unreadNotifications); ?>


        <!-- ================================= -->
        <!-- MAIN CONTENT -->
        <!-- ================================= -->

        <main class="author-main">

            <!-- HEADER -->

            <header class="author-header">
                <h2>Tổng quan</h2>

                <span>
                    Xin chào, <strong><?= e($user['full_name'] ?: $user['username']) ?></strong>
                </span>
            </header>


            <!-- CONTENT -->

            <div class="author-content">

                <!-- WELCOME -->

                <section class="welcome-box">
                    <h2>
                        Chào mừng trở lại, <?= e($user['full_name'] ?: $user['username']) ?>!
                    </h2>

                    <p>
                        Quản lý bài viết và theo dõi hoạt động của bạn trên DyNews.
                    </p>

                    <br>

                    <a href="create_post.php" class="btn-create">
                        + Viết bài mới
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
                        <p>Tổng bài viết</p>
                        <h2><?= number_format($totalPosts) ?></h2>
                    </div>

                    <div class="stat-card yellow">
                        <p>Chờ duyệt</p>
                        <h2><?= number_format($pendingPosts) ?></h2>
                    </div>

                    <div class="stat-card green">
                        <p>Đã đăng</p>
                        <h2><?= number_format($publishedPosts) ?></h2>
                    </div>

                    <div class="stat-card red">
                        <p>Bị từ chối</p>
                        <h2><?= number_format($rejectedPosts) ?></h2>
                    </div>
                </section>


                <!-- RECENT POSTS -->

                <section class="posts-box">
                    <h3>Bài viết gần đây</h3>

                    <table class="posts-table">
                        <thead>
                            <tr>
                                <th class="col-title">Tiêu đề</th>
                                <th class="center">Trạng thái</th>
                                <th class="center">Lượt xem</th>
                                <th class="center">Ngày tạo</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (empty($recentPosts)): ?>
                                <tr>
                                    <td colspan="4" class="empty-message">
                                        Bạn chưa có bài viết nào.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($recentPosts as $post): ?>
                                    <?php $status = getPostStatus($post['status']); ?>
                                    <tr class="clickable-row"
                                        data-href="create_post.php?id=<?= (int)$post['id'] ?>">

                                        <!-- TIÊU ĐỀ -->
                                        <td class="col-title"><?= e($post['title']) ?></td>

                                        <!-- TRẠNG THÁI BÀI VIẾT -->
                                        <td class="center">
                                            <span class="post-status <?= e($status['class']) ?>">
                                                <?= e($status['label']) ?>
                                            </span>
                                        </td>

                                        <!-- LƯỢT XEM -->
                                        <td class="center"><?= number_format((int)$post['views']) ?></td>

                                        <!-- NGÀY TẠO -->
                                        <td class="center">
                                            <?= e(formatDateTime($post['created_at'])) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>

                    <br>

                    <a href="my_posts.php">
                        Xem tất cả bài viết →
                    </a>
                </section>

            </div>

        </main>

    </div>

    <script>
        document.querySelectorAll('tr.clickable-row').forEach(function(row) {
            row.addEventListener('click', function(e) {
                if (e.target.closest('a, button, form, input, select, textarea, label')) {
                    return;
                }
                if (row.dataset.href) {
                    window.location.href = row.dataset.href;
                }
            });
        });
    </script>
    <?php renderLoginPokeballAnimation($user['full_name'] ?: $user['username']); ?>
</body>

</html>