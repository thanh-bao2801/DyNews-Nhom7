<?php
// 1. KẾT NỐI DATABASE VÀ KIỂM TRA QUYỀN

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/post_helpers.php';
require_once __DIR__ . '/../includes/notification_helper.php';
require_once __DIR__ . '/../includes/admin_sidebar.php';

requireStaff($pdo);

$user = currentUser();
$unreadNotifications = getUnreadNotificationCount($pdo, (int)($user['id'] ?? 0));

// 2. LẤY THÔNG TIN BÀI VIẾT

$ctx = list_ctx($_GET);
$id = (int)($_GET['id'] ?? 0);

$backUrl = list_url($ctx);

$stmt = $pdo->prepare("
    SELECT
        p.*,
        COALESCE(u.full_name, u.username) AS author_name,
        c.name AS category_name,
        (
            SELECT COUNT(*)
            FROM comments cm
            WHERE cm.post_id = p.id
            AND cm.status = 'visible'
        ) AS comment_count
    FROM posts p
    LEFT JOIN users u ON u.id = p.author_id
    LEFT JOIN categories c ON c.id = p.category_id
    WHERE p.id = ?
");

$stmt->execute([$id]);
$post = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$post) {
    $_SESSION['review_flash_error'] = 'Không tìm thấy bài viết.';

    redirectTo($backUrl);
    exit;
}

// 3. LẤY TAG CỦA BÀI VIẾT

$stmt = $pdo->prepare("
    SELECT t.name
    FROM tags t
    JOIN post_tags pt ON pt.tag_id = t.id
    WHERE pt.post_id = ?
    ORDER BY t.name
");

$stmt->execute([$id]);
$tags = $stmt->fetchAll(PDO::FETCH_COLUMN);

// 4. SỐ BÀI CHỜ DUYỆT TRÊN SIDEBAR

$totalPending = (int)$pdo
    ->query("SELECT COUNT(*) FROM posts WHERE status = 'pending'")
    ->fetchColumn();

$flashMessage = $_SESSION['review_flash_success'] ?? '';
$flashError = $_SESSION['review_flash_error'] ?? '';

unset(
    $_SESSION['review_flash_success'],
    $_SESSION['review_flash_error']
);
?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport"
        content="width=device-width, initial-scale=1.0">

    <title>Xem bài viết - DyNews</title>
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

        .review-box {
            background: #fff;
            padding: 24px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
            margin-bottom: 20px;
        }

        .review-heading {
            margin-bottom: 18px;
        }

        .review-heading h3 {
            margin: 0;
            font-size: 20px;
            color: #333;
        }

        /* THANH DƯỚI CÙNG: Quay lại + Duyệt / các thao tác */
        .bottom-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            background: #fff;
            padding: 16px 24px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
            margin-bottom: 20px;
        }

        .review-table {
            width: 100%;
            border-collapse: collapse;
        }

        .review-table th,
        .review-table td {
            padding: 14px 12px;
            text-align: left;
            border-bottom: 1px solid #eee;
            vertical-align: top;
        }

        .review-table th {
            width: 180px;
            background: #f8f9fa;
            color: #444;
            font-size: 14px;
        }

        .post-title {
            margin-top: 0;
            overflow-wrap: anywhere;
        }

        .post-thumb {
            display: block;
            max-width: 280px;
            max-height: 220px;
            width: auto;
            height: auto;
            object-fit: cover;
            margin: 15px 0;
            border-radius: 8px;
        }

        .post-summary {
            font-weight: 600;
            color: #555;
        }

        .post-content {
            line-height: 1.7;
            overflow-wrap: anywhere;
        }

        .post-content img {
            max-width: 100%;
            height: auto;
        }

        .reject-note {
            margin-top: 8px;
            color: #777;
            font-size: 13px;
        }

        .review-notice {
            padding: 12px 16px;
            border-radius: 7px;
            margin-bottom: 15px;
            background: #d1e7dd;
            color: #0f5132;
        }

        .form-group {
            margin-bottom: 15px;
        }

        .form-group label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
        }

        .form-group textarea {
            width: 100%;
            padding: 10px;
            border: 1px solid #ccc;
            border-radius: 6px;
            resize: vertical;
        }

        .hint {
            margin-top: 6px;
            font-size: 13px;
            color: #666;
        }
    </style>
</head>

<body>

    <div class="admin-layout">

        <!-- SIDEBAR -->
        <?php renderAdminSidebar($ctx['from'] === 'review' ? 'post_review' : 'posts', $totalPending, $unreadNotifications); ?>

        <!-- NỘI DUNG CHÍNH -->
        <main class="admin-main">

            <header class="admin-header">

                <h2>Xem bài viết</h2>

                <span>
                    Xin chào,
                    <strong>
                        <?= e($user['full_name'] ?: $user['username']) ?>
                    </strong>
                </span>

            </header>

            <div class="admin-content">

                <?php if ($flashMessage !== ''): ?>
                    <div class="review-notice">
                        <?= e($flashMessage) ?>
                    </div>
                <?php endif; ?>

                <?php if ($flashError !== ''): ?>
                    <div class="notification notification-error">
                        <?= e($flashError) ?>
                    </div>
                <?php endif; ?>

                <!-- THÔNG TIN BÀI VIẾT -->
                <section class="review-box">

                    <div class="review-heading">
                        <h3>Thông tin bài viết</h3>
                    </div>

                    <table class="review-table">

                        <tr style="border-top: 1px solid #eee;">
                            <th>Trạng thái</th>
                            <td>
                                <div class="status-cell-wrap">
                                    <span class="post-status status-<?= e($post['status']) ?>">
                                        <?= e(post_status_label($post['status'])) ?>
                                    </span>

                                    <?php if (!empty($post['is_featured'])): ?>
                                        <span class="featured-badge">★ Nổi bật</span>
                                    <?php endif; ?>

                                    <?php if (!empty($post['reject_reason'])): ?>
                                        <?php if ($post['status'] === 'hidden'): ?>
                                            <span class="status-reason-inline status-reason-hidden">
                                                <strong>Lý do ẩn:</strong> <?= nl2br(e($post['reject_reason'])) ?>
                                            </span>
                                        <?php elseif ($post['status'] === 'rejected'): ?>
                                            <span class="status-reason-inline status-reason-rejected">
                                                <strong>Lý do từ chối:</strong> <?= nl2br(e($post['reject_reason'])) ?>
                                            </span>
                                        <?php elseif ($post['status'] === 'pending'): ?>
                                            <span class="status-reason-inline status-reason-rejected">
                                                <strong>Lý do từ chối trước:</strong> <?= nl2br(e($post['reject_reason'])) ?>
                                            </span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>

                        <tr>
                            <th>Tác giả</th>
                            <td><?= e($post['author_name'] ?: 'Không rõ') ?></td>
                        </tr>

                        <tr>
                            <th>Chuyên mục</th>
                            <td>
                                <?= e($post['category_name'] ?: 'Chưa phân loại') ?>
                            </td>
                        </tr>

                        <tr>
                            <th>Thẻ (Tags)</th>
                            <td>
                                <?= $tags
                                    ? e(implode(', ', $tags))
                                    : 'Không có' ?>
                            </td>
                        </tr>

                        <tr>
                            <th>Ngày tạo</th>
                            <td>
                                <?= e(date('d/m/Y H:i', strtotime($post['created_at']))) ?>
                            </td>
                        </tr>

                        <tr>
                            <th>Ngày đăng</th>
                            <td>
                                <?= $post['published_at']
                                    ? e(date('d/m/Y H:i', strtotime($post['published_at'])))
                                    : 'Chưa đăng' ?>
                            </td>
                        </tr>

                        <tr>
                            <th>Lượt xem</th>
                            <td><?= (int)$post['views'] ?></td>
                        </tr>

                        <tr>
                            <th>Bình luận</th>
                            <td><?= (int)$post['comment_count'] ?></td>
                        </tr>

                    </table>

                </section>

                <!-- NỘI DUNG BÀI VIẾT -->
                <section class="review-box">

                    <div class="review-heading">
                        <h3>Nội dung bài viết</h3>
                    </div>

                    <article>

                        <h1 class="post-title">
                            <?= e($post['title']) ?>
                        </h1>

                        <?php if (!empty($post['thumbnail'])): ?>
                            <img
                                class="post-thumb"
                                src="<?= e(BASE_PATH . '/' . $post['thumbnail']) ?>"
                                alt="<?= e($post['title']) ?>">
                        <?php endif; ?>

                        <!-- Tóm tắt chỉ dành cho Admin & Moderator xem (AI hoặc tóm tắt thủ công dùng chung khung xanh) -->
                        <?php if (!empty($post['ai_summary'])): ?>
                            <div style="background:#e8f7fb;border-left:4px solid #0dcaf0;border-radius:8px;padding:10px 14px;margin:0 0 14px">
                                <div style="font-weight:700;color:#055160;margin-bottom:4px">🤖 Tóm tắt AI (chỉ Admin &amp; Moderator thấy)</div>
                                <div><?= nl2br(e((!empty($post['summary']) && (int)($post['use_ai_summary'] ?? 0) === 1) ? $post['summary'] : $post['ai_summary'])) ?></div>
                            </div>
                        <?php elseif (!empty($post['summary'])): ?>
                            <div style="background:#e8f7fb;border-left:4px solid #0dcaf0;border-radius:8px;padding:10px 14px;margin:0 0 14px">
                                <div style="font-weight:700;color:#055160;margin-bottom:4px">📝 Tóm tắt thủ công của tác giả (chỉ Admin &amp; Moderator thấy)</div>
                                <div><?= nl2br(e($post['summary'])) ?></div>
                            </div>
                        <?php elseif (($post['ai_status'] ?? '') === 'failed'): ?>
                            <p style="margin:0 0 12px;color:#a32121;font-size:13px">⚠ AI chưa tóm tắt được bài này: <?= e($post['ai_error'] ?? '') ?></p>
                        <?php endif; ?>

                        <div class="post-content">
                            <?= clean_html($post['content']) /* Duy: lọc khi in để bài cũ chưa lọc cũng không chạy được script */ ?>
                        </div>

                    </article>

                </section>

                <!-- FORM TẠM ẨN -->
                <?php if ($post['status'] === 'published'): ?>

                    <section class="review-box" id="hide-form">

                        <div class="review-heading">
                            <h3>Tạm ẩn bài viết</h3>
                        </div>

                        <form method="POST"
                            action="post_action.php"
                            onsubmit="return confirm('Tạm ẩn bài viết này? Độc giả sẽ không thấy nữa cho tới khi bấm Hiện lại.');">

                            <?= csrf_field() ?>

                            <input type="hidden"
                                name="post_id"
                                value="<?= (int)$post['id'] ?>">

                            <input type="hidden"
                                name="action"
                                value="hide">

                            <input type="hidden"
                                name="return_page"
                                value="<?= (int)$ctx['page'] ?>">

                            <input type="hidden"
                                name="from"
                                value="<?= e($ctx['from']) ?>">

                            <input type="hidden"
                                name="status"
                                value="<?= e($ctx['status']) ?>">

                            <input type="hidden"
                                name="sort"
                                value="<?= e($ctx['sort']) ?>">
                            <?= list_hidden_fields($ctx) ?>

                            <input type="hidden"
                                name="back"
                                value="list">

                            <div class="form-group">

                                <label for="hide-reason">
                                    Lý do tạm ẩn <span class="req">*</span>
                                </label>

                                <textarea
                                    id="hide-reason"
                                    name="reason"
                                    rows="4"
                                    maxlength="500"
                                    required
                                    placeholder="Nhập lý do tạm ẩn bài viết..."></textarea>

                                <div class="hint">
                                    Tác giả sẽ thấy lý do này trong trang Bài viết của tôi.
                                    Tối đa 500 ký tự.
                                </div>

                            </div>

                            <button type="submit"
                                class="btn-action btn-draft">
                                Tạm ẩn bài
                            </button>

                        </form>

                    </section>

                <?php endif; ?>

                <!-- FORM TỪ CHỐI -->
                <?php if ($post['status'] === 'pending'): ?>

                    <section class="review-box" id="reject-form">

                        <div class="review-heading">
                            <h3>Từ chối bài viết</h3>
                        </div>

                        <form method="POST"
                            action="post_action.php"
                            onsubmit="return confirm('Từ chối bài viết này?');">

                            <?= csrf_field() ?>

                            <input type="hidden"
                                name="post_id"
                                value="<?= (int)$post['id'] ?>">

                            <input type="hidden"
                                name="action"
                                value="reject">

                            <input type="hidden"
                                name="return_page"
                                value="<?= (int)$ctx['page'] ?>">

                            <input type="hidden"
                                name="from"
                                value="<?= e($ctx['from']) ?>">

                            <input type="hidden"
                                name="back"
                                value="list">

                            <div class="form-group">

                                <label for="reason">
                                    Lý do từ chối <span class="req">*</span>
                                </label>

                                <textarea
                                    id="reason"
                                    name="reason"
                                    rows="4"
                                    maxlength="500"
                                    required
                                    placeholder="Nhập lý do từ chối bài viết..."></textarea>

                                <div class="hint">
                                    Tác giả sẽ thấy lý do này trong trang Bài của tôi.
                                    Tối đa 500 ký tự.
                                </div>

                            </div>

                            <button type="submit"
                                class="btn-action btn-delete">
                                Từ chối
                            </button>

                        </form>

                    </section>

                <?php endif; ?>

                <!-- THANH DƯỚI CÙNG: QUAY LẠI + DUYỆT / THAO TÁC -->
                <section class="bottom-bar">

                    <a class="btn btn-back" href="<?= e($backUrl) ?>">
                        Quay lại
                    </a>

                    <?php if ($post['status'] === 'pending'): ?>
                        <div class="action-buttons wrap">

                            <form method="POST"
                                action="post_action.php">

                                <?= csrf_field() ?>

                                <input type="hidden"
                                    name="post_id"
                                    value="<?= (int)$post['id'] ?>">

                                <input type="hidden"
                                    name="action"
                                    value="approve">

                                <input type="hidden"
                                    name="return_page"
                                    value="<?= (int)$ctx['page'] ?>">

                                <input type="hidden"
                                    name="from"
                                    value="<?= e($ctx['from']) ?>">

                                <input type="hidden"
                                    name="back"
                                    value="list">

                                <button type="submit"
                                    class="btn btn-submit-review"
                                    onclick="return confirm('Duyệt và xuất bản bài viết này?');">
                                    Duyệt
                                </button>

                            </form>

                        </div>
                    <?php else: ?>
                        <?= post_buttons($post, $ctx, true) ?>
                    <?php endif; ?>

                </section>

            </div>

        </main>

    </div>

</body>

</html>