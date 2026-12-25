<?php
// admin/my_comments.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/comment_moderation.php';
require_once __DIR__ . '/../includes/notification_helper.php';
require_once __DIR__ . '/../includes/admin_sidebar.php';

requireStaff($pdo);

$user = currentUser();
$userId = (int)$user['id'];

function adminMyCommentFlash(string $type, string $message): void
{
    if ($type === 'success') {
        $_SESSION['admin_my_comment_flash_success'] = $message;
    } else {
        $_SESSION['admin_my_comment_flash_error'] = $message;
    }
}

function adminMyCommentListUrl(array $params = []): string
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

$flashSuccess = $_SESSION['admin_my_comment_flash_success'] ?? '';
$flashError   = $_SESSION['admin_my_comment_flash_error'] ?? '';
unset($_SESSION['admin_my_comment_flash_success'], $_SESSION['admin_my_comment_flash_error']);

$allowedStatuses = ['', 'visible', 'hidden'];
$statusFilter = $_GET['status'] ?? '';
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}
$search = trim((string)($_GET['search'] ?? ''));
if (mb_strlen($search, 'UTF-8') > 100) {
    $search = mb_substr($search, 0, 100, 'UTF-8');
}
$page = max(1, (int)($_GET['page'] ?? 1));

// ========================================
// XỬ LÝ SỬA / XÓA BÌNH LUẬN CỦA TÔI (POST)
// ========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $action    = $_POST['action'] ?? '';
    $commentId = (int)($_POST['comment_id'] ?? 0);

    $redirectParams = [
        'status' => in_array($_POST['filter_status'] ?? '', $allowedStatuses, true) ? $_POST['filter_status'] : '',
        'search' => trim((string)($_POST['filter_search'] ?? '')),
        'page'   => max(1, (int)($_POST['filter_page'] ?? 1)),
    ];

    if (!csrf_verify($csrfToken)) {
        adminMyCommentFlash('error', 'Yêu cầu không hợp lệ hoặc phiên đã hết hạn. Vui lòng thử lại.');
        redirectTo(adminMyCommentListUrl($redirectParams));
    }

    if ($commentId <= 0) {
        adminMyCommentFlash('error', 'ID bình luận không hợp lệ.');
        redirectTo(adminMyCommentListUrl($redirectParams));
    }

    try {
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
            adminMyCommentFlash('error', 'Không tìm thấy bình luận hoặc bạn không có quyền thao tác.');
            redirectTo(adminMyCommentListUrl($redirectParams));
        }

        if ($action === 'edit') {
            $newContent = trim((string)($_POST['content'] ?? ''));

            if ($ownedComment['status'] !== 'visible') {
                adminMyCommentFlash('error', 'Bình luận đang ở trạng thái ẩn, không thể chỉnh sửa.');
            } elseif ($newContent === '') {
                adminMyCommentFlash('error', 'Nội dung bình luận không được để trống.');
            } elseif (mb_strlen($newContent, 'UTF-8') > 2000) {
                adminMyCommentFlash('error', 'Nội dung bình luận tối đa 2000 ký tự.');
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
                    adminMyCommentFlash('success', 'Đã cập nhật nội dung bình luận.');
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
            adminMyCommentFlash('success', 'Đã xóa bình luận của bạn.');
        } else {
            adminMyCommentFlash('error', 'Thao tác không hợp lệ.');
        }
    } catch (PDOException $e) {
        error_log('Admin my_comments action error: ' . $e->getMessage());
        adminMyCommentFlash('error', 'Có lỗi xảy ra khi xử lý bình luận.');
    }

    redirectTo(adminMyCommentListUrl($redirectParams));
}

// ========================================
// LẤY THỐNG KÊ, THÔNG BÁO & DANH SÁCH BÌNH LUẬN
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

$commentsList = [];
$totalFiltered = 0;
$perPage = 15;
$totalPages = 1;
$databaseErrors = [];

try {
    $totalPending = (int)$pdo->query("SELECT COUNT(*) FROM posts WHERE status = 'pending'")->fetchColumn();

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

    $conditions = ["c.user_id = :user_id"];
    $bindParams = [':user_id' => $userId];

    if ($statusFilter !== '') {
        $conditions[] = "c.status = :status";
        $bindParams[':status'] = $statusFilter;
    }

    if ($search !== '') {
        $conditions[] = "(c.content LIKE :search_content OR p.title LIKE :search_post)";
        $like = '%' . addcslashes($search, '\\%_') . '%';
        $bindParams[':search_content'] = $like;
        $bindParams[':search_post'] = $like;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM comments c
        INNER JOIN posts p ON p.id = c.post_id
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
    ");
    foreach ($bindParams as $key => $val) {
        $listStmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $commentsList = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Admin my_comments fetch error: ' . $e->getMessage());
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

        .data-box {
            background: white;
            padding: 24px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
        }

        .data-box h3 {
            margin: 0 0 16px;
            font-size: 20px;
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
            margin-bottom: 18px;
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
            min-width: 240px;
            max-width: 440px;
            line-height: 1.4;
            overflow-wrap: anywhere;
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
    <div class="admin-layout">
        <?php renderAdminSidebar('my_comments', $totalPending, $unreadNotifications); ?>

        <main class="admin-main">
            <header class="admin-header">
                <h2>Bình luận của tôi</h2>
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

                <?php foreach ($databaseErrors as $error): ?>
                    <div class="notification notification-error"><?= e($error) ?></div>
                <?php endforeach; ?>

                <section class="stats-grid">
                    <div class="stat-card blue">
                        <p>Tổng bình luận của tôi</p>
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

                <section class="data-box">
                    <h3>Lịch sử bình luận của tôi (<?= number_format($totalFiltered) ?>)</h3>

                    <div class="tabs">
                        <?php foreach ($tabs as $key => $label): ?>
                            <a class="tab <?= $key === $statusFilter ? 'active' : '' ?>"
                                href="<?= e(adminMyCommentListUrl(['status' => $key, 'search' => $search, 'page' => 1])) ?>">
                                <?= e($label) ?> (<?= number_format($tabCounts[$key]) ?>)
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <form method="GET" action="my_comments.php">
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
                                    placeholder="Tìm theo nội dung bình luận hoặc tiêu đề bài viết..."
                                    data-initial="<?= e($search) ?>"
                                    value="<?= e($search) ?>">
                                <button type="button" class="search-clear" id="searchClear"
                                    aria-label="Xóa nội dung tìm kiếm" title="Xóa nội dung tìm kiếm" hidden>×</button>
                            </div>

                            <button type="submit" class="btn-action btn-edit" style="padding:9px 16px;font-size:14px;">Tìm kiếm</button>
                        </div>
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
                                        href="<?= e(adminMyCommentListUrl(['status' => $statusFilter, 'search' => $search, 'page' => $i])) ?>">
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
                    <button type="button" class="btn btn-neutral" onclick="closeEditCommentModal()">Hủy</button>
                    <button type="submit" class="btn btn-edit">Lưu thay đổi</button>
                </div>
            </form>
        </div>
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

        document.getElementById('editCommentModal').addEventListener('click', function(e) {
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