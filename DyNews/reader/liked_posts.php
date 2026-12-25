<?php
// reader/liked_posts.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireReader($pdo);

$user = currentUser();
$userId = (int)$user['id'];

function likedPostsUrl(array $params = []): string
{
    $query = [];
    if (!empty($params['cat']) && (int)$params['cat'] > 0) {
        $query['cat'] = (int)$params['cat'];
    }
    if (!empty($params['search'])) {
        $query['search'] = $params['search'];
    }
    if (!empty($params['page']) && (int)$params['page'] > 1) {
        $query['page'] = (int)$params['page'];
    }

    return 'liked_posts.php' . ($query ? '?' . http_build_query($query) : '');
}

$flashSuccess = $_SESSION['liked_flash_success'] ?? '';
$flashError   = $_SESSION['liked_flash_error'] ?? '';
unset($_SESSION['liked_flash_success'], $_SESSION['liked_flash_error']);

$catFilter = max(0, (int)($_GET['cat'] ?? 0));
$search    = trim((string)($_GET['search'] ?? ''));
$page      = max(1, (int)($_GET['page'] ?? 1));

// ========================================
// XỬ LÝ BỎ THÍCH BÀI VIẾT (POST)
// ========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $action    = $_POST['action'] ?? '';
    $postId    = (int)($_POST['post_id'] ?? 0);

    $redirectParams = [
        'cat'    => max(0, (int)($_POST['filter_cat'] ?? 0)),
        'search' => trim((string)($_POST['filter_search'] ?? '')),
        'page'   => max(1, (int)($_POST['filter_page'] ?? 1)),
    ];

    if (!csrf_verify($csrfToken)) {
        $_SESSION['liked_flash_error'] = 'Yêu cầu không hợp lệ hoặc phiên đã hết hạn.';
        redirectTo(likedPostsUrl($redirectParams));
    }

    if ($action === 'unlike' && $postId > 0) {
        try {
            $delStmt = $pdo->prepare("
                DELETE FROM likes
                WHERE user_id = :user_id AND post_id = :post_id
            ");
            $delStmt->execute([
                ':user_id' => $userId,
                ':post_id' => $postId,
            ]);

            unset($_SESSION['csrf_token']);
            if ($delStmt->rowCount() > 0) {
                $_SESSION['liked_flash_success'] = 'Đã bỏ thích bài viết khỏi danh sách của bạn.';
            } else {
                $_SESSION['liked_flash_error'] = 'Bài viết không có trong danh sách đã thích.';
            }
        } catch (PDOException $e) {
            error_log('Reader unlike error: ' . $e->getMessage());
            $_SESSION['liked_flash_error'] = 'Có lỗi xảy ra khi cập nhật lượt thích.';
        }
    }

    redirectTo(likedPostsUrl($redirectParams));
}

// ========================================
// LẤY THÔNG BÁO, THỐNG KÊ & DANH SÁCH BÀI ĐÃ THÍCH
// ========================================
$unreadNotifications = 0;
$totalLiked = 0;
$totalCategories = 0;
$categories = [];
$likedPosts = [];
$totalFiltered = 0;
$perPage = 9;
$totalPages = 1;
$databaseError = '';

try {
    $notifStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM notifications
        WHERE user_id = :user_id AND read_at IS NULL
    ");
    $notifStmt->execute([':user_id' => $userId]);
    $unreadNotifications = (int)$notifStmt->fetchColumn();

    $statStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_liked,
            COUNT(DISTINCT p.category_id) AS total_categories
        FROM likes l
        INNER JOIN posts p ON p.id = l.post_id
        WHERE l.user_id = :user_id
          AND p.status = 'published'
    ");
    $statStmt->execute([':user_id' => $userId]);
    $statRow = $statStmt->fetch(PDO::FETCH_ASSOC);
    if ($statRow) {
        $totalLiked      = (int)($statRow['total_liked'] ?? 0);
        $totalCategories = (int)($statRow['total_categories'] ?? 0);
    }

    $catStmt = $pdo->prepare("
        SELECT DISTINCT c.id, c.name
        FROM likes l
        INNER JOIN posts p ON p.id = l.post_id
        INNER JOIN categories c ON c.id = p.category_id
        WHERE l.user_id = :user_id
          AND p.status = 'published'
        ORDER BY c.name
    ");
    $catStmt->execute([':user_id' => $userId]);
    $categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);

    $conditions = ["l.user_id = :user_id", "p.status = 'published'"];
    $bindParams = [':user_id' => $userId];

    if ($catFilter > 0) {
        $conditions[] = "p.category_id = :cat_id";
        $bindParams[':cat_id'] = $catFilter;
    }

    if ($search !== '') {
        $conditions[] = "(p.title LIKE :search_title OR p.content LIKE :search_content OR COALESCE(u.full_name, u.username) LIKE :search_author)";
        // Escape ký tự đặc biệt của LIKE để tìm đúng chuỗi người dùng gõ
        $like = '%' . addcslashes($search, '\\%_') . '%';
        $bindParams[':search_title']   = $like;
        $bindParams[':search_content'] = $like;
        $bindParams[':search_author']  = $like;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM likes l
        INNER JOIN posts p ON p.id = l.post_id
        LEFT JOIN users u ON u.id = p.author_id
        $whereSql
    ");
    $countStmt->execute($bindParams);
    $totalFiltered = (int)$countStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare("
        SELECT
            p.id,
            p.title,
            p.summary,
            p.thumbnail,
            p.views,
            p.published_at,
            p.created_at,
            c.name AS category_name,
            COALESCE(u.full_name, u.username) AS author_name,
            (SELECT COUNT(*) FROM comments cm WHERE cm.post_id = p.id AND cm.status = 'visible') AS comment_count
        FROM likes l
        INNER JOIN posts p ON p.id = l.post_id
        LEFT JOIN categories c ON c.id = p.category_id
        LEFT JOIN users u ON u.id = p.author_id
        $whereSql
        ORDER BY l.created_at DESC
        LIMIT :limit OFFSET :offset
    ");
    foreach ($bindParams as $k => $v) {
        $listStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $likedPosts = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Reader liked_posts error: ' . $e->getMessage());
    $databaseError = 'Không thể tải danh sách bài viết đã thích.';
}
?>
<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bài viết đã thích - DyNews</title>
    <link rel="icon" type="image/png" href="../public/images/logo.png">
    <link rel="stylesheet" href="../public/css/styles.css">
    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f4f6fb;
            font-family: Arial, sans-serif;
            color: #1e293b;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 18px;
            margin-bottom: 24px;
        }

        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: 1fr;
            }
        }

        .stat-card {
            background: #ffffff;
            padding: 20px 22px;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
        }

        .stat-card p {
            margin: 0 0 8px;
            font-size: 14px;
            color: #64748b;
            font-weight: 600;
        }

        .stat-card h2 {
            margin: 0;
            font-size: 30px;
            color: #0f172a;
        }

        .stat-card.rose { border-left: 4px solid #e11d48; }
        .stat-card.blue { border-left: 4px solid #2563eb; }

        .panel-box {
            background: #ffffff;
            padding: 24px;
            border-radius: 14px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 16px rgba(15, 23, 42, 0.04);
        }

        .panel-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 18px;
        }

        .panel-head h3 {
            margin: 0;
            font-size: 19px;
            color: #0f172a;
        }

        .toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            margin-bottom: 22px;
        }

        .form-control {
            padding: 10px 13px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 14px;
            font-family: inherit;
            color: #0f172a;
            background: #ffffff;
        }

        .form-control:focus {
            outline: none;
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.14);
        }

        .search-input {
            flex: 1;
            min-width: 220px;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 10px 16px;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600;
            border: 1px solid transparent;
            cursor: pointer;
            text-decoration: none;
            transition: 0.18s;
        }

        .btn-primary {
            background: #2563eb;
            color: #ffffff;
        }

        .btn-primary:hover {
            background: #1d4ed8;
        }

        .btn-secondary {
            background: #ffffff;
            color: #475569;
            border-color: #cbd5e1;
        }

        .btn-secondary:hover {
            background: #f1f5f9;
        }

        .posts-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 20px;
        }

        @media (max-width: 1120px) {
            .posts-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 680px) {
            .posts-grid {
                grid-template-columns: 1fr;
            }
        }

        .post-card {
            display: flex;
            flex-direction: column;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            overflow: hidden;
            background: #ffffff;
            transition: transform 0.18s ease, box-shadow 0.18s ease;
        }

        .post-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 24px rgba(15, 23, 42, 0.08);
        }

        .post-thumb {
            display: block;
            height: 165px;
            background: linear-gradient(135deg, #2563eb, #0ea5e9);
            overflow: hidden;
            text-decoration: none;
        }

        .post-thumb img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }

        .post-thumb-placeholder {
            width: 100%;
            height: 100%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #ffffff;
            font-size: 46px;
            font-weight: 700;
            letter-spacing: 1px;
        }

        .post-card-body {
            padding: 16px 18px 18px;
            display: flex;
            flex-direction: column;
            flex: 1;
        }

        .post-cat {
            display: inline-block;
            align-self: flex-start;
            background: #eff6ff;
            color: #1d4ed8;
            font-size: 12px;
            font-weight: 700;
            padding: 3px 10px;
            border-radius: 999px;
            margin-bottom: 10px;
        }

        .post-title {
            margin: 0 0 8px;
            font-size: 16.5px;
            line-height: 1.4;
        }

        .post-title a {
            color: #0f172a;
            text-decoration: none;
        }

        .post-title a:hover {
            color: #2563eb;
        }

        .post-summary {
            margin: 0 0 14px;
            font-size: 13.5px;
            line-height: 1.5;
            color: #64748b;
            flex: 1;
        }

        .post-meta {
            font-size: 12.5px;
            color: #64748b;
            padding-top: 10px;
            border-top: 1px dashed #e2e8f0;
            margin-bottom: 12px;
            line-height: 1.6;
        }

        .post-actions {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }

        .post-actions form {
            margin: 0;
        }

        .notice-success {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #bbf7d0;
            padding: 12px 16px;
            border-radius: 10px;
            margin-bottom: 18px;
            font-size: 14px;
        }

        .notice-error {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
            padding: 12px 16px;
            border-radius: 10px;
            margin-bottom: 18px;
            font-size: 14px;
        }

        .empty-state {
            text-align: center;
            padding: 46px 20px;
            color: #64748b;
        }

        .empty-state h4 {
            margin: 0 0 8px;
            color: #0f172a;
            font-size: 18px;
        }

        .empty-state p {
            margin: 0 0 18px;
            font-size: 14px;
        }

        .pagination-bar {
            display: flex;
            align-items: center;
            gap: 7px;
            margin-top: 22px;
            flex-wrap: wrap;
        }

        .page-link {
            display: inline-block;
            padding: 7px 12px;
            border-radius: 6px;
            font-size: 13px;
            text-decoration: none;
            color: #475569;
            background: #f1f5f9;
        }

        .page-link:hover {
            background: #e2e8f0;
        }

        .page-link.current {
            background: #2563eb;
            color: #ffffff;
            font-weight: bold;
        }
    </style>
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

            <a href="liked_posts.php" class="active">Bài viết đã thích</a>

            <a href="notifications.php">
                <span>Thông báo</span>
                <?php if ($unreadNotifications > 0): ?>
                    <span class="notification-badge"><?= $unreadNotifications ?></span>
                <?php endif; ?>
            </a>

            <hr>

            <h4>TÀI KHOẢN</h4>

            <a href="profile.php">Thông tin cá nhân</a>

            <a href="change_password.php">Đổi mật khẩu</a>

            <a href="login_history.php">Lịch sử đăng nhập</a>

            <a class="logout" href="logout.php"
                onclick="return confirm('Bạn có chắc chắn muốn đăng xuất không?');">
                Đăng xuất
            </a>
        </aside>

        <main class="reader-main">
            <header class="reader-header">
                <h2>Bài viết đã thích</h2>
                <span>
                    Xin chào,
                    <strong><?= e($user['full_name'] ?: $user['username']) ?></strong>
                </span>
            </header>

            <div class="reader-content">
                <?php if ($flashSuccess !== ''): ?>
                    <div class="notice-success"><?= e($flashSuccess) ?></div>
                <?php endif; ?>

                <?php if ($flashError !== ''): ?>
                    <div class="notice-error"><?= e($flashError) ?></div>
                <?php endif; ?>

                <?php if ($databaseError !== ''): ?>
                    <div class="notice-error"><?= e($databaseError) ?></div>
                <?php endif; ?>

                <section class="stats-grid">
                    <div class="stat-card rose">
                        <p>Tổng bài đã thích</p>
                        <h2><?= number_format($totalLiked) ?></h2>
                    </div>

                    <div class="stat-card blue">
                        <p>Chuyên mục quan tâm</p>
                        <h2><?= number_format($totalCategories) ?></h2>
                    </div>
                </section>

                <section class="panel-box">
                    <div class="panel-head">
                        <h3>Bộ sưu tập bài viết yêu thích (<?= number_format($totalFiltered) ?>)</h3>
                    </div>

                    <form method="GET" action="liked_posts.php" class="toolbar">
                        <input
                            type="text"
                            name="search"
                            class="form-control search-input"
                            placeholder="Tìm theo tiêu đề, nội dung hoặc tác giả..."
                            value="<?= e($search) ?>">

                        <select name="cat" class="form-control" onchange="this.form.submit()">
                            <option value="0">Tất cả chuyên mục</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= (int)$cat['id'] ?>" <?= $catFilter === (int)$cat['id'] ? 'selected' : '' ?>>
                                    <?= e($cat['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <button type="submit" class="btn btn-primary">Lọc</button>

                        <?php if ($search !== '' || $catFilter > 0): ?>
                            <a href="liked_posts.php" class="btn btn-secondary">Xóa lọc</a>
                        <?php endif; ?>
                    </form>

                    <?php if (empty($likedPosts)): ?>
                        <div class="empty-state">
                            <?php if ($search !== '' || $catFilter > 0): ?>
                                <h4>Không tìm thấy bài viết phù hợp</h4>
                                <p>Hãy thử đổi từ khóa hoặc chuyên mục khác.</p>
                            <?php else: ?>
                                <h4>Chưa có bài viết đã thích nào</h4>
                                <p>Hãy nhấn nút "Thích bài viết" khi đọc tin trên DyNews để lưu những bài viết yêu thích tại đây.</p>
                                <a href="../index.php" class="btn btn-primary">Xem bài viết mới nhất</a>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="posts-grid">
                            <?php foreach ($likedPosts as $post): ?>
                                <?php
                                $thumbPath = !empty($post['thumbnail']) ? '../' . ltrim((string)$post['thumbnail'], '/') : '';
                                $hasThumb = $thumbPath !== '' && is_file(__DIR__ . '/../' . ltrim((string)$post['thumbnail'], '/'));
                                $catChar = mb_strtoupper(mb_substr($post['category_name'] ?: 'D', 0, 1, 'UTF-8'), 'UTF-8');
                                ?>
                                <article class="post-card">
                                    <a href="../index.php?id=<?= (int)$post['id'] ?>" class="post-thumb" target="_blank" rel="noopener noreferrer">
                                        <?php if ($hasThumb): ?>
                                            <img src="<?= e($thumbPath) ?>" alt="<?= e($post['title']) ?>">
                                        <?php else: ?>
                                            <div class="post-thumb-placeholder"><?= e($catChar) ?></div>
                                        <?php endif; ?>
                                    </a>

                                    <div class="post-card-body">
                                        <span class="post-cat"><?= e($post['category_name'] ?: 'Tin tức') ?></span>

                                        <h4 class="post-title">
                                            <a href="../index.php?id=<?= (int)$post['id'] ?>" target="_blank" rel="noopener noreferrer">
                                                <?= e($post['title']) ?>
                                            </a>
                                        </h4>

                                        <p class="post-summary">
                                            <?= e(mb_strimwidth((string)($post['summary'] ?: 'Nhấn vào bài viết để xem nội dung chi tiết.'), 0, 120, '...', 'UTF-8')) ?>
                                        </p>

                                        <div class="post-meta">
                                            <div>✍ <?= e($post['author_name'] ?: 'Tác giả') ?> · 👁 <?= number_format((int)$post['views']) ?> · 💬 <?= number_format((int)$post['comment_count']) ?></div>
                                        </div>

                                        <div class="post-actions">
                                            <a href="../index.php?id=<?= (int)$post['id'] ?>" class="btn-action btn-edit" target="_blank" rel="noopener noreferrer">
                                                Đọc bài →
                                            </a>

                                            <form method="POST" action="liked_posts.php"
                                                onsubmit="return confirm('Bỏ thích bài viết này?');">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="unlike">
                                                <input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>">
                                                <input type="hidden" name="filter_cat" value="<?= (int)$catFilter ?>">
                                                <input type="hidden" name="filter_search" value="<?= e($search) ?>">
                                                <input type="hidden" name="filter_page" value="<?= (int)$page ?>">
                                                <button type="submit" class="btn-action btn-delete">Bỏ thích</button>
                                            </form>
                                        </div>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>

                        <?php if ($totalPages > 1): ?>
                            <div class="pagination-bar">
                                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                    <?php if ($i === $page): ?>
                                        <span class="page-link current"><?= $i ?></span>
                                    <?php else: ?>
                                        <a class="page-link" href="<?= e(likedPostsUrl(['cat' => $catFilter, 'search' => $search, 'page' => $i])) ?>">
                                            <?= $i ?>
                                        </a>
                                    <?php endif; ?>
                                <?php endfor; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
            </div>
        </main>
    </div>
</body>

</html>
