<?php
// admin/comments.php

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
requireStaff($pdo);

$user = currentUser();
$unreadNotifications = getUnreadNotificationCount($pdo, (int)($user['id'] ?? 0));

// ========================================
// 2. HÀM HỖ TRỢ FLASH MESSAGE & URL LỌC
// ========================================

function commentFlash(string $type, string $message): void
{
    if ($type === 'success') {
        $_SESSION['comment_flash_success'] = $message;
    } else {
        $_SESSION['comment_flash_error'] = $message;
    }
}

function commentListUrl(array $params = []): string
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
    if (!empty($params['sort'])) {
        $query['sort'] = $params['sort'];
    }
    if (!empty($params['page']) && (int)$params['page'] > 1) {
        $query['page'] = (int)$params['page'];
    }

    return 'comments.php' . ($query ? '?' . http_build_query($query) : '');
}

$flashSuccess = $_SESSION['comment_flash_success'] ?? '';
$flashError = $_SESSION['comment_flash_error'] ?? '';
unset($_SESSION['comment_flash_success'], $_SESSION['comment_flash_error']);

// Đọc bộ lọc hiện tại
$statusFilter = $_GET['status'] ?? '';
$allowedStatuses = ['', 'visible', 'hidden'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

$postIdFilter = max(0, (int)($_GET['post_id'] ?? 0));
$search = trim((string)($_GET['search'] ?? ''));

$sort = $_GET['sort'] ?? '';
$allowedSorts = ['', 'newest', 'likes']; // '' = Tất cả (ID thấp đến cao)
if (!in_array($sort, $allowedSorts, true)) {
    $sort = '';
}

$page = max(1, (int)($_GET['page'] ?? 1));

$currentFilterParams = [
    'status'  => $statusFilter,
    'post_id' => $postIdFilter,
    'search'  => $search,
    'sort'    => $sort,
    'page'    => $page,
];

// ========================================
// 3. XỬ LÝ THAO TÁC BÌNH LUẬN (POST)
// ========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';
    $commentId = (int)($_POST['comment_id'] ?? 0);

    $redirectParams = [
        'status'  => in_array($_POST['filter_status'] ?? '', $allowedStatuses, true) ? $_POST['filter_status'] : '',
        'post_id' => max(0, (int)($_POST['filter_post_id'] ?? 0)),
        'search'  => trim((string)($_POST['filter_search'] ?? '')),
        'sort'    => in_array($_POST['filter_sort'] ?? '', $allowedSorts, true) ? $_POST['filter_sort'] : '',
        'page'    => max(1, (int)($_POST['filter_page'] ?? 1)),
    ];

    if (!csrf_verify($csrfToken)) {
        commentFlash('error', 'Yêu cầu không hợp lệ hoặc phiên đã hết hạn. Vui lòng thử lại.');
        redirectTo(commentListUrl($redirectParams));
    }

    if ($commentId <= 0) {
        commentFlash('error', 'ID bình luận không hợp lệ.');
        redirectTo(commentListUrl($redirectParams));
    }

    try {
        // Kiểm tra bình luận có tồn tại không
        $checkStmt = $pdo->prepare("
            SELECT id, status, parent_id
            FROM comments
            WHERE id = :id
            LIMIT 1
        ");
        $checkStmt->execute([':id' => $commentId]);
        $targetComment = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if (!$targetComment) {
            commentFlash('error', 'Không tìm thấy bình luận.');
            redirectTo(commentListUrl($redirectParams));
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
            commentFlash('success', 'Đã ẩn bình luận #' . $commentId . ' khỏi trang bài viết.');
        } elseif ($action === 'show') {
            $stmt = $pdo->prepare("
                UPDATE comments
                SET status = 'visible',
                    updated_at = NOW()
                WHERE id = :id
            ");
            $stmt->execute([':id' => $commentId]);

            unset($_SESSION['csrf_token']);
            commentFlash('success', 'Đã hiển thị lại bình luận #' . $commentId . '.');
        } elseif ($action === 'delete') {
            $stmt = $pdo->prepare("
                DELETE FROM comments
                WHERE id = :id
            ");
            $stmt->execute([':id' => $commentId]);

            unset($_SESSION['csrf_token']);
            commentFlash('success', 'Đã xóa vĩnh viễn bình luận #' . $commentId . '.');
        } else {
            commentFlash('error', 'Thao tác không hợp lệ.');
        }
    } catch (PDOException $e) {
        error_log('Admin comments action error: ' . $e->getMessage());
        commentFlash('error', 'Có lỗi xảy ra khi xử lý bình luận.');
    }

    redirectTo(commentListUrl($redirectParams));
}

// ========================================
// 4. LẤY THỐNG KÊ, BỘ LỌC & DANH SÁCH BÌNH LUẬN
// ========================================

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

$commentsList = [];
$totalFiltered = 0;
$perPage = 20;
$totalPages = 1;
$pageError = '';

try {
    // Badge "Duyệt bài" trên sidebar
    $totalPending = (int)$pdo
        ->query("SELECT COUNT(*) FROM posts WHERE status = 'pending'")
        ->fetchColumn();

    // Thống kê nhanh
    $statsRow = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN status = 'visible' THEN 1 ELSE 0 END) AS visible_count,
            SUM(CASE WHEN status = 'hidden' THEN 1 ELSE 0 END) AS hidden_count
        FROM comments
    ")->fetch(PDO::FETCH_ASSOC);

    if ($statsRow) {
        $stats['total'] = (int)($statsRow['total'] ?? 0);
        $stats['visible_count'] = (int)($statsRow['visible_count'] ?? 0);
        $stats['hidden_count'] = (int)($statsRow['hidden_count'] ?? 0);
    }

    $tabCounts[''] = $stats['total'];
    $tabCounts['visible'] = $stats['visible_count'];
    $tabCounts['hidden'] = $stats['hidden_count'];

    // Xây dựng điều kiện WHERE
    $conditions = [];
    $bindParams = [];

    if ($statusFilter !== '') {
        $conditions[] = "c.status = :status";
        $bindParams[':status'] = $statusFilter;
    }

    if ($postIdFilter > 0) {
        $conditions[] = "c.post_id = :post_id";
        $bindParams[':post_id'] = $postIdFilter;
    }

    if ($search !== '') {
        $conditions[] = "(
            c.content LIKE :search_content
            OR u.username LIKE :search_username
            OR u.full_name LIKE :search_fullname
            OR p.title LIKE :search_post
        )";
        // Escape ký tự đặc biệt của LIKE để tìm đúng chuỗi người dùng gõ
        $like = '%' . addcslashes($search, '\\%_') . '%';
        $bindParams[':search_content'] = $like;
        $bindParams[':search_username'] = $like;
        $bindParams[':search_fullname'] = $like;
        $bindParams[':search_post'] = $like;
    }

    $whereSql = $conditions ? ('WHERE ' . implode(' AND ', $conditions)) : '';

    // Đếm tổng kết quả sau lọc
    $countSql = "
        SELECT COUNT(*)
        FROM comments c
        INNER JOIN users u ON u.id = c.user_id
        INNER JOIN posts p ON p.id = c.post_id
        $whereSql
    ";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($bindParams);
    $totalFiltered = (int)$countStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
    $page = min($page, $totalPages);
    $currentFilterParams['page'] = $page;
    $offset = ($page - 1) * $perPage;

    // Sắp xếp
    $orderBy = "c.id ASC";
    if ($sort === 'newest') {
        $orderBy = "c.created_at DESC, c.id DESC";
    } elseif ($sort === 'likes') {
        $orderBy = "like_count DESC, c.created_at DESC, c.id DESC";
    }

    // Truy vấn danh sách bình luận
    $listSql = "
        SELECT
            c.id,
            c.post_id,
            c.user_id,
            c.parent_id,
            c.content,
            c.status,
            c.created_at,
            c.updated_at,
            u.username,
            u.full_name,
            u.role AS user_role,
            p.title AS post_title,
            p.status AS post_status,
            COALESCE(pu.full_name, pu.username) AS parent_author,
            pc.content AS parent_content,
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
        INNER JOIN users u ON u.id = c.user_id
        INNER JOIN posts p ON p.id = c.post_id
        LEFT JOIN comments pc ON pc.id = c.parent_id
        LEFT JOIN users pu ON pu.id = pc.user_id
        $whereSql
        ORDER BY $orderBy
        LIMIT :limit OFFSET :offset
    ";

    $listStmt = $pdo->prepare($listSql);
    foreach ($bindParams as $key => $val) {
        $type = is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR;
        $listStmt->bindValue($key, $val, $type);
    }
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();

    $commentsList = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Admin comments fetch error: ' . $e->getMessage());
    $pageError = 'Không thể tải danh sách bình luận.';
}

function commentRoleBadge(string $role): array
{
    $map = [
        'admin'     => ['label' => 'Admin', 'class' => 'role-admin'],
        'moderator' => ['label' => 'Moderator', 'class' => 'role-admin'],
        'author'    => ['label' => 'Tác giả', 'class' => 'role-author'],
        'reader'    => ['label' => 'Độc giả', 'class' => 'role-reader'],
    ];
    return $map[$role] ?? ['label' => $role, 'class' => 'role-reader'];
}
?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quản lý bình luận - DyNews</title>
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
            margin-bottom: 18px;
        }

        .notice-success {
            background: #d1e7dd;
            color: #0f5132;
            border: 1px solid #badbcc;
        }

        /* STATS GRID */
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
            background: #ffffff;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
        }

        .stat-card p {
            margin: 0 0 10px;
            font-size: 14px;
            color: #666;
            font-weight: 600;
        }

        .stat-card h2 {
            margin: 0;
            font-size: 30px;
        }

        .stat-card.blue {
            border-left: 4px solid #0d6efd;
        }

        .stat-card.blue h2 {
            color: #0d6efd;
        }

        .stat-card.green {
            border-left: 4px solid #198754;
        }

        .stat-card.green h2 {
            color: #198754;
        }

        .stat-card.red {
            border-left: 4px solid #dc3545;
        }

        .stat-card.red h2 {
            color: #dc3545;
        }

        /* CARD BOX */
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
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 16px;
        }

        .card-header-bar h3 {
            margin: 0;
            font-size: 18px;
        }

        /* TABS */
        .tabs {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 18px;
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

        /* TOOLBAR */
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

        /* TÌM KIẾM (có dấu x xóa nhanh) + SẮP XẾP */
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
            margin-bottom: 16px;
            font-size: 14px;
            color: #555;
        }

        .filter-row select {
            margin-left: 6px;
        }

        .data-table tr.clickable-row {
            cursor: pointer;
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

        /* TABLE */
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

        .data-table tbody tr:last-child td {
            border-bottom: none;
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

        /* STATUS PILL BADGES */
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

        /* PAGINATION */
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

        <!-- ========================================
             SIDEBAR
        ======================================== -->
        <?php renderAdminSidebar('comments', $totalPending, $unreadNotifications); ?>

        <!-- ========================================
             MAIN CONTENT
        ======================================== -->
        <main class="admin-main">
            <header class="admin-header">
                <h2>Quản lý bình luận</h2>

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
                        <p>Tổng bình luận</p>
                        <h2><?= number_format($stats['total']) ?></h2>
                    </div>

                    <div class="stat-card green">
                        <p>Đang hiển thị</p>
                        <h2><?= number_format($stats['visible_count']) ?></h2>
                    </div>

                    <div class="stat-card red">
                        <p>Đang bị ẩn</p>
                        <h2><?= number_format($stats['hidden_count']) ?></h2>
                    </div>
                </section>

                <!-- DANH SÁCH BÌNH LUẬN -->
                <section class="card-box">
                    <div class="card-header-bar">
                        <h3>Danh sách bình luận (<?= number_format($totalFiltered) ?>)</h3>
                    </div>

                    <!-- TAB TRẠNG THÁI -->
                    <div class="tabs">
                        <?php foreach ($tabs as $key => $label): ?>
                            <a class="tab <?= $key === $statusFilter ? 'active' : '' ?>"
                                href="<?= e(commentListUrl(['status' => $key, 'post_id' => $postIdFilter, 'search' => $search, 'sort' => $sort, 'page' => 1])) ?>">
                                <?= e($label) ?> (<?= number_format($tabCounts[$key]) ?>)
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <!-- TÌM KIẾM (nội dung bình luận, người dùng, tiêu đề bài viết) + SẮP XẾP -->
                    <form method="GET" action="comments.php" id="commentFilterForm">
                        <input type="hidden" name="status" value="<?= e($statusFilter) ?>">

                        <div class="search-bar">
                            <div class="search-field">
                                <input
                                    type="text"
                                    name="search"
                                    id="searchInput"
                                    class="form-control"
                                    autocomplete="off"
                                    placeholder="Tìm theo nội dung bình luận, người dùng hoặc tiêu đề bài viết..."
                                    data-initial="<?= e($search) ?>"
                                    value="<?= e($search) ?>">
                                <button type="button" class="search-clear" id="searchClear"
                                    aria-label="Xóa nội dung tìm kiếm" title="Xóa nội dung tìm kiếm" hidden>×</button>
                            </div>

                            <button type="submit" class="btn btn-primary">Tìm kiếm</button>
                        </div>

                        <div class="filter-row">
                            <label>
                                Sắp xếp:
                                <select name="sort" class="form-control" onchange="this.form.submit()">
                                    <option value="">Tất cả</option>
                                    <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Mới nhất</option>
                                    <option value="likes" <?= $sort === 'likes' ? 'selected' : '' ?>>Nhiều lượt thích</option>
                                </select>
                            </label>
                        </div>
                    </form>

                    <?php if (empty($commentsList)): ?>
                        <div class="empty-state">
                            Không có bình luận nào phù hợp với bộ lọc hiện tại.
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
                                        $roleMeta = commentRoleBadge((string)$cm['user_role']);

                                        // Bấm vào khung bình luận: mở bài viết và cuộn tới đúng bình luận (chỉ khi bài đã đăng).
                                        // Bình luận đang ẩn không hiện trên bài viết nên chỉ mở tới khu vực bình luận.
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
                                                <div class="user-name">
                                                    <?= e($cm['full_name'] ?: $cm['username']) ?>
                                                </div>
                                                <div class="user-sub">@<?= e($cm['username']) ?></div>
                                                <span class="role-badge <?= e($roleMeta['class']) ?>">
                                                    <?= e($roleMeta['label']) ?>
                                                </span>
                                            </td>

                                            <td class="comment-body">
                                                <?php if ($cm['parent_id'] !== null): ?>
                                                    <div class="reply-context">
                                                        Trả lời <strong><?= e($cm['parent_author'] ?: 'Bình luận #' . (int)$cm['parent_id']) ?></strong>
                                                        <?php if (!empty($cm['parent_content'])): ?>
                                                            : "<?= e(mb_strimwidth($cm['parent_content'], 0, 60, '...', 'UTF-8')) ?>"
                                                        <?php endif; ?>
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

                                            <td>
                                                <?= e(date('d/m/Y H:i', strtotime($cm['created_at']))) ?>
                                            </td>

                                            <td class="center">
                                                <div class="action-buttons center">
                                                    <?php if ($cm['status'] === 'visible'): ?>
                                                        <form method="POST" action="comments.php">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="hide">
                                                            <input type="hidden" name="comment_id" value="<?= (int)$cm['id'] ?>">
                                                            <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                                                            <input type="hidden" name="filter_post_id" value="<?= (int)$postIdFilter ?>">
                                                            <input type="hidden" name="filter_search" value="<?= e($search) ?>">
                                                            <input type="hidden" name="filter_sort" value="<?= e($sort) ?>">
                                                            <input type="hidden" name="filter_page" value="<?= (int)$page ?>">
                                                            <button type="submit" class="btn-action btn-draft">
                                                                Ẩn
                                                            </button>
                                                        </form>
                                                    <?php else: ?>
                                                        <form method="POST" action="comments.php">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="show">
                                                            <input type="hidden" name="comment_id" value="<?= (int)$cm['id'] ?>">
                                                            <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                                                            <input type="hidden" name="filter_post_id" value="<?= (int)$postIdFilter ?>">
                                                            <input type="hidden" name="filter_search" value="<?= e($search) ?>">
                                                            <input type="hidden" name="filter_sort" value="<?= e($sort) ?>">
                                                            <input type="hidden" name="filter_page" value="<?= (int)$page ?>">
                                                            <button type="submit" class="btn-action btn-submit-review">
                                                                Hiện
                                                            </button>
                                                        </form>
                                                    <?php endif; ?>

                                                    <form method="POST" action="comments.php"
                                                        onsubmit="return confirm('Bạn có chắc chắn muốn xóa vĩnh viễn bình luận #<?= (int)$cm['id'] ?>?<?= (int)$cm['reply_count'] > 0 ? '\nLưu ý: Các bình luận trả lời bên dưới cũng sẽ bị xóa.' : '' ?>');">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="comment_id" value="<?= (int)$cm['id'] ?>">
                                                        <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                                                        <input type="hidden" name="filter_post_id" value="<?= (int)$postIdFilter ?>">
                                                        <input type="hidden" name="filter_search" value="<?= e($search) ?>">
                                                        <input type="hidden" name="filter_sort" value="<?= e($sort) ?>">
                                                        <input type="hidden" name="filter_page" value="<?= (int)$page ?>">
                                                        <button type="submit" class="btn-action btn-delete">
                                                            Xóa
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                            </tr>
                                        <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- PHÂN TRANG -->
                        <?php if ($totalPages > 1): ?>
                            <div class="pagination-bar">
                                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                    <?php if ($i === $page): ?>
                                        <span class="page-link current"><?= $i ?></span>
                                    <?php else: ?>
                                        <a class="page-link"
                                            href="<?= e(commentListUrl(['status' => $statusFilter, 'post_id' => $postIdFilter, 'search' => $search, 'sort' => $sort, 'page' => $i])) ?>">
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

        // Bấm vào khung bình luận: mở bài viết tại vị trí bình luận (tab mới để không mất bộ lọc đang xem)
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