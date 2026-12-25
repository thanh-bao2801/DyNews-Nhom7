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
require_once __DIR__ . '/../includes/post_helpers.php';
require_once __DIR__ . '/../includes/notification_helper.php';
require_once __DIR__ . '/../includes/admin_sidebar.php';

requireStaff($pdo);

$user = currentUser();
$unreadNotifications = getUnreadNotificationCount($pdo, (int)($user['id'] ?? 0));

// ========================================
// 2. XỬ LÝ BỘ LỌC VÀ FLASH MESSAGE
// ========================================

$ctx = list_ctx($_GET);
$ctx['from'] = 'posts';

// Bài chờ duyệt xử lý riêng ở trang Duyệt bài
if ($ctx['status'] === 'pending') {
    redirectTo(BASE_PATH . '/admin/post_review.php');
}

// Chỉ cho phép lọc các bài đã duyệt (published, hidden), bị từ chối (rejected) hoặc nổi bật (featured)
$allowedStatuses = ['', 'published', 'hidden', 'rejected', 'featured'];
if (!in_array($ctx['status'], $allowedStatuses, true)) {
    $ctx['status'] = '';
}

$status = $ctx['status'];
$sort = $ctx['sort'];
$search = $ctx['q'];       // từ khóa: tiêu đề, nội dung, tác giả
$catId = $ctx['cat'];      // chuyên mục (0 = tất cả)

$flashMessage = $_SESSION['review_flash_success'] ?? $_SESSION['admin_flash_success'] ?? '';
$flashError = $_SESSION['review_flash_error'] ?? $_SESSION['admin_flash_error'] ?? '';

unset(
    $_SESSION['review_flash_success'],
    $_SESSION['review_flash_error'],
    $_SESSION['admin_flash_success'],
    $_SESSION['admin_flash_error']
);

// ========================================
// 3. THỐNG KÊ TAB, PHÂN TRANG & LẤY DANH SÁCH
// ========================================

$tabs = [
    ''          => 'Tất cả',
    'published' => 'Đã đăng',
    'hidden'    => 'Đã ẩn',
    'rejected'  => 'Bị từ chối',
    'featured'  => 'Nổi bật',
];

$counts = array_fill_keys(array_keys($tabs), 0);
$totalPending = 0;
$featuredCount = 0;
$posts = [];
$categories = [];
$pageErrors = [];

$perPage = 20;
$totalPages = 1;

try {
    // Đếm số lượng bài theo từng trạng thái (bỏ qua bài nháp 'draft')
    $countStmt = $pdo->query("
        SELECT status, COUNT(*) AS n
        FROM posts
        WHERE status IN ('published', 'hidden', 'rejected', 'pending')
        GROUP BY status
    ");

    foreach ($countStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $st = $row['status'];
        $num = (int)$row['n'];

        if ($st === 'pending') {
            $totalPending = $num;
        } elseif (isset($counts[$st])) {
            $counts[$st] = $num;
            $counts[''] += $num;
        }
    }

    // Danh sách chuyên mục cho ô lọc
    $categories = $pdo->query("SELECT id, name FROM categories ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);

    // Điều kiện lọc: chỉ lấy bài đã duyệt hoặc bị từ chối
    $conditions = ["p.status IN ('published', 'hidden', 'rejected')"];
    $params = [];

    if ($status === 'featured') {
        $conditions = ["p.status = 'published'", "p.is_featured = 1"];
    } elseif ($status !== '') {
        $conditions = ["p.status = :status"];
        $params[':status'] = $status;
    }

    // Lọc theo chuyên mục
    if ($catId > 0) {
        $conditions[] = "p.category_id = :cat_id";
        $params[':cat_id'] = $catId;
    }

    // Tìm kiếm theo tiêu đề, nội dung bài viết hoặc tác giả
    if ($search !== '') {
        // Escape ký tự đặc biệt của LIKE để tìm đúng chuỗi đã gõ
        $like = '%' . addcslashes($search, '\\%_') . '%';
        $conditions[] = "(p.title LIKE :s_title
            OR p.content LIKE :s_content
            OR u.full_name LIKE :s_fullname
            OR u.username LIKE :s_username)";
        $params[':s_title'] = $like;
        $params[':s_content'] = $like;
        $params[':s_fullname'] = $like;
        $params[':s_username'] = $like;
    }

    $where = "WHERE " . implode(' AND ', $conditions);

    // Tính phân trang theo số bài thực tế sau khi lọc / tìm kiếm
    $countPostsStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM posts p
        LEFT JOIN users u ON u.id = p.author_id
        $where
    ");
    foreach ($params as $key => $value) {
        $countPostsStmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countPostsStmt->execute();
    $total = (int)$countPostsStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($total / $perPage));
    $ctx['page'] = min($ctx['page'], $totalPages);
    $offset = ($ctx['page'] - 1) * $perPage;

    // Kiểu sắp xếp (đã lọc whitelist qua list_ctx)
    $order = "p.created_at ASC, p.id ASC";
    if ($sort === 'newest') {
        $order = "p.created_at DESC, p.id DESC";
    } elseif ($sort === 'views') {
        $order = "p.views DESC, p.id DESC";
    } elseif ($sort === 'comments') {
        $order = "comment_count DESC, p.views DESC, p.id DESC";
    }

    // Lấy danh sách bài viết
    $sql = "
        SELECT
            p.id,
            p.title,
            p.status,
            p.is_featured,
            p.views,
            p.created_at,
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
        $where
        ORDER BY $order
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $posts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Đếm số bài đang nổi bật
    $featuredCount = (int)$pdo
        ->query("SELECT COUNT(*) FROM posts WHERE status = 'published' AND is_featured = 1")
        ->fetchColumn();
    $counts['featured'] = $featuredCount;
} catch (PDOException $e) {
    $pageErrors[] = "Không thể tải danh sách bài viết.";
}
?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quản lý bài viết - DyNews</title>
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

        .posts-container {
            background: #ffffff;
            padding: 24px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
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

        .alert-pending {
            padding: 12px 16px;
            border-radius: 7px;
            font-size: 14px;
            margin-bottom: 18px;
            background: #fff3cd;
            color: #664d03;
            border: 1px solid #ffecb5;
        }

        .alert-pending a {
            color: #0d6efd;
            font-weight: 600;
            margin-left: 6px;
            text-decoration: none;
        }

        .alert-pending a:hover {
            text-decoration: underline;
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

        /* TÌM KIẾM (có dấu x xóa nhanh) */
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

        .search-field input[type="text"] {
            width: 100%;
            padding: 8px 34px 8px 12px;
            border: 1px solid #ced4da;
            border-radius: 6px;
            font-size: 14px;
            font-family: inherit;
        }

        .search-field input[type="text"]:focus,
        .toolbar select:focus {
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

        .search-bar .btn-search {
            padding: 8px 16px;
            border: none;
            border-radius: 6px;
            background: #0d6efd;
            color: #fff;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
        }

        .search-bar .btn-search:hover {
            background: #0b5ed7;
        }

        .toolbar-filters {
            display: flex;
            align-items: center;
            gap: 18px;
            flex-wrap: wrap;
        }

        .featured-note-full {
            color: #b45309;
            font-weight: 600;
        }

        /* TOOLBAR */
        .toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 16px;
            font-size: 14px;
            color: #555;
        }

        .toolbar select {
            padding: 7px 10px;
            border: 1px solid #ced4da;
            border-radius: 6px;
            font-size: 14px;
            background: #fff;
            margin-left: 6px;
        }

        /* GUIDE */
        .guide {
            background: #f8f9fa;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            padding: 12px 16px;
            margin-bottom: 20px;
            font-size: 13px;
            color: #444;
        }

        .guide summary {
            cursor: pointer;
            font-weight: 600;
            color: #0d6efd;
        }

        .guide ul {
            margin: 10px 0 0;
            padding-left: 20px;
            line-height: 1.65;
        }

        .guide li {
            margin-bottom: 5px;
        }

        /* TABLE */
        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        .review-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 920px;
        }

        .review-table th {
            background: #f8f9fa;
            color: #444;
            font-size: 14px;
            font-weight: 600;
            text-align: left;
            padding: 13px 12px;
            border-bottom: 1px solid #e5e7eb;
            white-space: nowrap;
        }

        .review-table td {
            padding: 13px 12px;
            font-size: 14px;
            color: #444;
            border-bottom: 1px solid #eee;
            vertical-align: middle;
        }

        .review-table tbody tr:hover {
            background: #fafafa;
        }

        .review-table tbody tr:last-child td {
            border-bottom: none;
        }

        .review-table th.center,
        .review-table td.center {
            text-align: center;
        }

        .post-link {
            color: #333;
            font-weight: 600;
            text-decoration: none;
        }

        .clickable-row:hover .post-link {
            color: #0d6efd;
        }

        .featured-star {
            color: #f59e0b;
            font-size: 16px;
        }

        .featured-star.off {
            color: #adb5bd;
        }

        /* Giữ badge Trạng thái (từ styles.css) luôn nằm trên 1 dòng */
        .post-status {
            display: inline-block;
            white-space: nowrap;
        }

        /* EMPTY & PAGINATION */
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

        <!-- ========================================
             SIDEBAR
        ======================================== -->
        <?php renderAdminSidebar('posts', $totalPending, $unreadNotifications); ?>

        <!-- ========================================
             MAIN CONTENT
        ======================================== -->
        <main class="admin-main">
            <header class="admin-header">
                <h2>Quản lý bài viết</h2>

                <span>
                    Xin chào,
                    <strong><?= e($user['full_name'] ?: $user['username']) ?></strong>
                </span>
            </header>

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

                <?php foreach ($pageErrors as $errMsg): ?>
                    <div class="notification notification-error">
                        <?= e($errMsg) ?>
                    </div>
                <?php endforeach; ?>

                <section class="posts-container">

                    <?php if ($totalPending > 0): ?>
                        <div class="alert-pending">
                            Có <strong><?= (int)$totalPending ?></strong> bài đang chờ duyệt (không hiện ở đây).
                            <a href="post_review.php">Đi tới Duyệt bài →</a>
                        </div>
                    <?php endif; ?>

                    <!-- TAB TRẠNG THÁI -->
                    <div class="tabs">
                        <?php foreach ($tabs as $key => $label): ?>
                            <a class="tab <?= $key === $status ? 'active' : '' ?>"
                                href="<?= e(list_url(['from' => 'posts', 'status' => $key, 'sort' => $sort, 'page' => 1, 'q' => $search, 'cat' => $catId])) ?>">
                                <?= e($label) ?> (<?= (int)$counts[$key] ?>)
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <!-- TÌM KIẾM (tiêu đề, nội dung, tác giả) + SẮP XẾP + DANH MỤC -->
                    <form method="GET" action="posts.php" id="postFilterForm">
                        <input type="hidden" name="status" value="<?= e($status) ?>">

                        <div class="search-bar">
                            <div class="search-field">
                                <input type="text" name="q" id="searchInput" value="<?= e($search) ?>" maxlength="100"
                                    data-initial="<?= e($search) ?>" autocomplete="off"
                                    placeholder="Tìm theo tiêu đề, nội dung bài viết hoặc tác giả...">
                                <button type="button" class="search-clear" id="searchClear"
                                    aria-label="Xóa nội dung tìm kiếm" title="Xóa nội dung tìm kiếm" hidden>×</button>
                            </div>

                            <button type="submit" class="btn-search">Tìm kiếm</button>
                        </div>

                        <div class="toolbar">
                            <div class="toolbar-filters">
                                <label>
                                    Sắp xếp:
                                    <select name="sort" onchange="this.form.submit()">
                                        <option value="">Tất cả</option>
                                        <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Mới nhất</option>
                                        <option value="views" <?= $sort === 'views' ? 'selected' : '' ?>>Xem nhiều nhất</option>
                                        <option value="comments" <?= $sort === 'comments' ? 'selected' : '' ?>>Bình luận nhiều nhất</option>
                                    </select>
                                </label>

                                <label>
                                    Danh mục:
                                    <select name="cat" onchange="this.form.submit()">
                                        <option value="0">Tất cả</option>
                                        <?php foreach ($categories as $cat): ?>
                                            <option value="<?= (int)$cat['id'] ?>" <?= $catId === (int)$cat['id'] ? 'selected' : '' ?>>
                                                <?= e($cat['name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            </div>

                            <span class="<?= (int)$featuredCount >= FEATURED_POST_LIMIT ? 'featured-note-full' : '' ?>">
                                Đang có <a href="<?= e(list_url(['from' => 'posts', 'status' => 'featured', 'sort' => '', 'page' => 1])) ?>" title="Xem các bài đang nổi bật"><strong><?= (int)$featuredCount ?>/<?= (int)FEATURED_POST_LIMIT ?></strong> bài nổi bật</a>
                                <?php if ((int)$featuredCount >= FEATURED_POST_LIMIT): ?>
                                    (đã đủ, hãy bỏ nổi bật một bài trước khi chọn bài khác).
                                <?php else: ?>
                                    (trang chủ hiện tối đa <?= (int)FEATURED_POST_LIMIT ?> bài nổi bật).
                                <?php endif; ?>
                            </span>
                        </div>
                    </form>

                    <!-- HƯỚNG DẪN THAO TÁC -->
                    <details class="guide">
                        <summary>Giải thích các nút (bấm để xem)</summary>
                        <ul>
                            <li>Trang này quản lý bài <u>đã qua duyệt</u> (Đã đăng, Đã ẩn, Bị từ chối). <strong>Duyệt / Từ chối</strong> bài mới nằm ở trang
                                <a href="post_review.php">Duyệt bài</a>.
                            </li>
                            <li><strong>Xem bài viết</strong>: bấm trực tiếp vào dòng bài viết để đọc toàn bộ bài và xem thông tin (tác giả, tag, ngày đăng, lý do ẩn / từ chối...).</li>
                            <li><strong>Tạm ẩn</strong>: chỉ có ở bài <em>Đã đăng</em>. Gỡ bài khỏi trang của độc giả nhưng <u>giữ nguyên</u> nội dung, lượt xem, bình luận, ngày đăng và cần nhập lý do để tác giả biết. Bấm <strong>Hiện lại</strong> là bài trở lại y như cũ.</li>
                            <li><strong>Nổi bật</strong>: admin <u>tự chọn</u> bài hay, quan trọng đưa lên khối "Tin nổi bật" ở trang chủ (tối đa <?= (int)FEATURED_POST_LIMIT ?> bài cùng lúc, đã đủ thì phải <strong>Bỏ nổi bật</strong> một bài khác mới chọn thêm được; bài mới đăng chưa có lượt xem vẫn chọn được). Khác với khối "Xem nhiều" ở trang chủ <u>tự tính</u> theo lượt xem.</li>
                            <li><strong>Xóa</strong>: xóa <u>vĩnh viễn</u> bài và toàn bộ bình luận, không khôi phục được. Chỉ muốn gỡ tạm thì dùng Tạm ẩn.</li>
                        </ul>
                    </details>

                    <!-- DANH SÁCH BÀI VIẾT -->
                    <?php if (empty($posts)): ?>
                        <div class="empty-state">
                            <p>
                                <?= ($search !== '' || $catId > 0)
                                    ? 'Không tìm thấy bài viết nào phù hợp với bộ lọc hiện tại.'
                                    : 'Không có bài viết nào.' ?>
                            </p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="review-table">
                                <thead>
                                    <tr>
                                        <th>Tiêu đề</th>
                                        <th>Tác giả</th>
                                        <th>Chuyên mục</th>
                                        <th>Trạng thái</th>
                                        <th class="center">Nổi bật</th>
                                        <th class="center">Lượt xem</th>
                                        <th class="center">Bình luận</th>
                                        <th>Ngày tạo</th>
                                        <th class="center">Thao tác</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($posts as $p): ?>
                                        <tr class="clickable-row"
                                            data-href="<?= e(BASE_PATH . '/admin/post_view.php?id=' . (int)$p['id'] . '&' . list_query($ctx)) ?>">
                                            <td>
                                                <span class="post-link">
                                                    <?= e($p['title']) ?>
                                                </span>
                                            </td>
                                            <td><?= e($p['author_name'] ?: 'Không rõ') ?></td>
                                            <td><?= e($p['category_name'] ?: 'Chưa phân loại') ?></td>
                                            <td>
                                                <span class="post-status status-<?= e($p['status']) ?>">
                                                    <?= e(post_status_label($p['status'])) ?>
                                                </span>
                                            </td>
                                            <td class="center">
                                                <?= !empty($p['is_featured'])
                                                    ? '<span class="featured-star" title="Đang nổi bật">★</span>'
                                                    : '<span class="featured-star off" title="Chưa nổi bật">☆</span>' ?>
                                            </td>
                                            <td class="center"><?= number_format((int)$p['views']) ?></td>
                                            <td class="center"><?= number_format((int)$p['comment_count']) ?></td>
                                            <td><?= e(formatDateOnly($p['created_at'])) ?></td>
                                            <td class="center"><?= post_buttons($p, $ctx) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- PHÂN TRANG -->
                        <?php if ($totalPages > 1): ?>
                            <div class="pagination-bar">
                                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                    <?php if ($i === $ctx['page']): ?>
                                        <span class="page-link current"><?= $i ?></span>
                                    <?php else: ?>
                                        <a class="page-link"
                                            href="<?= e(list_url(['from' => 'posts', 'status' => $status, 'sort' => $sort, 'page' => $i, 'q' => $search, 'cat' => $catId])) ?>">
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
        // Ô tìm kiếm: dấu x xóa nội dung, quay về danh sách chỉ theo sắp xếp + danh mục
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
                    input.form.submit(); // đang lọc theo từ khóa -> tải lại danh sách không còn từ khóa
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
                    window.location.href = row.dataset.href;
                }
            });
        });
    </script>
</body>

</html>