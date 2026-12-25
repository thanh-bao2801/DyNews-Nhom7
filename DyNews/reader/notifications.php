<?php
// reader/notifications.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireReader($pdo);

$user = currentUser();
$userId = (int)$user['id'];

function notifListUrl(array $params = []): string
{
    $query = [];
    if (!empty($params['status'])) {
        $query['status'] = $params['status'];
    }
    if (!empty($params['page']) && (int)$params['page'] > 1) {
        $query['page'] = (int)$params['page'];
    }
    return 'notifications.php' . ($query ? '?' . http_build_query($query) : '');
}

$flashSuccess = $_SESSION['notif_flash_success'] ?? '';
$flashError   = $_SESSION['notif_flash_error'] ?? '';
unset($_SESSION['notif_flash_success'], $_SESSION['notif_flash_error']);

$allowedStatuses = ['', 'unread', 'read'];
$statusFilter = $_GET['status'] ?? '';
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}
$page = max(1, (int)($_GET['page'] ?? 1));

// ========================================
// XỬ LÝ THAO TÁC THÔNG BÁO (POST)
// ========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $action    = $_POST['action'] ?? '';
    $notifId   = (int)($_POST['notif_id'] ?? 0);

    $redirectParams = [
        'status' => in_array($_POST['filter_status'] ?? '', $allowedStatuses, true) ? $_POST['filter_status'] : '',
        'page'   => max(1, (int)($_POST['filter_page'] ?? 1)),
    ];

    if (!csrf_verify($csrfToken)) {
        $_SESSION['notif_flash_error'] = 'Yêu cầu không hợp lệ hoặc phiên đã hết hạn.';
        redirectTo(notifListUrl($redirectParams));
    }

    try {
        if ($action === 'mark_all_read') {
            $stmt = $pdo->prepare("
                UPDATE notifications
                SET read_at = NOW()
                WHERE user_id = :user_id AND read_at IS NULL
            ");
            $stmt->execute([':user_id' => $userId]);
            unset($_SESSION['csrf_token']);
            $_SESSION['notif_flash_success'] = 'Đã đánh dấu tất cả thông báo là đã đọc.';
        } elseif ($action === 'mark_read' && $notifId > 0) {
            $stmt = $pdo->prepare("
                UPDATE notifications
                SET read_at = NOW()
                WHERE id = :id AND user_id = :user_id AND read_at IS NULL
            ");
            $stmt->execute([':id' => $notifId, ':user_id' => $userId]);
            unset($_SESSION['csrf_token']);
            $_SESSION['notif_flash_success'] = 'Đã đánh dấu thông báo là đã đọc.';
        } elseif ($action === 'delete' && $notifId > 0) {
            $stmt = $pdo->prepare("
                DELETE FROM notifications
                WHERE id = :id AND user_id = :user_id
            ");
            $stmt->execute([':id' => $notifId, ':user_id' => $userId]);
            unset($_SESSION['csrf_token']);
            $_SESSION['notif_flash_success'] = 'Đã xóa thông báo.';
        } elseif ($action === 'clear_read') {
            $stmt = $pdo->prepare("
                DELETE FROM notifications
                WHERE user_id = :user_id AND read_at IS NOT NULL
            ");
            $stmt->execute([':user_id' => $userId]);
            unset($_SESSION['csrf_token']);
            $_SESSION['notif_flash_success'] = 'Đã dọn dẹp các thông báo đã đọc.';
        }
    } catch (PDOException $e) {
        error_log('Reader notifications action error: ' . $e->getMessage());
        $_SESSION['notif_flash_error'] = 'Có lỗi xảy ra khi xử lý thông báo.';
    }

    redirectTo(notifListUrl($redirectParams));
}

// ========================================
// LẤY THỐNG KÊ & DANH SÁCH THÔNG BÁO
// ========================================
$totalNotifications = 0;
$unreadNotifications = 0;
$readNotifications = 0;
$notificationsList = [];
$totalFiltered = 0;
$perPage = 15;
$totalPages = 1;
$databaseError = '';

try {
    $statStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) AS unread_count,
            SUM(CASE WHEN read_at IS NOT NULL THEN 1 ELSE 0 END) AS read_count
        FROM notifications
        WHERE user_id = :user_id
    ");
    $statStmt->execute([':user_id' => $userId]);
    $statRow = $statStmt->fetch(PDO::FETCH_ASSOC);
    if ($statRow) {
        $totalNotifications  = (int)($statRow['total'] ?? 0);
        $unreadNotifications = (int)($statRow['unread_count'] ?? 0);
        $readNotifications   = (int)($statRow['read_count'] ?? 0);
    }

    $whereParts = ["n.user_id = :user_id"];
    if ($statusFilter === 'unread') {
        $whereParts[] = "n.read_at IS NULL";
    } elseif ($statusFilter === 'read') {
        $whereParts[] = "n.read_at IS NOT NULL";
    }
    $whereSql = 'WHERE ' . implode(' AND ', $whereParts);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications n $whereSql");
    $countStmt->execute([':user_id' => $userId]);
    $totalFiltered = (int)$countStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare("
        SELECT
            n.id,
            n.type,
            n.message,
            n.post_id,
            n.comment_id,
            n.read_at,
            n.created_at,
            COALESCE(actor.full_name, actor.username, 'Người dùng') AS actor_name,
            p.title AS post_title,
            p.status AS post_status,
            cm.content AS comment_excerpt
        FROM notifications n
        LEFT JOIN users actor ON actor.id = n.actor_id
        LEFT JOIN posts p ON p.id = n.post_id
        LEFT JOIN comments cm ON cm.id = n.comment_id
        $whereSql
        ORDER BY (n.read_at IS NULL) DESC, n.created_at DESC, n.id DESC
        LIMIT :limit OFFSET :offset
    ");
    $listStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $notificationsList = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Reader notifications fetch error: ' . $e->getMessage());
    $databaseError = 'Không thể tải danh sách thông báo.';
}

$tabs = [
    ''       => ['label' => 'Tất cả', 'count' => $totalNotifications],
    'unread' => ['label' => 'Chưa đọc', 'count' => $unreadNotifications],
    'read'   => ['label' => 'Đã đọc', 'count' => $readNotifications],
];
?>
<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Thông báo - DyNews</title>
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

        .stat-card.blue { border-left: 4px solid #2563eb; }
        .stat-card.amber { border-left: 4px solid #f59e0b; }
        .stat-card.green { border-left: 4px solid #10b981; }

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
            margin-bottom: 16px;
        }

        .panel-head h3 {
            margin: 0;
            font-size: 19px;
            color: #0f172a;
        }

        .head-actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }

        .head-actions form {
            margin: 0;
        }

        .tabs {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 18px;
            border-bottom: 1px solid #e2e8f0;
            padding-bottom: 12px;
        }

        .tab {
            display: inline-block;
            padding: 8px 14px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            color: #475569;
            background: #f1f5f9;
            transition: 0.18s;
        }

        .tab:hover {
            background: #e2e8f0;
            color: #0f172a;
        }

        .tab.active {
            background: #2563eb;
            color: #ffffff;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 8px 14px;
            border-radius: 8px;
            font-size: 13px;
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

        .btn-danger-outline {
            background: #fff1f2;
            color: #be123c;
            border-color: #fecdd3;
        }

        .btn-danger-outline:hover {
            background: #ffe4e6;
        }

        .notif-list {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .notif-item {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 16px;
            padding: 16px 18px;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            background: #ffffff;
            transition: border-color 0.18s, box-shadow 0.18s;
        }

        .notif-item:hover {
            box-shadow: 0 4px 14px rgba(15, 23, 42, 0.05);
        }

        .notif-item.unread {
            background: #eff6ff;
            border-color: #bfdbfe;
        }

        .notif-item.clickable-notif {
            cursor: pointer;
        }

        .notif-item.clickable-notif:hover {
            border-color: #93c5fd;
        }

        @media (max-width: 720px) {
            .notif-item {
                flex-direction: column;
            }
        }

        .notif-main {
            display: flex;
            gap: 14px;
            flex: 1;
            min-width: 0;
        }

        .notif-icon {
            width: 42px;
            height: 42px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            flex-shrink: 0;
        }

        .notif-icon.reply {
            background: #dbeafe;
            color: #1d4ed8;
        }

        .notif-icon.like {
            background: #ffe4e6;
            color: #e11d48;
        }

        .notif-text {
            flex: 1;
            min-width: 0;
        }

        .notif-line {
            font-size: 14.5px;
            line-height: 1.5;
            color: #1e293b;
        }

        .notif-line strong {
            color: #0f172a;
        }

        .badge-new {
            display: inline-block;
            background: #2563eb;
            color: #ffffff;
            font-size: 11px;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 999px;
            margin-left: 6px;
            vertical-align: middle;
        }

        .notif-quote {
            margin-top: 7px;
            padding: 7px 11px;
            background: rgba(255, 255, 255, 0.8);
            border-left: 3px solid #94a3b8;
            border-radius: 4px;
            font-size: 13px;
            color: #475569;
            overflow-wrap: anywhere;
        }

        .notif-meta {
            margin-top: 7px;
            font-size: 12.5px;
            color: #64748b;
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
        }

        .notif-actions {
            display: flex;
            align-items: center;
            gap: 7px;
            flex-shrink: 0;
            flex-wrap: wrap;
        }

        .notif-actions form {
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

            <a href="liked_posts.php">Bài viết đã thích</a>

            <a href="notifications.php" class="active">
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
                <h2>Thông báo</h2>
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
                    <div class="stat-card blue">
                        <p>Tổng thông báo</p>
                        <h2><?= number_format($totalNotifications) ?></h2>
                    </div>

                    <div class="stat-card amber">
                        <p>Chưa đọc</p>
                        <h2><?= number_format($unreadNotifications) ?></h2>
                    </div>

                    <div class="stat-card green">
                        <p>Đã đọc</p>
                        <h2><?= number_format($readNotifications) ?></h2>
                    </div>
                </section>

                <section class="panel-box">
                    <div class="panel-head">
                        <h3>Trung tâm thông báo (<?= number_format($totalFiltered) ?>)</h3>

                        <div class="head-actions">
                            <?php if ($unreadNotifications > 0): ?>
                                <form method="POST" action="notifications.php">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="mark_all_read">
                                    <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                                    <input type="hidden" name="filter_page" value="<?= (int)$page ?>">
                                    <button type="submit" class="btn btn-primary">Đánh dấu tất cả đã đọc</button>
                                </form>
                            <?php endif; ?>

                            <?php if ($readNotifications > 0): ?>
                                <form method="POST" action="notifications.php"
                                    onsubmit="return confirm('Xóa toàn bộ thông báo đã đọc?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="clear_read">
                                    <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                                    <input type="hidden" name="filter_page" value="<?= (int)$page ?>">
                                    <button type="submit" class="btn btn-secondary">Dọn thông báo đã đọc</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="tabs">
                        <?php foreach ($tabs as $key => $info): ?>
                            <a class="tab <?= $key === $statusFilter ? 'active' : '' ?>"
                                href="<?= e(notifListUrl(['status' => $key, 'page' => 1])) ?>">
                                <?= e($info['label']) ?> (<?= number_format($info['count']) ?>)
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <?php if (empty($notificationsList)): ?>
                        <div class="empty-state">
                            <h4>Không có thông báo nào</h4>
                            <p>Khi có người trả lời hoặc thích bình luận của bạn, thông báo sẽ xuất hiện ngay tại đây.</p>
                        </div>
                    <?php else: ?>
                        <div class="notif-list">
                            <?php foreach ($notificationsList as $item): ?>
                                <?php
                                $isUnread = $item['read_at'] === null;
                                $isLike   = $item['type'] === 'comment_like';
                                ?>
                                <div class="notif-item <?= $isUnread ? 'unread clickable-notif' : '' ?>"<?= $isUnread ? ' tabindex="0" title="Bấm vào thông báo để đánh dấu đã đọc"' : '' ?>>
                                    <?php if ($isUnread): ?>
                                        <form method="POST" action="notifications.php" class="notif-mark-read-form" style="display:none;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="mark_read">
                                            <input type="hidden" name="notif_id" value="<?= (int)$item['id'] ?>">
                                            <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                                            <input type="hidden" name="filter_page" value="<?= (int)$page ?>">
                                        </form>
                                    <?php endif; ?>
                                    <div class="notif-main">
                                        <div class="notif-icon <?= $isLike ? 'like' : 'reply' ?>">
                                            <?= $isLike ? '❤️' : '💬' ?>
                                        </div>

                                        <div class="notif-text">
                                            <div class="notif-line">
                                                <strong><?= e($item['actor_name']) ?></strong>
                                                <?= e($item['message']) ?>
                                                <?php if ($isUnread): ?>
                                                    <span class="badge-new">Mới</span>
                                                <?php endif; ?>
                                            </div>

                                            <?php if (!empty($item['comment_excerpt'])): ?>
                                                <div class="notif-quote">
                                                    "<?= e(mb_strimwidth($item['comment_excerpt'], 0, 140, '...', 'UTF-8')) ?>"
                                                </div>
                                            <?php endif; ?>

                                            <div class="notif-meta">
                                                <span>🕒 <?= e(date('d/m/Y H:i', strtotime($item['created_at']))) ?></span>
                                                <span><?= $isUnread ? 'Chưa đọc' : 'Đã đọc lúc ' . e(date('d/m/Y H:i', strtotime($item['read_at']))) ?></span>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="notif-actions">
                                        <?php if (!empty($item['post_id']) && ($item['post_status'] ?? '') === 'published'): ?>
                                            <a href="../index.php?id=<?= (int)$item['post_id'] ?>#comments"
                                                class="btn btn-primary"
                                                target="_blank"
                                                rel="noopener noreferrer">
                                                Xem bài
                                            </a>
                                        <?php endif; ?>

                                        <form method="POST" action="notifications.php"
                                            onsubmit="return confirm('Xóa thông báo này?');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="notif_id" value="<?= (int)$item['id'] ?>">
                                            <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                                            <input type="hidden" name="filter_page" value="<?= (int)$page ?>">
                                            <button type="submit" class="btn btn-danger-outline">Xóa</button>
                                        </form>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <?php if ($totalPages > 1): ?>
                            <div class="pagination-bar">
                                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                    <?php if ($i === $page): ?>
                                        <span class="page-link current"><?= $i ?></span>
                                    <?php else: ?>
                                        <a class="page-link" href="<?= e(notifListUrl(['status' => $statusFilter, 'page' => $i])) ?>">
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
        document.querySelectorAll('.notif-item.clickable-notif').forEach(function(row) {
            row.addEventListener('click', function(e) {
                if (e.target.closest('a, button, form, input, select, textarea, label')) {
                    return;
                }
                const form = row.querySelector('.notif-mark-read-form');
                if (form) {
                    form.submit();
                }
            });
            row.addEventListener('keydown', function(e) {
                if (e.key === 'Enter' && !e.target.closest('a, button')) {
                    const form = row.querySelector('.notif-mark-read-form');
                    if (form) {
                        form.submit();
                    }
                }
            });
        });
    </script>
</body>

</html>
