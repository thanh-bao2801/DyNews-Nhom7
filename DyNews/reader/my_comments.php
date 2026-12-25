<?php
// reader/my_comments.php

// ========================================
// 1. KẾT NỐI DATABASE VÀ KIỂM TRA QUYỀN
// ========================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/comment_moderation.php';

// Chỉ Reader mới được truy cập trang này
requireReader($pdo);

$user = currentUser();
$userId = (int)$user['id'];

// ========================================
// 2. HÀM HỖ TRỢ FLASH MESSAGE & URL LỌC
// ========================================

function readerCommentFlash(string $type, string $message): void
{
    if ($type === 'success') {
        $_SESSION['reader_comment_flash_success'] = $message;
    } else {
        $_SESSION['reader_comment_flash_error'] = $message;
    }
}

function readerCommentListUrl(array $params = []): string
{
    $query = [];

    if (!empty($params['status'])) {
        $query['status'] = $params['status'];
    }
    if (!empty($params['search'])) {
        $query['search'] = $params['search'];
    }
    if (!empty($params['page']) && (int)$params['page'] > 1) {
        $query['page'] = (int)$params['page'];
    }

    return 'my_comments.php' . ($query ? '?' . http_build_query($query) : '');
}

$flashSuccess = $_SESSION['reader_comment_flash_success'] ?? '';
$flashError = $_SESSION['reader_comment_flash_error'] ?? '';
unset($_SESSION['reader_comment_flash_success'], $_SESSION['reader_comment_flash_error']);

$allowedStatuses = ['', 'visible', 'hidden'];
$statusFilter = $_GET['status'] ?? '';
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}
$search = trim((string)($_GET['search'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));

// ========================================
// 3. XỬ LÝ SỬA / XÓA BÌNH LUẬN CỦA TÔI (POST)
// ========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';
    $commentId = (int)($_POST['comment_id'] ?? 0);

    $redirectParams = [
        'status' => in_array($_POST['filter_status'] ?? '', $allowedStatuses, true) ? $_POST['filter_status'] : '',
        'search' => trim((string)($_POST['filter_search'] ?? '')),
        'page'   => max(1, (int)($_POST['filter_page'] ?? 1)),
    ];

    if (!csrf_verify($csrfToken)) {
        readerCommentFlash('error', 'Yêu cầu không hợp lệ hoặc phiên đã hết hạn. Vui lòng thử lại.');
        redirectTo(readerCommentListUrl($redirectParams));
    }

    if ($commentId <= 0) {
        readerCommentFlash('error', 'ID bình luận không hợp lệ.');
        redirectTo(readerCommentListUrl($redirectParams));
    }

    try {
        // Chỉ thao tác trên bình luận thuộc về chính Reader đang đăng nhập
        $checkStmt = $pdo->prepare("
            SELECT c.id, c.status, p.title AS post_title
            FROM comments c
            INNER JOIN posts p ON p.id = c.post_id
            WHERE c.id = :id AND c.user_id = :user_id
            LIMIT 1
        ");
        $checkStmt->execute([
            ':id'      => $commentId,
            ':user_id' => $userId,
        ]);
        $ownedComment = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if (!$ownedComment) {
            readerCommentFlash('error', 'Không tìm thấy bình luận hoặc bạn không có quyền thao tác.');
            redirectTo(readerCommentListUrl($redirectParams));
        }

        if ($action === 'edit') {
            $newContent = trim((string)($_POST['content'] ?? ''));

            if ($ownedComment['status'] !== 'visible') {
                readerCommentFlash('error', 'Bình luận đã bị quản trị viên ẩn, không thể chỉnh sửa.');
            } elseif ($newContent === '') {
                readerCommentFlash('error', 'Nội dung bình luận không được để trống.');
            } elseif (mb_strlen($newContent, 'UTF-8') > 2000) {
                readerCommentFlash('error', 'Nội dung bình luận tối đa 2000 ký tự.');
            } else {
                $moderation = checkSensitiveComment($newContent);
                if ($moderation['is_sensitive']) {
                    $_SESSION['comment_sensitive_warning'] = [
                        'post_title' => $ownedComment['post_title'] ?? '',
                        'matched'    => $moderation['matched'],
                    ];
                } else {
                    $updateStmt = $pdo->prepare("
                        UPDATE comments
                        SET content = :content,
                            updated_at = NOW()
                        WHERE id = :id AND user_id = :user_id
                    ");
                    $updateStmt->execute([
                        ':content' => $newContent,
                        ':id'      => $commentId,
                        ':user_id' => $userId,
                    ]);

                    unset($_SESSION['csrf_token']);
                    readerCommentFlash('success', 'Đã cập nhật nội dung bình luận.');
                }
            }
        } elseif ($action === 'delete') {
            $delStmt = $pdo->prepare("
                DELETE FROM comments
                WHERE id = :id AND user_id = :user_id
            ");
            $delStmt->execute([
                ':id'      => $commentId,
                ':user_id' => $userId,
            ]);

            unset($_SESSION['csrf_token']);
            readerCommentFlash('success', 'Đã xóa bình luận của bạn.');
        } else {
            readerCommentFlash('error', 'Thao tác không hợp lệ.');
        }
    } catch (PDOException $e) {
        error_log('Reader my_comments action error: ' . $e->getMessage());
        readerCommentFlash('error', 'Có lỗi xảy ra khi xử lý bình luận.');
    }

    redirectTo(readerCommentListUrl($redirectParams));
}

// ========================================
// 4. LẤY THỐNG KÊ, THÔNG BÁO & DANH SÁCH BÌNH LUẬN
// ========================================

$unreadNotifications = 0;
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
$perPage = 15;
$totalPages = 1;
$databaseErrors = [];

try {
    // Số thông báo chưa đọc (badge sidebar)
    $notifStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM notifications
        WHERE user_id = :user_id
          AND read_at IS NULL
    ");
    $notifStmt->execute([':user_id' => $userId]);
    $unreadNotifications = (int)$notifStmt->fetchColumn();

    // Thống kê bình luận của Reader
    $statsStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN status = 'visible' THEN 1 ELSE 0 END) AS visible_count,
            SUM(CASE WHEN status = 'hidden' THEN 1 ELSE 0 END) AS hidden_count
        FROM comments
        WHERE user_id = :user_id
    ");
    $statsStmt->execute([':user_id' => $userId]);
    $statsRow = $statsStmt->fetch(PDO::FETCH_ASSOC);

    if ($statsRow) {
        $stats['total'] = (int)($statsRow['total'] ?? 0);
        $stats['visible_count'] = (int)($statsRow['visible_count'] ?? 0);
        $stats['hidden_count'] = (int)($statsRow['hidden_count'] ?? 0);
    }

    $tabCounts[''] = $stats['total'];
    $tabCounts['visible'] = $stats['visible_count'];
    $tabCounts['hidden'] = $stats['hidden_count'];

    // Điều kiện lọc
    $conditions = ["c.user_id = :user_id"];
    $bindParams = [':user_id' => $userId];

    if ($statusFilter !== '') {
        $conditions[] = "c.status = :status";
        $bindParams[':status'] = $statusFilter;
    }

    if ($search !== '') {
        $conditions[] = "(c.content LIKE :search_content OR p.title LIKE :search_post)";
        $like = '%' . $search . '%';
        $bindParams[':search_content'] = $like;
        $bindParams[':search_post'] = $like;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    // Đếm tổng kết quả sau lọc
    $countSql = "
        SELECT COUNT(*)
        FROM comments c
        INNER JOIN posts p ON p.id = c.post_id
        $whereSql
    ";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($bindParams);
    $totalFiltered = (int)$countStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    // Lấy danh sách bình luận
    $listSql = "
        SELECT
            c.id,
            c.post_id,
            c.parent_id,
            c.content,
            c.status,
            c.created_at,
            c.updated_at,
            p.title AS post_title,
            p.status AS post_status,
            COALESCE(pu.full_name, pu.username) AS parent_author,
            (
                SELECT COUNT(*)
                FROM comment_likes cl
                WHERE cl.comment_id = c.id
            ) AS like_count
        FROM comments c
        INNER JOIN posts p ON p.id = c.post_id
        LEFT JOIN comments pc ON pc.id = c.parent_id
        LEFT JOIN users pu ON pu.id = pc.user_id
        $whereSql
        ORDER BY c.created_at DESC, c.id DESC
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
    error_log('Reader my_comments fetch error: ' . $e->getMessage());
    $databaseErrors[] = 'Không thể tải danh sách bình luận.';
}
?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bình luận của tôi - DyNews</title>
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
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
            margin-bottom: 25px;
        }

        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: 1fr;
            }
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

        .stat-card.green {
            border-left: 4px solid #198754;
        }

        .stat-card.red {
            border-left: 4px solid #dc3545;
        }

        /* NOTICES */
        .notice-success {
            background: #d1e7dd;
            color: #0f5132;
            border: 1px solid #badbcc;
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 18px;
        }

        .notice-error {
            background: #f8d7da;
            color: #842029;
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 18px;
        }

        /* DATA BOX */
        .data-box {
            background: white;
            padding: 24px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
        }

        .data-box h3 {
            margin: 0 0 18px;
        }

        /* TABS */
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

        .search-input {
            flex: 1;
            min-width: 220px;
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
            min-width: 680px;
        }

        .data-table th,
        .data-table td {
            padding: 13px 12px;
            text-align: left;
            border-bottom: 1px solid #eee;
            vertical-align: top;
        }

        .data-table th {
            background: #f8f9fa;
            font-weight: 600;
            color: #444;
        }

        .data-table th.center,
        .data-table td.center {
            text-align: center;
        }

        .post-title {
            font-weight: 600;
            color: #212529;
            max-width: 240px;
            line-height: 1.4;
        }

        .clickable-row:hover .post-title {
            color: #0d6efd;
        }

        .data-table tr.clickable-row {
            cursor: pointer;
        }

        .comment-content {
            max-width: 360px;
            overflow-wrap: anywhere;
            line-height: 1.5;
        }

        .reply-badge {
            display: inline-block;
            font-size: 12px;
            color: #084298;
            background: #cfe2ff;
            padding: 2px 8px;
            border-radius: 4px;
            margin-bottom: 6px;
        }

        .comment-meta {
            margin-top: 6px;
            font-size: 12px;
            color: #6c757d;
        }

        .status-label {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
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

        .empty-message {
            text-align: center !important;
            color: #888;
            padding: 28px !important;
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
            max-width: 480px;
            border-radius: 10px;
            padding: 24px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.15);
        }

        .modal-title {
            font-size: 18px;
            font-weight: 700;
            margin: 0 0 14px;
            color: #212529;
        }

        .modal-footer {
            display: flex;
            justify-content: flex-end;
            gap: 8px;
            margin-top: 16px;
        }
    </style>
</head>

<body>
    <div class="reader-layout">

        <!-- SIDEBAR -->
        <aside class="reader-sidebar">
            <div class="reader-logo" style="display:flex;align-items:center;justify-content:center;gap:10px"><img src="../public/images/logo.png" alt="Logo DyNews" width="40" height="40" style="border-radius:50%">DyNews</div>

            <a href="../index.php">Xem trang chủ</a>

            <hr>

            <h4>KHÔNG GIAN ĐỘC GIẢ</h4>

            <a href="dashboard.php">Tổng quan</a>

            <a href="my_comments.php" class="active">Bình luận của tôi</a>

            <a href="liked_posts.php">Bài viết đã thích</a>

            <a href="notifications.php">
                Thông báo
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

        <!-- MAIN CONTENT -->
        <main class="reader-main">
            <header class="reader-header">
                <h2>Bình luận của tôi</h2>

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

                <?php foreach ($databaseErrors as $error): ?>
                    <div class="notice-error"><?= e($error) ?></div>
                <?php endforeach; ?>

                <!-- THỐNG KÊ -->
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
                        <p>Đã bị ẩn</p>
                        <h2><?= number_format($stats['hidden_count']) ?></h2>
                    </div>
                </section>

                <!-- DANH SÁCH BÌNH LUẬN -->
                <section class="data-box">
                    <h3>Lịch sử bình luận (<?= number_format($totalFiltered) ?>)</h3>

                    <div class="tabs">
                        <?php foreach ($tabs as $key => $label): ?>
                            <a class="tab <?= $key === $statusFilter ? 'active' : '' ?>"
                                href="<?= e(readerCommentListUrl(['status' => $key, 'search' => $search, 'page' => 1])) ?>">
                                <?= e($label) ?> (<?= number_format($tabCounts[$key]) ?>)
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <form method="GET" action="my_comments.php" class="toolbar">
                        <input type="hidden" name="status" value="<?= e($statusFilter) ?>">

                        <input
                            type="text"
                            name="search"
                            class="form-control search-input"
                            placeholder="Tìm theo nội dung bình luận hoặc tiêu đề bài viết..."
                            value="<?= e($search) ?>">

                        <button type="submit" class="btn btn-primary">Tìm kiếm</button>

                        <?php if ($search !== '' || $statusFilter !== ''): ?>
                            <a href="my_comments.php" class="btn btn-secondary">Xóa lọc</a>
                        <?php endif; ?>
                    </form>

                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Nội dung bình luận</th>
                                    <th>Bài viết</th>
                                    <th>Trạng thái</th>
                                    <th>Thời gian</th>
                                    <th class="center">Thao tác</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($commentsList)): ?>
                                    <tr>
                                        <td colspan="5" class="empty-message">
                                            Bạn chưa có bình luận nào phù hợp.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($commentsList as $cm): ?>
                                        <?php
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
                                            <td class="comment-content">
                                                <?php if ($cm['parent_id'] !== null): ?>
                                                    <div class="reply-badge">
                                                        Trả lời <?= e($cm['parent_author'] ?: 'bình luận khác') ?>
                                                    </div>
                                                <?php endif; ?>

                                                <div><?= nl2br(e($cm['content'])) ?></div>

                                                <div class="comment-meta">
                                                    ♥ <?= number_format((int)$cm['like_count']) ?> lượt thích
                                                </div>
                                            </td>

                                            <td>
                                                <div class="post-title"><?= e($cm['post_title']) ?></div>
                                            </td>

                                            <td>
                                                <?php if ($cm['status'] === 'visible'): ?>
                                                    <span class="status-label status-visible">Hiển thị</span>
                                                <?php else: ?>
                                                    <span class="status-label status-hidden">Đã ẩn</span>
                                                <?php endif; ?>
                                            </td>

                                            <td><?= e(date('d/m/Y H:i', strtotime($cm['created_at']))) ?></td>

                                            <td class="center">
                                                <div class="action-buttons center">
                                                    <?php if ($cm['status'] === 'visible'): ?>
                                                        <button
                                                            type="button"
                                                            class="btn-action btn-edit"
                                                            data-id="<?= (int)$cm['id'] ?>"
                                                            data-content="<?= e($cm['content']) ?>"
                                                            onclick="openEditCommentModal(this)">
                                                            Sửa
                                                        </button>
                                                    <?php endif; ?>

                                                    <form method="POST" action="my_comments.php"
                                                        onsubmit="return confirm('Bạn có chắc chắn muốn xóa bình luận này không?');">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="comment_id" value="<?= (int)$cm['id'] ?>">
                                                        <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                                                        <input type="hidden" name="filter_search" value="<?= e($search) ?>">
                                                        <input type="hidden" name="filter_page" value="<?= (int)$page ?>">
                                                        <button type="submit" class="btn-action btn-delete">
                                                            Xóa
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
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
                                        href="<?= e(readerCommentListUrl(['status' => $statusFilter, 'search' => $search, 'page' => $i])) ?>">
                                        <?= $i ?>
                                    </a>
                                <?php endif; ?>
                            <?php endfor; ?>
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        </main>
    </div>

    <!-- MODAL SỬA BÌNH LUẬN -->
    <div id="editCommentModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="editCommentTitle">
        <div class="modal-box">
            <h3 class="modal-title" id="editCommentTitle">Chỉnh sửa bình luận</h3>
            <form method="POST" action="my_comments.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="comment_id" id="editCommentId">
                <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                <input type="hidden" name="filter_search" value="<?= e($search) ?>">
                <input type="hidden" name="filter_page" value="<?= (int)$page ?>">

                <textarea
                    name="content"
                    id="editCommentContent"
                    class="form-control"
                    rows="4"
                    maxlength="2000"
                    style="width:100%;resize:vertical;"
                    required></textarea>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeEditCommentModal()">Hủy</button>
                    <button type="submit" class="btn btn-primary">Lưu thay đổi</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openEditCommentModal(btn) {
            var modal = document.getElementById('editCommentModal');
            document.getElementById('editCommentId').value = btn.getAttribute('data-id') || '';
            document.getElementById('editCommentContent').value = btn.getAttribute('data-content') || '';
            modal.classList.add('show');
            document.getElementById('editCommentContent').focus();
        }

        function closeEditCommentModal() {
            document.getElementById('editCommentModal').classList.remove('show');
        }

        document.getElementById('editCommentModal').addEventListener('click', function (e) {
            if (e.target === this) {
                closeEditCommentModal();
            }
        });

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
    <?php renderSensitiveCommentPokemonModal(); ?>
</body>

</html>
