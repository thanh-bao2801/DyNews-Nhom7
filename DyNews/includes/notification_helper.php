<?php
// includes/notification_helper.php

/**
 * Đảm bảo cột notifications.type hỗ trợ đầy đủ các loại thông báo cho mọi vai trò.
 */
function ensureNotificationSchema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM notifications LIKE 'type'");
        $col = $stmt->fetch(PDO::FETCH_ASSOC);
        $typeDef = strtolower((string)($col['Type'] ?? ''));
        if (
            strpos($typeDef, 'post_approved') === false
            || strpos($typeDef, 'post_comment') === false
            || strpos($typeDef, 'post_like') === false
            || strpos($typeDef, 'password_changed') === false
        ) {
            $pdo->exec("
                ALTER TABLE notifications
                MODIFY COLUMN type ENUM('comment_reply','comment_like','post_like','post_comment','post_approved','post_rejected','password_changed') NOT NULL
            ");
        }
    } catch (PDOException $e) {
        error_log('ensureNotificationSchema error: ' . $e->getMessage());
    }
}

/**
 * Tạo thông báo an toàn (không tự gửi cho chính mình).
 */
function createNotification(
    PDO $pdo,
    int $userId,
    ?int $actorId,
    ?int $commentId,
    ?int $postId,
    string $type,
    string $message
): void {
    if ($userId <= 0 || ($actorId !== null && $actorId === $userId)) {
        return;
    }

    ensureNotificationSchema($pdo);

    try {
        $stmt = $pdo->prepare("
            INSERT INTO notifications (user_id, actor_id, comment_id, post_id, type, message)
            VALUES (:user_id, :actor_id, :comment_id, :post_id, :type, :message)
        ");
        $stmt->execute([
            ':user_id'    => $userId,
            ':actor_id'   => $actorId,
            ':comment_id' => $commentId,
            ':post_id'    => $postId,
            ':type'       => $type,
            ':message'    => mb_strimwidth($message, 0, 250, '...', 'UTF-8'),
        ]);
    } catch (PDOException $e) {
        error_log('createNotification error: ' . $e->getMessage());
    }
}

/**
 * Đếm số thông báo chưa đọc của người dùng.
 */
function getUnreadNotificationCount(PDO $pdo, int $userId): int
{
    if ($userId <= 0) {
        return 0;
    }
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = :uid AND read_at IS NULL");
        $stmt->execute([':uid' => $userId]);
        return (int)$stmt->fetchColumn();
    } catch (PDOException $e) {
        return 0;
    }
}

/**
 * Tạo URL giữ nguyên bộ lọc danh sách thông báo.
 */
function sharedNotifListUrl(array $params = []): string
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

/**
 * Xử lý POST cho trang thông báo (dùng chung cho Reader, Author, Admin).
 */
function handleSharedNotificationPost(PDO $pdo, int $userId): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    $allowedStatuses = ['', 'unread', 'read'];
    $csrfToken = $_POST['csrf_token'] ?? '';
    $action    = $_POST['action'] ?? '';
    $notifId   = (int)($_POST['notif_id'] ?? 0);

    $redirectParams = [
        'status' => in_array($_POST['filter_status'] ?? '', $allowedStatuses, true) ? $_POST['filter_status'] : '',
        'page'   => max(1, (int)($_POST['filter_page'] ?? 1)),
    ];

    if (!csrf_verify($csrfToken)) {
        $_SESSION['notif_flash_error'] = 'Yêu cầu không hợp lệ hoặc phiên đã hết hạn.';
        redirectTo(sharedNotifListUrl($redirectParams));
    }

    try {
        if ($action === 'mark_all_read') {
            $stmt = $pdo->prepare("UPDATE notifications SET read_at = NOW() WHERE user_id = :uid AND read_at IS NULL");
            $stmt->execute([':uid' => $userId]);
            unset($_SESSION['csrf_token']);
            $_SESSION['notif_flash_success'] = 'Đã đánh dấu tất cả thông báo là đã đọc.';
        } elseif ($action === 'mark_read' && $notifId > 0) {
            $stmt = $pdo->prepare("UPDATE notifications SET read_at = NOW() WHERE id = :id AND user_id = :uid AND read_at IS NULL");
            $stmt->execute([':id' => $notifId, ':uid' => $userId]);
            unset($_SESSION['csrf_token']);
            $_SESSION['notif_flash_success'] = 'Đã đánh dấu thông báo là đã đọc.';
        } elseif ($action === 'delete' && $notifId > 0) {
            $stmt = $pdo->prepare("DELETE FROM notifications WHERE id = :id AND user_id = :uid");
            $stmt->execute([':id' => $notifId, ':uid' => $userId]);
            unset($_SESSION['csrf_token']);
            $_SESSION['notif_flash_success'] = 'Đã xóa thông báo.';
        } elseif ($action === 'clear_read') {
            $stmt = $pdo->prepare("DELETE FROM notifications WHERE user_id = :uid AND read_at IS NOT NULL");
            $stmt->execute([':uid' => $userId]);
            unset($_SESSION['csrf_token']);
            $_SESSION['notif_flash_success'] = 'Đã dọn dẹp các thông báo đã đọc.';
        }
    } catch (PDOException $e) {
        error_log('Shared notifications action error: ' . $e->getMessage());
        $_SESSION['notif_flash_error'] = 'Có lỗi xảy ra khi xử lý thông báo.';
    }

    redirectTo(sharedNotifListUrl($redirectParams));
}

/**
 * Lấy dữ liệu thông báo phân trang cho trang thông báo dùng chung.
 */
function fetchSharedNotificationData(PDO $pdo, int $userId, string $statusFilter, int $page, int $perPage = 15): array
{
    $data = [
        'total'      => 0,
        'unread'     => 0,
        'read'       => 0,
        'filtered'   => 0,
        'totalPages' => 1,
        'page'       => $page,
        'items'      => [],
        'error'      => '',
    ];

    try {
        $statStmt = $pdo->prepare("
            SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) AS unread_count,
                SUM(CASE WHEN read_at IS NOT NULL THEN 1 ELSE 0 END) AS read_count
            FROM notifications
            WHERE user_id = :uid
        ");
        $statStmt->execute([':uid' => $userId]);
        $statRow = $statStmt->fetch(PDO::FETCH_ASSOC);
        if ($statRow) {
            $data['total']  = (int)($statRow['total'] ?? 0);
            $data['unread'] = (int)($statRow['unread_count'] ?? 0);
            $data['read']   = (int)($statRow['read_count'] ?? 0);
        }

        $whereParts = ["n.user_id = :uid"];
        if ($statusFilter === 'unread') {
            $whereParts[] = "n.read_at IS NULL";
        } elseif ($statusFilter === 'read') {
            $whereParts[] = "n.read_at IS NOT NULL";
        }
        $whereSql = 'WHERE ' . implode(' AND ', $whereParts);

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications n $whereSql");
        $countStmt->execute([':uid' => $userId]);
        $data['filtered'] = (int)$countStmt->fetchColumn();

        $data['totalPages'] = max(1, (int)ceil($data['filtered'] / $perPage));
        $data['page'] = min($page, $data['totalPages']);
        $offset = ($data['page'] - 1) * $perPage;

        $listStmt = $pdo->prepare("
            SELECT
                n.id,
                n.type,
                n.message,
                n.post_id,
                n.comment_id,
                n.read_at,
                n.created_at,
                COALESCE(actor.full_name, actor.username, 'Hệ thống') AS actor_name,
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
        $listStmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $listStmt->execute();
        $data['items'] = $listStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('fetchSharedNotificationData error: ' . $e->getMessage());
        $data['error'] = 'Không thể tải danh sách thông báo.';
    }

    return $data;
}

/**
 * Hiển thị CSS & UI danh sách thông báo dùng chung.
 */
function renderSharedNotificationStyles(): void
{
    ?>
    <style>
        .notif-stats-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 18px; margin-bottom: 24px; }
        @media (max-width: 768px) { .notif-stats-grid { grid-template-columns: 1fr; } }
        .notif-stat-card { background: #fff; padding: 20px 22px; border-radius: 12px; border: 1px solid #e2e8f0; box-shadow: 0 2px 10px rgba(15,23,42,.04); }
        .notif-stat-card p { margin: 0 0 8px; font-size: 14px; color: #64748b; font-weight: 600; }
        .notif-stat-card h2 { margin: 0; font-size: 30px; color: #0f172a; }
        .notif-stat-card.blue { border-left: 4px solid #2563eb; }
        .notif-stat-card.amber { border-left: 4px solid #f59e0b; }
        .notif-stat-card.green { border-left: 4px solid #10b981; }
        .notif-panel { background: #fff; padding: 24px; border-radius: 14px; border: 1px solid #e2e8f0; box-shadow: 0 4px 16px rgba(15,23,42,.04); }
        .notif-head { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; margin-bottom: 16px; }
        .notif-head h3 { margin: 0; font-size: 19px; color: #0f172a; }
        .notif-head-actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .notif-head-actions form { margin: 0; }
        .notif-tabs { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 18px; border-bottom: 1px solid #e2e8f0; padding-bottom: 12px; }
        .notif-tab { display: inline-block; padding: 8px 14px; border-radius: 8px; font-size: 13px; font-weight: 600; text-decoration: none; color: #475569; background: #f1f5f9; }
        .notif-tab.active { background: #2563eb; color: #fff; }
        .notif-list { display: flex; flex-direction: column; gap: 12px; }
        .notif-item { display: flex; align-items: flex-start; justify-content: space-between; gap: 14px; padding: 15px 17px; border-radius: 12px; border: 1px solid #e2e8f0; background: #fff; flex-wrap: wrap; }
        .notif-item.unread { background: #eff6ff; border-color: #bfdbfe; }
        .notif-item.clickable-notif { cursor: pointer; transition: border-color .18s, box-shadow .18s; }
        .notif-item.clickable-notif:hover { border-color: #93c5fd; box-shadow: 0 4px 12px rgba(37, 99, 235, .08); }
        .notif-left { display: flex; gap: 13px; flex: 1; min-width: 240px; }
        .notif-icon { width: 42px; height: 42px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 17px; font-weight: 700; flex-shrink: 0; }
        .notif-icon.reply { background: #dbeafe; color: #1d4ed8; }
        .notif-icon.like { background: #ffe4e6; color: #be123c; }
        .notif-icon.approved { background: #dcfce7; color: #15803d; }
        .notif-icon.rejected { background: #fee2e2; color: #b91c1c; }
        .notif-icon.comment { background: #fef3c7; color: #b45309; }
        .notif-icon.security { background: #ede9fe; color: #5b21b6; }
        .notif-body { min-width: 0; flex: 1; }
        .notif-text { font-size: 14.5px; line-height: 1.5; color: #1e293b; overflow-wrap: anywhere; }
        .notif-excerpt { margin-top: 7px; padding: 8px 12px; background: rgba(255,255,255,.85); border-left: 3px solid #93c5fd; border-radius: 6px; font-size: 13.5px; color: #475569; overflow-wrap: anywhere; }
        .notif-meta { margin-top: 8px; display: flex; align-items: center; flex-wrap: wrap; gap: 10px; font-size: 12.5px; color: #64748b; }
        .notif-dot { width: 8px; height: 8px; border-radius: 50%; background: #2563eb; display: inline-block; }
        .notif-actions { display: flex; align-items: center; gap: 7px; flex-wrap: wrap; }
        .notif-actions form { margin: 0; }
        .nbtn { display: inline-block; padding: 7px 12px; border-radius: 7px; font-size: 12.5px; font-weight: 600; border: 1px solid transparent; cursor: pointer; text-decoration: none; }
        .nbtn-primary { background: #2563eb; color: #fff; }
        .nbtn-light { background: #f8fafc; color: #334155; border-color: #cbd5e1; }
        .notif-empty { text-align: center; padding: 48px 20px; color: #64748b; }
        .notif-pagination { display: flex; gap: 7px; margin-top: 20px; flex-wrap: wrap; }
        .notif-page-link { padding: 7px 12px; border-radius: 7px; font-size: 13px; text-decoration: none; color: #334155; background: #f1f5f9; }
        .notif-page-link.current { background: #2563eb; color: #fff; font-weight: 700; }
    </style>
    <?php
}

function renderSharedNotificationBody(array $data, string $statusFilter, string $role = 'author'): void
{
    $flashSuccess = $_SESSION['notif_flash_success'] ?? '';
    $flashError   = $_SESSION['notif_flash_error'] ?? '';
    unset($_SESSION['notif_flash_success'], $_SESSION['notif_flash_error']);

    $tabs = [
        ''       => ['label' => 'Tất cả', 'count' => $data['total']],
        'unread' => ['label' => 'Chưa đọc', 'count' => $data['unread']],
        'read'   => ['label' => 'Đã đọc', 'count' => $data['read']],
    ];
    ?>
    <?php if ($flashSuccess !== ''): ?>
        <div class="notification notification-success"><?= e($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
        <div class="notification notification-error"><?= e($flashError) ?></div>
    <?php endif; ?>
    <?php if ($data['error'] !== ''): ?>
        <div class="notification notification-error"><?= e($data['error']) ?></div>
    <?php endif; ?>

    <section class="notif-stats-grid">
        <div class="notif-stat-card blue"><p>Tổng thông báo</p><h2><?= number_format($data['total']) ?></h2></div>
        <div class="notif-stat-card amber"><p>Chưa đọc</p><h2><?= number_format($data['unread']) ?></h2></div>
        <div class="notif-stat-card green"><p>Đã đọc</p><h2><?= number_format($data['read']) ?></h2></div>
    </section>

    <section class="notif-panel">
        <div class="notif-head">
            <h3>Hộp thư thông báo (<?= number_format($data['filtered']) ?>)</h3>
            <div class="notif-head-actions">
                <?php if ($data['unread'] > 0): ?>
                    <form method="POST" action="notifications.php">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="mark_all_read">
                        <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                        <input type="hidden" name="filter_page" value="<?= (int)$data['page'] ?>">
                        <button type="submit" class="nbtn nbtn-primary">Đánh dấu tất cả đã đọc</button>
                    </form>
                <?php endif; ?>
                <?php if ($data['read'] > 0): ?>
                    <form method="POST" action="notifications.php" onsubmit="return confirm('Xóa toàn bộ thông báo đã đọc?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="clear_read">
                        <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                        <input type="hidden" name="filter_page" value="<?= (int)$data['page'] ?>">
                        <button type="submit" class="nbtn nbtn-light">Dọn thông báo đã đọc</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="notif-tabs">
            <?php foreach ($tabs as $key => $info): ?>
                <a href="<?= e(sharedNotifListUrl(['status' => $key])) ?>" class="notif-tab <?= $statusFilter === $key ? 'active' : '' ?>">
                    <?= e($info['label']) ?> (<?= number_format($info['count']) ?>)
                </a>
            <?php endforeach; ?>
        </div>

        <?php if (empty($data['items'])): ?>
            <div class="notif-empty">
                <h4>Chưa có thông báo nào</h4>
                <p><?= $statusFilter === 'unread' ? 'Bạn đã đọc hết toàn bộ thông báo!' : 'Thông báo mới về bài viết và bình luận sẽ hiển thị tại đây.' ?></p>
            </div>
        <?php else: ?>
            <div class="notif-list">
                <?php foreach ($data['items'] as $item): ?>
                    <?php
                    $isUnread = empty($item['read_at']);
                    $type = (string)$item['type'];
                    $iconMap = [
                        'comment_reply'    => ['reply', '↩'],
                        'comment_like'     => ['like', '♥'],
                        'post_like'        => ['like', '♥'],
                        'post_comment'     => ['comment', '💬'],
                        'post_approved'    => ['approved', '✓'],
                        'post_rejected'    => ['rejected', '✕'],
                        'password_changed' => ['security', '🔒'],
                    ];
                    [$iconClass, $iconChar] = $iconMap[$type] ?? ['reply', '🔔'];
                    $canOpenPost = !empty($item['post_id']) && ($item['post_status'] ?? '') === 'published';
                    $postUrl = '../index.php?id=' . (int)$item['post_id'] . (!empty($item['comment_id']) ? '#comment-' . (int)$item['comment_id'] : '');
                    $editUrl = ($type === 'post_rejected' && !empty($item['post_id']) && $role !== 'reader' && !isModerator())
                        ? ($role === 'admin' ? '../admin/create_post.php?id=' : '../author/create_post.php?id=') . (int)$item['post_id']
                        : '';
                    ?>
                    <article class="notif-item <?= $isUnread ? 'unread clickable-notif' : '' ?>"<?= $isUnread ? ' tabindex="0" title="Bấm vào thông báo để đánh dấu đã đọc"' : '' ?>>
                        <?php if ($isUnread): ?>
                            <form method="POST" action="notifications.php" class="notif-mark-read-form" style="display:none;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="mark_read">
                                <input type="hidden" name="notif_id" value="<?= (int)$item['id'] ?>">
                                <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                                <input type="hidden" name="filter_page" value="<?= (int)$data['page'] ?>">
                            </form>
                        <?php endif; ?>
                        <div class="notif-left">
                            <div class="notif-icon <?= e($iconClass) ?>"><?= $iconChar ?></div>
                            <div class="notif-body">
                                <div class="notif-text">
                                    <?php if (!in_array($type, ['post_approved', 'post_rejected', 'password_changed'], true)): ?>
                                        <strong><?= e($item['actor_name']) ?></strong>
                                    <?php endif; ?>
                                    <?= e($item['message']) ?>
                                </div>
                                <?php if (!empty($item['comment_excerpt'])): ?>
                                    <div class="notif-excerpt">"<?= e(mb_strimwidth((string)$item['comment_excerpt'], 0, 150, '...', 'UTF-8')) ?>"</div>
                                <?php endif; ?>
                                <div class="notif-meta">
                                    <?php if ($isUnread): ?><span class="notif-dot" title="Chưa đọc"></span><?php endif; ?>
                                    <span><?= e(formatDateTime($item['created_at'])) ?></span>
                                    <?php if (!empty($item['post_title'])): ?>
                                        <span>· Bài: <strong><?= e(mb_strimwidth((string)$item['post_title'], 0, 50, '...', 'UTF-8')) ?></strong></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="notif-actions action-buttons wrap">
                            <?php if ($canOpenPost): ?>
                                <a href="<?= e($postUrl) ?>" class="btn-action btn-edit">Xem bài viết</a>
                            <?php elseif ($editUrl !== ''): ?>
                                <a href="<?= e($editUrl) ?>" class="btn-action btn-edit">Sửa bài ngay</a>
                            <?php endif; ?>
                            <form method="POST" action="notifications.php" onsubmit="return confirm('Xóa thông báo này?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="notif_id" value="<?= (int)$item['id'] ?>">
                                <input type="hidden" name="filter_status" value="<?= e($statusFilter) ?>">
                                <input type="hidden" name="filter_page" value="<?= (int)$data['page'] ?>">
                                <button type="submit" class="btn-action btn-delete">Xóa</button>
                            </form>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if ($data['totalPages'] > 1): ?>
                <div class="notif-pagination">
                    <?php if ($data['page'] > 1): ?>
                        <a class="notif-page-link" href="<?= e(sharedNotifListUrl(['status' => $statusFilter, 'page' => $data['page'] - 1])) ?>">&laquo; Trước</a>
                    <?php endif; ?>
                    <?php for ($p = 1; $p <= $data['totalPages']; $p++): ?>
                        <a class="notif-page-link <?= $p === $data['page'] ? 'current' : '' ?>" href="<?= e(sharedNotifListUrl(['status' => $statusFilter, 'page' => $p])) ?>"><?= $p ?></a>
                    <?php endfor; ?>
                    <?php if ($data['page'] < $data['totalPages']): ?>
                        <a class="notif-page-link" href="<?= e(sharedNotifListUrl(['status' => $statusFilter, 'page' => $data['page'] + 1])) ?>">Sau &raquo;</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>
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
    <?php
}
