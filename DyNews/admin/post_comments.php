<?php
// admin/post_comments.php
// Bình luận trên các bài viết do chính Admin hiện tại đăng

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/post_helpers.php';
require_once __DIR__ . '/../includes/notification_helper.php';
require_once __DIR__ . '/../includes/admin_sidebar.php';

requireAdmin($pdo);

$user = currentUser();
$userId = (int)$user['id'];

function adminPostCommentFlash(string $type, string $message): void
{
    if ($type === 'success') {
        $_SESSION['admin_post_comment_flash_success'] = $message;
    } else {
        $_SESSION['admin_post_comment_flash_error'] = $message;
    }
}

function adminPostCommentUrl(array $params = []): string
{
    $query = [];
    if (!empty($params['status'])) {
        $query['status'] = $params['status'];
    }
    if (!empty($params['post_id']) && (int)$params['post_id'] > 0) {
        $query['post_id'] = (int)$params['post_id'];
    }
    if (!empty($params['search'])) {
        $query['search'] = $params['search'];
    }
    if (!empty($params['page']) && (int)$params['page'] > 1) {
        $query['page'] = (int)$params['page'];
    }

    return 'post_comments.php' . ($query ? '?' . http_build_query($query) : '');
}

$flashSuccess = $_SESSION['admin_post_comment_flash_success'] ?? '';
$flashError   = $_SESSION['admin_post_comment_flash_error'] ?? '';
unset($_SESSION['admin_post_comment_flash_success'], $_SESSION['admin_post_comment_flash_error']);

$allowedStatuses = ['', 'visible', 'hidden'];
$statusFilter = $_GET['status'] ?? '';
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}
$postIdFilter = max(0, (int)($_GET['post_id'] ?? 0));
$search = trim((string)($_GET['search'] ?? ''));
if (mb_strlen($search, 'UTF-8') > 100) {
    $search = mb_substr($search, 0, 100, 'UTF-8');
}
$page = max(1, (int)($_GET['page'] ?? 1));

// ========================================
// XỬ LÝ ẨN / HIỆN / XÓA BÌNH LUẬN TRÊN BÀI VIẾT CỦA ADMIN
// ========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $action    = $_POST['action'] ?? '';
    $commentId = (int)($_POST['comment_id'] ?? 0);

    $redirectParams = [
        'status'  => in_array($_POST['filter_status'] ?? '', $allowedStatuses, true) ? $_POST['filter_status'] : '',
        'post_id' => max(0, (int)($_POST['filter_post_id'] ?? 0)),
        'search'  => trim((string)($_POST['filter_search'] ?? '')),
        'page'    => max(1, (int)($_POST['filter_page'] ?? 1)),
    ];

    if (!csrf_verify($csrfToken)) {
        adminPostCommentFlash('error', 'Yêu cầu không hợp lệ hoặc phiên đã hết hạn. Vui lòng thử lại.');
        redirectTo(adminPostCommentUrl($redirectParams));
    }

    if ($commentId <= 0) {
        adminPostCommentFlash('error', 'ID bình luận không hợp lệ.');
        redirectTo(adminPostCommentUrl($redirectParams));
    }

    try {
        $checkStmt = $pdo->prepare("
            SELECT c.id, c.status
            FROM comments c
            INNER JOIN posts p ON p.id = c.post_id
            WHERE c.id = :id
              AND p.author_id = :author_id
            LIMIT 1
        ");
        $checkStmt->execute([
            ':id'        => $commentId,
            ':author_id' => $userId,
        ]);
        $target = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if (!$target) {
            adminPostCommentFlash('error', 'Không tìm thấy bình luận thuộc bài viết của bạn.');
            redirectTo(adminPostCommentUrl($redirectParams));
        }

        if ($action === 'hide') {
            $stmt = $pdo->prepare("
                UPDATE comments
                SET status = 'hidden',
                    updated_at = NOW()
                WHERE id = :id
            ");
            $stmt->execute([':id' => $commentId]);
            unset($_SESSION['csrf_token']);
            adminPostCommentFlash('success', 'Đã ẩn bình luận #' . $commentId . '.');
        } elseif ($action === 'show') {
            $stmt = $pdo->prepare("
                UPDATE comments
                SET status = 'visible',
                    updated_at = NOW()
                WHERE id = :id
            ");
            $stmt->execute([':id' => $commentId]);
            unset($_SESSION['csrf_token']);
            adminPostCommentFlash('success', 'Đã hiển thị lại bình luận #' . $commentId . '.');
        } elseif ($action === 'delete') {
            $stmt = $pdo->prepare("DELETE FROM comments WHERE id = :id");
            $stmt->execute([':id' => $commentId]);
            unset($_SESSION['csrf_token']);
            adminPostCommentFlash('success', 'Đã xóa vĩnh viễn bình luận #' . $commentId . '.');
        } else {
            adminPostCommentFlash('error', 'Thao tác không hợp lệ.');
        }
    } catch (PDOException $e) {
        error_log('Admin post_comments action error: ' . $e->getMessage());
        adminPostCommentFlash('error', 'Có lỗi xảy ra khi xử lý bình luận.');
    }

    redirectTo(adminPostCommentUrl($redirectParams));
}

// ========================================
// LẤY THÔNG BÁO, THỐNG KÊ & BÌNH LUẬN TỪ BÀI VIẾT CỦA ADMIN
// ========================================
$unreadNotifications = getUnreadNotificationCount($pdo, $userId);
$totalPending = 0;

$stats = [
    'total'         => 0,
    'visible_count' => 0,
    'hidden_count'  => 0,
];
$tabs = [
    ''        => 'Tất cả',
    'visible' => 'Hiển thị',
    'hidden'  => 'Đã ẩn',
];
$tabCounts = [
    ''        => 0,
    'visible' => 0,
    'hidden'  => 0,
];

$ownPosts = [];
$commentsList = [];
$totalFiltered = 0;
$perPage = 15;
$totalPages = 1;
$pageError = '';

try {
    $totalPending = (int)$pdo->query("SELECT COUNT(*) FROM posts WHERE status = 'pending'")->fetchColumn();

    $ownPostsStmt = $pdo->prepare("
        SELECT id, title
        FROM posts
        WHERE author_id = :author_id
        ORDER BY id DESC
    ");
    $ownPostsStmt->execute([':author_id' => $userId]);
    $ownPosts = $ownPostsStmt->fetchAll(PDO::FETCH_ASSOC);

    $statsStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN c.status = 'visible' THEN 1 ELSE 0 END) AS visible_count,
            SUM(CASE WHEN c.status = 'hidden' THEN 1 ELSE 0 END) AS hidden_count
        FROM comments c
        INNER JOIN posts p ON p.id = c.post_id
        WHERE p.author_id = :author_id
    ");
    $statsStmt->execute([':author_id' => $userId]);
    $statsRow = $statsStmt->fetch(PDO::FETCH_ASSOC);

    if ($statsRow) {
        $stats['total'] = (int)($statsRow['total'] ?? 0);
        $stats['visible_count'] = (int)($statsRow['visible_count'] ?? 0);
        $stats['hidden_count'] = (int)($statsRow['hidden_count'] ?? 0);
    }

    $tabCounts[''] = $stats['total'];
    $tabCounts['visible'] = $stats['visible_count'];
    $tabCounts['hidden'] = $stats['hidden_count'];

    $conditions = ["p.author_id = :author_id"];
    $bindParams = [':author_id' => $userId];

    if ($statusFilter !== '') {
        $conditions[] = "c.status = :status";
        $bindParams[':status'] = $statusFilter;
    }

    if ($postIdFilter > 0) {
        $conditions[] = "c.post_id = :post_id";
        $bindParams[':post_id'] = $postIdFilter;
    }

    if ($search !== '') {
        $like = '%' . addcslashes($search, '\\%_') . '%';
        $conditions[] = "(c.content LIKE :s_content OR u.username LIKE :s_user OR u.full_name LIKE :s_name OR p.title LIKE :s_post)";
        $bindParams[':s_content'] = $like;
        $bindParams[':s_user']    = $like;
        $bindParams[':s_name']    = $like;
        $bindParams[':s_post']    = $like;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM comments c
        INNER JOIN posts p ON p.id = c.post_id
        INNER JOIN users u ON u.id = c.user_id
        $whereSql
    ");
    $countStmt->execute($bindParams);
    $totalFiltered = (int)$countStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare("
        SELECT
            c.id,
            c.post_id,
            c.user_id,
            c.parent_id,
            c.content,
            c.status,
            c.created_at,
            u.username,
            u.full_name,
            u.role AS user_role,
            p.title AS post_title,
            p.status AS post_status,
            COALESCE(pu.full_name, pu.username) AS parent_author,
            (
                SELECT COUNT(*)
                FROM comment_likes cl
                WHERE cl.comment_id = c.id
            ) AS like_count,
            (
                SELECT COUNT(*)
                FROM comments rc
                WHERE rc.parent_id = c.id
            ) AS reply_count
        FROM comments c
        INNER JOIN posts p ON p.id = c.post_id
        INNER JOIN users u ON u.id = c.user_id
        LEFT JOIN comments pc ON pc.id = c.parent_id
        LEFT JOIN users pu ON pu.id = pc.user_id
        $whereSql
        ORDER BY c.id ASC
        LIMIT :limit OFFSET :offset
    ");
    foreach ($bindParams as $k => $v) {
        $listStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $commentsList = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Admin post_comments fetch error: ' . $e->getMessage());
    $pageError = 'Không thể tải danh sách bình luận trên bài viết của bạn.';
}
?>
<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bình luận bài viết - DyNews</title>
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

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
            margin-bottom: 24px;
        }

        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: 1fr;
            }
        }

        .stat-card {
            background: white;
            padding: 20px 22px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
        }

        .stat-card p {
            color: #777;
            margin: 0 0 10px;
            font-size: 14px;
        }

        .stat-card h2 {
            font-size: 28px;
            margin: 0;
        }

        .stat-card.blue {
            border-left: 4px solid #0d6efd;
        }

        .stat-card.green {
            border-left: 4px solid #198754;
        }

        .stat-card.red {
            border-left: 4px solid #dc3545;
        }

        .card-box {
            background: #ffffff;
            padding: 24px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
        }

        .card-header-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 16px;
        }

        .card-header-bar h3 {
            margin: 0;
            font-size: 19px;
            color: #212529;
        }

        .tabs {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 16px;
            border-bottom: 1px solid #e5e7eb;
            padding-bottom: 12px;
        }

        .tab {
            display: inline-block;
            padding: 8px 14px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            color: #555;
            background: #f1f3f5;
            transition: 0.2s;
        }

        .tab:hover {
            background: #e2e6ea;
            color: #222;
        }

        .tab.active {
            background: #0d6efd;
            color: #ffffff;
        }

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
            min-width: 240px;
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

        .search-field .form-control {
            width: 100%;
            padding-right: 34px;
        }

        .form-control:focus {
            outline: none;
            border-color: #0d6efd;
            box-shadow: 0 0 0 3px rgba(13, 110, 253, 0.15);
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
            margin-bottom: 16px;
            font-size: 14px;
            color: #555;
        }

        .filter-row select {
            margin-left: 6px;
            max-width: 340px;
        }

        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 960px;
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
            vertical-align: top;
        }

        .data-table tbody tr:hover {
            background: #fafafa;
        }

        .data-table tr.clickable-row {
            cursor: pointer;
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
            font-size: 12px;
            color: #6c757d;
            margin-top: 2px;
        }

        .role-badge {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 600;
            margin-top: 4px;
        }

        .role-admin {
            background: #e0cffc;
            color: #432874;
        }

        .role-author {
            background: #cfe2ff;
            color: #084298;
        }

        .role-reader {
            background: #e9ecef;
            color: #495057;
        }

        .comment-body {
            max-width: 340px;
            line-height: 1.5;
            overflow-wrap: anywhere;
            color: #212529;
        }

        .reply-context {
            font-size: 12px;
            color: #6c757d;
            background: #f8f9fa;
            border-left: 3px solid #0d6efd;
            padding: 4px 8px;
            border-radius: 4px;
            margin-bottom: 6px;
        }

        .comment-meta {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-top: 6px;
            font-size: 12px;
            color: #6c757d;
        }

        .post-title {
            font-weight: 600;
            color: #212529;
            max-width: 220px;
            line-height: 1.4;
        }

        .clickable-row:hover .post-title {
            color: #0d6efd;
        }

        .post-status-note {
            display: block;
            font-size: 12px;
            color: #842029;
            margin-top: 3px;
        }

        .comment-status {
            display: inline-block;
            padding: 4px 11px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }

        .status-visible {
            background: #d1e7dd;
            color: #0f5132;
        }

        .status-hidden {
            background: #f8d7da;
            color: #842029;
        }

        .empty-state {
            text-align: center;
            color: #777;
            padding: 35px 15px;
            font-size: 14px;
        }

        .pagination-bar {
            display: flex;
            align-items: center;
            gap: 7px;
            margin-top: 20px;
            flex-wrap: wrap;
        }

        .page-link {
            display: inline-block;
            padding: 7px 12px;
            border-radius: 5px;
            font-size: 13px;
            text-decoration: none;
            color: #444;
            background: #f1f3f5;
        }

        .page-link:hover {
            background: #e2e6ea;
        }

        .page-link.current {
            background: #0d6efd;
            color: #ffffff;
            font-weight: bold;
        }
    </style>
</head>

<body>
    <div class="admin-layout">
        <?php renderAdminSidebar('post_comments', $totalPending, $unreadNotifications); ?>

        <main class="admin-main">
            <header class="admin-header">
                <h2>Bình luận bài viết của tôi</h2>
                <span>
                    Xin chào,
                    <strong><?= e($user['full_name'] ?: $user['username']) ?></strong>
                </span>
            </header>

            <div class="admin-content">
                <?php if ($flashSuccess !== ''): ?>
                    <div class="notification notification-success"><?= e($flashSuccess) ?></div>
                <?php endif; ?>

                <?php if ($flashError !== ''): ?>
                    <div class="notification notification-error"><?= e($flashError) ?></div>
                <?php endif; ?>

                <?php if ($pageError !== ''): ?>
                    <div class="notification notification-error"><?= e($pageError) ?></div>
                <?php endif; ?>

                <section class="stats-grid">
                    <div class="stat-card blue">
                        <p>Tổng bình luận trên bài viết của tôi</p>
                        <h2><?= number_format($stats['total']) ?></h2>
                    </div>

                    <div class="stat-card green">
                        <p>Đang hiển thị</p>
                        <h2><?= number_format($stats['visible_count']) ?></h2>
                    </div>

                    <div class="stat-card red">
                        <p>Đã ẩn</p>
                        <h2><?= number_format($stats['hidden_count']) ?></h2>
                    </div>
                </section>

                <section class="card-box">
                    <div class="card-header-bar">
                        <h3>Bình luận từ bài viết của bạn (<?= number_format($totalFiltered) ?>)</h3>
                    </div>

                    <div class="tabs">
                        <?php foreach ($tabs as $key => $label): ?>
                            <a class="tab <?= $key === $statusFilter ? 'active' : '' ?>"
                                href="<?= e(adminPostCommentUrl(['status' => $key, 'post_id' => $postIdFilter, 'search' => $search, 'page' => 1])) ?>">
                                <?= e($label) ?> (<?= number_format($tabCounts[$key]) ?>)
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <form method="GET" action="post_comments.php">
                        <input type="hidden" name="status" value="<?= e($statusFilter) ?>">

                        <div class="search-bar">
                            <div class="search-field">
                                <input
                                    type="text"
                                    name="search"
                                    id="searchInput"
                                    class="form-control"
                                    autocomplete="off"
                                    maxlength="100"
                                    placeholder="Tìm theo nội dung bình luận, người bình luận hoặc tiêu đề bài viết..."
                                    data-initial="<?= e($search) ?>"
                                    value="<?= e($search) ?>">
                                <button type="button" class="search-clear" id="searchClear"
                                    aria-label="Xóa nội dung tìm kiếm" title="Xóa nội dung tìm kiếm" hidden>×</button>
                            </div>

                            <button type="submit" class="btn-action btn-edit" style="padding:9px 16px;font-size:14px;">Tìm kiếm</button>
                        </div>

                        <div class="filter-row">
                            <label>
                                Bài viết:
                                <select name="post_id" class="form-control" onchange="this.form.submit()">
                                    <option value="0">Tất cả bài viết của tôi</option>
                                    <?php foreach ($ownPosts as $op): ?>
                                        <option value="<?= (int)$op['id'] ?>" <?= $postIdFilter === (int)$op['id'] ? 'selected' : '' ?>>
                                            <?= e(mb_strimwidth($op['title'], 0, 70, '...', 'UTF-8')) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        </div>
                    </form>

                    <?php if (empty($commentsList)): ?>
                        <div class="empty-state">
                            Chưa có bình luận nào trên các bài viết của bạn phù hợp với bộ lọc hiện tại.
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Người bình luận</th>
                                        <th>Nội dung</th>
                                        <th>Bài viết</th>
                                        <th>Trạng thái</th>
                                        <th>Thời gian</th>
                                        <th class="center">Thao tác</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($commentsList as $cm): ?>
                                        <?php
                                        $commenterName = !empty($cm['full_name']) ? $cm['full_name'] : $cm['username'];
                                        $roleClass = 'role-reader';
                                        $roleLabel = 'Reader';
                                        if ($cm['user_role'] === 'admin') {
                                            $roleClass = 'role-admin';
                                            $roleLabel = 'Admin';
                                        } elseif ($cm['user_role'] === 'author') {
                                            $roleClass = 'role-author';
                                            $roleLabel = 'Author';
                                        }
                                        $commentOpenUrl = '';
                                        if ($cm['post_status'] === 'published') {
                                            $commentOpenUrl = '../index.php?id=' . (int)$cm['post_id'];
                                            $commentOpenUrl .= $cm['status'] === 'visible'
                                                ? '&comment=' . (int)$cm['id'] . '#comment-' . (int)$cm['id']
                                                : '#comments';
                                        }
                                        ?>
                                        <tr<?php if ($commentOpenUrl !== ''): ?> class="clickable-row"
                                            data-href="<?= e($commentOpenUrl) ?>"
                                            title="<?= $cm['status'] === 'visible' ? 'Bấm để xem bài viết tại bình luận này' : 'Bình luận đang ẩn nên không hiện trên bài viết, bấm để mở khu vực bình luận' ?>"
                                            <?php endif; ?>>
                                            <td>#<?= (int)$cm['id'] ?></td>
                                            <td>
                                                <div class="user-name"><?= e($commenterName) ?></div>
                                                <div class="user-sub">@<?= e($cm['username']) ?></div>
                                                <span class="role-badge <?= e($roleClass) ?>"><?= e($roleLabel) ?></span>
                                            </td>
                                            <td class="comment-body">
                                                <?php if ($cm['parent_id'] !== null): ?>
                                                    <div class="reply-context">
                                                        Trả lời <?= e($cm['parent_author'] ?: 'bình luận khác') ?>
                                                    </div>
                                                <?php endif; ?>

                                                <div><?= nl2br(e($cm['content'])) ?></div>

                                                <div class="comment-meta">
                                                    <span>♥ <?= number_format((int)$cm['like_count']) ?> thích</span>
                                                    <?php if ((int)$cm['reply_count'] > 0): ?>
                                                        <span>💬 <?= number_format((int)$cm['reply_count']) ?> trả lời</span>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="post-title"><?= e($cm['post_title']) ?></div>
                                                <?php if ($cm['post_status'] !== 'published'): ?>
                                                    <span class="post-status-note">
                                                        (Bài viết: <?= e(post_status_label($cm['post_status'])) ?>)
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($cm['status'] === 'visible'): ?>
                                                    <span class="comment-status status-visible">Hiển thị</span>
                                                <?php else: ?>
                                                    <span class="comment-status status-hidden">Đã ẩn</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= e(date('d/m/Y H:i', strtotime($cm['created_at']))) ?></td>
                                            <td class="center">
                                                <div class="action-buttons center">
                                                    <?php if ($cm['status'] === 'visible'): ?>
                                                        <form method="POST" action="post_comments.php">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="hide">
                                                            <input type="hidden" name="comment_id" value="<?= (int)$cm['id'] ?>">
                                                            <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                                                            <input type="hidden" name="filter_post_id" value="<?= (int)$postIdFilter ?>">
                                                            <input type="hidden" name="filter_search" value="<?= e($search) ?>">
                                                            <input type="hidden" name="filter_page" value="<?= (int)$page ?>">
                                                            <button type="submit" class="btn-action btn-draft">Ẩn</button>
                                                        </form>
                                                    <?php else: ?>
                                                        <form method="POST" action="post_comments.php">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="show">
                                                            <input type="hidden" name="comment_id" value="<?= (int)$cm['id'] ?>">
                                                            <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                                                            <input type="hidden" name="filter_post_id" value="<?= (int)$postIdFilter ?>">
                                                            <input type="hidden" name="filter_search" value="<?= e($search) ?>">
                                                            <input type="hidden" name="filter_page" value="<?= (int)$page ?>">
                                                            <button type="submit" class="btn-action btn-submit-review">Hiện</button>
                                                        </form>
                                                    <?php endif; ?>

                                                    <form method="POST" action="post_comments.php"
                                                        onsubmit="return confirm('Bạn có chắc chắn muốn xóa vĩnh viễn bình luận #<?= (int)$cm['id'] ?>?');">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="comment_id" value="<?= (int)$cm['id'] ?>">
                                                        <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                                                        <input type="hidden" name="filter_post_id" value="<?= (int)$postIdFilter ?>">
                                                        <input type="hidden" name="filter_search" value="<?= e($search) ?>">
                                                        <input type="hidden" name="filter_page" value="<?= (int)$page ?>">
                                                        <button type="submit" class="btn-action btn-delete">Xóa</button>
                                                    </form>
                                                </div>
                                            </td>
                                            </tr>
                                        <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <?php if ($totalPages > 1): ?>
                            <div class="pagination-bar">
                                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                    <?php if ($i === $page): ?>
                                        <span class="page-link current"><?= $i ?></span>
                                    <?php else: ?>
                                        <a class="page-link"
                                            href="<?= e(adminPostCommentUrl(['status' => $statusFilter, 'post_id' => $postIdFilter, 'search' => $search, 'page' => $i])) ?>">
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

    <script>
        (function() {
            var input = document.getElementById('searchInput');
            var clear = document.getElementById('searchClear');
            if (!input || !clear) return;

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

        document.querySelectorAll('tr.clickable-row').forEach(function(row) {
            row.addEventListener('click', function(e) {
                if (e.target.closest('a, button, form, input, select, textarea, label')) {
                    return;
                }
                if (row.dataset.href) {
                    window.open(row.dataset.href, '_blank', 'noopener');
                }
            });
        });
    </script>
</body>

</html>