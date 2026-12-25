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

// Admin và Moderator được truy cập
requireStaff($pdo);

$user = currentUser();
$unreadNotifications = getUnreadNotificationCount($pdo, (int)($user['id'] ?? 0));

// ========================================
// 2. PHÂN TRANG VÀ LẤY BÀI CHỜ DUYỆT
// ========================================

$perPage = 20;
$page = max(1, (int)($_GET['page'] ?? 1));

$totalPending = 0;
$totalPages = 1;
$posts = [];
$reviewErrors = [];

$flashMessage = $_SESSION['review_flash_success'] ?? '';
$flashError = $_SESSION['review_flash_error'] ?? '';

unset(
    $_SESSION['review_flash_success'],
    $_SESSION['review_flash_error']
);

try {

    // Đếm bài đang chờ duyệt
    $totalPending = (int)$pdo
        ->query("SELECT COUNT(*) FROM posts WHERE status = 'pending'")
        ->fetchColumn();

    $totalPages = max(1, (int)ceil($totalPending / $perPage));

    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    // Lấy danh sách bài viết
    $sql = "
        SELECT
            p.id,
            p.title,
            p.status,
            p.is_featured,
            p.reject_reason,
            p.summary,
            p.use_ai_summary,
            p.ai_summary,
            p.ai_status,
            COALESCE(p.updated_at, p.created_at) AS sent_at,
            COALESCE(u.full_name, u.username) AS author_name,
            c.name AS category_name

        FROM posts p

        LEFT JOIN users u ON u.id = p.author_id
        LEFT JOIN categories c ON c.id = p.category_id

        WHERE p.status = 'pending'

        ORDER BY sent_at ASC, p.id ASC

        LIMIT :limit OFFSET :offset
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);

    $stmt->execute();

    $posts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {

    $reviewErrors[] = "Không thể tải danh sách bài viết chờ duyệt.";
}

?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Duyệt bài - DyNews</title>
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
            background: #ffffff;
            padding: 24px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
        }

        .review-heading {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 8px;
        }

        .review-heading h3 {
            margin: 0;
            font-size: 20px;
            color: #333;
        }

        .review-description {
            color: #666;
            font-size: 14px;
            line-height: 1.6;
            margin-bottom: 22px;
        }

        .review-description a {
            color: #0d6efd;
            text-decoration: none;
        }

        .review-description a:hover {
            text-decoration: underline;
        }

        /* TABLE */

        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        .review-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 900px;
        }

        .review-table th {
            background: #f8f9fa;
            color: #444;
            font-size: 14px;
            font-weight: 600;
            text-align: left;
            padding: 14px 12px;
            border-bottom: 1px solid #e5e7eb;
            white-space: nowrap;
        }

        .review-table td {
            padding: 14px 12px;
            font-size: 14px;
            color: #444;
            border-bottom: 1px solid #eee;
            vertical-align: middle;
        }

        .review-table th.col-title,
        .review-table td.col-title {
            width: 600px;
            max-width: 600px;
            overflow-wrap: anywhere;
            word-break: break-word;
        }

        .review-table td.col-meta {
            white-space: nowrap;
        }

        .review-table tbody tr:hover {
            background: #fafafa;
        }

        .review-table tbody tr:last-child td {
            border-bottom: none;
        }

        /* POST TITLE */

        .post-link {
            display: inline-block;
            max-width: 100%;
            margin: 0;
            color: #333;
            font-weight: 600;
            text-decoration: none;
            overflow-wrap: anywhere;
        }

        .clickable-row:hover .post-link {
            color: #0d6efd;
        }

        /* STATUS */

        .tag-pill {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            background: #e0f2fe;
            color: #075985;
            white-space: nowrap;
        }

        .tag-pill.resubmit {
            background: #fef3c7;
            color: #92400e;
        }

        .reject-note {
            margin-top: 6px;
            font-size: 12px;
            color: #dc3545;
            line-height: 1.5;
            max-width: 260px;
            overflow-wrap: anywhere;
        }

        /* EMPTY */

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
            color: white;
            font-weight: bold;
        }

        /* NOTIFICATIONS */

        .review-notice {
            padding: 12px 16px;
            border-radius: 7px;
            font-size: 14px;
            margin-bottom: 15px;
        }

        .review-notice.success {
            background: #d1e7dd;
            color: #0f5132;
            border: 1px solid #badbcc;
        }
    </style>
</head>

<body>

    <div class="admin-layout">

        <!-- ========================================
         SIDEBAR
    ======================================== -->

        <?php renderAdminSidebar('post_review', $totalPending, $unreadNotifications); ?>


        <!-- ========================================
         MAIN CONTENT
    ======================================== -->

        <main class="admin-main">

            <!-- HEADER GIỐNG DASHBOARD -->

            <header class="admin-header">

                <h2>Duyệt bài</h2>

                <span>
                    Xin chào,
                    <strong>
                        <?= e($user['full_name'] ?: $user['username']) ?>
                    </strong>
                </span>

            </header>


            <!-- CONTENT -->

            <div class="admin-content">

                <!-- THÔNG BÁO -->

                <?php if ($flashMessage !== ''): ?>

                    <div class="review-notice success">
                        <?= e($flashMessage) ?>
                    </div>

                <?php endif; ?>


                <?php if ($flashError !== ''): ?>

                    <div class="notification notification-error">
                        <?= e($flashError) ?>
                    </div>

                <?php endif; ?>


                <?php foreach ($reviewErrors as $errMsg): ?>

                    <div class="notification notification-error">
                        <?= e($errMsg) ?>
                    </div>

                <?php endforeach; ?>


                <!-- DANH SÁCH BÀI CHỜ DUYỆT -->

                <section class="review-box">

                    <div class="review-heading">

                        <h3>Hàng đợi bài chờ duyệt</h3>

                        <?php if ($totalPending > 0): ?>

                            <span class="badge-red">
                                <?= number_format($totalPending) ?>
                            </span>

                        <?php endif; ?>

                    </div>


                    <p class="review-description">

                        Bấm vào dòng bài viết để đọc kỹ, rồi
                        <strong>Duyệt</strong> để xuất bản ngay hoặc
                        <strong>Từ chối</strong> kèm lý do để tác giả chỉnh sửa.

                        Bài đã đăng hoặc cần quản lý thêm vào
                        <a href="posts.php">Quản lý bài viết</a>.

                    </p>


                    <?php if (empty($posts)): ?>

                        <div class="empty-state">
                            <p>Không có bài nào đang chờ duyệt.</p>
                        </div>

                    <?php else: ?>


                        <!-- TABLE -->

                        <div class="table-responsive">

                            <table class="review-table">

                                <thead>

                                    <tr>
                                        <th class="col-title">Bài viết</th>
                                        <th>Tác giả</th>
                                        <th>Chuyên mục</th>
                                        <th>Gửi duyệt lúc</th>
                                        <th>Ghi chú</th>
                                        <th style="text-align:center;">
                                            Thao tác
                                        </th>
                                    </tr>

                                </thead>


                                <tbody>

                                    <?php foreach ($posts as $p): ?>

                                        <?php

                                        $rejectReason = trim(
                                            (string)($p['reject_reason'] ?? '')
                                        );

                                        $shortReason = mb_substr(
                                            $rejectReason,
                                            0,
                                            80,
                                            'UTF-8'
                                        );

                                        if (mb_strlen($rejectReason, 'UTF-8') > 80) {
                                            $shortReason .= '…';
                                        }

                                        ?>

                                        <tr class="clickable-row"
                                            data-href="post_view.php?id=<?= (int)$p['id'] ?>&from=review&page=<?= $page ?>">

                                            <!-- TIÊU ĐỀ -->

                                            <td class="col-title">

                                                <p class="post-link">
                                                    <?= e($p['title']) ?>
                                                </p>

                                                <!-- Tóm tắt chỉ dành cho Admin & Moderator xem: dùng AI hoặc tóm tắt thủ công trong cùng khung xanh -->
                                                <?php if (!empty($p['ai_summary'])): ?>
                                                    <div style="margin-top:6px;font-size:13px;color:#055160;background:#e8f7fb;border-radius:8px;padding:6px 10px;line-height:1.45;overflow-wrap:anywhere">
                                                        🤖 <?= e((!empty($p['summary']) && (int)($p['use_ai_summary'] ?? 0) === 1) ? $p['summary'] : $p['ai_summary']) ?>
                                                    </div>
                                                <?php elseif (!empty($p['summary'])): ?>
                                                    <div style="margin-top:6px;font-size:13px;color:#055160;background:#e8f7fb;border-radius:8px;padding:6px 10px;line-height:1.45;overflow-wrap:anywhere">
                                                        📝 <?= e($p['summary']) ?>
                                                    </div>
                                                <?php elseif (($p['ai_status'] ?? '') === 'failed'): ?>
                                                    <div style="margin-top:6px;font-size:12px;color:#a32121">⚠ AI chưa tóm tắt được bài này</div>
                                                <?php endif; ?>

                                            </td>


                                            <!-- TÁC GIẢ -->

                                            <td class="col-meta">
                                                <?= e($p['author_name'] ?: 'Không rõ') ?>
                                            </td>


                                            <!-- CHUYÊN MỤC -->

                                            <td class="col-meta">
                                                <?= e($p['category_name'] ?: 'Chưa phân loại') ?>
                                            </td>


                                            <!-- THỜI GIAN -->

                                            <td class="col-meta">
                                                <?= e(date(
                                                    'd/m/Y H:i',
                                                    strtotime($p['sent_at'])
                                                )) ?>
                                            </td>


                                            <!-- GHI CHÚ -->

                                            <td>

                                                <?php if ($rejectReason !== ''): ?>

                                                    <span class="tag-pill resubmit">
                                                        Gửi lại
                                                    </span>

                                                    <div class="reject-note" title="<?= e($rejectReason) ?>">

                                                        Lần trước bị từ chối vì:
                                                        <?= e($shortReason) ?>

                                                    </div>

                                                <?php else: ?>

                                                    <span class="tag-pill">
                                                        Bài mới
                                                    </span>

                                                <?php endif; ?>

                                            </td>


                                            <!-- THAO TÁC -->

                                            <td>

                                                <div class="action-buttons center">

                                                    <!-- DUYỆT -->

                                                    <form method="POST"
                                                        action="post_action.php">

                                                        <?= csrf_field() ?>

                                                        <input type="hidden"
                                                            name="post_id"
                                                            value="<?= (int)$p['id'] ?>">

                                                        <input type="hidden"
                                                            name="action"
                                                            value="approve">

                                                        <input type="hidden"
                                                            name="return_page"
                                                            value="<?= $page ?>">

                                                        <button type="submit"
                                                            class="btn-action btn-submit-review"
                                                            onclick="return confirm('Duyệt và xuất bản bài viết này?');">

                                                            Duyệt

                                                        </button>

                                                    </form>


                                                    <!-- TỪ CHỐI -->

                                                    <a class="btn-action btn-delete"
                                                        href="post_view.php?id=<?= (int)$p['id'] ?>&from=review&page=<?= $page ?>#reject-form">

                                                        Từ chối

                                                    </a>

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

                                        <span class="page-link current">
                                            <?= $i ?>
                                        </span>

                                    <?php else: ?>

                                        <a class="page-link"
                                            href="post_review.php?page=<?= $i ?>">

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

</body>

</html>